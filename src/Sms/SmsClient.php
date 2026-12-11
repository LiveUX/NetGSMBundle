<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\BalanceServiceGroup;
use LiveUX\NetgsmBundle\Enum\BalanceType;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Event\BeforeSmsSendEvent;
use LiveUX\NetgsmBundle\Event\SmsSendFailedEvent;
use LiveUX\NetgsmBundle\Event\SmsSentEvent;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClientInterface;
use LiveUX\NetgsmBundle\Sms\Request\BlacklistQuery;
use LiveUX\NetgsmBundle\Sms\Request\InboxQuery;
use LiveUX\NetgsmBundle\Sms\Request\MeasureLengthRequest;
use LiveUX\NetgsmBundle\Sms\Request\ReportQuery;
use LiveUX\NetgsmBundle\Sms\Request\SendDirectoryRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendTemplateRequest;
use LiveUX\NetgsmBundle\Sms\Request\SmsMessageItem;
use LiveUX\NetgsmBundle\Sms\Request\StatsQuery;
use LiveUX\NetgsmBundle\Sms\Request\TemplateListQuery;
use LiveUX\NetgsmBundle\Sms\Request\WebhookRegistrationRequest;
use LiveUX\NetgsmBundle\Sms\Response\BalanceListResponse;
use LiveUX\NetgsmBundle\Sms\Response\BalanceSummaryResponse;
use LiveUX\NetgsmBundle\Sms\Response\BlacklistAddResponse;
use LiveUX\NetgsmBundle\Sms\Response\BlacklistDeleteResponse;
use LiveUX\NetgsmBundle\Sms\Response\BlacklistResponse;
use LiveUX\NetgsmBundle\Sms\Response\CancelJobResponse;
use LiveUX\NetgsmBundle\Sms\Response\DefaultSenderResponse;
use LiveUX\NetgsmBundle\Sms\Response\InboxResponse;
use LiveUX\NetgsmBundle\Sms\Response\LengthResponse;
use LiveUX\NetgsmBundle\Sms\Response\ReportResponse;
use LiveUX\NetgsmBundle\Sms\Response\SendDirectoryResponse;
use LiveUX\NetgsmBundle\Sms\Response\SendersResponse;
use LiveUX\NetgsmBundle\Sms\Response\SendOtpResponse;
use LiveUX\NetgsmBundle\Sms\Response\SendSmsResponse;
use LiveUX\NetgsmBundle\Sms\Response\StatsResponse;
use LiveUX\NetgsmBundle\Sms\Response\TemplateListResponse;
use LiveUX\NetgsmBundle\Sms\Response\WebhookResponse;
use LiveUX\NetgsmBundle\Util\PhoneNumberNormalizer;
use SensitiveParameter;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Default implementation of {@see SmsClientInterface} covering every Netgsm SMS API v3 endpoint
 * with account defaults, lifecycle events, and strongly typed DTO hydration.
 */
final readonly class SmsClient implements SmsClientInterface
{
    public function __construct(
        private AccountConfig $account,
        private NetgsmHttpClientInterface $httpClient,
        private ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    public function getAccountName(): string
    {
        return $this->account->name;
    }

    public function getAccountConfig(): AccountConfig
    {
        return $this->account;
    }

    public function send(SendSmsRequest $request): SendSmsResponse
    {
        $payload = $request->toArray($this->account);

        /** @var SendSmsResponse $response */
        $response = $this->executeSendOperation(
            operation: 'send',
            path: '/send',
            request: $request,
            payload: $payload,
            headers: [],
            hydrator: static fn (array $data): SendSmsResponse => SendSmsResponse::fromArray($data),
        );

        return $response;
    }

    public function sendText(
        string $recipient,
        string $text,
        ?string $sender = null,
        ?SmsEncoding $encoding = null,
        ?IysFilter $iysFilter = null,
        ?string $referenceId = null,
    ): SendSmsResponse {
        return $this->send(new SendSmsRequest(
            messages: [new SmsMessageItem($recipient, $text)],
            sender: $sender,
            encoding: $encoding,
            iysFilter: $iysFilter,
            referenceId: $referenceId,
        ));
    }

    public function sendBulk(
        array $recipients,
        string $text,
        ?string $sender = null,
        ?SmsEncoding $encoding = null,
        ?IysFilter $iysFilter = null,
        ?string $referenceId = null,
    ): SendSmsResponse {
        $items = [];
        foreach ($recipients as $recipient) {
            /* @phpstan-ignore function.alreadyNarrowedType */
            if (!is_string($recipient)) {
                throw new ConfigurationException('SmsClient::sendBulk() recipients must contain only phone number strings.');
            }
            $items[] = new SmsMessageItem($recipient, $text);
        }

        return $this->send(new SendSmsRequest(
            messages: $items,
            sender: $sender,
            encoding: $encoding,
            iysFilter: $iysFilter,
            referenceId: $referenceId,
        ));
    }

    public function sendOtp(SendOtpRequest $request): SendOtpResponse
    {
        $payload = $request->toArray($this->account);
        $headers = $request->resolveHeaders($this->account);

        /** @var SendOtpResponse $response */
        $response = $this->executeSendOperation(
            operation: 'send_otp',
            path: '/send/otp',
            request: $request,
            payload: $payload,
            headers: $headers,
            hydrator: static fn (array $data): SendOtpResponse => SendOtpResponse::fromArray($data),
        );

        return $response;
    }

    public function sendOtpText(
        string $recipient,
        #[SensitiveParameter]
        string $text,
        ?string $sender = null,
        ?bool $enterprise = null,
    ): SendOtpResponse {
        return $this->sendOtp(new SendOtpRequest(
            recipient: $recipient,
            text: $text,
            sender: $sender,
            enterprise: $enterprise,
        ));
    }

    public function sendFromTemplate(SendTemplateRequest $request): SendSmsResponse
    {
        $payload = $request->toArray($this->account);

        /** @var SendSmsResponse $response */
        $response = $this->executeSendOperation(
            operation: 'send_template',
            path: '/send/template',
            request: $request,
            payload: $payload,
            headers: [],
            hydrator: static fn (array $data): SendSmsResponse => SendSmsResponse::fromArray($data),
        );

        return $response;
    }

    public function sendToDirectory(SendDirectoryRequest $request): SendDirectoryResponse
    {
        $payload = $request->toArray($this->account);

        /** @var SendDirectoryResponse $response */
        $response = $this->executeSendOperation(
            operation: 'send_directory',
            path: '/directory/send',
            request: $request,
            payload: $payload,
            headers: [],
            hydrator: static fn (array $data): SendDirectoryResponse => SendDirectoryResponse::fromArray($data),
        );

        return $response;
    }

    public function measureLength(
        MeasureLengthRequest|string $request,
        ?SmsEncoding $encoding = null,
        bool $alphanumericSender = true,
    ): LengthResponse {
        $dto = is_string($request)
            ? new MeasureLengthRequest($request, $encoding, $alphanumericSender)
            : $request;

        $data = $this->httpClient->request($this->account, 'POST', '/length', [], $dto->toArray($this->account));

        return LengthResponse::fromArray($data);
    }

    public function cancelJob(string $jobId): CancelJobResponse
    {
        $trimmed = trim($jobId);
        if ($trimmed === '' || strlen($trimmed) > 128 || preg_match('/[\s\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new ConfigurationException('Netgsm jobId must be a non-empty identifier (max 128 chars) without whitespace or control characters.');
        }

        $data = $this->httpClient->request($this->account, 'POST', '/cancel', [], ['jobId' => $trimmed]);

        return CancelJobResponse::fromArray($data);
    }

    public function getReports(?ReportQuery $query = null): ReportResponse
    {
        $params = ($query ?? new ReportQuery())->toQueryArray();
        $data = $this->httpClient->request($this->account, 'GET', '/report', $params);

        return ReportResponse::fromArray($data);
    }

    public function getStats(StatsQuery|string $query, ?string $month = null): StatsResponse
    {
        $dto = is_string($query) ? new StatsQuery($query, $month) : $query;
        $data = $this->httpClient->request($this->account, 'GET', '/stats', $dto->toQueryArray());

        return StatsResponse::fromArray($data);
    }

    public function getInbox(?InboxQuery $query = null): InboxResponse
    {
        $params = ($query ?? new InboxQuery())->toQueryArray();
        $data = $this->httpClient->request($this->account, 'GET', '/inbox', $params);

        return InboxResponse::fromArray($data);
    }

    public function getSenders(): SendersResponse
    {
        $data = $this->httpClient->request($this->account, 'GET', '/senders');

        return SendersResponse::fromArray($data);
    }

    public function getDefaultSender(): DefaultSenderResponse
    {
        $data = $this->httpClient->request($this->account, 'GET', '/senders/default');

        return DefaultSenderResponse::fromArray($data);
    }

    public function setDefaultSender(string $name): DefaultSenderResponse
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            throw new ConfigurationException('Default sender header name cannot be empty.');
        }

        $data = $this->httpClient->request($this->account, 'PUT', '/senders/default', [], ['name' => $trimmed]);

        return DefaultSenderResponse::fromArray($data);
    }

    public function getTemplates(?TemplateListQuery $query = null): TemplateListResponse
    {
        $params = ($query ?? new TemplateListQuery())->toQueryArray();
        $data = $this->httpClient->request($this->account, 'GET', '/templates', $params);

        return TemplateListResponse::fromArray($data);
    }

    public function getBlacklist(?BlacklistQuery $query = null): BlacklistResponse
    {
        $params = ($query ?? new BlacklistQuery())->toQueryArray();
        $data = $this->httpClient->request($this->account, 'GET', '/blacklist', $params);

        return BlacklistResponse::fromArray($data);
    }

    public function addToBlacklist(array $numbers): BlacklistAddResponse
    {
        $normalized = $this->normalizeBlacklistNumbers($numbers);
        $data = $this->httpClient->request($this->account, 'POST', '/blacklist', [], [
            'numbers' => $normalized,
        ]);

        return BlacklistAddResponse::fromArray($data);
    }

    public function removeFromBlacklist(array $numbers): BlacklistDeleteResponse
    {
        $normalized = $this->normalizeBlacklistNumbers($numbers);
        $data = $this->httpClient->request($this->account, 'DELETE', '/blacklist', [], [
            'numbers' => $normalized,
        ]);

        return BlacklistDeleteResponse::fromArray($data);
    }

    public function registerReportWebhook(
        #[SensitiveParameter]
        WebhookRegistrationRequest|string $request,
        #[SensitiveParameter]
        ?string $headers = null,
    ): WebhookResponse {
        $dto = is_string($request) ? new WebhookRegistrationRequest($request, $headers) : $request;
        $data = $this->httpClient->request($this->account, 'POST', '/webhooks/report', [], $dto->toArray());

        return WebhookResponse::fromArray($data);
    }

    public function deleteReportWebhook(): void
    {
        $this->httpClient->request($this->account, 'DELETE', '/webhooks/report');
    }

    public function registerInboxWebhook(
        #[SensitiveParameter]
        WebhookRegistrationRequest|string $request,
        #[SensitiveParameter]
        ?string $headers = null,
    ): WebhookResponse {
        $dto = is_string($request) ? new WebhookRegistrationRequest($request, $headers) : $request;
        $data = $this->httpClient->request($this->account, 'POST', '/webhooks/inbox', [], $dto->toArray());

        return WebhookResponse::fromArray($data);
    }

    public function deleteInboxWebhook(): void
    {
        $this->httpClient->request($this->account, 'DELETE', '/webhooks/inbox');
    }

    public function getBalance(
        BalanceType $type = BalanceType::ASSETS,
        ?BalanceServiceGroup $service = null,
    ): BalanceListResponse {
        if ($type === BalanceType::SUMMARY) {
            throw new ConfigurationException('BalanceType::SUMMARY (stip=2) returns a compact summary; call getBalanceSummary() instead of getBalance().');
        }

        $query = ['stip' => $type->value];
        if ($service !== null) {
            $query['service'] = $service->value;
        }

        $data = $this->httpClient->request($this->account, 'GET', '/balance', $query);

        return BalanceListResponse::fromArray($data);
    }

    public function getBalanceSummary(): BalanceSummaryResponse
    {
        $data = $this->httpClient->request($this->account, 'GET', '/balance', [
            'stip' => BalanceType::SUMMARY->value,
        ]);

        return BalanceSummaryResponse::fromArray($data);
    }

    /**
     * @param list<string> $numbers
     *
     * @return list<string>
     */
    private function normalizeBlacklistNumbers(array $numbers): array
    {
        if ($numbers === []) {
            throw new ConfigurationException('Blacklist operations require at least one phone number.');
        }
        if (count($numbers) > 100) {
            throw new ConfigurationException('Netgsm SMS API v3 accepts at most 100 numbers per blacklist request.');
        }

        $normalized = [];
        foreach ($numbers as $number) {
            /* @phpstan-ignore function.alreadyNarrowedType */
            if (!is_string($number)) {
                throw new ConfigurationException('Blacklist phone numbers must be strings.');
            }
            $normalized[] = PhoneNumberNormalizer::toBlacklistNumber($number);
        }

        return $normalized;
    }

    /**
     * @template TResponse of SendSmsResponse|SendOtpResponse|SendDirectoryResponse
     *
     * @param array<string, mixed>                      $payload
     * @param array<string, string>                     $headers
     * @param callable(array<string, mixed>): TResponse $hydrator
     *
     * @return TResponse
     */
    private function executeSendOperation(
        string $operation,
        string $path,
        object $request,
        array $payload,
        array $headers,
        callable $hydrator,
    ): object {
        if ($this->eventDispatcher !== null) {
            $beforeEvent = new BeforeSmsSendEvent($this->account->name, $this->account->sandbox, $operation, $request, $payload);
            $this->eventDispatcher->dispatch($beforeEvent);
            $payload = $beforeEvent->getPayload();
        }

        try {
            $data = $this->httpClient->request($this->account, 'POST', $path, [], $payload, $headers);
            $response = $hydrator($data);
        } catch (NetgsmExceptionInterface $exception) {
            $this->eventDispatcher?->dispatch(new SmsSendFailedEvent(
                account: $this->account->name,
                sandbox: $this->account->sandbox,
                operation: $operation,
                request: $request,
                exception: $exception,
            ));

            throw $exception;
        }

        $this->eventDispatcher?->dispatch(new SmsSentEvent(
            account: $this->account->name,
            sandbox: $this->account->sandbox,
            operation: $operation,
            jobId: $response->jobId,
            request: $request,
            response: $response,
        ));

        return $response;
    }
}
