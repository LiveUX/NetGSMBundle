<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\VoiceMessage\Enum\VoiceIysFilter;

/**
 * Simple Voice Message request (`POST /voicesms/send`) using either TTS `$text` or uploaded `$audioId`,
 * with optional DTMF keypress actions (`$keys`), scheduling window, and callback webhook URL.
 */
final readonly class StartVoiceMessageRequest
{
    /** @var list<string> */
    public array $numbers;

    public ?string $text;

    public ?string $audioId;

    /** @var list<VoiceKeyAction> */
    public array $keys;

    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    public ?string $webhookUrl;

    /**
     * @param list<string>         $numbers One or more recipient phone numbers (e.g. `510xxxxxxx`)
     * @param list<VoiceKeyAction> $keys    Optional DTMF key follow-up responses
     */
    public function __construct(
        array $numbers,
        ?string $text = null,
        ?string $audioId = null,
        array $keys = [],
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        public ?int $ringTime = null,
        public VoiceIysFilter $filter = VoiceIysFilter::INFORMATIONAL,
        public ?string $relationId = null,
        ?string $webhookUrl = null,
    ) {
        $normalizedText = $text !== null && trim($text) !== '' ? trim($text) : null;
        $normalizedAudioId = $audioId !== null && trim($audioId) !== '' ? trim($audioId) : null;

        if (($normalizedText === null) === ($normalizedAudioId === null)) {
            throw new ConfigurationException('StartVoiceMessageRequest requires exactly one of "text" or "audioId" (not both, and neither blank).');
        }

        if ($ringTime !== null && ($ringTime < 10 || $ringTime > 30)) {
            throw new ConfigurationException('StartVoiceMessageRequest ringTime must be between 10 and 30 seconds.');
        }

        $normalizedWebhookUrl = null;
        if ($webhookUrl !== null && trim($webhookUrl) !== '') {
            $trimmedUrl = trim($webhookUrl);
            $scheme = strtolower((string) parse_url($trimmedUrl, \PHP_URL_SCHEME));
            if (filter_var($trimmedUrl, \FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
                throw new ConfigurationException(sprintf('StartVoiceMessageRequest webhookUrl "%s" must be a valid http(s) URL.', $webhookUrl));
            }
            $normalizedWebhookUrl = $trimmedUrl;
        }

        $normalizedNumbers = [];
        foreach (array_values($numbers) as $number) {
            $trimmedNumber = trim($number);
            if ($trimmedNumber === '') {
                throw new ConfigurationException('StartVoiceMessageRequest numbers cannot contain empty values.');
            }
            $normalizedNumbers[] = $trimmedNumber;
        }
        if ($normalizedNumbers === []) {
            throw new ConfigurationException('StartVoiceMessageRequest requires at least one recipient phone number.');
        }

        $normalizedKeys = array_values($keys);
        $seenKeys = [];
        foreach ($normalizedKeys as $keyAction) {
            if (isset($seenKeys[$keyAction->keyInfo])) {
                throw new ConfigurationException(sprintf('StartVoiceMessageRequest contains duplicate DTMF key "%s".', $keyAction->keyInfo));
            }
            $seenKeys[$keyAction->keyInfo] = true;
        }

        $this->numbers = $normalizedNumbers;
        $this->text = $normalizedText;
        $this->audioId = $normalizedAudioId;
        $this->keys = $normalizedKeys;
        $this->webhookUrl = $normalizedWebhookUrl;
        $this->startAt = $startAt !== null ? DateTimeFormatter::toTurkeyTime($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeFormatter::toTurkeyTime($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('StartVoiceMessageRequest stopAt cannot be earlier than startAt.');
        }
    }
}
