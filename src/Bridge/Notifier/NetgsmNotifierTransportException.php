<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Notifier;

use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use Symfony\Component\Notifier\Exception\RuntimeException;
use Symfony\Component\Notifier\Exception\TransportExceptionInterface;

/**
 * Symfony Notifier {@see TransportExceptionInterface} implementation wrapping Netgsm errors so
 * `FailoverTransport` and `RoundRobinTransport` can detect failures and fall back cleanly.
 */
final class NetgsmNotifierTransportException extends RuntimeException implements TransportExceptionInterface
{
    private readonly string $debug;

    public function __construct(string $message, NetgsmExceptionInterface $previous)
    {
        parent::__construct($message, (int) $previous->getCode(), $previous);
        $this->debug = self::formatDebug($previous);
    }

    public function getDebug(): string
    {
        return $this->debug;
    }

    private static function formatDebug(NetgsmExceptionInterface $exception): string
    {
        $parts = [sprintf('exception=%s', $exception::class)];

        if ($exception instanceof ApiException || $exception instanceof AuthenticationException) {
            $parts[] = sprintf('http_status=%d', $exception->httpStatus);
            if ($exception->rawErrorCode !== null) {
                $parts[] = sprintf('code=%s', $exception->rawErrorCode);
            }
            if ($exception->requestId !== null) {
                $parts[] = sprintf('request_id=%s', $exception->requestId);
            }
            if ($exception->retryAfter !== null) {
                $parts[] = sprintf('retry_after=%ds', $exception->retryAfter);
            }
        }

        return implode(' ', $parts);
    }
}
