<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RDLAB\ServerAnalytics\Configuration\ExtensionSettings;
use RDLAB\ServerAnalytics\Tracking\GeoLocator;
use RDLAB\ServerAnalytics\Tracking\Hit;
use RDLAB\ServerAnalytics\Tracking\HitRepository;
use RDLAB\ServerAnalytics\Tracking\RequestClassifier;
use RDLAB\ServerAnalytics\Tracking\TrackingState;
use RDLAB\ServerAnalytics\Tracking\UserAgentParser;
use RDLAB\ServerAnalytics\Tracking\VisitorHasher;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

/**
 * Wraps page resolving and rendering, so it sees the final status code: 200 counts as a page view,
 * 404/410 and 403 are counted with their path. Tracking errors are logged and never break the page.
 */
final class PageviewTracker implements MiddlewareInterface
{
    public function __construct(
        private readonly TrackingState $state,
        private readonly RequestClassifier $classifier,
        private readonly UserAgentParser $userAgentParser,
        private readonly VisitorHasher $visitorHasher,
        private readonly GeoLocator $geoLocator,
        private readonly HitRepository $hitRepository,
        private readonly ExtensionSettings $settings,
        private readonly Context $context,
        private readonly LoggerInterface $logger,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // error pages are rendered in a subrequest that runs through the whole stack again
        if ($request->getAttribute('originalRequest') !== null) {
            return $handler->handle($request);
        }

        $this->state->reset();
        $response = $handler->handle($request);

        try {
            $hit = $this->createHit($request, $response);
            if ($hit !== null) {
                $this->hitRepository->add($hit);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Page view could not be counted: ' . $e->getMessage(), ['exception' => $e]);
        }

        return $response;
    }

    private function createHit(ServerRequestInterface $request, ResponseInterface $response): ?Hit
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return null;
        }
        $kind = match ($response->getStatusCode()) {
            200 => Hit::KIND_PAGEVIEW,
            404, 410 => Hit::KIND_NOT_FOUND,
            403 => Hit::KIND_FORBIDDEN,
            default => null,
        };
        if ($kind === null || ($kind === Hit::KIND_PAGEVIEW && $this->state->pageId <= 0)) {
            return null;
        }
        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        if ($contentType !== '' && !str_starts_with($contentType, 'text/html')) {
            return null;
        }
        if ($this->context->getPropertyFromAspect('backend.user', 'isLoggedIn', false)) {
            return null;
        }
        if ($this->classifier->rejectionReason($request, $this->settings->isFetchMetadataRequired(), $this->settings->getExcludedIps()) !== null) {
            return null;
        }

        $timestamp = (int)$this->context->getPropertyFromAspect('date', 'timestamp', time());
        $userAgent = $request->getHeaderLine('User-Agent');
        $client = $this->userAgentParser->parse($userAgent);
        $language = $request->getAttribute('language');
        $isPageview = $kind === Hit::KIND_PAGEVIEW;

        $ip = $this->classifier->clientIp($request);
        $visitor = '';
        if ($this->settings->isVisitorTrackingEnabled()) {
            $visitor = $this->visitorHasher->hash((int)date('Ymd', $timestamp), $site->getIdentifier(), $ip, $userAgent);
        }
        $location = $this->settings->isGeoLocationEnabled()
            ? $this->geoLocator->locate($ip)
            : ['country' => '', 'region' => ''];

        return new Hit(
            timestamp: $timestamp,
            site: $site->getIdentifier(),
            kind: $kind,
            page: $isPageview ? $this->state->pageId : 0,
            language: $language instanceof SiteLanguage ? $language->getLanguageId() : 0,
            pageType: $isPageview ? $this->state->pageType : 0,
            path: $isPageview ? '' : $request->getUri()->getPath(),
            browser: $client['browser'],
            os: $client['os'],
            device: $client['device'],
            country: $location['country'],
            region: $location['region'],
            visitor: $visitor,
        );
    }
}
