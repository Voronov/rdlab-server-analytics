<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tracking;

use TYPO3\CMS\Core\Database\ConnectionPool;

final class HitRepository
{
    public const TABLE = 'tx_rdlabserveranalytics_hit';

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    public function add(Hit $hit): void
    {
        $this->connectionPool->getConnectionForTable(self::TABLE)->insert(self::TABLE, [
            'crdate' => $hit->timestamp,
            'day' => $hit->getDay(),
            'site' => mb_substr($hit->site, 0, 255),
            'kind' => $hit->kind,
            'page' => $hit->page,
            'language' => $hit->language,
            'page_type' => $hit->pageType,
            'path' => mb_substr($hit->path, 0, 1024),
            'browser' => $hit->browser,
            'os' => $hit->os,
            'device' => $hit->device,
            'country' => $hit->country,
            'region' => mb_substr($hit->region, 0, 100),
            'visitor' => $hit->visitor,
        ]);
    }
}
