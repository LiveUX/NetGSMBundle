<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook;

use JsonException;
use LiveUX\NetgsmBundle\Exception\NetgsmException;
use LiveUX\NetgsmBundle\Webhook\Payload\DeliveryReportWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\InboundSmsWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\IysWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\VoiceMessageWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\WhatsAppWebhookPayload;

/**
 * Decodes and validates JSON payloads posted by Netgsm SMS, IYS, WhatsApp, and Voice Message webhooks.
 */
final class WebhookPayloadParser
{
    /**
     * @throws NetgsmException when the body is invalid JSON or misses the required `numbers` array
     */
    public function parseDeliveryReport(string $rawBody): DeliveryReportWebhookPayload
    {
        $decoded = $this->decodeObject($rawBody, 'delivery report');
        if (!isset($decoded['numbers']) || !is_array($decoded['numbers']) || !array_is_list($decoded['numbers'])) {
            throw new NetgsmException('Invalid Netgsm delivery report webhook payload: missing "numbers" list.');
        }

        foreach ($decoded['numbers'] as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new NetgsmException('Invalid Netgsm delivery report webhook payload: each item in "numbers" must be an object.');
            }
            foreach (['jobid', 'number', 'status', 'operator', 'msglen', 'errorCode', 'deliveredDate', 'referansID'] as $scalarField) {
                if (array_key_exists($scalarField, $entry) && $entry[$scalarField] !== null && !$this->isStringOrNumber($entry[$scalarField])) {
                    throw new NetgsmException(sprintf('Invalid Netgsm delivery report webhook payload: field "%s" must be a string or number.', $scalarField));
                }
            }
        }

        return DeliveryReportWebhookPayload::fromArray($decoded);
    }

    /**
     * Parses a Netgsm SMS v3 or legacy portal inbound SMS webhook payload.
     *
     * Per Netgsm SMS API v3, fields without values are sent as empty strings (`""`).
     *
     * @throws NetgsmException when the body is invalid JSON or misses required inbound SMS keys
     */
    public function parseInboundSms(string $rawBody, ?string $correlationId = null): InboundSmsWebhookPayload
    {
        $decoded = $this->decodeObject($rawBody, 'inbound SMS');
        foreach (['messageId', 'messageDateTime', 'sourceNumber', 'content', 'subscriberNumber'] as $requiredKey) {
            if (!array_key_exists($requiredKey, $decoded) || ($decoded[$requiredKey] !== null && !$this->isStringOrNumber($decoded[$requiredKey]))) {
                throw new NetgsmException(sprintf('Invalid Netgsm inbound SMS webhook payload: missing or invalid field "%s".', $requiredKey));
            }
        }

        return InboundSmsWebhookPayload::fromArray($decoded, $correlationId);
    }

    /**
     * @throws NetgsmException when the body is invalid JSON or misses `id`
     */
    public function parseWhatsApp(string $rawBody): WhatsAppWebhookPayload
    {
        $decoded = $this->decodeObject($rawBody, 'WhatsApp');
        if (!isset($decoded['id']) || !is_string($decoded['id']) || trim($decoded['id']) === '') {
            throw new NetgsmException('Invalid Netgsm WhatsApp webhook payload: missing "id" field.');
        }

        return WhatsAppWebhookPayload::fromArray($decoded);
    }

    /**
     * @throws NetgsmException when the body is invalid JSON or misses `bulkid`
     */
    public function parseVoiceMessage(string $rawBody): VoiceMessageWebhookPayload
    {
        $decoded = $this->decodeObject($rawBody, 'Voice Message');
        if (!array_key_exists('bulkid', $decoded) || !$this->isStringOrNumber($decoded['bulkid']) || trim((string) $decoded['bulkid']) === '') {
            throw new NetgsmException('Invalid Netgsm Voice Message webhook payload: missing or invalid "bulkid" field.');
        }

        foreach (['caller', 'callee', 'state', 'type', 'bilsec'] as $scalarField) {
            if (array_key_exists($scalarField, $decoded) && $decoded[$scalarField] !== null && !$this->isStringOrNumber($decoded[$scalarField])) {
                throw new NetgsmException(sprintf('Invalid Netgsm Voice Message webhook payload: field "%s" must be a string or number.', $scalarField));
            }
        }

        return VoiceMessageWebhookPayload::fromArray($decoded);
    }

    /**
     * Parses a Netgsm IYS webhook payload (top-level JSON array of consent result/change objects).
     *
     * @throws NetgsmException when the body is invalid JSON, empty, or not a non-empty list of objects
     */
    public function parseIys(string $rawBody): IysWebhookPayload
    {
        $items = $this->decodeNonEmptyObjectList($rawBody, 'IYS');
        foreach ($items as $entry) {
            $this->assertValidIysEntry($entry);
        }

        return IysWebhookPayload::fromList($items);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function assertValidIysEntry(array $entry): void
    {
        $scalarFields = [
            'iyscode', 'iysCode', 'brandcode', 'brandCode', 'submitid', 'submitId',
            'resultstatus', 'resultStatus', 'errcode', 'errCode', 'errmsg', 'errMsg',
            'creationdate', 'creationDate', 'user_refcode', 'userRefCode',
            'transactionid', 'transactionId', 'recipient', 'status', 'type', 'source',
            'consentDate', 'consentdate', 'recipientType', 'recipienttype',
            'retailerCode', 'retailercode',
        ];

        foreach ($scalarFields as $scalarField) {
            if (array_key_exists($scalarField, $entry) && $entry[$scalarField] !== null && !$this->isStringOrNumber($entry[$scalarField])) {
                throw new NetgsmException(sprintf('Invalid Netgsm IYS webhook payload: field "%s" must be a string or number.', $scalarField));
            }
        }

        foreach (['retailerAccess', 'retaileraccess'] as $accessField) {
            if (array_key_exists($accessField, $entry) && $entry[$accessField] !== null && !is_string($entry[$accessField]) && !is_array($entry[$accessField])) {
                throw new NetgsmException(sprintf('Invalid Netgsm IYS webhook payload: field "%s" must be a string or array.', $accessField));
            }
        }

        foreach (['recipient', 'submitid', 'submitId', 'transactionid', 'transactionId'] as $idKey) {
            if (isset($entry[$idKey]) && $this->isStringOrNumber($entry[$idKey]) && trim((string) $entry[$idKey]) !== '') {
                return;
            }
        }

        throw new NetgsmException('Invalid Netgsm IYS webhook payload: each item must contain at least one non-empty consent identifier field.');
    }

    /**
     * @phpstan-assert-if-true string|int|float $value
     */
    private function isStringOrNumber(mixed $value): bool
    {
        return is_string($value) || is_int($value) || is_float($value);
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

    /**
     * @return list<array<string, mixed>>
     */
    private function decodeNonEmptyObjectList(string $rawBody, string $label): array
    {
        $decoded = $this->decodeJson($rawBody, $label);
        if (!is_array($decoded) || $decoded === [] || !array_is_list($decoded)) {
            throw new NetgsmException(sprintf('Expected non-empty JSON array in Netgsm %s webhook payload.', $label));
        }

        $objects = [];
        foreach ($decoded as $item) {
            if (!is_array($item) || $item === [] || array_is_list($item)) {
                throw new NetgsmException(sprintf('Invalid Netgsm %s webhook payload: each array item must be a non-empty JSON object.', $label));
            }
            /** @var array<string, mixed> $item */
            $objects[] = $item;
        }

        return $objects;
    }

    private function decodeJson(string $rawBody, string $label): mixed
    {
        if (trim($rawBody) === '') {
            throw new NetgsmException(sprintf('Empty Netgsm %s webhook request body.', $label));
        }

        try {
            return json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new NetgsmException(sprintf('Malformed JSON in Netgsm %s webhook payload.', $label), 0, $e);
        }
    }
}
