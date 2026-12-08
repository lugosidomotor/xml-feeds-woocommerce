<?php
/**
 * Plugin Name: XML Feeds for WooCommerce
 * Plugin URI: https://github.com/lugosidomotor/xml-feeds-woocommerce
 * Description: Lightweight, zero-dependency XML product feed generator for WooCommerce (Google Merchant Center, Meta/Facebook Catalog with local WebP-to-JPEG cache, and Árukereső).
 * Version: 1.1.0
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

	public const VERSION             = '1.1.0';
	public const BATCH_SIZE          = 50;
	public const MAX_WEBP_PER_BATCH  = 25;
	public const MAX_DEFERS_PER_RUN  = 10;
	public const MAX_GD_PIXELS       = 25000000;
	public const LOCK_TTL_SECONDS    = 2700;
	public const SETTINGS_OPT        = 'xfw_settings';
	public const STATE_OPT           = 'xfw_run_state';
	public const LOCK_OPT            = 'xfw_run_lock';
	public const HOOK_NIGHTLY        = 'xfw_nightly_start';
	public const HOOK_BATCH          = 'xfw_run_batch';
	public const AS_GROUP            = 'xml-feeds-woocommerce';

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
		add_action( self::HOOK_BATCH, array( $this, 'process_batch' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ), 60 );
		add_action( 'admin_notices', array( $this, 'render_stale_admin_notice' ) );
		add_action( 'admin_post_xfw_trigger_now', array( $this, 'handle_manual_trigger' ) );
		add_action( 'admin_post_xfw_abort_run', array( $this, 'handle_abort_trigger' ) );
		add_action( 'admin_post_xfw_save_settings', array( $this, 'handle_save_settings' ) );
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
		wp_clear_scheduled_hook( self::HOOK_NIGHTLY );
		wp_clear_scheduled_hook( self::HOOK_BATCH );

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
	public function get_settings(): array {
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
			'use_fallback_brand_google' => false,
			'fallback_brand'            => $site_name,
			'default_google_cat_id'     => '436',
			'free_shipping_threshold'   => 800000,
			'express_slugs'             => 'azonnal,expressz,raktar',
			'express_delivery_time'     => '3 munkanap',
			'standard_delivery_time'    => '15 munkanap',
			'nightly_hour'              => 2,
			'nightly_minute'            => 30,
		);
		$saved = get_option( self::SETTINGS_OPT, array() );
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
		return $merged;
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
		return ( false !== $updated );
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

	private function category_info( WC_Product $parent, array $settings ): array {
		$chosen_cat       = null;
		$chosen_ancestors = array();
		$all_slugs        = array();

		$all_cats = wp_get_post_terms( $parent->get_id(), 'product_cat' );
		if ( is_wp_error( $all_cats ) ) {
			$all_cats = array();
		}
		foreach ( $all_cats as $c ) {
			$all_slugs[] = strtolower( (string) $c->slug );
		}

		// Primary category support: Yoast SEO, then Rank Math.
		$primary_id = 0;
		if ( class_exists( 'WPSEO_Primary_Term' ) ) {
			$primary    = new WPSEO_Primary_Term( 'product_cat', $parent->get_id() );
			$primary_id = (int) $primary->get_primary_term();
		}
		if ( $primary_id <= 0 ) {
			$rm_id = (int) get_post_meta( $parent->get_id(), 'rank_math_primary_product_cat', true );
			if ( $rm_id > 0 ) {
				$primary_id = $rm_id;
			}
		}
		if ( $primary_id > 0 ) {
			$pterm = get_term( $primary_id, 'product_cat' );
			if ( $pterm instanceof WP_Term && ! is_wp_error( $pterm ) ) {
				$chosen_cat       = $pterm;
				$chosen_ancestors = get_ancestors( $pterm->term_id, 'product_cat' );
			}
		}

		if ( null === $chosen_cat && ! empty( $all_cats ) ) {
			$max_depth = -1;
			foreach ( $all_cats as $cat ) {
				$ancs  = get_ancestors( $cat->term_id, 'product_cat' );
				$depth = count( $ancs );
				if ( $depth > $max_depth ) {
					$max_depth        = $depth;
					$chosen_cat       = $cat;
					$chosen_ancestors = $ancs;
				}
			}
		}

		$path_names = array();
		if ( $chosen_cat instanceof WP_Term ) {
			foreach ( array_reverse( $chosen_ancestors ) as $aid ) {
				$anc = get_term( $aid, 'product_cat' );
				if ( $anc instanceof WP_Term && ! is_wp_error( $anc ) ) {
					$decoded = xfw_decode_plain( $anc->name );
					if ( '' !== $decoded ) {
						$path_names[] = $decoded;
					}
				}
			}
			$leaf_name = xfw_decode_plain( $chosen_cat->name );
			if ( '' !== $leaf_name ) {
				$path_names[] = $leaf_name;
			}
		}

		$breadcrumb    = ! empty( $path_names ) ? xfw_decode_plain( implode( ' > ', $path_names ), 750 ) : 'Products';
		$top_category  = ! empty( $path_names ) ? xfw_decode_plain( $path_names[0], 100 ) : 'Products';
		$default_id    = preg_replace( '/\D+/', '', (string) ( $settings['default_google_cat_id'] ?? '436' ) );
		$google_cat_id = xfw_match_google_taxonomy_id(
			$breadcrumb,
			xfw_decode_plain( $parent->get_name() ),
			'' !== $default_id ? $default_id : '436'
		);

		$express_keywords = array_filter( array_map( 'trim', explode( ',', strtolower( (string) ( $settings['express_slugs'] ?? '' ) ) ) ) );
		$is_express       = xfw_slug_matches_express( $all_slugs, $express_keywords );

		return array(
			'breadcrumb'    => $breadcrumb,
			'top_category'  => $top_category,
			'google_cat_id' => $google_cat_id,
			'is_express'    => $is_express,
		);
	}

	/**
	 * Convert a local WebP attachment into a cached JPEG for Meta / Árukereső.
	 * Uses a negative `.fail` marker cache so broken files never burn retry budgets or cause infinite defer loops.
	 */
	private function meta_jpeg_url( int $attachment_id, string $original_url, bool $convert_enabled, bool $allow_defer, int &$convert_budget, array &$stats ): array {
		if ( ! $convert_enabled || '' === $original_url || ! preg_match( '/\.webp(\?.*)?$/i', $original_url ) ) {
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

	private function collect_images( WC_Product $offer, WC_Product $parent ): array {
		$main_id = (int) $offer->get_image_id();
		if ( $main_id <= 0 ) {
			$main_id = (int) $parent->get_image_id();
		}
		$main_url = $main_id > 0 ? (string) wp_get_attachment_image_url( $main_id, 'full' ) : '';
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
			$gurl = (string) wp_get_attachment_image_url( $gid, 'full' );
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

		$attrs = ( $offer instanceof WC_Product_Variation ) ? $offer->get_variation_attributes( false ) : array();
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

			$label_low  = mb_strtolower( $tax_name . ' ' . $attr_label, 'UTF-8' );
			$is_color   = ( 1 === preg_match( '/(?<!\p{L})(sz[ií]n|color|[aá]rnyalat)/u', $label_low ) );
			$is_size    = ( 1 === preg_match( '/(?<!\p{L})(m[eé]ret|fekv[oő]|size|sz[eé]less[eé]g|hossz|dimenzi)/u', $label_low ) );
			$is_mat     = ! $is_color && ( 1 === preg_match( '/(?<!\p{L})(anyag|material|sz[oö]vet|k[aá]rpit|faanyag|v[aá]z|fel[uü]let|l[aá]b anyaga)/u', $label_low ) );

			if ( '' === $color && $is_color ) {
				$color = $display;
			} elseif ( '' === $size && $is_size ) {
				$size = $display;
			} elseif ( '' === $material && $is_mat ) {
				$material = $display;
			}
		}

		// Collect visible non-variation product attributes (also powers Árukereső <attributes> and simple products).
		foreach ( $parent->get_attributes() as $attr ) {
			if ( ! ( $attr instanceof WC_Product_Attribute ) || ! $attr->get_visible() ) {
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

			if ( ! ( $offer instanceof WC_Product_Variation ) ) {
				$name_low = mb_strtolower( $attr->get_name() . ' ' . $attr_label, 'UTF-8' );
				$is_color = ( 1 === preg_match( '/(?<!\p{L})(sz[ií]n|color|[aá]rnyalat)/u', $name_low ) );
				$is_size  = ( 1 === preg_match( '/(?<!\p{L})(m[eé]ret|fekv[oő]|size)/u', $name_low ) );
				$is_mat   = ! $is_color && ( 1 === preg_match( '/(?<!\p{L})(anyag|material|k[aá]rpit|sz[oö]vet)/u', $name_low ) );

				if ( '' === $color && $is_color ) {
					$color = str_replace( ', ', '/', $val );
				} elseif ( '' === $size && $is_size ) {
					$size = $val;
				} elseif ( '' === $material && $is_mat ) {
					$material = $val;
				}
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
		if ( ! ( $from instanceof WC_DateTime ) && ! ( $to instanceof WC_DateTime ) ) {
			return '';
		}
		$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		try {
			$start = ( $from instanceof WC_DateTime )
				? ( new DateTimeImmutable( '@' . $from->getTimestamp() ) )->setTimezone( $tz )
				: ( new DateTimeImmutable( 'now', $tz ) );
			$end   = ( $to instanceof WC_DateTime )
				? ( new DateTimeImmutable( '@' . $to->getTimestamp() ) )->setTimezone( $tz )
				: $start->modify( '+30 days' );
			if ( $end <= $start ) {
				return '';
			}
			return $start->format( 'Y-m-d\TH:i:sP' ) . '/' . $end->format( 'Y-m-d\TH:i:sP' );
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

		$price_reg_iso  = xfw_format_price_iso( $regular_gross, $currency );
		$price_sale_iso = xfw_format_price_iso( $active_gross, $currency );
		$has_sale       = $offer->is_on_sale() && ( $regular_gross > $active_gross ) && ( $price_reg_iso !== $price_sale_iso );
		if ( ! $has_sale ) {
			$regular_gross = $active_gross;
			$price_reg_iso = $price_sale_iso;
		}
		$sale_eff_date = $has_sale ? $this->extract_sale_effective_date( $offer ) : '';

		$imgs = $this->collect_images( $offer, $parent );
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

		$gtin           = $this->extract_gtin( $offer, $settings );
		$mpn            = ! empty( $settings['emit_sku_as_mpn'] ) ? xfw_decode_plain( (string) $offer->get_sku( 'edit' ), 70 ) : '';
		$fallback_brand = xfw_decode_plain( (string) ( $settings['fallback_brand'] ?? '' ), 70 );
		if ( '' === $fallback_brand ) {
			$fallback_brand = xfw_decode_plain( (string) get_bloginfo( 'name' ), 70 );
		}
		if ( '' === $fallback_brand ) {
			$fallback_brand = 'Store';
		}

		$free_threshold = max( 0, (float) ( $settings['free_shipping_threshold'] ?? 0 ) );
		$pay_int        = (int) round( $active_gross );
		$net_int        = (int) round( $net_exact );
		$price_tier     = xfw_price_tier_label( $active_gross, $free_threshold, $currency );
		$stock_label    = $cat_info['is_express'] ? 'Express Stock' : 'Standard';
		$sale_label     = $has_sale ? 'On Sale' : 'Regular';
		$top_cat_label  = $cat_info['top_category'];

		// Google backorder availability_date (+14 days in site timezone).
		$bo_date_iso = '';
		if ( 'backorder' === $g_avail ) {
			$tz          = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			$bo_date_iso = ( new DateTimeImmutable( '+14 days', $tz ) )->format( 'Y-m-d\TH:i:sP' );
		}

		// 1) Google Merchant Center XML item.
		$g = '';
		if ( ! empty( $settings['enable_google'] ) ) {
			$g_brand = '' !== $brand_real ? $brand_real : ( ! empty( $settings['use_fallback_brand_google'] ) ? $fallback_brand : '' );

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
			$f .= '      <g:brand>' . xfw_xml_safe( '' !== $brand_real ? $brand_real : $fallback_brand ) . "</g:brand>\n";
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
			$delivery_time = $cat_info['is_express']
				? xfw_decode_plain( (string) ( $settings['express_delivery_time'] ?? '3 munkanap' ) )
				: xfw_decode_plain( (string) ( $settings['standard_delivery_time'] ?? '15 munkanap' ) );

			$ak_main_img = ( $fb_main['ok'] && '' !== $fb_main['url'] ) ? $fb_main['url'] : $imgs['main_url'];
			$ak_gal_1    = ! empty( $fb_gallery[0] ) ? $fb_gallery[0] : ( $imgs['gallery'][0]['url'] ?? '' );
			$ak_gal_2    = ! empty( $fb_gallery[1] ) ? $fb_gallery[1] : ( $imgs['gallery'][1]['url'] ?? '' );

			$a  = "  <product>\n";
			$a .= '    <identifier>' . xfw_xml_safe( $offer_id ) . "</identifier>\n";
			$a .= '    <manufacturer>' . xfw_xml_safe( '' !== $brand_real ? $brand_real : $fallback_brand ) . "</manufacturer>\n";
			$a .= '    <name>' . xfw_xml_safe( $title ) . "</name>\n";
			$a .= '    <category>' . xfw_xml_safe( $cat_info['breadcrumb'] ) . "</category>\n";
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

		return array( 'status' => 'ok', 'google' => $g, 'facebook' => $f, 'arukereso' => $a );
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
		if ( empty( $settings['enable_google'] ) && empty( $settings['enable_facebook'] ) && empty( $settings['enable_arukereso'] ) ) {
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
			'run_skips'            => array(
				'skipped_stock'   => 0,
				'skipped_price'   => 0,
				'skipped_image'   => 0,
				'skipped_type'    => 0,
				'skipped_fb_webp' => 0,
			),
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
			'last_channel_errors'  => is_array( $prev['last_channel_errors'] ?? null ) ? $prev['last_channel_errors'] : array(),
			'last_nightly_date'    => (string) ( $prev['last_nightly_date'] ?? '' ),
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

		// Record nightly date only AFTER batch 0 was successfully enqueued.
		if ( 'nightly' === $source ) {
			$state['last_nightly_date'] = wp_date( 'Y-m-d' );
			update_option( self::STATE_OPT, $state, false );
		}

		return 'started';
	}

	public function process_batch( $run_id, $batch_idx ): void {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$run_id    = (string) $run_id;
		$batch_idx = (int) $batch_idx;

		if ( ! $this->is_active_run( $run_id ) ) {
			return;
		}

		$this->refresh_lock( $run_id );

		$run_dir = $this->feed_dir() . '/runs/' . basename( $run_id );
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
		$currency     = (string) ( $manifest['currency'] ?? 'HUF' );
		$webp_capable = ! empty( $manifest['webp_capable'] );
		$parent_ids   = (array) $manifest['batches'][ $batch_idx ];
		$webp_budget  = self::MAX_WEBP_PER_BATCH;

		$tag          = sprintf( 'b%04d', $batch_idx );
		$defer_file   = $run_dir . "/{$tag}.defers";
		$defer_count  = file_exists( $defer_file ) ? (int) trim( (string) @file_get_contents( $defer_file ) ) : 0;
		$allow_defer  = ( $defer_count < self::MAX_DEFERS_PER_RUN );

		$bstats = array(
			'webp_converted'  => 0,
			'webp_failed'     => 0,
			'skipped_stock'   => 0,
			'skipped_price'   => 0,
			'skipped_image'   => 0,
			'skipped_type'    => 0,
			'skipped_fb_webp' => 0,
		);

		$buf_g    = '';
		$buf_f    = '';
		$buf_a    = '';
		$deferred = false;

		foreach ( $parent_ids as $pid ) {
			$pid  = (int) $pid;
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
			$cat_info        = $this->category_info( $product, $settings );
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
				}
			} else {
				$bstats['skipped_type']++;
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

		if ( ! $ok1 || ! $ok2 || ! $ok3 ) {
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
		foreach ( array( 'skipped_stock', 'skipped_price', 'skipped_image', 'skipped_type', 'skipped_fb_webp' ) as $sk ) {
			$skips[ $sk ] = (int) ( $skips[ $sk ] ?? 0 ) + (int) $bstats[ $sk ];
		}
		$fresh['run_skips'] = $skips;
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
		);

		$published_counts = array();
		$channel_errors   = array();
		if ( ! empty( $settings['enable_arukereso'] ) && 'HUF' !== strtoupper( $currency ) ) {
			$channel_errors['arukereso'] = sprintf( 'Skipped: store currency is %s (Árukereső requires HUF).', $currency );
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
			if ( 0 === $actual_count && ! $force_drop ) {
				$channel_errors[ $ch_key ] = 'Empty feed output (0 offers); previous live feed preserved.';
				continue;
			}

			// Independent per-channel >70% drop guard (applies when previous successful run had >= 20 items).
			$prev_count = (int) ( $state[ $ch['prev_key'] ] ?? 0 );
			if ( $prev_count >= 20 && ! $force_drop && (float) $actual_count < ( (float) $prev_count * 0.30 ) ) {
				$channel_errors[ $ch_key ] = sprintf( 'Blocked >70%% drop (%d -> %d); previous live feed preserved.', $prev_count, $actual_count );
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

			if ( ! empty( $published_counts ) ) {
				$fresh['last_finished']       = wp_date( 'Y-m-d H:i:s (T)', $now );
				$fresh['last_finished_ts']    = $now;
				$fresh['last_duration']       = $dur;
				$fresh['last_webp_converted'] = (int) ( $fresh['run_webp_converted'] ?? 0 );
				$fresh['last_webp_failed']    = (int) ( $fresh['run_webp_failed'] ?? 0 );
				$fresh['last_skips']          = is_array( $fresh['run_skips'] ?? null ) ? $fresh['run_skips'] : array();
				if ( isset( $published_counts['google'] ) ) {
					$fresh['last_items_google'] = $published_counts['google'];
				}
				if ( isset( $published_counts['facebook'] ) ) {
					$fresh['last_items_facebook'] = $published_counts['facebook'];
				}
				if ( isset( $published_counts['arukereso'] ) ) {
					$fresh['last_items_arukereso'] = $published_counts['arukereso'];
				}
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
	 * DST-safe nightly scheduling in WordPress local timezone (recalculates exact next local HH:MM each day).
	 */
	private function next_nightly_timestamp( bool $force_tomorrow = false ): int {
		$settings = $this->get_settings();
		$hour     = max( 0, min( 23, (int) ( $settings['nightly_hour'] ?? 2 ) ) );
		$minute   = max( 0, min( 59, (int) ( $settings['nightly_minute'] ?? 30 ) ) );
		$tz       = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'Europe/Budapest' );
		$now      = new DateTimeImmutable( 'now', $tz );
		$next     = $force_tomorrow
			? $now->modify( '+1 day' )->setTime( $hour, $minute, 0 )
			: $now->setTime( $hour, $minute, 0 );

		if ( $next <= $now ) {
			$next = $next->modify( '+1 day' )->setTime( $hour, $minute, 0 );
		}
		return $next->getTimestamp();
	}

	/**
	 * Only check nightly schedule in admin/cron contexts to avoid extra DB queries on frontend pageviews.
	 */
	public function maybe_ensure_nightly_scheduled(): void {
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}
		$this->ensure_nightly_scheduled();
	}

	public function ensure_nightly_scheduled(): void {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$ts = $this->next_nightly_timestamp( false );
		if ( function_exists( 'as_next_scheduled_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			if ( false === as_next_scheduled_action( self::HOOK_NIGHTLY, array(), self::AS_GROUP ) ) {
				as_schedule_single_action( $ts, self::HOOK_NIGHTLY, array(), self::AS_GROUP );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK_NIGHTLY ) ) {
			wp_schedule_single_event( $ts, self::HOOK_NIGHTLY );
		}
	}

	public function handle_nightly_hook(): void {
		$state = get_option( self::STATE_OPT, array() );
		$today = wp_date( 'Y-m-d' );
		if ( ! is_array( $state ) || ( $state['last_nightly_date'] ?? '' ) !== $today ) {
			$this->start_generation( 'nightly', false );
		}
		// Schedule tomorrow only if no future nightly action is already pending (prevents duplicates).
		$next_ts = $this->next_nightly_timestamp( true );
		if ( function_exists( 'as_next_scheduled_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			$existing = as_next_scheduled_action( self::HOOK_NIGHTLY, array(), self::AS_GROUP );
			if ( ! is_int( $existing ) || $existing <= time() ) {
				as_schedule_single_action( $next_ts, self::HOOK_NIGHTLY, array(), self::AS_GROUP );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK_NIGHTLY ) ) {
			wp_schedule_single_event( $next_ts, self::HOOK_NIGHTLY );
		}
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

	public function render_stale_admin_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$state = get_option( self::STATE_OPT, array() );
		if ( ! is_array( $state ) ) {
			return;
		}
		$last_ts = (int) ( $state['last_finished_ts'] ?? 0 );
		if ( $last_ts > 0 && ( time() - $last_ts ) > ( 36 * HOUR_IN_SECONDS ) ) {
			$url = admin_url( 'admin.php?page=xml-feeds-woocommerce' );
			echo '<div class="notice notice-warning"><p><strong>XML Feeds for WooCommerce:</strong> No successful feed publish in over 36 hours. <a href="' . esc_url( $url ) . '">Inspect status &rarr;</a></p></div>';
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
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_BATCH, array(), self::AS_GROUP );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=xml-feeds-woocommerce&xfw_status=aborted' ) );
		exit;
	}

	public function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'xml-feeds-woocommerce' ) );
		}
		check_admin_referer( 'xfw_save_settings' );

		$site_name = xfw_decode_plain( (string) get_bloginfo( 'name' ) );
		$fb_brand  = xfw_decode_plain( sanitize_text_field( wp_unslash( (string) ( $_POST['fallback_brand'] ?? '' ) ) ), 70 );
		if ( '' === $fb_brand ) {
			$fb_brand = '' !== $site_name ? $site_name : 'Store';
		}
		$policy = sanitize_key( (string) ( $_POST['webp_failure_policy'] ?? 'skip' ) );
		if ( ! in_array( $policy, array( 'skip', 'fallback_original' ), true ) ) {
			$policy = 'skip';
		}

		$settings = array(
			'enable_google'             => ! empty( $_POST['enable_google'] ),
			'enable_facebook'           => ! empty( $_POST['enable_facebook'] ),
			'enable_arukereso'          => ! empty( $_POST['enable_arukereso'] ),
			'convert_webp_for_meta'     => ! empty( $_POST['convert_webp_for_meta'] ),
			'webp_failure_policy'       => $policy,
			'include_backorder'         => ! empty( $_POST['include_backorder'] ),
			'include_outofstock'        => ! empty( $_POST['include_outofstock'] ),
			'use_sku_as_gtin'           => ! empty( $_POST['use_sku_as_gtin'] ),
			'emit_sku_as_mpn'           => ! empty( $_POST['emit_sku_as_mpn'] ),
			'use_fallback_brand_google' => ! empty( $_POST['use_fallback_brand_google'] ),
			'fallback_brand'            => $fb_brand,
			'default_google_cat_id'     => preg_replace( '/\D+/', '', (string) ( $_POST['default_google_cat_id'] ?? '436' ) ),
			'free_shipping_threshold'   => max( 0, (int) ( $_POST['free_shipping_threshold'] ?? 0 ) ),
			'express_slugs'             => sanitize_text_field( wp_unslash( (string) ( $_POST['express_slugs'] ?? '' ) ) ),
			'express_delivery_time'     => sanitize_text_field( wp_unslash( (string) ( $_POST['express_delivery_time'] ?? '3 munkanap' ) ) ),
			'standard_delivery_time'    => sanitize_text_field( wp_unslash( (string) ( $_POST['standard_delivery_time'] ?? '15 munkanap' ) ) ),
			'nightly_hour'              => max( 0, min( 23, (int) ( $_POST['nightly_hour'] ?? 2 ) ) ),
			'nightly_minute'            => max( 0, min( 59, (int) ( $_POST['nightly_minute'] ?? 30 ) ) ),
		);
		update_option( self::SETTINGS_OPT, $settings, false );

		// Reschedule next nightly run immediately with updated HH:MM.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_NIGHTLY, array(), self::AS_GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK_NIGHTLY );
		$this->ensure_nightly_scheduled();

		wp_safe_redirect( admin_url( 'admin.php?page=xml-feeds-woocommerce&xfw_saved=1' ) );
		exit;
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

		$next_ts = function_exists( 'as_next_scheduled_action' )
			? as_next_scheduled_action( self::HOOK_NIGHTLY, array(), self::AS_GROUP )
			: wp_next_scheduled( self::HOOK_NIGHTLY );
		if ( true === $next_ts ) {
			$next_str = 'Running right now';
		} elseif ( is_int( $next_ts ) && $next_ts > 0 ) {
			$next_str = wp_date( 'Y-m-d H:i:s (T)', $next_ts );
		} else {
			$next_str = 'Not scheduled';
		}

		$ch_errors = is_array( $state['last_channel_errors'] ?? null ) ? $state['last_channel_errors'] : array();
		$skips     = is_array( $state['last_skips'] ?? null ) ? $state['last_skips'] : array();

		$feeds = array(
			'google'    => array( 'label' => 'Google Merchant Center',  'file' => 'google.xml',    'on' => ! empty( $settings['enable_google'] ),    'cnt' => (int) ( $state['last_items_google'] ?? 0 ) ),
			'facebook'  => array( 'label' => 'Meta / Facebook Catalog', 'file' => 'facebook.xml',  'on' => ! empty( $settings['enable_facebook'] ),  'cnt' => (int) ( $state['last_items_facebook'] ?? 0 ) ),
			'arukereso' => array( 'label' => 'Árukereső XML',           'file' => 'arukereso.xml', 'on' => ! empty( $settings['enable_arukereso'] ), 'cnt' => (int) ( $state['last_items_arukereso'] ?? 0 ) ),
		);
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
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p>Settings saved and nightly schedule updated.</p></div>
			<?php endif; ?>
			<?php if ( 'started' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p>Batch feed generation started (50 parent products/batch). Refresh in 1–3 minutes to see updated XML files.</p></div>
			<?php elseif ( 'already_running' === $status ) : ?>
				<div class="notice notice-warning is-dismissible"><p>A feed generation run is already in progress.</p></div>
			<?php elseif ( 'aborted' === $status ) : ?>
				<div class="notice notice-info is-dismissible"><p>Active run aborted and lock cleared. Previous live XML feeds remain untouched.</p></div>
			<?php elseif ( 'no_channels' === $status ) : ?>
				<div class="notice notice-warning is-dismissible"><p>Enable at least one channel before running generation.</p></div>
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
						FB WebP skipped=<?php echo (int) ( $skips['skipped_fb_webp'] ?? 0 ); ?>
					</p>
				<?php endif; ?>
				<p><strong>Next automatic nightly run:</strong> <?php echo esc_html( $next_str ); ?></p>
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
						<tr><th>Channel</th><th>Enabled</th><th>Feed URL</th><th>Offers</th><th>Size</th><th>Last Modified</th><th>Note</th></tr>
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
								<td><?php echo $info['on'] ? 'Yes' : ( $exists ? '<span style="color:#b45309;">No (stale XML on disk)</span>' : 'No' ); ?></td>
								<td><a href="<?php echo esc_url( $furl ); ?>" target="_blank" rel="noopener"><code><?php echo esc_html( $furl ); ?></code></a></td>
								<td><?php echo $info['cnt'] > 0 ? (int) $info['cnt'] : '-'; ?></td>
								<td><?php echo $exists ? esc_html( size_format( (int) filesize( $fpath ) ) ) : '<em>Not generated yet</em>'; ?></td>
								<td><?php echo $exists ? esc_html( wp_date( 'Y-m-d H:i:s', (int) filemtime( $fpath ) ) ) : '-'; ?></td>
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
							<th scope="row">WebP &rarr; JPEG Cache</th>
							<td>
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
							<th scope="row">GTIN, MPN &amp; Brand</th>
							<td>
								<label><input type="checkbox" name="use_sku_as_gtin" value="1" <?php checked( ! empty( $settings['use_sku_as_gtin'] ) ); ?> /> Also validate WooCommerce <code>SKU</code> as GS1 GTIN-12/13/14 (opt-in; leave off if you use numeric internal SKUs)</label><br />
								<label><input type="checkbox" name="emit_sku_as_mpn" value="1" <?php checked( ! empty( $settings['emit_sku_as_mpn'] ) ); ?> /> Emit offer SKU as <code>g:mpn</code> / Árukereső <code>ProductNumber</code> (enable only if SKUs are genuine manufacturer part numbers)</label><br />
								<label><input type="checkbox" name="use_fallback_brand_google" value="1" <?php checked( ! empty( $settings['use_fallback_brand_google'] ) ); ?> /> Also emit Fallback Brand in Google feed when no brand taxonomy term is assigned</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_fallback_brand">Fallback Brand</label></th>
							<td><input type="text" id="xfw_fallback_brand" name="fallback_brand" class="regular-text" value="<?php echo esc_attr( (string) $settings['fallback_brand'] ); ?>" /> <span class="description">Required for Meta &amp; Árukereső; never saved empty.</span></td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_default_gcat">Default Google Taxonomy ID</label></th>
							<td><input type="text" id="xfw_default_gcat" name="default_google_cat_id" class="small-text" value="<?php echo esc_attr( (string) $settings['default_google_cat_id'] ); ?>" /> <span class="description">Default: <code>436</code> (Furniture).</span></td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_free_thresh">Free Shipping Threshold (&gt;=)</label></th>
							<td><input type="number" min="0" id="xfw_free_thresh" name="free_shipping_threshold" class="small-text" value="<?php echo (int) $settings['free_shipping_threshold']; ?>" /> <span class="description">Emits <code>&lt;delivery_cost&gt;Free&lt;/delivery_cost&gt;</code> in Árukereső and <code>Free Shipping Tier</code> in <code>custom_label_1</code> (0 = disabled).</span></td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_express_slugs">Express Category Slug Keywords</label></th>
							<td><input type="text" id="xfw_express_slugs" name="express_slugs" class="regular-text" value="<?php echo esc_attr( (string) $settings['express_slugs'] ); ?>" /> <span class="description">Comma-separated slug tokens (e.g. <code>azonnal,expressz,raktar</code>). Negated slugs like <code>raktaron-kivul</code> are automatically ignored.</span></td>
						</tr>
						<tr>
							<th scope="row">Árukereső Max Delivery Time</th>
							<td>
								Express: <input type="text" name="express_delivery_time" class="regular-text" style="width:160px;" value="<?php echo esc_attr( (string) $settings['express_delivery_time'] ); ?>" />
								&nbsp;&nbsp;Standard: <input type="text" name="standard_delivery_time" class="regular-text" style="width:160px;" value="<?php echo esc_attr( (string) $settings['standard_delivery_time'] ); ?>" />
								<p class="description">Use a single maximum duration per Árukereső rules (e.g. <code>3 munkanap</code>, <code>15 munkanap</code> — not ranges).</p>
							</td>
						</tr>
						<tr>
							<th scope="row">Nightly Schedule (Site Timezone)</th>
							<td>
								<input type="number" min="0" max="23" name="nightly_hour" style="width:65px;" value="<?php echo (int) $settings['nightly_hour']; ?>" /> :
								<input type="number" min="0" max="59" name="nightly_minute" style="width:65px;" value="<?php echo (int) $settings['nightly_minute']; ?>" />
								<span class="description">Recalculated daily in WordPress local timezone (avoid 02:00–02:59 if you need exact wall-clock timing on spring DST shift day).</span>
							</td>
						</tr>
					</table>
					<?php submit_button( 'Save Settings' ); ?>
				</form>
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
