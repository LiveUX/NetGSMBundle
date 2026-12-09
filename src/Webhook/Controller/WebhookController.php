<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook\Controller;

use LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface;
use LiveUX\NetgsmBundle\Event\DeliveryReportWebhookEvent;
use LiveUX\NetgsmBundle\Event\InboundSmsWebhookEvent;
use LiveUX\NetgsmBundle\Event\IysWebhookEvent;
use LiveUX\NetgsmBundle\Event\VoiceMessageWebhookEvent;
use LiveUX\NetgsmBundle\Event\WhatsAppWebhookEvent;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\NetgsmException;
use LiveUX\NetgsmBundle\Exception\WebhookAuthenticationException;
use LiveUX\NetgsmBundle\Webhook\Payload\DeliveryReportWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\InboundSmsWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\IysWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\VoiceMessageWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\WhatsAppWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\WebhookHeaderVerifier;
use LiveUX\NetgsmBundle\Webhook\WebhookPayloadParser;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Symfony HTTP controller receiving Netgsm SMS v3 (report & inbox), IYS, WhatsApp, and Voice Message webhooks.
 *
 * Uses {@see WebhookConfigProviderInterface} so webhook activation and secret headers can be managed
 * statically via YAML/env or dynamically from an Admin Panel / database.
 */
final readonly class WebhookController
{
    public function __construct(
        private WebhookConfigProviderInterface $config,
        private WebhookHeaderVerifier $verifier,
        private WebhookPayloadParser $parser,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function report(Request $request): JsonResponse
    {
        return $this->processWebhook(
            request: $request,
            channel: 'delivery report',
            resolveExpectedHeader: fn (): ?string => $this->config->getReportWebhookHeader(),
            parse: fn (Request $req): DeliveryReportWebhookPayload => $this->parser->parseDeliveryReport($req->getContent()),
            handle: function (DeliveryReportWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new DeliveryReportWebhookEvent($payload, $req));

                return new JsonResponse([
                    'status' => 'ok',
                    'processed' => count($payload->entries),
                ], Response::HTTP_OK);
            },
        );
    }

    public function inbox(Request $request): JsonResponse
    {
        return $this->processWebhook(
            request: $request,
            channel: 'inbound SMS',
            resolveExpectedHeader: fn (): ?string => $this->config->getInboxWebhookHeader(),
            parse: fn (Request $req): InboundSmsWebhookPayload => $this->parser->parseInboundSms(
                $req->getContent(),
                $req->headers->get('X-Correlation-Id'),
            ),
            handle: function (InboundSmsWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new InboundSmsWebhookEvent($payload, $req));

                return new JsonResponse([
                    'status' => 'ok',
                    'messageId' => $payload->messageId,
                ], Response::HTTP_OK);
            },
        );
    }

    public function whatsapp(Request $request): JsonResponse
    {
        return $this->processWebhook(
            request: $request,
            channel: 'WhatsApp',
            resolveExpectedHeader: fn (): ?string => $this->config->getWhatsappWebhookHeader(),
            parse: fn (Request $req): WhatsAppWebhookPayload => $this->parser->parseWhatsApp($req->getContent()),
            handle: function (WhatsAppWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new WhatsAppWebhookEvent($payload, $req));

                return new JsonResponse([
                    'status' => 'ok',
                    'kind' => $payload->kind,
                    'id' => $payload->id,
                ], Response::HTTP_OK);
            },
        );
    }

    public function voice(Request $request): JsonResponse
    {
        return $this->processWebhook(
            request: $request,
            channel: 'Voice Message',
            resolveExpectedHeader: fn (): ?string => $this->config->getVoiceWebhookHeader(),
            parse: fn (Request $req): VoiceMessageWebhookPayload => $this->parser->parseVoiceMessage($req->getContent()),
            handle: function (VoiceMessageWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new VoiceMessageWebhookEvent($payload, $req));

                return new JsonResponse([
                    'status' => 'ok',
                    'bulkId' => $payload->bulkId,
                ], Response::HTTP_OK);
            },
        );
    }

    public function iys(Request $request): JsonResponse
    {
        return $this->processWebhook(
            request: $request,
            channel: 'IYS',
            resolveExpectedHeader: fn (): ?string => $this->config->getIysWebhookHeader(),
            parse: fn (Request $req): IysWebhookPayload => $this->parser->parseIys($req->getContent()),
            handle: function (IysWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new IysWebhookEvent($payload, $req));

                return new JsonResponse([
                    'status' => 'ok',
                    'processed' => count($payload->entries),
                ], Response::HTTP_OK);
            },
        );
    }

    /**
     * @template TPayload
     *
     * @param callable(): ?string                       $resolveExpectedHeader
     * @param callable(Request): TPayload               $parse
     * @param callable(TPayload, Request): JsonResponse $handle
     */
    private function processWebhook(
        Request $request,
        string $channel,
        callable $resolveExpectedHeader,
        callable $parse,
        callable $handle,
    ): JsonResponse {
        if (!$this->config->isWebhooksEnabled()) {
            return new JsonResponse(['status' => 'not_found'], Response::HTTP_NOT_FOUND);
        }

        $allowUnauthenticated = $this->config->isUnauthenticatedWebhooksAllowed();

        try {
            $expectedHeader = $resolveExpectedHeader();
            if ($allowUnauthenticated && ($expectedHeader === null || trim($expectedHeader) === '')) {
                $this->logger?->warning(sprintf('Processing unauthenticated Netgsm %s webhook (allow_unauthenticated=true).', $channel));
            }
            $this->verifier->verify($request, $expectedHeader, $allowUnauthenticated);
            $payload = $parse($request);
        } catch (ConfigurationException $e) {
            $this->logger?->error(sprintf('Misconfigured Netgsm %s webhook endpoint.', $channel), ['reason' => $e->getMessage()]);

            return new JsonResponse(['status' => 'server_error'], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (WebhookAuthenticationException $e) {
            $this->logger?->warning(sprintf('Rejected unauthorized Netgsm %s webhook.', $channel), ['reason' => $e->getMessage()]);

            return new JsonResponse(['status' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        } catch (NetgsmException $e) {
            $this->logger?->warning(sprintf('Rejected malformed Netgsm %s webhook.', $channel), ['reason' => $e->getMessage()]);

            return new JsonResponse(['status' => 'bad_request'], Response::HTTP_BAD_REQUEST);
        }

        return $handle($payload, $request);
    }
}
