<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;

/**
 * Query payload for `POST /messages/list` (paginated outbound & inbound conversation history).
 */
final readonly class WhatsAppMessageListQuery
{
    public string $number;

    public int $page;

    public int $limit;

    public DateTimeImmutable|string|null $startDate;

    public DateTimeImmutable|string|null $endDate;

    public function __construct(
        string $number,
        int $page = 1,
        int $limit = 20,
        DateTimeInterface|string|null $startDate = null,
        DateTimeInterface|string|null $endDate = null,
        public ?string $from = null,
    ) {
        $trimmedNumber = trim($number);
        if ($trimmedNumber === '') {
            throw new ConfigurationException('WhatsAppMessageListQuery number cannot be empty.');
        }

        [$normalizedStart, $comparableStart] = self::normalizeDateBound($startDate, 'startDate');
        [$normalizedEnd, $comparableEnd] = self::normalizeDateBound($endDate, 'endDate');

        if ($comparableStart !== null && $comparableEnd !== null && $comparableEnd < $comparableStart) {
            throw new ConfigurationException('WhatsAppMessageListQuery endDate cannot be earlier than startDate.');
        }

        $this->number = $trimmedNumber;
        $this->page = max(1, $page);
        $this->limit = max(1, $limit);
        $this->startDate = $normalizedStart;
        $this->endDate = $normalizedEnd;
    }

    /**
     * @return array{0: DateTimeImmutable|string|null, 1: ?DateTimeImmutable}
     */
    private static function normalizeDateBound(DateTimeInterface|string|null $value, string $field): array
    {
        if ($value === null) {
            return [null, null];
        }

        if ($value instanceof DateTimeInterface) {
            $dt = DateTimeFormatter::toTurkeyTime($value);

            return [$dt, $dt];
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return [null, null];
        }

        $tz = new DateTimeZone(DateTimeFormatter::TURKEY_TIMEZONE);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $trimmed, $tz);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$parsed instanceof DateTimeImmutable || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new ConfigurationException(sprintf('WhatsAppMessageListQuery %s "%s" must be a valid "Y-m-d H:i:s" date.', $field, $value));
        }

        return [$parsed->format('Y-m-d H:i:s'), $parsed];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(AccountConfig $account): array
    {
        $filters = [
            'number' => $this->number,
            'page' => max(1, $this->page),
            'limit' => max(1, $this->limit),
        ];

        if ($this->startDate !== null) {
            $filters['start_date'] = $this->startDate instanceof DateTimeInterface
                ? DateTimeFormatter::formatTurkey($this->startDate, 'Y-m-d H:i:s')
                : $this->startDate;
        }
        if ($this->endDate !== null) {
            $filters['end_date'] = $this->endDate instanceof DateTimeInterface
                ? DateTimeFormatter::formatTurkey($this->endDate, 'Y-m-d H:i:s')
                : $this->endDate;
        }

        $payload = ['filters' => $filters];
        $from = $this->from !== null && trim($this->from) !== '' ? trim($this->from) : $account->whatsappFrom;
        if ($from !== null && trim($from) !== '') {
            $payload['from'] = trim($from);
        }

        return $payload;
    }
}
