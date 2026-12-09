<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Webhook;

use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface;
use LiveUX\NetgsmBundle\Enum\DeliveryStatus;
use LiveUX\NetgsmBundle\Enum\FailReason;
use LiveUX\NetgsmBundle\Enum\Operator;
use LiveUX\NetgsmBundle\Event\DeliveryReportWebhookEvent;
use LiveUX\NetgsmBundle\Event\InboundSmsWebhookEvent;
use LiveUX\NetgsmBundle\Event\IysWebhookEvent;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\WebhookAuthenticationException;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentSource;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentStatus;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Sms\Request\WebhookRegistrationRequest;
use LiveUX\NetgsmBundle\Webhook\Controller\WebhookController;
use LiveUX\NetgsmBundle\Webhook\Payload\DeliveryReportWebhookEntry;
use LiveUX\NetgsmBundle\Webhook\Payload\VoiceMessageWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\WhatsAppWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\WebhookHeaderVerifier;
use LiveUX\NetgsmBundle\Webhook\WebhookPayloadParser;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMessageStatus;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

final class WebhookTest extends TestCase
{
    public function testDeliveryReportWebhookVerifiesHeaderParsesEnumsAndDispatchesEvent(): void
    {
        $config = new NetgsmConfig(
            defaultAccount: 'default',
            accounts: [],
            webhooksEnabled: true,
            reportWebhookHeader: 'X-Netgsm-Secret: top-secret-token',
        );

        $dispatcher = new EventDispatcher();
        $captured = null;
        $dispatcher->addListener(DeliveryReportWebhookEvent::class, static function (DeliveryReportWebhookEvent $event) use (&$captured): void {
            $captured = $event;
        });

        $controller = new WebhookController($config, new WebhookHeaderVerifier(), new WebhookPayloadParser(), $dispatcher);

        $body = json_encode([
            'numbers' => [
                [
                    'jobid' => 'job-1',
                    'number' => '+905321234567',
                    'status' => 1,
                    'operator' => 30,
                    'msglen' => 1,
                    'deliveredDate' => '2026-10-01 15:20:00',
                    'errorCode' => null,
                    'referansID' => 'ref-1',
                ],
                [
                    'jobid' => 'job-1',
                    'number' => '+905331234567',
                    'status' => 2,
                    'operator' => 10,
                    'msglen' => 2,
                    'deliveredDate' => '',
                    'errorCode' => 111,
                    'referansID' => null,
                ],
                [
                    'jobid' => 'job-1',
                    'number' => '+905341234567',
                    'status' => 15,
                    'operator' => 0,
                    'msglen' => 1,
                    'deliveredDate' => '',
                    'errorCode' => null,
                    'referansID' => null,
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $request = Request::create('/webhooks/netgsm/report', 'POST', [], [], [], [
            'HTTP_X_NETGSM_SECRET' => 'top-secret-token',
        ], $body);

        $response = $controller->report($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertInstanceOf(DeliveryReportWebhookEvent::class, $captured);
        self::assertCount(3, $captured->payload->entries);

        $first = $captured->payload->entries[0];
        self::assertTrue($first->isDelivered());
        self::assertSame(Operator::TURKCELL, $first->operator);
        self::assertNull($first->failReason);
        self::assertSame('ref-1', $first->referenceId);

        $second = $captured->payload->entries[1];
        self::assertSame(DeliveryStatus::NOT_DELIVERED, $second->status);
        self::assertSame(Operator::VODAFONE, $second->operator);
        self::assertSame(FailReason::TIMEOUT, $second->failReason);

        $third = $captured->payload->entries[2];
        self::assertSame(FailReason::BLACKLISTED, $third->failReason);
        self::assertSame(Operator::UNKNOWN, $third->operator);
    }

    public function testRejectsUnauthorizedWebhookWith401AndFailsClosedWithoutSecret(): void
    {
        $configWithSecret = new NetgsmConfig(
            defaultAccount: 'default',
            accounts: [],
            webhooksEnabled: true,
            reportWebhookHeader: 'Authorization: Bearer expected-secret',
        );

        $controller = new WebhookController($configWithSecret, new WebhookHeaderVerifier(), new WebhookPayloadParser());
        $request = Request::create('/webhooks/netgsm/report', 'POST', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer wrong-secret',
        ], '{"numbers":[]}');

        self::assertSame(401, $controller->report($request)->getStatusCode());

        // Fail-closed by default: missing secret header returns HTTP 500 without leaking config details
        $unconfigured = new NetgsmConfig(defaultAccount: 'default', accounts: [], webhooksEnabled: true);
        $failClosedController = new WebhookController($unconfigured, new WebhookHeaderVerifier(), new WebhookPayloadParser());
        $resp = $failClosedController->report(Request::create('/webhooks/netgsm/report', 'POST', [], [], [], [], '{"numbers":[]}'));
        self::assertSame(500, $resp->getStatusCode());
        self::assertSame('{"status":"server_error"}', $resp->getContent());

        // Disabled webhooks return 404 even if route is mounted
        $disabled = new NetgsmConfig(defaultAccount: 'default', accounts: [], webhooksEnabled: false);
        $disabledController = new WebhookController($disabled, new WebhookHeaderVerifier(), new WebhookPayloadParser());
        self::assertSame(404, $disabledController->report($request)->getStatusCode());
    }

    public function testInboundSmsWebhookParsesPayloadAndRejectsMalformedTypesWith400(): void
    {
        $config = new NetgsmConfig(
            defaultAccount: 'default',
            accounts: [],
            webhooksEnabled: true,
            allowUnauthenticatedWebhooks: true,
        );
        $dispatcher = new EventDispatcher();
        $captured = null;
        $dispatcher->addListener(InboundSmsWebhookEvent::class, static function (InboundSmsWebhookEvent $event) use (&$captured): void {
            $captured = $event;
        });

        $controller = new WebhookController($config, new WebhookHeaderVerifier(), new WebhookPayloadParser(), $dispatcher);
        $body = json_encode([
            'messageId' => 'msg-99',
            'messageDateTime' => '2026-10-01 16:00:00',
            'sourceNumber' => '5321234567',
            'content' => 'IPTAL',
            'subscriberNumber' => '8500000000',
        ], JSON_THROW_ON_ERROR);

        $response = $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], [
            'HTTP_X_CORRELATION_ID' => '11111111-2222-3333-4444-555555555555',
        ], $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertInstanceOf(InboundSmsWebhookEvent::class, $captured);
        self::assertSame('msg-99', $captured->payload->messageId);
        self::assertSame('IPTAL', $captured->payload->content);
        self::assertSame('11111111-2222-3333-4444-555555555555', $captured->payload->correlationId);
        self::assertNotNull($captured->payload->receivedAt);

        // Per sms-v3.yaml, fields without values are sent as "" and must NOT be rejected with 400
        $emptyFieldsInbound = json_encode([
            'messageId' => '',
            'messageDateTime' => '',
            'sourceNumber' => '+905321234567',
            'content' => '',
            'subscriberNumber' => '',
        ], JSON_THROW_ON_ERROR);
        self::assertSame(200, $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], [], $emptyFieldsInbound))->getStatusCode());

        // Non-scalar fields, missing keys, and JSON lists must return 400 (never PHP 500 Array to string conversion)
        $malformedInbound = json_encode([
            'messageId' => [],
            'messageDateTime' => '2026-10-01 16:00:00',
            'sourceNumber' => '5321234567',
            'content' => ['nested'],
            'subscriberNumber' => '8500000000',
        ], JSON_THROW_ON_ERROR);
        self::assertSame(400, $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], [], $malformedInbound))->getStatusCode());
        self::assertSame(400, $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], [], '{"messageId":"1"}'))->getStatusCode());
        self::assertSame(400, $controller->report(Request::create('/webhooks/netgsm/report', 'POST', [], [], [], [], '[]'))->getStatusCode());
        self::assertSame(400, $controller->report(Request::create('/webhooks/netgsm/report', 'POST', [], [], [], [], '{"numbers":[{"jobid":[]}]}'))->getStatusCode());
        self::assertSame(400, $controller->report(Request::create('/webhooks/netgsm/report', 'POST', [], [], [], [], '{"numbers":{"k":{"jobid":"1"}}}'))->getStatusCode());
        self::assertSame(400, $controller->report(Request::create('/webhooks/netgsm/report', 'POST', [], [], [], [], '{"numbers":[[1,2,3]]}'))->getStatusCode());
        self::assertSame(400, $controller->voice(Request::create('/webhooks/netgsm/voice', 'POST', [], [], [], [], '{"bulkid":[]}'))->getStatusCode());
        self::assertSame(400, $controller->voice(Request::create('/webhooks/netgsm/voice', 'POST', [], [], [], [], '{"bulkid":true}'))->getStatusCode());

        // Missing Voice state must stay null (never fabricate PENDING=0); push_button -1 is timeout vs real DTMF key
        $voiceMissingState = VoiceMessageWebhookPayload::fromArray(['bulkid' => '999']);
        self::assertNull($voiceMissingState->state);
        self::assertFalse($voiceMissingState->hasKeyPress());
        self::assertFalse($voiceMissingState->isKeyTimeout());
        $voiceTimeout = VoiceMessageWebhookPayload::fromArray(['bulkid' => '1000', 'detail' => ['push_button' => -1]]);
        self::assertTrue($voiceTimeout->isKeyTimeout());
        self::assertFalse($voiceTimeout->hasKeyPress());
        $voicePressed = VoiceMessageWebhookPayload::fromArray(['bulkid' => '1001', 'detail' => ['push_button' => '#']]);
        self::assertTrue($voicePressed->hasKeyPress());
        self::assertFalse($voicePressed->isKeyTimeout());

        // WhatsApp inbound classification + button/interactive & failed status helpers
        $waInbound = WhatsAppWebhookPayload::fromArray(['id' => 'wa-1', 'status' => '', 'from_user_id' => 'u-1']);
        self::assertTrue($waInbound->isInbound());
        $waReceivedInbound = WhatsAppWebhookPayload::fromArray(['id' => 'wa-1b', 'status' => 'received', 'from_user_id' => 'u-1']);
        self::assertTrue($waReceivedInbound->isInbound());
        $waReceivedNoBsuid = WhatsAppWebhookPayload::fromArray(['id' => 'wa-1c', 'status' => 'received', 'from' => '905321234567']);
        self::assertTrue($waReceivedNoBsuid->isInbound());
        $waPhoneInbound = WhatsAppWebhookPayload::fromArray(['id' => 'wa-1d', 'from' => '905321234567', 'type' => 'text', 'text' => ['body' => 'Merhaba']]);
        self::assertTrue($waPhoneInbound->isInbound());
        self::assertSame('Merhaba', $waPhoneInbound->textBody);
        $waButton = WhatsAppWebhookPayload::fromArray(['id' => 'wa-btn', 'from' => '905321234567', 'type' => 'button', 'button' => ['text' => 'Evet', 'payload' => 'CONFIRM_1']]);
        self::assertSame('Evet', $waButton->getButtonText());
        self::assertSame('CONFIRM_1', $waButton->getButtonPayload());
        $waOutboundSent = WhatsAppWebhookPayload::fromArray(['id' => 'wa-out', 'from' => '908500000000', 'to' => '905321234567', 'type' => 'text']);
        self::assertTrue($waOutboundSent->isOutboundSent());
        $waStatus = WhatsAppWebhookPayload::fromArray(['id' => 'wa-2', 'status' => ' DELIVERED ', 'timestamp' => '1760000000']);
        self::assertTrue($waStatus->isStatusUpdate());
        self::assertSame(WhatsAppMessageStatus::DELIVERED, $waStatus->status);
        self::assertSame('+00:00', $waStatus->occurredAt?->format('P'));
        $waFailed = WhatsAppWebhookPayload::fromArray(['id' => 'wa-err', 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]);
        self::assertCount(1, $waFailed->getErrors());

        // Query-parameter webhook authentication ("query:param=secret") for URL-only callbacks (Voice / WhatsApp)
        $verifier = new WebhookHeaderVerifier();
        $verifier->verify(Request::create('/webhooks/netgsm/voice?token=my%3Dsecret%3D%3D', 'POST'), 'query:token=my=secret==');
        // Dotted param names & literal '+' in base64 secrets must NOT break via PHP parse_str mangling
        $verifier->verify(Request::create('/webhooks/netgsm/voice?netgsm.token=mysecret', 'POST'), 'query:netgsm.token=mysecret');
        $verifier->verify(Request::create('/webhooks/netgsm/voice?token=abc+def', 'POST'), 'query:token=abc+def');
        $verifier->verify(Request::create('/webhooks/netgsm/voice?token=abc%2Bdef', 'POST'), 'query:token=abc+def');

        foreach ([
            Request::create('/webhooks/netgsm/voice', 'POST'),
            Request::create('/webhooks/netgsm/voice?token=wrong', 'POST'),
            Request::create('/webhooks/netgsm/voice?token[]=my%3Dsecret%3D%3D', 'POST'),
            Request::create('/webhooks/netgsm/voice?token=spoof&token=my%3Dsecret%3D%3D', 'POST'),
        ] as $badQueryReq) {
            $caughtBadQuery = false;
            try {
                $verifier->verify($badQueryReq, 'query:token=my=secret==');
            } catch (WebhookAuthenticationException) {
                $caughtBadQuery = true;
            }
            self::assertTrue($caughtBadQuery);
        }

        // PHP parse_str HPP collision attempts (., space, [, +, NUL %00 mangling) must be rejected with 401
        foreach ([
            Request::create('/webhooks/netgsm/voice?my.token=bad&my_token=secret', 'POST'),
            Request::create('/webhooks/netgsm/voice?my%20token=bad&my_token=secret', 'POST'),
            Request::create('/webhooks/netgsm/voice?my[token=bad&my_token=secret', 'POST'),
            Request::create('/webhooks/netgsm/voice?my+token=bad&my_token=secret', 'POST'),
            Request::create('/webhooks/netgsm/voice?my_token=secret&my_token%00foo=evil', 'POST'),
            Request::create('/webhooks/netgsm/voice?my_token=secret&my.token%00foo=evil', 'POST'),
        ] as $hppReq) {
            $caughtHpp = false;
            try {
                $verifier->verify($hppReq, 'query:my_token=secret');
            } catch (WebhookAuthenticationException) {
                $caughtHpp = true;
            }
            self::assertTrue($caughtHpp);
        }

        // Percent-encoded %2B in an unrelated param name is literal '+' in PHP parse_str (no collision, must pass)
        $verifier->verify(Request::create('/webhooks/netgsm/voice?my_token=secret&my%2Btoken=unrelated', 'POST'), 'query:my_token=secret');
        $verifier->verify(Request::create('/webhooks/netgsm/voice?token=secret&%2Btoken=unrelated', 'POST'), 'query:token=secret');

        // REQUEST_URI fallback when QUERY_STRING is missing & mangled-key collision detection on parsed $request->query bag
        $uriOnlyReq = new Request(server: ['REQUEST_URI' => '/webhooks/netgsm/voice?netgsm.token=abc+def']);
        $verifier->verify($uriOnlyReq, 'query:netgsm.token=abc+def');
        $caughtBagCollision = false;
        try {
            $verifier->verify(new Request(query: ['my_token' => 'secret', 'my.token' => 'spoof']), 'query:my_token=secret');
        } catch (WebhookAuthenticationException) {
            $caughtBagCollision = true;
        }
        self::assertTrue($caughtBagCollision);

        // Incoming secrets padded with NUL (%00), CR/LF (%0D%0A), or whitespace must be rejected (no PHP trim() bypass)
        foreach ([
            Request::create('/webhooks/netgsm/voice?token=secret%00', 'POST'),
            Request::create('/webhooks/netgsm/voice?token=%00secret%0D%0A', 'POST'),
            Request::create('/webhooks/netgsm/voice?token=%20secret%20', 'POST'),
            new Request(query: ['token' => "secret\0"]),
        ] as $paddedQueryReq) {
            $caughtPadded = false;
            try {
                $verifier->verify($paddedQueryReq, 'query:token=secret');
            } catch (WebhookAuthenticationException) {
                $caughtPadded = true;
            }
            self::assertTrue($caughtPadded);
        }

        // HTTP header verification allows RFC 9110 OWS (space/tab) but rejects NUL/LF-padded values
        $verifier->verify(Request::create('/webhooks/netgsm/report', 'POST', [], [], [], ['HTTP_X_SECRET' => " \tsecret\t "]), 'X-Secret: secret');
        foreach (["secret\0", "secret\n", "secret\r"] as $badHeaderValue) {
            $caughtBadHeader = false;
            try {
                $verifier->verify(Request::create('/webhooks/netgsm/report', 'POST', [], [], [], ['HTTP_X_SECRET' => $badHeaderValue]), 'X-Secret: secret');
            } catch (WebhookAuthenticationException) {
                $caughtBadHeader = true;
            }
            self::assertTrue($caughtBadHeader);
        }

        // Disabled WebhookController must return 404 lazily without calling get*WebhookHeader() (no DB query/decryption)
        $lazyDisabledProvider = new class implements WebhookConfigProviderInterface {
            public function isWebhooksEnabled(): bool
            {
                return false;
            }

            public function isUnauthenticatedWebhooksAllowed(): bool
            {
                return false;
            }

            public function getReportWebhookHeader(): ?string
            {
                throw new RuntimeException('Should never be called when disabled');
            }

            public function getInboxWebhookHeader(): ?string
            {
                throw new RuntimeException('Should never be called when disabled');
            }

            public function getWhatsappWebhookHeader(): ?string
            {
                throw new RuntimeException('Should never be called when disabled');
            }

            public function getVoiceWebhookHeader(): ?string
            {
                throw new RuntimeException('Should never be called when disabled');
            }

            public function getIysWebhookHeader(): ?string
            {
                throw new RuntimeException('Should never be called when disabled');
            }
        };
        $lazyController = new WebhookController($lazyDisabledProvider, new WebhookHeaderVerifier(), new WebhookPayloadParser());
        self::assertSame(404, $lazyController->report(Request::create('/webhooks/netgsm/report', 'POST'))->getStatusCode());
        self::assertSame(404, $lazyController->inbox(Request::create('/webhooks/netgsm/inbox', 'POST'))->getStatusCode());
        self::assertSame(404, $lazyController->whatsapp(Request::create('/webhooks/netgsm/whatsapp', 'POST'))->getStatusCode());
        self::assertSame(404, $lazyController->voice(Request::create('/webhooks/netgsm/voice', 'POST'))->getStatusCode());
        self::assertSame(404, $lazyController->iys(Request::create('/webhooks/netgsm/iys', 'POST'))->getStatusCode());

        // End-to-end IYS webhook controller: top-level JSON array, HS_WEB + citizen IYS_3338 sources, brace-delimited retailerAccess
        $iysCaptured = null;
        $iysDispatcher = new EventDispatcher();
        $iysDispatcher->addListener(IysWebhookEvent::class, static function (IysWebhookEvent $event) use (&$iysCaptured): void {
            $iysCaptured = $event;
        });
        $iysController = new WebhookController(
            new NetgsmConfig('default', [], webhooksEnabled: true, iysWebhookHeader: 'query:token=iys-secret-77'),
            new WebhookHeaderVerifier(),
            new WebhookPayloadParser(),
            $iysDispatcher,
        );
        $iysBody = json_encode([
            [
                'iyscode' => 123456,
                'brandcode' => 654321,
                'submitid' => '96b85416-600b-4943-96e8-55371e3991bc',
                'resultstatus' => 'success',
                'errcode' => '',
                'errmsg' => '',
                'creationdate' => '2026-06-26 17:02:41',
                'user_refcode' => 'ref-101',
                'transactionid' => 'tx-abc',
                'type' => 'MESAJ',
                'source' => 'HS_WEB',
                'recipient' => '+905321234567',
                'status' => 'ONAY',
                'consentDate' => '2026-06-26 13:09:28',
                'recipientType' => 'BIREYSEL',
                'retailerCode' => '0',
                'retailerAccess' => '{123456,789456}',
            ],
            [
                'iyscode' => 123456,
                'brandcode' => 654321,
                'submitid' => '',
                'resultstatus' => 'success',
                'errcode' => '',
                'errmsg' => '',
                'creationdate' => '2026-06-27 09:00:00',
                'user_refcode' => '',
                'transactionid' => 'tx-citizen',
                'type' => 'MESAJ',
                'source' => 'IYS_3338',
                'recipient' => '+905331234567',
                'status' => 'RET',
                'consentDate' => '2026-06-27 08:59:50',
                'recipientType' => 'BIREYSEL',
            ],
        ], JSON_THROW_ON_ERROR);
        $iysResp = $iysController->iys(Request::create('/webhooks/netgsm/iys?token=iys-secret-77', 'POST', [], [], [], [], $iysBody));
        self::assertSame(200, $iysResp->getStatusCode());
        self::assertInstanceOf(IysWebhookEvent::class, $iysCaptured);
        self::assertCount(2, $iysCaptured->payload->entries);
        self::assertTrue($iysCaptured->payload->entries[0]->isSuccess());
        self::assertFalse($iysCaptured->payload->entries[0]->isCitizenInitiated());
        self::assertSame(ConsentSource::HS_WEB, $iysCaptured->payload->entries[0]->source);
        self::assertSame(ConsentType::MESAJ, $iysCaptured->payload->entries[0]->type);
        self::assertSame(ConsentStatus::ONAY, $iysCaptured->payload->entries[0]->status);
        self::assertSame(RecipientType::BIREYSEL, $iysCaptured->payload->entries[0]->recipientType);
        self::assertSame(0, $iysCaptured->payload->entries[0]->retailerCode);
        self::assertSame([123456, 789456], $iysCaptured->payload->entries[0]->retailerAccess);
        self::assertTrue($iysCaptured->payload->entries[1]->isCitizenInitiated());
        self::assertNull($iysCaptured->payload->entries[1]->source);
        self::assertSame('IYS_3338', $iysCaptured->payload->entries[1]->rawSource);
        self::assertSame(ConsentStatus::RET, $iysCaptured->payload->entries[1]->status);
        self::assertSame(400, $iysController->iys(Request::create('/webhooks/netgsm/iys?token=iys-secret-77', 'POST', [], [], [], [], '[]'))->getStatusCode());
        self::assertSame(400, $iysController->iys(Request::create('/webhooks/netgsm/iys?token=iys-secret-77', 'POST', [], [], [], [], '{}'))->getStatusCode());
        self::assertSame(400, $iysController->iys(Request::create('/webhooks/netgsm/iys?token=iys-secret-77', 'POST', [], [], [], [], '[{"transactionid":["nested"]}]'))->getStatusCode());
        self::assertSame(400, $iysController->iys(Request::create('/webhooks/netgsm/iys?token=iys-secret-77', 'POST', [], [], [], [], '[{"recipient":"+905321234567","recipienttype":["nested"]}]'))->getStatusCode());
        self::assertSame(400, $iysController->iys(Request::create('/webhooks/netgsm/iys?token=iys-secret-77', 'POST', [], [], [], [], '[{"recipient":null,"submitid":""}]'))->getStatusCode());
        self::assertSame(401, $iysController->iys(Request::create('/webhooks/netgsm/iys?token=wrong', 'POST', [], [], [], [], $iysBody))->getStatusCode());

        foreach (['query:noequals', 'query:=emptyname', 'query:bad name=secret', 'query:token=   '] as $badQuerySpec) {
            $caughtBadSpec = false;
            try {
                $verifier->verify(Request::create('/webhooks/netgsm/voice?token=x', 'POST'), $badQuerySpec);
            } catch (ConfigurationException) {
                $caughtBadSpec = true;
            }
            self::assertTrue($caughtBadSpec, 'Expected ConfigurationException for: ' . $badQuerySpec);
        }

        // End-to-end Voice controller with query:token authentication (allow_unauthenticated remains false!)
        $voiceQueryController = new WebhookController(
            new NetgsmConfig('default', [], webhooksEnabled: true, voiceWebhookHeader: 'query:token=voice-secret-42'),
            new WebhookHeaderVerifier(),
            new WebhookPayloadParser(),
        );
        self::assertSame(200, $voiceQueryController->voice(Request::create('/webhooks/netgsm/voice?token=voice-secret-42', 'POST', [], [], [], [], '{"bulkid":"55","state":1}'))->getStatusCode());
        self::assertSame(401, $voiceQueryController->voice(Request::create('/webhooks/netgsm/voice?token=wrong', 'POST', [], [], [], [], '{"bulkid":"55","state":1}'))->getStatusCode());

        // WebhookRegistrationRequest rejects invalid header names (RFC 9110 parity with WebhookHeaderVerifier)
        $caughtBadRegHeader = false;
        try {
            new WebhookRegistrationRequest('https://example.com/hook', 'X Bad: secret');
        } catch (ConfigurationException) {
            $caughtBadRegHeader = true;
        }
        self::assertTrue($caughtBadRegHeader);

        // DeliveryReportWebhookEntry rejects float truncation ("1.9" must not become 1)
        $floatEntry = DeliveryReportWebhookEntry::fromArray(['jobid' => 'j', 'number' => '532', 'status' => '1.9', 'errorCode' => '1.9']);
        self::assertSame(0, $floatEntry->rawStatus);
        self::assertNull($floatEntry->rawErrorCode);

        // Duplicate incoming auth headers must be rejected with 401
        $dupRequest = Request::create('/webhooks/netgsm/report', 'POST');
        $dupRequest->headers->set('X-Dup', ['expected', 'spoofed']);
        $caughtDup = false;
        try {
            (new WebhookHeaderVerifier())->verify($dupRequest, 'X-Dup: expected');
        } catch (WebhookAuthenticationException) {
            $caughtDup = true;
        }
        self::assertTrue($caughtDup);

        // Invalid RFC 9110 header name (spaces / NUL) must be rejected with ConfigurationException (500)
        $caughtInvalidName = false;
        try {
            (new WebhookHeaderVerifier())->verify(Request::create('/'), 'X Bad: secret');
        } catch (ConfigurationException) {
            $caughtInvalidName = true;
        }
        self::assertTrue($caughtInvalidName);

        // Multiline expected header line is rejected
        $this->expectException(ConfigurationException::class);
        (new WebhookHeaderVerifier())->verify(Request::create('/'), "X-Test: val\r\nX-Evil: 1");
    }

    public function testWebhookControllerPropagatesListenerExceptionsWithoutSwallowingAsBadRequest(): void
    {
        $config = new NetgsmConfig(defaultAccount: 'default', accounts: [], webhooksEnabled: true, allowUnauthenticatedWebhooks: true);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(InboundSmsWebhookEvent::class, static function (): void {
            throw new RateLimitException('Downstream auto-reply hit rate limit', 429);
        });

        $controller = new WebhookController($config, new WebhookHeaderVerifier(), new WebhookPayloadParser(), $dispatcher);
        $body = json_encode([
            'messageId' => 'msg-100',
            'messageDateTime' => '2026-10-01 16:00:00',
            'sourceNumber' => '5321234567',
            'content' => 'MERHABA',
            'subscriberNumber' => '8500000000',
        ], JSON_THROW_ON_ERROR);

        $this->expectException(RateLimitException::class);
        $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], [], $body));
    }
}
