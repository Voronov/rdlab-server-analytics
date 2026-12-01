<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tracking;

/**
 * Hands the resolved page from the inner middleware (after page resolving) to the outer one,
 * which only sees the final response.
 */
final class TrackingState
{
    public int $pageId = 0;
    public int $pageType = 0;

    public function reset(): void
    {
        $this->pageId = 0;
        $this->pageType = 0;
    }
}
