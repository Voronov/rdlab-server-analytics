<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Statistics;

/**
 * A range of whole days, inclusive, as Ymd integers (20261201).
 */
final class Period
{
    public const ALLOWED_DAYS = [7, 30, 90, 365];
    public const DEFAULT_DAYS = 30;

    private function __construct(
        public readonly int $from,
        public readonly int $to,
        public readonly int $days,
    ) {}

    /**
     * The last $days days up to and including $today.
     */
    public static function lastDays(int $days, \DateTimeImmutable $today): self
    {
        $days = max(1, $days);
        $end = $today->setTime(0, 0);
        $start = $end->modify('-' . ($days - 1) . ' days');
        return new self((int)$start->format('Ymd'), (int)$end->format('Ymd'), $days);
    }

    public static function fromRequestValue(mixed $value, \DateTimeImmutable $today): self
    {
        $days = (int)$value;
        if (!in_array($days, self::ALLOWED_DAYS, true)) {
            $days = self::DEFAULT_DAYS;
        }
        return self::lastDays($days, $today);
    }

    public function previous(): self
    {
        return self::lastDays($this->days, self::toDate($this->from)->modify('-1 day'));
    }

    /**
     * @return list<int>
     */
    public function dayList(): array
    {
        $result = [];
        $day = self::toDate($this->from);
        for ($i = 0; $i < $this->days; $i++) {
            $result[] = (int)$day->format('Ymd');
            $day = $day->modify('+1 day');
        }
        return $result;
    }

    /**
     * Start of the day of a unix timestamp in the server time zone.
     */
    public static function dayStart(int $timestamp): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->setTime(0, 0);
    }

    public static function toDate(int $day): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Ymd', (string)$day);
        if ($date === false) {
            throw new \InvalidArgumentException('Invalid day ' . $day, 1764600001);
        }
        return $date;
    }
}
