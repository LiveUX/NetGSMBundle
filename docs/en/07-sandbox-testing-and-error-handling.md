# 7. Sandbox Testing & Error Handling

## Official Netgsm Sandbox v3 Environment

Setting `sandbox: true` on an account routes Auth v3 and SMS v3 traffic to Netgsm's official Sandbox servers:
- Auth API: `https://ext-sandbox.netgsm.com.tr/auth/v3`
- SMS API: `https://ext-sandbox.netgsm.com.tr/sms/v3`

> **Sandbox Isolation for Other APIs:** Netgsm does not provide public Sandbox endpoints for IYS, WhatsApp, Voice Message, Fax, or Landline. To prevent accidental live traffic from a test profile, calling those clients on a `sandbox: true` account throws a `ConfigurationException` unless you explicitly configure a custom `*_base_url` override (`iys_base_url`, `whatsapp_base_url`, or `legacy_base_url`).

**No real SMS is ever dispatched or billed in Sandbox mode.** All request validation rules and error codes match production identically while returning deterministic fixture data (`TESTHEADER`, template ID `1`, sample balance `125,500` TRY, etc.).

### Official Netgsm Sandbox Demo Accounts

| Username | Password | Behavior |
| :--- | :--- | :--- |
| `8500000000` | `password001` | All endpoints succeed (recommended for development & CI) |
| `8500000001` | `password002` | `403 FORBIDDEN` on sending & inbox (unactivated service) |
| `8500000003` | `password004` | `403 FORBIDDEN` on most endpoints (restricted sub-user) |
| `8500000002` | `password003` | Auth fails (`ip_not_allowed`) |
| `8500000004` | `password005` | Auth fails (`api_access_denied`) |
| `8500000005` | `password006` | Auth fails (`account_inactive`) |

## Exception Hierarchy

Every exception thrown by the bundle implements `LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface`:

```text
NetgsmExceptionInterface
└── NetgsmException
    ├── ConfigurationException          (missing account, credentials, or sender header)
    ├── InvalidPhoneNumberException     (invalid SMS or OTP phone number format)
    ├── WebhookAuthenticationException  (webhook secret header mismatch)
    ├── TransportException              (network, timeout, or invalid JSON)
    ├── AuthenticationException         (Authorization API v3 RFC 9457 Problem or HTTP 401 across all APIs)
    └── ApiException                    (Netgsm API errors across SMS v3, IYS v1, WhatsApp, Voice, Fax & Landline)
        ├── ValidationException         (400 / 422: INVALID_REQUEST, REJECTED_HEADER, REJECTED_IYS, NO_DELIVERABLE_MESSAGES)
        ├── InsufficientCreditException (422: INSUFFICIENT_CREDIT)
        ├── RateLimitException          (429: RATE_LIMITED — inspect $retryAfter & $rateLimit)
        ├── ForbiddenException          (403: FORBIDDEN, E_SIGNATURE_REQUIRED)
        ├── NotFoundException           (404: NOT_FOUND)
        └── ConflictException           (409: ALREADY_EXISTS)
```

## Handling Errors Gracefully

```php
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\InsufficientCreditException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\ValidationException;

try {
    $response = $sms->sendText($phone, $message);
} catch (InsufficientCreditException $e) {
    // Trigger admin low-balance alert; include $e->requestId in logs
} catch (RateLimitException $e) {
    // Delay retry by $e->retryAfter ?? 5 seconds (ideal with Messenger RecoverableMessageHandlingException)
} catch (ValidationException $e) {
    foreach ($e->violations as $violation) {
        // $violation->field, $violation->message
    }
    foreach ($e->rejectedItems as $item) {
        // $item->index, $item->recipient, $item->reason
    }
} catch (AuthenticationException $e) {
    if ($e->isInvalidRefreshToken()) {
        // API key was revoked or rotated outside this cluster; regenerate in Netgsm Portal
    }
}
```
