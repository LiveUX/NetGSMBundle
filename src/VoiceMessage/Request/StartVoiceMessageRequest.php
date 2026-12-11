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
        #[SensitiveParameter]
        ?string $webhookUrl = null,
    ) {
        VarDumperRedactor::register();

        $normalizedText = $text !== null && trim($text) !== '' ? trim($text) : null;
        $normalizedAudioId = $audioId !== null && trim($audioId) !== '' ? trim($audioId) : null;

        if (($normalizedText === null) === ($normalizedAudioId === null)) {
            throw new ConfigurationException('StartVoiceMessageRequest requires exactly one of "text" or "audioId" (not both, and neither blank).');
        }

        if ($normalizedAudioId !== null && preg_match('/^[A-Za-z0-9._-]{1,64}\z/', $normalizedAudioId) !== 1) {
            throw new ConfigurationException('StartVoiceMessageRequest audioId must be a valid identifier (1-64 alphanumeric/._- characters).');
        }

        self::assertSafeRelationId($relationId, 'StartVoiceMessageRequest');

        if ($ringTime !== null && ($ringTime < 10 || $ringTime > 30)) {
            throw new ConfigurationException('StartVoiceMessageRequest ringTime must be between 10 and 30 seconds.');
        }

        $this->numbers = self::normalizeNumbers($numbers, 'StartVoiceMessageRequest');
        $this->text = $normalizedText;
        $this->audioId = $normalizedAudioId;
        $this->keys = self::normalizeKeys($keys, 'StartVoiceMessageRequest');
        $this->webhookUrl = $webhookUrl !== null && trim($webhookUrl) !== ''
            ? UrlValidator::assertPublicHttpUrl($webhookUrl, 'StartVoiceMessageRequest webhookUrl')
            : null;
        $this->startAt = $startAt !== null ? DateTimeFormatter::toTurkeyTime($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeFormatter::toTurkeyTime($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && ($this->stopAt < $this->startAt || $this->stopAt->format('YmdHi') < $this->startAt->format('YmdHi'))) {
            throw new ConfigurationException('StartVoiceMessageRequest stopAt cannot be earlier than startAt.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'numbers' => $this->numbers,
            'text' => $this->text,
            'audioId' => $this->audioId,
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
     * @param list<string> $numbers
     *
     * @return list<string>
     *
     * @internal
     */
    public static function normalizeNumbers(array $numbers, string $className): array
    {
        $normalized = [];
        foreach ($numbers as $number) {
            /* @phpstan-ignore function.alreadyNarrowedType */
            if (!is_string($number)) {
                throw new ConfigurationException(sprintf('%s numbers must contain only strings.', $className));
            }
            $trimmed = trim($number);
            if ($trimmed === '' || strlen($trimmed) > 32 || preg_match('/[\s\x00-\x1F\x7F]/', $trimmed) === 1) {
                throw new ConfigurationException(sprintf('%s numbers cannot be empty or contain whitespace/control characters.', $className));
            }
            $normalized[] = $trimmed;
        }
        if ($normalized === []) {
            throw new ConfigurationException(sprintf('%s requires at least one recipient phone number.', $className));
        }

        return $normalized;
    }

    /**
     * @param list<VoiceKeyAction> $keys
     *
     * @return list<VoiceKeyAction>
     *
     * @internal
     */
    public static function normalizeKeys(array $keys, string $className): array
    {
        $normalized = array_values($keys);
        $seen = [];
        foreach ($normalized as $keyAction) {
            if (!$keyAction instanceof VoiceKeyAction) {
                throw new ConfigurationException(sprintf('%s keys must contain only VoiceKeyAction instances.', $className));
            }
            if (isset($seen[$keyAction->keyInfo])) {
                throw new ConfigurationException(sprintf('%s contains duplicate DTMF key "%s".', $className, $keyAction->keyInfo));
            }
            $seen[$keyAction->keyInfo] = true;
        }

        return $normalized;
    }

    /**
     * @internal
     */
    public static function assertSafeRelationId(?string $relationId, string $className): void
    {
        if ($relationId === null) {
            return;
        }
        $trimmed = trim($relationId);
        if (strlen($trimmed) > 128 || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new ConfigurationException(sprintf('%s relationId cannot exceed 128 bytes or contain control characters.', $className));
        }
    }
}
