<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook\Controller;

use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface;
use LiveUX\NetgsmBundle\Config\WebhookSecurityConfigProviderInterface;
use LiveUX\NetgsmBundle\Event\DeliveryReportWebhookEvent;
use LiveUX\NetgsmBundle\Event\InboundSmsWebhookEvent;
use LiveUX\NetgsmBundle\Event\IysWebhookEvent;
use LiveUX\NetgsmBundle\Event\VoiceMessageWebhookEvent;
use LiveUX\NetgsmBundle\Event\WhatsAppWebhookEvent;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\NetgsmException;
use LiveUX\NetgsmBundle\Exception\WebhookAuthenticationException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Webhook\Payload\DeliveryReportWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\InboundSmsWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\IysWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\VoiceMessageWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\Payload\WhatsAppWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\WebhookHeaderVerifier;
use LiveUX\NetgsmBundle\Webhook\WebhookPayloadParser;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Symfony HTTP controller receiving Netgsm SMS v3 (report & inbox), IYS, WhatsApp, and Voice Message webhooks.
 *
 * Uses {@see WebhookConfigProviderInterface} (and optional {@see WebhookSecurityConfigProviderInterface}) so
 * webhook activation, IP allowlists, payload caps, and secret headers can be managed statically via YAML/env
 * or dynamically from an Admin Panel / database.
 */
final readonly class WebhookController
{
    /** @var array<string, string> */
    private const array SECURITY_RESPONSE_HEADERS = [
        'Cache-Control' => 'no-store, no-cache, private',
        'X-Content-Type-Options' => 'nosniff',
    ];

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
            parse: fn (string $rawBody): DeliveryReportWebhookPayload => $this->parser->parseDeliveryReport($rawBody),
            handle: function (DeliveryReportWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new DeliveryReportWebhookEvent($payload, $req));

                return $this->jsonResponse([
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
            parse: fn (string $rawBody, Request $req): InboundSmsWebhookPayload => $this->parser->parseInboundSms(
                $rawBody,
                $req->headers->get('X-Correlation-Id'),
            ),
            handle: function (InboundSmsWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new InboundSmsWebhookEvent($payload, $req));

                return $this->jsonResponse([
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
            parse: fn (string $rawBody): WhatsAppWebhookPayload => $this->parser->parseWhatsApp($rawBody),
            handle: function (WhatsAppWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new WhatsAppWebhookEvent($payload, $req));

                return $this->jsonResponse([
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
            parse: fn (string $rawBody): VoiceMessageWebhookPayload => $this->parser->parseVoiceMessage($rawBody),
            handle: function (VoiceMessageWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new VoiceMessageWebhookEvent($payload, $req));

                return $this->jsonResponse([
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
            parse: fn (string $rawBody): IysWebhookPayload => $this->parser->parseIys($rawBody),
            handle: function (IysWebhookPayload $payload, Request $req): JsonResponse {
                $this->eventDispatcher?->dispatch(new IysWebhookEvent($payload, $req));

                return $this->jsonResponse([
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
     * @param callable(string, Request): TPayload       $parse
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
            return $this->jsonResponse(['status' => 'not_found'], Response::HTTP_NOT_FOUND);
        }

        if (!$request->isMethod('POST')) {
            return $this->jsonResponse(['status' => 'method_not_allowed'], Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }

        if (!$this->isClientIpTrusted($request)) {
            $this->logger?->warning(sprintf('Rejected Netgsm %s webhook from untrusted IP.', $channel), [
                'client_ip' => SecretRedactor::sanitizeLogScalar($request->getClientIp()),
            ]);

            return $this->jsonResponse(['status' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isSupportedContentType($request)) {
            return $this->jsonResponse(['status' => 'unsupported_media_type'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $allowUnauthenticated = $this->config->isUnauthenticatedWebhooksAllowed();

        try {
            $expectedHeader = $resolveExpectedHeader();
            if ($allowUnauthenticated && ($expectedHeader === null || trim($expectedHeader) === '')) {
                $this->logger?->warning(sprintf('Processing unauthenticated Netgsm %s webhook (allow_unauthenticated=true).', $channel), [
                    'client_ip' => SecretRedactor::sanitizeLogScalar($request->getClientIp()),
                ]);
            }
            $this->verifier->verify($request, $expectedHeader, $allowUnauthenticated);
            $rawBody = $this->readBoundedBody($request);
            if ($rawBody === null) {
                $this->logger?->warning(sprintf('Rejected oversized Netgsm %s webhook payload.', $channel), [
                    'client_ip' => SecretRedactor::sanitizeLogScalar($request->getClientIp()),
                ]);

                return $this->jsonResponse(['status' => 'payload_too_large'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }
            $payload = $parse($rawBody, $request);
        } catch (ConfigurationException $e) {
            $this->logger?->error(sprintf('Misconfigured Netgsm %s webhook endpoint.', $channel), [
                'reason' => SecretRedactor::sanitizeLogScalar($e->getMessage()),
            ]);

            return $this->jsonResponse(['status' => 'server_error'], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (WebhookAuthenticationException $e) {
            $this->logger?->warning(sprintf('Rejected unauthorized Netgsm %s webhook.', $channel), [
                'client_ip' => SecretRedactor::sanitizeLogScalar($request->getClientIp()),
                'reason' => SecretRedactor::sanitizeLogScalar($e->getMessage()),
            ]);

            return $this->jsonResponse(['status' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        } catch (NetgsmException $e) {
            $this->logger?->warning(sprintf('Rejected malformed Netgsm %s webhook.', $channel), [
                'client_ip' => SecretRedactor::sanitizeLogScalar($request->getClientIp()),
                'reason' => SecretRedactor::sanitizeLogScalar($e->getMessage()),
            ]);

            return $this->jsonResponse(['status' => 'bad_request'], Response::HTTP_BAD_REQUEST);
        }

        return $handle($payload, $request);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $extraHeaders
     */
    private function jsonResponse(array $data, int $status, array $extraHeaders = []): JsonResponse
    {
        return new JsonResponse($data, $status, self::SECURITY_RESPONSE_HEADERS + $extraHeaders);
    }

    private function isClientIpTrusted(Request $request): bool
    {
        if (!$this->config instanceof WebhookSecurityConfigProviderInterface) {
            return true;
        }

        $trustedIps = $this->config->getWebhookTrustedIps();
        if ($trustedIps === []) {
            return true;
        }

        $clientIp = $request->getClientIp();
        if ($clientIp === null || trim($clientIp) === '') {
            return false;
        }

        return IpUtils::checkIp($clientIp, $trustedIps);
    }

    /**
     * Rejects duplicate `Content-Type` headers and browser cross-origin form-POST media types
     * (`text/plain`, `multipart/form-data`, `text/html`) while accepting `application/json`,
     * `application/*+json`, omitted `Content-Type`, and `application/x-www-form-urlencoded`.
     */
    private function isSupportedContentType(Request $request): bool
    {
        $allContentTypes = $request->headers->all('Content-Type');
        if (count($allContentTypes) > 1) {
            return false;
        }

        $rawContentType = $allContentTypes[0] ?? null;
        if ($rawContentType === null) {
            return true;
        }

        $mediaType = strtolower(trim(explode(';', $rawContentType, 2)[0]));
        if ($mediaType === '' || $mediaType === 'application/json' || $mediaType === 'application/x-www-form-urlencoded') {
            return true;
        }

        return str_starts_with($mediaType, 'application/') && str_ends_with($mediaType, '+json');
    }

    /**
     * Reads at most `$maxBytes + 1` bytes from the incoming request without buffering unbounded `php://input`,
     * supporting both seekable and non-seekable streams and caching the bounded string back onto `$request`
     * so downstream event subscribers can safely call `$request->getContent()`.
     */
    private function readBoundedBody(Request $request): ?string
    {
        $maxBytes = $this->config instanceof WebhookSecurityConfigProviderInterface
            ? max(1024, $this->config->getMaxWebhookPayloadBytes())
            : NetgsmConfig::DEFAULT_MAX_WEBHOOK_PAYLOAD_BYTES;

        $contentLengths = $request->headers->all('Content-Length');
        if (count($contentLengths) > 1) {
            throw new NetgsmException('Rejected Netgsm webhook with duplicate Content-Length headers.');
        }

        $contentLengthHeader = $contentLengths[0] ?? null;
        if ($contentLengthHeader !== null && trim($contentLengthHeader) !== '') {
            if (str_contains($contentLengthHeader, ',')) {
                throw new NetgsmException('Rejected Netgsm webhook with comma-separated Content-Length header.');
            }
            $declaredLength = PayloadCaster::toNullableInt(trim($contentLengthHeader));
            if ($declaredLength === null || $declaredLength < 0) {
                throw new NetgsmException('Rejected Netgsm webhook with invalid Content-Length header.');
            }
            if ($declaredLength > $maxBytes) {
                return null;
            }
        }

        static $contentProperty = null;
        if (!$contentProperty instanceof ReflectionProperty) {
            $contentProperty = new ReflectionProperty(Request::class, 'content');
        }

        $internalContent = $contentProperty->getValue($request);
        if (is_string($internalContent)) {
            return strlen($internalContent) <= $maxBytes ? $internalContent : null;
        }

        if (is_resource($internalContent)) {
            $meta = stream_get_meta_data($internalContent);
            $chunk = !empty($meta['seekable'])
                ? stream_get_contents($internalContent, $maxBytes + 1, 0)
                : stream_get_contents($internalContent, $maxBytes + 1);
            if ($chunk === false || strlen($chunk) > $maxBytes) {
                return null;
            }

            $contentProperty->setValue($request, $chunk);

            return $chunk;
        }

        $stream = @fopen('php://input', 'rb');
        if ($stream === false) {
            return '';
        }

        try {
            $chunk = stream_get_contents($stream, $maxBytes + 1);
        } finally {
            fclose($stream);
        }

        if ($chunk === false || strlen($chunk) > $maxBytes) {
            return null;
        }

        $contentProperty->setValue($request, $chunk);

        return $chunk;
    }
}
