<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Backend;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

/**
 * Who may see which statistics.
 *
 * Statistics are visible to admins and to users whose groups grant the analytics module.
 * Site totals additionally need read access to the site's root page.
 */
final class SiteAccess
{
    public const MODULE = 'web_rdlab_server_analytics';

    public function __construct(private readonly SiteFinder $siteFinder) {}

    public function mayViewStatistics(?BackendUserAuthentication $user = null): bool
    {
        $user ??= $this->currentUser();
        return $user !== null && ($user->isAdmin() || $user->check('modules', self::MODULE));
    }

    public function mayReadPage(int $pageId, ?BackendUserAuthentication $user = null): bool
    {
        $user ??= $this->currentUser();
        if ($user === null || $pageId <= 0) {
            return false;
        }
        return BackendUtility::readPageAccess($pageId, $user->getPagePermsClause(Permission::PAGE_SHOW)) !== false;
    }

    /**
     * @return list<Site>
     */
    public function accessibleSites(?BackendUserAuthentication $user = null): array
    {
        $user ??= $this->currentUser();
        if ($user === null || !$this->mayViewStatistics($user)) {
            return [];
        }
        $sites = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            if ($user->isAdmin() || $this->mayReadPage($site->getRootPageId(), $user)) {
                $sites[] = $site;
            }
        }
        return $sites;
    }

    /**
     * @return list<string>
     */
    public function accessibleSiteIdentifiers(?BackendUserAuthentication $user = null): array
    {
        return array_map(static fn(Site $site): string => $site->getIdentifier(), $this->accessibleSites($user));
    }

    public function siteLabel(string $identifier): string
    {
        try {
            $host = $this->siteFinder->getSiteByIdentifier($identifier)->getBase()->getHost();
        } catch (\Throwable) {
            return $identifier;
        }
        return $host !== '' ? $host : $identifier;
    }

    private function currentUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
