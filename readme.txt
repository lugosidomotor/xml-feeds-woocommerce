=== XML Feeds for WooCommerce ===
Contributors: lugosidomotor
Tags: woocommerce, google merchant, facebook catalog, arukereso, xml feed
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.0
WC requires at least: 7.0
WC tested up to: 11.3
Stable tag: 1.4.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Zero-dependency WooCommerce XML feed generator for Google Merchant Center, Meta Catalog (with local WebP-to-JPEG cache), and Árukereső.

== Description ==

**Note:** this plugin was built for the author's own WooCommerce store (a Hungarian furniture shop); category rules, defaults and the Árukereső category mapping are tuned to that catalogue, so test thoroughly before using it elsewhere. For a custom implementation tailored to your store, get in touch via https://lugosidomotor.hu.

**XML Feeds for WooCommerce** replaces bloated feed plugins with a deterministic, zero-dependency static XML generator built on WooCommerce's native Action Scheduler.

### Supported Channels
* **Google Merchant Center** (`uploads/xml-feeds/google.xml`) — RSS 2.0 + `g:` namespace, official Google Product Taxonomy numeric IDs, GS1 Mod-10 GTIN validation + `identifier_exists` fallback, gross regular & sale prices with `sale_price_effective_date`, variation `item_group_id`, physical dimensions (`product_length/width/height/weight`), up to 10 gallery images, and `custom_label_0..3`.
* **Meta / Facebook Catalog** (`uploads/xml-feeds/facebook.xml`) — RSS 2.0 + `g:` namespace with bounded local **WebP → JPEG** caching (`uploads/xml-feeds/jpg/`) and negative `.fail` markers so Meta's crawler receives reliable JPEG images without batch stalls.
* **Google local product inventory** (`uploads/xml-feeds/google-local.xml`, optional) — in-store stock of selected categories for one Google Business Profile store code (`g:id`, `g:store_code`, `g:availability`, `g:quantity`), for free local listings on Search and Maps.
* **Árukereső** (`uploads/xml-feeds/arukereso.xml`, HUF stores) — Native `<products><product>` schema (`identifier`, `manufacturer`, `name`, `category`, `product_url`, `price`, `net_price`, `description`, `image_url`, `image_url_2/3`, `delivery_time`, `delivery_cost=Free`, `ean_code`, optional `ProductNumber`, and `<attributes>`).

### Engineering Guarantees
* **Static XML files** served directly by your web server / CDN (zero PHP or DB load when crawlers fetch feeds).
* **Atomic run locks & snapshotted manifests** — mid-run settings changes cannot corrupt active runs.
* **Per-channel validation & drop guards** — each channel is validated with `XMLReader` (`LIBXML_NONET`), checked against its own `>70%` drop guard, and published independently via atomic `rename()`.
* **DST-safe nightly scheduling** using WordPress's site timezone (`wp_timezone()`), with zero frontend DB overhead.
* **Zero external dependencies & WooCommerce HPOS compatible.**

== Installation ==

1. Download `xml-feeds-woocommerce.zip` from GitHub Releases.
2. Go to **WordPress Admin → Plugins → Add New → Upload Plugin** and upload the ZIP file.
3. Click **Install Now**, then **Activate**.
4. Open **WooCommerce → XML Feeds**, configure your store settings, and click **Save Settings**.
5. Click **Generate Feeds Now** to queue the initial batch run.
6. Copy the generated static XML URLs into Google Merchant Center, Meta Commerce Manager, and Árukereső.

== Changelog ==

= 1.4.0 =
* Optional Google local product inventory feed (`google-local.xml`): in-store stock of selected categories for one Business Profile store code, with quantity buckets, no price (primary feed price applies), own-stock-only variations, and 14 days of explicit `out_of_stock` records for offers that drop out or when the channel is switched off or changed.

= 1.3.0 =
* Default Árukereső categories: `<category>` now uses official Árukereső category paths (from Árukereső's official category tree) derived from the detected product type, e.g. Bútor, lakberendezés > Konyhabútorok, étkezőbútorok > Étkezőszék; Category Mapping still overrides. Setting to keep the shop breadcrumb instead.
* README / readme notice: built for the author's own store; custom implementations via lugosidomotor.hu.

= 1.2.0 =
* New toggles: override every product's brand (Google & Meta), override every product's manufacturer (Árukereső), disable sale prices in every feed.
* Category Mapping table (Google taxonomy ID, Árukereső category, "Never primary") with inheritance.
* Hungarian-aware Google taxonomy matching (compound head nouns, plurals, word-end boundaries, refinement, outdoor branch).
* Per-product error isolation, stalled-run watchdog, lost-lock detection, per-channel stale notices.
* Second daily run, stock-based express detection, custom_label_0 level setting, image-CDN URL unwrapping, uninstall cleanup.

= 1.1.0 =
* Hardened WebP-to-JPEG cache against infinite defer loops (pre-run capability check, negative `.fail` markers, defer cap, Imagick `webp:[0]` + GD pixel guard).
* Per-channel independent `XMLReader` validation, `>70%` drop guards, and atomic publication.
* Atomic SQL `INSERT IGNORE` + CAS run lock, snapshotted run manifests, and Abort/Reset button + skip breakdown in WP Admin.
* Fixed double HTML-entity encoding (`&amp;amp;`), added `sale_price_effective_date`, physical dimensions, opt-in SKU->GTIN / MPN, aligned `custom_label_0..3`, Árukereső `<attributes>` + HUF guard + `<delivery_cost>Free</delivery_cost>`, and overhauled word-boundary Google Taxonomy matching.

= 1.0.0 =
* Initial public release.
