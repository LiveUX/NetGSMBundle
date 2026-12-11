<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Util\UrlValidator;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use LiveUX\NetgsmBundle\VoiceMessage\Enum\VoiceIysFilter;
use SensitiveParameter;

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
        #[SensitiveParameter]
        ?string $webhookUrl = null,
    ) {
        VarDumperRedactor::register();

        if ($ringTime !== null && ($ringTime < 10 || $ringTime > 30)) {
            throw new ConfigurationException('StartDynamicVoiceMessageRequest ringTime must be between 10 and 30 seconds.');
        }

        StartVoiceMessageRequest::assertSafeRelationId($relationId, 'StartDynamicVoiceMessageRequest');

        $this->steps = self::normalizeSteps($steps);
        $this->numbers = StartVoiceMessageRequest::normalizeNumbers($numbers, 'StartDynamicVoiceMessageRequest');
        $this->keys = StartVoiceMessageRequest::normalizeKeys($keys, 'StartDynamicVoiceMessageRequest');
        $this->webhookUrl = $webhookUrl !== null && trim($webhookUrl) !== ''
            ? UrlValidator::assertPublicHttpUrl($webhookUrl, 'StartDynamicVoiceMessageRequest webhookUrl')
            : null;
        $this->startAt = $startAt !== null ? DateTimeFormatter::toTurkeyTime($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeFormatter::toTurkeyTime($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && ($this->stopAt < $this->startAt || $this->stopAt->format('YmdHi') < $this->startAt->format('YmdHi'))) {
            throw new ConfigurationException('StartDynamicVoiceMessageRequest stopAt cannot be earlier than startAt.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'steps' => $this->steps,
            'numbers' => $this->numbers,
            'keys' => $this->keys,
            'startAt' => $this->startAt,
            'stopAt' => $this->stopAt,
            'ringTime' => $this->ringTime,
            'filter' => $this->filter,
            'relationId' => $this->relationId,
            'webhookUrl' => $this->webhookUrl !== null ? SecretRedactor::redactUrlQuery($this->webhookUrl) : null,
        ];
    }

    /**
     * @param list<VoiceScenarioStep> $steps
     *
     * @return list<VoiceScenarioStep>
     */
    private static function normalizeSteps(array $steps): array
    {
        $normalized = array_values($steps);
        if ($normalized === []) {
            throw new ConfigurationException('StartDynamicVoiceMessageRequest requires at least one VoiceScenarioStep.');
        }

        $seenOrders = [];
        foreach ($normalized as $step) {
            if (!$step instanceof VoiceScenarioStep) {
                throw new ConfigurationException('StartDynamicVoiceMessageRequest steps must contain only VoiceScenarioStep instances.');
            }
            if (isset($seenOrders[$step->order])) {
                throw new ConfigurationException(sprintf('StartDynamicVoiceMessageRequest contains duplicate scenario step order %d.', $step->order));
            }
            $seenOrders[$step->order] = true;
        }

        usort($normalized, static fn (VoiceScenarioStep $a, VoiceScenarioStep $b): int => $a->order <=> $b->order);

        return $normalized;
    }
}
