<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched immediately before a send request (`send`, `sendOtp`, `sendFromTemplate`, `sendToDirectory`)
 * is transmitted to Netgsm SMS API v3.
 *
 * Listeners can inspect or mutate the outbound JSON payload (e.g. injecting a correlation `referenceId`
 * or `appName`) prior to HTTP execution.
 */
final class BeforeSmsSendEvent extends Event
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly string $account,
        public readonly bool $sandbox,
        public readonly string $operation,
        public readonly object $request,
        private array $payload,
    ) {
        VarDumperRedactor::register();
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function setPayload(array $payload): void
    {
        $this->payload = $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $safePayload = $this->payload;
        if ($this->operation === 'send_otp' && array_key_exists('text', $safePayload)) {
            $safePayload['text'] = '[REDACTED OTP]';
        }

        return [
            'account' => $this->account,
            'sandbox' => $this->sandbox,
            'operation' => $this->operation,
            'request' => $this->request,
            'payload' => $safePayload,
        ];
    }
}
