<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Notifier;

use LiveUX\NetgsmBundle\Auth\AuthClient;
use LiveUX\NetgsmBundle\Auth\TokenManager;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClient;
use LiveUX\NetgsmBundle\Http\RequestRecorderInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\SmsClient;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;
use LiveUX\NetgsmBundle\Util\UrlValidator;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Notifier\Exception\IncompleteDsnException;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Creates {@see NetgsmTransport} instances from `netgsm://` Symfony Notifier DSN strings.
 *
 * Supported DSN styles:
 * - Named bundle account: `netgsm://default` or `netgsm://default?account=otp&sender=MYBRAND`
 * - Inline API key:       `netgsm://YOUR_API_KEY_UUID@default?sender=MYBRAND&encoding=TURKISH`
 * - Inline credentials:   `netgsm://8500000000:password001@default?sender=TESTHEADER&sandbox=1`
 */
final class NetgsmTransportFactory extends AbstractTransportFactory
{
    public function __construct(
        private readonly ?NetgsmManagerInterface $manager = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?HttpClientInterface $client = null,
        private readonly ?TokenManagerInterface $tokenManager = null,
        private readonly ?RequestRecorderInterface $recorder = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ClockInterface $clock = null,
    ) {
        parent::__construct($dispatcher, $client);
    }

    public function create(
        #[SensitiveParameter]
        Dsn $dsn,
    ): NetgsmTransport {
        if ($dsn->getScheme() !== 'netgsm') {
            throw new UnsupportedSchemeException($dsn, 'netgsm', $this->getSupportedSchemes());
        }

        $senderOption = $dsn->getOption('sender');
        $sender = is_string($senderOption) && trim($senderOption) !== '' ? trim($senderOption) : null;
        $encoding = $this->parseEncoding($dsn->getOption('encoding'));
        $iysFilter = $this->parseIysFilter($dsn->getOption('iys_filter'));
        $otp = $this->parseBooleanOption($dsn, 'otp', false);
        $enterpriseOtp = $this->parseOptionalBooleanOption($dsn, 'enterprise_otp');
        $accountOption = $dsn->getOption('account');
        $accountName = is_string($accountOption) && trim($accountOption) !== '' ? trim($accountOption) : null;

        $user = $dsn->getUser();
        $password = $dsn->getPassword();
        $host = $dsn->getHost() === 'default' ? null : $dsn->getHost();

        // Named bundle account: bind lazily to NetgsmManager so Admin Panel DB updates work in workers.
        if (($user === null || $user === '') && ($password === null || $password === '')) {
            if ($this->manager === null) {
                throw new IncompleteDsnException('Provide credentials in the netgsm:// DSN or configure LiveUX NetgsmBundle accounts.');
            }
            if ($host !== null || $dsn->getPort() !== null) {
                throw new IncompleteDsnException('Custom host/port cannot be specified on a named-account netgsm://default DSN; configure base URLs on the account profile instead.');
            }
            if ($dsn->getOption('sandbox') !== null) {
                throw new IncompleteDsnException('The "sandbox" option cannot be specified on a named-account netgsm://default DSN; configure "sandbox: true" on the account profile or select it via "?account=sandbox".');
            }

            return new NetgsmTransport(
                smsClient: $this->manager,
                sender: $sender,
                encoding: $encoding,
                iysFilter: $iysFilter,
                defaultOtp: $otp,
                client: $this->client,
                dispatcher: $this->dispatcher,
                accountName: $accountName,
                defaultEnterpriseOtp: $enterpriseOtp,
            );
        }

        if ($user === null || $user === '') {
            throw new IncompleteDsnException('Netgsm DSN specifies a password without a username.');
        }

        if ($host === null && $dsn->getPort() !== null) {
            throw new IncompleteDsnException('Custom port cannot be specified on the "default" Netgsm DSN host; specify an explicit host or omit the port.');
        }

        $smsClient = $this->buildInlineSmsClient($dsn, $user, $password, $accountName, $sender, $encoding, $iysFilter, $enterpriseOtp, $host);

        return (new NetgsmTransport(
            smsClient: $smsClient,
            sender: $sender,
            encoding: $encoding,
            iysFilter: $iysFilter,
            defaultOtp: $otp,
            client: $this->client,
            dispatcher: $this->dispatcher,
            defaultEnterpriseOtp: $enterpriseOtp,
        ))->setHost($host)->setPort($dsn->getPort());
    }

    /**
     * @return list<string>
     */
    protected function getSupportedSchemes(): array
    {
        return ['netgsm'];
    }

    private function buildInlineSmsClient(
        #[SensitiveParameter]
        Dsn $dsn,
        #[SensitiveParameter]
        string $user,
        #[SensitiveParameter]
        ?string $password,
        ?string $accountName,
        ?string $sender,
        ?SmsEncoding $encoding,
        ?IysFilter $iysFilter,
        ?bool $enterpriseOtp,
        ?string $customHost,
    ): SmsClientInterface {
        $sandbox = $this->parseBooleanOption($dsn, 'sandbox', false);
        $hasPassword = $password !== null && $password !== '';
        $apiKey = $hasPassword ? null : $user;
        $username = $hasPassword ? $user : null;

        $port = $dsn->getPort();
        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new IncompleteDsnException(sprintf('Invalid port "%d" specified in Netgsm DSN (expected 1..65535).', $port));
        }

        $authBaseUrl = null;
        $smsBaseUrl = null;
        if ($customHost !== null) {
            if (!UrlValidator::isValidHostSyntax($customHost)) {
                throw new IncompleteDsnException('Invalid host specified in Netgsm DSN.');
            }
            $authority = $customHost . ($port !== null ? ':' . $port : '');
            $authBaseUrl = 'https://' . $authority . '/auth/v3';
            $smsBaseUrl = 'https://' . $authority . '/sms/v3';
        }

        try {
            $accountConfig = new AccountConfig(
                name: $accountName ?? 'notifier_dsn',
                sandbox: $sandbox,
                apiKey: $apiKey,
                username: $username,
                password: $hasPassword ? $password : null,
                defaultSender: $sender,
                defaultEncoding: $encoding ?? SmsEncoding::DEFAULT,
                defaultIysFilter: $iysFilter ?? IysFilter::NONE,
                enterpriseOtp: $enterpriseOtp ?? false,
                authBaseUrl: $authBaseUrl,
                smsBaseUrl: $smsBaseUrl,
            );
        } catch (ConfigurationException $e) {
            throw new IncompleteDsnException($e->getMessage(), null, $e);
        }

        if ($this->manager !== null) {
            return $this->manager->sms($accountConfig);
        }

        $httpClient = $this->client ?? HttpClient::create();
        $tokenManager = $this->tokenManager ?? new TokenManager(
            authClient: new AuthClient($httpClient, $this->clock, $this->recorder, $this->logger),
            clock: $this->clock,
            eventDispatcher: $this->dispatcher,
            logger: $this->logger,
        );

        $netgsmHttp = new NetgsmHttpClient($httpClient, $tokenManager, $this->recorder, $this->logger, $this->clock);

        return new SmsClient($accountConfig, $netgsmHttp, $this->dispatcher);
    }

    private function parseEncoding(mixed $value): ?SmsEncoding
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $encoding = SmsEncoding::tryFrom(strtoupper(trim($value)));
        if ($encoding === null) {
            throw new IncompleteDsnException(sprintf('Invalid Netgsm DSN encoding "%s" (expected DEFAULT, TURKISH, or UNICODE).', $value));
        }

        return $encoding;
    }

    private function parseIysFilter(mixed $value): ?IysFilter
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $filter = IysFilter::tryFrom(strtoupper(trim($value)));
        if ($filter === null) {
            throw new IncompleteDsnException(sprintf('Invalid Netgsm DSN iys_filter "%s" (expected NONE, BRAND, RETAILER, or BRAND_AND_RETAILER).', $value));
        }

        return $filter;
    }

    /**
     * Parses a boolean DSN query option cleanly across Symfony 6.4 LTS, 7.x, and 8.x.
     */
    private function parseBooleanOption(Dsn $dsn, string $name, bool $default): bool
    {
        return $this->parseOptionalBooleanOption($dsn, $name) ?? $default;
    }

    private function parseOptionalBooleanOption(Dsn $dsn, string $name): ?bool
    {
        $raw = $dsn->getOption($name);
        if ($raw === null) {
            return null;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) === '') {
            return null;
        }

        $parsed = filter_var($raw, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new IncompleteDsnException(sprintf('Invalid boolean Netgsm DSN option "%s" (expected 0, 1, true, or false).', $name));
        }

        return $parsed;
    }
}
