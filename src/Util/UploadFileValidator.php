<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Hardened local filesystem validator and single-descriptor reader for multipart file uploads.
 *
 * Blocks PHP stream wrappers (`php://`, `phar://`, `ftp://`, `http://`, `zlib://`, `data://`, `zip://`),
 * Windows UNC/SMB paths (`\\server\share`, `//server/share`, `\/server\share`), NTFS Alternate Data Streams,
 * drive-relative paths (`C:file`), special device/FIFO files, sensitive server files, and TOCTOU file-swap races.
 *
 * @internal
 */
final class UploadFileValidator
{
    public const int DEFAULT_MAX_BYTES = 104_857_600; // 100 MB upper bound
    public const int EAGER_READ_THRESHOLD_BYTES = 1_048_576; // <= 1 MB read atomically from the validated fd
    public const int S_IFMT = 0170000;
    public const int S_IFREG = 0100000;

    /** @var array<string, true> */
    private const array FORBIDDEN_SERVER_EXTENSIONS = [
        'env' => true,
        'php' => true,
        'phtml' => true,
        'phar' => true,
        'pem' => true,
        'key' => true,
        'p12' => true,
        'pfx' => true,
        'sqlite' => true,
        'sqlite3' => true,
        'htaccess' => true,
        'htpasswd' => true,
    ];

    /**
     * Validates a local file path and returns its canonical `realpath()`.
     *
     * @param list<string> $allowedExtensions Lowercase extensions without leading dot; empty list enforces sensitive-file denylist
     */
    public static function validate(
        string $filePath,
        ?string $filename,
        array $allowedExtensions,
        ?int $maxBytes,
        string $context,
    ): string {
        $spec = self::validateAndResolve($filePath, $filename, $allowedExtensions, $maxBytes, $context, eagerReadMaxBytes: 0);

        return $spec['path'];
    }

    /**
     * Atomically validates a local file using a single file descriptor and prepares a `MultipartBodyBuilder` spec.
     *
     * Files up to `$eagerReadMaxBytes` (default 1 MB) are read directly from the open descriptor to
     * eliminate TOCTOU races completely; larger files return their canonical path, `$size`, `$maxBytes` cap,
     * and `(expectedDev, expectedIno)` identity for chunked `O(1)` streaming in `MultipartBodyBuilder::buildStreamable()`.
     *
     * @param list<string> $allowedExtensions
     *
     * @return array{path: string, content?: string, filename: string, maxBytes: int, size: int, expectedDev: int, expectedIno: int}
     */
    public static function validateAndResolve(
        string $filePath,
        ?string $filename,
        array $allowedExtensions,
        ?int $maxBytes,
        string $context,
        int $eagerReadMaxBytes = self::EAGER_READ_THRESHOLD_BYTES,
    ): array {
        $trimmedPath = trim($filePath);
        if ($trimmedPath === '') {
            throw new ConfigurationException(sprintf('%s requires a non-empty filePath.', $context));
        }

        self::assertSafeLocalPathSyntax($trimmedPath, $context);
        $displayFile = self::safeBasename($trimmedPath);
        $realPath = @realpath($trimmedPath);
        if ($realPath === false) {
            throw new ConfigurationException(sprintf('%s file "%s" does not exist or is not readable.', $context, $displayFile));
        }

        self::assertSafeLocalPathSyntax($realPath, $context);
        $effectiveMaxBytes = $maxBytes ?? self::DEFAULT_MAX_BYTES;
        $resolvedFilename = self::validateExtensions($realPath, $filename, $allowedExtensions, $context);

        return self::inspectOpenDescriptor($realPath, $displayFile, $resolvedFilename, $effectiveMaxBytes, $eagerReadMaxBytes, $context);
    }

    /**
     * Asserts that a raw path string contains no NUL bytes, URI stream wrappers, Windows UNC shares,
     * NTFS Alternate Data Streams (`file.wav:stream`), or drive-relative paths (`C:file.wav`).
     */
    public static function assertSafeLocalPathSyntax(string $path, string $context): void
    {
        if (str_contains($path, "\0")) {
            throw new ConfigurationException(sprintf('%s filePath must not contain NUL bytes.', $context));
        }

        // Block any leading double slash/backslash combination (\\server\share, //server/share, \/server/share, /\server\share).
        if (preg_match('/^[\\\\\/]{2}/', $path) === 1) {
            throw new ConfigurationException(sprintf('%s does not permit network UNC paths; provide a local filesystem path.', $context));
        }

        // Block 2+ char stream schemes (php://, phar://, ftp://, file://, compress.zlib://, data:, etc.).
        if (preg_match('/^[A-Za-z][A-Za-z0-9+.-]+:/', $path) === 1) {
            throw new ConfigurationException(sprintf('%s does not permit stream wrappers or remote URIs; provide a local filesystem path.', $context));
        }

        // Any colon is valid ONLY as a Windows root drive prefix ("C:\" or "C:/") at byte offset 1 with no further colons.
        $firstColon = strpos($path, ':');
        if ($firstColon !== false) {
            $hasValidWindowsDriveRoot = $firstColon === 1
                && preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1
                && strpos($path, ':', 2) === false;

            if (!$hasValidWindowsDriveRoot) {
                throw new ConfigurationException(sprintf('%s does not permit NTFS alternate data streams or drive-relative paths.', $context));
            }
        }
    }

    public static function safeBasename(string $path): string
    {
        $base = basename(str_replace('\\', '/', $path));

        return $base !== '' ? $base : 'file';
    }

    /**
     * @return array{path: string, content?: string, filename: string, maxBytes: int, size: int, expectedDev: int, expectedIno: int}
     */
    private static function inspectOpenDescriptor(
        string $realPath,
        string $displayFile,
        string $resolvedFilename,
        int $effectiveMaxBytes,
        int $eagerReadMaxBytes,
        string $context,
    ): array {
        $handle = @fopen($realPath, 'rb');
        if ($handle === false) {
            throw new ConfigurationException(sprintf('%s file "%s" does not exist or is not readable.', $context, $displayFile));
        }

        try {
            $stat = @fstat($handle);
            if (!is_array($stat) || (($stat['mode'] ?? 0) & self::S_IFMT) !== self::S_IFREG) {
                throw new ConfigurationException(sprintf('%s file "%s" must be a regular local file.', $context, $displayFile));
            }

            $size = (int) ($stat['size'] ?? 0);
            if ($size <= 0) {
                throw new ConfigurationException(sprintf('%s file "%s" cannot be empty.', $context, $displayFile));
            }

            if ($size > $effectiveMaxBytes) {
                throw new ConfigurationException(sprintf('%s file "%s" exceeds the maximum allowed size of %d bytes.', $context, $displayFile, $effectiveMaxBytes));
            }

            $expectedDev = (int) ($stat['dev'] ?? 0);
            $expectedIno = (int) ($stat['ino'] ?? 0);

            if ($eagerReadMaxBytes > 0 && $size <= $eagerReadMaxBytes) {
                $binary = stream_get_contents($handle, $effectiveMaxBytes + 1);
                if ($binary === false || $binary === '') {
                    throw new ConfigurationException(sprintf('%s file "%s" could not be read.', $context, $displayFile));
                }
                if (strlen($binary) > $effectiveMaxBytes) {
                    throw new ConfigurationException(sprintf('%s file "%s" exceeds the maximum allowed size of %d bytes.', $context, $displayFile, $effectiveMaxBytes));
                }

                return [
                    'path' => $realPath,
                    'content' => $binary,
                    'filename' => $resolvedFilename,
                    'maxBytes' => $effectiveMaxBytes,
                    'size' => strlen($binary),
                    'expectedDev' => $expectedDev,
                    'expectedIno' => $expectedIno,
                ];
            }
        } finally {
            fclose($handle);
        }

        return [
            'path' => $realPath,
            'filename' => $resolvedFilename,
            'maxBytes' => $effectiveMaxBytes,
            'size' => $size,
            'expectedDev' => $expectedDev,
            'expectedIno' => $expectedIno,
        ];
    }

    /**
     * @param list<string> $allowedExtensions
     */
    private static function validateExtensions(
        string $realPath,
        ?string $filename,
        array $allowedExtensions,
        string $context,
    ): string {
        $hasExplicitFilename = $filename !== null && trim($filename) !== '';
        $effectiveName = $hasExplicitFilename ? trim($filename) : basename($realPath);
        $effectiveExt = strtolower(pathinfo($effectiveName, \PATHINFO_EXTENSION));
        $realBase = strtolower(basename($realPath));
        $realExt = strtolower(pathinfo($realPath, \PATHINFO_EXTENSION));

        if (
            isset(self::FORBIDDEN_SERVER_EXTENSIONS[$effectiveExt])
            || isset(self::FORBIDDEN_SERVER_EXTENSIONS[$realExt])
            || str_starts_with($realBase, '.env')
            || str_starts_with($realBase, '.ht')
        ) {
            throw new ConfigurationException(sprintf('%s refuses to upload sensitive server configuration or executable file "%s".', $context, self::safeBasename($realPath)));
        }

        if ($allowedExtensions !== []) {
            if (!in_array($effectiveExt, $allowedExtensions, true)) {
                throw new ConfigurationException(sprintf('%s unsupported file extension ".%s" (allowed: %s).', $context, $effectiveExt, implode(', ', $allowedExtensions)));
            }

            // Ensure $filename cannot disguise an unpermitted source extension as an allowed extension.
            if ($hasExplicitFilename && $realExt !== '' && $realExt !== 'tmp' && !in_array($realExt, $allowedExtensions, true)) {
                throw new ConfigurationException(sprintf('%s source file extension ".%s" does not match allowed types (%s).', $context, $realExt, implode(', ', $allowedExtensions)));
            }
        }

        return $effectiveName;
    }
}
