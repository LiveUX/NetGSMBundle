# 12. Admin Panel & Dynamic Database Configuration

Many Symfony applications (e-commerce platforms, CRMs, SaaS portals, agency panels) let administrators manage Netgsm credentials directly from an **Admin Panel** instead of editing `.env` or YAML files over SSH.

`liveux/netgsm-bundle` supports this out of the box via two first-class mechanisms:

1. **`AccountConfigProviderInterface` Decorator (Recommended):** Load settings dynamically from your database (Doctrine ORM / DBAL / Cache). Once decorated, **all 7 API clients, Symfony Notifier (`netgsm://default`), Symfony Messenger, all 9 CLI commands, and the Web Profiler** automatically use your Admin Panel settings without changing any calling code.
2. **Ad-hoc Runtime `AccountConfig` (`$netgsm->sms($candidateConfig)`):** Pass a temporary `AccountConfig` directly into `sms()`, `iys()`, `whatsapp()`, `voiceMessage()`, `fax()`, or `landline()` — ideal for **"Test Connection" before saving** or **multi-tenant SaaS** where each tenant owns a separate Netgsm account.

---

## Step 1: Create the Settings Entity (`src/Entity/NetgsmSettings.php`)

Store sensitive fields (`apiKeyEncrypted`, `passwordEncrypted`) **encrypted at rest**, never in plaintext:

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

    /** Encrypted Netgsm Portal API key (UUID) for SMS v3 & IYS v1 */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $apiKeyEncrypted = null;

    /** Subscriber / API sub-user username (Sandbox, WhatsApp, Voice, Fax, Landline) */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $username = null;

    /** Encrypted API sub-user password */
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

    // ... getters and setters
}
```

---

## Step 2: Encrypt Secrets at Rest (`src/Security/SecretBoxEncryptor.php`)

Use PHP's built-in `ext-sodium` authenticated encryption (`sodium_crypto_secretbox`) backed by a dedicated environment secret (`NETGSM_SETTINGS_ENCRYPTION_KEY`, or a derived key from `APP_SECRET`):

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
            throw new RuntimeException('Corrupted encrypted Netgsm secret payload.');
        }

        $nonce = substr($decoded, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($decoded, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plaintext = sodium_crypto_secretbox_open($cipher, $nonce, $this->key);

        if ($plaintext === false) {
            throw new RuntimeException('Unable to decrypt Netgsm secret payload.');
        }

        return $plaintext;
    }
}
```

---

## Step 3: Decorate `AccountConfigProviderInterface`

Create a decorator that reads from Doctrine (falling back cleanly to static YAML accounts when a DB row doesn't exist yet):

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
            // Fall back to YAML config when no admin panel record exists yet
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

> **Tip:** For high-traffic apps, cache the loaded `NetgsmSettings` row in `cache.app` and delete that cache key inside your Admin Panel controller right after saving!

### Optional: Dynamic Webhook Secret Headers (`WebhookConfigProviderInterface`)

If administrators can also enable/disable webhooks, restrict trusted source IPs, or rotate webhook secret headers (`report_header`, `inbox_header`, `whatsapp_header`, `voice_header`, `iys_header`) from the Admin Panel, decorate `LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface` (and optionally implement `WebhookSecurityConfigProviderInterface` for dynamic `getWebhookTrustedIps()` and `getMaxWebhookPayloadBytes()`):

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

## Step 4: Admin Panel FormType (`src/Form/NetgsmSettingsType.php`)

Never echo existing secrets back into HTML inputs — mark `apiKey` and `password` as `mapped: false` with a **"Leave blank to keep existing"** placeholder:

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
                'label' => 'Sandbox Mode (No real SMS sent or billed)',
                'required' => false,
            ])
            ->add('apiKey', PasswordType::class, [
                'mapped' => false,
                'required' => false,
                'label' => 'Netgsm v3 API Key (UUID)',
                'attr' => ['placeholder' => 'Leave blank to keep existing API key', 'autocomplete' => 'new-password'],
            ])
            ->add('username', TextType::class, [
                'required' => false,
                'label' => 'Subscriber Username (Sandbox / WhatsApp / Voice / Fax)',
            ])
            ->add('password', PasswordType::class, [
                'mapped' => false,
                'required' => false,
                'label' => 'Sub-User Password',
                'attr' => ['placeholder' => 'Leave blank to keep existing password', 'autocomplete' => 'new-password'],
            ])
            ->add('defaultSender', TextType::class, [
                'required' => false,
                'label' => 'Default Approved Sender Header (e.g. MYBRAND)',
            ])
            ->add('defaultEncoding', ChoiceType::class, [
                'label' => 'Default Encoding',
                'choices' => array_combine(
                    array_map(static fn (SmsEncoding $e): string => $e->value, SmsEncoding::cases()),
                    array_map(static fn (SmsEncoding $e): string => $e->value, SmsEncoding::cases()),
                ),
            ])
            ->add('defaultIysFilter', ChoiceType::class, [
                'label' => 'Default IYS Filter',
                'choices' => array_combine(
                    array_map(static fn (IysFilter $f): string => $f->value, IysFilter::cases()),
                    array_map(static fn (IysFilter $f): string => $f->value, IysFilter::cases()),
                ),
            ])
            ->add('iysBrandCode', IntegerType::class, [
                'required' => false,
                'label' => 'IYS Brand Code',
            ])
            ->add('whatsappFrom', TextType::class, [
                'required' => false,
                'label' => 'Default WhatsApp Number (e.g. 90850XXXXXXX)',
            ])
            ->add('enterpriseOtp', CheckboxType::class, [
                'required' => false,
                'label' => 'Enterprise OTP Enabled (x-client: enterprise)',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => NetgsmSettings::class]);
    }
}
```

---

## Step 5: Admin Panel Controller with Save + "Test Connection"

Snapshot the active account config with `$previousConfig = $netgsm->getAccountConfig(...)` before form mutation, call `$netgsm->invalidateToken($previousConfig)` right after persisting new credentials, and pass an ad-hoc `AccountConfig` into `$netgsm->sms($candidate)` to test credentials live (fetches approved sender headers and credit balance without sending any SMS!):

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
#[Route('/admin/settings/netgsm')]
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

        // Snapshot the currently active AccountConfig BEFORE handleRequest() mutates $settings in memory
        $previousConfig = null;
        try {
            $previousConfig = $netgsm->getAccountConfig($settings->getAccountName());
        } catch (NetgsmExceptionInterface) {
            // First-time setup: account does not exist yet
        }

        $form = $this->createForm(NetgsmSettingsType::class, $settings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $newApiKey = $form->get('apiKey')->getData();
            $newPassword = $form->get('password')->getData();

            // Action 1: Live "Test Connection" button before saving!
            // Reuse $settings->getAccountName() so testing unchanged live credentials reuses the cached
            // Bearer token instead of minting a fresh token that would revoke the active live token.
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
                        'Connection OK (%s)! Usable senders: %s | Credit: %s TRY',
                        $candidate->sandbox ? 'SANDBOX' : 'LIVE',
                        $senderNames !== [] ? implode(', ', $senderNames) : 'none',
                        $balance->getCreditAmount() !== null ? number_format($balance->getCreditAmount(), 2) : 'n/a',
                    ));
                } catch (NetgsmExceptionInterface $e) {
                    $this->addFlash('danger', 'Netgsm connection failed: ' . $e->getMessage());
                }

                return $this->render('admin/netgsm/settings.html.twig', ['form' => $form, 'settings' => $settings]);
            }

            // Action 2: Persist updated credentials, then invalidate the previous config's cached token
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

            $this->addFlash('success', 'Netgsm API settings saved.');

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

## Step 6: Multi-Tenant SaaS Pattern (No Global Override Needed)

If every tenant in your SaaS application has its own Netgsm account, simply build an `AccountConfig` from the active tenant entity and pass it directly to `NetgsmManagerInterface`:

```php
$tenantConfig = new AccountConfig(
    name: 'tenant_' . $tenant->getId(),
    sandbox: $tenant->isNetgsmSandbox(),
    apiKey: $encryptor->decrypt($tenant->getNetgsmApiKeyEncrypted()),
    defaultSender: $tenant->getNetgsmSender(),
);

// Token cache and lock keys are automatically isolated per tenant fingerprint!
$netgsm->sms($tenantConfig)->sendText($customerPhone, 'Your invoice is ready.');
```

---

## Admin Panel Security Checklist

- **Encrypt at rest:** Always encrypt `apiKey` and `password` before writing to SQL (`sodium_crypto_secretbox`).
- **Never render secrets into HTML:** Keep password/API key inputs `mapped: false` and show a masked indicator (e.g. `Configured ✓`) rather than pre-filling `value="..."`.
- **RBAC + CSRF:** Always protect settings routes with `#[IsGranted('ROLE_ADMIN')]` (or a dedicated Symfony Voter) and Symfony Form CSRF tokens.
- **Invalidate tokens on save:** Snapshot `$previousConfig = $netgsm->getAccountConfig($accountName)` before mutating/persisting credentials, then call `$netgsm->invalidateToken($previousConfig)` after `$em->flush()` so the previous fingerprint's cached token is purged and workers immediately authenticate with the new key.
- **Auto-sync approved senders:** Use `$netgsm->sms($candidate)->getSenders()->getUsableSenders()` to populate a `<select>` dropdown of verified Netgsm sender headers in your Admin Panel!
