<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Landline;

use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Landline\Enum\CallDirection;
use LiveUX\NetgsmBundle\Landline\Response\CallDetailResponse;
use LiveUX\NetgsmBundle\Landline\Response\VoicemailEntry;

/**
 * Strongly typed client for Netgsm Landline (Sabit Telefon) API endpoints
 * (`POST /voice/report` and `POST /voicesms/receive`).
 */
interface LandlineClientInterface
{
    public function getAccountName(): string;

    public function getAccountConfig(): AccountConfig;

    /**
     * Retrieves incoming, outgoing, missed, or all call records (`POST /voice/report`).
     */
    public function getCallDetails(
        ?DateTimeInterface $date = null,
        CallDirection $direction = CallDirection::ALL,
    ): CallDetailResponse;

    /**
     * Retrieves incoming voicemail recordings within a date window (max 24h span) (`POST /voicesms/receive`).
     *
     * @return list<VoicemailEntry>
     */
    public function getVoicemailMessages(
        DateTimeInterface $startAt,
        DateTimeInterface $stopAt,
    ): array;
}
