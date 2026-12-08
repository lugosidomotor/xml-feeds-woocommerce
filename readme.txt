=== XML Feeds for WooCommerce ===
Contributors: lugosidomotor
Tags: woocommerce, google merchant, facebook catalog, arukereso, xml feed
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.0
WC requires at least: 7.0
WC tested up to: 11.3
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight, zero-dependency XML product feed generator for WooCommerce: Google Merchant Center, Meta/Facebook Catalog (with local WebP-to-JPEG cache), and Árukereső.

== Description ==

**XML Feeds for WooCommerce** replaces heavy, bloated feed plugins with a clean, deterministic, zero-dependency static XML generator built directly on WooCommerce's native Action Scheduler.

### Supported Channels
* **Google Merchant Center** (`uploads/xml-feeds/google.xml`) — RSS 2.0 + `g:` namespace, verified official Google Product Taxonomy numeric IDs, GS1 Mod-10 GTIN validation + `identifier_exists` fallback, exact gross regular & sale prices with sale date ranges, parent/variation `item_group_id` grouping, physical dimensions, gallery images, and ROAS `custom_label_0..3`.
* **Meta / Facebook Catalog** (`uploads/xml-feeds/facebook.xml`) — RSS 2.0 + `g:` namespace with automatic local **WebP → JPEG** conversion & caching (`uploads/xml-feeds/jpg/`) so Meta's catalog crawler never rejects `.webp` product images.
* **Árukereső** (`uploads/xml-feeds/arukereso.xml`) — Native `<products><product>` Hungarian price-comparison schema (`identifier`, `manufacturer`, `name`, `category`, `product_url`, `price`, `net_price`, `image_url`, `image_url_2/3`, `description`, `delivery_time`, `delivery_cost`, `ean_code`, `attributes`).

### Engineering Guarantees
* **Static XML files** served directly by your web server / CDN (zero PHP or database load when Google, Meta, or Árukereső crawlers fetch feeds).
* **Idempotent Action Scheduler batching** (50 products/batch) with isolated per-run staging directories (`runs/<run_id>/`) and replaceable batch fragments — retries never duplicate items.
* **Atomic publication + `XMLReader` validation + >70% drop guard** — a half-built or broken run never overwrites your live feed.
* **DST-safe nightly scheduling** using WordPress's configured site timezone (`wp_timezone()`).
* **Zero external dependencies & WooCommerce HPOS compatible.**

== Installation ==

1. Download `xml-feeds-woocommerce.zip` from GitHub Releases.
2. Go to **WordPress Admin → Plugins → Add New → Upload Plugin** and upload the ZIP file.
3. Click **Install Now**, then **Activate**.
4. Open **WooCommerce → XML Feeds**, configure your store settings (default brand, free shipping threshold, delivery times, nightly schedule), and click **Save Settings**.
5. Click **Generate Feeds Now** to queue the initial batch run.
6. Copy the generated static XML URLs into Google Merchant Center, Meta Commerce Manager, and Árukereső.

== Frequently Asked Questions ==

= Why does Meta / Facebook Catalog need WebP-to-JPEG conversion? =
Meta's Catalog crawler officially supports JPEG and PNG product images and frequently rejects `.webp` URLs even when Google Merchant Center accepts them. When enabled, this plugin converts local `.webp` product images once via GD or Imagick (flattening transparency onto white), caches the `.jpg` in `wp-content/uploads/xml-feeds/jpg/`, and reuses it on every subsequent nightly run until the source file changes.

= Will this slow down my storefront or time out on large catalogs? =
No. Feeds are built asynchronously in 50-product batches via WooCommerce Action Scheduler, with WebP conversion capped at 25 new images per batch. Crawlers read pre-built static `.xml` files directly from disk.

= Should I bypass Cloudflare / page cache for the XML directory? =
Yes. Add a Cache Rule bypassing cache for `/wp-content/uploads/xml-feeds/*.xml` (or set a short Edge TTL) so Google, Meta, and Árukereső always fetch the freshly published nightly XML immediately.

== Changelog ==

= 1.0.0 =
* Initial public release with Google Merchant Center, Meta/Facebook Catalog (including bounded local WebP-to-JPEG cache), and Árukereső XML feed generation, Action Scheduler batching, XMLReader validation, drop guard, DST-safe nightly scheduler, and WP Admin UI.
