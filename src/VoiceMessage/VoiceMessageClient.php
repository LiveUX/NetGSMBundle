<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage;

use DateTimeInterface;
use JsonException;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\NotFoundException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Http\LegacyHttpClientInterface;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Util\UploadFileValidator;
use LiveUX\NetgsmBundle\Util\XmlEscaper;
use LiveUX\NetgsmBundle\VoiceMessage\Enum\VoiceCallStatus;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartDynamicVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceKeyAction;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceReportQuery;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceAudioEntry;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceAudioUploadResponse;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceCancelResponse;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceReportEntry;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceStartResponse;

/**
 * Default implementation of {@see VoiceMessageClientInterface} targeting Netgsm's Voice Message API.
 */
final readonly class VoiceMessageClient implements VoiceMessageClientInterface
{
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

    public function startSimple(StartVoiceMessageRequest $request): VoiceStartResponse
    {
        $headerXml = $this->buildStartHeaderXml(
            hasKeys: $request->keys !== [],
            startAt: $request->startAt,
            stopAt: $request->stopAt,
            relationId: $request->relationId,
            webhookUrl: $request->webhookUrl,
            filter: $request->filter->value,
            ringTime: $request->ringTime,
        );

        $bodyParts = [];
        if ($request->audioId !== null) {
            $bodyParts[] = '<audioid>' . $this->xmlEscape($request->audioId) . '</audioid>';
        } else {
            $bodyParts[] = '<text>' . $this->xmlEscape((string) $request->text) . '</text>';
        }
        foreach ($request->numbers as $number) {
            $bodyParts[] = '<no>' . $this->xmlEscape($number) . '</no>';
        }
        if ($request->keys !== []) {
            $bodyParts[] = $this->buildKeysXml($request->keys);
        }

        $xml = "<?xml version='1.0' encoding='UTF-8'?><mainbody><header>{$headerXml}</header><body>" . implode('', $bodyParts) . '</body></mainbody>';
        $raw = trim($this->httpClient->postXml($this->account, 'voice', '/voicesms/send', $xml));

        return $this->parseStartResponse($raw);
    }

    public function startDynamic(StartDynamicVoiceMessageRequest $request): VoiceStartResponse
    {
        $headerXml = $this->buildStartHeaderXml(
            hasKeys: $request->keys !== [],
            startAt: $request->startAt,
            stopAt: $request->stopAt,
            relationId: $request->relationId,
            webhookUrl: $request->webhookUrl,
            filter: $request->filter->value,
            ringTime: $request->ringTime,
        );

        $scenarioParts = [];
        foreach ($request->steps as $step) {
            $inner = $step->audioId !== null
                ? '<audioid>' . $this->xmlEscape($step->audioId) . '</audioid>'
                : '<text>' . $this->xmlEscape((string) $step->text) . '</text>';
            $scenarioParts[] = sprintf('<series s="%d">%s</series>', $step->order, $inner);
        }

        $numbersXml = '';
        foreach ($request->numbers as $number) {
            $numbersXml .= '<no>' . $this->xmlEscape($number) . '</no>';
        }
        $scenarioParts[] = '<number>' . $numbersXml . '</number>';

        if ($request->keys !== []) {
            $scenarioParts[] = $this->buildKeysXml($request->keys);
        }

        $xml = "<?xml version='1.0' encoding='UTF-8'?><mainbody><header>{$headerXml}</header><body><voicemail><scenario>"
            . implode('', $scenarioParts)
            . '</scenario></voicemail></body></mainbody>';

        $raw = trim($this->httpClient->postXml($this->account, 'voice', '/voicesms/send', $xml));

        return $this->parseStartResponse($raw);
    }

    public function cancel(string $bulkId): VoiceCancelResponse
    {
        $trimmedBulkId = trim($bulkId);
        if ($trimmedBulkId === '') {
            throw new ConfigurationException('Voice message bulkId cannot be empty when cancelling.');
        }

        $raw = trim($this->httpClient->postQuery($this->account, 'voice', '/voicesms/edit', [
            'usercode' => (string) $this->account->username,
            'password' => (string) $this->account->password,
            'bulkid' => $trimmedBulkId,
        ]));

        $jsonResult = $this->tryParseCancelJson($raw, $trimmedBulkId);
        if ($jsonResult !== null) {
            return $jsonResult;
        }

        $this->throwForLegacyCode($raw, 'cancel voice message', [
            '30' => 'Invalid credentials, missing API permission, or IP restriction.',
            '40' => 'No scheduled voice message found for the given bulkId.',
            '70' => 'Invalid or missing request parameters.',
            '80' => 'Rate limit exceeded.',
            '100' => 'Netgsm voice system error.',
            '101' => 'Netgsm voice system error.',
        ]);

        if ($raw === '00' || $raw === '200' || str_starts_with($raw, '00 ')) {
            return new VoiceCancelResponse(200, $raw, $trimmedBulkId);
        }

        $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

        throw new ApiException(sprintf('Unexpected Netgsm Voice cancel response: "%s".', $safeRaw), 500, null, $safeRaw, $safeRaw);
    }

    public function uploadAudio(string $filePath, ?string $filename = null): VoiceAudioUploadResponse
    {
        $trimmedPath = UploadFileValidator::validate(
            filePath: $filePath,
            filename: $filename,
            allowedExtensions: ['wav'],
            maxBytes: 4_194_304,
            context: 'VoiceMessageClient::uploadAudio()',
        );

        $fileSpec = ['path' => $trimmedPath];
        if ($filename !== null && trim($filename) !== '') {
            $fileSpec['filename'] = trim($filename);
        }

        $raw = trim($this->httpClient->postMultipart(
            $this->account,
            'voice',
            '/voicesms/upload',
            [
                'username' => (string) $this->account->username,
                'password' => (string) $this->account->password,
            ],
            ['dosya' => $fileSpec],
        ));

        $this->throwForLegacyCode($raw, 'upload voice audio', [
            '10' => 'Audio file could not be stored on Netgsm servers.',
            '20' => 'Invalid file extension (only .wav files are permitted).',
            '30' => 'Invalid credentials, missing API permission, or IP restriction.',
            '40' => 'Audio file exceeds maximum size limit (4 MB).',
            '70' => 'Invalid or missing request parameters.',
            '80' => 'Rate limit exceeded.',
            '100' => 'Netgsm voice upload system error.',
            '101' => 'Netgsm voice upload system error.',
        ]);

        if (!$this->isValidLegacyNumericId($raw)) {
            $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

            throw new ApiException(sprintf('Unexpected Netgsm Voice audio upload response (expected numeric audioId): "%s".', $safeRaw), 500, null, $safeRaw, $safeRaw);
        }

        return new VoiceAudioUploadResponse($raw);
    }

    public function listAudioFiles(DateTimeInterface $startAt, DateTimeInterface $stopAt): array
    {
        if ($stopAt < $startAt) {
            throw new ConfigurationException('VoiceMessageClient::listAudioFiles() stopAt cannot be earlier than startAt.');
        }

        $xml = sprintf(
            "<?xml version='1.0' encoding='UTF-8'?><mainbody><header><usercode>%s</usercode><password>%s</password><startdate>%s</startdate><stopdate>%s</stopdate></header></mainbody>",
            $this->xmlEscape((string) $this->account->username),
            $this->xmlEscape((string) $this->account->password),
            DateTimeFormatter::formatTurkey($startAt, 'dmYHi'),
            DateTimeFormatter::formatTurkey($stopAt, 'dmYHi'),
        );

        $raw = trim($this->httpClient->postXml($this->account, 'voice', '/voicesms/uploadlist', $xml));
        if ($raw === '' || $raw === '40') {
            return [];
        }

        $this->throwForLegacyCode($raw, 'list voice audio files', [
            '30' => 'Invalid credentials, missing API permission, or IP restriction.',
            '50' => 'Invalid date format (expected ddMMyyyyHHmm).',
            '60' => 'Date range exceeds 30 days.',
            '70' => 'Invalid or missing request parameters.',
            '80' => 'Rate limit exceeded.',
            '100' => 'Netgsm voice audio list system error.',
            '101' => 'Netgsm voice audio list system error.',
        ]);

        $entries = [];
        foreach ($this->splitLegacyLines($raw) as $line) {
            $cols = array_map('trim', explode('|', $line));
            if (count($cols) < 5 || $cols[0] === '') {
                continue;
            }
            $duration = PayloadCaster::toNullableInt($cols[3]);
            if ($duration === null || $duration < 0) {
                continue;
            }
            $entries[] = new VoiceAudioEntry(
                audioId: $cols[0],
                senderPhone: $cols[1],
                uploadedAtRaw: $cols[2],
                durationSeconds: $duration,
                fileUrl: $cols[4],
            );
        }

        if ($entries === []) {
            $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

            throw new ApiException(sprintf('Unexpected Netgsm Voice audio list response: "%s".', $safeRaw), 500, null, $safeRaw, $safeRaw);
        }

        return $entries;
    }

    public function getReports(VoiceReportQuery $query): array
    {
        $params = $this->buildReportParams($query);
        $raw = trim($this->httpClient->postQuery($this->account, 'voice', '/voicesms/report', $params));
        if ($raw === '' || $raw === '60') {
            return [];
        }

        $this->throwForLegacyCode($raw, 'query voice reports', [
            '30' => 'Invalid credentials, missing API permission, or IP restriction.',
            '70' => 'Invalid or missing request parameters.',
            '80' => 'Rate limit exceeded (max 2 requests per minute).',
            '100' => 'Netgsm voice reporting system error.',
            '101' => 'Netgsm voice reporting system error.',
        ]);

        $singleBulkId = count($query->bulkIds) === 1 ? $query->bulkIds[0] : null;
        $entries = $this->parseReportLines($raw, $singleBulkId);
        if ($entries === []) {
            $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

            throw new ApiException(sprintf('Unexpected Netgsm Voice report response: "%s".', $safeRaw), 500, null, $safeRaw, $safeRaw);
        }

        return $entries;
    }

    private function tryParseCancelJson(string $raw, string $fallbackBulkId): ?VoiceCancelResponse
    {
        if (!str_starts_with($raw, '{')) {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $code = PayloadCaster::toNullableInt($decoded['code'] ?? null);

        $message = is_string($decoded['message'] ?? null)
            ? $decoded['message']
            : (is_string($decoded['error'] ?? null) ? $decoded['error'] : '');
        $returnedBulkId = PayloadCaster::toNullableString($decoded['bulkid'] ?? null, trim: true) ?? $fallbackBulkId;

        if ($code === 200 || $code === 0) {
            return new VoiceCancelResponse(code: $code === 0 ? 200 : $code, message: $message, bulkId: $returnedBulkId);
        }

        if ($code !== null) {
            $codeStr = (string) $code;
            $this->throwForLegacyCode($codeStr, 'cancel voice message', [
                '30' => 'Invalid credentials, missing API permission, or IP restriction.',
                '40' => 'No scheduled voice message found for the given bulkId.',
                '70' => 'Invalid or missing request parameters.',
                '80' => 'Rate limit exceeded.',
                '100' => 'Netgsm voice system error.',
                '101' => 'Netgsm voice system error.',
            ]);

            $safeDetail = SecretRedactor::scrubExcerpt($message !== '' ? $message : $raw, $this->account);

            throw new ApiException(sprintf('[VOICE:%s] Failed to cancel voice message: %s', $codeStr, $safeDetail), 400, null, $codeStr, $safeDetail);
        }

        $safeDetail = SecretRedactor::scrubExcerpt($message !== '' ? $message : $raw, $this->account);

        throw new ApiException(sprintf('Unexpected Netgsm Voice cancel JSON response: %s', $safeDetail), 500, null, null, $safeDetail);
    }

    /**
     * @return array<string, string|int>
     */
    private function buildReportParams(VoiceReportQuery $query): array
    {
        $params = [
            'usercode' => (string) $this->account->username,
            'password' => (string) $this->account->password,
        ];

        if ($query->bulkIds === []) {
            $params['type'] = 2;
            if ($query->startAt !== null) {
                $params['bastar'] = DateTimeFormatter::formatTurkey($query->startAt, 'dmYHi');
            }
            if ($query->stopAt !== null) {
                $params['bittar'] = DateTimeFormatter::formatTurkey($query->stopAt, 'dmYHi');
            }
        } elseif (count($query->bulkIds) === 1) {
            $params['type'] = 0;
            $params['bulkid'] = $query->bulkIds[0];
        } else {
            $params['type'] = 1;
            $params['version'] = 1;
            $params['bulkid'] = implode(',', $query->bulkIds);
        }

        if ($query->status !== null) {
            $params['status'] = $query->status->value;
        }
        if ($query->keyPressed !== null) {
            $params['tus'] = $query->keyPressed;
        }

        return $params;
    }

    /**
     * @return list<VoiceReportEntry>
     */
    private function parseReportLines(string $raw, ?string $singleBulkId = null): array
    {
        $entries = [];
        foreach ($this->splitLegacyLines($raw) as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            $entry = $this->parseReportLine($parts, $singleBulkId);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Parses a single whitespace-delimited Voice report row, supporting both full rows
     * (`bulkid number status [keyPressed]`) and Netgsm `type=0` single-bulkid rows that
     * omit `bulkid` (`number status [keyPressed]`).
     *
     * @param list<string> $parts
     */
    private function parseReportLine(array $parts, ?string $singleBulkId): ?VoiceReportEntry
    {
        $count = count($parts);

        if ($count === 2) {
            if ($parts[1] === '60' && ctype_digit($parts[0]) && ($singleBulkId === null || $parts[0] === $singleBulkId)) {
                return new VoiceReportEntry($parts[0], null, null, null, null, notFound: true);
            }

            if ($singleBulkId !== null && $parts[0] !== $singleBulkId && $this->isPhoneLikeToken($parts[0]) && ctype_digit($parts[1]) && strlen($parts[1]) <= 3) {
                return $this->buildReportEntry($singleBulkId, $parts[0], $parts[1], null);
            }

            return null;
        }

        if ($count === 3 && $singleBulkId !== null && $parts[0] !== $singleBulkId && $this->isPhoneLikeToken($parts[0]) && ctype_digit($parts[1]) && strlen($parts[1]) <= 3 && $this->isKeyPressedToken($parts[2])) {
            return $this->buildReportEntry($singleBulkId, $parts[0], $parts[1], $parts[2]);
        }

        if ($count < 3 || !ctype_digit($parts[2])) {
            return null;
        }

        return $this->buildReportEntry($parts[0], $parts[1], $parts[2], $parts[3] ?? null);
    }

    private function buildReportEntry(string $bulkId, string $number, string $rawStatusToken, ?string $rawKeyToken): ?VoiceReportEntry
    {
        $rawStatus = PayloadCaster::toNullableInt($rawStatusToken);
        if ($rawStatus === null) {
            return null;
        }

        $keyPressed = $rawKeyToken !== null && $rawKeyToken !== '-' ? $rawKeyToken : null;

        return new VoiceReportEntry(
            bulkId: $bulkId,
            number: $number,
            status: VoiceCallStatus::tryFrom($rawStatus),
            rawStatus: $rawStatus,
            keyPressed: $keyPressed,
        );
    }

    private function isValidLegacyNumericId(string $raw): bool
    {
        if (!ctype_digit($raw)) {
            return false;
        }

        $stripped = ltrim($raw, '0');
        if ($stripped === '') {
            return false;
        }

        return strlen($stripped) > 3 || (int) $stripped > 101;
    }

    private function isPhoneLikeToken(string $token): bool
    {
        $digits = ltrim($token, '+');

        return $digits !== '' && ctype_digit($digits) && strlen($digits) >= 7;
    }

    private function isKeyPressedToken(string $token): bool
    {
        return $token === '-'
            || $token === '-1'
            || $token === '10'
            || preg_match('/^[0-9*#]\z/', $token) === 1;
    }

    private function buildStartHeaderXml(
        bool $hasKeys,
        ?DateTimeInterface $startAt,
        ?DateTimeInterface $stopAt,
        ?string $relationId,
        ?string $webhookUrl,
        string $filter,
        ?int $ringTime,
    ): string {
        $parts = [
            '<usercode>' . $this->xmlEscape((string) $this->account->username) . '</usercode>',
            '<password>' . $this->xmlEscape((string) $this->account->password) . '</password>',
        ];

        if ($startAt !== null) {
            $parts[] = '<startdate>' . DateTimeFormatter::formatTurkey($startAt, 'dmY') . '</startdate>';
            $parts[] = '<starttime>' . DateTimeFormatter::formatTurkey($startAt, 'Hi') . '</starttime>';
        }
        if ($stopAt !== null) {
            $parts[] = '<stopdate>' . DateTimeFormatter::formatTurkey($stopAt, 'dmY') . '</stopdate>';
            $parts[] = '<stoptime>' . DateTimeFormatter::formatTurkey($stopAt, 'Hi') . '</stoptime>';
        }
        if ($hasKeys) {
            $parts[] = '<key>1</key>';
        }
        if ($relationId !== null && trim($relationId) !== '') {
            $parts[] = '<relationid>' . $this->xmlEscape(trim($relationId)) . '</relationid>';
        }
        if ($webhookUrl !== null && trim($webhookUrl) !== '') {
            $parts[] = '<url>' . $this->xmlEscape(trim($webhookUrl)) . '</url>';
        }
        if ($filter !== '0') {
            $parts[] = '<filter>' . $this->xmlEscape($filter) . '</filter>';
        }
        if ($ringTime !== null) {
            $parts[] = '<ringtime>' . max(10, min(30, $ringTime)) . '</ringtime>';
        }

        return implode('', $parts);
    }

    /**
     * @param list<VoiceKeyAction> $keys
     */
    private function buildKeysXml(array $keys): string
    {
        $details = [];
        foreach ($keys as $key) {
            $action = $key->audioId !== null
                ? '<audioid>' . $this->xmlEscape($key->audioId) . '</audioid>'
                : '<text>' . $this->xmlEscape((string) $key->text) . '</text>';
            $details[] = '<keydetail><keyinfo>' . $this->xmlEscape($key->keyInfo) . '</keyinfo>' . $action . '</keydetail>';
        }

        return '<keys>' . implode('', $details) . '</keys>';
    }

    private function parseStartResponse(string $raw): VoiceStartResponse
    {
        $parts = preg_split('/\s+/', $raw) ?: [];
        if (count($parts) >= 2 && in_array($parts[0], ['00', '01', '02'], true)) {
            return new VoiceStartResponse(
                code: $parts[0],
                bulkId: $parts[1],
                hasDateWarning: $parts[0] !== '00',
            );
        }

        $this->throwForLegacyCode($raw, 'start voice message', [
            '30' => 'Invalid credentials, missing API permission, or IP restriction.',
            '40' => 'Specified audio file does not exist.',
            '45' => 'No valid recipient phone number provided.',
            '70' => 'Invalid or missing request parameters.',
            '80' => 'Rate limit exceeded.',
            '100' => 'Netgsm voice system error.',
            '101' => 'Netgsm voice system error.',
        ]);

        $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

        throw new ApiException(sprintf('Unexpected Netgsm Voice Message response: "%s".', $safeRaw), 500, null, $safeRaw, $safeRaw);
    }

    /**
     * @param array<int|string, string> $knownCodes
     */
    private function throwForLegacyCode(string $raw, string $operation, array $knownCodes): void
    {
        if (!isset($knownCodes[$raw])) {
            return;
        }

        $message = sprintf('[VOICE:%s] Failed to %s: %s', $raw, $operation, $knownCodes[$raw]);

        if ($raw === '30') {
            throw new AuthenticationException($message, 401, null, $raw);
        }
        if ($raw === '80') {
            throw new RateLimitException($message, 429, null, $raw, $knownCodes[$raw]);
        }
        if ($raw === '40' && str_contains($operation, 'cancel')) {
            throw new NotFoundException($message, 404, null, $raw, $knownCodes[$raw]);
        }
        if (in_array($raw, ['20', '40', '45', '50', '60', '70'], true)) {
            throw new ValidationException($message, 400, null, $raw, $knownCodes[$raw]);
        }

        throw new ApiException($message, 500, null, $raw, $knownCodes[$raw]);
    }

    /**
     * @return list<string>
     */
    private function splitLegacyLines(string $raw): array
    {
        $normalized = preg_replace('/<br\s*\/?>/i', "\n", $raw) ?? $raw;
        $lines = preg_split('/\r?\n/', $normalized) ?: [];

        return array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));
    }

    private function xmlEscape(string $value): string
    {
        return XmlEscaper::escape($value);
    }
}
