<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tracking;

final class Hit
{
    public const KIND_PAGEVIEW = 'pageview';
    public const KIND_NOT_FOUND = 'notfound';
    public const KIND_FORBIDDEN = 'forbidden';

    public function __construct(
        public readonly int $timestamp,
        public readonly string $site,
        public readonly string $kind,
        public readonly int $page,
        public readonly int $language,
        public readonly int $pageType,
        public readonly string $path,
        public readonly string $browser,
        public readonly string $os,
        public readonly string $device,
        public readonly string $country,
        public readonly string $region,
        public readonly string $visitor,
    ) {}

    public function getDay(): int
    {
        return (int)date('Ymd', $this->timestamp);
    }
}
