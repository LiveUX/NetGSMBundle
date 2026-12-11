<?php

declare(strict_types=1);

use LiveUX\NetgsmBundle\Auth\AuthClient;
use LiveUX\NetgsmBundle\Auth\AuthClientInterface;
use LiveUX\NetgsmBundle\Auth\TokenManager;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface;
use LiveUX\NetgsmBundle\Config\WebhookSecurityConfigProviderInterface;
use LiveUX\NetgsmBundle\Fax\FaxClientInterface;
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
use LiveUX\NetgsmBundle\Iys\IysClientInterface;
use LiveUX\NetgsmBundle\Landline\LandlineClientInterface;
use LiveUX\NetgsmBundle\NetgsmManager;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Proxy\DefaultFaxClient;
use LiveUX\NetgsmBundle\Proxy\DefaultIysClient;
use LiveUX\NetgsmBundle\Proxy\DefaultLandlineClient;
use LiveUX\NetgsmBundle\Proxy\DefaultSmsClient;
use LiveUX\NetgsmBundle\Proxy\DefaultVoiceMessageClient;
use LiveUX\NetgsmBundle\Proxy\DefaultWhatsAppClient;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;
use LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClientInterface;
use LiveUX\NetgsmBundle\Webhook\Controller\WebhookController;
use LiveUX\NetgsmBundle\Webhook\WebhookHeaderVerifier;
use LiveUX\NetgsmBundle\Webhook\WebhookPayloadParser;
use LiveUX\NetgsmBundle\WhatsApp\WhatsAppClientInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(NetgsmConfig::class)
        ->factory([NetgsmConfig::class, 'fromArray'])
        ->args([[]]);

    $services->alias(AccountConfigProviderInterface::class, NetgsmConfig::class);
    $services->alias(WebhookConfigProviderInterface::class, NetgsmConfig::class);
    $services->alias(WebhookSecurityConfigProviderInterface::class, NetgsmConfig::class);

    $services->set(InMemoryRequestRecorder::class)
        ->args([param('liveux_netgsm.profiler_enabled')])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->alias(RequestRecorderInterface::class, InMemoryRequestRecorder::class);

    $services->set(AuthClient::class)
        ->args([
            '$httpClient' => service('http_client'),
            '$clock' => service(ClockInterface::class)->nullOnInvalid(),
            '$recorder' => service(RequestRecorderInterface::class)->nullOnInvalid(),
            '$logger' => service(LoggerInterface::class)->nullOnInvalid(),
        ]);

    $services->alias(AuthClientInterface::class, AuthClient::class);

    $services->set(TokenManager::class)
        ->args([
            '$authClient' => service(AuthClientInterface::class),
            '$cachePool' => service('cache.app')->nullOnInvalid(),
            '$lockFactory' => service('lock.default.factory')->nullOnInvalid(),
            '$clock' => service(ClockInterface::class)->nullOnInvalid(),
            '$eventDispatcher' => service(EventDispatcherInterface::class)->nullOnInvalid(),
            '$logger' => service(LoggerInterface::class)->nullOnInvalid(),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->alias(TokenManagerInterface::class, TokenManager::class);

    $services->set(NetgsmHttpClient::class)
        ->args([
            '$httpClient' => service('http_client'),
            '$tokenManager' => service(TokenManagerInterface::class),
            '$recorder' => service(RequestRecorderInterface::class)->nullOnInvalid(),
            '$logger' => service(LoggerInterface::class)->nullOnInvalid(),
            '$clock' => service(ClockInterface::class)->nullOnInvalid(),
        ]);

    $services->alias(NetgsmHttpClientInterface::class, NetgsmHttpClient::class);

    $services->set(IysHttpClient::class)
        ->args([
            '$httpClient' => service('http_client'),
            '$tokenManager' => service(TokenManagerInterface::class),
            '$recorder' => service(RequestRecorderInterface::class)->nullOnInvalid(),
            '$logger' => service(LoggerInterface::class)->nullOnInvalid(),
            '$clock' => service(ClockInterface::class)->nullOnInvalid(),
        ]);

    $services->alias(IysHttpClientInterface::class, IysHttpClient::class);

    $services->set(WhatsAppHttpClient::class)
        ->args([
            '$httpClient' => service('http_client'),
            '$recorder' => service(RequestRecorderInterface::class)->nullOnInvalid(),
            '$logger' => service(LoggerInterface::class)->nullOnInvalid(),
            '$clock' => service(ClockInterface::class)->nullOnInvalid(),
        ]);

    $services->alias(WhatsAppHttpClientInterface::class, WhatsAppHttpClient::class);

    $services->set(LegacyHttpClient::class)
        ->args([
            '$httpClient' => service('http_client'),
            '$recorder' => service(RequestRecorderInterface::class)->nullOnInvalid(),
            '$logger' => service(LoggerInterface::class)->nullOnInvalid(),
            '$clock' => service(ClockInterface::class)->nullOnInvalid(),
        ]);

    $services->alias(LegacyHttpClientInterface::class, LegacyHttpClient::class);

    $services->set(NetgsmManager::class)
        ->args([
            '$config' => service(AccountConfigProviderInterface::class),
            '$httpClient' => service(NetgsmHttpClientInterface::class),
            '$tokenManager' => service(TokenManagerInterface::class),
            '$eventDispatcher' => service(EventDispatcherInterface::class)->nullOnInvalid(),
            '$iysHttpClient' => service(IysHttpClientInterface::class),
            '$whatsAppHttpClient' => service(WhatsAppHttpClientInterface::class),
            '$legacyHttpClient' => service(LegacyHttpClientInterface::class),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->alias(NetgsmManagerInterface::class, NetgsmManager::class);

    // Dynamic default-account proxies for all Netgsm API domains (safe for DB/Admin Panel & long-running workers)
    $services->set(DefaultSmsClient::class)
        ->args(['$manager' => service(NetgsmManagerInterface::class)]);
    $services->alias(SmsClientInterface::class, DefaultSmsClient::class);

    $services->set(DefaultIysClient::class)
        ->args(['$manager' => service(NetgsmManagerInterface::class)]);
    $services->alias(IysClientInterface::class, DefaultIysClient::class);

    $services->set(DefaultWhatsAppClient::class)
        ->args(['$manager' => service(NetgsmManagerInterface::class)]);
    $services->alias(WhatsAppClientInterface::class, DefaultWhatsAppClient::class);

    $services->set(DefaultVoiceMessageClient::class)
        ->args(['$manager' => service(NetgsmManagerInterface::class)]);
    $services->alias(VoiceMessageClientInterface::class, DefaultVoiceMessageClient::class);

    $services->set(DefaultFaxClient::class)
        ->args(['$manager' => service(NetgsmManagerInterface::class)]);
    $services->alias(FaxClientInterface::class, DefaultFaxClient::class);

    $services->set(DefaultLandlineClient::class)
        ->args(['$manager' => service(NetgsmManagerInterface::class)]);
    $services->alias(LandlineClientInterface::class, DefaultLandlineClient::class);

    $services->set(WebhookHeaderVerifier::class);
    $services->set(WebhookPayloadParser::class);

    $services->set(WebhookController::class)
        ->args([
            '$config' => service(WebhookConfigProviderInterface::class),
            '$verifier' => service(WebhookHeaderVerifier::class),
            '$parser' => service(WebhookPayloadParser::class),
            '$eventDispatcher' => service(EventDispatcherInterface::class)->nullOnInvalid(),
            '$logger' => service(LoggerInterface::class)->nullOnInvalid(),
        ])
        ->tag('controller.service_arguments');
};
