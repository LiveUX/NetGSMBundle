---
layout: home

hero:
  name: LiveUX NetgsmBundle
  text: Complete Symfony Bundle for All Netgsm APIs
  tagline: Auth v3, SMS v3 + Sandbox, IYS v1, WhatsApp Business v1, Voice Message, Fax & Landline — PHP 8.3+ & Symfony 6.4 LTS / 7.2+ / 8.x.
  actions:
    - theme: brand
      text: Get Started
      link: /en/01-installation-and-configuration
    - theme: alt
      text: Türkçe Dokümantasyon
      link: /tr/
    - theme: alt
      text: GitHub
      link: https://github.com/LiveUX/NetGSMBundle

features:
  - title: All 7 Netgsm APIs (55 Endpoints)
    details: Strongly typed immutable DTOs & backed enums for Auth v3, SMS v3, IYS v1, WhatsApp Business v1, Voice Message, Fax, and Landline.
  - title: Cluster-Safe Auth v3 Token Manager
    details: PSR-6 caching + symfony/lock double-checked distributed locking + rotated refresh_token persistence + single automatic 401 retry.
  - title: Multi-Account & Official Sandbox v3
    details: Configure isolated accounts (default, otp, marketing, sandbox) and test live against ext-sandbox.netgsm.com.tr with zero billing.
  - title: Full Symfony Ecosystem Bridges
    details: Optional Notifier (netgsm:// DSN), Messenger async handlers, 5 verified Webhook receivers, Web Profiler DataCollector, and 9 CLI commands.
---
