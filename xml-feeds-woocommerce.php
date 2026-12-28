<?php
/**
 * Plugin Name: XML Feeds for WooCommerce
 * Plugin URI: https://github.com/lugosidomotor/xml-feeds-woocommerce
 * Description: Lightweight, zero-dependency XML product feed generator for WooCommerce (Google Merchant Center incl. local in-store inventory, Meta/Facebook Catalog with local WebP-to-JPEG cache, and Árukereső).
 * Version: 1.4.0
 * Author: Dömötör Lugosi
 * Author URI: https://github.com/lugosidomotor
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 11.3
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: xml-feeds-woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/helpers.php';

final class XFW_XML_Feeds_Plugin {

	public const VERSION              = '1.4.0';
	public const BATCH_SIZE           = 50;
	public const MAX_WEBP_PER_BATCH   = 25;
	public const MAX_DEFERS_PER_BATCH = 10;
	public const MAX_GD_PIXELS        = 25000000;
	public const LOCK_TTL_SECONDS     = 2700;
	public const STALL_SECONDS        = 1800;
	public const STALE_FEED_SECONDS   = 129600; // 36 hours.
	public const SETTINGS_OPT         = 'xfw_settings';
	public const CATMAP_OPT           = 'xfw_category_map';
	public const STATE_OPT            = 'xfw_run_state';
	public const LOCK_OPT             = 'xfw_run_lock';
	public const HOOK_NIGHTLY         = 'xfw_nightly_start';
	public const HOOK_SECOND          = 'xfw_second_start';
	public const HOOK_BATCH           = 'xfw_run_batch';
	public const AS_GROUP             = 'xml-feeds-woocommerce';
	public const CHANNELS             = array( 'google', 'facebook', 'arukereso', 'google_local' );
	public const LOCAL_PUBLISHED_OPT  = 'xfw_local_published';
	public const LOCAL_MUTEX_OPT      = 'xfw_local_mutex';
	public const LOCAL_RETENTION      = 1209600; // 14 days of explicit out_of_stock records for withdrawn in-store offers.
	public const SKIP_KEYS            = array( 'skipped_stock', 'skipped_price', 'skipped_image', 'skipped_type', 'skipped_fb_webp', 'skipped_error' );

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
		add_action( 'init', array( $this, 'maybe_ensure_nightly_scheduled' ), 25 );
		add_action( self::HOOK_NIGHTLY, array( $this, 'handle_nightly_hook' ) );
		add_action( self::HOOK_SECOND, array( $this, 'handle_second_hook' ) );
		add_action( self::HOOK_BATCH, array( $this, 'process_batch' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ), 60 );
		add_action( 'admin_notices', array( $this, 'render_stale_admin_notice' ) );
		add_action( 'admin_post_xfw_trigger_now', array( $this, 'handle_manual_trigger' ) );
		add_action( 'admin_post_xfw_abort_run', array( $this, 'handle_abort_trigger' ) );
		add_action( 'admin_post_xfw_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_xfw_save_category_map', array( $this, 'handle_save_category_map' ) );
	}

	public function declare_hpos_compatibility(): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}

	public static function activate(): void {
		$plugin = self::instance();
		$plugin->ensure_dirs();
		$plugin->ensure_nightly_scheduled();
	}

	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// Empty hook string unschedules ALL actions in the group regardless of arguments (including [run_id, idx] batches).
			as_unschedule_all_actions( '', array(), self::AS_GROUP );
		}
		// wp_unschedule_hook() removes WP-Cron events regardless of their args.
		wp_unschedule_hook( self::HOOK_NIGHTLY );
		wp_unschedule_hook( self::HOOK_SECOND );
		wp_unschedule_hook( self::HOOK_BATCH );

		$state = get_option( self::STATE_OPT, array() );
		if ( is_array( $state ) && ! empty( $state['running'] ) ) {
			$state['running']    = false;
			$state['updated_at'] = time();
			$state['last_error'] = 'Plugin deactivated while run was in progress.';
			update_option( self::STATE_OPT, $state, false );
		}
		delete_option( self::LOCK_OPT );
	}

	/**
	 * Configurable plugin settings with clean defaults derived from WooCommerce / WordPress.
	 */
	public function get_settings( ?array $saved_override = null ): array {
		$site_name = xfw_decode_plain( (string) get_bloginfo( 'name' ) );
		if ( '' === $site_name ) {
			$site_name = 'Store';
		}
		$defaults = array(
			'enable_google'             => true,
			'enable_facebook'           => true,
			'enable_arukereso'          => true,
			'convert_webp_for_meta'     => true,
			'webp_failure_policy'       => 'skip', // 'skip' | 'fallback_original'
			'include_backorder'         => true,
			'include_outofstock'        => false,
			'use_sku_as_gtin'           => false,
			'emit_sku_as_mpn'           => false,
			'use_fallback_brand_google'    => true,
			'fallback_brand'               => $site_name,
			'override_brand'               => false,
			'brand_override_value'         => '',
			'override_manufacturer'        => false,
			'manufacturer_override_value'  => '',
			'disable_sale_price'           => false,
			'strip_cdn_image_urls'         => true,
			'default_google_cat_id'        => '436',
			'label0_depth'                 => 2,
			'exclude_express_from_primary' => true,
			'arukereso_category_source'    => 'auto', // 'auto' (default Árukereső category from product type) | 'breadcrumb'
			'free_shipping_threshold'      => 800000,
			'express_mode'                 => 'category', // 'category' | 'stock' | 'category_and_stock' | 'category_or_stock'
			'express_slugs'                => 'azonnal,expressz,raktar',
			'express_delivery_time'        => '3 munkanap',
			'standard_delivery_time'       => '15 munkanap',
			'nightly_hour'                 => 2,
			'nightly_minute'               => 30,
			'second_run_enabled'           => false,
			'second_run_hour'              => 14,
			'second_run_minute'            => 0,
			'enable_google_local'          => false,
			'local_store_code'             => '',
			'local_category_ids'           => array(),
		);
		$saved = null !== $saved_override ? $saved_override : get_option( self::SETTINGS_OPT, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$merged = array_merge( $defaults, $saved );
		// Guarantee non-empty fallback brand for Meta & Árukereső required fields.
		$fb_brand = xfw_decode_plain( (string) $merged['fallback_brand'] );
		$merged['fallback_brand'] = '' !== $fb_brand ? $fb_brand : $site_name;
		if ( ! in_array( $merged['webp_failure_policy'], array( 'skip', 'fallback_original' ), true ) ) {
			$merged['webp_failure_policy'] = 'skip';
		}
		if ( ! in_array( $merged['express_mode'], self::express_modes(), true ) ) {
			$merged['express_mode'] = 'category';
		}
		$merged['label0_depth'] = max( 1, min( 4, (int) $merged['label0_depth'] ) );
		if ( ! in_array( $merged['arukereso_category_source'], array( 'auto', 'breadcrumb' ), true ) ) {
			$merged['arukereso_category_source'] = 'auto';
		}
		$merged['enable_google_local'] = ! empty( $merged['enable_google_local'] );
		$merged['local_store_code']    = xfw_sanitize_store_code( $merged['local_store_code'] );
		$merged['local_category_ids']  = xfw_sanitize_id_list( $merged['local_category_ids'] );
		return $merged;
	}

	public static function express_modes(): array {
		return array( 'category', 'stock', 'category_and_stock', 'category_or_stock' );
	}

	/**
	 * Per-category overrides keyed by product_cat term_id:
	 *  g = Google taxonomy ID (digits), a = Árukereső category text, x = never use as primary category.
	 */
	public function get_category_map(): array {
		$raw = get_option( self::CATMAP_OPT, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$map = array();
		foreach ( $raw as $term_id => $row ) {
			$term_id = (int) $term_id;
			if ( $term_id <= 0 || ! is_array( $row ) ) {
				continue;
			}
			$g = (string) preg_replace( '/\D+/', '', (string) ( $row['g'] ?? '' ) );
			$a = xfw_decode_plain( (string) ( $row['a'] ?? '' ), 250 );
			$x = ! empty( $row['x'] );
			if ( '' !== $g || '' !== $a || $x ) {
				$map[ $term_id ] = array( 'g' => $g, 'a' => $a, 'x' => $x );
			}
		}
		return $map;
	}

	public function feed_dir(): string {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . 'xml-feeds';
	}

	public function feed_url(): string {
		$uploads = wp_upload_dir();
		$base    = trailingslashit( $uploads['baseurl'] ) . 'xml-feeds';
		if ( is_ssl() || 0 === strpos( (string) home_url( '/' ), 'https://' ) ) {
			$base = set_url_scheme( $base, 'https' );
		}
		return $base;
	}

	public function webp_conversion_supported(): bool {
		if ( class_exists( 'Imagick' ) ) {
			try {
				$formats = Imagick::queryFormats( 'WEBP' );
				if ( is_array( $formats ) && ! empty( $formats ) ) {
					return true;
				}
			} catch ( Exception $e ) {
				// Fall through to GD check.
			}
		}
		if ( function_exists( 'gd_info' ) && function_exists( 'imagecreatefromwebp' ) && function_exists( 'imagejpeg' ) ) {
			$info = gd_info();
			if ( ! empty( $info['WebP Support'] ) ) {
				return true;
			}
		}
		return false;
	}

	public function ensure_dirs(): bool {
		$base = $this->feed_dir();
		foreach ( array( $base, $base . '/jpg', $base . '/runs' ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			$idx = $dir . '/index.php';
			if ( is_dir( $dir ) && ! file_exists( $idx ) ) {
				@file_put_contents( $idx, "<?php // Silence is golden.\n" );
			}
		}
		return is_dir( $base )
			&& is_writable( $base )
			&& is_dir( $base . '/jpg' )
			&& is_writable( $base . '/jpg' )
			&& is_dir( $base . '/runs' )
			&& is_writable( $base . '/runs' );
	}

	/**
	 * Safely remove a directory without ever following symlinks.
	 */
	private function rmdir_recursive( string $dir ): void {
		if ( is_link( $dir ) ) {
			@unlink( $dir );
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = @scandir( $dir );
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$p = $dir . '/' . $item;
			if ( is_link( $p ) ) {
				@unlink( $p );
			} elseif ( is_dir( $p ) ) {
				$this->rmdir_recursive( $p );
			} else {
				@unlink( $p );
			}
		}
		@rmdir( $dir );
	}

	private function cleanup_orphan_runs( string $active_run_id = '' ): void {
		$runs_dir = $this->feed_dir() . '/runs';
		if ( ! is_dir( $runs_dir ) ) {
			return;
		}
		$cutoff = time() - ( 2 * HOUR_IN_SECONDS );
		$items  = @scandir( $runs_dir );
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item || 'index.php' === $item || $item === $active_run_id ) {
				continue;
			}
			$p = $runs_dir . '/' . $item;
			if ( is_dir( $p ) && ! is_link( $p ) && (int) @filemtime( $p ) < $cutoff ) {
				$this->rmdir_recursive( $p );
			}
		}
	}

	private function write_file_strict( string $path, string $data ): bool {
		$tmp     = $path . '.' . uniqid( 'part', true );
		$written = @file_put_contents( $tmp, $data, LOCK_EX );
		if ( false === $written || strlen( $data ) !== $written ) {
			@unlink( $tmp );
			return false;
		}
		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return false;
		}
		return true;
	}

	private function fwrite_all( $handle, string $data ): bool {
		$len     = strlen( $data );
		$written = 0;
		while ( $written < $len ) {
			$chunk = @fwrite( $handle, substr( $data, $written ) );
			if ( false === $chunk || 0 === $chunk ) {
				return false;
			}
			$written += $chunk;
		}
		return true;
	}

	/**
	 * Stream-parse an XML file via XMLReader (LIBXML_NONET) and count its top-level item/product nodes.
	 * Returns item count (>= 0) on valid XML, or -1 if invalid or XMLReader is unavailable.
	 */
	private function validate_and_count_xml( string $path, string $item_tag ): int {
		if ( ! class_exists( 'XMLReader' ) || ! file_exists( $path ) || (int) filesize( $path ) < 60 ) {
			return -1;
		}
		$prev = libxml_use_internal_errors( true );
		libxml_clear_errors();
		$reader = new XMLReader();
		if ( ! $reader->open( $path, 'UTF-8', LIBXML_NONET ) ) {
			libxml_use_internal_errors( $prev );
			return -1;
		}
		$count = 0;
		while ( @$reader->read() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( XMLReader::ELEMENT === $reader->nodeType && $item_tag === $reader->localName ) {
				$count++;
			}
		}
		$errors = libxml_get_errors();
		$reader->close();
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return empty( $errors ) ? $count : -1;
	}

	/**
	 * Atomic run lock backed by INSERT IGNORE + conditional CAS takeover on stale TTL.
	 */
	private function acquire_lock( string $run_id, int $now ): bool {
		global $wpdb;
		$val = $run_id . '|' . $now;

		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::LOCK_OPT,
				$val
			)
		);
		if ( 1 === (int) $wpdb->rows_affected ) {
			wp_cache_delete( self::LOCK_OPT, 'options' );
			return true;
		}

		// Read raw value directly from DB to inspect stale TTL without stale object-cache interference.
		$existing = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				self::LOCK_OPT
			)
		);
		$parts   = explode( '|', $existing );
		$lock_ts = isset( $parts[1] ) ? (int) $parts[1] : (int) $existing;
		if ( $lock_ts > 0 && ( $now - $lock_ts ) < self::LOCK_TTL_SECONDS ) {
			return false;
		}

		// Atomic compare-and-swap takeover of expired lock.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$val,
				self::LOCK_OPT,
				$existing
			)
		);
		wp_cache_delete( self::LOCK_OPT, 'options' );
		return ( 1 === (int) $updated );
	}

	private function refresh_lock( string $run_id ): bool {
		global $wpdb;
		$now     = time();
		$like    = $wpdb->esc_like( $run_id . '|' ) . '%';
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value LIKE %s",
				$run_id . '|' . $now,
				self::LOCK_OPT,
				$like
			)
		);
		wp_cache_delete( self::LOCK_OPT, 'options' );
		if ( 1 === (int) $updated ) {
			return true;
		}
		// 0 rows can also mean "same value written within the same second": verify ownership directly.
		$current = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				self::LOCK_OPT
			)
		);
		return 0 === strpos( $current, $run_id . '|' );
	}

	private function release_lock( string $run_id ): void {
		global $wpdb;
		$like = $wpdb->esc_like( $run_id . '|' ) . '%';
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
				self::LOCK_OPT,
				$like
			)
		);
		wp_cache_delete( self::LOCK_OPT, 'options' );
	}

	private function is_active_run( string $run_id ): bool {
		$fresh = get_option( self::STATE_OPT, array() );
		return is_array( $fresh ) && ! empty( $fresh['running'] ) && ( $fresh['run_id'] ?? '' ) === $run_id;
	}

	/**
	 * Extract offer-own GTIN in 'edit' context so variations never inherit parent GTIN/SKU.
	 * SKU fallback is opt-in and disallows 8-digit codes to prevent numeric SKU false positives.
	 */
	private function extract_gtin( WC_Product $offer, array $settings ): string {
		if ( method_exists( $offer, 'get_global_unique_id' ) ) {
			$valid = xfw_valid_gtin( $offer->get_global_unique_id( 'edit' ), true );
			if ( '' !== $valid ) {
				return $valid;
			}
		}
		if ( ! empty( $settings['use_sku_as_gtin'] ) ) {
			$valid = xfw_valid_gtin( $offer->get_sku( 'edit' ), false );
			if ( '' !== $valid ) {
				return $valid;
			}
		}
		return '';
	}

	private function extract_brand( WC_Product $parent ): string {
		foreach ( array( 'product_brand', 'pa_marka', 'pa_gyarto', 'pa_brand', 'pwb-brand', 'yith_product_brand' ) as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				$terms = wp_get_post_terms( $parent->get_id(), $tax, array( 'fields' => 'names' ) );
				if ( ! is_wp_error( $terms ) && ! empty( $terms[0] ) ) {
					$brand = xfw_decode_plain( (string) $terms[0], 70 );
					if ( '' !== $brand ) {
						return $brand;
					}
				}
			}
		}
		return '';
	}

	/**
	 * Resolve the primary category path, Google taxonomy ID, Árukereső category and express flag.
	 *
	 * Primary category: Yoast / Rank Math primary term, otherwise the deepest assigned category, preferring
	 * categories that have an explicit mapping. Categories flagged "never primary" in the category mapping
	 * (or below a flagged parent) and, optionally, express/merchandising categories such as
	 * "Azonnal elvihető bútorok" are skipped whenever the product has any other category.
	 *
	 * Google ID: explicit mapping on the primary category or its ancestors (then on other categories),
	 * otherwise the Hungarian-aware regex matcher on product name + breadcrumb, otherwise the default ID.
	 *
	 * Árukereső category: explicit mapping, otherwise (source "auto") the official Árukereső category path derived
	 * from the resolved Google ID + product name, otherwise the primary category breadcrumb.
	 */
	private function category_info( WC_Product $parent, array $settings, array $cat_map ): array {
		$all_cats = wp_get_post_terms( $parent->get_id(), 'product_cat' );
		if ( is_wp_error( $all_cats ) || ! is_array( $all_cats ) ) {
			$all_cats = array();
		}

		$all_slugs        = array();
		$express_keywords = array_filter( array_map( 'trim', explode( ',', strtolower( (string) ( $settings['express_slugs'] ?? '' ) ) ) ) );
		$chains           = array(); // term_id => [leaf_id, parent_id, …, root_id].
		$excluded         = array();
		foreach ( $all_cats as $c ) {
			if ( ! ( $c instanceof WP_Term ) ) {
				continue;
			}
			$all_slugs[]           = strtolower( (string) $c->slug );
			$chains[ $c->term_id ] = array_merge( array( (int) $c->term_id ), array_map( 'intval', get_ancestors( $c->term_id, 'product_cat' ) ) );
			// "Never primary" is inherited: flagging "Bútor kollekciók" also excludes "Bútor kollekciók > Carini".
			$is_flagged = false;
			foreach ( $chains[ $c->term_id ] as $tid ) {
				if ( ! empty( $cat_map[ $tid ]['x'] ) ) {
					$is_flagged = true;
					break;
				}
			}
			$is_merch                = ! empty( $settings['exclude_express_from_primary'] ) && xfw_slug_matches_express( array( (string) $c->slug ), $express_keywords );
			$excluded[ $c->term_id ] = $is_flagged || $is_merch;
		}
		$eligible = array_filter(
			array_keys( $chains ),
			static function ( $tid ) use ( $excluded ): bool {
				return empty( $excluded[ $tid ] );
			}
		);
		if ( empty( $eligible ) ) {
			$eligible = array_keys( $chains ); // Only merchandising categories: still better than nothing.
		}

		$has_mapping = static function ( array $chain ) use ( $cat_map ): bool {
			foreach ( $chain as $tid ) {
				if ( isset( $cat_map[ $tid ] ) && ( '' !== $cat_map[ $tid ]['g'] || '' !== $cat_map[ $tid ]['a'] ) ) {
					return true;
				}
			}
			return false;
		};

		// 1) SEO plugin primary category (Yoast, then Rank Math), when not excluded.
		$primary_id = 0;
		if ( class_exists( 'WPSEO_Primary_Term' ) ) {
			$primary    = new WPSEO_Primary_Term( 'product_cat', $parent->get_id() );
			$primary_id = (int) $primary->get_primary_term();
		}
		if ( $primary_id <= 0 ) {
			$primary_id = (int) get_post_meta( $parent->get_id(), 'rank_math_primary_product_cat', true );
		}
		$chosen_id = 0;
		if ( $primary_id > 0 && in_array( $primary_id, $eligible, true ) ) {
			$chosen_id = $primary_id;
		}

		// 2) Otherwise: mapped categories first, then deepest; ties keep WordPress' (name) order.
		if ( 0 === $chosen_id ) {
			$best_score = null;
			foreach ( $eligible as $tid ) {
				$score = array( $has_mapping( $chains[ $tid ] ) ? 1 : 0, count( $chains[ $tid ] ) );
				if ( null === $best_score || $score > $best_score ) {
					$best_score = $score;
					$chosen_id  = (int) $tid;
				}
			}
		}

		$chosen_chain = $chosen_id > 0 ? $chains[ $chosen_id ] : array();
		$path_names   = array();
		foreach ( array_reverse( $chosen_chain ) as $tid ) {
			$term = get_term( $tid, 'product_cat' );
			if ( $term instanceof WP_Term && ! is_wp_error( $term ) ) {
				$decoded = xfw_decode_plain( $term->name );
				if ( '' !== $decoded ) {
					$path_names[] = $decoded;
				}
			}
		}

		// Mapping lookup order: primary chain (leaf → root), then the other eligible categories, deepest first.
		$lookup = array( $chosen_chain );
		$others = array_values( array_diff( $eligible, array( $chosen_id ) ) );
		usort(
			$others,
			static function ( $x, $y ) use ( $chains ): int {
				return count( $chains[ $y ] ) <=> count( $chains[ $x ] );
			}
		);
		foreach ( $others as $tid ) {
			$lookup[] = $chains[ $tid ];
		}
		$mapped_g = '';
		$mapped_a = '';
		foreach ( $lookup as $chain ) {
			foreach ( $chain as $tid ) {
				if ( '' === $mapped_g && ! empty( $cat_map[ $tid ]['g'] ) ) {
					$mapped_g = (string) $cat_map[ $tid ]['g'];
				}
				if ( '' === $mapped_a && ! empty( $cat_map[ $tid ]['a'] ) ) {
					$mapped_a = (string) $cat_map[ $tid ]['a'];
				}
			}
			if ( '' !== $mapped_g && '' !== $mapped_a ) {
				break;
			}
		}

		$breadcrumb = ! empty( $path_names ) ? xfw_decode_plain( implode( ' > ', $path_names ), 750 ) : 'Products';
		$label_cat  = ! empty( $path_names ) ? xfw_decode_plain( xfw_pick_label_category( $path_names, (int) ( $settings['label0_depth'] ?? 2 ) ), 100 ) : 'Products';
		$default_id = (string) preg_replace( '/\D+/', '', (string) ( $settings['default_google_cat_id'] ?? '436' ) );
		$name_plain = xfw_decode_plain( $parent->get_name() );
		if ( '' !== $mapped_g ) {
			$google_cat_id = $mapped_g;
		} else {
			$google_cat_id = xfw_match_google_taxonomy_id(
				$breadcrumb,
				$name_plain,
				'' !== $default_id ? $default_id : '436'
			);
		}
		$ak_category = $mapped_a;
		if ( '' === $ak_category && 'breadcrumb' !== ( $settings['arukereso_category_source'] ?? 'auto' ) ) {
			$ak_category = xfw_arukereso_default_category( $google_cat_id, $name_plain, $breadcrumb );
		}

		return array(
			'breadcrumb'         => $breadcrumb,
			'label_category'     => $label_cat,
			'google_cat_id'      => $google_cat_id,
			'arukereso_category' => '' !== $ak_category ? $ak_category : $breadcrumb,
			'is_express'         => xfw_slug_matches_express( $all_slugs, $express_keywords ),
			// In-store (local inventory) category: selecting a parent category also covers its subcategories.
			'is_local'           => xfw_chains_match_any( $chains, (array) ( $settings['local_category_ids'] ?? array() ) ),
		);
	}

	/**
	 * Convert a local WebP attachment into a cached JPEG for Meta / Árukereső.
	 * Uses a negative `.fail` marker cache so broken files never burn retry budgets or cause infinite defer loops.
	 */
	private function meta_jpeg_url( int $attachment_id, string $original_url, bool $convert_enabled, bool $allow_defer, int &$convert_budget, array &$stats ): array {
		$is_webp = '' !== $original_url && (
			1 === preg_match( '/\.webp(\?.*)?$/i', $original_url )
			|| ( $attachment_id > 0 && 'image/webp' === get_post_mime_type( $attachment_id ) )
		);
		if ( ! $convert_enabled || ! $is_webp ) {
			return array( 'ok' => true, 'url' => $original_url, 'deferred' => false );
		}
		if ( $attachment_id <= 0 ) {
			$stats['webp_failed']++;
			return array( 'ok' => false, 'url' => '', 'deferred' => false );
		}
		$src_file = get_attached_file( $attachment_id );
		if ( ! $src_file || ! file_exists( $src_file ) ) {
			$stats['webp_failed']++;
			return array( 'ok' => false, 'url' => '', 'deferred' => false );
		}

		$mtime     = (int) @filemtime( $src_file );
		$fsize     = (int) @filesize( $src_file );
		$cache_key = $attachment_id . '-' . $mtime . '-' . $fsize;
		$jpg_name  = $cache_key . '.jpg';
		$jpg_path  = $this->feed_dir() . '/jpg/' . $jpg_name;
		$fail_path = $this->feed_dir() . '/jpg/' . $cache_key . '.fail';
		$jpg_url   = $this->feed_url() . '/jpg/' . $jpg_name;

		// Positive cache hit.
		if ( file_exists( $jpg_path ) ) {
			$info = @getimagesize( $jpg_path );
			if ( is_array( $info ) && isset( $info[2] ) && IMAGETYPE_JPEG === $info[2] ) {
				@touch( $jpg_path );
				return array( 'ok' => true, 'url' => $jpg_url, 'deferred' => false );
			}
			@unlink( $jpg_path );
		}

		// Negative cache hit (prevents infinite defer loops on corrupt/unsupported images).
		if ( file_exists( $fail_path ) ) {
			@touch( $fail_path );
			$stats['webp_failed']++;
			return array( 'ok' => false, 'url' => '', 'deferred' => false );
		}

		if ( $convert_budget <= 0 ) {
			if ( $allow_defer ) {
				return array( 'ok' => false, 'url' => '', 'deferred' => true );
			}
			$stats['webp_failed']++;
			return array( 'ok' => false, 'url' => '', 'deferred' => false );
		}
		$convert_budget--;

		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}

		$tmp_jpg = $jpg_path . '.' . uniqid( 'tmp', true ) . '.jpg';
		$saved   = false;

		if ( class_exists( 'Imagick' ) ) {
			try {
				$formats = Imagick::queryFormats( 'WEBP' );
				if ( is_array( $formats ) && ! empty( $formats ) ) {
					$im = new Imagick();
					if ( defined( 'Imagick::RESOURCETYPE_MEMORY' ) ) {
						$im->setResourceLimit( Imagick::RESOURCETYPE_MEMORY, 128 * 1024 * 1024 );
					}
					// Force webp coder and read only the first frame ([0]) for animated WebP files.
					$im->readImage( 'webp:' . $src_file . '[0]' );
					$im->setImageBackgroundColor( new ImagickPixel( '#ffffff' ) );
					if ( defined( 'Imagick::ALPHACHANNEL_REMOVE' ) ) {
						$im->setImageAlphaChannel( Imagick::ALPHACHANNEL_REMOVE );
					}
					$im = $im->mergeImageLayers( Imagick::LAYERMETHOD_FLATTEN );
					if ( $im->getImageWidth() > 1600 || $im->getImageHeight() > 1600 ) {
						$im->thumbnailImage( 1600, 1600, true );
					}
					$im->setImageFormat( 'jpeg' );
					$im->setImageCompressionQuality( 86 );
					$im->stripImage();
					$saved = (bool) $im->writeImage( $tmp_jpg );
					$im->clear();
					$im->destroy();
				}
			} catch ( Exception $e ) {
				$saved = false;
			}
		}

		if ( ! $saved && function_exists( 'imagecreatefromwebp' ) && function_exists( 'imagejpeg' ) ) {
			$src_info = @getimagesize( $src_file );
			$pixels   = ( is_array( $src_info ) && ! empty( $src_info[0] ) && ! empty( $src_info[1] ) )
				? ( (int) $src_info[0] * (int) $src_info[1] )
				: 0;
			if ( $pixels <= self::MAX_GD_PIXELS ) {
				$src = @imagecreatefromwebp( $src_file );
				if ( $src ) {
					$ow = imagesx( $src );
					$oh = imagesy( $src );
					$nw = $ow;
					$nh = $oh;
					if ( $ow > 1600 || $oh > 1600 ) {
						$ratio = min( 1600 / $ow, 1600 / $oh );
						$nw    = max( 1, (int) round( $ow * $ratio ) );
						$nh    = max( 1, (int) round( $oh * $ratio ) );
					}
					$bg    = imagecreatetruecolor( $nw, $nh );
					$white = imagecolorallocate( $bg, 255, 255, 255 );
					imagefilledrectangle( $bg, 0, 0, $nw, $nh, $white );
					imagecopyresampled( $bg, $src, 0, 0, 0, 0, $nw, $nh, $ow, $oh );
					$saved = (bool) @imagejpeg( $bg, $tmp_jpg, 86 );
					if ( PHP_VERSION_ID < 80500 ) {
						imagedestroy( $src );
						imagedestroy( $bg );
					}
				}
			}
		}

		if ( $saved && file_exists( $tmp_jpg ) ) {
			$info = @getimagesize( $tmp_jpg );
			if ( is_array( $info ) && isset( $info[2] ) && IMAGETYPE_JPEG === $info[2] && @rename( $tmp_jpg, $jpg_path ) ) {
				$stats['webp_converted']++;
				return array( 'ok' => true, 'url' => $jpg_url, 'deferred' => false );
			}
			@unlink( $tmp_jpg );
		}

		@file_put_contents( $fail_path, (string) time() );
		$stats['webp_failed']++;
		return array( 'ok' => false, 'url' => '', 'deferred' => false );
	}

	private function prune_old_jpgs(): void {
		$jdir = $this->feed_dir() . '/jpg';
		if ( ! is_dir( $jdir ) ) {
			return;
		}
		$cutoff = time() - ( 14 * DAY_IN_SECONDS );
		$files  = @scandir( $jdir );
		if ( ! is_array( $files ) ) {
			return;
		}
		foreach ( $files as $f ) {
			if ( ! preg_match( '/\.(jpg|fail)$/i', $f ) ) {
				continue;
			}
			$p = $jdir . '/' . $f;
			if ( ! is_link( $p ) && (int) @filemtime( $p ) < $cutoff ) {
				@unlink( $p );
			}
		}
	}

	private function image_url( int $attachment_id, bool $strip_cdn ): string {
		$url = $attachment_id > 0 ? (string) wp_get_attachment_image_url( $attachment_id, 'full' ) : '';
		return $strip_cdn ? xfw_strip_cdn_image_url( $url ) : $url;
	}

	private function collect_images( WC_Product $offer, WC_Product $parent, bool $strip_cdn ): array {
		$main_id = (int) $offer->get_image_id();
		if ( $main_id <= 0 ) {
			$main_id = (int) $parent->get_image_id();
		}
		$main_url = $this->image_url( $main_id, $strip_cdn );
		if ( '' === $main_url ) {
			return array( 'main_id' => 0, 'main_url' => '', 'gallery' => array() );
		}

		$gallery_ids = (array) $parent->get_gallery_image_ids();
		$gallery     = array();
		$seen        = array( $main_url => true );

		foreach ( $gallery_ids as $gid ) {
			$gid = (int) $gid;
			if ( $gid <= 0 || $gid === $main_id ) {
				continue;
			}
			$gurl = $this->image_url( $gid, $strip_cdn );
			if ( '' !== $gurl && ! isset( $seen[ $gurl ] ) ) {
				$seen[ $gurl ] = true;
				$gallery[]     = array( 'id' => $gid, 'url' => $gurl );
				if ( count( $gallery ) >= 10 ) {
					break;
				}
			}
		}

		return array(
			'main_id'  => $main_id,
			'main_url' => $main_url,
			'gallery'  => $gallery,
		);
	}

	private function extract_variant_attrs( WC_Product $offer, WC_Product $parent ): array {
		$color       = '';
		$size        = '';
		$material    = '';
		$title_parts = array();
		$ak_attrs    = array();
		$is_var      = ( $offer instanceof WC_Product_Variation );

		$color_re = '/(?<!\p{L})(sz[ií]n|color|colour|[aá]rnyalat)/u';
		$size_re  = '/(?<!\p{L})(m[eé]ret|fekv[oő]|size|sz[eé]less[eé]g|hossz|dimenzi)/u';
		$mat_re   = '/(?<!\p{L})(anyag|material|sz[oö]vet|k[aá]rpit|faanyag|v[aá]z|fel[uü]let|l[aá]b anyaga)/u';
		// "Kárpit kategória" (price group) or "Választható színek" (option list) are not product properties.
		$option_label_re = '/(?<!\p{L})(kateg[oó]ri|v[aá]laszthat|opci[oó]|option)/u';

		$attrs = $is_var ? $offer->get_variation_attributes( false ) : array();
		foreach ( $attrs as $key => $val ) {
			$val = trim( (string) $val );
			if ( '' === $val ) {
				continue;
			}
			$tax_name = str_replace( 'attribute_', '', $key );
			$display  = $val;
			if ( taxonomy_exists( $tax_name ) ) {
				$term = get_term_by( 'slug', $val, $tax_name );
				if ( $term instanceof WP_Term ) {
					$display = $term->name;
				}
			}
			$display = xfw_decode_plain( $display );
			if ( '' === $display ) {
				continue;
			}
			$title_parts[] = $display;

			$attr_label = xfw_decode_plain( wc_attribute_label( $tax_name, $parent ) );
			if ( '' !== $attr_label ) {
				$ak_attrs[ $attr_label ] = $display;
			}

			$label_low = mb_strtolower( $tax_name . ' ' . $attr_label, 'UTF-8' );
			$is_color  = ( 1 === preg_match( $color_re, $label_low ) );
			$is_size   = ! $is_color && ( 1 === preg_match( $size_re, $label_low ) );
			$is_mat    = ! $is_color && ! $is_size
				&& 1 !== preg_match( '/(?<!\p{L})kateg[oó]ri/u', $label_low )
				&& ( 1 === preg_match( $mat_re, $label_low ) );

			if ( '' === $color && $is_color ) {
				$color = xfw_format_feed_color( $display );
			} elseif ( '' === $size && $is_size ) {
				$size = xfw_format_feed_attr_value( $display );
			} elseif ( '' === $material && $is_mat ) {
				$material = xfw_format_feed_attr_value( $display );
			}
		}

		// Visible fixed (non-variation) attributes: Árukereső <attributes> + color/size/material fallback.
		// For variations the parent's variation attributes hold the full option list ("a | b | c"), so skip them.
		foreach ( $parent->get_attributes() as $attr ) {
			if ( ! ( $attr instanceof WC_Product_Attribute ) || ! $attr->get_visible() ) {
				continue;
			}
			if ( $is_var && $attr->get_variation() ) {
				continue;
			}
			$attr_label = xfw_decode_plain( wc_attribute_label( $attr->get_name(), $parent ) );
			$val        = xfw_decode_plain( wp_strip_all_tags( (string) $parent->get_attribute( $attr->get_name() ) ) );
			if ( '' === $val || mb_strlen( $val, 'UTF-8' ) > 120 ) {
				continue;
			}
			if ( '' !== $attr_label && ! isset( $ak_attrs[ $attr_label ] ) ) {
				$ak_attrs[ $attr_label ] = $val;
			}

			$name_low = mb_strtolower( $attr->get_name() . ' ' . $attr_label, 'UTF-8' );
			if ( 1 === preg_match( $option_label_re, $name_low ) ) {
				continue;
			}
			$is_color = ( 1 === preg_match( $color_re, $name_low ) );
			$is_size  = ! $is_color && ( 1 === preg_match( '/(?<!\p{L})(m[eé]ret|fekv[oő]|size)/u', $name_low ) );
			$is_mat   = ! $is_color && ! $is_size && ( 1 === preg_match( '/(?<!\p{L})(anyag|material|k[aá]rpit|sz[oö]vet)/u', $name_low ) );

			if ( '' === $color && $is_color ) {
				$color = xfw_format_feed_color( $val );
			} elseif ( '' === $size && $is_size ) {
				$size = xfw_format_feed_attr_value( $val );
			} elseif ( '' === $material && $is_mat ) {
				$material = xfw_format_feed_attr_value( $val );
			}
		}

		return array(
			'title_suffix' => implode( ' – ', array_unique( $title_parts ) ),
			'color'        => mb_substr( $color, 0, 100, 'UTF-8' ),
			'size'         => mb_substr( $size, 0, 100, 'UTF-8' ),
			'material'     => mb_substr( $material, 0, 100, 'UTF-8' ),
			'ak_attrs'     => array_slice( $ak_attrs, 0, 20, true ),
		);
	}

	private function extract_sale_effective_date( WC_Product $offer ): string {
		$from = method_exists( $offer, 'get_date_on_sale_from' ) ? $offer->get_date_on_sale_from() : null;
		$to   = method_exists( $offer, 'get_date_on_sale_to' ) ? $offer->get_date_on_sale_to() : null;
		$tz   = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		try {
			return xfw_sale_effective_range(
				( $from instanceof WC_DateTime ) ? $from->getTimestamp() : 0,
				( $to instanceof WC_DateTime ) ? $to->getTimestamp() : 0,
				$tz
			);
		} catch ( Exception $e ) {
			return '';
		}
	}

	private function extract_dimensions( WC_Product $offer, WC_Product $parent ): array {
		$dim_unit = (string) get_option( 'woocommerce_dimension_unit', 'cm' );
		$wt_unit  = (string) get_option( 'woocommerce_weight_unit', 'kg' );

		$len = '' !== (string) $offer->get_length() ? $offer->get_length() : $parent->get_length();
		$wid = '' !== (string) $offer->get_width() ? $offer->get_width() : $parent->get_width();
		$hei = '' !== (string) $offer->get_height() ? $offer->get_height() : $parent->get_height();
		$wgt = '' !== (string) $offer->get_weight() ? $offer->get_weight() : $parent->get_weight();

		return array(
			'length' => xfw_convert_dimension_cm( $len, $dim_unit ),
			'width'  => xfw_convert_dimension_cm( $wid, $dim_unit ),
			'height' => xfw_convert_dimension_cm( $hei, $dim_unit ),
			'weight' => xfw_convert_weight_kg( $wgt, $wt_unit ),
		);
	}

	private function build_offer_xml(
		WC_Product $offer,
		WC_Product $parent,
		array $cat_info,
		string $brand_real,
		string $parent_desc_raw,
		array $settings,
		string $currency,
		bool $webp_capable,
		bool $allow_defer,
		int &$webp_budget,
		array &$stats
	): array {
		$stock_status = (string) $offer->get_stock_status();
		$include_bo   = ! empty( $settings['include_backorder'] );
		$include_oos  = ! empty( $settings['include_outofstock'] );

		if ( 'instock' === $stock_status ) {
			if ( ! $offer->is_purchasable() ) {
				$stats['skipped_stock']++;
				return array( 'status' => 'skip' );
			}
			$g_avail = 'in_stock';
			$f_avail = 'in stock';
		} elseif ( 'onbackorder' === $stock_status && $include_bo && $offer->is_purchasable() ) {
			$g_avail = 'backorder';
			$f_avail = 'available for order';
		} elseif ( 'outofstock' === $stock_status && $include_oos ) {
			$g_avail = 'out_of_stock';
			$f_avail = 'out of stock';
		} else {
			$stats['skipped_stock']++;
			return array( 'status' => 'skip' );
		}

		$active_raw  = $offer->get_price();
		$regular_raw = $offer->get_regular_price();
		if ( '' === $active_raw || ! is_numeric( $active_raw ) || (float) $active_raw <= 0 ) {
			$stats['skipped_price']++;
			return array( 'status' => 'skip' );
		}

		$active_gross = function_exists( 'wc_get_price_including_tax' )
			? (float) wc_get_price_including_tax( $offer, array( 'price' => (float) $active_raw ) )
			: (float) $active_raw;

		$regular_base  = ( '' !== $regular_raw && is_numeric( $regular_raw ) && (float) $regular_raw > 0 ) ? (float) $regular_raw : (float) $active_raw;
		$regular_gross = function_exists( 'wc_get_price_including_tax' )
			? (float) wc_get_price_including_tax( $offer, array( 'price' => $regular_base ) )
			: $regular_base;

		$net_exact = function_exists( 'wc_get_price_excluding_tax' )
			? (float) wc_get_price_excluding_tax( $offer, array( 'price' => (float) $active_raw ) )
			: $active_gross;

		if ( $active_gross <= 0 ) {
			$stats['skipped_price']++;
			return array( 'status' => 'skip' );
		}

		// "Disable sale prices" setting: no g:sale_price anywhere, g:price = current active price.
		$is_on_sale     = $offer->is_on_sale();
		$prices         = xfw_resolve_sale_prices( $regular_gross, $active_gross, $is_on_sale, ! empty( $settings['disable_sale_price'] ), $currency );
		$has_sale       = $prices['has_sale'];
		$price_reg_iso  = $prices['price'];
		$price_sale_iso = $prices['sale'];
		$sale_eff_date  = $has_sale ? $this->extract_sale_effective_date( $offer ) : '';

		$imgs = $this->collect_images( $offer, $parent, ! empty( $settings['strip_cdn_image_urls'] ) );
		if ( '' === $imgs['main_url'] ) {
			$stats['skipped_image']++;
			return array( 'status' => 'skip' );
		}

		$is_var = ( $offer instanceof WC_Product_Variation );
		$link   = (string) $offer->get_permalink();
		if ( '' === $link ) {
			$stats['skipped_type']++;
			return array( 'status' => 'skip' );
		}
		// Keep "Any ..." wildcard variations routable instead of dropping them when WC omits query attributes.
		if ( $is_var && false === strpos( $link, '?' ) ) {
			$link = add_query_arg( 'variation_id', $offer->get_id(), $link );
		}

		// Resolve cached JPEG URLs once when WebP conversion is active (used by Meta and Árukereső).
		$convert_on   = $webp_capable && ! empty( $settings['convert_webp_for_meta'] );
		$need_jpg     = $convert_on && ( ! empty( $settings['enable_facebook'] ) || ! empty( $settings['enable_arukereso'] ) );
		$fb_main      = array( 'ok' => true, 'url' => $imgs['main_url'], 'deferred' => false );
		$fb_gallery   = array();

		if ( $need_jpg ) {
			$fb_main = $this->meta_jpeg_url( $imgs['main_id'], $imgs['main_url'], true, $allow_defer, $webp_budget, $stats );
			if ( ! empty( $fb_main['deferred'] ) ) {
				return array( 'status' => 'defer' );
			}
			foreach ( $imgs['gallery'] as $gal ) {
				$gr = $this->meta_jpeg_url( $gal['id'], $gal['url'], true, $allow_defer, $webp_budget, $stats );
				if ( ! empty( $gr['deferred'] ) ) {
					return array( 'status' => 'defer' );
				}
				if ( $gr['ok'] && '' !== $gr['url'] ) {
					$fb_gallery[] = $gr['url'];
				}
			}
			// If main WebP failed, try promoting first valid non-WebP/converted gallery image, or honor failure policy.
			if ( ! $fb_main['ok'] || '' === $fb_main['url'] ) {
				if ( ! empty( $fb_gallery[0] ) ) {
					$fb_main = array( 'ok' => true, 'url' => array_shift( $fb_gallery ), 'deferred' => false );
				} elseif ( 'fallback_original' === ( $settings['webp_failure_policy'] ?? 'skip' ) ) {
					$fb_main = array( 'ok' => true, 'url' => $imgs['main_url'], 'deferred' => false );
				} else {
					$stats['skipped_fb_webp']++;
				}
			}
		} else {
			foreach ( $imgs['gallery'] as $gal ) {
				$fb_gallery[] = $gal['url'];
			}
		}

		$offer_id = (string) $offer->get_id();
		$group_id = $is_var ? (string) $parent->get_id() : '';
		$vattrs   = $this->extract_variant_attrs( $offer, $parent );
		$dims     = $this->extract_dimensions( $offer, $parent );

		$base_title = xfw_decode_plain( wp_strip_all_tags( $parent->get_name() ) );
		$title      = $base_title;
		if ( $is_var && '' !== $vattrs['title_suffix'] && false === mb_stripos( $base_title, $vattrs['title_suffix'], 0, 'UTF-8' ) ) {
			$title .= ' – ' . $vattrs['title_suffix'];
		}
		$title = xfw_clean_text( $title, 150 );
		if ( '' === $title ) {
			$title = 'Product #' . $offer_id;
		}

		$raw_desc = '';
		if ( $is_var ) {
			$vdesc = trim( (string) $offer->get_description() );
			if ( '' !== $vdesc ) {
				$raw_desc = $vdesc . ' ';
			}
		}
		$raw_desc .= $parent_desc_raw;

		// Run clean_text BEFORE checking emptiness so shortcode-only descriptions properly trigger fallbacks.
		$clean_base_desc = xfw_clean_text( $raw_desc, 0 );
		if ( '' === $clean_base_desc ) {
			$clean_base_desc = xfw_clean_text( (string) $parent->get_short_description(), 0 );
		}
		if ( '' === $clean_base_desc ) {
			$clean_base_desc = $title;
		}

		$desc_google = xfw_clean_text( $clean_base_desc, 4950 );
		$desc_fb     = xfw_clean_text( $clean_base_desc, 9500 );
		$desc_ak     = xfw_clean_text( $clean_base_desc, 3950 );

		$gtin   = $this->extract_gtin( $offer, $settings );
		$mpn    = ! empty( $settings['emit_sku_as_mpn'] ) ? xfw_decode_plain( (string) $offer->get_sku( 'edit' ), 70 ) : '';
		$brands = xfw_resolve_brand_fields( $brand_real, $settings );

		$free_threshold = max( 0, (float) ( $settings['free_shipping_threshold'] ?? 0 ) );
		$pay_int        = (int) round( $active_gross );
		$net_int        = (int) round( $net_exact );
		$price_tier     = xfw_price_tier_label( $active_gross, $free_threshold, $currency );
		$is_express     = xfw_resolve_express(
			(string) ( $settings['express_mode'] ?? 'category' ),
			! empty( $cat_info['is_express'] ),
			(bool) $offer->managing_stock(),
			$offer->get_stock_quantity()
		);
		$stock_label    = $is_express ? 'Express Stock' : 'Standard';
		// Segmentation label reflects the real WooCommerce sale state even when sale prices are not emitted.
		$sale_label     = ( $has_sale || ( $is_on_sale && ! empty( $settings['disable_sale_price'] ) ) ) ? 'On Sale' : 'Regular';
		$top_cat_label  = $cat_info['label_category'];

		// Google backorder availability_date (+14 days in site timezone).
		$bo_date_iso = '';
		if ( 'backorder' === $g_avail ) {
			$tz          = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			$bo_date_iso = ( new DateTimeImmutable( '+14 days', $tz ) )->format( 'Y-m-d\TH:i:sP' );
		}

		// 1) Google Merchant Center XML item.
		$g = '';
		if ( ! empty( $settings['enable_google'] ) ) {
			$g_brand = $brands['google'];

			$g  = "    <item>\n";
			$g .= '      <g:id>' . xfw_xml_safe( $offer_id ) . "</g:id>\n";
			if ( '' !== $group_id ) {
				$g .= '      <g:item_group_id>' . xfw_xml_safe( $group_id ) . "</g:item_group_id>\n";
			}
			$g .= '      <g:title>' . xfw_xml_safe( $title ) . "</g:title>\n";
			$g .= '      <g:description>' . xfw_xml_safe( $desc_google ) . "</g:description>\n";
			$g .= '      <g:link>' . xfw_xml_safe( $link ) . "</g:link>\n";
			$g .= '      <g:image_link>' . xfw_xml_safe( $imgs['main_url'] ) . "</g:image_link>\n";
			foreach ( $imgs['gallery'] as $gal ) {
				$g .= '      <g:additional_image_link>' . xfw_xml_safe( $gal['url'] ) . "</g:additional_image_link>\n";
			}
			$g .= '      <g:availability>' . $g_avail . "</g:availability>\n";
			if ( '' !== $bo_date_iso ) {
				$g .= '      <g:availability_date>' . xfw_xml_safe( $bo_date_iso ) . "</g:availability_date>\n";
			}
			$g .= "      <g:condition>new</g:condition>\n";
			$g .= '      <g:price>' . xfw_xml_safe( $price_reg_iso ) . "</g:price>\n";
			if ( $has_sale ) {
				$g .= '      <g:sale_price>' . xfw_xml_safe( $price_sale_iso ) . "</g:sale_price>\n";
				if ( '' !== $sale_eff_date ) {
					$g .= '      <g:sale_price_effective_date>' . xfw_xml_safe( $sale_eff_date ) . "</g:sale_price_effective_date>\n";
				}
			}
			$g .= '      <g:google_product_category>' . xfw_xml_safe( $cat_info['google_cat_id'] ) . "</g:google_product_category>\n";
			$g .= '      <g:product_type>' . xfw_xml_safe( $cat_info['breadcrumb'] ) . "</g:product_type>\n";
			if ( '' !== $g_brand ) {
				$g .= '      <g:brand>' . xfw_xml_safe( $g_brand ) . "</g:brand>\n";
			}
			if ( '' !== $gtin ) {
				$g .= '      <g:gtin>' . xfw_xml_safe( $gtin ) . "</g:gtin>\n";
			}
			if ( '' !== $mpn ) {
				$g .= '      <g:mpn>' . xfw_xml_safe( $mpn ) . "</g:mpn>\n";
			}
			if ( '' === $gtin && ( '' === $mpn || '' === $g_brand ) ) {
				$g .= "      <g:identifier_exists>no</g:identifier_exists>\n";
			}
			if ( '' !== $vattrs['color'] ) {
				$g .= '      <g:color>' . xfw_xml_safe( $vattrs['color'] ) . "</g:color>\n";
			}
			if ( '' !== $vattrs['size'] ) {
				$g .= '      <g:size>' . xfw_xml_safe( $vattrs['size'] ) . "</g:size>\n";
			}
			if ( '' !== $vattrs['material'] ) {
				$g .= '      <g:material>' . xfw_xml_safe( $vattrs['material'] ) . "</g:material>\n";
			}
			if ( '' !== $dims['length'] ) {
				$g .= '      <g:product_length>' . xfw_xml_safe( $dims['length'] ) . "</g:product_length>\n";
			}
			if ( '' !== $dims['width'] ) {
				$g .= '      <g:product_width>' . xfw_xml_safe( $dims['width'] ) . "</g:product_width>\n";
			}
			if ( '' !== $dims['height'] ) {
				$g .= '      <g:product_height>' . xfw_xml_safe( $dims['height'] ) . "</g:product_height>\n";
			}
			if ( '' !== $dims['weight'] ) {
				$g .= '      <g:product_weight>' . xfw_xml_safe( $dims['weight'] ) . "</g:product_weight>\n";
			}
			$g .= '      <g:custom_label_0>' . xfw_xml_safe( $top_cat_label ) . "</g:custom_label_0>\n";
			$g .= '      <g:custom_label_1>' . xfw_xml_safe( $price_tier ) . "</g:custom_label_1>\n";
			$g .= '      <g:custom_label_2>' . xfw_xml_safe( $sale_label ) . "</g:custom_label_2>\n";
			$g .= '      <g:custom_label_3>' . xfw_xml_safe( $stock_label ) . "</g:custom_label_3>\n";
			$g .= "    </item>\n";
		}

		// 2) Meta / Facebook Catalog XML item.
		$f = '';
		if ( ! empty( $settings['enable_facebook'] ) && $fb_main['ok'] && '' !== $fb_main['url'] ) {
			$f  = "    <item>\n";
			$f .= '      <g:id>' . xfw_xml_safe( $offer_id ) . "</g:id>\n";
			if ( '' !== $group_id ) {
				$f .= '      <g:item_group_id>' . xfw_xml_safe( $group_id ) . "</g:item_group_id>\n";
			}
			$f .= '      <g:title>' . xfw_xml_safe( $title ) . "</g:title>\n";
			$f .= '      <g:description>' . xfw_xml_safe( $desc_fb ) . "</g:description>\n";
			$f .= '      <g:link>' . xfw_xml_safe( $link ) . "</g:link>\n";
			$f .= '      <g:image_link>' . xfw_xml_safe( $fb_main['url'] ) . "</g:image_link>\n";
			foreach ( $fb_gallery as $gurl ) {
				$f .= '      <g:additional_image_link>' . xfw_xml_safe( $gurl ) . "</g:additional_image_link>\n";
			}
			$f .= '      <g:availability>' . $f_avail . "</g:availability>\n";
			$f .= "      <g:condition>new</g:condition>\n";
			$f .= '      <g:price>' . xfw_xml_safe( $price_reg_iso ) . "</g:price>\n";
			if ( $has_sale ) {
				$f .= '      <g:sale_price>' . xfw_xml_safe( $price_sale_iso ) . "</g:sale_price>\n";
				if ( '' !== $sale_eff_date ) {
					$f .= '      <g:sale_price_effective_date>' . xfw_xml_safe( $sale_eff_date ) . "</g:sale_price_effective_date>\n";
				}
			}
			$f .= '      <g:brand>' . xfw_xml_safe( $brands['meta'] ) . "</g:brand>\n";
			if ( '' !== $gtin ) {
				$f .= '      <g:gtin>' . xfw_xml_safe( $gtin ) . "</g:gtin>\n";
			}
			if ( '' !== $mpn ) {
				$f .= '      <g:mpn>' . xfw_xml_safe( $mpn ) . "</g:mpn>\n";
			}
			$f .= '      <g:google_product_category>' . xfw_xml_safe( $cat_info['google_cat_id'] ) . "</g:google_product_category>\n";
			$f .= '      <g:product_type>' . xfw_xml_safe( $cat_info['breadcrumb'] ) . "</g:product_type>\n";
			if ( '' !== $vattrs['color'] ) {
				$f .= '      <g:color>' . xfw_xml_safe( $vattrs['color'] ) . "</g:color>\n";
			}
			if ( '' !== $vattrs['size'] ) {
				$f .= '      <g:size>' . xfw_xml_safe( $vattrs['size'] ) . "</g:size>\n";
			}
			if ( '' !== $vattrs['material'] ) {
				$f .= '      <g:material>' . xfw_xml_safe( $vattrs['material'] ) . "</g:material>\n";
			}
			$f .= '      <g:custom_label_0>' . xfw_xml_safe( $top_cat_label ) . "</g:custom_label_0>\n";
			$f .= '      <g:custom_label_1>' . xfw_xml_safe( $price_tier ) . "</g:custom_label_1>\n";
			$f .= '      <g:custom_label_2>' . xfw_xml_safe( $sale_label ) . "</g:custom_label_2>\n";
			$f .= '      <g:custom_label_3>' . xfw_xml_safe( $stock_label ) . "</g:custom_label_3>\n";
			$f .= "    </item>\n";
		}

		// 3) Árukereső XML product (HUF stores only; skips outofstock).
		$a = '';
		if ( ! empty( $settings['enable_arukereso'] ) && 'HUF' === strtoupper( $currency ) && 'outofstock' !== $stock_status ) {
			$delivery_time = $is_express
				? xfw_decode_plain( (string) ( $settings['express_delivery_time'] ?? '3 munkanap' ) )
				: xfw_decode_plain( (string) ( $settings['standard_delivery_time'] ?? '15 munkanap' ) );

			$ak_main_img = ( $fb_main['ok'] && '' !== $fb_main['url'] ) ? $fb_main['url'] : $imgs['main_url'];
			$ak_gal_1    = ! empty( $fb_gallery[0] ) ? $fb_gallery[0] : ( $imgs['gallery'][0]['url'] ?? '' );
			$ak_gal_2    = ! empty( $fb_gallery[1] ) ? $fb_gallery[1] : ( $imgs['gallery'][1]['url'] ?? '' );

			$a  = "  <product>\n";
			$a .= '    <identifier>' . xfw_xml_safe( $offer_id ) . "</identifier>\n";
			$a .= '    <manufacturer>' . xfw_xml_safe( $brands['manufacturer'] ) . "</manufacturer>\n";
			$a .= '    <name>' . xfw_xml_safe( $title ) . "</name>\n";
			$a .= '    <category>' . xfw_xml_safe( $cat_info['arukereso_category'] ) . "</category>\n";
			$a .= '    <product_url>' . xfw_xml_safe( $link ) . "</product_url>\n";
			$a .= '    <price>' . $pay_int . "</price>\n";
			$a .= '    <net_price>' . $net_int . "</net_price>\n";
			$a .= '    <description>' . xfw_xml_safe( $desc_ak ) . "</description>\n";
			$a .= '    <image_url>' . xfw_xml_safe( $ak_main_img ) . "</image_url>\n";
			if ( '' !== $ak_gal_1 ) {
				$a .= '    <image_url_2>' . xfw_xml_safe( $ak_gal_1 ) . "</image_url_2>\n";
			}
			if ( '' !== $ak_gal_2 ) {
				$a .= '    <image_url_3>' . xfw_xml_safe( $ak_gal_2 ) . "</image_url_3>\n";
			}
			if ( '' !== $delivery_time ) {
				$a .= '    <delivery_time>' . xfw_xml_safe( $delivery_time ) . "</delivery_time>\n";
			}
			if ( $free_threshold > 0 && $pay_int >= $free_threshold ) {
				$a .= "    <delivery_cost>Free</delivery_cost>\n";
			}
			if ( '' !== $gtin && strlen( $gtin ) <= 13 ) {
				// Pad valid 12-digit UPC-A with leading 0 to 13-digit EAN per Árukereső spec.
				$ean = ( 12 === strlen( $gtin ) ) ? ( '0' . $gtin ) : $gtin;
				$a  .= '    <ean_code>' . xfw_xml_safe( $ean ) . "</ean_code>\n";
			}
			if ( '' !== $mpn ) {
				$a .= '    <ProductNumber>' . xfw_xml_safe( $mpn ) . "</ProductNumber>\n";
			}
			if ( ! empty( $vattrs['ak_attrs'] ) ) {
				$a .= "    <attributes>\n";
				foreach ( $vattrs['ak_attrs'] as $aname => $aval ) {
					$a .= "      <attribute>\n";
					$a .= '        <attribute_name>' . xfw_xml_safe( $aname ) . "</attribute_name>\n";
					$a .= '        <attribute_value>' . xfw_xml_safe( $aval ) . "</attribute_value>\n";
					$a .= "      </attribute>\n";
				}
				$a .= "    </attributes>\n";
			}
			$a .= "  </product>\n";
		}

		// 4) Google local product inventory item (in-store stock at the configured store code). Only offers that passed
		// every check above are listed, so each ID also exists in the primary product feed.
		$l = '';
		if ( xfw_local_feed_ready( $settings ) && ! empty( $cat_info['is_local'] ) && xfw_local_stock_eligible( $is_var, $offer->get_manage_stock() ) ) {
			$local = xfw_local_availability( $stock_status, (bool) $offer->managing_stock(), $offer->get_stock_quantity() );
			if ( '' !== $local['availability'] ) {
				$l = xfw_local_inventory_item( $offer_id, (string) $settings['local_store_code'], $local['availability'], $local['quantity'] );
			}
		}

		return array( 'status' => 'ok', 'google' => $g, 'facebook' => $f, 'arukereso' => $a, 'google_local' => $l );
	}

	private function snapshot_parent_ids(): array {
		global $wpdb;

		$all_ids = get_posts(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'has_password'           => false,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		if ( ! is_array( $all_ids ) || empty( $all_ids ) ) {
			return array();
		}

		// Exclude products hidden from both catalog and search.
		$excluded_cat = get_term_by( 'name', 'exclude-from-catalog', 'product_visibility' );
		$excluded_src = get_term_by( 'name', 'exclude-from-search', 'product_visibility' );
		if ( $excluded_cat instanceof WP_Term && $excluded_src instanceof WP_Term ) {
			$hidden_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT tr1.object_id
					 FROM {$wpdb->term_relationships} tr1
					 INNER JOIN {$wpdb->term_relationships} tr2 ON tr1.object_id = tr2.object_id
					 WHERE tr1.term_taxonomy_id = %d AND tr2.term_taxonomy_id = %d",
					(int) $excluded_cat->term_taxonomy_id,
					(int) $excluded_src->term_taxonomy_id
				)
			);
			if ( ! empty( $hidden_ids ) ) {
				$hidden_map = array_flip( array_map( 'intval', $hidden_ids ) );
				$all_ids    = array_values(
					array_filter(
						$all_ids,
						static function ( $id ) use ( $hidden_map ): bool {
							return ! isset( $hidden_map[ (int) $id ] );
						}
					)
				);
			}
		}

		return array_map( 'intval', $all_ids );
	}

	private function enqueue_batch( string $run_id, int $batch_idx ): bool {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			return ( (int) as_schedule_single_action( time() + 1, self::HOOK_BATCH, array( $run_id, $batch_idx ), self::AS_GROUP ) > 0 );
		}
		return (bool) wp_schedule_single_event( time() + 1, self::HOOK_BATCH, array( $run_id, $batch_idx ) );
	}

	public function start_generation( string $source = 'scheduled', bool $force_drop_override = false ): string {
		if ( ! function_exists( 'wc_get_product' ) || ! class_exists( 'XMLReader' ) || ! $this->ensure_dirs() ) {
			return 'failed';
		}

		$settings = $this->get_settings();
		if ( empty( $settings['enable_google'] ) && empty( $settings['enable_facebook'] ) && empty( $settings['enable_arukereso'] ) && ! xfw_local_feed_ready( $settings ) ) {
			return 'no_channels';
		}

		$now    = time();
		$run_id = wp_date( 'YmdHis' ) . '-' . substr( md5( microtime( true ) . wp_rand() ), 0, 6 );
		if ( ! $this->acquire_lock( $run_id, $now ) ) {
			return 'already_running';
		}

		$this->cleanup_orphan_runs( $run_id );

		$parent_ids = $this->snapshot_parent_ids();
		if ( empty( $parent_ids ) ) {
			// No publishable product at all: nothing can be in the store either.
			if ( $this->retire_local_feed() ) {
				$st = get_option( self::STATE_OPT, array() );
				if ( is_array( $st ) ) {
					$st['last_items_google_local'] = 0;
					update_option( self::STATE_OPT, $st, false );
				}
			}
			$this->release_lock( $run_id );
			return 'failed';
		}

		$run_dir = $this->feed_dir() . '/runs/' . $run_id;
		if ( ! wp_mkdir_p( $run_dir ) ) {
			$this->release_lock( $run_id );
			return 'failed';
		}
		@file_put_contents( $run_dir . '/index.php', "<?php // Silence is golden.\n" );

		$currency     = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : 'HUF';
		$webp_capable = $this->webp_conversion_supported();
		$webp_warning = '';
		if ( ! empty( $settings['convert_webp_for_meta'] ) && ! $webp_capable ) {
			$webp_warning = 'PHP Imagick/GD lacks WebP read support on this server; WebP conversion disabled for this run.';
		}

		$ak_warning = '';
		if ( ! empty( $settings['enable_arukereso'] ) && 'HUF' !== $currency ) {
			$ak_warning = sprintf( 'Árukereső skipped: store currency is %s (HUF required).', $currency );
		}

		// Snapshot settings, currency & WebP capability inside manifest so mid-run admin edits cannot corrupt an active run.
		$batches  = array_chunk( $parent_ids, self::BATCH_SIZE );
		$manifest = array(
			'run_id'        => $run_id,
			'currency'      => $currency,
			'webp_capable'  => $webp_capable,
			'settings'      => $settings,
			'category_map'  => $this->get_category_map(),
			'total_parents' => count( $parent_ids ),
			'total_batches' => count( $batches ),
			'batches'       => $batches,
		);
		if ( ! $this->write_file_strict( $run_dir . '/manifest.json', (string) wp_json_encode( $manifest ) ) ) {
			$this->rmdir_recursive( $run_dir );
			$this->release_lock( $run_id );
			return 'failed';
		}

		$prev  = get_option( self::STATE_OPT, array() );
		$prev  = is_array( $prev ) ? $prev : array();
		$state = array(
			'running'              => true,
			'run_id'               => $run_id,
			'source'               => $source,
			'force_drop_override'  => $force_drop_override,
			'started_at'           => $now,
			'updated_at'           => $now,
			'total_parents'        => count( $parent_ids ),
			'total_batches'        => count( $batches ),
			'batches_done'         => 0,
			'run_webp_converted'   => 0,
			'run_webp_failed'      => 0,
			'run_skips'            => array_fill_keys( self::SKIP_KEYS, 0 ),
			'webp_warning'         => $webp_warning,
			'ak_warning'           => $ak_warning,
			'last_finished'        => (string) ( $prev['last_finished'] ?? '' ),
			'last_finished_ts'     => (int) ( $prev['last_finished_ts'] ?? 0 ),
			'last_duration'        => (int) ( $prev['last_duration'] ?? 0 ),
			'last_webp_converted'  => (int) ( $prev['last_webp_converted'] ?? 0 ),
			'last_webp_failed'     => (int) ( $prev['last_webp_failed'] ?? 0 ),
			'last_skips'           => is_array( $prev['last_skips'] ?? null ) ? $prev['last_skips'] : array(),
			'last_items_google'    => (int) ( $prev['last_items_google'] ?? 0 ),
			'last_items_facebook'  => (int) ( $prev['last_items_facebook'] ?? 0 ),
			'last_items_arukereso' => (int) ( $prev['last_items_arukereso'] ?? 0 ),
			'last_items_google_local' => (int) ( $prev['last_items_google_local'] ?? 0 ),
			'last_channel_errors'  => is_array( $prev['last_channel_errors'] ?? null ) ? $prev['last_channel_errors'] : array(),
			'last_nightly_date'    => (string) ( $prev['last_nightly_date'] ?? '' ),
			'last_second_date'     => (string) ( $prev['last_second_date'] ?? '' ),
			'last_ok_ts'           => is_array( $prev['last_ok_ts'] ?? null ) ? $prev['last_ok_ts'] : array(),
			'last_error_products'  => array(),
			'last_error'           => '',
		);
		update_option( self::STATE_OPT, $state, false );

		if ( ! $this->enqueue_batch( $run_id, 0 ) ) {
			$state['running']    = false;
			$state['last_error'] = 'Failed to enqueue initial batch.';
			update_option( self::STATE_OPT, $state, false );
			$this->rmdir_recursive( $run_dir );
			$this->release_lock( $run_id );
			return 'failed';
		}

		// Record the scheduled-run date only AFTER batch 0 was successfully enqueued.
		if ( 'nightly' === $source || 'second' === $source ) {
			$state[ 'nightly' === $source ? 'last_nightly_date' : 'last_second_date' ] = wp_date( 'Y-m-d' );
			update_option( self::STATE_OPT, $state, false );
		}

		return 'started';
	}

	/**
	 * Action Scheduler entry point. Any uncaught error aborts the run cleanly (state reset, lock released)
	 * instead of leaving it "Running…" until the lock TTL expires and the next nightly run.
	 */
	public function process_batch( $run_id, $batch_idx ): void {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$run_id    = (string) $run_id;
		$batch_idx = (int) $batch_idx;
		try {
			$this->process_batch_inner( $run_id, $batch_idx );
		} catch ( \Throwable $t ) {
			$this->abort_run(
				$run_id,
				$this->feed_dir() . '/runs/' . basename( $run_id ),
				sprintf( 'Unhandled error in batch %d: %s (%s:%d)', $batch_idx, $t->getMessage(), basename( $t->getFile() ), $t->getLine() )
			);
		}
	}

	private function process_batch_inner( string $run_id, int $batch_idx ): void {
		if ( ! $this->is_active_run( $run_id ) ) {
			return;
		}

		$run_dir = $this->feed_dir() . '/runs/' . basename( $run_id );
		if ( ! $this->refresh_lock( $run_id ) ) {
			$this->abort_run( $run_id, $run_dir, 'Run lock lost (taken over by another run or deleted); stopping this run.' );
			return;
		}

		$mpath   = $run_dir . '/manifest.json';
		if ( ! file_exists( $mpath ) ) {
			$this->abort_run( $run_id, $run_dir, 'Missing manifest.json.' );
			return;
		}
		$manifest = json_decode( (string) @file_get_contents( $mpath ), true );
		if ( ! is_array( $manifest ) || ! isset( $manifest['batches'] ) ) {
			$this->abort_run( $run_id, $run_dir, 'Corrupted manifest.json.' );
			return;
		}

		$total_batches = count( $manifest['batches'] );
		if ( $batch_idx >= $total_batches ) {
			$this->finalize_run( $run_id, $run_dir, $manifest );
			return;
		}

		$settings     = is_array( $manifest['settings'] ?? null ) ? $manifest['settings'] : $this->get_settings();
		$cat_map      = is_array( $manifest['category_map'] ?? null ) ? $manifest['category_map'] : $this->get_category_map();
		$currency     = (string) ( $manifest['currency'] ?? 'HUF' );
		$webp_capable = ! empty( $manifest['webp_capable'] );
		$parent_ids   = (array) $manifest['batches'][ $batch_idx ];
		$webp_budget  = self::MAX_WEBP_PER_BATCH;

		$tag          = sprintf( 'b%04d', $batch_idx );
		$defer_file   = $run_dir . "/{$tag}.defers";
		$defer_count  = file_exists( $defer_file ) ? (int) trim( (string) @file_get_contents( $defer_file ) ) : 0;
		$allow_defer  = ( $defer_count < self::MAX_DEFERS_PER_BATCH );

		$bstats = array_merge(
			array(
				'webp_converted' => 0,
				'webp_failed'    => 0,
			),
			array_fill_keys( self::SKIP_KEYS, 0 )
		);
		$error_products = array();

		$buf_g    = '';
		$buf_f    = '';
		$buf_a    = '';
		$buf_l    = '';
		$deferred = false;

		foreach ( $parent_ids as $pid ) {
			$pid = (int) $pid;
			// Per-product isolation: one broken product (bad meta, plugin conflict…) must not stall the run.
			try {
				$post = get_post( $pid );
				// Re-verify publish status and non-password protection at export time.
				if ( ! ( $post instanceof WP_Post ) || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
					$bstats['skipped_type']++;
					continue;
				}
				$product = wc_get_product( $pid );
				if ( ! ( $product instanceof WC_Product ) || 'hidden' === $product->get_catalog_visibility() ) {
					$bstats['skipped_type']++;
					continue;
				}
				$cat_info        = $this->category_info( $product, $settings, $cat_map );
				$brand_real      = $this->extract_brand( $product );
				$parent_desc_raw = (string) $product->get_description();

				if ( $product->is_type( 'variable' ) ) {
					foreach ( $product->get_children() as $cid ) {
						$var = wc_get_product( $cid );
						if ( ! ( $var instanceof WC_Product_Variation ) || 'publish' !== $var->get_status() ) {
							continue;
						}
						$res = $this->build_offer_xml( $var, $product, $cat_info, $brand_real, $parent_desc_raw, $settings, $currency, $webp_capable, $allow_defer, $webp_budget, $bstats );
						if ( 'defer' === $res['status'] ) {
							$deferred = true;
							break 2;
						}
						if ( 'ok' === $res['status'] ) {
							$buf_g .= $res['google'];
							$buf_f .= $res['facebook'];
							$buf_a .= $res['arukereso'];
							$buf_l .= $res['google_local'];
						}
					}
				} elseif ( $product->is_type( 'simple' ) ) {
					$res = $this->build_offer_xml( $product, $product, $cat_info, $brand_real, $parent_desc_raw, $settings, $currency, $webp_capable, $allow_defer, $webp_budget, $bstats );
					if ( 'defer' === $res['status'] ) {
						$deferred = true;
						break;
					}
					if ( 'ok' === $res['status'] ) {
						$buf_g .= $res['google'];
						$buf_f .= $res['facebook'];
						$buf_a .= $res['arukereso'];
						$buf_l .= $res['google_local'];
					}
				} else {
					$bstats['skipped_type']++;
				}
			} catch ( \Throwable $t ) {
				$bstats['skipped_error']++;
				if ( count( $error_products ) < 20 ) {
					$error_products[] = $pid;
				}
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->error(
						sprintf( 'XML Feeds: product #%d skipped in run %s: %s (%s:%d)', $pid, $run_id, $t->getMessage(), basename( $t->getFile() ), $t->getLine() ),
						array( 'source' => self::AS_GROUP )
					);
				}
				continue;
			}
		}

		if ( $deferred ) {
			$this->write_file_strict( $defer_file, (string) ( $defer_count + 1 ) );
			$fresh = get_option( self::STATE_OPT, array() );
			if ( ! is_array( $fresh ) || empty( $fresh['running'] ) || ( $fresh['run_id'] ?? '' ) !== $run_id ) {
				return;
			}
			$fresh['updated_at']         = time();
			$fresh['run_webp_converted'] = (int) ( $fresh['run_webp_converted'] ?? 0 ) + $bstats['webp_converted'];
			$fresh['run_webp_failed']    = (int) ( $fresh['run_webp_failed'] ?? 0 ) + $bstats['webp_failed'];
			update_option( self::STATE_OPT, $fresh, false );

			if ( ! $this->enqueue_batch( $run_id, $batch_idx ) ) {
				$this->abort_run( $run_id, $run_dir, "Failed to re-enqueue deferred batch {$batch_idx}." );
			}
			return;
		}

		$ok1 = $this->write_file_strict( $run_dir . "/{$tag}.g.xml", $buf_g );
		$ok2 = $this->write_file_strict( $run_dir . "/{$tag}.f.xml", $buf_f );
		$ok3 = $this->write_file_strict( $run_dir . "/{$tag}.a.xml", $buf_a );
		$ok4 = $this->write_file_strict( $run_dir . "/{$tag}.l.xml", $buf_l );

		if ( ! $ok1 || ! $ok2 || ! $ok3 || ! $ok4 ) {
			$this->abort_run( $run_id, $run_dir, "Disk write error on batch {$batch_idx}." );
			return;
		}

		$fresh = get_option( self::STATE_OPT, array() );
		if ( ! is_array( $fresh ) || empty( $fresh['running'] ) || ( $fresh['run_id'] ?? '' ) !== $run_id ) {
			return;
		}

		$fresh['updated_at']         = time();
		$fresh['batches_done']       = max( (int) ( $fresh['batches_done'] ?? 0 ), $batch_idx + 1 );
		$fresh['run_webp_converted'] = (int) ( $fresh['run_webp_converted'] ?? 0 ) + $bstats['webp_converted'];
		$fresh['run_webp_failed']    = (int) ( $fresh['run_webp_failed'] ?? 0 ) + $bstats['webp_failed'];
		$skips                       = is_array( $fresh['run_skips'] ?? null ) ? $fresh['run_skips'] : array();
		foreach ( self::SKIP_KEYS as $sk ) {
			$skips[ $sk ] = (int) ( $skips[ $sk ] ?? 0 ) + (int) $bstats[ $sk ];
		}
		$fresh['run_skips'] = $skips;
		if ( ! empty( $error_products ) ) {
			$prev_err                     = is_array( $fresh['last_error_products'] ?? null ) ? $fresh['last_error_products'] : array();
			$fresh['last_error_products'] = array_slice( array_values( array_unique( array_merge( $prev_err, $error_products ) ) ), 0, 20 );
		}
		update_option( self::STATE_OPT, $fresh, false );

		if ( ! $this->enqueue_batch( $run_id, $batch_idx + 1 ) ) {
			$this->abort_run( $run_id, $run_dir, 'Failed to enqueue batch ' . ( $batch_idx + 1 ) . '.' );
		}
	}

	private function abort_run( string $run_id, string $run_dir, string $reason ): void {
		$fresh = get_option( self::STATE_OPT, array() );
		if ( is_array( $fresh ) && ( $fresh['run_id'] ?? '' ) === $run_id ) {
			$fresh['running']    = false;
			$fresh['updated_at'] = time();
			$fresh['last_error'] = $reason;
			update_option( self::STATE_OPT, $fresh, false );
		}
		$this->rmdir_recursive( $run_dir );
		$this->release_lock( $run_id );

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( 'XML Feeds aborted (' . $run_id . '): ' . $reason, array( 'source' => self::AS_GROUP ) );
		}
	}

	/**
	 * Assemble, validate (XMLReader), drop-guard, and publish each enabled channel INDEPENDENTLY
	 * so an issue in one channel never freezes healthy channels or falsely reports preserved files.
	 */
	private function finalize_run( string $run_id, string $run_dir, array $manifest ): void {
		if ( ! $this->is_active_run( $run_id ) ) {
			return;
		}
		$this->refresh_lock( $run_id );

		$state         = get_option( self::STATE_OPT, array() );
		$settings      = is_array( $manifest['settings'] ?? null ) ? $manifest['settings'] : $this->get_settings();
		$currency      = (string) ( $manifest['currency'] ?? 'HUF' );
		$total_batches = count( (array) ( $manifest['batches'] ?? array() ) );
		$dir           = $this->feed_dir();
		$site_name     = xfw_xml_safe( xfw_decode_plain( (string) get_bloginfo( 'name' ) ) );
		$site_url      = xfw_xml_safe( home_url( '/' ) );
		$now_r         = gmdate( 'D, d M Y H:i:s' ) . ' +0000';
		$force_drop    = ! empty( $state['force_drop_override'] );
		// Local inventory is published only when the run snapshot and the CURRENT settings describe the same store and
		// categories: switching it off or changing the store/categories mid-run must never publish the old inventory.
		$local_snap    = self::local_config( $settings );
		$local_on      = $local_snap['ready'] && $local_snap === $this->local_live_config();
		$local_ids     = array();

		$channels = array(
			'google'    => array(
				'enabled'  => ! empty( $settings['enable_google'] ),
				'ext'      => 'g.xml',
				'file'     => 'google.xml',
				'tag'      => 'item',
				'prev_key' => 'last_items_google',
				'header'   => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss xmlns:g=\"http://base.google.com/ns/1.0\" version=\"2.0\">\n  <channel>\n    <title>{$site_name} – Google Shopping Feed</title>\n    <link>{$site_url}</link>\n    <description>Google Merchant Center product feed</description>\n    <lastBuildDate>{$now_r}</lastBuildDate>\n",
				'footer'   => "  </channel>\n</rss>\n",
			),
			'facebook'  => array(
				'enabled'  => ! empty( $settings['enable_facebook'] ),
				'ext'      => 'f.xml',
				'file'     => 'facebook.xml',
				'tag'      => 'item',
				'prev_key' => 'last_items_facebook',
				'header'   => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss xmlns:g=\"http://base.google.com/ns/1.0\" version=\"2.0\">\n  <channel>\n    <title>{$site_name} – Meta Catalog Feed</title>\n    <link>{$site_url}</link>\n    <description>Meta / Facebook Catalog product feed</description>\n    <lastBuildDate>{$now_r}</lastBuildDate>\n",
				'footer'   => "  </channel>\n</rss>\n",
			),
			'arukereso' => array(
				'enabled'  => ! empty( $settings['enable_arukereso'] ) && 'HUF' === strtoupper( $currency ),
				'ext'      => 'a.xml',
				'file'     => 'arukereso.xml',
				'tag'      => 'product',
				'prev_key' => 'last_items_arukereso',
				'header'   => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<products>\n",
				'footer'   => "</products>\n",
			),
			// In-store stock must never be overstated: an empty result (everything sold) is published as an empty
			// feed instead of keeping yesterday's stock, and the >70% drop guard does not apply.
			'google_local' => array(
				'enabled'     => $local_on,
				'ext'         => 'l.xml',
				'file'        => self::channel_file( 'google_local' ),
				'tag'         => 'item',
				'prev_key'    => 'last_items_google_local',
				'allow_empty' => true,
				'drop_guard'  => false,
				'header'      => self::local_feed_header( $site_name, $site_url, $now_r ),
				'footer'      => "  </channel>\n</rss>\n",
			),
		);

		$published_counts = array();
		$channel_errors   = array();
		if ( ! empty( $settings['enable_arukereso'] ) && 'HUF' !== strtoupper( $currency ) ) {
			$channel_errors['arukereso'] = sprintf( 'Skipped: store currency is %s (Árukereső requires HUF).', $currency );
		}
		if ( ! empty( $settings['enable_google_local'] ) && ! $local_snap['ready'] ) {
			$channel_errors['google_local'] = 'Not generated: a valid store code and at least one in-store category are required.';
		} elseif ( $local_snap['ready'] && ! $local_on ) {
			$channel_errors['google_local'] = 'Local inventory settings changed during this run; it will be published by the next run.';
		}
		if ( ! $local_on && ! $this->retire_local_feed() ) {
			// Switched off, incomplete or changed: previously listed offers must be withdrawn (out_of_stock).
			$channel_errors['google_local'] = 'Could not withdraw the published local inventory (disk write failed); it may still list in-store stock.';
		}

		foreach ( $channels as $ch_key => $ch ) {
			if ( ! $ch['enabled'] ) {
				continue;
			}
			$stage_path = $run_dir . '/' . $ch['file'];
			$fh         = @fopen( $stage_path, 'wb' );
			if ( ! $fh ) {
				$channel_errors[ $ch_key ] = 'Could not open staging XML file.';
				continue;
			}

			$write_ok = $this->fwrite_all( $fh, $ch['header'] );
			for ( $i = 0; $write_ok && $i < $total_batches; $i++ ) {
				$frag = $run_dir . '/' . sprintf( 'b%04d', $i ) . '.' . $ch['ext'];
				if ( ! file_exists( $frag ) ) {
					$write_ok = false;
					break;
				}
				$content = @file_get_contents( $frag );
				if ( false === $content ) {
					$write_ok = false;
					break;
				}
				if ( '' !== $content && ! $this->fwrite_all( $fh, $content ) ) {
					$write_ok = false;
					break;
				}
				if ( 'google_local' === $ch_key && '' !== $content && preg_match_all( '#<g:id>([^<]*)</g:id>#', $content, $m ) ) {
					foreach ( $m[1] as $raw_id ) {
						$local_ids[] = html_entity_decode( $raw_id, ENT_QUOTES | ENT_XML1, 'UTF-8' );
					}
				}
			}
			$local_next = null;
			if ( $write_ok && 'google_local' === $ch_key ) {
				$prev_map = $this->local_published_map();
				if ( null === $prev_map ) {
					@fclose( $fh );
					$channel_errors[ $ch_key ] = 'Could not read the list of published in-store offers (database error); previous live feed preserved.';
					continue;
				}
				// Offers listed before but not now are reported out_of_stock (for LOCAL_RETENTION) instead of just vanishing.
				$local_next = xfw_local_withdrawn( $prev_map, $local_ids, $local_snap['code'], time(), self::LOCAL_RETENTION );
				if ( '' !== $local_next['xml'] ) {
					$write_ok = $this->fwrite_all( $fh, $local_next['xml'] );
				}
			}
			if ( $write_ok ) {
				$write_ok = $this->fwrite_all( $fh, $ch['footer'] );
			}
			$close_ok = @fclose( $fh );
			if ( ! $write_ok || ! $close_ok ) {
				$channel_errors[ $ch_key ] = 'Disk write/close failed while assembling staging XML.';
				continue;
			}

			// Validate XML well-formedness via XMLReader AND count actual emitted items.
			$actual_count = $this->validate_and_count_xml( $stage_path, $ch['tag'] );
			if ( $actual_count < 0 ) {
				$channel_errors[ $ch_key ] = 'XMLReader well-formedness validation failed; previous live feed preserved.';
				continue;
			}
			if ( 0 === $actual_count && ! $force_drop && empty( $ch['allow_empty'] ) ) {
				$channel_errors[ $ch_key ] = 'Empty feed output (0 offers); previous live feed preserved.';
				continue;
			}

			// Independent per-channel >70% drop guard (applies when previous successful run had >= 20 items).
			$prev_count = (int) ( $state[ $ch['prev_key'] ] ?? 0 );
			if ( ( $ch['drop_guard'] ?? true ) && $prev_count >= 20 && ! $force_drop && (float) $actual_count < ( (float) $prev_count * 0.30 ) ) {
				$channel_errors[ $ch_key ] = sprintf( 'Blocked >70%% drop (%d -> %d); previous live feed preserved.', $prev_count, $actual_count );
				continue;
			}

			if ( 'google_local' === $ch_key ) {
				// Final check, publication and map update happen under the same mutex as a withdrawal from a settings
				// save, so a save can never be overtaken by this run's older inventory.
				$token = $this->acquire_local_mutex();
				if ( '' === $token ) {
					$channel_errors[ $ch_key ] = 'Local inventory is being updated by another request; it will be published by the next run.';
					continue;
				}
				if ( $local_snap !== $this->local_live_config() ) {
					$channel_errors[ $ch_key ] = 'Local inventory settings changed during this run; it will be published by the next run.';
					$local_on = false;
					$this->retire_local_feed( true );
					$this->release_local_mutex( $token );
					continue;
				}
				if ( ! @rename( $stage_path, $dir . '/' . $ch['file'] ) ) {
					$this->release_local_mutex( $token );
					$channel_errors[ $ch_key ] = 'Atomic rename() to live XML path failed.';
					continue;
				}
				if ( null !== $local_next && ! $this->save_local_published_map( $local_next['map'] ) ) {
					$channel_errors[ $ch_key ] = 'Published, but the list of published in-store offers could not be saved; offers that drop out later may not be reported out_of_stock.';
				}
				$this->release_local_mutex( $token );
				$published_counts[ $ch_key ] = count( array_unique( $local_ids ) ); // In-stock offers; out_of_stock records excluded.
				continue;
			}

			if ( ! @rename( $stage_path, $dir . '/' . $ch['file'] ) ) {
				$channel_errors[ $ch_key ] = 'Atomic rename() to live XML path failed.';
				continue;
			}

			$published_counts[ $ch_key ] = $actual_count;
		}

		// Clean staging dir & prune cached JPEGs only when Facebook was enabled & published cleanly.
		$this->rmdir_recursive( $run_dir );
		if ( isset( $published_counts['facebook'] ) && ! empty( $settings['convert_webp_for_meta'] ) ) {
			$this->prune_old_jpgs();
		}

		// Update state BEFORE releasing the lock so no racing starter reads stale running=true.
		$fresh = get_option( self::STATE_OPT, array() );
		if ( is_array( $fresh ) && ( $fresh['run_id'] ?? '' ) === $run_id ) {
			$now = time();
			$dur = max( 1, $now - (int) ( $fresh['started_at'] ?? $now ) );

			$fresh['running']             = false;
			$fresh['updated_at']          = $now;
			$fresh['last_channel_errors'] = $channel_errors;
			if ( ! $local_on ) {
				$fresh['last_items_google_local'] = 0;
			}

			if ( ! empty( $published_counts ) ) {
				$fresh['last_finished']       = wp_date( 'Y-m-d H:i:s (T)', $now );
				$fresh['last_finished_ts']    = $now;
				$fresh['last_duration']       = $dur;
				$fresh['last_webp_converted'] = (int) ( $fresh['run_webp_converted'] ?? 0 );
				$fresh['last_webp_failed']    = (int) ( $fresh['run_webp_failed'] ?? 0 );
				$fresh['last_skips']          = is_array( $fresh['run_skips'] ?? null ) ? $fresh['run_skips'] : array();
				$ok_ts = is_array( $fresh['last_ok_ts'] ?? null ) ? $fresh['last_ok_ts'] : array();
				foreach ( $published_counts as $ch_key => $cnt ) {
					$fresh[ 'last_items_' . $ch_key ] = $cnt;
					$ok_ts[ $ch_key ]                  = $now;
				}
				$fresh['last_ok_ts'] = $ok_ts;
			}

			$fresh['last_error'] = empty( $channel_errors )
				? ''
				: implode( ' | ', array_map( static function ( $k, $v ) { return strtoupper( $k ) . ': ' . $v; }, array_keys( $channel_errors ), $channel_errors ) );

			update_option( self::STATE_OPT, $fresh, false );
		}

		$this->release_lock( $run_id );

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info(
				sprintf(
					'XML Feeds run %s completed: published=%s errors=%s.',
					$run_id,
					wp_json_encode( $published_counts ),
					wp_json_encode( $channel_errors )
				),
				array( 'source' => self::AS_GROUP )
			);
		}
	}

	/**
	 * DST-safe daily scheduling in WordPress local timezone (recalculates the exact next local HH:MM each day).
	 */
	private function next_daily_timestamp( int $hour, int $minute, bool $force_tomorrow = false ): int {
		$hour   = max( 0, min( 23, $hour ) );
		$minute = max( 0, min( 59, $minute ) );
		$tz     = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'Europe/Budapest' );
		$now    = new DateTimeImmutable( 'now', $tz );
		$next   = $force_tomorrow
			? $now->modify( '+1 day' )->setTime( $hour, $minute, 0 )
			: $now->setTime( $hour, $minute, 0 );

		if ( $next <= $now ) {
			$next = $next->modify( '+1 day' )->setTime( $hour, $minute, 0 );
		}
		return $next->getTimestamp();
	}

	/**
	 * Schedule definitions: hook => [enabled, hour, minute, state key for "already ran today", run source].
	 */
	private function daily_schedules( array $settings ): array {
		return array(
			self::HOOK_NIGHTLY => array(
				'enabled' => true,
				'hour'    => (int) ( $settings['nightly_hour'] ?? 2 ),
				'minute'  => (int) ( $settings['nightly_minute'] ?? 30 ),
				'key'     => 'last_nightly_date',
				'source'  => 'nightly',
			),
			self::HOOK_SECOND  => array(
				'enabled' => ! empty( $settings['second_run_enabled'] ),
				'hour'    => (int) ( $settings['second_run_hour'] ?? 14 ),
				'minute'  => (int) ( $settings['second_run_minute'] ?? 0 ),
				'key'     => 'last_second_date',
				'source'  => 'second',
			),
		);
	}

	private function next_scheduled( string $hook ) {
		return function_exists( 'as_next_scheduled_action' )
			? as_next_scheduled_action( $hook, array(), self::AS_GROUP )
			: wp_next_scheduled( $hook );
	}

	private function schedule_single( string $hook, int $ts ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $ts, $hook, array(), self::AS_GROUP );
		} else {
			wp_schedule_single_event( $ts, $hook );
		}
	}

	private function unschedule_hook( string $hook ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook );
		}
		wp_unschedule_hook( $hook );
	}

	/**
	 * Only check schedules (and the stalled-run watchdog) in admin/cron contexts to avoid extra DB queries
	 * on frontend pageviews.
	 */
	public function maybe_ensure_nightly_scheduled(): void {
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}
		$this->maybe_reset_stalled_run();
		$this->ensure_nightly_scheduled();
	}

	public function ensure_nightly_scheduled(): void {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		foreach ( $this->daily_schedules( $this->get_settings() ) as $hook => $def ) {
			$pending = $this->next_scheduled( $hook );
			if ( ! $def['enabled'] ) {
				if ( false !== $pending ) {
					$this->unschedule_hook( $hook );
				}
				continue;
			}
			if ( false === $pending ) {
				$this->schedule_single( $hook, $this->next_daily_timestamp( $def['hour'], $def['minute'], false ) );
			}
		}
	}

	public function handle_nightly_hook(): void {
		$this->handle_daily_hook( self::HOOK_NIGHTLY );
	}

	public function handle_second_hook(): void {
		$this->handle_daily_hook( self::HOOK_SECOND );
	}

	private function handle_daily_hook( string $hook ): void {
		$defs = $this->daily_schedules( $this->get_settings() );
		$def  = $defs[ $hook ] ?? null;
		if ( null === $def || ! $def['enabled'] ) {
			return;
		}
		$this->maybe_reset_stalled_run();

		$state = get_option( self::STATE_OPT, array() );
		if ( ! is_array( $state ) || ( $state[ $def['key'] ] ?? '' ) !== wp_date( 'Y-m-d' ) ) {
			$this->start_generation( $def['source'], false );
		}
		// Schedule tomorrow only if no future action is already pending (prevents duplicates).
		$existing = $this->next_scheduled( $hook );
		if ( ! is_int( $existing ) || $existing <= time() ) {
			$this->schedule_single( $hook, $this->next_daily_timestamp( $def['hour'], $def['minute'], true ) );
		}
	}

	/**
	 * Watchdog: a run whose batch died (PHP fatal, timeout, OOM) leaves no pending batch action behind.
	 * When a run has made no progress for STALL_SECONDS and nothing is queued or running for it, abort it
	 * so the lock is released and the next scheduled/manual run can start. A run that is merely waiting
	 * for WP-Cron/Action Scheduler (pending action exists) is left alone.
	 */
	private function maybe_reset_stalled_run(): bool {
		$state = get_option( self::STATE_OPT, array() );
		if ( ! is_array( $state ) || empty( $state['running'] ) ) {
			return false;
		}
		$run_id  = (string) ( $state['run_id'] ?? '' );
		$updated = (int) ( $state['updated_at'] ?? 0 );
		if ( '' === $run_id || ( time() - $updated ) < self::STALL_SECONDS ) {
			return false;
		}
		$args = array( $run_id, (int) ( $state['batches_done'] ?? 0 ) );
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			if ( false !== as_next_scheduled_action( self::HOOK_BATCH, $args, self::AS_GROUP ) ) {
				return false;
			}
		} elseif ( false !== wp_next_scheduled( self::HOOK_BATCH, $args ) ) {
			return false;
		}
		$this->abort_run(
			$run_id,
			$this->feed_dir() . '/runs/' . basename( $run_id ),
			sprintf( 'Stalled run auto-reset: no progress for %d+ minutes and no queued batch (likely PHP fatal/timeout; see WooCommerce → Status → Logs).', (int) ( self::STALL_SECONDS / 60 ) )
		);
		return true;
	}

	public function register_admin_menu(): void {
		add_submenu_page(
			'woocommerce',
			'XML Feeds',
			'XML Feeds',
			'manage_woocommerce',
			'xml-feeds-woocommerce',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Per-channel publish timestamp (state), falling back to the live file's mtime for runs made before 1.2.0.
	 */
	private function channel_last_ok_ts( array $state, string $ch_key ): int {
		$ts = (int) ( ( is_array( $state['last_ok_ts'] ?? null ) ? $state['last_ok_ts'] : array() )[ $ch_key ] ?? 0 );
		if ( $ts > 0 ) {
			return $ts;
		}
		if ( 'google_local' === $ch_key ) {
			return 0; // New channel: no pre-1.2.0 runs, and a withdrawal rewrite is not a publish.
		}
		$file = $this->feed_dir() . '/' . self::channel_file( $ch_key );
		return file_exists( $file ) ? (int) filemtime( $file ) : 0;
	}

	/**
	 * Live file name of a channel (google_local → google-local.xml).
	 */
	public static function channel_file( string $ch_key ): string {
		return 'google_local' === $ch_key ? 'google-local.xml' : $ch_key . '.xml';
	}

	private static function local_feed_header( string $site_name_xml, string $site_url_xml, string $build_date ): string {
		return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss xmlns:g=\"http://base.google.com/ns/1.0\" version=\"2.0\">\n  <channel>\n    <title>{$site_name_xml} – Google Local Product Inventory</title>\n    <link>{$site_url_xml}</link>\n    <description>Google Merchant Center local product inventory (in-store stock)</description>\n    <lastBuildDate>{$build_date}</lastBuildDate>\n";
	}

	/**
	 * Local inventory configuration that decides what may be published: ready flag, store code, sorted category IDs.
	 */
	private static function local_config( array $settings ): array {
		$cats = xfw_sanitize_id_list( $settings['local_category_ids'] ?? array() );
		sort( $cats );
		return array(
			'ready' => xfw_local_feed_ready( $settings ),
			'code'  => xfw_sanitize_store_code( $settings['local_store_code'] ?? '' ),
			'cats'  => $cats,
		);
	}

	/**
	 * The current saved local configuration, read past the per-request option cache so that a save made by another
	 * request during a long run is seen.
	 */
	private function local_live_config(): array {
		$db_error = false;
		$saved    = self::read_option_uncached( self::SETTINGS_OPT, $db_error );
		if ( $db_error ) {
			return array( 'ready' => false, 'code' => '', 'cats' => array(), 'db_error' => true ); // Never equals a snapshot.
		}
		return self::local_config( $this->get_settings( is_array( $saved ) ? $saved : array() ) );
	}

	/**
	 * Read an option straight from the database, bypassing the in-request and persistent object caches, so a value
	 * saved by another request (e.g. WP Admin while `wp action-scheduler run` processes the batches) is seen.
	 */
	private static function read_option_uncached( string $name, bool &$db_error = false ) {
		global $wpdb;
		$raw      = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		$db_error = '' !== (string) $wpdb->last_error;
		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * Store/offer pairs published as in-store stock: store_code => [ offer_id => last listed unix ts ].
	 */
	private function local_published_map(): ?array {
		$db_error = false;
		$map      = self::read_option_uncached( self::LOCAL_PUBLISHED_OPT, $db_error );
		if ( $db_error ) {
			return null; // Unknown: callers must not treat it as "nothing was published".
		}
		return is_array( $map ) ? $map : array();
	}

	/**
	 * Short-lived mutex (INSERT IGNORE + compare-and-swap takeover after 60 s) serialising local feed publication and
	 * withdrawal. Waits up to ~10 s. Returns the owner token, or '' when it could not be acquired.
	 */
	private function acquire_local_mutex(): string {
		global $wpdb;
		$token = time() . '|' . wp_generate_password( 12, false );
		for ( $i = 0; $i < 50; $i++ ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCAL_MUTEX_OPT, $token ) );
			if ( 1 === (int) $wpdb->rows_affected ) {
				return $token;
			}
			$existing = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::LOCAL_MUTEX_OPT ) );
			if ( '' !== $existing && ( time() - (int) strtok( $existing, '|' ) ) > 60 ) {
				$token = time() . '|' . wp_generate_password( 12, false );
				$took  = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, self::LOCAL_MUTEX_OPT, $existing ) );
				if ( 1 === (int) $took ) {
					return $token;
				}
			}
			usleep( 200000 );
		}
		return '';
	}

	private function release_local_mutex( string $token ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCAL_MUTEX_OPT, $token ) );
		wp_cache_delete( self::LOCAL_MUTEX_OPT, 'options' );
	}

	/**
	 * Withdraw the published local inventory: rewrite the live file with explicit out_of_stock records for every
	 * store/offer pair listed in the last LOCAL_RETENTION (an empty feed once they expire). Used when the channel is
	 * switched off, incomplete or changed, or the catalogue is empty. A deleted file (404) would leave Google showing
	 * the last fetched stock. Returns false when the live file could not be written.
	 */
	private function retire_local_feed( bool $mutex_held = false ): bool {
		$token = '';
		if ( ! $mutex_held ) {
			$token = $this->acquire_local_mutex();
			if ( '' === $token ) {
				$this->log_local_retire_failure( 'another request holds the local inventory mutex' );
				return false;
			}
		}
		$ok = $this->retire_local_feed_locked();
		if ( '' !== $token ) {
			$this->release_local_mutex( $token );
		}
		return $ok;
	}

	private function retire_local_feed_locked(): bool {
		$live = $this->feed_dir() . '/' . self::channel_file( 'google_local' );
		$prev = $this->local_published_map();
		if ( null === $prev ) {
			$this->log_local_retire_failure( 'could not read the published offer list (database error)' );
			return false;
		}
		if ( ! file_exists( $live ) && empty( $prev ) ) {
			return true; // Nothing was ever published.
		}
		if ( ! $this->ensure_dirs() ) {
			$this->log_local_retire_failure( 'feed directory not writable' );
			return false;
		}
		$next = xfw_local_withdrawn( $prev, array(), '', time(), self::LOCAL_RETENTION );
		$xml  = self::local_feed_header(
			xfw_xml_safe( xfw_decode_plain( (string) get_bloginfo( 'name' ) ) ),
			xfw_xml_safe( home_url( '/' ) ),
			gmdate( 'D, d M Y H:i:s' ) . ' +0000'
		) . $next['xml'] . "  </channel>\n</rss>\n";
		if ( ! $this->write_file_strict( $live, $xml ) ) { // Temp file + atomic rename.
			$this->log_local_retire_failure( 'could not write ' . basename( $live ) );
			return false;
		}
		if ( ! $this->save_local_published_map( $next['map'] ) ) {
			// The file is withdrawn; the stored list still holds the old pairs, so later withdrawals keep reporting them.
			$this->log_local_retire_failure( 'withdrawn, but the published offer list could not be updated' );
			return false;
		}
		return true;
	}

	/**
	 * Persist the published store/offer map. The option cache is dropped first so update_option() compares against
	 * the database value (another request may have rewritten it) instead of a stale in-request copy.
	 */
	private function save_local_published_map( array $map ): bool {
		wp_cache_delete( self::LOCAL_PUBLISHED_OPT, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		update_option( self::LOCAL_PUBLISHED_OPT, $map, false );
		// update_option() returns false both for "unchanged" and for a failed write: verify against the database.
		$db_error = false;
		$stored   = self::read_option_uncached( self::LOCAL_PUBLISHED_OPT, $db_error );
		return ! $db_error && maybe_serialize( is_array( $stored ) ? $stored : array() ) === maybe_serialize( $map );
	}

	private function log_local_retire_failure( string $why ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( 'XML Feeds: could not withdraw the local inventory feed: ' . $why, array( 'source' => self::AS_GROUP ) );
		}
	}

	/**
	 * Number of offers the live local file currently claims as in stock (in_stock / limited_availability), -1 if absent.
	 */
	private function local_file_in_stock_count(): int {
		$live = $this->feed_dir() . '/' . self::channel_file( 'google_local' );
		if ( ! file_exists( $live ) ) {
			return -1;
		}
		$xml = (string) @file_get_contents( $live );
		return (int) preg_match_all( '#<g:availability>(?:in_stock|limited_availability)</g:availability>#', $xml );
	}

	public function render_stale_admin_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$state = get_option( self::STATE_OPT, array() );
		if ( ! is_array( $state ) ) {
			return;
		}
		$settings = $this->get_settings();
		$url      = admin_url( 'admin.php?page=xml-feeds-woocommerce' );
		$labels   = array( 'google' => 'Google', 'facebook' => 'Meta', 'arukereso' => 'Árukereső', 'google_local' => 'Google local inventory' );
		$stale    = array();
		$ever_ran = (int) ( $state['last_finished_ts'] ?? 0 ) > 0;
		foreach ( self::CHANNELS as $ch_key ) {
			if ( empty( $settings[ 'enable_' . $ch_key ] ) ) {
				continue;
			}
			if ( 'google_local' === $ch_key && ! xfw_local_feed_ready( $settings ) ) {
				continue; // Incomplete set-up has its own warning on the plugin page.
			}
			$ts = $this->channel_last_ok_ts( $state, $ch_key );
			if ( 'google_local' === $ch_key && 0 === $ts ) {
				continue; // Newly switched on: not stale before its first run.
			}
			if ( ( $ts > 0 && ( time() - $ts ) > self::STALE_FEED_SECONDS ) || ( 0 === $ts && $ever_ran ) ) {
				$stale[] = $labels[ $ch_key ];
			}
		}
		if ( ! empty( $stale ) ) {
			echo '<div class="notice notice-warning"><p><strong>XML Feeds for WooCommerce:</strong> No successful publish in over 36 hours for: ' . esc_html( implode( ', ', $stale ) ) . '. <a href="' . esc_url( $url ) . '">Inspect status &rarr;</a></p></div>';
		}
		if ( ! empty( $state['running'] ) && ( time() - (int) ( $state['updated_at'] ?? 0 ) ) > self::STALL_SECONDS ) {
			echo '<div class="notice notice-warning"><p><strong>XML Feeds for WooCommerce:</strong> The current feed run has made no progress for over ' . (int) ( self::STALL_SECONDS / 60 ) . ' minutes. If no system cron runs Action Scheduler, batches only advance on site traffic. <a href="' . esc_url( $url ) . '">Inspect status &rarr;</a></p></div>';
		}
	}

	public function handle_manual_trigger(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'xml-feeds-woocommerce' ) );
		}
		check_admin_referer( 'xfw_trigger_now' );
		$force  = ! empty( $_POST['xfw_force_override'] );
		$result = $this->start_generation( 'manual_admin', $force );
		wp_safe_redirect( admin_url( 'admin.php?page=xml-feeds-woocommerce&xfw_status=' . rawurlencode( $result ) ) );
		exit;
	}

	public function handle_abort_trigger(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'xml-feeds-woocommerce' ) );
		}
		check_admin_referer( 'xfw_abort_run' );

		$state  = get_option( self::STATE_OPT, array() );
		$run_id = is_array( $state ) ? (string) ( $state['run_id'] ?? '' ) : '';
		if ( '' !== $run_id ) {
			$this->abort_run( $run_id, $this->feed_dir() . '/runs/' . basename( $run_id ), 'Manually aborted/reset from WP Admin.' );
		} else {
			delete_option( self::LOCK_OPT );
		}
		// Hook-only call cancels pending batches with ANY args ([run_id, idx]); a hook+group+[] call would only
		// match actions whose args are literally [].
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_BATCH );
		}
		wp_unschedule_hook( self::HOOK_BATCH );

		wp_safe_redirect( admin_url( 'admin.php?page=xml-feeds-woocommerce&xfw_status=aborted' ) );
		exit;
	}

	/**
	 * Keep only IDs of existing product categories.
	 */
	private function existing_product_cat_ids( array $ids ): array {
		return array_values(
			array_filter(
				$ids,
				static function ( int $id ): bool {
					$term = get_term( $id, 'product_cat' );
					return $term instanceof WP_Term && ! is_wp_error( $term );
				}
			)
		);
	}

	private function post_text( string $key, string $default = '', int $max_len = 0 ): string {
		$val = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : $default; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by callers.
		return $max_len > 0 ? xfw_decode_plain( $val, $max_len ) : $val;
	}

	public function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'xml-feeds-woocommerce' ) );
		}
		check_admin_referer( 'xfw_save_settings' );

		$site_name = xfw_decode_plain( (string) get_bloginfo( 'name' ) );
		$fb_brand  = $this->post_text( 'fallback_brand', '', 70 );
		if ( '' === $fb_brand ) {
			$fb_brand = '' !== $site_name ? $site_name : 'Store';
		}
		$policy = sanitize_key( (string) ( $_POST['webp_failure_policy'] ?? 'skip' ) );
		if ( ! in_array( $policy, array( 'skip', 'fallback_original' ), true ) ) {
			$policy = 'skip';
		}
		$express_mode = sanitize_key( (string) ( $_POST['express_mode'] ?? 'category' ) );
		if ( ! in_array( $express_mode, self::express_modes(), true ) ) {
			$express_mode = 'category';
		}

		// Store codes are case-sensitive identifiers: validate the raw value instead of sanitize_text_field(), which
		// could alter it (e.g. percent sequences), and report an invalid code instead of silently changing it.
		$raw_code   = isset( $_POST['local_store_code'] ) && is_scalar( $_POST['local_store_code'] ) ? wp_unslash( (string) $_POST['local_store_code'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by xfw_sanitize_store_code().
		$local_code = xfw_sanitize_store_code( $raw_code );
		$code_bad   = '' !== trim( $raw_code ) && '' === $local_code;
		$local_prev = self::local_config( $this->get_settings() );

		$settings = array(
			'enable_google'                => ! empty( $_POST['enable_google'] ),
			'enable_facebook'              => ! empty( $_POST['enable_facebook'] ),
			'enable_arukereso'             => ! empty( $_POST['enable_arukereso'] ),
			'convert_webp_for_meta'        => ! empty( $_POST['convert_webp_for_meta'] ),
			'webp_failure_policy'          => $policy,
			'strip_cdn_image_urls'         => ! empty( $_POST['strip_cdn_image_urls'] ),
			'include_backorder'            => ! empty( $_POST['include_backorder'] ),
			'include_outofstock'           => ! empty( $_POST['include_outofstock'] ),
			'use_sku_as_gtin'              => ! empty( $_POST['use_sku_as_gtin'] ),
			'emit_sku_as_mpn'              => ! empty( $_POST['emit_sku_as_mpn'] ),
			'use_fallback_brand_google'    => ! empty( $_POST['use_fallback_brand_google'] ),
			'fallback_brand'               => $fb_brand,
			'override_brand'               => ! empty( $_POST['override_brand'] ),
			'brand_override_value'         => $this->post_text( 'brand_override_value', '', 70 ),
			'override_manufacturer'        => ! empty( $_POST['override_manufacturer'] ),
			'manufacturer_override_value'  => $this->post_text( 'manufacturer_override_value', '', 70 ),
			'disable_sale_price'           => ! empty( $_POST['disable_sale_price'] ),
			'default_google_cat_id'        => (string) preg_replace( '/\D+/', '', (string) ( $_POST['default_google_cat_id'] ?? '436' ) ),
			'label0_depth'                 => max( 1, min( 4, (int) ( $_POST['label0_depth'] ?? 2 ) ) ),
			'exclude_express_from_primary' => ! empty( $_POST['exclude_express_from_primary'] ),
			'arukereso_category_source'    => ( 'breadcrumb' === sanitize_key( (string) ( $_POST['arukereso_category_source'] ?? 'auto' ) ) ) ? 'breadcrumb' : 'auto',
			'free_shipping_threshold'      => max( 0, (int) ( $_POST['free_shipping_threshold'] ?? 0 ) ),
			'express_mode'                 => $express_mode,
			'express_slugs'                => $this->post_text( 'express_slugs' ),
			'express_delivery_time'        => $this->post_text( 'express_delivery_time', '3 munkanap' ),
			'standard_delivery_time'       => $this->post_text( 'standard_delivery_time', '15 munkanap' ),
			'nightly_hour'                 => max( 0, min( 23, (int) ( $_POST['nightly_hour'] ?? 2 ) ) ),
			'nightly_minute'               => max( 0, min( 59, (int) ( $_POST['nightly_minute'] ?? 30 ) ) ),
			'second_run_enabled'           => ! empty( $_POST['second_run_enabled'] ),
			'second_run_hour'              => max( 0, min( 23, (int) ( $_POST['second_run_hour'] ?? 14 ) ) ),
			'second_run_minute'            => max( 0, min( 59, (int) ( $_POST['second_run_minute'] ?? 0 ) ) ),
			'enable_google_local'          => ! empty( $_POST['enable_google_local'] ),
			'local_store_code'             => $local_code,
			'local_category_ids'           => $this->existing_product_cat_ids( xfw_sanitize_id_list( wp_unslash( $_POST['local_category_ids'] ?? array() ) ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- reduced to existing integer term IDs.
		);
		update_option( self::SETTINGS_OPT, $settings, false );

		// Any change to the local inventory set-up (off, incomplete, other store code or categories) withdraws the
		// published in-store stock right away; the next run publishes the new set.
		$local_changed = self::local_config( $settings ) !== $local_prev;
		$withdraw_ok   = true;
		if ( $local_changed || ! xfw_local_feed_ready( $settings ) ) {
			$withdraw_ok = $this->retire_local_feed();
		}
		if ( $local_changed && $withdraw_ok ) {
			// The published count and timestamp describe the old set-up: reset them until the next run.
			$st = get_option( self::STATE_OPT, array() );
			if ( is_array( $st ) ) {
				$st['last_items_google_local'] = 0;
				if ( isset( $st['last_ok_ts'] ) && is_array( $st['last_ok_ts'] ) ) {
					unset( $st['last_ok_ts']['google_local'] );
				}
				update_option( self::STATE_OPT, $st, false );
			}
		}

		// Reschedule both daily runs immediately with the updated times.
		$this->unschedule_hook( self::HOOK_NIGHTLY );
		$this->unschedule_hook( self::HOOK_SECOND );
		$this->ensure_nightly_scheduled();

		$args = array( 'page' => 'xml-feeds-woocommerce', 'xfw_saved' => 1 );
		if ( ! $withdraw_ok ) {
			$args['xfw_local_code'] = 'withdraw_failed';
		} elseif ( $code_bad ) {
			$args['xfw_local_code'] = 'invalid';
		} elseif ( $local_changed && xfw_local_feed_ready( $settings ) ) {
			$args['xfw_local_code'] = 'changed';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Save the per-category Google ID / Árukereső category / "never primary" table.
	 * A trailing sentinel field detects PHP max_input_vars truncation so a cut-off POST never wipes rows.
	 */
	public function handle_save_category_map(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'xml-feeds-woocommerce' ) );
		}
		check_admin_referer( 'xfw_save_category_map' );

		if ( empty( $_POST['xfw_catmap_complete'] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=xml-feeds-woocommerce&xfw_status=catmap_truncated#xfw-category-map' ) );
			exit;
		}

		$rows = isset( $_POST['xfw_cat'] ) && is_array( $_POST['xfw_cat'] ) ? wp_unslash( $_POST['xfw_cat'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field below.
		$map  = array();
		foreach ( $rows as $term_id => $row ) {
			$term_id = (int) $term_id;
			if ( $term_id <= 0 || ! is_array( $row ) ) {
				continue;
			}
			$g = substr( (string) preg_replace( '/\D+/', '', (string) ( $row['g'] ?? '' ) ), 0, 7 );
			$a = xfw_decode_plain( sanitize_text_field( (string) ( $row['a'] ?? '' ) ), 250 );
			$x = ! empty( $row['x'] );
			if ( '' !== $g || '' !== $a || $x ) {
				$map[ $term_id ] = array( 'g' => $g, 'a' => $a, 'x' => $x );
			}
		}
		update_option( self::CATMAP_OPT, $map, false );

		wp_safe_redirect( admin_url( 'admin.php?page=xml-feeds-woocommerce&xfw_status=catmap_saved#xfw-category-map' ) );
		exit;
	}

	/**
	 * All product categories in tree order with depth, for the mapping table.
	 *
	 * @return array<int, array{term:WP_Term, depth:int, path:string}>
	 */
	private function product_category_tree(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}
		$children = array();
		foreach ( $terms as $t ) {
			$children[ (int) $t->parent ][] = $t;
		}
		$out  = array();
		$walk = function ( int $parent_id, int $depth, array $path ) use ( &$walk, &$out, $children ): void {
			foreach ( $children[ $parent_id ] ?? array() as $t ) {
				$name  = xfw_decode_plain( $t->name );
				$p     = array_merge( $path, array( $name ) );
				$out[] = array( 'term' => $t, 'depth' => $depth, 'path' => implode( ' > ', $p ) );
				if ( $depth < 12 ) {
					$walk( (int) $t->term_id, $depth + 1, $p );
				}
			}
		};
		$walk( 0, 0, array() );
		return $out;
	}

	public function render_admin_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$settings     = $this->get_settings();
		$state        = get_option( self::STATE_OPT, array() );
		$state        = is_array( $state ) ? $state : array();
		$dir          = $this->feed_dir();
		$url          = $this->feed_url();
		$status       = isset( $_GET['xfw_status'] ) && is_string( $_GET['xfw_status'] ) ? sanitize_key( $_GET['xfw_status'] ) : '';
		$saved        = ! empty( $_GET['xfw_saved'] );
		$webp_ok      = $this->webp_conversion_supported();
		$xmlreader_ok = class_exists( 'XMLReader' );
		$mbstring_ok  = function_exists( 'mb_strlen' );
		$currency     = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : 'HUF';

		$fmt_next = static function ( $ts ): string {
			if ( true === $ts ) {
				return 'Running right now';
			}
			return ( is_int( $ts ) && $ts > 0 ) ? wp_date( 'Y-m-d H:i:s (T)', $ts ) : 'Not scheduled';
		};
		$next_str   = $fmt_next( $this->next_scheduled( self::HOOK_NIGHTLY ) );
		$second_str = ! empty( $settings['second_run_enabled'] ) ? $fmt_next( $this->next_scheduled( self::HOOK_SECOND ) ) : 'Disabled';
		$stalled    = ! empty( $state['running'] ) && ( time() - (int) ( $state['updated_at'] ?? 0 ) ) > self::STALL_SECONDS;
		$err_ids    = is_array( $state['last_error_products'] ?? null ) ? array_map( 'intval', $state['last_error_products'] ) : array();

		$ch_errors = is_array( $state['last_channel_errors'] ?? null ) ? $state['last_channel_errors'] : array();
		$skips     = is_array( $state['last_skips'] ?? null ) ? $state['last_skips'] : array();

		$feeds = array(
			'google'    => array( 'label' => 'Google Merchant Center',  'file' => 'google.xml',    'on' => ! empty( $settings['enable_google'] ),    'cnt' => (int) ( $state['last_items_google'] ?? 0 ) ),
			'facebook'  => array( 'label' => 'Meta / Facebook Catalog', 'file' => 'facebook.xml',  'on' => ! empty( $settings['enable_facebook'] ),  'cnt' => (int) ( $state['last_items_facebook'] ?? 0 ) ),
			'arukereso' => array( 'label' => 'Árukereső XML',           'file' => 'arukereso.xml', 'on' => ! empty( $settings['enable_arukereso'] ), 'cnt' => (int) ( $state['last_items_arukereso'] ?? 0 ) ),
			'google_local' => array( 'label' => 'Google local inventory', 'file' => self::channel_file( 'google_local' ), 'on' => xfw_local_feed_ready( $settings ), 'cnt' => (int) ( $state['last_items_google_local'] ?? 0 ) ),
		);
		$local_incomplete = ! empty( $settings['enable_google_local'] ) && ! xfw_local_feed_ready( $settings );
		?>
		<div class="wrap">
			<h1>XML Feeds for WooCommerce <small style="font-weight:400;color:#666;">v<?php echo esc_html( self::VERSION ); ?></small></h1>

			<?php if ( ! $xmlreader_ok || ! $mbstring_ok ) : ?>
				<div class="notice notice-error"><p><strong>Missing PHP extension:</strong> <?php echo ! $xmlreader_ok ? '<code>xmlreader</code> ' : ''; ?><?php echo ! $mbstring_ok ? '<code>mbstring</code> ' : ''; ?>must be enabled for safe XML validation and UTF-8 handling.</p></div>
			<?php endif; ?>
			<?php if ( ! $webp_ok && ! empty( $settings['convert_webp_for_meta'] ) ) : ?>
				<div class="notice notice-warning"><p><strong>WebP Conversion Unavailable:</strong> Neither PHP Imagick nor GD reports WebP read support on this server. WebP&rarr;JPEG caching will automatically be skipped during runs.</p></div>
			<?php endif; ?>
			<?php if ( ! empty( $settings['enable_arukereso'] ) && 'HUF' !== $currency ) : ?>
				<div class="notice notice-warning"><p><strong>Árukereső Currency Notice:</strong> Store currency is <code><?php echo esc_html( $currency ); ?></code>. Árukereső requires <code>HUF</code> and will be skipped automatically.</p></div>
			<?php endif; ?>
			<?php if ( $local_incomplete ) : ?>
				<div class="notice notice-warning"><p><strong>Google local inventory is switched on but not generated:</strong> enter the store code from your Google Business Profile and select at least one in-store category under <em>Settings &rarr; Google Local Inventory</em>.</p></div>
			<?php endif; ?>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p>Settings saved and nightly schedule updated.</p></div>
			<?php endif; ?>
			<?php $local_notice = isset( $_GET['xfw_local_code'] ) && is_string( $_GET['xfw_local_code'] ) ? sanitize_key( $_GET['xfw_local_code'] ) : ''; ?>
			<?php if ( 'withdraw_failed' === $local_notice ) : ?>
				<div class="notice notice-error"><p><strong>Settings saved, but the published local inventory could not be withdrawn.</strong> The live <code><?php echo esc_html( self::channel_file( 'google_local' ) ); ?></code> may still list in-store stock — see WooCommerce &rarr; Status &rarr; Logs (source <code><?php echo esc_html( self::AS_GROUP ); ?></code>) and save again.</p></div>
			<?php elseif ( 'invalid' === $local_notice ) : ?>
				<div class="notice notice-error"><p><strong>Store code not saved:</strong> it must be 1–64 characters (no control characters), exactly as in your Google Business Profile.</p></div>
			<?php elseif ( 'changed' === $local_notice ) : ?>
				<div class="notice notice-info is-dismissible"><p>Local inventory settings changed: the published in-store stock was withdrawn (reported <code>out_of_stock</code>). Click <strong>Generate Feeds Now</strong> to publish the new set, or wait for the next scheduled run.</p></div>
			<?php endif; ?>
			<?php if ( 'started' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p>Batch feed generation started (50 parent products/batch). Refresh in 1–3 minutes to see updated XML files.</p></div>
			<?php elseif ( 'already_running' === $status ) : ?>
				<div class="notice notice-warning is-dismissible"><p>A feed generation run is already in progress.</p></div>
			<?php elseif ( 'aborted' === $status ) : ?>
				<div class="notice notice-info is-dismissible"><p>Active run aborted and lock cleared. Previous live XML feeds remain untouched.</p></div>
			<?php elseif ( 'no_channels' === $status ) : ?>
				<div class="notice notice-warning is-dismissible"><p>Enable at least one channel before running generation.</p></div>
			<?php elseif ( 'catmap_saved' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p>Category mapping saved. It applies from the next feed run.</p></div>
			<?php elseif ( 'catmap_truncated' === $status ) : ?>
				<div class="notice notice-error"><p>Category mapping NOT saved: the form was truncated by PHP <code>max_input_vars</code> (<?php echo (int) ini_get( 'max_input_vars' ); ?>). Raise <code>max_input_vars</code> on the server and save again.</p></div>
			<?php elseif ( 'failed' === $status ) : ?>
				<div class="notice notice-error is-dismissible"><p>Could not start generation. Check directory permissions (<code>xml-feeds</code>, <code>jpg</code>, <code>runs</code>), <code>XMLReader</code>, and WooCommerce &rarr; Status &rarr; Logs.</p></div>
			<?php endif; ?>

			<div class="card" style="max-width:980px;padding:16px 20px;margin-top:14px;">
				<h2 style="margin-top:0;">Generation Status &amp; Schedule</h2>
				<p>
					<strong>Status:</strong>
					<?php if ( ! empty( $state['running'] ) ) : ?>
						<span style="color:#b45309;font-weight:700;">Running…</span>
						(batch <?php echo (int) ( $state['batches_done'] ?? 0 ); ?> / <?php echo (int) ( $state['total_batches'] ?? 0 ); ?>, WebP&rarr;JPG this run: <?php echo (int) ( $state['run_webp_converted'] ?? 0 ); ?> ok / <?php echo (int) ( $state['run_webp_failed'] ?? 0 ); ?> failed)
						<?php if ( $stalled ) : ?>
							<br /><span style="color:#b91c1c;">No progress for <?php echo (int) floor( ( time() - (int) ( $state['updated_at'] ?? 0 ) ) / 60 ); ?> minutes. If a batch crashed, the run is auto-reset after <?php echo (int) ( self::STALL_SECONDS / 60 ); ?> minutes without a queued batch; otherwise check the system cron below.</span>
						<?php endif; ?>
					<?php else : ?>
						<span style="color:#047857;font-weight:700;">Idle / Ready</span>
					<?php endif; ?>
				</p>
				<p>
					<strong>Last successful publish:</strong> <?php echo esc_html( '' !== (string) ( $state['last_finished'] ?? '' ) ? (string) $state['last_finished'] : 'Never' ); ?>
					<?php if ( ! empty( $state['last_duration'] ) ) : ?>
						(<?php echo (int) $state['last_duration']; ?>s | WebP&rarr;JPG: <?php echo (int) ( $state['last_webp_converted'] ?? 0 ); ?> ok, <?php echo (int) ( $state['last_webp_failed'] ?? 0 ); ?> failed)
					<?php endif; ?>
				</p>
				<?php if ( ! empty( $skips ) ) : ?>
					<p style="font-size:12.5px;color:#555;">
						<strong>Last run skip breakdown:</strong>
						Stock=<?php echo (int) ( $skips['skipped_stock'] ?? 0 ); ?>,
						No price=<?php echo (int) ( $skips['skipped_price'] ?? 0 ); ?>,
						No image=<?php echo (int) ( $skips['skipped_image'] ?? 0 ); ?>,
						Hidden/other type=<?php echo (int) ( $skips['skipped_type'] ?? 0 ); ?>,
						FB WebP skipped=<?php echo (int) ( $skips['skipped_fb_webp'] ?? 0 ); ?>,
						Errors=<?php echo (int) ( $skips['skipped_error'] ?? 0 ); ?>
						<?php if ( ! empty( $err_ids ) ) : ?>
							(product IDs: <?php echo esc_html( implode( ', ', $err_ids ) ); ?> — details in WooCommerce &rarr; Status &rarr; Logs, source <code><?php echo esc_html( self::AS_GROUP ); ?></code>)
						<?php endif; ?>
					</p>
				<?php endif; ?>
				<p><strong>Next automatic nightly run:</strong> <?php echo esc_html( $next_str ); ?></p>
				<p><strong>Next second daily run:</strong> <?php echo esc_html( $second_str ); ?></p>
				<?php if ( ! empty( $state['last_error'] ) ) : ?>
					<p style="color:#b91c1c;"><strong>Last channel/run error:</strong> <?php echo esc_html( (string) $state['last_error'] ); ?></p>
				<?php endif; ?>

				<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:12px;">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;align-items:center;gap:12px;">
						<?php wp_nonce_field( 'xfw_trigger_now' ); ?>
						<input type="hidden" name="action" value="xfw_trigger_now" />
						<button type="submit" class="button button-primary">Generate Feeds Now</button>
						<label style="font-size:12.5px;color:#555;">
							<input type="checkbox" name="xfw_force_override" value="1" /> Allow &gt;70% drop / empty publish on this run
						</label>
					</form>
					<?php if ( ! empty( $state['running'] ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'xfw_abort_run' ); ?>
							<input type="hidden" name="action" value="xfw_abort_run" />
							<button type="submit" class="button button-secondary">Abort / Reset Stuck Run</button>
						</form>
					<?php endif; ?>
				</div>
			</div>

			<div class="card" style="max-width:980px;padding:16px 20px;margin-top:14px;">
				<h2 style="margin-top:0;">Live Feed URLs</h2>
				<table class="widefat striped">
					<thead>
						<tr><th>Channel</th><th>Enabled</th><th>Feed URL</th><th>Offers</th><th>Size</th><th>Last Published</th><th>Note</th></tr>
					</thead>
					<tbody>
						<?php
						foreach ( $feeds as $ch_key => $info ) :
							$fpath  = $dir . '/' . $info['file'];
							$furl   = $url . '/' . $info['file'];
							$exists = file_exists( $fpath );
							$err    = (string) ( $ch_errors[ $ch_key ] ?? '' );
							?>
							<tr>
								<td><strong><?php echo esc_html( $info['label'] ); ?></strong></td>
								<?php if ( 'google_local' === $ch_key && ! $info['on'] ) : ?>
									<?php $claims = $this->local_file_in_stock_count(); ?>
									<td>
										<?php echo $local_incomplete ? '<span style="color:#b45309;">Not configured</span>' : 'No'; ?>
										<?php if ( $claims > 0 ) : ?>
											<br /><span style="color:#b91c1c;font-weight:600;">Live file still lists <?php echo (int) $claims; ?> in-store offers — withdrawal failed, see WooCommerce &rarr; Status &rarr; Logs</span>
										<?php elseif ( 0 === $claims ) : ?>
											<br /><span style="color:#555;">(withdrawn)</span>
										<?php endif; ?>
									</td>
								<?php else : ?>
									<td><?php echo $info['on'] ? 'Yes' : ( $exists ? '<span style="color:#b45309;">No (stale XML on disk)</span>' : 'No' ); ?></td>
								<?php endif; ?>
								<td><a href="<?php echo esc_url( $furl ); ?>" target="_blank" rel="noopener"><code><?php echo esc_html( $furl ); ?></code></a></td>
								<td><?php echo ( $info['cnt'] > 0 || ( 'google_local' === $ch_key && $info['on'] && $this->channel_last_ok_ts( $state, $ch_key ) > 0 ) ) ? (int) $info['cnt'] : '-'; ?></td>
								<td><?php echo $exists ? esc_html( size_format( (int) filesize( $fpath ) ) ) : '<em>Not generated yet</em>'; ?></td>
								<?php $ok_ts = $this->channel_last_ok_ts( $state, $ch_key ); ?>
								<td<?php echo ( $info['on'] && $ok_ts > 0 && ( time() - $ok_ts ) > self::STALE_FEED_SECONDS ) ? ' style="color:#b91c1c;font-weight:600;"' : ''; ?>><?php echo $ok_ts > 0 ? esc_html( wp_date( 'Y-m-d H:i:s', $ok_ts ) ) : '-'; ?></td>
								<td style="font-size:12px;color:#b91c1c;"><?php echo esc_html( $err ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<div class="card" style="max-width:980px;padding:16px 20px;margin-top:14px;">
				<h2 style="margin-top:0;">Settings</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'xfw_save_settings' ); ?>
					<input type="hidden" name="action" value="xfw_save_settings" />
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">Enabled Channels</th>
							<td>
								<label><input type="checkbox" name="enable_google" value="1" <?php checked( ! empty( $settings['enable_google'] ) ); ?> /> Google Merchant Center (<code>google.xml</code>)</label><br />
								<label><input type="checkbox" name="enable_facebook" value="1" <?php checked( ! empty( $settings['enable_facebook'] ) ); ?> /> Meta / Facebook Catalog (<code>facebook.xml</code>)</label><br />
								<label><input type="checkbox" name="enable_arukereso" value="1" <?php checked( ! empty( $settings['enable_arukereso'] ) ); ?> /> Árukereső (<code>arukereso.xml</code>, HUF only)</label>
							</td>
						</tr>
						<tr>
							<th scope="row">Availability Rules</th>
							<td>
								<label><input type="checkbox" name="include_backorder" value="1" <?php checked( ! empty( $settings['include_backorder'] ) ); ?> /> Include <code>onbackorder</code> items (Google <code>backorder</code> + 14-day <code>availability_date</code>, Meta <code>available for order</code>)</label><br />
								<label><input type="checkbox" name="include_outofstock" value="1" <?php checked( ! empty( $settings['include_outofstock'] ) ); ?> /> Include <code>outofstock</code> items in Google &amp; Meta (always excluded from Árukereső)</label>
							</td>
						</tr>
						<tr>
							<th scope="row">Images</th>
							<td>
								<label><input type="checkbox" name="strip_cdn_image_urls" value="1" <?php checked( ! empty( $settings['strip_cdn_image_urls'] ) ); ?> /> Use origin media URLs instead of image-CDN rewrites (Optimole, Jetpack Photon)</label>
								<p class="description">Recommended: CDN URLs carry a cache-buster that changes on every CDN purge, which re-triggers image review for every item.</p>
								<label><input type="checkbox" name="convert_webp_for_meta" value="1" <?php checked( ! empty( $settings['convert_webp_for_meta'] ) ); ?> /> Convert local <code>.webp</code> images to cached <code>.jpg</code> files for Meta &amp; Árukereső</label><br />
								<label style="display:inline-block;margin-top:6px;">On conversion failure (Meta):
									<select name="webp_failure_policy">
										<option value="skip" <?php selected( $settings['webp_failure_policy'], 'skip' ); ?>>Try gallery JPEG, otherwise skip from Meta</option>
										<option value="fallback_original" <?php selected( $settings['webp_failure_policy'], 'fallback_original' ); ?>>Try gallery JPEG, otherwise fall back to original URL</option>
									</select>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row">Prices</th>
							<td>
								<label><input type="checkbox" name="disable_sale_price" value="1" <?php checked( ! empty( $settings['disable_sale_price'] ) ); ?> /> <strong>Disable sale prices in every feed</strong></label>
								<p class="description">When on, no <code>g:sale_price</code> / <code>sale_price_effective_date</code> is emitted anywhere; <code>g:price</code> is the product's current price (the sale price if it is on sale, otherwise the regular price). Árukereső always receives the current price. <code>custom_label_2</code> still shows <code>On Sale</code> / <code>Regular</code> for campaign segmentation only (never shown to shoppers).</p>
							</td>
						</tr>
						<tr>
							<th scope="row">Brand &amp; Manufacturer Overrides</th>
							<td>
								<label><input type="checkbox" name="override_brand" value="1" <?php checked( ! empty( $settings['override_brand'] ) ); ?> /> <strong>Override the brand of every product</strong> (Google &amp; Meta <code>g:brand</code>) with:</label>
								<input type="text" name="brand_override_value" class="regular-text" maxlength="70" value="<?php echo esc_attr( (string) $settings['brand_override_value'] ); ?>" placeholder="<?php echo esc_attr( (string) $settings['fallback_brand'] ); ?>" /><br />
								<label style="display:inline-block;margin-top:8px;"><input type="checkbox" name="override_manufacturer" value="1" <?php checked( ! empty( $settings['override_manufacturer'] ) ); ?> /> <strong>Override the manufacturer of every product</strong> (Árukereső <code>&lt;manufacturer&gt;</code>) with:</label>
								<input type="text" name="manufacturer_override_value" class="regular-text" maxlength="70" value="<?php echo esc_attr( (string) $settings['manufacturer_override_value'] ); ?>" placeholder="<?php echo esc_attr( (string) $settings['fallback_brand'] ); ?>" />
								<p class="description">Overrides ignore brand taxonomy terms. An enabled override with an empty value uses the Fallback Brand. Note: Google checks GTINs against the brand registered for them — overriding the brand on products with real manufacturer GTINs can cause mismatch warnings.</p>
							</td>
						</tr>
						<tr>
							<th scope="row">GTIN, MPN &amp; Brand</th>
							<td>
								<label><input type="checkbox" name="use_sku_as_gtin" value="1" <?php checked( ! empty( $settings['use_sku_as_gtin'] ) ); ?> /> Also validate WooCommerce <code>SKU</code> as GS1 GTIN-12/13/14 (opt-in; leave off if you use numeric internal SKUs)</label><br />
								<label><input type="checkbox" name="emit_sku_as_mpn" value="1" <?php checked( ! empty( $settings['emit_sku_as_mpn'] ) ); ?> /> Emit offer SKU as <code>g:mpn</code> / Árukereső <code>ProductNumber</code> (enable only if SKUs are genuine manufacturer part numbers)</label><br />
								<label><input type="checkbox" name="use_fallback_brand_google" value="1" <?php checked( ! empty( $settings['use_fallback_brand_google'] ) ); ?> /> Also emit Fallback Brand in Google feed when no brand taxonomy term is assigned</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_fallback_brand">Fallback Brand</label></th>
							<td><input type="text" id="xfw_fallback_brand" name="fallback_brand" class="regular-text" value="<?php echo esc_attr( (string) $settings['fallback_brand'] ); ?>" /> <span class="description">Used when a product has no brand term (Meta &amp; Árukereső always, Google when enabled above); never saved empty.</span></td>
						</tr>
						<tr>
							<th scope="row">Categories</th>
							<td>
								<label for="xfw_default_gcat">Default Google Taxonomy ID:</label>
								<input type="text" id="xfw_default_gcat" name="default_google_cat_id" class="small-text" value="<?php echo esc_attr( (string) $settings['default_google_cat_id'] ); ?>" /> <span class="description">Used when neither the category mapping below nor the name/category matcher finds a type. Default: <code>436</code> (Furniture).</span><br />
								<label style="display:inline-block;margin-top:6px;"><code>custom_label_0</code> category level:
									<select name="label0_depth">
										<?php foreach ( array( 1 => 'Top level (e.g. Bútorok)', 2 => 'Second level (e.g. Ágyak, Székek)', 3 => 'Third level', 4 => 'Fourth level' ) as $lv => $lv_label ) : ?>
											<option value="<?php echo (int) $lv; ?>" <?php selected( (int) $settings['label0_depth'], $lv ); ?>><?php echo esc_html( $lv_label ); ?></option>
										<?php endforeach; ?>
									</select>
								</label><br />
								<label style="display:inline-block;margin-top:6px;"><input type="checkbox" name="exclude_express_from_primary" value="1" <?php checked( ! empty( $settings['exclude_express_from_primary'] ) ); ?> /> Never use express/merchandising categories (matching the express slug keywords below) as a product's primary category when it has another category</label><br />
								<label style="display:inline-block;margin-top:6px;">Árukereső <code>&lt;category&gt;</code> when not set in Category Mapping:
									<select name="arukereso_category_source">
										<option value="auto" <?php selected( $settings['arukereso_category_source'], 'auto' ); ?>>Official Árukereső category from product type (e.g. Bútor, lakberendezés &gt; Konyhabútorok, étkezőbútorok &gt; Étkezőszék) — recommended</option>
										<option value="breadcrumb" <?php selected( $settings['arukereso_category_source'], 'breadcrumb' ); ?>>Shop category breadcrumb (e.g. Bútorok &gt; Székek &gt; Hajlított székek)</option>
									</select>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_free_thresh">Free Shipping Threshold (&gt;=)</label></th>
							<td><input type="number" min="0" id="xfw_free_thresh" name="free_shipping_threshold" class="small-text" value="<?php echo (int) $settings['free_shipping_threshold']; ?>" /> <span class="description">Emits <code>&lt;delivery_cost&gt;Free&lt;/delivery_cost&gt;</code> in Árukereső and <code>Free Shipping Tier</code> in <code>custom_label_1</code> (0 = disabled).</span></td>
						</tr>
						<tr>
							<th scope="row">Express Delivery Detection</th>
							<td>
								<select name="express_mode">
									<option value="category" <?php selected( $settings['express_mode'], 'category' ); ?>>Express category (slug keywords below)</option>
									<option value="stock" <?php selected( $settings['express_mode'], 'stock' ); ?>>Managed stock quantity &gt; 0 (per variation)</option>
									<option value="category_and_stock" <?php selected( $settings['express_mode'], 'category_and_stock' ); ?>>Express category AND stock &gt; 0</option>
									<option value="category_or_stock" <?php selected( $settings['express_mode'], 'category_or_stock' ); ?>>Express category OR stock &gt; 0</option>
								</select>
								<p class="description">Drives Árukereső <code>delivery_time</code> and <code>custom_label_3</code>. Category mode marks every variation of an express product as express; stock mode only marks offers with managed stock on hand.</p>
								<label for="xfw_express_slugs">Express category slug keywords:</label>
								<input type="text" id="xfw_express_slugs" name="express_slugs" class="regular-text" value="<?php echo esc_attr( (string) $settings['express_slugs'] ); ?>" /> <span class="description">Comma-separated slug tokens (e.g. <code>azonnal,expressz,raktar</code>). Negated slugs like <code>raktaron-kivul</code> are automatically ignored.</span>
							</td>
						</tr>
						<tr>
							<th scope="row">Google Local Inventory</th>
							<td>
								<?php $local_selected = array_flip( (array) $settings['local_category_ids'] ); ?>
								<label><input type="checkbox" name="enable_google_local" value="1" <?php checked( ! empty( $settings['enable_google_local'] ) ); ?> /> Generate <code><?php echo esc_html( self::channel_file( 'google_local' ) ); ?></code> (in-store stock for one store)</label>
								<p style="margin:8px 0 4px;"><label for="xfw_local_store_code">Store code:</label>
								<input type="text" id="xfw_local_store_code" name="local_store_code" class="regular-text" style="width:220px;" value="<?php echo esc_attr( (string) $settings['local_store_code'] ); ?>" />
								<span class="description">Exactly as set in your Google Business Profile (case-sensitive, max 64 characters; Merchant Center &rarr; Settings &rarr; Business info &rarr; Stores).</span></p>
								<label for="xfw_local_cats">In-store categories (subcategories included):</label><br />
								<select id="xfw_local_cats" name="local_category_ids[]" multiple size="8" style="min-width:420px;max-width:100%;">
									<?php foreach ( $this->product_category_tree() as $row ) : ?>
										<?php $tid = (int) $row['term']->term_id; ?>
										<option value="<?php echo (int) $tid; ?>" title="<?php echo esc_attr( $row['path'] ); ?>" <?php selected( isset( $local_selected[ $tid ] ) ); ?>><?php echo esc_html( str_repeat( '— ', (int) $row['depth'] ) . xfw_decode_plain( $row['term']->name ) . ' (' . (int) $row['term']->count . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description">Lists every in-stock offer of these categories for the store code, with <code>g:quantity</code> when stock is managed (1–2 = <code>limited_availability</code>; 0 or unknown = not listed). Variations are listed only when they manage their own stock. Prices come from the primary Google feed. Offers that drop out (sold, removed, setting changed or switched off) are reported <code>out_of_stock</code> for 14 days instead of keeping stale stock. Add the URL in Merchant Center as a <em>local product inventory</em> data source; to stop for good, switch this off, wait for one Merchant Center fetch of the <code>out_of_stock</code> records, then remove the data source.</p>
							</td>
						</tr>
						<tr>
							<th scope="row">Árukereső Max Delivery Time</th>
							<td>
								Express: <input type="text" name="express_delivery_time" class="regular-text" style="width:160px;" value="<?php echo esc_attr( (string) $settings['express_delivery_time'] ); ?>" />
								&nbsp;&nbsp;Standard: <input type="text" name="standard_delivery_time" class="regular-text" style="width:160px;" value="<?php echo esc_attr( (string) $settings['standard_delivery_time'] ); ?>" />
								<p class="description">A single maximum per Árukereső rules (e.g. <code>3 munkanap</code>, <code>14 munkanap</code> — not ranges). Árukereső buckets: 1 = Raktáron, ≤3, ≤7 (max 1 hét), ≤14 (max 2 hét), more = min 2 hét.</p>
							</td>
						</tr>
						<tr>
							<th scope="row">Schedule (Site Timezone)</th>
							<td>
								Nightly run:
								<input type="number" min="0" max="23" name="nightly_hour" style="width:65px;" value="<?php echo (int) $settings['nightly_hour']; ?>" /> :
								<input type="number" min="0" max="59" name="nightly_minute" style="width:65px;" value="<?php echo (int) $settings['nightly_minute']; ?>" />
								<span class="description">Avoid 02:00–02:59 if you need exact wall-clock timing on the spring DST day.</span><br />
								<label style="display:inline-block;margin-top:8px;"><input type="checkbox" name="second_run_enabled" value="1" <?php checked( ! empty( $settings['second_run_enabled'] ) ); ?> /> Second daily run at</label>
								<input type="number" min="0" max="23" name="second_run_hour" style="width:65px;" value="<?php echo (int) $settings['second_run_hour']; ?>" /> :
								<input type="number" min="0" max="59" name="second_run_minute" style="width:65px;" value="<?php echo (int) $settings['second_run_minute']; ?>" />
								<p class="description">E.g. 14:00 so Árukereső's daily 16:00 download sees same-day prices and stock.</p>
							</td>
						</tr>
					</table>
					<?php submit_button( 'Save Settings' ); ?>
				</form>
			</div>

			<?php
			$tree       = $this->product_category_tree();
			$cat_map    = $this->get_category_map();
			$gt_labels  = xfw_google_taxonomy_labels();
			$default_id = '' !== (string) $settings['default_google_cat_id'] ? (string) $settings['default_google_cat_id'] : '436';
			$express_kw = array_filter( array_map( 'trim', explode( ',', strtolower( (string) $settings['express_slugs'] ) ) ) );
			$max_vars   = (int) ini_get( 'max_input_vars' );
			$inherit_g  = array();
			$inherit_a  = array();
			$inherit_x  = array();
			?>
			<div class="card" id="xfw-category-map" style="max-width:1200px;padding:16px 20px;margin-top:14px;">
				<h2 style="margin-top:0;">Category Mapping</h2>
				<p>
					Set the Google product category (numeric ID) and the Árukereső category per shop category. Subcategories inherit from their parent when left empty.
					Empty rows fall back to automatic detection from the product name and category path (shown as <em>auto</em>); the automatic Árukereső category is picked per product from its detected type, so the value shown here is only indicative.
					<strong>Map the specific type categories</strong> (e.g. <em>Ágyak</em>, <em>Székek</em>, <em>Fotelek</em>) rather than a catch-all parent such as <em>Bútorok</em>: a parent's mapping applies to every subcategory and replaces automatic detection for all of them.
					Tick <strong>Never primary</strong> for merchandising/collection categories (e.g. <em>Azonnal elvihető bútorok</em>, <em>Bútor kollekciók</em> — subcategories included) so the product's real type category is used for <code>product_type</code>, <code>custom_label_0</code> and Árukereső <code>category</code>.
					Google IDs: <a href="https://www.google.com/basepages/producttype/taxonomy-with-ids.en-US.txt" target="_blank" rel="noopener">official taxonomy list</a>.
				</p>
				<?php if ( empty( $tree ) ) : ?>
					<p><em>No product categories found.</em></p>
				<?php else : ?>
					<?php if ( $max_vars > 0 && ( count( $tree ) * 3 + 10 ) > $max_vars ) : ?>
						<div class="notice notice-warning inline"><p>This table has <?php echo (int) count( $tree ); ?> categories; PHP <code>max_input_vars</code> is <?php echo (int) $max_vars; ?>. If saving reports truncation, raise <code>max_input_vars</code>.</p></div>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'xfw_save_category_map' ); ?>
						<input type="hidden" name="action" value="xfw_save_category_map" />
						<datalist id="xfw-gtax">
							<?php foreach ( $gt_labels as $gid => $glabel ) : ?>
								<option value="<?php echo esc_attr( (string) $gid ); ?>"><?php echo esc_html( $glabel ); ?></option>
							<?php endforeach; ?>
						</datalist>
						<table class="widefat striped" style="margin-top:8px;">
							<thead>
								<tr><th style="width:30%;">Shop category</th><th style="width:6%;">Products</th><th style="width:24%;">Google taxonomy ID</th><th style="width:32%;">Árukereső category</th><th style="width:8%;">Never primary</th></tr>
							</thead>
							<tbody>
								<?php
								foreach ( $tree as $row ) :
									$t      = $row['term'];
									$tid    = (int) $t->term_id;
									$pid    = (int) $t->parent;
									$m      = $cat_map[ $tid ] ?? array( 'g' => '', 'a' => '', 'x' => false );
									$own_g  = (string) $m['g'];
									$own_a  = (string) $m['a'];
									$par_g  = $inherit_g[ $pid ] ?? '';
									$par_a  = $inherit_a[ $pid ] ?? '';
									$par_x  = ! empty( $inherit_x[ $pid ] );
									$inherit_g[ $tid ] = '' !== $own_g ? $own_g : $par_g;
									$inherit_a[ $tid ] = '' !== $own_a ? $own_a : $par_a;
									$inherit_x[ $tid ] = $par_x || ! empty( $m['x'] );
									$auto_g = '' !== $par_g ? $par_g : xfw_match_google_taxonomy_id( $row['path'], '', $default_id );
									$eff_g  = '' !== $own_g ? $own_g : $auto_g;
									$is_merch = ! empty( $settings['exclude_express_from_primary'] ) && xfw_slug_matches_express( array( (string) $t->slug ), $express_kw );
									?>
									<tr>
										<td style="padding-left:<?php echo (int) ( 8 + 18 * $row['depth'] ); ?>px;">
											<?php echo esc_html( xfw_decode_plain( $t->name ) ); ?>
											<?php if ( $row['depth'] > 0 ) : ?><br /><span style="font-size:11px;color:#777;"><?php echo esc_html( $row['path'] ); ?></span><?php endif; ?>
										</td>
										<td><?php echo (int) $t->count; ?></td>
										<td>
											<input type="text" inputmode="numeric" pattern="[0-9]*" list="xfw-gtax" name="xfw_cat[<?php echo (int) $tid; ?>][g]" value="<?php echo esc_attr( $own_g ); ?>" placeholder="<?php echo esc_attr( ( '' !== $par_g ? 'inherits ' : 'auto ' ) . $auto_g ); ?>" style="width:110px;" />
											<br /><span style="font-size:11px;color:<?php echo '' !== $own_g ? '#047857' : '#777'; ?>;"><?php echo esc_html( ( '' !== $own_g ? '' : ( '' !== $par_g ? 'inherited: ' : 'auto: ' ) ) . ( $gt_labels[ $eff_g ] ?? ( 'ID ' . $eff_g ) ) ); ?></span>
										</td>
										<?php
										$auto_a = '';
										if ( '' === $par_a && 'breadcrumb' !== $settings['arukereso_category_source'] ) {
											$auto_a = xfw_arukereso_default_category( $eff_g, xfw_decode_plain( $t->name ), $row['path'] );
										}
										$eff_a = '' !== $own_a ? $own_a : ( '' !== $par_a ? $par_a : ( '' !== $auto_a ? $auto_a : $row['path'] ) );
										?>
										<td>
											<input type="text" name="xfw_cat[<?php echo (int) $tid; ?>][a]" value="<?php echo esc_attr( $own_a ); ?>" placeholder="<?php echo esc_attr( $eff_a ); ?>" style="width:100%;" maxlength="250" />
											<br /><span style="font-size:11px;color:<?php echo '' !== $own_a ? '#047857' : '#777'; ?>;"><?php echo esc_html( '' !== $own_a ? 'set' : ( '' !== $par_a ? 'inherited' : ( '' !== $auto_a ? 'auto (per product type; products may differ)' : 'shop breadcrumb' ) ) ); ?></span>
										</td>
										<td style="text-align:center;">
											<input type="checkbox" name="xfw_cat[<?php echo (int) $tid; ?>][x]" value="1" <?php checked( ! empty( $m['x'] ) ); ?> />
											<?php if ( $par_x ) : ?><br /><span style="font-size:11px;color:#777;">inherited</span><?php elseif ( $is_merch ) : ?><br /><span style="font-size:11px;color:#777;">auto (express)</span><?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						<input type="hidden" name="xfw_catmap_complete" value="1" />
						<?php submit_button( 'Save Category Mapping' ); ?>
					</form>
				<?php endif; ?>
			</div>

			<div class="card" style="max-width:980px;padding:16px 20px;margin-top:14px;">
				<h2 style="margin-top:0;">Reliable Nightly Runner (System Cron)</h2>
				<p>Configure a 5-minute OS cron job (<code>*/5 * * * *</code>) on your host so Action Scheduler runs promptly overnight:</p>
				<code style="display:block;padding:10px;background:#f6f7f7;word-break:break-all;">wp --path=<?php echo esc_html( rtrim( ABSPATH, '/' ) ); ?> action-scheduler run &gt;/dev/null 2&gt;&amp;1</code>
				<p style="margin-top:8px;font-size:12.5px;color:#555;">Or without WP-CLI (e.g. shared hosting):</p>
				<code style="display:block;padding:10px;background:#f6f7f7;word-break:break-all;">/usr/bin/php <?php echo esc_html( ABSPATH ); ?>wp-cron.php &gt;/dev/null 2&gt;&amp;1</code>
			</div>
		</div>
		<?php
	}
}

register_activation_hook( __FILE__, array( 'XFW_XML_Feeds_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'XFW_XML_Feeds_Plugin', 'deactivate' ) );

XFW_XML_Feeds_Plugin::instance();
