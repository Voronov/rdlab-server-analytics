<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tracking;

use MaxMind\Db\Reader;
use RDLAB\ServerAnalytics\Configuration\ExtensionSettings;

/**
 * Country and region of an IP address from a local GeoIP database (MaxMind DB format: DB-IP lite, GeoLite2).
 * The IP address is only looked up, never stored or sent anywhere.
 */
final class GeoLocator
{
    private Reader|false|null $reader = null;

    public function __construct(private readonly ExtensionSettings $settings) {}

    /**
     * @return array{country: string, region: string} empty strings when unknown
     */
    public function locate(string $ip): array
    {
        $unknown = ['country' => '', 'region' => ''];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return $unknown;
        }
        $reader = $this->reader();
        if ($reader === null) {
            return $unknown;
        }
        try {
            $record = $reader->get($ip);
        } catch (\Throwable) {
            return $unknown;
        }
        if (!is_array($record)) {
            return $unknown;
        }
        $country = strtoupper((string)($record['country']['iso_code'] ?? ''));
        $region = (string)($record['subdivisions'][0]['names']['en'] ?? '');
        return [
            'country' => preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : '',
            'region' => mb_substr($region, 0, 100),
        ];
    }

    public function isAvailable(): bool
    {
        return $this->reader() !== null;
    }

    /**
     * E.g. "DBIP-City-Lite" or "GeoLite2-City", empty without database.
     */
    public function databaseType(): string
    {
        return $this->reader()?->metadata()->databaseType ?? '';
    }

    private function reader(): ?Reader
    {
        if ($this->reader === null) {
            $path = $this->settings->getGeoIpDatabasePath();
            try {
                $this->reader = is_file($path) && is_readable($path) ? new Reader($path) : false;
            } catch (\Throwable) {
                $this->reader = false;
            }
        }
        return $this->reader === false ? null : $this->reader;
    }
}
