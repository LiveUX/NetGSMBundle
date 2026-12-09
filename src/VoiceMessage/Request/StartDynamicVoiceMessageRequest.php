<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\VoiceMessage\Enum\VoiceIysFilter;

/**
 * Dynamic multi-step Voice Message scenario request (`POST /voicesms/send`) chaining ordered
 * TTS text and pre-uploaded audio clips (`<series>`).
 */
final readonly class StartDynamicVoiceMessageRequest
{
    /** @var list<VoiceScenarioStep> */
    public array $steps;

    /** @var list<string> */
    public array $numbers;

    /** @var list<VoiceKeyAction> */
    public array $keys;

    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    public ?string $webhookUrl;

    /**
     * @param list<VoiceScenarioStep> $steps   Ordered audio/text segments played sequentially
     * @param list<string>            $numbers Recipient phone numbers
     * @param list<VoiceKeyAction>    $keys    Optional DTMF key follow-up responses
     */
    public function __construct(
        array $steps,
        array $numbers,
        array $keys = [],
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        public ?int $ringTime = null,
        public VoiceIysFilter $filter = VoiceIysFilter::INFORMATIONAL,
        public ?string $relationId = null,
        ?string $webhookUrl = null,
    ) {
        $normalizedSteps = array_values($steps);
        if ($normalizedSteps === []) {
            throw new ConfigurationException('StartDynamicVoiceMessageRequest requires at least one VoiceScenarioStep.');
        }

        $seenOrders = [];
        foreach ($normalizedSteps as $step) {
            if (isset($seenOrders[$step->order])) {
                throw new ConfigurationException(sprintf('StartDynamicVoiceMessageRequest contains duplicate scenario step order %d.', $step->order));
            }
            $seenOrders[$step->order] = true;
        }

        if ($ringTime !== null && ($ringTime < 10 || $ringTime > 30)) {
            throw new ConfigurationException('StartDynamicVoiceMessageRequest ringTime must be between 10 and 30 seconds.');
        }

        $normalizedWebhookUrl = null;
        if ($webhookUrl !== null && trim($webhookUrl) !== '') {
            $trimmedUrl = trim($webhookUrl);
            $scheme = strtolower((string) parse_url($trimmedUrl, \PHP_URL_SCHEME));
            if (filter_var($trimmedUrl, \FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
                throw new ConfigurationException(sprintf('StartDynamicVoiceMessageRequest webhookUrl "%s" must be a valid http(s) URL.', $webhookUrl));
            }
            $normalizedWebhookUrl = $trimmedUrl;
        }

        $normalizedNumbers = [];
        foreach (array_values($numbers) as $number) {
            $trimmedNumber = trim($number);
            if ($trimmedNumber === '') {
                throw new ConfigurationException('StartDynamicVoiceMessageRequest numbers cannot contain empty values.');
            }
            $normalizedNumbers[] = $trimmedNumber;
        }
        if ($normalizedNumbers === []) {
            throw new ConfigurationException('StartDynamicVoiceMessageRequest requires at least one recipient phone number.');
        }

        $normalizedKeys = array_values($keys);
        $seenKeys = [];
        foreach ($normalizedKeys as $keyAction) {
            if (isset($seenKeys[$keyAction->keyInfo])) {
                throw new ConfigurationException(sprintf('StartDynamicVoiceMessageRequest contains duplicate DTMF key "%s".', $keyAction->keyInfo));
            }
            $seenKeys[$keyAction->keyInfo] = true;
        }

        $this->steps = $normalizedSteps;
        $this->numbers = $normalizedNumbers;
        $this->keys = $normalizedKeys;
        $this->webhookUrl = $normalizedWebhookUrl;
        $this->startAt = $startAt !== null ? DateTimeFormatter::toTurkeyTime($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeFormatter::toTurkeyTime($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('StartDynamicVoiceMessageRequest stopAt cannot be earlier than startAt.');
        }
    }
}
