# Changelog

All notable changes to **XML Feeds for WooCommerce** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2026-12-08

### Added
- **Multi-channel static XML feed generator** for **Google Merchant Center** (`google.xml`), **Meta / Facebook Catalog** (`facebook.xml`), and **Árukereső** (`arukereso.xml`) written to `wp-content/uploads/xml-feeds/`.
- **Idempotent Action Scheduler batch architecture** (`50` products per batch, isolated per-run staging directory `runs/<run_id>/`, replaceable numbered batch fragments `g_0001.frag` / `f_0001.frag` / `a_0001.frag`) so retries never duplicate XML items.
- **Zero-downtime atomic publication** with streaming `XMLReader` well-formedness validation (`LIBXML_NONET`) and a `>70%` catalog drop guard before swapping live XML files.
- **Local WebP-to-JPEG cache** (`uploads/xml-feeds/jpg/`) for Meta / Facebook Catalog with alpha flattening onto pure white (`#FFFFFF`), `getimagesize()` pixel validation, `EXIF`/`mtime` staleness checks, and a per-batch conversion cap (`25` images/batch) so large catalogs warm safely across runs without PHP timeouts.
- **DST-safe nightly scheduler** anchored to the WordPress site timezone (`wp_timezone()`), recalculating the next run timestamp after every execution rather than drifting across Daylight Saving Time transitions.
- **Verified official Google Product Taxonomy numeric IDs** (26 furniture, lighting, plumbing, and home-decor categories) evaluated in specificity order (e.g. outdoor before chair; sofa bed before bed).
- **Strict GS1 Mod-10 GTIN validator** (`GTIN-8`, `GTIN-12`, `GTIN-13`, `GTIN-14`) rejecting in-store/coupon restricted prefixes, preserving leading zeros, reading variation own values in `'edit'` context (no parent leakage), and automatically falling back to `identifier_exists=no` when no valid barcode is present.
- **WooCommerce HPOS (`custom_order_tables`) compatibility** declaration.
- **WP Admin screen** under **WooCommerce → XML Feeds** with live feed URLs, item counts, last generation timestamps, WebP→JPEG cache diagnostics, settings form, and one-click manual regeneration.
- **Automated CI pipeline** running PHP 8.2 syntax linting (`php -l`), standalone unit tests (`tests/helpers.test.php`), installable ZIP packaging (`scripts/build-zip.sh`), and automated GitHub Releases on `v*` tags.
