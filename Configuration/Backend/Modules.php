<?php

use RDLAB\ServerAnalytics\Controller\AnalyticsController;

return [
    'web_rdlab_server_analytics' => [
        'parent' => 'web',
        'position' => ['after' => 'web_info'],
        'access' => 'user',
        'workspaces' => 'live',
        'path' => '/module/web/server-analytics',
        'iconIdentifier' => 'rdlab-server-analytics-module',
        'labels' => 'LLL:EXT:rdlab_server_analytics/Resources/Private/Language/locallang_mod.xlf',
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'routes' => [
            '_default' => [
                'target' => AnalyticsController::class . '::handleRequest',
            ],
        ],
    ],
];
