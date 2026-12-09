<?php

declare(strict_types=1);

use LiveUX\NetgsmBundle\Webhook\Controller\WebhookController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Optional webhook routes for receiving Netgsm SMS (report & inbox), IYS, WhatsApp, and Voice Message callbacks.
 */
return static function (RoutingConfigurator $routes): void {
    $routes->add('liveux_netgsm_webhook_report', '/report')
        ->controller([WebhookController::class, 'report'])
        ->methods(['POST']);

    $routes->add('liveux_netgsm_webhook_inbox', '/inbox')
        ->controller([WebhookController::class, 'inbox'])
        ->methods(['POST']);

    $routes->add('liveux_netgsm_webhook_whatsapp', '/whatsapp')
        ->controller([WebhookController::class, 'whatsapp'])
        ->methods(['POST']);

    $routes->add('liveux_netgsm_webhook_voice', '/voice')
        ->controller([WebhookController::class, 'voice'])
        ->methods(['POST']);

    $routes->add('liveux_netgsm_webhook_iys', '/iys')
        ->controller([WebhookController::class, 'iys'])
        ->methods(['POST']);
};
