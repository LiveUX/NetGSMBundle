<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax\Response;

/**
 * Result of Step-1 fax document upload (`POST /fax/send` with `parametre=1`).
 */
final readonly class FaxUploadResponse
{
    public function __construct(
        public string $refId,
        public bool $uploaded = true,
    ) {
    }
}
