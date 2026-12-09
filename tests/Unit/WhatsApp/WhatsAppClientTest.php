<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\WhatsApp;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Event\WhatsAppWebhookEvent;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\ForbiddenException;
use LiveUX\NetgsmBundle\Exception\InsufficientCreditException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Http\WhatsAppHttpClient;
use LiveUX\NetgsmBundle\Webhook\Controller\WebhookController;
use LiveUX\NetgsmBundle\Webhook\Payload\WhatsAppWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\WebhookHeaderVerifier;
use LiveUX\NetgsmBundle\Webhook\WebhookPayloadParser;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMediaType;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMessageStatus;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppTemplateCategory;
use LiveUX\NetgsmBundle\WhatsApp\Request\CreateWhatsAppTemplateRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppLocationRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppMediaRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\UpdateWhatsAppProfileRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\WhatsAppMessageListQuery;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppActionResponse;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppMessageResponse;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppTemplateListResponse;
use LiveUX\NetgsmBundle\WhatsApp\WhatsAppClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

final class WhatsAppClientTest extends TestCase
{
    public function testAllWhatsAppEndpointsAndMultipartUploads(): void
    {
        $paths = [];
        $audioBody = '';
        $textBody = '';
        $mockHttp = new MockHttpClient(function (string $method, string $url, array $options) use (&$paths, &$audioBody, &$textBody): MockResponse {
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $paths[] = $method . ' ' . $path;
            if (str_ends_with($path, '/messages/audio')) {
                $audioBody = (string) ($options['body'] ?? '');
            }
            if (str_ends_with($path, '/messages/text')) {
                $textBody = (string) ($options['body'] ?? '');
            }

            return match (true) {
                str_ends_with($path, '/messages/text') => new MockResponse(json_encode(['status' => true, 'data' => ['id' => 'wa-text-1', 'status' => 'sending', 'component' => 'text', 'created_at' => '2026-03-11 11:07:20', 'updated_at' => '2026-09-25 14:30:00', 'view_at' => '2026-31-02 10:00:00']], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/messages/template') => new MockResponse(json_encode(['status' => true, 'data' => ['id' => 'wa-otp-1', 'status' => 'sending', 'component' => 'template']], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/messages/image') => new MockResponse(json_encode(['status' => true, 'data' => ['id' => 'wa-img-1', 'status' => 'sending', 'component' => 'image']], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/messages/video') => new MockResponse(json_encode(['status' => true, 'data' => ['id' => 'wa-vid-1', 'status' => 'sending', 'component' => 'video']], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/messages/audio') => new MockResponse(json_encode(['status' => true, 'data' => ['id' => 'wa-aud-1', 'status' => 'sending', 'component' => 'audio']], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/messages/document') => new MockResponse(json_encode(['status' => true, 'data' => ['status' => true, 'data' => ['messages' => [['id' => 'wa-doc-1']]]]], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/messages/location') => new MockResponse(json_encode(['status' => true, 'data' => ['messages' => [['id' => 'wa-loc-1']]]], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/messages/replyReaction') => new MockResponse(json_encode(['status' => true, 'data' => ['messages' => [['id' => 'wa-react-1']]]], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/messages/list') => new MockResponse(json_encode(['status' => true, 'data' => ['current_page' => 1, 'total_records' => '1', 'total_pages' => 1, 'rows' => [['id' => 'wamid.1', 'status' => 'received', 'from_user_id' => 'TR.123', 'text' => ['message' => 'Merhaba']]]]], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/template/list') => new MockResponse(json_encode(['status' => true, 'data' => [['id' => 'tpl-1', 'name' => 'netgsm_verify_code', 'language' => 'tr', 'category' => 'AUTHENTICATION', 'status' => 'APPROVED', 'components' => []]]], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/template/create') => new MockResponse(json_encode(['status' => true, 'data' => ['id' => 'tpl-2', 'status' => 'PENDING', 'category' => 'UTILITY']], JSON_THROW_ON_ERROR)),
                str_ends_with($path, '/profile/setting') && $method === 'GET' => new MockResponse(json_encode(['status' => true, 'data' => [['about' => 'Support', 'description' => '', 'email' => 'info@liveux.dev', 'address' => '', 'vertical' => 'RETAIL', 'websites' => ['https://liveux.dev'], 'profile_picture_url' => '', 'messaging_product' => 'whatsapp']]], JSON_THROW_ON_ERROR)),
                default => new MockResponse(json_encode(['status' => true, 'data' => ['success' => true]], JSON_THROW_ON_ERROR)),
            };
        });

        $account = new AccountConfig(name: 'wa', username: '8500000000', password: 'secret', whatsappFrom: '908500000000');
        $client = new WhatsAppClient($account, new WhatsAppHttpClient($mockHttp));

        // Blank $from ('   ') must fall back to AccountConfig::$whatsappFrom
        $textResp = $client->sendText('905321234567', 'Merhaba', from: '   ');
        self::assertSame('wa-text-1', $textResp->id);
        self::assertStringContainsString('"from":"908500000000"', $textBody);
        // Netgsm YYYY-DD-MM: 2026-03-11 = 3 November 2026; standard YYYY-MM-DD fallback avoids 2028 rollover; impossible date returns null
        self::assertSame('2026-11-03 11:07:20', $textResp->getCreatedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-09-25 14:30:00', $textResp->getUpdatedAt()?->format('Y-m-d H:i:s'));
        self::assertNull($textResp->getViewAt());
        self::assertFalse(WhatsAppActionResponse::fromArray(['data' => ['success' => 'false']])->success);
        self::assertTrue(WhatsAppActionResponse::fromArray(['success' => true])->success);
        self::assertTrue(WhatsAppActionResponse::fromArray(['status' => 'success'])->success);
        self::assertTrue(WhatsAppActionResponse::fromArray(['status' => 'OK'])->success);
        self::assertFalse(WhatsAppActionResponse::fromArray(['status' => true, 'data' => ['status' => true, 'data' => ['success' => false]]])->success);
        self::assertNull(WhatsAppMessageResponse::fromArray(['created_at' => '0000-00-00 00:00:00'])->getCreatedAt());
        $doubleWrappedMsg = WhatsAppMessageResponse::fromArray(['status' => true, 'data' => ['status' => true, 'data' => ['id' => 'wa-nested-1', 'to' => '905321234567', 'text' => ['body' => 'Meta body']]]]);
        self::assertSame('wa-nested-1', $doubleWrappedMsg->id);
        self::assertSame('905321234567', $doubleWrappedMsg->to);
        self::assertSame('Meta body', $doubleWrappedMsg->textMessage);
        $metaPagedTemplates = WhatsAppTemplateListResponse::fromArray([
            'status' => true,
            'data' => [
                'data' => [['id' => 't-meta', 'name' => 'hello', 'language' => 'tr', 'category' => 'UTILITY', 'status' => 'APPROVED', 'components' => []]],
                'paging' => ['cursors' => ['before' => 'a', 'after' => 'b']],
            ],
        ]);
        self::assertCount(1, $metaPagedTemplates->templates);
        self::assertSame('t-meta', $metaPagedTemplates->templates[0]->id);
        $canonicalListQuery = new WhatsAppMessageListQuery('905321234567', startDate: "2026-2-5\t9:05:00", endDate: '2026-2-6  8:00:00');
        self::assertSame('2026-02-05 09:05:00', $canonicalListQuery->toArray($account)['filters']['start_date']);
        self::assertSame('2026-02-06 08:00:00', $canonicalListQuery->toArray($account)['filters']['end_date']);

        // Double-wrapped getBusinessProfile() + custom mimeType override on SendWhatsAppMediaRequest
        $nestedProfileHttp = new MockHttpClient([
            new MockResponse(json_encode(['status' => true, 'data' => ['data' => [['about' => 'Nested Co', 'email' => 'nested@example.com']]]], JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode(['status' => true, 'data' => ['id' => 'wa-mime-1']], JSON_THROW_ON_ERROR)),
        ]);
        $nestedWaClient = new WhatsAppClient($account, new WhatsAppHttpClient($nestedProfileHttp));
        $nestedProfile = $nestedWaClient->getBusinessProfile();
        self::assertNotNull($nestedProfile);
        self::assertSame('Nested Co', $nestedProfile->about);
        self::assertSame('nested@example.com', $nestedProfile->email);
        self::assertSame('wa-mime-1', $nestedWaClient->sendMedia(new SendWhatsAppMediaRequest('905321234567', WhatsAppMediaType::AUDIO, fileContent: 'RAW', filename: 'voice.bin', mimeType: 'audio/ogg'))->id);

        self::assertSame('wa-otp-1', $client->sendOtp('905321234567', '482913')->id);
        self::assertSame('wa-img-1', $client->sendMedia(new SendWhatsAppMediaRequest('905321234567', WhatsAppMediaType::IMAGE, fileContent: 'PNGDATA', filename: 'banner.png'))->id);
        self::assertSame('wa-vid-1', $client->sendMedia(new SendWhatsAppMediaRequest('905321234567', WhatsAppMediaType::VIDEO, link: 'https://example.com/clip.mp4', from: ''))->id);
        self::assertSame('wa-aud-1', $client->sendMedia(new SendWhatsAppMediaRequest('905321234567', WhatsAppMediaType::AUDIO, link: 'https://example.com/a.mp3', caption: 'ignored'))->id);
        self::assertStringNotContainsString('caption', $audioBody);
        self::assertSame('wa-doc-1', $client->sendMedia(new SendWhatsAppMediaRequest('905321234567', WhatsAppMediaType::DOCUMENT, link: 'https://example.com/invoice.pdf'))->id);
        self::assertSame('wa-loc-1', $client->sendLocation(new SendWhatsAppLocationRequest('905321234567', 41.04, 29.00, 'Netgsm', 'Istanbul'))->id);
        self::assertSame('wa-react-1', $client->replyReaction('905321234567', 'wamid.1', '👍')->id);
        self::assertTrue($client->markAsRead('wamid.1')->success);
        self::assertTrue($client->setTwoStepVerificationPin('246810')->success);

        $history = $client->listMessages(new WhatsAppMessageListQuery('905321234567'));
        self::assertSame(1, $history->totalRecords);
        self::assertSame(WhatsAppMessageStatus::RECEIVED, $history->rows[0]->status);

        $templates = $client->listTemplates();
        self::assertTrue($templates->templates[0]->isApproved());

        $created = $client->createTemplate(new CreateWhatsAppTemplateRequest('order_ready', WhatsAppTemplateCategory::UTILITY, 'tr', [['type' => 'BODY', 'text' => 'Hi {{1}}']]));
        self::assertSame('tpl-2', $created->id);
        self::assertTrue($client->updateTemplate('tpl-2', [['type' => 'BODY', 'text' => 'Updated']])->success);
        self::assertTrue($client->removeTemplate('order_ready')->success);

        $profile = $client->getBusinessProfile();
        self::assertNotNull($profile);
        self::assertSame('info@liveux.dev', $profile->email);
        self::assertTrue($client->updateBusinessProfile(new UpdateWhatsAppProfileRequest(about: '24/7 Support'))->success);

        $tmpImg = sys_get_temp_dir() . '/liveux_test_wa_profile.png';
        file_put_contents($tmpImg, 'PNGDATA');
        try {
            self::assertTrue($client->uploadProfileImage($tmpImg)->success);
        } finally {
            @unlink($tmpImg);
        }

        self::assertCount(18, $paths);
    }

    public function testMapsErrorsBlocksSandboxAndParsesWhatsAppWebhooks(): void
    {
        $mockHttp = new MockHttpClient([
            new MockResponse(json_encode(['status' => false, 'message' => 'Yetersiz bakiye', 'error' => ['code' => 'INSUFFICIENT_FUNDS']], JSON_THROW_ON_ERROR), ['http_code' => 402]),
            new MockResponse(json_encode(['status' => false, 'message' => 'Rate limited'], JSON_THROW_ON_ERROR), ['http_code' => 429, 'response_headers' => ['retry-after' => '30']]),
            new MockResponse(json_encode(['status' => false, 'message' => 'Forbidden'], JSON_THROW_ON_ERROR), ['http_code' => 403]),
        ]);

        $client = new WhatsAppClient(new AccountConfig(name: 'wa', username: '850', password: 'pw'), new WhatsAppHttpClient($mockHttp));

        $caughtCredit = false;
        try {
            $client->sendText('905321234567', 'Test');
        } catch (InsufficientCreditException) {
            $caughtCredit = true;
        }
        self::assertTrue($caughtCredit);

        $caughtRate = false;
        try {
            $client->sendText('905321234567', 'Test');
        } catch (RateLimitException $e) {
            $caughtRate = $e->retryAfter === 30;
        }
        self::assertTrue($caughtRate);

        $caughtForbidden = false;
        try {
            $client->sendText('905321234567', 'Test');
        } catch (ForbiddenException) {
            $caughtForbidden = true;
        }
        self::assertTrue($caughtForbidden);

        // Sandbox account must be blocked from accidentally sending live WhatsApp messages
        $sandboxClient = new WhatsAppClient(new AccountConfig(name: 'sb', sandbox: true, username: '850', password: 'pw'), new WhatsAppHttpClient(new MockHttpClient()));
        $blockedSandbox = false;
        try {
            $sandboxClient->sendText('905321234567', 'Should fail');
        } catch (ConfigurationException) {
            $blockedSandbox = true;
        }
        self::assertTrue($blockedSandbox);

        // Test WhatsApp webhook controller with secret header
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(WhatsAppWebhookEvent::class, static function (WhatsAppWebhookEvent $e) use (&$events): void {
            $events[] = $e;
        });

        $controller = new WebhookController(
            new NetgsmConfig('default', [], webhooksEnabled: true, whatsappWebhookHeader: 'X-WA-Secret: wa-ok'),
            new WebhookHeaderVerifier(),
            new WebhookPayloadParser(),
            $dispatcher,
        );

        $statusResp = $controller->whatsapp(Request::create('/webhooks/netgsm/whatsapp', 'POST', [], [], [], ['HTTP_X_WA_SECRET' => 'wa-ok'], json_encode([
            'id' => 'wamid.status1',
            'status' => 'delivered',
            'timestamp' => '1793782407',
            'recipient_id' => '905321234567',
            'recipient_user_id' => 'TR.999',
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(200, $statusResp->getStatusCode());

        $inboundResp = $controller->whatsapp(Request::create('/webhooks/netgsm/whatsapp', 'POST', [], [], [], ['HTTP_X_WA_SECRET' => 'wa-ok'], json_encode([
            'id' => 'wamid.in1',
            'from' => '905321234567',
            'from_user_id' => 'TR.999',
            'timestamp' => '1793782410',
            'type' => 'text',
            'text' => ['body' => 'Teşekkürler'],
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(200, $inboundResp->getStatusCode());

        self::assertCount(2, $events);
        $inboundEvent = array_slice($events, -1)[0];
        self::assertSame(WhatsAppWebhookPayload::KIND_STATUS, $events[0]->payload->kind);
        self::assertSame(WhatsAppMessageStatus::DELIVERED, $events[0]->payload->status);
        self::assertTrue($inboundEvent->payload->isInbound());
        self::assertSame('Teşekkürler', $inboundEvent->payload->textBody);

        // WhatsApp DTO validations: media URL/filename, list date bounds, location scientific notation, profile email/websites
        $locPayload = (new SendWhatsAppLocationRequest('905321234567', 0.00001, -0.0))->toArray(new AccountConfig(name: 'wa'));
        self::assertSame('0.00001', $locPayload['latitude']);
        self::assertSame('0', $locPayload['longitude']);

        foreach ([
            static fn (): SendWhatsAppMediaRequest => new SendWhatsAppMediaRequest('905321234567', WhatsAppMediaType::IMAGE, link: 'ftp://example.com/a.png'),
            static fn (): SendWhatsAppMediaRequest => new SendWhatsAppMediaRequest('905321234567', WhatsAppMediaType::IMAGE, fileContent: 'PNG'),
            static fn (): WhatsAppMessageListQuery => new WhatsAppMessageListQuery('905321234567', startDate: '2026-05-10 12:00:00', endDate: '2026-05-01 12:00:00'),
            static fn (): WhatsAppMessageListQuery => new WhatsAppMessageListQuery('905321234567', startDate: 'invalid-date'),
            static fn (): SendWhatsAppLocationRequest => new SendWhatsAppLocationRequest('905321234567', '41e0', 29.0),
            static fn (): UpdateWhatsAppProfileRequest => new UpdateWhatsAppProfileRequest(email: 'not-an-email'),
            static fn (): UpdateWhatsAppProfileRequest => new UpdateWhatsAppProfileRequest(websites: ['https://a.com', 'https://b.com', 'https://c.com']),
        ] as $invalid) {
            $caught = false;
            try {
                $invalid();
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught);
        }
    }
}
