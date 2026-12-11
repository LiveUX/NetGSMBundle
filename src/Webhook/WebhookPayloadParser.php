<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook;

use JsonException;
use LiveUX\NetgsmBundle\Exception\NetgsmException;
use LiveUX\NetgsmBundle\Webhook\Payload\DeliveryReportWebhookEntry;
use LiveUX\NetgsmBundle\Webhook\Payload\DeliveryReportWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\InboundSmsWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\IysWebhookEntry;
use LiveUX\NetgsmBundle\Webhook\Payload\IysWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\VoiceMessageWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\WhatsAppWebhookPayload;

/**
 * Decodes and validates JSON payloads posted by Netgsm SMS, IYS, WhatsApp, and Voice Message webhooks.
 */
final class WebhookPayloadParser
{
    public const int MAX_JSON_DEPTH = 32;
    public const int MAX_BATCH_ENTRIES = 10_000;
    private const int MAX_IDENTIFIER_BYTES = 512;

    /** @var list<string> */
    private const array DELIVERY_REPORT_SCALAR_FIELDS = [
        'jobid',
        'number',
        'status',
        'operator',
        'msglen',
        'errorCode',
        'deliveredDate',
        'referansID',
    ];

    /** @var list<string> */
    private const array WHATSAPP_SCALAR_FIELDS = [
        'status',
        'timestamp',
        'from',
        'to',
        'from_user_id',
        'recipient_id',
        'recipient_user_id',
        'type',
    ];

    /** @var array<string, true> */
    private const array IYS_SCALAR_FIELD_MAP = [
        'iyscode' => true,
        'iysCode' => true,
        'brandcode' => true,
        'brandCode' => true,
        'submitid' => true,
        'submitId' => true,
        'resultstatus' => true,
        'resultStatus' => true,
        'errcode' => true,
        'errCode' => true,
        'errmsg' => true,
        'errMsg' => true,
        'creationdate' => true,
        'creationDate' => true,
        'user_refcode' => true,
        'userRefCode' => true,
        'transactionid' => true,
        'transactionId' => true,
        'recipient' => true,
        'status' => true,
        'type' => true,
        'source' => true,
        'consentDate' => true,
        'consentdate' => true,
        'recipientType' => true,
        'recipienttype' => true,
        'retailerCode' => true,
        'retailercode' => true,
    ];

    /**
     * @throws NetgsmException when the body is invalid JSON, exceeds batch bounds, contains NUL bytes, or misses `numbers`
     */
    public function parseDeliveryReport(string $rawBody): DeliveryReportWebhookPayload
    {
        $decoded = $this->decodeObject($rawBody, 'delivery report');
        if (!isset($decoded['numbers']) || !is_array($decoded['numbers']) || !array_is_list($decoded['numbers'])) {
            throw new NetgsmException('Invalid Netgsm delivery report webhook payload: missing "numbers" list.');
        }

        if (count($decoded['numbers']) > self::MAX_BATCH_ENTRIES) {
            throw new NetgsmException(sprintf('Invalid Netgsm delivery report webhook payload: "numbers" exceeds maximum batch size (%d).', self::MAX_BATCH_ENTRIES));
        }

        $entries = [];
        foreach ($decoded['numbers'] as $idx => $entry) {
            unset($decoded['numbers'][$idx]);
            if (!is_array($entry) || array_is_list($entry)) {
                throw new NetgsmException('Invalid Netgsm delivery report webhook payload: each item in "numbers" must be an object.');
            }
            $this->assertValidDeliveryReportEntry($entry);
            /** @var array<string, mixed> $entry */
            $entries[] = DeliveryReportWebhookEntry::fromArray($entry);
        }

        return new DeliveryReportWebhookPayload(entries: $entries);
    }

    /**
     * Parses a Netgsm SMS v3 or legacy portal inbound SMS webhook payload.
     *
     * Per Netgsm SMS API v3, fields without values are sent as empty strings (`""`).
     *
     * @throws NetgsmException when the body is invalid JSON, contains NUL bytes, or misses required inbound SMS keys
     */
    public function parseInboundSms(string $rawBody, ?string $correlationId = null): InboundSmsWebhookPayload
    {
        $decoded = $this->decodeObject($rawBody, 'inbound SMS');
        foreach (['messageId', 'messageDateTime', 'sourceNumber', 'content', 'subscriberNumber'] as $requiredKey) {
            if (!array_key_exists($requiredKey, $decoded) || ($decoded[$requiredKey] !== null && !$this->isStringOrNumber($decoded[$requiredKey]))) {
                throw new NetgsmException(sprintf('Invalid Netgsm inbound SMS webhook payload: missing or invalid field "%s".', $requiredKey));
            }
            if (is_string($decoded[$requiredKey]) && str_contains($decoded[$requiredKey], "\0")) {
                throw new NetgsmException(sprintf('Invalid Netgsm inbound SMS webhook payload: "%s" must not contain NUL bytes.', $requiredKey));
            }
        }

        if (strlen((string) ($decoded['messageId'] ?? '')) > self::MAX_IDENTIFIER_BYTES) {
            throw new NetgsmException('Invalid Netgsm inbound SMS webhook payload: "messageId" exceeds maximum length.');
        }

        return InboundSmsWebhookPayload::fromArray($decoded, $correlationId);
    }

    /**
     * @throws NetgsmException when the body is invalid JSON, contains NUL bytes, or misses `id`
     */
    public function parseWhatsApp(string $rawBody): WhatsAppWebhookPayload
    {
        $decoded = $this->decodeObject($rawBody, 'WhatsApp');
        if (!isset($decoded['id']) || !$this->isStringOrNumber($decoded['id'])) {
            throw new NetgsmException('Invalid Netgsm WhatsApp webhook payload: missing "id" field.');
        }

        $idStr = trim((string) $decoded['id']);
        if ($idStr === '' || strlen($idStr) > self::MAX_IDENTIFIER_BYTES) {
            throw new NetgsmException('Invalid Netgsm WhatsApp webhook payload: missing or invalid "id" field.');
        }

        $this->assertNoNulBytesRecursive($decoded, 'WhatsApp');

        foreach (self::WHATSAPP_SCALAR_FIELDS as $scalarField) {
            if (isset($decoded[$scalarField]) && !$this->isStringOrNumber($decoded[$scalarField])) {
                throw new NetgsmException(sprintf('Invalid Netgsm WhatsApp webhook payload: field "%s" must be a string or number.', $scalarField));
            }
        }

        return WhatsAppWebhookPayload::fromArray($decoded);
    }

    /**
     * @throws NetgsmException when the body is invalid JSON, contains NUL bytes, or misses `bulkid`
     */
    public function parseVoiceMessage(string $rawBody): VoiceMessageWebhookPayload
    {
        $decoded = $this->decodeObject($rawBody, 'Voice Message');
        if (!isset($decoded['bulkid']) || !$this->isStringOrNumber($decoded['bulkid'])) {
            throw new NetgsmException('Invalid Netgsm Voice Message webhook payload: missing or invalid "bulkid" field.');
        }

        $bulkIdStr = trim((string) $decoded['bulkid']);
        if ($bulkIdStr === '' || strlen($bulkIdStr) > self::MAX_IDENTIFIER_BYTES) {
            throw new NetgsmException('Invalid Netgsm Voice Message webhook payload: missing or invalid "bulkid" field.');
        }

        $this->assertNoNulBytesRecursive($decoded, 'Voice Message');

        foreach (['caller', 'callee', 'state', 'type', 'bilsec'] as $scalarField) {
            if (isset($decoded[$scalarField]) && !$this->isStringOrNumber($decoded[$scalarField])) {
                throw new NetgsmException(sprintf('Invalid Netgsm Voice Message webhook payload: field "%s" must be a string or number.', $scalarField));
            }
        }

        return VoiceMessageWebhookPayload::fromArray($decoded);
    }

    /**
     * Parses a Netgsm IYS webhook payload (top-level JSON array of consent result/change objects) in a single pass.
     *
     * @throws NetgsmException when the body is invalid JSON, empty, exceeds batch bounds, contains NUL bytes, or is not a list of valid objects
     */
    public function parseIys(string $rawBody): IysWebhookPayload
    {
        $decoded = $this->decodeJson($rawBody, 'IYS');
        if (!is_array($decoded) || $decoded === [] || !array_is_list($decoded)) {
            throw new NetgsmException('Expected non-empty JSON array in Netgsm IYS webhook payload.');
        }

        if (count($decoded) > self::MAX_BATCH_ENTRIES) {
            throw new NetgsmException(sprintf('Invalid Netgsm IYS webhook payload: array exceeds maximum batch size (%d).', self::MAX_BATCH_ENTRIES));
        }

        $entries = [];
        foreach ($decoded as $idx => $item) {
            unset($decoded[$idx]);
            if (!is_array($item) || array_is_list($item)) {
                throw new NetgsmException('Invalid Netgsm IYS webhook payload: each array item must be a non-empty JSON object.');
            }
            /** @var array<string, mixed> $item */
            $this->assertValidIysEntry($item);
            $entries[] = IysWebhookEntry::fromArray($item);
        }

        return new IysWebhookPayload(entries: $entries);
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private function assertValidDeliveryReportEntry(array $entry): void
    {
        foreach (self::DELIVERY_REPORT_SCALAR_FIELDS as $scalarField) {
            if (!isset($entry[$scalarField])) {
                continue;
            }
            $val = $entry[$scalarField];
            if (!$this->isStringOrNumber($val)) {
                throw new NetgsmException(sprintf('Invalid Netgsm delivery report webhook payload: field "%s" must be a string or number.', $scalarField));
            }
            if (is_string($val) && str_contains($val, "\0")) {
                throw new NetgsmException(sprintf('Invalid Netgsm delivery report webhook payload: field "%s" must not contain NUL bytes.', $scalarField));
            }
        }

        foreach (['jobid', 'referansID'] as $idField) {
            if (isset($entry[$idField]) && strlen((string) $entry[$idField]) > self::MAX_IDENTIFIER_BYTES) {
                throw new NetgsmException(sprintf('Invalid Netgsm delivery report webhook payload: "%s" exceeds maximum length.', $idField));
            }
        }
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function assertValidIysEntry(array $entry): void
    {
        foreach ($entry as $key => $val) {
            if ($val === null) {
                continue;
            }
            if (is_string($val) && str_contains($val, "\0")) {
                throw new NetgsmException(sprintf('Invalid Netgsm IYS webhook payload: field "%s" must not contain NUL bytes.', $key));
            }
            if (isset(self::IYS_SCALAR_FIELD_MAP[$key]) && !$this->isStringOrNumber($val)) {
                throw new NetgsmException(sprintf('Invalid Netgsm IYS webhook payload: field "%s" must be a string or number.', $key));
            }
            if (($key === 'retailerAccess' || $key === 'retaileraccess') && !is_string($val) && !is_array($val)) {
                throw new NetgsmException(sprintf('Invalid Netgsm IYS webhook payload: field "%s" must be a string or array.', $key));
            }
        }

        $hasIdentifier = false;
        foreach (['recipient', 'submitid', 'submitId', 'transactionid', 'transactionId'] as $idKey) {
            if (isset($entry[$idKey]) && $this->isStringOrNumber($entry[$idKey])) {
                $idStr = trim((string) $entry[$idKey]);
                if (strlen($idStr) > self::MAX_IDENTIFIER_BYTES) {
                    throw new NetgsmException(sprintf('Invalid Netgsm IYS webhook payload: "%s" exceeds maximum length.', $idKey));
                }
                if ($idStr !== '') {
                    $hasIdentifier = true;
                }
            }
        }

        if (!$hasIdentifier) {
            throw new NetgsmException('Invalid Netgsm IYS webhook payload: each item must contain at least one non-empty consent identifier field.');
        }
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function assertNoNulBytesRecursive(array $node, string $label): void
    {
        foreach ($node as $key => $value) {
            if (is_string($key) && str_contains($key, "\0")) {
                throw new NetgsmException(sprintf('Invalid Netgsm %s webhook payload: JSON keys must not contain NUL bytes.', $label));
            }
            if (is_string($value)) {
                if (str_contains($value, "\0")) {
                    throw new NetgsmException(sprintf('Invalid Netgsm %s webhook payload: string values must not contain NUL bytes.', $label));
                }
            } elseif (is_array($value)) {
                $this->assertNoNulBytesRecursive($value, $label);
            }
        }
    }

    /**
     * @phpstan-assert-if-true string|int|float $value
     */
    private function isStringOrNumber(mixed $value): bool
    {
        return is_string($value) || is_int($value) || (is_float($value) && is_finite($value));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeObject(string $rawBody, string $label): array
    {
        $decoded = $this->decodeJson($rawBody, $label);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new NetgsmException(sprintf('Expected JSON object in Netgsm %s webhook payload.', $label));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function decodeJson(string $rawBody, string $label): mixed
    {
        if (trim($rawBody) === '') {
            throw new NetgsmException(sprintf('Empty Netgsm %s webhook request body.', $label));
        }

        try {
            return json_decode($rawBody, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new NetgsmException(sprintf('Malformed JSON in Netgsm %s webhook payload.', $label), 0, $e);
        }
    }
}
