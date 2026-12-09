<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Proxy;

use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Landline\Enum\CallDirection;
use LiveUX\NetgsmBundle\Landline\LandlineClientInterface;
use LiveUX\NetgsmBundle\Landline\Response\CallDetailResponse;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;

/**
 * Dynamic default-account proxy for {@see LandlineClientInterface}.
 */
final readonly class DefaultLandlineClient implements LandlineClientInterface
{
    public function __construct(
        private NetgsmManagerInterface $manager,
    ) {
    }

    public function getAccountName(): string
    {
        return $this->manager->landline()->getAccountName();
    }

    public function getAccountConfig(): AccountConfig
    {
        return $this->manager->landline()->getAccountConfig();
    }

    public function getCallDetails(
        ?DateTimeInterface $date = null,
        CallDirection $direction = CallDirection::ALL,
    ): CallDetailResponse {
        return $this->manager->landline()->getCallDetails($date, $direction);
    }

    public function getVoicemailMessages(
        DateTimeInterface $startAt,
        DateTimeInterface $stopAt,
    ): array {
        return $this->manager->landline()->getVoicemailMessages($startAt, $stopAt);
    }
}
