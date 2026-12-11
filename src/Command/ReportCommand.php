<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Request\ReportQuery;
use LiveUX\NetgsmBundle\Sms\Response\ReportResponse;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Queries delivery reports (`GET /report`) or aggregated job statistics (`GET /stats`).
 */
#[AsCommand(
    name: 'liveux:netgsm:report',
    description: 'Queries Netgsm SMS delivery reports or aggregated job statistics.',
)]
final class ReportCommand extends Command
{
    public function __construct(
        private readonly NetgsmManagerInterface $manager,
        private readonly AccountConfigProviderInterface $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('account', 'a', InputOption::VALUE_REQUIRED, 'Configured Netgsm account name')
            ->addOption('job-id', 'j', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'One or more job IDs to query')
            ->addOption('start', null, InputOption::VALUE_REQUIRED, 'Start timestamp (ISO-8601, e.g. 2026-09-01T00:00:00+03:00)')
            ->addOption('stop', null, InputOption::VALUE_REQUIRED, 'Stop timestamp (ISO-8601, e.g. 2026-09-30T23:59:59+03:00)')
            ->addOption('page', 'p', InputOption::VALUE_REQUIRED, 'Zero-based page index', '0')
            ->addOption('stats', null, InputOption::VALUE_NONE, 'Query aggregated GET /stats instead of detailed GET /report (requires single --job-id)')
            ->addOption('month', 'm', InputOption::VALUE_REQUIRED, 'Optional YYYY-MM billing month for --stats');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $accountOption = CliOptionParser::parseOptionalString($input->getOption('account'), '--account', $io);
        $jobIds = CliOptionParser::parseNonEmptyList($input->getOption('job-id'), '--job-id', $io);
        $startAt = CliOptionParser::parseOptionalDate($input->getOption('start'), '--start', $io);
        $stopAt = CliOptionParser::parseOptionalDate($input->getOption('stop'), '--stop', $io);
        $page = CliOptionParser::parseBoundedInt($input->getOption('page'), '--page', 0, null, $io);
        $month = CliOptionParser::parseOptionalString($input->getOption('month'), '--month', $io);

        if ($accountOption === false || $jobIds === false || $startAt === false || $stopAt === false || $page === false || $month === false) {
            return Command::FAILURE;
        }

        $isStats = (bool) $input->getOption('stats');
        if ($isStats && ($startAt !== null || $stopAt !== null || $page > 0)) {
            $io->error('Options --start, --stop, and --page cannot be combined with --stats.');

            return Command::FAILURE;
        }
        if (!$isStats && $month !== null) {
            $io->error('Option --month can only be used together with --stats.');

            return Command::FAILURE;
        }

        try {
            $account = $this->config->getAccount($accountOption);
            $client = $this->manager->sms($account);

            if ($isStats) {
                return $this->renderStats($io, $client, $jobIds, $month);
            }

            $response = $client->getReports(new ReportQuery($jobIds, $startAt, $stopAt, $page));

            return $this->renderReports($io, $account->name, $response);
        } catch (NetgsmExceptionInterface $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    private function renderReports(SymfonyStyle $io, string $accountName, ReportResponse $response): int
    {
        $io->title(sprintf('Netgsm Delivery Reports — %s (page %d, %d row(s))', $accountName, $response->page, $response->count));

        if ($response->reports === []) {
            $io->info('No delivery report rows found.');

            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($response->reports as $row) {
            $rows[] = [
                CliOptionParser::sanitizeOutput($row->jobId),
                CliOptionParser::sanitizeOutput($row->number),
                $row->status !== null ? $row->status->value : '—',
                $row->operator !== null ? $row->operator->value : '—',
                $row->messageLength !== null ? (string) $row->messageLength : '—',
                $row->deliveredAt !== null ? $row->deliveredAt->format('Y-m-d H:i:s P') : '—',
                $row->failReason !== null ? $row->failReason->value : '—',
                CliOptionParser::sanitizeOutput($row->referenceId),
            ];
        }

        $io->table(['Job ID', 'Number', 'Status', 'Operator', 'Parts', 'Delivered At', 'Fail Reason', 'Reference'], $rows);

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $jobIds
     */
    private function renderStats(SymfonyStyle $io, SmsClientInterface $client, array $jobIds, ?string $month): int
    {
        if (count($jobIds) !== 1) {
            $io->error('Option --stats requires exactly one --job-id.');

            return Command::FAILURE;
        }

        $stats = $client->getStats($jobIds[0], $month);
        $io->title(sprintf('Netgsm Job Stats — %s (%s)', CliOptionParser::sanitizeOutput($stats->jobId, ''), CliOptionParser::sanitizeOutput($stats->month, '')));

        if ($stats->stats === []) {
            $io->info('No job statistics rows found.');

            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($stats->stats as $entry) {
            $rows[] = [
                $entry->status !== null ? $entry->status->value : '—',
                $entry->failReason !== null ? $entry->failReason->value : '—',
                $entry->messageCount !== null ? (string) $entry->messageCount : '—',
                $entry->totalParts !== null ? (string) $entry->totalParts : '—',
                $entry->domestic ? 'Domestic' : 'International',
                CliOptionParser::sanitizeOutput($entry->chargeDescription ?? $entry->charging),
            ];
        }

        $io->table(['Status', 'Fail Reason', 'Messages', 'Total Parts', 'Region', 'Charging'], $rows);

        return Command::SUCCESS;
    }
}
