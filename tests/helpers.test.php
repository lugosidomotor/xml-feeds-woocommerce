<?php
/**
 * Standalone PHP 8.x unit test suite for includes/helpers.php.
 * Runs cleanly in CI with zero WordPress runtime dependencies.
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
// 1. xfw_xml_safe()
// ---------------------------------------------------------------------------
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
// 3. xfw_valid_gtin()
// ---------------------------------------------------------------------------
assert_eq( '5901234123457', xfw_valid_gtin( '5901234123457' ), 'valid EAN-13 passes' );
assert_eq( '0012345678905', xfw_valid_gtin( '0012345678905' ), 'valid EAN-13 preserves leading zeros' );
assert_eq( '5901234123457', xfw_valid_gtin( '590-1234 123457' ), 'valid EAN-13 strips spaces/hyphens' );
assert_eq( '036000291452', xfw_valid_gtin( '036000291452' ), 'valid UPC-A (GTIN-12) passes' );
assert_eq( '96385074', xfw_valid_gtin( '96385074' ), 'valid EAN-8 passes' );
assert_eq( '00012345600012', xfw_valid_gtin( '00012345600012' ), 'valid GTIN-14 passes' );

assert_eq( '', xfw_valid_gtin( '5901234123458' ), 'invalid check digit rejected' );
assert_eq( '', xfw_valid_gtin( '2001234567893' ), 'GS1 restricted prefix 2xx (EAN-13) rejected' );
assert_eq( '', xfw_valid_gtin( '0201234567891' ), 'GS1 restricted prefix 02 (EAN-13) rejected' );
assert_eq( '', xfw_valid_gtin( '9801234567890' ), 'GS1 coupon prefix 98 (EAN-13) rejected' );
assert_eq( '', xfw_valid_gtin( '401234567890' ), 'GS1 restricted prefix 4 (UPC-A) rejected' );
assert_eq( '', xfw_valid_gtin( 'SKU-12345' ), 'non-numeric SKU rejected' );
assert_eq( '', xfw_valid_gtin( '1234567' ), '7-digit number rejected' );

// ---------------------------------------------------------------------------
// 4. xfw_match_google_taxonomy_id()
// ---------------------------------------------------------------------------
assert_eq( '4299', xfw_match_google_taxonomy_id( 'Kerti bútorok > Kerti székek', 'Rattan szék' ), 'outdoor beats chair -> 4299' );
assert_eq( '460', xfw_match_google_taxonomy_id( 'Nappali', 'Kihúzható kanapéágy' ), 'sofa bed beats bed -> 460' );
assert_eq( '462', xfw_match_google_taxonomy_id( 'Hálószoba > Éjjeliszekrény', 'Tölgy éjjeliszekrény' ), 'nightstand beats cabinet -> 462' );
assert_eq( '2696', xfw_match_google_taxonomy_id( 'Hálószoba', 'Ortopéd matrac 160x200' ), 'mattress -> 2696' );
assert_eq( '505764', xfw_match_google_taxonomy_id( 'Hálószoba > Franciaágyak', 'Boxspring ágy' ), 'bed -> 505764' );
assert_eq( '1463', xfw_match_google_taxonomy_id( 'Étkező > Bárszékek', 'Bársony bárszék' ), 'bar stool beats chair -> 1463' );
assert_eq( '6800', xfw_match_google_taxonomy_id( 'Iroda', 'Ergonomikus gamer szék' ), 'gaming chair -> 6800' );
assert_eq( '2045', xfw_match_google_taxonomy_id( 'Iroda', 'Irodai forgószék' ), 'office chair -> 2045' );
assert_eq( '458', xfw_match_google_taxonomy_id( 'Nappali', 'Kárpitozott puff' ), 'ottoman -> 458' );
assert_eq( '443', xfw_match_google_taxonomy_id( 'Nappali > Fotelek', 'Füles fotel' ), 'armchair -> 443' );
assert_eq( '1395', xfw_match_google_taxonomy_id( 'Nappali', 'Márvány dohányzóasztal' ), 'coffee table beats table -> 1395' );
assert_eq( '4355', xfw_match_google_taxonomy_id( 'Étkező', 'Bővíthető étkezőasztal' ), 'dining table beats table -> 4355' );
assert_eq( '457', xfw_match_google_taxonomy_id( 'Nappali', 'Modern TV állvány' ), 'tv stand -> 457' );
assert_eq( '6356', xfw_match_google_taxonomy_id( 'Előszoba', 'Tölgy komód' ), 'cabinet -> 6356' );
assert_eq( '2032', xfw_match_google_taxonomy_id( 'Fürdőszoba', 'Fekete mosdó csaptelep' ), 'faucet beats sink & bathroom -> 2032' );
assert_eq( '594', xfw_match_google_taxonomy_id( 'Világítás', 'Design függőlámpa' ), 'lighting -> 594' );
assert_eq( '436', xfw_match_google_taxonomy_id( 'Egyéb', 'Különleges kiegészítő' ), 'fallback default -> 436' );
assert_eq( '536', xfw_match_google_taxonomy_id( 'Egyéb', 'Ismeretlen termék', '536' ), 'custom fallback respected' );

// ---------------------------------------------------------------------------
// 5. xfw_format_price_iso() & xfw_price_tier_label()
// ---------------------------------------------------------------------------
assert_eq( '122900 HUF', xfw_format_price_iso( 122900.4, 'huf' ), 'HUF rounds to integer and uppercases currency' );
assert_eq( '129.90 EUR', xfw_format_price_iso( 129.9, 'eur' ), 'EUR formats with 2 decimals' );
assert_eq( '0-50k', xfw_price_tier_label( 49999 ), 'price tier 0-50k' );
assert_eq( '50k-150k', xfw_price_tier_label( 50000 ), 'price tier 50k-150k' );
assert_eq( '150k-400k', xfw_price_tier_label( 250000 ), 'price tier 150k-400k' );
assert_eq( '400k-800k', xfw_price_tier_label( 800000 ), 'price tier 400k-800k boundary' );
assert_eq( 'Free Shipping Tier', xfw_price_tier_label( 800001, 800000 ), 'price tier above free shipping threshold' );

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
