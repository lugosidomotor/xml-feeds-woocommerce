> [!WARNING]
> **Saját webáruházra fejlesztve.** Ezt a plugint a saját WooCommerce webáruházam (magyar bútor-webshop) feedjeihez fejlesztettem. A kategóriaszabályok, az alapértékek és az Árukereső-kategóriák ehhez a katalógushoz igazodnak, ezért más boltban alapos tesztelés nélkül ne használd élesben.
> **Egyedi implementáció:** ha a saját webáruházadra szabott változatra van szükséged, keress bátran a [lugosidomotor.hu](https://lugosidomotor.hu) oldalon keresztül.
>
> **Built for my own store.** This plugin was developed for the feeds of my own WooCommerce store (a Hungarian furniture shop). Category rules, defaults and the Árukereső category mapping are tuned to that catalogue — test thoroughly before using it on another store.
> **Custom implementation:** if you need a version tailored to your shop, feel free to get in touch via [lugosidomotor.hu](https://lugosidomotor.hu).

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
  <img src="https://img.shields.io/badge/PHP-8.0%E2%80%938.4-777BB4?style=flat-square" alt="PHP 8.0-8.4" />
  <img src="https://img.shields.io/badge/WooCommerce-7.0%2B%20%7C%20HPOS-96588A?style=flat-square" alt="WooCommerce HPOS Ready" />
  <a href="LICENSE">
    <img src="https://img.shields.io/badge/License-GPL--2.0--or--later-10B981?style=flat-square" alt="License GPL-2.0-or-later" />
  </a>
</p>

<p align="center">
  <strong>Lightweight, zero-dependency XML product feed generator for WooCommerce.</strong><br/>
  Generates static XML feeds for <strong>Google Merchant Center</strong>, <strong>Meta / Facebook Catalog</strong> (with bounded local WebP&#x2192;JPEG cache), and <strong>&#xC1;rukeres&#x151;</strong> using WooCommerce's native Action Scheduler.
</p>

---

## Why This Plugin Exists

Heavy all-in-one WooCommerce feed plugins often ship bloated admin interfaces, lock core attributes behind annual Pro tiers, leak raw HTML/shortcodes or double-encoded `&amp;amp;` entities into feeds, pass `.webp` URLs that Meta Catalog rejects, or overwrite live XML files when a run fails midway.

**XML Feeds for WooCommerce** takes a clean, deterministic engineering approach:

- **Three channels from one single-pass batch run** — produces static `google.xml`, `facebook.xml`, and `arukereso.xml` files directly under `wp-content/uploads/xml-feeds/`.
- **Zero external dependencies** — 3 PHP files (`xml-feeds-woocommerce.php`, `includes/helpers.php`, `uninstall.php`), no Composer packages, no SaaS lock-in, zero frontend DB overhead.
- **Bounded WebP → JPEG cache** — checks Imagick/GD WebP support upfront, converts local `.webp` attachments once (alpha-flattened onto `#FFFFFF`, validated via `getimagesize()`), caches them as `<attachment_id>-<mtime>-<filesize>.jpg`, and writes `.fail` markers for corrupt files so runs never stall in defer loops.
- **Per-channel safety gates** — runs in `50`-parent batches via Action Scheduler with atomic SQL `INSERT IGNORE` + CAS locking, snapshotted `manifest.json` settings, streaming `XMLReader` validation (`LIBXML_NONET`), per-channel `>70%` drop guards, and independent atomic `rename()` publication so one failing channel never blocks healthy channels.
- **Clean, verified data** — per-category Google taxonomy / Árukereső category mapping with inheritance, a Hungarian-aware taxonomy matcher (compound head nouns, plurals, word-end boundaries), strict GS1 Mod-10 GTIN validation (opt-in SKU lookup), `sale_price_effective_date`, physical dimensions, `custom_label_0..3`, and Árukereső `<attributes>` + `Free` shipping.
- **One-click overrides** — override every product's brand (Google & Meta), every product's manufacturer (Árukereső), or disable sale prices in every feed (price = current price).
- **DST-safe nightly scheduling** — recalculates the next run daily in WordPress's configured site timezone (`wp_timezone()`).
- **WooCommerce HPOS ready** — declares `custom_order_tables` compatibility and `Requires Plugins: woocommerce`.

---

## Quick Installation (1 Minute)

### Prerequisites
- **WordPress 6.0+**, **WooCommerce 7.0+** (includes Action Scheduler), and **PHP 8.0+**.
- PHP extensions **`mbstring`** and **`xmlreader`** (plus **`libxml`**).
- PHP **`imagick`** or **`gd`** with WebP read support (only needed if your Media Library contains `.webp` images and you enable WebP→JPEG caching).

### Install from Release Artifact
1. Download the latest **`xml-feeds-woocommerce.zip`** from [**GitHub Releases**](https://github.com/lugosidomotor/xml-feeds-woocommerce/releases/latest).
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin**.
3. Upload `xml-feeds-woocommerce.zip`, click **Install Now**, then **Activate**.
4. Open **WooCommerce → XML Feeds**, configure your store settings, and click **Save Settings**.
5. Click **Generate Feeds Now** to queue the initial batch run.
6. Copy the static XML URLs into **Google Merchant Center**, **Meta Commerce Manager**, and **Árukereső**:
   - `https://yourstore.com/wp-content/uploads/xml-feeds/google.xml`
   - `https://yourstore.com/wp-content/uploads/xml-feeds/facebook.xml`
   - `https://yourstore.com/wp-content/uploads/xml-feeds/arukereso.xml`

---

## Pipeline Architecture

<p align="center">
  <img src="docs/assets/architecture.svg" alt="Pipeline Architecture Diagram" width="100%" />
</p>

### Reliability Guarantees
1. **Atomic Lock & Snapshotted Manifest (`runs/<run_id>/manifest.json`)** — Acquires an atomic SQL `INSERT IGNORE` + CAS lock tied to `run_id` and freezes settings, currency, and WebP capability for the entire run.
2. **Idempotent Batch Fragments** — Batch `#N` writes atomically to `b000N.g.xml`, `b000N.f.xml`, and `b000N.a.xml` (ordered `ID ASC` snapshot).
3. **Per-Channel `XMLReader` Validation & Counting** — Every assembled channel file is parsed end-to-end with `XMLReader` (`LIBXML_NONET`) and counted directly from emitted XML nodes.
4. **Per-Channel `>70%` Drop Guard** — Protects Google, Meta, and Árukereső independently (`>= 20` previous offers) unless explicitly overridden from WP Admin.
5. **Independent Atomic `rename()` Swap** — Each passing channel swaps atomically into place; any failing channel preserves its previous live XML and logs an admin notice without blocking the others.
6. **Stale-Feed & Recovery Controls** — Per-channel 36-hour stale notices, per-product error isolation (failing product IDs listed), a stalled-run watchdog, lost-lock detection, skip-reason counts, and a one-click **Abort / Reset Stuck Run** control.

---

## Supported Channels Overview

| Feature | Google Merchant (`google.xml`) | Meta Catalog (`facebook.xml`) | Árukereső (`arukereso.xml`) |
| :--- | :---: | :---: | :---: |
| Format | RSS 2.0 (`g:` namespace) | RSS 2.0 (`g:` namespace) | `<products><product>` (HUF) |
| Simple & Variable Products | Yes (`item_group_id`) | Yes (`item_group_id`) | Yes (per offer ID) |
| Regular, Sale & Effective Dates | Yes (or off via toggle) | Yes (or off via toggle) | Current gross + net (`net_price`) |
| GS1 Mod-10 GTIN Validation | Yes + `identifier_exists=no` | Yes | `<ean_code>` (UPC-A padded) |
| Opt-in MPN (`SKU`) | `g:mpn` | `g:mpn` | `<ProductNumber>` |
| Physical Dimensions & Weight | Yes (`cm`/`in`, `kg`/`g`/`lb`/`oz`) | — | Via `<attributes>` |
| Official Google Taxonomy IDs | Mapping + matcher | Mapping + matcher | Árukereső category names (auto from product type, or mapped) |
| Local WebP → JPEG Cache | Original URLs kept | **Auto JPEG cache** | Reuses JPEG cache |
| Custom Labels / Shipping | `custom_label_0..3` | `custom_label_0..3` | `delivery_time` & `Free` |

**Google local product inventory** (`google-local.xml`, optional): in-store stock for one Google Business Profile store. Pick the in-store categories and enter the store code under *Settings → Google Local Inventory*; every in-stock offer of those categories is listed with `g:id`, `g:store_code`, `g:availability` and `g:quantity`. Add the URL in Merchant Center as a local product inventory data source.

> See [**docs/CHANNELS.md**](docs/CHANNELS.md) for the complete field-by-field mapping, OS cron setup (`wp action-scheduler run`), and Cloudflare Cache Rule configuration.

---

## Local Development & CI

The pure transformation helpers live in [`includes/helpers.php`](includes/helpers.php) and are tested independently of WordPress in [`tests/helpers.test.php`](tests/helpers.test.php).

```bash
# 1. Syntax-check PHP files
php -l xml-feeds-woocommerce.php
php -l includes/helpers.php
php -l tests/helpers.test.php

# 2. Run unit test suite (260+ assertions: GTIN Mod-10 + restricted prefixes, Hungarian taxonomy regressions from a real catalogue, shortcodes, CDN URLs, sale/brand/express logic, local inventory stock/withdrawal rules, XML safety, tiers, units)
php tests/helpers.test.php

# 3. Build the installable WordPress plugin ZIP
bash scripts/build-zip.sh
```

Pushes to `main`, pull requests targeting `main`, and `v*` tags automatically run this suite across **PHP 8.0, 8.1, 8.2, 8.3, and 8.4** via [`.github/workflows/release.yml`](.github/workflows/release.yml), verify version consistency across plugin header/constant/`readme.txt`/tag, and publish a GitHub Release with `xml-feeds-woocommerce.zip` on `v*` tags.

---

## License

Licensed under the **GNU General Public License v2.0 or later** — see [LICENSE](LICENSE) for the full license text.
