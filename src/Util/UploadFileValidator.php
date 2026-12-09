<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Pre-validates local files before loading them into memory for multipart uploads.
 *
 * @internal
 */
final class UploadFileValidator
{
    /**
     * @param list<string> $allowedExtensions Lowercase extensions without leading dot; empty list skips extension check
     */
    public static function validate(
        string $filePath,
        ?string $filename,
        array $allowedExtensions,
        ?int $maxBytes,
        string $context,
    ): string {
        $trimmedPath = trim($filePath);
        if ($trimmedPath === '') {
            throw new ConfigurationException(sprintf('%s requires a non-empty filePath.', $context));
        }

        if (!is_file($trimmedPath) || !is_readable($trimmedPath)) {
            throw new ConfigurationException(sprintf('%s file "%s" does not exist or is not readable.', $context, $trimmedPath));
        }

        $size = @filesize($trimmedPath);
        if ($size === false || $size <= 0) {
            throw new ConfigurationException(sprintf('%s file "%s" cannot be empty.', $context, $trimmedPath));
        }

        if ($maxBytes !== null && $size > $maxBytes) {
            throw new ConfigurationException(sprintf('%s file "%s" exceeds the maximum allowed size of %d bytes.', $context, $trimmedPath, $maxBytes));
        }

        if ($allowedExtensions !== []) {
            $effectiveName = $filename !== null && trim($filename) !== '' ? trim($filename) : basename($trimmedPath);
            $ext = strtolower(pathinfo($effectiveName, \PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExtensions, true)) {
                throw new ConfigurationException(sprintf('%s unsupported file extension ".%s" (allowed: %s).', $context, $ext, implode(', ', $allowedExtensions)));
            }
        }

        return $trimmedPath;
    }
}
