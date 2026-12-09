<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Ordered audio or TTS segment inside a dynamic voice message scenario (`<series s="N">`).
 */
final readonly class VoiceScenarioStep
{
    public ?string $text;

    public ?string $audioId;

    public function __construct(
        public int $order,
        ?string $text = null,
        ?string $audioId = null,
    ) {
        if ($order < 1) {
            throw new ConfigurationException('VoiceScenarioStep order must be a positive integer (>= 1).');
        }
        $normalizedText = $text !== null && trim($text) !== '' ? trim($text) : null;
        $normalizedAudioId = $audioId !== null && trim($audioId) !== '' ? trim($audioId) : null;

        if (($normalizedText === null) === ($normalizedAudioId === null)) {
            throw new ConfigurationException('VoiceScenarioStep requires exactly one of "text" or "audioId" (not both, and neither blank).');
        }

        $this->text = $normalizedText;
        $this->audioId = $normalizedAudioId;
    }
}
