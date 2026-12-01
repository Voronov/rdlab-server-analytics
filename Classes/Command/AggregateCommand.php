<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Command;

use RDLAB\ServerAnalytics\Statistics\Aggregator;
use RDLAB\ServerAnalytics\Statistics\Period;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class AggregateCommand extends Command
{
    public function __construct(private readonly Aggregator $aggregator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(
            'Builds the daily totals from the raw page views since the last run and deletes raw page views and daily totals '
            . 'older than the configured retention. The backend does the same when its statistics are older than 10 minutes, '
            . 'so this command is only needed to keep the clean-up running when nobody opens the backend.'
        );
        $this->addOption('days', 'd', InputOption::VALUE_REQUIRED, 'Rebuild at least the last N days (limited by the raw data retention)', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $this->aggregator->update(max(0, (int)$input->getOption('days')));
        if ($days === []) {
            $output->writeln('Nothing to aggregate.');
        } else {
            $output->writeln(sprintf(
                'Aggregated %d day(s): %s to %s.',
                count($days),
                Period::toDate($days[0])->format('Y-m-d'),
                Period::toDate($days[count($days) - 1])->format('Y-m-d')
            ));
        }
        return Command::SUCCESS;
    }
}
