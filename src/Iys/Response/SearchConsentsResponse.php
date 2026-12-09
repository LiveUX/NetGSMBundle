<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `GET /iys/v1/consents`.
 */
final readonly class SearchConsentsResponse
{
    /**
     * @param list<ConsentEntry> $consents
     */
    public function __construct(
        public bool $success,
        public int $errorCode,
        public string $message,
        public array $consents,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $entries = [];
        $rawData = $data['data'] ?? null;
        if (is_array($rawData)) {
            $isSingleRecord = !array_is_list($rawData) && (
                array_key_exists('recipient', $rawData)
                || array_key_exists('status', $rawData)
                || array_key_exists('errorCode', $rawData)
                || array_key_exists('queryStatus', $rawData)
            );
            if ($isSingleRecord) {
                $entries[] = ConsentEntry::fromArray($rawData);
            } else {
                foreach ($rawData as $row) {
                    if (is_array($row)) {
                        $entries[] = ConsentEntry::fromArray($row);
                    }
                }
            }
        }

        return new self(
            success: PayloadCaster::toBool($data['success'] ?? null, true),
            errorCode: PayloadCaster::toInt($data['errorCode'] ?? null),
            message: PayloadCaster::toString($data['message'] ?? null, 'success'),
            consents: $entries,
        );
    }
}
