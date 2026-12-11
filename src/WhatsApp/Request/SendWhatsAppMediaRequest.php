<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\UploadFileValidator;
use LiveUX\NetgsmBundle\Util\UrlValidator;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMediaType;

/**
 * Request payload for `POST /messages/{image|video|document|audio}` supporting either
 * a public HTTPS URL (`type: "url"`) or a multipart file upload (`type: "file"`).
 */
final readonly class SendWhatsAppMediaRequest
{
    public const int MAX_IMAGE_BYTES = 5_242_880; // 5 MB (Meta WhatsApp Cloud API limit)
    public const int MAX_AUDIO_VIDEO_BYTES = 16_777_216; // 16 MB (Meta WhatsApp Cloud API limit)
    public const int MAX_DOCUMENT_BYTES = UploadFileValidator::DEFAULT_MAX_BYTES; // 100 MB

    /** @var array<string, true> */
    private const array FORBIDDEN_EXTENSIONS = [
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

    public string $to;

    public ?string $link;

    public ?string $filePath;

    public function __construct(
        string $to,
        public WhatsAppMediaType $mediaType,
        ?string $link = null,
        ?string $filePath = null,
        public ?string $fileContent = null,
        public ?string $filename = null,
        public ?string $caption = null,
        public ?string $from = null,
        public ?string $mimeType = null,
    ) {
        $trimmedTo = trim($to);
        if ($trimmedTo === '') {
            throw new ConfigurationException('SendWhatsAppMediaRequest recipient "to" cannot be empty.');
        }

        $normalizedLink = $link !== null && trim($link) !== ''
            ? UrlValidator::assertPublicHttpUrl($link, 'SendWhatsAppMediaRequest link', forbidFragment: false)
            : null;

        $normalizedPath = $filePath !== null && trim($filePath) !== '' ? trim($filePath) : null;
        if ($normalizedPath !== null) {
            UploadFileValidator::assertSafeLocalPathSyntax($normalizedPath, 'SendWhatsAppMediaRequest');
        }

        $maxBytes = self::maxBytesForMediaType($mediaType);
        if ($this->fileContent !== null) {
            self::validateRawFileContent($this->fileContent, $this->filename, $maxBytes);
        }

        if ($normalizedPath !== null && $this->fileContent !== null) {
            throw new ConfigurationException('SendWhatsAppMediaRequest accepts either "filePath" OR "fileContent", not both.');
        }

        $hasFile = $normalizedPath !== null || $this->fileContent !== null;

        if ($normalizedLink === null && !$hasFile) {
            throw new ConfigurationException('SendWhatsAppMediaRequest requires either a non-empty "link", "filePath", or "fileContent".');
        }
        if ($normalizedLink !== null && $hasFile) {
            throw new ConfigurationException('SendWhatsAppMediaRequest accepts either a URL "link" OR a file upload ("filePath"/"fileContent"), not both.');
        }

        $this->to = $trimmedTo;
        $this->link = $normalizedLink;
        $this->filePath = $normalizedPath;
    }

    public static function maxBytesForMediaType(WhatsAppMediaType $mediaType): int
    {
        return match ($mediaType) {
            WhatsAppMediaType::IMAGE => self::MAX_IMAGE_BYTES,
            WhatsAppMediaType::AUDIO, WhatsAppMediaType::VIDEO => self::MAX_AUDIO_VIDEO_BYTES,
            WhatsAppMediaType::DOCUMENT => self::MAX_DOCUMENT_BYTES,
        };
    }

    public function isFileUpload(): bool
    {
        return $this->filePath !== null || $this->fileContent !== null;
    }

    private static function validateRawFileContent(string $content, ?string $filename, int $maxBytes): void
    {
        if ($content === '') {
            throw new ConfigurationException('SendWhatsAppMediaRequest fileContent cannot be empty.');
        }
        if (strlen($content) > $maxBytes) {
            throw new ConfigurationException(sprintf('SendWhatsAppMediaRequest fileContent exceeds the maximum allowed size of %d bytes.', $maxBytes));
        }
        if ($filename === null || trim($filename) === '') {
            throw new ConfigurationException('SendWhatsAppMediaRequest requires a non-empty "filename" (with extension) when uploading raw "fileContent".');
        }

        $base = strtolower(UploadFileValidator::safeBasename(trim($filename)));
        $ext = strtolower(pathinfo($base, \PATHINFO_EXTENSION));
        if (isset(self::FORBIDDEN_EXTENSIONS[$ext]) || str_starts_with($base, '.env') || str_starts_with($base, '.ht')) {
            throw new ConfigurationException('SendWhatsAppMediaRequest refuses to upload sensitive server configuration or executable filenames.');
        }
    }
}
