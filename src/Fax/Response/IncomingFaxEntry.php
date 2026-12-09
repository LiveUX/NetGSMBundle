<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax\Response;

/**
 * Single incoming fax record returned by `POST /fax/receive`.
 */
final readonly class IncomingFaxEntry
{
    public function __construct(
        public string $senderPhone,
        public string $receivedAtRaw,
        public string $status,
        public string $fileUrl,
    ) {
    }
}
