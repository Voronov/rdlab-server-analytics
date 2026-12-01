<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Backend;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

/**
 * Page ids of a subtree and page titles, hidden pages included (they may still have statistics).
 */
final class PageTree
{
    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * @return list<int> the page and all pages below it (default language)
     */
    public function subtreeIds(int $pageId, int $maxDepth = 99): array
    {
        $result = [$pageId];
        $level = [$pageId];
        for ($depth = 0; $depth < $maxDepth && $level !== []; $depth++) {
            $children = [];
            foreach (array_chunk($level, 500) as $chunk) {
                $queryBuilder = $this->queryBuilder();
                $rows = $queryBuilder
                    ->select('uid')
                    ->from('pages')
                    ->where(
                        $queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                        $queryBuilder->expr()->eq('sys_language_uid', 0)
                    )
                    ->executeQuery()
                    ->fetchFirstColumn();
                foreach ($rows as $uid) {
                    $children[] = (int)$uid;
                }
            }
            $children = array_values(array_diff($children, $result));
            $result = array_merge($result, $children);
            $level = $children;
        }
        return $result;
    }

    /**
     * @param list<int> $pageIds
     * @return array<int, array{title: string, doktype: int, hidden: bool}>
     */
    public function pages(array $pageIds): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($pageIds)), 500) as $chunk) {
            $queryBuilder = $this->queryBuilder();
            $rows = $queryBuilder
                ->select('uid', 'title', 'doktype', 'hidden')
                ->from('pages')
                ->where($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)))
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($rows as $row) {
                $result[(int)$row['uid']] = [
                    'title' => (string)$row['title'],
                    'doktype' => (int)$row['doktype'],
                    'hidden' => (bool)$row['hidden'],
                ];
            }
        }
        return $result;
    }

    private function queryBuilder(): \TYPO3\CMS\Core\Database\Query\QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $queryBuilder;
    }
}
