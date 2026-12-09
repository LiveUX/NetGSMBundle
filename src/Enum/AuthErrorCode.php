<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Machine-readable RFC 9457 Problem `code` values returned by Netgsm Authorization API v3.
 */
enum AuthErrorCode: string
{
    case INVALID_REQUEST = 'invalid_request';
    case VALIDATION_FAILED = 'validation_failed';
    case INVALID_CREDENTIALS = 'invalid_credentials';
    case INVALID_REFRESH_TOKEN = 'invalid_refresh_token';
    case LOGIN_NOT_PERMITTED = 'login_not_permitted';
    case API_ACCESS_DENIED = 'api_access_denied';
    case IP_NOT_ALLOWED = 'ip_not_allowed';
    case COUNTRY_NOT_ALLOWED = 'country_not_allowed';
    case ACCOUNT_INACTIVE = 'account_inactive';
    case SERVICE_NOT_ACTIVATED = 'service_not_activated';
    case SUB_USER_NOT_PERMITTED = 'sub_user_not_permitted';
    case HTTPS_REQUIRED = 'https_required';
    case NOT_FOUND = 'not_found';
    case METHOD_NOT_ALLOWED = 'method_not_allowed';
    case PAYLOAD_TOO_LARGE = 'payload_too_large';
    case RATE_LIMITED = 'rate_limited';
    case TOO_MANY_FAILED_ATTEMPTS = 'too_many_failed_attempts';
    case INTERNAL_ERROR = 'internal_error';
    case SERVICE_MISCONFIGURED = 'service_misconfigured';
    case SERVICE_UNAVAILABLE = 'service_unavailable';
}
