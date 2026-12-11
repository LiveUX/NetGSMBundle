<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Landline;

use DateTimeInterface;
use JsonException;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Http\LegacyHttpClientInterface;
use LiveUX\NetgsmBundle\Landline\Enum\CallDirection;
use LiveUX\NetgsmBundle\Landline\Response\CallDetailEntry;
use LiveUX\NetgsmBundle\Landline\Response\CallDetailResponse;
use LiveUX\NetgsmBundle\Landline\Response\VoicemailEntry;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Util\XmlEscaper;
use SimpleXMLElement;

/**
 * Default implementation of {@see LandlineClientInterface} targeting Netgsm's Landline API.
 */
final readonly class LandlineClient implements LandlineClientInterface
{
    private const int MAX_XML_BYTES = 5_242_880; // 5 MB

    /** @var list<string> */
    private const array XML_ITEM_TAGS = ['entry', 'cdr', 'call', 'row'];

    public function __construct(
        private AccountConfig $account,
        private LegacyHttpClientInterface $httpClient,
    ) {
    }

    public function getAccountName(): string
    {
        return $this->account->name;
    }

    public function getAccountConfig(): AccountConfig
    {
        return $this->account;
    }

    public function getCallDetails(
        ?DateTimeInterface $date = null,
        CallDirection $direction = CallDirection::ALL,
    ): CallDetailResponse {
        $dateTag = $date !== null ? '<date>' . DateTimeFormatter::formatTurkey($date, 'dmYHi') . '</date>' : '<date></date>';
        $xml = sprintf(
            "<?xml version='1.0' encoding='UTF-8'?><mainbody><header><usercode>%s</usercode><password>%s</password>%s<direction>%d</direction><view>1</view></header></mainbody>",
            XmlEscaper::escape((string) $this->account->username),
            XmlEscaper::escape((string) $this->account->password),
            $dateTag,
            $direction->value,
        );

        $raw = trim($this->httpClient->postXml($this->account, 'landline', '/voice/report', $xml));
        if ($raw === '' || $raw === '40') {
            return new CallDetailResponse([], 0, 1, 100);
        }

        $this->throwForLandlineCode($raw, 'query call details');

        return $this->parseCallDetailResponse($raw);
    }

    public function getVoicemailMessages(
        DateTimeInterface $startAt,
        DateTimeInterface $stopAt,
    ): array {
        if ($stopAt < $startAt) {
            throw new ConfigurationException('LandlineClient::getVoicemailMessages() stopAt cannot be earlier than startAt.');
        }

        $xml = sprintf(
            "<?xml version='1.0' encoding='UTF-8'?><mainbody><header><usercode>%s</usercode><password>%s</password><startdate>%s</startdate><stopdate>%s</stopdate><view>1</view></header></mainbody>",
            XmlEscaper::escape((string) $this->account->username),
            XmlEscaper::escape((string) $this->account->password),
            DateTimeFormatter::formatTurkey($startAt, 'dmYHi'),
            DateTimeFormatter::formatTurkey($stopAt, 'dmYHi'),
        );

        $raw = trim($this->httpClient->postXml($this->account, 'landline', '/voicesms/receive', $xml));
        if ($raw === '' || $raw === '40') {
            return [];
        }

        $this->throwForLandlineCode($raw, 'query voicemail messages');

        return $this->parseVoicemailEntries($raw);
    }

    private function parseCallDetailResponse(string $raw): CallDetailResponse
    {
        if (str_starts_with($raw, '{') || str_starts_with($raw, '[')) {
            return $this->parseCallDetailJson($raw);
        }

        return $this->parseCallDetailXml($raw);
    }

    private function parseCallDetailJson(string $raw): CallDetailResponse
    {
        $decoded = $this->decodeJson($raw, 'query call details');
        $this->checkJsonErrorEnvelope($decoded, 'query call details');

        $rows = $this->extractRowsFromJson($decoded);
        $meta = $this->extractMetaFromJson($decoded);
        $entries = array_map(static fn (array $r): CallDetailEntry => CallDetailEntry::fromArray($r), $rows);

        return new CallDetailResponse(
            entries: $entries,
            totalRecord: $this->extractMetaInt($meta, 'totalRecord', count($entries)),
            currentPage: $this->extractMetaInt($meta, 'currentPage', 1),
            perPage: $this->extractMetaInt($meta, 'perPage', 100),
        );
    }

    private function parseCallDetailXml(string $raw): CallDetailResponse
    {
        $xml = $this->parseXmlSafely($raw, 'query call details');
        $main = $this->assertValidXmlEnvelope($xml, 'query call details');
        $entries = [];

        foreach ($this->iterateXmlItemNodes($main) as $node) {
            $entries[] = new CallDetailEntry(
                caller: $this->xmlChildString($node, 'caller'),
                called: $this->xmlChildString($node, 'called'),
                dateRaw: $this->xmlChildString($node, 'date'),
                duration: $this->xmlChildString($node, 'duration'),
                callStatus: $this->xmlChildString($node, 'call_status'),
            );
        }

        $meta = $this->findChildCaseInsensitive($main, 'meta');

        return new CallDetailResponse(
            entries: $entries,
            totalRecord: $this->extractXmlMetaInt($meta, 'totalrecord', count($entries)),
            currentPage: $this->extractXmlMetaInt($meta, 'currentpage', 1),
            perPage: $this->extractXmlMetaInt($meta, 'perpage', 100),
        );
    }

    private function extractXmlMetaInt(?SimpleXMLElement $meta, string $lowercaseField, int $default): int
    {
        if ($meta === null) {
            return $default;
        }

        $child = $this->findChildCaseInsensitive($meta, $lowercaseField);
        if ($child === null) {
            return $default;
        }

        $parsed = PayloadCaster::toNullableInt((string) $child);

        return $parsed !== null && $parsed >= 0 ? $parsed : $default;
    }

    /**
     * @return list<VoicemailEntry>
     */
    private function parseVoicemailEntries(string $raw): array
    {
        if (str_starts_with($raw, '{') || str_starts_with($raw, '[')) {
            $decoded = $this->decodeJson($raw, 'query voicemail messages');
            $this->checkJsonErrorEnvelope($decoded, 'query voicemail messages');
            $rows = $this->extractRowsFromJson($decoded);

            return array_map(static fn (array $r): VoicemailEntry => VoicemailEntry::fromArray($r), $rows);
        }

        $xml = $this->parseXmlSafely($raw, 'query voicemail messages');
        $main = $this->assertValidXmlEnvelope($xml, 'query voicemail messages');
        $entries = [];

        foreach ($this->iterateXmlItemNodes($main) as $node) {
            $entries[] = new VoicemailEntry(
                audioId: $this->xmlChildString($node, 'audioid'),
                sender: trim($this->xmlChildString($node, 'sender'), '"'),
                dateRaw: $this->xmlChildString($node, 'date'),
                durationSeconds: PayloadCaster::toInt($this->xmlChildString($node, 'duration', '0'), 0),
                fileUrl: $this->xmlChildString($node, 'file'),
            );
        }

        return $entries;
    }

    /**
     * @return iterable<SimpleXMLElement>
     */
    private function iterateXmlItemNodes(SimpleXMLElement $main): iterable
    {
        foreach ($main->children() as $childName => $child) {
            if (in_array(strtolower($childName), self::XML_ITEM_TAGS, true)) {
                yield $child;
            }
        }
    }

    private function hasXmlItemNodes(SimpleXMLElement $main): bool
    {
        foreach ($main->children() as $childName => $child) {
            if (in_array(strtolower($childName), self::XML_ITEM_TAGS, true)) {
                return true;
            }
        }

        return false;
    }

    private function xmlChildString(SimpleXMLElement $node, string $childName, string $default = ''): string
    {
        if (!isset($node->{$childName})) {
            return $default;
        }

        return (string) $node->{$childName};
    }

    private function assertValidXmlEnvelope(SimpleXMLElement $xml, string $operation): SimpleXMLElement
    {
        $main = $this->findChildCaseInsensitive($xml, 'main') ?? $xml;
        $this->checkXmlErrorNode($xml, $operation);
        if ($main !== $xml) {
            $this->checkXmlErrorNode($main, $operation);
        }

        $rootName = strtolower($xml->getName());
        $hasExpectedNode = $rootName === 'main'
            || $rootName === 'xml'
            || in_array($rootName, ['code', 'error', 'status'], true)
            || $main !== $xml
            || $this->hasXmlItemNodes($main)
            || $this->findChildCaseInsensitive($main, 'meta') !== null;

        if (!$hasExpectedNode) {
            throw new ApiException(sprintf('Unexpected Netgsm Landline XML response root "<%s>" during %s.', $xml->getName(), $operation), 500);
        }

        return $main;
    }

    private function checkXmlErrorNode(SimpleXMLElement $node, string $operation): void
    {
        $rawCode = $this->extractXmlErrorCode($node);
        if ($rawCode === null || in_array($rawCode, ['', '0', '00', '200', '40'], true)) {
            return;
        }

        $this->throwForLandlineCode($rawCode, $operation);

        $detail = $this->extractXmlErrorDetail($node);
        $safeCode = SecretRedactor::scrubExcerpt($rawCode, $this->account);

        throw new ApiException(sprintf('[LANDLINE:%s] Failed to %s%s', $safeCode, $operation, $detail !== null ? ': ' . $detail : '.'), 500, null, $safeCode, $detail ?? $safeCode);
    }

    private function extractXmlErrorCode(SimpleXMLElement $node): ?string
    {
        $nodeName = strtolower($node->getName());
        if ($node->count() === 0 && in_array($nodeName, ['code', 'error', 'status', 'xml', 'main'], true)) {
            $scalar = trim((string) $node);
            if ($scalar !== '') {
                return $scalar;
            }
        }

        $codeChild = $this->findChildCaseInsensitive($node, 'code') ?? $this->findChildCaseInsensitive($node, 'error');

        return $codeChild !== null ? trim((string) $codeChild) : null;
    }

    private function extractXmlErrorDetail(SimpleXMLElement $node): ?string
    {
        $msgChild = $this->findChildCaseInsensitive($node, 'message') ?? $this->findChildCaseInsensitive($node, 'description');
        if ($msgChild === null || trim((string) $msgChild) === '') {
            return null;
        }

        return SecretRedactor::scrubExcerpt((string) $msgChild, $this->account);
    }

    private function findChildCaseInsensitive(SimpleXMLElement $node, string $targetName): ?SimpleXMLElement
    {
        foreach ($node->children() as $childName => $child) {
            if (strtolower($childName) === $targetName) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @return array<string|int, mixed>
     */
    private function decodeJson(string $raw, string $operation): array
    {
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new TransportException(sprintf('Netgsm Landline API returned invalid JSON during %s.', $operation), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new TransportException(sprintf('Netgsm Landline API returned unexpected JSON payload type during %s.', $operation));
        }

        return $decoded;
    }

    /**
     * @param array<string|int, mixed> $decoded
     */
    private function checkJsonErrorEnvelope(array $decoded, string $operation): void
    {
        $mainBlock = is_array($decoded['main'] ?? null) ? $decoded['main'] : [];
        $errorBlock = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];

        $rawCode = $decoded['code']
            ?? $mainBlock['code']
            ?? $errorBlock['code']
            ?? (!is_array($decoded['error'] ?? null) ? ($decoded['error'] ?? null) : null);

        $detail = $this->extractJsonErrorDetail($decoded, $mainBlock, $errorBlock);
        $this->assertNoErrorCode($rawCode, $detail, $operation);

        $rawError = $decoded['error'] ?? null;
        if ($rawError === true || (is_array($rawError) && $rawError !== [] && $rawCode === null)) {
            throw new ApiException(sprintf('Netgsm Landline API failed to %s%s', $operation, $detail !== null ? ': ' . $detail : '.'), 500, null, null, $detail ?? $operation);
        }

        if ($this->hasFailedJsonStatusFlag($decoded)) {
            throw new ApiException(sprintf('Netgsm Landline API failed to %s%s', $operation, $detail !== null ? ': ' . $detail : '.'), 500, null, null, $detail ?? $operation);
        }
    }

    /**
     * @param array<string|int, mixed> $decoded
     * @param array<string|int, mixed> $mainBlock
     * @param array<string|int, mixed> $errorBlock
     */
    private function extractJsonErrorDetail(array $decoded, array $mainBlock, array $errorBlock): ?string
    {
        $rawDetail = PayloadCaster::toNullableString($decoded['message'] ?? null, trim: true)
            ?? PayloadCaster::toNullableString($decoded['description'] ?? null, trim: true)
            ?? PayloadCaster::toNullableString($errorBlock['message'] ?? null, trim: true)
            ?? PayloadCaster::toNullableString($mainBlock['message'] ?? null, trim: true);

        return $rawDetail !== null ? SecretRedactor::scrubExcerpt($rawDetail, $this->account) : null;
    }

    private function assertNoErrorCode(mixed $rawCode, ?string $detail, string $operation): void
    {
        if ($rawCode === null || $rawCode === false || (!is_string($rawCode) && !is_int($rawCode) && !(is_float($rawCode) && is_finite($rawCode)))) {
            return;
        }

        $codeStr = trim((string) $rawCode);
        if (in_array($codeStr, ['', '0', '00', '200', '40'], true)) {
            return;
        }

        $this->throwForLandlineCode($codeStr, $operation);
        $safeCode = SecretRedactor::scrubExcerpt($codeStr, $this->account);

        throw new ApiException(sprintf('[LANDLINE:%s] Failed to %s%s', $safeCode, $operation, $detail !== null ? ': ' . $detail : '.'), 500, null, $safeCode, $detail ?? $safeCode);
    }

    /**
     * @param array<string|int, mixed> $decoded
     */
    private function hasFailedJsonStatusFlag(array $decoded): bool
    {
        if (array_key_exists('status', $decoded)) {
            $rawStatus = $decoded['status'];
            if (!PayloadCaster::toBool($rawStatus, true) || (is_string($rawStatus) && in_array(strtolower(trim($rawStatus)), ['error', 'failed', 'fail'], true))) {
                return true;
            }
        }

        return array_key_exists('success', $decoded) && !PayloadCaster::toBool($decoded['success'], true);
    }

    /**
     * @param array<string|int, mixed> $decoded
     *
     * @return list<array<string, mixed>>
     */
    private function extractRowsFromJson(array $decoded): array
    {
        if (array_key_exists('entry', $decoded)) {
            $candidates = $decoded['entry'];
        } elseif (is_array($decoded['main'] ?? null) && array_key_exists('entry', $decoded['main'])) {
            $candidates = $decoded['main']['entry'];
        } elseif (array_key_exists('data', $decoded)) {
            $candidates = $decoded['data'];
        } elseif (array_is_list($decoded)) {
            $candidates = $decoded;
        } else {
            return [];
        }

        if (!is_array($candidates)) {
            return [];
        }

        if (!array_is_list($candidates) && (
            array_key_exists('caller', $candidates)
            || array_key_exists('called', $candidates)
            || array_key_exists('audioid', $candidates)
            || array_key_exists('file', $candidates)
        )) {
            /** @var array<string, mixed> $candidates */
            return [$candidates];
        }

        $rows = [];
        foreach ($candidates as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $rows[] = $item;
            }
        }

        return $rows;
    }

    /**
     * @param array<string|int, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    private function extractMetaFromJson(array $decoded): array
    {
        if (is_array($decoded['meta'] ?? null)) {
            /** @var array<string, mixed> $meta */
            $meta = $decoded['meta'];

            return $meta;
        }

        if (is_array($decoded['main'] ?? null) && is_array($decoded['main']['meta'] ?? null)) {
            /** @var array<string, mixed> $meta */
            $meta = $decoded['main']['meta'];

            return $meta;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function extractMetaInt(array $meta, string $key, int $default): int
    {
        $parsed = PayloadCaster::toNullableInt($meta[$key] ?? null);

        return $parsed !== null && $parsed >= 0 ? $parsed : $default;
    }

    private function parseXmlSafely(string $raw, string $operation): SimpleXMLElement
    {
        if (strlen($raw) > self::MAX_XML_BYTES) {
            throw new TransportException(sprintf('Netgsm Landline API XML response exceeded maximum allowed size (%d bytes) during %s.', self::MAX_XML_BYTES, $operation));
        }

        // Reject NUL bytes, UTF-16/UTF-32 BOMs, and invalid UTF-8 before regex DOCTYPE/ENTITY inspection to block multi-byte XML bomb bypasses.
        if (
            str_contains($raw, "\0")
            || str_starts_with($raw, "\xFE\xFF")
            || str_starts_with($raw, "\xFF\xFE")
            || !mb_check_encoding($raw, 'UTF-8')
        ) {
            throw new TransportException(sprintf('Netgsm Landline API XML response must be valid UTF-8 without NUL bytes during %s.', $operation));
        }

        // Reject non-UTF-8 XML encoding declarations (e.g. UTF-7 "+ADw-!DOCTYPE..." entity bomb bypasses).
        if (
            str_contains($raw, '<?')
            && preg_match('/<\?xml\b[^>]*\bencoding\s*=\s*(["\'])([^"\']*)\1/i', $raw, $encMatch) === 1
            && strtoupper(trim($encMatch[2])) !== 'UTF-8'
        ) {
            throw new TransportException(sprintf('Netgsm Landline API XML response declared unsupported encoding "%s" during %s.', SecretRedactor::sanitizeLogScalar($encMatch[2]) ?? '', $operation));
        }

        if (str_contains($raw, '<!') && preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $raw) === 1) {
            if (preg_match('/<!\s*DOCTYPE\s+html\b/i', $raw) === 1) {
                $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

                throw new ApiException(sprintf('Unexpected HTML response from Netgsm Landline API during %s: "%s".', $operation, $safeRaw), 500, null, null, $safeRaw);
            }

            throw new TransportException(sprintf('Netgsm Landline API XML response rejected due to forbidden DOCTYPE/ENTITY declaration during %s.', $operation));
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $element = simplexml_load_string($raw, SimpleXMLElement::class, \LIBXML_NONET | \LIBXML_NOCDATA);
            if (!$element instanceof SimpleXMLElement) {
                throw new TransportException(sprintf('Netgsm Landline API returned invalid XML during %s.', $operation));
            }
            if (\function_exists('dom_import_simplexml') && dom_import_simplexml($element)->ownerDocument?->doctype !== null) {
                throw new TransportException(sprintf('Netgsm Landline API XML response rejected due to DOM DOCTYPE node during %s.', $operation));
            }

            return $element;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function throwForLandlineCode(string $raw, string $operation): void
    {
        $map = [
            '30' => 'Invalid credentials, missing API permission, or IP restriction.',
            '50' => 'Invalid date format (expected ddMMyyyyHHmm).',
            '60' => 'Date range exceeds 24 hours.',
            '70' => 'Invalid or missing request parameters.',
            '80' => 'Rate limit exceeded (max 2 requests per minute).',
            '100' => 'System error or rate limit exceeded (max 2 requests per minute).',
            '101' => 'Rate limit exceeded (max 2 requests per minute).',
        ];

        if (!isset($map[$raw])) {
            return;
        }

        $message = sprintf('[LANDLINE:%s] Failed to %s: %s', $raw, $operation, $map[$raw]);

        if ($raw === '30') {
            throw new AuthenticationException($message, 401, null, $raw);
        }
        if (in_array($raw, ['80', '101'], true)) {
            throw new RateLimitException($message, 429, null, $raw, $map[$raw]);
        }
        if (in_array($raw, ['50', '60', '70'], true)) {
            throw new ValidationException($message, 400, null, $raw, $map[$raw]);
        }

        throw new ApiException($message, 500, null, $raw, $map[$raw]);
    }
}
