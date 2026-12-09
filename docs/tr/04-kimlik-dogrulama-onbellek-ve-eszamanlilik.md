# 4. Kimlik Doğrulama v3, Önbellek ve Çoklu İşçi Kilitleme

## Netgsm API v3'te Koordineli Token Yönetimi Neden Kritik?

Netgsm Authorization API v3 kurallarına göre:

1. `POST /auth/v3/token/refresh` her çağrıldığında **önceki access token anında geçersiz kılınır**.
2. Her yenileme yanıtı yeni bir `access_token` (genellikle 24 saat / 86.400 saniye geçerli) ve sonraki yenilemelerde kullanılacak güncel `refresh_token` değerini döner.
3. Birden fazla PHP-FPM süreci veya Messenger worker'ı koordinasyon olmadan aynı anda token yenilerse birbirlerinin aktif token'larını geçersiz bırakır.

## `TokenManager` Bunu Nasıl Çözer?

`LiveUX\NetgsmBundle\Auth\TokenManager` kurumsal düzeyde çift kontrollü kilitleme (*double-checked locking*) uygular:

1. **Hızlı Yol:** Önce bellek ve paylaşımlı PSR-6 önbelleğinden (`cache_pool`) token okunur. Süre `token_leeway` marjı (varsayılan 300 sn) içinde değilse ağ isteği atılmadan doğrudan döner.
2. **Dağıtık Kilit:** Token yoksa, süresi dolduysa veya yenileme eşiğine girdiyse `symfony/lock` (`lock_factory`) üzerinden hesap parmak izine özel bloklayıcı kilit alınır.
3. **Kilit İçi Çift Kontrol:** Kilit alındıktan sonra paylaşımlı PSR-6 havuzu yeniden okunur. Biz beklerken başka bir sunucu/işçi token'ı yenilediyse yeni token doğrudan kullanılır ve gereksiz yenileme yapılmaz.
4. **Dönen `refresh_token` Koruması:** Önbellekteki kayıt, dönen güncel `refresh_token` değerini 30 gün boyunca saklarken `access_token` geçerliliğini PHP tarafında kontrol eder.
5. **Tek Seferlik 401 Kurtarma:** SMS API `401 UNAUTHENTICATED` dönerse `NetgsmHttpClient`, `TokenManager::refreshAfterUnauthorized()` aracılığıyla token'ı yeniler ve SMS isteğini otomatik olarak **bir kez** tekrarlar.
6. **Sandbox Yedek Mekanizması:** `username`/`password` ile yapılandırılmış Sandbox hesaplarında `refresh_token` geçersizleşirse otomatik olarak `POST /auth/v3/token` ile yeni oturum alınır.

## Çoklu Sunucu / Worker İçin Önerilen Canlı Yapılandırma

Paylaşımlı bir önbellek (Redis / Memcached / Doctrine DBAL) ve **dağıtık** bir Symfony Lock deposu kullanın (çoklu sunucu kümeleri için Redis / PDO / Memcached; Flock yalnızca tek sunuculu çoklu worker kurulumları için uygundur):

```yaml
# config/packages/cache.yaml
framework:
    cache:
        pools:
            cache.netgsm:
                adapter: cache.adapter.redis
```

```yaml
# config/packages/lock.yaml
framework:
    lock: '%env(REDIS_URL)%'
```

```yaml
# config/packages/liveux_netgsm.yaml
liveux_netgsm:
    cache_pool: cache.netgsm
    lock_factory: lock.default.factory
```

## Önbellekteki Token'ı Manuel Temizleme

Portaldan API anahtarınızı yenilediğinizde önbelleği programatik olarak temizleyebilirsiniz:

```php
$netgsmManager->invalidateToken('default');
```

Ayrıca `api_key`, `username`, `sandbox` veya `auth_base_url` değiştiğinde önbellek parmak izi de otomatik değişir.
