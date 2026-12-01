<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tracking;

use Jaybizzle\CrawlerDetect\CrawlerDetect;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Decides whether a request was made by a person navigating in a browser.
 * Cheap header checks run first, the crawler pattern list only when they pass.
 */
final class RequestClassifier
{
    public const REASON_METHOD = 'method';
    public const REASON_FETCH_METADATA = 'fetch-metadata';
    public const REASON_PREFETCH = 'prefetch';
    public const REASON_EXCLUDED_IP = 'excluded-ip';
    public const REASON_BOT = 'bot';

    private ?CrawlerDetect $crawlerDetect = null;

    /**
     * @return string|null null when the request counts, otherwise the reason why not
     */
    public function rejectionReason(ServerRequestInterface $request, bool $requireFetchMetadata, string $excludedIps): ?string
    {
        if ($request->getMethod() !== 'GET') {
            return self::REASON_METHOD;
        }
        if ($requireFetchMetadata && (
            strtolower($request->getHeaderLine('Sec-Fetch-Mode')) !== 'navigate'
            || strtolower($request->getHeaderLine('Sec-Fetch-Dest')) !== 'document'
        )) {
            return self::REASON_FETCH_METADATA;
        }
        if ($this->isPrefetch($request)) {
            return self::REASON_PREFETCH;
        }
        if ($excludedIps !== '') {
            $ip = $this->clientIp($request);
            if ($ip !== '' && GeneralUtility::cmpIP($ip, $excludedIps)) {
                return self::REASON_EXCLUDED_IP;
            }
        }
        $userAgent = $request->getHeaderLine('User-Agent');
        if ($userAgent === '' || $this->crawlerDetect()->isCrawler($userAgent)) {
            return self::REASON_BOT;
        }
        return null;
    }

    public function clientIp(ServerRequestInterface $request): string
    {
        $normalizedParams = $request->getAttribute('normalizedParams');
        if ($normalizedParams instanceof NormalizedParams) {
            return $normalizedParams->getRemoteAddress();
        }
        return (string)($request->getServerParams()['REMOTE_ADDR'] ?? '');
    }

    private function isPrefetch(ServerRequestInterface $request): bool
    {
        foreach (['Sec-Purpose', 'Purpose', 'X-Purpose', 'X-Moz'] as $header) {
            $value = strtolower($request->getHeaderLine($header));
            if (str_contains($value, 'prefetch') || str_contains($value, 'prerender') || str_contains($value, 'preview')) {
                return true;
            }
        }
        return false;
    }

    private function crawlerDetect(): CrawlerDetect
    {
        return $this->crawlerDetect ??= new CrawlerDetect([], '');
    }
}
