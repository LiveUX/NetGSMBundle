<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Boolean action acknowledgment returned by `markAsRead`, `twoStepVerification`, template update/remove,
 * and business profile update/image endpoints.
 */
final readonly class WhatsAppActionResponse
{
    /**
     * @param array<string, mixed> $rawData
     */
    public function __construct(
        public bool $success,
        public array $rawData,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $nestedData = is_array($data['data'] ?? null) ? $data['data'] : [];
        $rawFlag = $nestedData['success'] ?? $data['success'] ?? $payload['success'] ?? $data['status'] ?? $payload['status'] ?? null;

        if (is_string($rawFlag) && in_array(strtolower(trim($rawFlag)), ['success', 'ok'], true)) {
            $success = true;
        } else {
            $success = PayloadCaster::toBool($rawFlag, false);
        }

        return new self(success: $success, rawData: $payload);
    }
}
