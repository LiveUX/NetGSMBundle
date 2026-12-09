<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use LiveUX\NetgsmBundle\Exception\TransportException;

/**
 * Zero-dependency RFC 7578 `multipart/form-data` payload builder used by WhatsApp media/profile
 * uploads, Voice Message `.wav` uploads, and Fax document uploads.
 */
final class MultipartBodyBuilder
{
    private const string VALID_MIME_PATTERN = '/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/i';

    /**
     * Builds a `multipart/form-data` body and its matching `Content-Type` header value.
     *
     * @param array<int|string, string>                                                                   $fields Plain form fields
     * @param array<int|string, array{path?: string, content?: string, filename?: string, mime?: string}> $files  File fields
     *
     * @return array{contentType: string, body: string}
     *
     * @throws TransportException when a referenced file path cannot be read
     */
    public static function build(array $fields, array $files = []): array
    {
        $boundary = '----LiveUXNetgsm' . bin2hex(random_bytes(16));
        $chunks = [];

        foreach ($fields as $name => $value) {
            $safeName = self::sanitizeHeaderToken((string) $name);
            $chunks[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$safeName}\"\r\n\r\n"
                . "{$value}\r\n";
        }

        foreach ($files as $fieldName => $fileSpec) {
            $safeField = self::sanitizeHeaderToken((string) $fieldName);
            [$binary, $safeFilename, $safeMime] = self::resolveFileSpec($fileSpec);

            $chunks[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$safeField}\"; filename=\"{$safeFilename}\"\r\n"
                . "Content-Type: {$safeMime}\r\n\r\n"
                . $binary . "\r\n";
        }

        $chunks[] = "--{$boundary}--\r\n";

        return [
            'contentType' => 'multipart/form-data; boundary=' . $boundary,
            'body' => implode('', $chunks),
        ];
    }

    /**
     * @param array{path?: string, content?: string, filename?: string, mime?: string} $spec
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function resolveFileSpec(array $spec): array
    {
        if (isset($spec['content'])) {
            $safeFilename = self::normalizeFilename($spec['filename'] ?? null, 'upload.bin');
            $rawMime = isset($spec['mime']) && trim($spec['mime']) !== '' ? $spec['mime'] : self::guessMimeFromFilename($safeFilename);

            return [$spec['content'], $safeFilename, self::sanitizeMimeType($rawMime)];
        }

        $path = $spec['path'] ?? '';
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new TransportException(sprintf('File "%s" does not exist or is not readable for multipart upload.', $path));
        }

        $binary = @file_get_contents($path);
        if ($binary === false) {
            throw new TransportException(sprintf('Unable to read file "%s" for multipart upload.', $path));
        }

        $safeFilename = self::normalizeFilename($spec['filename'] ?? null, basename($path));
        $rawMime = isset($spec['mime']) && trim($spec['mime']) !== '' ? $spec['mime'] : self::guessMimeFromFilename($safeFilename);

        return [$binary, $safeFilename, self::sanitizeMimeType($rawMime)];
    }

    private static function normalizeFilename(?string $rawFilename, string $fallback): string
    {
        $candidate = $rawFilename !== null && trim($rawFilename) !== '' ? trim($rawFilename) : $fallback;
        $base = basename(str_replace('\\', '/', $candidate));
        $sanitized = trim(self::sanitizeHeaderToken($base));

        if ($sanitized === '' || $sanitized === '.' || $sanitized === '..') {
            return 'upload.bin';
        }

        return $sanitized;
    }

    private static function sanitizeHeaderToken(string $value): string
    {
        return str_replace(["\r", "\n", "\0", '"', '\\'], '', $value);
    }

    private static function sanitizeMimeType(string $mime): string
    {
        $cleaned = trim(str_replace(["\r", "\n", "\0"], '', $mime));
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
