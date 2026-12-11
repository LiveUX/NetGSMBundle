<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Proxy;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\BalanceServiceGroup;
use LiveUX\NetgsmBundle\Enum\BalanceType;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Request\BlacklistQuery;
use LiveUX\NetgsmBundle\Sms\Request\InboxQuery;
use LiveUX\NetgsmBundle\Sms\Request\MeasureLengthRequest;
use LiveUX\NetgsmBundle\Sms\Request\ReportQuery;
use LiveUX\NetgsmBundle\Sms\Request\SendDirectoryRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendTemplateRequest;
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
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;
use SensitiveParameter;

/**
 * Dynamic default-account proxy for {@see SmsClientInterface}.
 *
 * Delegates every operation through {@see NetgsmManagerInterface::sms()} so autowired
 * services always pick up runtime database / Admin Panel credential changes without restarting
 * workers and never fail eagerly when the database has not been configured yet.
 */
final readonly class DefaultSmsClient implements SmsClientInterface
{
    public function __construct(
        private NetgsmManagerInterface $manager,
    ) {
    }

    public function getAccountName(): string
    {
        return $this->manager->sms()->getAccountName();
    }

    public function getAccountConfig(): AccountConfig
    {
        return $this->manager->sms()->getAccountConfig();
    }

    public function send(SendSmsRequest $request): SendSmsResponse
    {
        return $this->manager->sms()->send($request);
    }

    public function sendText(
        string $recipient,
        string $text,
        ?string $sender = null,
        ?SmsEncoding $encoding = null,
        ?IysFilter $iysFilter = null,
        ?string $referenceId = null,
    ): SendSmsResponse {
        return $this->manager->sms()->sendText($recipient, $text, $sender, $encoding, $iysFilter, $referenceId);
    }

    public function sendBulk(
        array $recipients,
        string $text,
        ?string $sender = null,
        ?SmsEncoding $encoding = null,
        ?IysFilter $iysFilter = null,
        ?string $referenceId = null,
    ): SendSmsResponse {
        return $this->manager->sms()->sendBulk($recipients, $text, $sender, $encoding, $iysFilter, $referenceId);
    }

    public function sendOtp(SendOtpRequest $request): SendOtpResponse
    {
        return $this->manager->sms()->sendOtp($request);
    }

    public function sendOtpText(
        string $recipient,
        #[SensitiveParameter]
        string $text,
        ?string $sender = null,
        ?bool $enterprise = null,
    ): SendOtpResponse {
        return $this->manager->sms()->sendOtpText($recipient, $text, $sender, $enterprise);
    }

    public function sendFromTemplate(SendTemplateRequest $request): SendSmsResponse
    {
        return $this->manager->sms()->sendFromTemplate($request);
    }

    public function sendToDirectory(SendDirectoryRequest $request): SendDirectoryResponse
    {
        return $this->manager->sms()->sendToDirectory($request);
    }

    public function measureLength(
        MeasureLengthRequest|string $request,
        ?SmsEncoding $encoding = null,
        bool $alphanumericSender = true,
    ): LengthResponse {
        return $this->manager->sms()->measureLength($request, $encoding, $alphanumericSender);
    }

    public function cancelJob(string $jobId): CancelJobResponse
    {
        return $this->manager->sms()->cancelJob($jobId);
    }

    public function getReports(?ReportQuery $query = null): ReportResponse
    {
        return $this->manager->sms()->getReports($query);
    }

    public function getStats(StatsQuery|string $query, ?string $month = null): StatsResponse
    {
        return $this->manager->sms()->getStats($query, $month);
    }

    public function getInbox(?InboxQuery $query = null): InboxResponse
    {
        return $this->manager->sms()->getInbox($query);
    }

    public function getSenders(): SendersResponse
    {
        return $this->manager->sms()->getSenders();
    }

    public function getDefaultSender(): DefaultSenderResponse
    {
        return $this->manager->sms()->getDefaultSender();
    }

    public function setDefaultSender(string $name): DefaultSenderResponse
    {
        return $this->manager->sms()->setDefaultSender($name);
    }

    public function getTemplates(?TemplateListQuery $query = null): TemplateListResponse
    {
        return $this->manager->sms()->getTemplates($query);
    }

    public function getBlacklist(?BlacklistQuery $query = null): BlacklistResponse
    {
        return $this->manager->sms()->getBlacklist($query);
    }

    public function addToBlacklist(array $numbers): BlacklistAddResponse
    {
        return $this->manager->sms()->addToBlacklist($numbers);
    }

    public function removeFromBlacklist(array $numbers): BlacklistDeleteResponse
    {
        return $this->manager->sms()->removeFromBlacklist($numbers);
    }

    public function registerReportWebhook(
        #[SensitiveParameter]
        WebhookRegistrationRequest|string $request,
        #[SensitiveParameter]
        ?string $headers = null,
    ): WebhookResponse {
        return $this->manager->sms()->registerReportWebhook($request, $headers);
    }

    public function deleteReportWebhook(): void
    {
        $this->manager->sms()->deleteReportWebhook();
    }

    public function registerInboxWebhook(
        #[SensitiveParameter]
        WebhookRegistrationRequest|string $request,
        #[SensitiveParameter]
        ?string $headers = null,
    ): WebhookResponse {
        return $this->manager->sms()->registerInboxWebhook($request, $headers);
    }

    public function deleteInboxWebhook(): void
    {
        $this->manager->sms()->deleteInboxWebhook();
    }

    public function getBalance(
        BalanceType $type = BalanceType::ASSETS,
        ?BalanceServiceGroup $service = null,
    ): BalanceListResponse {
        return $this->manager->sms()->getBalance($type, $service);
    }

    public function getBalanceSummary(): BalanceSummaryResponse
    {
        return $this->manager->sms()->getBalanceSummary();
    }
}
