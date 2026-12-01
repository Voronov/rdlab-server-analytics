<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tests\Unit\Statistics;

use PHPUnit\Framework\Attributes\Test;
use RDLAB\ServerAnalytics\Statistics\Period;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PeriodTest extends UnitTestCase
{
    #[Test]
    public function lastDaysEndsWithTodayAndCrossesMonths(): void
    {
        $period = Period::lastDays(7, new \DateTimeImmutable('2026-12-03 15:30:00'));
        self::assertSame(20261127, $period->from);
        self::assertSame(20261203, $period->to);
        self::assertSame([20261127, 20261128, 20261129, 20261130, 20261201, 20261202, 20261203], $period->dayList());
    }

    #[Test]
    public function previousIsTheSameLengthDirectlyBefore(): void
    {
        $previous = Period::lastDays(30, new \DateTimeImmutable('2026-03-01'))->previous();
        self::assertSame(20260101, $previous->from);
        self::assertSame(20260130, $previous->to);
        self::assertCount(30, $previous->dayList());
    }

    #[Test]
    public function fromRequestValueAcceptsOnlyKnownPeriods(): void
    {
        $today = new \DateTimeImmutable('2026-12-01');
        self::assertSame(90, Period::fromRequestValue('90', $today)->days);
        self::assertSame(Period::DEFAULT_DAYS, Period::fromRequestValue('5000', $today)->days);
        self::assertSame(Period::DEFAULT_DAYS, Period::fromRequestValue(null, $today)->days);
    }

    #[Test]
    public function dayStartUsesTheServerTimeZone(): void
    {
        $timeZone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        try {
            // 23:30 UTC on Nov 30 is already Dec 1 in Berlin
            self::assertSame('2026-12-01 00:00', Period::dayStart((int)strtotime('2026-11-30 23:30:00 UTC'))->format('Y-m-d H:i'));
        } finally {
            date_default_timezone_set($timeZone);
        }
    }

    #[Test]
    public function toDateRejectsInvalidDays(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Period::toDate(123);
    }
}
