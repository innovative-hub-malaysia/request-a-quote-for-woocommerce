# Request a Quote for WooCommerce

Turn a WooCommerce store into a B2B request-a-quote catalogue - non-destructively.
Keep WooCommerce for products; replace the buy/checkout layer with an Add-to-Quote
flow; give sales a backend to manage and measure quotes.

**An Innovative Hub product** - built to be reusable across clients.
Website: https://www.innovativehub.com.my/

---

## What it does

- **Master Switch** - one toggle converts the store from selling to quoting. It
  disables prices, cart, checkout, payment, shipping, tax, coupons and the
  WooCommerce Analytics/Marketing menus **at runtime via hooks** - it never
  rewrites WooCommerce settings. Turn it off (or deactivate the plugin) and the
  store returns exactly as it was.
- **Add to Quote** - loop + single-product buttons (simple and variable
  products), a header quote icon with a count badge, and a slide-out mini-cart
  drawer.
- **Quote Page** - the `[raq_quote_form]` shortcode renders the quote summary +
  a configurable request form (name, company, email, phone with country code,
  country, message, custom fields), optional file attachments, honeypot and
  optional reCAPTCHA v3.
- **Own data** - quotes are stored in a dedicated `raq_quote` custom post type
  (not WooCommerce orders), with an auto reference (e.g. `RAQ-0001`).
- **Emails** - customer confirmation + sales notification, registered inside
  **WooCommerce > Settings > Emails** and fully customisable there.
- **Backend management** - quote list with status badges, quick status changes,
  a detail view (line items, customer, attachment download, internal notes),
  the New -> Quoted -> Won/Lost workflow with a history log, and CSV export.
- **Analytics + GA4** - an in-backend dashboard (status funnel, quotes over
  time, top products, by category) and a GA4 `generate_lead` event on submit
  (via an existing GTM dataLayer, or a configured Measurement ID).

## Requirements

- WordPress 5.8+
- WooCommerce 6.0+
- PHP 7.4+

## Install

1. Copy the `request-a-quote-for-woocommerce` folder to `wp-content/plugins/`
   (or upload the zip from the latest GitHub Release via Plugins > Add New > Upload).
2. Activate it (WooCommerce must be active first).
3. Go to **Quotes > Settings**.

## Updates

Installed sites update themselves from this repository's GitHub Releases
(bundled `lib/plugin-update-checker`): the Plugins screen shows the update and
auto-updates are on by default. Switch them off per site under Quotes > Settings >
Advanced > Updates, or force it with `RAQ_DISABLE_AUTO_UPDATE` (`true` = off,
`false` = forced on) in `wp-config.php`, which overrides the setting. Sites on 1.0.4 or earlier need one manual
upload of a newer version first.

To ship a version: bump `Version:` + `RAQ_VERSION` + `Stable tag` (all three
must match), add the changelog entry to `readme.txt`, commit, then
`bin/build-release.sh --publish` - it builds the zip with the plugin slug as
the top folder, tags `vX.Y.Z` and creates the Release with the zip attached.
Every site picks it up within ~12 hours. Before publishing, run the regression tests on a
local site: `tests/local-wp-setup.sh <dir>`, serve it with `php -S` as the script prints, then
`tests/cache-nonce-test.sh` and `node tests/cache-nonce-browser.mjs` (each header says what it
does and does not prove). `tests/` is export-ignored and never ships.

## Quick start

1. Create a page (e.g. "Request a Quote") containing the shortcode
   `[raq_quote_form]`.
2. **Quotes > Settings > General**: turn on the **Master Switch**, choose that
   page as the **Quote Page**, set the button label, pick page-vs-drawer submit.
3. **Fields / Advanced**: adjust the form fields, attachments, quote numbering.
4. **Anti-spam**: (optional) add reCAPTCHA v3 keys.
5. **Analytics**: enable GA4 and, if the site has no GTM, set a Measurement ID.
6. Add the header button with the `[raq_quote_button]` shortcode (or use the
   built-in floating button). Configure the two emails under
   **WooCommerce > Settings > Emails**.

## Deploying to a new client (reuse)

Nothing is hardcoded - every client-specific value lives in Settings. To reuse:

1. Install + activate on the client site.
2. Set the Quote Page, button label, fields, and email recipients for that
   client.
3. Add the header button to their theme (shortcode or menu).
4. Set their GA4 / GTM.

No code changes are needed per client.

## Shortcodes

| Shortcode            | Purpose                                             |
| -------------------- | --------------------------------------------------- |
| `[raq_quote_form]`   | The quote summary + request form (the Quote Page).  |
| `[raq_quote_button]` | The header quote icon + live count badge.           |

## Developer hooks

| Hook                         | Type   | Fires / filters                                  |
| ---------------------------- | ------ | ------------------------------------------------ |
| `raq_quote_created`          | action | after a quote is saved (`$quote_id`, `$customer`)|
| `raq_quote_status_changed`   | action | on status change (`$quote_id`, `$from`, `$to`)   |
| `raq_dial_codes`             | filter | the phone country-code list                      |
| `raq_version_changed`        | action | once after a version change (`$from`, `$to`, `$purged`) - hook a host/CDN purge |

## Uninstall

By default your quotes and settings are **kept** on delete. To purge everything,
tick **Quotes > Settings > Advanced > On uninstall** before deleting the plugin.

## Attachments (deploy note)

Uploads are stored in `wp-content/uploads/raq-quotes/` with a deny `.htaccess`
(Apache) and are only downloadable through an authenticated admin endpoint. On
**nginx**, add a location rule denying direct access to that directory.

---

(c) Innovative Hub - https://www.innovativehub.com.my/

## Known issues

- **FIXED in 1.3.4: on sites that delay JavaScript until the first interaction, the Quote Page showed
  "Your quote list is empty" and the count was stale until the visitor moved the mouse, tapped or scrolled
  (all earlier versions).** WP Rocket's "Delay JavaScript execution" held back `raq-frontend.js` and jQuery
  (found 2026-12-18 while installing 1.3.3), so `hydrate()` never ran at load. 1.3.4 keeps them out of the
  delay with no site setting: `RAQ_Frontend::delay_js_exclusions()` on `rocket_delay_js_exclusions` (WP Rocket
  3.9+, registered only when `WP_ROCKET_VERSION` is defined, and only on pages where `raq-frontend` was enqueued,
  which is every front-end page while the Master Switch is on, so in practice sitewide)
  adds `raq-frontend-js` (the tag id, which WP Rocket's minify keeps; it also covers the `-extra` raqData block),
  the script path, `jquery-core-js`, `jquery-migrate-js` and a jQuery path regex that only matches a `src` ending in
  `jquery[-migrate][-x.y.z][.slim][.min].js` (so `jquery.json.min.js`, `jquery.jscrollpane.min.js` or an inline script
  naming the file stay delayed). WP Rocket matches each entry as
  a case-insensitive regex against the whole `<script>` tag and escapes `+` first, so the patterns use no `+`.
  LiteSpeed Cache's Delayed mode: the same scripts are excluded (checked against LiteSpeed's source, not yet on a
  live LiteSpeed site), as plain substrings, its format, only when `LSCWP_V` is defined:
  `RAQ_Frontend::litespeed_js_exclusions()` on `litespeed_optm_js_defer_exc` adds them only in "Load JS Deferred:
  Delayed" mode (`apply_filters( 'litespeed_conf', 'optm-js_defer' )` is 2; plain Deferred needs nothing and would
  only make jQuery render-blocking), and `litespeed_guest_js_exclusions()` on the guest-mode `litespeed_optm_gm_js_exc`
  (always delayed). The jQuery entries carry their boundary (`/jquery.min.js?` and `/jquery.min.js$`, LiteSpeed's
  end-of-URL marker, and the same for Migrate and the unminified copies). The jQuery id patterns end at the quote (`jquery-core-js["']`), so another plugin's
  `jquery-core-js-after` block keeps its own timing.
  reCAPTCHA and gtag.js stay delayed on purpose: WP Rocket's delay runtime attaches click listeners and replays an
  early click only after its delayed scripts ran, so they are loaded before RAQ needs them, and a first click adds
  one item, not two (checked in a local emulation of WP Rocket 3.24 with its runtime 2.0.5). Trade-off: jQuery
  (about 37 KB compressed with Migrate) now loads at page load sitewide (every front-end page while the Master
  Switch is on), as in WP Rocket's own safe mode. The upgrade purge covers the six cache plugins `RAQ_Upgrade`
  knows; a host or CDN edge cache (such as Cloudflare APO) may still need its own purge.
  Not covered: other optimizers' delay features (Perfmatters, FlyingPress, SiteGround Optimizer and the like) still
  need RAQ's script and jQuery excluded by hand.
- **FIXED in 1.3.3: on sites running a "remove unused CSS" optimizer, the drawer image rendered at
  300px and crushed the product name (all earlier versions).** Since 1.0.3 the drawer lines and
  the Quote Page rows arrive only through `raq_refresh`, after load. An optimizer that builds a per-page
  stylesheet from what the page holds at load (found with WP Rocket's Remove Unused CSS, 2026-12-18) never sees
  `.raq-line__thumb`, `.raq-line__info`, `.raq-sum__thumb` and the rest, so it drops their rules: the image
  fell back to its `width="300"` attribute and the name column shrank to its longest word. It kept
  `.raq-line` itself (probably because the JS names that class), so the bug looked like a theme conflict. 1.3.3 writes the layout-critical
  declarations on the markup (`RAQ_Frontend::thumb_html()`, `drawer_body_html()`, `RAQ_Form::summary_items_html()`):
  the line's `display: flex; gap: 12px`, a fixed square image box, `flex: 1 1 0%; min-width: 0` on the name column,
  `overflow-wrap: anywhere` on the name, the qty row's flex, and middle-aligned summary cells with the name's left
  padding. Inline declarations beat ordinary theme rules, not a theme rule marked `!important`. `raq-frontend.css`
  keeps only cosmetics for these classes. `get_display_items()` still returns `thumb` (unused by the plugin since
  1.3.3, kept for back-compat). **Rule for new AJAX-rendered markup:**
  anything that breaks the layout when missing goes inline; a stylesheet rule for it may silently not exist.
  On WP Rocket sites (3.11+) `RAQ_Frontend::rucss_safelist()` also adds `(.*).raq-drawer(.*)`, `(.*).raq-line(.*)`,
  `(.*).raq-qty(.*)`, `(.*).raq-remove(.*)`, `(.*).raq-sum(.*)` and `(.*).raq-quote-page(.*)` through the
  `rocket_rucss_safelist` filter, so the cosmetics survive too. Registered only when `WP_ROCKET_VERSION` is defined.
  It reaches a page only when that page's used CSS is regenerated (WP Rocket's "Clear Used CSS"): WP Rocket's
  page-cache clean, which `RAQ_Upgrade` calls, does not touch used CSS.
- **FIXED in 1.3.2: on full-page-cached sites, quoting died about a day after each cache rebuild
  (every version up to 1.3.1).** `raqData.nonce` is printed into the page, so WP Rocket / LiteSpeed Cache
  froze it with the HTML and served it for days (a 7-day TTL on the site where it was found), while a WordPress
  nonce lives 12-24 h. Every AJAX call (refresh, add, submit) then returned 403 "Your session expired".
  Found 2026-12-16 on a live LiteSpeed Cache site: four cached pages, four dead nonces, 403 on each;
  the one uncached page's nonce got 200. 1.3.2: `raq_refresh` is a nonce-free read that returns a fresh nonce,
  `hydrate()` calls it on load and every write waits for it; every response carries a fresh nonce;
  a 403 tagged `raq_bad_nonce` gets one refresh + one retry. The writes (add, update, remove, submit)
  keep their nonce check. The no-JS `admin-post.php` fallback still carries a printed
  `raq_form_nonce` and still fails on a stale cached page, but a no-JS visitor cannot fill the list
  anyway (adding needs JS). Also from 1.3.2: `RAQ_Upgrade` purges the known page caches once per
  upgrade, on the first web request (not under WP-CLI, where LiteSpeed's header purge would be
  lost); the result is stored in the `raq_last_cache_purge` option. Guards against a purge on every
  request: it acts only when RAQ_VERSION is higher than the stored version (old and new code serving
  side by side cannot flip it), skips when the log already says this version, and never purges twice
  within 10 minutes. The activator records the version only on a fresh install. Regression tests:
  `tests/cache-nonce-test.sh` and `tests/cache-nonce-browser.mjs` (see their headers).
- **FIXED in 1.3.1: archive "Add to Quote" buttons did nothing (present 1.0.5 - 1.3.0).**
  `render_loop_quote_button()` printed `data-product-id` while `readContext()` read `data-product_id`,
  so list-page buttons resolved to product id 0 and `sendAdd()` returned silently. 1.3.1 prints
  `data-product_id` and `readContext()` reads both spellings (`product_id` then `productId`) so any
  cached old markup still works. Verify on a category/shop grid, not just the single-product page.
