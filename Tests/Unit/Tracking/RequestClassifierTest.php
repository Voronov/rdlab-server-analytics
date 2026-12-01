<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tests\Unit\Tracking;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RDLAB\ServerAnalytics\Tracking\RequestClassifier;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class RequestClassifierTest extends UnitTestCase
{
    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /**
     * @param array<string, string> $headers
     */
    private static function request(array $headers = [], string $method = 'GET', string $ip = '203.0.113.7'): ServerRequest
    {
        $request = new ServerRequest('https://example.com/page', $method, 'php://input', [], ['REMOTE_ADDR' => $ip]);
        $headers += ['User-Agent' => self::BROWSER, 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        return $request;
    }

    /**
     * @return array<string, array{ServerRequest, ?string}>
     */
    public static function requests(): array
    {
        return [
            'browser navigation' => [self::request(), null],
            'POST' => [self::request([], 'POST'), RequestClassifier::REASON_METHOD],
            'HEAD' => [self::request([], 'HEAD'), RequestClassifier::REASON_METHOD],
            'no fetch metadata' => [self::request()->withoutHeader('Sec-Fetch-Mode')->withoutHeader('Sec-Fetch-Dest'), RequestClassifier::REASON_FETCH_METADATA],
            'iframe' => [self::request(['Sec-Fetch-Dest' => 'iframe']), RequestClassifier::REASON_FETCH_METADATA],
            'fetch call' => [self::request(['Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty']), RequestClassifier::REASON_FETCH_METADATA],
            'speculation rules prefetch' => [self::request(['Sec-Purpose' => 'prefetch']), RequestClassifier::REASON_PREFETCH],
            'prerender' => [self::request(['Sec-Purpose' => 'prefetch;prerender']), RequestClassifier::REASON_PREFETCH],
            'legacy prefetch' => [self::request(['Purpose' => 'prefetch']), RequestClassifier::REASON_PREFETCH],
            'excluded office network' => [self::request([], 'GET', '192.168.10.20'), RequestClassifier::REASON_EXCLUDED_IP],
            'Googlebot with fetch metadata' => [self::request(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']), RequestClassifier::REASON_BOT],
            'headless Chrome' => [self::request(['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0.0.0 Safari/537.36']), RequestClassifier::REASON_BOT],
            'empty user agent' => [self::request(['User-Agent' => '']), RequestClassifier::REASON_BOT],
        ];
    }

    #[Test]
    #[DataProvider('requests')]
    public function rejectionReasonClassifiesRequests(ServerRequest $request, ?string $expected): void
    {
        self::assertSame($expected, (new RequestClassifier())->rejectionReason($request, true, '192.168.*,10.0.0.0/8'));
    }

    #[Test]
    public function fetchMetadataCheckCanBeSwitchedOff(): void
    {
        $request = self::request()->withoutHeader('Sec-Fetch-Mode')->withoutHeader('Sec-Fetch-Dest');
        self::assertNull((new RequestClassifier())->rejectionReason($request, false, ''));
    }

    #[Test]
    public function clientIpFallsBackToRemoteAddr(): void
    {
        self::assertSame('203.0.113.7', (new RequestClassifier())->clientIp(self::request()));
    }
}
