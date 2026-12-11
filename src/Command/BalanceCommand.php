<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Enum\BalanceServiceGroup;
use LiveUX\NetgsmBundle\Enum\BalanceType;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Displays remaining packages, campaigns, and TRY credit balance for a Netgsm account (`GET /balance`).
 */
#[AsCommand(
    name: 'liveux:netgsm:balance',
    description: 'Queries remaining SMS packages, service assets, and credit balance from Netgsm API v3.',
)]
final class BalanceCommand extends Command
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
            ->addOption('stip', null, InputOption::VALUE_REQUIRED, 'Balance mode: 1 (assets), 2 (summary), 3 (assets + credit)', '3')
            ->addOption('service', 's', InputOption::VALUE_REQUIRED, 'Optional service group filter (sms, otp, ses, fax, whatsapp, etc.)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $accountOption = CliOptionParser::parseOptionalString($input->getOption('account'), '--account', $io);
        if ($accountOption === false) {
            return Command::FAILURE;
        }
        $stipRaw = trim((string) $input->getOption('stip'));
        $stipInt = ctype_digit($stipRaw) ? PayloadCaster::toNullableInt($stipRaw) : null;
        $balanceType = $stipInt !== null ? BalanceType::tryFrom($stipInt) : null;

        if ($balanceType === null) {
            $io->error(sprintf('Invalid --stip value "%s". Allowed: 1 (assets), 2 (summary), 3 (assets + credit).', $stipRaw));

            return Command::FAILURE;
        }
        $serviceGroup = $this->resolveServiceGroup($input->getOption('service'), $balanceType, $io);
        if ($serviceGroup === false) {
            return Command::FAILURE;
        }

        try {
            $account = $this->config->getAccount($accountOption);
            $client = $this->manager->sms($account);

            $io->title(sprintf('Netgsm Balance — %s (%s)', $account->name, $account->sandbox ? 'SANDBOX' : 'LIVE'));

            if ($balanceType === BalanceType::SUMMARY) {
                $summary = $client->getBalanceSummary();
                $summaryType = $summary->type ?? ($summary->isPostpaid() ? 'Postpaid' : ($summary->balanceRaw === null ? 'None' : 'TRY Credit'));
                $io->definitionList(
                    ['Code' => CliOptionParser::sanitizeOutput($summary->code, '')],
                    ['Balance' => $summary->balanceRaw !== null ? CliOptionParser::sanitizeOutput($summary->balanceRaw, '') : '<none>'],
                    ['Type' => CliOptionParser::sanitizeOutput($summaryType, '')],
                );

                return Command::SUCCESS;
            }

            $response = $client->getBalance($balanceType, $serviceGroup);

            if ($response->entries === []) {
                $io->warning('No balance assets found for this account/filter.');

                return Command::SUCCESS;
            }

            $rows = [];
            foreach ($response->entries as $entry) {
                $rows[] = [CliOptionParser::sanitizeOutput($entry->balanceName, ''), CliOptionParser::sanitizeOutput($entry->amountRaw, '')];
            }

            $io->table(['Asset / Package', 'Remaining Amount'], $rows);

            return Command::SUCCESS;
        } catch (NetgsmExceptionInterface $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    private function resolveServiceGroup(mixed $rawOption, BalanceType $balanceType, SymfonyStyle $io): BalanceServiceGroup|false|null
    {
        if ($rawOption === null) {
            return null;
        }

        $serviceRaw = is_string($rawOption) ? strtolower(trim($rawOption)) : '';
        if ($serviceRaw === '') {
            $io->error('Option --service cannot be empty when specified.');

            return false;
        }

        if ($balanceType === BalanceType::SUMMARY) {
            $io->error('Option --service cannot be combined with --stip=2 (summary mode).');

            return false;
        }

        $serviceGroup = BalanceServiceGroup::tryFrom($serviceRaw);
        if ($serviceGroup === null) {
            $io->error(sprintf('Unsupported service group "%s".', $serviceRaw));

            return false;
        }

        return $serviceGroup;
    }
}
