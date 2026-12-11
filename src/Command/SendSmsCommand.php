<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Response\SendSmsResponse;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sends a test SMS or OTP message via Netgsm API v3, or measures SMS segment length without sending.
 */
#[AsCommand(
    name: 'liveux:netgsm:send',
    description: 'Sends a standard or OTP SMS via Netgsm API v3 (or measures SMS part length with --measure-only).',
)]
final class SendSmsCommand extends Command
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
            ->addArgument('recipient', InputArgument::REQUIRED, 'Recipient phone number (or message text when only 1 argument is passed with --measure-only)')
            ->addArgument('message', InputArgument::OPTIONAL, 'SMS message text (required when sending)')
            ->addOption('account', 'a', InputOption::VALUE_REQUIRED, 'Configured Netgsm account name')
            ->addOption('sender', 's', InputOption::VALUE_REQUIRED, 'Override sender header')
            ->addOption('encoding', null, InputOption::VALUE_REQUIRED, 'Encoding: DEFAULT, TURKISH, or UNICODE')
            ->addOption('iys', null, InputOption::VALUE_REQUIRED, 'IYS filter: NONE, BRAND, RETAILER, or BRAND_AND_RETAILER')
            ->addOption('reference-id', null, InputOption::VALUE_REQUIRED, 'Optional correlation referenceId')
            ->addOption('otp', null, InputOption::VALUE_NONE, 'Send via priority OTP endpoint (POST /send/otp)')
            ->addOption('enterprise', null, InputOption::VALUE_NONE, 'Send "x-client: enterprise" header when used with --otp')
            ->addOption('measure-only', null, InputOption::VALUE_NONE, 'Only calculate SMS length via POST /length without sending')
            ->addOption('numeric-sender', null, InputOption::VALUE_NONE, 'Use numeric-sender limits (alphanumericSender=false) with --measure-only');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $measureOnly = (bool) $input->getOption('measure-only');
        $isOtp = (bool) $input->getOption('otp');
        $isEnterprise = (bool) $input->getOption('enterprise');
        $numericSender = (bool) $input->getOption('numeric-sender');

        if ($measureOnly && $isOtp) {
            $io->error('Options --measure-only and --otp are mutually exclusive.');

            return Command::FAILURE;
        }

        $firstArg = (string) $input->getArgument('recipient');
        $secondArg = $input->getArgument('message');

        if ($measureOnly) {
            $recipient = '';
            $text = $secondArg !== null ? (is_string($secondArg) ? $secondArg : '') : $firstArg;
            if (trim($text) === '') {
                $io->error('Message text cannot be empty when using --measure-only.');

                return Command::FAILURE;
            }
        } else {
            if (!is_string($secondArg) || trim($secondArg) === '') {
                $io->error('The "message" argument is required when sending an SMS.');

                return Command::FAILURE;
            }
            $recipient = $firstArg;
            $text = $secondArg;
        }

        $accountOption = CliOptionParser::parseOptionalString($input->getOption('account'), '--account', $io);
        $sender = CliOptionParser::parseOptionalString($input->getOption('sender'), '--sender', $io);
        $referenceId = CliOptionParser::parseOptionalString($input->getOption('reference-id'), '--reference-id', $io);
        $encoding = $this->parseEncoding($input->getOption('encoding'), $io);
        $iysFilter = $this->parseIysFilter($input->getOption('iys'), $io);

        if ($accountOption === false || $sender === false || $referenceId === false || $encoding === false || $iysFilter === false) {
            return Command::FAILURE;
        }

        if (!$this->validateModeOptions($measureOnly, $isOtp, $isEnterprise, $numericSender, $sender, $encoding, $iysFilter, $referenceId, $io)) {
            return Command::FAILURE;
        }

        try {
            $account = $this->config->getAccount($accountOption);
            $client = $this->manager->sms($account);

            if ($measureOnly) {
                return $this->renderMeasurement($io, $client, $account->name, $text, $encoding, !$numericSender);
            }

            if ($isOtp) {
                $enterprise = $isEnterprise ? true : null;
                $otpResponse = $client->sendOtpText($recipient, $text, $sender, $enterprise);
                $io->success(sprintf(
                    'OTP SMS accepted [%s/%s] — jobId: %s',
                    $account->name,
                    $account->sandbox ? 'SANDBOX' : 'LIVE',
                    CliOptionParser::sanitizeOutput($otpResponse->jobId, ''),
                ));

                return Command::SUCCESS;
            }

            $response = $client->sendText($recipient, $text, $sender, $encoding, $iysFilter, $referenceId);
            $this->renderSendResult($io, $account->name, $account->sandbox, $response);

            return Command::SUCCESS;
        } catch (NetgsmExceptionInterface $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    private function renderMeasurement(
        SymfonyStyle $io,
        SmsClientInterface $client,
        string $accountName,
        string $text,
        ?SmsEncoding $encoding,
        bool $alphanumericSender,
    ): int {
        $length = $client->measureLength($text, $encoding, $alphanumericSender);
        $io->title(sprintf('SMS Length Measurement — %s', $accountName));
        $io->definitionList(
            ['Encoding' => $length->encoding->value],
            ['Characters' => (string) $length->length],
            ['SMS Parts' => (string) $length->parts],
            ['Limit' => (string) $length->limit],
            ['Fits Limit' => $length->fits ? 'Yes' : 'No'],
            ['Remaining Total' => (string) $length->remaining],
            ['Remaining Until Next Part' => (string) $length->remainingUntilNextPart],
        );

        return Command::SUCCESS;
    }

    private function renderSendResult(SymfonyStyle $io, string $accountName, bool $sandbox, SendSmsResponse $response): void
    {
        $summary = sprintf(
            'SMS processed [%s/%s] — jobId: %s, status: %s, accepted: %d, rejected: %d',
            $accountName,
            $sandbox ? 'SANDBOX' : 'LIVE',
            CliOptionParser::sanitizeOutput($response->jobId, ''),
            $response->status->value,
            $response->accepted,
            $response->rejected,
        );

        if (!$response->hasRejections()) {
            $io->success($summary);

            return;
        }

        $io->warning($summary);
        $rows = [];
        foreach ($response->rejectedItems as $item) {
            $reasonLabel = $item->reason !== null
                ? $item->reason->value
                : ($item->rawReason !== '' ? CliOptionParser::sanitizeOutput($item->rawReason) : '—');
            $rows[] = [(string) $item->index, CliOptionParser::sanitizeOutput($item->recipient), $reasonLabel];
        }
        if ($rows !== []) {
            $io->table(['Index', 'Recipient', 'Rejection Reason'], $rows);
        }
    }

    private function validateModeOptions(
        bool $measureOnly,
        bool $isOtp,
        bool $isEnterprise,
        bool $numericSender,
        ?string $sender,
        ?SmsEncoding $encoding,
        ?IysFilter $iysFilter,
        ?string $referenceId,
        SymfonyStyle $io,
    ): bool {
        if ($isEnterprise && !$isOtp) {
            $io->error('Option --enterprise can only be used together with --otp.');

            return false;
        }
        if ($numericSender && !$measureOnly) {
            $io->error('Option --numeric-sender can only be used together with --measure-only.');

            return false;
        }
        if ($isOtp && ($encoding !== null || $iysFilter !== null || $referenceId !== null)) {
            $io->error('Options --encoding, --iys, and --reference-id cannot be combined with --otp.');

            return false;
        }
        if ($measureOnly && ($sender !== null || $iysFilter !== null || $referenceId !== null)) {
            $io->error('Options --sender, --iys, and --reference-id cannot be combined with --measure-only.');

            return false;
        }

        return true;
    }

    private function parseEncoding(mixed $raw, SymfonyStyle $io): SmsEncoding|false|null
    {
        $trimmed = CliOptionParser::parseOptionalString($raw, '--encoding', $io);
        if ($trimmed === null || $trimmed === false) {
            return $trimmed;
        }

        $enum = SmsEncoding::tryFrom(strtoupper($trimmed));
        if ($enum === null) {
            $io->error(sprintf('Invalid encoding "%s". Allowed: DEFAULT, TURKISH, UNICODE.', $trimmed));

            return false;
        }

        return $enum;
    }

    private function parseIysFilter(mixed $raw, SymfonyStyle $io): IysFilter|false|null
    {
        $trimmed = CliOptionParser::parseOptionalString($raw, '--iys', $io);
        if ($trimmed === null || $trimmed === false) {
            return $trimmed;
        }

        $enum = IysFilter::tryFrom(strtoupper($trimmed));
        if ($enum === null) {
            $io->error(sprintf('Invalid IYS filter "%s". Allowed: NONE, BRAND, RETAILER, BRAND_AND_RETAILER.', $trimmed));

            return false;
        }

        return $enum;
    }
}
