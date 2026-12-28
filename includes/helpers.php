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

if ( ! function_exists( 'xfw_strip_shortcode_tags' ) ) {
	/**
	 * Remove shortcode TAGS (keeping enclosed text) without eating ordinary bracketed copy such as
	 * "Méret [cm]" or "[2 db]". A bracketed token counts as a shortcode when it is a closing/opening tag
	 * of a page-builder style name (contains "_" or "-", e.g. vc_row, ux_banner, et_pb_text), a known
	 * WordPress/Flatsome layout tag (row, col, section, button, gap, tabgroup…), or carries attributes.
	 */
	function xfw_strip_shortcode_tags( string $txt ): string {
		if ( false === strpos( $txt, '[' ) ) {
			return $txt;
		}
		$known = 'caption|gallery|embed|audio|video|playlist|row|row_inner|col|col_inner|column|columns|section|button|gap|title|divider|tabgroup|tab|tabs|accordion|accordion-item|toggle|lightbox|block|map|share|follow|logo|dropcap|tooltip|blockquote|spacer|separator|product|products|featured_box|text_box|scroll_to';
		// Page-builder names (with "_" or "-") and known layout tags, opening or closing, with optional attributes.
		$txt = (string) preg_replace( '/\[\/?(?:[a-z][a-z0-9]*(?:[_-][a-z0-9]+)+|(?:' . $known . '))(?=[\s\]\/])[^\[\]]*\]/i', ' ', $txt );
		// Any other opening tag that carries name="value" style attributes.
		$txt = (string) preg_replace( '/\[[a-z][a-z0-9]*\s+[a-z0-9_-]+\s*=\s*[^\[\]]*\]/i', ' ', $txt );
		return $txt;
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
		$txt = xfw_strip_shortcode_tags( $txt );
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

if ( ! function_exists( 'xfw_normalize_taxonomy_segment' ) ) {
	/**
	 * Lowercase + decode a product name / category name and turn separators into single spaces
	 * so "TV-állvány", "Lámpák > Modern / minimál" and "Tárolók, éjjeliszekrények" match cleanly.
	 */
	function xfw_normalize_taxonomy_segment( string $segment ): string {
		$norm = mb_strtolower( xfw_decode_plain( $segment ), 'UTF-8' );
		if ( '' === $norm ) {
			return '';
		}
		$norm = (string) preg_replace( '/[\-\/_|,;:()\[\]+]+/u', ' ', $norm );
		return trim( (string) preg_replace( '/\s+/u', ' ', $norm ) );
	}
}

if ( ! function_exists( 'xfw_taxonomy_rules' ) ) {
	/**
	 * Ordered Google Product Taxonomy rules (first match per segment wins).
	 * Source of IDs: https://www.google.com/basepages/producttype/taxonomy-with-ids.en-US.txt
	 *
	 * Hungarian compounds put the head noun LAST (étkező|szék, fali|polc, fekvő|fotel, mosdó|szekrény)
	 * and plurals lengthen the final vowel (lámpa → lámpák, garnitúra → garnitúrák, tükör → tükrök),
	 * so Hungarian heads are anchored at the END of a word with an optional plural suffix, while
	 * English words are anchored on both sides ("rug" must not hit "rugós", "table" not "tablet").
	 *
	 * Each rule: [ pattern, google_id, weak, family ].
	 *  - weak = generic head ("szék", "asztal", "szekrény"…) that a later, more specific rule of the
	 *    same family (e.g. leaf category "Forgó étkezőszékek") may refine.
	 *  - google_id 'STOP' = hardware / spare parts: stop matching and use the default ID.
	 */
	function xfw_taxonomy_rules(): array {
		static $rules = null;
		if ( null !== $rules ) {
			return $rules;
		}
		$b = '(?<!\p{L})'; // Word start.
		$e = '(?!\p{L})';  // Word end.

		$defs = array(
			// Hardware, spare parts.
			array( $b . '(?:bútorszerelvény(?:ek)?|alkatrész(?:ek)?|furniture\s+hardware)' . $e, 'STOP', false, 'stop' ),

			// Covers, protectors, bedding & cushions — before the furniture they belong to.
			array( '(?:szék|kanapé|fotel|párna|garnitúra|matrac)huzat(?:ok)?' . $e . '|' . $b . '(?:chair|sofa|couch)\s+covers?' . $e, '599', false, 'decor' ),
			array( 'matracvédő(?:k)?' . $e . '|' . $b . 'matrac\s+védő(?:k)?' . $e . '|' . $b . 'mattress\s+protectors?' . $e, '4452', false, 'bedding' ),
			array( '(?:fedőmatrac|matractopper)(?:ok)?' . $e . '|' . $b . '(?:mattress\s+)?toppers?' . $e, '2991', false, 'bedding' ),
			array( $b . 'ágynemű(?:k|garnitúra|garnitúrák)?' . $e . '|(?:ágytakaró|takaró)(?:k)?' . $e . '|' . $b . '(?:bedding|bedspreads?)' . $e, '569', false, 'bedding' ),
			array( 'díszpárn(?:a|ák)' . $e . '|' . $b . 'throw\s+pillows?' . $e, '4454', false, 'decor' ),
			array( '(?:ülőpárn(?:a|ák)|székpárn(?:a|ák))' . $e . '|' . $b . '(?:seat|chair)\s+cushions?' . $e, '4453', false, 'decor' ),

			// Lighting — before tables/beds so "asztali lámpa" or "bedside lamp" stay lighting.
			array( '(?:lámpabúr(?:a|ák)|lámpaernyő(?:k)?)' . $e . '|' . $b . 'lamp\s?shades?' . $e, '3185', false, 'light' ),
			array( 'csillár(?:ok)?' . $e . '|' . $b . 'chandeliers?' . $e, '2249', false, 'light' ),
			array( $b . 'mennyezeti\s+(?:lámp(?:a|ák)|világító\p{L}*)' . $e . '|' . $b . 'plafon\p{L}*|függeszték(?:ek)?' . $e . '|függőlámp(?:a|ák)' . $e . '|' . $b . '(?:ceiling\s+lights?|pendant\s+(?:lamps?|lights?))' . $e, '2524', false, 'light' ),
			array( $b . '(?:falikar(?:ok)?|fali\s?lámp(?:a|ák))' . $e . '|' . $b . '(?:sconces?|wall\s+(?:lamps?|lights?))' . $e, '6073', false, 'light' ),
			array( '(?:lámpa|állólámpák)' . $e . '|' . $b . '(?:asztali|olvasó|éjjeli)\s?lámpák' . $e . '|' . $b . 'lamps?' . $e, '4636', false, 'light' ),
			array( '(?:lámpák|lámpatest(?:ek)?|világítás)' . $e . '|' . $b . 'lighting' . $e, '594', true, 'light' ),

			// Decor.
			array( 'tük(?:ör|rök)' . $e . '|' . $b . 'mirrors?' . $e, '595', false, 'decor' ),
			array( 'szőnyeg(?:ek)?' . $e . '|' . $b . 'rugs?' . $e, '598', false, 'decor' ),
			array( 'váz(?:a|ák)' . $e . '|' . $b . 'vases?' . $e, '602', false, 'decor' ),
			array( '(?:kaspó(?:k)?|virágtartó(?:k)?)' . $e . '|' . $b . '(?:planters?|flower\s?pots?)' . $e, '721', false, 'decor' ),
			array( $b . '(?:fali|álló|asztali)\s?ór(?:a|ák)' . $e . '|' . $b . 'clocks?' . $e, '3890', false, 'decor' ),
			array( 'fogas(?:ok)?' . $e . '|' . $b . '(?:coat|hat)\s+racks?' . $e, '5708', false, 'decor' ),
			array( $b . 'cipő(?:s)?\s?(?:tartó|állvány|rendező|polc)(?:k|ok)?' . $e . '|' . $b . 'shoe\s+racks?' . $e, '5559', false, 'storage' ),
			array( '(?:térelválasztó(?:k)?|paraván(?:ok)?)' . $e . '|' . $b . 'room\s+dividers?' . $e, '4163', false, 'furniture' ),

			// Bathroom & plumbing — vanities (mosdószekrény, mosdópult) BEFORE sinks (mosdó).
			array( 'csaptelep(?:ek)?' . $e . '|' . $b . 'faucets?' . $e, '2032', false, 'plumbing' ),
			array( '(?:mosdó|mosdós|fürdőszoba)\s?(?:alsó\s?)?szekrény(?:ek)?' . $e . '|mosdópult(?:ok)?' . $e . '|fürdőszoba\s?bútor(?:ok)?' . $e . '|' . $b . 'bathroom\s+vanit(?:y|ies)' . $e, '2081', false, 'cabinet' ),
			array( '(?:mosdó(?:k)?|kézmosó(?:k)?|mosdókagyló(?:k)?)' . $e . '|' . $b . '(?:bathroom\s+)?sinks?' . $e, '2886', false, 'plumbing' ),
			array( $b . '(?:vízszerelvény(?:ek)?|plumbing)' . $e, '133', false, 'plumbing' ),

			// Outdoor-only items and furniture sets — before the generic heads they contain.
			array( '(?:napozóágy|nyugágy)(?:ak)?' . $e . '|' . $b . 'sun\s?loungers?' . $e, '4105', false, 'outdoor' ),
			array( $b . '(?:kerti|kültéri)\s+(?:bútor\s?)?(?:garnitúr(?:a|ák)|szett(?:ek)?)' . $e . '|' . $b . '(?:outdoor|garden|patio)\s+(?:furniture\s+)?sets?' . $e, '6367', false, 'outdoor' ),
			array( 'étkező\s?(?:garnitúr(?:a|ák)|szett(?:ek)?)' . $e . '|' . $b . 'dining\s+sets?' . $e, '6347', false, 'set' ),
			array( 'hálószoba\s?(?:garnitúr(?:a|ák)|szett(?:ek)?)' . $e . '|' . $b . 'bedroom\s+sets?' . $e, '6346', false, 'set' ),

			// Sofas: modular elements, sofa/console tables, then sofas (before beds: "kanapéágy").
			array( $b . '(?:balos|jobbos|sarok|heverő|fotel|kanapé|ülő|karfás|közép|kiegészítő|záró|ívelt|íves)\s?elem(?:ek)?' . $e . '|ülőrész(?:ek)?' . $e . '|' . $b . 'sectional\s+(?:sofa\s+)?units?' . $e, '500064', false, 'sofa' ),
			array( '(?:konzolasztal|kanapéasztal)(?:ok)?' . $e . '|' . $b . '(?:console|sofa)\s+tables?' . $e, '1602', false, 'table' ),
			array( '(?:kanapé(?:k)?|kanapéágy(?:ak)?|(?:ülő|sarok|kanapé|kárpitos)\s?garnitúr(?:a|ák)|szóf(?:a|ák)|rekamié(?:k)?)' . $e . '|' . $b . '(?:sofas?|couch(?:es)?|sofa\s?beds?|sectionals?)' . $e, '460', false, 'sofa' ),

			// Beds & mattresses ("lágy" = soft, "vágy" = desire are not beds; "matraccal" = "with mattress").
			array( 'fotelágy(?:ak)?' . $e . '|' . $b . 'sleeper\s+chairs?' . $e, '6499', false, 'chair' ),
			array( '(?:kiságy|babaágy)(?:ak)?' . $e . '|' . $b . 'rácsos\s+ágy(?:ak)?' . $e . '|' . $b . 'cribs?' . $e, '6394', false, 'bed' ),
			array( '(?<![lvh])ágy(?:ak)?' . $e . '|' . $b . '(?:ágykeret(?:ek)?|heverő(?:k)?|boxspring\p{L}*)' . $e . '|' . $b . '(?:beds?|bed\s?frames?)' . $e, '505764', false, 'bed' ),
			array( '(?:matrac(?:ok)?|ágybetét(?:ek)?)' . $e . '|' . $b . 'mattress(?:es)?' . $e, '2696', false, 'bed' ),

			// Specific chairs & ottomans.
			array( '(?:bárszék|pultszék)(?:ek)?' . $e . '|' . $b . '(?:bar|counter)\s?stools?' . $e, '1463', false, 'chair' ),
			array( 'etetőszék(?:ek)?' . $e . '|' . $b . 'high\s?chairs?' . $e, '559', false, 'chair' ),
			array( $b . '(?:gamer|gaming)\s?(?:szék(?:ek)?|fotel(?:ek)?|chairs?)' . $e, '6800', false, 'chair' ),
			array( $b . 'irodai\s+\p{L}*(?:szék(?:ek)?|fotel(?:ek)?)' . $e . '|' . $b . '(?:office|desk)\s+chairs?' . $e, '2045', false, 'chair' ),
			array( 'étkező\s?(?:forgó\s?)?szék(?:ek)?' . $e . '|' . $b . 'dining\s+chairs?' . $e, '5886', false, 'chair' ),
			array( '(?:fotel(?:ek)?|karosszék(?:ek)?)' . $e . '|' . $b . '(?:arm\s?chairs?|recliners?|lounge\s+chairs?)' . $e, '6499', false, 'chair' ),
			array( '(?:puff(?:ok)?|lábtartó(?:k)?|otomán(?:ok)?)' . $e . '|' . $b . '(?:ottomans?|poufs?|footstools?)' . $e, '458', false, 'ottoman' ),

			// Benches.
			array( 'étkezőpad(?:ok)?' . $e . '|' . $b . 'étkező\s+pad(?:ok)?' . $e . '|' . $b . 'dining\s+bench(?:es)?' . $e, '6850', false, 'bench' ),
			array( '(?:előszobapad|cipőspad|tárolóspad|ülőpad)(?:ok)?' . $e . '|ülőlád(?:a|ák)' . $e . '|' . $b . '(?:előszoba|cipős|tárolós)\s+pad(?:ok)?' . $e . '|' . $b . '(?:storage|entryway)\s+bench(?:es)?' . $e, '6851', false, 'bench' ),
			array( $b . '(?:pad(?:ok)?|bench(?:es)?)' . $e, '441', true, 'bench' ),

			// Specific tables, TV stands, nightstands.
			array( '(?:dohányzóasztal|kávézóasztal)(?:ok)?' . $e . '|' . $b . 'kávézó\s+asztal(?:ok)?' . $e . '|' . $b . 'coffee\s+tables?' . $e, '1395', false, 'table' ),
			array( '(?:fésülködőasztal|sminkasztal)(?:ok)?' . $e . '|' . $b . 'fésülködő\s+asztal(?:ok)?' . $e . '|' . $b . '(?:dressing|vanity)\s+tables?' . $e, '6360', false, 'cabinet' ),
			array( '(?:íróasztal|számítógépasztal)(?:ok)?' . $e . '|' . $b . '(?:gamer|gaming|számítógép(?:es)?|irodai)\s+asztal(?:ok)?' . $e . '|' . $b . 'desks?' . $e . '(?!\s+(?:organi[sz]ers?|mats?|pads?|accessor\p{L}*))', '4191', false, 'table' ),
			array( '(?:étkezőasztal|bárasztal)(?:ok)?' . $e . '|' . $b . '(?:étkező|bár)\s+asztal(?:ok)?' . $e . '|' . $b . '(?:bővíthető|nyitható|kihúzható)(?:\s+\p{L}+){0,3}?\s+\p{L}*asztal(?:ok)?' . $e . '|' . $b . '(?:dining|kitchen|bar)\s+tables?' . $e, '4355', false, 'table' ),
			array( $b . 'tv\s?(?:állvány(?:ok)?|szekrény(?:ek)?|asztal(?:ok)?|polc(?:ok)?|elem(?:ek)?|bútor(?:ok)?)' . $e . '|' . $b . '(?:tv\s+stands?|media\s+consoles?|entertainment\s+centers?)' . $e, '457', false, 'media' ),
			array( 'éjjeli\s?szekrény(?:ek)?' . $e . '|' . $b . '(?:nightstands?|bedside\s+tables?)' . $e, '462', false, 'table' ),
			array( '(?:asztalk(?:a|ák)|lerakóasztal(?:ok)?|kisasztal(?:ok)?)' . $e . '|' . $b . '(?:side|end|accent)\s+tables?' . $e, '1549', false, 'table' ),

			// Cabinets & storage.
			array( 'vitrin(?:szekrény)?(?:ek)?' . $e . '|' . $b . '(?:china|display)\s+cabinets?' . $e, '448', false, 'cabinet' ),
			array( '(?:tálaló(?:k)?|tálalószekrény(?:ek)?)' . $e . '|' . $b . '(?:sideboards?|buffets?)' . $e, '447', false, 'cabinet' ),
			array( '(?:gardrób(?:ok)?|gardróbszekrény(?:ek)?|ruhásszekrény(?:ek)?|ruhaszekrény(?:ek)?)' . $e . '|' . $b . '(?:wardrobes?|armoires?)' . $e, '4063', false, 'cabinet' ),
			array( 'cipő\p{L}*szekrény(?:ek)?' . $e . '|' . $b . 'előszoba\s?(?:fal(?:ak)?|bútor(?:ok)?|szekrény(?:ek)?|panel(?:ek)?)' . $e, '6356', false, 'cabinet' ),
			array( 'komód(?:ok)?' . $e . '|' . $b . '(?:dressers?|chests?\s+of\s+drawers)' . $e, '4195', true, 'cabinet' ),

			// Shelving.
			array( 'fali\s?polc(?:ok)?' . $e . '|' . $b . '(?:wall|floating)\s+shel(?:f|ves)' . $e, '6372', false, 'shelf' ),
			array( '(?:polc(?:ok)?|polcrendszer(?:ek)?)' . $e . '|' . $b . '(?:bookcases?|bookshel(?:f|ves)|shel(?:f|ves)|shelving)' . $e, '465', false, 'shelf' ),

			// Generic heads (weak): refined by a later specific rule of the same family.
			array( '(?:szekrény(?:ek)?|tároló(?:k)?)' . $e . '|' . $b . '(?:cabinets?|cupboards?)' . $e, '6356', true, 'cabinet' ),
			array( $b . 'stools?' . $e, '1463', false, 'chair' ),
			array( 'szék(?:ek)?' . $e . '|' . $b . 'chairs?' . $e, '443', true, 'chair' ),
			array( 'asztal(?:ok)?' . $e . '|' . $b . 'tables?' . $e, '6392', true, 'table' ),
		);

		$rules = array();
		foreach ( $defs as $def ) {
			$rules[] = array(
				'pattern' => '/' . $def[0] . '/u',
				'id'      => $def[1],
				'weak'    => (bool) $def[2],
				'family'  => $def[3],
			);
		}
		return $rules;
	}
}

if ( ! function_exists( 'xfw_match_taxonomy_rule' ) ) {
	/**
	 * Return the first matching taxonomy rule for one segment (product name or one category name),
	 * as array{id:string, weak:bool, family:string}, or null when nothing matches.
	 */
	function xfw_match_taxonomy_rule( string $segment ): ?array {
		$norm = xfw_normalize_taxonomy_segment( $segment );
		if ( '' === $norm ) {
			return null;
		}
		foreach ( xfw_taxonomy_rules() as $rule ) {
			if ( 1 === preg_match( $rule['pattern'], $norm ) ) {
				return array(
					'id'     => $rule['id'],
					'weak'   => $rule['weak'],
					'family' => $rule['family'],
				);
			}
		}
		return null;
	}
}

if ( ! function_exists( 'xfw_match_taxonomy_segment' ) ) {
	/**
	 * Backwards-compatible wrapper: Google taxonomy ID for a single segment, or '' when nothing matches.
	 */
	function xfw_match_taxonomy_segment( string $segment ): string {
		$hit = xfw_match_taxonomy_rule( $segment );
		return ( null === $hit || 'STOP' === $hit['id'] ) ? '' : $hit['id'];
	}
}

if ( ! function_exists( 'xfw_outdoor_taxonomy_id' ) ) {
	/**
	 * Map an indoor furniture ID to its Outdoor Furniture counterpart. Non-furniture IDs (lighting,
	 * planters, decor, bathroom…) are returned unchanged.
	 */
	function xfw_outdoor_taxonomy_id( string $id ): string {
		static $map = array(
			'443'    => '6828', // Chairs -> Outdoor Chairs.
			'5886'   => '6828',
			'6499'   => '6828',
			'1463'   => '6828',
			'6800'   => '6828',
			'2045'   => '6828',
			'6392'   => '2684', // Tables -> Outdoor Tables.
			'4355'   => '2684',
			'1395'   => '2684',
			'1549'   => '2684',
			'1602'   => '2684',
			'4191'   => '2684',
			'462'    => '2684',
			'460'    => '4513', // Sofas -> Outdoor Sofas.
			'500064' => '500111',
			'458'    => '6822',
			'441'    => '5044', // Benches -> Outdoor Benches.
			'6850'   => '5044',
			'6851'   => '5044',
			'505764' => '6892',
			'6345'   => '6367',
			'6346'   => '6367',
			'6347'   => '6367',
			'6356'   => '7310', // Cabinets & Storage -> Outdoor Storage Boxes.
			'436'    => '4299',
			'465'    => '4299',
			'6372'   => '4299',
			'4195'   => '4299',
			'448'    => '4299',
			'447'    => '4299',
			'4063'   => '4299',
			'457'    => '4299',
		);
		return $map[ $id ] ?? $id;
	}
}

if ( ! function_exists( 'xfw_match_google_taxonomy_id' ) ) {
	/**
	 * Map product title + category breadcrumb to official Google Product Taxonomy numeric IDs.
	 *
	 * Segments are evaluated product name → leaf category → ancestors. The first specific match wins;
	 * a generic ("weak") match such as "ISLA forgószék" → Chairs is kept but may be refined by a later,
	 * specific match of the same family (leaf "Forgó étkezőszékek" → Kitchen & Dining Room Chairs).
	 * "kerti/kültéri/outdoor" anywhere moves furniture results to the Outdoor Furniture branch.
	 */
	function xfw_match_google_taxonomy_id( string $breadcrumb, string $product_name = '', string $default_id = '436' ): string {
		$default_id = (string) preg_replace( '/\D+/', '', $default_id );
		if ( '' === $default_id ) {
			$default_id = '436';
		}

		$candidates = array();
		if ( '' !== trim( $product_name ) ) {
			$candidates[] = $product_name;
		}
		if ( '' !== trim( $breadcrumb ) ) {
			foreach ( array_reverse( array_map( 'trim', explode( '>', $breadcrumb ) ) ) as $part ) {
				if ( '' !== $part ) {
					$candidates[] = $part;
				}
			}
		}

		$best = null;
		foreach ( $candidates as $seg ) {
			$hit = xfw_match_taxonomy_rule( $seg );
			if ( null === $hit ) {
				continue;
			}
			if ( 'STOP' === $hit['id'] ) {
				return $default_id;
			}
			if ( null === $best ) {
				$best = $hit;
				if ( ! $hit['weak'] ) {
					break;
				}
				continue;
			}
			if ( ! $hit['weak'] && $hit['family'] === $best['family'] ) {
				$best = $hit;
				break;
			}
		}

		$id      = null !== $best ? $best['id'] : $default_id;
		$context = xfw_normalize_taxonomy_segment( $product_name . ' ' . str_replace( '>', ' ', $breadcrumb ) );
		if ( 1 === preg_match( '/(?<!\p{L})(?:kerti|kültéri|outdoor|garden|patio)(?!\p{L})/u', $context ) ) {
			$id = xfw_outdoor_taxonomy_id( $id );
		}
		return $id;
	}
}

if ( ! function_exists( 'xfw_google_taxonomy_labels' ) ) {
	/**
	 * Labels for the Google taxonomy IDs this plugin emits or suggests (admin hints / datalist).
	 */
	function xfw_google_taxonomy_labels(): array {
		return array(
			'436'    => 'Furniture',
			'443'    => 'Furniture > Chairs',
			'5886'   => 'Furniture > Chairs > Kitchen & Dining Room Chairs',
			'6499'   => 'Furniture > Chairs > Arm Chairs, Recliners & Sleeper Chairs',
			'1463'   => 'Furniture > Chairs > Table & Bar Stools',
			'6800'   => 'Furniture > Chairs > Gaming Chairs',
			'559'    => 'Furniture > Baby & Toddler Furniture > High Chairs & Booster Seats',
			'2045'   => 'Furniture > Office Furniture > Office Chairs',
			'458'    => 'Furniture > Ottomans',
			'460'    => 'Furniture > Sofas',
			'500064' => 'Furniture > Sofa Accessories > Sectional Sofa Units',
			'505764' => 'Furniture > Beds & Accessories > Beds & Bed Frames',
			'6394'   => 'Furniture > Baby & Toddler Furniture > Cribs & Toddler Beds',
			'2696'   => 'Furniture > Beds & Accessories > Mattresses',
			'441'    => 'Furniture > Benches',
			'6850'   => 'Furniture > Benches > Kitchen & Dining Benches',
			'6851'   => 'Furniture > Benches > Storage & Entryway Benches',
			'6392'   => 'Furniture > Tables',
			'4355'   => 'Furniture > Tables > Kitchen & Dining Room Tables',
			'1395'   => 'Furniture > Tables > Accent Tables > Coffee Tables',
			'1549'   => 'Furniture > Tables > Accent Tables > End Tables',
			'1602'   => 'Furniture > Tables > Accent Tables > Sofa Tables',
			'462'    => 'Furniture > Tables > Nightstands',
			'4191'   => 'Furniture > Office Furniture > Desks',
			'457'    => 'Furniture > Entertainment Centers & TV Stands',
			'6356'   => 'Furniture > Cabinets & Storage',
			'4195'   => 'Furniture > Cabinets & Storage > Dressers',
			'447'    => 'Furniture > Cabinets & Storage > Buffets & Sideboards',
			'448'    => 'Furniture > Cabinets & Storage > China Cabinets & Hutches',
			'4063'   => 'Furniture > Cabinets & Storage > Armoires & Wardrobes',
			'2081'   => 'Furniture > Cabinets & Storage > Vanities > Bathroom Vanities',
			'6360'   => 'Furniture > Cabinets & Storage > Vanities > Bedroom Vanities',
			'465'    => 'Furniture > Shelving > Bookcases & Standing Shelves',
			'6372'   => 'Furniture > Shelving > Wall Shelves & Ledges',
			'6345'   => 'Furniture > Furniture Sets',
			'6346'   => 'Furniture > Furniture Sets > Bedroom Furniture Sets',
			'6347'   => 'Furniture > Furniture Sets > Kitchen & Dining Furniture Sets',
			'4163'   => 'Furniture > Room Dividers',
			'4299'   => 'Furniture > Outdoor Furniture',
			'6367'   => 'Furniture > Outdoor Furniture > Outdoor Furniture Sets',
			'6828'   => 'Furniture > Outdoor Furniture > Outdoor Seating > Outdoor Chairs',
			'4513'   => 'Furniture > Outdoor Furniture > Outdoor Seating > Outdoor Sofas',
			'4105'   => 'Furniture > Outdoor Furniture > Outdoor Seating > Sunloungers',
			'2684'   => 'Furniture > Outdoor Furniture > Outdoor Tables',
			'594'    => 'Home & Garden > Lighting',
			'4636'   => 'Home & Garden > Lighting > Lamps',
			'2249'   => 'Home & Garden > Lighting > Lighting Fixtures > Chandeliers',
			'2524'   => 'Home & Garden > Lighting > Lighting Fixtures > Ceiling Light Fixtures',
			'6073'   => 'Home & Garden > Lighting > Lighting Fixtures > Wall Light Fixtures',
			'3185'   => 'Home & Garden > Lighting Accessories > Lamp Shades',
			'595'    => 'Home & Garden > Decor > Mirrors',
			'598'    => 'Home & Garden > Decor > Rugs',
			'602'    => 'Home & Garden > Decor > Vases',
			'3890'   => 'Home & Garden > Decor > Clocks',
			'5708'   => 'Home & Garden > Decor > Coat & Hat Racks',
			'4453'   => 'Home & Garden > Decor > Chair & Sofa Cushions',
			'4454'   => 'Home & Garden > Decor > Throw Pillows',
			'599'    => 'Home & Garden > Decor > Slipcovers',
			'721'    => 'Home & Garden > Lawn & Garden > Gardening > Pots & Planters',
			'4452'   => 'Home & Garden > Linens & Bedding > Bedding > Mattress Protectors',
			'2886'   => 'Hardware > Plumbing > Plumbing Fixtures > Sinks > Bathroom Sinks',
			'2032'   => 'Hardware > Plumbing > Plumbing Fixtures > Faucets',
		);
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

if ( ! function_exists( 'xfw_strip_cdn_image_url' ) ) {
	/**
	 * Unwrap image-CDN rewrites (Optimole, Jetpack Photon / Site Accelerator) back to the origin media URL,
	 * so feeds never depend on a third-party, cache-busted URL that changes whenever the CDN cache is purged.
	 * Unknown URLs are returned unchanged.
	 */
	function xfw_strip_cdn_image_url( $url ): string {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		// Optimole: https://<key>.i.optimole.com/<params…>/<origin URL>.
		if ( preg_match( '#^https?://[^/]+\.i\.optimole\.com/.*?/(https?://.+)$#i', $url, $m ) ) {
			return $m[1];
		}
		// Jetpack Photon: https://i0.wp.com/<host>/<path>?<resize params>.
		if ( preg_match( '#^https?://i[0-3]\.wp\.com/([^?\#]+)#i', $url, $m ) ) {
			return 'https://' . $m[1];
		}
		return $url;
	}
}

if ( ! function_exists( 'xfw_is_choice_placeholder' ) ) {
	/**
	 * True when an attribute value is a choice/option placeholder rather than a real product property,
	 * e.g. "1. kategória", "Egyedi választás", "Választható színek", "fehér vagy fekete".
	 */
	function xfw_is_choice_placeholder( $value ): bool {
		$v = mb_strtolower( xfw_decode_plain( $value ), 'UTF-8' );
		if ( '' === $v ) {
			return true;
		}
		return 1 === preg_match( '/(?<!\p{L})(?:kateg[oó]ri\p{L}*|v[aá]laszthat[oó]\p{L}*|v[aá]laszt[aá]s\p{L}*|egyedi|tetsz[eé]s\s+szerint\p{L}*|vagy|opci[oó]\p{L}*|choose|select|custom)(?!\p{L})/u', $v );
	}
}

if ( ! function_exists( 'xfw_format_feed_color' ) ) {
	/**
	 * Normalize a color attribute for Google/Meta: up to 3 colors joined with "/" (Google spec).
	 * WooCommerce joins multiple terms with ", " (taxonomy) or " | " (custom attributes); a longer list
	 * means "selectable colors", not the item's color, so it is dropped instead of emitted.
	 */
	function xfw_format_feed_color( $raw ): string {
		$val = xfw_decode_plain( $raw );
		if ( '' === $val || xfw_is_choice_placeholder( $val ) ) {
			return '';
		}
		$parts = preg_split( '/\s*(?:\||,|\/|;)\s*/u', $val );
		$clean = array();
		foreach ( (array) $parts as $p ) {
			$p = trim( (string) $p );
			if ( '' !== $p && ! in_array( $p, $clean, true ) ) {
				$clean[] = $p;
			}
		}
		if ( empty( $clean ) || count( $clean ) > 3 ) {
			return '';
		}
		foreach ( $clean as $p ) {
			if ( mb_strlen( $p, 'UTF-8' ) > 40 ) {
				return '';
			}
		}
		return implode( '/', $clean );
	}
}

if ( ! function_exists( 'xfw_format_feed_attr_value' ) ) {
	/**
	 * Normalize a size/material attribute value: drop option placeholders and multi-choice lists
	 * (" | " or more than 3 comma-separated alternatives), keep a single clean value.
	 */
	function xfw_format_feed_attr_value( $raw ): string {
		$val = xfw_decode_plain( $raw );
		if ( '' === $val || xfw_is_choice_placeholder( $val ) || false !== strpos( $val, '|' ) ) {
			return '';
		}
		if ( count( preg_split( '/\s*,\s*/u', $val ) ) > 3 ) {
			return '';
		}
		return mb_substr( $val, 0, 100, 'UTF-8' );
	}
}

if ( ! function_exists( 'xfw_sale_effective_range' ) ) {
	/**
	 * Build g:sale_price_effective_date ("start/end" ISO-8601) ONLY when the sale has a real end date.
	 * Open-ended sales return '' so the sale price stays valid instead of expiring after an invented window
	 * (which would make Google show the regular price while the site still shows the sale price).
	 */
	function xfw_sale_effective_range( int $from_ts, int $to_ts, DateTimeZone $tz, int $now_ts = 0 ): string {
		if ( $to_ts <= 0 ) {
			return '';
		}
		$start_ts = $from_ts > 0 ? $from_ts : ( $now_ts > 0 ? $now_ts : time() );
		if ( $to_ts <= $start_ts ) {
			return '';
		}
		$start = ( new DateTimeImmutable( '@' . $start_ts ) )->setTimezone( $tz );
		$end   = ( new DateTimeImmutable( '@' . $to_ts ) )->setTimezone( $tz );
		return $start->format( 'Y-m-d\TH:i:sP' ) . '/' . $end->format( 'Y-m-d\TH:i:sP' );
	}
}

if ( ! function_exists( 'xfw_resolve_sale_prices' ) ) {
	/**
	 * Decide feed price fields.
	 * - Normal: price = regular gross, sale_price = active gross when genuinely on sale & lower after rounding.
	 * - disable_sale = true: no sale_price anywhere; price = the CURRENT active price (sale or not).
	 *
	 * @return array{price:string, sale:string, has_sale:bool}
	 */
	function xfw_resolve_sale_prices( float $regular_gross, float $active_gross, bool $is_on_sale, bool $disable_sale, string $currency ): array {
		$active_iso = xfw_format_price_iso( $active_gross, $currency );
		if ( $disable_sale ) {
			return array( 'price' => $active_iso, 'sale' => '', 'has_sale' => false );
		}
		$regular_iso = xfw_format_price_iso( $regular_gross, $currency );
		if ( $is_on_sale && $regular_gross > $active_gross && $regular_iso !== $active_iso ) {
			return array( 'price' => $regular_iso, 'sale' => $active_iso, 'has_sale' => true );
		}
		return array( 'price' => $active_iso, 'sale' => '', 'has_sale' => false );
	}
}

if ( ! function_exists( 'xfw_resolve_brand_fields' ) ) {
	/**
	 * Resolve brand values per channel.
	 * - override_brand: one value for EVERY product's Google & Meta g:brand (ignores real brand terms).
	 * - override_manufacturer: one value for EVERY product's Árukereső <manufacturer>.
	 * Without overrides: real brand term → fallback brand (Google only when use_fallback_brand_google).
	 * An enabled override with an empty value falls back to the fallback brand, never to an empty tag.
	 *
	 * @return array{google:string, meta:string, manufacturer:string}
	 */
	function xfw_resolve_brand_fields( string $brand_real, array $settings ): array {
		$fallback = xfw_decode_plain( (string) ( $settings['fallback_brand'] ?? '' ), 70 );
		if ( '' === $fallback ) {
			$fallback = 'Store';
		}
		$real = xfw_decode_plain( $brand_real, 70 );

		$brand_ovr = '';
		if ( ! empty( $settings['override_brand'] ) ) {
			$brand_ovr = xfw_decode_plain( (string) ( $settings['brand_override_value'] ?? '' ), 70 );
			if ( '' === $brand_ovr ) {
				$brand_ovr = $fallback;
			}
		}
		$man_ovr = '';
		if ( ! empty( $settings['override_manufacturer'] ) ) {
			$man_ovr = xfw_decode_plain( (string) ( $settings['manufacturer_override_value'] ?? '' ), 70 );
			if ( '' === $man_ovr ) {
				$man_ovr = $fallback;
			}
		}

		if ( '' !== $brand_ovr ) {
			$google = $brand_ovr;
			$meta   = $brand_ovr;
		} else {
			$google = '' !== $real ? $real : ( ! empty( $settings['use_fallback_brand_google'] ) ? $fallback : '' );
			$meta   = '' !== $real ? $real : $fallback;
		}
		$manufacturer = '' !== $man_ovr ? $man_ovr : ( '' !== $real ? $real : $fallback );

		return array(
			'google'       => $google,
			'meta'         => $meta,
			'manufacturer' => $manufacturer,
		);
	}
}

if ( ! function_exists( 'xfw_resolve_express' ) ) {
	/**
	 * Decide whether an offer is "express" (short Árukereső delivery_time, custom_label_3 = Express Stock).
	 * Modes: category (express category slug), stock (managed stock quantity > 0),
	 * category_and_stock (both), category_or_stock (either).
	 */
	function xfw_resolve_express( string $mode, bool $category_express, bool $manages_stock, $stock_qty ): bool {
		$in_stock = $manages_stock && null !== $stock_qty && is_numeric( $stock_qty ) && (float) $stock_qty > 0;
		switch ( $mode ) {
			case 'stock':
				return $in_stock;
			case 'category_and_stock':
				return $category_express && $in_stock;
			case 'category_or_stock':
				return $category_express || $in_stock;
			default:
				return $category_express;
		}
	}
}

if ( ! function_exists( 'xfw_sanitize_store_code' ) ) {
	/**
	 * Validate a Google Business Profile store code for the local inventory feed.
	 * Store codes are case-sensitive and must match the Business Profile exactly, so only surrounding whitespace
	 * is removed. Codes with control characters or invalid UTF-8, or longer than Google's 64-character limit, are
	 * rejected (''), never altered: a changed code would silently stop matching the store.
	 */
	function xfw_sanitize_store_code( $raw ): string {
		$raw  = (string) $raw;
		$code = trim( xfw_scrub_utf8( $raw ) );
		// Invalid UTF-8, embedded control characters or > 64 characters: reject instead of silently changing the code.
		if ( '' === $code || $code !== trim( $raw ) || preg_match( '/[\x00-\x1F\x7F]/u', $code ) || mb_strlen( $code, 'UTF-8' ) > 64 ) {
			return '';
		}
		return $code;
	}
}

if ( ! function_exists( 'xfw_sanitize_id_list' ) ) {
	/**
	 * Positive, unique integer IDs from an array or a comma-separated string (order kept, junk dropped).
	 */
	function xfw_sanitize_id_list( $raw ): array {
		if ( ! is_array( $raw ) ) {
			$raw = '' === trim( (string) $raw ) ? array() : explode( ',', (string) $raw );
		}
		$out = array();
		foreach ( $raw as $v ) {
			if ( is_scalar( $v ) && preg_match( '/^\s*\d+\s*$/', (string) $v ) ) {
				$id = (int) $v;
				if ( $id > 0 ) {
					$out[ $id ] = $id;
				}
			}
		}
		return array_values( $out );
	}
}

if ( ! function_exists( 'xfw_chains_match_any' ) ) {
	/**
	 * Whether any category chain (a term ID followed by its ancestors) contains one of the selected term IDs,
	 * so selecting a parent category also covers its subcategories.
	 */
	function xfw_chains_match_any( array $chains, array $selected_ids ): bool {
		$selected = array_flip( xfw_sanitize_id_list( $selected_ids ) );
		if ( empty( $selected ) ) {
			return false;
		}
		foreach ( $chains as $chain ) {
			foreach ( (array) $chain as $tid ) {
				if ( isset( $selected[ (int) $tid ] ) ) {
					return true;
				}
			}
		}
		return false;
	}
}

if ( ! function_exists( 'xfw_local_feed_ready' ) ) {
	/**
	 * The local inventory feed is generated only when it is switched on AND has a valid store code AND
	 * at least one in-store category; anything less could claim stock for the wrong store or for nothing.
	 */
	function xfw_local_feed_ready( array $settings ): bool {
		return ! empty( $settings['enable_google_local'] )
			&& '' !== xfw_sanitize_store_code( $settings['local_store_code'] ?? '' )
			&& ! empty( xfw_sanitize_id_list( $settings['local_category_ids'] ?? array() ) );
	}
}

if ( ! function_exists( 'xfw_local_availability' ) ) {
	/**
	 * In-store availability for the local inventory feed, never overstating stock (fails closed).
	 * Returns availability '' (do not list) unless WooCommerce says "instock". With managed stock the quantity is sent
	 * and mapped to Google's buckets (1–2 = limited_availability, 3+ = in_stock); a quantity of 0 or less, or an
	 * unknown quantity, is not listed. Without managed stock (the in-store category vouches for the item): in_stock,
	 * no quantity.
	 *
	 * @return array{availability: string, quantity: ?int}
	 */
	function xfw_local_availability( string $stock_status, bool $manages_stock, $stock_qty ): array {
		$none = array( 'availability' => '', 'quantity' => null );
		if ( 'instock' !== $stock_status ) {
			return $none;
		}
		if ( $manages_stock ) {
			if ( null === $stock_qty || ! is_numeric( $stock_qty ) ) {
				return $none;
			}
			$qty = (int) floor( (float) $stock_qty );
			if ( $qty <= 0 ) {
				return $none;
			}
			return array( 'availability' => $qty < 3 ? 'limited_availability' : 'in_stock', 'quantity' => $qty );
		}
		return array( 'availability' => 'in_stock', 'quantity' => null );
	}
}

if ( ! function_exists( 'xfw_local_stock_eligible' ) ) {
	/**
	 * Whether an offer's stock can be attributed to it alone. A variation is listed in the store only when it manages
	 * its OWN stock ($manage_stock === true): with stock managed by the parent ('parent') or not managed at all,
	 * every colour/size variation would claim the same physical piece. Simple products are always eligible.
	 *
	 * @param bool|string $manage_stock WC_Product::get_manage_stock() — true, false or 'parent' for variations.
	 */
	function xfw_local_stock_eligible( bool $is_variation, $manage_stock ): bool {
		return ! $is_variation || true === $manage_stock;
	}
}

if ( ! function_exists( 'xfw_local_withdrawn' ) ) {
	/**
	 * Explicit out_of_stock records for store/offer pairs that were listed before but are not listed now.
	 * Google documents out_of_stock for local inventory but not what an empty file does, so withdrawn offers are
	 * reported as out_of_stock for $retention_seconds after they were last listed, then forgotten.
	 *
	 * @param array  $prev        Previous map: store_code => [ offer_id => last_listed_unix_ts ].
	 * @param array  $current_ids Offer IDs listed in stock now (for $current_code; ignored when the code is '').
	 * @return array{xml: string, map: array, withdrawn: int} New map = current pairs (ts = $now) + unexpired withdrawn pairs.
	 */
	function xfw_local_withdrawn( array $prev, array $current_ids, string $current_code, int $now, int $retention_seconds ): array {
		$current_code = xfw_sanitize_store_code( $current_code );
		$current      = array();
		if ( '' !== $current_code ) {
			foreach ( $current_ids as $id ) {
				$id = trim( (string) $id );
				if ( '' !== $id ) {
					$current[ $id ] = true;
				}
			}
		}
		$map       = array();
		$xml       = '';
		$withdrawn = 0;
		ksort( $prev, SORT_STRING );
		foreach ( $prev as $code => $ids ) {
			$code = xfw_sanitize_store_code( (string) $code );
			if ( '' === $code || ! is_array( $ids ) ) {
				continue;
			}
			ksort( $ids, SORT_STRING );
			foreach ( $ids as $id => $ts ) {
				$id = trim( (string) $id );
				$ts = (int) $ts;
				if ( '' === $id || ( $code === $current_code && isset( $current[ $id ] ) ) ) {
					continue;
				}
				if ( $ts <= 0 || ( $now - $ts ) > $retention_seconds ) {
					continue; // Expired: stop reporting it.
				}
				$item = xfw_local_inventory_item( $id, $code, 'out_of_stock', 0 );
				if ( '' !== $item ) {
					$xml .= $item;
					$withdrawn++;
					$map[ $code ][ $id ] = $ts;
				}
			}
		}
		foreach ( array_keys( $current ) as $id ) {
			$map[ $current_code ][ (string) $id ] = $now;
		}
		return array( 'xml' => $xml, 'map' => $map, 'withdrawn' => $withdrawn );
	}
}

if ( ! function_exists( 'xfw_local_inventory_item' ) ) {
	/**
	 * One <item> of a Google local product inventory feed (RSS 2.0 + g: namespace).
	 * The ID must equal the primary feed's g:id; price is deliberately omitted so the primary feed's price applies.
	 */
	function xfw_local_inventory_item( string $id, string $store_code, string $availability, ?int $quantity = null ): string {
		$store_code = xfw_sanitize_store_code( $store_code );
		if ( '' === trim( $id ) || '' === $store_code || ! in_array( $availability, array( 'in_stock', 'limited_availability', 'on_display_to_order', 'out_of_stock' ), true ) ) {
			return '';
		}
		$x  = "    <item>\n";
		$x .= '      <g:id>' . xfw_xml_safe( $id ) . "</g:id>\n";
		$x .= '      <g:store_code>' . xfw_xml_safe( $store_code ) . "</g:store_code>\n";
		$x .= '      <g:availability>' . $availability . "</g:availability>\n";
		if ( null !== $quantity && $quantity >= 0 ) {
			$x .= '      <g:quantity>' . (int) $quantity . "</g:quantity>\n";
		}
		$x .= "    </item>\n";
		return $x;
	}
}

if ( ! function_exists( 'xfw_pick_label_category' ) ) {
	/**
	 * Pick the category name used for custom_label_0: the given depth (1 = top level, 2 = second level…)
	 * of the primary category path, or the deepest available level when the path is shorter.
	 */
	function xfw_pick_label_category( array $path_names, int $depth ): string {
		$path_names = array_values( array_filter( array_map( 'strval', $path_names ), 'strlen' ) );
		if ( empty( $path_names ) ) {
			return '';
		}
		$idx = min( max( 1, $depth ), count( $path_names ) ) - 1;
		return $path_names[ $idx ];
	}
}

if ( ! function_exists( 'xfw_arukereso_category_paths' ) ) {
	/**
	 * Official Árukereső category paths (Department > Group > Category) for the categories this plugin emits.
	 * Generated from Árukereső's official category tree export (2026-12); trailing comment = Árukereső category ID.
	 */
	function xfw_arukereso_category_paths(): array {
		return array(
			'Ágy, ágykeret' => 'Bútor, lakberendezés > Hálószoba bútorok > Ágy, ágykeret', // 4977 (leaf)
			'Gyerekágy' => 'Bútor, lakberendezés > Gyerekbútorok > Gyerekágy', // 6234 (leaf)
			'Matrac' => 'Bútor, lakberendezés > Hálószoba bútorok > Matrac', // 4976 (leaf)
			'Matracvédő' => 'Bútor, lakberendezés > Lakástextil > Matracvédő', // 7932 (leaf)
			'Fedőmatrac' => 'Bútor, lakberendezés > Lakástextil > Fedőmatrac', // 7941 (leaf)
			'Ágytakaró' => 'Bútor, lakberendezés > Lakástextil > Ágytakaró', // 8439 (leaf)
			'Takaró, pléd' => 'Bútor, lakberendezés > Lakástextil > Takaró, pléd', // 4997 (leaf)
			'Ágyneműhuzat' => 'Bútor, lakberendezés > Lakástextil > Ágyneműhuzat', // 4987 (leaf)
			'Éjjeliszekrény' => 'Bútor, lakberendezés > Hálószoba bútorok > Éjjeliszekrény', // 6220 (leaf)
			'Gardróbszekrény, ruhásszekrény' => 'Bútor, lakberendezés > Hálószoba bútorok > Gardróbszekrény, ruhásszekrény', // 4965 (leaf)
			'Hálószoba garnitúra' => 'Bútor, lakberendezés > Hálószoba bútorok > Hálószoba garnitúra', // 6224 (leaf)
			'Hálószoba bútorok' => 'Bútor, lakberendezés > Hálószoba bútorok', // 6196 (group)
			'Sarokgarnitúra' => 'Bútor, lakberendezés > Kárpitozott bútorok > Sarokgarnitúra', // 6214 (leaf)
			'Ülőgarnitúra' => 'Bútor, lakberendezés > Kárpitozott bútorok > Ülőgarnitúra', // 6212 (leaf)
			'Kanapé' => 'Bútor, lakberendezés > Kárpitozott bútorok > Kanapé', // 4973 (leaf)
			'Fotel és ülőke' => 'Bútor, lakberendezés > Kárpitozott bútorok > Fotel és ülőke', // 6216 (leaf)
			'Étkezőszék' => 'Bútor, lakberendezés > Konyhabútorok, étkezőbútorok > Étkezőszék', // 6791 (leaf)
			'Bárszék' => 'Bútor, lakberendezés > Kiegészítő és kisbútorok > Bárszék', // 6258 (leaf)
			'Gyerekszék' => 'Bútor, lakberendezés > Gyerekbútorok > Gyerekszék', // 6236 (leaf)
			'Forgófotel' => 'Irodatechnika > Irodabútorok és székek > Forgófotel', // 6252 (leaf)
			'Irodai forgószék' => 'Irodatechnika > Irodabútorok és székek > Irodai forgószék', // 6250 (leaf)
			'Gamer szék' => 'Irodatechnika > Irodabútorok és székek > Gamer szék', // 8226 (leaf)
			'Bárasztal' => 'Bútor, lakberendezés > Kiegészítő és kisbútorok > Bárasztal', // 8661 (leaf)
			'Étkezőasztal' => 'Bútor, lakberendezés > Konyhabútorok, étkezőbútorok > Étkezőasztal', // 4966 (leaf)
			'Dohányzóasztal' => 'Bútor, lakberendezés > Nappali szoba bútorok > Dohányzóasztal', // 4975 (leaf)
			'Konzolasztal' => 'Bútor, lakberendezés > Nappali szoba bútorok > Konzolasztal', // 8304 (leaf)
			'Gamer asztal' => 'Irodatechnika > Irodabútorok és székek > Gamer asztal', // 8406 (leaf)
			'Íróasztal, számítógépasztal' => 'Irodatechnika > Irodabútorok és székek > Íróasztal, számítógépasztal', // 6246 (leaf)
			'Étkezőgarnitúra' => 'Bútor, lakberendezés > Konyhabútorok, étkezőbútorok > Étkezőgarnitúra', // 6242 (leaf)
			'TV szekrény' => 'Bútor, lakberendezés > Nappali szoba bútorok > TV szekrény', // 4233 (leaf)
			'Vitrin' => 'Bútor, lakberendezés > Nappali szoba bútorok > Vitrin', // 4979 (leaf)
			'Tálalószekrény' => 'Bútor, lakberendezés > Konyhabútorok, étkezőbútorok > Tálalószekrény', // 4968 (leaf)
			'Komód' => 'Bútor, lakberendezés > Kiegészítő és kisbútorok > Komód', // 4964 (leaf)
			'Cipősszekrény' => 'Bútor, lakberendezés > Előszobabútorok > Cipősszekrény', // 4962 (leaf)
			'Előszobafal' => 'Bútor, lakberendezés > Előszobabútorok > Előszobafal', // 6785 (leaf)
			'Előszobabútorok' => 'Bútor, lakberendezés > Előszobabútorok', // 6202 (group)
			'Kiegészítő és kisbútorok' => 'Bútor, lakberendezés > Kiegészítő és kisbútorok', // 6206 (group)
			'Álló fogas' => 'Bútor, lakberendezés > Kiegészítő és kisbútorok > Álló fogas', // 6256 (leaf)
			'Fogas, akasztó' => 'Bútor, lakberendezés > Előszobabútorok > Fogas, akasztó', // 4963 (leaf)
			'Könyvespolc, könyvszekrény' => 'Bútor, lakberendezés > Kiegészítő és kisbútorok > Könyvespolc, könyvszekrény', // 4969 (leaf)
			'Polc' => 'Bútor, lakberendezés > Kiegészítő és kisbútorok > Polc', // 4970 (leaf)
			'Paraván' => 'Bútor, lakberendezés > Kiegészítő és kisbútorok > Paraván', // 8469 (leaf)
			'Szőnyeg' => 'Bútor, lakberendezés > Lakástextil > Szőnyeg', // 4985 (leaf)
			'Bútorhuzat' => 'Bútor, lakberendezés > Lakástextil > Bútorhuzat', // 6661 (leaf)
			'Díszpárna' => 'Bútor, lakberendezés > Lakástextil > Díszpárna', // 6795 (leaf)
			'Párna' => 'Bútor, lakberendezés > Lakástextil > Párna', // 4988 (leaf)
			'Tükör' => 'Otthon és kert > Otthoni kellék > Tükör', // 3037 (leaf)
			'Váza' => 'Otthon és kert > Otthoni kellék > Váza', // 5147 (leaf)
			'Virágcserép, kaspó' => 'Otthon és kert > Kert > Virágcserép, kaspó', // 5140 (leaf)
			'Mosdópult' => 'Otthon és kert > Fürdőszobai kiegészítő > Mosdópult', // 8487 (leaf)
			'Fürdőszoba bútor' => 'Otthon és kert > Fürdőszobai kiegészítő > Fürdőszoba bútor', // 4625 (leaf)
			'Mosdó, kézmosó' => 'Építkezés, felújítás > Szaniterek, csaptelepek > Mosdó, kézmosó', // 4624 (leaf)
			'Fürdőszobai csaptelep' => 'Építkezés, felújítás > Szaniterek, csaptelepek > Fürdőszobai csaptelep', // 4567 (leaf)
			'Fali- és mennyezeti lámpa, csillár' => 'Otthon és kert > Világítástechnika > Fali- és mennyezeti lámpa, csillár', // 6945 (leaf)
			'Fürdőszobai lámpa' => 'Otthon és kert > Világítástechnika > Fürdőszobai lámpa', // 7387 (leaf)
			'Kültéri lámpa' => 'Otthon és kert > Világítástechnika > Kültéri lámpa', // 6941 (leaf)
			'Asztali lámpa' => 'Otthon és kert > Világítástechnika > Asztali lámpa', // 6943 (leaf)
			'Állólámpa' => 'Otthon és kert > Világítástechnika > Állólámpa', // 6939 (leaf)
			'Lámpaernyő, lámpabúra' => 'Otthon és kert > Világítástechnika > Lámpaernyő, lámpabúra', // 9661 (leaf)
			'Kerti bútorok' => 'Bútor, lakberendezés > Kerti bútorok', // 6208 (group)
			'Kerti szék' => 'Bútor, lakberendezés > Kerti bútorok > Kerti szék', // 7620 (leaf)
			'Kerti asztal' => 'Bútor, lakberendezés > Kerti bútorok > Kerti asztal', // 6268 (leaf)
			'Kerti bútor garnitúra' => 'Bútor, lakberendezés > Kerti bútorok > Kerti bútor garnitúra', // 6262 (leaf)
			'Kerti pad' => 'Bútor, lakberendezés > Kerti bútorok > Kerti pad', // 6270 (leaf)
			'Napozóágy' => 'Bútor, lakberendezés > Kerti bútorok > Napozóágy', // 6260 (leaf)
			'Kerti tároló doboz' => 'Otthon és kert > Kert > Kerti tároló doboz', // 8295 (leaf)
		);
	}
}

if ( ! function_exists( 'xfw_arukereso_default_category' ) ) {
	/**
	 * Default Árukereső category for a Google taxonomy ID, refined by product name / breadcrumb where Árukereső
	 * splits a Google category further (sofas → Kanapé / Sarokgarnitúra / Ülőgarnitúra, lamps → Asztali lámpa /
	 * Állólámpa / Fürdőszobai lámpa / Kültéri lámpa…). Returns the official full path from
	 * xfw_arukereso_category_paths(), or '' when there is no sensible default (caller falls back to the breadcrumb).
	 */
	function xfw_arukereso_default_category( string $google_id, string $product_name = '', string $breadcrumb = '' ): string {
		$name = xfw_normalize_taxonomy_segment( $product_name );
		$ctx  = xfw_normalize_taxonomy_segment( $product_name . ' ' . str_replace( '>', ' ', $breadcrumb ) );
		$has  = static function ( string $re, string $subject ): bool {
			return 1 === preg_match( '/' . $re . '/u', $subject );
		};
		$outdoor = $has( '(?<!\p{L})(?:kerti|kültéri|outdoor|garden)(?!\p{L})', $ctx );

		switch ( $google_id ) {
			// Bedroom & bedding.
			case '505764':
				$leaf = 'Ágy, ágykeret';
				break;
			case '6394':
				$leaf = 'Gyerekágy';
				break;
			case '2696':
				$leaf = 'Matrac';
				break;
			case '4452':
				$leaf = 'Matracvédő';
				break;
			case '2991':
				$leaf = 'Fedőmatrac';
				break;
			case '569':
				if ( $has( 'ágynemű', $name ) ) {
					$leaf = 'Ágyneműhuzat';
				} elseif ( $has( '(?<!\p{L})(?:takaró|pléd)', $name ) && ! $has( 'ágytakaró', $name ) ) {
					$leaf = 'Takaró, pléd';
				} else {
					$leaf = 'Ágytakaró';
				}
				break;
			case '462':
				$leaf = 'Éjjeliszekrény';
				break;
			case '4063':
				$leaf = 'Gardróbszekrény, ruhásszekrény';
				break;
			case '6346':
				$leaf = 'Hálószoba garnitúra';
				break;
			case '6360':
				$leaf = 'Hálószoba bútorok';
				break;

			// Upholstered furniture.
			case '460':
				if ( $has( 'sarok', $name ) ) {
					$leaf = 'Sarokgarnitúra';
				} else {
					$leaf = $has( 'garnitúr', $name ) ? 'Ülőgarnitúra' : 'Kanapé';
				}
				break;
			case '500064':
				$leaf = 'Ülőgarnitúra';
				break;
			case '6499':
			case '458':
				$leaf = 'Fotel és ülőke';
				break;

			// Chairs (generic chairs in a furniture store are dining chairs on Árukereső).
			case '5886':
			case '443':
				$leaf = 'Étkezőszék';
				break;
			case '1463':
				$leaf = 'Bárszék';
				break;
			case '559':
				$leaf = 'Gyerekszék';
				break;
			case '2045':
				$leaf = $has( 'fotel', $name ) ? 'Forgófotel' : 'Irodai forgószék';
				break;
			case '6800':
				$leaf = 'Gamer szék';
				break;

			// Tables.
			case '4355':
			case '6392':
				$leaf = $has( '(?<!\p{L})bár\s?asztal|bárasztal', $name ) ? 'Bárasztal' : 'Étkezőasztal';
				break;
			case '1395':
			case '1549':
				$leaf = 'Dohányzóasztal';
				break;
			case '1602':
				$leaf = 'Konzolasztal';
				break;
			case '4191':
				$leaf = $has( '(?<!\p{L})(?:gamer|gaming)(?!\p{L})', $name ) ? 'Gamer asztal' : 'Íróasztal, számítógépasztal';
				break;
			case '6347':
				$leaf = 'Étkezőgarnitúra';
				break;

			// Storage, living room, hallway.
			case '457':
				$leaf = 'TV szekrény';
				break;
			case '448':
				$leaf = 'Vitrin';
				break;
			case '447':
				$leaf = 'Tálalószekrény';
				break;
			case '4195':
				$leaf = 'Komód';
				break;
			case '6356':
				if ( $has( 'cipő', $name ) ) {
					$leaf = 'Cipősszekrény';
				} elseif ( $has( 'előszoba\s?fal', $name ) ) {
					$leaf = 'Előszobafal';
				} elseif ( $has( '(?<!\p{L})előszoba', $ctx ) ) {
					$leaf = 'Előszobabútorok';
				} else {
					$leaf = $has( 'könyv', $name ) ? 'Könyvespolc, könyvszekrény' : 'Komód';
				}
				break;
			case '5559':
				$leaf = 'Cipősszekrény';
				break;
			case '6851':
				$leaf = 'Előszobabútorok';
				break;
			case '441':
			case '6850':
				$leaf = 'Kiegészítő és kisbútorok';
				break;
			case '5708':
				$leaf = $has( '(?<!\p{L})álló', $name ) ? 'Álló fogas' : 'Fogas, akasztó';
				break;
			case '465':
				$leaf = $has( 'könyv', $name ) ? 'Könyvespolc, könyvszekrény' : 'Polc';
				break;
			case '6372':
				$leaf = 'Polc';
				break;
			case '4163':
				$leaf = 'Paraván';
				break;

			// Textiles & decor.
			case '598':
				$leaf = 'Szőnyeg';
				break;
			case '599':
				$leaf = 'Bútorhuzat';
				break;
			case '4454':
				$leaf = 'Díszpárna';
				break;
			case '4453':
				$leaf = 'Párna';
				break;
			case '595':
				$leaf = 'Tükör';
				break;
			case '602':
				$leaf = 'Váza';
				break;
			case '721':
				$leaf = 'Virágcserép, kaspó';
				break;

			// Bathroom & plumbing.
			case '2081':
				$leaf = $has( 'mosdópult', $name ) ? 'Mosdópult' : 'Fürdőszoba bútor';
				break;
			case '2886':
				$leaf = 'Mosdó, kézmosó';
				break;
			case '2032':
				$leaf = 'Fürdőszobai csaptelep';
				break;

			// Lighting.
			case '2249':
			case '2524':
			case '6073':
			case '594':
			case '4636':
				if ( $outdoor ) {
					$leaf = 'Kültéri lámpa';
				} elseif ( $has( 'fürdőszob', $ctx ) ) {
					$leaf = 'Fürdőszobai lámpa';
				} elseif ( '4636' === $google_id && $has( '(?<!\p{L})asztali', $name ) ) {
					$leaf = 'Asztali lámpa';
				} elseif ( '4636' === $google_id && $has( 'álló', $name ) ) {
					$leaf = 'Állólámpa';
				} else {
					$leaf = 'Fali- és mennyezeti lámpa, csillár';
				}
				break;
			case '3185':
				$leaf = 'Lámpaernyő, lámpabúra';
				break;

			// Outdoor furniture.
			case '4299':
			case '4513':
			case '500111':
			case '6822':
			case '6892':
				$leaf = 'Kerti bútorok';
				break;
			case '6828':
				$leaf = 'Kerti szék';
				break;
			case '2684':
				$leaf = 'Kerti asztal';
				break;
			case '6367':
				$leaf = 'Kerti bútor garnitúra';
				break;
			case '5044':
				$leaf = 'Kerti pad';
				break;
			case '4105':
				$leaf = 'Napozóágy';
				break;
			case '7310':
				$leaf = 'Kerti tároló doboz';
				break;

			default:
				return '';
		}
		$paths = xfw_arukereso_category_paths();
		return $paths[ $leaf ] ?? '';
	}
}
