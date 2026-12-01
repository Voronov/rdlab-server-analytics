<?php

use RDLAB\ServerAnalytics\Middleware\PageviewCollector;
use RDLAB\ServerAnalytics\Middleware\PageviewTracker;

return [
    'frontend' => [
        // outer: sees the final status code, also of pages not found
        'rdlab/server-analytics/tracker' => [
            'target' => PageviewTracker::class,
            'after' => [
                'typo3/cms-frontend/site',
                'typo3/cms-frontend/backend-user-authentication',
                'typo3/cms-frontend/authentication',
            ],
            'before' => [
                'typo3/cms-frontend/page-resolver',
            ],
        ],
        // inner: knows the resolved page
        'rdlab/server-analytics/collector' => [
            'target' => PageviewCollector::class,
            'after' => [
                'typo3/cms-frontend/page-argument-validator',
            ],
            'before' => [
                'typo3/cms-frontend/tsfe',
            ],
        ],
    ],
];
