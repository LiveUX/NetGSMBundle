<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\DataCollector;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface;
use LiveUX\NetgsmBundle\Http\InMemoryRequestRecorder;
use LiveUX\NetgsmBundle\Http\RecordedRequest;
use LiveUX\NetgsmBundle\Http\RequestRecorderInterface;
use LiveUX\NetgsmBundle\NetgsmBundle;
use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Symfony Web Profiler DataCollector exposing sanitized Netgsm API calls, latency,
 * job IDs, error diagnostics, rate-limit headers, and configured accounts.
 *
 * When a custom database/Admin Panel {@see AccountConfigProviderInterface} is active, accounts
 * are only resolved when Netgsm requests actually ran on the current HTTP request, avoiding
 * N+1 database queries and secret decryption on unrelated dev pages.
 */
final class NetgsmDataCollector extends AbstractDataCollector
{
    public function __construct(
        private readonly RequestRecorderInterface $recorder,
        private readonly AccountConfigProviderInterface $configProvider,
        private readonly ?WebhookConfigProviderInterface $webhookConfigProvider = null,
    ) {
    }

    public function collect(Request $request, Response $response, ?Throwable $exception = null): void
    {
        $records = [];
        $referencedAccounts = [];
        $errorCount = 0;
        $totalDurationMs = 0.0;

        foreach ($this->recorder->getRecords() as $entry) {
            if (!$entry->successful) {
                ++$errorCount;
            }
            $totalDurationMs += $entry->durationMs;
            $referencedAccounts[$entry->account] = true;
            $records[] = $this->serializeRecord($entry);
        }

        $requestCount = count($records);
        $droppedCount = 0;

        if ($this->recorder instanceof InMemoryRequestRecorder) {
            $requestCount = $this->recorder->getTotalRequestCount();
            $errorCount = $this->recorder->getTotalErrorCount();
            $totalDurationMs = $this->recorder->getTotalDurationMs();
            $droppedCount = $this->recorder->getDroppedCount();
        }

        $isDynamicProvider = !$this->configProvider instanceof NetgsmConfig;
        $referencedNames = array_map('strval', array_keys($referencedAccounts));
        [$defaultAccount, $accounts] = $this->collectAccountSummaries($isDynamicProvider, $referencedNames);

        $webhooksEnabled = false;
        try {
            if ($this->webhookConfigProvider !== null) {
                $isDynamicWebhookProvider = !$this->webhookConfigProvider instanceof NetgsmConfig;
                if (!$isDynamicWebhookProvider || $referencedNames !== []) {
                    $webhooksEnabled = $this->webhookConfigProvider->isWebhooksEnabled();
                }
            } elseif ($this->configProvider instanceof WebhookConfigProviderInterface && (!$isDynamicProvider || $referencedNames !== [])) {
                $webhooksEnabled = $this->configProvider->isWebhooksEnabled();
            }
        } catch (Throwable) {
            // Never crash the Web Profiler if a custom webhook config provider fails.
        }

        $this->data = [
            'version' => NetgsmBundle::VERSION,
            'defaultAccount' => $defaultAccount,
            'webhooksEnabled' => $webhooksEnabled,
            'dynamicProvider' => $isDynamicProvider,
            'accounts' => $accounts,
            'requests' => $records,
            'requestCount' => $requestCount,
            'errorCount' => $errorCount,
            'droppedCount' => $droppedCount,
            'totalDurationMs' => round($totalDurationMs, 2),
        ];
    }

    public function getName(): string
    {
        return 'liveux_netgsm';
    }

    public function reset(): void
    {
        parent::reset();
        if ($this->recorder instanceof ResetInterface) {
            $this->recorder->reset();
        }
    }

    public static function getTemplate(): string
    {
        return '@LiveUXNetgsm/data_collector/netgsm.html.twig';
    }

    public function getVersion(): string
    {
        return (string) ($this->data['version'] ?? NetgsmBundle::VERSION);
    }

    public function getRequestCount(): int
    {
        return (int) ($this->data['requestCount'] ?? 0);
    }

    public function getErrorCount(): int
    {
        return (int) ($this->data['errorCount'] ?? 0);
    }

    public function getDroppedCount(): int
    {
        return (int) ($this->data['droppedCount'] ?? 0);
    }

    public function getTotalDurationMs(): float
    {
        return (float) ($this->data['totalDurationMs'] ?? 0.0);
    }

    public function isWebhooksEnabled(): bool
    {
        return (bool) ($this->data['webhooksEnabled'] ?? false);
    }

    public function isDynamicProvider(): bool
    {
        return (bool) ($this->data['dynamicProvider'] ?? false);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getAccounts(): array
    {
        return is_array($this->data['accounts'] ?? null) ? array_values($this->data['accounts']) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRequests(): array
    {
        return is_array($this->data['requests'] ?? null) ? array_values($this->data['requests']) : [];
    }

    /**
     * @return array{
     *     label: string,
     *     shortLabel: string,
     *     version: string,
     *     count: int,
     *     badge: ?string,
     *     status: string,
     *     metrics: list<array{label: string, value: string, status?: string}>,
     * }
     */
    public function getLiveuxProfilerSummary(): array
    {
        $requestCount = $this->getRequestCount();
        $errorCount = $this->getErrorCount();
        $totalDurationMs = $this->getTotalDurationMs();
        $accountsCount = count($this->getAccounts());

        $status = $errorCount > 0 ? 'error' : ($requestCount > 0 ? 'success' : 'normal');
        $errorMetric = ['label' => 'Errors', 'value' => (string) $errorCount];
        if ($errorCount > 0) {
            $errorMetric['status'] = 'red';
        }

        return [
            'label' => 'Netgsm',
            'shortLabel' => 'Netgsm',
            'version' => $this->getVersion(),
            'count' => $requestCount,
            'badge' => $requestCount > 0 ? (string) $requestCount : null,
            'status' => $status,
            'metrics' => [
                ['label' => 'API Calls', 'value' => (string) $requestCount],
                $errorMetric,
                ['label' => 'Total Time', 'value' => number_format($totalDurationMs, 2) . ' ms'],
                ['label' => 'Accounts', 'value' => (string) $accountsCount],
            ],
        ];
    }

    /**
     * @param list<string> $referencedAccounts
     *
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    private function collectAccountSummaries(bool $isDynamicProvider, array $referencedAccounts): array
    {
        $accounts = [];
        $defaultAccount = 'default';

        // Avoid querying/decrypting custom DB providers on unrelated HTTP requests with 0 Netgsm calls.
        if ($isDynamicProvider && $referencedAccounts === []) {
            return [$defaultAccount, $accounts];
        }

        try {
            $defaultAccount = $this->configProvider->getDefaultAccountName();
            $names = $isDynamicProvider ? $referencedAccounts : $this->configProvider->getAccountNames();

            foreach ($names as $name) {
                if (!$this->configProvider->hasAccount($name)) {
                    continue;
                }
                $account = $this->configProvider->getAccount($name);
                $accounts[] = $this->serializeAccount($account, $defaultAccount);
            }
        } catch (Throwable) {
            // Never crash the Symfony Web Profiler if a custom DB AccountConfigProviderInterface fails.
        }

        return [$defaultAccount, $accounts];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAccount(AccountConfig $account, string $defaultAccount): array
    {
        $authModes = [];
        if ($account->hasStaticAccessToken()) {
            $authModes[] = 'static_token';
        }
        if ($account->apiKey !== null) {
            $authModes[] = 'api_key';
        }
        if ($account->iysApiKey !== null) {
            $authModes[] = 'iys_api_key';
        }
        if ($account->hasCredentials()) {
            $authModes[] = 'credentials';
        }

        return [
            'name' => $account->name,
            'isDefault' => $account->name === $defaultAccount,
            'sandbox' => $account->sandbox,
            'authMode' => $authModes !== [] ? implode(' + ', $authModes) : 'none',
            'defaultSender' => $account->defaultSender,
            'defaultEncoding' => $account->defaultEncoding->value,
            'defaultIysFilter' => $account->defaultIysFilter->value,
            'enterpriseOtp' => $account->enterpriseOtp,
            'smsBaseUrl' => $account->getEffectiveSmsBaseUrl(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRecord(RecordedRequest $entry): array
    {
        return [
            'account' => $entry->account,
            'sandbox' => $entry->sandbox,
            'api' => $entry->api,
            'method' => $entry->method,
            'endpoint' => $entry->endpoint,
            'statusCode' => $entry->statusCode,
            'durationMs' => $entry->durationMs,
            'occurredAt' => $entry->occurredAt->format('H:i:s.v'),
            'successful' => $entry->successful,
            'jobId' => $entry->jobId,
            'requestId' => $entry->requestId,
            'errorCode' => $entry->errorCode,
            'errorMessage' => $entry->errorMessage,
            'rateLimit' => $entry->rateLimit !== null ? [
                'limit' => $entry->rateLimit->limit,
                'remaining' => $entry->rateLimit->remaining,
                'resetSeconds' => $entry->rateLimit->resetSeconds,
                'retryAfterSeconds' => $entry->rateLimit->retryAfterSeconds,
            ] : null,
            'requestSummary' => $entry->requestSummary,
            'responseSummary' => $entry->responseSummary,
        ];
    }
}
