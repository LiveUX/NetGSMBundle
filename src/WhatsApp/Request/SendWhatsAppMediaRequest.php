<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMediaType;

/**
 * Request payload for `POST /messages/{image|video|document|audio}` supporting either
 * a public HTTPS URL (`type: "url"`) or a multipart file upload (`type: "file"`).
 */
final readonly class SendWhatsAppMediaRequest
{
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

        $normalizedLink = $link !== null && trim($link) !== '' ? trim($link) : null;
        if ($normalizedLink !== null) {
            $scheme = strtolower((string) parse_url($normalizedLink, \PHP_URL_SCHEME));
            if (filter_var($normalizedLink, \FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
                throw new ConfigurationException(sprintf('SendWhatsAppMediaRequest link "%s" must be a valid http(s) URL.', $link));
            }
        }

        $normalizedPath = $filePath !== null && trim($filePath) !== '' ? trim($filePath) : null;

        if ($this->fileContent !== null && $this->fileContent === '') {
            throw new ConfigurationException('SendWhatsAppMediaRequest fileContent cannot be empty.');
        }
        if ($this->fileContent !== null && ($this->filename === null || trim($this->filename) === '')) {
            throw new ConfigurationException('SendWhatsAppMediaRequest requires a non-empty "filename" (with extension) when uploading raw "fileContent".');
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

    public function isFileUpload(): bool
    {
        return $this->filePath !== null || $this->fileContent !== null;
    }
}
