<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\EventListener;

use Psr\Log\LoggerInterface;
use RDLAB\ServerAnalytics\Backend\ChartRenderer;
use RDLAB\ServerAnalytics\Backend\SiteAccess;
use RDLAB\ServerAnalytics\Configuration\ExtensionSettings;
use RDLAB\ServerAnalytics\Statistics\Aggregator;
use RDLAB\ServerAnalytics\Statistics\Period;
use RDLAB\ServerAnalytics\Statistics\StatisticsRepository;
use TYPO3\CMS\Backend\Controller\Event\ModifyPageLayoutContentEvent;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Backend\View\BackendViewFactory;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Summary of the last 30 days above the content of a page in the page module.
 */
#[AsEventListener('rdlab-server-analytics/page-module-statistics')]
final class PageModuleStatistics
{
    private const DAYS = 30;

    public function __construct(
        private readonly ExtensionSettings $settings,
        private readonly SiteAccess $siteAccess,
        private readonly SiteFinder $siteFinder,
        private readonly Aggregator $aggregator,
        private readonly StatisticsRepository $statistics,
        private readonly ChartRenderer $chartRenderer,
        private readonly BackendViewFactory $backendViewFactory,
        private readonly UriBuilder $uriBuilder,
        private readonly PageRenderer $pageRenderer,
        private readonly Context $context,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(ModifyPageLayoutContentEvent $event): void
    {
        $request = $event->getRequest();
        $pageId = (int)($request->getQueryParams()['id'] ?? 0);
        if ($pageId <= 0 || !$this->settings->isPageModuleStatisticsEnabled() || !$this->siteAccess->mayViewStatistics()) {
            return;
        }
        $page = BackendUtility::getRecord('pages', $pageId, 'doktype');
        if ((int)($page['doktype'] ?? 0) !== PageRepository::DOKTYPE_DEFAULT) {
            return;
        }

        try {
            $site = $this->siteFinder->getSiteByPageId($pageId);
            $this->aggregator->updateIfStale();
            $period = Period::lastDays(self::DAYS, Period::dayStart((int)$this->context->getPropertyFromAspect('date', 'timestamp', time())));
            $series = $this->statistics->pageSeries($site->getIdentifier(), [$pageId], $period);
        } catch (\Throwable $e) {
            $this->logger->warning('Page statistics could not be shown: ' . $e->getMessage(), ['exception' => $e]);
            return;
        }

        $withVisitors = $this->settings->isVisitorTrackingEnabled();
        $lastWeek = array_slice($series, -7, null, true);
        $this->pageRenderer->addCssFile('EXT:rdlab_server_analytics/Resources/Public/Css/analytics.css');

        $view = $this->backendViewFactory->create($request, ['typo3/cms-backend', 'rdlab/server-analytics']);
        $view->assignMultiple([
            'views30' => array_sum(array_column($series, 'views')),
            'views7' => array_sum(array_column($lastWeek, 'views')),
            'visitors30' => array_sum(array_column($series, 'visitors')),
            'visitorsEnabled' => $withVisitors,
            'chart' => $this->chartRenderer->render(
                $series,
                $withVisitors,
                $this->getLanguageService()->sL('LLL:EXT:rdlab_server_analytics/Resources/Private/Language/locallang.xlf:' . ($withVisitors ? 'chart.tooltip.visitors' : 'chart.tooltip')),
                'rdlab-sa-chart rdlab-sa-chart--small'
            ),
            'moduleUri' => (string)$this->uriBuilder->buildUriFromRoute(SiteAccess::MODULE, ['id' => $pageId]),
        ]);
        $event->addHeaderContent($view->render('PageModule/Summary'));
    }

    private function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}
