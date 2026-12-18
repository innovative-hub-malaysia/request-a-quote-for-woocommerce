<?php
/**
 * RAQ 1.3.4 regression test: the delayed-JavaScript exclusions (run by tests/delay-js-test.sh).
 *
 * One file, three modes, picked by what the shell wrapper defines before WordPress loads:
 * - nothing:           neither filter is hooked (with a positive control that RAQ's front end did boot).
 * - WP_ROCKET_VERSION: rocket_delay_js_exclusions is hooked, scoped to pages that enqueue raq-frontend,
 *                      merges / dedupes / tolerates junk, and its patterns - run through WP Rocket's own
 *                      escape + `#pattern#i` match against whole <script> tags - catch RAQ's script, its
 *                      raqData block and jQuery, and nothing else on the list below.
 * - LSCWP_V:           both LiteSpeed filters are hooked, the defer one adds entries only in Delayed mode,
 *                      and the substrings hit the right URLs / inline code.
 *
 * Prints PASS / FAIL lines, then "RESULT <pass> <fail>".
 *
 * @package RAQ
 */

$raq_pass  = 0;
$raq_fail  = 0;
$raq_check = static function ( $label, $ok, $detail = '' ) use ( &$raq_pass, &$raq_fail ) {
	if ( $ok ) {
		++$raq_pass;
		echo "  PASS  $label\n";
	} else {
		++$raq_fail;
		echo "  FAIL  $label" . ( '' !== $detail ? " ($detail)" : '' ) . "\n";
	}
};

// WP Rocket 3.24 HTML::delay_js() + replace_scripts(): escape, then match the WHOLE tag.
$raq_wpr_escape = static function ( $pattern ) {
	return str_replace( array( '+', '?ver', '#' ), array( '\+', '\?ver', '\#' ), (string) $pattern );
};
$raq_wpr_hits   = static function ( array $patterns, $tag ) use ( $raq_wpr_escape ) {
	$hits = array();
	foreach ( $patterns as $p ) {
		$r = preg_match( '#' . $raq_wpr_escape( $p ) . '#i', $tag );
		if ( 1 === $r ) {
			$hits[] = $p;
		} elseif ( false === $r ) {
			$hits[] = 'INVALID:' . $p;
		}
	}
	return $hits;
};

$raq_wpr = defined( 'WP_ROCKET_VERSION' );
$raq_ls  = defined( 'LSCWP_V' );

echo '== mode: ' . ( $raq_wpr ? 'WP Rocket' : ( $raq_ls ? 'LiteSpeed Cache' : 'no optimizer' ) ) . "\n";
$raq_check( 'Master Switch on and the front end booted (positive control)', RAQ_Settings::is_active() && false !== has_action( 'wp_footer', array( 'RAQ_Frontend', 'render_footer' ) ) );

if ( ! $raq_wpr && ! $raq_ls ) {
	$raq_check( 'rocket_delay_js_exclusions not hooked without WP Rocket', false === has_filter( 'rocket_delay_js_exclusions' ) );
	$raq_check( 'litespeed_optm_js_defer_exc not hooked without LiteSpeed', false === has_filter( 'litespeed_optm_js_defer_exc' ) );
	$raq_check( 'litespeed_optm_gm_js_exc not hooked without LiteSpeed', false === has_filter( 'litespeed_optm_gm_js_exc' ) );
}

if ( $raq_wpr ) {
	$raq_check( 'rocket_delay_js_exclusions hooked', 10 === has_filter( 'rocket_delay_js_exclusions', array( 'RAQ_Frontend', 'delay_js_exclusions' ) ) );

	// Scope: a page that never enqueued raq-frontend gets nothing added.
	$raq_check( 'precondition: raq-frontend not enqueued yet', ! wp_script_is( 'raq-frontend', 'enqueued' ) );
	$raq_check( 'page without RAQ: list returned unchanged', array( '.site-own' ) === RAQ_Frontend::delay_js_exclusions( array( '.site-own' ) ) );
	$raq_check( 'page without RAQ: non-array input becomes an empty list', array() === RAQ_Frontend::delay_js_exclusions( null ) );

	RAQ_Frontend::enqueue();
	$raq_check( 'raq-frontend now enqueued', wp_script_is( 'raq-frontend', 'enqueued' ) );
	$raq_ours = RAQ_Frontend::delay_js_exclusions( array() );
	$raq_check( 'five patterns on a RAQ page', 5 === count( $raq_ours ), implode( ' ', $raq_ours ) );
	$raq_merged = RAQ_Frontend::delay_js_exclusions( array( '.site-own', 'raq-frontend-js' ) );
	$raq_check( "site's own entry kept, first", '.site-own' === $raq_merged[0] );
	$raq_check( 'deduped (an entry the site already has is not added twice)', 1 === count( array_keys( $raq_merged, 'raq-frontend-js', true ) ) && 6 === count( $raq_merged ) );
	$raq_check( 'list stays a list (sequential keys)', array_keys( $raq_merged ) === range( 0, count( $raq_merged ) - 1 ) );
	$raq_check( 'non-array input tolerated', $raq_ours === RAQ_Frontend::delay_js_exclusions( '' ) && $raq_ours === RAQ_Frontend::delay_js_exclusions( null ) );
	$raq_via = apply_filters( 'rocket_delay_js_exclusions', array( 'js-extra' ) );
	$raq_check( 'through the hook: WP Rocket default kept + ours added', 'js-extra' === $raq_via[0] && 6 === count( $raq_via ) );

	foreach ( $raq_ours as $raq_p ) {
		$raq_check( "no '+', '?ver' or '#' (WP Rocket's escape leaves it as written): $raq_p", $raq_wpr_escape( $raq_p ) === $raq_p );
	}
	// Control: an unanchored jQuery path (the first 1.3.4 draft) does hit a jQuery plugin's file.
	$raq_check( 'control: an unanchored jQuery path matches jquery.json.min.js', array() !== $raq_wpr_hits( array( '/jquery(-migrate)?(-[0-9.]*)?(\.slim)?(\.min)?\.js' ), '<script src="/js/jquery.json.min.js"></script>' ) );
	// Control: the escape trap is real - a '+' quantifier stops matching once WP Rocket escapes it.
	$raq_check( "control: a '+' pattern fails after WP Rocket's escape", array() === $raq_wpr_hits( array( 'jquery-[0-9.]+\.min\.js' ), '<script src="/jquery-3.7.1.min.js"></script>' ) );

	$raq_should = array(
		'raq-frontend.js minified into WP Rocket cache (id kept)' => '<script type="text/javascript" data-minify="1" id="raq-frontend-js" src="https://example.com/wp-content/cache/min/1/wp-content/plugins/request-a-quote-for-woocommerce/assets/js/raq-frontend.js?ver=1795425196" defer></script>',
		'raq-frontend.js as WordPress prints it'                  => '<script src="https://example.com/wp-content/plugins/request-a-quote-for-woocommerce/assets/js/raq-frontend.js?ver=1.3.4" id="raq-frontend-js"></script>',
		'raq-frontend.js with the id stripped (path only)'        => '<script src="https://cdn.example.com/wp-content/plugins/request-a-quote-for-woocommerce/assets/js/raq-frontend.js?ver=1.3.4"></script>',
		'raqData block (raq-frontend-js-extra)'                   => "<script id=\"raq-frontend-js-extra\">\nvar raqData = {\"ajaxUrl\":\"https:\\/\\/example.com\\/wp-admin\\/admin-ajax.php\"};\n</script>",
		'jQuery core'                                             => '<script src="https://example.com/wp-includes/js/jquery/jquery.min.js?ver=3.7.1" id="jquery-core-js"></script>',
		'jQuery Migrate'                                          => '<script src="https://example.com/wp-includes/js/jquery/jquery-migrate.min.js?ver=3.4.1" id="jquery-migrate-js"></script>',
		'jQuery from a CDN, versioned file name, no id'           => '<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>',
		'jQuery slim, no query string, no id'                     => "<script src='https://cdn.example.com/js/jquery.slim.min.js'></script>",
	);
	foreach ( $raq_should as $raq_label => $raq_tag ) {
		$raq_h = $raq_wpr_hits( $raq_ours, $raq_tag );
		$raq_check( "kept at load: $raq_label", ! empty( $raq_h ) && 0 === count( preg_grep( '/^INVALID:/', $raq_h ) ), implode( ', ', $raq_h ) );
	}
	$raq_should_not = array(
		'jQuery Easing (theme)'          => '<script src="https://example.com/wp-content/themes/salient/js/build/third-party/jquery.easing.min.js?ver=1.3" id="jquery-easing-js"></script>',
		'WooCommerce blockUI'            => '<script src="https://example.com/wp-content/plugins/woocommerce/assets/js/jquery-blockui/jquery.blockUI.min.js?ver=2.7.0-wc.11.3.2" id="wc-jquery-blockui-js"></script>',
		'jQuery UI core'                 => '<script src="https://example.com/wp-includes/js/jquery/ui/core.min.js?ver=1.13.3" id="jquery-ui-core-js"></script>',
		'WooCommerce add-to-cart'        => '<script src="https://example.com/wp-content/plugins/woocommerce/assets/js/frontend/add-to-cart.min.js?ver=9.9.0" id="wc-add-to-cart-js"></script>',
		"the site's own gtag.js"         => '<script async src="https://www.googletagmanager.com/gtag/js?id=G-TEST123"></script>',
		"RAQ's gtag.js (stays delayed)"  => '<script src="https://www.googletagmanager.com/gtag/js?id=G-TEST123" id="raq-gtag-js"></script>',
		"RAQ's gtag config block"        => '<script id="raq-gtag-js-after">window.dataLayer = window.dataLayer || [];function gtag(){dataLayer.push(arguments);}gtag("js", new Date());gtag("config", "G-TEST123");</script>',
		"RAQ's reCAPTCHA (stays delayed)" => '<script src="https://www.google.com/recaptcha/api.js?render=SITEKEY" id="raq-recaptcha-js"></script>',
		"another plugin's jquery-core-js-after block" => '<script id="jquery-core-js-after">jQuery(function($){ $(".x").someDelayedPlugin(); });</script>',
		"another plugin's jquery-migrate-js-before block" => '<script id="jquery-migrate-js-before">window.jQueryMigrateMute = true;</script>',
		'jquery.json.min.js'             => '<script src="https://example.com/wp-content/plugins/x/js/jquery.json.min.js?ver=2.6" id="jquery-json-js"></script>',
		'jquery.jscrollpane.min.js'      => '<script src="https://example.com/wp-content/themes/x/js/jquery.jscrollpane.min.js?ver=2.2" id="jscrollpane-js"></script>',
		'jquery.jstree.js'               => '<script src="https://example.com/wp-content/plugins/x/js/jquery.jstree.js" id="jstree-js"></script>',
		'an inline script naming /jquery.min.js' => '<script id="x-js-after">var jqUrl = "https://example.com/wp-includes/js/jquery/jquery.min.js";</script>',
	);
	foreach ( $raq_should_not as $raq_label => $raq_tag ) {
		$raq_h = $raq_wpr_hits( $raq_ours, $raq_tag );
		$raq_check( "still delayed: $raq_label", empty( $raq_h ), implode( ', ', $raq_h ) );
	}
}

if ( $raq_ls ) {
	$raq_check( 'litespeed_optm_js_defer_exc hooked', 10 === has_filter( 'litespeed_optm_js_defer_exc', array( 'RAQ_Frontend', 'litespeed_js_exclusions' ) ) );
	$raq_check( 'litespeed_optm_gm_js_exc hooked (guest mode)', 10 === has_filter( 'litespeed_optm_gm_js_exc', array( 'RAQ_Frontend', 'litespeed_guest_js_exclusions' ) ) );
	$raq_ls_ours = RAQ_Frontend::litespeed_guest_js_exclusions( array() );
	$raq_check( 'guest mode (always delayed): ten entries', 10 === count( $raq_ls_ours ), implode( ' ', $raq_ls_ours ) );
	$raq_ls_merged = RAQ_Frontend::litespeed_guest_js_exclusions( array( 'site-own.js', 'var raqData' ) );
	$raq_check( "site's own entry kept first, deduped", 'site-own.js' === $raq_ls_merged[0] && 11 === count( $raq_ls_merged ) && array_keys( $raq_ls_merged ) === range( 0, 10 ) );
	$raq_check( 'non-array input tolerated', $raq_ls_ours === RAQ_Frontend::litespeed_guest_js_exclusions( null ) );

	// Defer list: only in Delayed mode, read through LiteSpeed's `litespeed_conf` API (stubbed here).
	$raq_check( 'mode unknown (no litespeed_conf API): defer list unchanged', array( 'site-own.js' ) === RAQ_Frontend::litespeed_js_exclusions( array( 'site-own.js' ) ) );
	$raq_ls_mode = 1;
	$raq_ls_conf = static function ( $id ) use ( &$raq_ls_mode ) {
		return 'optm-js_defer' === $id ? $raq_ls_mode : $id;
	};
	add_filter( 'litespeed_conf', $raq_ls_conf );
	$raq_check( 'Deferred mode (1): defer list unchanged', array( 'site-own.js' ) === RAQ_Frontend::litespeed_js_exclusions( array( 'site-own.js' ) ) );
	$raq_ls_mode = 2;
	$raq_ls_delayed = RAQ_Frontend::litespeed_js_exclusions( array( 'site-own.js' ) );
	$raq_check( 'Delayed mode (2): site entry + the ten', 'site-own.js' === $raq_ls_delayed[0] && 11 === count( $raq_ls_delayed ) );
	$raq_check( 'Delayed mode, through the hook', 11 === count( apply_filters( 'litespeed_optm_js_defer_exc', array( 'site-own.js' ) ) ) );
	$raq_check( 'Delayed mode, non-array input tolerated', $raq_ls_ours === RAQ_Frontend::litespeed_js_exclusions( null ) );
	remove_filter( 'litespeed_conf', $raq_ls_conf );

	// LiteSpeed Utility::str_hit_array() (lscache master): ^x$ exact, x$ suffix, ^x prefix, else strpos.
	$raq_ls_hit = static function ( $needle ) use ( $raq_ls_ours ) {
		foreach ( $raq_ls_ours as $item ) {
			if ( '^' === substr( $item, 0, 1 ) && '$' === substr( $item, -1 ) ) {
				$hit = substr( $item, 1, -1 ) === $needle;
			} elseif ( '$' === substr( $item, -1 ) ) {
				$hit = substr( $item, 0, -1 ) === substr( $needle, -strlen( $item ) + 1 );
			} elseif ( '^' === substr( $item, 0, 1 ) ) {
				$hit = substr( $item, 1 ) === substr( $needle, 0, strlen( $item ) - 1 );
			} else {
				$hit = false !== strpos( $needle, $item );
			}
			if ( $hit ) {
				return $item;
			}
		}
		return false;
	};
	$raq_check( 'no entry starts with ^; only the jQuery entries end with $', 0 === count( preg_grep( '/^\^/', $raq_ls_ours ) ) && 4 === count( preg_grep( '/^\/jquery.*\$$/', $raq_ls_ours ) ) && 4 === count( preg_grep( '/\$$/', $raq_ls_ours ) ) );
	// Control: a bare '/jquery.js' (the first 1.3.4 draft) does hit a jQuery plugin's file.
	$raq_check( "control: a bare '/jquery.js' substring hits jquery.jscrollpane.min.js", false !== strpos( 'https://example.com/js/jquery.jscrollpane.min.js?ver=2.2', '/jquery.js' ) );
	$raq_ls_should = array(
		'raq-frontend.js URL'   => 'https://example.com/wp-content/plugins/request-a-quote-for-woocommerce/assets/js/raq-frontend.js?ver=1.3.4',
		'raqData inline code'   => "\nvar raqData = {\"ajaxUrl\":\"https:\\/\\/example.com\\/wp-admin\\/admin-ajax.php\"};\n",
		'jQuery core URL'       => 'https://example.com/wp-includes/js/jquery/jquery.min.js?ver=3.7.1',
		'jQuery Migrate URL'    => 'https://example.com/wp-includes/js/jquery/jquery-migrate.min.js?ver=3.4.1',
		'jQuery core URL, query string removed' => 'https://example.com/wp-includes/js/jquery/jquery.min.js',
		'jQuery Migrate URL, query string removed' => 'https://example.com/wp-includes/js/jquery/jquery-migrate.min.js',
		'jQuery core URL, SCRIPT_DEBUG copy' => 'https://example.com/wp-includes/js/jquery/jquery.js?ver=3.7.1',
		'jQuery Migrate URL, SCRIPT_DEBUG copy, no query' => 'https://example.com/wp-includes/js/jquery/jquery-migrate.js',
	);
	foreach ( $raq_ls_should as $raq_label => $raq_needle ) {
		$raq_check( "kept at load: $raq_label", false !== $raq_ls_hit( $raq_needle ) );
	}
	$raq_ls_should_not = array(
		'jQuery Easing URL'       => 'https://example.com/wp-content/themes/salient/js/build/third-party/jquery.easing.min.js?ver=1.3',
		'WooCommerce blockUI URL' => 'https://example.com/wp-content/plugins/woocommerce/assets/js/jquery-blockui/jquery.blockUI.min.js?ver=2.7.0-wc.11.3.2',
		'jQuery UI core URL'      => 'https://example.com/wp-includes/js/jquery/ui/core.min.js?ver=1.13.3',
		'gtag.js URL'             => 'https://www.googletagmanager.com/gtag/js?id=G-TEST123',
		'reCAPTCHA URL'           => 'https://www.google.com/recaptcha/api.js?render=SITEKEY',
		'gtag config inline code' => 'window.dataLayer = window.dataLayer || [];function gtag(){dataLayer.push(arguments);}gtag("js", new Date());',
		'jquery.json.min.js URL'  => 'https://example.com/wp-content/plugins/x/js/jquery.json.min.js?ver=2.6',
		'jquery.jscrollpane.min.js URL' => 'https://example.com/wp-content/themes/x/js/jquery.jscrollpane.min.js?ver=2.2',
		'jquery.jstree.js URL'    => 'https://example.com/wp-content/plugins/x/js/jquery.jstree.js',
		'inline code naming /jquery.min.js' => 'var jqUrl = "https://example.com/wp-includes/js/jquery/jquery.min.js";',
	);
	foreach ( $raq_ls_should_not as $raq_label => $raq_needle ) {
		$raq_h = $raq_ls_hit( $raq_needle );
		$raq_check( "still delayed: $raq_label", false === $raq_h, (string) $raq_h );
	}
}

echo "RESULT $raq_pass $raq_fail\n";
