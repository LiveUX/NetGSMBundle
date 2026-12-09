<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle;

use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Fax\FaxClient;
use LiveUX\NetgsmBundle\Fax\FaxClientInterface;
use LiveUX\NetgsmBundle\Http\IysHttpClientInterface;
use LiveUX\NetgsmBundle\Http\LegacyHttpClientInterface;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClientInterface;
use LiveUX\NetgsmBundle\Http\WhatsAppHttpClientInterface;
use LiveUX\NetgsmBundle\Iys\IysClient;
use LiveUX\NetgsmBundle\Iys\IysClientInterface;
use LiveUX\NetgsmBundle\Landline\LandlineClient;
use LiveUX\NetgsmBundle\Landline\LandlineClientInterface;
use LiveUX\NetgsmBundle\Sms\SmsClient;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;
use LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClient;
use LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClientInterface;
use LiveUX\NetgsmBundle\WhatsApp\WhatsAppClient;
use LiveUX\NetgsmBundle\WhatsApp\WhatsAppClientInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Multi-account registry and factory for all Netgsm platform API clients.
 *
 * Clients are tracked per account name alongside a deterministic configuration hash so dynamic
 * updates from an Admin Panel / database {@see AccountConfigProviderInterface} replace stale
 * clients immediately without restarting workers, while capping in-memory entries for SaaS safety.
 */
final class NetgsmManager implements NetgsmManagerInterface, ResetInterface
{
    private const int MAX_CACHED_ACCOUNTS = 64;

    /** @var array<string, array{hash: string, client: SmsClientInterface}> */
    private array $smsClients = [];

    /** @var array<string, array{hash: string, client: IysClientInterface}> */
    private array $iysClients = [];

    /** @var array<string, array{hash: string, client: WhatsAppClientInterface}> */
    private array $whatsappClients = [];

    /** @var array<string, array{hash: string, client: VoiceMessageClientInterface}> */
    private array $voiceClients = [];

    /** @var array<string, array{hash: string, client: FaxClientInterface}> */
    private array $faxClients = [];

    /** @var array<string, array{hash: string, client: LandlineClientInterface}> */
    private array $landlineClients = [];

    public function __construct(
        private readonly AccountConfigProviderInterface $config,
        private readonly NetgsmHttpClientInterface $httpClient,
        private readonly TokenManagerInterface $tokenManager,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?IysHttpClientInterface $iysHttpClient = null,
        private readonly ?WhatsAppHttpClientInterface $whatsAppHttpClient = null,
        private readonly ?LegacyHttpClientInterface $legacyHttpClient = null,
    ) {
    }

    public function sms(AccountConfig|string|null $account = null): SmsClientInterface
    {
        $accountConfig = $this->resolveAccount($account);

        return $this->getOrCreateClient(
            $this->smsClients,
            $accountConfig,
            fn (AccountConfig $cfg): SmsClientInterface => new SmsClient(
                account: $cfg,
                httpClient: $this->httpClient,
                eventDispatcher: $this->eventDispatcher,
            ),
        );
    }

    public function iys(AccountConfig|string|null $account = null): IysClientInterface
    {
        if ($this->iysHttpClient === null) {
            throw new ConfigurationException('IysHttpClientInterface is not wired into NetgsmManager.');
        }

        $accountConfig = $this->resolveAccount($account);
        $httpClient = $this->iysHttpClient;

        return $this->getOrCreateClient(
            $this->iysClients,
            $accountConfig,
            static fn (AccountConfig $cfg): IysClientInterface => new IysClient($cfg, $httpClient),
        );
    }

    public function whatsapp(AccountConfig|string|null $account = null): WhatsAppClientInterface
    {
        if ($this->whatsAppHttpClient === null) {
            throw new ConfigurationException('WhatsAppHttpClientInterface is not wired into NetgsmManager.');
        }

        $accountConfig = $this->resolveAccount($account);
        $httpClient = $this->whatsAppHttpClient;

        return $this->getOrCreateClient(
            $this->whatsappClients,
            $accountConfig,
            static fn (AccountConfig $cfg): WhatsAppClientInterface => new WhatsAppClient($cfg, $httpClient),
        );
    }

    public function voiceMessage(AccountConfig|string|null $account = null): VoiceMessageClientInterface
    {
        if ($this->legacyHttpClient === null) {
            throw new ConfigurationException('LegacyHttpClientInterface is not wired into NetgsmManager.');
        }

        $accountConfig = $this->resolveAccount($account);
        $httpClient = $this->legacyHttpClient;

        return $this->getOrCreateClient(
            $this->voiceClients,
            $accountConfig,
            static fn (AccountConfig $cfg): VoiceMessageClientInterface => new VoiceMessageClient($cfg, $httpClient),
        );
    }

    public function fax(AccountConfig|string|null $account = null): FaxClientInterface
    {
        if ($this->legacyHttpClient === null) {
            throw new ConfigurationException('LegacyHttpClientInterface is not wired into NetgsmManager.');
        }

        $accountConfig = $this->resolveAccount($account);
        $httpClient = $this->legacyHttpClient;

        return $this->getOrCreateClient(
            $this->faxClients,
            $accountConfig,
            static fn (AccountConfig $cfg): FaxClientInterface => new FaxClient($cfg, $httpClient),
        );
    }

    public function landline(AccountConfig|string|null $account = null): LandlineClientInterface
    {
        if ($this->legacyHttpClient === null) {
            throw new ConfigurationException('LegacyHttpClientInterface is not wired into NetgsmManager.');
        }

        $accountConfig = $this->resolveAccount($account);
        $httpClient = $this->legacyHttpClient;

        return $this->getOrCreateClient(
            $this->landlineClients,
            $accountConfig,
            static fn (AccountConfig $cfg): LandlineClientInterface => new LandlineClient($cfg, $httpClient),
        );
    }

    public function getAccountConfig(?string $account = null): AccountConfig
    {
        return $this->config->getAccount($account);
    }

    public function getDefaultAccountName(): string
    {
        return $this->config->getDefaultAccountName();
    }

    public function getAccountNames(): array
    {
        return $this->config->getAccountNames();
    }

    public function invalidateToken(AccountConfig|string|null $account = null): void
    {
        $accountConfig = $this->resolveAccount($account);
        $this->tokenManager->invalidate($accountConfig);
        if ($accountConfig->getCacheFingerprint($accountConfig->iysScope) !== $accountConfig->getCacheFingerprint()) {
            $this->tokenManager->invalidate($accountConfig, $accountConfig->iysScope);
        }

        $name = $accountConfig->name;
        unset(
            $this->smsClients[$name],
            $this->iysClients[$name],
            $this->whatsappClients[$name],
            $this->voiceClients[$name],
            $this->faxClients[$name],
            $this->landlineClients[$name],
        );
    }

    public function reset(): void
    {
        $this->smsClients = [];
        $this->iysClients = [];
        $this->whatsappClients = [];
        $this->voiceClients = [];
        $this->faxClients = [];
        $this->landlineClients = [];
    }

    private function resolveAccount(AccountConfig|string|null $account): AccountConfig
    {
        if ($account instanceof AccountConfig) {
            return $account;
        }

        return $this->config->getAccount($account);
    }

    /**
     * @template T
     *
     * @param array<string, array{hash: string, client: T}> $pool
     * @param callable(AccountConfig): T                    $factory
     *
     * @return T
     */
    private function getOrCreateClient(array &$pool, AccountConfig $account, callable $factory): mixed
    {
        $name = $account->name;
        $hash = $this->clientHash($account);

        if (isset($pool[$name]) && $pool[$name]['hash'] === $hash) {
            return $pool[$name]['client'];
        }

        if (!isset($pool[$name]) && count($pool) >= self::MAX_CACHED_ACCOUNTS) {
            $oldestKey = array_key_first($pool);
            if ($oldestKey !== null) {
                unset($pool[$oldestKey]);
            }
        }

        $client = $factory($account);
        $pool[$name] = ['hash' => $hash, 'client' => $client];

        return $client;
    }

    private function clientHash(AccountConfig $account): string
    {
        return hash('sha256', json_encode([
            $account->getCacheFingerprint(),
            $account->getCacheFingerprint($account->iysScope),
            $account->scope,
            $account->iysScope,
            $account->defaultSender ?? '',
            $account->defaultEncoding->value,
            $account->defaultIysFilter->value,
            $account->appName ?? '',
            $account->partnerCode ?? '',
            $account->enterpriseOtp,
            $account->timeout,
            $account->tokenLeeway,
            $account->authBaseUrl,
            $account->smsBaseUrl,
            $account->iysBaseUrl,
            $account->whatsappBaseUrl,
            $account->legacyBaseUrl,
            $account->getEffectiveSmsBaseUrl(),
            $account->getEffectiveIysBaseUrl(),
            $account->iysBrandCode ?? 0,
            $account->getEffectiveWhatsAppBaseUrl(),
            $account->whatsappFrom ?? '',
            $account->getEffectiveLegacyBaseUrl(),
        ], JSON_THROW_ON_ERROR));
    }
}
