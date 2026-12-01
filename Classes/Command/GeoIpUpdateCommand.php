<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Command;

use MaxMind\Db\Reader;
use RDLAB\ServerAnalytics\Configuration\ExtensionSettings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Downloads the free DB-IP "IP to City Lite" database (CC BY 4.0, updated monthly) to the configured path.
 */
final class GeoIpUpdateCommand extends Command
{
    private const URL_PATTERN = 'https://download.db-ip.com/free/dbip-city-lite-%s.mmdb.gz';

    public function __construct(
        private readonly ExtensionSettings $settings,
        private readonly RequestFactory $requestFactory,
        private readonly Context $context,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(
            'Downloads the DB-IP "IP to City Lite" database of the current month (or the previous one, if the new one is not out yet) '
            . 'and replaces the configured GeoIP database. Schedule it once a month. Use --url for another source in MaxMind DB '
            . 'format, plain (.mmdb) or gzip-compressed (.mmdb.gz).'
        );
        $this->addOption('url', null, InputOption::VALUE_REQUIRED, 'Download this file instead of the DB-IP City Lite database');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $target = $this->settings->getGeoIpDatabasePath();
        $now = (new \DateTimeImmutable('@' . (int)$this->context->getPropertyFromAspect('date', 'timestamp', time())))->modify('first day of this month');
        $urls = $input->getOption('url')
            ? [(string)$input->getOption('url')]
            : [sprintf(self::URL_PATTERN, $now->format('Y-m')), sprintf(self::URL_PATTERN, $now->modify('-1 month')->format('Y-m'))];

        GeneralUtility::mkdir_deep(dirname($target));
        $download = $target . '.download';
        $unpacked = $target . '.new';

        try {
            $url = $this->download($urls, $download, $output);
            if ($url === null) {
                $output->writeln('<error>The GeoIP database could not be downloaded.</error>');
                return Command::FAILURE;
            }
            if (str_ends_with(strtolower(parse_url($url, PHP_URL_PATH) ?: ''), '.gz')) {
                $this->gunzip($download, $unpacked);
            } else {
                rename($download, $unpacked);
            }

            $reader = new Reader($unpacked);
            $type = $reader->metadata()->databaseType;
            $reader->close();

            if (!rename($unpacked, $target)) {
                throw new \RuntimeException('Could not move the database to ' . $target, 1764600003);
            }
            GeneralUtility::fixPermissions($target);
            $output->writeln(sprintf('Installed %s (%s) as %s.', $url, $type, $target));
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        } finally {
            foreach ([$download, $unpacked] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /**
     * @param list<string> $urls tried in this order
     * @return string|null the URL that worked
     */
    private function download(array $urls, string $file, OutputInterface $output): ?string
    {
        foreach ($urls as $url) {
            try {
                $response = $this->requestFactory->request($url, 'GET', ['sink' => $file, 'timeout' => 600, 'http_errors' => false]);
            } catch (\Throwable $e) {
                $output->writeln(sprintf('%s: %s', $url, $e->getMessage()));
                continue;
            }
            if ($response->getStatusCode() === 200 && is_file($file) && filesize($file) > 0) {
                return $url;
            }
            $output->writeln(sprintf('%s: HTTP %d', $url, $response->getStatusCode()));
        }
        return null;
    }

    private function gunzip(string $source, string $target): void
    {
        $in = gzopen($source, 'rb');
        $out = fopen($target, 'wb');
        if ($in === false || $out === false) {
            throw new \RuntimeException('Could not unpack the GeoIP database', 1764600004);
        }
        while (!gzeof($in)) {
            $chunk = gzread($in, 1048576);
            if ($chunk === false) {
                throw new \RuntimeException('Could not unpack the GeoIP database', 1764600005);
            }
            fwrite($out, $chunk);
        }
        gzclose($in);
        fclose($out);
    }
}
