<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\PhoneNumberNormalizer;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use SensitiveParameter;

/**
 * Request payload for `POST /send/otp` (priority single-recipient OTP delivery channel).
 *
 * Per Netgsm SMS API v3, OTP recipients must be Turkish mobile numbers in strict E.164
 * format (`+905XXXXXXXXX`). Set `$enterprise` to `true` (or enable `enterprise_otp` on the
 * account profile) only when Netgsm's enterprise OTP service is active on your account.
 */
final readonly class SendOtpRequest
{
    public string $recipient;

    public function __construct(
        string $recipient,
        #[SensitiveParameter]
        public string $text,
        public ?string $sender = null,
        public ?string $appName = null,
        public ?bool $enterprise = null,
        public bool $normalizeRecipient = true,
    ) {
        VarDumperRedactor::register();

        if (trim($text) === '') {
            throw new ConfigurationException('SendOtpRequest text cannot be empty.');
        }

        SendSmsRequest::assertOptionalFieldLimits(null, null, $appName, 'SendOtpRequest');

        if ($normalizeRecipient) {
            $this->recipient = PhoneNumberNormalizer::toOtpRecipient($recipient);
        } else {
            $trimmedRecipient = trim($recipient);
            if ($trimmedRecipient === '') {
                throw new ConfigurationException('SendOtpRequest recipient phone number cannot be empty.');
            }
            $this->recipient = $trimmedRecipient;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'recipient' => $this->recipient,
            'text' => '[REDACTED OTP]',
            'sender' => $this->sender,
            'appName' => $this->appName,
            'enterprise' => $this->enterprise,
            'normalizeRecipient' => $this->normalizeRecipient,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigurationException when no sender header is supplied or configured on the account
     */
    public function toArray(AccountConfig $account): array
    {
        $sender = PayloadCaster::toTrimmedStringOrNull($this->sender) ?? $account->defaultSender;
        if ($sender === null) {
            throw new ConfigurationException(sprintf('No sender header provided for POST /send/otp and account "%s" has no default_sender configured.', $account->name));
        }

        $payload = [
            'sender' => $sender,
            'text' => $this->text,
            'recipient' => $this->recipient,
        ];

        $appName = PayloadCaster::toTrimmedStringOrNull($this->appName) ?? $account->appName;
        if ($appName !== null) {
            $payload['appName'] = $appName;
        }

        return $payload;
    }

    /**
     * Resolves optional HTTP headers (specifically `x-client: enterprise` when enterprise OTP is active).
     *
     * @return array<string, string>
     */
    public function resolveHeaders(AccountConfig $account): array
    {
        $isEnterprise = $this->enterprise ?? $account->enterpriseOtp;

        return $isEnterprise ? ['x-client' => 'enterprise'] : [];
    }
}
