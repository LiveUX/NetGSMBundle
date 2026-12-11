<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use Closure;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Util\UploadFileValidator;
use SensitiveParameter;

/**
 * Zero-dependency RFC 7578 `multipart/form-data` payload builder used by WhatsApp media/profile
 * uploads, Voice Message `.wav` uploads, and Fax document uploads.
 *
 * Supports both in-memory assembly (`build()`) and `O(1)` chunked streaming (`buildStreamable()`)
 * for large media uploads (> 1 MB), verifying `(dev, ino)` descriptor identity to prevent TOCTOU swaps.
 */
final class MultipartBodyBuilder
{
    public const int DEFAULT_STREAM_THRESHOLD_BYTES = 1_048_576; // 1 MB
    private const int STREAM_CHUNK_BYTES = 65_536; // 64 KB
    private const string VALID_MIME_PATTERN = '/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/i';

    /**
     * Builds an in-memory `multipart/form-data` body and its matching `Content-Type` header value.
     *
     * @param array<int|string, string>                                                                                                                                     $fields Plain form fields
     * @param array<int|string, array{path?: string, content?: string, filename?: string, mime?: string, maxBytes?: int, size?: int, expectedDev?: int, expectedIno?: int}> $files  File fields
     *
     * @return array{contentType: string, body: string}
     *
     * @throws TransportException when a referenced file path cannot be read or violates safety bounds
     */
    public static function build(
        #[SensitiveParameter]
        array $fields,
        array $files = [],
    ): array {
        $boundary = '----LiveUXNetgsm' . bin2hex(random_bytes(16));
        $chunks = self::buildFieldChunks($boundary, $fields);

        foreach ($files as $fieldName => $fileSpec) {
            $safeField = self::requireSafeFieldName((string) $fieldName);
            [$binary, $safeFilename, $safeMime] = self::resolveFileSpec($fileSpec);

            $chunks[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$safeField}\"; filename=\"{$safeFilename}\"\r\n"
                . "Content-Type: {$safeMime}\r\n\r\n";
            $chunks[] = $binary;
            $chunks[] = "\r\n";
        }

        $chunks[] = "--{$boundary}--\r\n";

        return [
            'contentType' => 'multipart/form-data; boundary=' . $boundary,
            'body' => implode('', $chunks),
        ];
    }

    /**
     * Builds a `multipart/form-data` payload that stays `string` for small payloads (`<= $streamThresholdBytes`)
     * and returns an `O(1)`-memory 64 KB chunked `Closure` for large file uploads (`> $streamThresholdBytes`).
     *
     * @param array<int|string, string>                                                                                                                                     $fields
     * @param array<int|string, array{path?: string, content?: string, filename?: string, mime?: string, maxBytes?: int, size?: int, expectedDev?: int, expectedIno?: int}> $files
     *
     * @return array{contentType: string, body: string|Closure(int): string, close: Closure(): void}
     */
    public static function buildStreamable(
        #[SensitiveParameter]
        array $fields,
        array $files = [],
        int $streamThresholdBytes = self::DEFAULT_STREAM_THRESHOLD_BYTES,
    ): array {
        [$totalBytes, $hasStreamablePath, $preparedFiles] = self::prepareStreamableFiles($files);

        if (!$hasStreamablePath || $totalBytes <= $streamThresholdBytes) {
            $built = self::build($fields, $files);

            return [
                'contentType' => $built['contentType'],
                'body' => $built['body'],
                'close' => static function (): void {
                },
            ];
        }

        $boundary = '----LiveUXNetgsm' . bin2hex(random_bytes(16));
        $segments = self::assembleStreamSegments($boundary, $fields, $preparedFiles);
        [$streamClosure, $closeClosure] = self::createStreamClosure($segments);

        return [
            'contentType' => 'multipart/form-data; boundary=' . $boundary,
            'body' => $streamClosure,
            'close' => $closeClosure,
        ];
    }

    /**
     * @param array<int|string, array{path?: string, content?: string, filename?: string, mime?: string, maxBytes?: int, size?: int, expectedDev?: int, expectedIno?: int}> $files
     *
     * @return array{0: int, 1: bool, 2: list<array{field: string, content?: string, realPath?: string, filename: string, mime: string, maxBytes: int, expectedDev: int, expectedIno: int}>}
     */
    private static function prepareStreamableFiles(array $files): array
    {
        $totalBytes = 0;
        $hasStreamablePath = false;
        $preparedFiles = [];

        foreach ($files as $fieldName => $fileSpec) {
            $safeField = self::requireSafeFieldName((string) $fieldName);
            if (isset($fileSpec['content'])) {
                $safeFilename = self::normalizeFilename($fileSpec['filename'] ?? null, 'upload.bin');
                $rawMime = isset($fileSpec['mime']) && trim($fileSpec['mime']) !== '' ? $fileSpec['mime'] : self::guessMimeFromFilename($safeFilename);
                $maxBytes = $fileSpec['maxBytes'] ?? UploadFileValidator::DEFAULT_MAX_BYTES;
                $contentLength = strlen($fileSpec['content']);
                if ($contentLength > $maxBytes) {
                    throw new TransportException(sprintf('Multipart upload "%s" exceeds the maximum allowed size of %d bytes.', $safeFilename, $maxBytes));
                }
                $totalBytes += $contentLength;
                $preparedFiles[] = [
                    'field' => $safeField,
                    'content' => $fileSpec['content'],
                    'filename' => $safeFilename,
                    'mime' => self::sanitizeMimeType($rawMime),
                    'maxBytes' => $maxBytes,
                    'expectedDev' => 0,
                    'expectedIno' => 0,
                ];
                continue;
            }

            [$realPath, $size, $maxBytes, $safeFilename, $safeMime, $expectedDev, $expectedIno] = self::inspectLocalPathSpec($fileSpec);
            $totalBytes += $size;
            $hasStreamablePath = true;
            $preparedFiles[] = [
                'field' => $safeField,
                'realPath' => $realPath,
                'filename' => $safeFilename,
                'mime' => $safeMime,
                'maxBytes' => $maxBytes,
                'expectedDev' => $expectedDev,
                'expectedIno' => $expectedIno,
            ];
        }

        return [$totalBytes, $hasStreamablePath, $preparedFiles];
    }

    /**
     * @param array<int|string, string>                                                                                                                          $fields
     * @param list<array{field: string, content?: string, realPath?: string, filename: string, mime: string, maxBytes: int, expectedDev: int, expectedIno: int}> $preparedFiles
     *
     * @return list<string|array{realPath: string, maxBytes: int, filename: string, expectedDev: int, expectedIno: int}>
     */
    private static function assembleStreamSegments(
        string $boundary,
        #[SensitiveParameter]
        array $fields,
        array $preparedFiles,
    ): array {
        $segments = [];
        foreach (self::buildFieldChunks($boundary, $fields) as $fieldChunk) {
            $segments[] = $fieldChunk;
        }

        foreach ($preparedFiles as $prepared) {
            $segments[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$prepared['field']}\"; filename=\"{$prepared['filename']}\"\r\n"
                . "Content-Type: {$prepared['mime']}\r\n\r\n";

            if (isset($prepared['content'])) {
                $segments[] = $prepared['content'];
            } elseif (isset($prepared['realPath'])) {
                $segments[] = [
                    'realPath' => $prepared['realPath'],
                    'maxBytes' => $prepared['maxBytes'],
                    'filename' => $prepared['filename'],
                    'expectedDev' => $prepared['expectedDev'],
                    'expectedIno' => $prepared['expectedIno'],
                ];
            }

            $segments[] = "\r\n";
        }

        $segments[] = "--{$boundary}--\r\n";

        return $segments;
    }

    /**
     * @param array<int|string, string> $fields
     *
     * @return list<string>
     */
    private static function buildFieldChunks(
        string $boundary,
        #[SensitiveParameter]
        array $fields,
    ): array {
        $chunks = [];
        foreach ($fields as $name => $value) {
            $safeName = self::requireSafeFieldName((string) $name);
            $chunks[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$safeName}\"\r\n\r\n"
                . "{$value}\r\n";
        }

        return $chunks;
    }

    /**
     * @param list<string|array{realPath: string, maxBytes: int, filename: string, expectedDev: int, expectedIno: int}> $segments
     *
     * @return array{0: Closure(int): string, 1: Closure(): void}
     */
    private static function createStreamClosure(array $segments): array
    {
        $index = 0;
        $stringOffset = 0;
        /** @var resource|null $activeHandle */
        $activeHandle = null;
        $activeBytesRead = 0;
        $segmentCount = count($segments);

        $close = static function () use (&$activeHandle, &$segments, &$index, $segmentCount): void {
            if (is_resource($activeHandle)) {
                fclose($activeHandle);
            }
            $activeHandle = null;
            $segments = [];
            $index = $segmentCount;
        };

        $reader = static function (int $requestedSize = self::STREAM_CHUNK_BYTES) use (
            &$segments,
            &$index,
            &$stringOffset,
            &$activeHandle,
            &$activeBytesRead,
            $segmentCount,
        ): string {
            $chunkLimit = $requestedSize > 0 ? min($requestedSize, self::STREAM_CHUNK_BYTES) : self::STREAM_CHUNK_BYTES;

            while ($index < $segmentCount) {
                $segment = $segments[$index];
                if (is_string($segment)) {
                    $remaining = strlen($segment) - $stringOffset;
                    if ($remaining <= 0) {
                        ++$index;
                        $stringOffset = 0;
                        continue;
                    }

                    $slice = substr($segment, $stringOffset, $chunkLimit);
                    $stringOffset += strlen($slice);
                    if ($stringOffset >= strlen($segment)) {
                        $segments[$index] = '';
                        ++$index;
                        $stringOffset = 0;
                    }

                    return $slice;
                }

                if ($activeHandle === null) {
                    $activeHandle = self::openVerifiedRegularFile(
                        $segment['realPath'],
                        $segment['filename'],
                        $segment['expectedDev'],
                        $segment['expectedIno'],
                    );
                    $activeBytesRead = 0;
                }

                $read = fread($activeHandle, $chunkLimit);
                if ($read === false) {
                    fclose($activeHandle);
                    $activeHandle = null;
                    throw new TransportException(sprintf('Failed while reading file "%s" for multipart upload.', $segment['filename']));
                }

                if ($read === '') {
                    fclose($activeHandle);
                    $activeHandle = null;
                    ++$index;
                    continue;
                }

                $activeBytesRead += strlen($read);
                if ($activeBytesRead > $segment['maxBytes']) {
                    fclose($activeHandle);
                    $activeHandle = null;
                    throw new TransportException(sprintf('Multipart upload "%s" exceeded maximum allowed size of %d bytes.', $segment['filename'], $segment['maxBytes']));
                }

                if (feof($activeHandle)) {
                    fclose($activeHandle);
                    $activeHandle = null;
                    ++$index;
                }

                return $read;
            }

            return '';
        };

        return [$reader, $close];
    }

    /**
     * Opens a regular local file and verifies `(dev, ino)` descriptor identity when expected values are present.
     *
     * @return resource
     */
    private static function openVerifiedRegularFile(
        string $realPath,
        string $displayFilename,
        int $expectedDev,
        int $expectedIno,
    ) {
        $opened = @fopen($realPath, 'rb');
        if ($opened === false) {
            throw new TransportException(sprintf('Unable to open file "%s" for multipart upload.', $displayFilename));
        }

        $stat = @fstat($opened);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & UploadFileValidator::S_IFMT) !== UploadFileValidator::S_IFREG) {
            fclose($opened);
            throw new TransportException(sprintf('File "%s" must be a regular local file for multipart upload.', $displayFilename));
        }

        $actualDev = (int) ($stat['dev'] ?? 0);
        $actualIno = (int) ($stat['ino'] ?? 0);
        if (($expectedIno !== 0 || $expectedDev !== 0) && ($actualIno !== $expectedIno || $actualDev !== $expectedDev)) {
            fclose($opened);
            throw new TransportException(sprintf('File "%s" changed concurrently between validation and multipart upload (TOCTOU detected).', $displayFilename));
        }

        return $opened;
    }

    /**
     * @param array{path?: string, content?: string, filename?: string, mime?: string, maxBytes?: int, size?: int, expectedDev?: int, expectedIno?: int} $spec
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function resolveFileSpec(array $spec): array
    {
        if (isset($spec['content'])) {
            $safeFilename = self::normalizeFilename($spec['filename'] ?? null, 'upload.bin');
            $maxBytes = $spec['maxBytes'] ?? UploadFileValidator::DEFAULT_MAX_BYTES;
            if (strlen($spec['content']) > $maxBytes) {
                throw new TransportException(sprintf('Multipart upload "%s" exceeds the maximum allowed size of %d bytes.', $safeFilename, $maxBytes));
            }
            $rawMime = isset($spec['mime']) && trim($spec['mime']) !== '' ? $spec['mime'] : self::guessMimeFromFilename($safeFilename);

            return [$spec['content'], $safeFilename, self::sanitizeMimeType($rawMime)];
        }

        [$realPath, , $maxBytes, $safeFilename, $safeMime, $expectedDev, $expectedIno] = self::inspectLocalPathSpec($spec);
        $handle = self::openVerifiedRegularFile($realPath, $safeFilename, $expectedDev, $expectedIno);

        try {
            $binary = stream_get_contents($handle, $maxBytes + 1);
        } finally {
            fclose($handle);
        }

        if ($binary === false) {
            throw new TransportException(sprintf('Unable to read file "%s" for multipart upload.', $safeFilename));
        }

        if (strlen($binary) > $maxBytes) {
            throw new TransportException(sprintf('File "%s" exceeds the maximum allowed size of %d bytes for multipart upload.', $safeFilename, $maxBytes));
        }

        return [$binary, $safeFilename, $safeMime];
    }

    /**
     * @param array{path?: string, filename?: string, mime?: string, maxBytes?: int, size?: int, expectedDev?: int, expectedIno?: int} $spec
     *
     * @return array{0: string, 1: int, 2: int, 3: string, 4: string, 5: int, 6: int}
     */
    private static function inspectLocalPathSpec(array $spec): array
    {
        $path = trim($spec['path'] ?? '');
        $displayFile = UploadFileValidator::safeBasename($path);
        if ($path === '') {
            throw new TransportException('Multipart upload requires a non-empty file path.');
        }

        try {
            UploadFileValidator::assertSafeLocalPathSyntax($path, 'MultipartBodyBuilder');
        } catch (ConfigurationException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        // Fast-path when pre-validated by UploadFileValidator::validateAndResolve() — avoids redundant fopen/fstat.
        if (isset($spec['size'], $spec['expectedDev'], $spec['expectedIno'])) {
            $maxBytes = $spec['maxBytes'] ?? UploadFileValidator::DEFAULT_MAX_BYTES;
            if ($spec['size'] > $maxBytes) {
                throw new TransportException(sprintf('File "%s" exceeds the maximum allowed size of %d bytes for multipart upload.', $displayFile, $maxBytes));
            }
            $safeFilename = self::normalizeFilename($spec['filename'] ?? null, basename($path));
            $rawMime = isset($spec['mime']) && trim($spec['mime']) !== '' ? $spec['mime'] : self::guessMimeFromFilename($safeFilename);

            return [$path, $spec['size'], $maxBytes, $safeFilename, self::sanitizeMimeType($rawMime), $spec['expectedDev'], $spec['expectedIno']];
        }

        $realPath = @realpath($path);
        if ($realPath === false) {
            throw new TransportException(sprintf('File "%s" does not exist or is not readable for multipart upload.', $displayFile));
        }

        try {
            UploadFileValidator::assertSafeLocalPathSyntax($realPath, 'MultipartBodyBuilder');
        } catch (ConfigurationException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        $handle = @fopen($realPath, 'rb');
        if ($handle === false) {
            throw new TransportException(sprintf('File "%s" does not exist or is not readable for multipart upload.', $displayFile));
        }

        try {
            $stat = @fstat($handle);
        } finally {
            fclose($handle);
        }

        if (!is_array($stat) || (($stat['mode'] ?? 0) & UploadFileValidator::S_IFMT) !== UploadFileValidator::S_IFREG) {
            throw new TransportException(sprintf('File "%s" must be a regular local file for multipart upload.', $displayFile));
        }

        $maxBytes = $spec['maxBytes'] ?? UploadFileValidator::DEFAULT_MAX_BYTES;
        $size = (int) ($stat['size'] ?? 0);
        if ($size > $maxBytes) {
            throw new TransportException(sprintf('File "%s" exceeds the maximum allowed size of %d bytes for multipart upload.', $displayFile, $maxBytes));
        }

        $safeFilename = self::normalizeFilename($spec['filename'] ?? null, basename($realPath));
        $rawMime = isset($spec['mime']) && trim($spec['mime']) !== '' ? $spec['mime'] : self::guessMimeFromFilename($safeFilename);

        return [$realPath, $size, $maxBytes, $safeFilename, self::sanitizeMimeType($rawMime), (int) ($stat['dev'] ?? 0), (int) ($stat['ino'] ?? 0)];
    }

    private static function requireSafeFieldName(string $rawName): string
    {
        $safe = trim(self::sanitizeHeaderToken($rawName));
        if ($safe === '') {
            throw new TransportException('Multipart form field name cannot be empty.');
        }

        return $safe;
    }

    private static function normalizeFilename(?string $rawFilename, string $fallback): string
    {
        $candidate = $rawFilename !== null && trim($rawFilename) !== '' ? trim($rawFilename) : $fallback;
        $base = basename(str_replace('\\', '/', $candidate));
        $asciiAndUtfClean = mb_scrub(self::sanitizeHeaderToken($base), 'UTF-8');
        // Strip Unicode C1 controls and BiDi directional overrides (RLO/LRO/PDI) to prevent extension-spoofing filenames.
        $withoutBidi = (string) preg_replace('/[\x{0080}-\x{009F}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $asciiAndUtfClean);
        $sanitized = trim($withoutBidi);

        if ($sanitized === '' || $sanitized === '.' || $sanitized === '..') {
            return 'upload.bin';
        }

        if (strlen($sanitized) > 200) {
            $ext = pathinfo($sanitized, \PATHINFO_EXTENSION);
            $suffix = $ext !== '' && strlen($ext) <= 16 ? '.' . $ext : '';
            $stemLimit = 200 - strlen($suffix);
            $sanitized = mb_strcut($sanitized, 0, $stemLimit, 'UTF-8') . $suffix;
        }

        return $sanitized;
    }

    private static function sanitizeHeaderToken(string $value): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F"\\\\]/', '', $value);
    }

    private static function sanitizeMimeType(string $mime): string
    {
        $cleaned = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $mime));
        if ($cleaned === '' || preg_match(self::VALID_MIME_PATTERN, $cleaned) !== 1) {
            return 'application/octet-stream';
        }

        return $cleaned;
    }

    private static function guessMimeFromFilename(string $filename): string
    {
        return match (strtolower(pathinfo($filename, \PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            'txt' => 'text/plain',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'wav' => 'audio/wav',
            'mp3' => 'audio/mpeg',
            'ogg', 'opus' => 'audio/ogg',
            'aac' => 'audio/aac',
            'm4a' => 'audio/mp4',
            'amr' => 'audio/amr',
            'mp4' => 'video/mp4',
            '3gp' => 'video/3gp',
            default => 'application/octet-stream',
        };
    }
}
