<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Integration;

use LiveUX\NetgsmBundle\Auth\AuthClient;
use LiveUX\NetgsmBundle\Auth\TokenManager;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\BalanceType;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClient;
use LiveUX\NetgsmBundle\Sms\Request\ReportQuery;
use LiveUX\NetgsmBundle\Sms\Request\SendTemplateRequest;
use LiveUX\NetgsmBundle\Sms\Request\TemplateMessageItem;
use LiveUX\NetgsmBundle\Sms\SmsClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Live end-to-end integration test against Netgsm's official free Sandbox v3 environment
 * (`https://ext-sandbox.netgsm.com.tr`) using Netgsm's public demo account (`8500000000` / `password001`).
 *
 * No real SMS is ever sent or billed. Run via `composer test:sandbox`.
 */
#[Group('sandbox')]
final class SandboxLiveTest extends TestCase
{
    private SmsClient $client;

    protected function setUp(): void
    {
        $httpClient = HttpClient::create();
        $authClient = new AuthClient($httpClient);
        $tokenManager = new TokenManager($authClient, new ArrayAdapter());
        $netgsmHttp = new NetgsmHttpClient($httpClient, $tokenManager);

        $account = new AccountConfig(
            name: 'sandbox_demo',
            sandbox: true,
            username: '8500000000',
            password: 'password001',
            defaultSender: 'TESTHEADER',
            defaultEncoding: SmsEncoding::TURKISH,
        );

        $this->client = new SmsClient($account, $netgsmHttp);
    }

    public function testLiveSandboxFullFlow(): void
    {
        // 1. Senders
        $senders = $this->client->getSenders();
        self::assertGreaterThanOrEqual(1, $senders->count);
        $defaultSender = $this->client->getDefaultSender();
        self::assertSame('TESTHEADER', $defaultSender->sender?->name);

        // 2. Balance (assets+credit and summary)
        $balance = $this->client->getBalance(BalanceType::ASSETS_AND_CREDIT);
        self::assertNotEmpty($balance->entries);
        $summary = $this->client->getBalanceSummary();
        self::assertSame('00', $summary->code);

        // 3. Templates
        $templates = $this->client->getTemplates();
        self::assertGreaterThanOrEqual(1, $templates->count);
        self::assertSame(1, $templates->templates[0]->templateId);

        // 4. Measure length
        $length = $this->client->measureLength('LiveUX NetgsmBundle test mesajı', SmsEncoding::TURKISH);
        self::assertSame(1, $length->parts);
        self::assertTrue($length->fits);

        // 5. Send SMS
        $sent = $this->client->sendText('+905000000000', 'LiveUX NetgsmBundle Sandbox Test');
        self::assertNotSame('', $sent->jobId);
        self::assertSame(1, $sent->accepted);
        self::assertSame(0, $sent->rejected);

        // 6. Send OTP
        $otp = $this->client->sendOtpText('+905000000000', 'Dogrulama kodunuz: 123456');
        self::assertNotSame('', $otp->jobId);

        // 7. Send Template
        $tplSent = $this->client->sendFromTemplate(new SendTemplateRequest(
            templates: [new TemplateMessageItem(1, '+905000000000', ['name' => 'Test', 'code' => '123456'])],
        ));
        self::assertNotSame('', $tplSent->jobId);

        // 8. Reports & Stats
        $reports = $this->client->getReports(new ReportQuery(jobIds: [$sent->jobId]));
        self::assertGreaterThanOrEqual(1, $reports->count);
        $stats = $this->client->getStats($sent->jobId);
        self::assertGreaterThanOrEqual(1, $stats->count);

        // 9. Inbox & Blacklist & Cancel
        $inbox = $this->client->getInbox();
        self::assertGreaterThanOrEqual(1, $inbox->count);
        $blacklist = $this->client->getBlacklist();
        self::assertGreaterThanOrEqual(1, $blacklist->count);
        $cancelled = $this->client->cancelJob($sent->jobId);
        self::assertSame($sent->jobId, $cancelled->jobId);
    }
}
