<p align="center">
  <img src="docs/assets/hero-banner.svg" alt="XML Feeds for WooCommerce" width="100%" />
</p>

<p align="center">
  <a href="https://github.com/lugosidomotor/xml-feeds-woocommerce/releases/latest">
    <img src="https://img.shields.io/github/v/release/lugosidomotor/xml-feeds-woocommerce?style=flat-square&color=38BDF8" alt="Latest Release" />
  </a>
  <a href="https://github.com/lugosidomotor/xml-feeds-woocommerce/actions/workflows/release.yml">
    <img src="https://img.shields.io/github/actions/workflow/status/lugosidomotor/xml-feeds-woocommerce/release.yml?style=flat-square&label=CI" alt="CI Status" />
  </a>
  <img src="https://img.shields.io/badge/PHP-8.0%2B-777BB4?style=flat-square" alt="PHP 8.0+" />
  <img src="https://img.shields.io/badge/WooCommerce-7.0%2B%20%7C%20HPOS-96588A?style=flat-square" alt="WooCommerce HPOS Ready" />
  <a href="LICENSE">
    <img src="https://img.shields.io/badge/License-GPL--2.0--or--later-10B981?style=flat-square" alt="License GPL-2.0-or-later" />
  </a>
</p>

<p align="center">
  <strong>Lightweight, zero-dependency XML product feed generator for WooCommerce.</strong><br/>
  Generates clean static XML feeds for <strong>Google Merchant Center</strong>, <strong>Meta / Facebook Catalog</strong> (with local WebP&#x2192;JPEG cache), and <strong>&#xC1;rukeres&#x151;</strong> using WooCommerce's native Action Scheduler.
</p>

---

## Why This Plugin Exists

Popular all-in-one WooCommerce feed plugins routinely ship tens of megabytes of bloated admin UI, lock essential fields behind annual Pro tiers, leak raw HTML/shortcodes into descriptions, pass `.webp` URLs that Meta Catalog rejects, emit invalid `g:gtin` barcodes that trigger Merchant Center disapprovals, or corrupt live XML files when a PHP batch times out mid-run.

**XML Feeds for WooCommerce** takes a clean, deterministic engineering approach:

- **Three channels from one single-pass batch run** — produces static `google.xml`, `facebook.xml`, and `arukereso.xml` files directly under `wp-content/uploads/xml-feeds/`.
- **Zero external dependencies** — 2 PHP files (`xml-feeds-woocommerce.php` + `includes/helpers.php`), no Composer packages, no third-party SaaS lock-in, no database bloat.
- **Built-in Meta WebP → JPEG cache** — converts local `.webp` product images once via GD/Imagick (alpha-flattened onto `#FFFFFF`), validates pixel output with `getimagesize()`, and caches them in `uploads/xml-feeds/jpg/` with a per-batch cap (`25/batch`) so Meta never rejects `.webp` images and PHP never times out.
- **Crash-proof & idempotent** — runs asynchronously in `50`-product batches via WooCommerce Action Scheduler into an isolated `runs/<run_id>/` staging directory with replaceable numbered fragments (`g_0001.frag`), then validates every XML file via streaming `XMLReader` (`LIBXML_NONET`) and enforces a `>70%` catalog drop guard before atomic `rename()` publication.
- **Verified data quality** — official Google Product Taxonomy numeric IDs (`taxonomy-with-ids.en-US.txt`), strict GS1 Mod-10 GTIN validation (rejects in-store/coupon prefixes, preserves leading zeros, avoids variation-to-parent leakage), and automatic `identifier_exists=no` fallback.
- **DST-safe nightly automation** — reschedules the next nightly run against WordPress's site timezone (`wp_timezone()`) so feeds stay pinned to e.g. `02:30` local time year-round across Daylight Saving Time transitions.
- **WooCommerce HPOS ready** — declares `custom_order_tables` compatibility out of the box.

---

## Quick Installation (1 Minute)

### Prerequisites
- **WordPress 6.0+**, **WooCommerce 7.0+** (includes Action Scheduler), and **PHP 8.0+**.
- PHP `gd` or `imagick` extension with WebP read support (only needed if your Media Library contains `.webp` product images for Meta Catalog).

### Install from Release Artifact
1. Download the latest **`xml-feeds-woocommerce.zip`** from [**GitHub Releases**](https://github.com/lugosidomotor/xml-feeds-woocommerce/releases/latest).
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin**.
3. Upload `xml-feeds-woocommerce.zip`, click **Install Now**, then **Activate**.
4. Open **WooCommerce → XML Feeds**, configure your store settings (Fallback Brand, Free Shipping Threshold, Express Category Slugs, Delivery Times, Nightly Run Time), and click **Save Settings**.
5. Click **Generate Feeds Now** to queue the initial generation run.
6. Copy the static XML URLs into **Google Merchant Center**, **Meta Commerce Manager**, and **Árukereső**:
   - `https://yourstore.com/wp-content/uploads/xml-feeds/google.xml`
   - `https://yourstore.com/wp-content/uploads/xml-feeds/facebook.xml`
   - `https://yourstore.com/wp-content/uploads/xml-feeds/arukereso.xml`

---

## Pipeline Architecture

<p align="center">
  <img src="docs/assets/architecture.svg" alt="Pipeline Architecture Diagram" width="100%" />
</p>

### Why Retries & Crashes Never Corrupt Live Feeds
1. **Isolated Staging (`runs/<run_id>/`)** — Each generation run writes into its own dedicated directory; the live `*.xml` files are untouched until the entire catalog finishes.
2. **Idempotent Batch Fragments** — Batch `#N` writes atomically to `g_000N.frag`, `f_000N.frag`, and `a_000N.frag`. If Action Scheduler retries a batch after a transient timeout, it cleanly overwrites that batch's fragments — zero duplicate `<item>` entries.
3. **Streaming `XMLReader` Validation** — Before publication, each assembled XML candidate is parsed end-to-end with `XMLReader` (`LIBXML_NONET`).
4. **Drop Guard (`>70%`)** — If a sudden catalog hiccup would publish fewer than 30% of the previous live item count, publication is aborted and the previous healthy feeds remain live.
5. **Atomic `rename()` Swap** — Only after passing both validation and drop-guard checks are the new XML files atomically swapped into place.

---

## Supported Channels Overview

| Feature | Google Merchant (`google.xml`) | Meta Catalog (`facebook.xml`) | Árukereső (`arukereso.xml`) |
| :--- | :---: | :---: | :---: |
| Format | RSS 2.0 (`g:` namespace) | RSS 2.0 (`g:` namespace) | `<products><product>` |
| Simple & Variable Products | Yes (`item_group_id`) | Yes (`item_group_id`) | Yes (per offer ID) |
| Gross Regular & Sale Prices | Yes + effective dates | Yes + effective dates | Gross + Net (`net_price`) |
| GS1 Mod-10 GTIN Validation | Yes + `identifier_exists=no` | Yes + `identifier_exists=no` | `<ean_code>` (valid only) |
| Verified Google Taxonomy IDs | Numeric IDs | Numeric IDs | Breadcrumb `<category>` |
| Local WebP → JPEG Cache | Original URLs kept | **Auto JPEG cache** | Auto JPEG cache |
| ROAS Custom Labels (`0..3`) | Category, Tier, Sale, Stock | Category, Tier, Sale, Stock | Delivery time & free shipping |

> See [**docs/CHANNELS.md**](docs/CHANNELS.md) for the complete field-by-field mapping, Hostinger/Linux cron setup, and Cloudflare Cache Rule configuration.

---

## Local Development & CI

The pure transformation helpers live in [`includes/helpers.php`](includes/helpers.php) and are tested independently of WordPress in [`tests/helpers.test.php`](tests/helpers.test.php).

```bash
# 1. Syntax-check PHP files
php -l xml-feeds-woocommerce.php
php -l includes/helpers.php
php -l tests/helpers.test.php

# 2. Run unit test suite (GTIN Mod-10, Google Taxonomy precedence, HTML cleaning, XML safety, pricing)
php tests/helpers.test.php

# 3. Build the installable WordPress plugin ZIP
bash scripts/build-zip.sh
```

Every push and pull request runs this full suite automatically on PHP 8.2 via [`.github/workflows/release.yml`](.github/workflows/release.yml). Pushing a semantic version tag (e.g. `v1.0.0`) automatically publishes a GitHub Release with the ready-to-upload `xml-feeds-woocommerce.zip` artifact.

---

## License

Licensed under the **GNU General Public License v2.0 or later** — see [LICENSE](LICENSE) for details.
