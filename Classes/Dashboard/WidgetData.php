<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Dashboard;

use RDLAB\ServerAnalytics\Backend\PageTree;
use RDLAB\ServerAnalytics\Backend\SiteAccess;
use RDLAB\ServerAnalytics\Statistics\Aggregator;
use RDLAB\ServerAnalytics\Statistics\Period;
use RDLAB\ServerAnalytics\Statistics\StatisticsRepository;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Country\CountryProvider;
use TYPO3\CMS\Dashboard\WidgetApi;
use TYPO3\CMS\Dashboard\Widgets\ChartDataProviderInterface;
use TYPO3\CMS\Dashboard\Widgets\NumberWithIconDataProviderInterface;

/**
 * Data of all dashboard widgets, limited to the sites the current user may see.
 * The widget variant is chosen in Configuration/Services.php.
 */
final class WidgetData implements ChartDataProviderInterface, NumberWithIconDataProviderInterface, RankingDataProviderInterface
{
    public const VIEWS_PER_DAY = 'viewsPerDay';
    public const VIEWS_LAST_WEEK = 'viewsLastWeek';
    public const TOP_PAGES = 'topPages';
    public const NOT_FOUND = 'notFound';
    public const SITES = 'sites';
    public const COUNTRIES = 'countries';

    private const LIMIT = 10;

    public function __construct(
        private readonly string $variant,
        private readonly StatisticsRepository $statistics,
        private readonly Aggregator $aggregator,
        private readonly SiteAccess $siteAccess,
        private readonly PageTree $pageTree,
        private readonly Context $context,
        private readonly CountryProvider $countryProvider,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getChartData(): array
    {
        $series = $this->statistics->siteSeries($this->sites(), $this->period(30));
        return [
            'labels' => array_map(static fn(int $day): string => Period::toDate($day)->format('d.m.'), array_keys($series)),
            'datasets' => [
                [
                    'label' => $this->getLanguageService()->sL('LLL:EXT:rdlab_server_analytics/Resources/Private/Language/locallang.xlf:summary.views'),
                    'backgroundColor' => WidgetApi::getDefaultChartColors()[0],
                    'data' => array_column($series, 'views'),
                ],
            ],
        ];
    }

    public function getNumber(): int
    {
        return array_sum(array_column($this->statistics->siteSeries($this->sites(), $this->period(7)), 'views'));
    }

    public function getRows(): array
    {
        return match ($this->variant) {
            self::TOP_PAGES => $this->topPages(),
            self::NOT_FOUND => $this->notFound(),
            self::COUNTRIES => $this->countries(),
            default => $this->siteRanking(),
        };
    }

    /**
     * @return list<array{label: string, sublabel: string, value: int}>
     */
    private function topPages(): array
    {
        $top = $this->statistics->topPages($this->sites(), null, $this->period(7), self::LIMIT);
        $pages = $this->pageTree->pages(array_column($top, 'page'));
        return array_map(fn(array $row): array => [
            'label' => $pages[$row['page']]['title'] ?? ('#' . $row['page']),
            'sublabel' => $this->siteAccess->siteLabel($row['site']),
            'value' => $row['views'],
        ], $top);
    }

    /**
     * @return list<array{label: string, sublabel: string, value: int}>
     */
    private function notFound(): array
    {
        return array_map(fn(array $row): array => [
            'label' => $row['item'],
            'sublabel' => $this->siteAccess->siteLabel($row['site']),
            'value' => $row['views'],
        ], $this->statistics->items(Aggregator::DIMENSION_NOT_FOUND, $this->sites(), $this->period(7), true, self::LIMIT));
    }

    /**
     * @return list<array{label: string, sublabel: string, value: int}>
     */
    private function countries(): array
    {
        $rows = [];
        foreach ($this->statistics->items(Aggregator::DIMENSION_COUNTRY, $this->sites(), $this->period(30), false, self::LIMIT) as $row) {
            $country = $row['item'] !== '' ? $this->countryProvider->getByIsoCode($row['item']) : null;
            $label = $country !== null ? $this->getLanguageService()->sL($country->getLocalizedNameLabel()) : '';
            $rows[] = [
                'label' => $label !== '' ? $label : ($row['item'] !== '' ? $row['item'] : '?'),
                'sublabel' => $row['item'],
                'value' => $row['views'],
            ];
        }
        return $rows;
    }

    /**
     * @return list<array{label: string, sublabel: string, value: int}>
     */
    private function siteRanking(): array
    {
        $rows = [];
        foreach ($this->statistics->siteTotals($this->sites(), $this->period(30)) as $site => $totals) {
            $rows[] = ['label' => $this->siteAccess->siteLabel($site), 'sublabel' => '', 'value' => $totals['views']];
        }
        return $rows;
    }

    /**
     * @return list<string>
     */
    private function sites(): array
    {
        $this->aggregator->updateIfStale();
        return $this->siteAccess->accessibleSiteIdentifiers();
    }

    private function period(int $days): Period
    {
        return Period::lastDays($days, Period::dayStart((int)$this->context->getPropertyFromAspect('date', 'timestamp', time())));
    }

    private function getLanguageService(): \TYPO3\CMS\Core\Localization\LanguageService
    {
        return $GLOBALS['LANG'];
    }
}
