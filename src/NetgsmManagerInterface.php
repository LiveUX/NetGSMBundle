<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Fax\FaxClientInterface;
use LiveUX\NetgsmBundle\Iys\IysClientInterface;
use LiveUX\NetgsmBundle\Landline\LandlineClientInterface;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;
use LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClientInterface;
use LiveUX\NetgsmBundle\WhatsApp\WhatsAppClientInterface;

/**
 * Multi-account Netgsm platform manager exposing strongly typed clients for every official Netgsm API:
 * SMS v3 (Live & Sandbox), IYS v1, WhatsApp Business v1, Voice Message, Fax, and Landline.
 *
 * Every client accessor accepts:
 * - `null`: resolves the default account via {@see Config\AccountConfigProviderInterface}
 * - `string`: resolves a named account profile (from YAML or a custom DB/Admin Panel provider)
 * - {@see AccountConfig}: uses an ad-hoc runtime config directly (ideal for Admin Panel "Test Connection" or multi-tenant SaaS)
 */
interface NetgsmManagerInterface
{
    /**
     * Returns an {@see SmsClientInterface} scoped to the specified account profile or runtime config.
     */
    public function sms(AccountConfig|string|null $account = null): SmsClientInterface;

    /**
     * Returns an {@see IysClientInterface} scoped to the specified account profile or runtime config.
     */
    public function iys(AccountConfig|string|null $account = null): IysClientInterface;

    /**
     * Returns a {@see WhatsAppClientInterface} scoped to the specified account profile or runtime config.
     */
    public function whatsapp(AccountConfig|string|null $account = null): WhatsAppClientInterface;

    /**
     * Returns a {@see VoiceMessageClientInterface} scoped to the specified account profile or runtime config.
     */
    public function voiceMessage(AccountConfig|string|null $account = null): VoiceMessageClientInterface;

    /**
     * Returns a {@see FaxClientInterface} scoped to the specified account profile or runtime config.
     */
    public function fax(AccountConfig|string|null $account = null): FaxClientInterface;

    /**
     * Returns a {@see LandlineClientInterface} scoped to the specified account profile or runtime config.
     */
    public function landline(AccountConfig|string|null $account = null): LandlineClientInterface;

    /**
     * Returns the configuration profile for the given account (or default account when null).
     */
    public function getAccountConfig(?string $account = null): AccountConfig;

    /**
     * Returns the configured default account profile name.
     */
    public function getDefaultAccountName(): string;

    /**
     * Lists all configured account profile names.
     *
     * @return list<string>
     */
    public function getAccountNames(): array;

    /**
     * Clears any cached Bearer access token and in-memory client cache for the specified account.
     */
    public function invalidateToken(AccountConfig|string|null $account = null): void;
}
