# Channel Specifications, Cron & CDN Caching Guide

This guide documents the exact XML fields emitted by **XML Feeds for WooCommerce v1.4.0**, how the bounded local WebP-to-JPEG cache operates, how to run Action Scheduler via OS cron, and how to configure Cloudflare caching.

---

## 1. Google Merchant Center (`google.xml`)

- **URL:** `https://yourstore.com/wp-content/uploads/xml-feeds/google.xml`
- **Format:** RSS 2.0 with `xmlns:g="http://base.google.com/ns/1.0"`

| Field | Exact Plugin Behavior |
| :--- | :--- |
| `<g:id>` | WooCommerce product or variation ID (`WC_Product::get_id()`) |
| `<g:item_group_id>` | Parent product ID for variations (omitted on simple products) |
| `<g:title>` | Decoded plain-text title (`max 150 chars`, variation attributes appended when not already in title) |
| `<g:description>` | Plain text (`max 4950 chars`). Fallback order: cleaned `(variation desc + parent full desc)` → cleaned short description → title |
| `<g:link>` | Offer permalink (`?variation_id=<id>` appended for wildcard "Any…" variations when WC omits query attributes) |
| `<g:image_link>` | Primary image (`full` size; original format including WebP accepted by Google). Image-CDN rewrites (Optimole, Jetpack Photon) are unwrapped to the origin URL when **Use origin media URLs** is on (default) |
| `<g:additional_image_link>` | Up to 10 gallery images (deduplicated against primary image) |
| `<g:availability>` | `in_stock`, optional `backorder` (with `<g:availability_date>` set to `+14 days` ISO-8601), optional `out_of_stock` |
| `<g:condition>` | `new` |
| `<g:price>` | Gross regular price (`wc_get_price_including_tax`) in ISO format (`122900 HUF`, `129.90 EUR`). With **Disable sale prices** on: the current active price (sale price if on sale) |
| `<g:sale_price>` | Emitted only when on sale AND strictly lower than regular price after currency rounding; never emitted when **Disable sale prices** is on |
| `<g:sale_price_effective_date>` | ISO-8601 range in site timezone, only when the WooCommerce sale has an end date (open-ended sales get no range) |
| `<g:brand>` | **Brand override** value for every product when enabled; otherwise first term from `product_brand`, `pa_marka`, `pa_gyarto`, `pa_brand`, `pwb-brand`, `yith_product_brand`; otherwise Fallback Brand (default on for Google) |
| `<g:gtin>` | Offer-own `global_unique_id('edit')` (plus optional `sku('edit')` GTIN-12/13/14 when opt-in enabled), validated via GS1 Mod-10 rejecting all-zero and restricted prefixes (`2xx`, `02`, `04`, `05`, `98`, `99`, UPC `2/4/5`, EAN-8 `0/2`) |
| `<g:mpn>` | Offer-own SKU (`'edit'` context), emitted only when **Emit SKU as MPN** is enabled |
| `<g:identifier_exists>` | Emits `no` when no valid GTIN is present (and no Brand+MPN pair is present) |
| `<g:google_product_category>` | 1) **Category Mapping** ID of the primary category or its ancestors; 2) Hungarian-aware matcher on product title → leaf category → ancestors (compound head nouns at word end, plurals, refinement of generic matches, outdoor branch); 3) Default ID |
| `<g:product_type>` | Decoded breadcrumb of the primary category (`max 750 chars`). Primary = Yoast / Rank Math primary term, else the deepest category, preferring mapped ones and skipping "Never primary" and express/merchandising categories |
| `<g:color>` / `<g:size>` / `<g:material>` | From variation attributes, then visible fixed (non-variation) parent attributes. Colors: max 3, joined with `/`; option lists ("Választható…", "… vagy …", price groups like "1. kategória") are dropped |
| `<g:product_length/width/height/weight>` | Offer (or parent) physical dimensions & weight, converted to Google-accepted units (`cm`/`in`, `kg`/`g`/`lb`/`oz`) |
| `<g:custom_label_0>` | Primary category name at the configured level (default: second level, e.g. `Ágyak`) |
| `<g:custom_label_1>` | Price tier (`0-50k`, `50k-150k`, `150k-400k`, `400k-800k`, `800k+`, or `Free Shipping Tier` for `>=` threshold; decimal tiers for EUR/USD) |
| `<g:custom_label_2>` | `On Sale` / `Regular` (real WooCommerce state, also when sale prices are disabled) |
| `<g:custom_label_3>` | `Express Stock` / `Standard` per **Express Delivery Detection** mode (category, managed stock > 0, both, either) |

---

## 2. Meta / Facebook Catalog (`facebook.xml`)

- **URL:** `https://yourstore.com/wp-content/uploads/xml-feeds/facebook.xml`
- **Format:** RSS 2.0 (`xmlns:g="http://base.google.com/ns/1.0"`).
- **Channel differences vs Google:**
  - `availability` emits `in stock`, `available for order` (when `onbackorder` is enabled), or `out of stock` (when `outofstock` is enabled).
  - `description` allows up to `9500` chars.
  - `brand` uses the Brand override when enabled, otherwise the brand term, otherwise the non-empty Fallback Brand (required by Meta).
  - Does not emit `g:identifier_exists` or physical dimension tags.
  - **Bounded Local WebP → JPEG Cache (`wp-content/uploads/xml-feeds/jpg/`):**
    - Before a run starts, the plugin verifies PHP Imagick (`queryFormats('WEBP')`) or GD (`WebP Support`) capability and `jpg/` directory writability. If unavailable, conversion is skipped cleanly for the run with an admin warning.
    - Each converted image is cached as `<attachment_id>-<mtime>-<filesize>.jpg` (alpha flattened onto `#FFFFFF`, resized to max `1600px`, validated via `getimagesize()`).
    - Failed conversions write a negative `<attachment_id>-<mtime>-<filesize>.fail` marker so corrupt files never burn retry budgets or trigger infinite defer loops (with a hard cap of `25` new conversions per batch and `10` defers per batch).
    - If a main `.webp` fails conversion, the plugin first attempts to promote a valid gallery JPEG, then follows your configured **On conversion failure** setting (`skip` or `fallback_original`).
    - Stale `.jpg` / `.fail` files untouched for 14 days are pruned only after a successful Facebook publish.

---

## 3. Árukereső (`arukereso.xml`)

- **URL:** `https://yourstore.com/wp-content/uploads/xml-feeds/arukereso.xml`
- **Format:** Native `<products><product>...</product></products>` UTF-8 XML.
- **Currency guard:** Automatically runs only when WooCommerce store currency is `HUF` (skips with an admin warning on non-HUF stores) and always excludes `outofstock` items.

| Tag | Exact Plugin Behavior |
| :--- | :--- |
| `<identifier>` | Product / variation ID |
| `<manufacturer>` | **Manufacturer override** value for every product when enabled; otherwise brand taxonomy term, otherwise the non-empty Fallback Brand |
| `<name>` | Clean product title (`max 150 chars`) |
| `<category>` | 1) **Category Mapping** Árukereső category of the primary category or its ancestors; 2) (default `auto`) the official Árukereső category path for the detected product type, refined by product name (e.g. `Bútor, lakberendezés > Konyhabútorok, étkezőbútorok > Étkezőszék`, `Bútor, lakberendezés > Kárpitozott bútorok > Sarokgarnitúra`, `Otthon és kert > Otthoni kellék > Tükör`); 3) the primary category breadcrumb |
| `<product_url>` | Product / variation permalink |
| `<price>` | Gross current (active) price, rounded integer HUF — never a separate sale price |
| `<net_price>` | Net active price (`wc_get_price_excluding_tax`, rounded integer HUF) |
| `<description>` | Plain-text description (`max 3950 chars`) |
| `<image_url>`, `<image_url_2>`, `<image_url_3>` | Primary + up to 2 gallery images (reuses cached JPEG when WebP conversion is active, falls back to original URL if disabled/failed) |
| `<delivery_time>` | Express max delivery time (e.g. `3 munkanap`) for offers detected as express by the selected mode (express category tokens excluding negated slugs like `raktaron-kivul`, and/or managed stock > 0); Standard delivery time otherwise. Árukereső buckets: ≤14 days shows "max 2 hét", more shows "min 2 hét" |
| `<delivery_cost>` | `Free` when active gross price is `>=` the configured Free Shipping Threshold (per official Árukereső feed specification); omitted otherwise so your partner-portal shipping matrix applies |
| `<ean_code>` | Validated GS1 Mod-10 EAN-8 / EAN-13 (12-digit UPC-A is zero-padded to 13 digits; 14-digit GTIN-14 omitted) |
| `<ProductNumber>` | Offer SKU when **Emit SKU as MPN** is enabled |
| `<attributes><attribute>` | Up to 20 visible product/variation attributes (`<attribute_name>` / `<attribute_value>`) |

---

## 4. Google Local Product Inventory (`google-local.xml`, optional)

- **URL:** `https://yourstore.com/wp-content/uploads/xml-feeds/google-local.xml`
- **Format:** RSS 2.0 with `xmlns:g="http://base.google.com/ns/1.0"`, one `<item>` per offer and store.
- **Purpose:** in-store stock for **one** Google Business Profile store (free local listings, "in stock nearby" on Search and Maps). Off by default.
- **Setup:** Settings → **Google Local Inventory**: switch it on, enter the store code exactly as in the Business Profile (case-sensitive, max 64 characters; Merchant Center → Settings → Business info → Stores) and select the in-store categories (subcategories are included). Then add the feed URL in Merchant Center as a **local product inventory** data source with a daily fetch after the nightly run. The Business Profile must be linked to Merchant Center.

| Field | Exact Plugin Behavior |
| :--- | :--- |
| `<g:id>` | Same ID as the primary Google feed (product or variation ID) |
| `<g:store_code>` | The configured store code |
| `<g:availability>` | `in_stock`; `limited_availability` when managed stock is 1–2; `out_of_stock` for withdrawn offers (see below) |
| `<g:quantity>` | Managed stock quantity (rounded down); `0` on withdrawn offers; omitted when stock is not managed |
| price | Not emitted: Google uses the primary feed's price, so the two cannot disagree |

Rules:
- Only offers that pass every primary-feed check (in stock and purchasable, price, image, published, not hidden) **and** belong to an in-store category are listed. Backorder and out-of-stock offers, managed stock of 0 or less and managed stock with an unknown quantity are never listed. **Variations** are listed only when they manage their own stock: with stock shared by the parent (or unmanaged) every colour/size would claim the same physical piece.
- **Withdrawn offers:** a store/offer pair that was listed before but is not listed now (sold, removed, category or store code changed) is written as `out_of_stock` with `g:quantity` 0 for 14 days after it was last listed, then forgotten. The list of published pairs is kept in the `xfw_local_published` option.
- **Never overstates in-store stock:** an all-sold result is still published (no "previous feed preserved", no `>70%` drop guard). Switching the channel off, leaving it incomplete (no valid store code or no category), changing its store code or categories, or an empty catalogue rewrites the live file with `out_of_stock` records for the recent pairs (an empty feed once they expire). A run whose settings snapshot no longer matches the saved store code/categories does not publish; this is checked again right before the atomic rename. A deleted file (404) would leave Google showing the last fetched stock, so the file is never deleted. Publication and withdrawal are serialised by a short database mutex (`xfw_local_mutex`); a failed withdrawal is logged and shown in the feed table and after saving the settings.
- **To stop for good:** switch the channel off, let Merchant Center fetch the `out_of_stock` records once, then remove the local inventory data source in Merchant Center.
- The products that are not in the local feed keep Merchant Center's "missing local inventory data" note for local surfaces only; online ads and free listings are unaffected.

---

## 5. Category Mapping, Scheduling & Recovery

- **Category Mapping** (WooCommerce → XML Feeds → Category Mapping): per shop category a Google taxonomy ID, an Árukereső category and a **Never primary** flag. Empty subcategories inherit from their parent; placeholders show the inherited or automatically detected ID. The table is snapshotted into each run's manifest. If PHP `max_input_vars` truncates the form, nothing is saved and an error is shown.
- **Second daily run:** optional extra run (e.g. `14:00`) so Árukereső's daily 16:00 download sees same-day prices and stock.
- **Error isolation:** a product that throws is skipped and logged (WooCommerce → Status → Logs, source `xml-feeds-woocommerce`); its ID is listed on the admin page. An uncaught batch error aborts the run cleanly.
- **Watchdog:** a run with no progress for 30 minutes and no queued batch (PHP fatal/timeout) is auto-reset; a run that is only waiting for WP-Cron is left alone.
- **Stale notices are per channel** (36 hours without a successful publish).
- **Uninstall** removes options, scheduled actions and staging files; published XML files and the JPEG cache are kept unless `define( 'XFW_UNINSTALL_DELETE_FILES', true );` is set in `wp-config.php`.

---

## 6. Reliable Nightly Automation (System Cron)

Configure a 5-minute OS cron job on your server so Action Scheduler batches execute reliably overnight even with zero storefront traffic:

```bash
# Preferred (WP-CLI):
*/5 * * * * wp --path=/path/to/wordpress action-scheduler run >/dev/null 2>&1

# Shared hosting without WP-CLI (e.g. Hostinger hPanel):
*/5 * * * * /usr/bin/php /path/to/wordpress/wp-cron.php >/dev/null 2>&1
```

---

## 7. Cloudflare Cache Rule

Add a Cache Rule in **Cloudflare Dashboard → Caching → Cache Rules** so crawlers never receive yesterday's cached XML:

- **Rule name:** `Bypass_XML_Feeds_Cache`
- **Expression:**
  ```text
  (starts_with(http.request.uri.path, "/wp-content/uploads/xml-feeds/") and ends_with(http.request.uri.path, ".xml"))
  ```
- **Action:** `Bypass cache`

*(Leave `/wp-content/uploads/xml-feeds/jpg/` cached at the edge — filenames include `<attachment_id>-<mtime>-<filesize>.jpg` so changed images automatically get a fresh URL.)*
