<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tests\Functional\Middleware;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RDLAB\ServerAnalytics\Middleware\PageviewCollector;
use RDLAB\ServerAnalytics\Middleware\PageviewTracker;
use RDLAB\ServerAnalytics\Tracking\HitRepository;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class PageviewTrackerTest extends FunctionalTestCase
{
    private const BROWSER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

    protected array $testExtensionsToLoad = ['rdlab/server-analytics'];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['rdlab_server_analytics'] = [
            'trackVisitors' => '0',
            'geoLocation' => '0',
            'geoIpDatabase' => __DIR__ . '/../Fixtures/GeoIP2-City-Test.mmdb',
            'requireFetchMetadata' => '1',
            'excludedIps' => '10.*',
        ];
        $this->setDate('2026-12-01 10:00:00');
    }

    private function setDate(string $date): void
    {
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable($date)));
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $path = '/about', array $headers = [], string $ip = '81.2.69.142'): ServerRequestInterface
    {
        $site = new Site('main', 1, [
            'base' => 'https://example.com/',
            'languages' => [['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/']],
        ]);
        $request = (new ServerRequest('https://example.com' . $path, 'GET', 'php://input', [], ['REMOTE_ADDR' => $ip]))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage());
        $headers += ['User-Agent' => self::BROWSER, 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        return $request;
    }

    /**
     * Runs the tracker around the collector, like the real middleware stack does.
     */
    private function dispatch(ServerRequestInterface $request, ResponseInterface $response, ?int $pageId = 5): ResponseInterface
    {
        $collector = $this->get(PageviewCollector::class);
        $inner = new class ($collector, $response, $pageId) implements RequestHandlerInterface {
            public function __construct(
                private readonly PageviewCollector $collector,
                private readonly ResponseInterface $response,
                private readonly ?int $pageId,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = $this->response;
                $final = new class ($response) implements RequestHandlerInterface {
                    public function __construct(private readonly ResponseInterface $response) {}

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        return $this->response;
                    }
                };
                if ($this->pageId === null) {
                    return $response;
                }
                return $this->collector->process($request->withAttribute('routing', new PageArguments($this->pageId, '0', [])), $final);
            }
        };
        return $this->get(PageviewTracker::class)->process($request, $inner);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function hits(): array
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable(HitRepository::TABLE)
            ->select(['*'], HitRepository::TABLE, [], [], ['uid' => 'ASC'])
            ->fetchAllAssociative();
    }

    #[Test]
    public function browserNavigationIsCountedAsPageview(): void
    {
        $response = $this->dispatch($this->request(), new HtmlResponse('<html></html>'));

        self::assertSame(200, $response->getStatusCode());
        $hits = $this->hits();
        self::assertCount(1, $hits);
        self::assertSame('main', $hits[0]['site']);
        self::assertSame('pageview', $hits[0]['kind']);
        self::assertSame(5, (int)$hits[0]['page']);
        self::assertSame(20261201, (int)$hits[0]['day']);
        self::assertSame('', $hits[0]['path']);
        self::assertSame('Safari', $hits[0]['browser']);
        self::assertSame('iOS', $hits[0]['os']);
        self::assertSame('mobile', $hits[0]['device']);
        self::assertSame('', $hits[0]['visitor']);
        self::assertSame('', $hits[0]['country']);
    }

    #[Test]
    public function pageNotFoundIsCountedWithPathButWithoutQuery(): void
    {
        $this->dispatch($this->request('/old-page?email=someone@example.com'), new HtmlResponse('not found', 404), null);

        $hits = $this->hits();
        self::assertCount(1, $hits);
        self::assertSame('notfound', $hits[0]['kind']);
        self::assertSame('/old-page', $hits[0]['path']);
        self::assertSame(0, (int)$hits[0]['page']);
    }

    #[Test]
    public function accessDeniedIsCountedSeparately(): void
    {
        $this->dispatch($this->request('/members'), new HtmlResponse('denied', 403), null);
        self::assertSame('forbidden', $this->hits()[0]['kind']);
    }

    #[Test]
    public function requestsThatAreNoPageviewsAreIgnored(): void
    {
        $this->dispatch($this->request(), new RedirectResponse('/elsewhere', 301));
        $this->dispatch($this->request(), new JsonResponse(['a' => 1]));
        $this->dispatch($this->request(), new HtmlResponse('error', 500));
        $this->dispatch($this->request(), new HtmlResponse('<html></html>'), null);
        $this->dispatch($this->request('/about', ['Sec-Fetch-Dest' => 'iframe']), new HtmlResponse('<html></html>'));
        $this->dispatch($this->request('/about', ['Sec-Purpose' => 'prefetch']), new HtmlResponse('<html></html>'));
        $this->dispatch($this->request('/about', ['User-Agent' => 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)']), new HtmlResponse('<html></html>'));
        $this->dispatch($this->request('/about', [], '10.1.2.3'), new HtmlResponse('<html></html>'));

        self::assertSame([], $this->hits());
    }

    #[Test]
    public function errorPageSubrequestIsNotCountedAgain(): void
    {
        $subrequest = $this->request('/404')->withAttribute('originalRequest', $this->request('/missing'));
        $this->dispatch($subrequest, new HtmlResponse('<html></html>'), 341);

        self::assertSame([], $this->hits());
    }

    #[Test]
    public function loggedInBackendUsersAreNotCounted(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->setUpBackendUser(1);

        $this->dispatch($this->request(), new HtmlResponse('<html></html>'));

        self::assertSame([], $this->hits());
    }

    #[Test]
    public function visitorIdIsStableWithinADayAndChangesWithTheNextDay(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['rdlab_server_analytics']['trackVisitors'] = '1';

        $this->dispatch($this->request(), new HtmlResponse('<html></html>'));
        $this->setDate('2026-12-01 18:00:00');
        $this->dispatch($this->request('/contact'), new HtmlResponse('<html></html>'), 6);
        $this->dispatch($this->request('/contact', [], '89.160.20.112'), new HtmlResponse('<html></html>'), 6);
        $this->setDate('2026-12-02 09:00:00');
        $this->dispatch($this->request(), new HtmlResponse('<html></html>'));

        $visitors = array_column($this->hits(), 'visitor');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $visitors[0]);
        self::assertSame($visitors[0], $visitors[1], 'same person, same day');
        self::assertNotSame($visitors[0], $visitors[2], 'other IP address');
        self::assertNotSame($visitors[0], $visitors[3], 'next day, new salt');
        foreach ($this->hits() as $hit) {
            self::assertStringNotContainsString('81.2.69.142', implode('|', array_map('strval', $hit)));
        }
    }

    #[Test]
    public function countryAndRegionAreLookedUpAndTheIpAddressIsNotStored(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['rdlab_server_analytics']['geoLocation'] = '1';

        $this->dispatch($this->request(), new HtmlResponse('<html></html>'));
        $this->dispatch($this->request('/about', [], '89.160.20.112'), new HtmlResponse('<html></html>'));
        $this->dispatch($this->request('/about', [], '8.8.8.8'), new HtmlResponse('<html></html>'));

        $hits = $this->hits();
        self::assertSame(['GB', 'SE', ''], array_column($hits, 'country'));
        self::assertSame(['England', 'Östergötland County', ''], array_column($hits, 'region'));
        foreach ($hits as $hit) {
            self::assertStringNotContainsString('81.2.69.142', implode('|', array_map('strval', $hit)));
        }
    }
}
