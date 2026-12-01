<?php

declare(strict_types=1);

use RDLAB\ServerAnalytics\Dashboard\RankingWidget;
use RDLAB\ServerAnalytics\Dashboard\WidgetData;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use TYPO3\CMS\Backend\View\BackendViewFactory;
use TYPO3\CMS\Dashboard\WidgetRegistry;
use TYPO3\CMS\Dashboard\Widgets\BarChartWidget;
use TYPO3\CMS\Dashboard\Widgets\NumberWithIconWidget;

return static function (ContainerConfigurator $configurator, ContainerBuilder $containerBuilder): void {
    // registering widgets without EXT:dashboard would break the container
    if (!$containerBuilder->hasDefinition(WidgetRegistry::class)) {
        return;
    }

    $lll = 'LLL:EXT:rdlab_server_analytics/Resources/Private/Language/locallang.xlf:';
    $services = $configurator->services();
    $services->defaults()->autowire()->autoconfigure();

    $widgets = [
        WidgetData::VIEWS_PER_DAY => [BarChartWidget::class, 'content-widget-chart-bar', 'medium', 'medium', []],
        WidgetData::VIEWS_LAST_WEEK => [NumberWithIconWidget::class, 'content-widget-number', 'small', 'small', [
            'title' => $lll . 'widget.viewsLastWeek.title',
            'subtitle' => $lll . 'widget.viewsLastWeek.subtitle',
            'icon' => 'content-widget-number',
        ]],
        WidgetData::TOP_PAGES => [RankingWidget::class, 'content-widget-list', 'medium', 'small', []],
        WidgetData::NOT_FOUND => [RankingWidget::class, 'content-widget-list', 'medium', 'small', []],
        WidgetData::SITES => [RankingWidget::class, 'content-widget-list', 'medium', 'small', []],
        WidgetData::COUNTRIES => [RankingWidget::class, 'content-widget-list', 'medium', 'small', []],
    ];

    foreach ($widgets as $variant => [$class, $icon, $height, $width, $options]) {
        $dataId = 'rdlab.serveranalytics.widgetData.' . $variant;
        $services->set($dataId, WidgetData::class)->arg('$variant', $variant);

        $services->set('dashboard.widget.rdlabServerAnalytics.' . $variant)
            ->class($class)
            ->arg('$dataProvider', new Reference($dataId))
            ->arg('$backendViewFactory', new Reference(BackendViewFactory::class))
            ->arg('$options', $options)
            ->tag('dashboard.widget', [
                'identifier' => 'rdlabServerAnalytics' . ucfirst($variant),
                'groupNames' => 'rdlabServerAnalytics',
                'title' => $lll . 'widget.' . $variant . '.title',
                'description' => $lll . 'widget.' . $variant . '.description',
                'iconIdentifier' => $icon,
                'height' => $height,
                'width' => $width,
            ]);
    }
};
