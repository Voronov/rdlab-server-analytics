<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tests\Functional\Statistics;

use PHPUnit\Framework\Attributes\Test;
use RDLAB\ServerAnalytics\Statistics\Aggregator;
use RDLAB\ServerAnalytics\Statistics\Period;
use RDLAB\ServerAnalytics\Statistics\StatisticsRepository;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class StatisticsRepositoryTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['rdlab/server-analytics'];

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/hits.csv');
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('2026-12-01 12:00:00')));
        $this->get(Aggregator::class)->update();
        $this->period = Period::lastDays(7, new \DateTimeImmutable('2026-12-01'));
    }

    #[Test]
    public function siteSeriesHasEveryDayOfThePeriod(): void
    {
        $series = $this->get(StatisticsRepository::class)->siteSeries(['main'], $this->period);

        self::assertSame($this->period->dayList(), array_keys($series));
        self::assertSame(['views' => 0, 'visitors' => 0], $series[20261125]);
        self::assertSame(['views' => 3, 'visitors' => 2], $series[20261130]);
        self::assertSame(['views' => 1, 'visitors' => 1], $series[20261201]);
    }

    #[Test]
    public function pageSeriesIsLimitedToTheGivenPages(): void
    {
        $series = $this->get(StatisticsRepository::class)->pageSeries('main', [6], $this->period);
        self::assertSame(1, $series[20261130]['views']);
        self::assertSame(0, $series[20261201]['views']);
    }

    #[Test]
    public function topPagesSumsDaysAndSortsByViews(): void
    {
        $repository = $this->get(StatisticsRepository::class);

        self::assertSame([
            ['site' => 'main', 'page' => 5, 'views' => 3, 'visitors' => 2],
            ['site' => 'main', 'page' => 6, 'views' => 1, 'visitors' => 1],
        ], $repository->topPages(['main'], null, $this->period));
        self::assertSame([6], array_column($repository->topPages(['main'], [6, 7], $this->period), 'page'));
        self::assertSame([5, 6], array_column($repository->topPages(['main', 'other'], null, $this->period, 2), 'page'), 'ties by page uid');
    }

    #[Test]
    public function itemsAndSiteTotals(): void
    {
        $repository = $this->get(StatisticsRepository::class);

        self::assertSame(
            [['site' => 'main', 'item' => '/old-page', 'views' => 1, 'visitors' => 1]],
            $repository->items(Aggregator::DIMENSION_NOT_FOUND, ['main'], $this->period, true)
        );
        self::assertSame(['Chrome', 'Firefox', 'Safari'], array_column($repository->items(Aggregator::DIMENSION_BROWSER, ['main'], $this->period), 'item'));
        self::assertSame(
            ['main' => ['views' => 4, 'visitors' => 3], 'other' => ['views' => 1, 'visitors' => 0]],
            $repository->siteTotals(['main', 'other'], $this->period)
        );
        self::assertSame([], $repository->siteTotals([], $this->period));
    }
}
