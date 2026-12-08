<?php
/**
 * Pure helper functions for XML Feeds for WooCommerce.
 * Separated from WordPress runtime hooks so they can be unit-tested cleanly in CI.
 *
 * @package XMLFeedsWooCommerce
 */

if ( ! function_exists( 'xfw_scrub_utf8' ) ) {
	/**
	 * Ensure a string is valid UTF-8 so /u PCRE regexes never fail and return null.
	 */
	function xfw_scrub_utf8( $str ): string {
		$str = (string) $str;
		if ( '' === $str ) {
			return '';
		}
		if ( function_exists( 'wp_check_invalid_utf8' ) ) {
			$checked = wp_check_invalid_utf8( $str, true );
			if ( '' !== $checked ) {
				return $checked;
			}
		}
		if ( function_exists( 'mb_scrub' ) ) {
			return (string) mb_scrub( $str, 'UTF-8' );
		}
		if ( function_exists( 'iconv' ) ) {
			$converted = @iconv( 'UTF-8', 'UTF-8//IGNORE', $str );
			if ( is_string( $converted ) ) {
				return $converted;
			}
		}
		return $str;
	}
}

if ( ! function_exists( 'xfw_decode_plain' ) ) {
	/**
	 * Decode WordPress HTML-encoded labels (term names, brand names, site title) into clean plain text
	 * so xfw_xml_safe() never produces double-encoded entities like "&amp;amp;".
	 */
	function xfw_decode_plain( $str, int $max_len = 0 ): string {
		$txt = xfw_scrub_utf8( $str );
		if ( '' === $txt ) {
			return '';
		}
		$txt = html_entity_decode( $txt, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$txt = html_entity_decode( $txt, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$txt = str_replace( "\xC2\xA0", ' ', $txt );
		$txt = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $txt );
		$txt = str_replace( array( "\xEF\xBF\xBE", "\xEF\xBF\xBF" ), '', $txt );
		$collapsed = preg_replace( '/\s+/u', ' ', $txt );
		if ( is_string( $collapsed ) ) {
			$txt = $collapsed;
		}
		$txt = trim( $txt );

		if ( $max_len > 0 && mb_strlen( $txt, 'UTF-8' ) > $max_len ) {
			$txt = rtrim( mb_substr( $txt, 0, $max_len, 'UTF-8' ) );
		}
		return $txt;
	}
}

if ( ! function_exists( 'xfw_xml_safe' ) ) {
	/**
	 * Strip XML 1.0 forbidden characters (control chars, U+FFFE, U+FFFF), scrub invalid UTF-8, and escape XML entities.
	 */
	function xfw_xml_safe( $str ): string {
		$str = xfw_scrub_utf8( $str );
		$str = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $str );
		// Strip U+FFFE and U+FFFF which are illegal in XML 1.0 even though valid in UTF-8.
		$str = str_replace( array( "\xEF\xBF\xBE", "\xEF\xBF\xBF" ), '', $str );
		return htmlspecialchars( $str, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'xfw_clean_text' ) ) {
	/**
	 * Convert HTML/shortcode product copy into clean plain text without word gluing, double entities, or UTF-8 failure.
	 */
	function xfw_clean_text( $html, int $max_len = 5000 ): string {
		$txt = xfw_scrub_utf8( $html );
		if ( '' === $txt ) {
			return '';
		}
		$txt = (string) preg_replace( '/<!--.*?-->/s', ' ', $txt );
		$txt = (string) preg_replace( '/\[\/?[a-z0-9_-]+[^\]]*\]/i', ' ', $txt );
		$txt = (string) preg_replace( '/<br\s*\/?>/i', ' ', $txt );
		$txt = (string) preg_replace( '/<\/(p|div|li|tr|td|th|h[1-6])>/i', ' ', $txt );
		$txt = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $txt ) : strip_tags( $txt );
		$txt = xfw_decode_plain( $txt, 0 );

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
	 * Validate GS1 Mod-10 GTIN-8 / GTIN-12 / GTIN-13 / GTIN-14 while preserving leading zeros,
	 * rejecting all-zero codes, and rejecting GS1 restricted/in-store/coupon prefixes.
	 */
	function xfw_valid_gtin( $raw, bool $allow_ean8 = true ): string {
		$code = (string) preg_replace( '/[\s\-]+/', '', trim( (string) $raw ) );
		if ( ! preg_match( '/^\d{8}$|^\d{12}$|^\d{13}$|^\d{14}$/', $code ) ) {
			return '';
		}
		if ( preg_match( '/^0+$/', $code ) ) {
			return '';
		}
		$len = strlen( $code );
		if ( 8 === $len ) {
			if ( ! $allow_ean8 ) {
				return '';
			}
			// GS1 EAN-8 restricted prefixes (0 = velocity/RCN, 2 = in-store).
			if ( in_array( substr( $code, 0, 1 ), array( '0', '2' ), true ) ) {
				return '';
			}
		} elseif ( 12 === $len ) {
			// UPC-A restricted prefixes: 2 (in-store), 4 (retailer internal), 5 (coupons).
			if ( in_array( substr( $code, 0, 1 ), array( '2', '4', '5' ), true ) ) {
				return '';
			}
		} elseif ( 13 === $len ) {
			// EAN-13 restricted prefixes: 2xx, 02, 04, 05 (UPC coupons), 98/99 (coupons).
			$p2 = substr( $code, 0, 2 );
			if ( '2' === substr( $code, 0, 1 ) || in_array( $p2, array( '02', '04', '05', '98', '99' ), true ) ) {
				return '';
			}
		} elseif ( 14 === $len ) {
			// GTIN-14 indicator digit + inner GTIN-13 restricted prefix check.
			$inner1 = substr( $code, 1, 1 );
			$inner2 = substr( $code, 1, 2 );
			if ( '2' === $inner1 || in_array( $inner2, array( '02', '04', '05', '98', '99' ), true ) ) {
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

if ( ! function_exists( 'xfw_match_taxonomy_segment' ) ) {
	/**
	 * Match a single normalized segment (product name or category name) against verified official
	 * Google Product Taxonomy numeric IDs using Unicode word-start boundaries.
	 * Returns '' when no specific rule matches.
	 */
	function xfw_match_taxonomy_segment( string $segment ): string {
		$norm = mb_strtolower( xfw_decode_plain( $segment ), 'UTF-8' );
		if ( '' === $norm ) {
			return '';
		}
		// Normalize hyphens and slashes to spaces so "TV-szekrény" matches "tv szekrény".
		$norm = (string) preg_replace( '/[\-\/]+/u', ' ', $norm );
		$norm = trim( (string) preg_replace( '/\s+/u', ' ', $norm ) );

		// Exclude furniture accessories/covers/hardware so they do not misclassify as full furniture items.
		if ( preg_match( '/(?<!\p{L})(székhuzat|székpárna|kanapéhuzat|matracvédő|ágynemű|bútorszerelvény|chair cover|sofa cover|mattress protector)(?!\p{L})/u', $norm ) ) {
			return '';
		}

		// Evaluate lighting & decor FIRST so "asztali lámpa", "desk lamp", "bedside lamp",
		// "kerti lámpa", and "fürdőszoba tükör" are never hijacked by table/bed/outdoor/vanity rules.
		$rules = array(
			// Lighting (594)
			'/(?<!\p{L})(lámpa|csillár|falikar|világítás|lamp|chandelier|sconce)/u'            => '594',
			// Mirrors (595) & Rugs (598)
			'/(?<!\p{L})(tükör|mirror)/u'                                                      => '595',
			'/(?<!\p{L})(szőnyeg|rug)/u'                                                       => '598',
			// Plumbing / Faucets / Sinks (before generic bathroom vanity)
			'/(?<!\p{L})(csaptelep|faucet)/u'                                                  => '2032',
			'/(?<!\p{L})(mosdó|bathroom sink)/u'                                               => '2886',
			'/(?<!\p{L})(vízszerelvény|plumbing)/u'                                            => '133',
			// Outdoor furniture (4299)
			'/(?<!\p{L})(kerti|outdoor)/u'                                                     => '4299',
			// Sofas (460) — before beds & tables, except explicit sofa table / console table
			'/(?<!\p{L})(konzolasztal|console table|sofa table)/u'                             => '1602',
			'/(?<!\p{L})(kanapéágy|sarokkanapé|ülőgarnitúra|kanapé|sofa)/u'                    => '460',
			// Nightstands (462) — before cabinets & beds
			'/(?<!\p{L})(éjjeliszekrény|nightstand)/u'                                         => '462',
			// Mattresses (2696) & Beds (505764) — word-start boundary stops "lágy" and "bedroom"!
			'/(?<!\p{L})(matrac|mattress)/u'                                                   => '2696',
			'/(?<!\p{L})(franciaágy|kontinentális ágy|gyerekágy|heverő|ágy|bed)(?!room)/u'     => '505764',
			// Specific Chairs before generic Chairs
			'/(?<!\p{L})(bárszék|bar stool)/u'                                                 => '1463',
			'/(?<!\p{L})(gamer szék|gaming chair)/u'                                           => '6800',
			'/(?<!\p{L})(irodai szék|irodai forgószék|office chair)/u'                         => '2045',
			'/(?<!\p{L})(étkező forgószék|forgófotel)/u'                                       => '443',
			'/(?<!\p{L})(forgószék)/u'                                                         => '2045',
			'/(?<!\p{L})(puff|lábtartó|ottoman)/u'                                             => '458',
			// Specific Tables before generic Chairs/Tables
			'/(?<!\p{L})(dohányzóasztal|coffee table)/u'                                       => '1395',
			'/(?<!\p{L})(íróasztal|desk)/u'                                                    => '4191',
			'/(?<!\p{L})(étkezőasztal|dining table)/u'                                         => '4355',
			// Entertainment centers / TV stands (457) before generic cabinets
			'/(?<!\p{L})(tv állvány|tv szekrény|tv stand)/u'                                   => '457',
			// Bathroom vanities (2081)
			'/(?<!\p{L})(fürdőszoba|bathroom vanity)/u'                                        => '2081',
			// Cabinets & Storage (6356) before generic shelf so "polcos komód" -> 6356
			'/(?<!\p{L})(komód|vitrin|gardrób|cipőszekrény|szekrény|tálaló|cabinet)/u'         => '6356',
			// Bookcases & Shelving (465)
			'/(?<!\p{L})(könyvespolc|polc|bookcase)/u'                                         => '465',
			// Generic Chairs (443) & Generic Tables (6392)
			'/(?<!\p{L})(fotel|karosszék|szék|chair)/u'                                        => '443',
			'/(?<!\p{L})(asztal|table)/u'                                                      => '6392',
		);

		foreach ( $rules as $pattern => $cid ) {
			if ( 1 === preg_match( $pattern, $norm ) ) {
				return $cid;
			}
		}

		return '';
	}
}

if ( ! function_exists( 'xfw_match_google_taxonomy_id' ) ) {
	/**
	 * Map product title + category breadcrumb to verified official Google Product Taxonomy numeric IDs.
	 * Source: https://www.google.com/basepages/producttype/taxonomy-with-ids.en-US.txt
	 * Evaluates product name first, then leaf category, then parent categories deepest-first so a parent
	 * like "Asztalok és székek" never overrides a specific product title like "Tölgy étkezőasztal".
	 */
	function xfw_match_google_taxonomy_id( string $breadcrumb, string $product_name = '', string $default_id = '436' ): string {
		$default_id = preg_replace( '/\D+/', '', $default_id );
		if ( '' === $default_id ) {
			$default_id = '436';
		}

		$candidates = array();
		if ( '' !== trim( $product_name ) ) {
			$candidates[] = $product_name;
		}
		if ( '' !== trim( $breadcrumb ) ) {
			$parts = array_reverse( array_map( 'trim', explode( '>', $breadcrumb ) ) );
			foreach ( $parts as $part ) {
				if ( '' !== $part ) {
					$candidates[] = $part;
				}
			}
		}

		// If any category ancestor marks Outdoor Furniture (e.g. "Kerti bútorok > Székek") and product is NOT lighting,
		// prefer 4299 Outdoor Furniture before falling back to indoor Chair/Table.
		$bread_low = mb_strtolower( xfw_decode_plain( $breadcrumb ), 'UTF-8' );
		$name_low  = mb_strtolower( xfw_decode_plain( $product_name ), 'UTF-8' );
		$is_light  = ( 1 === preg_match( '/(?<!\p{L})(lámpa|csillár|falikar|világítás|lamp)/u', $name_low . ' ' . $bread_low ) );
		if ( ! $is_light && 1 === preg_match( '/(?<!\p{L})(kerti|outdoor)/u', $name_low . ' ' . $bread_low ) ) {
			return '4299';
		}

		foreach ( $candidates as $seg ) {
			$matched = xfw_match_taxonomy_segment( $seg );
			if ( '' !== $matched ) {
				return $matched;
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
	function xfw_price_tier_label( float $gross_amount, float $free_shipping_threshold = 800000, string $currency = 'HUF' ): string {
		if ( $free_shipping_threshold > 0 && $gross_amount >= $free_shipping_threshold ) {
			return 'Free Shipping Tier';
		}
		$currency = strtoupper( trim( $currency ) );
		if ( 'HUF' === $currency || '' === $currency ) {
			if ( $gross_amount >= 800000 ) {
				return '800k+';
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
		// Standard decimal currencies (EUR, USD, GBP, etc.).
		if ( $gross_amount >= 2000 ) {
			return '2000+';
		}
		if ( $gross_amount >= 1000 ) {
			return '1000-2000';
		}
		if ( $gross_amount >= 400 ) {
			return '400-1000';
		}
		if ( $gross_amount >= 150 ) {
			return '150-400';
		}
		return '0-150';
	}
}

if ( ! function_exists( 'xfw_slug_matches_express' ) ) {
	/**
	 * Match product category slugs against configured express keywords using hyphen-token matching
	 * while explicitly rejecting negated slugs such as "raktaron-kivul" or "nem-raktaron".
	 */
	function xfw_slug_matches_express( array $term_slugs, array $express_keywords ): bool {
		$clean_kw = array();
		foreach ( $express_keywords as $kw ) {
			$kw = strtolower( trim( (string) $kw ) );
			if ( '' !== $kw ) {
				$clean_kw[] = $kw;
			}
		}
		if ( empty( $clean_kw ) ) {
			return false;
		}
		foreach ( $term_slugs as $slug ) {
			$slug = strtolower( trim( (string) $slug ) );
			if ( '' === $slug ) {
				continue;
			}
			// Guard against negated stock slugs ("raktaron-kivul", "nem-raktaron", "out-of-stock").
			if ( preg_match( '/(^|-)(kivul|nem|nincs|out|elfogyott)(-|$)/', $slug ) ) {
				continue;
			}
			$tokens = explode( '-', $slug );
			foreach ( $clean_kw as $kw ) {
				if ( $slug === $kw ) {
					return true;
				}
				foreach ( $tokens as $tok ) {
					if ( $tok === $kw || 0 === strpos( $tok, $kw ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}
}

if ( ! function_exists( 'xfw_convert_dimension_cm' ) ) {
	/**
	 * Convert a WooCommerce dimension value to Google-accepted "X cm" (or "X in") string.
	 */
	function xfw_convert_dimension_cm( $value, string $wc_unit = 'cm' ): string {
		if ( ! is_numeric( $value ) ) {
			return '';
		}
		$num = (float) $value;
		if ( $num <= 0 ) {
			return '';
		}
		$unit = strtolower( trim( $wc_unit ) );
		if ( 'in' === $unit ) {
			return rtrim( rtrim( number_format( $num, 2, '.', '' ), '0' ), '.' ) . ' in';
		}
		if ( 'mm' === $unit ) {
			$num /= 10.0;
		} elseif ( 'm' === $unit ) {
			$num *= 100.0;
		} elseif ( 'yd' === $unit ) {
			$num *= 91.44;
		}
		return rtrim( rtrim( number_format( $num, 2, '.', '' ), '0' ), '.' ) . ' cm';
	}
}

if ( ! function_exists( 'xfw_convert_weight_kg' ) ) {
	/**
	 * Convert a WooCommerce weight value to Google-accepted "X kg" (or "X g"/"X lb"/"X oz") string.
	 */
	function xfw_convert_weight_kg( $value, string $wc_unit = 'kg' ): string {
		if ( ! is_numeric( $value ) ) {
			return '';
		}
		$num = (float) $value;
		if ( $num <= 0 ) {
			return '';
		}
		$unit = strtolower( trim( $wc_unit ) );
		if ( 'lbs' === $unit || 'lb' === $unit ) {
			return rtrim( rtrim( number_format( $num, 2, '.', '' ), '0' ), '.' ) . ' lb';
		}
		if ( 'oz' === $unit ) {
			return rtrim( rtrim( number_format( $num, 2, '.', '' ), '0' ), '.' ) . ' oz';
		}
		if ( 'g' === $unit ) {
			return rtrim( rtrim( number_format( $num, 2, '.', '' ), '0' ), '.' ) . ' g';
		}
		return rtrim( rtrim( number_format( $num, 2, '.', '' ), '0' ), '.' ) . ' kg';
	}
}
