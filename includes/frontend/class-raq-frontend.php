<?php
/**
 * Front-end: assets, the header Quote button, and the Mini-Cart drawer.
 *
 * Loaded only when the Master Switch is ON. The drawer body markup is shared
 * between the initial PHP render and the AJAX refresh so there is one source
 * of truth for how a quote line looks.
 *
 * @package RequestAQuoteForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class RAQ_Frontend
 */
class RAQ_Frontend {

	/**
	 * Edge of the square product image on a drawer line, in px.
	 */
	const DRAWER_THUMB_PX = 66;

	/**
	 * Edge of the square product image in the Quote Page summary, in px.
	 */
	const SUMMARY_THUMB_PX = 76;

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_shortcode( 'raq_quote_button', array( __CLASS__, 'shortcode_button' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render_footer' ) );

		// WP Rocket's Remove Unused CSS: keep the rules for AJAX-only markup.
		// boot() runs on plugins_loaded, so WP Rocket has defined this by now.
		if ( defined( 'WP_ROCKET_VERSION' ) ) {
			add_filter( 'rocket_rucss_safelist', array( __CLASS__, 'rucss_safelist' ) );
			// And its Delay JavaScript execution: run our script at page load.
			add_filter( 'rocket_delay_js_exclusions', array( __CLASS__, 'delay_js_exclusions' ) );
		}

		// LiteSpeed Cache's "Load JS Deferred: Delayed" (and its guest mode).
		if ( defined( 'LSCWP_V' ) ) {
			add_filter( 'litespeed_optm_js_defer_exc', array( __CLASS__, 'litespeed_js_exclusions' ) );
			add_filter( 'litespeed_optm_gm_js_exc', array( __CLASS__, 'litespeed_guest_js_exclusions' ) );
		}
	}

	/**
	 * Patterns added to WP Rocket's Remove Unused CSS safelist.
	 *
	 * The drawer lines and the Quote Page rows arrive by AJAX after load, so
	 * RUCSS never sees their classes and drops their rules. Their layout is
	 * inline (see thumb_html()) and needs none of this; the safelist keeps the
	 * cosmetics in raq-frontend.css too (image border, bold name, summary
	 * table header). `rocket_rucss_safelist` (WP Rocket 3.11+) filters the
	 * safelist sent with each used-CSS job; `(.*)` is WP Rocket's wildcard.
	 * A page picks this up only when its used CSS is regenerated (WP Rocket's
	 * "Clear Used CSS"); a page-cache purge does not regenerate it.
	 *
	 * @param mixed $safelist The site's own safelist entries.
	 * @return array
	 */
	public static function rucss_safelist( $safelist ) {
		$ours = array(
			'(.*).raq-drawer(.*)',
			'(.*).raq-line(.*)',
			'(.*).raq-qty(.*)',
			'(.*).raq-remove(.*)',
			'(.*).raq-sum(.*)',
			'(.*).raq-quote-page(.*)',
		);
		return array_values( array_unique( array_merge( is_array( $safelist ) ? $safelist : array(), $ours ) ) );
	}

	/**
	 * Patterns added to WP Rocket's "Delay JavaScript execution" exclusions.
	 *
	 * Delayed, raq-frontend.js waits for the visitor's first mouse move, tap
	 * or key: until then the Quote Page shows an empty list and the drawer
	 * count is stale. These keep it at page load, with no site setting:
	 * - raq-frontend-js: the id WordPress gives the script tag (WP Rocket's
	 *   minify keeps it); it also catches the -extra block holding raqData.
	 * - the script's path, in case something else drops the id.
	 * - jQuery core + migrate: the script runs on jQuery, so un-delaying it
	 *   alone would throw. This is WP Rocket's own "safe mode" exclusion.
	 *   The ids end at the quote, so another plugin's jquery-core-js-after
	 *   block keeps its own timing. The path pattern only matches a src
	 *   attribute ending in jquery[-migrate][-x.y.z][.slim][.min].js, so
	 *   jquery.json.min.js, jquery.jscrollpane.min.js or an inline script
	 *   that names the file stay delayed.
	 * reCAPTCHA and gtag.js stay delayed: they are used only on a click or a
	 * submit, and WP Rocket attaches click listeners and replays an early
	 * click only after its delayed scripts have run.
	 *
	 * WP Rocket (3.9+) matches each entry as a case-insensitive regex against
	 * the whole <script> tag. It escapes "+" first, so none is used here.
	 * Only pages that load the script get them (WP Rocket filters the page
	 * at the end of the request, after the footer scripts were printed).
	 * RAQ loads it on every front-end page while the Master Switch is on, so
	 * in practice this is sitewide.
	 *
	 * @param mixed $excluded The exclusions so far (WP Rocket's and the site's).
	 * @return array
	 */
	public static function delay_js_exclusions( $excluded ) {
		$excluded = is_array( $excluded ) ? $excluded : array();
		if ( ! wp_script_is( 'raq-frontend', 'enqueued' ) && ! wp_script_is( 'raq-frontend', 'done' ) ) {
			return $excluded;
		}
		$ours = array(
			'raq-frontend-js',
			'/assets/js/raq-frontend(\.min)?\.js',
			'jquery-core-js["\']',
			'jquery-migrate-js["\']',
			'src\s*=\s*["\'][^"\']*/jquery(-migrate)?(-[0-9.]*)?(\.slim)?(\.min)?\.js(\?[^"\']*)?["\']',
		);
		return array_values( array_unique( array_merge( $excluded, $ours ) ) );
	}

	/**
	 * Entries added to LiteSpeed Cache's JS defer exclusions, in Delayed mode.
	 *
	 * LiteSpeed applies this one list to both "Load JS Deferred" modes. Only
	 * Delayed (optm-js_defer = 2) needs it: plain Deferred scripts still run in
	 * order before DOMContentLoaded, so adding jQuery there would only make it
	 * render-blocking. An unknown mode (no `litespeed_conf` API) adds nothing.
	 *
	 * @param mixed $excluded The exclusions so far (LiteSpeed's and the site's).
	 * @return array
	 */
	public static function litespeed_js_exclusions( $excluded ) {
		$excluded = is_array( $excluded ) ? $excluded : array();
		if ( 2 !== (int) apply_filters( 'litespeed_conf', 'optm-js_defer' ) ) {
			return $excluded;
		}
		return self::litespeed_guest_js_exclusions( $excluded );
	}

	/**
	 * Entries added to LiteSpeed's JS exclusions: the guest-mode list (always
	 * delayed) and, through litespeed_js_exclusions(), the Delayed-mode one.
	 *
	 * The same need as delay_js_exclusions(), in LiteSpeed's format: a plain
	 * substring, matched against an external script's URL or an inline
	 * script's code (never its id). LiteSpeed reads the list on `init`,
	 * before scripts are enqueued, so it applies sitewide. The jQuery entries
	 * carry their boundary: "?" (a ?ver= query follows) or a trailing "$",
	 * LiteSpeed's end-of-URL marker (query strings removed). A bare
	 * "/jquery.js" would also hit jquery.json.min.js or jquery.jscrollpane.
	 *
	 * @param mixed $excluded The exclusions so far (LiteSpeed's and the site's).
	 * @return array
	 */
	public static function litespeed_guest_js_exclusions( $excluded ) {
		$ours = array(
			'/assets/js/raq-frontend',
			'var raqData',
			'/jquery.min.js?',
			'/jquery.min.js$',
			'/jquery-migrate.min.js?',
			'/jquery-migrate.min.js$',
			'/jquery.js?',
			'/jquery.js$',
			'/jquery-migrate.js?',
			'/jquery-migrate.js$',
		);
		return array_values( array_unique( array_merge( is_array( $excluded ) ? $excluded : array(), $ours ) ) );
	}

	/**
	 * Register + enqueue front-end assets and hand data to the script.
	 */
	public static function enqueue() {
		wp_enqueue_style(
			'raq-frontend',
			RAQ_PLUGIN_URL . 'assets/css/raq-frontend.css',
			array(),
			RAQ_VERSION
		);

		$recaptcha_site = RAQ_Settings::get( 'recaptcha_site_key', '' );
		if ( $recaptcha_site ) {
			wp_enqueue_script(
				'raq-recaptcha',
				'https://www.google.com/recaptcha/api.js?render=' . rawurlencode( $recaptcha_site ),
				array(),
				null, // Google versions this URL itself.
				true
			);
		}

		// Direct GA4: when a Measurement ID is set the plugin loads gtag.js itself
		// and the JS sends events through gtag() first. Sites that run GTM leave
		// the ID empty and the JS pushes into the GTM dataLayer instead; setting
		// both double-counts (the Guide tab says so).
		$ga4_id = RAQ_Settings::get( 'ga4_measurement_id', '' );
		if ( RAQ_Settings::get( 'ga4_enabled', true ) && $ga4_id ) {
			wp_enqueue_script(
				'raq-gtag',
				'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $ga4_id ),
				array(),
				null,
				true
			);
			wp_add_inline_script(
				'raq-gtag',
				'window.dataLayer = window.dataLayer || [];function gtag(){dataLayer.push(arguments);}gtag("js", new Date());gtag("config", ' . wp_json_encode( $ga4_id ) . ');',
				'after'
			);
		}

		wp_enqueue_script(
			'raq-frontend',
			RAQ_PLUGIN_URL . 'assets/js/raq-frontend.js',
			array( 'jquery' ),
			RAQ_VERSION,
			true
		);

		wp_localize_script(
			'raq-frontend',
			'raqData',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'raq_nonce' ),
				'quoteUrl'      => self::quote_page_url(),
				'qtySelector'   => (bool) RAQ_Settings::get( 'qty_selector', true ),
				'buttonLabel'   => self::button_label_text(),
				'recaptchaSite' => $recaptcha_site,
				'homeUrl'       => home_url( '/' ),
				'afterSubmit'   => self::after_submit_mode(),
				'redirectUrl'   => self::redirect_target(),
				'redirectSecs'  => (int) RAQ_Settings::get( 'redirect_delay', 5 ),
				'ga4'           => array(
					'enabled'       => (bool) RAQ_Settings::get( 'ga4_enabled', true ),
					'measurementId' => RAQ_Settings::get( 'ga4_measurement_id', '' ),
				),
				'i18n'          => array(
					'added'      => __( 'Added to your quote', 'request-a-quote-for-woocommerce' ),
					'error'      => __( 'Something went wrong. Please try again.', 'request-a-quote-for-woocommerce' ),
					'loginFirst' => __( 'Please log in to request a quote.', 'request-a-quote-for-woocommerce' ),
					'chooseOpts' => __( 'Please choose the product options first.', 'request-a-quote-for-woocommerce' ),
					'sending'    => __( 'Sending...', 'request-a-quote-for-woocommerce' ),
					'thankTitle' => __( 'Thank you!', 'request-a-quote-for-woocommerce' ),
					'redirecting' => __( 'Returning to the homepage in', 'request-a-quote-for-woocommerce' ),
					'seconds'    => __( 'seconds', 'request-a-quote-for-woocommerce' ),
					'backHome'   => __( 'Back to homepage', 'request-a-quote-for-woocommerce' ),
					'sent'       => __( 'Your quote request has been sent.', 'request-a-quote-for-woocommerce' ),
					'takingYou'  => __( 'One moment, taking you to the next page...', 'request-a-quote-for-woocommerce' ),
					'continueBtn' => __( 'Continue', 'request-a-quote-for-woocommerce' ),
					'chooseRequired' => __( 'Please complete the required fields.', 'request-a-quote-for-woocommerce' ),
				),
			)
		);

		wp_add_inline_style( 'raq-frontend', self::inline_css() );
	}

	/**
	 * The configured Add-to-Quote label (used for the JS relabel of native
	 * theme buttons, e.g. Divi's hardcoded "Add to cart").
	 *
	 * @return string
	 */
	public static function button_label_text() {
		$label = RAQ_Settings::get( 'add_to_quote_label', '' );
		return $label ? $label : __( 'Add to Quote', 'request-a-quote-for-woocommerce' );
	}

	/**
	 * Build the inline CSS from the appearance settings (button colours + size,
	 * floating-button position, custom CSS).
	 *
	 * @return string
	 */
	public static function inline_css() {
		$bg   = RAQ_Settings::get( 'btn_bg', '#1c1a17' );
		$fg   = RAQ_Settings::get( 'btn_text', '#ffffff' );
		$size = RAQ_Settings::get( 'btn_size', 'medium' );

		$pad = array(
			'small'  => '6px 14px',
			'medium' => '10px 20px',
			'large'  => '15px 30px',
		);
		$fs  = array(
			'small'  => '13px',
			'medium' => '15px',
			'large'  => '17px',
		);
		$p = isset( $pad[ $size ] ) ? $pad[ $size ] : $pad['medium'];
		$f = isset( $fs[ $size ] ) ? $fs[ $size ] : $fs['medium'];

		// Feed the brand colour into the design-system tokens.
		$css = ':root{--raq-accent:' . $bg . ';--raq-accent-text:' . $fg . ';}';

		// Force the brand colour on every quote button (ours + native theme
		// buttons), beating the theme's .button styles.
		$btns = '.raq-add-to-quote,.raq-submit,.raq-request-quote,.raq-home-btn,.single_add_to_cart_button,.add_to_cart_button';
		$css .= $btns . '{background:' . $bg . ' !important;color:' . $fg . ' !important;border-color:' . $bg . ' !important;}';

		// Button size.
		$css .= $btns . '{padding:' . $p . ' !important;font-size:' . $f . ' !important;line-height:1.3 !important;}';

		// Floating button position.
		$fab_pos = array(
			'bottom-right' => 'right:20px;bottom:20px;top:auto;left:auto;',
			'bottom-left'  => 'left:20px;bottom:20px;top:auto;right:auto;',
			'top-right'    => 'right:20px;top:100px;bottom:auto;left:auto;',
			'top-left'     => 'left:20px;top:100px;bottom:auto;right:auto;',
			'hidden'       => 'display:none !important;',
		);
		$fab  = RAQ_Settings::get( 'fab_position', 'bottom-right' );
		$css .= '.raq-fab{' . ( isset( $fab_pos[ $fab ] ) ? $fab_pos[ $fab ] : $fab_pos['bottom-right'] ) . '}';

		// Custom CSS (already sanitised on save).
		$custom = RAQ_Settings::get( 'custom_css', '' );
		if ( $custom ) {
			$css .= "\n" . $custom;
		}

		return $css;
	}

	/**
	 * The After-submit mode, validated. A 'page' mode whose page is gone (or
	 * a 'url' mode with no URL) degrades to 'countdown' so the visitor is never
	 * sent nowhere.
	 *
	 * @return string countdown|page|url
	 */
	public static function after_submit_mode() {
		$mode = RAQ_Settings::get( 'after_submit', 'countdown' );
		if ( 'page' === $mode ) {
			$page_id = (int) RAQ_Settings::get( 'redirect_page_id', 0 );
			return ( $page_id && 'publish' === get_post_status( $page_id ) ) ? 'page' : 'countdown';
		}
		if ( 'url' === $mode ) {
			return '' !== (string) RAQ_Settings::get( 'redirect_url', '' ) ? 'url' : 'countdown';
		}
		return 'countdown';
	}

	/**
	 * Where a successful submission goes, for the mode after_submit_mode()
	 * resolved to. Countdown mode returns the homepage (its "Back" target).
	 *
	 * @param string $reference Optional quote reference, appended as ?raq_ref=
	 *                          in 'page' mode only (a custom URL is left as
	 *                          the admin typed it).
	 * @return string
	 */
	public static function redirect_target( $reference = '' ) {
		$mode = self::after_submit_mode();
		if ( 'page' === $mode ) {
			$url = get_permalink( (int) RAQ_Settings::get( 'redirect_page_id', 0 ) );
			if ( $url ) {
				// add_query_arg() does not encode values - do it here.
				return $reference ? add_query_arg( 'raq_ref', rawurlencode( $reference ), $url ) : $url;
			}
		}
		if ( 'url' === $mode ) {
			return (string) RAQ_Settings::get( 'redirect_url', '' );
		}
		return home_url( '/' );
	}

	/**
	 * The Quote Page URL (falls back to home if unset).
	 *
	 * @return string
	 */
	public static function quote_page_url() {
		// Auto-detected from wherever the [raq_quote_form] shortcode renders.
		$page_id = (int) get_option( 'raq_quote_page_id', 0 );
		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return $url;
			}
		}
		return home_url( '/' );
	}

	/**
	 * `[raq_quote_button]` - the header Quote icon + count badge.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode_button( $atts = array() ) {
		$atts  = shortcode_atts( array( 'label' => __( 'Quote', 'request-a-quote-for-woocommerce' ) ), $atts, 'raq_quote_button' );
		$count = RAQ_Quote_List::get_count();
		return sprintf(
			'<a href="#" class="raq-quote-toggle" role="button" aria-label="%1$s">
				<span class="raq-quote-toggle__icon" aria-hidden="true">%2$s</span>
				<span class="raq-quote-toggle__label">%3$s</span>
				<span class="raq-count%4$s">%5$d</span>
			</a>',
			esc_attr__( 'Open quote list', 'request-a-quote-for-woocommerce' ),
			self::icon_svg(),
			esc_html( $atts['label'] ),
			$count > 0 ? '' : ' raq-count--empty',
			(int) $count
		);
	}

	/**
	 * Inline SVG quote icon (no external assets).
	 *
	 * @return string
	 */
	public static function icon_svg() {
		return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="8" y1="13" x2="16" y2="13"></line><line x1="8" y1="17" x2="13" y2="17"></line></svg>';
	}

	/**
	 * Footer: the floating quote button (unless disabled) + the drawer + overlay.
	 * The floating button is the primary entry point; the `[raq_quote_button]`
	 * shortcode is an optional header alternative.
	 */
	public static function render_footer() {
		/*
		 * CACHE SAFETY - do not print the visitor's own count or lines here.
		 *
		 * wp_footer output is part of the page HTML, so a page cache (WP Rocket,
		 * LiteSpeed, Cloudflare APO, any of them) stores whatever the FIRST
		 * visitor saw and serves it to everyone else. Rendering the real count
		 * server-side therefore leaks one visitor's quote list to the next, and
		 * in the other direction leaves a returning visitor looking at a stale
		 * zero. Reproduced on a live WP Rocket site, 2026-09-09.
		 *
		 * So the markup ships EMPTY and identical for everybody, and the real
		 * state is fetched by raq_refresh on load. See hydrate() in
		 * assets/js/raq-frontend.js.
		 */
		$count       = 0;
		$drawer_mode = 'drawer' === RAQ_Settings::get( 'submit_mode', 'page' ) && class_exists( 'RAQ_Form' );
		$show_fab    = 'hidden' !== RAQ_Settings::get( 'fab_position', 'bottom-right' );
		?>
		<?php if ( $show_fab ) : ?>
			<button type="button" class="raq-fab" aria-label="<?php esc_attr_e( 'Open quote list', 'request-a-quote-for-woocommerce' ); ?>">
				<?php echo self::icon_svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG. ?>
				<span class="raq-count<?php echo $count > 0 ? '' : ' raq-count--empty'; ?>"><?php echo (int) $count; ?></span>
			</button>
		<?php endif; ?>

		<div class="raq-overlay" hidden></div>

		<aside class="raq-drawer<?php echo $count > 0 ? '' : ' is-empty'; ?>" aria-hidden="true" aria-label="<?php esc_attr_e( 'Your quote list', 'request-a-quote-for-woocommerce' ); ?>">
			<header class="raq-drawer__head">
				<h2 class="raq-drawer__title"><?php esc_html_e( 'Your Quote', 'request-a-quote-for-woocommerce' ); ?></h2>
				<button type="button" class="raq-drawer__close" aria-label="<?php esc_attr_e( 'Close', 'request-a-quote-for-woocommerce' ); ?>">&times;</button>
			</header>

			<div class="raq-drawer__scroll">
				<div class="raq-drawer__body" data-raq-hydrate="1">
					<?php // Deliberately the empty state: hydrated by raq_refresh on load. See the note in render_footer(). ?>
					<p class="raq-drawer__empty"><?php esc_html_e( 'Your quote list is empty.', 'request-a-quote-for-woocommerce' ); ?></p>
				</div>
				<?php if ( $drawer_mode ) : ?>
					<div class="raq-drawer__formwrap">
						<?php echo RAQ_Form::form_html( 'drawer' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in method. ?>
					</div>
				<?php endif; ?>
			</div>

			<?php if ( ! $drawer_mode ) : ?>
				<footer class="raq-drawer__foot">
					<a href="<?php echo esc_url( self::quote_page_url() ); ?>" class="button raq-request-quote"><?php esc_html_e( 'Request a Quote', 'request-a-quote-for-woocommerce' ); ?></a>
				</footer>
			<?php endif; ?>
		</aside>
		<?php
	}

	/**
	 * A quote line's product image, sized to a fixed square box.
	 *
	 * WHY THE SIZE IS INLINE: quote lines (drawer and Quote Page summary) only
	 * ever arrive through the AJAX refresh, after the page has loaded. Page
	 * optimizers that "remove unused CSS" build their stylesheet from what the
	 * page holds at load, never see these classes, and drop their rules - the
	 * image then renders at its 300px attribute size and crushes the product
	 * name into a sliver. A style attribute travels with the markup, so a
	 * page optimizer does not strip it, and it out-ranks ordinary theme rules
	 * (a theme rule marked !important still wins). raq-frontend.css keeps
	 * only the cosmetics (border, radius, padding).
	 *
	 * @param WC_Product $product The line's product or variation.
	 * @param int        $px      Edge of the square box.
	 * @return string Image HTML from WC_Product::get_image() (attributes escaped by WordPress).
	 */
	public static function thumb_html( $product, $px ) {
		return $product->get_image(
			'woocommerce_thumbnail',
			array(
				'style' => sprintf(
					'display:block;box-sizing:border-box;width:%1$dpx;height:%1$dpx;max-width:none;object-fit:contain',
					absint( $px )
				),
			)
		);
	}

	/**
	 * The drawer body: the list of quote lines. Shared by the PHP render and
	 * the AJAX refresh. Every dynamic value is escaped here.
	 *
	 * The layout-critical declarations (the line's flex, thumbnail box, name
	 * column, qty row) are inline for the reason given on thumb_html().
	 *
	 * @return string
	 */
	public static function drawer_body_html() {
		$items = RAQ_Quote_List::get_display_items();

		if ( empty( $items ) ) {
			return '<p class="raq-drawer__empty">' . esc_html__( 'Your quote list is empty.', 'request-a-quote-for-woocommerce' ) . '</p>';
		}

		$rows = '';
		foreach ( $items as $item ) {
			$name = $item['permalink']
				? sprintf( '<a href="%s">%s</a>', esc_url( $item['permalink'] ), esc_html( $item['name'] ) )
				: esc_html( $item['name'] );

			$meta = '';
			if ( ! empty( $item['variation'] ) ) {
				$bits = array();
				foreach ( $item['variation'] as $attr => $value ) {
					if ( '' === (string) $value ) {
						continue;
					}
					$label = wc_attribute_label( str_replace( 'attribute_', '', $attr ) );
					$bits[] = esc_html( $label . ': ' . rawurldecode( $value ) );
				}
				if ( $bits ) {
					$meta = '<span class="raq-line__meta">' . implode( ', ', $bits ) . '</span>';
				}
			}

			// Qty input only when the quantity selector is enabled (unified with
			// the product page + summary). When off, quantity is always 1.
			if ( RAQ_Settings::get( 'qty_selector', true ) ) {
				$qty_ctrl = sprintf(
					'<label class="screen-reader-text">%1$s</label><input type="number" class="raq-qty" min="1" step="1" value="%2$d" inputmode="numeric">',
					esc_html__( 'Quantity', 'request-a-quote-for-woocommerce' ),
					(int) $item['qty']
				);
			} else {
				$qty_ctrl = '';
			}

			$rows .= sprintf(
				'<div class="raq-line" data-key="%1$s" style="display:flex;gap:12px">
					<div class="raq-line__thumb" style="%8$s">%2$s</div>
					<div class="raq-line__info" style="flex:1 1 0%%;min-width:0">
						<span class="raq-line__name" style="display:block;overflow-wrap:anywhere">%3$s</span>
						%4$s
						<div class="raq-line__qty" style="display:flex;align-items:center;gap:10px">
							%5$s
							<button type="button" class="raq-remove" aria-label="%6$s">%7$s</button>
						</div>
					</div>
				</div>',
				esc_attr( $item['key'] ),
				self::thumb_html( $item['product'], self::DRAWER_THUMB_PX ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_product get_image is safe HTML.
				$name,
				$meta,
				$qty_ctrl, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
				esc_attr__( 'Remove', 'request-a-quote-for-woocommerce' ),
				esc_html__( 'Remove', 'request-a-quote-for-woocommerce' ),
				esc_attr( sprintf( 'flex:0 0 %1$dpx;width:%1$dpx', self::DRAWER_THUMB_PX ) )
			);
		}

		return '<div class="raq-lines">' . $rows . '</div>';
	}
}
