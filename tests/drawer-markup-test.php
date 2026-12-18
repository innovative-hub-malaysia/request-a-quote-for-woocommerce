<?php
/**
 * RAQ 1.3.3 regression test, markup level - run through tests/drawer-markup-test.sh, not directly.
 *
 * Renders the real drawer lines and Quote Page rows (RAQ_Frontend::drawer_body_html(),
 * RAQ_Form::summary_items_html()) for the local test product and asserts the layout-critical
 * declarations are INLINE on the markup, where a "remove unused CSS" optimizer cannot strip them.
 * Also checks RAQ_Frontend::rucss_safelist() and that it is not hooked without WP Rocket.
 *
 * What it does NOT prove: how a browser lays the markup out (the 1.3.3 screenshots did that once),
 * or what WP Rocket's used-CSS service does with the safelist patterns.
 *
 * Uses user 1's quote list (user meta) and restores it afterwards. LOCAL ONLY.
 */

$raq_pass = 0;
$raq_fail = 0;

$raq_check = static function ( $label, $ok, $detail = '' ) use ( &$raq_pass, &$raq_fail ) {
	if ( $ok ) {
		++$raq_pass;
		echo "  PASS  $label\n";
	} else {
		++$raq_fail;
		echo "  FAIL  $label" . ( '' !== $detail ? " - $detail" : '' ) . "\n";
	}
};

$raq_has = static function ( $haystack, $needle ) {
	return false !== strpos( $haystack, $needle );
};

// Quantity selector ON, so the qty input renders too. RAQ_Settings caches the option on first read.
add_filter(
	'option_raq_settings',
	static function ( $v ) {
		$v                 = is_array( $v ) ? $v : array();
		$v['qty_selector'] = true;
		return $v;
	}
);
$raq_cache = new ReflectionProperty( 'RAQ_Settings', 'cache' );
$raq_cache->setAccessible( true );
$raq_cache->setValue( null, null );

$raq_product = get_page_by_path( 'raq-test-product', OBJECT, 'product' );
if ( ! $raq_product ) {
	echo "no raq-test-product - run tests/local-wp-setup.sh first\n";
	exit( 2 );
}

wp_set_current_user( 1 );
$raq_saved = get_user_meta( 1, RAQ_Quote_List::META_KEY, true );
update_user_meta( 1, RAQ_Quote_List::META_KEY, array() );
RAQ_Quote_List::add( $raq_product->ID );

echo "== Drawer line\n";
$raq_drawer = RAQ_Frontend::drawer_body_html();
$raq_check( 'one line rendered', 1 === substr_count( $raq_drawer, 'class="raq-line"' ) );
$raq_check( 'line: display:flex;gap:12px inline', 1 === preg_match( '/class="raq-line" data-key="[^"]*" style="display:flex;gap:12px"/', $raq_drawer ) );
$raq_check( 'thumb box: flex:0 0 66px;width:66px inline', $raq_has( $raq_drawer, '<div class="raq-line__thumb" style="flex:0 0 66px;width:66px">' ) );
$raq_check( 'img: fixed 66px square inline', $raq_has( $raq_drawer, 'style="display:block;box-sizing:border-box;width:66px;height:66px;max-width:none;object-fit:contain"' ) );
$raq_check( 'name column: flex:1 1 0%;min-width:0 inline', $raq_has( $raq_drawer, '<div class="raq-line__info" style="flex:1 1 0%;min-width:0">' ) );
$raq_check( 'name: display:block;overflow-wrap:anywhere inline', $raq_has( $raq_drawer, '<span class="raq-line__name" style="display:block;overflow-wrap:anywhere">' ) );
$raq_check( 'qty row: display:flex inline', $raq_has( $raq_drawer, '<div class="raq-line__qty" style="display:flex;align-items:center;gap:10px">' ) );
$raq_check( 'qty input present (selector on - positive control)', $raq_has( $raq_drawer, 'class="raq-qty"' ) );

echo "== Quote Page summary row\n";
$raq_summary = RAQ_Form::summary_items_html();
$raq_check( 'img: fixed 76px square inline', $raq_has( $raq_summary, 'style="display:block;box-sizing:border-box;width:76px;height:76px;max-width:none;object-fit:contain"' ) );
$raq_check( 'thumb cell middle-aligned', $raq_has( $raq_summary, '<td class="raq-sum__thumb" style="vertical-align:middle">' ) );
$raq_check( 'name cell: aligned, padded, wraps', $raq_has( $raq_summary, '<td class="raq-sum__name" style="vertical-align:middle;padding-left:16px;overflow-wrap:anywhere">' ) );

echo "== get_display_items() back-compat\n";
$raq_items = RAQ_Quote_List::get_display_items();
$raq_check( "'thumb' key still returned", isset( $raq_items[0]['thumb'] ) && $raq_has( $raq_items[0]['thumb'], '<img' ) );

echo "== WP Rocket safelist\n";
$raq_ours = RAQ_Frontend::rucss_safelist( array() );
$raq_check( 'six patterns', 6 === count( $raq_ours ), implode( ' ', $raq_ours ) );
$raq_check( 'every pattern is (.*).raq-...(.*)', count( $raq_ours ) === count( preg_grep( '/^\(\.\*\)\.raq-[a-z-]+\(\.\*\)$/', $raq_ours ) ) );
$raq_merged = RAQ_Frontend::rucss_safelist( array( '.site-own', '(.*).raq-line(.*)' ) );
$raq_check( "site's own entry kept, first", '.site-own' === $raq_merged[0] );
$raq_check( 'deduped (a pattern the site already has is not added twice)', 1 === count( array_keys( $raq_merged, '(.*).raq-line(.*)', true ) ) && 7 === count( $raq_merged ) );
$raq_check( 'list stays a list (sequential keys)', array_keys( $raq_merged ) === range( 0, count( $raq_merged ) - 1 ) );
$raq_check( 'non-array input tolerated', $raq_ours === RAQ_Frontend::rucss_safelist( '' ) && $raq_ours === RAQ_Frontend::rucss_safelist( null ) );
$raq_check( 'not hooked without WP Rocket', ! defined( 'WP_ROCKET_VERSION' ) && false === has_filter( 'rocket_rucss_safelist' ) );

if ( '' === $raq_saved ) {
	delete_user_meta( 1, RAQ_Quote_List::META_KEY );
} else {
	update_user_meta( 1, RAQ_Quote_List::META_KEY, $raq_saved );
}

echo "RESULT $raq_pass $raq_fail\n";
