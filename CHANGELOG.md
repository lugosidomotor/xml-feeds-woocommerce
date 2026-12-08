# Changelog

All notable changes to **XML Feeds for WooCommerce** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.0] - 2026-12-08

### Fixed
- **Eliminated infinite WebP defer loop:** Added pre-run Imagick/GD WebP capability & `jpg/` writability check, negative `.fail` cache markers (`<id>-<mtime>-<filesize>.fail`), a hard per-batch defer cap (`10`), `enqueue_batch()` error handling on defer, `wp_raise_memory_limit('image')`, GD pixel-count guard (`25M px`), Imagick `webp:` coder prefix + first-frame `[0]` extraction, and gallery JPEG fallback / configurable failure policy.
- **Per-channel independent validation, drop guards & publication:** Each enabled channel (`google.xml`, `facebook.xml`, `arukereso.xml`) now runs its own `fwrite`/`fclose` checks, `XMLReader` validation + actual XML item counting (hard-failing if `XMLReader` is missing), per-channel `>70%` drop guard (`>= 20` previous items), and independent atomic `rename()` swap so one failing channel never freezes healthy channels.
- **Atomic concurrency lock & run snapshots:** Replaced racy `add_option` locking with SQL `INSERT IGNORE` + conditional CAS stale takeover tied to `run_id`, snapshotted settings/currency/WebP capability into `manifest.json` at run start, re-verified `publish` / non-password / visibility at export time, cleaned up orphaned `runs/*` directories without following symlinks, and fixed `deactivate()` to unschedule all group actions regardless of arguments.
- **Double HTML-entity encoding (`&amp;amp;`) fixed:** Added `xfw_decode_plain()` across category breadcrumbs, brand names, attribute labels/values, and site title before `xfw_xml_safe()`, plus stripped XML 1.0 illegal `U+FFFE`/`U+FFFF` and scrubbed malformed UTF-8 before `/u` regexes.
- **Taxonomy & regex accuracy overhaul:** Rewrote `xfw_match_google_taxonomy_id()` to match product title → leaf category → ancestors using Unicode word-start boundaries (`(?<!\p{L})`), fixing false positives such as *Asztali lámpa*, *Lágy fényű lámpa*, *Bedroom Night Lamp*, *Adjustable Desk Lamp*, *Fürdőszoba tükör*, *Étkező forgószék*, *TV-szekrény*, and furniture accessories/hardware. Hardened express slug token matching against negated slugs (e.g. `raktaron-kivul`) and material attribute regexes.
- **GTIN & SKU safety:** Made WooCommerce SKU-to-GTIN lookup opt-in (`use_sku_as_gtin`, default off, never allowing 8-digit SKUs), rejected all-zero GTINs and restricted `05`/EAN-8 `0`,`2`/GTIN-14 inner prefixes, and fixed unit test cases to use valid Mod-10 checksums on restricted prefixes.
- **Non-HUF Árukereső safety:** Automatically skips `arukereso.xml` with an admin notice when store currency is not `HUF`, and emits `<delivery_cost>Free</delivery_cost>` (`>=` threshold) per Árukereső's official feed specification.
- **Admin & scheduling fixes:** Fixed `as_next_scheduled_action() === true` displaying `1970-01-01`, limited `ensure_nightly_scheduled()` to admin/cron requests (zero frontend DB overhead), prevented duplicate nightly schedules, separated live run counters from last successful publish counters, and added an **Abort / Reset Stuck Run** button, skip-reason breakdown, and 36-hour stale-feed admin notice.

### Added
- `g:sale_price_effective_date` on Google & Meta feeds for scheduled WooCommerce sales.
- `g:product_length`, `g:product_width`, `g:product_height`, and `g:product_weight` (auto-converted to Google-accepted units) on Google feed.
- Opt-in `g:mpn` / Árukereső `<ProductNumber>` and opt-in Google fallback brand.
- Aligned `custom_label_0..3` (`Top Category`, `Price Tier` with `800k+` & EUR/USD tiers, `On Sale / Regular`, `Express Stock / Standard`).
- Árukereső `<attributes>`, cached JPEG image reuse, 3,950-char description, and UPC-A → EAN-13 padding.
- Configurable `onbackorder` (with Google 14-day `availability_date`) and `outofstock` inclusion, plus `?variation_id=` fallback for wildcard ("Any…") variations.
- Rank Math primary category support alongside Yoast SEO.
- Full PHP 8.0–8.4 CI matrix, least-privilege workflow permissions, and automated version-consistency gate.

## [1.0.0] - 2026-12-08

### Added
- Initial public release with Google Merchant Center, Meta/Facebook Catalog (local WebP-to-JPEG cache), and Árukereső XML feed generation, Action Scheduler batching, `XMLReader` validation, DST-safe nightly scheduler, and WP Admin UI.
