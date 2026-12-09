<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax;

use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\InsufficientCreditException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Fax\Enum\FaxStatus;
use LiveUX\NetgsmBundle\Fax\Request\FaxReportQuery;
use LiveUX\NetgsmBundle\Fax\Request\SendFaxRequest;
use LiveUX\NetgsmBundle\Fax\Response\FaxReportEntry;
use LiveUX\NetgsmBundle\Fax\Response\FaxSendResponse;
use LiveUX\NetgsmBundle\Fax\Response\FaxUploadResponse;
use LiveUX\NetgsmBundle\Fax\Response\IncomingFaxEntry;
use LiveUX\NetgsmBundle\Http\LegacyHttpClientInterface;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Util\UploadFileValidator;
use LiveUX\NetgsmBundle\Util\XmlEscaper;

/**
 * Default implementation of {@see FaxClientInterface} targeting Netgsm's Fax API.
 */
final readonly class FaxClient implements FaxClientInterface
{
    /** @var list<string> */
    private const array ALLOWED_EXTENSIONS = ['jpeg', 'jpg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx'];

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

    public function uploadFile(string $filePath, ?string $refId = null, ?string $filename = null): FaxUploadResponse
    {
        $trimmedPath = UploadFileValidator::validate(
            filePath: $filePath,
            filename: $filename,
            allowedExtensions: self::ALLOWED_EXTENSIONS,
            maxBytes: 8_388_608,
            context: 'FaxClient::uploadFile()',
        );

        $resolvedRefId = $refId !== null && trim($refId) !== '' ? trim($refId) : (string) random_int(100000000, 999999999);
        $fileSpec = ['path' => $trimmedPath];
        if ($filename !== null && trim($filename) !== '') {
            $fileSpec['filename'] = trim($filename);
        }

        $raw = trim($this->httpClient->postMultipart(
            $this->account,
            'fax',
            '/fax/send',
            [
                'username' => (string) $this->account->username,
                'password' => (string) $this->account->password,
                'refid' => $resolvedRefId,
                'parametre' => '1',
            ],
            ['dosya' => $fileSpec],
        ));

        if ($raw === '0') {
            return new FaxUploadResponse($resolvedRefId, true);
        }

        $this->throwForFaxErrorCode($raw, 'upload fax document');

        $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

        throw new ApiException(sprintf('Unexpected Netgsm Fax upload response: "%s".', $safeRaw), 500, null, $safeRaw, $safeRaw);
    }

    public function send(SendFaxRequest $request): FaxSendResponse
    {
        $fields = [
            'username' => (string) $this->account->username,
            'password' => (string) $this->account->password,
            'refid' => $request->refId,
            'telefon' => implode(',', $request->recipients),
            'parametre' => '2',
        ];

        if ($request->startAt !== null && $request->stopAt !== null) {
            $fields['startdate'] = DateTimeFormatter::formatTurkey($request->startAt, 'dmYHi');
            $fields['stopdate'] = DateTimeFormatter::formatTurkey($request->stopAt, 'dmYHi');
        }

        $raw = trim($this->httpClient->postMultipart($this->account, 'fax', '/fax/send', $fields));
        $this->throwForFaxErrorCode($raw, 'send fax');

        if (!$this->isValidLegacyNumericId($raw)) {
            $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

            throw new ApiException(sprintf('Unexpected Netgsm Fax send response (expected numeric jobId): "%s".', $safeRaw), 500, null, $safeRaw, $safeRaw);
        }

        return new FaxSendResponse(jobId: $raw, refId: $request->refId);
    }

    public function uploadAndSend(
        string $filePath,
        array $recipients,
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        ?string $filename = null,
    ): FaxSendResponse {
        $refId = (string) random_int(100000000, 999999999);
        $request = new SendFaxRequest($refId, $recipients, $startAt, $stopAt);
        $this->uploadFile($filePath, $refId, $filename);

        return $this->send($request);
    }

    public function getIncomingFaxes(DateTimeInterface $startAt, DateTimeInterface $stopAt): array
    {
        if ($stopAt < $startAt) {
            throw new ConfigurationException('FaxClient::getIncomingFaxes() stopAt cannot be earlier than startAt.');
        }

        $xml = sprintf(
            '<?xml version="1.0" encoding="UTF-8"?><mainbody><header><company>Netgsm</company><usercode>%s</usercode><password>%s</password><startdate>%s</startdate><stopdate>%s</stopdate><type>1</type></header></mainbody>',
            XmlEscaper::escape((string) $this->account->username),
            XmlEscaper::escape((string) $this->account->password),
            DateTimeFormatter::formatTurkey($startAt, 'dmYHi'),
            DateTimeFormatter::formatTurkey($stopAt, 'dmYHi'),
        );

        $raw = trim($this->httpClient->postXml($this->account, 'fax', '/fax/receive', $xml));
        if ($raw === '' || $raw === '40') {
            return [];
        }

        $this->throwForFaxQueryErrorCode($raw, 'list incoming faxes');

        $entries = [];
        foreach ($this->splitLines($raw) as $line) {
            $cols = array_map('trim', explode('|', $line));
            if (count($cols) < 4) {
                continue;
            }
            $hasBlankMiddleCol = count($cols) >= 5 && $cols[2] === '';
            $status = $hasBlankMiddleCol ? $cols[3] : $cols[2];
            $fileUrl = $hasBlankMiddleCol ? $cols[4] : $cols[3];
            if ($status === '' || ($cols[1] === '' && $fileUrl === '')) {
                continue;
            }
            $entries[] = new IncomingFaxEntry($cols[0], $cols[1], $status, $fileUrl);
        }

        if ($entries === []) {
            $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

            throw new ApiException(sprintf('Unexpected Netgsm incoming fax response: "%s".', $safeRaw), 500, null, $safeRaw, $safeRaw);
        }

        return $entries;
    }

    public function getReports(FaxReportQuery $query): array
    {
        $params = [
            'usercode' => (string) $this->account->username,
            'password' => (string) $this->account->password,
        ];

        if ($query->bulkIds === []) {
            $params['type'] = 2;
            if ($query->startAt !== null) {
                $params['bastar'] = DateTimeFormatter::formatTurkey($query->startAt, 'dmY');
            }
            if ($query->stopAt !== null) {
                $params['bittar'] = DateTimeFormatter::formatTurkey($query->stopAt, 'dmY');
            }
        } elseif (count($query->bulkIds) === 1) {
            $params['type'] = 0;
            $params['bulkid'] = $query->bulkIds[0];
        } else {
            $params['type'] = 1;
            $params['bulkid'] = implode(',', $query->bulkIds);
        }

        if ($query->status !== null) {
            $params['status'] = $query->status->value;
        }

        $raw = trim($this->httpClient->postQuery($this->account, 'fax', '/fax/report', $params));
        if ($raw === '' || $raw === '60') {
            return [];
        }

        $this->throwForFaxQueryErrorCode($raw, 'query fax reports');

        $singleBulkId = count($query->bulkIds) === 1 ? $query->bulkIds[0] : null;
        $entries = [];
        $hasNotFoundMarker = false;
        foreach ($this->splitLines($raw) as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            if ($this->isPerJobNotFoundRow($parts, $query->bulkIds)) {
                $hasNotFoundMarker = true;
                continue;
            }
            $entry = $this->parseReportLine($parts, $singleBulkId);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        if ($entries === [] && $hasNotFoundMarker) {
            return [];
        }

        if ($entries === []) {
            $safeRaw = SecretRedactor::scrubExcerpt($raw, $this->account);

            throw new ApiException(sprintf('Unexpected Netgsm Fax report response: "%s".', $safeRaw), 500, null, $safeRaw, $safeRaw);
        }

        return $entries;
    }

    /**
     * Recognizes per-job `"<bulkId> 60"` not-found report markers emitted by Netgsm when specific bulkIds have no records.
     *
     * @param list<string> $parts
     * @param list<string> $requestedBulkIds
     */
    private function isPerJobNotFoundRow(array $parts, array $requestedBulkIds): bool
    {
        if (count($parts) !== 2 || $parts[1] !== '60' || !ctype_digit($parts[0])) {
            return false;
        }

        return $requestedBulkIds === [] || in_array($parts[0], $requestedBulkIds, true);
    }

    /**
     * Parses a single Fax report row, supporting full rows (`jobId phone status [duration]`)
     * and Netgsm `type=0` single-bulkid rows omitting `jobId` (`phone status [duration]`).
     *
     * @param list<string> $parts
     */
    private function parseReportLine(array $parts, ?string $singleBulkId): ?FaxReportEntry
    {
        $count = count($parts);

        if ($count === 2 && $singleBulkId !== null && $parts[0] !== $singleBulkId && $this->isPhoneLikeToken($parts[0]) && ctype_digit($parts[1]) && strlen($parts[1]) <= 3) {
            return $this->buildReportEntry($singleBulkId, $parts[0], $parts[1], '');
        }

        if ($count === 3 && $singleBulkId !== null && $parts[0] !== $singleBulkId && $this->isPhoneLikeToken($parts[0]) && ctype_digit($parts[1]) && strlen($parts[1]) <= 3) {
            return $this->buildReportEntry($singleBulkId, $parts[0], $parts[1], $parts[2]);
        }

        if ($count < 3 || !ctype_digit($parts[2])) {
            return null;
        }

        return $this->buildReportEntry($parts[0], $parts[1], $parts[2], $parts[3] ?? '');
    }

    private function buildReportEntry(string $jobId, string $phone, string $rawStatusToken, string $duration): ?FaxReportEntry
    {
        $rawStatus = PayloadCaster::toNullableInt($rawStatusToken);
        if ($rawStatus === null) {
            return null;
        }

        return new FaxReportEntry(
            jobId: $jobId,
            phone: $phone,
            status: FaxStatus::tryFrom($rawStatus),
            rawStatus: $rawStatus,
            duration: $duration,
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

    private function throwForFaxQueryErrorCode(string $raw, string $operation): void
    {
        $map = [
            '30' => 'Invalid credentials, missing API permission, or IP restriction.',
            '50' => 'Invalid date format.',
            '60' => 'Invalid start/stop date or date range exceeds 30 days.',
            '70' => 'Invalid or missing request parameters.',
            '80' => 'Rate limit exceeded (max 2 requests per minute).',
            '100' => 'Netgsm fax query system error.',
            '101' => 'Netgsm fax query system error.',
        ];

        if (!isset($map[$raw])) {
            return;
        }

        $message = sprintf('[FAX:%s] Failed to %s: %s', $raw, $operation, $map[$raw]);

        if ($raw === '30') {
            throw new AuthenticationException($message, 401, null, $raw);
        }
        if ($raw === '80') {
            throw new RateLimitException($message, 429, null, $raw, $map[$raw]);
        }
        if (in_array($raw, ['100', '101'], true)) {
            throw new ApiException($message, 500, null, $raw, $map[$raw]);
        }

        throw new ValidationException($message, 400, null, $raw, $map[$raw]);
    }

    private function throwForFaxErrorCode(string $raw, string $operation): void
    {
        $map = [
            '10' => 'Fax file could not be copied on Netgsm servers.',
            '20' => 'Unsupported file extension (allowed: jpeg, jpg, png, gif, pdf, doc, docx, xls, xlsx).',
            '30' => 'Invalid credentials, missing API permission, or IP restriction.',
            '40' => 'File size exceeds maximum limit (8 MB).',
            '50' => 'Invalid reference ID.',
            '60' => 'Invalid start/stop date or date range exceeds 30 days.',
            '70' => 'Invalid fax recipient number or missing parameters.',
            '80' => 'Insufficient credit balance.',
            '90' => 'Document could not be converted to fax format.',
            '100' => 'Invalid request parameter(s).',
            '101' => 'Netgsm fax system error.',
        ];

        if (!isset($map[$raw])) {
            return;
        }

        $message = sprintf('[FAX:%s] Failed to %s: %s', $raw, $operation, $map[$raw]);

        if ($raw === '30') {
            throw new AuthenticationException($message, 401, null, $raw);
        }
        if ($raw === '80') {
            throw new InsufficientCreditException($message, 422, null, $raw, $map[$raw]);
        }
        if (in_array($raw, ['10', '90', '101'], true)) {
            throw new ApiException($message, 500, null, $raw, $map[$raw]);
        }

        throw new ValidationException($message, 400, null, $raw, $map[$raw]);
    }

    /**
     * @return list<string>
     */
    private function splitLines(string $raw): array
    {
        $normalized = preg_replace('/<br\s*\/?>/i', "\n", $raw) ?? $raw;
        $lines = preg_split('/\r?\n/', $normalized) ?: [];

        return array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));
    }
}
