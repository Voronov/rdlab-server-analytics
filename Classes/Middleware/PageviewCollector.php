<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RDLAB\ServerAnalytics\Tracking\TrackingState;
use TYPO3\CMS\Core\Routing\PageArguments;

/**
 * Runs after the page was resolved and its arguments validated, and remembers the page for PageviewTracker.
 */
final class PageviewCollector implements MiddlewareInterface
{
    public function __construct(private readonly TrackingState $state) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $routing = $request->getAttribute('routing');
        if ($routing instanceof PageArguments && $request->getAttribute('originalRequest') === null) {
            $this->state->pageId = $routing->getPageId();
            $this->state->pageType = (int)$routing->getPageType();
        }
        return $handler->handle($request);
    }
}
