<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RDLAB\ServerAnalytics\Backend\ChartRenderer;
use RDLAB\ServerAnalytics\Backend\CsvWriter;
use RDLAB\ServerAnalytics\Backend\PageTree;
use RDLAB\ServerAnalytics\Backend\SiteAccess;
use RDLAB\ServerAnalytics\Configuration\ExtensionSettings;
use RDLAB\ServerAnalytics\Statistics\Aggregator;
use RDLAB\ServerAnalytics\Statistics\Period;
use RDLAB\ServerAnalytics\Statistics\StatisticsRepository;
use RDLAB\ServerAnalytics\Tracking\GeoLocator;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Country\CountryProvider;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

/**
 * Backend module "Web > Analytics".
 *
 * The page selected in the page tree scopes the statistics: a site root shows the whole site
 * (with pages not found and technology), any other page its subtree. Without a page, an overview
 * of all sites the user may see.
 */
#[AsController]
final class AnalyticsController
{
    private const LLL = 'LLL:EXT:rdlab_server_analytics/Resources/Private/Language/locallang.xlf:';
    private const ITEMS_PER_PAGE = 25;
    private const TAB_PAGES = 'pages';
    private const TAB_NOT_FOUND = 'notfound';
    private const TAB_FORBIDDEN = 'forbidden';
    private const TAB_TECHNOLOGY = 'technology';
    private const TAB_COUNTRIES = 'countries';
    private const TAB_REGIONS = 'regions';
    private const SITE_TABS = [self::TAB_PAGES, self::TAB_NOT_FOUND, self::TAB_FORBIDDEN, self::TAB_TECHNOLOGY, self::TAB_COUNTRIES, self::TAB_REGIONS];
    private const SORTS = ['views', 'visitors', 'title'];

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly UriBuilder $uriBuilder,
        private readonly IconFactory $iconFactory,
        private readonly PageRenderer $pageRenderer,
        private readonly SiteFinder $siteFinder,
        private readonly Context $context,
        private readonly Aggregator $aggregator,
        private readonly StatisticsRepository $statistics,
        private readonly SiteAccess $siteAccess,
        private readonly PageTree $pageTree,
        private readonly ChartRenderer $chartRenderer,
        private readonly CsvWriter $csvWriter,
        private readonly ExtensionSettings $settings,
        private readonly GeoLocator $geoLocator,
        private readonly CountryProvider $countryProvider,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $id = max(0, (int)($params['id'] ?? 0));
        $period = Period::fromRequestValue($params['period'] ?? null, $this->today());
        $sort = in_array($params['sort'] ?? '', self::SORTS, true) ? (string)$params['sort'] : 'views';
        $state = [
            'id' => $id,
            'period' => $period->days,
            'tab' => in_array($params['tab'] ?? '', self::SITE_TABS, true) ? (string)$params['tab'] : self::TAB_PAGES,
            'sort' => $sort,
            'desc' => isset($params['desc']) ? (bool)$params['desc'] : $sort !== 'title',
            'page' => max(1, (int)($params['page'] ?? 1)),
        ];

        $this->aggregator->updateIfStale();
        $this->pageRenderer->addCssFile('EXT:rdlab_server_analytics/Resources/Public/Css/analytics.css');

        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($this->translate('module.title'));
        $view->assignMultiple([
            'state' => $state,
            'periodDays' => $period->days,
            'visitorsEnabled' => $this->settings->isVisitorTrackingEnabled(),
        ]);

        $action = (string)($params['action'] ?? '');
        if ($id === 0) {
            return $this->renderOverview($view, $state, $period, $action);
        }

        $pageRecord = BackendUtility::readPageAccess($id, $this->getBackendUser()->getPagePermsClause(Permission::PAGE_SHOW));
        if ($pageRecord === false) {
            $this->addDocHeader($view, $state, false);
            $view->assign('message', 'noAccess');
            return $view->renderResponse('Analytics/Index');
        }
        $view->getDocHeaderComponent()->setMetaInformation($pageRecord);

        try {
            $site = $this->siteFinder->getSiteByPageId($id);
        } catch (\Throwable) {
            $this->addDocHeader($view, $state, false);
            $view->assign('message', 'noSite');
            return $view->renderResponse('Analytics/Index');
        }

        return $this->renderScope($view, $state, $period, $site, $pageRecord, $action);
    }

    /**
     * @param array{id: int, period: int, tab: string, sort: string, desc: bool, page: int} $state
     */
    private function renderOverview(ModuleTemplate $view, array $state, Period $period, string $action): ResponseInterface
    {
        $sites = $this->siteAccess->accessibleSites();
        $identifiers = array_map(static fn(Site $site): string => $site->getIdentifier(), $sites);
        $series = $this->statistics->siteSeries($identifiers, $period);
        if ($action === 'csvDaily') {
            return $this->dailyCsvResponse('analytics-all-sites', $series);
        }
        $totals = $this->statistics->siteTotals($identifiers, $period);

        $rows = [];
        foreach ($sites as $site) {
            $rows[] = [
                'label' => $this->siteAccess->siteLabel($site->getIdentifier()),
                'identifier' => $site->getIdentifier(),
                'views' => $totals[$site->getIdentifier()]['views'] ?? 0,
                'visitors' => $totals[$site->getIdentifier()]['visitors'] ?? 0,
                'uri' => $this->moduleUri(['id' => $site->getRootPageId()] + $state),
            ];
        }
        $rows = $this->sortRows($rows, $state['sort'], $state['desc'], 'label');

        if ($action === 'csv') {
            return $this->csvResponse(
                'analytics-sites',
                ['site', 'views', 'visitors'],
                array_map(static fn(array $row): array => [$row['label'], $row['views'], $row['visitors']], $rows)
            );
        }

        $this->addDocHeader($view, $state, true);
        $view->assignMultiple([
            'mode' => 'overview',
            'summary' => $this->summary($series, $this->statistics->siteSeries($identifiers, $period->previous())),
            'chart' => $this->chart($series),
            'chartRange' => $this->chartRange($period),
            'sites' => $rows,
            'sortUris' => $this->sortUris($state),
        ]);
        return $view->renderResponse('Analytics/Index');
    }

    /**
     * @param array{id: int, period: int, tab: string, sort: string, desc: bool, page: int} $state
     * @param array<string, mixed> $pageRecord
     */
    private function renderScope(ModuleTemplate $view, array $state, Period $period, Site $site, array $pageRecord, string $action): ResponseInterface
    {
        $isSiteRoot = $site->getRootPageId() === $state['id'];
        if (!$isSiteRoot || !in_array($state['tab'], $this->siteTabs(), true)) {
            $state['tab'] = self::TAB_PAGES;
        }
        $pageIds = $isSiteRoot ? null : $this->pageTree->subtreeIds($state['id']);
        $identifier = $site->getIdentifier();
        $fileName = 'analytics-' . $identifier . ($isSiteRoot ? '' : '-page-' . $state['id']);

        $series = $isSiteRoot
            ? $this->statistics->siteSeries([$identifier], $period)
            : $this->statistics->pageSeries($identifier, $pageIds, $period);
        if ($action === 'csvDaily') {
            return $this->dailyCsvResponse($fileName, $series);
        }

        $rows = match ($state['tab']) {
            self::TAB_PAGES => $this->pageRows($identifier, $pageIds, $period, $state),
            self::TAB_NOT_FOUND => $this->itemRows(Aggregator::DIMENSION_NOT_FOUND, $identifier, $period, $state),
            self::TAB_FORBIDDEN => $this->itemRows(Aggregator::DIMENSION_FORBIDDEN, $identifier, $period, $state),
            self::TAB_COUNTRIES => $this->locationRows(Aggregator::DIMENSION_COUNTRY, $identifier, $period, $state),
            self::TAB_REGIONS => $this->locationRows(Aggregator::DIMENSION_REGION, $identifier, $period, $state),
            default => [],
        };

        if ($action === 'csv') {
            $fileName .= '-' . $state['tab'];
            return match ($state['tab']) {
                self::TAB_TECHNOLOGY => $this->csvResponse($fileName, ['dimension', 'value', 'views', 'visitors', 'share_percent'], $this->technologyCsvRows($identifier, $period)),
                self::TAB_PAGES => $this->csvResponse($fileName, ['page_uid', 'title', 'views', 'visitors'], array_map(
                    static fn(array $row): array => [$row['page'], $row['title'], $row['views'], $row['visitors']],
                    $rows
                )),
                self::TAB_COUNTRIES, self::TAB_REGIONS => $this->csvResponse($fileName, ['country_code', 'name', 'views', 'visitors', 'share_percent'], array_map(
                    static fn(array $row): array => [$row['code'], $row['title'], $row['views'], $row['visitors'], $row['share']],
                    $rows
                )),
                default => $this->csvResponse($fileName, ['path', 'requests', 'visitors'], array_map(
                    static fn(array $row): array => [$row['title'], $row['views'], $row['visitors']],
                    $rows
                )),
            };
        }

        $previous = $isSiteRoot
            ? $this->statistics->siteSeries([$identifier], $period->previous())
            : $this->statistics->pageSeries($identifier, $pageIds, $period->previous());

        $pageCount = max(1, (int)ceil(count($rows) / self::ITEMS_PER_PAGE));
        $state['page'] = min($state['page'], $pageCount);

        $this->addDocHeader($view, $state, true);
        $view->assignMultiple([
            'mode' => 'scope',
            'state' => $state,
            'isSiteRoot' => $isSiteRoot,
            'pageTitle' => (string)($pageRecord['title'] ?? ''),
            'siteLabel' => $this->siteAccess->siteLabel($identifier),
            'siteHost' => $site->getBase()->getHost(),
            'summary' => $this->summary($series, $previous),
            'notFoundTotal' => $isSiteRoot ? array_sum(array_column($this->statistics->items(Aggregator::DIMENSION_NOT_FOUND, [$identifier], $period), 'views')) : 0,
            'chart' => $this->chart($series),
            'chartRange' => $this->chartRange($period),
            'tabs' => $isSiteRoot ? $this->tabs($state) : [],
            'rows' => array_slice($rows, ($state['page'] - 1) * self::ITEMS_PER_PAGE, self::ITEMS_PER_PAGE),
            'rowCount' => count($rows),
            'offset' => ($state['page'] - 1) * self::ITEMS_PER_PAGE,
            'technology' => $state['tab'] === self::TAB_TECHNOLOGY ? $this->technology($identifier, $period) : [],
            'pagination' => $this->pagination($state, $pageCount),
            'sortUris' => $this->sortUris($state),
            'canCreateRedirect' => $this->canCreateRedirect(),
            'returnUrl' => $this->moduleUri($state),
            'geoAttribution' => $this->settings->isGeoLocationEnabled() && str_contains(strtolower($this->geoLocator->databaseType()), 'dbip'),
        ]);
        return $view->renderResponse('Analytics/Index');
    }

    /**
     * @return list<string>
     */
    private function siteTabs(): array
    {
        return $this->settings->isGeoLocationEnabled()
            ? self::SITE_TABS
            : array_values(array_diff(self::SITE_TABS, [self::TAB_COUNTRIES, self::TAB_REGIONS]));
    }

    /**
     * @param array{id: int, period: int, tab: string, sort: string, desc: bool, page: int} $state
     * @return list<array<string, mixed>>
     */
    private function locationRows(string $dimension, string $site, Period $period, array $state): array
    {
        $items = $this->statistics->items($dimension, [$site], $period);
        $total = max(1, array_sum(array_column($items, 'views')));
        $unknown = $this->translate('location.unknown');
        $rows = [];
        foreach ($items as $item) {
            [$code, $region] = array_pad(explode('|', $item['item'], 2), 2, '');
            $country = $code === '' ? $unknown : $this->countryName($code);
            $title = match (true) {
                $dimension === Aggregator::DIMENSION_COUNTRY || $code === '' => $country,
                $region === '' => $country . ' (' . $this->translate('location.unknownRegion') . ')',
                default => $region . ', ' . $country,
            };
            $rows[] = [
                'code' => $code,
                'title' => $title,
                'views' => $item['views'],
                'visitors' => $item['visitors'],
                'share' => round($item['views'] / $total * 100, 1),
            ];
        }
        return $this->sortRows($rows, $state['sort'], $state['desc'], 'title');
    }

    private function countryName(string $code): string
    {
        $country = $this->countryProvider->getByIsoCode($code);
        if ($country === null) {
            return $code;
        }
        $name = $this->getLanguageService()->sL($country->getLocalizedNameLabel());
        return $name !== '' ? $name : $country->getName();
    }

    /**
     * @return list<list<int|string|float>>
     */
    private function technologyCsvRows(string $site, Period $period): array
    {
        $rows = [];
        foreach ($this->technology($site, $period) as $dimension => $items) {
            foreach ($items as $item) {
                $rows[] = [$dimension, $item['item'], $item['views'], $item['visitors'], $item['share']];
            }
        }
        return $rows;
    }

    /**
     * @param array<int, array{views: int, visitors: int}> $series
     */
    private function dailyCsvResponse(string $name, array $series): ResponseInterface
    {
        $rows = [];
        foreach ($series as $day => $values) {
            $rows[] = [Period::toDate($day)->format('Y-m-d'), $values['views'], $values['visitors']];
        }
        return $this->csvResponse($name . '-daily', ['date', 'views', 'visitors'], $rows);
    }

    /**
     * @param list<int>|null $pageIds
     * @param array{id: int, period: int, tab: string, sort: string, desc: bool, page: int} $state
     * @return list<array<string, mixed>>
     */
    private function pageRows(string $site, ?array $pageIds, Period $period, array $state): array
    {
        $top = $this->statistics->topPages([$site], $pageIds, $period);
        $pages = $this->pageTree->pages(array_column($top, 'page'));
        $rows = [];
        foreach ($top as $row) {
            $page = $pages[$row['page']] ?? null;
            $rows[] = [
                'page' => $row['page'],
                'title' => $page['title'] ?? $this->translate('list.deletedPage', [$row['page']]),
                'exists' => $page !== null,
                'hidden' => $page['hidden'] ?? false,
                'views' => $row['views'],
                'visitors' => $row['visitors'],
                'uri' => $page !== null ? $this->moduleUri(['id' => $row['page'], 'tab' => self::TAB_PAGES, 'page' => 1] + $state) : '',
                'layoutUri' => $page !== null ? (string)$this->uriBuilder->buildUriFromRoute('web_layout', ['id' => $row['page']]) : '',
            ];
        }
        return $this->sortRows($rows, $state['sort'], $state['desc'], 'title');
    }

    /**
     * @param array{id: int, period: int, tab: string, sort: string, desc: bool, page: int} $state
     * @return list<array<string, mixed>>
     */
    private function itemRows(string $dimension, string $site, Period $period, array $state): array
    {
        $rows = array_map(static fn(array $row): array => [
            'title' => $row['item'],
            'views' => $row['views'],
            'visitors' => $row['visitors'],
        ], $this->statistics->items($dimension, [$site], $period));
        return $this->sortRows($rows, $state['sort'], $state['desc'], 'title');
    }

    /**
     * @return array<string, list<array{item: string, views: int, visitors: int, share: float}>>
     */
    private function technology(string $site, Period $period): array
    {
        $result = [];
        foreach ([Aggregator::DIMENSION_DEVICE, Aggregator::DIMENSION_BROWSER, Aggregator::DIMENSION_OS] as $dimension) {
            $items = $this->statistics->items($dimension, [$site], $period);
            $total = max(1, array_sum(array_column($items, 'views')));
            $result[$dimension] = array_map(static fn(array $item): array => [
                'item' => $item['item'],
                'views' => $item['views'],
                'visitors' => $item['visitors'],
                'share' => round($item['views'] / $total * 100, 1),
            ], $items);
        }
        return $result;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $rows, string $sort, bool $descending, string $titleKey): array
    {
        $key = $sort === 'title' ? $titleKey : $sort;
        usort($rows, static function (array $a, array $b) use ($key, $descending, $titleKey): int {
            $result = is_string($a[$key]) ? strnatcasecmp($a[$key], (string)$b[$key]) : $a[$key] <=> $b[$key];
            if ($descending) {
                $result = -$result;
            }
            return $result !== 0 ? $result : strnatcasecmp((string)$a[$titleKey], (string)$b[$titleKey]);
        });
        return $rows;
    }

    /**
     * @param array<int, array{views: int, visitors: int}> $series
     * @param array<int, array{views: int, visitors: int}> $previous
     * @return array<string, int|bool|string>
     */
    private function summary(array $series, array $previous): array
    {
        $views = array_sum(array_column($series, 'views'));
        $previousViews = array_sum(array_column($previous, 'views'));
        $change = $previousViews > 0 ? round(($views - $previousViews) / $previousViews * 100, 1) : null;
        return [
            'views' => $views,
            'visitors' => array_sum(array_column($series, 'visitors')),
            'perDay' => count($series) > 0 ? (int)round($views / count($series)) : 0,
            'hasChange' => $change !== null,
            'changeNegative' => $change !== null && $change < 0,
            'changeLabel' => $change === null ? '' : ($change > 0 ? '+' : '') . number_format($change, 1, '.', ''),
        ];
    }

    /**
     * @param array<int, array{views: int, visitors: int}> $series
     */
    private function chart(array $series): string
    {
        $withVisitors = $this->settings->isVisitorTrackingEnabled();
        return $this->chartRenderer->render(
            $series,
            $withVisitors,
            $this->translate($withVisitors ? 'chart.tooltip.visitors' : 'chart.tooltip')
        );
    }

    /**
     * @return array{from: string, to: string}
     */
    private function chartRange(Period $period): array
    {
        return [
            'from' => Period::toDate($period->from)->format('d.m.Y'),
            'to' => Period::toDate($period->to)->format('d.m.Y'),
        ];
    }

    /**
     * @param array{id: int, period: int, tab: string, sort: string, desc: bool, page: int} $state
     * @return list<array{key: string, uri: string, active: bool}>
     */
    private function tabs(array $state): array
    {
        return array_map(fn(string $tab): array => [
            'key' => $tab,
            'uri' => $this->moduleUri(['tab' => $tab, 'page' => 1, 'sort' => 'views', 'desc' => true] + $state),
            'active' => $tab === $state['tab'],
        ], $this->siteTabs());
    }

    /**
     * @param array{id: int, period: int, tab: string, sort: string, desc: bool, page: int} $state
     * @return array<string, string>
     */
    private function sortUris(array $state): array
    {
        $result = [];
        foreach (self::SORTS as $sort) {
            $descending = $state['sort'] === $sort ? !$state['desc'] : $sort !== 'title';
            $result[$sort] = $this->moduleUri(['sort' => $sort, 'desc' => $descending, 'page' => 1] + $state);
        }
        return $result;
    }

    /**
     * @param array{id: int, period: int, tab: string, sort: string, desc: bool, page: int} $state
     * @return array<string, mixed>
     */
    private function pagination(array $state, int $pageCount): array
    {
        $current = $state['page'];
        $window = [];
        for ($page = max(1, $current - 3); $page <= min($pageCount, $current + 3); $page++) {
            $window[] = ['page' => $page, 'uri' => $this->moduleUri(['page' => $page] + $state), 'current' => $page === $current];
        }
        return [
            'current' => $current,
            'pageCount' => $pageCount,
            'window' => $window,
            'firstUri' => $current > 1 ? $this->moduleUri(['page' => 1] + $state) : '',
            'previousUri' => $current > 1 ? $this->moduleUri(['page' => $current - 1] + $state) : '',
            'nextUri' => $current < $pageCount ? $this->moduleUri(['page' => $current + 1] + $state) : '',
            'lastUri' => $current < $pageCount ? $this->moduleUri(['page' => $pageCount] + $state) : '',
        ];
    }

    /**
     * @param array{id: int, period: int, tab: string, sort: string, desc: bool, page: int} $state
     */
    private function addDocHeader(ModuleTemplate $view, array $state, bool $withCsv): void
    {
        $docHeader = $view->getDocHeaderComponent();
        $menu = $docHeader->getMenuRegistry()->makeMenu();
        $menu->setIdentifier('rdlabServerAnalyticsPeriod');
        $menu->setLabel($this->translate('period.label'));
        foreach (Period::ALLOWED_DAYS as $days) {
            $menu->addMenuItem(
                $menu->makeMenuItem()
                    ->setTitle($this->translate('period.days', [$days]))
                    ->setHref($this->moduleUri(['period' => $days, 'page' => 1] + $state))
                    ->setActive($days === $state['period'])
            );
        }
        $docHeader->getMenuRegistry()->addMenu($menu);

        $buttonBar = $docHeader->getButtonBar();
        if ($withCsv) {
            $buttonBar->addButton(
                $buttonBar->makeLinkButton()
                    ->setHref($this->moduleUri(['action' => 'csv'] + $state))
                    ->setTitle($this->translate('button.csv'))
                    ->setShowLabelText(true)
                    ->setIcon($this->iconFactory->getIcon('actions-download', IconSize::SMALL)),
                ButtonBar::BUTTON_POSITION_LEFT,
                1
            );
            $buttonBar->addButton(
                $buttonBar->makeLinkButton()
                    ->setHref($this->moduleUri(['action' => 'csvDaily'] + $state))
                    ->setTitle($this->translate('button.csvDaily'))
                    ->setShowLabelText(true)
                    ->setIcon($this->iconFactory->getIcon('actions-calendar', IconSize::SMALL)),
                ButtonBar::BUTTON_POSITION_LEFT,
                2
            );
        }
        $buttonBar->addButton(
            $buttonBar->makeLinkButton()
                ->setHref($this->moduleUri($state))
                ->setTitle($this->translate('button.reload'))
                ->setIcon($this->iconFactory->getIcon('actions-refresh', IconSize::SMALL)),
            ButtonBar::BUTTON_POSITION_RIGHT,
            1
        );
        $buttonBar->addButton(
            $buttonBar->makeShortcutButton()
                ->setRouteIdentifier(SiteAccess::MODULE)
                ->setDisplayName($this->translate('module.title'))
                ->setArguments(['id' => $state['id'], 'period' => $state['period'], 'tab' => $state['tab']]),
            ButtonBar::BUTTON_POSITION_RIGHT,
            2
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function moduleUri(array $arguments): string
    {
        $arguments['desc'] = (int)(bool)($arguments['desc'] ?? false);
        if (($arguments['page'] ?? 1) === 1) {
            unset($arguments['page']);
        }
        return (string)$this->uriBuilder->buildUriFromRoute(SiteAccess::MODULE, $arguments);
    }

    /**
     * @param list<string> $header
     * @param list<list<int|float|string>> $rows
     */
    private function csvResponse(string $name, array $header, array $rows): ResponseInterface
    {
        $fileName = preg_replace('/[^a-z0-9_-]+/i', '-', $name) . '-' . date('Y-m-d') . '.csv';
        $response = new Response();
        $response->getBody()->write($this->csvWriter->toString($header, $rows));
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $fileName . '"');
    }

    private function canCreateRedirect(): bool
    {
        $user = $this->getBackendUser();
        return ExtensionManagementUtility::isLoaded('redirects')
            && ($user->isAdmin() || $user->check('tables_modify', 'sys_redirect'));
    }

    private function today(): \DateTimeImmutable
    {
        return Period::dayStart((int)$this->context->getPropertyFromAspect('date', 'timestamp', time()));
    }

    /**
     * @param list<int|string> $arguments
     */
    private function translate(string $key, array $arguments = []): string
    {
        $label = $this->getLanguageService()->sL(self::LLL . $key);
        return $arguments === [] ? $label : vsprintf($label, $arguments);
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }

    private function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}
