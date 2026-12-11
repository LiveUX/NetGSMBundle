<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lists approved sender headers and optionally updates the default sender header (`GET /senders`, `PUT /senders/default`).
 */
#[AsCommand(
    name: 'liveux:netgsm:senders',
    description: 'Lists Netgsm sender headers and shows or updates the account default sender.',
)]
final class SendersCommand extends Command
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
            ->addOption('set-default', null, InputOption::VALUE_REQUIRED, 'Set the specified sender header as the account default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $accountOption = CliOptionParser::parseOptionalString($input->getOption('account'), '--account', $io);
        $newDefault = CliOptionParser::parseOptionalString($input->getOption('set-default'), '--set-default', $io);
        if ($accountOption === false || $newDefault === false) {
            return Command::FAILURE;
        }

        try {
            $account = $this->config->getAccount($accountOption);
            $client = $this->manager->sms($account);

            $io->title(sprintf('Netgsm Sender Headers — %s (%s)', $account->name, $account->sandbox ? 'SANDBOX' : 'LIVE'));

            if ($newDefault !== null) {
                $updated = $client->setDefaultSender($newDefault);
                $updatedName = $updated->sender !== null ? $updated->sender->name : null;
                $io->success(sprintf('Default sender header updated to "%s".', CliOptionParser::sanitizeOutput($updatedName ?? $newDefault, '')));
            }

            $defaultEntry = $client->getDefaultSender()->sender;
            $defaultSender = $defaultEntry !== null ? $defaultEntry->name : null;
            $senders = $client->getSenders();

            if ($senders->senders === []) {
                $io->info('No sender headers registered on this account.');

                return Command::SUCCESS;
            }

            $rows = [];
            foreach ($senders->senders as $entry) {
                $rows[] = [
                    CliOptionParser::sanitizeOutput($entry->name),
                    $entry->type->value,
                    (string) $entry->brandCode,
                    $entry->usable ? 'Yes' : 'No',
                    $entry->name !== null && $entry->name === $defaultSender ? 'Default' : '',
                    $entry->reason !== null ? $entry->reason->value : '—',
                ];
            }

            $io->table(['Header', 'Type', 'Brand Code', 'Usable', 'Default', 'Restriction'], $rows);

            return Command::SUCCESS;
        } catch (NetgsmExceptionInterface $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
