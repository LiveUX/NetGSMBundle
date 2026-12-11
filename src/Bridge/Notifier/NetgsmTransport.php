<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Notifier;

use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;
use LiveUX\NetgsmBundle\Sms\Request\SmsMessageItem;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;
use Symfony\Component\Notifier\Exception\UnsupportedMessageTypeException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Symfony Notifier transport backed by LiveUX NetgsmBundle's SMS API v3 client.
 *
 * When constructed with {@see NetgsmManagerInterface}, resolves the target account dynamically on
 * every dispatch so Admin Panel / database credential updates take effect immediately even in
 * long-running Messenger / FrankenPHP / Swoole workers.
 */
final class NetgsmTransport extends AbstractTransport
{
    protected const HOST = 'ext-api.netgsm.com.tr';

    public function __construct(
        private readonly NetgsmManagerInterface|SmsClientInterface $smsClient,
        private readonly ?string $sender = null,
        private readonly ?SmsEncoding $encoding = null,
        private readonly ?IysFilter $iysFilter = null,
        private readonly bool $defaultOtp = false,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        private readonly ?string $accountName = null,
        private readonly ?bool $defaultEnterpriseOtp = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        $accountName = $this->accountName;
        $defaultSender = null;
        $sandbox = false;

        try {
            $account = $this->resolveSmsClient()->getAccountConfig();
            $accountName = $account->name;
            $defaultSender = $account->defaultSender;
            $sandbox = $account->sandbox;
        } catch (Throwable) {
            // Never fail when formatting DSN if dynamic DB settings have not been populated or DB is unavailable.
        }

        $params = array_filter([
            'account' => $accountName,
            'sender' => $this->sender ?? $defaultSender,
            'sandbox' => $sandbox ? '1' : null,
            'otp' => $this->defaultOtp ? '1' : null,
            'enterprise_otp' => $this->defaultEnterpriseOtp === true ? '1' : null,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        $query = $params !== [] ? '?' . http_build_query($params, '', '&', \PHP_QUERY_RFC3986) : '';

        return sprintf('netgsm://%s%s', $this->getEndpoint(), $query);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof SmsMessage && ($message->getOptions() === null || $message->getOptions() instanceof NetgsmOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof SmsMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, SmsMessage::class, $message);
        }

        $options = $message->getOptions();
        if ($options !== null && !$options instanceof NetgsmOptions) {
            throw new UnsupportedMessageTypeException(__CLASS__, NetgsmOptions::class, $message);
        }

        $effectiveSender = $this->resolveSender($message, $options);
        $useOtp = $options !== null && $options->otp !== null ? $options->otp : $this->defaultOtp;

        try {
            $smsClient = $this->resolveSmsClient();
            $jobId = $useOtp
                ? $this->sendViaOtp($smsClient, $message, $effectiveSender, $options)
                : $this->sendViaStandardSms($smsClient, $message, $effectiveSender, $options);
        } catch (NetgsmExceptionInterface $e) {
            throw new NetgsmNotifierTransportException(sprintf('Unable to send Netgsm SMS: %s', $e->getMessage()), $e);
        }

        $sentMessage = new SentMessage($message, (string) $this);
        $sentMessage->setMessageId($jobId);

        return $sentMessage;
    }

    private function resolveSmsClient(): SmsClientInterface
    {
        if ($this->smsClient instanceof SmsClientInterface) {
            return $this->smsClient;
        }

        return $this->smsClient->sms($this->accountName);
    }

    private function resolveSender(SmsMessage $message, ?NetgsmOptions $options): ?string
    {
        if ($options !== null && $options->sender !== null && trim($options->sender) !== '') {
            return trim($options->sender);
        }

        $from = trim($message->getFrom());
        if ($from !== '') {
            return $from;
        }

        return $this->sender;
    }

    private function sendViaOtp(
        SmsClientInterface $smsClient,
        SmsMessage $message,
        ?string $sender,
        ?NetgsmOptions $options,
    ): string {
        $request = new SendOtpRequest(
            recipient: $message->getPhone(),
            text: $message->getSubject(),
            sender: $sender,
            appName: $options?->appName,
            enterprise: $options !== null && $options->enterpriseOtp !== null ? $options->enterpriseOtp : $this->defaultEnterpriseOtp,
        );

        return $smsClient->sendOtp($request)->jobId;
    }

    private function sendViaStandardSms(
        SmsClientInterface $smsClient,
        SmsMessage $message,
        ?string $sender,
        ?NetgsmOptions $options,
    ): string {
        $request = new SendSmsRequest(
            messages: [new SmsMessageItem($message->getPhone(), $message->getSubject())],
            sender: $sender,
            encoding: $options !== null && $options->encoding !== null ? $options->encoding : $this->encoding,
            iysFilter: $options !== null && $options->iysFilter !== null ? $options->iysFilter : $this->iysFilter,
            startAt: $options?->startAt,
            stopAt: $options?->stopAt,
            partnerCode: $options?->partnerCode,
            referenceId: $options?->referenceId,
            appName: $options?->appName,
        );

        return $smsClient->send($request)->jobId;
    }
}
