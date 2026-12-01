<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use RDLAB\ServerAnalytics\Backend\SiteAccess;
use RDLAB\ServerAnalytics\Controller\AnalyticsController;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class AnalyticsControllerTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['rdlab/server-analytics'];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['rdlab_server_analytics'] = ['trackVisitors' => '1'];
        $siteDirectory = Environment::getConfigPath() . '/sites/main';
        GeneralUtility::mkdir_deep($siteDirectory);
        GeneralUtility::writeFile(
            $siteDirectory . '/config.yaml',
            "rootPageId: 1\nbase: 'https://example.com/'\nlanguages:\n  - languageId: 0\n    title: English\n    locale: en_US.UTF-8\n    base: /\n"
        );
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/hits.csv');
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('2026-12-01 12:00:00')));
        $this->loginAs(1);
    }

    private function loginAs(int $uid): void
    {
        $backendUser = $this->setUpBackendUser($uid);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function dispatch(array $query = []): ResponseInterface
    {
        $request = (new ServerRequest('https://typo3-testing.local/typo3/module/web/server-analytics', 'GET'))
            ->withQueryParams($query)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', $this->get(Router::class)->getRoute(SiteAccess::MODULE))
            ->withAttribute('module', $this->get(ModuleProvider::class)->getModule(SiteAccess::MODULE, $GLOBALS['BE_USER']));
        $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $this->get(AnalyticsController::class)->handleRequest($request);
    }

    #[Test]
    public function siteRootShowsTotalsChartAndTopPages(): void
    {
        $response = $this->dispatch(['id' => 1, 'period' => 7]);
        $html = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('example.com', $html);
        self::assertStringContainsString('<svg class="rdlab-sa-chart"', $html);
        self::assertStringContainsString('About us', $html);
        self::assertStringContainsString('Team', $html);
        self::assertMatchesRegularExpression('/About us.*?<td class="text-end">3<\/td>/s', $html);
    }

    #[Test]
    public function subpageShowsOnlyItsSubtreeWithoutSiteTabs(): void
    {
        $html = (string)$this->dispatch(['id' => 6, 'period' => 7])->getBody();

        self::assertStringContainsString('Team', $html);
        self::assertStringNotContainsString('About us</a>', $html);
        self::assertStringNotContainsString('nav-tabs', $html);
    }

    #[Test]
    public function notFoundTabListsPaths(): void
    {
        $html = (string)$this->dispatch(['id' => 1, 'period' => 7, 'tab' => 'notfound'])->getBody();
        self::assertStringContainsString('/old-page', $html);
    }

    #[Test]
    public function overviewListsSites(): void
    {
        $html = (string)$this->dispatch(['period' => 30])->getBody();
        self::assertStringContainsString('example.com', $html);
        self::assertMatchesRegularExpression('/example\.com<\/a><\/td>\s*<td class="text-end">4<\/td>/', $html);
    }

    #[Test]
    public function csvExportsTheCurrentListAndTheDays(): void
    {
        $pages = $this->dispatch(['id' => 1, 'period' => 7, 'action' => 'csv']);
        self::assertSame('text/csv; charset=utf-8', $pages->getHeaderLine('Content-Type'));
        self::assertSame("page_uid,title,views,visitors\n5,\"About us\",3,2\n6,Team,1,1\n", (string)$pages->getBody());

        $daily = (string)$this->dispatch(['id' => 1, 'period' => 7, 'action' => 'csvDaily'])->getBody();
        self::assertStringStartsWith("date,views,visitors\n2026-11-25,0,0\n", $daily);
        self::assertStringContainsString("2026-11-30,3,2\n2026-12-01,1,1\n", $daily);
    }

    #[Test]
    public function statisticsNeedTheModuleInTheBackendGroup(): void
    {
        $siteAccess = $this->get(SiteAccess::class);

        $this->loginAs(2);
        self::assertFalse($siteAccess->mayViewStatistics());
        self::assertSame([], $siteAccess->accessibleSiteIdentifiers());

        $this->loginAs(3);
        self::assertTrue($siteAccess->mayViewStatistics());
        self::assertSame(['main'], $siteAccess->accessibleSiteIdentifiers());
    }
}
