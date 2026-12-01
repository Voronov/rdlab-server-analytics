<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Configuration;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;

final class ExtensionSettings
{
    public const EXTENSION_KEY = 'rdlab_server_analytics';

    public function __construct(private readonly ExtensionConfiguration $extensionConfiguration) {}

    public function isVisitorTrackingEnabled(): bool
    {
        return (bool)($this->get('trackVisitors') ?? false);
    }

    public function isGeoLocationEnabled(): bool
    {
        return (bool)($this->get('geoLocation') ?? false);
    }

    /**
     * Absolute path of the GeoIP database (MaxMind DB format).
     */
    public function getGeoIpDatabasePath(): string
    {
        $path = trim((string)($this->get('geoIpDatabase') ?? 'var/rdlab_server_analytics/dbip-city-lite.mmdb'));
        return str_starts_with($path, '/') ? $path : Environment::getProjectPath() . '/' . $path;
    }

    public function isFetchMetadataRequired(): bool
    {
        return (bool)($this->get('requireFetchMetadata') ?? true);
    }

    public function getExcludedIps(): string
    {
        return trim((string)($this->get('excludedIps') ?? ''));
    }

    public function getRawRetentionDays(): int
    {
        return max(1, (int)($this->get('rawRetentionDays') ?? 30));
    }

    /**
     * 0 = keep daily totals forever.
     */
    public function getDailyRetentionDays(): int
    {
        return max(0, (int)($this->get('dailyRetentionDays') ?? 0));
    }

    public function isPageModuleStatisticsEnabled(): bool
    {
        return (bool)($this->get('pageModuleStatistics') ?? true);
    }

    private function get(string $path): mixed
    {
        try {
            $value = $this->extensionConfiguration->get(self::EXTENSION_KEY, $path);
        } catch (\Throwable) {
            return null;
        }
        return $value === '' ? null : $value;
    }
}
