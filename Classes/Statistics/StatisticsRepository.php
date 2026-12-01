<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Statistics;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;

/**
 * Read access to the daily totals.
 *
 * "visitors" are counted once per day, so over a period they are the sum of daily unique visitors.
 */
final class StatisticsRepository
{
    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * Views and visitors per day for whole sites. Days without data are filled with 0.
     *
     * @param list<string> $sites
     * @return array<int, array{views: int, visitors: int}>
     */
    public function siteSeries(array $sites, Period $period): array
    {
        $queryBuilder = $this->dailyQuery(Aggregator::DIMENSION_SITE, $sites, $period);
        return $this->series($queryBuilder, $period);
    }

    /**
     * Views and visitors per day for one site, optionally limited to some pages.
     *
     * @param list<int>|null $pageIds
     * @return array<int, array{views: int, visitors: int}>
     */
    public function pageSeries(string $site, ?array $pageIds, Period $period): array
    {
        $queryBuilder = $this->dailyQuery(Aggregator::DIMENSION_PAGE, [$site], $period);
        $this->restrictPages($queryBuilder, $pageIds);
        return $this->series($queryBuilder, $period);
    }

    /**
     * @param list<string> $sites
     * @param list<int>|null $pageIds
     * @return list<array{site: string, page: int, views: int, visitors: int}>
     */
    public function topPages(array $sites, ?array $pageIds, Period $period, int $limit = 0): array
    {
        $queryBuilder = $this->dailyQuery(Aggregator::DIMENSION_PAGE, $sites, $period);
        $this->restrictPages($queryBuilder, $pageIds);
        $queryBuilder
            ->select('site', 'page')
            ->addSelectLiteral($this->sum($queryBuilder, 'views'), $this->sum($queryBuilder, 'visitors'))
            ->groupBy('site', 'page')
            ->orderBy('views', 'DESC')
            ->addOrderBy('page', 'ASC');
        if ($limit > 0) {
            $queryBuilder->setMaxResults($limit);
        }
        return array_map(static fn(array $row): array => [
            'site' => (string)$row['site'],
            'page' => (int)$row['page'],
            'views' => (int)$row['views'],
            'visitors' => (int)$row['visitors'],
        ], $queryBuilder->executeQuery()->fetchAllAssociative());
    }

    /**
     * Totals per item of a dimension (device, browser, os, notfound, forbidden).
     *
     * @param list<string> $sites
     * @return list<array{site: string, item: string, views: int, visitors: int}>
     */
    public function items(string $dimension, array $sites, Period $period, bool $perSite = false, int $limit = 0): array
    {
        $queryBuilder = $this->dailyQuery($dimension, $sites, $period);
        $queryBuilder
            ->select('item')
            ->addSelectLiteral($this->sum($queryBuilder, 'views'), $this->sum($queryBuilder, 'visitors'))
            ->groupBy('item')
            ->orderBy('views', 'DESC')
            ->addOrderBy('item', 'ASC');
        if ($perSite) {
            $queryBuilder->addSelect('site')->addGroupBy('site');
        }
        if ($limit > 0) {
            $queryBuilder->setMaxResults($limit);
        }
        return array_map(static fn(array $row): array => [
            'site' => (string)($row['site'] ?? ''),
            'item' => (string)$row['item'],
            'views' => (int)$row['views'],
            'visitors' => (int)$row['visitors'],
        ], $queryBuilder->executeQuery()->fetchAllAssociative());
    }

    /**
     * @param list<string> $sites
     * @return array<string, array{views: int, visitors: int}> per site identifier, most views first
     */
    public function siteTotals(array $sites, Period $period): array
    {
        $queryBuilder = $this->dailyQuery(Aggregator::DIMENSION_SITE, $sites, $period);
        $queryBuilder
            ->select('site')
            ->addSelectLiteral($this->sum($queryBuilder, 'views'), $this->sum($queryBuilder, 'visitors'))
            ->groupBy('site')
            ->orderBy('views', 'DESC');
        $result = [];
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            $result[(string)$row['site']] = ['views' => (int)$row['views'], 'visitors' => (int)$row['visitors']];
        }
        return $result;
    }

    /**
     * @param list<string> $sites
     */
    private function dailyQuery(string $dimension, array $sites, Period $period): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(Aggregator::DAILY_TABLE);
        $queryBuilder
            ->from(Aggregator::DAILY_TABLE)
            ->where(
                $queryBuilder->expr()->eq('dimension', $queryBuilder->createNamedParameter($dimension)),
                $queryBuilder->expr()->gte('day', $queryBuilder->createNamedParameter($period->from, Connection::PARAM_INT)),
                $queryBuilder->expr()->lte('day', $queryBuilder->createNamedParameter($period->to, Connection::PARAM_INT)),
                $queryBuilder->expr()->in('site', $queryBuilder->createNamedParameter($sites === [] ? [''] : $sites, Connection::PARAM_STR_ARRAY))
            );
        return $queryBuilder;
    }

    /**
     * @param list<int>|null $pageIds
     */
    private function restrictPages(QueryBuilder $queryBuilder, ?array $pageIds): void
    {
        if ($pageIds !== null) {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->in('page', $queryBuilder->createNamedParameter($pageIds === [] ? [0] : $pageIds, Connection::PARAM_INT_ARRAY))
            );
        }
    }

    /**
     * @return array<int, array{views: int, visitors: int}>
     */
    private function series(QueryBuilder $queryBuilder, Period $period): array
    {
        $queryBuilder
            ->select('day')
            ->addSelectLiteral($this->sum($queryBuilder, 'views'), $this->sum($queryBuilder, 'visitors'))
            ->groupBy('day');

        $result = array_fill_keys($period->dayList(), ['views' => 0, 'visitors' => 0]);
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            $result[(int)$row['day']] = ['views' => (int)$row['views'], 'visitors' => (int)$row['visitors']];
        }
        return $result;
    }

    private function sum(QueryBuilder $queryBuilder, string $column): string
    {
        return 'SUM(' . $queryBuilder->quoteIdentifier($column) . ') AS ' . $queryBuilder->quoteIdentifier($column);
    }
}
