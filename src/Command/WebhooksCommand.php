<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Registers or deletes Netgsm delivery report and inbound SMS webhooks (`/webhooks/report`, `/webhooks/inbox`).
 */
#[AsCommand(
    name: 'liveux:netgsm:webhooks',
    description: 'Registers or deletes Netgsm delivery report and inbound SMS webhooks.',
)]
final class WebhooksCommand extends Command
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
            ->addArgument('type', InputArgument::REQUIRED, 'Webhook type: "report" or "inbox"')
            ->addArgument('action', InputArgument::REQUIRED, 'Action: "register" or "delete"')
            ->addOption('account', 'a', InputOption::VALUE_REQUIRED, 'Configured Netgsm account name')
            ->addOption('url', 'u', InputOption::VALUE_REQUIRED, 'Public HTTPS callback URL (required for register)')
            ->addOption('header', null, InputOption::VALUE_REQUIRED, 'Optional single ASCII authentication header ("Header-Name: secret")');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $type = strtolower(trim((string) $input->getArgument('type')));
        $action = strtolower(trim((string) $input->getArgument('action')));
        $accountOption = CliOptionParser::parseOptionalString($input->getOption('account'), '--account', $io);
        if ($accountOption === false) {
            return Command::FAILURE;
        }

        if (!in_array($type, ['report', 'inbox'], true)) {
            $io->error('Invalid webhook type. Allowed values: "report", "inbox".');

            return Command::FAILURE;
        }

        if (!in_array($action, ['register', 'delete'], true)) {
            $io->error('Invalid action. Allowed values: "register", "delete".');

            return Command::FAILURE;
        }

        if ($action === 'delete' && ($input->getOption('url') !== null || $input->getOption('header') !== null)) {
            $io->error('Options --url and --header cannot be used with the "delete" action.');

            return Command::FAILURE;
        }

        try {
            $account = $this->config->getAccount($accountOption);
            $client = $this->manager->sms($account);

            if ($action === 'delete') {
                if ($type === 'report') {
                    $client->deleteReportWebhook();
                } else {
                    $client->deleteInboxWebhook();
                }

                $io->success(sprintf('Deleted %s webhook for account "%s".', $type, $account->name));

                return Command::SUCCESS;
            }

            $url = is_string($input->getOption('url')) ? trim($input->getOption('url')) : '';
            if ($url === '') {
                $io->error('Option --url is required when registering a webhook.');

                return Command::FAILURE;
            }

            $header = CliOptionParser::parseOptionalString($input->getOption('header'), '--header', $io);
            if ($header === false) {
                return Command::FAILURE;
            }

            $response = $type === 'report'
                ? $client->registerReportWebhook($url, $header)
                : $client->registerInboxWebhook($url, $header);

            $io->success(sprintf(
                'Registered %s webhook for account "%s": %s (registeredAt: %s)',
                $type,
                $account->name,
                SecretRedactor::redactUrlQuery($response->url),
                $response->registeredAt?->format('Y-m-d H:i:s P') ?? 'n/a',
            ));

            return Command::SUCCESS;
        } catch (NetgsmExceptionInterface $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
