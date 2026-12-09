# 11. Free Documentation Hosting & Deployment

`liveux/netgsm-bundle` ships with a ready-to-deploy **VitePress** documentation site (`docs/.vitepress/config.mts`) featuring:
- Built-in **English (`en`) & Turkish (`tr`)** language switcher
- Instant **local full-text search** (`Ctrl+K`, zero external API keys)
- Dark/Light theme, syntax highlighting, and one-click code copy buttons
- Pre-configured **GitHub Actions workflow** (`.github/workflows/docs.yml`) for **100% free hosting on GitHub Pages**

## Option 1: GitHub Pages (Recommended — 100% Free Forever)

Once you push this repository to `https://github.com/LiveUX/NetGSMBundle`:

1. Open your GitHub repository → **Settings → Pages**.
2. Under **Build and deployment → Source**, select **GitHub Actions**.
3. Push to `main` (or manually trigger the **Deploy Docs** workflow in the **Actions** tab).
4. Your bilingual documentation site goes live automatically at:
   `https://liveux.github.io/NetGSMBundle/`

## Option 2: Cloudflare Pages / Netlify / Vercel (Free Static Hosting)

All three offer free tiers with custom domains (e.g. `netgsm-docs.liveux.dev`) and instant preview URLs for PRs:
- **Root directory:** `docs`
- **Build command:** `npm run build`
- **Output directory:** `.vitepress/dist`
- **Environment variable (required for root `/` hosting):** `DOCS_BASE=/`

> `docs/.vitepress/config.mts` defaults `DOCS_BASE` to `/NetGSMBundle/` for GitHub Pages project URLs. Always set `DOCS_BASE=/` when deploying to a root domain on Cloudflare Pages, Netlify, or Vercel so CSS/JS assets resolve cleanly.

## Option 3: Read the Docs (Free for Open Source)

If you prefer versioned (`v1.0` / `latest`) multi-branch hosting on https://app.readthedocs.org/, add a `.readthedocs.yaml` file at the repository root using Read the Docs' custom `build.commands` hook (`cd docs && npm ci && DOCS_BASE=/ npm run build` copying `docs/.vitepress/dist` into `$READTHEDOCS_OUTPUT/html`).

## Local Preview

```bash
cd docs
npm ci
npm run dev    # Live reload at http://localhost:5173/NetGSMBundle/ (or DOCS_BASE=/ npm run dev)
npm run build  # Static production build into docs/.vitepress/dist
```
