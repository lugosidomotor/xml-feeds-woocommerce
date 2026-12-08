<?php
/**
 * Pure helper functions for XML Feeds for WooCommerce.
 * Separated from WordPress runtime hooks so they can be unit-tested cleanly in CI.
 *
 * @package XMLFeedsWooCommerce
 */

if ( ! function_exists( 'xfw_xml_safe' ) ) {
	/**
	 * Strip XML 1.0 forbidden control characters, sanitize malformed UTF-8, and escape XML entities.
	 */
	function xfw_xml_safe( $str ): string {
		$str = (string) $str;
		if ( function_exists( 'wp_check_invalid_utf8' ) ) {
			$str = wp_check_invalid_utf8( $str, true );
		} elseif ( function_exists( 'iconv' ) ) {
			$converted = @iconv( 'UTF-8', 'UTF-8//IGNORE', $str );
			if ( is_string( $converted ) ) {
				$str = $converted;
			}
		}
		$str = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $str );
		return htmlspecialchars( $str, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'xfw_clean_text' ) ) {
	/**
	 * Convert HTML/shortcode product copy into clean plain text without word gluing or double entities.
	 */
	function xfw_clean_text( $html, int $max_len = 5000 ): string {
		$txt = (string) $html;
		if ( '' === $txt ) {
			return '';
		}
		$txt = (string) preg_replace( '/<!--.*?-->/s', ' ', $txt );
		$txt = (string) preg_replace( '/\[\/?[a-z0-9_-]+[^\]]*\]/i', ' ', $txt );
		$txt = (string) preg_replace( '/<br\s*\/?>/i', ' ', $txt );
		$txt = (string) preg_replace( '/<\/(p|div|li|tr|td|th|h[1-6])>/i', ' ', $txt );
		$txt = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $txt ) : strip_tags( $txt );
		$txt = html_entity_decode( $txt, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$txt = html_entity_decode( $txt, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$txt = str_replace( "\xC2\xA0", ' ', $txt );
		$txt = (string) preg_replace( '/\s+/u', ' ', $txt );
		$txt = trim( $txt );

		if ( $max_len > 0 && mb_strlen( $txt, 'UTF-8' ) > $max_len ) {
			$cut        = mb_substr( $txt, 0, $max_len - 1, 'UTF-8' );
			$last_space = mb_strrpos( $cut, ' ', 0, 'UTF-8' );
			if ( false !== $last_space && $last_space > (int) ( $max_len * 0.7 ) ) {
				$cut = mb_substr( $cut, 0, $last_space, 'UTF-8' );
			}
			$txt = rtrim( $cut, ' ,;:-' ) . '…';
		}
		return $txt;
	}
}

if ( ! function_exists( 'xfw_valid_gtin' ) ) {
	/**
	 * Validate GS1 Mod-10 GTIN-8 / GTIN-12 / GTIN-13 / GTIN-14 while preserving leading zeros
	 * and rejecting GS1 restricted/in-store/coupon prefixes.
	 */
	function xfw_valid_gtin( $raw ): string {
		$code = (string) preg_replace( '/[\s\-]+/', '', trim( (string) $raw ) );
		if ( ! preg_match( '/^\d{8}$|^\d{12}$|^\d{13}$|^\d{14}$/', $code ) ) {
			return '';
		}
		$len = strlen( $code );
		if ( 13 === $len ) {
			$p2 = substr( $code, 0, 2 );
			if ( '2' === substr( $code, 0, 1 ) || in_array( $p2, array( '02', '04', '98', '99' ), true ) ) {
				return '';
			}
		} elseif ( 12 === $len ) {
			if ( in_array( substr( $code, 0, 1 ), array( '2', '4', '5' ), true ) ) {
				return '';
			}
		}
		$digits = array_map( 'intval', str_split( $code ) );
		$check  = array_pop( $digits );
		$sum    = 0;
		$rev    = array_reverse( $digits );
		foreach ( $rev as $idx => $d ) {
			$sum += ( 0 === $idx % 2 ) ? ( $d * 3 ) : $d;
		}
		$calc = ( 10 - ( $sum % 10 ) ) % 10;
		return ( $calc === $check ) ? $code : '';
	}
}

if ( ! function_exists( 'xfw_match_google_taxonomy_id' ) ) {
	/**
	 * Map category breadcrumb + product title to verified official Google Product Taxonomy numeric IDs.
	 * Source: https://www.google.com/basepages/producttype/taxonomy-with-ids.en-US.txt
	 * More specific rules are intentionally evaluated first (e.g. outdoor before chair; sofa bed before bed).
	 */
	function xfw_match_google_taxonomy_id( string $breadcrumb, string $product_name = '', string $default_id = '436' ): string {
		$haystack = mb_strtolower( $breadcrumb . ' ' . $product_name, 'UTF-8' );

		$map = array(
			'kerti'             => '4299',   // Furniture > Outdoor Furniture
			'outdoor'           => '4299',
			'kanapéágy'         => '460',    // Furniture > Sofas
			'sarokkanapé'       => '460',
			'ülőgarnitúra'      => '460',
			'kanapé'            => '460',
			'sofa'              => '460',
			'éjjeliszekrény'    => '462',    // Furniture > Tables > Nightstands
			'nightstand'        => '462',
			'matrac'            => '2696',   // Furniture > Beds & Accessories > Mattresses
			'mattress'          => '2696',
			'franciaágy'        => '505764', // Furniture > Beds & Accessories > Beds & Bed Frames
			'kontinentális ágy' => '505764',
			'gyerekágy'         => '505764',
			'ágy'               => '505764',
			'heverő'            => '505764',
			'bed'               => '505764',
			'bárszék'           => '1463',   // Furniture > Chairs > Bar Stools
			'bar stool'         => '1463',
			'gamer szék'        => '6800',   // Furniture > Office Furniture > Gaming Chairs
			'gaming chair'      => '6800',
			'irodai szék'       => '2045',   // Furniture > Office Furniture > Office Chairs
			'forgószék'         => '2045',
			'office chair'      => '2045',
			'puff'              => '458',    // Furniture > Ottomans
			'lábtartó'          => '458',
			'ottoman'           => '458',
			'fotel'             => '443',    // Furniture > Chairs
			'karosszék'         => '443',
			'szék'              => '443',
			'chair'             => '443',
			'dohányzóasztal'    => '1395',   // Furniture > Tables > Accent Tables > Coffee Tables
			'coffee table'      => '1395',
			'íróasztal'         => '4191',   // Furniture > Office Furniture > Desks
			'desk'              => '4191',
			'étkezőasztal'      => '4355',   // Furniture > Tables > Kitchen & Dining Room Tables
			'dining table'      => '4355',
			'konzolasztal'      => '1602',   // Furniture > Tables > Accent Tables > Sofa Tables
			'console table'     => '1602',
			'asztal'            => '6392',   // Furniture > Tables
			'table'             => '6392',
			'tv-állvány'        => '457',    // Furniture > Entertainment Centers & TV Stands
			'tv szekrény'       => '457',
			'tv állvány'        => '457',
			'tv stand'          => '457',
			'könyvespolc'       => '465',    // Furniture > Shelving > Bookcases & Standing Shelves
			'polc'              => '465',
			'bookcase'          => '465',
			'komód'             => '6356',   // Furniture > Cabinets & Storage
			'vitrin'            => '6356',
			'gardrób'           => '6356',
			'szekrény'          => '6356',
			'tálaló'            => '6356',
			'cabinet'           => '6356',
			'csaptelep'         => '2032',   // Hardware > Plumbing > Faucets
			'faucet'            => '2032',
			'mosdó'             => '2886',   // Hardware > Plumbing > Bathroom Sinks
			'szerelvény'        => '133',    // Hardware > Plumbing
			'fürdőszoba'        => '2081',   // Furniture > Cabinets & Storage > Vanities > Bathroom Vanities
			'lámpa'             => '594',    // Home & Garden > Lighting
			'csillár'           => '594',
			'falikar'           => '594',
			'világítás'         => '594',
			'lamp'              => '594',
			'szőnyeg'           => '598',    // Home & Garden > Decor > Rugs
			'rug'               => '598',
			'tükör'             => '595',    // Home & Garden > Decor > Mirrors
			'mirror'            => '595',
		);

		foreach ( $map as $kw => $cid ) {
			if ( false !== mb_strpos( $haystack, $kw, 0, 'UTF-8' ) ) {
				return $cid;
			}
		}

		return $default_id;
	}
}

if ( ! function_exists( 'xfw_format_price_iso' ) ) {
	/**
	 * Format currency amount in Google Merchant & Meta standard format ("122900 HUF" or "129.90 EUR").
	 */
	function xfw_format_price_iso( float $amount, string $currency = 'HUF' ): string {
		$currency = strtoupper( trim( $currency ) );
		if ( '' === $currency ) {
			$currency = 'HUF';
		}
		if ( 'HUF' === $currency || 'JPY' === $currency || 'KRW' === $currency ) {
			return (int) round( $amount ) . ' ' . $currency;
		}
		return number_format( $amount, 2, '.', '' ) . ' ' . $currency;
	}
}

if ( ! function_exists( 'xfw_price_tier_label' ) ) {
	/**
	 * Bucket price into clean custom_label_1 segments for ROAS campaign bidding.
	 */
	function xfw_price_tier_label( int $gross_amount, int $free_shipping_threshold = 800000 ): string {
		if ( $free_shipping_threshold > 0 && $gross_amount > $free_shipping_threshold ) {
			return 'Free Shipping Tier';
		}
		if ( $gross_amount >= 400000 ) {
			return '400k-800k';
		}
		if ( $gross_amount >= 150000 ) {
			return '150k-400k';
		}
		if ( $gross_amount >= 50000 ) {
			return '50k-150k';
		}
		return '0-50k';
	}
}
