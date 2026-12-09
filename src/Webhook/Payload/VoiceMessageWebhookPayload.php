<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook\Payload;

use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\VoiceMessage\Enum\VoiceCallStatus;

/**
 * Parsed Netgsm Voice Message status callback payload posted to the `url` configured in `POST /voicesms/send`.
 *
 * Note on `$pushButton`: Netgsm sends `null` when the callee hung up before the DTMF prompt,
 * `"-1"` when the callee stayed through the prompt without pressing any key before timeout
 * ({@see self::isKeyTimeout()}), and `"0"`..`"9"` / `"*"` / `"#"` when a DTMF key was pressed
 * ({@see self::hasKeyPress()}).
 */
final readonly class VoiceMessageWebhookPayload
{
    public const string KEY_TIMEOUT = '-1';

    /**
     * @param array<string, mixed> $rawData
     */
    public function __construct(
        public string $bulkId,
        public string $caller,
        public string $callee,
        public ?VoiceCallStatus $state,
        public int $rawState,
        public int $type,
        public ?string $name,
        public ?string $creationTime,
        public ?string $startTime,
        public ?string $answerTime,
        public ?string $hangupTime,
        public ?int $billableSeconds,
        public ?string $relationId,
        public ?string $pushButton,
        public ?string $surveyPushButtonDesc,
        public ?int $surveyTaskId,
        public ?string $recordLink,
        public array $rawData,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $parsedState = PayloadCaster::toNullableInt($data['state'] ?? null);
        $detail = is_array($data['detail'] ?? null) ? $data['detail'] : [];
        $rawPushButton = PayloadCaster::toNullableString($detail['push_button'] ?? null, trim: true);
        $pushButton = $rawPushButton !== null && $rawPushButton !== '-' ? $rawPushButton : null;

        return new self(
            bulkId: PayloadCaster::toString($data['bulkid'] ?? null),
            caller: PayloadCaster::toString($data['caller'] ?? null),
            callee: PayloadCaster::toString($data['callee'] ?? null),
            state: $parsedState !== null ? VoiceCallStatus::tryFrom($parsedState) : null,
            rawState: $parsedState ?? 0,
            type: PayloadCaster::toInt($data['type'] ?? null, 0),
            name: PayloadCaster::toNullableString($data['name'] ?? null),
            creationTime: PayloadCaster::toNullableString($data['creation_time'] ?? null),
            startTime: PayloadCaster::toNullableString($data['start_time'] ?? null),
            answerTime: PayloadCaster::toNullableString($data['answer_time'] ?? null),
            hangupTime: PayloadCaster::toNullableString($data['hangup_time'] ?? null),
            billableSeconds: PayloadCaster::toNullableInt($data['bilsec'] ?? null),
            relationId: PayloadCaster::toNullableString($data['relationid'] ?? null),
            pushButton: $pushButton,
            surveyPushButtonDesc: PayloadCaster::toNullableString($detail['survey_push_button_desc'] ?? null),
            surveyTaskId: PayloadCaster::toNullableInt($detail['survey_taskid'] ?? null),
            recordLink: PayloadCaster::toNullableString($detail['record_link'] ?? null),
            rawData: $data,
        );
    }

    /**
     * Returns true when an actual DTMF button (`"0"`..`"9"`, `"*"`, `"#"`) was pressed by the callee.
     */
    public function hasKeyPress(): bool
    {
        return $this->pushButton !== null && $this->pushButton !== self::KEY_TIMEOUT;
    }

    /**
     * Returns true when the callee listened to the interactive prompt without pressing a key (`push_button === -1`).
     */
    public function isKeyTimeout(): bool
    {
        return $this->pushButton === self::KEY_TIMEOUT;
    }
}
