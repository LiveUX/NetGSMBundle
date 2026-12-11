<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use LiveUX\NetgsmBundle\Auth\Token;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Event\BeforeSmsSendEvent;
use LiveUX\NetgsmBundle\Iys\Request\SaveIysWebhookRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;
use LiveUX\NetgsmBundle\Sms\Request\WebhookRegistrationRequest;
use LiveUX\NetgsmBundle\Sms\Response\WebhookResponse;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartDynamicVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppTemplateRequest;
use Symfony\Component\VarDumper\Cloner\AbstractCloner;

/**
 * Registers Symfony VarDumper object casters so `dump()`, Web Profiler collectors, and debug exception
 * pages output exclusively `__debugInfo()` without exposing raw private/readonly properties via `(array) $object`.
 *
 * @internal
 */
final class VarDumperRedactor
{
    /** @var list<class-string> */
    private const array REDACTED_CLASSES = [
        AccountConfig::class,
        NetgsmConfig::class,
        Token::class,
        SendOtpRequest::class,
        BeforeSmsSendEvent::class,
        WebhookRegistrationRequest::class,
        WebhookResponse::class,
        SaveIysWebhookRequest::class,
        SendWhatsAppTemplateRequest::class,
        StartVoiceMessageRequest::class,
        StartDynamicVoiceMessageRequest::class,
    ];

    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        if (!class_exists(AbstractCloner::class)) {
            return;
        }

        $caster = static function (object $object): array {
            if (method_exists($object, '__debugInfo')) {
                /** @var array<string, mixed> $info */
                $info = $object->__debugInfo();

                return $info;
            }

            return [];
        };

        foreach (self::REDACTED_CLASSES as $class) {
            AbstractCloner::$defaultCasters[$class] = $caster;
        }
    }
}
