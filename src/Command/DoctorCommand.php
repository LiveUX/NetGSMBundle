<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Enum\BalanceType;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Verifies NetgsmBundle configuration, account authentication readiness, and live/sandbox API connectivity.
 */
#[AsCommand(
    name: 'liveux:netgsm:doctor',
    description: 'Diagnoses LiveUX NetgsmBundle configuration, accounts, and API connectivity.',
)]
final class DoctorCommand extends Command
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
            ->addOption('account', 'a', InputOption::VALUE_REQUIRED, 'Check only a specific configured account profile')
            ->addOption('offline', null, InputOption::VALUE_NONE, 'Validate local configuration without making HTTP requests');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('LiveUX NetgsmBundle Doctor');

        $accountOption = CliOptionParser::parseOptionalString($input->getOption('account'), '--account', $io);
        if ($accountOption === false) {
            return Command::FAILURE;
        }

        $accountNames = $accountOption !== null
            ? [$accountOption]
            : $this->config->getAccountNames();

        if ($accountNames === []) {
            $io->error('No Netgsm accounts are configured under "liveux_netgsm.accounts".');

            return Command::FAILURE;
        }

        $offline = (bool) $input->getOption('offline');
        $hasFailure = false;

        foreach ($accountNames as $name) {
            if (!$this->diagnoseAccount($io, $name, $offline)) {
                $hasFailure = true;
            }
        }

        if ($hasFailure) {
            $io->error('One or more Netgsm diagnostics failed.');

            return Command::FAILURE;
        }

        $io->success('All Netgsm diagnostics passed.');

        return Command::SUCCESS;
    }

    private function diagnoseAccount(SymfonyStyle $io, string $name, bool $offline): bool
    {
        try {
            $account = $this->config->getAccount($name);
        } catch (NetgsmExceptionInterface $e) {
            $io->error($e->getMessage());

            return false;
        }

        $io->section(sprintf('Account "%s" (%s)', $account->name, $account->sandbox ? 'SANDBOX' : 'LIVE'));
        $io->definitionList(
            ['Environment' => $account->sandbox ? 'Sandbox (Auth v3 + SMS v3 only)' : 'Production Live'],
            ['Auth Base URL' => $account->getEffectiveAuthBaseUrl()],
            ['SMS Base URL' => $account->getEffectiveSmsBaseUrl()],
            ['Authentication' => $this->describeAuthentication($account)],
            ['Default Sender' => $account->defaultSender ?? '<not set>'],
            ['Default Encoding / IYS' => sprintf('%s / %s', $account->defaultEncoding->value, $account->defaultIysFilter->value)],
            ['IYS Brand / WhatsApp From' => sprintf('%s / %s', $account->iysBrandCode !== null ? (string) $account->iysBrandCode : '<not set>', $account->whatsappFrom ?? '<not set>')],
        );

        if (!$account->hasAnyAuthentication()) {
            $io->error(sprintf('Account "%s" has no credentials configured.', $account->name));

            return false;
        }

        if ($offline) {
            return true;
        }

        $canAuthSms = $account->hasStaticAccessToken()
            || $account->hasApiKey()
            || (($account->sandbox || $account->authBaseUrl !== null) && $account->hasCredentials());

        if (!$canAuthSms) {
            $io->note(sprintf('Account "%s" has no SMS v3 credentials configured for this environment; skipping online SMS v3 check.', $account->name));

            return true;
        }

        return $this->runOnlineSmsCheck($io, $account);
    }

    private function describeAuthentication(AccountConfig $account): string
    {
        $modes = [];
        if ($account->hasStaticAccessToken()) {
            $modes[] = 'Static Bearer Token';
        }
        if ($account->apiKey !== null) {
            $modes[] = 'API Key (refresh_token)';
        }
        if ($account->iysApiKey !== null) {
            $modes[] = 'Dedicated IYS API Key';
        }
        if ($account->hasCredentials()) {
            $modes[] = 'Username / Password';
        }

        return $modes !== [] ? implode(', ', $modes) : 'MISSING';
    }

    private function runOnlineSmsCheck(SymfonyStyle $io, AccountConfig $account): bool
    {
        try {
            $client = $this->manager->sms($account);
            $senders = $client->getSenders();
            $balance = $client->getBalance(BalanceType::ASSETS_AND_CREDIT);
            $usableCount = count($senders->getUsableSenders());
            $credit = $balance->getCreditAmount();

            $io->writeln(sprintf(
                '  <info>OK</info> Auth & SMS API reachable — %d sender(s) (%d usable), %d balance asset(s)%s.',
                $senders->count,
                $usableCount,
                count($balance->entries),
                $credit !== null ? sprintf(', Credit: %.2f TRY', $credit) : '',
            ));

            return true;
        } catch (NetgsmExceptionInterface $e) {
            $io->error(sprintf('API check failed for account "%s": %s', $account->name, $e->getMessage()));

            return false;
        }
    }
}
