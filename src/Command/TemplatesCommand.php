<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Request\TemplateListQuery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lists account-owned and public SMS templates available for `POST /send/template` (`GET /templates`).
 */
#[AsCommand(
    name: 'liveux:netgsm:templates',
    description: 'Lists registered and public Netgsm SMS templates along with their placeholder definitions.',
)]
final class TemplatesCommand extends Command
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
            ->addOption('private-only', null, InputOption::VALUE_NONE, 'Exclude public Netgsm templates')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Filter by template type (e.g. AUTH_OTP)')
            ->addOption('search', null, InputOption::VALUE_REQUIRED, 'Search template description')
            ->addOption('content', null, InputOption::VALUE_REQUIRED, 'Search template body content')
            ->addOption('page', 'p', InputOption::VALUE_REQUIRED, 'Zero-based page index', '0')
            ->addOption('size', null, InputOption::VALUE_REQUIRED, 'Page size (1-100)', '20');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $accountOption = CliOptionParser::parseOptionalString($input->getOption('account'), '--account', $io);
        $type = CliOptionParser::parseOptionalString($input->getOption('type'), '--type', $io);
        $search = CliOptionParser::parseOptionalString($input->getOption('search'), '--search', $io);
        $content = CliOptionParser::parseOptionalString($input->getOption('content'), '--content', $io);
        $page = CliOptionParser::parseBoundedInt($input->getOption('page'), '--page', 0, null, $io);
        $size = CliOptionParser::parseBoundedInt($input->getOption('size'), '--size', 1, 100, $io);
        if ($accountOption === false || $type === false || $search === false || $content === false || $page === false || $size === false) {
            return Command::FAILURE;
        }

        try {
            $account = $this->config->getAccount($accountOption);
            $client = $this->manager->sms($account);

            $query = new TemplateListQuery(
                includePublic: !(bool) $input->getOption('private-only'),
                type: $type,
                search: $search,
                content: $content,
                page: $page,
                size: $size,
            );

            $response = $client->getTemplates($query);
            $io->title(sprintf('Netgsm SMS Templates — %s (%d total, page %d/%d)', $account->name, $response->total, $response->page + 1, max(1, $response->totalPages)));

            if ($response->templates === []) {
                $io->info('No templates matched your filter.');

                return Command::SUCCESS;
            }

            $rows = [];
            foreach ($response->templates as $tpl) {
                $params = array_map(
                    static fn ($p): string => sprintf('%s:%s', CliOptionParser::sanitizeOutput($p->name, ''), CliOptionParser::sanitizeOutput($p->rawType, '')),
                    $tpl->parameters,
                );
                $rows[] = [
                    (string) $tpl->templateId,
                    CliOptionParser::sanitizeOutput($tpl->type),
                    $tpl->isPublic ? 'Public' : 'Account',
                    CliOptionParser::sanitizeOutput($tpl->content, ''),
                    implode(', ', $params),
                ];
            }

            $io->table(['ID', 'Type', 'Scope', 'Content', 'Parameters'], $rows);

            return Command::SUCCESS;
        } catch (NetgsmExceptionInterface $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
