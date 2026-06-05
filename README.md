# CalcaTools AI SEO Studio

WordPress plugin that runs SEO for [calcatools.com](https://calcatools.com) on autopilot:
monitor Google Search Console + Google Analytics, submit the whole catalogue for
indexing, auto-fix indexing issues, and optimise the live tool pages from real
search-performance signals — with Gemini (key-rotated) for copy and a deterministic
fallback so it keeps working when the free quota is exhausted.

> **v2.0.0 rebuild.** v1 looked complete but its "monitoring" never actually ran:
> it authenticated as a service account with **zero** Search Console access (`sites.list`
> returned `[]`), the dashboard faked a green "Connected" badge by only checking that a
> key file existed, there was no Google Analytics integration, it only ever touched its
> own generated blog posts (never the 543 calculators), and `auto_link_content()` ran an
> unbounded `posts_per_page => -1` over the whole CPT that 502-throttled the host WAF.
> v2 fixes all of that.

## Architecture (`wp-content/plugins/calcatools-ai-seo`)

| File | Responsibility |
|---|---|
| `class-google-auth.php` | Unified credential — OAuth refresh-token (preferred) or service-account — mints tokens for GSC + Indexing + GA4. **Real** connection test (calls `sites.list`). |
| `class-gsc.php` | Search Analytics, URL Inspection, sitemap submit. |
| `class-ga4.php` | GA4 Data API (per-page sessions/engagement) + Admin API property auto-discovery. |
| `class-performance.php` | Ingests GSC+GA4 → local tables; derives striking-distance, CTR gaps, decay, cannibalisation. |
| `class-indexing.php` | Whole-catalogue bulk indexing (Indexing API + IndexNow, quota-aware) + auto-fix-indexing (URL-inspect → resubmit not-indexed, flag genuine blockers). Self-hosts its IndexNow key. |
| `class-optimizer.php` | Optimises the 543 tool pages from GSC signals; writes the exact meta keys the theme reads (`_calca_seo_title`, `tool_seo_description`, `tool_primary_keyword`, `tool_lsi_keywords`, `tool_paa_questions`, `tool_faqs`). |
| `class-strategy.php` | Ranked priority actions, internal-link opportunities, content gaps. |
| `class-content-engine.php` | AI article generation + decay refresh (bounded internal-linking). |
| `class-gemini-api.php` | Round-robin key rotation, 429→cooldown, 403→park (kept from v1). |
| `class-cron.php` | Autopilot pipeline: ingest · bulk-index · auto-fix · optimise · drip-publish · batched decay. |
| `class-admin.php` | Dashboard: Strategy / Performance / Indexing / Optimisation / Content / Settings. |

## Credential setup (the one thing that makes it run)

The autopilot needs a Google credential that **owns** the Search Console property.
Preferred path — an OAuth refresh token for the verified owner, covering GSC +
Indexing + GA4 in one credential. Provide it either way:

1. **Admin UI** — *AI SEO Studio → Settings → Google credential*: paste Client ID,
   Client Secret, Refresh token → *Save & test*.
2. **FTP** — drop `includes/google_oauth.json`:
   ```json
   { "client_id": "…", "client_secret": "…", "refresh_token": "…" }
   ```

GA4: *Settings → Auto-discover property* (or paste the numeric property ID).

Credential JSON files are **never** committed (see `.gitignore`).

## Deploy

This repo is the source of truth. Deploy `wp-content/plugins/calcatools-ai-seo/` to the
live site via FTP (the plugin upgrades its own DB tables + cron schedule on load).
