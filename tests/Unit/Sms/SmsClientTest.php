<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Sms;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\BalanceServiceGroup;
use LiveUX\NetgsmBundle\Enum\BalanceType;
use LiveUX\NetgsmBundle\Enum\DeliveryStatus;
use LiveUX\NetgsmBundle\Enum\DirectoryReviewStatus;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\Operator;
use LiveUX\NetgsmBundle\Enum\SenderType;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Enum\SmsJobStatus;
use LiveUX\NetgsmBundle\Enum\TemplateParameterType;
use LiveUX\NetgsmBundle\Event\BeforeSmsSendEvent;
use LiveUX\NetgsmBundle\Event\SmsSendFailedEvent;
use LiveUX\NetgsmBundle\Event\SmsSentEvent;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\InvalidPhoneNumberException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClientInterface;
use LiveUX\NetgsmBundle\Sms\Request\BlacklistQuery;
use LiveUX\NetgsmBundle\Sms\Request\DirectoryContact;
use LiveUX\NetgsmBundle\Sms\Request\InboxQuery;
use LiveUX\NetgsmBundle\Sms\Request\MeasureLengthRequest;
use LiveUX\NetgsmBundle\Sms\Request\ReportQuery;
use LiveUX\NetgsmBundle\Sms\Request\SendDirectoryRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendTemplateRequest;
use LiveUX\NetgsmBundle\Sms\Request\TemplateListQuery;
use LiveUX\NetgsmBundle\Sms\Request\TemplateMessageItem;
use LiveUX\NetgsmBundle\Sms\Response\SendSmsResponse;
use LiveUX\NetgsmBundle\Sms\SmsClient;
use LiveUX\NetgsmBundle\Util\DecimalParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class SmsClientTest extends TestCase
{
    public function testAll21SmsEndpointsAndLifecycleEvents(): void
    {
        $recordedCalls = [];
        $responses = [
            'POST /send' => [
                'jobId' => '17937053582689000017972015',
                'status' => 'QUEUED',
                'accepted' => 2,
                'rejected' => 0,
                'rejectedItems' => [],
                'rejectedItemsTruncated' => false,
                'referenceId' => 'order-42',
            ],
            'POST /send/otp' => [
                'jobId' => 'otp-job-99',
            ],
            'POST /send/template' => [
                'jobId' => 'tpl-job-10',
                'status' => 'SCHEDULED',
                'accepted' => 1,
                'rejected' => 0,
                'rejectedItems' => [],
                'rejectedItemsTruncated' => false,
                'referenceId' => null,
            ],
            'POST /directory/send' => [
                'jobId' => 'dir-job-77',
                'status' => 'QUEUED',
                'review' => 'NONE',
            ],
            'POST /length' => [
                'encoding' => 'TURKISH',
                'length' => 14,
                'parts' => 1,
                'limit' => 917,
                'fits' => true,
                'remaining' => 903,
                'remainingUntilNextPart' => 141,
            ],
            'POST /cancel' => [
                'jobId' => 'tpl-job-10',
                'cancelledAt' => '2026-10-01T12:15:00+03:00',
            ],
            'GET /report' => [
                'count' => 1,
                'page' => 0,
                'reports' => [[
                    'jobId' => '17937053582689000017972015',
                    'number' => '+905000000000',
                    'status' => 'DELIVERED',
                    'operator' => 'NETGSM',
                    'messageLength' => 1,
                    'deliveredAt' => '2026-10-01T12:00:05+03:00',
                    'failReason' => null,
                    'referenceId' => 'order-42',
                ]],
            ],
            'GET /stats' => [
                'jobId' => '17937053582689000017972015',
                'month' => '2026-10',
                'count' => 1,
                'stats' => [[
                    'status' => 'DELIVERED',
                    'failReason' => null,
                    'messageCount' => 2,
                    'totalParts' => 2,
                    'domestic' => true,
                    'charging' => 'PACKAGE',
                    'chargeDescription' => 'SMS Paketi',
                ]],
            ],
            'GET /inbox' => [
                'count' => 1,
                'truncated' => false,
                'messages' => [[
                    'id' => 'in-1',
                    'jobId' => null,
                    'sender' => '+905000000000',
                    'text' => 'ONAY',
                    'operator' => 'TURKCELL',
                    'receivedAt' => '2026-10-01T12:05:00+03:00',
                ]],
            ],
            'GET /senders' => [
                'count' => 1,
                'senders' => [[
                    'name' => 'LIVEUX',
                    'type' => 'ALPHANUMERIC',
                    'brandCode' => 100,
                    'usable' => true,
                    'reason' => null,
                ]],
            ],
            'GET /senders/default' => [
                'sender' => [
                    'name' => 'LIVEUX',
                    'type' => 'ALPHANUMERIC',
                    'brandCode' => 100,
                    'usable' => true,
                    'reason' => null,
                ],
            ],
            'PUT /senders/default' => [
                'sender' => [
                    'name' => 'LIVEUX',
                    'type' => 'ALPHANUMERIC',
                    'brandCode' => 100,
                    'usable' => true,
                    'reason' => null,
                ],
            ],
            'GET /templates' => [
                'count' => 1,
                'page' => 0,
                'total' => 1,
                'totalPages' => 1,
                'templates' => [[
                    'templateId' => 1,
                    'content' => 'Merhaba ${name}, kodunuz ${code}',
                    'type' => 'AUTH_OTP',
                    'description' => 'OTP template',
                    'public' => true,
                    'parameters' => [
                        ['name' => 'name', 'type' => 'TEXT', 'maxLength' => 30],
                        ['name' => 'code', 'type' => 'BIGINT', 'maxLength' => null],
                    ],
                    'createdAt' => '2026-05-18T11:25:12+03:00',
                ]],
            ],
            'GET /blacklist' => [
                'count' => 1,
                'page' => 0,
                'number' => null,
                'numbers' => ['+905000000001'],
            ],
            'POST /blacklist' => [
                'added' => 1,
                'existing' => 0,
                'addedNumbers' => ['+905000000003'],
                'existingNumbers' => [],
            ],
            'DELETE /blacklist' => [
                'removed' => 1,
                'notFound' => 0,
                'removedNumbers' => ['+905000000003'],
                'notFoundNumbers' => [],
            ],
            'POST /webhooks/report' => [
                'url' => 'https://example.com/webhooks/netgsm/report',
                'headers' => 'X-Netgsm-Secret: abc',
                'registeredAt' => '2026-10-01T12:00:00+03:00',
            ],
            'DELETE /webhooks/report' => [],
            'POST /webhooks/inbox' => [
                'url' => 'https://example.com/webhooks/netgsm/inbox',
                'headers' => null,
                'registeredAt' => '2026-10-01T12:00:00+03:00',
            ],
            'DELETE /webhooks/inbox' => [],
            'GET /balance' => [
                'balance' => [
                    ['amount' => 1500, 'balance_name' => 'Adet SMS'],
                    ['amount' => '92,150', 'balance_name' => 'Kredi Bakiye'],
                ],
            ],
        ];

        $fakeHttp = new class($responses, $recordedCalls) implements NetgsmHttpClientInterface {
            /** @var array<string, array<string, mixed>> */
            private array $responses;

            /** @var list<array<string, mixed>> */
            public array $calls;

            /**
             * @param array<string, array<string, mixed>> $responses
             * @param list<array<string, mixed>>          $calls
             */
            public function __construct(array $responses, array &$calls)
            {
                $this->responses = $responses;
                $this->calls = &$calls;
            }

            public function request(
                AccountConfig $account,
                string $method,
                string $path,
                array $query = [],
                ?array $body = null,
                array $headers = [],
            ): array {
                $this->calls[] = [
                    'method' => $method,
                    'path' => $path,
                    'query' => $query,
                    'body' => $body,
                    'headers' => $headers,
                ];

                if ($path === '/balance' && ($query['stip'] ?? null) === 2) {
                    return ['code' => '00', 'balance' => '92,150'];
                }

                return $this->responses[$method . ' ' . $path] ?? [];
            }
        };

        $dispatcher = new EventDispatcher();
        $sentEvents = [];
        $dispatcher->addListener(BeforeSmsSendEvent::class, static function (BeforeSmsSendEvent $e): void {
            if ($e->operation === 'send') {
                $payload = $e->getPayload();
                $payload['appName'] = 'injected-app';
                $e->setPayload($payload);
            }
        });
        $dispatcher->addListener(SmsSentEvent::class, static function (SmsSentEvent $e) use (&$sentEvents): void {
            $sentEvents[] = $e;
        });

        $account = new AccountConfig(
            name: 'main',
            sandbox: true,
            username: '8500000000',
            password: 'password001',
            defaultSender: 'LIVEUX',
            defaultEncoding: SmsEncoding::TURKISH,
            defaultIysFilter: IysFilter::NONE,
            enterpriseOtp: true,
        );

        $client = new SmsClient($account, $fakeHttp, $dispatcher);

        // 1. sendBulk / POST /send
        $sendRes = $client->sendBulk(['05321234567', '+905331234567'], 'Merhaba dünya', referenceId: 'order-42');
        self::assertSame('17937053582689000017972015', $sendRes->jobId);
        self::assertSame(SmsJobStatus::QUEUED, $sendRes->status);
        self::assertFalse($sendRes->hasRejections());
        self::assertSame('injected-app', $recordedCalls[0]['body']['appName']);

        // 2. sendOtpText / POST /send/otp with x-client: enterprise
        $otpRes = $client->sendOtpText('05321234567', 'Kodunuz: 456789');
        self::assertSame('otp-job-99', $otpRes->jobId);
        self::assertSame(['x-client' => 'enterprise'], $recordedCalls[1]['headers']);

        // 3. sendFromTemplate / POST /send/template
        $tplRes = $client->sendFromTemplate(new SendTemplateRequest(
            templates: [new TemplateMessageItem(1, '05321234567', ['name' => 'Ali', 'code' => '1234'])],
        ));
        self::assertTrue($tplRes->isScheduled());

        // 4. sendToDirectory / POST /directory/send
        $dirRes = $client->sendToDirectory(new SendDirectoryRequest(
            text: 'Kampanya bildirimi',
            groupIds: [12],
            contacts: [new DirectoryContact('+905321234567', 'Ali', 'Yilmaz')],
        ));
        self::assertSame(DirectoryReviewStatus::NONE, $dirRes->review);
        self::assertFalse($dirRes->requiresReview());

        // 5. measureLength / POST /length (DTO with null encoding inherits account defaultEncoding; empty text "" is allowed per sms-v3.yaml)
        $lenRes = $client->measureLength(new MeasureLengthRequest('Merhaba dünya!'));
        self::assertSame(1, $lenRes->parts);
        self::assertTrue($lenRes->fits);
        self::assertSame('TURKISH', $recordedCalls[4]['body']['encoding'] ?? null);
        self::assertSame('', (new MeasureLengthRequest(''))->toArray()['text']);

        $caughtTooLong = false;
        try {
            new MeasureLengthRequest(str_repeat('a', 10001));
        } catch (ConfigurationException) {
            $caughtTooLong = true;
        }
        self::assertTrue($caughtTooLong);

        // SendDirectoryRequest rejects recipients-only when both groupIds and contacts are empty
        $caughtDirRecipientsOnly = false;
        try {
            new SendDirectoryRequest(text: 'Kampanya', recipients: ['+905321234567']);
        } catch (ConfigurationException) {
            $caughtDirRecipientsOnly = true;
        }
        self::assertTrue($caughtDirRecipientsOnly);

        // 6. cancelJob / POST /cancel
        $cancelRes = $client->cancelJob('tpl-job-10');
        self::assertSame('tpl-job-10', $cancelRes->jobId);
        self::assertNotNull($cancelRes->cancelledAt);

        // 7. getReports / GET /report
        $repRes = $client->getReports(new ReportQuery(jobIds: ['17937053582689000017972015']));
        self::assertSame(1, $repRes->count);
        self::assertSame(DeliveryStatus::DELIVERED, $repRes->reports[0]->status);
        self::assertSame(Operator::NETGSM, $repRes->reports[0]->operator);

        // 8. getStats / GET /stats
        $statsRes = $client->getStats('17937053582689000017972015', '2026-10');
        self::assertSame(2, $statsRes->stats[0]->messageCount);

        // 9. getInbox / GET /inbox
        $inboxRes = $client->getInbox(new InboxQuery(
            new DateTimeImmutable('2026-10-01T00:00:00+03:00'),
            new DateTimeImmutable('2026-10-02T00:00:00+03:00'),
        ));
        self::assertSame('ONAY', $inboxRes->messages[0]->text);

        // 10-12. Senders
        $sendersRes = $client->getSenders();
        self::assertCount(1, $sendersRes->getUsableSenders());
        self::assertSame(SenderType::ALPHANUMERIC, $sendersRes->senders[0]->type);
        self::assertSame('LIVEUX', $client->getDefaultSender()->sender?->name);
        self::assertSame('LIVEUX', $client->setDefaultSender('LIVEUX')->sender?->name);

        // 13. Templates
        $tplList = $client->getTemplates(new TemplateListQuery(includePublic: true, type: 'AUTH_OTP'));
        self::assertSame(TemplateParameterType::BIGINT, $tplList->templates[0]->parameters[1]->type);

        // 14-16. Blacklist (query normalizes single & comma-separated domestic Turkish numbers and rejects >100 or international numbers)
        self::assertSame(['number' => '+905321234567'], (new BlacklistQuery(number: '0532 123 45 67'))->toQueryArray());
        self::assertSame(
            ['number' => '+905321234567,+905331234567'],
            (new BlacklistQuery(number: '0532 123 45 67, 05331234567'))->toQueryArray(),
        );
        self::assertSame(
            ['number' => '+905321234567,+902121234567'],
            (new BlacklistQuery(number: ['05321234567', '02121234567']))->toQueryArray(),
        );
        self::assertSame(['+905000000001'], $client->getBlacklist(new BlacklistQuery())->numbers);
        self::assertSame(1, $client->addToBlacklist(['+905000000003'])->added);
        self::assertSame(1, $client->removeFromBlacklist(['+905000000003'])->removed);

        foreach ([
            static fn (): BlacklistQuery => new BlacklistQuery(number: ''),
            static fn (): BlacklistQuery => new BlacklistQuery(number: ','),
            static fn (): BlacklistQuery => new BlacklistQuery(number: []),
            static fn (): BlacklistQuery => new BlacklistQuery(number: ['05321234567', '']),
            static fn (): BlacklistQuery => new BlacklistQuery(number: '+491512345678'),
            static fn (): BlacklistQuery => new BlacklistQuery(number: array_fill(0, 101, '+905321234567')),
            static fn (): mixed => $client->addToBlacklist(['+491512345678']),
        ] as $invalidBlacklistCall) {
            $caughtBlacklistErr = false;
            try {
                $invalidBlacklistCall();
            } catch (ConfigurationException|InvalidPhoneNumberException) {
                $caughtBlacklistErr = true;
            }
            self::assertTrue($caughtBlacklistErr);
        }

        // SendSmsResponse defaults rejected to count($rejectedItems)
        $partial = SendSmsResponse::fromArray([
            'jobId' => 'job-partial',
            'rejectedItems' => [['index' => 0, 'recipient' => '+905321234567', 'reason' => 'BLACKLISTED']],
        ]);
        self::assertSame(1, $partial->rejected);
        self::assertTrue($partial->hasRejections());

        // 17-20. Webhooks
        self::assertSame('https://example.com/webhooks/netgsm/report', $client->registerReportWebhook('https://example.com/webhooks/netgsm/report', 'X-Netgsm-Secret: abc')->url);
        $client->deleteReportWebhook();
        self::assertSame('https://example.com/webhooks/netgsm/inbox', $client->registerInboxWebhook('https://example.com/webhooks/netgsm/inbox')->url);
        $client->deleteInboxWebhook();

        // 21. Balance (list + summary) & DecimalParser multi-separator thousands-grouped integers
        $balanceList = $client->getBalance(BalanceType::ASSETS_AND_CREDIT, BalanceServiceGroup::SMS);
        self::assertSame(92.15, $balanceList->getCreditAmount());
        $summary = $client->getBalanceSummary();
        self::assertSame(92.15, $summary->balanceNumeric);
        self::assertFalse($summary->isSmsUnit());
        self::assertSame(1250000.0, DecimalParser::parseNullableFloat('1.250.000'));
        self::assertSame(1250000.0, DecimalParser::parseNullableFloat('1,250,000'));
        self::assertSame(92.15, DecimalParser::parseNullableFloat('92,150'));
        self::assertNull(DecimalParser::parseNullableFloat('1.2.3'));

        // TemplateMessageItem 0-based numeric param keys serialize as JSON object {}, never array []
        $numericParamsItem = new TemplateMessageItem(1, '+905321234567', ['0' => 'Ali', '1' => '1234']);
        self::assertSame(
            '{"templateId":1,"recipient":"+905321234567","params":{"0":"Ali","1":"1234"}}',
            json_encode($numericParamsItem->toArray(), JSON_THROW_ON_ERROR),
        );

        self::assertCount(4, $sentEvents);
    }

    public function testDispatchesFailedEventWhenSendThrows(): void
    {
        $failingHttp = new class implements NetgsmHttpClientInterface {
            public function request(AccountConfig $account, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): array
            {
                throw new ValidationException('Rejected header', 422);
            }
        };

        $dispatcher = new EventDispatcher();
        $failedEvents = [];
        $dispatcher->addListener(SmsSendFailedEvent::class, static function (SmsSendFailedEvent $e) use (&$failedEvents): void {
            $failedEvents[] = $e;
        });

        $client = new SmsClient(new AccountConfig(name: 'main', defaultSender: 'BAD'), $failingHttp, $dispatcher);

        try {
            $client->sendText('05321234567', 'Hello');
            self::fail('Expected ValidationException');
        } catch (ValidationException) {
            self::assertCount(1, $failedEvents);
            self::assertSame('send', $failedEvents[0]->operation);
        }
    }
}
