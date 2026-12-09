# AI Agent Instructions — LiveUX NetgsmBundle

This repository implements `liveux/netgsm-bundle` (`LiveUX\NetgsmBundle`), a complete Symfony 6.4 LTS / 7.2+ / 8.x bundle covering **all 7 Netgsm APIs (55 endpoints)**:
1. `src/Auth/` — Authorization API v3 (`AuthClient` + PSR-6/`symfony/lock` `TokenManager`)
2. `src/Sms/` — SMS API v3 + Sandbox v3 (all 21 endpoints)
3. `src/Iys/` — IYS API v1 (single/bulk consent search, save, webhook)
4. `src/WhatsApp/` — WhatsApp Business API v1 (all 18 endpoints)
5. `src/VoiceMessage/` — Voice Message API (simple/dynamic TTS & audio, DTMF, `.wav` upload/list, cancel, report)
6. `src/Fax/` — Fax API (upload, send, `uploadAndSend`, incoming faxes, report)
7. `src/Landline/` — Landline API (call detail records & voicemail messages)

Additional modules:
- `src/Http/`: `NetgsmHttpClient` (SMS v3 Bearer), `IysHttpClient` (IYS v1 Bearer), `WhatsAppHttpClient` (Basic Auth + multipart), `LegacyHttpClient` (XML/JSON/Query/Multipart), `MultipartBodyBuilder`, redacted `InMemoryRequestRecorder`.
- `src/Webhook/`: `WebhookController` (`/report`, `/inbox`, `/whatsapp`, `/voice`, `/iys`) + `WebhookHeaderVerifier` (`Header-Name: secret` & `query:param=secret` via `hash_equals()`).
- `src/Bridge/Notifier/` & `src/Bridge/Messenger/`: Optional Symfony Notifier (`netgsm://`) and Messenger async integrations.
- `src/DataCollector/` & `src/Command/`: Web Profiler telemetry panel & 9 CLI commands.
- `docs/`: Bilingual EN/TR guides + VitePress site (`npm --prefix docs run build`).

## Verification Commands

- Full PHP QA: `composer qa` (`composer validate --strict`, PHP-CS-Fixer, PHPStan Level 8, PHPUnit)
- Live Sandbox integration test: `composer test:sandbox`
- Static docs build: `npm --prefix docs run build`
