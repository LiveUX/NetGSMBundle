<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Request payload for `POST /messages/location`.
 */
final readonly class SendWhatsAppLocationRequest
{
    public string $to;

    public string|float $latitude;

    public string|float $longitude;

    public function __construct(
        string $to,
        string|float $latitude,
        string|float $longitude,
        public ?string $name = null,
        public ?string $address = null,
        public ?string $from = null,
    ) {
        $trimmedTo = trim($to);
        if ($trimmedTo === '') {
            throw new ConfigurationException('SendWhatsAppLocationRequest recipient "to" cannot be empty.');
        }

        $this->to = $trimmedTo;
        $this->latitude = self::validateCoordinate($latitude, -90.0, 90.0, 'latitude');
        $this->longitude = self::validateCoordinate($longitude, -180.0, 180.0, 'longitude');
    }

    /**
     * @return array<string, string>
     */
    public function toArray(AccountConfig $account): array
    {
        $payload = [
            'to' => $this->to,
            'latitude' => self::formatCoordinate($this->latitude),
            'longitude' => self::formatCoordinate($this->longitude),
        ];

        if ($this->name !== null && trim($this->name) !== '') {
            $payload['name'] = trim($this->name);
        }
        if ($this->address !== null && trim($this->address) !== '') {
            $payload['address'] = trim($this->address);
        }

        $from = $this->from !== null && trim($this->from) !== '' ? trim($this->from) : $account->whatsappFrom;
        if ($from !== null && trim($from) !== '') {
            $payload['from'] = trim($from);
        }

        return $payload;
    }

    private static function validateCoordinate(string|float $value, float $min, float $max, string $label): string|float
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)\z/', $trimmed) !== 1) {
                throw new ConfigurationException(sprintf('SendWhatsAppLocationRequest %s "%s" must be a valid decimal coordinate.', $label, $value));
            }
            $numeric = (float) $trimmed;
            $normalized = $trimmed;
        } else {
            $numeric = $value;
            $normalized = $value;
        }

        if (!is_finite($numeric) || $numeric < $min || $numeric > $max) {
            throw new ConfigurationException(sprintf('SendWhatsAppLocationRequest %s must be between %.1f and %.1f.', $label, $min, $max));
        }

        return $normalized;
    }

    private static function formatCoordinate(string|float $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        $formatted = rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');

        return $formatted === '-0' || $formatted === '' ? '0' : $formatted;
    }
}
