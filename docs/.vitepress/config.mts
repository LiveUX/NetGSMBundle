import { defineConfig } from 'vitepress';

const base = process.env.DOCS_BASE ?? '/NetGSMBundle/';

export default defineConfig({
  title: 'LiveUX NetgsmBundle',
  description: 'Complete Symfony Bundle for all Netgsm APIs (Auth v3, SMS v3 + Sandbox, IYS v1, WhatsApp v1, Voice Message, Fax & Landline)',
  base,
  cleanUrls: true,
  lastUpdated: true,

  themeConfig: {
    i18nRouting: false,
    search: {
      provider: 'local',
      options: {
        locales: {
          tr: {
            translations: {
              button: {
                buttonText: 'Ara',
                buttonAriaLabel: 'Ara',
              },
              modal: {
                displayDetails: 'Ayrıntılı listeyi göster',
                resetButtonTitle: 'Aramayı temizle',
                backButtonTitle: 'Aramayı kapat',
                noResultsText: 'Sonuç bulunamadı',
                footer: {
                  selectText: 'seç',
                  selectKeyAriaLabel: 'seç',
                  navigateText: 'gezin',
                  navigateUpKeyAriaLabel: 'yukarı',
                  navigateDownKeyAriaLabel: 'aşağı',
                  closeText: 'kapat',
                  closeKeyAriaLabel: 'esc',
                },
              },
            },
          },
        },
      },
    },
    socialLinks: [
      { icon: 'github', link: 'https://github.com/LiveUX/NetGSMBundle' },
    ],
    footer: {
      message: 'Released under the MIT License.',
      copyright: 'Copyright © 2026 LiveUX Contributors',
    },
  },

  locales: {
    root: {
      label: 'English',
      lang: 'en',
      themeConfig: {
        nav: [
          { text: 'Guide', link: '/en/01-installation-and-configuration' },
          { text: 'All Services', link: '/en/08-iys-consent-management' },
          { text: 'Hosting Docs', link: '/en/11-free-docs-hosting-and-deployment' },
        ],
        sidebar: [
          {
            text: 'Getting Started',
            items: [
              { text: 'Overview', link: '/en/README' },
              { text: '1. Installation & Configuration', link: '/en/01-installation-and-configuration' },
              { text: '12. Admin Panel & Dynamic Config', link: '/en/12-admin-panel-and-dynamic-configuration' },
              { text: '4. Auth v3, Cache & Locking', link: '/en/04-authentication-caching-and-concurrency' },
              { text: '7. Sandbox Testing & Errors', link: '/en/07-sandbox-testing-and-error-handling' },
            ],
          },
          {
            text: 'SMS API v3',
            items: [
              { text: '2. SMS, OTP, Templates & Directory', link: '/en/02-sending-sms-otp-templates-and-directory' },
              { text: '3. Reports, Inbox, Senders & Balance', link: '/en/03-reports-stats-inbox-senders-blacklist-and-balance' },
            ],
          },
          {
            text: 'All Netgsm Services',
            items: [
              { text: '8. IYS Consent Management (v1)', link: '/en/08-iys-consent-management' },
              { text: '9. WhatsApp Business API (v1)', link: '/en/09-whatsapp-business-api' },
              { text: '10. Voice Message, Fax & Landline', link: '/en/10-voice-message-fax-and-landline' },
            ],
          },
          {
            text: 'Symfony Ecosystem & Hosting',
            items: [
              { text: '5. Webhooks & Events', link: '/en/05-webhooks-and-events' },
              { text: '6. Notifier, Messenger, Profiler & CLI', link: '/en/06-notifier-messenger-profiler-and-cli' },
              { text: '11. Free Docs Hosting Guide', link: '/en/11-free-docs-hosting-and-deployment' },
            ],
          },
        ],
      },
    },
    tr: {
      label: 'Türkçe',
      lang: 'tr',
      link: '/tr/',
      themeConfig: {
        outline: {
          label: 'Bu sayfada',
        },
        docFooter: {
          prev: 'Önceki sayfa',
          next: 'Sonraki sayfa',
        },
        lastUpdated: {
          text: 'Son güncelleme',
        },
        returnToTopLabel: 'Yukarı dön',
        sidebarMenuLabel: 'Menü',
        darkModeSwitchLabel: 'Görünüm',
        langMenuLabel: 'Dil değiştir',
        nav: [
          { text: 'Kurulum', link: '/tr/01-kurulum-ve-yapilandirma' },
          { text: 'Tüm Servisler', link: '/tr/08-iys-izin-yonetimi' },
          { text: 'Doküman Yayını', link: '/tr/11-ucretsiz-dokuman-yayinlama-rehberi' },
        ],
        sidebar: [
          {
            text: 'Başlangıç',
            items: [
              { text: 'Genel Bakış', link: '/tr/README' },
              { text: '1. Kurulum ve Yapılandırma', link: '/tr/01-kurulum-ve-yapilandirma' },
              { text: '12. Admin Paneli & Dinamik Ayar', link: '/tr/12-admin-paneli-ve-dinamik-yapilandirma' },
              { text: '4. Auth v3, Önbellek ve Kilitleme', link: '/tr/04-kimlik-dogrulama-onbellek-ve-eszamanlilik' },
              { text: '7. Sandbox Testi ve Hatalar', link: '/tr/07-sandbox-testi-ve-hata-yonetimi' },
            ],
          },
          {
            text: 'SMS API v3',
            items: [
              { text: '2. SMS, OTP, Şablon ve Rehber', link: '/tr/02-sms-otp-sablon-ve-rehber-gonderimi' },
              { text: '3. Rapor, Gelen Kutusu ve Bakiye', link: '/tr/03-raporlar-istatistik-gelen-kutusu-basliklar-kara-liste-ve-bakiye' },
            ],
          },
          {
            text: 'Tüm Netgsm Servisleri',
            items: [
              { text: '8. İYS İzin Yönetimi (v1)', link: '/tr/08-iys-izin-yonetimi' },
              { text: '9. WhatsApp Business API (v1)', link: '/tr/09-whatsapp-business-api' },
              { text: '10. Sesli Mesaj, Faks ve Sabit Telefon', link: '/tr/10-sesli-mesaj-faks-ve-sabit-telefon' },
            ],
          },
          {
            text: 'Symfony Ekosistemi & Yayın',
            items: [
              { text: '5. Webhooklar ve Olaylar', link: '/tr/05-webhooklar-ve-olaylar' },
              { text: '6. Notifier, Messenger, Profiler & CLI', link: '/tr/06-notifier-messenger-profiler-ve-cli' },
              { text: '11. Ücretsiz Doküman Yayınlama', link: '/tr/11-ucretsiz-dokuman-yayinlama-rehberi' },
            ],
          },
        ],
      },
    },
  },
});
