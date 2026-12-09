<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Bridge;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Bridge\Messenger\Handler\SendOtpMessageHandler;
use LiveUX\NetgsmBundle\Bridge\Messenger\Handler\SendSmsMessageHandler;
use LiveUX\NetgsmBundle\Bridge\Messenger\Handler\SendTemplateSmsMessageHandler;
use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendOtpMessage;
use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendSmsMessage;
use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendTemplateSmsMessage;
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmNotifierTransportException;
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmOptions;
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmTransportFactory;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Enum\ApiErrorCode;
use LiveUX\NetgsmBundle\Enum\AuthErrorCode;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConflictException;
use LiveUX\NetgsmBundle\Exception\InsufficientCreditException;
use LiveUX\NetgsmBundle\Exception\NotFoundException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClientInterface;
use LiveUX\NetgsmBundle\NetgsmManager;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendTemplateRequest;
use LiveUX\NetgsmBundle\Sms\Request\SmsMessageItem;
use LiveUX\NetgsmBundle\Sms\Request\TemplateMessageItem;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Notifier\Exception\IncompleteDsnException;
use Symfony\Component\Notifier\Exception\TransportExceptionInterface;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport\Dsn;

final class NotifierAndMessengerTest extends TestCase
{
    public function testNotifierTransportSendsDynamicUpdatesPreservesOtpDefaultAndThrowsTransportException(): void
    {
        $calls = [];
        $shouldFail = false;
        $httpClient = new class($calls, $shouldFail) implements NetgsmHttpClientInterface {
            /** @var list<array{path: string, sender: ?string, headers: array<string, string>, appName: ?string}> */
            public array $calls;

            /** @param list<array{path: string, sender: ?string, headers: array<string, string>, appName: ?string}> $calls */
            public function __construct(array &$calls, public bool &$shouldFail)
            {
                $this->calls = &$calls;
            }

            public function request(AccountConfig $account, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): array
            {
                if ($this->shouldFail) {
                    throw new ValidationException('Rejected header', 422, null, 'REJECTED_HEADER', 'Rejected header', 'req-fail');
                }

                $this->calls[] = [
                    'path' => $path,
                    'sender' => is_string($body['sender'] ?? null) ? $body['sender'] : null,
                    'headers' => $headers,
                    'appName' => is_string($body['appName'] ?? null) ? $body['appName'] : null,
                ];

                if ($path === '/send/otp') {
                    return ['jobId' => 'otp-123'];
                }

                return [
                    'jobId' => 'sms-456',
                    'status' => 'QUEUED',
                    'accepted' => 1,
                    'rejected' => 0,
                    'rejectedItems' => [],
                    'rejectedItemsTruncated' => false,
                    'referenceId' => null,
                ];
            }
        };

        // Dynamic DB provider changing defaultSender between sends
        $provider = new class implements AccountConfigProviderInterface {
            public string $sender = 'SENDER_V1';

            public function getAccount(?string $name = null): AccountConfig
            {
                return new AccountConfig(name: 'default', sandbox: true, username: '8500000000', password: 'password001', defaultSender: $this->sender);
            }

            public function hasAccount(string $name): bool
            {
                return $name === 'default';
            }

            public function getDefaultAccountName(): string
            {
                return 'default';
            }

            public function getAccountNames(): array
            {
                return ['default'];
            }
        };

        $manager = new NetgsmManager($provider, $httpClient, $this->createStub(TokenManagerInterface::class));
        $factory = new NetgsmTransportFactory(manager: $manager);
        self::assertTrue($factory->supports(new Dsn('netgsm://default')));

        $transport = $factory->create(new Dsn('netgsm://default?encoding=TURKISH'));
        self::assertSame('sms-456', $transport->send(new SmsMessage('05321234567', 'Siparişiniz kargolandı.'))->getMessageId());

        // Simulate Admin Panel update without recreating NetgsmTransport (whitespace from falls back to default sender)
        $provider->sender = 'SENDER_V2';
        self::assertSame('sms-456', $transport->send(new SmsMessage('05321234567', 'İkinci mesaj.', '   '))->getMessageId());

        // DSN ?otp=1&enterprise_otp=1 on named account forwards x-client: enterprise and NetgsmOptions::$appName
        $otpTransport = $factory->create(new Dsn('netgsm://default?otp=1&enterprise_otp=1'));
        self::assertSame('otp-123', $otpTransport->send(new SmsMessage('05321234567', 'Kod: 112233', '', new NetgsmOptions(sender: 'CUSTOMOTP', appName: 'CheckoutApp')))->getMessageId());

        self::assertSame([
            ['path' => '/send', 'sender' => 'SENDER_V1', 'headers' => [], 'appName' => null],
            ['path' => '/send', 'sender' => 'SENDER_V2', 'headers' => [], 'appName' => null],
            ['path' => '/send/otp', 'sender' => 'CUSTOMOTP', 'headers' => ['x-client' => 'enterprise'], 'appName' => 'CheckoutApp'],
        ], $calls);

        // Named-account DSN must reject custom host/port and ?sandbox=1 instead of silently ignoring them
        foreach (['netgsm://proxy.internal:8443?account=default', 'netgsm://default?sandbox=1'] as $badNamedDsn) {
            $caughtNamedInvalid = false;
            try {
                $factory->create(new Dsn($badNamedDsn));
            } catch (IncompleteDsnException) {
                $caughtNamedInvalid = true;
            }
            self::assertTrue($caughtNamedInvalid, 'Expected IncompleteDsnException for: ' . $badNamedDsn);
        }

        // __toString() must never crash even if custom DB provider throws RuntimeException
        $brokenProvider = new class implements AccountConfigProviderInterface {
            public function getAccount(?string $name = null): AccountConfig
            {
                throw new RuntimeException('DB offline');
            }

            public function hasAccount(string $name): bool
            {
                return false;
            }

            public function getDefaultAccountName(): string
            {
                return 'default';
            }

            public function getAccountNames(): array
            {
                return [];
            }
        };
        $brokenTransport = (new NetgsmTransportFactory(manager: new NetgsmManager($brokenProvider, $httpClient, $this->createStub(TokenManagerInterface::class))))->create(new Dsn('netgsm://default'));
        self::assertStringStartsWith('netgsm://', (string) $brokenTransport);

        // Failures must implement Notifier TransportExceptionInterface for FailoverTransport compatibility
        $shouldFail = true;
        try {
            $transport->send(new SmsMessage('05321234567', 'Will fail'));
            self::fail('Expected NetgsmNotifierTransportException');
        } catch (TransportExceptionInterface $e) {
            self::assertInstanceOf(NetgsmNotifierTransportException::class, $e);
            self::assertStringContainsString('req-fail', $e->getDebug());
        }
    }

    public function testNotifierFactoryRejectsInvalidDsnOptions(): void
    {
        $factory = new NetgsmTransportFactory();

        $caughtScheme = false;
        try {
            $factory->create(new Dsn('twilio://sid:token@default'));
        } catch (UnsupportedSchemeException) {
            $caughtScheme = true;
        }
        self::assertTrue($caughtScheme);

        $caughtEncoding = false;
        try {
            $factory->create(new Dsn('netgsm://8501234567:SuperSecretPass!@default?encoding=INVALID'));
        } catch (IncompleteDsnException $e) {
            $caughtEncoding = !str_contains($e->getMessage(), 'SuperSecretPass!');
        }
        self::assertTrue($caughtEncoding);

        $caughtInvalidBool = false;
        try {
            $factory->create(new Dsn('netgsm://key@default?otp=notabool'));
        } catch (IncompleteDsnException) {
            $caughtInvalidBool = true;
        }
        self::assertTrue($caughtInvalidBool);

        // Valid Symfony 6.4/7.2/8.x boolean query options (true/false/1/0)
        $inlineSandboxTransport = $factory->create(new Dsn('netgsm://8500000000:password001@default?sender=TESTHEADER&sandbox=true&otp=1&enterprise_otp=false'));
        self::assertStringContainsString('otp=1', (string) $inlineSandboxTransport);

        // Custom port on inline default host placeholder must be rejected instead of silently dropped
        $caughtDefaultPort = false;
        try {
            $factory->create(new Dsn('netgsm://my-api-key@default:8443?sender=TEST'));
        } catch (IncompleteDsnException) {
            $caughtDefaultPort = true;
        }
        self::assertTrue($caughtDefaultPort);

        $this->expectException(IncompleteDsnException::class);
        $factory->create(new Dsn('netgsm://:onlypassword@default'));
    }

    public function testMessengerHandlersDelegateClassifyErrorsAndSkipExpiredOtp(): void
    {
        $usedAccounts = [];
        $mode = 'ok';
        $httpClient = new class($usedAccounts, $mode) implements NetgsmHttpClientInterface {
            /** @var list<string> */
            public array $usedAccounts;

            /** @param list<string> $usedAccounts */
            public function __construct(array &$usedAccounts, public string &$mode)
            {
                $this->usedAccounts = &$usedAccounts;
            }

            public function request(AccountConfig $account, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): array
            {
                if ($this->mode === 'validation') {
                    throw new ValidationException('Bad request', 400);
                }
                if ($this->mode === 'ratelimit') {
                    throw new RateLimitException('Slow down', 429, null, 'RATE_LIMITED', 'Slow down', null, null, [], [], false, 25);
                }
                if ($this->mode === 'ratelimit_huge') {
                    throw new RateLimitException('Huge retry', 429, null, 'RATE_LIMITED', 'Huge retry', null, null, [], [], false, \PHP_INT_MAX);
                }
                if ($this->mode === 'ratelimit_suspended') {
                    throw new RateLimitException('[RATE_LIMITED] sending is suspended for this account', 429, ApiErrorCode::RATE_LIMITED, 'RATE_LIMITED', 'sending is suspended for this account');
                }
                if ($this->mode === 'auth_502') {
                    throw new AuthenticationException('Bad gateway', 502);
                }
                if ($this->mode === 'auth_401') {
                    throw new AuthenticationException('Revoked key', 401, AuthErrorCode::INVALID_REFRESH_TOKEN, 'invalid_refresh_token');
                }
                if ($this->mode === 'queue_unconfirmed') {
                    throw new ApiException('Queue unconfirmed', 504, ApiErrorCode::QUEUE_UNCONFIRMED, 'QUEUE_UNCONFIRMED', 'Queue unconfirmed', null, null, [], [], false, 10);
                }
                if ($this->mode === 'service_unavailable') {
                    throw new ApiException('Temporarily unavailable', 503, ApiErrorCode::SERVICE_UNAVAILABLE, 'SERVICE_UNAVAILABLE', 'Temporarily unavailable', null, null, [], [], false, 12);
                }
                if ($this->mode === 'not_found') {
                    throw new NotFoundException('Job not found', 404, ApiErrorCode::NOT_FOUND, 'NOT_FOUND');
                }
                if ($this->mode === 'conflict') {
                    throw new ConflictException('Already exists', 409, ApiErrorCode::ALREADY_EXISTS, 'ALREADY_EXISTS');
                }
                if ($this->mode === 'insufficient_credit') {
                    throw new InsufficientCreditException('No credit', 422, ApiErrorCode::INSUFFICIENT_CREDIT, 'INSUFFICIENT_CREDIT');
                }
                if ($this->mode === 'internal_500') {
                    throw new ApiException('Internal error', 500, ApiErrorCode::INTERNAL_ERROR, 'INTERNAL_ERROR');
                }

                $this->usedAccounts[] = $account->name . ':' . $path;

                if ($path === '/send/otp') {
                    return ['jobId' => 'async-otp'];
                }

                return [
                    'jobId' => 'async-sms',
                    'status' => 'QUEUED',
                    'accepted' => 1,
                    'rejected' => 0,
                    'rejectedItems' => [],
                    'rejectedItemsTruncated' => false,
                    'referenceId' => null,
                ];
            }
        };

        $config = new NetgsmConfig(
            defaultAccount: 'default',
            accounts: [
                'default' => new AccountConfig(name: 'default', defaultSender: 'MAIN'),
                'otp' => new AccountConfig(name: 'otp', defaultSender: 'OTP'),
            ],
        );
        $manager = new NetgsmManager($config, $httpClient, $this->createStub(TokenManagerInterface::class));
        $clock = new MockClock(new DateTimeImmutable('2026-10-01T12:00:00+03:00'));

        $smsHandler = new SendSmsMessageHandler($manager);
        $otpHandler = new SendOtpMessageHandler($manager, $clock);
        $tplHandler = new SendTemplateSmsMessageHandler($manager);

        $smsRes = $smsHandler(new SendSmsMessage(new SendSmsRequest([new SmsMessageItem('05321234567', 'Async SMS')])));
        $otpRes = $otpHandler(new SendOtpMessage(new SendOtpRequest('05321234567', 'Async OTP 1234'), account: 'otp', expiresAt: new DateTimeImmutable('2026-10-01T12:05:00+03:00')));
        $tplRes = $tplHandler(new SendTemplateSmsMessage(new SendTemplateRequest([new TemplateMessageItem(1, '05321234567', ['code' => 1234])])));

        self::assertSame('async-sms', $smsRes->jobId);
        self::assertSame('async-otp', $otpRes->jobId);
        self::assertSame('async-sms', $tplRes->jobId);
        self::assertSame(['default:/send', 'otp:/send/otp', 'default:/send/template'], $usedAccounts);

        // Permanent validation error -> UnrecoverableMessageHandlingException
        $mode = 'validation';
        $caughtUnrecoverable = false;
        try {
            $smsHandler(new SendSmsMessage(new SendSmsRequest([new SmsMessageItem('05321234567', 'Fail')])));
        } catch (UnrecoverableMessageHandlingException) {
            $caughtUnrecoverable = true;
        }
        self::assertTrue($caughtUnrecoverable);

        // Rate limit -> RecoverableMessageHandlingException on Symfony 8.1+ (bounded forceRetry=false + Retry-After), or original RateLimitException on Symfony 6.4–8.0 (so max_retries bounds retries)
        $supportsBoundedRecoverable = $this->supportsBoundedRecoverable();
        $mode = 'ratelimit';
        $caughtRecoverable = false;
        try {
            $smsHandler(new SendSmsMessage(new SendSmsRequest([new SmsMessageItem('05321234567', 'Retry')])));
        } catch (RecoverableMessageHandlingException $e) {
            $caughtRecoverable = $supportsBoundedRecoverable
                && $this->invokeRecoverableMethod($e, 'getRetryDelay') === 25000
                && $this->invokeRecoverableMethod($e, 'forceRetry') === false;
        } catch (RateLimitException $e) {
            $caughtRecoverable = !$supportsBoundedRecoverable && $e->retryAfter === 25;
        }
        self::assertTrue($caughtRecoverable);

        // Huge Retry-After (PHP_INT_MAX) must NOT overflow into float TypeError
        $mode = 'ratelimit_huge';
        $caughtHugeRecoverable = false;
        try {
            $smsHandler(new SendSmsMessage(new SendSmsRequest([new SmsMessageItem('05321234567', 'Retry huge')])));
        } catch (RecoverableMessageHandlingException $e) {
            $caughtHugeRecoverable = $supportsBoundedRecoverable && is_int($this->invokeRecoverableMethod($e, 'getRetryDelay'));
        } catch (RateLimitException) {
            $caughtHugeRecoverable = !$supportsBoundedRecoverable;
        }
        self::assertTrue($caughtHugeRecoverable);

        // Transient Auth API 502 -> retryable (never permanently dropped)
        $mode = 'auth_502';
        $caughtAuth502Recoverable = false;
        try {
            $smsHandler(new SendSmsMessage(new SendSmsRequest([new SmsMessageItem('05321234567', 'Retry auth')])));
        } catch (RecoverableMessageHandlingException) {
            $caughtAuth502Recoverable = $supportsBoundedRecoverable;
        } catch (AuthenticationException $e) {
            $caughtAuth502Recoverable = !$supportsBoundedRecoverable && $e->isRetryable();
        }
        self::assertTrue($caughtAuth502Recoverable);

        // Permanent Auth API 401 invalid_refresh_token -> UnrecoverableMessageHandlingException
        $mode = 'auth_401';
        $caughtAuth401Unrecoverable = false;
        try {
            $smsHandler(new SendSmsMessage(new SendSmsRequest([new SmsMessageItem('05321234567', 'Bad key')])));
        } catch (UnrecoverableMessageHandlingException) {
            $caughtAuth401Unrecoverable = true;
        }
        self::assertTrue($caughtAuth401Unrecoverable);

        // HTTP 503 SERVICE_UNAVAILABLE -> retryable preserving Retry-After (12,000ms) on Symfony 8.1+
        $mode = 'service_unavailable';
        $caught503Recoverable = false;
        try {
            $smsHandler(new SendSmsMessage(new SendSmsRequest([new SmsMessageItem('05321234567', 'Retry 503')])));
        } catch (RecoverableMessageHandlingException $e) {
            $caught503Recoverable = $supportsBoundedRecoverable
                && $this->invokeRecoverableMethod($e, 'getRetryDelay') === 12000
                && $this->invokeRecoverableMethod($e, 'forceRetry') === false;
        } catch (ApiException $e) {
            $caught503Recoverable = !$supportsBoundedRecoverable && $e->isRetryable();
        }
        self::assertTrue($caught503Recoverable);

        // HTTP 504 QUEUE_UNCONFIRMED (duplicate SMS risk), 429 account suspended, 404, 409, 422 INSUFFICIENT_CREDIT, and 500 -> Unrecoverable
        foreach (['queue_unconfirmed', 'ratelimit_suspended', 'not_found', 'conflict', 'insufficient_credit', 'internal_500'] as $unrecoverableMode) {
            $mode = $unrecoverableMode;
            $caughtNonRetryable = false;
            try {
                $smsHandler(new SendSmsMessage(new SendSmsRequest([new SmsMessageItem('05321234567', 'No retry')])));
            } catch (UnrecoverableMessageHandlingException) {
                $caughtNonRetryable = true;
            }
            self::assertTrue($caughtNonRetryable, 'Expected UnrecoverableMessageHandlingException for mode: ' . $unrecoverableMode);
        }

        // ApiException::isRetryable() & RateLimitException::isAccountSuspended()
        self::assertFalse((new ApiException('Queue unconfirmed', 504, ApiErrorCode::QUEUE_UNCONFIRMED))->isRetryable());
        self::assertTrue((new ApiException('Unavailable', 503, ApiErrorCode::SERVICE_UNAVAILABLE))->isRetryable());
        $suspended = new RateLimitException('Suspended', 429, ApiErrorCode::RATE_LIMITED, 'RATE_LIMITED', 'sending is suspended for this account');
        self::assertTrue($suspended->isAccountSuspended());
        self::assertFalse($suspended->isRetryable());

        // Expired OTP message is skipped with UnrecoverableMessageHandlingException
        $mode = 'ok';
        $this->expectException(UnrecoverableMessageHandlingException::class);
        $otpHandler(new SendOtpMessage(
            new SendOtpRequest('05321234567', 'Expired OTP'),
            account: 'otp',
            expiresAt: new DateTimeImmutable('2026-10-01T11:59:00+03:00'),
        ));
    }

    private function supportsBoundedRecoverable(): bool
    {
        $reflection = new ReflectionClass(RecoverableMessageHandlingException::class);

        return ($reflection->getConstructor()?->getNumberOfParameters() ?? 3) >= 5;
    }

    private function invokeRecoverableMethod(RecoverableMessageHandlingException $exception, string $method): mixed
    {
        return (new ReflectionClass($exception))->getMethod($method)->invoke($exception);
    }
}
