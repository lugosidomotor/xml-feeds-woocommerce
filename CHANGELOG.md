# Changelog

All notable changes to **XML Feeds for WooCommerce** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.4.0] - 2026-12-28

### Added
- **Google local product inventory feed** (`uploads/xml-feeds/google-local.xml`, off by default): in-store stock for one Google Business Profile store, for free local listings / "in stock nearby" on Google Search and Maps. Settings → **Google Local Inventory**: store code (exactly as in the Business Profile, case-sensitive, max 64 characters) and the in-store categories (subcategories included), e.g. an "available for immediate pickup" category.
  - One `<item>` per in-stock offer of those categories with `g:id` (same ID as the primary Google feed), `g:store_code`, `g:availability` and, when stock is managed, `g:quantity` (1–2 = `limited_availability`, 3+ = `in_stock`, 0 = not listed). No price: the primary feed's price applies, so the two can never disagree.
  - Only offers that pass every primary-feed check (stock, price, image, visibility) are listed, so every local ID exists in the product data.
  - Never overstates in-store stock:
    - variations are listed only when they manage their own stock (shared parent stock or unmanaged variations would multiply one physical piece);
    - managed stock with an unknown quantity is not listed;
    - offers that drop out (sold, removed, category or store code changed, channel switched off or incomplete, empty catalogue) are reported as explicit `out_of_stock` records for 14 days instead of just disappearing (Google documents `out_of_stock`, not what an empty file does);
    - an all-sold result is still published (no "keep the previous file" rule, no `>70%` drop guard);
    - any change to the local settings withdraws the published stock immediately, and a run whose snapshot no longer matches the saved store code/categories does not publish (checked again right before the atomic rename);
    - publication and withdrawal are serialised by a short database mutex, settings and the published-offer list are read straight from the database, and the list write is verified;
    - a failed withdrawal (or an unreadable offer list) is logged and shown instead of being reported as success.
  - The store code is validated as typed (not passed through `sanitize_text_field()`, no silent `maxlength` truncation); codes with control characters, invalid UTF-8 or more than 64 characters are rejected and reported, never altered.
  - Feed table row, per-channel stale notice and a warning when the channel is on but the store code or categories are missing.

## [1.3.0] - 2026-12-10

### Added
- **Default Árukereső categories:** when a shop category has no Árukereső category in Category Mapping, `<category>` is now filled with the official Árukereső category path (Department > Group > Category, generated from Árukereső's official category tree export) for the resolved Google taxonomy ID, refined by product name/breadcrumb — e.g. `Bútor, lakberendezés > Konyhabútorok, étkezőbútorok > Étkezőszék`, `… > Kárpitozott bútorok > Sarokgarnitúra` vs `… > Kanapé`, `Irodatechnika > Irodabútorok és székek > Forgófotel`, `Otthon és kert > Világítástechnika > Fürdőszobai lámpa`, `Építkezés, felújítás > Szaniterek, csaptelepek > Mosdó, kézmosó`. On the reference catalogue this replaces 250 shop breadcrumbs (many ending in model names) with 40 official Árukereső categories; only items without a detected type keep the breadcrumb.
- Setting **Árukereső `<category>` when not set in Category Mapping**: `auto` (default) or the shop breadcrumb. The mapping table shows the automatic value as a placeholder.
- README/readme notice: built for the author's own store; custom implementations via [lugosidomotor.hu](https://lugosidomotor.hu).

## [1.2.0] - 2026-12-10

### Added
- **Brand override toggle:** one value for every product's Google & Meta `g:brand` (ignores brand terms; empty value falls back to Fallback Brand).
- **Manufacturer override toggle:** one value for every product's Árukereső `<manufacturer>`, independent of the brand override.
- **Disable sale prices toggle:** no `g:sale_price` / `g:sale_price_effective_date` in any feed; `g:price` is the current active price (sale or regular). Árukereső always uses the current price. `custom_label_2` keeps the real On Sale / Regular state for segmentation.
- **Category Mapping table** (WooCommerce → XML Feeds): per shop category Google taxonomy ID, Árukereső category text and a "Never primary" flag, inherited by subcategories, snapshotted per run, with `max_input_vars` truncation protection.
- Optional **second daily run** (e.g. 14:00, before Árukereső's 16:00 download).
- **Express detection modes:** express category, managed stock > 0 (per variation), or both / either.
- `custom_label_0` category level setting (default: second level, e.g. "Ágyak" instead of "Bútorok" for everything).
- Image-CDN unwrapping (Optimole, Jetpack Photon) so feeds use stable origin URLs (on by default).
- `uninstall.php`: removes options, scheduled actions and staging files; keeps published XML + JPEG cache unless `XFW_UNINSTALL_DELETE_FILES` is defined.

### Fixed
- **Google taxonomy matching rewritten for Hungarian:** head nouns are matched at the END of compounds with plural suffixes (étkező**szék**, fali**polc**, szalon**kanapé**, mosdó**szekrény**, Lámp**ák**, Ülőgarnitúr**ák**, Tük**rök**), English words need both word boundaries (no more `rug`→"rugós", `table`→"tablet", `tükör`→"tükörfényes"), vanities are matched before sinks, generic matches ("forgószék") can be refined by a specific category ("Forgó étkezőszékek"), "kerti/kültéri" maps furniture to the specific Outdoor Furniture branch only, and more specific IDs are used (5886, 6499, 500064, 2249/2524/6073/4636, 6372, 447, 448, 4195, 6360, 5708, 602, 721, 4452…). On the reference catalogue (2,584 offers) the default "Furniture" fallback dropped from 59 parents to 2 and ~140 clearly wrong IDs were corrected.
- **Primary category selection** skips "never primary" and express/merchandising categories (e.g. "Azonnal elvihető bútorok") and prefers mapped categories; this fixes `product_type`, Árukereső `category`, `custom_label_0` and the Google ID.
- **Per-product error isolation:** one throwing product is skipped and logged (shown in admin with product IDs) instead of stalling the whole run; any uncaught batch error aborts the run cleanly.
- **Stalled-run watchdog:** a run with no progress for 30 minutes and no queued batch is auto-reset (admin warning shown meanwhile).
- **Lock refresh** now detects a lost/stolen lock and stops the run.
- `sale_price_effective_date` no longer invents a +30-day end for open-ended sales (prevented price mismatches after 30 days).
- Variant attributes: "Kárpit kategória" / "1. kategória" no longer becomes `g:material`; custom-attribute `" | "` separators become `/`; option lists (more than 3 colors, "Választható színek", "… vagy …") are dropped; variations now inherit fixed parent attributes such as "Ágy mérete" as `g:size`.
- Stale-feed notice is **per channel** (a blocked Google feed is no longer hidden by a healthy Meta publish); feed table shows per-channel last publish time.
- Abort button now cancels pending batch actions with any arguments; WP-Cron fallback uses `wp_unschedule_hook()`.
- Description cleaner keeps ordinary bracketed text such as "[cm]" / "[2 db]" and strips only real shortcode tags (WordPress, Flatsome, page builders).
- WebP detection also checks the attachment MIME type, not only the URL extension.
- `MAX_DEFERS_PER_RUN` renamed to `MAX_DEFERS_PER_BATCH` (it always was per batch).

### Changed
- `use_fallback_brand_google` now defaults to on for new installs (saved settings are untouched).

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
