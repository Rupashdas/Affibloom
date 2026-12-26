# Changelog

All notable changes to this plugin are recorded here. Versions follow semantic versioning.

## [Unreleased]

## [1.1.3] - 2026-12-27

### Fixed

- On WordPress 7.2, some icons on Affibloom's admin screens were drawn incomplete.

## [1.1.2] - 2026-12-23

WordPress.org review fixes.

### Removed

- Affibloom no longer hides other plugins' notices on its screens.
- The limit of eight revisions for posts, pages and scanned post types; WordPress's own setting applies.
- The "Font Awesome JS Render SVG" setting and its `window.FontAwesomeConfig` line.
- The Prime logo picture; the box draws a text "Prime" badge.

### Changed

- The Display preview's samples are invented products with our own SVG pictures.
- DB Status checks and repairs the tables only from its "Check and repair tables" button.
- CSV export routes answer JSON (`filename`, `csv`) and the browser makes the file; a cell holding `;` is quoted.
- The broken-links notice on the WordPress Dashboard can be dismissed (`POST /notices/broken-links/dismiss`).
- The Elementor widget filters what it prints, so it no longer outputs `<script>` tags. Frames, form fields and
  responsive pictures from shortcodes are kept.
- A box that cannot draw and a failed link index write go to Affibloom's Link Database log (with "Enable Logs" on)
  instead of PHP's debug log.

## [1.1.1] - 2026-12-19

WordPress.org's review of 1.0.13.

### Privacy

Google's gtag.js is loaded by Affibloom's own `assets/front/analytics.js`, and only once the visitor has accepted
statistics cookies, as the site's banner tells the WP Consent API. With no consent tool, no answer or a refusal, nothing
is asked of Google. A consent withdrawn later sets Google's `ga-disable-<ID>` switch.

### Removed

The Custom CSS setting. Schema step 15 moves a stored value to the end of the active theme's Additional CSS. The
extension API's `save_settings()` returns a key the tab does not have, such as `custom_css`, among the refused ones.

### Security

- Logs are plain `.log` files with a `wp_hash()` in the name; no PHP file is written, and the old ones are deleted.
- `the_content` filters pass the addresses they set through `esc_url_raw()`, and the internal `affibloom_box_html`
  shortcode prints only a box drawn in the same request, never the text it encloses.
- The Dashboard's `per_page` in the address only shows a size; the REST routes, which check the nonce, remember it.

### Requirements

WordPress 7.1 (was written as 7.1.4; the directory takes a major version).

## [1.1.0] - 2026-12-19

### AI agents

AI assistants can now use Affibloom through any MCP connector that supports the WordPress Abilities API, such as the
MCP Adapter or Easy MCP AI. Affibloom registers 106 abilities: 39 that read and 67 that change products, groups,
fields, comparison tables, displays, settings, links, Amazon data, opportunities, migration data and the system tools.
Each ability checks the permissions of the user the assistant signs in as, has its own input and output schema, and
writes every call (run, refused or failed) to the AI Agents log. Affibloom adds no external service and no switch of
its own; the connector decides who may connect.

A change that cannot be undone needs the user's answer, not just their request: the agent must name what will change,
say it cannot be undone and wait. A change that can be undone, such as moving a product to the trash, only needs a
clear request. `confirm` is sent by the agent, so it is not proof that a person approved; for a guaranteed check, use
the connector's approval step or the AI app's own tool permissions. `confirm` and `dry_run` are read the way WordPress
7.2 reads true and false (`true`, `false`, `1`, `0`, as text or numbers) on every supported WordPress version, and
anything else is refused.

### Admin

The flower in the admin menu is now shown in Affibloom's green (a lighter green on dark menus, the brand green on the
Light colour scheme) instead of the admin colour scheme's colour.

### Front end: links, buttons, lists and table cells are back

Giving template variables the plugin prefix in 1.0.13 renamed what the callers set but not what four shared files
read. Links in product boxes lost their `href`, `rel` and `target`, boxes lost their buttons, List displays stopped
with an error, and comparison table cells came out empty. The four files now read the prefixed names.

### Fixes

- A URL variant's key can no longer take an address WordPress already answers at: a feed, `wp-json`, a file such as
  `robots.txt`, a page or post of any status, a post type's archive, or one of WordPress's reserved words. The
  Variants screen, REST, the Extension API and the abilities share the rule. A key saved earlier that now clashes is
  refused on the next save of that product's variants, and the message names it.
- The Fields screen and REST refuse to delete a field that a comparison table shows (409 `affibloom_field_in_table`),
  naming the tables, instead of dropping that column without a word.
- Automatic products for detected links: a link that keeps failing is tried again after a pause that grows from an
  hour to at most a week, and a rotating starting point gives every link its turn, so failing links no longer hold
  back newer ones. A run renews its lock between links, and a lock is released or renewed only by the run that holds
  it.
- The queries added for this release (the agent lists' hidden-post filter, the detected-links run) are each one
  prepared statement again, with every value bound, as 1.0.13 made them; the log reader takes the tail of a log with
  `file_get_contents()`; and every exception is built before it is thrown. Results are unchanged.

## [1.0.13] - 2026-12-14

### Template variables carry the prefix

Plugin Check reported 669 warnings against the plugin, and 668 of them were one sniff:
`WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound`, over 375 distinct names in 135 template
files. The sniff reads each file on its own, sees a top-level `$product = ...`, and calls it a global. It is not
one: `Template::render()` does `include $file` inside a method, so every template's variables are that method
call's locals, and a partial rendered from a template gets a fresh scope rather than its parent's.

The code was right and the report was still 669 lines long, which is 669 lines a reviewer has to read past. Every
variable a template assigns now carries the `affibloom_` prefix. Only names changed.

The rename was driven from Plugin Check's own output -- the 668 (file, variable) pairs it names -- and applied
with PHP's tokenizer, so only real PHP variables moved; inline HTML, JavaScript and single-quoted strings were
left untouched. Rebuilding all 178 templates from their tokens without renaming anything first proved the
round-trip byte-identical, so nothing else could shift. 2,624 occurrences changed: the 668 assignments and their
reads.

Checked three ways: `php -l` on all 178 templates; a scope pass over every template before and after, whose set of
read-but-never-assigned names is unchanged once the prefix is stripped back off, so no read was left pointing at a
name that no longer exists; and the six Affibloom admin screens, whose rendered text hashes to exactly what it did
before, with no PHP notice on any of them.

### The Fields route takes `omit`, not `exclude`

The last of the 669 was `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude` on the `exclude`
argument of `GET /affibloom/v1/fields`. That sniff is about excluding posts from a query. This value never
reaches one: it ends at `FieldLibrary::search()`, which filters the loaded field library in memory with
`in_array()`.

The argument is now `omit`, which says what it does. Only the plugin's own `table-builder-cells.js` sends it.
Dispatched as an administrator: without it the route returns 9 fields, with `omit` set to the first one it returns
8 and that field is gone.

Plugin Check on the Tools screen, all five categories, errors and warnings: **Checks complete. No errors found.**


### Smart CSS Loading judges archives too

`BoxDetector::page_needs_css()` returned `true` for every view that is not a single post or page, so an archive,
a search, a date or category listing and the blog home all loaded `box.css`, `table.css` and `copy-field.js`
whether or not a box was anywhere near them. Measured on a site with no products at all, every one of those views
carried all three files.

It now judges those views by the posts the main query loaded: already in memory, with their meta cache primed for
the loop, so it costs no query. An empty search or a 404 holds no box. A query that returned IDs rather than post
objects, or a page where the main query is not the one being asked about, still gets the stylesheets, because
judging those would cost a read per post.

What makes this safe is `BoxAssets::late_enqueue()`, which every drawn box already calls -- `BoxHtml` and all four
`DisplayHtml` paths. A box that comes from a widget or a theme template on an archive still brings the stylesheets
with it; WordPress prints them late, in the footer. That was already how boxes outside the content were handled.

### `defer` on the two box scripts

`copy-field.js` binds the Copy button's handler and `box-layout.js` reflows the advanced box once; neither is
called by anything on the page, so neither has to block parsing. Both now pass
`array( 'in_footer' => true, 'strategy' => 'defer' )`. `clicks.js` and the Font Awesome configuration line keep
their blocking tags: both carry a `before` inline script, which is what makes WordPress ignore a strategy.

### A failed link-index write no longer loses a save

`TableLinkLocationRepository::replace_host()` throws when its write fails, and `save_post` reaches it through
`LinkIndexHooks`, with nothing catching it on the way. On a site whose link-locations table was missing, saving any
indexed post type was a fatal error and the save was lost. Plugin Check's runtime environment installs WordPress
under its own table prefix and creates sample content, so it hit exactly this.

The hook now catches it, fires `affibloom_link_index_failed` and writes one line to the debug log when
`WP_DEBUG_LOG` is on -- the same shape as `affibloom_box_failed`. Only the hook catches: the rebuild command and
the opportunity screens still see the exception, because for them the failure is the result.

Checked with the table renamed away: `save_post` completes, the log line appears, and a direct call to the
repository still throws.


The WordPress.org plugin review of 2026-12-07 (R affibloom/deferstudio/28Nov26/T2 7Dec26/4.4).

### Fixed

- Every query behind the link-opportunity screens is a single prepared statement. `TableOpportunityRepository`'s
  `content()`, `export_count()` and `export_posts()` now each hold their SQL as one literal string inside
  `$wpdb->prepare()`, with table and column names passed as `%i` and the search, filters and sort as placeholders;
  `export_from()`, `content_hosts()` and `content_order()` are gone, replaced by the private `content_args()` and
  `content_sort()`.
- `PostTypeProductRepository::column_orderby()` called `TableOpportunityRepository::count_sql()` with one argument
  where it takes two, so sorting the Dashboard by Opportunities raised an `ArgumentCountError`.
- `?reseteducation` and the Opportunities "Edit in post" link now carry a nonce, and the cloaked-link redirect
  validates every query key before passing it on.

### Changed

- Admin screens read their view parameters through the new `Interface\Admin\AdminRequest`, which checks the user's
  capability first, then validates and sanitises each value where it is read.
- Which plugins are active, and which have updates, is read from WordPress's own option and transient rather than by
  loading core files; cron jobs and the plugin folder come from `wp_get_ready_cron_jobs()` and `plugin_dir_path()`.
- `wp_parse_url()`, `wp_strip_all_tags()`, `wp_mkdir_p()` and `wp_delete_file()` replace their plain PHP equivalents.
- `CsvResponse` encodes its rows without a stream handle. The output is byte-identical to the old `fputcsv()` call.
- `Requires at least` is now 7.1.4, the version Affibloom's own runtime check has always demanded; before this the
  plugin would install on 7.1.0-7.1.3 and then quietly refuse to start.
- Every exception is built before it is thrown, so no value is passed straight to `throw`. The WordPress.org Plugin
  Check scanner reported 33 of those as errors; the values themselves — machine codes, the arrays `CredentialsNotValidated`
  and `ValidationFailed` carry, a retry delay — are unchanged, and no layer gained a WordPress dependency to escape them
  with. `phpcs.xml.dist` drops its `ExceptionNotEscaped` exclusion for `src/Domain` and `src/Application`, which the code
  no longer needs, in exchange for one on the sniff that counts `@throws` tags and can no longer read the type off a
  `throw`.
- Every prepared query hands its values to `$wpdb->prepare()` as one list, so WPCS can count each placeholder
  against its value: a spread or a helper's return told it nothing, and 28 queries were reported as having the wrong
  number of replacements. Where the `IN (...)` list is built with `implode()`/`array_fill()` the values go in one
  array, which is all that sniff asks for; the rest now write their values out beside the query they belong to, so
  `content_args()`, `covered()` and `PostMetaDueAmazonData::values()` are gone. Each query's text is untouched: the
  113 statements the plugin sends on a seeded site are byte-for-byte what they were. One is left reported --
  `(asin, country) IN ((%s, %s), ...)`, a row-value list WPCS does not model, and a flat list would need
  CONCAT(asin, country), which that index could not serve.
- `Tested up to` is 7.2, which the plugin now runs on.
- Readme: "Source code" names every built file, the source it is built from and this repository; "External services"
  gives each service its own terms-of-service and privacy-policy lines and documents the links written into pages.

## [1.0.12] - 2026-12-02

### Added

- Extension API: `bulk_sync_pending()`, `bulk_sync_dismissed()`, `dismiss_bulk_sync()`, `sitestripe_notice_dismissed()`
  and `dismiss_sitestripe_notice()`. After the staging migration of 2026-12-02 both the bulk Amazon sync banner and
  "Migrating from Amazon SiteStripe?" showed again, though live's editors had closed Lasso's; the migrator 1.0.10
  carries those dismissals through these methods.

## [1.0.11] - 2026-12-02

The second full staging migration and audit (2026-12-02).

### Fixed

- The link index's rebuild no longer stalls at "0 completed of 200" when the cron request running a batch stops
  (staging: right after activation, while the migration's link checks shared the cron run). With WP-Cron on, only the
  daily pass brought it back, and until then "Rebuild Database" answered "A rebuild is already running"; an
  administrator's page load now queues the lost batch, as the link check's catch-up does.

## [1.0.10] - 2026-12-01

What live's Lasso showed against staging (2026-12-01).

### Added

- `Api::set_product_domain()` and `Api::product_domain()`: the domain Link Opportunities matches a product by, as
  another plugin stored it (Lasso's `base_domain`).

### Fixed

- Link Opportunities matches a product whose link is a redirect by the site the link ends at, as Lasso does: a new
  link kept as a redirect (an Impact `sjv.io` link to `usa.mizuno.com`) takes its destination's domain, and a saved
  product keeps its domain while its link is unchanged. Live's 9 Mizuno products with opportunities, staging 2.
- An Amazon item the Creators API will not give (its error ItemNotAccessible) is no longer a broken link, as on
  Lasso's ignore list: its product page still answers (7 of staging's 12 broken links). An item Amazon calls
  invalid (InvalidParameterValue) stays broken: those pages are gone. The hourly refresh asks for an inaccessible item
  again a day later instead of every hour.

## [1.0.9] - 2026-12-01

### Fixed

- The hourly Amazon refresh ("Update Amazon pricing daily") refreshes on MariaDB, the live host's database: its due
  list ordered by an alias of `MIN()` inside an expression, which MariaDB refuses ("Reference 'updated' not
  supported"), so the list came back empty and no product was ever refreshed or showed an Amazon price. MySQL accepted
  it, so Local never showed it (staging, 2026-11-30). An imported Lasso row becomes due 24 hours after Lasso's last
  update, as before.

## [1.0.8] - 2026-11-30

### Changed

- The product page's columns are Lasso's, 42% / 58%: the live preview takes the wider column (the user, 2026-11-30).
  In the narrower form an Amazon product's Badge Text and Price boxes stay level when Price's head wraps.

### Fixed

- A cloaked link's redirect keeps the destination's own query as written when a reader arrives with a query string,
  and encodes the reader's values (deviation 173): an encoded inner link, such as Walmart's `u=`, was decoded, and a
  reader's `a=b%26c` became a new parameter.

## [1.0.7] - 2026-11-30

The fixes of the second staging run of 2026-11-30 (deviation 172).

### Fixed

- A product imported through the extension API from a bare ASIN is the default store's product link with the site's
  tracking ID, as the add flow makes it; it had no tag (the migrator's 9 products made from an ASIN). A link is still
  imported as given.
- The setup wizard uses up its first visit even when a plugin declines it (`affibloom_setup_wanted`), so it no longer
  opens by itself after the Lasso Migrator is deactivated, where its steps could overwrite the migrated settings.
- A cloaked link's redirect tells LiteSpeed Cache not to keep it (`litespeed_control_set_nocache`): LiteSpeed cached
  the 302 despite its `Cache-Control: no-store`, so a changed destination or a reader's query waited for a purge.

## [1.0.6] - 2026-11-30

The fixes of the migration audit of 2026-11-30 (live and staging compared record by record).

### Added

- `Api::import_clicks()` and `Api::imported_clicks()`: an extension gives a product another plugin's clicks of the last 30 days as one row dated today (button `import`), which a second import replaces; the Dashboard's Clicks columns count it for the next 30 days.

### Fixed

- Comparison tables were indexed as single displays with no product, so a table's Locations stayed 0 and its products' Locations left the table out. A table display is now a Table row (`display_ref` `table:<id>`), counted once for each product in the table, as Lasso counts it, and listed on their Locations tab. Rebuild the link index once to count the tables already in posts.
- Setting a product's address through the extension API stamped its date changed with now, so the Dashboard (newest changed first, as Lasso's) lost the migrated order; the product now keeps its dates.

## [1.0.5] - 2026-11-30

Two fixes from the staging migration of 2026-11-30.

### Added

- `Api::product_with_link()`: the published product whose Primary URL is a link (case and a trailing slash aside). The Lasso migrator uses it to take over a product Auto-Detect made from a post's link before the migration ran, instead of making a second product that loses its cloaked address to the first.

### Fixed

- The CPU check no longer touches `/proc/cpuinfo` where `open_basedir` leaves it out, so it stops logging "open_basedir restriction in effect" on every check (CloudLinux hosts such as the site's).

## [1.0.4] - 2026-11-29

The first round of the WordPress.org review.

### Changed

- The box's `<head>` CSS is added to its stylesheet with `wp_add_inline_style()` and the Font Awesome setting with `wp_add_inline_script()`, instead of the plugin printing `<style>` and `<script>` tags itself.
- The Review and Pro/Con schema is encoded with nothing in `wp_json_encode()`'s flags that weakens escaping: `<`, `>`, `&`, `'` and `"` all leave as unicode escapes.
- The admin menu sits at position 58.6, in the band plugins share, instead of 20 beside Pages.
- The readme names each external service's own addresses (`creatorsapi.amazon`, the `api.amazon.*` sign-in, `www.googletagmanager.com`, and the merchants you link to), and credits the directory account.

## [1.0.3] - 2026-11-28

Ready for the WordPress.org directory, and the last of the user's editor notes.

### Added

- The readme names every external service (the Amazon Product Advertising API, Google Analytics, and the link check's requests to the sites you link to), with what is sent and when.
- The block's sources (`blocks/`, `webpack.config.js`) ship beside the built files, so nothing is minified without its source.
- A custom field's switches carry their words, **Show name** and **Show by default**, with Affibloom's own help tip in place of the browser's tooltip.

### Changed

- The admin menu carries Affibloom's flower instead of WordPress's shopping cart, in the menu's own colours.
- The fields that hold a web address say so: a button's destination, the picture's url, a Hyperlink or Image field, and the url in Add A New Link, the editor's Create a Link and the quick edit.
- WordPress loads the translations itself; the plugin no longer asks (core 4.6 and 6.7).

### Fixed

- Plugin Check: a script whose name matched one of WordPress's libraries, the data file's direct-access guard, and the WordPress version named twice in two forms. `docs/reviews/plugin-check.md` records what remains and why.

## [1.0.2] - 2026-11-28

What the user found in the editor, and a layout pass over every screen.

### Changed

- **Customize Display** gives each field the control its values ask for: Theme, Title tag, Columns, Button type and Bullet are dropdowns of what the renderer reads, Limit takes a number, the url fields take an address, and Compact is a toggle. The Elementor widget follows (deviation 170).
- The Quick Detail's panel may grow to 1440px, so the preview and the form both have room.

### Fixed

- The box preview cut off the badge's ribbon, which hangs above and to the left of the box; every preview now has the room for it.
- The Dashboard's Filters panel fell 2px off the left of a 375px window; its width now gives way to the window first.

## [1.0.1] - 2026-11-27

Fixes for the editor, from the user's own run of it.

### Fixed

- The Quick Detail's **+ Add** saved nothing on a site where WordPress isolates the block editor's page (`Document-Isolation-Policy`, core 7.1 with Chromium 137+): the dialog could not reach the product page in its frame. The dialog and that page now talk by message, and a frame that answers neither way says so instead of staying silent.
- A read-only field (an Amazon product's price, a group's slug, the Logs box) looks unavailable, as Lasso's do, instead of looking editable.

### Changed

- The block is called **Affibloom** in the inserter and the block panel, as Lasso's carried its own name; "product box" still finds it.
- The Quick Detail gives the preview the wider column (58% to the form's 42%), and its title and image tile follow the form as it is edited, as the live preview already did.

## [1.0.0] - 2026-11-26

The first stable release: 1.0.0-rc.2 after the whole browser suite ran against it.

### Fixed

- A product's Locations tab: the post links in a group's rows are at least 24 px tall, the smallest target WCAG 2.5.8 allows; they were 20 px and side by side.

## [1.0.0-rc.2] - 2026-11-26

The second release candidate, the build for the live cutover (Task 41): what staging and the cutover rehearsal found, and the dead settings removed.

### Removed

- Settings → Amazon: Commission Upgrades, Mobile Deep Linking and Send Readers to Their Local Store. They worked only through Lasso's cloud and had no effect; an upgrade step deletes their stored values (decision B4 reversed, 2026-11-25).
- Settings → General: Performance Mode (the CPU level stays), Restrict Prefix, Disable AAWP Description, Disable Configure Amazon Notification and Disable Import Notifications, which nothing read; Settings → Amazon: Force changes from link details (a tag found in a post now always joins the whitelist while Allow Multiple Tracking IDs is on). An upgrade step deletes their stored values (2026-11-25).
- Customize Display: the Brag field, which nothing read, and the box's brag styles.

### Changed

- Settings → Display: Disclosure in Lists & Tables is Disclosure in Tables (a list shows each product's own disclosure); the List type has no Disclosure row.
- The Dashboard tour's Opportunities step no longer speaks of higher commissions.

### Added

- An extension API for helper plugins: the action `affibloom_ready` with `Affibloom\Extension\Api` (Affibloom's version and one page in Affibloom's menu); `docs/extension-api.md`.
- The extension API's `check_product()`: what the product page's Save Changes would refuse, nothing stored.
- The extension API's `add_page()` takes `$listed` (a page reached by its address only), and `capability()` names the capability its pages ask for.
- The extension API's `settings()` and `save_settings()`: a tab saved through the Settings screens' rules, switches not given kept.
- The extension API's `display_settings()` and `save_display()`: a display type saved through the Display screen's rules.
- The extension API's field access: `field_definitions()`, `create_field()`, `rename_field()`, `product_field_rows()`, `set_product_field_rows()`.
- The extension API's product writes: `import_product()` (a product copied as given), `product_fields()`, `update_product()`, `retire_product()`, `trash_product()`, `date_product()`; `update_product()` reports a link that is another product's as a refusal.
- The extension API's group access: `groups()`, `create_group()`, `update_group()`, `group_members()`, `set_group_members()`.
- The extension API's `amazon_product()` and `import_amazon_product()`: a cached Amazon product read, or stored marked imported.
- Extension API: `views()`, `save_view()`, `tour_done()` and `finish_tour()`; `save_settings( 'import' )` takes `education_hidden` (Task 26M).
- Extension API: `product_address()`, `product_at_slug()` and `set_product_address()` (Task 26G).
- Extension API: `product_variants()` and `set_product_variants()` (Task 26H).
- Extension API: `link_issue()`, `import_link_issue()`, `issue_dismissed_until()` and `dismiss_issue()` (Task 26K).
- Extension API: `table()` and `put_table()` (Task 26I).
- Extension API: `opportunity_dismissed()` and `dismiss_opportunity()` (Task 26N).
- A retired product's cloaked address sends readers to the published product it was repointed to, as Lasso's repoint does for its boxes; without one, to its own link (the user, 2026-11-24).
- Extension API: `product_address()` and `set_product_address()` take a retired product too (its address still answers), which stays retired; the address says `retired` (the cutover rehearsal's F2).
- The filter `affibloom_leave_link`: a helper names links Affibloom's render-time link rules leave as drawn and do not count, such as another plugin's display (Task 29D).
- Fixed: the Product box block's texts kept as typed, as Lasso's box and Affibloom's shortcode print them: WordPress's wptexturize no longer turns their quotes, apostrophes and dashes curly (Task 29A).

## [1.0.0-rc.1] - 2026-11-22

The first release candidate: every feature of the plan through Phase 8.

### Added

- The product library: Add A New Link (one link, several at once, bulk add, Amazon search), the product page (Details,
  Locations, Opportunities, Variants), any number of buttons, custom fields, ratings, groups.
- Displays: the product box in eight themes, buttons, images, text links, field values, grids, lists, galleries and
  comparison tables; the Product box block, the `[affibloom]` shortcode, the classic editor's button and the Elementor
  widget; Settings → Display with a live preview; the button icon library.
- The Dashboard: search, filters, saved views, tiles, alert tabs, sorting, quick edit, bulk actions, Export CSV.
- Link health: the daily check, the second check before an alert, Amazon products through the Creators API, the Alert
  column and tabs, the broken-links notice.
- Clicks counted on the site (daily totals, no personal data, bots and repeats left out, 400 days kept); Google
  Analytics events `affibloom_primary_click`, `affibloom_secondary_click`, `affibloom_link_click`.
- The link index and Locations; Opportunities (links, domains, content) with monetize at render time; detection of
  affiliate links; Auto-Monetize Amazon Links.
- Cloaked links with a prefix and old prefixes kept; URL variants.
- Amazon: Creators API credentials, product data refresh, bulk sync, tracking IDs and whitelist.
- Tools: Logs, DB Status with self-repair, Permissions, the setup wizard, the Dashboard tour, Ctrl+Shift+L search,
  education boxes, the opt-in data removal on uninstall and the whole-library export.
- Hardening: security, performance, accessibility (WCAG 2.2 AA) and compatibility reviews (`docs/reviews/`).
