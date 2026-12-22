<?php
declare(strict_types=1);

final class WarrantyPeriod
{
    private DateTimeImmutable $start;
    private int $months;

    public function __construct(DateTimeImmutable $start, int $months)
    {
        if ($months < 0) {
            throw new InvalidArgumentException('Warranty months cannot be negative.');
        }
        $this->start = $start->setTime(0, 0);
        $this->months = $months;
    }

    public function startOn(): DateTimeImmutable
    {
        return $this->start;
    }

    public function expiresOn(): DateTimeImmutable
    {
        $year = (int) $this->start->format('Y');
        $month = (int) $this->start->format('n') + $this->months;
        $day = (int) $this->start->format('j');
        $year += intdiv($month - 1, 12);
        $month = (($month - 1) % 12) + 1;
        $lastDay = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, min($day, $lastDay)));
    }

    public function isActive(?DateTimeImmutable $on = null): bool
    {
        $on = ($on ?? new DateTimeImmutable('today'))->setTime(0, 0);
        return $on <= $this->expiresOn();
    }

    public function daysRemaining(?DateTimeImmutable $on = null): int
    {
        $on = ($on ?? new DateTimeImmutable('today'))->setTime(0, 0);
        return (int) $on->diff($this->expiresOn())->format('%r%a');
    }
}
