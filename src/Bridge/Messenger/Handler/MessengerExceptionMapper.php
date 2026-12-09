<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Messenger\Handler;

use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\ForbiddenException;
use LiveUX\NetgsmBundle\Exception\InvalidPhoneNumberException;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use ReflectionClass;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Throwable;

/**
 * Classifies Netgsm API exceptions for Symfony Messenger retry semantics:
 * - Rate-limit / transient auth or retryable API errors -> {@see RecoverableMessageHandlingException}
 *   (with `retryDelay` and `forceRetry: false` on Symfony 8.1+ so `max_retries` still bounds retries;
 *   on Symfony 6.4–8.0 rethrown directly so `MultiplierRetryStrategy` bounds retries instead of looping infinitely)
 * - Permanent validation / config / auth / non-retryable API errors (including `QUEUE_UNCONFIRMED`) -> {@see UnrecoverableMessageHandlingException}
 */
final class MessengerExceptionMapper
{
    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public static function execute(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (RateLimitException $e) {
            if ($e->isRetryable()) {
                throw self::toRetryableOrRethrow($e, $e->retryAfter);
            }

            throw new UnrecoverableMessageHandlingException($e->getMessage(), (int) $e->getCode(), $e);
        } catch (AuthenticationException $e) {
            if ($e->isRetryable()) {
                throw self::toRetryableOrRethrow($e, $e->retryAfter);
            }

            throw new UnrecoverableMessageHandlingException($e->getMessage(), (int) $e->getCode(), $e);
        } catch (ConfigurationException|InvalidPhoneNumberException|ValidationException|ForbiddenException $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), (int) $e->getCode(), $e);
        } catch (ApiException $e) {
            if ($e->isRetryable()) {
                throw self::toRetryableOrRethrow($e, $e->retryAfter);
            }

            throw new UnrecoverableMessageHandlingException($e->getMessage(), (int) $e->getCode(), $e);
        } catch (NetgsmExceptionInterface $e) {
            throw $e;
        }
    }

    /**
     * Wraps retryable errors in {@see RecoverableMessageHandlingException} on Symfony 8.1+ where
     * `$forceRetry = false` bounds retries by transport `max_retries` while forwarding `Retry-After`.
     * On Symfony 6.4–8.0, `RecoverableMessageHandlingException` forces unbounded retries bypassing
     * `max_retries`, so the original retryable exception is rethrown directly to the retry strategy.
     */
    private static function toRetryableOrRethrow(Throwable $exception, ?int $retryAfterSeconds): Throwable
    {
        $reflection = new ReflectionClass(RecoverableMessageHandlingException::class);
        $paramCount = $reflection->getConstructor()?->getNumberOfParameters() ?? 3;

        if ($paramCount < 5) {
            return $exception;
        }

        $retryDelayMs = $retryAfterSeconds !== null
            ? min(max(0, $retryAfterSeconds), intdiv(\PHP_INT_MAX, 1000)) * 1000
            : null;

        /** @var RecoverableMessageHandlingException $recoverable */
        $recoverable = $reflection->newInstanceArgs([
            $exception->getMessage(),
            (int) $exception->getCode(),
            $exception,
            $retryDelayMs,
            false,
        ]);

        return $recoverable;
    }
}
