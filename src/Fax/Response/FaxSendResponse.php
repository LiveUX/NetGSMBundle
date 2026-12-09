<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax\Response;

/**
 * Result of Step-2 fax dispatch (`POST /fax/send` with `parametre=2`).
 */
final readonly class FaxSendResponse
{
    public function __construct(
        public string $jobId,
        public string $refId,
    ) {
    }
}
