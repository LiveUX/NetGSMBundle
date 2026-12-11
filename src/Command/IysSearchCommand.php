<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Queries Turkish IYS consent status for a phone number or email address (`GET /iys/v1/consents`).
 */
#[AsCommand(
    name: 'liveux:netgsm:iys-search',
    description: 'Queries IYS commercial consent status for a recipient via Netgsm IYS API v1.',
)]
final class IysSearchCommand extends Command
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
            ->addArgument('recipient', InputArgument::REQUIRED, 'Phone (+905XXXXXXXXX) or email address')
            ->addOption('account', 'a', InputOption::VALUE_REQUIRED, 'Configured Netgsm account name')
            ->addOption('brand-code', 'b', InputOption::VALUE_REQUIRED, 'IYS brandCode (defaults to account iys_brand_code)')
            ->addOption('recipient-type', 'r', InputOption::VALUE_REQUIRED, 'BIREYSEL or TACIR', RecipientType::BIREYSEL->value)
            ->addOption('type', 't', InputOption::VALUE_REQUIRED, 'MESAJ, ARAMA, or EPOSTA', ConsentType::MESAJ->value)
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Optional IYS path: SANTRAL, SMSAPI, or WEBPORTAL')
            ->addOption('ref-id', null, InputOption::VALUE_REQUIRED, 'Optional caller reference ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $recipient = trim((string) $input->getArgument('recipient'));
        if ($recipient === '') {
            $io->error('The "recipient" argument cannot be empty.');

            return Command::FAILURE;
        }

        $accountOption = CliOptionParser::parseOptionalString($input->getOption('account'), '--account', $io);
        $brandCode = CliOptionParser::parseOptionalBoundedInt($input->getOption('brand-code'), '--brand-code', 1, 2147483647, $io);
        $refId = CliOptionParser::parseOptionalString($input->getOption('ref-id'), '--ref-id', $io);
        if ($accountOption === false || $brandCode === false || $refId === false) {
            return Command::FAILURE;
        }

        $recipientType = RecipientType::tryFrom(strtoupper(trim((string) $input->getOption('recipient-type'))));
        if ($recipientType === null) {
            $io->error('Invalid --recipient-type. Allowed: BIREYSEL, TACIR.');

            return Command::FAILURE;
        }

        $consentType = ConsentType::tryFrom(strtoupper(trim((string) $input->getOption('type'))));
        if ($consentType === null) {
            $io->error('Invalid --type. Allowed: MESAJ, ARAMA, EPOSTA.');

            return Command::FAILURE;
        }

        $iysPath = $this->parseIysPath($input->getOption('path'), $io);
        if ($iysPath === false) {
            return Command::FAILURE;
        }

        try {
            $account = $this->config->getAccount($accountOption);
            $response = $this->manager->iys($account)->searchConsent($recipient, $recipientType, $consentType, $brandCode, $iysPath, $refId);

            $io->title(sprintf('Netgsm IYS Consent Query — %s', $account->name));
            if ($response->consents === []) {
                $io->warning('No consent records returned.');

                return Command::SUCCESS;
            }

            $rows = [];
            foreach ($response->consents as $entry) {
                $rows[] = [
                    CliOptionParser::sanitizeOutput($entry->recipient),
                    $entry->recipientType !== null ? $entry->recipientType->value : '—',
                    $entry->type !== null ? $entry->type->value : '—',
                    $entry->status !== null ? $entry->status->value : 'NOT FOUND',
                    $entry->source !== null ? $entry->source->value : '—',
                    $entry->consentDate !== null ? $entry->consentDate->format('Y-m-d H:i:s') : '—',
                    (string) $entry->errorCode,
                ];
            }

            $io->table(['Recipient', 'Recipient Type', 'Channel', 'Status', 'Source', 'Consent Date', 'Error Code'], $rows);

            return Command::SUCCESS;
        } catch (NetgsmExceptionInterface $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    private function parseIysPath(mixed $raw, SymfonyStyle $io): IysPath|false|null
    {
        $trimmed = CliOptionParser::parseOptionalString($raw, '--path', $io);
        if ($trimmed === null || $trimmed === false) {
            return $trimmed;
        }

        $path = IysPath::tryFrom(strtoupper($trimmed));
        if ($path === null) {
            $io->error(sprintf('Invalid --path "%s". Allowed: SANTRAL, SMSAPI, WEBPORTAL.', $trimmed));

            return false;
        }

        return $path;
    }
}
