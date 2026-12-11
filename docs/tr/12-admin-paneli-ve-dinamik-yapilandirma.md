# 12. Admin Panelinden Dinamik Netgsm Yapılandırması

E-ticaret, CRM, SaaS ve kurumsal yönetim panellerinde Netgsm API bilgilerini (API Anahtarı, kullanıcı adı/şifre, varsayılan gönderici başlığı, Sandbox modu, İYS marka kodu, WhatsApp numarası) sunucuda `.env` veya YAML düzenlemeden doğrudan **Admin Panelinden** yönetmek isteyebilirsiniz.

`liveux/netgsm-bundle`, bu senaryo için iki yerleşik mekanizma sunar:

1. **`AccountConfigProviderInterface` Decorator (Önerilen):** Ayarları veritabanından (Doctrine ORM / DBAL / Cache) okuyan tek bir servis yazarsınız. Bu servis devreye girdiğinde **tüm 7 API istemcisi, Symfony Notifier (`netgsm://default`), Symfony Messenger, 9 CLI komutu ve Web Profiler** mevcut kodunuzda hiçbir değişiklik yapmadan otomatik olarak Admin Panelindeki ayarları kullanır.
2. **Çalışma Zamanı `AccountConfig` (`$netgsm->sms($config)`):** `sms()`, `iys()`, `whatsapp()`, `voiceMessage()`, `fax()` veya `landline()` metotlarına doğrudan anlık bir `AccountConfig` nesnesi geçebilirsiniz — **kaydetmeden önce "Bağlantıyı Test Et"** butonu veya her müşterinin kendi Netgsm hesabını kullandığı **çok kiracılı (multi-tenant) SaaS** uygulamaları için idealdir.

---

## Adım 1: Ayar Entity Sınıfını Oluşturun (`src/Entity/NetgsmSettings.php`)

Hassas alanları (`apiKeyEncrypted`, `passwordEncrypted`) veritabanında kesinlikle düz metin değil, **şifrelenmiş** olarak saklayın:

```php
<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'netgsm_settings')]
class NetgsmSettings
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    private string $accountName = 'default';

    #[ORM\Column]
    private bool $sandbox = false;

    /** SMS v3 ve İYS v1 için şifreli Netgsm Portal API Anahtarı (UUID) */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $apiKeyEncrypted = null;

    /** Abone / Alt Kullanıcı adı (Sandbox, WhatsApp, Sesli Mesaj, Faks, Sabit Telefon) */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $username = null;

    /** Şifreli alt kullanıcı parolası */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $passwordEncrypted = null;

    #[ORM\Column(length: 35, nullable: true)]
    private ?string $defaultSender = null;

    #[ORM\Column(length: 16)]
    private string $defaultEncoding = 'TURKISH';

    #[ORM\Column(length: 32)]
    private string $defaultIysFilter = 'NONE';

    #[ORM\Column(nullable: true)]
    private ?int $iysBrandCode = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $whatsappFrom = null;

    #[ORM\Column]
    private bool $enterpriseOtp = false;

    // ... getter ve setter metotları
}
```

---

## Adım 2: Veritabanı Şifreleme Servisi (`src/Security/SecretBoxEncryptor.php`)

PHP'nin yerleşik `ext-sodium` (`sodium_crypto_secretbox`) kütüphanesiyle API anahtarı ve parolayı güvenli şekilde şifreleyip çözün (`APP_SECRET` veya özel bir `NETGSM_SETTINGS_ENCRYPTION_KEY` ile türetilmiş anahtar):

```php
<?php

declare(strict_types=1);

namespace App\Security;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class SecretBoxEncryptor
{
    private string $key;

    public function __construct(
        #[Autowire('%env(APP_SECRET)%')]
        string $appSecret,
    ) {
        $this->key = hash('sha256', 'liveux-netgsm-settings:' . $appSecret, true);
    }

    public function encrypt(?string $plaintext): ?string
    {
        if ($plaintext === null || trim($plaintext) === '') {
            return null;
        }

        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $this->key);

        return base64_encode($nonce . $cipher);
    }

    public function decrypt(?string $encoded): ?string
    {
        if ($encoded === null || trim($encoded) === '') {
            return null;
        }

        $decoded = base64_decode($encoded, true);
        if ($decoded === false || strlen($decoded) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Bozuk şifreli Netgsm verisi.');
        }

        $nonce = substr($decoded, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($decoded, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plaintext = sodium_crypto_secretbox_open($cipher, $nonce, $this->key);

        if ($plaintext === false) {
            throw new RuntimeException('Netgsm gizli bilgisi çözülemedi.');
        }

        return $plaintext;
    }
}
```

---

## Adım 3: `AccountConfigProviderInterface` Decorator'ı Yazın

Veritabanında kayıt varsa oradan okuyan, henüz panelden ayar girilmediyse otomatik olarak `liveux_netgsm.yaml` yedeğine düşen decorator sınıfı:

```php
<?php

declare(strict_types=1);

namespace App\Netgsm;

use App\Entity\NetgsmSettings;
use App\Security\SecretBoxEncryptor;
use Doctrine\ORM\EntityManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

#[AsDecorator(decorates: AccountConfigProviderInterface::class)]
final readonly class DatabaseAccountConfigProvider implements AccountConfigProviderInterface
{
    public function __construct(
        #[AutowireDecorated]
        private AccountConfigProviderInterface $inner,
        private EntityManagerInterface $entityManager,
        private SecretBoxEncryptor $encryptor,
    ) {
    }

    public function getAccount(?string $name = null): AccountConfig
    {
        $resolvedName = ($name !== null && trim($name) !== '') ? trim($name) : $this->getDefaultAccountName();

        $entity = $this->entityManager
            ->getRepository(NetgsmSettings::class)
            ->findOneBy(['accountName' => $resolvedName]);

        if (!$entity instanceof NetgsmSettings) {
            // Admin panelinde henüz kayıt yoksa YAML yapılandırmasına düşer
            return $this->inner->getAccount($resolvedName);
        }

        return new AccountConfig(
            name: $entity->getAccountName(),
            sandbox: $entity->isSandbox(),
            apiKey: $this->encryptor->decrypt($entity->getApiKeyEncrypted()),
            username: $entity->getUsername(),
            password: $this->encryptor->decrypt($entity->getPasswordEncrypted()),
            defaultSender: $entity->getDefaultSender(),
            defaultEncoding: SmsEncoding::tryFrom(strtoupper(trim($entity->getDefaultEncoding()))) ?? SmsEncoding::DEFAULT,
            defaultIysFilter: IysFilter::tryFrom(strtoupper(trim($entity->getDefaultIysFilter()))) ?? IysFilter::NONE,
            enterpriseOtp: $entity->isEnterpriseOtp(),
            iysBrandCode: $entity->getIysBrandCode(),
            whatsappFrom: $entity->getWhatsappFrom(),
        );
    }

    public function hasAccount(string $name): bool
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return false;
        }

        $existsInDb = $this->entityManager
            ->getRepository(NetgsmSettings::class)
            ->count(['accountName' => $trimmed]) > 0;

        return $existsInDb || $this->inner->hasAccount($trimmed);
    }

    public function getDefaultAccountName(): string
    {
        return $this->inner->getDefaultAccountName();
    }

    public function getAccountNames(): array
    {
        $dbNames = array_map(
            static fn (NetgsmSettings $s): string => $s->getAccountName(),
            $this->entityManager->getRepository(NetgsmSettings::class)->findAll(),
        );

        return array_values(array_unique([...$this->inner->getAccountNames(), ...$dbNames]));
    }
}
```

> **İpucu:** Yüksek trafikli projelerde veritabanı sorgusunu her istekte tekrarlamamak için `NetgsmSettings` kaydını `cache.app` içinde önbellekleyip Admin Paneli kayıt işleminde ilgili cache anahtarını temizleyebilirsiniz.

### Opsiyonel: Dinamik Webhook Gizli Başlıkları (`WebhookConfigProviderInterface`)

Yöneticilerin webhook alıcılarını Admin Panelinden açıp kapatabilmesi, güvenilir IP listesini yönetebilmesi veya gizli başlıkları (`report_header`, `inbox_header`, `whatsapp_header`, `voice_header`, `iys_header`) veritabanından döndürebilmesi için `LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface` servisini dekore edebilirsiniz (dinamik `getWebhookTrustedIps()` ve `getMaxWebhookPayloadBytes()` için opsiyonel olarak `WebhookSecurityConfigProviderInterface` arayüzünü de uygulayabilirsiniz):

```php
<?php

declare(strict_types=1);

namespace App\Netgsm;

use App\Entity\NetgsmWebhookSettings;
use App\Security\SecretBoxEncryptor;
use Doctrine\ORM\EntityManagerInterface;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface;
use LiveUX\NetgsmBundle\Config\WebhookSecurityConfigProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

#[AsDecorator(decorates: WebhookConfigProviderInterface::class)]
final readonly class DatabaseWebhookConfigProvider implements WebhookSecurityConfigProviderInterface
{
    public function __construct(
        #[AutowireDecorated]
        private WebhookConfigProviderInterface $inner,
        private EntityManagerInterface $entityManager,
        private SecretBoxEncryptor $encryptor,
    ) {
    }

    public function isWebhooksEnabled(): bool
    {
        return $this->load()?->isEnabled() ?? $this->inner->isWebhooksEnabled();
    }

    public function isUnauthenticatedWebhooksAllowed(): bool
    {
        return $this->load()?->isAllowUnauthenticated() ?? $this->inner->isUnauthenticatedWebhooksAllowed();
    }

    public function getReportWebhookHeader(): ?string
    {
        $row = $this->load();

        return ($row !== null ? $this->encryptor->decrypt($row->getReportHeaderEncrypted()) : null)
            ?? $this->inner->getReportWebhookHeader();
    }

    public function getInboxWebhookHeader(): ?string
    {
        $row = $this->load();

        return ($row !== null ? $this->encryptor->decrypt($row->getInboxHeaderEncrypted()) : null)
            ?? $this->inner->getInboxWebhookHeader();
    }

    public function getWhatsappWebhookHeader(): ?string
    {
        $row = $this->load();

        return ($row !== null ? $this->encryptor->decrypt($row->getWhatsappHeaderEncrypted()) : null)
            ?? $this->inner->getWhatsappWebhookHeader();
    }

    public function getVoiceWebhookHeader(): ?string
    {
        $row = $this->load();

        return ($row !== null ? $this->encryptor->decrypt($row->getVoiceHeaderEncrypted()) : null)
            ?? $this->inner->getVoiceWebhookHeader();
    }

    public function getIysWebhookHeader(): ?string
    {
        $row = $this->load();

        return ($row !== null ? $this->encryptor->decrypt($row->getIysHeaderEncrypted()) : null)
            ?? $this->inner->getIysWebhookHeader();
    }

    public function getWebhookTrustedIps(): array
    {
        return $this->inner instanceof WebhookSecurityConfigProviderInterface
            ? $this->inner->getWebhookTrustedIps()
            : [];
    }

    public function getMaxWebhookPayloadBytes(): int
    {
        return $this->inner instanceof WebhookSecurityConfigProviderInterface
            ? $this->inner->getMaxWebhookPayloadBytes()
            : NetgsmConfig::DEFAULT_MAX_WEBHOOK_PAYLOAD_BYTES;
    }

    private function load(): ?NetgsmWebhookSettings
    {
        return $this->entityManager->getRepository(NetgsmWebhookSettings::class)->findOneBy([]);
    }
}
```

---

## Adım 4: Admin Paneli Form Sınıfı (`src/Form/NetgsmSettingsType.php`)

Mevcut API anahtarı ve şifreyi HTML `<input value="...">` içine asla geri basmayın; `mapped: false` tanımlayıp *"Değiştirmek istemiyorsanız boş bırakın"* yaklaşımını uygulayın:

```php
<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\NetgsmSettings;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class NetgsmSettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('sandbox', CheckboxType::class, [
                'label' => 'Sandbox Test Modu (Gerçek SMS gönderilmez / ücretlendirilmez)',
                'required' => false,
            ])
            ->add('apiKey', PasswordType::class, [
                'mapped' => false,
                'required' => false,
                'label' => 'Netgsm v3 API Anahtarı (UUID)',
                'attr' => ['placeholder' => 'Mevcut anahtarı korumak için boş bırakın', 'autocomplete' => 'new-password'],
            ])
            ->add('username', TextType::class, [
                'required' => false,
                'label' => 'Abone / Alt Kullanıcı Adı (Sandbox / WhatsApp / Ses / Faks)',
            ])
            ->add('password', PasswordType::class, [
                'mapped' => false,
                'required' => false,
                'label' => 'Alt Kullanıcı Şifresi',
                'attr' => ['placeholder' => 'Mevcut şifreyi korumak için boş bırakın', 'autocomplete' => 'new-password'],
            ])
            ->add('defaultSender', TextType::class, [
                'required' => false,
                'label' => 'Varsayılan Onaylı Gönderici Başlığı (Örn: MARKAM)',
            ])
            ->add('defaultEncoding', ChoiceType::class, [
                'label' => 'Varsayılan Karakter Kodlaması',
                'choices' => array_combine(
                    array_map(static fn (SmsEncoding $e): string => $e->value, SmsEncoding::cases()),
                    array_map(static fn (SmsEncoding $e): string => $e->value, SmsEncoding::cases()),
                ),
            ])
            ->add('defaultIysFilter', ChoiceType::class, [
                'label' => 'Varsayılan İYS Filtresi',
                'choices' => array_combine(
                    array_map(static fn (IysFilter $f): string => $f->value, IysFilter::cases()),
                    array_map(static fn (IysFilter $f): string => $f->value, IysFilter::cases()),
                ),
            ])
            ->add('iysBrandCode', IntegerType::class, [
                'required' => false,
                'label' => 'İYS Marka Kodu',
            ])
            ->add('whatsappFrom', TextType::class, [
                'required' => false,
                'label' => 'Varsayılan WhatsApp Numarası (Örn: 90850XXXXXXX)',
            ])
            ->add('enterpriseOtp', CheckboxType::class, [
                'required' => false,
                'label' => 'Kurumsal OTP Aktif (x-client: enterprise)',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => NetgsmSettings::class]);
    }
}
```

---

## Adım 5: Admin Paneli Controller'ı (Kaydet + "Bağlantıyı Test Et")

Yönetici kaydetmeden önce **"Bağlantıyı Test Et"** butonuna bastığında geçici bir `AccountConfig` ile `$netgsm->sms($candidate)` üzerinden gerçek SMS göndermeden onaylı başlıkları ve kredi bakiyesini doğrulayabilir; form değişikliğinden önce `$previousConfig = $netgsm->getAccountConfig(...)` ile alınan yedeği `$em->flush()` sonrasında `$netgsm->invalidateToken($previousConfig)` metoduna geçirerek eski kimlik parmak izine ait Bearer token'ı önbellekten temizleyebilir:

```php
<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\NetgsmSettings;
use App\Form\NetgsmSettingsType;
use App\Security\SecretBoxEncryptor;
use Doctrine\ORM\EntityManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\BalanceType;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/ayarlar/netgsm')]
final class NetgsmSettingsController extends AbstractController
{
    #[Route('', name: 'admin_netgsm_settings', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        EntityManagerInterface $em,
        SecretBoxEncryptor $encryptor,
        NetgsmManagerInterface $netgsm,
    ): Response {
        $settings = $em->getRepository(NetgsmSettings::class)->findOneBy(['accountName' => 'default'])
            ?? new NetgsmSettings();

        // Form handleRequest() Doctrine entity'sini bellekte değiştirmeden ÖNCE mevcut AccountConfig yedeğini alın
        $previousConfig = null;
        try {
            $previousConfig = $netgsm->getAccountConfig($settings->getAccountName());
        } catch (NetgsmExceptionInterface) {
            // İlk kurulum: hesap henüz mevcut değilse yoksay
        }

        $form = $this->createForm(NetgsmSettingsType::class, $settings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $newApiKey = $form->get('apiKey')->getData();
            $newPassword = $form->get('password')->getData();

            // 1) Kaydetmeden önce "Bağlantıyı Test Et" butonu
            // $settings->getAccountName() kullanarak değişmemiş canlı API anahtarının mevcut önbellekteki
            // Bearer token'ını tekrar kullanın (yeni token üretip canlı oturumu iptal etmeyin).
            if ($request->request->has('test_connection')) {
                $trimmedApiKey = is_string($newApiKey) ? trim($newApiKey) : '';
                $hasNewPassword = is_string($newPassword) && trim($newPassword) !== '';

                $candidate = new AccountConfig(
                    name: $settings->getAccountName(),
                    sandbox: $settings->isSandbox(),
                    apiKey: $trimmedApiKey !== '' ? $trimmedApiKey : $encryptor->decrypt($settings->getApiKeyEncrypted()),
                    username: $settings->getUsername(),
                    password: $hasNewPassword ? $newPassword : $encryptor->decrypt($settings->getPasswordEncrypted()),
                    defaultSender: $settings->getDefaultSender(),
                    defaultEncoding: SmsEncoding::from($settings->getDefaultEncoding()),
                    defaultIysFilter: IysFilter::from($settings->getDefaultIysFilter()),
                );

                try {
                    $smsClient = $netgsm->sms($candidate);
                    $senders = $smsClient->getSenders();
                    $balance = $smsClient->getBalance(BalanceType::ASSETS_AND_CREDIT);
                    $senderNames = array_map(static fn ($s): string => (string) $s->name, $senders->getUsableSenders());

                    $this->addFlash('success', sprintf(
                        'Bağlantı başarılı (%s)! Kullanılabilir başlıklar: %s | Kredi: %s TL',
                        $candidate->sandbox ? 'SANDBOX' : 'CANLI',
                        $senderNames !== [] ? implode(', ', $senderNames) : 'yok',
                        $balance->getCreditAmount() !== null ? number_format($balance->getCreditAmount(), 2) : 'n/a',
                    ));
                } catch (NetgsmExceptionInterface $e) {
                    $this->addFlash('danger', 'Netgsm bağlantı testi başarısız: ' . $e->getMessage());
                }

                return $this->render('admin/netgsm/settings.html.twig', ['form' => $form, 'settings' => $settings]);
            }

            // 2) Yeni kimlik bilgilerini kaydedin, ardından önceki yapılandırmanın önbellekteki token'ını temizleyin
            if (is_string($newApiKey) && trim($newApiKey) !== '') {
                $settings->setApiKeyEncrypted($encryptor->encrypt(trim($newApiKey)));
            }
            if (is_string($newPassword) && trim($newPassword) !== '') {
                $settings->setPasswordEncrypted($encryptor->encrypt($newPassword));
            }

            $em->persist($settings);
            $em->flush();

            if ($previousConfig !== null) {
                $netgsm->invalidateToken($previousConfig);
            }

            $this->addFlash('success', 'Netgsm API ayarları kaydedildi.');

            return $this->redirectToRoute('admin_netgsm_settings');
        }

        return $this->render('admin/netgsm/settings.html.twig', [
            'form' => $form,
            'settings' => $settings,
        ]);
    }
}
```

---

## Adım 6: Çok Kiracılı (Multi-Tenant SaaS) Kullanım

SaaS uygulamanızda her firma/tenant kendi Netgsm hesabını kullanıyorsa global decorator yazmanıza bile gerek kalmadan doğrudan ilgili tenant için `AccountConfig` üretip `NetgsmManagerInterface`'e verebilirsiniz:

```php
$tenantConfig = new AccountConfig(
    name: 'tenant_' . $tenant->getId(),
    sandbox: $tenant->isNetgsmSandbox(),
    apiKey: $encryptor->decrypt($tenant->getNetgsmApiKeyEncrypted()),
    defaultSender: $tenant->getNetgsmSender(),
);

// Token önbelleği ve dağıtık kilit her tenant'ın kimlik parmak izine göre otomatik izole edilir!
$netgsm->sms($tenantConfig)->sendText($musteriTel, 'Faturanız oluşturuldu.');
```

---

## Admin Paneli Güvenlik Kontrol Listesi

- **Veritabanında şifreleme:** `apiKey` ve `password` alanlarını SQL'e yazmadan önce mutlaka `sodium_crypto_secretbox` ile şifreleyin.
- **HTML'e şifre basmama:** Form alanlarını `mapped: false` tutun; mevcut değer varsa sadece *"Tanımlı ✓"* rozeti gösterin.
- **Yetkilendirme & CSRF:** Ayar ekranını mutlaka `#[IsGranted('ROLE_ADMIN')]` (veya özel Voter) ve Symfony Form CSRF korumasıyla sınırlandırın.
- **Kayıt sonrası token temizliği:** Kimlik bilgileri değişmeden önce `$previousConfig = $netgsm->getAccountConfig($accountName)` ile mevcut yapılandırmanın anlık kopyasını alın, `$em->flush()` sonrasında `$netgsm->invalidateToken($previousConfig)` çağırarak eski parmak izine ait önbellekteki token'ı temizleyin ve tüm worker'ların anında yeni anahtarla token almasını sağlayın.
- **Başlık listesini otomatik doldurma:** `$netgsm->sms($candidate)->getSenders()->getUsableSenders()` çağrısıyla onaylı gönderici başlıklarını admin panelinde doğrudan `<select>` açılır menüsünde listeleyebilirsiniz.
