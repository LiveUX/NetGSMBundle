<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\BalanceServiceGroup;
use LiveUX\NetgsmBundle\Enum\BalanceType;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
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
use SensitiveParameter;

/**
 * Full-featured, strongly typed client for all 21 Netgsm SMS API v3 endpoints bound to a single account profile.
 */
interface SmsClientInterface
{
    public function getAccountName(): string;

    public function getAccountConfig(): AccountConfig;

    /**
     * Queues a single or bulk SMS job (`POST /send`).
     */
    public function send(SendSmsRequest $request): SendSmsResponse;

    /**
     * Convenience helper to send a single SMS message (`POST /send`).
     */
    public function sendText(
        string $recipient,
        string $text,
        ?string $sender = null,
        ?SmsEncoding $encoding = null,
        ?IysFilter $iysFilter = null,
        ?string $referenceId = null,
    ): SendSmsResponse;

    /**
     * Convenience helper to send the same message to multiple recipients (`POST /send`).
     *
     * @param list<string> $recipients
     */
    public function sendBulk(
        array $recipients,
        string $text,
        ?string $sender = null,
        ?SmsEncoding $encoding = null,
        ?IysFilter $iysFilter = null,
        ?string $referenceId = null,
    ): SendSmsResponse;

    /**
     * Sends a priority one-time password SMS via Netgsm's dedicated OTP channel (`POST /send/otp`).
     */
    public function sendOtp(SendOtpRequest $request): SendOtpResponse;

    /**
     * Convenience helper to send a single OTP SMS to a Turkish mobile recipient (`POST /send/otp`).
     */
    public function sendOtpText(
        string $recipient,
        #[SensitiveParameter]
        string $text,
        ?string $sender = null,
        ?bool $enterprise = null,
    ): SendOtpResponse;

    /**
     * Queues messages rendered from registered or public Netgsm templates (`POST /send/template`).
     */
    public function sendFromTemplate(SendTemplateRequest $request): SendSmsResponse;

    /**
     * Queues a single message targeting Netgsm directory groups and/or inline contacts (`POST /directory/send`).
     */
    public function sendToDirectory(SendDirectoryRequest $request): SendDirectoryResponse;

    /**
     * Computes exact Netgsm SMS segment count and remaining character budget (`POST /length`).
     */
    public function measureLength(
        MeasureLengthRequest|string $request,
        ?SmsEncoding $encoding = null,
        bool $alphanumericSender = true,
    ): LengthResponse;

    /**
     * Cancels a scheduled SMS job that has not yet been dispatched (`POST /cancel`).
     */
    public function cancelJob(string $jobId): CancelJobResponse;

    /**
     * Retrieves paginated delivery reports (`GET /report`).
     */
    public function getReports(?ReportQuery $query = null): ReportResponse;

    /**
     * Retrieves aggregated per-outcome delivery statistics for a job (`GET /stats`).
     */
    public function getStats(StatsQuery|string $query, ?string $month = null): StatsResponse;

    /**
     * Lists inbound SMS messages received by the account (`GET /inbox`).
     */
    public function getInbox(?InboxQuery $query = null): InboxResponse;

    /**
     * Lists all sender headers registered to the account (`GET /senders`).
     */
    public function getSenders(): SendersResponse;

    /**
     * Reads the account's current default sender header (`GET /senders/default`).
     */
    public function getDefaultSender(): DefaultSenderResponse;

    /**
     * Updates the account's default sender header (`PUT /senders/default`).
     */
    public function setDefaultSender(string $name): DefaultSenderResponse;

    /**
     * Lists account-owned and optionally public SMS templates (`GET /templates`).
     */
    public function getTemplates(?TemplateListQuery $query = null): TemplateListResponse;

    /**
     * Reads paginated blacklist numbers or checks a specific phone number (`GET /blacklist`).
     */
    public function getBlacklist(?BlacklistQuery $query = null): BlacklistResponse;

    /**
     * Adds up to 100 phone numbers to the account blacklist (`POST /blacklist`).
     *
     * @param list<string> $numbers
     */
    public function addToBlacklist(array $numbers): BlacklistAddResponse;

    /**
     * Removes up to 100 phone numbers from the account blacklist (`DELETE /blacklist`).
     *
     * @param list<string> $numbers
     */
    public function removeFromBlacklist(array $numbers): BlacklistDeleteResponse;

    /**
     * Registers the account's delivery report webhook callback URL (`POST /webhooks/report`).
     */
    public function registerReportWebhook(
        #[SensitiveParameter]
        WebhookRegistrationRequest|string $request,
        #[SensitiveParameter]
        ?string $headers = null,
    ): WebhookResponse;

    /**
     * Deletes the account's delivery report webhook registration (`DELETE /webhooks/report`).
     */
    public function deleteReportWebhook(): void;

    /**
     * Registers the account's inbound SMS webhook callback URL (`POST /webhooks/inbox`).
     */
    public function registerInboxWebhook(
        #[SensitiveParameter]
        WebhookRegistrationRequest|string $request,
        #[SensitiveParameter]
        ?string $headers = null,
    ): WebhookResponse;

    /**
     * Deletes the account's inbound SMS webhook registration (`DELETE /webhooks/inbox`).
     */
    public function deleteInboxWebhook(): void;

    /**
     * Queries remaining packages, campaigns, and optionally TRY credit (`GET /balance?stip=1|3`).
     */
    public function getBalance(
        BalanceType $type = BalanceType::ASSETS,
        ?BalanceServiceGroup $service = null,
    ): BalanceListResponse;

    /**
     * Queries the compact single-line account balance summary (`GET /balance?stip=2`).
     */
    public function getBalanceSummary(): BalanceSummaryResponse;
}
