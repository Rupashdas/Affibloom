# Affibloom 1.0.13 audit: non-REST, non-admin runtime surfaces (for MCP coverage)

Plugin root: `C:\Users\DevRupash\Local Sites\plugin-dev\app\public\wp-content\plugins\affibloom`.
All file paths below are relative to that folder. Line numbers point at the method definition.
This was a read-only audit. No plugin file was changed.

REST namespace everywhere below: `affibloom/v1`. Column "REST?" means "is the same operation already reachable through a REST route?" (yes / partial / no / unknown).

Capabilities (`src/Interface/Admin/Capabilities.php`):
- `PRODUCTS` = `affibloom_products` and `SETTINGS` = `affibloom_settings`. No role holds them. `PermissionCaps` grants them per request to users of the role named in the Permissions setting.
- `PERMISSION` = `manage_options`.
- `INSERT_BOXES` = `edit_posts`.

Every new MCP ability should reuse these capabilities.

---

## 1. WP-CLI (`src/Interface/Cli/`)

Commands are registered only when the `WP_CLI` constant is defined. There are 6 commands in 4 classes.

| Surface | Name | What it does | Inputs | Side effects | Service it uses | REST? |
|---|---|---|---|---|---|---|
| CLI | `wp affibloom amazon get <asin>` | Looks up one ASIN live on the Amazon Creators API and prints the normalised item, or the raw API JSON. | `<asin>` (string, required, a valid ASIN). `--country=<cc>` (string; a known `Marketplace` country; default `CredentialsService::default_country()`, taken from the Default Tracking ID). `--raw` (flag): print the raw API answer. `--all` (flag, needs `--raw`): request every resource. `--resources=<a,b>` (comma-separated resource paths, needs `--raw`). | External HTTP to Amazon. Uses API quota: it goes through `GuardedCatalog`, whose ledger option `affibloom_amazon_rate` allows `DAILY_LIMIT` 8640 calls a day with a `RESERVE` of 864, and at most one call per second. Writes a log line through `LoggedCatalog`. Writes nothing else to the site. Errors when credentials are missing or when Amazon has refused them (`refusal()`). | `AmazonCommand::__invoke` (`AmazonCommand.php:78`), `lines()` (`:204`). Item: `GuardedCatalog::item` (`GuardedCatalog.php:84`), then `LoggedCatalog` (`:53`), then `CreatorsApiCatalog::item` (`:141`). Raw: `GuardedCatalog::raw` (`:124`), then `LoggedCatalog::raw` (`:99`), then `CreatorsApiCatalog::raw` (`:324`). | **no**. `/amazon/search` searches by keyword and `/products/{id}/amazon/refresh` refreshes a stored product; neither returns a catalog item for an arbitrary ASIN. |
| CLI | `wp affibloom check-links` | Checks the destination of one product now, or runs the whole daily link-check pass now, ignoring the once-a-day rule. | `--product=<id>` (int, a product ID). `--all` (flag). One of the two is required. `--format=table/json/csv` (default `table`). Output columns: product, url, result, issue, since. A product that is not covered prints "skipped (Amazon API not connected)" or "skipped (not covered)". | Outbound HTTP to merchant URLs. For Amazon products it calls the Amazon API, which uses quota. Writes `affibloom_link_issues` rows and deletes the `affibloom_link_issue_counts` transient. Fires `affibloom_link_issue_detected`. `--all` is long-running. | `CheckLinksCommand::__invoke` (`CheckLinksCommand.php:74`). `LinkCheckService::check` (`LinkCheckService.php:164`) and `run_all()` (a generator, `:185`). | **no**. No REST route checks links on demand. |
| CLI | `wp affibloom links rebuild` | Rebuilds the link index synchronously, for every post or for one post, with an optional dry run. | `--post=<id>` (int, default 0 = every post). `--dry-run` (flag): count only, write nothing. Prints a summary and counts by link type. | Writes `affibloom_link_locations` and `affibloom_url_variants`. Fires `affibloom_link_index_indexed` for each post, which triggers auto-detect, tracking-ID learning and logging. Long-running on large sites. | `LinksCommand::rebuild` (`LinksCommand.php:68`). `LinkIndexRebuild::run_inline` (`LinkIndexRebuild.php:51`). | **partial**. `POST /link-index/rebuild` only starts the background full rebuild (`LinkIndexRebuild::start`, `:68`). Single-post, inline and dry-run rebuilds are CLI-only. |
| CLI | `wp affibloom links status` | Prints the link index statistics and the progress of a background rebuild. | none | Read-only. | `LinksCommand::status` (`:142`). `LinkLocationRepository::stats` (`TableLinkLocationRepository.php:669`) and `RebuildStateRepository::get`. | **partial**. `GET /link-index` returns `LinkIndexStatus::figures` (`LinkIndexStatus.php:37`), which uses the same `stats()`. The counts by link type exist only in the CLI. |
| CLI | `wp affibloom links detect <url>` | Says which affiliate network a URL belongs to, and pulls out its affiliate ID, advertiser ID, deep link and domain. | `<url>` (string, required). | Read-only. No network calls. | `LinksCommand::detect` (`:98`). `NetworkRegistry::match` (`Domain/Monetize/NetworkRegistry.php:69`) and `NetworkExtractor::read` (`NetworkExtractor.php:29`). The network list is in `resources/networks.php` (37 slugs). | **no** |
| CLI | `wp affibloom upgrade` | Runs the pending database and schema upgrade steps now. | none | Writes. Can create or alter tables, backfill product domains, and remove retired settings. Takes the option lock `affibloom_upgrade_lock` for 300 s. Prints DONE (with the steps run), LOCKED (error), FAILED (step number and message; error), or nothing to do. | `UpgradeCommand::__invoke` (`UpgradeCommand.php:45`), `report()` (`:59`). `Upgrader::run` (`Upgrader.php:29`). The steps are in `Plugin::schema_steps`. | **no**. It also runs automatically on `admin_init`, but not on ajax or cron requests (`UpgradeHooks::upgrade`, `UpgradeHooks.php:52`). |

The upgrade steps, in `Plugin::schema_steps`:
1. index the button URLs
2. create the `amazon_products` table
3. add the `amazon_products` price columns
4. create the `link_locations` table
5. create the `url_variants` table
6. create the `link_issues` table
7. create the `clicks` table
8. run `ProductDomainBackfill`
9. create the `detected_links` table
10. create the `amazon_short_links` table
11. run `ProductDomainBackfill` again
12. add the `link_locations.use_original` column
13. run `OptionSettingsRepository::remove_retired()`
14. run `OptionSettingsRepository::remove_retired()` again

---

## 2. Cron (`src/Interface/Cron/`, `src/Infrastructure/WordPress/AmazonImportSchedule.php`)

On deactivation, `CronRegistry::clear()` calls `wp_unschedule_hook` for every hook listed in `Plugin::cron_registry`.

There are 14 hooks. The `affibloom_daily` hook has 3 listeners.

Shared job infrastructure, which every hook below relies on:
- **`WpCronBackgroundJob::dispatch(delay)`** calls `wp_schedule_single_event`. With no delay it also calls `spawn_cron`. If the event is already scheduled for later, it brings it forward.
- **`JobSlots`** limits work to 2 jobs at once, using the options `affibloom_job_slot_1` and `affibloom_job_slot_2` (300 s each). It applies only while the `process_limit` setting is on.
- **`CpuGuard`** reads the `cpu_threshold` setting. The spacing between batches comes from `cron_interval` (0 to 3 hours). When the server is busy, a batch waits `BUSY_WAIT` = 60 s.
- **`DueJobs::run_due`** (`DueJobs.php:36`) runs due Affibloom events inline, oldest first, up to `manual_process_limit` (1 to 3) of them. It is exposed as `POST /jobs/run-due`, but **only** when `WpCronHealth::works()` is false. That answer is cached in the transient `affibloom_cron_health` for 10 minutes when cron works and 1 hour when it does not.
- **`GET /jobs`** lists the jobs that are running, through `JobBoard`. It covers BulkAdd, LinkIndex and LinkCheck only.

| Surface | Name | What it does | Inputs | Side effects | Service it uses | REST? |
|---|---|---|---|---|---|---|
| Cron (single, chained) | `affibloom_amazon_bulk_sync` | One pass of bulk Amazon sync. Fetches Amazon data for up to 500 pending products, one per second, within a 20 s budget per pass, then chains the next pass. | none. The run is stored in the option `affibloom_amazon_bulk_sync`. | External HTTP to Amazon and API quota. Writes `affibloom_amazon_products` and product meta. Can resolve Amazon short links over HTTP. Long-running across passes. | `BulkSyncService::process` (`BulkSyncService.php:187`). Started by `start()` (`:120`). | **yes (start / status / dismiss)**: `GET` and `POST /amazon/bulk-sync`, `POST /amazon/bulk-sync/dismiss`. The pass itself runs only from cron or `/jobs/run-due`. |
| Cron (recurring, every 5 min, custom interval `affibloom_five_minutes`) | `affibloom_amazon_import` | Amazon import. Turns untied Amazon links in posts into products (at most 100 a run), resolves `amzn.to` short links first, ties the index rows, and learns tracking IDs. Never writes to posts. | none. Runs only while the setting `auto_monetize_amazon` is on. Progress is stored in the option `affibloom_amazon_import_batch` as {running, total, completed}. | Writes products, `affibloom_link_locations` ties and `affibloom_amazon_short_links`, and adds to the tracking-ID whitelist setting. Outbound HTTP to resolve short links. Lock `affibloom_amazon_import_lock` (300 s). | `AmazonImportCron::run` (`AmazonImportCron.php:63`), then `AmazonImport::run(100, still_on, progress)` (`AmazonImport.php:50`). Scheduling: `keep_scheduled` (`:102`) on `init`; `switched` (`:117`) on a settings change; `AmazonImportSchedule::start` (`:45`), `start_now` (`:54`) and `stop` (`:62`). | **no (processing)**. `GET /amazon-import` gives status only and `POST /amazon-import/dismiss` hides the banner. **Cron-only.** |
| Cron (hourly) | `affibloom_amazon_refresh` | The scheduled Amazon price and stock refresh. Each hour it starts a run with the due rows (older than 24 h, `RefreshPolicy`), limited by the quota left minus `RESERVE`, and does the first pass. | none. Runs only while `update_pricing_daily` is on (`enabled()`, `PriceRefreshService.php:84`). Respects `pricing_locations_only`. State in the option `affibloom_amazon_refresh`. | Amazon API quota and external HTTP. Writes `affibloom_amazon_products`. Can record link issues through `LinkCheckService::record` and `resolve_out_of_stock`. | `PriceRefreshService::tick` (`:92`). Scheduling: `AmazonRefreshCron::schedule` (`AmazonRefreshCron.php:52`); the first run is 1 h after scheduling. | **no (site-wide refresh)**. Refreshing one product exists as `POST /products/{id}/amazon/refresh`. **Cron-only.** |
| Cron (single, chained) | `affibloom_amazon_refresh_pass` | One background pass of the refresh run above: one row per second, 20 s budget. | none | Same as `affibloom_amazon_refresh`. | `PriceRefreshService::process` (`:117`). | **no**. **Cron-only.** |
| Cron (single, +5 s) | `affibloom_auto_detect` | Creates products from the affiliate links recorded in `affibloom_detected_links` (at most 100), through the normal add path, with link cloaking off. | none. Runs only while `auto_detect_links` is on. Scheduled by `AutoDetectHooks::indexed` when the index writes rows. | Creates products. Ties detected links. Lock `affibloom_auto_detect_lock` (300 s). | `AutoDetectCron::run` (`AutoDetectCron.php:57`), then `AffiliateDetector::create_products(100, still_on)` (`AffiliateDetector.php:50`). | **no**. **Cron-only.** |
| Cron (daily, first run +1 h) | `affibloom_auto_detect_daily` | A daily safety-net run of the same product creation. | Same as above. Turning the setting off clears both events (`AutoDetectHooks::switched`, `AutoDetectHooks.php:70`). | Same as above. | `AutoDetectCron::run`. Scheduling: `schedule_daily` (`:71`). | **no**. **Cron-only.** |
| Cron (single, chained) | `affibloom_bulk_add` | One background pass of Bulk Add. Adds up to 10 pasted links as products, within a 20 s budget. | none. The run is stored in the option `affibloom_bulk_add`. | Creates products. Can fetch the remote pages (titles, images) and use the Amazon API for Amazon links. | `BulkAddService::process` (`BulkAddService.php:104`). Started by `start(lines)` (`:60`); progress from `progress()`. | **yes (start / progress)**: `POST /products/bulk`. The pass runs only from cron, `/jobs/run-due`, or the progress poll waking the job. |
| Cron (daily at 03:00 site time) | `affibloom_daily`, listener 1: `LinkCheckCron::start` | Starts the day's link-check pass. Deletes the rows of deleted products, queues every covered product, and schedules the first batch. Resumes a pass that lost its chain. | `day` (Y-m-d, the site day). Scheduled on `init` (`schedule_daily`, `LinkCheckCron.php:135`). | Writes `affibloom_link_check` (state) and `affibloom_link_issues`. Starts the outbound HTTP batches. | `LinkCheckCron::start` (`:69`), then `LinkCheckService::start_pass` (`:75`) and `resume` (`:95`). | **no**. **Cron-only** (the CLI `check-links --all` is the only other trigger). |
| Cron (daily) | `affibloom_daily`, listener 2: `ClickRetentionCron::run` | Deletes click rows older than 400 days. | `time()` | **Destructive.** Deletes rows from `affibloom_clicks`. | `ClickRetentionCron::run` (`ClickRetentionCron.php:38`), then `ClickRetention::run` (`ClickRetention.php:35`), then `TableClickStore::delete_before` (`:169`). | **no**. **Cron-only.** |
| Cron (daily) | `affibloom_daily`, listener 3: `LogHooks::prune` | Deletes log files older than 14 days. | none | **Destructive.** Deletes files in `uploads/affibloom-logs`. | `LogHooks::prune` (`LogHooks.php:79`), then `FileLog::prune` (`FileLog.php:98`). | **no**. **Cron-only.** |
| Cron (single, chained) | `affibloom_link_check_batch` | One batch of the link check: up to 100 products in 10 s of work, then the second checks that are due, then it chains the next batch. | none. Lock `affibloom_link_check_lock` (60 s). If `CpuGuard` says the server is busy, it re-dispatches after 60 s. Runs inside `JobSlots`. | Outbound HTTP to merchant URLs and the Amazon API. Writes `affibloom_link_issues`. Fires `affibloom_link_issue_detected`. | `LinkCheckCron::batch` (`:90`), then `LinkCheckService::run_batch` (`LinkCheckService.php:110`). Also: `catch_up` on `admin_init` (`:80`) for users with `PRODUCTS`, which calls `resume`; `interval_changed` (`:121`), which reschedules the waiting batch when `cron_interval` changes. | **partial**. `GET /jobs` shows it; `/jobs/run-due` runs it only when cron is unhealthy. |
| Cron (single, arg `[product_id]`) | `affibloom_link_check_product` | Checks one product's link after it is saved. A first failure is checked again 1 h later (`LinkHealthPolicy::CONFIRM_AFTER`). | `product_id` (int). Scheduled by `WpCronProductLinkChecks::schedule` when a product is saved. | Outbound HTTP. Writes `affibloom_link_issues`. Fires `affibloom_link_issue_detected`. | `LinkCheckCron::product` (`:108`), then `LinkCheckService::check_product` (`:152`). | **no** (only indirectly, by saving a product through REST). |
| Cron (single, arg `[before_id]`, chained) | `affibloom_genius_cleanup` | geni.us clean-up. Re-saves 10 products a run, newest first, whose Primary URL is a geni.us link, so each stores the final destination (the geni.us link is kept as `old_genius_url`). Then queues the next 10. | `before` (int product ID; default 0). Started when the Amazon tab's `keep_genius_formatting` switch is turned off; cleared when it is turned on (`GeniusCleanupService::switched`, `:49`). | Outbound HTTP (follows geni.us redirects). Rewrites product URLs and button URLs. Never touches posts. | `GeniusCleanupCron::run` (`GeniusCleanupCron.php:49`), then `GeniusCleanupService::run` (`GeniusCleanupService.php:65`). | **indirect only**: `POST /settings/tabs/amazon` with `keep_genius_formatting` off. No direct trigger or status. |
| Cron (single) | `affibloom_link_index_start` | Starts a full background link-index rebuild. | none. Scheduled on activation (`Plugin.php:430`). | Writes the rebuild state, then the batches index posts. | `LinkIndexCron::start` (`LinkIndexCron.php:76`), then `LinkIndexRebuild::start` (`:68`). | **yes**: `POST /link-index/rebuild`. |
| Cron (single, chained) | `affibloom_link_index_batch` | Indexes the next batch of posts (Lasso batch sizes, 100 to 500), then schedules the next batch; finishes the run after the last. | none. Lock `affibloom_link_index_lock` (60 s). Uses `CpuGuard` and `JobSlots`. `catch_up` on `admin_init` (`:124`): when `DISABLE_WP_CRON` is set, it runs up to `manual_process_limit` due batches inline. | Writes `affibloom_link_locations` and `affibloom_url_variants`. Fires `affibloom_link_index_indexed` and `affibloom_link_index_failed`. | `LinkIndexCron::batch` (`:85`), then `LinkIndexRebuild::next_batch` (`:84`). | **partial**: `GET /jobs`, `GET /link-index`, and `/jobs/run-due` when cron is unhealthy. |
| Cron (daily, first run +1 h) | `affibloom_link_index_daily` | The daily pass. Drops the rows of posts that are no longer indexed, re-indexes posts changed in the last 25 h, and restarts a broken rebuild chain. | none | Writes and deletes `affibloom_link_locations` rows. | `LinkIndexCron::daily` (`:102`), then `LinkIndexRebuild::daily` (`:111`). Scheduling: `schedule_daily` (`:112`). | **no**. **Cron-only.** |

---

## 3. Front-end runtime (`src/Interface/Front/`, `templates/front/`)

| Surface | Name | What it does | Inputs | Side effects | Service it uses | REST? |
|---|---|---|---|---|---|---|
| Front: request | Cloaked link redirect | Answers `/<link_prefix>/<slug>/`, or `/<slug>/` when there is no prefix, with a 302 redirect to the product's destination. Old prefixes listed in `cloak_prefix_history` keep answering. URL variants answer at the root. A post or term with the same slug wins. `/favicon.ico` and `/admin` are never handled. A retired product is repointed (`CloakResolver::sends_to`). An empty destination goes to the home page. | The request URI and query string; the `Referer` header. Settings `link_prefix` and `cloak_prefix_history`. Query passthrough rules (`RedirectQuery::apply`): an `sid` from an external referrer becomes the network's sub-ID parameter (from `data/network-subids.php`); other parameters fill in missing ones; `utm_*` always replace; `doing_wp_cron`, `lcid` and empty values are dropped; a value of `{url}` or `{url_full}` is replaced by the referrer; at most 50 parameters; names must match `[A-Za-z0-9_.\[\]-]{1,100}`. | Response headers: `X-Redirect-By: Affibloom`; `X-Robots-Tag: noindex, nofollow` when the product has nofollow or cloak on; `Cache-Control: private, no-store...`. Calls `litespeed_control_set_nocache`. Fires `affibloom_before_link_redirect`. Writes no data. | `CloakedLinkRedirect::redirect` (`CloakedLinkRedirect.php:59`) on `template_redirect` at priority 5; `canonical` (`:100`) on `redirect_canonical`; `before_rank_math` (`:89`) on `rank_math/redirection/pre_search`. Public helpers `target(uri)` (`:149`) and `product_at(url)` (`:170`). `CloakResolver::product_for` (`:37`), `sends_to` (`:48`), `product_for_variant` (`:59`). | **no** dry-run resolver. An agent cannot ask "where does /go/x/?utm=... send?" without making an HTTP request. |
| Front: helper | Public link | The URL readers see for a product. It is the cloaked URL only when cloak is on, the product is not Amazon, and it has a slug; otherwise it is the destination `url`. | `Product` | Read-only. | `PublicLinks::for` / `of` / `base` (`src/Interface/PublicLinks.php`), and `PublicLink::for`. | **partial**. The product REST payload includes link data (see the REST audit). |
| Front: content filter | Link attributes rewrite | At render time, rewrites every link the index ties to a product: the product's public link, `target=_blank`, `rel` (nofollow, sponsored, noopener), `data-affibloom-id` and `data-affibloom-location`. An untied `_blank` link gets `noopener` and loses `noreferrer`. `use_original` restores the original URL. Never writes to the database. | Content from: `the_content` (priority 20), `elementor/frontend/the_content`, `widget_block_content`, `widget_text`, `acf/format_value` (source `acf:<field key>`), `tablepress_table_output`. Filter `affibloom_leave_link(false, attribute names)` can skip a link. | Read-only, apart from the HTML output. | `LinkAttributesFilter::content` (`:61`), `widget` (`:71`), `acf` (`:84`), `table` (`:174`). `RenderedLinks`, `RenderedAttributes::tied` (`Domain/LinkIndex/RenderedAttributes.php:38`). | **partial**. `GET /locations/{id}/preview` and `GET /products/{id}/locations` show index rows, not the final rendered `<a>`. |
| Front: content filter | SiteStripe conversion | With `scan_sitestripe_in_post_content` on, a tied Amazon SiteStripe iframe becomes `[affibloom id=N sitestripe="true"]`, and a SiteStripe `<img>` takes the product's image. | `the_content` at priority 21. | Output only. | `DisplayRenderFilter::content` (`DisplayRenderFilter.php:51`). | **no** |
| Front: content filter | Display preload | Preloads, in a few queries, the products of every box on the page. | `the_content` at priority 8. | Read-only (warms caches). | `DisplayPreloadFilter::content` (`:41`), then `DisplayPreload::content` (`DisplayPreload.php:37`). | n/a |
| Front: script | Click tracking script | Enqueues `assets/front/clicks.js` when the content has `data-affibloom-id` or a box was drawn. Prints inline `window.affibloomClicks` = {url: `rest_url('affibloom/v1/clicks')`, post, count, ga}. Adds `data-no-defer`, `data-no-optimize` and `data-cfasync="false"` to its script tags. The script sends `{p, h, l, b}` by `sendBeacon` or `fetch`; `b` is one of `1`, `data-affibloom-btn`, `image`, `title`, `link`. GA events: `affibloom_primary_click`, `affibloom_secondary_click`, `affibloom_link_click`, sent to `gtag`, `dataLayer` or `ga`. | Settings `click_tracking` and `ga_click_tracking`. Filter `affibloom_event_tracking(true)`. | Reader-side. | `ClickScript::maybe_enqueue` (`ClickScript.php:82`) on `the_content` at 999; `enqueue` (`:93`); `tracking_allowed` (`:117`); `script_attributes` (`:62`); `inline_attributes` (`:72`). | n/a |
| Front: REST beacon | `POST /affibloom/v1/clicks` | The public click beacon. Body is text, at most 1 KB. Always answers 204. Ignores bots (`BotFilter`), and repeats within 30 s via the transient `affibloom_c_<hmac>`, whose key is built with the `affibloom_user_ip_address` filter. | `{p: product, h: host post, l: location, b: button}` | Writes `affibloom_clicks` (one row per day, product, post, location and button). Stores no IP. | `ClickTracker::track` (`ClickTracker.php:45`), `TableClickStore::add` (`:49`), `TransientRepeatGuard`. | **yes**, public. An MCP ability should **not** call it: it would distort the statistics. |
| Front: script | GA tag | Loads gtag.js for the first GA ID and configures each ID with `send_page_view` and `anonymize_ip`. | Settings `ga_tracking_id` (list), `ga_pageview`, `ga_anonymize_ip` (`GaSettings`). | Third-party script on every page. | `GaTag::enqueue` (`GaTag.php:43`). | Settings: yes, via `/settings/tabs/setup_analytics`. |
| Front: head | Schema JSON-LD | On `wp_head`, the first `affibloom/product-box` block with `schemaReview` or `schemaProsCons` and a `productId`, or the first `[affibloom id]` with `schema_review="enable"` or `schema_pros_cons="enable"`, prints one `<script type="application/ld+json" class="affibloom-schema-markup-output">`. It holds Product and Review data: name, image, price, currency (default USD), rating, pros and cons, and the post author. | Block attributes `schemaReview`, `schemaProsCons`, `schemaPrice`, `schemaPriceCurrency`. Shortcode attributes `schema_review`, `schema_pros_cons`, `schema_price`, `schema_price_currency`. | Output only. | `SchemaMarkup::print` (`SchemaMarkup.php:70`), then `SchemaBuilder::build` (`SchemaBuilder.php:34`). | **partial**. `GET /editor/schema` returns the inputs; `POST /editor/schema/rating` writes 3.5 as the product's Primary Rating. There is no route that returns the final JSON-LD for a post. |
| Front: filter | Kadence FAQ schema fixes | Drops a Kadence FAQ schema whose `mainEntity` is empty. Skips Kadence's FAQ schema when the post also has a `yoast/faq-block`. | `kadence_blocks_faq_schema`, `kadence_blocks_print_faq_schema` | Output only. | `KadenceFaqSchema::drop_empty` (`:36`), `skip_beside_yoast` (`:49`). | n/a |
| Front: assets | Box CSS and JS | Enqueues `box.css` and `table.css`, `copy-field.js` (deferred), and `box-layout.css` and `.js` (advanced mode only). Prints inline `:root` CSS variables and the `custom_css` setting. Smart loading through `BoxDetector::page_needs_css` (`:39`); a late enqueue when a box is drawn outside the content. Also: Font Awesome config (`fontawesome_svg`), the body class `affibloom-v1.0.13`, AMP CSS on `amp_post_template_css`, and the Jetpack Photon skip. | Settings `smart_css`, `custom_css`, `fontawesome_svg`, the display settings. Filter `affibloom_display_advanced_enabled`. | Output only. | `BoxAssets::enqueue` (`:121`), `late_enqueue` (`:141`), `enqueue_for_editor` (`:167`), `photon_skip` (`:179`), `body_class` (`:189`), `print_amp_css` (`:199`), `head_style` (`:223`), `font_awesome_config` (`:235`). | Settings: yes. |
| Front: markup | Image loading attribute | Box images get `loading="lazy"`, the class `ezlazyload` (Ezoic), or `rocket-lazyload` (WP Rocket). | Plugin detection. | Output only. | `ImageLoading::of` (`ImageLoading.php:81`). | n/a |
| Front: filter | Widget shortcodes | On `widget_text` at priority 1, adds `origin="widget"` to `[affibloom]`, so the box draws its mobile layout. Skipped when Elementor is active. | Widget text. | Output only. | `WidgetShortcodes::filter` (`:34`). | n/a |
| Front: templates | Box and display HTML | Renders the templates `box-2`, `box-3`, `box-6`, `box-sitestripe`, `button`, `image`, `link`, `field`, `grid`, `list`, `list-card`, `table`, `table-horizontal`, `table-vertical`, `table-mobile`, `ai-text`, and the partials in `templates/front/partials/`. Themes map to layouts (`LayoutFamily`): Cutter, Flow, Geek and Splash use box-2; Lab and Llama use box-3; Cactus and Money use box-6. | `BoxView`, `GridView`, `ListView`, `TableReaderView`. | Output only. | `BoxHtml::render` (`:32`); `DisplayHtml::grid` (`:39`), `list` (`:59`), `table` (`:80`), `ai_text` (`:98`). | **yes, via previews**: `POST /editor/preview`, `GET /products/{id}/preview`, `/display-preview`, `GET /tables/{id}/preview`, `GET /locations/{id}/preview`. |

---

## 4. Shortcodes

There are only two `add_shortcode` calls.

| Surface | Name | What it does | Inputs | Side effects | Service it uses | REST? |
|---|---|---|---|---|---|---|
| Shortcode | `[affibloom ...]` | Draws a product box, button, image, link, single field, group (grid, list or gallery), comparison table, or stored AI text. If it fails, it prints nothing and fires `affibloom_box_failed(attrs, post_id)`. | See the full attribute table below. | Output only. Enqueues the box assets late. | `AffibloomShortcode::render` (`AffibloomShortcode.php:66`), registered on `init` by `add()` (`:57`). The kind comes from `DisplayKind::of`. Overrides come from `BoxOverrides::from_shortcode`; group options from `GroupAttributes`. | **Render: yes** (through the previews). **Parse: yes**: `POST /editor/shortcode {text}` returns the block attributes. |
| Shortcode (internal) | `[affibloom_box_html]` | Internal wrapper (`ProductBoxBlock::RAW`) that carries a block's rendered HTML past `wptexturize`. Added to `no_texturize_shortcodes`. Not for authors. | The wrapped content. | Output only. | `ProductBoxBlock::raw` (`ProductBoxBlock.php:87`), `untextured` (`:99`), `past_texturize` (`:130`). | n/a |

### 4.1 `[affibloom]` attributes (complete)

**How the display kind is chosen** (`DisplayKind::of`), in this order:
1. `type="table"` gives a table.
2. A `prompt` with no `id` and no `slug` gives AI text.
3. A group (`group`, `categories` or `category`) gives `type` list, gallery, or grid (the default).
4. `type="button"` gives a button.
5. `type="link"` gives a link.
6. `type="field"` gives a field.
7. `type="image"` or `type="image-link"`, or `style="image"`, gives an image.
8. Anything else gives a single box.

**How the product is chosen:** `slug` wins, then `id` (digits only), then `amazon_url` (ASIN plus store), then `geni_url` (destination URL).

| Attribute | Type | Allowed values | Default | Applies to |
|---|---|---|---|---|
| `id` | int | a product ID (digits only); for tables, a table ID | none | single, button, image, link, field, table |
| `slug` | string | a product slug | none | same as `id`; wins over `id` |
| `amazon_url` | URL | an Amazon product URL (ASIN plus store) | none | single and related kinds |
| `geni_url` | URL | a destination URL | none | single and related kinds |
| `type` | enum | `single`, `button`, `image`, `image-link`, `link`, `field`, `grid`, `list`, `gallery`, `table` | single (grid for a group) | all |
| `group` / `categories` / `category` | string | a group slug (`affibloom_group` term) | none | grid, list, gallery |
| `table_id` | int | a table ID | none | table |
| `badge` | string | free text | the product's badge | single, grid |
| `description` | string | free text; `-br-` becomes a line break | the product's description | single, grid, list |
| `title` | string | free text | the product name | single, grid |
| `title_url` | URL | any URL | the public link | single |
| `title_type` | enum | `h1`, `h2`, `h3`, `h4`, `h5`, `h6`, `p`, `div`, `span`, `strong` | the display setting | single, grid, list |
| `image_url` | URL | any URL | the product image | single, image |
| `image_alt` | string | free text | the product name | single (dropped for grid and gallery) |
| `theme` | enum | `Cactus`, `Cutter`, `Flow`, `Geek`, `Lab`, `Llama`, `Money`, `Splash` | `Cactus`, or the product's or the display's theme | single, button, grid, list, table |
| `primary_url` | URL | any URL | the public link | single, button |
| `primary_text` | string | free text | the button text setting | single, button |
| `secondary_url` | URL | any URL | the product's second button | single |
| `secondary_text` | string | free text | the second button's text | single |
| `button_type` | enum | `primary`, `secondary` | primary | button. A lone secondary button takes `primary_url` as its URL. |
| `tracking_id` | string | an Amazon tag | the site's tag rule | single (dropped per card for grid and list) |
| `disclosure_text` | string | free text | the disclosure setting | single |
| `disclosure` | enum | `enable`, `disable` | off unless `enable` | grid |
| `anchor_id` | string | an HTML id | `affibloom-anchor-id-<id or group slug>-<n>` | all (dropped per card for grid and list) |
| `link_id` | string | free text | none | single |
| `style` | enum | `mobile`, `desktop`, `image` | from the display setting; `origin="widget"` forces mobile | single, image |
| `origin` | enum | `widget` | none | added automatically in widgets |
| `price` | string | `hide`, `show`, or a price value | shown | single, grid, list |
| `prime` | flag | any non-empty value turns it on | off | single |
| `basis_price` | string | a price | the stored list price | single |
| `rating` | string | `hide`, or a number | shown | single, grid, list |
| `pros` / `cons` | string | free text; `-br-` becomes a line break | the product's fields | single |
| `pros_label` / `cons_label` | string | free text | "Pros" / "Cons" | single |
| `show_pros_cons` | bool | `false`, `0`, `no` and `off` mean false; anything else means true | the product or display setting | single |
| `fields` / `field` | enum | `hide`, `demo` | shown | single, grid, list |
| `sitestripe` | bool | `true`, `1`, `yes`, `on` | off | single |
| `sitestripe_style` | string | the SiteStripe style | none | single (sitestripe) |
| `label` | string | free text | the product name | link |
| `value` | enum | `title`, `image`, `thumb`, `button`, `price`, `list_price`, `amount_saved`, `percentage_saved`, `rating` (always 0), `star_rating`, `description`, `reviews` ("0 Reviews"), `url`, `link`, `last_update` | none | field |
| `image_size` | string | a WordPress image size | `medium` | field (image) |
| `image_class` / `image_align` / `image_width` / `image_height` | string | HTML values | none | field (image) |
| `limit` | int | empty = all; 0 or a non-number = 10 | all | grid, list, gallery |
| `latest` | bool | `true` | off | grid, list, gallery (newest first) |
| `columns` | int | 1 to 5 (gallery 2 to 5) | 4 | grid, gallery |
| `compact` | enum | `1`, `true`, `yes`, `on`, `hide` | off | grid |
| `bullets` | enum | `decimal`, `alpha`, `roman`, `square`, `circle`, `hide` | the list setting | list |
| `data_nosnippet` | enum | `enable` | off | table |
| `prompt` | string | the stored AI-text prompt | none | ai-text (`AiTextService::find`, `AiTextService.php:35`; never calls an AI service) |
| `format` | enum | `html`, `text` | html | ai-text |
| `schema_review` | enum | `enable` | off | single (JSON-LD) |
| `schema_pros_cons` | enum | `enable` | off | single (JSON-LD) |
| `schema_price` | string | a price | the stored price | single (JSON-LD) |
| `schema_price_currency` | string | an ISO currency code | the Amazon currency, or USD | single (JSON-LD) |

Copyable strings the UI produces (`ShortcodeText`): `[affibloom id="N"]`, the block comment, `[affibloom type="grid" group="slug"]` and `[affibloom type="table" id="N"]`.

---

## 5. Block `affibloom/product-box`

The block is defined in `blocks/product-box/block.json` and registered from `build/product-box` by `ProductBoxBlock::register_block` (`:106`). It is rendered on the server by `ProductBoxBlock::render` (`:118`), with `supports.html` set to false and apiVersion 3.

A typed block renders through the shortcode path. A legacy block, with no `type`, renders through `BoxOverrides::from_block`.

| Attribute | Type | Allowed values | Default |
|---|---|---|---|
| `type` | string | `''`, `single`, `button`, `image`, `grid`, `list`, `gallery`, `table` | `''` (legacy) |
| `productId` / `groupId` / `tableId` | number | an ID | 0 |
| `overrides` | object | keys from `OverrideCatalog` for the type (listed below) | `{}` |
| `badge`, `description`, `title`, `titleUrl`, `titleType`, `imageUrl`, `imageAlt`, `theme`, `primaryUrl`, `primaryText`, `secondaryUrl`, `secondaryText`, `trackingId`, `disclosureText`, `anchorId`, `linkId`, `style`, `price`, `basisPrice`, `rating`, `pros`, `cons`, `prosLabel`, `consLabel`, `fields`, `sitestripeStyle`, `schemaPrice`, `schemaPriceCurrency` | string | same meaning as the shortcode attributes (legacy, camelCase) | `''` |
| `hideBadge`, `hideDescription`, `hideTitle`, `hideImage`, `prime`, `schemaReview`, `schemaProsCons`, `sitestripe` | boolean | true / false | false |
| `showProsCons` | boolean | true / false | none (unset) |

`OverrideCatalog` keys for each type:

| Type | Override keys |
|---|---|
| single | title, title_url, title_type, description, badge, price, field, rating, theme, primary_url, primary_text, secondary_url, secondary_text, image_url, disclosure_text, anchor_id |
| button | theme, button_type, primary_url, primary_text, anchor_id |
| image | image_url, anchor_id |
| grid | columns, compact, limit, title, description, badge, price, field, rating, theme, title_type, anchor_id, disclosure |
| list | bullets, description, price, field, rating, theme, title_type, anchor_id |
| gallery | columns, limit, anchor_id |
| table | anchor_id, data_nosnippet |

Toggle rules:
- A `hide` attribute (the name of a text field to hide) was listed here before; no code reads it (checked in AG27 by searching `src`, `blocks` and `templates`), so the row is removed. Only `price`, `rating`, `fields`, `compact` and `bullets` take the value `hide`.
- `price`, `field` and `rating` are on unless set to `hide`.
- `data_nosnippet` and `disclosure` are off unless set to `enable`.
- `compact` is off unless set to `hide`.

REST: **yes**, for preview and parsing.
- `POST /editor/preview {attributes}` (capability `edit_posts`) returns `{html, shortcode, edit_url}`.
- `POST /editor/shortcode {text}` turns shortcode text into block attributes.
- Extension API `block_for_shortcode(attrs)` does the same in PHP.

There is no ability that **inserts** a block into a post. An agent would have to write `post_content` with core tools.

---

## 6. Editor integrations (`src/Interface/Editor/`, `assets/editor/`, `templates/editor/`)

| Surface | Name | What it does | Inputs | Side effects | Service it uses | REST? |
|---|---|---|---|---|---|---|
| Editor UI | Display modal | Chooses a display type (single, grid, list, table, button, image, gallery), searches products, groups and tables, creates a product from a URL, creates a group or adds to it, shows a Quick Detail iframe, and inserts the result. | The user's choices. Creating products and editing groups needs `PRODUCTS`. | Through REST: `GET /products`, `/tables`, `/groups`; `POST /groups`; `POST /groups/{id}/products`; `POST /products {url}`. | `templates/editor/display-modal.php`, `assets/editor/display-modal.js`. `EditorAssets::print_modal` (`:168`), `modal()` (`:178`). | **yes** (every action is REST) |
| Editor UI | Block editor sidebar and preview | The block's sidebar controls, live preview, schema panel and shortcode box. Fires the JS action `affibloom.previewRendered`. | Block attributes. | `POST /editor/preview`, `GET /editor/schema`, `POST /editor/schema/rating` (writes the rating), `POST /editor/shortcode`. | `EditorAssets::enqueue` (`:85`), `enqueue_for` (`:98`), `enqueue_canvas` (`:76`), `icons()` (`:45`). Inline `window.affibloomEditor` holds `OverrideTexts::catalog()` (`:26`) and the icons. | **yes** |
| Editor UI | Classic editor button | TinyMCE plugin `affibloom_display`. Opens the modal and inserts a shortcode. Active only when classic-editor or disable-gutenberg is active and the user can `edit_posts`. | none | Uses `/editor/preview`. | `ClassicButton::active` (`:39`), `plugins` (`:57`), `buttons` (`:71`); `EditorAssets::enqueue_classic` (`:109`). Hooks `mce_external_plugins`, `mce_buttons`, `admin_footer`. | **yes** |
| Editor UI | Elementor widget | Widget `affibloom` (category basic). Controls: `affibloom_shortcode` (textarea), a hidden `affibloom_type`, overrides `<field>_<type>`, and icons `<field>_icon_<type>`. Renders `do_shortcode(wp_kses_post(shortcode))`. The editor assets need `INSERT_BOXES`. | The widget settings. | Uses `/editor/shortcode`. | `ElementorWidget::widgets` (`:54`), `enqueue_editor` (`:66`), `print_modal` (`:88`), `enqueue_canvas` (`:97`); `ElementorDisplayWidget::get_name` (`:54`) through `render_plain_content` (`:199`). | **partial**. No ability writes Elementor data; Elementor's own MCP abilities would be needed. |
| Editor UI | Rank Math analyser | `assets/editor/rank-math.js` adds a `rank_math_content` filter at priority 11 that appends the rendered previews, so Rank Math scores the boxes' text. It refreshes on `affibloom.previewRendered`. Loaded only when the `rank-math-analyzer` script is registered. | none | Client-side only. | `EditorAssets::enqueue_rank_math` (`:65`). | n/a |
| Editor UI | Location selector | On `post.php?affibloom_location=<row>&_wpnonce=...` (nonce `affibloom_location_<row>`), selects the link in the editor. Requires `edit_post` and the source `content`. | Row ID, nonce. | Client-side only. | `LocationSelector::enqueue` (`LocationSelector.php:44`), `select-location.js`. | **yes**: `GET /locations/{id}/preview` gives the location. |

---

## 7. Hooks the plugin offers (extension points)

| Surface | Name | When / what | Args | Fired from | REST? |
|---|---|---|---|---|---|
| Action | `affibloom_ready` | On `plugins_loaded`. Hands helper plugins the Extension API (section 10). | `Api $api` | `ReadyAction::fire` (`src/Extension/ReadyAction.php:37`) | n/a. **This is the cleanest hook for an MCP add-on to register its abilities.** |
| Action | `affibloom_box_failed` | A box could not be drawn. | `array $attrs, int $post_id` | `AffibloomShortcode` | n/a |
| Action | `affibloom_before_link_redirect` | Just before the cloaked 302. | `int $product_id, string $referer` | `CloakedLinkRedirect::redirect` | n/a |
| Action | `affibloom_link_index_failed` | Indexing a post threw. | `int $post_id, Throwable $e` | Link index | n/a |
| Action | `affibloom_link_index_indexed` | A post was indexed. | `int $host, array $rows` | Link index. Consumed by `AutoDetectHooks::indexed` (`:53`), `TrackingIdHooks::indexed` (`:42`) and `LogHooks::indexed` (`:50`). | n/a |
| Action | `affibloom_link_issue_detected` | A link issue was confirmed. | `int $product_id, string $url, string $issue_type` | `LinkCheckService` (wired in `Plugin.php:957`). Consumed by `LogHooks::issue` (`:61`). | n/a |
| Action | `affibloom_slug_conflict` | A product's slug is held by a post or term. | `int $product_id, string $slug, string $holder_type` | `ProductsController`. Consumed by `LogHooks::slug` (`:72`). | n/a |
| Action | `affibloom_settings_saved` | A settings tab was saved. | `string $tab, array $settings` | `SettingsRestController` | n/a |
| Filter | `affibloom_display_advanced_enabled` | Whether advanced box layout mode is on. | `bool $customised` | `BoxAssets` and the display code | n/a |
| Filter | `affibloom_event_tracking` | Whether the click script loads. | `bool true` | `ClickScript::tracking_allowed` | n/a |
| Filter | `affibloom_leave_link` | Skip rewriting one link. | `bool false, array $attribute_names` | `LinkAttributesFilter` | n/a |
| Filter | `affibloom_user_ip_address` | The reader's address used in the repeat-click key. | `string $address` | `ClicksController` | n/a |
| Filter | `affibloom_setup_wanted` | Whether to redirect to the setup wizard after activation. | `bool true` | `SetupRedirect` | n/a |
| JS action | `affibloom.previewRendered` | A block preview finished rendering. | none | block JS; listened to by `rank-math.js` | n/a |

---

## 8. Hooks the plugin listens to (non-admin, non-REST)

| Hook | Listener(s) | Effect |
|---|---|---|
| `plugins_loaded` | `ReadyAction::fire` | Fires `affibloom_ready`. |
| `init` (12 listeners) | CPT and taxonomy registration, `AffibloomShortcode::add`, `ProductBoxBlock::register_block`, `AmazonImportCron::keep_scheduled`, `AmazonRefreshCron::schedule`, `AutoDetectCron::schedule_daily`, `LinkCheckCron::schedule_daily`, `LinkIndexCron::schedule_daily`, `UpgradeHooks::watch_version` (priority 20), and others | Registration and scheduling. |
| `admin_init` | `UpgradeHooks::upgrade`, `LinkCheckCron::catch_up`, `LinkIndexCron::catch_up` | Automatic upgrade; cron catch-up. |
| `cron_schedules` | `AmazonImportSchedule::interval` (`:31`) | Adds `affibloom_five_minutes`. |
| `update_option_affibloom_settings` and `update_option_*` | `AmazonImportCron::switched`, `AutoDetectHooks::switched`, `LinkCheckCron::interval_changed` | Starts or stops jobs when settings change. |
| `save_post` (20), `trashed_post`, `untrashed_post`, `deleted_post` | `LinkIndexHooks::saved` (`:90`), `changed` (`:102`), `deleted` (`:115`); `TableProductHooks::deleted` (`:44`) | Re-indexes a post. A deleted product is removed from every table (`TableService::remove_product_everywhere`, `TableService.php:560`). |
| `save_post_wprm_recipe`, `mv_create_card_post_publish` | `LinkIndexHooks::recipe` (`:60`), `card` (`:73`) | Indexes WP Recipe Maker recipes and Mediavine Create cards. |
| `query` (filter), `shutdown` | `SqlErrorWatch::before_query` (`:55`), `at_shutdown` (`:64`), then `TableRepair::after_error` (`TableRepair.php:50`) | Logs SQL errors on Affibloom tables and recreates the tables (3 free repairs, then at most one an hour). |
| `wp_revisions_to_keep` | `RevisionLimit::keep` (`RevisionLimit.php:48`) | Limits scanned post types to 8 revisions. **Site-wide side effect.** |
| `posts_where`, `posts_orderby`, `posts_clauses` | `PostTypeProductRepository` (temporary, around its own queries) | Product list queries. |
| `template_redirect`, `redirect_canonical`, `rank_math/redirection/pre_search` | `CloakedLinkRedirect` | Cloaked redirects. |
| `the_content` (8, 20, 21, 999), `elementor/frontend/the_content`, `widget_text` (1 and the default), `widget_block_content`, `acf/format_value`, `tablepress_table_output` | Section 3 filters | Render-time rewriting. |
| `kadence_blocks_faq_schema`, `kadence_blocks_print_faq_schema`, `wp_head` | `KadenceFaqSchema`, `SchemaMarkup` | Schema. |
| `wp_enqueue_scripts` (3), `body_class`, `amp_post_template_css`, `jetpack_photon_skip_for_url`, `wp_script_attributes`, `wp_inline_script_attributes`, `no_texturize_shortcodes` | `BoxAssets`, `ClickScript`, `GaTag`, `ProductBoxBlock` | Assets. |
| `enqueue_block_editor_assets`, `enqueue_block_assets`, `admin_enqueue_scripts`, `admin_footer`, `mce_external_plugins`, `mce_buttons`, `elementor/widgets/register`, `elementor/editor/after_enqueue_scripts`, `elementor/editor/footer`, `elementor/preview/enqueue_styles` | Editor classes | Editor UI. |
| `affibloom_link_index_indexed`, `affibloom_link_issue_detected`, `affibloom_slug_conflict` | `AutoDetectHooks`, `TrackingIdHooks` (then `TrackingIdLearning::learn`, `TrackingIdLearning.php:34`), `LogHooks` | Internal fan-out: auto-detect records rows (`AffiliateDetector::detect`, `:77`), learns tracking IDs, writes logs. |

---

## 9. Lifecycle, uninstall, privacy

| Surface | Name | What it does | Inputs | Side effects | Service it uses | REST? |
|---|---|---|---|---|---|---|
| Lifecycle | Activation | Records the setup state, version and activation time, runs `Upgrader::run`, flushes rewrite rules, and schedules `affibloom_link_index_start`. | none | Writes options and tables. | `Plugin::activate` | no (a WordPress plugin action) |
| Lifecycle | Deactivation | Unschedules every Affibloom cron hook and flushes rewrite rules. | none | Removes cron events. | `Plugin::deactivate`, `CronRegistry::clear` | no |
| Lifecycle | Version watch | On `init` at 20, runs the upgrade when the stored version differs, and shows a failure notice. | none | Writes. | `UpgradeHooks::watch_version` (`:89`), `failure_notice` (`:66`), `notices` (`:78`) | no |
| Uninstall | `uninstall.php` | Runs only when the setting `delete_data_on_uninstall` is on. Deletes everything listed after this table. | setting | **Destructive and irreversible.** | `DataEraser::run`, `DataInventory` (`src/Domain/Lifecycle/DataInventory.php`) | Setting: yes (`/settings/tabs/general`). Erasure: no. |
| Privacy | Personal data exporter or eraser | **None registered.** A grep for `wp_privacy` and `privacy_personal_data` found nothing. Clicks store no IP. The repeat guard keeps a hashed key in a 30 s transient. | n/a | n/a | n/a | n/a |

What `uninstall.php` deletes (`DataEraser::run`):
- every post of the plugin's types, in every status
- the `affibloom_group` terms
- the 7 custom tables (DROP)
- the 27 options in `DataInventory::OPTIONS`
- the transients `affibloom_cron_health` and `affibloom_link_issue_counts`, and the transient prefixes `affibloom_amazon_token_`, `affibloom_amazon_search_` and `affibloom_c_`
- the user meta `affibloom_per_page`, `affibloom_saved_views`, `affibloom_bulk_sync_dismissed` and `affibloom_amazon_import_dismissed`
- 14 cron hooks
- `_affibloom_%` post meta
- the uploads folder `affibloom-logs`

---

## 10. Extension API (`src/Extension/Api.php`, handed out through `affibloom_ready`)

This is a non-REST PHP facade over the Application services, made for helper plugins (the Lasso migrator). An MCP add-on can wrap it directly. Each method's line in `Api.php` is shown in brackets.

Write methods change data. Read methods do not.

| Method [line] | Read or write | REST? |
|---|---|---|
| `version()` [56] | read | unknown |
| `check_product(fields)` [68]: validates fields without saving | read | partial (validation happens on save) |
| `settings()` [77] / `save_settings(tab, values)` [91]; tab is general, display, amazon or import | read / write | yes for the visible tabs. The `import` tab (`tracking_id_blacklist`, `default_thumbnail`, `education_hidden`) is hidden but `/settings/tabs/{tab}` accepts any tab `SettingsService::saves()` knows, so probably yes. |
| `display_settings()` [101] / `save_display(type, config)` [114]; type is single, grid or list | read / write | yes (`/settings/display`) |
| `field_definitions()` [124], `create_field` [137], `rename_field` [148] | read / write | yes (`/fields`) |
| `product_field_rows(product)` [158] / `set_product_field_rows` [170] | read / write | yes (`/products/{id}/fields`) |
| `groups()` [179], `create_group` [191], `update_group` [203], `group_members` [213], `set_group_members` [224] | read / write | yes (`/groups...`) |
| `amazon_product(asin, country)` [236]: the stored row | read | partial |
| `import_amazon_product(asin, country, data)` [249]: writes the Amazon row without calling the API | write | **no** |
| `views(user)` [260] / `save_view` [272] | read / write | yes (`/dashboard/views`) |
| `tour_done()` [279] / `finish_tour()` [286] | read / write | yes (`/tour/done`) |
| `bulk_sync_pending()` [295], `bulk_sync_dismissed(user)` [304], `dismiss_bulk_sync(user)` [313] | read / write | yes |
| `sitestripe_notice_dismissed()` [320] / `dismiss_sitestripe_notice()` [327] | read / write | yes (`POST /notices/sitestripe/dismiss`, `SiteStripeNotice::DISMISS_ROUTE`) |
| `import_product(fields, created, modified)` [342]: creates a product with given dates | write | partial (`POST /products` cannot set the dates) |
| `product_fields(id)` [352] / `update_product(id, fields)` [363] | read / write | yes (`/products/{id}`) |
| `set_product_domain` [375] / `product_domain` [385] | write / read | **no** |
| `retire_product(id, to)` [396]: retires and repoints | write | yes (`/products/{id}/repoint`) |
| `date_product(id, created, modified)` [408] | write | **no** |
| `product_address(id)` [419], `product_at_slug(slug)` [428] | read | partial |
| `imported_clicks(id)` [437] / `import_clicks(id, n)` [449] | read / write | **no** |
| `product_with_link(url)` [462] | read | unknown (probably through the product search) |
| `set_product_address(id, slug, old_slugs, cloak)` [476] | write | partial (old slugs cannot be set through REST) |
| `product_variants` [487] / `set_product_variants` [499] | read / write | yes (`/products/{id}/variants`) |
| `link_issue(id)` [510] / `import_link_issue(id, row)` [521] | read / write | read partial; import **no** |
| `issue_dismissed_until` [531] / `dismiss_issue(id, bar, until)` [542] | read / write | yes (`/products/{id}/alerts/dismiss`) |
| `table(id)` [553] / `put_table(id, data)` [566]: the whole table | read / write | yes, piecewise (`/tables/...`); writing a whole table at once is **no** |
| `opportunity_dismissed(post, url)` [577] / `dismiss_opportunity` [589] | read / write | yes (`/opportunities/locations/{row}/dismiss`, keyed by row, not by post and URL) |
| `block_for_shortcode(attrs)` [601] | read | yes (`/editor/shortcode`) |
| `ai_text(prompt, format)` [611] / `store_ai_text(prompt, format, text)` [623] | read / write | **no** |
| `original_link(post, url)` [634] / `set_original_link` [647] | read / write | **no** |
| `link_ties(post, url)` [660], `tie_link` [674], `untie_link` [686] | read / write | partial (`/opportunities/locations/{row}/assignment`) |
| `trash_product(id)` [696] | write | yes (`DELETE /products/{id}`) |
| `add_page(slug, title, subtitle, body, listed)` [712] | admin UI | n/a |
| `capability()` [721] | read | n/a |

---

## 11. Data model (CPTs, taxonomy, tables)

| Surface | Name | What it holds | Inputs / keys | Side effects | Service | REST? |
|---|---|---|---|---|---|---|
| CPT | `affibloom_product` | Products. Private, no UI, `show_in_rest` false. Custom status `affibloom_retired`. Every capability maps to `PRODUCTS`. | Meta keys `_affibloom_` plus: url, type, asin, amazon_country, domain, buttons, search_key, repointed_to, old_slugs, url_plain_key, url_key, fields, button_url, image_url, image_id, features, cloak, theme, sponsored, show_price, show_features, show_disclosure, prime, primary_position, price, old_genius_url, old_genius_url2, nofollow, new_tab, dismiss_out_of_stock, dismiss_broken, disclosure, detect_opportunities, description, button_text, badge | n/a | `PostTypeProductRepository` | Only through `affibloom/v1/products` (not `wp/v2`). |
| CPT | `affibloom_table` | Comparison tables. | Meta `_affibloom_table` (the whole table structure) | n/a | Table repository and `TableService` | Only through `affibloom/v1/tables`. |
| Taxonomy | `affibloom_group` | Product groups, on products. Capabilities `manage_options`. | Term meta `_affibloom_order` | n/a | `GroupService` | Only through `affibloom/v1/groups`. |
| Table | `{prefix}affibloom_amazon_products` | Stored Amazon data. PK (asin, country). | name, price, currency, urls, image, out_of_stock, is_prime, savings, features, source, last_updated, price_amount, basis_amount | n/a | `AmazonProductRepository` | partial |
| Table | `{prefix}affibloom_link_locations` | The link index. | id, host_id, source, occurrence, product_id, assigned_product_id, link_type, display_type, url, original_url, domain, url_md5, asin, tracking_id, country, no_follow, new_window, is_ignored, use_original, affiliate_platform, detected_at | n/a | `TableLinkLocationRepository` | partial (opportunities and locations routes) |
| Table | `{prefix}affibloom_url_variants` | URL variants of products. | parent_id, name, variant_key, variant_kind | n/a | `VariantRepository` | yes (`/products/{id}/variants`) |
| Table | `{prefix}affibloom_link_issues` | Link-check results. PK product_id. | issue_type, checked_url, detection_date, resolved, resolved_at, last_checked_at, failures, first_failed_at, pending_type | n/a | `TableLinkIssueRepository` | partial (dashboard and alerts) |
| Table | `{prefix}affibloom_clicks` | Daily click counts. PK (day, product_id, post_id, location_id, button). | clicks | n/a | `TableClickStore`, `ClickReport::totals_for` / `total` / `by_location` (`ClickReport.php:37`, `:52`, `:63`) | partial (dashboard columns) |
| Table | `{prefix}affibloom_detected_links` | Affiliate links of known networks found in posts. | url, url_hash, network, affiliate_id, advertiser_id, deep_link, domain, product_id | n/a | `DetectedLinkRepository` | partial (Opportunities, Detected Links list) |
| Table | `{prefix}affibloom_amazon_short_links` | The `amzn.to` resolution map. | short_url, final_url, product_id, tries, resolved_at | n/a | `AmazonShortLinks` | **no** |

Notable options and transients (the job state an agent may want to read):
- options `affibloom_settings`, `affibloom_amazon_bulk_sync`, `affibloom_amazon_import_batch`, `affibloom_amazon_refresh`, `affibloom_bulk_add`, `affibloom_link_check`, `affibloom_amazon_rate`
- option locks `affibloom_upgrade_lock`, `affibloom_amazon_import_lock`, `affibloom_auto_detect_lock`, `affibloom_link_check_lock`, `affibloom_link_index_lock`
- options `affibloom_job_slot_1` and `affibloom_job_slot_2`
- transients `affibloom_cron_health` and `affibloom_link_issue_counts`

---

## 12. CLI-only operations (MCP coverage gaps)

1. **Amazon catalog lookup for any ASIN** (`wp affibloom amazon get`), including `--raw`, `--all` and `--resources`.
2. **Link check now**: one product (`check-links --product`).
3. **Link check now**: the whole pass, ignoring the daily rule (`check-links --all`, `LinkCheckService::run_all`).
4. **Inline link-index rebuild**, for one post (`links rebuild --post`) or all posts, synchronously.
5. **Dry-run link-index rebuild** (`links rebuild --dry-run`).
6. **Network detection for a URL** (`links detect`).
7. **Run the upgrade on demand** (`wp affibloom upgrade`). Otherwise it runs only on `admin_init` and activation.
8. **Link counts by link type** (`links status`). The REST `/link-index` gives totals only, so this one is partly covered.

## 13. Cron-only operations (MCP coverage gaps)

`POST /jobs/run-due` reaches these only when `WpCronHealth::works()` is false. On a healthy site an agent cannot trigger or speed them up.

1. **Amazon import processing** (`affibloom_amazon_import`). REST has status and dismiss only.
2. **Site-wide Amazon price refresh**: `affibloom_amazon_refresh` (tick) and `affibloom_amazon_refresh_pass`.
3. **Auto-detect product creation**: `affibloom_auto_detect` and `affibloom_auto_detect_daily`.
4. **Daily link-check pass start and resume** (`affibloom_daily`, then `LinkCheckCron::start`), plus its batches (`affibloom_link_check_batch`).
5. **Per-product link check after save, and the 1-hour confirmation** (`affibloom_link_check_product`).
6. **Link-index daily pass**: prune rows and re-index recent posts (`affibloom_link_index_daily`).
7. **Click retention purge**, 400 days (`ClickRetentionCron::run`). Destructive.
8. **Log prune**, 14 days (`LogHooks::prune`). Destructive.
9. **geni.us clean-up batches** (`affibloom_genius_cleanup`). Started only indirectly, by a settings toggle; no status.
10. **Background passes of bulk sync and bulk add** (`affibloom_amazon_bulk_sync`, `affibloom_bulk_add`). REST starts them, but the work itself runs from cron.

## 14. Front-end behaviour an agent may want to preview, generate or verify

- **Render a display to HTML** for shortcode text or block attributes. REST exists: `/editor/preview`, `/products/{id}/preview`, `/display-preview`, `/tables/{id}/preview`. An ability should wrap `ProductBoxBlock::render`, or `do_shortcode` of `[affibloom ...]`, with the given attributes.
- **Generate shortcode or block markup** from a structured spec: the inverse of `/editor/shortcode`. `ShortcodeText` makes the copyable strings, and `block_for_shortcode` exists in PHP. Nothing builds a shortcode from attributes.
- **Insert a display into a post**: there is no Affibloom ability. Core post tools would be needed, and the result should be validated with `DisplayRequest::names_display`.
- **Resolve a cloaked URL without following it**: `CloakedLinkRedirect::target(uri)` plus `RedirectQuery::apply` would give the destination, status, headers and the final query string. No REST.
- **The rendered links of a post**: run the `LinkAttributesFilter` pipeline on a post's content to show the final `href`, `rel`, `target` and `data-affibloom-*` of each link. No REST.
- **The JSON-LD a post prints**: `SchemaMarkup` and `SchemaBuilder::build` on a given post. REST gives only the inputs (`/editor/schema`).
- **Whether a page loads the box CSS or the click script**: `BoxDetector::page_needs_css` and `ClickScript::tracking_allowed`.
- **SiteStripe conversion result** for a post (`DisplayRenderFilter`).
- **Click statistics**: by product, by location, and site total (`ClickReport`). REST exposes them only as dashboard columns.

## 15. Counts per surface

| Surface | Count |
|---|---|
| WP-CLI commands | 6 (in 4 classes) |
| Cron hooks | 14. `affibloom_daily` has 3 listeners, so there are 16 cron callbacks, plus 2 `admin_init` catch-ups and 1 interval-change rescheduler. |
| Front-end runtime behaviours | 14 (section 3 rows) |
| Shortcodes | 2. `[affibloom]` has 62 attribute names across 10 display kinds. |
| Blocks | 1. 42 attributes, plus `overrides` keys for 7 types. |
| Editor integrations | 6 |
| Hooks offered | 8 PHP actions, 5 PHP filters, 1 JS action |
| Hooks consumed (non-admin, non-REST) | about 50 distinct hook names (section 8) |
| Lifecycle, uninstall and privacy | 3 lifecycle entries, 1 uninstall eraser, 0 privacy exporters or erasers |
| Extension API methods | 61 |
| CPTs, statuses, taxonomies and tables | 2 CPTs, 1 custom status, 1 taxonomy, 7 custom tables |
