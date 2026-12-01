<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Backend;

use RDLAB\ServerAnalytics\Statistics\Period;

/**
 * Renders a day series as an inline SVG bar chart (views) with an optional line (visitors).
 * No JavaScript; every bar carries a native tooltip.
 */
final class ChartRenderer
{
    private const HEIGHT = 100;

    /**
     * @param array<int, array{views: int, visitors: int}> $series keyed by day (Ymd)
     * @param string $tooltipFormat sprintf format with date, views and visitors, e.g. "%s: %d views, %d visitors"
     */
    public function render(array $series, bool $withVisitors, string $tooltipFormat, string $cssClass = 'rdlab-sa-chart'): string
    {
        $count = count($series);
        if ($count === 0) {
            return '';
        }
        $max = 1;
        foreach ($series as $values) {
            $max = max($max, $values['views'], $withVisitors ? $values['visitors'] : 0);
        }

        $bars = [];
        $points = [];
        $index = 0;
        foreach ($series as $day => $values) {
            $height = $values['views'] / $max * self::HEIGHT;
            $label = sprintf($tooltipFormat, Period::toDate($day)->format('d.m.Y'), $values['views'], $values['visitors']);
            $bars[] = sprintf(
                '<g><title>%s</title><rect class="rdlab-sa-hit" x="%d" y="0" width="1" height="%d"/><rect class="rdlab-sa-bar" x="%.3F" y="%.3F" width="%.3F" height="%.3F"/></g>',
                htmlspecialchars($label, ENT_QUOTES | ENT_XML1),
                $index,
                self::HEIGHT,
                $index + 0.1,
                self::HEIGHT - $height,
                0.8,
                $height
            );
            $points[] = sprintf('%.3F,%.3F', $index + 0.5, self::HEIGHT - $values['visitors'] / $max * self::HEIGHT);
            $index++;
        }

        $line = $withVisitors
            ? sprintf('<polyline class="rdlab-sa-line" vector-effect="non-scaling-stroke" points="%s"/>', implode(' ', $points))
            : '';

        return sprintf(
            '<svg class="%s" viewBox="0 0 %d %d" preserveAspectRatio="none" role="img" xmlns="http://www.w3.org/2000/svg">%s%s</svg>',
            htmlspecialchars($cssClass, ENT_QUOTES),
            $count,
            self::HEIGHT,
            implode('', $bars),
            $line
        );
    }
}
