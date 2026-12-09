<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PhoneNumberNormalizer;

/**
 * Inline contact object used with `POST /directory/send`.
 */
final readonly class DirectoryContact
{
    public string $number;

    public function __construct(
        string $number,
        public ?string $name = null,
        public ?string $surname = null,
        public ?string $address = null,
        public bool $normalizeNumber = true,
    ) {
        if ($normalizeNumber) {
            $this->number = PhoneNumberNormalizer::toSmsRecipient($number);
        } else {
            $trimmedNumber = trim($number);
            if ($trimmedNumber === '') {
                throw new ConfigurationException('DirectoryContact number cannot be empty.');
            }
            $this->number = $trimmedNumber;
        }
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        $data = ['number' => $this->number];

        if ($this->name !== null && trim($this->name) !== '') {
            $data['name'] = trim($this->name);
        }
        if ($this->surname !== null && trim($this->surname) !== '') {
            $data['surname'] = trim($this->surname);
        }
        if ($this->address !== null && trim($this->address) !== '') {
            $data['address'] = trim($this->address);
        }

        return $data;
    }
}
