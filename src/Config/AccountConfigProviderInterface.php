<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Config;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Resolves Netgsm {@see AccountConfig} profiles at runtime.
 *
 * By default, {@see NetgsmConfig} implements this interface using static YAML/env
 * configuration from `config/packages/liveux_netgsm.yaml`.
 *
 * Decorate or replace this service (e.g. with `#[AsDecorator(AccountConfigProviderInterface::class)]`)
 * to load Netgsm API keys, credentials, sender headers, and sandbox flags dynamically from a database,
 * admin panel settings screen, or multi-tenant SaaS context — automatically powering all 7 API clients,
 * Symfony Notifier, Symfony Messenger, CLI commands, and the Web Profiler.
 */
interface AccountConfigProviderInterface
{
    /**
     * Resolves an AccountConfig by name, defaulting to the default account when `$name` is null or empty.
     *
     * @throws ConfigurationException when the requested account profile does not exist
     */
    public function getAccount(?string $name = null): AccountConfig;

    /**
     * Checks whether an account profile with the given name is available.
     */
    public function hasAccount(string $name): bool;

    /**
     * Returns the default account profile name.
     */
    public function getDefaultAccountName(): string;

    /**
     * Returns all available account profile names.
     *
     * @return list<string>
     */
    public function getAccountNames(): array;
}
