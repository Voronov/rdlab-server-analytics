<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Statistics;

use RDLAB\ServerAnalytics\Configuration\ExtensionSettings;
use RDLAB\ServerAnalytics\Tracking\Hit;
use RDLAB\ServerAnalytics\Tracking\HitRepository;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Registry;

/**
 * Turns raw hits into daily totals. A day is always rebuilt as a whole (delete + insert),
 * so running it again, e.g. for today, is safe.
 */
final class Aggregator
{
    public const DAILY_TABLE = 'tx_rdlabserveranalytics_daily';

    public const DIMENSION_SITE = 'site';
    public const DIMENSION_PAGE = 'page';
    public const DIMENSION_DEVICE = 'device';
    public const DIMENSION_BROWSER = 'browser';
    public const DIMENSION_OS = 'os';
    public const DIMENSION_COUNTRY = 'country';
    /** item = "<country code>|<region name>" */
    public const DIMENSION_REGION = 'region';
    public const DIMENSION_NOT_FOUND = 'notfound';
    public const DIMENSION_FORBIDDEN = 'forbidden';

    private const REGISTRY_NAMESPACE = 'tx_rdlabserveranalytics';
    private const REGISTRY_AGGREGATED_UNTIL = 'aggregatedUntil';
    private const REGISTRY_LAST_RUN = 'lastAggregation';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly Registry $registry,
        private readonly Context $context,
        private readonly ExtensionSettings $settings,
    ) {}

    /**
     * Brings the daily totals up to date unless that happened less than $maxAgeSeconds ago.
     */
    public function updateIfStale(int $maxAgeSeconds = 600): void
    {
        $lastRun = (int)$this->registry->get(self::REGISTRY_NAMESPACE, self::REGISTRY_LAST_RUN, 0);
        if ($this->now() - $lastRun < $maxAgeSeconds) {
            return;
        }
        $this->update();
    }

    /**
     * Rebuilds every day since the last run (that day included, it may have been incomplete), then purges old data.
     *
     * @param int $forceDays rebuild at least the last N days
     * @return list<int> the rebuilt days
     */
    public function update(int $forceDays = 0): array
    {
        $today = $this->today();
        $start = (int)$this->registry->get(self::REGISTRY_NAMESPACE, self::REGISTRY_AGGREGATED_UNTIL, 0);
        if ($start === 0) {
            $start = $this->oldestRawDay() ?? (int)$today->format('Ymd');
        }
        if ($forceDays > 0) {
            $start = min($start, (int)$today->modify('-' . ($forceDays - 1) . ' days')->format('Ymd'));
        }
        $start = max($start, $this->rawCutoffDay());

        $days = [];
        $day = Period::toDate($start);
        while ($day <= $today) {
            $this->aggregateDay((int)$day->format('Ymd'));
            $days[] = (int)$day->format('Ymd');
            $day = $day->modify('+1 day');
        }

        $this->registry->set(self::REGISTRY_NAMESPACE, self::REGISTRY_AGGREGATED_UNTIL, (int)$today->format('Ymd'));
        $this->registry->set(self::REGISTRY_NAMESPACE, self::REGISTRY_LAST_RUN, $this->now());
        $this->purge();

        return $days;
    }

    public function aggregateDay(int $day): void
    {
        if ($day < $this->rawCutoffDay()) {
            // raw hits of that day are gone, rebuilding would wipe its totals
            return;
        }
        $rows = array_merge(
            $this->group($day, Hit::KIND_PAGEVIEW, self::DIMENSION_SITE, []),
            $this->group($day, Hit::KIND_PAGEVIEW, self::DIMENSION_PAGE, ['page', 'language']),
            $this->group($day, Hit::KIND_PAGEVIEW, self::DIMENSION_DEVICE, ['device']),
            $this->group($day, Hit::KIND_PAGEVIEW, self::DIMENSION_BROWSER, ['browser']),
            $this->group($day, Hit::KIND_PAGEVIEW, self::DIMENSION_OS, ['os']),
            $this->group($day, Hit::KIND_PAGEVIEW, self::DIMENSION_COUNTRY, ['country']),
            $this->group($day, Hit::KIND_PAGEVIEW, self::DIMENSION_REGION, ['country', 'region']),
            $this->group($day, Hit::KIND_NOT_FOUND, self::DIMENSION_NOT_FOUND, ['path']),
            $this->group($day, Hit::KIND_FORBIDDEN, self::DIMENSION_FORBIDDEN, ['path']),
        );

        $connection = $this->connectionPool->getConnectionForTable(self::DAILY_TABLE);
        $connection->transactional(static function (Connection $connection) use ($day, $rows): void {
            $connection->delete(self::DAILY_TABLE, ['day' => $day]);
            foreach (array_chunk($rows, 500) as $chunk) {
                $connection->bulkInsert(
                    self::DAILY_TABLE,
                    $chunk,
                    ['day', 'site', 'dimension', 'item', 'page', 'language', 'views', 'visitors'],
                    [Connection::PARAM_INT, Connection::PARAM_STR, Connection::PARAM_STR, Connection::PARAM_STR, Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT]
                );
            }
        });
    }

    /**
     * @return array{raw: int, daily: int}
     */
    public function purge(): array
    {
        $raw = $this->connectionPool->getQueryBuilderForTable(HitRepository::TABLE);
        $deletedRaw = $raw->delete(HitRepository::TABLE)
            ->where($raw->expr()->lt('day', $raw->createNamedParameter($this->rawCutoffDay(), Connection::PARAM_INT)))
            ->executeStatement();

        $deletedDaily = 0;
        $retention = $this->settings->getDailyRetentionDays();
        if ($retention > 0) {
            $cutoff = (int)$this->today()->modify('-' . $retention . ' days')->format('Ymd');
            $daily = $this->connectionPool->getQueryBuilderForTable(self::DAILY_TABLE);
            $deletedDaily = $daily->delete(self::DAILY_TABLE)
                ->where($daily->expr()->lt('day', $daily->createNamedParameter($cutoff, Connection::PARAM_INT)))
                ->executeStatement();
        }

        return ['raw' => (int)$deletedRaw, 'daily' => (int)$deletedDaily];
    }

    /**
     * Oldest day that still has complete raw data.
     */
    public function rawCutoffDay(): int
    {
        return (int)$this->today()->modify('-' . $this->settings->getRawRetentionDays() . ' days')->format('Ymd');
    }

    /**
     * @param list<string> $columns
     * @return list<list<int|string>>
     */
    private function group(int $day, string $kind, string $dimension, array $columns): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(HitRepository::TABLE);
        $visitor = $queryBuilder->quoteIdentifier('visitor');
        $queryBuilder
            ->select('site')
            ->addSelectLiteral('COUNT(*) AS ' . $queryBuilder->quoteIdentifier('views'))
            ->addSelectLiteral('COUNT(DISTINCT CASE WHEN ' . $visitor . " <> '' THEN " . $visitor . ' END) AS ' . $queryBuilder->quoteIdentifier('visitors'))
            ->from(HitRepository::TABLE)
            ->where(
                $queryBuilder->expr()->eq('day', $queryBuilder->createNamedParameter($day, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('kind', $queryBuilder->createNamedParameter($kind))
            )
            ->groupBy('site');
        foreach ($columns as $column) {
            $queryBuilder->addSelect($column)->addGroupBy($column);
        }

        $rows = [];
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            $item = match ($dimension) {
                self::DIMENSION_SITE, self::DIMENSION_PAGE => '',
                self::DIMENSION_REGION => (string)$row['country'] . '|' . (string)$row['region'],
                default => (string)$row[$columns[0]],
            };
            $rows[] = [
                $day,
                (string)$row['site'],
                $dimension,
                $item,
                (int)($row['page'] ?? 0),
                (int)($row['language'] ?? 0),
                (int)$row['views'],
                (int)$row['visitors'],
            ];
        }
        return $rows;
    }

    private function oldestRawDay(): ?int
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(HitRepository::TABLE);
        $day = $queryBuilder->selectLiteral('MIN(' . $queryBuilder->quoteIdentifier('day') . ')')
            ->from(HitRepository::TABLE)
            ->executeQuery()
            ->fetchOne();
        return $day === null || $day === false || (int)$day === 0 ? null : (int)$day;
    }

    private function today(): \DateTimeImmutable
    {
        return Period::dayStart($this->now());
    }

    private function now(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp', time());
    }
}
