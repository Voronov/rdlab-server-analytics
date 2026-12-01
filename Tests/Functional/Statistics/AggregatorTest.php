<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tests\Functional\Statistics;

use PHPUnit\Framework\Attributes\Test;
use RDLAB\ServerAnalytics\Statistics\Aggregator;
use RDLAB\ServerAnalytics\Tracking\HitRepository;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class AggregatorTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['rdlab/server-analytics'];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['rdlab_server_analytics'] = ['rawRetentionDays' => '30', 'dailyRetentionDays' => '0'];
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/hits.csv');
        $this->setDate('2026-12-01 12:00:00');
    }

    private function setDate(string $date): void
    {
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable($date)));
    }

    /**
     * @return array<string, array{views: int, visitors: int}> keyed by "day|site|dimension|item|page"
     */
    private function daily(): array
    {
        $rows = $this->get(ConnectionPool::class)->getConnectionForTable(Aggregator::DAILY_TABLE)
            ->select(['*'], Aggregator::DAILY_TABLE)
            ->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $key = implode('|', [$row['day'], $row['site'], $row['dimension'], $row['item'], $row['page']]);
            self::assertArrayNotHasKey($key, $result, 'duplicate daily row ' . $key);
            $result[$key] = ['views' => (int)$row['views'], 'visitors' => (int)$row['visitors']];
        }
        ksort($result);
        return $result;
    }

    #[Test]
    public function updateBuildsDailyTotalsPerDimension(): void
    {
        $days = $this->get(Aggregator::class)->update();

        self::assertSame(20261101, $days[0], 'starts at the raw data retention, not at the oldest (expired) hit');
        self::assertSame(20261201, $days[count($days) - 1]);
        self::assertSame([
            '20261130|main|browser|Chrome|0' => ['views' => 2, 'visitors' => 1],
            '20261130|main|browser|Safari|0' => ['views' => 1, 'visitors' => 1],
            '20261130|main|country|AT|0' => ['views' => 1, 'visitors' => 1],
            '20261130|main|country|DE|0' => ['views' => 2, 'visitors' => 1],
            '20261130|main|device|desktop|0' => ['views' => 2, 'visitors' => 1],
            '20261130|main|device|mobile|0' => ['views' => 1, 'visitors' => 1],
            '20261130|main|notfound|/old-page|0' => ['views' => 1, 'visitors' => 1],
            '20261130|main|os|Windows|0' => ['views' => 2, 'visitors' => 1],
            '20261130|main|os|iOS|0' => ['views' => 1, 'visitors' => 1],
            '20261130|main|page||5' => ['views' => 2, 'visitors' => 1],
            '20261130|main|page||6' => ['views' => 1, 'visitors' => 1],
            '20261130|main|region|AT|Vienna|0' => ['views' => 1, 'visitors' => 1],
            '20261130|main|region|DE|Bavaria|0' => ['views' => 2, 'visitors' => 1],
            '20261130|main|site||0' => ['views' => 3, 'visitors' => 2],
            '20261201|main|browser|Firefox|0' => ['views' => 1, 'visitors' => 1],
            '20261201|main|country||0' => ['views' => 1, 'visitors' => 1],
            '20261201|main|device|desktop|0' => ['views' => 1, 'visitors' => 1],
            '20261201|main|os|Linux|0' => ['views' => 1, 'visitors' => 1],
            '20261201|main|page||5' => ['views' => 1, 'visitors' => 1],
            '20261201|main|region|||0' => ['views' => 1, 'visitors' => 1],
            '20261201|main|site||0' => ['views' => 1, 'visitors' => 1],
            '20261201|other|browser|Chrome|0' => ['views' => 1, 'visitors' => 0],
            '20261201|other|country|FR|0' => ['views' => 1, 'visitors' => 0],
            '20261201|other|device|mobile|0' => ['views' => 1, 'visitors' => 0],
            '20261201|other|os|Android|0' => ['views' => 1, 'visitors' => 0],
            '20261201|other|page||9' => ['views' => 1, 'visitors' => 0],
            '20261201|other|region|FR|Île-de-France|0' => ['views' => 1, 'visitors' => 0],
            '20261201|other|site||0' => ['views' => 1, 'visitors' => 0],
        ], $this->daily());
    }

    #[Test]
    public function updatePurgesRawHitsOlderThanTheRetention(): void
    {
        $this->get(Aggregator::class)->update();

        $uids = $this->get(ConnectionPool::class)->getConnectionForTable(HitRepository::TABLE)
            ->select(['uid'], HitRepository::TABLE)
            ->fetchFirstColumn();
        self::assertNotContains(7, array_map('intval', $uids));
        self::assertCount(6, $uids);
    }

    #[Test]
    public function rebuildingADayReplacesItsTotals(): void
    {
        $aggregator = $this->get(Aggregator::class);
        $aggregator->aggregateDay(20261130);
        $aggregator->aggregateDay(20261130);

        self::assertSame(['views' => 3, 'visitors' => 2], $this->daily()['20261130|main|site||0']);
    }

    #[Test]
    public function updateIfStaleWaitsTenMinutes(): void
    {
        $aggregator = $this->get(Aggregator::class);
        $aggregator->update();
        $this->get(ConnectionPool::class)->getConnectionForTable(HitRepository::TABLE)->insert(HitRepository::TABLE, [
            'crdate' => 1796126400, 'day' => 20261201, 'site' => 'main', 'kind' => 'pageview', 'page' => 5,
        ]);

        $this->setDate('2026-12-01 12:05:00');
        $aggregator->updateIfStale();
        self::assertSame(1, $this->daily()['20261201|main|site||0']['views']);

        $this->setDate('2026-12-01 12:11:00');
        $aggregator->updateIfStale();
        self::assertSame(2, $this->daily()['20261201|main|site||0']['views']);
    }

    #[Test]
    public function updateCatchesUpFromTheLastAggregatedDay(): void
    {
        $aggregator = $this->get(Aggregator::class);
        $aggregator->update();

        $this->setDate('2026-12-03 08:00:00');
        $days = $aggregator->update();

        self::assertSame([20261201, 20261202, 20261203], $days);
    }

    #[Test]
    public function dailyTotalsAreDeletedAfterTheirRetention(): void
    {
        // older than the raw data retention, so never rebuilt
        $this->get(ConnectionPool::class)->getConnectionForTable(Aggregator::DAILY_TABLE)->insert(Aggregator::DAILY_TABLE, [
            'day' => 20261020, 'site' => 'main', 'dimension' => 'site', 'views' => 9,
        ]);
        $aggregator = $this->get(Aggregator::class);

        $aggregator->update();
        self::assertArrayHasKey('20261020|main|site||0', $this->daily());

        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['rdlab_server_analytics']['dailyRetentionDays'] = '10';
        $aggregator->update();
        self::assertArrayNotHasKey('20261020|main|site||0', $this->daily());
        self::assertArrayHasKey('20261130|main|site||0', $this->daily());
    }
}
