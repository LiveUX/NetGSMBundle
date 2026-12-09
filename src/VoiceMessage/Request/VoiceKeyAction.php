<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Follow-up TTS text or audio recording triggered when the callee presses a DTMF key (`<keydetail>`).
 */
final readonly class VoiceKeyAction
{
    public string $keyInfo;

    public ?string $text;

    public ?string $audioId;

    public function __construct(
        string $keyInfo,
        ?string $text = null,
        ?string $audioId = null,
    ) {
        $trimmedKeyInfo = trim($keyInfo);
        if (preg_match('/^[0-9*#]\z/', $trimmedKeyInfo) !== 1) {
            throw new ConfigurationException(sprintf('VoiceKeyAction keyInfo "%s" must be a single DTMF key (0-9, *, or #).', $keyInfo));
        }

        $normalizedText = $text !== null && trim($text) !== '' ? trim($text) : null;
        $normalizedAudioId = $audioId !== null && trim($audioId) !== '' ? trim($audioId) : null;

        if (($normalizedText === null) === ($normalizedAudioId === null)) {
            throw new ConfigurationException('VoiceKeyAction requires exactly one of "text" or "audioId" (not both, and neither blank).');
        }

        $this->keyInfo = $trimmedKeyInfo;
        $this->text = $normalizedText;
        $this->audioId = $normalizedAudioId;
    }
}
