<?php

namespace App\Services\Support;

use DateTimeImmutable;
use DateTimeZone;

final readonly class DealershipPeriod
{
    public const OPTIONS = ['week' => 'Week', 'month' => 'Maand', 'year' => 'Jaar'];

    public const EARLIEST_DATE = '2014-01-01';

    public const LATEST_DATE = '2099-12-31';

    public DateTimeImmutable $start;

    public DateTimeImmutable $end;

    public function __construct(public string $type, string $date)
    {
        $day = new DateTimeImmutable($date, new DateTimeZone('UTC'));
        [$this->start, $this->end] = match ($type) {
            'week' => [$day->modify('monday this week'), $day->modify('monday next week')],
            'month' => [$day->modify('first day of this month'), $day->modify('first day of next month')],
            'year' => [$day->setDate((int) $day->format('Y'), 1, 1), $day->setDate((int) $day->format('Y') + 1, 1, 1)],
        };
    }

    public function days(): int
    {
        return (int) $this->start->diff($this->end)->days;
    }

    public function contains(DateTimeImmutable $date): bool
    {
        return $date >= $this->start && $date < $this->end;
    }

    public function lastDay(): DateTimeImmutable
    {
        return $this->end->modify('-1 day');
    }

    public function description(): string
    {
        return self::OPTIONS[$this->type].' van '.$this->start->format('d-m-Y').' t/m '.$this->lastDay()->format('d-m-Y');
    }

    public function metadata(): array
    {
        return ['type' => $this->type, 'from' => $this->start->format('Y-m-d'), 'to' => $this->lastDay()->format('Y-m-d')];
    }
}
