# Contributing to LiveUX NetgsmBundle

Thank you for considering contributing to `liveux/netgsm-bundle`!

## Development Requirements

- PHP 8.3 or 8.4+
- Composer 2.x

## Local Setup

```bash
git clone https://github.com/LiveUX/NetGSMBundle.git
cd NetGSMBundle
composer install
```

## Quality Checks (Required Before Opening a PR)

Every pull request must pass all quality gates cleanly:

```bash
composer qa
```

This runs:
1. `composer validate --strict`
2. `php-cs-fixer` (`@PSR12` + `@Symfony` + `declare(strict_types=1)` + `strict_comparison`)
3. `phpstan` at **Level 8** across `src/`, `config/`, and `tests/`
4. `phpunit` unit & functional test suite

To run live integration tests against Netgsm's official free Sandbox v3 API:

```bash
composer test:sandbox
```

## Coding Guidelines

- Always include `declare(strict_types=1);` and explicit return/parameter types.
- Use strict comparisons (`===`, `!==`) and wrap all control structures in braces `{}`.
- Never log or record raw credentials (`api_key`, `password`, `access_token`, `refresh_token`, or webhook secret headers).
- Keep optional Symfony integrations (`notifier`, `messenger`, `lock`, `console`, `web-profiler-bundle`) strictly optional via runtime `class_exists()` / `interface_exists()` checks in `NetgsmBundle`.
- Update both English (`docs/en/`) and Turkish (`docs/tr/`) documentation when adding public features.
