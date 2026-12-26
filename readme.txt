=== Affibloom ===
Contributors: deferstudio, rupash
Tags: affiliate, amazon, product box, comparison table, affiliate links
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An affiliate product library: product boxes, buttons, grids, lists and comparison tables, with link checks and click counts.

== Description ==

Affibloom keeps your affiliate products in one library and draws them in your posts.

* **Products:** add a link from any merchant, several at once, or search Amazon. Give each product buttons, a picture, a badge, a description, features, a rating and your own custom fields.
* **Displays:** a product box in eight themes, a button, an image, a text link, a field's value, a group as a grid, list or gallery, and comparison tables. Place them with the Product box block, the `[affibloom]` shortcode, the classic editor's button or the Elementor widget.
* **Link health:** a daily check of every link; broken and out-of-stock alerts on the Dashboard.
* **Clicks:** counted on your own site, per product, post and button, without personal data; optional Google Analytics events.
* **Where used:** a link index of every post that uses a product, and the opportunities to monetize links you already have.
* **Amazon:** your tracking ID in every Amazon link, automatic products for Amazon links in your content, and product data, prices and stock through the Amazon Creators API (credentials from your Associates account).
* **Cloaked links** on your own domain, groups, URL variants, saved Dashboard views and a Ctrl+Shift+L product search.
* **AI agents:** 106 abilities let an AI assistant manage Affibloom through any MCP connector that supports the WordPress Abilities API, within the permissions of the user it signs in as.

No account is needed. Affibloom itself has no cloud: nothing is sent to its author, and the services below are only the ones you ask for.

== External services ==

Affibloom talks to a service only after you have set it up, and only for what that feature needs. Affibloom itself has
no cloud service: nothing is ever sent to the plugin's author.

**1. Amazon Product Advertising API (Creators API)** — by Amazon.com, Inc.

What it does: fetches Amazon product data — the title, picture, price, Prime status, availability — and Amazon search
results, so that an Amazon product in your library can be created and kept up to date.

When it is used: only after you have entered Associates API credentials under Settings → Amazon; with no credentials,
no request is ever made. With them: when you save or test the credentials, add or refresh an Amazon product, run a
bulk Amazon sync or search Amazon (on Affibloom's screens, over WP-CLI or through an AI assistant), and in the
background for the price refresh, the daily link check and the automatic products for Amazon links in your content.

Where it sends: `creatorsapi.amazon` (`/catalog/v1/getItems`, `/catalog/v1/searchItems`), and for the sign-in that
gets an access token, the address that matches the Version of your credentials: `api.amazon.com` (3.1),
`api.amazon.co.uk` (3.2), `api.amazon.co.jp` (3.3), `creatorsapi.auth.us-east-1.amazoncognito.com` (2.1),
`creatorsapi.auth.eu-south-2.amazoncognito.com` (2.2) or `creatorsapi.auth.us-west-2.amazoncognito.com` (2.3).

What it sends: the product's ASIN or your search words, the store's country and your Amazon tracking ID, signed with
the Associates API credentials you entered; the sign-in request sends those credentials. No data about your readers
is sent.

Terms of service: https://affiliate-program.amazon.com/help/operating/agreement
Terms of service (API licence): https://webservices.amazon.com/paapi5/documentation/license-agreement.html
Privacy policy: https://www.amazon.com/gp/help/customer/display.html?nodeId=468496

**2. Google Analytics (gtag.js)** — by Google LLC.

What it does: records a Google Analytics event when a reader clicks one of your affiliate links, so you can see those
clicks in your own Analytics property.

When it is used: only when you enter a Measurement ID and switch on Click Tracking under Settings → General → Google
Analytics, and then only for a visitor who has accepted statistics cookies. Affibloom reads that answer from the WP
Consent API plugin and a cookie banner that supports it. With no Measurement ID, no such banner, no answer yet or a
refusal, Affibloom loads nothing from Google and sends nothing.

Where it sends: `www.googletagmanager.com`, from which the page loads Google's gtag.js; gtag.js then reports to
Google Analytics.

What it sends: the click event with the product's name and the link's place on the page. Beyond that, gtag.js sends
whatever Google Analytics itself collects from a visitor's browser, under your own Analytics property and your own
agreement with Google.

Terms of service: https://marketingplatform.google.com/about/analytics/terms/us/
Privacy policy: https://policies.google.com/privacy

**3. The merchant and network sites you link to** — by the merchants and affiliate networks you chose yourself.

What it does: requests your own links, to read where they lead and what their page is called when you add them, and
to check that they still answer, for the link-health alerts on the Dashboard. Amazon's short links (`amzn.to`,
`amzn.com`, `amzlink.to`) and Geniuslink links (`geni.us`) are followed to what they lead to. Amazon's store pages
are never requested.

When it is used: when you add or save a product or preview one, when Affibloom adds products for Amazon short links
found in your content, when the `geni.us` clean-up runs (after you switch off "Keep Geni.us Formatting"), and on the
daily link check.

Where it sends: the addresses you stored or typed yourself, and the addresses they redirect to — for example
`amzn.to`, `geni.us`, `awin1.com`, `anrdoezrs.net` or an advertiser's own site.

What it sends: an ordinary request for that address, with nothing about your readers. Reading a page sends the browser
user agent of the person saving (a generic browser one in the background); the link check sends WordPress's usual
user agent, which includes your site's address.

Terms of service and privacy policy: each of these is a site you chose and whose affiliate programme you joined, so
its own terms and privacy policy apply; Affibloom adds no service of its own. For Amazon, the two links under 1
above apply.

= Links Affibloom writes into your pages =

These are not requests Affibloom makes. They are addresses it puts into your pages' HTML, which a reader's browser
visits only if the reader clicks them:

* **Amazon store links.** Affibloom builds a link as `https://` + the store + `/dp/` + the product's ASIN when you
  enter a bare ASIN, when an Amazon search result or product has no page address of its own, when it adds a product for
  an Amazon link found in your content, and when it reads Amazon's SiteStripe code. A box's reviews value links to
  `/product-reviews/` + the ASIN on the product's own store. Your tracking ID is added to Amazon links as your
  Associates account requires. The stores are `www.amazon.com`, `www.amazon.com.au`, `www.amazon.com.br`,
  `www.amazon.ca`, `www.amazon.cn`, `www.amazon.fr`, `www.amazon.de`, `www.amazon.in`, `www.amazon.it`,
  `www.amazon.co.jp`, `www.amazon.com.mx`, `www.amazon.nl`, `www.amazon.se`, `www.amazon.sg`, `www.amazon.es`,
  `www.amazon.com.tr`, `www.amazon.ae` and `www.amazon.co.uk`.
* **Product pictures.** A picture kept as an address, such as the one Amazon's API gives for a product, is loaded by
  the reader's browser (and yours, on Affibloom's screens and in Amazon search results) from the server at that
  address. For Amazon, the terms and privacy policy under 1 above apply.
* **Affiliate network links.** Your cloaked links can pass a visitor's `sid` on to the network as that network's own
  sub-ID parameter (for example `clickref` for Awin, `sid` for CJ). Affibloom only rewrites that parameter inside the
  destination you stored; it does not add any destination of its own. The networks and their parameter names are a
  fixed list inside the plugin (`resources/networks.php`), not fetched from anywhere.
* **Help links on Affibloom's own screens** go to `affiliate-program.amazon.com` (where Amazon API credentials come
  from) and `wordpress.org` (how to back up a site), and are visited only if you click them.

== Installation ==

1. Upload the plugin through Plugins → Add New → Upload Plugin, or copy the `affibloom` folder into `wp-content/plugins`.
2. Activate it. The setup wizard opens on the first Affibloom page: pick a theme, your colours, your Amazon tracking ID and your Google Analytics ID.
3. Add your first product with **Add New Link** on the Dashboard, then place it in a post with the Product box block.

== Source code ==

Every compressed file in this plugin ships with the human-readable source it was built from, in the same download.
Only the two bundles under `build/` are built; every other script and stylesheet in `assets/` and `templates/` is
plain, unminified source that is loaded as it is.

The same source, with the `blocks/` modules and the build configuration, is in this plugin's public repository,
which you can clone and build with the commands at the end of this section:
https://github.com/Rupashdas/Affibloom

Built file -> its source:

* `build/product-box/index.js` <- `blocks/product-box/index.js`, with the modules it imports: `edit.js`,
  `customize.js`, `schema.js`, `shortcode-box.js`, `icon-text.js`, `flower.js`, `modal-loader.js` and
  `preview-queue.js` (all in `blocks/product-box/`).
* `build/product-box/index.css` and `build/product-box/index-rtl.css` <- `blocks/product-box/editor.css`.
* `build/product-box/block.json` <- `blocks/product-box/block.json`.
* `build/product-box/index.asset.php` <- generated by the build from the imports above (the script's dependencies
  and version); it holds no source of its own.
* `build/elementor.js` <- `assets/editor/elementor.js`, with `blocks/product-box/preview-queue.js` and
  `blocks/product-box/modal-loader.js`, which it imports.
* `build/elementor.asset.php` <- generated by the build, as `index.asset.php` above.

The build is [@wordpress/scripts](https://www.npmjs.com/package/@wordpress/scripts) (webpack), configured in this
plugin's `webpack.config.js` and `package.json`. To rebuild `build/` from the sources above, in the plugin's own
folder:

`npm install`
`npm run build`

`npm run build` runs `wp-scripts build --webpack-src-dir=blocks --output-path=build`, which rebuilds both bundles.
`npm install` uses the `devDependencies` in `package.json`; no other tool is needed.

== Frequently Asked Questions ==

= Does it need Amazon API credentials? =

No. Amazon links, your tracking ID, boxes, clicks and the link index work without them. Prices, the Prime badge, image refresh, Amazon search and stock alerts need the Amazon Creators API.

= What happens to my data when I delete the plugin? =

Nothing is deleted unless you switch on Settings → General → Uninstall → "Delete all Affibloom data when the plugin is deleted". Export your products from the Dashboard first.

= Can AI agents manage Affibloom? =

Yes. Affibloom registers 106 abilities (39 that read, 67 that change) with the WordPress Abilities API, so any AI assistant connected through an MCP connector that supports that API can read and change your products, groups, fields, tables, settings and links. An assistant signs in as one of your users and can do only what that user is allowed to do; the Settings → General → Permissions setting applies to it as it does to people. Affibloom adds no external service and no switch of its own, and sends nothing anywhere new. Changes that delete or replace something need an explicit confirmation from the agent: for a change that cannot be undone, the agent must name what will change, say it cannot be undone and wait for your answer, because your request alone is not agreement (a clear request is enough for a change that can be undone, such as moving a product to the trash). The agent sends that confirmation itself, so it is not proof that you approved; for a guaranteed check, use your connector's approval step or your AI app's tool permissions. Every agent call that reaches Affibloom (run, refused or failed) is written to the AI Agents log.

If your permalinks are set to Plain, give your AI client the connector's `?rest_route=` address, because `/wp-json/` addresses do not work there. For example, use `https://your-site/?rest_route=/mcp/mcp-adapter-default-server` for the MCP Adapter, or `https://your-site/?rest_route=/easy-mcp-ai/v1/mcp` for Easy MCP AI.

== Screenshots ==

1. The Dashboard: every affiliate product, where it is used, how it is doing, and the links that need attention.
2. A product's page: its links and buttons, its picture, badge, price and fields, with the box drawn beside the form as you edit it.
3. Settings → Display: the theme, spacing, elements and colours of the box, with the live preview beside them.
4. The Affibloom block in the editor: pick a display, and customise it from the block's own panel.
5. What the reader sees: the product box in a post, with its badge, price, description and buttons.

== Changelog ==

= 1.1.3 =
* Fixed: on WordPress 7.2, some icons on Affibloom's admin screens were drawn incomplete.

= 1.1.2 =
* Affibloom no longer hides other plugins' notices on its own screens.
* Affibloom no longer limits how many revisions WordPress keeps of your posts and pages.
* The "Font Awesome JS Render SVG" setting is removed, and the line it printed on every page with it.
* The Prime logo picture is replaced by a text "Prime" badge.
* The preview on Settings → Display shows new, invented sample products with their own pictures.
* DB Status checks and repairs the tables only when you press "Check and repair tables"; opening the page changes nothing.
* CSV export: the browser now makes the file from the answer of the export's REST request (JSON, not a CSV body), and a value that holds a semicolon is quoted.
* The "product links look broken" notice on the WordPress Dashboard can be dismissed until the number changes.
* The Elementor widget no longer outputs script tags: what your shortcodes print is filtered to safe HTML.
* A box that cannot draw, or a link index that cannot be updated, is now written to Affibloom's Link Database log (with "Enable Logs" on) instead of the PHP debug log.

= 1.1.1 =
* Google Analytics now waits for the visitor's consent: Google's script loads only after a visitor accepts statistics cookies in a cookie banner that supports the WP Consent API. **If you use Affibloom's Google Analytics setting, install the WP Consent API plugin and such a banner**; without them nothing is loaded from Google. Affibloom's own click counts are not affected.
* The Custom CSS setting is gone. CSS saved there is moved, once, to the end of your theme's Additional CSS (Appearance → Customize → Additional CSS), so your boxes look the same.
* Log files are now plain text, with a name nobody can guess, and Affibloom no longer writes any PHP file. Logs from earlier versions are deleted.
* Addresses that Affibloom writes into your posts are escaped before they are set, and the short code that carries a drawn box past WordPress's text formatting can no longer print text typed into a post.
* The Dashboard remembers your products-per-page choice only through a request that carries a nonce, no longer from the page's address.
* Requires at least is now 7.1.

= 1.1.0 =
* AI agents: AI assistants can now use Affibloom through any MCP connector that supports the WordPress Abilities API, such as the MCP Adapter or Easy MCP AI. 106 abilities (39 that read, 67 that change) cover products, groups, fields, comparison tables, displays, settings, links, Amazon, opportunities, migration and the system tools. Each one checks the permissions of the user the assistant signs in as, and every call is written to the AI Agents log.
* The flower in the admin menu is now shown in Affibloom's green (a lighter green on dark menus) instead of the admin colour scheme's colour.
* Fixed: since 1.0.13, links in product boxes had lost their address, boxes had lost their buttons, List displays stopped with an error, and comparison table cells were empty. All four are back.
* A URL variant's key can no longer take an address WordPress already answers at: a feed, `wp-json`, a file such as `robots.txt`, a page or post of any status, a post type's archive, or one of WordPress's reserved words. A key saved earlier that now clashes is refused the next time that product's variants are saved, and the message names it.
* The Fields screen refuses to delete a field that a comparison table shows, and names the tables, instead of quietly dropping that column.
* Automatic products for detected links: a link that keeps failing no longer holds back newer ones. It is tried again after a pause that grows to at most a week, every link gets its turn, and two runs can no longer hold the same lock at once.
* For AI agents, a change that cannot be undone now needs your answer, not just your request: the agent must name what will change, say it cannot be undone and wait. A change that can be undone, such as moving a product to the trash, only needs a clear request. The agent sends that confirmation itself, so for a guaranteed check use your connector's approval step or your AI app's tool permissions.
* `confirm` and `dry_run` are read the way WordPress 7.2 reads true and false (`true`, `false`, `1`, `0`, as text or numbers) on every supported WordPress version. Anything else is refused.
* Every query added for this release is one prepared statement, as in 1.0.13, and every exception is built before it is thrown. The results are unchanged.

= 1.0.13 =
* Every database query in the link-opportunity screens is now one prepared statement: the table and column names go through `%i`, and the search, filters and sort through placeholders, so no value is ever written into SQL.
* Admin screens read their view parameters (page, tab, sort, search) through one helper that checks the user's capability, then validates and sanitises each value where it is read.
* The `?reseteducation` link and the Opportunities "Edit in post" link now carry a nonce, and the cloaked-link redirect validates every query key it passes on.
* Which plugins are active, and which have updates, is read from WordPress's own option and transient instead of loading core files directly; cron jobs and the plugin folder are found with `wp_get_ready_cron_jobs()` and `plugin_dir_path()`.
* URL parsing uses `wp_parse_url()`, tag stripping uses `wp_strip_all_tags()`, and the log folder uses `wp_mkdir_p()` and `wp_delete_file()`, in place of the plain PHP functions.
* CSV exports are written without a stream handle; the rows are quoted exactly as before.
* Readme: "Source code" now names every built file and the source it is built from, and "External services" gives each service its own terms-of-service and privacy-policy lines and documents the links Affibloom writes into your pages.
* The minimum WordPress version in the plugin header now says 7.1.4, which is what Affibloom has always needed to start; "Source code" also links the public repository the sources are kept in.
* Every exception is now built before it is thrown, so no value reaches `throw` unescaped, and "Tested up to" says WordPress 7.2.
* Each prepared query now hands its values to `$wpdb->prepare()` in one list, so every placeholder can be counted against its value. The queries themselves are unchanged.
* Smart CSS Loading now also judges archives, searches and the blog home by the posts they list, instead of always loading the box stylesheets there. A box drawn from a widget or a theme template still brings its own stylesheet with it, as before.
* The Copy to Clipboard and advanced-layout scripts are loaded with `defer`, so they no longer block the page while it is parsed.
* Saving a post no longer fails when the link index cannot be written: the save finishes and the reason goes to the debug log. Rebuilding the index from WP-CLI still reports the failure.
* Every variable a template sets now carries the plugin prefix, so Plugin Check reports nothing for Affibloom. The templates behave exactly as before; only the names changed.
* The Fields REST route takes `omit` where it took `exclude`. These are library fields filtered in memory, never a post query, and the old name said otherwise.

= 1.0.12 =
* The extension API reads and sets the dismissals of the bulk Amazon sync banner and the SiteStripe notice, so a migration plugin can keep closed what editors closed before.

= 1.0.11 =
* The link index's background rebuild picks up again on an administrator's next page load when the request running one of its batches stopped, instead of waiting for the daily pass.

= 1.0.10 =
* Link Opportunities matches a product whose link is a redirect (such as an affiliate network's short link) by the site the link ends at. An Amazon product that the Amazon API will not give, but whose page still answers, is no longer reported as a broken link.

= 1.0.9 =
* "Update Amazon pricing daily" refreshes Amazon data on MariaDB databases too: its list of due products used a query MariaDB refuses, so on those hosts no product was ever refreshed and Amazon prices did not show.

= 1.0.8 =
* The product page gives the live preview the wider column. A cloaked link's redirect keeps the destination's own query as written when a reader arrives with a query string, and encodes the reader's values.

= 1.0.7 =
* A product imported through the extension API from a bare ASIN gets the site's tracking ID, as a link added by hand does. The setup wizard no longer opens by itself after a migration plugin that declined it is deactivated. LiteSpeed Cache no longer keeps a cloaked link's redirect, so a changed destination applies at once.

= 1.0.6 =
* Comparison tables are counted where they are used: a table's Locations, and each of its products' Locations, include the places that show the table (rebuild the link index once to count the tables already in your posts). Setting a product's address through the extension API keeps its dates, so the Dashboard keeps its order. Extensions can import a product's 30-day click figure.

= 1.0.5 =
* The CPU check no longer logs a PHP warning on hosts whose open_basedir leaves out /proc. Extensions can find the product that has a given link (`product_with_link()`), so a migration takes over a product Auto-Detect made from a post's link instead of adding a second one.

= 1.0.4 =
* The first review round from the WordPress.org plugin team: the box's head CSS and the Font Awesome setting are added through WordPress's own enqueue functions, the schema JSON leaves nothing unescaped, the menu sits in the band plugins share instead of beside Pages, and the readme names each external service's addresses and the directory account.

= 1.0.3 =
* Ready for the WordPress.org directory: the external services are named, the block's source ships beside its build, and what Plugin Check found is fixed. The product page's url fields ask for an address, a custom field's switches say what they do, and the admin menu carries Affibloom's flower.

= 1.0.2 =
* The editor's panel gives each setting the control it deserves (Theme, Title tag, Columns, Button type and Bullet are dropdowns, Limit takes a number, Compact is a toggle); the box preview has room for its badge; the Quick Detail is wider; the Dashboard's Filters panel stays on screen on a phone.

= 1.0.1 =
* The editor's Quick Detail saves again where WordPress isolates the editor's page, its preview is the wider half and its title and image follow the form; the block is called Affibloom; fields you cannot edit look it.

= 1.0.0 =
* First stable release: rc.2 as tested on the live site's copy, with the Locations tab's post links large enough to tap.

= 1.0.0-rc.2 =
* Second release candidate: the build for the live cutover. Settings that only worked through a third-party cloud service, or that nothing read, are removed with their stored values; the extension API that migration plugins use.

= 1.0.0-rc.1 =
* First release candidate.
