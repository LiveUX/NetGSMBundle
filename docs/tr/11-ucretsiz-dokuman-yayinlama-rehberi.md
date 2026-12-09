# 11. Ücretsiz Dokümantasyon Yayınlama Rehberi

`liveux/netgsm-bundle`, kutudan çıktığı anda yayınlanmaya hazır bir **VitePress** dokümantasyon sitesiyle (`docs/.vitepress/config.mts`) gelir:
- Üst menüde **Türkçe (`tr`) / English (`en`)** dil değiştirici
- Harici API anahtarı gerektirmeyen anlık **tam metin arama (`Ctrl+K`)**
- Koyu/Açık tema, PHP/YAML/Bash sözdizimi renklendirme ve tek tıkla kod kopyalama
- **GitHub Pages** için hazır otomatik yayın iş akışı (`.github/workflows/docs.yml`)

## Seçenek 1: GitHub Pages (Önerilen — Sonsuza Kadar Ücretsiz)

Repoyu `https://github.com/LiveUX/NetGSMBundle` adresine gönderdikten sonra:

1. GitHub reposunda **Settings → Pages** menüsünü açın.
2. **Build and deployment → Source** seçeneğini **GitHub Actions** yapın.
3. `main` dalına push yapın (veya **Actions → Deploy Docs** iş akışını manuel çalıştırın).
4. Dokümantasyon siteniz otomatik olarak şu adreste yayına girer:
   `https://liveux.github.io/NetGSMBundle/`

## Seçenek 2: Cloudflare Pages / Netlify / Vercel (Ücretsiz Statik Hosting)

Özel alan adı (örn. `netgsm-docs.liveux.dev`) ve her PR için canlı önizleme isterseniz bu 3 platformda da tamamen ücretsiz yayınlayabilirsiniz:
- **Root directory:** `docs`
- **Build command:** `npm run build`
- **Output directory:** `.vitepress/dist`
- **Ortam değişkeni (kök `/` yayını için zorunlu):** `DOCS_BASE=/`

> `docs/.vitepress/config.mts` GitHub Pages proje URL'si için `DOCS_BASE` değerini varsayılan olarak `/NetGSMBundle/` alır. Cloudflare Pages, Netlify veya Vercel üzerinde kök alan adından yayınlarken CSS/JS dosyalarının 404 vermemesi için mutlaka `DOCS_BASE=/` ortam değişkenini tanımlayın.

## Seçenek 3: Read the Docs (Açık Kaynak İçin Ücretsiz)

Çoklu sürüm (`v1.0` / `latest`) desteği isterseniz https://app.readthedocs.org/ üzerinde proje köküne özel `build.commands` içeren bir `.readthedocs.yaml` dosyası ekleyerek (`cd docs && npm ci && DOCS_BASE=/ npm run build` çıktısını `$READTHEDOCS_OUTPUT/html` klasörüne kopyalayarak) yayınlayabilirsiniz.

## Lokalde Önizleme

```bash
cd docs
npm ci
npm run dev    # http://localhost:5173/NetGSMBundle/ üzerinde anlık önizleme (veya DOCS_BASE=/ npm run dev)
npm run build  # docs/.vitepress/dist altında statik üretim derlemesi
```
