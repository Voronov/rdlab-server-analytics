<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tracking;

/**
 * Reduces a user agent to browser family, operating system family and device type, without versions.
 * The user agent itself is never stored.
 */
final class UserAgentParser
{
    public const DEVICE_DESKTOP = 'desktop';
    public const DEVICE_MOBILE = 'mobile';
    public const DEVICE_TABLET = 'tablet';

    /**
     * @return array{browser: string, os: string, device: string}
     */
    public function parse(string $userAgent): array
    {
        return [
            'browser' => $this->browser($userAgent),
            'os' => $this->operatingSystem($userAgent),
            'device' => $this->device($userAgent),
        ];
    }

    private function browser(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'Edg/') || str_contains($ua, 'EdgA/') || str_contains($ua, 'EdgiOS/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser/') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome',
            str_contains($ua, 'Safari/') && str_contains($ua, 'Version/') => 'Safari',
            default => 'Other',
        };
    }

    private function operatingSystem(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') || str_contains($ua, 'iPod') => 'iOS',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Other',
        };
    }

    private function device(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'iPad') || str_contains($ua, 'Tablet') => self::DEVICE_TABLET,
            str_contains($ua, 'Android') && !str_contains($ua, 'Mobile') => self::DEVICE_TABLET,
            str_contains($ua, 'Mobi') || str_contains($ua, 'iPhone') || str_contains($ua, 'iPod') => self::DEVICE_MOBILE,
            default => self::DEVICE_DESKTOP,
        };
    }
}
