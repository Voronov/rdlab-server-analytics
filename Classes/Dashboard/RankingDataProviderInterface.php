<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Dashboard;

interface RankingDataProviderInterface
{
    /**
     * @return list<array{label: string, sublabel: string, value: int}>
     */
    public function getRows(): array;
}
