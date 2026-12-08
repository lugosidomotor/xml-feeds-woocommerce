<?php
/**
 * Plugin Name: XML Feeds for WooCommerce
 * Plugin URI: https://github.com/lugosidomotor/xml-feeds-woocommerce
 * Description: Lightweight, zero-dependency XML product feed generator for WooCommerce (Google Merchant Center, Meta/Facebook Catalog with local WebP-to-JPEG caching, and Árukereső). Uses idempotent Action Scheduler batching, streaming XML validation, and atomic publication.
 * Version: 1.0.0
 * Author: Dömötör Lugosi
 * Author URI: https://github.com/lugosidomotor
 * Requires at least: 6.0
 * Requires PHP: 8.0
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

	public const VERSION            = '1.0.0';
	public const BATCH_SIZE         = 50;
	public const MAX_WEBP_PER_BATCH = 25;
	public const SETTINGS_OPT       = 'xfw_settings';
	public const STATE_OPT          = 'xfw_run_state';
	public const LOCK_OPT           = 'xfw_run_lock';
	public const HOOK_NIGHTLY       = 'xfw_nightly_start';
	public const HOOK_BATCH         = 'xfw_run_batch';
	public const AS_GROUP           = 'xml-feeds-woocommerce';

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
		add_action( 'init', array( $this, 'ensure_nightly_scheduled' ), 25 );
		add_action( self::HOOK_NIGHTLY, array( $this, 'handle_nightly_hook' ) );
		add_action( self::HOOK_BATCH, array( $this, 'process_batch' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ), 60 );
		add_action( 'admin_post_xfw_trigger_now', array( $this, 'handle_manual_trigger' ) );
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
			as_unschedule_all_actions( self::HOOK_NIGHTLY, array(), self::AS_GROUP );
			as_unschedule_all_actions( self::HOOK_BATCH, array(), self::AS_GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK_NIGHTLY );
		delete_option( self::LOCK_OPT );
	}

	/**
	 * Configurable plugin settings with clean defaults derived from WooCommerce / WordPress.
	 */
	public function get_settings(): array {
		$site_name = trim( (string) get_bloginfo( 'name' ) );
		if ( '' === $site_name ) {
			$site_name = 'Store';
		}
		$defaults = array(
			'enable_google'           => true,
			'enable_facebook'         => true,
			'enable_arukereso'        => true,
			'convert_webp_for_meta'   => true,
			'fallback_brand'          => $site_name,
			'default_google_cat_id'   => '436',
			'free_shipping_threshold' => 800000,
			'express_slugs'           => 'azonnal,expressz,raktar',
			'express_delivery_time'   => '3 munkanap',
			'standard_delivery_time'  => '15 munkanap',
			'nightly_hour'            => 2,
			'nightly_minute'          => 30,
		);
		$saved = get_option( self::SETTINGS_OPT, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( $defaults, $saved );
	}

	public function feed_dir(): string {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . 'xml-feeds';
	}

	public function feed_url(): string {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['baseurl'] ) . 'xml-feeds';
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
		return is_dir( $base ) && is_writable( $base ) && is_writable( $base . '/runs' );
	}

	private function rmdir_recursive( string $dir ): void {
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
			if ( is_dir( $p ) ) {
				$this->rmdir_recursive( $p );
			} else {
				@unlink( $p );
			}
		}
		@rmdir( $dir );
	}

	private function write_file_strict( string $path, string $data ): bool {
		$tmp     = $path . '.part';
		$written = @file_put_contents( $tmp, $data, LOCK_EX );
		if ( false === $written || strlen( $data ) !== $written ) {
			@unlink( $tmp );
			return false;
		}
		return (bool) @rename( $tmp, $path );
	}

	private function validate_xml_file( string $path ): bool {
		if ( ! file_exists( $path ) || (int) filesize( $path ) < 60 ) {
			return false;
		}
		if ( class_exists( 'XMLReader' ) ) {
			$prev = libxml_use_internal_errors( true );
			libxml_clear_errors();
			$reader = new XMLReader();
			if ( ! $reader->open( $path, 'UTF-8', LIBXML_NONET ) ) {
				libxml_use_internal_errors( $prev );
				return false;
			}
			$ok = true;
			while ( @$reader->read() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				// Stream entire document for well-formedness.
			}
			if ( ! empty( libxml_get_errors() ) ) {
				$ok = false;
			}
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
			return $ok;
		}
		return true;
	}

	/**
	 * Extract offer-own GTIN in 'edit' context so variations never inherit parent GTIN/SKU.
	 */
	private function extract_gtin( WC_Product $offer ): string {
		$candidates = array();
		if ( method_exists( $offer, 'get_global_unique_id' ) ) {
			$candidates[] = $offer->get_global_unique_id( 'edit' );
		}
		$candidates[] = $offer->get_sku( 'edit' );
		foreach ( $candidates as $cand ) {
			$valid = xfw_valid_gtin( $cand );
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
					return trim( (string) $terms[0] );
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
			$all_slugs[] = strtolower( $c->slug );
		}

		if ( class_exists( 'WPSEO_Primary_Term' ) ) {
			$primary = new WPSEO_Primary_Term( 'product_cat', $parent->get_id() );
			$pid     = (int) $primary->get_primary_term();
			if ( $pid > 0 ) {
				$pterm = get_term( $pid, 'product_cat' );
				if ( $pterm instanceof WP_Term && ! is_wp_error( $pterm ) ) {
					$chosen_cat       = $pterm;
					$chosen_ancestors = get_ancestors( $pterm->term_id, 'product_cat' );
				}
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
					$path_names[] = $anc->name;
				}
			}
			$path_names[] = $chosen_cat->name;
		}

		$breadcrumb    = ! empty( $path_names ) ? implode( ' > ', $path_names ) : 'Products';
		$default_id    = preg_replace( '/\D+/', '', (string) ( $settings['default_google_cat_id'] ?? '436' ) );
		$google_cat_id = xfw_match_google_taxonomy_id( $breadcrumb, $parent->get_name(), '' !== $default_id ? $default_id : '436' );

		$express_keywords = array_filter( array_map( 'trim', explode( ',', strtolower( (string) ( $settings['express_slugs'] ?? '' ) ) ) ) );
		$is_express       = false;
		foreach ( $all_slugs as $sl ) {
			foreach ( $express_keywords as $kw ) {
				if ( '' !== $kw && false !== strpos( $sl, $kw ) ) {
					$is_express = true;
					break 2;
				}
			}
		}

		return array(
			'breadcrumb'    => $breadcrumb,
			'google_cat_id' => $google_cat_id,
			'is_express'    => $is_express,
		);
	}

	/**
	 * Convert WebP attachment to genuine cached JPEG for Meta Catalog (alpha flattened onto white, verified via getimagesize).
	 */
	private function meta_jpeg_url( int $attachment_id, string $original_url, bool $convert_enabled, int &$convert_budget, array &$stats ): array {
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

		$mtime    = (int) @filemtime( $src_file );
		$jpg_name = $attachment_id . '-' . $mtime . '.jpg';
		$jpg_path = $this->feed_dir() . '/jpg/' . $jpg_name;
		$jpg_url  = $this->feed_url() . '/jpg/' . $jpg_name;

		if ( file_exists( $jpg_path ) ) {
			$info = @getimagesize( $jpg_path );
			if ( is_array( $info ) && isset( $info[2] ) && IMAGETYPE_JPEG === $info[2] ) {
				@touch( $jpg_path );
				return array( 'ok' => true, 'url' => $jpg_url, 'deferred' => false );
			}
			@unlink( $jpg_path );
		}

		if ( $convert_budget <= 0 ) {
			return array( 'ok' => false, 'url' => '', 'deferred' => true );
		}
		$convert_budget--;

		$tmp_jpg = $jpg_path . '.' . uniqid( 'tmp', true ) . '.jpg';
		$saved   = false;

		if ( class_exists( 'Imagick' ) ) {
			try {
				$im = new Imagick( $src_file );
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
			} catch ( Exception $e ) {
				$saved = false;
			}
		}

		if ( ! $saved && function_exists( 'imagecreatefromwebp' ) && function_exists( 'imagejpeg' ) ) {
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
				imagedestroy( $src );
				imagedestroy( $bg );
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
			if ( ! preg_match( '/\.jpg$/i', $f ) ) {
				continue;
			}
			$p = $jdir . '/' . $f;
			if ( (int) @filemtime( $p ) < $cutoff ) {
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
			$display = trim( $display );
			if ( '' === $display ) {
				continue;
			}
			$title_parts[] = $display;

			$label_low = mb_strtolower( $tax_name . ' ' . wc_attribute_label( $tax_name, $parent ), 'UTF-8' );
			if ( '' === $color && preg_match( '/sz[ií]n|color|arnyalat|árnyalat|k[aá]rpit/u', $label_low ) ) {
				$color = $display;
			} elseif ( '' === $size && preg_match( '/m[eé]ret|fekv[oő]|size|sz[eé]less[eé]g|hossz|dimenzi/u', $label_low ) ) {
				$size = $display;
			} elseif ( '' === $material && preg_match( '/anyag|material|sz[oö]vet|fa|l[aá]b|v[aá]z|fel[uü]let/u', $label_low ) ) {
				$material = $display;
			}
		}

		if ( ! ( $offer instanceof WC_Product_Variation ) ) {
			foreach ( $parent->get_attributes() as $attr ) {
				if ( ! ( $attr instanceof WC_Product_Attribute ) || ! $attr->get_visible() ) {
					continue;
				}
				$name_low = mb_strtolower( $attr->get_name() . ' ' . wc_attribute_label( $attr->get_name(), $parent ), 'UTF-8' );
				$val      = trim( wp_strip_all_tags( (string) $parent->get_attribute( $attr->get_name() ) ) );
				if ( '' === $val || mb_strlen( $val, 'UTF-8' ) > 80 ) {
					continue;
				}
				if ( '' === $color && preg_match( '/sz[ií]n|color/u', $name_low ) ) {
					$color = $val;
				} elseif ( '' === $material && preg_match( '/anyag|material|k[aá]rpit/u', $name_low ) ) {
					$material = $val;
				}
			}
		}

		return array(
			'title_suffix' => implode( ' – ', array_unique( $title_parts ) ),
			'color'        => mb_substr( $color, 0, 100, 'UTF-8' ),
			'size'         => mb_substr( $size, 0, 100, 'UTF-8' ),
			'material'     => mb_substr( $material, 0, 100, 'UTF-8' ),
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
		int &$webp_budget,
		array &$stats
	): array {
		if ( ! $offer->is_purchasable() || 'instock' !== $offer->get_stock_status() ) {
			return array( 'status' => 'skip' );
		}

		$active_raw  = $offer->get_price();
		$regular_raw = $offer->get_regular_price();
		if ( '' === $active_raw || ! is_numeric( $active_raw ) || (float) $active_raw <= 0 ) {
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
			return array( 'status' => 'skip' );
		}

		$has_sale = $offer->is_on_sale() && ( $regular_gross > $active_gross );
		if ( ! $has_sale ) {
			$regular_gross = $active_gross;
		}

		$imgs = $this->collect_images( $offer, $parent );
		if ( '' === $imgs['main_url'] ) {
			return array( 'status' => 'skip' );
		}

		$is_var = ( $offer instanceof WC_Product_Variation );
		$link   = (string) $offer->get_permalink();
		if ( $is_var && false === strpos( $link, '?' ) ) {
			return array( 'status' => 'skip' );
		}

		$fb_main         = array( 'ok' => true, 'url' => $imgs['main_url'], 'deferred' => false );
		$fb_gallery_urls = array();
		if ( ! empty( $settings['enable_facebook'] ) ) {
			$convert_on = ! empty( $settings['convert_webp_for_meta'] );
			$fb_main    = $this->meta_jpeg_url( $imgs['main_id'], $imgs['main_url'], $convert_on, $webp_budget, $stats );
			if ( ! empty( $fb_main['deferred'] ) ) {
				return array( 'status' => 'defer' );
			}
			foreach ( $imgs['gallery'] as $gal ) {
				$gr = $this->meta_jpeg_url( $gal['id'], $gal['url'], $convert_on, $webp_budget, $stats );
				if ( ! empty( $gr['deferred'] ) ) {
					return array( 'status' => 'defer' );
				}
				if ( $gr['ok'] && '' !== $gr['url'] ) {
					$fb_gallery_urls[] = $gr['url'];
				}
			}
		}

		$offer_id = (string) $offer->get_id();
		$group_id = $is_var ? (string) $parent->get_id() : '';
		$vattrs   = $this->extract_variant_attrs( $offer, $parent );

		$base_title = trim( wp_strip_all_tags( $parent->get_name() ) );
		$title      = $base_title;
		if ( $is_var && '' !== $vattrs['title_suffix'] && false === mb_stripos( $base_title, $vattrs['title_suffix'], 0, 'UTF-8' ) ) {
			$title .= ' – ' . $vattrs['title_suffix'];
		}
		$title = xfw_clean_text( $title, 150 );

		$raw_desc = '';
		if ( $is_var ) {
			$vdesc = trim( (string) $offer->get_description() );
			if ( '' !== $vdesc ) {
				$raw_desc = $vdesc . ' ';
			}
		}
		$raw_desc .= $parent_desc_raw;
		if ( '' === trim( wp_strip_all_tags( $raw_desc ) ) ) {
			$raw_desc = (string) $parent->get_short_description();
		}
		if ( '' === trim( wp_strip_all_tags( $raw_desc ) ) ) {
			$raw_desc = $title;
		}

		$desc_google = xfw_clean_text( $raw_desc, 4950 );
		$desc_fb     = xfw_clean_text( $raw_desc, 9500 );
		$desc_ak     = xfw_clean_text( $raw_desc, 1950 );

		$gtin           = $this->extract_gtin( $offer );
		$fallback_brand = trim( (string) ( $settings['fallback_brand'] ?? get_bloginfo( 'name' ) ) );
		$free_threshold = max( 0, (int) ( $settings['free_shipping_threshold'] ?? 0 ) );
		$pay_int        = (int) round( $active_gross );
		$net_int        = (int) round( $net_exact );

		$price_reg_iso  = xfw_format_price_iso( $regular_gross, $currency );
		$price_sale_iso = xfw_format_price_iso( $active_gross, $currency );
		$price_tier     = xfw_price_tier_label( $pay_int, $free_threshold );
		$stock_label    = $cat_info['is_express'] ? 'Express' : 'Standard';
		$sale_label     = $has_sale ? 'On Sale' : 'Regular';

		$g = '';
		if ( ! empty( $settings['enable_google'] ) ) {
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
			$g .= "      <g:availability>in_stock</g:availability>\n";
			$g .= "      <g:condition>new</g:condition>\n";
			$g .= '      <g:price>' . xfw_xml_safe( $price_reg_iso ) . "</g:price>\n";
			if ( $has_sale ) {
				$g .= '      <g:sale_price>' . xfw_xml_safe( $price_sale_iso ) . "</g:sale_price>\n";
			}
			$g .= '      <g:google_product_category>' . xfw_xml_safe( $cat_info['google_cat_id'] ) . "</g:google_product_category>\n";
			$g .= '      <g:product_type>' . xfw_xml_safe( $cat_info['breadcrumb'] ) . "</g:product_type>\n";
			if ( '' !== $gtin ) {
				$g .= '      <g:gtin>' . xfw_xml_safe( $gtin ) . "</g:gtin>\n";
				if ( '' !== $brand_real ) {
					$g .= '      <g:brand>' . xfw_xml_safe( $brand_real ) . "</g:brand>\n";
				}
			} elseif ( '' !== $brand_real ) {
				$g .= '      <g:brand>' . xfw_xml_safe( $brand_real ) . "</g:brand>\n";
				$g .= "      <g:identifier_exists>no</g:identifier_exists>\n";
			} else {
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
			$g .= '      <g:custom_label_0>' . xfw_xml_safe( $stock_label ) . "</g:custom_label_0>\n";
			$g .= '      <g:custom_label_1>' . xfw_xml_safe( $price_tier ) . "</g:custom_label_1>\n";
			$g .= '      <g:custom_label_2>' . xfw_xml_safe( $sale_label ) . "</g:custom_label_2>\n";
			$g .= "    </item>\n";
		}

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
			foreach ( $fb_gallery_urls as $gurl ) {
				$f .= '      <g:additional_image_link>' . xfw_xml_safe( $gurl ) . "</g:additional_image_link>\n";
			}
			$f .= "      <g:availability>in stock</g:availability>\n";
			$f .= "      <g:condition>new</g:condition>\n";
			$f .= '      <g:price>' . xfw_xml_safe( $price_reg_iso ) . "</g:price>\n";
			if ( $has_sale ) {
				$f .= '      <g:sale_price>' . xfw_xml_safe( $price_sale_iso ) . "</g:sale_price>\n";
			}
			$f .= '      <g:brand>' . xfw_xml_safe( '' !== $brand_real ? $brand_real : $fallback_brand ) . "</g:brand>\n";
			if ( '' !== $gtin ) {
				$f .= '      <g:gtin>' . xfw_xml_safe( $gtin ) . "</g:gtin>\n";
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
			$f .= '      <g:custom_label_0>' . xfw_xml_safe( $stock_label ) . "</g:custom_label_0>\n";
			$f .= '      <g:custom_label_1>' . xfw_xml_safe( $price_tier ) . "</g:custom_label_1>\n";
			$f .= '      <g:custom_label_2>' . xfw_xml_safe( $sale_label ) . "</g:custom_label_2>\n";
			$f .= "    </item>\n";
		}

		$a = '';
		if ( ! empty( $settings['enable_arukereso'] ) ) {
			$delivery_time = $cat_info['is_express']
				? trim( (string) ( $settings['express_delivery_time'] ?? '3 munkanap' ) )
				: trim( (string) ( $settings['standard_delivery_time'] ?? '15 munkanap' ) );

			$a  = "  <product>\n";
			$a .= '    <identifier>' . xfw_xml_safe( $offer_id ) . "</identifier>\n";
			$a .= '    <manufacturer>' . xfw_xml_safe( '' !== $brand_real ? $brand_real : $fallback_brand ) . "</manufacturer>\n";
			$a .= '    <name>' . xfw_xml_safe( $title ) . "</name>\n";
			$a .= '    <category>' . xfw_xml_safe( $cat_info['breadcrumb'] ) . "</category>\n";
			$a .= '    <product_url>' . xfw_xml_safe( $link ) . "</product_url>\n";
			$a .= '    <price>' . $pay_int . "</price>\n";
			$a .= '    <net_price>' . $net_int . "</net_price>\n";
			$a .= '    <description>' . xfw_xml_safe( $desc_ak ) . "</description>\n";
			$a .= '    <image_url>' . xfw_xml_safe( $imgs['main_url'] ) . "</image_url>\n";
			if ( ! empty( $imgs['gallery'][0]['url'] ) ) {
				$a .= '    <image_url_2>' . xfw_xml_safe( $imgs['gallery'][0]['url'] ) . "</image_url_2>\n";
			}
			if ( ! empty( $imgs['gallery'][1]['url'] ) ) {
				$a .= '    <image_url_3>' . xfw_xml_safe( $imgs['gallery'][1]['url'] ) . "</image_url_3>\n";
			}
			if ( '' !== $delivery_time ) {
				$a .= '    <delivery_time>' . xfw_xml_safe( $delivery_time ) . "</delivery_time>\n";
			}
			if ( $free_threshold > 0 && $pay_int > $free_threshold ) {
				$a .= "    <delivery_cost>FREE</delivery_cost>\n";
			}
			if ( '' !== $gtin && strlen( $gtin ) <= 13 ) {
				$a .= '    <ean_code>' . xfw_xml_safe( $gtin ) . "</ean_code>\n";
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

		// Exclude only truly hidden products (both exclude-from-catalog AND exclude-from-search).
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
		if ( ! function_exists( 'wc_get_product' ) || ! $this->ensure_dirs() ) {
			return 'failed';
		}

		$now = time();
		if ( ! add_option( self::LOCK_OPT, $now, '', 'no' ) ) {
			$lock_ts = (int) get_option( self::LOCK_OPT, 0 );
			if ( $lock_ts > 0 && ( $now - $lock_ts ) < 2700 ) {
				return 'already_running';
			}
			update_option( self::LOCK_OPT, $now, false );
		}

		$parent_ids = $this->snapshot_parent_ids();
		if ( empty( $parent_ids ) ) {
			delete_option( self::LOCK_OPT );
			return 'failed';
		}

		$run_id  = wp_date( 'YmdHis' ) . '-' . substr( md5( microtime( true ) . wp_rand() ), 0, 6 );
		$run_dir = $this->feed_dir() . '/runs/' . $run_id;
		if ( ! wp_mkdir_p( $run_dir ) ) {
			delete_option( self::LOCK_OPT );
			return 'failed';
		}

		$batches  = array_chunk( $parent_ids, self::BATCH_SIZE );
		$manifest = array(
			'run_id'        => $run_id,
			'total_parents' => count( $parent_ids ),
			'total_batches' => count( $batches ),
			'batches'       => $batches,
		);
		if ( ! $this->write_file_strict( $run_dir . '/manifest.json', (string) wp_json_encode( $manifest ) ) ) {
			$this->rmdir_recursive( $run_dir );
			delete_option( self::LOCK_OPT );
			return 'failed';
		}

		$prev  = get_option( self::STATE_OPT, array() );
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
			'webp_converted'       => 0,
			'webp_failed'          => 0,
			'last_finished'        => is_array( $prev ) && ! empty( $prev['last_finished'] ) ? (string) $prev['last_finished'] : '',
			'last_duration'        => is_array( $prev ) && isset( $prev['last_duration'] ) ? (int) $prev['last_duration'] : 0,
			'last_items_google'    => is_array( $prev ) && isset( $prev['last_items_google'] ) ? (int) $prev['last_items_google'] : 0,
			'last_items_facebook'  => is_array( $prev ) && isset( $prev['last_items_facebook'] ) ? (int) $prev['last_items_facebook'] : 0,
			'last_items_arukereso' => is_array( $prev ) && isset( $prev['last_items_arukereso'] ) ? (int) $prev['last_items_arukereso'] : 0,
			'last_nightly_date'    => is_array( $prev ) && ! empty( $prev['last_nightly_date'] ) ? (string) $prev['last_nightly_date'] : '',
			'last_error'           => '',
		);
		if ( 'nightly' === $source ) {
			$state['last_nightly_date'] = wp_date( 'Y-m-d' );
		}
		update_option( self::STATE_OPT, $state, false );

		if ( ! $this->enqueue_batch( $run_id, 0 ) ) {
			$state['running']    = false;
			$state['last_error'] = 'Failed to enqueue initial batch.';
			update_option( self::STATE_OPT, $state, false );
			$this->rmdir_recursive( $run_dir );
			delete_option( self::LOCK_OPT );
			return 'failed';
		}

		return 'started';
	}

	public function process_batch( $run_id, $batch_idx ): void {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$run_id    = (string) $run_id;
		$batch_idx = (int) $batch_idx;

		$state = get_option( self::STATE_OPT, array() );
		if ( ! is_array( $state ) || empty( $state['running'] ) || ( $state['run_id'] ?? '' ) !== $run_id ) {
			return;
		}

		$run_dir = $this->feed_dir() . '/runs/' . basename( $run_id );
		$mpath   = $run_dir . '/manifest.json';
		if ( ! file_exists( $mpath ) ) {
			$this->abort_run( $state, $run_dir, 'Missing manifest.json.' );
			return;
		}
		$manifest = json_decode( (string) @file_get_contents( $mpath ), true );
		if ( ! is_array( $manifest ) || ! isset( $manifest['batches'] ) ) {
			$this->abort_run( $state, $run_dir, 'Corrupted manifest.json.' );
			return;
		}

		$total_batches = count( $manifest['batches'] );
		if ( $batch_idx >= $total_batches ) {
			$this->finalize_run( $state, $run_dir, $total_batches );
			return;
		}

		update_option( self::LOCK_OPT, time(), false );

		$settings    = $this->get_settings();
		$currency    = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'HUF';
		$parent_ids  = (array) $manifest['batches'][ $batch_idx ];
		$webp_budget = self::MAX_WEBP_PER_BATCH;
		$bstats      = array( 'webp_converted' => 0, 'webp_failed' => 0 );

		$buf_g    = '';
		$buf_f    = '';
		$buf_a    = '';
		$cnt_g    = 0;
		$cnt_f    = 0;
		$cnt_a    = 0;
		$deferred = false;

		foreach ( $parent_ids as $pid ) {
			$product = wc_get_product( (int) $pid );
			if ( ! ( $product instanceof WC_Product ) || 'publish' !== $product->get_status() ) {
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
					$res = $this->build_offer_xml( $var, $product, $cat_info, $brand_real, $parent_desc_raw, $settings, $currency, $webp_budget, $bstats );
					if ( 'defer' === $res['status'] ) {
						$deferred = true;
						break 2;
					}
					if ( 'ok' === $res['status'] ) {
						if ( '' !== $res['google'] ) {
							$buf_g .= $res['google'];
							$cnt_g++;
						}
						if ( '' !== $res['facebook'] ) {
							$buf_f .= $res['facebook'];
							$cnt_f++;
						}
						if ( '' !== $res['arukereso'] ) {
							$buf_a .= $res['arukereso'];
							$cnt_a++;
						}
					}
				}
			} elseif ( $product->is_type( 'simple' ) ) {
				$res = $this->build_offer_xml( $product, $product, $cat_info, $brand_real, $parent_desc_raw, $settings, $currency, $webp_budget, $bstats );
				if ( 'defer' === $res['status'] ) {
					$deferred = true;
					break;
				}
				if ( 'ok' === $res['status'] ) {
					if ( '' !== $res['google'] ) {
						$buf_g .= $res['google'];
						$cnt_g++;
					}
					if ( '' !== $res['facebook'] ) {
						$buf_f .= $res['facebook'];
						$cnt_f++;
					}
					if ( '' !== $res['arukereso'] ) {
						$buf_a .= $res['arukereso'];
						$cnt_a++;
					}
				}
			}
		}

		if ( $deferred ) {
			$state['updated_at']     = time();
			$state['webp_converted'] = (int) ( $state['webp_converted'] ?? 0 ) + $bstats['webp_converted'];
			$state['webp_failed']    = (int) ( $state['webp_failed'] ?? 0 ) + $bstats['webp_failed'];
			update_option( self::STATE_OPT, $state, false );
			$this->enqueue_batch( $run_id, $batch_idx );
			return;
		}

		$tag = sprintf( 'b%04d', $batch_idx );
		$ok1 = $this->write_file_strict( $run_dir . "/{$tag}.g.xml", $buf_g );
		$ok2 = $this->write_file_strict( $run_dir . "/{$tag}.f.xml", $buf_f );
		$ok3 = $this->write_file_strict( $run_dir . "/{$tag}.a.xml", $buf_a );
		$okm = $this->write_file_strict(
			$run_dir . "/{$tag}.meta.json",
			(string) wp_json_encode( array( 'g' => $cnt_g, 'f' => $cnt_f, 'a' => $cnt_a ) )
		);

		if ( ! $ok1 || ! $ok2 || ! $ok3 || ! $okm ) {
			$this->abort_run( $state, $run_dir, "Disk write error on batch {$batch_idx}." );
			return;
		}

		$fresh = get_option( self::STATE_OPT, array() );
		if ( ! is_array( $fresh ) || ( $fresh['run_id'] ?? '' ) !== $run_id ) {
			return;
		}

		$fresh['updated_at']     = time();
		$fresh['batches_done']   = max( (int) ( $fresh['batches_done'] ?? 0 ), $batch_idx + 1 );
		$fresh['webp_converted'] = (int) ( $fresh['webp_converted'] ?? 0 ) + $bstats['webp_converted'];
		$fresh['webp_failed']    = (int) ( $fresh['webp_failed'] ?? 0 ) + $bstats['webp_failed'];
		update_option( self::STATE_OPT, $fresh, false );

		if ( ! $this->enqueue_batch( $run_id, $batch_idx + 1 ) ) {
			$this->abort_run( $fresh, $run_dir, 'Failed to enqueue batch ' . ( $batch_idx + 1 ) . '.' );
		}
	}

	private function abort_run( array $state, string $run_dir, string $reason ): void {
		$state['running']    = false;
		$state['updated_at'] = time();
		$state['last_error'] = $reason;
		update_option( self::STATE_OPT, $state, false );
		$this->rmdir_recursive( $run_dir );
		delete_option( self::LOCK_OPT );

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( 'XML Feeds aborted (previous live feeds preserved): ' . $reason, array( 'source' => self::AS_GROUP ) );
		}
	}

	private function finalize_run( array $state, string $run_dir, int $total_batches ): void {
		$settings  = $this->get_settings();
		$dir       = $this->feed_dir();
		$site_name = xfw_xml_safe( (string) get_bloginfo( 'name' ) );
		$site_url  = xfw_xml_safe( home_url( '/' ) );
		$now_r     = gmdate( 'D, d M Y H:i:s' ) . ' +0000';

		$en_g = ! empty( $settings['enable_google'] );
		$en_f = ! empty( $settings['enable_facebook'] );
		$en_a = ! empty( $settings['enable_arukereso'] );

		$tot_g = 0;
		$tot_f = 0;
		$tot_a = 0;

		$fg = $en_g ? @fopen( $run_dir . '/google.xml', 'wb' ) : null;
		$ff = $en_f ? @fopen( $run_dir . '/facebook.xml', 'wb' ) : null;
		$fa = $en_a ? @fopen( $run_dir . '/arukereso.xml', 'wb' ) : null;

		if ( ( $en_g && ! $fg ) || ( $en_f && ! $ff ) || ( $en_a && ! $fa ) ) {
			if ( $fg ) { fclose( $fg ); }
			if ( $ff ) { fclose( $ff ); }
			if ( $fa ) { fclose( $fa ); }
			$this->abort_run( $state, $run_dir, 'Could not open staging XML files for assembly.' );
			return;
		}

		if ( $fg ) {
			fwrite( $fg, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss xmlns:g=\"http://base.google.com/ns/1.0\" version=\"2.0\">\n  <channel>\n    <title>{$site_name} – Google Shopping Feed</title>\n    <link>{$site_url}</link>\n    <description>Google Merchant Center product feed</description>\n    <lastBuildDate>{$now_r}</lastBuildDate>\n" );
		}
		if ( $ff ) {
			fwrite( $ff, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss xmlns:g=\"http://base.google.com/ns/1.0\" version=\"2.0\">\n  <channel>\n    <title>{$site_name} – Meta Catalog Feed</title>\n    <link>{$site_url}</link>\n    <description>Meta / Facebook Catalog product feed</description>\n    <lastBuildDate>{$now_r}</lastBuildDate>\n" );
		}
		if ( $fa ) {
			fwrite( $fa, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<products>\n" );
		}

		for ( $i = 0; $i < $total_batches; $i++ ) {
			$tag  = sprintf( 'b%04d', $i );
			$meta = json_decode( (string) @file_get_contents( $run_dir . "/{$tag}.meta.json" ), true );
			if ( ! is_array( $meta ) ) {
				if ( $fg ) { fclose( $fg ); }
				if ( $ff ) { fclose( $ff ); }
				if ( $fa ) { fclose( $fa ); }
				$this->abort_run( $state, $run_dir, "Missing batch metadata ({$tag})." );
				return;
			}
			$tot_g += (int) ( $meta['g'] ?? 0 );
			$tot_f += (int) ( $meta['f'] ?? 0 );
			$tot_a += (int) ( $meta['a'] ?? 0 );

			if ( $fg ) {
				$c = @file_get_contents( $run_dir . "/{$tag}.g.xml" );
				if ( false === $c ) { fclose( $fg ); if ( $ff ) fclose( $ff ); if ( $fa ) fclose( $fa ); $this->abort_run( $state, $run_dir, "Read error {$tag}.g.xml" ); return; }
				if ( '' !== $c ) { fwrite( $fg, $c ); }
			}
			if ( $ff ) {
				$c = @file_get_contents( $run_dir . "/{$tag}.f.xml" );
				if ( false === $c ) { if ( $fg ) fclose( $fg ); fclose( $ff ); if ( $fa ) fclose( $fa ); $this->abort_run( $state, $run_dir, "Read error {$tag}.f.xml" ); return; }
				if ( '' !== $c ) { fwrite( $ff, $c ); }
			}
			if ( $fa ) {
				$c = @file_get_contents( $run_dir . "/{$tag}.a.xml" );
				if ( false === $c ) { if ( $fg ) fclose( $fg ); if ( $ff ) fclose( $ff ); fclose( $fa ); $this->abort_run( $state, $run_dir, "Read error {$tag}.a.xml" ); return; }
				if ( '' !== $c ) { fwrite( $fa, $c ); }
			}
		}

		if ( $fg ) { fwrite( $fg, "  </channel>\n</rss>\n" ); fclose( $fg ); }
		if ( $ff ) { fwrite( $ff, "  </channel>\n</rss>\n" ); fclose( $ff ); }
		if ( $fa ) { fwrite( $fa, "</products>\n" ); fclose( $fa ); }

		// Safety guard 1: never publish empty feeds.
		if ( ( $en_g && $tot_g <= 0 ) || ( $en_f && $tot_f <= 0 ) || ( $en_a && $tot_a <= 0 ) ) {
			$this->abort_run( $state, $run_dir, "Empty feed output (G={$tot_g}, F={$tot_f}, A={$tot_a})." );
			return;
		}

		// Safety guard 2: block unexpected >70% drop vs previous successful run unless manually overridden.
		$prev_g = (int) ( $state['last_items_google'] ?? 0 );
		if ( $en_g && $prev_g > 100 && empty( $state['force_drop_override'] ) && $tot_g < (int) ( $prev_g * 0.30 ) ) {
			$this->abort_run( $state, $run_dir, "Unexpected item drop ({$prev_g} -> {$tot_g}); previous feeds preserved." );
			return;
		}

		// Safety guard 3: stream-parse every enabled feed with XMLReader before swapping.
		if ( ( $en_g && ! $this->validate_xml_file( $run_dir . '/google.xml' ) )
			|| ( $en_f && ! $this->validate_xml_file( $run_dir . '/facebook.xml' ) )
			|| ( $en_a && ! $this->validate_xml_file( $run_dir . '/arukereso.xml' ) ) ) {
			$this->abort_run( $state, $run_dir, 'XMLReader well-formedness validation failed.' );
			return;
		}

		if ( $en_g && ! @rename( $run_dir . '/google.xml', $dir . '/google.xml' ) ) {
			$this->abort_run( $state, $run_dir, 'Failed to publish google.xml.' );
			return;
		}
		if ( $en_f && ! @rename( $run_dir . '/facebook.xml', $dir . '/facebook.xml' ) ) {
			$this->abort_run( $state, $run_dir, 'Failed to publish facebook.xml.' );
			return;
		}
		if ( $en_a && ! @rename( $run_dir . '/arukereso.xml', $dir . '/arukereso.xml' ) ) {
			$this->abort_run( $state, $run_dir, 'Failed to publish arukereso.xml.' );
			return;
		}

		$this->rmdir_recursive( $run_dir );
		$this->prune_old_jpgs();
		delete_option( self::LOCK_OPT );

		$dur                           = max( 1, time() - (int) ( $state['started_at'] ?? time() ) );
		$state['running']              = false;
		$state['updated_at']           = time();
		$state['last_finished']        = wp_date( 'Y-m-d H:i:s (T)' );
		$state['last_duration']        = $dur;
		$state['last_items_google']    = $tot_g;
		$state['last_items_facebook']  = $tot_f;
		$state['last_items_arukereso'] = $tot_a;
		$state['last_error']           = '';
		update_option( self::STATE_OPT, $state, false );

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info(
				sprintf(
					'XML Feeds published (%s): Google=%d, Meta=%d, Árukereső=%d in %ds (WebP->JPG=%d, failed=%d).',
					(string) ( $state['run_id'] ?? '' ),
					$tot_g,
					$tot_f,
					$tot_a,
					$dur,
					(int) ( $state['webp_converted'] ?? 0 ),
					(int) ( $state['webp_failed'] ?? 0 )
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

	public function ensure_nightly_scheduled(): void {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$ts = $this->next_nightly_timestamp( false );
		if ( function_exists( 'as_next_scheduled_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			if ( ! as_next_scheduled_action( self::HOOK_NIGHTLY, array(), self::AS_GROUP ) ) {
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
		$next_ts = $this->next_nightly_timestamp( true );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $next_ts, self::HOOK_NIGHTLY, array(), self::AS_GROUP );
		} else {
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

	public function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'xml-feeds-woocommerce' ) );
		}
		check_admin_referer( 'xfw_save_settings' );

		$settings = array(
			'enable_google'           => ! empty( $_POST['enable_google'] ),
			'enable_facebook'         => ! empty( $_POST['enable_facebook'] ),
			'enable_arukereso'        => ! empty( $_POST['enable_arukereso'] ),
			'convert_webp_for_meta'   => ! empty( $_POST['convert_webp_for_meta'] ),
			'fallback_brand'          => sanitize_text_field( wp_unslash( (string) ( $_POST['fallback_brand'] ?? '' ) ) ),
			'default_google_cat_id'   => preg_replace( '/\D+/', '', (string) ( $_POST['default_google_cat_id'] ?? '436' ) ),
			'free_shipping_threshold' => max( 0, (int) ( $_POST['free_shipping_threshold'] ?? 0 ) ),
			'express_slugs'           => sanitize_text_field( wp_unslash( (string) ( $_POST['express_slugs'] ?? '' ) ) ),
			'express_delivery_time'   => sanitize_text_field( wp_unslash( (string) ( $_POST['express_delivery_time'] ?? '3 munkanap' ) ) ),
			'standard_delivery_time'  => sanitize_text_field( wp_unslash( (string) ( $_POST['standard_delivery_time'] ?? '15 munkanap' ) ) ),
			'nightly_hour'            => max( 0, min( 23, (int) ( $_POST['nightly_hour'] ?? 2 ) ) ),
			'nightly_minute'          => max( 0, min( 59, (int) ( $_POST['nightly_minute'] ?? 30 ) ) ),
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
		$settings = $this->get_settings();
		$state    = get_option( self::STATE_OPT, array() );
		$dir      = $this->feed_dir();
		$url      = $this->feed_url();
		$status   = isset( $_GET['xfw_status'] ) && is_string( $_GET['xfw_status'] ) ? sanitize_key( $_GET['xfw_status'] ) : '';
		$saved    = ! empty( $_GET['xfw_saved'] );

		$next_ts  = function_exists( 'as_next_scheduled_action' )
			? as_next_scheduled_action( self::HOOK_NIGHTLY, array(), self::AS_GROUP )
			: wp_next_scheduled( self::HOOK_NIGHTLY );
		$next_str = $next_ts ? wp_date( 'Y-m-d H:i:s (T)', (int) $next_ts ) : 'Not scheduled';

		$feeds = array(
			'Google Merchant Center'  => array( 'file' => 'google.xml',    'on' => ! empty( $settings['enable_google'] ),    'cnt' => (int) ( $state['last_items_google'] ?? 0 ) ),
			'Meta / Facebook Catalog' => array( 'file' => 'facebook.xml',  'on' => ! empty( $settings['enable_facebook'] ),  'cnt' => (int) ( $state['last_items_facebook'] ?? 0 ) ),
			'Árukereső XML'           => array( 'file' => 'arukereso.xml', 'on' => ! empty( $settings['enable_arukereso'] ), 'cnt' => (int) ( $state['last_items_arukereso'] ?? 0 ) ),
		);
		?>
		<div class="wrap">
			<h1>XML Feeds for WooCommerce <small style="font-weight:400;color:#666;">v<?php echo esc_html( self::VERSION ); ?></small></h1>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p>Settings saved and nightly schedule updated.</p></div>
			<?php endif; ?>
			<?php if ( 'started' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p>Batch feed generation started (50 parent products/batch). Refresh in 1–3 minutes to see updated XML files.</p></div>
			<?php elseif ( 'already_running' === $status ) : ?>
				<div class="notice notice-warning is-dismissible"><p>A feed generation run is already in progress.</p></div>
			<?php elseif ( 'failed' === $status ) : ?>
				<div class="notice notice-error is-dismissible"><p>Could not start generation. Check directory permissions and WooCommerce &rarr; Status &rarr; Logs (<code>xml-feeds-woocommerce</code>).</p></div>
			<?php endif; ?>

			<div class="card" style="max-width:960px;padding:16px 20px;margin-top:14px;">
				<h2 style="margin-top:0;">Generation Status &amp; Schedule</h2>
				<p>
					<strong>Status:</strong>
					<?php if ( ! empty( $state['running'] ) ) : ?>
						<span style="color:#b45309;font-weight:700;">Running…</span>
						(batch <?php echo (int) ( $state['batches_done'] ?? 0 ); ?> / <?php echo (int) ( $state['total_batches'] ?? 0 ); ?>, WebP&rarr;JPG converted: <?php echo (int) ( $state['webp_converted'] ?? 0 ); ?>)
					<?php else : ?>
						<span style="color:#047857;font-weight:700;">Idle / Ready</span>
					<?php endif; ?>
				</p>
				<p>
					<strong>Last successful run:</strong> <?php echo esc_html( (string) ( $state['last_finished'] ?? 'Never' ) ); ?>
					<?php if ( ! empty( $state['last_duration'] ) ) : ?>
						(<?php echo (int) $state['last_duration']; ?>s | WebP&rarr;JPG: <?php echo (int) ( $state['webp_converted'] ?? 0 ); ?> ok, <?php echo (int) ( $state['webp_failed'] ?? 0 ); ?> failed)
					<?php endif; ?>
				</p>
				<p><strong>Next automatic nightly run:</strong> <?php echo esc_html( $next_str ); ?></p>
				<?php if ( ! empty( $state['last_error'] ) ) : ?>
					<p style="color:#b91c1c;"><strong>Last error (previous live feeds preserved):</strong> <?php echo esc_html( (string) $state['last_error'] ); ?></p>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px;">
					<?php wp_nonce_field( 'xfw_trigger_now' ); ?>
					<input type="hidden" name="action" value="xfw_trigger_now" />
					<button type="submit" class="button button-primary">Generate Feeds Now</button>
					<label style="margin-left:14px;font-size:12.5px;color:#555;">
						<input type="checkbox" name="xfw_force_override" value="1" /> Allow &gt;70% item count drop on this run
					</label>
				</form>
			</div>

			<div class="card" style="max-width:960px;padding:16px 20px;margin-top:14px;">
				<h2 style="margin-top:0;">Live Feed URLs</h2>
				<table class="widefat striped">
					<thead>
						<tr><th>Channel</th><th>Enabled</th><th>Feed URL</th><th>Offers</th><th>Size</th><th>Last Modified</th></tr>
					</thead>
					<tbody>
						<?php
						foreach ( $feeds as $label => $info ) :
							$fpath  = $dir . '/' . $info['file'];
							$furl   = $url . '/' . $info['file'];
							$exists = file_exists( $fpath );
							?>
							<tr>
								<td><strong><?php echo esc_html( $label ); ?></strong></td>
								<td><?php echo $info['on'] ? 'Yes' : 'No'; ?></td>
								<td><a href="<?php echo esc_url( $furl ); ?>" target="_blank" rel="noopener"><code><?php echo esc_html( $furl ); ?></code></a></td>
								<td><?php echo $info['cnt'] > 0 ? (int) $info['cnt'] : '-'; ?></td>
								<td><?php echo $exists ? esc_html( size_format( (int) filesize( $fpath ) ) ) : '<em>Not generated yet</em>'; ?></td>
								<td><?php echo $exists ? esc_html( wp_date( 'Y-m-d H:i:s', (int) filemtime( $fpath ) ) ) : '-'; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<div class="card" style="max-width:960px;padding:16px 20px;margin-top:14px;">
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
								<label><input type="checkbox" name="enable_arukereso" value="1" <?php checked( ! empty( $settings['enable_arukereso'] ) ); ?> /> Árukereső (<code>arukereso.xml</code>)</label>
							</td>
						</tr>
						<tr>
							<th scope="row">Meta WebP &rarr; JPEG Cache</th>
							<td>
								<label><input type="checkbox" name="convert_webp_for_meta" value="1" <?php checked( ! empty( $settings['convert_webp_for_meta'] ) ); ?> /> Convert <code>.webp</code> images to cached local <code>.jpg</code> files for Meta Catalog</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_fallback_brand">Fallback Brand (Meta / Árukereső)</label></th>
							<td><input type="text" id="xfw_fallback_brand" name="fallback_brand" class="regular-text" value="<?php echo esc_attr( (string) $settings['fallback_brand'] ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_default_gcat">Default Google Taxonomy ID</label></th>
							<td><input type="text" id="xfw_default_gcat" name="default_google_cat_id" class="small-text" value="<?php echo esc_attr( (string) $settings['default_google_cat_id'] ); ?>" /> <span class="description">Default: <code>436</code> (Furniture).</span></td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_free_thresh">Free Shipping Threshold (strictly greater than)</label></th>
							<td><input type="number" min="0" id="xfw_free_thresh" name="free_shipping_threshold" class="small-text" value="<?php echo (int) $settings['free_shipping_threshold']; ?>" /> <span class="description">Emits <code>&lt;delivery_cost&gt;FREE&lt;/delivery_cost&gt;</code> in Árukereső and <code>custom_label_1</code> bucket (0 = disabled).</span></td>
						</tr>
						<tr>
							<th scope="row"><label for="xfw_express_slugs">Express Category Slug Keywords</label></th>
							<td><input type="text" id="xfw_express_slugs" name="express_slugs" class="regular-text" value="<?php echo esc_attr( (string) $settings['express_slugs'] ); ?>" /> <span class="description">Comma-separated category slug fragments (e.g. <code>azonnal,expressz,raktar</code>).</span></td>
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
								<span class="description">DST-safe recalculation every day in WordPress local timezone.</span>
							</td>
						</tr>
					</table>
					<?php submit_button( 'Save Settings' ); ?>
				</form>
			</div>

			<div class="card" style="max-width:960px;padding:16px 20px;margin-top:14px;">
				<h2 style="margin-top:0;">Reliable Nightly Runner (System Cron)</h2>
				<p>To ensure batches run promptly at night even without site traffic (or with <code>DISABLE_WP_CRON</code>), configure a 5-minute system cron job (<code>*/5 * * * *</code>) on your host (e.g. Hostinger hPanel &rarr; Cron Jobs):</p>
				<code style="display:block;padding:10px;background:#f6f7f7;word-break:break-all;">/usr/bin/php <?php echo esc_html( ABSPATH ); ?>wp-cron.php &gt;/dev/null 2&gt;&amp;1</code>
			</div>
		</div>
		<?php
	}
}

register_activation_hook( __FILE__, array( 'XFW_XML_Feeds_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'XFW_XML_Feeds_Plugin', 'deactivate' ) );

XFW_XML_Feeds_Plugin::instance();
