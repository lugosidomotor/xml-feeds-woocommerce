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
// 4. xfw_match_google_taxonomy_id() — generic regression cases
// ---------------------------------------------------------------------------
assert_eq( '6828', xfw_match_google_taxonomy_id( 'Kerti bútorok > Kerti székek', 'Rattan szék' ), 'outdoor chair -> 6828 Outdoor Chairs' );
assert_eq( '4299', xfw_match_google_taxonomy_id( 'Kerti bútorok', 'Ismeretlen kerti termék' ), 'unknown outdoor furniture -> 4299' );
assert_eq( '460', xfw_match_google_taxonomy_id( 'Nappali', 'Kihúzható kanapéágy' ), 'sofa bed beats bed -> 460' );
assert_eq( '462', xfw_match_google_taxonomy_id( 'Hálószoba > Éjjeliszekrény', 'Tölgy éjjeliszekrény' ), 'nightstand beats cabinet -> 462' );
assert_eq( '2696', xfw_match_google_taxonomy_id( 'Hálószoba', 'Ortopéd matrac 160x200' ), 'mattress -> 2696' );
assert_eq( '505764', xfw_match_google_taxonomy_id( 'Hálószoba > Franciaágyak', 'Boxspring ágy' ), 'bed -> 505764' );
assert_eq( '1463', xfw_match_google_taxonomy_id( 'Étkező > Bárszékek', 'Bársony bárszék' ), 'bar stool beats chair -> 1463' );
assert_eq( '6800', xfw_match_google_taxonomy_id( 'Iroda', 'Ergonomikus gamer szék' ), 'gaming chair -> 6800' );
assert_eq( '2045', xfw_match_google_taxonomy_id( 'Iroda', 'Irodai forgószék' ), 'office swivel chair -> 2045' );
assert_eq( '5886', xfw_match_google_taxonomy_id( 'Étkező > Székek', 'Étkező forgószék bársony' ), 'dining swivel chair -> 5886 (not office chair)' );
assert_eq( '458', xfw_match_google_taxonomy_id( 'Nappali', 'Kárpitozott puff' ), 'ottoman -> 458' );
assert_eq( '6499', xfw_match_google_taxonomy_id( 'Nappali > Fotelek', 'Füles fotel' ), 'armchair -> 6499' );
assert_eq( '1395', xfw_match_google_taxonomy_id( 'Nappali', 'Márvány dohányzóasztal' ), 'coffee table beats table -> 1395' );
assert_eq( '4355', xfw_match_google_taxonomy_id( 'Étkező > Asztalok és székek', 'Bővíthető étkezőasztal' ), 'product title dining table beats parent category székek -> 4355' );
assert_eq( '1602', xfw_match_google_taxonomy_id( 'Nappali', 'Oak Sofa Table' ), 'sofa table -> 1602 (not sofa 460)' );
assert_eq( '457', xfw_match_google_taxonomy_id( 'Nappali', 'Modern TV-szekrény tölgy' ), 'hyphenated TV-szekrény -> 457' );
assert_eq( '4195', xfw_match_google_taxonomy_id( 'Előszoba', 'Polcos komód' ), 'polcos komód -> 4195 dresser (not shelf)' );
assert_eq( '2032', xfw_match_google_taxonomy_id( 'Fürdőszoba', 'Fekete mosdó csaptelep' ), 'faucet beats sink & bathroom -> 2032' );
assert_eq( '4636', xfw_match_google_taxonomy_id( 'Világítás', 'Asztali lámpa réz' ), 'asztali lámpa -> 4636 lamp (not table)' );
assert_eq( '4636', xfw_match_google_taxonomy_id( 'Nappali', 'Lágy fényű állólámpa' ), 'lágy fényű állólámpa -> 4636 without help from a lighting category (not bed)' );
assert_eq( '4636', xfw_match_google_taxonomy_id( 'Kerti világítás', 'Kerti LED lámpa' ), 'kerti lámpa stays lighting (not outdoor furniture)' );
assert_eq( '4636', xfw_match_google_taxonomy_id( 'Lighting', 'Bedroom Night Lamp' ), 'bedroom night lamp -> lamp (not bed)' );
assert_eq( '4636', xfw_match_google_taxonomy_id( 'Lighting', 'Adjustable Desk Lamp' ), 'adjustable desk lamp -> lamp (not desk)' );
assert_eq( '595', xfw_match_google_taxonomy_id( 'Fürdőszoba', 'Fürdőszoba fali tükör' ), 'fürdőszoba tükör -> 595 mirror (not vanity)' );
assert_eq( '458', xfw_match_google_taxonomy_id( 'Nappali', 'Lágy tapintású puff' ), 'lágy puff -> 458 ottoman (not bed)' );
assert_eq( '599', xfw_match_google_taxonomy_id( 'Kiegészítők', 'Bársony székhuzat' ), 'chair cover -> 599 Slipcovers (not a chair)' );
assert_eq( '436', xfw_match_google_taxonomy_id( 'Székek', 'Bútorszerelvény készlet' ), 'furniture hardware stops matching -> default 436 (not plumbing, not chairs)' );
assert_eq( '536', xfw_match_google_taxonomy_id( 'Egyéb', 'Ismeretlen termék', '536' ), 'custom fallback respected' );

// ---------------------------------------------------------------------------
// 4b. Hungarian compounds, plurals and word-end false positives (real catalogue titles)
// ---------------------------------------------------------------------------
$hu_cases = array(
	// expected, breadcrumb, title, label
	array( '2081', 'Bútorok > Fürdőszobabútorok > Adel Black', 'Adel Black 2 fiókos mosdószekrény 60 cm széles', 'mosdószekrény -> 2081 Bathroom Vanities (not sink)' ),
	array( '2081', 'Bútorok > Fürdőszobabútorok > Szerelvények - Mosdópultok', 'Wotan tölgy mosdópult 120 cm-es', 'mosdópult -> 2081' ),
	array( '2886', 'Bútorok > Fürdőszobabútorok > Szerelvények - Pultra ültethető mosdók', 'Matt fehér pult mosdó Lena, klikk-klakk lefolyóval', 'pult mosdó -> 2886 Bathroom Sinks' ),
	array( '2081', 'Bútorok > Fürdőszobabútorok > Kézmosó és toalett bútorok', 'Adel Black Nova fali szekrény 30x30 cm', 'generic szekrény refined by Fürdőszobabútorok (not sink from "Kézmosó")' ),
	array( '6372', 'Bútorok > Fürdőszobabútorok > Classic', 'Classic falipolc', 'falipolc -> 6372 Wall Shelves' ),
	array( '460', 'Bútorok > Azonnal elvihető bútorok', 'PILO fonott szalonkanapé, homokszínű, azonnal elvihető', 'szalonkanapé -> 460 (head noun at word end)' ),
	array( '6499', 'Bútorok > Ülőgarnitúrák > Fekvőfotelek', 'Leonora fekvőfotel, 1. kategória választható színek', 'fekvőfotel -> 6499' ),
	array( '460', 'Bútorok > Ülőgarnitúrák > Alberta', 'Alberta sarokgarnitúra, Manhattan 06, jobbos, raktárról', 'sarokgarnitúra -> 460' ),
	array( '460', 'Bútorok > Ülőgarnitúrák > Loren', 'LOREN 230 cm széles sarok, választható színek', 'plural category "Ülőgarnitúrák" -> 460' ),
	array( '460', 'Bútorok > Ülőgarnitúrák > Jazz', 'Jazz ívelt szófa, balos, választható kárpit', 'szófa -> 460' ),
	array( '500064', 'Bútorok > Ülőgarnitúrák > Bruno', 'Bruno íves sarok, balos heverőelem', 'heverőelem -> 500064 Sectional Sofa Units (not bed)' ),
	array( '500064', 'Bútorok > Ülőgarnitúrák > BigHall moduláris sarok', 'BigHall fotel elem', 'fotel elem -> 500064 (not armchair)' ),
	array( '2696', 'Bútorok > Matracok', 'Pescara bonell rugós matrac, H3, aloe vera huzat', 'rugós matrac -> 2696 (rug must not hit rugós; huzat is not a cover here)' ),
	array( '4452', 'Bútorok > Matracok', 'Majestic vízálló matracvédő', 'matracvédő -> 4452 Mattress Protectors' ),
	array( '505764', 'Bútorok > Ágyak > Kontinentális ágyak', 'JULIETTE kontinentális ágy matraccal', '"matraccal" (with mattress) stays a bed' ),
	array( '505764', 'Bútorok > Ágyak > Expressz kollekció', 'Chloé 90x200 cm', 'plural category "Ágyak" -> bed' ),
	array( '5886', 'Bútorok > Székek > Forgó étkezőszékek', 'BONITO forgószék, tölgy-beige plüss', 'generic forgószék refined by leaf "Forgó étkezőszékek" -> 5886 (not office chair)' ),
	array( '6499', 'Bútorok > Fotelek > Forgófotelek', 'ISLA arany lábú forgószék, krémszínű velúr', 'generic forgószék refined by "Forgófotelek" -> 6499' ),
	array( '2045', 'Bútorok > Fotelek > Forgófotelek', 'AUSTIN dió irodai forgófotel, fekete ekobőr', 'irodai forgófotel -> 2045' ),
	array( '5886', 'Bútorok > Azonnal elvihető bútorok', 'Caren steppelt étkezőszék, fekete/etno', 'étkezőszék -> 5886' ),
	array( '443', 'Bútorok > Székek > Hajlított székek', 'ARDEN szék, barna kárpit-dió', 'generic chair stays 443 when nothing refines it' ),
	array( '2524', 'Lámpák > Modern / minimál > Bot', '6-ágú függeszték BOT BLACK', 'függeszték -> 2524 Ceiling Light Fixtures ("ágú" is not "ágy")' ),
	array( '2524', 'Lámpák > Modern / minimál > Neptun brass', 'Plafon 3-ágú Neptun szatinált réz', 'plafon -> 2524' ),
	array( '2249', 'Lámpák > Elegáns / art deco > Sofia', 'Sofia SI-1 csillár', 'csillár -> 2249 Chandeliers' ),
	array( '6073', 'Lámpák > Modern / minimál > Pola', 'Pola POK falikar, tölgy', 'falikar -> 6073 Wall Light Fixtures' ),
	array( '594', 'Lámpák > Modern', 'Pola PO-4', 'plural category "Lámpák" -> 594 Lighting' ),
	array( '602', 'Óriás kaspók, padlóvázák > Tilla', 'Tilla padlóváza, 90 cm, terrakotta', 'padlóváza -> 602 Vases' ),
	array( '721', 'Kerti bútorok', 'Kerti kaspó', 'kerti kaspó -> 721 Pots & Planters (not outdoor furniture)' ),
	array( '1395', 'Bútorok > Asztalok', 'Tükörfényes dohányzóasztal', '"tükörfényes" (mirror-gloss) is not a mirror' ),
	array( '1395', 'Bútorok > Dohányzóasztalok', 'DUO 2-részes dohányzóasztal garnitúra', 'table "garnitúra" (set) is not a sofa' ),
	array( '1549', 'Bútorok > Ágyak > Tárolók, éjjeliszekrények, asztalkák', 'Divano asztalka, választható színek', 'asztalka -> 1549 End Tables' ),
	array( '4355', 'Bútorok > Asztalok > Bővíthető asztalok', 'NEXUS bővíthető ovális asztal, fehér láb', 'bővíthető ... asztal -> 4355' ),
	array( '4355', 'Bútorok > Asztalok > Bővíthető asztalok', "T'LooP állítható asztal, választható színek", 'generic asztal refined by "Bővíthető asztalok" -> 4355' ),
	array( '4191', 'Bútorok > Állítható magasságú íróasztalok', 'SHIFT elektromos gamer asztal, 120 cm', 'gamer asztal -> 4191 Desks' ),
	array( '6360', 'Bútorok > Bútor kollekciók > Élanthé sands', 'Élanthé J fésülködőasztal, sands', 'fésülködőasztal -> 6360 Bedroom Vanities' ),
	array( '448', 'Bútorok > Bútor kollekciók > Lamelo', 'LAMELO Keskeny vitrin LA2', 'vitrin -> 448' ),
	array( '447', 'Bútorok > Bútor kollekciók > Zante black', 'ZA2 Fiókos tálaló, fekete', 'tálaló -> 447 Buffets & Sideboards' ),
	array( '6356', 'Bútorok > Előszoba bútorok > Galia Hall', 'Cipősszekrény GAL P01, fehér', 'cipősszekrény -> 6356' ),
	array( '6356', 'Bútorok > Előszoba bútorok > Home', 'Home előszobafal, Green Stone', 'előszobafal -> 6356' ),
	array( '5708', 'Bútorok > Előszoba bútorok > Galia Hall', 'Keskeny fogas GAL P03, fehér', 'fogas -> 5708 Coat & Hat Racks' ),
	array( '6851', 'Bútorok > Előszoba bútorok > Galia Hall', 'Ülőláda GAL P02', 'ülőláda -> 6851 Storage & Entryway Benches' ),
	array( '6828', 'Bútorok > Székek > The Masters', "a'la MASTERS kültéri étkezőszék, black", 'kültéri étkezőszék -> 6828 Outdoor Chairs' ),
	array( '4105', 'Kerti bútorok', 'Rattan napozóágy', 'napozóágy -> 4105 Sunloungers' ),
	array( '569', 'Bútorok > Ágyak', 'Ágytakaró 220x240', 'ágytakaró is bedding, not a bed' ),
	array( '6392', 'Iroda', 'Tablet tartó asztal', 'English "table" must not match "tablet" (generic Hungarian asztal wins)' ),
	array( '436', 'Iroda', 'Desk organizer', 'desk organizer is not a desk' ),
);
foreach ( $hu_cases as $c ) {
	assert_eq( $c[0], xfw_match_google_taxonomy_id( $c[1], $c[2] ), $c[3] );
}
assert_eq( '4636', xfw_match_taxonomy_segment( 'állólámpa' ), 'segment wrapper: állólámpa -> 4636' );
assert_eq( '', xfw_match_taxonomy_segment( 'Bútor kollekciók' ), 'segment wrapper: no match -> empty string' );
assert_eq( '6828', xfw_outdoor_taxonomy_id( '5886' ), 'outdoor map: dining chair -> outdoor chair' );
assert_eq( '4636', xfw_outdoor_taxonomy_id( '4636' ), 'outdoor map leaves lighting untouched' );
foreach ( xfw_google_taxonomy_labels() as $gid => $glabel ) {
	if ( ! preg_match( '/^\d+$/', (string) $gid ) || '' === $glabel ) {
		assert_eq( true, false, "taxonomy label table has a malformed entry for {$gid}" );
	}
}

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

// ---------------------------------------------------------------------------
// 6. Shortcodes, CDN URLs, attribute values, sale dates, prices, brands, express, labels
// ---------------------------------------------------------------------------
assert_eq( 'Méret [cm]: 120 Csomag [2 db]', xfw_clean_text( 'Méret [cm]: 120 Csomag [2 db]' ), 'ordinary bracketed text such as [cm] / [2 db] is kept' );
assert_eq( 'Hello world Go', xfw_clean_text( '[ux_banner height="300px"]Hello[/ux_banner] [row][col span="6"]world[/col][/row] [button text="Go" link="/"]Go' ), 'Flatsome/page-builder shortcode tags stripped, content kept' );
assert_eq( 'Kép leírás', xfw_clean_text( '[caption id="attachment_1" align="alignnone"]Kép leírás[/caption]' ), 'WordPress caption shortcode stripped' );

assert_eq(
	'https://shop.example.com/wp-content/uploads/2026/01/foo.webp',
	xfw_strip_cdn_image_url( 'https://abcd1234wxyz.i.optimole.com/cb:Ab-C~12ab3/w:1000/h:981/q:90/f:best/https://shop.example.com/wp-content/uploads/2026/01/foo.webp' ),
	'Optimole URL unwrapped to origin'
);
assert_eq( 'https://example.com/wp-content/uploads/a.jpg', xfw_strip_cdn_image_url( 'https://i2.wp.com/example.com/wp-content/uploads/a.jpg?resize=800%2C600&ssl=1' ), 'Jetpack Photon URL unwrapped to origin' );
assert_eq( 'https://example.com/a.jpg', xfw_strip_cdn_image_url( 'https://example.com/a.jpg' ), 'non-CDN URL unchanged' );

assert_eq( true, xfw_is_choice_placeholder( '1. kategória' ), '"1. kategória" is an option placeholder' );
assert_eq( true, xfw_is_choice_placeholder( 'Egyedi választás' ), '"Egyedi választás" is an option placeholder' );
assert_eq( true, xfw_is_choice_placeholder( 'fehér+SPIRIT 16 grafit szövet vagy MANILA 16' ), '"… vagy …" list is an option placeholder' );
assert_eq( false, xfw_is_choice_placeholder( 'Bársony' ), 'real material is not a placeholder' );
assert_eq( 'fehér/matt fehér', xfw_format_feed_color( 'fehér | matt fehér' ), 'custom attribute " | " separator becomes "/"' );
assert_eq( 'fekete/arany', xfw_format_feed_color( 'fekete, arany' ), 'taxonomy ", " separator becomes "/"' );
assert_eq( '', xfw_format_feed_color( 'transzparens | fehér | fekete | cappuccino' ), 'more than 3 colors = selectable list, dropped' );
assert_eq( 'Bézs, Cloud 03', xfw_format_feed_attr_value( 'Bézs, Cloud 03' ), 'short material value kept' );
assert_eq( '', xfw_format_feed_attr_value( '2. kategória' ), 'price-group material placeholder dropped' );
assert_eq( '', xfw_format_feed_attr_value( 'tölgy | dió' ), 'multi-choice " | " list dropped' );

$utc = new DateTimeZone( 'UTC' );
assert_eq( '', xfw_sale_effective_range( 1767225600, 0, $utc ), 'open-ended sale (no end date) emits no effective date (no invented +30 days)' );
assert_eq( '2026-01-01T00:00:00+00:00/2026-01-31T00:00:00+00:00', xfw_sale_effective_range( 1767225600, 1769817600, $utc ), 'sale with start and end' );
assert_eq( '2026-01-10T00:00:00+00:00/2026-01-31T00:00:00+00:00', xfw_sale_effective_range( 0, 1769817600, $utc, 1768003200 ), 'sale with only an end date starts now' );
assert_eq( '', xfw_sale_effective_range( 1769817600, 1767225600, $utc ), 'end before start rejected' );

assert_eq( array( 'price' => '300000 HUF', 'sale' => '250000 HUF', 'has_sale' => true ), xfw_resolve_sale_prices( 300000.0, 250000.0, true, false, 'HUF' ), 'sale price emitted normally' );
assert_eq( array( 'price' => '250000 HUF', 'sale' => '', 'has_sale' => false ), xfw_resolve_sale_prices( 300000.0, 250000.0, true, true, 'HUF' ), 'sale prices disabled: price = current (sale) price, no sale_price' );
assert_eq( array( 'price' => '300000 HUF', 'sale' => '', 'has_sale' => false ), xfw_resolve_sale_prices( 300000.0, 300000.0, false, true, 'HUF' ), 'sale prices disabled, not on sale: price = regular price' );
assert_eq( array( 'price' => '100000 HUF', 'sale' => '', 'has_sale' => false ), xfw_resolve_sale_prices( 100000.2, 99999.8, true, false, 'HUF' ), 'sale that rounds to the same HUF price is not a sale' );

$bs = array( 'fallback_brand' => 'Art President', 'use_fallback_brand_google' => false );
assert_eq( array( 'google' => '', 'meta' => 'Art President', 'manufacturer' => 'Art President' ), xfw_resolve_brand_fields( '', $bs ), 'no brand term: Meta/Árukereső fallback, Google empty when fallback disabled' );
assert_eq( array( 'google' => 'Vox', 'meta' => 'Vox', 'manufacturer' => 'Vox' ), xfw_resolve_brand_fields( 'Vox', $bs ), 'real brand term used everywhere' );
$bs_ovr = $bs + array( 'override_brand' => true, 'brand_override_value' => 'Saját Márka', 'override_manufacturer' => true, 'manufacturer_override_value' => 'Gyártó Kft.' );
assert_eq( array( 'google' => 'Saját Márka', 'meta' => 'Saját Márka', 'manufacturer' => 'Gyártó Kft.' ), xfw_resolve_brand_fields( 'Vox', $bs_ovr ), 'brand & manufacturer overrides beat real brand terms' );
assert_eq( array( 'google' => 'Vox', 'meta' => 'Vox', 'manufacturer' => 'Gyártó Kft.' ), xfw_resolve_brand_fields( 'Vox', $bs + array( 'override_manufacturer' => true, 'manufacturer_override_value' => 'Gyártó Kft.' ) ), 'manufacturer override is independent of brand' );
assert_eq( array( 'google' => 'Art President', 'meta' => 'Art President', 'manufacturer' => 'Vox' ), xfw_resolve_brand_fields( 'Vox', $bs + array( 'override_brand' => true, 'brand_override_value' => '' ) ), 'enabled brand override with empty value uses fallback brand' );

assert_eq( true, xfw_resolve_express( 'category', true, false, null ), 'express by category' );
assert_eq( false, xfw_resolve_express( 'stock', true, false, null ), 'stock mode: unmanaged stock is not express' );
assert_eq( true, xfw_resolve_express( 'stock', false, true, 3 ), 'stock mode: managed stock > 0 is express' );
assert_eq( false, xfw_resolve_express( 'category_and_stock', true, true, 0 ), 'category_and_stock: needs stock' );
assert_eq( true, xfw_resolve_express( 'category_or_stock', false, true, 1 ), 'category_or_stock: stock alone is enough' );

assert_eq( 'Ágyak', xfw_pick_label_category( array( 'Bútorok', 'Ágyak', 'Kontinentális ágyak' ), 2 ), 'custom_label_0 second level' );
assert_eq( 'Lámpák', xfw_pick_label_category( array( 'Lámpák' ), 2 ), 'custom_label_0 falls back to deepest available level' );
assert_eq( 'Bútorok', xfw_pick_label_category( array( 'Bútorok', 'Ágyak' ), 1 ), 'custom_label_0 top level' );

// ---------------------------------------------------------------------------
// 7. Default Árukereső categories (official Árukereső category tree, refined by product name)
// ---------------------------------------------------------------------------
$akp = xfw_arukereso_category_paths();
assert_eq( 'Bútor, lakberendezés > Konyhabútorok, étkezőbútorok > Étkezőszék', xfw_arukereso_default_category( '5886', 'BONITO forgószék' ), 'Árukereső default returns the official full path (Department > Group > Category)' );
assert_eq( 'Otthon és kert > Otthoni kellék > Tükör', xfw_arukereso_default_category( '595', 'Bianca LED-es tükör' ), 'Árukereső default: mirror full path' );
$ak_cases = array(
	array( 'Ágy, ágykeret', '505764', 'Chloé 90x200 cm', 'bed' ),
	array( 'Matrac', '2696', 'Pescara bonell rugós matrac', 'mattress' ),
	array( 'Matracvédő', '4452', 'Majestic vízálló matracvédő', 'mattress protector' ),
	array( 'Ágytakaró', '569', 'Ágytakaró 220x240', 'bedspread' ),
	array( 'Takaró, pléd', '569', 'Kötött pléd', 'throw blanket' ),
	array( 'Étkezőszék', '443', 'ARDEN szék, barna kárpit-dió', 'generic chair -> Étkezőszék' ),
	array( 'Fotel és ülőke', '6499', 'LORI füles fotel', 'armchair' ),
	array( 'Fotel és ülőke', '458', 'MALMO puff', 'pouf -> Fotel és ülőke' ),
	array( 'Sarokgarnitúra', '460', 'Simona sarokkanapé, Touch 100', 'corner sofa -> Sarokgarnitúra' ),
	array( 'Sarokgarnitúra', '460', 'Alberta sarokgarnitúra, jobbos', 'sarokgarnitúra -> Sarokgarnitúra' ),
	array( 'Kanapé', '460', 'ROSA szalonkanapé, szürke-fekete', 'sofa -> Kanapé' ),
	array( 'Ülőgarnitúra', '500064', 'Bruno íves sarok, balos heverőelem', 'sectional element -> Ülőgarnitúra' ),
	array( 'Bárszék', '1463', 'ARIA bárszék', 'bar stool' ),
	array( 'Forgófotel', '2045', 'AUSTIN irodai forgófotel', 'office armchair -> Forgófotel' ),
	array( 'Irodai forgószék', '2045', 'BOOM irodai szék', 'office chair -> Irodai forgószék' ),
	array( 'Étkezőasztal', '4355', 'Bővíthető étkezőasztal', 'dining table' ),
	array( 'Bárasztal', '4355', 'TREVIR bárasztal, fehér márvány', 'bar table -> Bárasztal' ),
	array( 'Gamer asztal', '4191', 'SHIFT elektromos gamer asztal', 'gamer desk' ),
	array( 'Íróasztal, számítógépasztal', '4191', 'NORS íróasztal', 'desk' ),
	array( 'Cipősszekrény', '6356', 'Cipősszekrény GAL P01', 'shoe cabinet' ),
	array( 'Előszobafal', '6356', 'Home előszobafal, Green Stone', 'hall wall unit' ),
	array( 'Mosdópult', '2081', 'Wotan tölgy mosdópult 120 cm-es', 'vanity top -> Mosdópult' ),
	array( 'Fürdőszoba bútor', '2081', 'Adel Black 2 fiókos mosdószekrény', 'vanity -> Fürdőszoba bútor' ),
	array( 'Mosdó, kézmosó', '2886', 'Matt fehér pult mosdó Lena', 'sink' ),
	array( 'Fürdőszobai csaptelep', '2032', 'Fekete mosdó csaptelep', 'faucet' ),
	array( 'Fali- és mennyezeti lámpa, csillár', '2249', 'Sofia SI-1 csillár', 'chandelier' ),
	array( 'Asztali lámpa', '4636', 'Elfa ELL asztali lámpa', 'table lamp' ),
	array( 'Állólámpa', '4636', 'Lágy fényű állólámpa', 'floor lamp' ),
	array( 'Kültéri lámpa', '4636', 'Kerti LED lámpa', 'garden lamp -> Kültéri lámpa' ),
	array( 'Váza', '602', 'Tilla padlóváza', 'vase' ),
	array( 'Kerti szék', '6828', 'kültéri étkezőszék', 'outdoor chair' ),
);
foreach ( $ak_cases as $c ) {
	assert_eq( $akp[ $c[0] ] ?? 'MISSING PATH ' . $c[0], xfw_arukereso_default_category( $c[1], $c[2] ), 'Árukereső default: ' . $c[3] );
}
assert_eq( '', xfw_arukereso_default_category( '436', 'LAMELO Fali panel' ), 'Árukereső default: generic furniture has no default (breadcrumb fallback)' );
assert_eq( $akp['Fürdőszobai lámpa'], xfw_arukereso_default_category( '4636', 'Juliet BLACK LED lámpa', 'Bútorok > Fürdőszobabútorok > Szerelvények - Lámpák és tükrök' ), 'Árukereső default: lamp in a bathroom category -> Fürdőszobai lámpa' );
assert_eq( $akp['Előszobabútorok'], xfw_arukereso_default_category( '6356', 'Szekrény GAL P06', 'Bútorok > Előszoba bútorok > Galia Hall' ), 'Árukereső default: cabinet in a hallway category -> Előszobabútorok' );
foreach ( $akp as $leaf => $full ) {
	if ( ! preg_match( '/^(Bútor, lakberendezés|Otthon és kert|Irodatechnika|Építkezés, felújítás) > [^>]+?( > [^>]+)?$/u', $full ) || $leaf !== trim( (string) substr( $full, (int) strrpos( $full, '>' ) + 1 ) ) ) {
		assert_eq( true, false, "Árukereső path table entry is malformed: {$leaf} => {$full}" );
	}
}
foreach ( array_keys( xfw_google_taxonomy_labels() ) as $gid ) {
	$ak = xfw_arukereso_default_category( (string) $gid, '' );
	if ( '' !== $ak && ! in_array( $ak, $akp, true ) ) {
		assert_eq( true, false, "Árukereső default for {$gid} is not in the official path table: {$ak}" );
	}
}

// ---------------------------------------------------------------------------
// Google local product inventory (google-local.xml)
// ---------------------------------------------------------------------------
assert_eq( 'STORE-1', xfw_sanitize_store_code( "  STORE-1\t" ), 'store code: surrounding whitespace removed' );
assert_eq( 'Store-1', xfw_sanitize_store_code( 'Store-1' ), 'store code: case is kept (codes are case-sensitive)' );
assert_eq( '', xfw_sanitize_store_code( "A\x00B\x1F12" ), 'store code: embedded control characters rejected, not stripped' );
assert_eq( '', xfw_sanitize_store_code( "AB\tCD" ), 'store code: embedded tab rejected' );
assert_eq( '', xfw_sanitize_store_code( "AB\xC3" ), 'store code: invalid UTF-8 rejected' );
assert_eq( 'AB CD', xfw_sanitize_store_code( "\nAB CD\r\n" ), 'store code: surrounding line breaks trimmed, inner space kept' );
assert_eq( '', xfw_sanitize_store_code( str_repeat( 'x', 65 ) ), 'store code: longer than 64 chars is rejected, never truncated' );
assert_eq( str_repeat( 'é', 64 ), xfw_sanitize_store_code( str_repeat( 'é', 64 ) ), 'store code: 64 multibyte chars accepted' );
assert_eq( '', xfw_sanitize_store_code( '   ' ), 'store code: blank is empty' );

assert_eq( array( 12, 5 ), xfw_sanitize_id_list( array( '12', 5, 'x', -3, '0', '12', ' 5 ', array( 7 ) ) ), 'id list: positive unique integers in order, junk dropped' );
assert_eq( array( 3, 4 ), xfw_sanitize_id_list( '3, 4,,abc' ), 'id list: comma-separated string' );
assert_eq( array(), xfw_sanitize_id_list( '' ), 'id list: empty string' );
assert_eq( array(), xfw_sanitize_id_list( null ), 'id list: null' );

$chains = array( 30 => array( 30, 20, 10 ), 40 => array( 40 ) );
assert_eq( true, xfw_chains_match_any( $chains, array( 10 ) ), 'local category: selected ancestor covers a subcategory' );
assert_eq( true, xfw_chains_match_any( $chains, array( '40' ) ), 'local category: direct category (string ID)' );
assert_eq( false, xfw_chains_match_any( $chains, array( 99 ) ), 'local category: unrelated category' );
assert_eq( false, xfw_chains_match_any( $chains, array() ), 'local category: nothing selected matches nothing' );
assert_eq( false, xfw_chains_match_any( array(), array( 10 ) ), 'local category: product without categories' );

$ready = array( 'enable_google_local' => true, 'local_store_code' => 'STORE-1', 'local_category_ids' => array( 10 ) );
assert_eq( true, xfw_local_feed_ready( $ready ), 'local feed ready: enabled + store code + category' );
assert_eq( false, xfw_local_feed_ready( array_merge( $ready, array( 'enable_google_local' => false ) ) ), 'local feed not ready: switched off' );
assert_eq( false, xfw_local_feed_ready( array_merge( $ready, array( 'local_store_code' => ' ' ) ) ), 'local feed not ready: no store code' );
assert_eq( false, xfw_local_feed_ready( array_merge( $ready, array( 'local_store_code' => str_repeat( 'x', 65 ) ) ) ), 'local feed not ready: invalid store code' );
assert_eq( false, xfw_local_feed_ready( array_merge( $ready, array( 'local_category_ids' => array() ) ) ), 'local feed not ready: no category' );
assert_eq( false, xfw_local_feed_ready( array() ), 'local feed not ready: defaults' );

assert_eq( array( 'availability' => 'in_stock', 'quantity' => null ), xfw_local_availability( 'instock', false, null ), 'local availability: unmanaged in stock -> in_stock, no quantity' );
assert_eq( array( 'availability' => 'limited_availability', 'quantity' => 1 ), xfw_local_availability( 'instock', true, 1 ), 'local availability: 1 piece -> limited_availability' );
assert_eq( array( 'availability' => 'limited_availability', 'quantity' => 2 ), xfw_local_availability( 'instock', true, '2' ), 'local availability: 2 pieces -> limited_availability' );
assert_eq( array( 'availability' => 'in_stock', 'quantity' => 3 ), xfw_local_availability( 'instock', true, 3 ), 'local availability: 3 pieces -> in_stock' );
assert_eq( array( 'availability' => 'limited_availability', 'quantity' => 2 ), xfw_local_availability( 'instock', true, 2.7 ), 'local availability: fractional stock rounds down (never overstated)' );
assert_eq( '', xfw_local_availability( 'instock', true, 0 )['availability'], 'local availability: managed 0 -> not listed' );
assert_eq( '', xfw_local_availability( 'instock', true, -2 )['availability'], 'local availability: negative stock -> not listed' );
assert_eq( '', xfw_local_availability( 'onbackorder', true, 5 )['availability'], 'local availability: backorder is not in-store stock' );
assert_eq( '', xfw_local_availability( 'outofstock', false, null )['availability'], 'local availability: out of stock -> not listed' );
assert_eq( '', xfw_local_availability( 'instock', true, null )['availability'], 'local availability: managed but unknown quantity -> not listed (fails closed)' );
assert_eq( '', xfw_local_availability( 'instock', true, 'n/a' )['availability'], 'local availability: managed non-numeric quantity -> not listed' );

assert_eq( true, xfw_local_stock_eligible( false, false ), 'local eligibility: unmanaged simple product (category vouches for it)' );
assert_eq( true, xfw_local_stock_eligible( false, true ), 'local eligibility: managed simple product' );
assert_eq( true, xfw_local_stock_eligible( true, true ), 'local eligibility: variation with its own stock' );
assert_eq( false, xfw_local_stock_eligible( true, 'parent' ), 'local eligibility: variation sharing the parent stock is not listed (would multiply one piece)' );
assert_eq( false, xfw_local_stock_eligible( true, false ), 'local eligibility: variation without stock management is not listed' );

$now  = 1800000000;
$day  = 86400;
$prev = array( 'STORE-1' => array( '11' => $now - $day, '12' => $now - 2 * $day, '13' => $now - 20 * $day ), 'OLD' => array( '11' => $now - $day ) );
$w    = xfw_local_withdrawn( $prev, array( '11', '14' ), 'STORE-1', $now, 14 * $day );
assert_eq( 2, $w['withdrawn'], 'withdrawn: still-listed offer kept, expired one forgotten, old store code withdrawn' );
assert_eq( true, false !== strpos( $w['xml'], "<g:id>12</g:id>\n      <g:store_code>STORE-1</g:store_code>\n      <g:availability>out_of_stock</g:availability>\n      <g:quantity>0</g:quantity>" ), 'withdrawn: dropped offer reported out_of_stock with quantity 0' );
assert_eq( true, false !== strpos( $w['xml'], "<g:id>11</g:id>\n      <g:store_code>OLD</g:store_code>\n      <g:availability>out_of_stock</g:availability>" ), 'withdrawn: same offer under a previous store code is withdrawn there' );
assert_eq( false, strpos( $w['xml'], '<g:id>13</g:id>' ), 'withdrawn: offers older than the retention are no longer reported' );
assert_eq( false, strpos( $w['xml'], "<g:id>11</g:id>\n      <g:store_code>STORE-1</g:store_code>" ), 'withdrawn: an offer listed now is not withdrawn' );
assert_eq( $now, $w['map']['STORE-1']['11'] ?? null, 'withdrawn map: listed offer refreshed to now' );
assert_eq( $now, $w['map']['STORE-1']['14'] ?? null, 'withdrawn map: newly listed offer recorded' );
assert_eq( $now - 2 * $day, $w['map']['STORE-1']['12'] ?? null, 'withdrawn map: withdrawn offer keeps its last-listed time (so it expires)' );
assert_eq( false, isset( $w['map']['STORE-1']['13'] ), 'withdrawn map: expired offer dropped' );
$r = xfw_local_withdrawn( $w['map'], array(), '', $now + $day, 14 * $day );
assert_eq( 4, $r['withdrawn'], 'retire: every recent pair is withdrawn when nothing is listed' );
assert_eq( 0, xfw_local_withdrawn( $r['map'], array(), '', $now + 30 * $day, 14 * $day )['withdrawn'], 'retire: after the retention nothing is reported (empty feed)' );
assert_eq( 0, xfw_local_withdrawn( array(), array( '5' ), '', $now, 14 * $day )['withdrawn'] + count( xfw_local_withdrawn( array(), array( '5' ), '', $now, 14 * $day )['map'] ), 'withdrawn: no store code -> nothing listed or recorded' );

assert_eq(
	"    <item>\n      <g:id>101</g:id>\n      <g:store_code>STORE-1</g:store_code>\n      <g:availability>limited_availability</g:availability>\n      <g:quantity>1</g:quantity>\n    </item>\n",
	xfw_local_inventory_item( '101', 'STORE-1', 'limited_availability', 1 ),
	'local item: id, store code, availability and quantity'
);
assert_eq(
	"    <item>\n      <g:id>102</g:id>\n      <g:store_code>A&amp;B</g:store_code>\n      <g:availability>in_stock</g:availability>\n    </item>\n",
	xfw_local_inventory_item( '102', 'A&B', 'in_stock' ),
	'local item: no quantity when unknown; store code XML-escaped'
);
assert_eq( false, strpos( xfw_local_inventory_item( '103', 'S', 'in_stock', 4 ), 'price' ), 'local item: never carries a price (primary feed price applies)' );
assert_eq( '', xfw_local_inventory_item( '104', 'S', 'maybe' ), 'local item: invalid availability rejected' );
assert_eq( '', xfw_local_inventory_item( '', 'S', 'in_stock' ), 'local item: empty id rejected' );
assert_eq( '', xfw_local_inventory_item( '105', '', 'in_stock' ), 'local item: empty store code rejected' );
$local_doc = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss xmlns:g=\"http://base.google.com/ns/1.0\" version=\"2.0\">\n  <channel>\n"
	. xfw_local_inventory_item( '106', 'STORE-1', 'in_stock', 7 ) . xfw_local_inventory_item( '107', 'STORE-1', 'in_stock' )
	. "  </channel>\n</rss>\n";
$local_xml = simplexml_load_string( $local_doc );
assert_eq( true, false !== $local_xml, 'local feed document is well-formed XML' );
if ( false !== $local_xml ) {
	$g_items = $local_xml->channel->item;
	assert_eq( 2, count( $g_items ), 'local feed document has 2 items' );
	assert_eq( '7', (string) $g_items[0]->children( 'http://base.google.com/ns/1.0' )->quantity, 'local feed document: g:quantity parsed in the g: namespace' );
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
