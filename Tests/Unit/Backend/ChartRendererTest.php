<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tests\Unit\Backend;

use PHPUnit\Framework\Attributes\Test;
use RDLAB\ServerAnalytics\Backend\ChartRenderer;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ChartRendererTest extends UnitTestCase
{
    #[Test]
    public function rendersOneBarPerDayWithTooltip(): void
    {
        $svg = (new ChartRenderer())->render(
            [20261130 => ['views' => 10, 'visitors' => 4], 20261201 => ['views' => 5, 'visitors' => 2]],
            false,
            '%s: %d views <b>'
        );
        self::assertSame(2, substr_count($svg, 'class="rdlab-sa-bar"'));
        self::assertStringContainsString('<title>30.11.2026: 10 views &lt;b&gt;</title>', $svg);
        self::assertStringContainsString('viewBox="0 0 2 100"', $svg);
        self::assertStringNotContainsString('polyline', $svg);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($svg));
    }

    #[Test]
    public function rendersVisitorLineWhenEnabled(): void
    {
        $svg = (new ChartRenderer())->render([20261201 => ['views' => 0, 'visitors' => 0]], true, '%s %d %d');
        self::assertStringContainsString('<polyline class="rdlab-sa-line"', $svg);
    }

    #[Test]
    public function emptySeriesRendersNothing(): void
    {
        self::assertSame('', (new ChartRenderer())->render([], true, '%s'));
    }
}
