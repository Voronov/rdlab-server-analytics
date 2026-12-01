<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'Server analytics',
    'description' => 'Cookieless, server-side page view statistics for TYPO3: counted in a PSR-15 middleware, no JavaScript, no cookies, no stored IP addresses. Backend module, page module summary and dashboard widgets.',
    'category' => 'module',
    'author' => 'RDLAB',
    'state' => 'beta',
    'version' => '0.1.0',
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.0-13.4.99',
            'php' => '8.2.0-8.5.99',
        ],
        'conflicts' => [],
        'suggests' => [
            'dashboard' => '',
            'redirects' => '',
            'scheduler' => '',
        ],
    ],
];
