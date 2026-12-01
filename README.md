# Server analytics for TYPO3

Cookieless page view statistics, counted on the server. A PSR-15 middleware sees every
request TYPO3 answers, so no JavaScript, no tracking pixel and no cookie is needed, and
ad blockers do not change the numbers. IP addresses are never stored.

TYPO3 13.4, PHP 8.2 or newer.

## What is counted

A request counts when

- it is a `GET` request answered with an HTML page: status 200 counts as a page view,
  404/410 as "not found" and 403 as "access denied" (with the requested path),
- the browser sent `Sec-Fetch-Mode: navigate` and `Sec-Fetch-Dest: document` (every current
  browser does on a navigation; most bots, scanners and monitoring tools do not;
  can be switched off),
- it is no prefetch or prerender (`Sec-Purpose`/`Purpose` headers),
- the user agent is no known crawler ([jaybizzle/crawler-detect](https://github.com/JayBizzle/Crawler-Detect)),
- no backend user is logged in and the IP address is not on the exclude list.

Error pages that TYPO3 renders in a subrequest are not counted twice. Pages served from the
TYPO3 page cache are counted, too. Pages served by a proxy cache (Varnish, CDN, staticfilecache)
or from the browser cache never reach TYPO3 and are not counted.

## What is stored

Per counted request one row in `tx_rdlabserveranalytics_hit`: time, site, page uid, language,
page type, the path (only for 404/403), browser family, operating system family and device type
(no versions, the user agent is not stored), and optionally

- **a daily visitor id** (`trackVisitors`): hash of a random salt, the site, the IP address
  and the user agent. The salt is replaced every day and the old one is overwritten, so the
  hash cannot be traced back to a person or linked across days. Visitors are therefore
  counted once per day; over a period the module shows the sum of daily visitors.
- **country and region** (`geoLocation`): looked up in a local GeoIP database, the IP address
  is neither stored nor sent anywhere.

Raw rows are deleted after `rawRetentionDays` (default 30). Daily totals in
`tx_rdlabserveranalytics_daily` are kept (or deleted after `dailyRetentionDays`).

Both options are off by default. Check them with your data protection officer, and mention
the statistics in your privacy notice.

## Backend

- **Web > Analytics**: select a site root for the whole site (pages, not found, access denied,
  devices and browsers, countries, regions), any other page for that page and its subpages,
  nothing for an overview of all sites. Period 7/30/90/365 days, sortable and paginated lists,
  CSV of the current list and CSV per day. From the "not found" list a redirect can be created
  (needs EXT:redirects).
- **Page module**: summary of the last 30 days above the content of each standard page.
- **Dashboard** (if EXT:dashboard is installed): page views per day, page views of the last
  7 days, top pages, pages not found, page views per site, countries.

### Access

Admins see everything. Editors see the statistics only when their backend group grants the
module "Web > Analytics" (Access Lists > Modules), and only for pages in their mounts; site
totals and dashboard widgets need read access to the site root. Dashboard widgets are granted
per group as usual.

## Setup

```bash
composer require rdlab/server-analytics
vendor/bin/typo3 extension:setup
```

The backend brings the daily totals up to date when they are older than 10 minutes. To keep
the clean-up running when nobody opens the backend, schedule

```bash
vendor/bin/typo3 rdlab:serveranalytics:aggregate
```

(e.g. hourly; `--days=N` rebuilds the last N days).

### Behind a load balancer or proxy

Visitor ids and countries need the real client IP. Configure
`$GLOBALS['TYPO3_CONF_VARS']['SYS']['reverseProxyIP']` (and `reverseProxyHeaderMultiValue`)
so that TYPO3 reads it from `X-Forwarded-For`; otherwise every request seems to come from the
proxy.

### Countries and regions

1. Enable `geoLocation`.
2. Download the free [DB-IP "IP to City Lite"](https://db-ip.com/db/download/ip-to-city-lite)
   database (CC BY 4.0, attribution is shown in the module) to the configured path:

   ```bash
   vendor/bin/typo3 rdlab:serveranalytics:geoip
   ```

   Schedule it monthly. MaxMind GeoLite2 City/Country (`.mmdb`) works as well: set
   `geoIpDatabase` to the file, or use `--url`.

## Settings

| Setting | Default | |
|---|---|---|
| `trackVisitors` | off | daily visitor id, see above |
| `geoLocation` | off | country and region from a local GeoIP database |
| `geoIpDatabase` | `var/rdlab_server_analytics/dbip-city-lite.mmdb` | absolute or relative to the project root |
| `requireFetchMetadata` | on | count browser navigations only |
| `excludedIps` | | comma separated, wildcards and CIDR allowed |
| `rawRetentionDays` | 30 | |
| `dailyRetentionDays` | 0 | 0 = keep forever |
| `pageModuleStatistics` | on | summary in the page module |

## Development

```bash
composer install
composer test:unit
composer test:functional   # typo3DatabaseDriver=pdo_sqlite or MariaDB/MySQL credentials
composer test:cgl
composer test:phpstan
```

## License

GPL-2.0-or-later
