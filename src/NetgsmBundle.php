<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle;

use LiveUX\NetgsmBundle\Auth\AuthClient;
use LiveUX\NetgsmBundle\Auth\AuthClientInterface;
use LiveUX\NetgsmBundle\Auth\TokenManager;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Bridge\Messenger\Handler\SendOtpMessageHandler;
use LiveUX\NetgsmBundle\Bridge\Messenger\Handler\SendSmsMessageHandler;
use LiveUX\NetgsmBundle\Bridge\Messenger\Handler\SendTemplateSmsMessageHandler;
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmTransportFactory;
use LiveUX\NetgsmBundle\Command\BalanceCommand;
use LiveUX\NetgsmBundle\Command\BlacklistCommand;
use LiveUX\NetgsmBundle\Command\DoctorCommand;
use LiveUX\NetgsmBundle\Command\IysSearchCommand;
use LiveUX\NetgsmBundle\Command\ReportCommand;
use LiveUX\NetgsmBundle\Command\SendersCommand;
use LiveUX\NetgsmBundle\Command\SendSmsCommand;
use LiveUX\NetgsmBundle\Command\TemplatesCommand;
use LiveUX\NetgsmBundle\Command\WebhooksCommand;
use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface;
use LiveUX\NetgsmBundle\DataCollector\NetgsmDataCollector;
use LiveUX\NetgsmBundle\DependencyInjection\Compiler\LiveUXProfilerHubPass;
use LiveUX\NetgsmBundle\DependencyInjection\Configuration;
use LiveUX\NetgsmBundle\Http\InMemoryRequestRecorder;
use LiveUX\NetgsmBundle\Http\IysHttpClient;
use LiveUX\NetgsmBundle\Http\IysHttpClientInterface;
use LiveUX\NetgsmBundle\Http\LegacyHttpClient;
use LiveUX\NetgsmBundle\Http\LegacyHttpClientInterface;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClient;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClientInterface;
use LiveUX\NetgsmBundle\Http\RequestRecorderInterface;
use LiveUX\NetgsmBundle\Http\WhatsAppHttpClient;
use LiveUX\NetgsmBundle\Http\WhatsAppHttpClientInterface;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use SensitiveParameter;
use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\VarExporter\ProxyHelper;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Symfony Bundle entry point for LiveUX NetgsmBundle.
 *
 * Registers core Netgsm API v3 services and conditionally enables optional integrations
 * (Console commands, Notifier bridge, Messenger handlers, and Web Profiler DataCollector)
 * without imposing hard dependencies on unused Symfony components.
 */
final class NetgsmBundle extends AbstractBundle
{
    public const string VERSION = '0.1.2';

    protected string $extensionAlias = Configuration::ALIAS;

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function boot(): void
    {
        parent::boot();
        VarDumperRedactor::register();
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new LiveUXProfilerHubPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $configuration = new Configuration();
        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();
        $targetRootNode = $definition->rootNode();

        if (!$rootNode instanceof ArrayNodeDefinition || !$targetRootNode instanceof ArrayNodeDefinition) {
            return;
        }

        $targetRootNode->children()->end();

        foreach ($rootNode->getChildNodeDefinitions() as $childNode) {
            $targetRootNode->append($childNode);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(
        #[SensitiveParameter]
        array $config,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        $profilerEnabled = $this->resolveProfilerEnabled($config, $builder);
        $profilerConfig = is_array($config['profiler'] ?? null) ? $config['profiler'] : [];
        $profilerConfig['enabled'] = $profilerEnabled;
        $config['profiler'] = $profilerConfig;

        $container->parameters()->set('liveux_netgsm.profiler_enabled', $profilerEnabled);
        $container->import('../config/services.php');

        // Bind resolved config privately to NetgsmConfig rather than publishing secrets in global container parameters.
        $container->services()->get(NetgsmConfig::class)->arg(0, $config);

        if ($profilerEnabled === false) {
            $this->disableTelemetryRecorderWiring($container, $builder);
        }

        $this->configureLazyProxies($builder);
        $this->configureTransportOverrides($config, $container);
        $this->registerOptionalConsoleCommands($container);
        $this->registerOptionalNotifierBridge($config, $profilerEnabled, $container);
        $this->registerOptionalMessengerBridge($container);
        $this->registerOptionalDataCollector($profilerEnabled, $container);
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('twig')) {
            return;
        }

        $templatesPath = $this->getPath() . '/templates';
        if (!is_dir($templatesPath)) {
            return;
        }

        $builder->prependExtensionConfig('twig', [
            'paths' => [
                $templatesPath => 'LiveUXNetgsm',
            ],
        ]);
    }

    private function disableTelemetryRecorderWiring(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ($builder->hasDefinition(InMemoryRequestRecorder::class)) {
            $builder->getDefinition(InMemoryRequestRecorder::class)->clearTag('kernel.reset');
        }

        $services = $container->services();
        foreach ([
            AuthClient::class,
            NetgsmHttpClient::class,
            IysHttpClient::class,
            WhatsAppHttpClient::class,
            LegacyHttpClient::class,
        ] as $transportClass) {
            $services->get($transportClass)->arg('$recorder', null);
        }
    }

    /**
     * Marks core transports and manager as lazy proxies when `symfony/var-exporter` is installed
     * so autowiring `SmsClientInterface` or `NetgsmManagerInterface` costs zero allocations until used.
     */
    private function configureLazyProxies(ContainerBuilder $builder): void
    {
        if (!class_exists(ProxyHelper::class)) {
            return;
        }

        $lazyMap = [
            NetgsmManager::class => NetgsmManagerInterface::class,
            TokenManager::class => TokenManagerInterface::class,
            AuthClient::class => AuthClientInterface::class,
            NetgsmHttpClient::class => NetgsmHttpClientInterface::class,
            IysHttpClient::class => IysHttpClientInterface::class,
            WhatsAppHttpClient::class => WhatsAppHttpClientInterface::class,
            LegacyHttpClient::class => LegacyHttpClientInterface::class,
        ];

        foreach ($lazyMap as $serviceId => $interface) {
            if ($builder->hasDefinition($serviceId)) {
                $definition = $builder->getDefinition($serviceId);
                $definition->setLazy(true);
                $definition->addTag('proxy', ['interface' => $interface]);
                if ($definition->hasTag('kernel.reset')) {
                    $definition->addTag('proxy', ['interface' => ResetInterface::class]);
                }
            }
        }
    }

    /**
     * Resolves `profiler.enabled` accurately against `kernel.debug` and container parameter placeholders.
     *
     * @param array<string, mixed> $config
     */
    private function resolveProfilerEnabled(#[SensitiveParameter] array $config, ContainerBuilder $builder): bool|string
    {
        $profiler = is_array($config['profiler'] ?? null) ? $config['profiler'] : [];
        $rawEnabled = $profiler['enabled'] ?? null;

        if ($rawEnabled === null) {
            return $builder->hasExtension('web_profiler')
                && $builder->hasParameter('kernel.debug')
                && (bool) $builder->getParameter('kernel.debug');
        }

        $resolved = $builder->getParameterBag()->resolveValue($rawEnabled);
        if ($resolved === null) {
            return $builder->hasExtension('web_profiler')
                && $builder->hasParameter('kernel.debug')
                && (bool) $builder->getParameter('kernel.debug');
        }

        if (is_string($resolved)) {
            $usedEnvs = [];
            $builder->resolveEnvPlaceholders($resolved, null, $usedEnvs);
            if ($usedEnvs !== []) {
                return $resolved;
            }
        }

        return PayloadCaster::toBool($resolved, false);
    }

    /**
     * Applies user-configured service IDs for HttpClient, PSR-6 cache pool, and LockFactory.
     *
     * @param array<string, mixed> $config
     */
    private function configureTransportOverrides(#[SensitiveParameter] array $config, ContainerConfigurator $container): void
    {
        $httpClientId = PayloadCaster::toTrimmedStringOrNull($config['http_client'] ?? null);
        if ($httpClientId !== null && $httpClientId !== 'http_client') {
            $container->services()->get(AuthClient::class)->arg('$httpClient', service($httpClientId));
            $container->services()->get(NetgsmHttpClient::class)->arg('$httpClient', service($httpClientId));
            $container->services()->get(IysHttpClient::class)->arg('$httpClient', service($httpClientId));
            $container->services()->get(WhatsAppHttpClient::class)->arg('$httpClient', service($httpClientId));
            $container->services()->get(LegacyHttpClient::class)->arg('$httpClient', service($httpClientId));
        }

        $cachePoolId = PayloadCaster::toTrimmedStringOrNull($config['cache_pool'] ?? null);
        if ($cachePoolId === null) {
            $container->services()->get(TokenManager::class)->arg('$cachePool', null);
        } elseif ($cachePoolId !== 'cache.app') {
            $container->services()->get(TokenManager::class)->arg('$cachePool', service($cachePoolId));
        }

        $lockFactoryId = PayloadCaster::toTrimmedStringOrNull($config['lock_factory'] ?? null);
        if ($lockFactoryId === null) {
            $container->services()->get(TokenManager::class)->arg('$lockFactory', null);
        } elseif ($lockFactoryId !== 'lock.default.factory') {
            $container->services()->get(TokenManager::class)->arg('$lockFactory', service($lockFactoryId));
        }
    }

    private function registerOptionalConsoleCommands(ContainerConfigurator $container): void
    {
        if (!class_exists(Command::class)) {
            return;
        }

        $services = $container->services();

        /** @var list<class-string<Command>> $commands */
        $commands = [
            DoctorCommand::class,
            BalanceCommand::class,
            SendersCommand::class,
            SendSmsCommand::class,
            ReportCommand::class,
            TemplatesCommand::class,
            BlacklistCommand::class,
            WebhooksCommand::class,
            IysSearchCommand::class,
        ];

        foreach ($commands as $commandClass) {
            $tagAttributes = [];
            if (class_exists(AsCommand::class)) {
                $attributes = (new ReflectionClass($commandClass))->getAttributes(AsCommand::class);
                if (isset($attributes[0])) {
                    /** @var AsCommand $asCommand */
                    $asCommand = $attributes[0]->newInstance();
                    $tagAttributes['command'] = $asCommand->name;
                    if ($asCommand->description !== '') {
                        $tagAttributes['description'] = $asCommand->description;
                    }
                }
            }

            $services->set($commandClass)
                ->args([
                    '$manager' => service(NetgsmManagerInterface::class),
                    '$config' => service(AccountConfigProviderInterface::class),
                ])
                ->tag('console.command', $tagAttributes);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerOptionalNotifierBridge(
        #[SensitiveParameter]
        array $config,
        bool|string $profilerEnabled,
        ContainerConfigurator $container,
    ): void {
        if (!class_exists(AbstractTransportFactory::class)) {
            return;
        }

        $customHttpClientId = PayloadCaster::toTrimmedStringOrNull($config['http_client'] ?? null);
        $httpClientRef = $customHttpClientId !== null && $customHttpClientId !== 'http_client'
            ? service($customHttpClientId)
            : service('http_client')->nullOnInvalid();

        $container->services()
            ->set(NetgsmTransportFactory::class)
            ->args([
                '$manager' => service(NetgsmManagerInterface::class),
                '$dispatcher' => service(EventDispatcherInterface::class)->nullOnInvalid(),
                '$client' => $httpClientRef,
                '$tokenManager' => service(TokenManagerInterface::class)->nullOnInvalid(),
                '$recorder' => $profilerEnabled === false ? null : service(RequestRecorderInterface::class)->nullOnInvalid(),
                '$logger' => service(LoggerInterface::class)->nullOnInvalid(),
                '$clock' => service(ClockInterface::class)->nullOnInvalid(),
            ])
            ->tag('texter.transport_factory');
    }

    private function registerOptionalMessengerBridge(ContainerConfigurator $container): void
    {
        if (!interface_exists(MessageBusInterface::class)) {
            return;
        }

        $services = $container->services();
        $services->set(SendSmsMessageHandler::class)
            ->args(['$manager' => service(NetgsmManagerInterface::class)])
            ->tag('messenger.message_handler');

        $services->set(SendOtpMessageHandler::class)
            ->args([
                '$manager' => service(NetgsmManagerInterface::class),
                '$clock' => service(ClockInterface::class)->nullOnInvalid(),
            ])
            ->tag('messenger.message_handler');

        $services->set(SendTemplateSmsMessageHandler::class)
            ->args(['$manager' => service(NetgsmManagerInterface::class)])
            ->tag('messenger.message_handler');
    }

    private function registerOptionalDataCollector(bool|string $profilerEnabled, ContainerConfigurator $container): void
    {
        if ($profilerEnabled === false || !class_exists(AbstractDataCollector::class)) {
            return;
        }

        $container->services()
            ->set(NetgsmDataCollector::class)
            ->args([
                '$recorder' => service(RequestRecorderInterface::class),
                '$configProvider' => service(AccountConfigProviderInterface::class),
                '$webhookConfigProvider' => service(WebhookConfigProviderInterface::class)->nullOnInvalid(),
            ])
            ->tag('data_collector', [
                'template' => '@LiveUXNetgsm/data_collector/netgsm.html.twig',
                'id' => 'liveux_netgsm',
                'priority' => 250,
            ])
            ->tag('liveux.profiler_panel', [
                'id' => 'liveux_netgsm',
                'label' => 'Netgsm',
                'template' => '@LiveUXNetgsm/data_collector/netgsm.html.twig',
                'priority' => 10,
            ]);
    }
}
