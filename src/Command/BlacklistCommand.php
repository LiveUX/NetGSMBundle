<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Request\BlacklistQuery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lists, adds, or removes phone numbers on a Netgsm account's blacklist (`/blacklist`).
 */
#[AsCommand(
    name: 'liveux:netgsm:blacklist',
    description: 'Lists, adds, or removes numbers in your Netgsm SMS blacklist.',
)]
final class BlacklistCommand extends Command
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
            ->addOption('check', null, InputOption::VALUE_REQUIRED, 'Check whether one or more comma-separated phone numbers are blacklisted')
            ->addOption('add', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Add one or more numbers to the blacklist')
            ->addOption('remove', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Remove one or more numbers from the blacklist')
            ->addOption('page', 'p', InputOption::VALUE_REQUIRED, 'Zero-based page index', '0')
            ->addOption('page-total', null, InputOption::VALUE_REQUIRED, 'Items per page (1-1000)', '200');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $accountOption = CliOptionParser::parseOptionalString($input->getOption('account'), '--account', $io);
        $toAdd = CliOptionParser::parseNonEmptyList($input->getOption('add'), '--add', $io);
        $toRemove = CliOptionParser::parseNonEmptyList($input->getOption('remove'), '--remove', $io);
        $checkNumber = CliOptionParser::parseOptionalString($input->getOption('check'), '--check', $io);
        if ($accountOption === false || $toAdd === false || $toRemove === false || $checkNumber === false) {
            return Command::FAILURE;
        }

        $activeModes = ($toAdd !== [] ? 1 : 0) + ($toRemove !== [] ? 1 : 0) + ($checkNumber !== null ? 1 : 0);
        if ($activeModes > 1) {
            $io->error('Options --add, --remove, and --check are mutually exclusive; specify only one operation per command.');

            return Command::FAILURE;
        }

        $page = CliOptionParser::parseBoundedInt($input->getOption('page'), '--page', 0, null, $io);
        $pageTotal = CliOptionParser::parseBoundedInt($input->getOption('page-total'), '--page-total', 1, 1000, $io);
        if ($page === false || $pageTotal === false) {
            return Command::FAILURE;
        }

        try {
            $account = $this->config->getAccount($accountOption);
            $client = $this->manager->sms($account);

            if ($toAdd !== []) {
                $res = $client->addToBlacklist($toAdd);
                $io->success(sprintf('Blacklist updated: %d added, %d already existed.', $res->added, $res->existing));

                return Command::SUCCESS;
            }

            if ($toRemove !== []) {
                $res = $client->removeFromBlacklist($toRemove);
                $io->success(sprintf('Blacklist updated: %d removed, %d not found.', $res->removed, $res->notFound));

                return Command::SUCCESS;
            }

            $response = $client->getBlacklist(new BlacklistQuery(
                page: $page,
                pageTotal: $pageTotal,
                number: $checkNumber,
            ));

            $io->title(sprintf('Netgsm Blacklist — %s (%d entry/entries)', $account->name, $response->count));
            $displayNumbers = $response->numbers;
            if ($displayNumbers === [] && $response->number !== null && $response->count > 0) {
                $displayNumbers = [$response->number];
            }
            if ($displayNumbers === []) {
                $io->info('No blacklisted numbers returned.');

                return Command::SUCCESS;
            }

            $io->listing(array_map(static fn (string $num): string => CliOptionParser::sanitizeOutput($num, ''), $displayNumbers));

            return Command::SUCCESS;
        } catch (NetgsmExceptionInterface $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
