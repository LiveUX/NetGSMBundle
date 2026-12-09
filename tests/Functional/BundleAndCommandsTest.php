<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Functional;

use LiveUX\NetgsmBundle\Auth\TokenManager;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Bridge\Messenger\Handler\SendSmsMessageHandler;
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
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface;
use LiveUX\NetgsmBundle\DataCollector\NetgsmDataCollector;
use LiveUX\NetgsmBundle\DependencyInjection\Configuration;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Fax\FaxClientInterface;
use LiveUX\NetgsmBundle\Http\InMemoryRequestRecorder;
use LiveUX\NetgsmBundle\Http\IysHttpClientInterface;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClientInterface;
use LiveUX\NetgsmBundle\Iys\IysClientInterface;
use LiveUX\NetgsmBundle\Landline\LandlineClientInterface;
use LiveUX\NetgsmBundle\NetgsmBundle;
use LiveUX\NetgsmBundle\NetgsmManager;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Proxy\DefaultSmsClient;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;
use LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClientInterface;
use LiveUX\NetgsmBundle\Webhook\Controller\WebhookController;
use LiveUX\NetgsmBundle\WhatsApp\WhatsAppClientInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Loader\PhpFileLoader as RoutingPhpFileLoader;
use Symfony\Component\Routing\RouteCollection;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class BundleAndCommandsTest extends TestCase
{
    public function testConfigurationCompilesCleanlyAndRespectsProdDebugProfilerDefault(): void
    {
        $processor = new Processor();

        // 1. Production mode (kernel.debug = false) with explicit profiler.enabled: null MUST disable profiler (Symfony 6.4+ safe)!
        $prodConfig = $processor->processConfiguration(new Configuration(), [[
            'profiler' => [
                'enabled' => null,
            ],
            'accounts' => [
                'production' => [
                    'api_key' => '11111111-1111-1111-1111-111111111111',
                    'default_sender' => 'BRAND',
                    'default_encoding' => 'turkish', // lowercase normalization
                    'default_iys_filter' => 'brand',
                ],
            ],
        ]]);

        $prodBuilder = $this->loadBundleContainer($prodConfig, debug: false);
        $prodBuilder->compile();

        self::assertFalse($prodBuilder->getParameter('liveux_netgsm.profiler_enabled'));
        self::assertFalse($prodBuilder->hasDefinition(NetgsmDataCollector::class));
        // default_account omitted -> automatically picks first configured account ('production')
        /** @var NetgsmConfig $compiledConfig */
        $compiledConfig = $prodBuilder->get(NetgsmConfig::class);
        self::assertSame('production', $compiledConfig->getDefaultAccountName());
        self::assertTrue($compiledConfig->hasAccount('  production  '));

        // Non-boolean literal profiler.enabled must fail schema validation
        $caughtInvalidProfiler = false;
        try {
            $processor->processConfiguration(new Configuration(), [['profiler' => ['enabled' => 'yes']]]);
        } catch (InvalidConfigurationException) {
            $caughtInvalidProfiler = true;
        }
        self::assertTrue($caughtInvalidProfiler);

        // 1b. %env(...)% placeholders in default_encoding, default_iys_filter, and profiler.enabled must NOT be corrupted during DI compilation
        $envBuilder = new ContainerBuilder();
        $envBuilder->setParameter('kernel.debug', false);
        $envBuilder->setParameter('kernel.environment', 'test');
        $envBuilder->setParameter('kernel.build_dir', sys_get_temp_dir());
        $envBuilder->setParameter('env(NETGSM_TEST_ENCODING)', 'TURKISH');
        $envBuilder->setParameter('env(NETGSM_TEST_IYS_FILTER)', 'BRAND');
        $envBuilder->setParameter('env(NETGSM_TEST_PROFILER)', '0');
        $envBuilder->register('http_client', MockHttpClient::class)->setPublic(true);
        $bundle = new NetgsmBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $envBuilder->registerExtension($extension);
        $envBuilder->loadFromExtension('liveux_netgsm', [
            'profiler' => [
                'enabled' => '%env(bool:NETGSM_TEST_PROFILER)%',
            ],
            'accounts' => [
                'env_acc' => [
                    'api_key' => '11111111-1111-1111-1111-111111111111',
                    'default_encoding' => '%env(NETGSM_TEST_ENCODING)%',
                    'default_iys_filter' => '%env(NETGSM_TEST_IYS_FILTER)%',
                ],
            ],
        ]);
        $envBuilder->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition(NetgsmConfig::class)->setPublic(true);
            }
        });
        $envBuilder->compile(true);
        /** @var NetgsmConfig $envNetgsmConfig */
        $envNetgsmConfig = $envBuilder->get(NetgsmConfig::class);
        self::assertSame(SmsEncoding::TURKISH, $envNetgsmConfig->getAccount('env_acc')->defaultEncoding);
        self::assertSame(IysFilter::BRAND, $envNetgsmConfig->getAccount('env_acc')->defaultIysFilter);
        self::assertFalse($envNetgsmConfig->profilerEnabled);

        // 2. Debug mode (kernel.debug = true) WITHOUT web_profiler extension keeps auto-profiler disabled
        $devConfig = $processor->processConfiguration(new Configuration(), [[
            'default_account' => 'transactional',
            'webhooks' => [
                'enabled' => true,
                'report_header' => 'X-Netgsm-Secret: abc',
                'iys_header' => 'query:token=iys-sec',
            ],
            'accounts' => [
                'transactional' => [
                    'sandbox' => true,
                    'username' => '8500000000',
                    'password' => 'password001',
                    'default_sender' => 'TESTHEADER',
                    'default_encoding' => 'TURKISH',
                ],
                'marketing' => [
                    'sandbox' => false,
                    'api_key' => '11111111-1111-1111-1111-111111111111',
                    'default_sender' => 'BRAND',
                    'default_iys_filter' => 'BRAND_AND_RETAILER',
                ],
            ],
        ]]);

        $devNoWebProfiler = $this->loadBundleContainer($devConfig, debug: true, withWebProfilerExtension: false);
        self::assertFalse($devNoWebProfiler->getParameter('liveux_netgsm.profiler_enabled'));
        self::assertFalse($devNoWebProfiler->hasDefinition(NetgsmDataCollector::class));

        // 2b. Explicit profiler.enabled: true registers DataCollector even without web_profiler extension (e.g. FrameworkBundle WebTestCase)
        $explicitProfilerConfig = $processor->processConfiguration(new Configuration(), [[
            'profiler' => ['enabled' => true],
            'accounts' => [
                'test' => ['api_key' => '11111111-1111-1111-1111-111111111111'],
            ],
        ]]);
        $explicitProfilerBuilder = $this->loadBundleContainer($explicitProfilerConfig, debug: false, withWebProfilerExtension: false);
        self::assertTrue($explicitProfilerBuilder->getParameter('liveux_netgsm.profiler_enabled'));
        self::assertTrue($explicitProfilerBuilder->hasDefinition(NetgsmDataCollector::class));

        // 2c. Debug mode (kernel.debug = true) WITH web_profiler extension registers DataCollector, dynamic proxies, and all optional bridges
        $devBuilder = $this->loadBundleContainer($devConfig, debug: true, withWebProfilerExtension: true);

        self::assertTrue($devBuilder->getParameter('liveux_netgsm.profiler_enabled'));
        self::assertTrue($devBuilder->hasAlias(AccountConfigProviderInterface::class));
        self::assertTrue($devBuilder->hasAlias(WebhookConfigProviderInterface::class));
        self::assertTrue($devBuilder->hasAlias(NetgsmManagerInterface::class));
        self::assertTrue($devBuilder->getDefinition(NetgsmManager::class)->hasTag('kernel.reset'));
        self::assertTrue($devBuilder->getDefinition(TokenManager::class)->hasTag('kernel.reset'));
        self::assertTrue($devBuilder->hasAlias(SmsClientInterface::class));
        self::assertTrue($devBuilder->hasDefinition(DefaultSmsClient::class));
        self::assertTrue($devBuilder->hasAlias(IysClientInterface::class));
        self::assertTrue($devBuilder->hasAlias(WhatsAppClientInterface::class));
        self::assertTrue($devBuilder->hasAlias(VoiceMessageClientInterface::class));
        self::assertTrue($devBuilder->hasAlias(FaxClientInterface::class));
        self::assertTrue($devBuilder->hasAlias(LandlineClientInterface::class));
        self::assertTrue($devBuilder->hasDefinition(WebhookController::class));
        self::assertTrue($devBuilder->hasDefinition(NetgsmTransportFactory::class));
        self::assertTrue($devBuilder->hasDefinition(SendSmsMessageHandler::class));
        self::assertTrue($devBuilder->hasDefinition(NetgsmDataCollector::class));
        self::assertTrue($devBuilder->hasDefinition(DoctorCommand::class));
        self::assertTrue($devBuilder->hasDefinition(IysSearchCommand::class));

        $devBuilder->compile();
        self::assertInstanceOf(DefaultSmsClient::class, $devBuilder->get(SmsClientInterface::class));
    }

    public function testAllNineCliCommandsAndDataCollectorWorkEndToEnd(): void
    {
        $config = new NetgsmConfig(
            defaultAccount: 'sandbox',
            accounts: [
                'sandbox' => new AccountConfig(
                    name: 'sandbox',
                    sandbox: true,
                    username: '8500000000',
                    password: 'password001',
                    defaultSender: 'TESTHEADER',
                    iysBrandCode: 123456,
                ),
            ],
            profilerEnabled: true,
        );

        $fakeSmsHttp = new class implements NetgsmHttpClientInterface {
            public function request(AccountConfig $account, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): array
            {
                return match (true) {
                    $path === '/senders' => [
                        'count' => 1,
                        'senders' => [['name' => 'TESTHEADER', 'type' => 'ALPHANUMERIC', 'brandCode' => 1, 'usable' => true, 'reason' => null]],
                    ],
                    $path === '/senders/default' => [
                        'sender' => ['name' => 'TESTHEADER', 'type' => 'ALPHANUMERIC', 'brandCode' => 1, 'usable' => true, 'reason' => null],
                    ],
                    $path === '/balance' && ($query['stip'] ?? null) === 2 => [
                        'code' => '00',
                        'balance' => null,
                        'type' => null,
                    ],
                    $path === '/balance' => [
                        'balance' => [
                            ['amount' => 1500, 'balance_name' => 'Adet SMS'],
                            ['amount' => '125,500', 'balance_name' => 'Kredi Bakiye'],
                        ],
                    ],
                    $path === '/length' => [
                        'encoding' => 'DEFAULT',
                        'length' => 11,
                        'parts' => 1,
                        'limit' => 917,
                        'fits' => true,
                        'remaining' => 906,
                        'remainingUntilNextPart' => 149,
                    ],
                    $path === '/send' => [
                        'jobId' => 'job-cli-1',
                        'status' => 'QUEUED',
                        'accepted' => 1,
                        'rejected' => 1,
                        'rejectedItems' => [
                            ['index' => 1, 'recipient' => '+905329999999', 'reason' => 'BLACKLISTED'],
                        ],
                        'rejectedItemsTruncated' => false,
                        'referenceId' => null,
                    ],
                    $path === '/send/otp' => ['jobId' => 'otp-cli-1'],
                    $path === '/report' => [
                        'count' => 1,
                        'page' => 0,
                        'reports' => [['jobId' => 'job-cli-1', 'number' => '+905321234567', 'status' => 'DELIVERED', 'operator' => 'TURKCELL', 'messageLength' => 1]],
                    ],
                    $path === '/stats' => [
                        'jobId' => 'job-cli-1',
                        'month' => '2026-10',
                        'stats' => [['status' => 'DELIVERED', 'messageCount' => 1, 'totalParts' => 1, 'domestic' => true]],
                    ],
                    $path === '/templates' => [
                        'total' => 1,
                        'page' => 0,
                        'totalPages' => 1,
                        'templates' => [['templateId' => 10, 'type' => 'AUTH_OTP', 'public' => true, 'content' => 'Kod: ${code}', 'parameters' => []]],
                    ],
                    $path === '/blacklist' && $method === 'GET' => ['count' => 1, 'numbers' => ['+905321234567']],
                    $path === '/blacklist' && $method === 'POST' => ['added' => 1, 'existing' => 0],
                    $path === '/blacklist' && $method === 'DELETE' => ['removed' => 1, 'notFound' => 0],
                    str_starts_with($path, '/webhooks/') && $method === 'POST' => ['url' => 'https://example.com/hook', 'registeredAt' => '2026-10-01T12:00:00+03:00'],
                    default => [],
                };
            }
        };

        $fakeIysHttp = new class implements IysHttpClientInterface {
            public function request(AccountConfig $account, string $method, string $path, array $query = [], ?array $body = null, ?string $requestId = null): array
            {
                return [
                    'success' => true,
                    'errorCode' => 0,
                    'message' => 'success',
                    'data' => [
                        [
                            'recipient' => '+905321234567',
                            'recipientType' => 'BIREYSEL',
                            'type' => 'MESAJ',
                            'status' => 'ONAY',
                            'source' => 'HS_WEB',
                            'consentDate' => '2026-01-01 10:00:00',
                            'errorCode' => 0,
                        ],
                    ],
                ];
            }
        };

        $manager = new NetgsmManager($config, $fakeSmsHttp, $this->createStub(TokenManagerInterface::class), null, $fakeIysHttp);

        // 1. Doctor (online + offline + explicit blank --account rejected + sandbox account with only iysApiKey skips SMS check cleanly)
        $doctorTester = new CommandTester(new DoctorCommand($manager, $config));
        self::assertSame(0, $doctorTester->execute([]));
        self::assertStringContainsString('All Netgsm diagnostics passed', $doctorTester->getDisplay());
        self::assertSame(0, $doctorTester->execute(['--offline' => true]));
        self::assertSame(1, $doctorTester->execute(['--account' => '   ']));

        $sandboxIysOnlyConfig = new NetgsmConfig(
            defaultAccount: 'iys_sb',
            accounts: ['iys_sb' => new AccountConfig(name: 'iys_sb', sandbox: true, iysApiKey: 'iys-only-uuid')],
        );
        $sandboxIysDoctor = new CommandTester(new DoctorCommand(
            new NetgsmManager($sandboxIysOnlyConfig, $fakeSmsHttp, $this->createStub(TokenManagerInterface::class)),
            $sandboxIysOnlyConfig,
        ));
        self::assertSame(0, $sandboxIysDoctor->execute([]));
        self::assertStringContainsString('skipping online SMS v3 check', $sandboxIysDoctor->getDisplay());

        // 2. Balance (assets+credit, summary with null balance -> None, invalid stip / blank --service / --stip=2+--service -> failure)
        $balanceTester = new CommandTester(new BalanceCommand($manager, $config));
        self::assertSame(0, $balanceTester->execute([]));
        self::assertStringContainsString('125,500', $balanceTester->getDisplay());
        self::assertSame(0, $balanceTester->execute(['--stip' => '2']));
        self::assertStringContainsString('None', $balanceTester->getDisplay());
        self::assertSame(1, $balanceTester->execute(['--stip' => '99']));
        self::assertSame(1, $balanceTester->execute(['--stip' => '2', '--service' => 'sms']));
        self::assertSame(1, $balanceTester->execute(['--service' => '   ']));
        self::assertSame(1, $balanceTester->execute(['--account' => '']));

        // 3. Senders (valid + explicit blank --set-default rejected)
        $sendersTester = new CommandTester(new SendersCommand($manager, $config));
        self::assertSame(0, $sendersTester->execute(['--set-default' => 'TESTHEADER']));
        self::assertStringContainsString('TESTHEADER', $sendersTester->getDisplay());
        self::assertSame(1, $sendersTester->execute(['--set-default' => '   ']));

        // 4. Send (1-arg --measure-only, standard send, --otp, mutually exclusive --measure-only + --otp rejected)
        $sendTester = new CommandTester(new SendSmsCommand($manager, $config));
        self::assertSame(0, $sendTester->execute(['recipient' => 'Hello World', '--measure-only' => true]));
        self::assertStringContainsString('SMS Parts', $sendTester->getDisplay());
        self::assertSame(1, $sendTester->execute(['recipient' => '   ', '--measure-only' => true]));
        self::assertSame(1, $sendTester->execute(['recipient' => '+905321234567', 'message' => '   ', '--measure-only' => true]));
        self::assertSame(1, $sendTester->execute(['recipient' => '05321234567', 'message' => 'Hi', '--measure-only' => true, '--otp' => true]));
        self::assertSame(1, $sendTester->execute(['recipient' => '05321234567', 'message' => 'Hi', '--enterprise' => true]));
        self::assertSame(1, $sendTester->execute(['recipient' => '05321234567', 'message' => 'Hi', '--account' => '']));
        self::assertSame(0, $sendTester->execute(['recipient' => '05321234567', 'message' => 'Hello World']));
        self::assertStringContainsString('job-cli-1', $sendTester->getDisplay());
        self::assertStringContainsString('BLACKLISTED', $sendTester->getDisplay());
        self::assertSame(0, $sendTester->execute(['recipient' => '05321234567', 'message' => 'OTP 1234', '--otp' => true, '--enterprise' => true]));
        self::assertStringContainsString('otp-cli-1', $sendTester->getDisplay());

        // 5. Report (report, stats, invalid date & invalid --page return FAILURE cleanly)
        $reportTester = new CommandTester(new ReportCommand($manager, $config));
        self::assertSame(0, $reportTester->execute(['--job-id' => ['job-cli-1']]));
        self::assertStringContainsString('DELIVERED', $reportTester->getDisplay());
        self::assertSame(0, $reportTester->execute(['--job-id' => ['job-cli-1'], '--stats' => true]));
        self::assertStringContainsString('Netgsm Job Stats', $reportTester->getDisplay());
        self::assertSame(1, $reportTester->execute(['--start' => 'not-a-date']));
        self::assertSame(1, $reportTester->execute(['--start' => '2026-02-31']));
        self::assertSame(1, $reportTester->execute(['--job-id' => ['job-cli-1'], '--stats' => true, '--start' => '2026-01-01T00:00:00+03:00']));
        self::assertSame(1, $reportTester->execute(['--page' => 'abc']));
        self::assertSame(1, $reportTester->execute(['--page' => '99999999999999999999999']));

        // 6. Templates (with --content + invalid --size rejected)
        $templatesTester = new CommandTester(new TemplatesCommand($manager, $config));
        self::assertSame(0, $templatesTester->execute(['--content' => 'Kod']));
        self::assertStringContainsString('AUTH_OTP', $templatesTester->getDisplay());
        self::assertSame(1, $templatesTester->execute(['--size' => 'abc']));

        // 7. Blacklist (list, add, remove, conflicting flags, blank --add, invalid --page -> FAILURE)
        $blacklistTester = new CommandTester(new BlacklistCommand($manager, $config));
        self::assertSame(0, $blacklistTester->execute([]));
        self::assertSame(0, $blacklistTester->execute(['--add' => ['05321234567']]));
        self::assertSame(0, $blacklistTester->execute(['--remove' => ['05321234567']]));
        self::assertSame(1, $blacklistTester->execute(['--add' => ['05321234567'], '--remove' => ['05321234567']]));
        self::assertSame(1, $blacklistTester->execute(['--add' => ['']]));
        self::assertSame(1, $blacklistTester->execute(['--check' => ',']));
        self::assertSame(1, $blacklistTester->execute(['--page' => 'nope']));
        self::assertSame(1, $blacklistTester->execute(['--page-total' => '5000']));

        // 8. Webhooks (register, delete, explicit blank --header & delete --url rejected)
        $webhooksTester = new CommandTester(new WebhooksCommand($manager, $config));
        self::assertSame(0, $webhooksTester->execute(['type' => 'report', 'action' => 'register', '--url' => 'https://example.com/hook']));
        self::assertSame(1, $webhooksTester->execute(['type' => 'report', 'action' => 'register', '--url' => 'https://example.com/hook', '--header' => '   ']));
        self::assertSame(1, $webhooksTester->execute(['type' => 'inbox', 'action' => 'delete', '--url' => 'https://example.com/hook']));
        self::assertSame(0, $webhooksTester->execute(['type' => 'inbox', 'action' => 'delete']));

        // 9. IYS Search (valid with --path=SMSAPI, invalid --path=BRAND, invalid --brand-code)
        $iysTester = new CommandTester(new IysSearchCommand($manager, $config));
        self::assertSame(0, $iysTester->execute(['recipient' => '+905321234567', '--brand-code' => '123456', '--path' => 'SMSAPI']));
        self::assertStringContainsString('ONAY', $iysTester->getDisplay());
        self::assertSame(1, $iysTester->execute(['recipient' => '+905321234567', '--brand-code' => '123456', '--path' => 'BRAND']));
        self::assertStringContainsString('SANTRAL, SMSAPI, WEBPORTAL', $iysTester->getDisplay());
        self::assertSame(1, $iysTester->execute(['recipient' => '+905321234567', '--brand-code' => 'abc']));

        // CLI commands resolve AccountConfig once (no duplicate DB lookup) even when returned name differs from lookup alias
        $lookupCount = 0;
        $aliasProvider = new class($lookupCount) implements AccountConfigProviderInterface {
            public function __construct(public int &$lookupCount)
            {
            }

            public function getAccount(?string $name = null): AccountConfig
            {
                ++$this->lookupCount;

                return new AccountConfig(name: 'canonical_prod', sandbox: true, username: '850', password: 'pw');
            }

            public function hasAccount(string $name): bool
            {
                return true;
            }

            public function getDefaultAccountName(): string
            {
                return 'alias_default';
            }

            public function getAccountNames(): array
            {
                return ['alias_default'];
            }
        };
        $singleLookupManager = new NetgsmManager($aliasProvider, $fakeSmsHttp, $this->createStub(TokenManagerInterface::class));
        $singleLookupBalance = new CommandTester(new BalanceCommand($singleLookupManager, $aliasProvider));
        self::assertSame(0, $singleLookupBalance->execute(['--account' => 'alias_default']));
        self::assertSame(1, $lookupCount);

        // DataCollector on static YAML config
        $collector = new NetgsmDataCollector(new InMemoryRequestRecorder(enabled: true), $config, $config);
        $collector->collect(new Request(), new Response());
        self::assertSame('liveux_netgsm', $collector->getName());
        self::assertCount(1, $collector->getAccounts());
    }

    public function testBundleRoutesAndProfilerTwigTemplateCompileCleanly(): void
    {
        $bundle = new NetgsmBundle();

        // 1. Verify config/routes.php registers all 5 POST webhook endpoints cleanly
        $routeLoader = new RoutingPhpFileLoader(new FileLocator($bundle->getPath() . '/config'));
        $routes = $routeLoader->load('routes.php');
        self::assertInstanceOf(RouteCollection::class, $routes);
        $reportRoute = $routes->get('liveux_netgsm_webhook_report');
        self::assertNotNull($reportRoute);
        self::assertSame('/report', $reportRoute->getPath());
        self::assertSame(['POST'], $reportRoute->getMethods());
        self::assertSame('/inbox', $routes->get('liveux_netgsm_webhook_inbox')?->getPath());
        self::assertSame('/whatsapp', $routes->get('liveux_netgsm_webhook_whatsapp')?->getPath());
        self::assertSame('/voice', $routes->get('liveux_netgsm_webhook_voice')?->getPath());
        self::assertSame('/iys', $routes->get('liveux_netgsm_webhook_iys')?->getPath());

        // 2. Verify templates/data_collector/netgsm.html.twig compiles cleanly under strict_variables=true
        $twig = new Environment(new FilesystemLoader($bundle->getPath() . '/templates'), ['strict_variables' => true]);
        $source = $twig->getLoader()->getSourceContext('data_collector/netgsm.html.twig');
        $compiled = $twig->compileSource($source);
        self::assertStringContainsString('liveux_netgsm', $compiled);
    }

    /**
     * @param array<string, mixed> $processedConfig
     */
    private function loadBundleContainer(array $processedConfig, bool $debug, bool $withWebProfilerExtension = false): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.debug', $debug);
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        $builder->register('http_client', MockHttpClient::class)->setPublic(true);

        if ($withWebProfilerExtension) {
            $builder->registerExtension(new class extends Extension {
                /**
                 * @param array<int, array<string, mixed>> $configs
                 */
                public function load(array $configs, ContainerBuilder $container): void
                {
                }

                public function getAlias(): string
                {
                    return 'web_profiler';
                }
            });
        }

        $bundle = new NetgsmBundle();
        $loader = new PhpFileLoader($builder, new FileLocator($bundle->getPath() . '/config'));
        $instanceof = [];
        $configurator = new ContainerConfigurator($builder, $loader, $instanceof, $bundle->getPath() . '/src/NetgsmBundle.php', 'NetgsmBundle.php');

        $bundle->loadExtension($processedConfig, $configurator, $builder);

        $builder->getDefinition(NetgsmConfig::class)->setPublic(true);
        $builder->getAlias(SmsClientInterface::class)->setPublic(true);

        return $builder;
    }
}
