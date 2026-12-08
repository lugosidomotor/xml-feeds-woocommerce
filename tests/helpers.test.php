<?php
/**
 * Standalone PHP 8.x unit test suite for includes/helpers.php.
 * Runs cleanly in CI across PHP 8.0–8.4 with zero WordPress runtime dependencies.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';

$passed = 0;
$failed = 0;

function assert_eq( $expected, $actual, string $label ): void {
	global $passed, $failed;
	if ( $expected === $actual ) {
		$passed++;
		echo "[PASS] {$label}\n";
	} else {
		$failed++;
		fwrite(
			STDERR,
			"[FAIL] {$label}\n  Expected: " . var_export( $expected, true ) . "\n  Actual:   " . var_export( $actual, true ) . "\n"
		);
	}
}

// ---------------------------------------------------------------------------
// 1. xfw_decode_plain() & xfw_xml_safe()
// ---------------------------------------------------------------------------
assert_eq(
	'Asztalok & Székek',
	xfw_decode_plain( 'Asztalok &amp; Székek' ),
	'xfw_decode_plain decodes WP HTML-encoded term names'
);

assert_eq(
	'Asztalok &amp; Székek',
	xfw_xml_safe( xfw_decode_plain( 'Asztalok &amp; Székek' ) ),
	'xfw_decode_plain + xfw_xml_safe avoids &amp;amp; double encoding'
);

assert_eq(
	'Sofa &amp; Armchair &lt;XL&gt; &quot;2026&quot;',
	xfw_xml_safe( 'Sofa & Armchair <XL> "2026"' ),
	'xfw_xml_safe escapes XML entities'
);

assert_eq(
	'CleanTextTab	Newline' . "\n",
	xfw_xml_safe( "Clean\x00Text\x07\x0B\x0C\x1FTab\tNewline\n" ),
	'xfw_xml_safe strips forbidden XML 1.0 control chars while keeping tab & newline'
);

assert_eq(
	'SafeText',
	xfw_xml_safe( "Safe\xEF\xBF\xBE\xEF\xBF\xBFText" ),
	'xfw_xml_safe strips XML 1.0 illegal U+FFFE and U+FFFF'
);

$bad_utf8 = "Velvet \xC3\x28 Sofa";
assert_eq(
	true,
	false !== strpos( xfw_clean_text( $bad_utf8 ), 'Velvet' ) && false !== strpos( xfw_clean_text( $bad_utf8 ), 'Sofa' ),
	'xfw_clean_text scrubs malformed UTF-8 instead of returning empty string'
);

// ---------------------------------------------------------------------------
// 2. xfw_clean_text()
// ---------------------------------------------------------------------------
assert_eq(
	'First paragraph Second line Item A Item B',
	xfw_clean_text( '<p>First paragraph</p><div>Second<br/>line</div><ul><li>Item A</li><li>Item B</li></ul>' ),
	'xfw_clean_text avoids word gluing across block tags and <br>'
);

assert_eq(
	'Velvet sofa in emerald green',
	xfw_clean_text( '<!-- wp:paragraph -->[vc_row]Velvet &amp;nbsp; sofa &nbsp; in emerald green[/vc_row]' ),
	'xfw_clean_text strips Gutenberg comments, shortcodes, and double-encoded entities'
);

$long_text = str_repeat( 'Modern velvet sofa with solid oak legs. ', 10 );
$trimmed   = xfw_clean_text( $long_text, 60 );
assert_eq( true, mb_strlen( $trimmed, 'UTF-8' ) <= 60, 'xfw_clean_text respects max_len' );
assert_eq( '…', mb_substr( $trimmed, -1, 1, 'UTF-8' ), 'xfw_clean_text ends truncated text with ellipsis' );

// ---------------------------------------------------------------------------
// 3. xfw_valid_gtin() — including VALID-checksum restricted prefixes!
// ---------------------------------------------------------------------------
assert_eq( '5901234123457', xfw_valid_gtin( '5901234123457' ), 'valid EAN-13 passes' );
assert_eq( '5908074910193', xfw_valid_gtin( '5908074910193' ), 'valid Polish EAN-13 passes' );
assert_eq( '0012345678905', xfw_valid_gtin( '0012345678905' ), 'valid EAN-13 preserves leading zeros' );
assert_eq( '5901234123457', xfw_valid_gtin( '590-1234 123457' ), 'valid EAN-13 strips spaces/hyphens' );
assert_eq( '036000291452', xfw_valid_gtin( '036000291452' ), 'valid UPC-A (GTIN-12) passes' );
assert_eq( '96385074', xfw_valid_gtin( '96385074' ), 'valid EAN-8 passes' );
assert_eq( '', xfw_valid_gtin( '96385074', false ), 'valid EAN-8 rejected when allow_ean8=false (SKU guard)' );
assert_eq( '00012345600012', xfw_valid_gtin( '00012345600012' ), 'valid GTIN-14 passes' );

// Invalid checksum & all-zeros
assert_eq( '', xfw_valid_gtin( '5901234123458' ), 'invalid check digit rejected' );
assert_eq( '', xfw_valid_gtin( '00000000' ), 'all-zero EAN-8 rejected' );
assert_eq( '', xfw_valid_gtin( '0000000000000' ), 'all-zero EAN-13 rejected' );

// VALID Mod-10 check digits with GS1 restricted prefixes (proves prefix filters actually work!)
assert_eq( '', xfw_valid_gtin( '2001234567893' ), 'valid-checksum EAN-13 prefix 2xx rejected' );
assert_eq( '', xfw_valid_gtin( '0201234567899' ), 'valid-checksum EAN-13 prefix 02 rejected' );
assert_eq( '', xfw_valid_gtin( '0401234567893' ), 'valid-checksum EAN-13 prefix 04 rejected' );
assert_eq( '', xfw_valid_gtin( '0501234567890' ), 'valid-checksum EAN-13 prefix 05 (UPC coupon) rejected' );
assert_eq( '', xfw_valid_gtin( '9801234567892' ), 'valid-checksum EAN-13 prefix 98 rejected' );
assert_eq( '', xfw_valid_gtin( '9901234567899' ), 'valid-checksum EAN-13 prefix 99 rejected' );
assert_eq( '', xfw_valid_gtin( '201234567899' ), 'valid-checksum UPC-A prefix 2 rejected' );
assert_eq( '', xfw_valid_gtin( '401234567893' ), 'valid-checksum UPC-A prefix 4 rejected' );
assert_eq( '', xfw_valid_gtin( '501234567890' ), 'valid-checksum UPC-A prefix 5 rejected' );
assert_eq( '', xfw_valid_gtin( '01234565' ), 'valid-checksum EAN-8 prefix 0 rejected' );
assert_eq( '', xfw_valid_gtin( '21234569' ), 'valid-checksum EAN-8 prefix 2 rejected' );
assert_eq( '', xfw_valid_gtin( '12001234567890' ), 'valid-checksum GTIN-14 inner prefix 2xx rejected' );
assert_eq( '', xfw_valid_gtin( 'SKU-12345' ), 'non-numeric SKU rejected' );
assert_eq( '', xfw_valid_gtin( '1234567' ), '7-digit number rejected' );

// ---------------------------------------------------------------------------
// 4. xfw_match_google_taxonomy_id() — including all v1.1.0 regression cases!
// ---------------------------------------------------------------------------
assert_eq( '4299', xfw_match_google_taxonomy_id( 'Kerti bútorok > Kerti székek', 'Rattan szék' ), 'outdoor beats chair -> 4299' );
assert_eq( '460', xfw_match_google_taxonomy_id( 'Nappali', 'Kihúzható kanapéágy' ), 'sofa bed beats bed -> 460' );
assert_eq( '462', xfw_match_google_taxonomy_id( 'Hálószoba > Éjjeliszekrény', 'Tölgy éjjeliszekrény' ), 'nightstand beats cabinet -> 462' );
assert_eq( '2696', xfw_match_google_taxonomy_id( 'Hálószoba', 'Ortopéd matrac 160x200' ), 'mattress -> 2696' );
assert_eq( '505764', xfw_match_google_taxonomy_id( 'Hálószoba > Franciaágyak', 'Boxspring ágy' ), 'bed -> 505764' );
assert_eq( '1463', xfw_match_google_taxonomy_id( 'Étkező > Bárszékek', 'Bársony bárszék' ), 'bar stool beats chair -> 1463' );
assert_eq( '6800', xfw_match_google_taxonomy_id( 'Iroda', 'Ergonomikus gamer szék' ), 'gaming chair -> 6800' );
assert_eq( '2045', xfw_match_google_taxonomy_id( 'Iroda', 'Irodai forgószék' ), 'office swivel chair -> 2045' );
assert_eq( '443', xfw_match_google_taxonomy_id( 'Étkező > Székek', 'Étkező forgószék bársony' ), 'dining swivel chair -> 443 (not office chair!)' );
assert_eq( '458', xfw_match_google_taxonomy_id( 'Nappali', 'Kárpitozott puff' ), 'ottoman -> 458' );
assert_eq( '443', xfw_match_google_taxonomy_id( 'Nappali > Fotelek', 'Füles fotel' ), 'armchair -> 443' );
assert_eq( '1395', xfw_match_google_taxonomy_id( 'Nappali', 'Márvány dohányzóasztal' ), 'coffee table beats table -> 1395' );
assert_eq( '4355', xfw_match_google_taxonomy_id( 'Étkező > Asztalok és székek', 'Bővíthető étkezőasztal' ), 'product title dining table beats parent category székek -> 4355' );
assert_eq( '1602', xfw_match_google_taxonomy_id( 'Nappali', 'Oak Sofa Table' ), 'sofa table -> 1602 (not sofa 460!)' );
assert_eq( '457', xfw_match_google_taxonomy_id( 'Nappali', 'Modern TV-szekrény tölgy' ), 'hyphenated TV-szekrény -> 457' );
assert_eq( '6356', xfw_match_google_taxonomy_id( 'Előszoba', 'Polcos komód' ), 'polcos komód -> 6356 cabinet (not shelf 465)' );
assert_eq( '2032', xfw_match_google_taxonomy_id( 'Fürdőszoba', 'Fekete mosdó csaptelep' ), 'faucet beats sink & bathroom -> 2032' );
assert_eq( '594', xfw_match_google_taxonomy_id( 'Világítás', 'Asztali lámpa réz' ), 'asztali lámpa -> 594 lighting (not table 6392!)' );
assert_eq( '594', xfw_match_google_taxonomy_id( 'Világítás', 'Lágy fényű állólámpa' ), 'lágy fényű lámpa -> 594 lighting (not bed 505764!)' );
assert_eq( '594', xfw_match_google_taxonomy_id( 'Kerti világítás', 'Kerti LED lámpa' ), 'kerti lámpa -> 594 lighting (not outdoor furniture 4299!)' );
assert_eq( '594', xfw_match_google_taxonomy_id( 'Lighting', 'Bedroom Night Lamp' ), 'bedroom night lamp -> 594 lighting (not bed!)' );
assert_eq( '594', xfw_match_google_taxonomy_id( 'Lighting', 'Adjustable Desk Lamp' ), 'adjustable desk lamp -> 594 lighting (not table/desk!)' );
assert_eq( '595', xfw_match_google_taxonomy_id( 'Fürdőszoba', 'Fürdőszoba fali tükör' ), 'fürdőszoba tükör -> 595 mirror (not vanity 2081!)' );
assert_eq( '458', xfw_match_google_taxonomy_id( 'Nappali', 'Lágy tapintású puff' ), 'lágy puff -> 458 ottoman (not bed!)' );
assert_eq( '436', xfw_match_google_taxonomy_id( 'Kiegészítők', 'Bársony székhuzat' ), 'chair cover falls back to default -> 436' );
assert_eq( '436', xfw_match_google_taxonomy_id( 'Alkatrészek', 'Bútorszerelvény készlet' ), 'furniture hardware does not match plumbing -> 436' );
assert_eq( '536', xfw_match_google_taxonomy_id( 'Egyéb', 'Ismeretlen termék', '536' ), 'custom fallback respected' );

// ---------------------------------------------------------------------------
// 5. xfw_format_price_iso(), xfw_price_tier_label(), express slugs & units
// ---------------------------------------------------------------------------
assert_eq( '122900 HUF', xfw_format_price_iso( 122900.4, 'huf' ), 'HUF rounds to integer and uppercases currency' );
assert_eq( '129.90 EUR', xfw_format_price_iso( 129.9, 'eur' ), 'EUR formats with 2 decimals' );

assert_eq( '0-50k', xfw_price_tier_label( 49999, 800000, 'HUF' ), 'HUF tier 0-50k' );
assert_eq( '50k-150k', xfw_price_tier_label( 50000, 800000, 'HUF' ), 'HUF tier 50k-150k' );
assert_eq( '150k-400k', xfw_price_tier_label( 250000, 800000, 'HUF' ), 'HUF tier 150k-400k' );
assert_eq( '400k-800k', xfw_price_tier_label( 799999, 800000, 'HUF' ), 'HUF tier 400k-800k below >= threshold' );
assert_eq( 'Free Shipping Tier', xfw_price_tier_label( 800000, 800000, 'HUF' ), 'HUF tier >= free shipping threshold' );
assert_eq( '800k+', xfw_price_tier_label( 1200000, 0, 'HUF' ), 'HUF 800k+ when free shipping threshold disabled' );
assert_eq( '400-1000', xfw_price_tier_label( 650, 1500, 'EUR' ), 'EUR price tier 400-1000' );
assert_eq( '2000+', xfw_price_tier_label( 2500, 0, 'EUR' ), 'EUR price tier 2000+' );

assert_eq( true, xfw_slug_matches_express( array( 'azonnal-elviheto' ), array( 'azonnal', 'raktar' ) ), 'express slug matches azonnal-elviheto' );
assert_eq( true, xfw_slug_matches_express( array( 'raktarrol-szallithato' ), array( 'raktar' ) ), 'express slug matches raktarrol' );
assert_eq( false, xfw_slug_matches_express( array( 'raktaron-kivul' ), array( 'raktar' ) ), 'negated slug raktaron-kivul does NOT match express' );
assert_eq( false, xfw_slug_matches_express( array( 'nem-raktaron' ), array( 'raktar' ) ), 'negated slug nem-raktaron does NOT match express' );

assert_eq( '120 cm', xfw_convert_dimension_cm( 120, 'cm' ), 'cm dimension formatting' );
assert_eq( '120 cm', xfw_convert_dimension_cm( 1200, 'mm' ), 'mm to cm conversion' );
assert_eq( '150 cm', xfw_convert_dimension_cm( 1.5, 'm' ), 'm to cm conversion' );
assert_eq( '24.5 in', xfw_convert_dimension_cm( 24.5, 'in' ), 'in dimension preserved' );
assert_eq( '42.5 kg', xfw_convert_weight_kg( 42.5, 'kg' ), 'kg weight formatting' );
assert_eq( '500 g', xfw_convert_weight_kg( 500, 'g' ), 'g weight preserved' );
assert_eq( '12 lb', xfw_convert_weight_kg( 12, 'lbs' ), 'lbs normalized to Google lb' );

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
