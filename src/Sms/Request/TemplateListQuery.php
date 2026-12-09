<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

/**
 * Query parameters for `GET /templates` (listing account-owned and public SMS templates).
 */
final readonly class TemplateListQuery
{
    public int $page;

    public int $size;

    public function __construct(
        public bool $includePublic = true,
        public ?string $type = null,
        public ?string $search = null,
        public ?string $content = null,
        int $page = 0,
        int $size = 20,
    ) {
        $this->page = max(0, $page);
        $this->size = min(100, max(1, $size));
    }

    /**
     * @return array<string, mixed>
     */
    public function toQueryArray(): array
    {
        $query = [
            'includePublic' => $this->includePublic,
            'page' => $this->page,
            'size' => $this->size,
        ];

        if ($this->type !== null && trim($this->type) !== '') {
            $query['type'] = trim($this->type);
        }
        if ($this->search !== null && trim($this->search) !== '') {
            $query['search'] = trim($this->search);
        }
        if ($this->content !== null && trim($this->content) !== '') {
            $query['content'] = trim($this->content);
        }

        return $query;
    }
}
