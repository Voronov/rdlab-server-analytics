<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tracking;

use TYPO3\CMS\Core\Registry;

/**
 * Daily visitor id without cookies: hash of salt, site, IP address and user agent.
 *
 * The salt is random and replaced on the first request of every day; the previous one is overwritten,
 * so yesterday's hashes can no longer be recomputed or linked to today's.
 */
final class VisitorHasher
{
    private const REGISTRY_NAMESPACE = 'tx_rdlabserveranalytics';
    private const REGISTRY_KEY = 'salt';

    /** @var array{day: int, value: string}|null */
    private ?array $salt = null;

    public function __construct(private readonly Registry $registry) {}

    public function hash(int $day, string $site, string $ip, string $userAgent): string
    {
        if ($ip === '') {
            return '';
        }
        $salt = $this->saltFor($day);
        return substr(hash('sha256', $salt . "\n" . $site . "\n" . $ip . "\n" . $userAgent), 0, 32);
    }

    private function saltFor(int $day): string
    {
        if ($this->salt === null || $this->salt['day'] !== $day) {
            $stored = $this->registry->get(self::REGISTRY_NAMESPACE, self::REGISTRY_KEY);
            if (is_array($stored) && (int)($stored['day'] ?? 0) === $day && is_string($stored['value'] ?? null)) {
                $this->salt = ['day' => $day, 'value' => $stored['value']];
            } else {
                $this->salt = ['day' => $day, 'value' => bin2hex(random_bytes(32))];
                $this->registry->set(self::REGISTRY_NAMESPACE, self::REGISTRY_KEY, $this->salt);
            }
        }
        return $this->salt['value'];
    }
}
