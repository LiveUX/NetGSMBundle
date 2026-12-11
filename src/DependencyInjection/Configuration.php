<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\DependencyInjection;

use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Defines the semantic Symfony configuration tree under the `liveux_netgsm` root key.
 */
final class Configuration implements ConfigurationInterface
{
    public const string ALIAS = 'liveux_netgsm';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(self::ALIAS);
        /** @var ArrayNodeDefinition $rootNode */
        $rootNode = $treeBuilder->getRootNode();
        $children = $rootNode->children();

        $children->scalarNode('default_account')
            ->defaultNull()
            ->info('Name of the default Netgsm account profile. Defaults to the first configured account when omitted.');
        $children->scalarNode('http_client')
            ->defaultNull()
            ->info('Optional custom Symfony HttpClientInterface service ID (defaults to http_client).');
        $children->scalarNode('cache_pool')
            ->defaultValue('cache.app')
            ->info('PSR-6 CacheItemPoolInterface service ID for caching Bearer tokens, or null to disable caching.');
        $children->scalarNode('lock_factory')
            ->defaultValue('lock.default.factory')
            ->info('Optional Symfony LockFactory service ID for distributed token refresh coordination, or null to disable locking.');
        $children->append($this->createProfilerNode());
        $children->append($this->createWebhooksNode());
        $children->append($this->createAccountsNode());

        return $treeBuilder;
    }

    private function createProfilerNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('profiler');
        $children = $node->addDefaultsIfNotSet()->children();

        $enabledNode = $children->scalarNode('enabled')
            ->defaultNull()
            ->info('Collects sanitized Netgsm API telemetry in the Symfony Web Profiler toolbar and panel (defaults to kernel.debug).');
        $enabledNode->validate()
            ->ifTrue(static fn (mixed $value): bool => $value !== null && !is_bool($value))
            ->thenInvalid('The "liveux_netgsm.profiler.enabled" option must be a boolean or null.');

        return $node;
    }

    private function createWebhooksNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('webhooks');
        $children = $node->addDefaultsIfNotSet()->children();

        $children->booleanNode('enabled')
            ->defaultFalse()
            ->info('Enables the built-in webhook receiver controller routes for SMS, IYS, WhatsApp, and Voice Message callbacks.');
        $children->booleanNode('allow_unauthenticated')
            ->defaultFalse()
            ->info('When false (recommended default), webhook endpoints reject requests unless a matching secret header or query token is configured.');
        $children->scalarNode('report_header')
            ->defaultNull()
            ->info('Expected "Header-Name: secret-value" (or "query:param=secret-value") verified on incoming SMS delivery report webhooks.');
        $children->scalarNode('inbox_header')
            ->defaultNull()
            ->info('Expected "Header-Name: secret-value" (or "query:param=secret-value") verified on incoming inbound SMS webhooks.');
        $children->scalarNode('whatsapp_header')
            ->defaultNull()
            ->info('Expected "Header-Name: secret-value" or "query:param=secret-value" verified on incoming WhatsApp webhooks.');
        $children->scalarNode('voice_header')
            ->defaultNull()
            ->info('Expected "query:param=secret-value" (recommended for Voice <url> callbacks) or "Header-Name: secret-value" verified on incoming Voice Message webhooks.');
        $children->scalarNode('iys_header')
            ->defaultNull()
            ->info('Expected "query:param=secret-value" (recommended for IYS webhookUrl callbacks) or "Header-Name: secret-value" verified on incoming IYS webhooks.');
        $trustedIpsNode = $children->arrayNode('trusted_ips')
            ->info('Optional list of allowed source IPv4/IPv6 addresses or CIDR blocks for incoming Netgsm webhooks.');
        $trustedIpsNode->scalarPrototype();
        $children->integerNode('max_payload_bytes')
            ->defaultValue(1_048_576)
            ->min(1024)
            ->info('Maximum accepted HTTP request body size in bytes for incoming Netgsm webhooks (defaults to 1 MB).');

        return $node;
    }

    private function createAccountsNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('accounts');
        /** @var ArrayNodeDefinition $prototype */
        $prototype = $node->useAttributeAsKey('name')->arrayPrototype();
        $children = $prototype->children();

        $this->appendAccountCredentialNodes($children);
        $this->appendAccountSmsAndChannelNodes($children);
        $this->appendAccountEndpointAndTransportNodes($children);

        return $node;
    }

    private function appendAccountCredentialNodes(NodeBuilder $children): void
    {
        $children->booleanNode('sandbox')
            ->defaultFalse()
            ->info('When true, routes Auth v3 and SMS v3 traffic to Netgsm Sandbox (no real SMS sent or charged). Non-sandbox APIs are blocked unless custom base URLs are provided.');
        $children->scalarNode('api_key')
            ->defaultNull()
            ->info('Netgsm Portal API key UUID used with Authorization API v3 POST /token/refresh (SMS v3 & IYS v1).');
        $children->scalarNode('iys_api_key')
            ->defaultNull()
            ->info('Optional dedicated Netgsm Portal API key UUID for IYS API v1 when separate from SMS api_key.');
        $children->scalarNode('username')
            ->defaultNull()
            ->info('Netgsm subscriber / API sub-user username (used by Sandbox, WhatsApp, Voice Message, Fax, and Landline).');
        $children->scalarNode('password')
            ->defaultNull()
            ->info('Netgsm API sub-user password paired with username.');
        $children->scalarNode('access_token')
            ->defaultNull()
            ->info('Optional static pre-issued Bearer JWT token (takes precedence and bypasses Auth API v3 requests).');
        $children->scalarNode('scope')
            ->defaultValue('sms')
            ->cannotBeEmpty()
            ->info('OAuth scope requested for SMS API v3 tokens when using password grant.');
        $children->scalarNode('iys_scope')
            ->defaultValue('iys')
            ->cannotBeEmpty()
            ->info('OAuth scope requested for IYS API v1 tokens.');
    }

    private function appendAccountSmsAndChannelNodes(NodeBuilder $children): void
    {
        $encodingValues = array_map(static fn (SmsEncoding $e): string => $e->value, SmsEncoding::cases());
        $iysValues = array_map(static fn (IysFilter $f): string => $f->value, IysFilter::cases());

        $children->scalarNode('default_sender')
            ->defaultNull()
            ->info('Default approved SMS sender header applied when a request omits sender.');

        $encodingNode = $children->enumNode('default_encoding')
            ->values($encodingValues)
            ->defaultValue(SmsEncoding::DEFAULT->value)
            ->info('Default SMS character encoding (DEFAULT, TURKISH, or UNICODE).');
        $encodingNode->beforeNormalization()
            ->ifString()
            ->then(static function (string $value) use ($encodingValues): string {
                $upper = strtoupper(trim($value));

                return in_array($upper, $encodingValues, true) ? $upper : $value;
            });

        $iysNode = $children->enumNode('default_iys_filter')
            ->values($iysValues)
            ->defaultValue(IysFilter::NONE->value)
            ->info('Default IYS commercial consent filter (NONE, BRAND, RETAILER, or BRAND_AND_RETAILER).');
        $iysNode->beforeNormalization()
            ->ifString()
            ->then(static function (string $value) use ($iysValues): string {
                $upper = strtoupper(trim($value));

                return in_array($upper, $iysValues, true) ? $upper : $value;
            });

        $children->scalarNode('app_name')
            ->defaultNull()
            ->info('Optional application identifier forwarded in SMS appName (max 50 chars).');
        $children->scalarNode('partner_code')
            ->defaultNull()
            ->info('Optional Netgsm partner / dealer code forwarded in SMS partnerCode (max 32 chars).');
        $children->booleanNode('enterprise_otp')
            ->defaultFalse()
            ->info('Sends the "x-client: enterprise" header on OTP requests when enterprise OTP is enabled on your account.');
        $children->scalarNode('iys_brand_code')
            ->defaultNull()
            ->info('Optional default IYS brandCode (integer) applied when IYS requests omit brandCode.');
        $children->scalarNode('whatsapp_from')
            ->defaultNull()
            ->info('Optional default WhatsApp sender number (e.g. 90850XXXXXXX) when multiple numbers are linked.');
    }

    private function appendAccountEndpointAndTransportNodes(NodeBuilder $children): void
    {
        $children->scalarNode('auth_base_url')
            ->defaultNull()
            ->info('Optional override for the Authorization API v3 base URL.');
        $children->scalarNode('sms_base_url')
            ->defaultNull()
            ->info('Optional override for the SMS API v3 base URL.');
        $children->scalarNode('iys_base_url')
            ->defaultNull()
            ->info('Optional override for the IYS API v1 base URL.');
        $children->scalarNode('whatsapp_base_url')
            ->defaultNull()
            ->info('Optional override for the WhatsApp API v1 base URL.');
        $children->scalarNode('legacy_base_url')
            ->defaultNull()
            ->info('Optional override for the Voice Message, Fax, and Landline API base URL (defaults to https://api.netgsm.com.tr).');
        $children->floatNode('timeout')
            ->defaultValue(15.0)
            ->min(1.0)
            ->info('HTTP request timeout in seconds.');
        $children->integerNode('token_leeway')
            ->defaultValue(300)
            ->min(0)
            ->info('Seconds before JWT expiration when TokenManager proactively refreshes the access token.');
    }
}
