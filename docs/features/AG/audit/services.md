# Affibloom 1.0.13: service layer and data model audit (for the Abilities API / MCP plan)

This is a read-only audit. No plugin file was changed.

- Plugin root: `C:\Users\DevRupash\Local Sites\plugin-dev\app\public\wp-content\plugins\affibloom`
- Scope: `src/Plugin.php`, `src/Module.php`, `src/Application/**` (every public method), `src/Extension/*`, the domain data model, and error conventions.
- Out of scope, covered by the other auditors: the REST, Admin, CLI, Cron and Front entry points. They appear here only as callers.

## 0. Counts

| Item | Count |
|---|---|
| PHP files under `src/Application` | 142 |
| ... of which `final class` | 109 (10 of these are exception-only classes with no public methods) |
| ... of which `interface` (ports implemented in Infrastructure) | 33 |
| Files that declare public methods | 132 (99 classes + 33 interfaces) |
| Public methods, including constructors | 428 |
| Constructors | 94 |
| **Public methods, excluding constructors** | **334** (275 on classes, 59 on interfaces) |
| Reachable from a REST route or admin screen (directly or through other services) | 267 |
| **Not reachable by a logged-in user from the UI or REST today** | **67** (breakdown below) |
| ... reachable only from cron or WordPress hooks (automatic) | 38 |
| ... reachable only from cron, CLI or hooks | 11 |
| ... reachable only from WP-CLI | 7 |
| ... reachable only from the Extension API (`affibloom_ready`) | 5 |
| ... internal helpers, only called by other Application code that is itself not UI-reachable | 4 |
| ... **no caller at all (dead code)** | **2** (`LinkCheckService::resolve_out_of_stock`, `LinkCheckService::amazon_api`) |
| Extension `Api` public methods (excluding constructor) | 62 |

How the caller column was built: a script searched every other `src/` file that names the class for `->method(` (or `Class::method(` for statics). Entry points are then propagated through Application-to-Application calls to a fixed point. About 60 methods were then checked by hand and overridden; their notes appear in the Callers column. These include every cron, CLI and hook path, every port implementation, and every method with no caller. Generic method names such as `get`, `list` and `all` can produce false positives in the "Callers" column. One example: `ProductService::trash` shows `Extension` because `ProductAccess` calls `->trash(` on the repository. These false positives only ever add callers. They never hide a real "not reachable" result.

## 1. Wiring: how services are built and where an Abilities registrar goes

### 1.1 Boot sequence

1. `affibloom.php` defines `AFFIBLOOM_VERSION` ('1.0.13') and checks the PHP and WP versions and that `vendor/autoload.php` exists. On `wp_get_environment_type() === 'local'` it loads E2E stubs. It registers the activation and deactivation hooks (`Plugin::activate` / `Plugin::deactivate` -> `Lifecycle`), then calls **`Affibloom\Plugin::boot(__FILE__)`**.
2. `Plugin::boot()` (src/Plugin.php:394) builds `new self($file)` and calls the private `register()` (:581).
3. `register()` iterates `modules()` (:593) and calls `->register()` on each.
4. `src/Module.php` is `interface Module { public function register(): void; }`. Every Interface-layer object implements it: REST controllers, admin screens via `AdminMenu`, cron, hooks, CLI commands, blocks, shortcodes and `ReadyAction`. Each module's `register()` only adds WordPress hooks: `rest_api_init`, `admin_menu`, `init`, cron hooks, `WP_CLI::add_command` when `WP_CLI` is defined, and so on.

So **`modules()` runs when the plugin file is loaded, before `plugins_loaded`, on every request: front, admin, REST, cron and CLI.** All service objects are built eagerly at that moment. Construction is cheap: no queries run in constructors. Repositories are stateless (`new PostTypeProductRepository()` appears many times).

### 1.2 Composition root (no DI container)

All wiring is hand-written in `Plugin::modules()`. It has three kinds of instance:

**A. Locals inside `modules()`.** These are shared by the modules listed in its `return array(...)`:

| Local | Built as |
|---|---|
| `$detection` | `new WpDetectionChoices()` |
| `$settings` | `new SettingsService(settings_repository(), $detection, fn() => link_index_rebuild()->start())` |
| `$display` | `new DisplaySettingsService(new OptionDisplaySettingsRepository(), settings_repository(), fn(bool) => apply_filters('affibloom_display_advanced_enabled', ...))` |
| `$notice` | `new Notice()` (admin redirect notices) |
| `$resolver` | `new LinkResolver(new WpPageFetcher())` |
| `$links` | `new LinkNormaliser($resolver, settings_repository(), new TableVariantRepository())` |
| `$catalog` | `$this->catalog()` |
| `$data` | `$this->amazon_data()` |
| `$rendered` | `new RenderedLinks(...)` |
| `$cloaked` | `new CloakedLinkRedirect(new CloakResolver(...), ...)` |
| `$products` | `new ProductService(PostTypeProductRepository, $resolver, settings_repo, new ProductInput($links), $links, $data, TableLinkLocationRepository, $cloaked->product_at(...), new WpCronProductLinkChecks(LinkCheckCron::PRODUCT))` |
| `$variants` | `new VariantService(TableVariantRepository, WpSlugTaken)` |
| `$bulk` | `new BulkAddService($products, OptionBulkRunRepository, WpCronBackgroundJob(BulkAddCron::HOOK))` |
| `$genius` | `new GeniusCleanupService(PostTypeProductRepository, $products, WpCronGeniusCleanupSchedule)` |
| `$per_page` | `new PerPage()` |
| `$views` | `new SavedViewService(new UserMetaSavedViewRepository())` |
| `$icons` | `new IconService(OptionIconRepository, SiteCssIcons)` |
| `$choices` | `new IconChoices($icons)` |
| `$icon_css` | `new IconStyles($icons)` |
| `$fields` | `new FieldsService(OptionFieldRepository, PostTypeProductRepository, PostMetaFieldUsage)` |
| `$groups` | `new GroupService(TermGroupRepository, PostTypeProductRepository)` |
| `$amazon` | `new CredentialsService(OptionCredentialsRepository, $catalog, settings_repo)` |
| `$search` | `new AmazonSearchService($data, $catalog, settings_repo, TransientSearchResults)` |
| `$upgrader` | `self::upgrader()` |
| front and editor assets | `$click_js`, `$box_assets`, `$editor_assets`, `$extensions`, `$public_links`, `$box_builder`, `$box_html`, `$display_html` |
| `$renderer` | `new ShortcodeRenderer(...)` |
| `$shortcode` | `new AffibloomShortcode($renderer, $box_html, $display_html, new AiTextService(...))` |

**B. Memoised private getters (`??=`): one instance per request.**

- `template()`
- `navigation()`
- `notice_board()`
- `broken_links_notice()`
- `upgrade_hooks()`
- `bulk_sync()`: BulkSyncService
- `amazon_data()`: AmazonDataService
- `catalog()`: `GuardedCatalog(LoggedCatalog(CreatorsApiCatalog, file_log), OptionRequestLedger)`
- `file_log()`: FileLog in `uploads/affibloom-logs`, gated by the `enable_logs` setting
- `networks()`
- `link_indexer()`: fires `affibloom_link_index_indexed`
- `settings_repository()`

**C. Non-memoised private getters: a new instance per call.**

- `cpu_guard()`
- `job_slots()`
- `location_counts()`
- `table_service()`: builds its own FieldsService and GroupService
- `amazon_import_status()`
- `affiliate_detector($products)`
- `content_export()`
- `opportunity_service()`: reindexes through `link_indexer()->index`
- `intro_boxes()`
- `location_service()`
- `link_issue_query()`
- `link_checks()`: LinkCheckService; fires `affibloom_link_issue_detected`
- `link_index_rebuild()`
- `link_index_status()`
- `host_query()`

**D. Inline-only instances.** These exist only inside one module's constructor argument, so a registrar must build its own copy or the code must be refactored into a getter:

- `LinkDefaultsService(new PostTypeProductRepository())`, in SettingsRestController
- `ClickReport(new TableClickStore())`, in DashboardScreen and DashboardController
- `ClickTracker(...)`
- `ClickRetention(...)`
- `LocationPreview(...)`
- `IssueLinksExport(...)`, in DashboardExportController
- `PriceRefreshService(...)`, in AmazonRefreshCron
- `JobBoard([BulkAddJobStatus, LinkIndexJobStatus, LinkCheckJobStatus])`
- `DueJobs(WpScheduledEvents, cron_registry()->hooks(), settings_repo)`
- `WpCronHealth`
- `AmazonImport(...)`
- `TrackingIdLearning(...)`
- `SetupState(new OptionSetupFlag())`
- `OptionTourState`
- `TableRepair(...)`
- `AiTextService(new OptionAiTextRepository())`
- `TablePreview(...)`
- `DisplayPreload(...)`
- `IndexPostsUsingAffibloom`
- `ProductResource(new PublicLinks(...))`, a REST presenter that should be reused for ability output

Static helpers:

- `Plugin::upgrader()`
- `schema_steps()`: steps 1-14
- `builders()`
- `cron_registry()`: hooks of BulkAddCron, AmazonBulkSyncCron, AmazonRefreshCron, GeniusCleanupCron, LinkIndexCron, LinkCheckCron, AutoDetectCron and AmazonImportCron

### 1.3 The Extension facade (existing precedent for "services exposed to other code")

`new ReadyAction(new Api(AFFIBLOOM_VERSION, navigation(), $extensions, new ProductAccess(...), new SettingsAccess($settings), new DisplayAccess($display), new FieldAccess($fields), new GroupAccess($groups), new AmazonAccess(...), new ViewAccess($views, OptionTourState, bulk_sync(), SiteStripeNotice closures), new ClickAccess(...), new VariantAccess($variants), new IssueAccess(...), new TableAccess(...), new OpportunityAccess(...), new BlockAccess($groups), new AiTextAccess(...)))` is built at Plugin.php:714. `ReadyAction::register()` hooks `plugins_loaded` and fires `do_action('affibloom_ready', $api)`. **This is the closest existing pattern for an Abilities registrar:** one Module that receives the same service instances.

### 1.4 Where an Abilities registrar should hook in

1. Add a new Interface module, for example `src/Interface/Abilities/AbilitiesModule.php` implementing `Module`. Place it in the `return array(...)` of `Plugin::modules()` next to `new ReadyAction(...)`.
2. Pass it the **same locals**: `$products`, `$settings`, `$display`, `$fields`, `$groups`, `$variants`, `$bulk`, `$views`, `$icons`, `$amazon`, `$search`, `$data`, `$genius`, `$renderer`. Also pass the **getters**: `$this->table_service()`, `$this->opportunity_service()`, `$this->intro_boxes()`, `$this->content_export()`, `$this->link_issue_query()`, `$this->location_service()`, `$this->location_counts()`, `$this->link_index_status()`, `$this->link_index_rebuild()`, `$this->link_checks()`, `$this->bulk_sync()`, `$this->amazon_import_status()`, `$this->file_log()`, `$this->catalog()`, `$this->settings_repository()`. Pass new instances of the inline-only services listed in 1.2 D. **The best option is to first promote those to memoised getters**, so that REST, admin and abilities share one definition.
3. In `register()`, hook `add_action('wp_abilities_api_categories_init', ...)` to call `wp_register_ability_category('affibloom', ...)`. Hook `add_action('wp_abilities_api_init', ...)` to call `wp_register_ability('affibloom/<name>', [...])`. Guard both with `function_exists('wp_register_ability')`. Because `modules()` runs before `plugins_loaded`, the hooks are added in time on every request type, including REST (`/wp-abilities/v1`) and the MCP adapter's transport.
4. Permission callbacks should mirror the REST controllers:
   - `current_user_can(Capabilities::PRODUCTS)`, i.e. `affibloom_products`, for almost everything
   - `Capabilities::SETTINGS` (`affibloom_settings`) for settings, display, Amazon credentials and logs
   - `Capabilities::PERMISSION` (`manage_options`) for the `permission` and `delete_data_on_uninstall` keys; SettingsRestController silently keeps the stored values for anyone else
   - `Capabilities::INSERT_BOXES` (`edit_posts`) for editor-side lookups
   - `edit_post` on the host post for opportunity assign/unassign (see `OpportunityService::host_of`)
   - `PermissionCaps` grants the `affibloom_*` caps by the `permission` setting (administrator|editor|author|contributor|subscriber).
5. Abilities must **call services, not controllers**. Several controllers orchestrate more than one service per request, and an ability must reproduce that orchestration:
   - `ProductsController::update`: `ProductService::update`, then `GroupService::set_for_product` if `groups` was sent, then `GroupService::for_products`, then `ProductResource::full`, plus a slug-conflict warning and the `affibloom_slug_conflict` action.
   - `ProductsController::create`: `create_from_url`, or `AmazonSearchService::selected` followed by a `create_from_url` loop.
   - `SettingsRestController::save_tab`: protects the `permission` and `delete_data_on_uninstall` keys, then `update_tab`. On the amazon and setup_amazon tabs it also calls `GeniusCleanupService::switched` and `CredentialsService::save`.
   - Many REST handlers return **HTML fragments** from `Template::fetch` (cards, rows, dialogs). Abilities should return structured arrays instead, by reusing domain `to_array()` methods, `ProductResource`, `AmazonImportStatus::to_array()` and similar.

## 2. Legend for the method table

**Side effects:**

- `R`: reads storage (DB, options, meta or files)
- `P`: pure (no I/O)
- `W`: writes
- `D`: destructive or irreversible delete
- `H`: outbound HTTP
- `Q`: consumes the Amazon Creators API daily quota (GuardedCatalog: 8640 per day, 864 reserved, at least 1 s between calls)
- `L`: long-running or batch work
- `S`: schedules or clears WP-Cron events

**Callers (entry points):**

- `Rest`: `src/Interface/Rest`
- `Admin`: server-rendered screens and templates
- `Cli`: WP-CLI
- `Cron`: `src/Interface/Cron`
- `Hooks`: `src/Interface/Hooks`, UpgradeHooks, activation
- `Front`: shortcode, filters, redirect, front templates
- `Block`: the block
- `Extension`: the `affibloom_ready` Api
- `Plugin.php`: closures inside the composition root
- `(via X)`: reached through other Application services
- `*(port)*`: the method is on an interface; it is called through implementations, which appear in their own rows

**"Reachable today?":**

- `Yes`: a logged-in user can trigger it through REST or an admin screen
- `Yes (front render / block editor)`: rendering only
- `Extension API only`: only third-party PHP can call it
- `NO - ...`: no UI or REST path exists
- `Internal only`: helper

## 3. Every public method in src/Application (334, constructors omitted)


### (root)

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `Lifecycle::activate` (Application/Lifecycle.php:43) | Records the version and the activation time, runs the pending steps, then rebuilds the rewrite rules. A failed step does not stop the activation: the next admin page runs it again and says why it failed. | `() : void` | W S (schema, rewrite flush) | Hooks; register_activation_hook | NO - cron/hook only (automatic) |
| `Lifecycle::deactivate` (Application/Lifecycle.php:56) | Clears every scheduled Affibloom event, so none runs while the plugin is off, then rebuilds the rewrite rules. | `() : void` | D(cron events) W | Hooks; register_deactivation_hook | NO - cron/hook only (automatic) |
| `Lifecycle::watch_version` (Application/Lifecycle.php:65) | After a zip with a new version replaced the plugin (no activation runs then): rebuilds the rewrite rules once and stores the version (Lasso's R27). | `() : void` | W | Hooks; Plugin/UpgradeHooks on load | NO - cron/hook only (automatic) |
| `PluginState::stored_version` *(port)* (Application/PluginState.php:20) | The plugin version this site last ran; '' before the first activation. | `() : string` | R | - (via Hooks) | NO - cron/hook only (automatic) |
| `PluginState::record_version` *(port)* (Application/PluginState.php:27) | Stores the running plugin version. | `(string $version) : void` | W | - (via Hooks) | NO - cron/hook only (automatic) |
| `PluginState::record_activation_time` *(port)* (Application/PluginState.php:32) | Stores the time of this activation. | `() : void` | W | - (via Hooks) | NO - cron/hook only (automatic) |
| `PluginState::flush_rewrite_rules` *(port)* (Application/PluginState.php:37) | Rebuilds the site's rewrite rules on the next request. | `() : void` | W | - (via Hooks) | NO - cron/hook only (automatic) |
| `Schedules::clear` *(port)* (Application/Schedules.php:20) | Removes every scheduled event of every Affibloom hook. | `() : void` | D(cron events) | - (via Hooks) | NO - cron/hook only (automatic) |

### Amazon

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `AmazonCatalog::verify` *(port)* (Application/Amazon/AmazonCatalog.php:28) | Validate's check (R21): asks Amazon for a new access token for the credentials, never a cached one. | `(Credentials $credentials) : void` | H | - (via Admin, Cli, Cron, Rest) | Yes |
| `AmazonCatalog::item` *(port)* (Application/Amazon/AmazonCatalog.php:38) | One item from a store (R9, R11), one ASIN per request as Lasso. | `(Credentials $credentials, Asin $asin, string $country) : CatalogItem` | H Q | Cli (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `AmazonCatalog::items` *(port)* (Application/Amazon/AmazonCatalog.php:50) | Up to ten items of one store in one request (C1Q6b; Amazon counts it once): the ones Amazon gave, by ASIN, and an ItemNotAccessible error for each it will not give. An ASIN not found is left out. | `(Credentials $credentials, array $asins, string $country) : array` | H Q | - (via Admin, Cli, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `AmazonCatalog::search` *(port)* (Application/Amazon/AmazonCatalog.php:61) | One page of a product search of a store (C1M; Lasso's search_items, R68): ten items a page, every category. | `(Credentials $credentials, string $keywords, int $page, string $country) : SearchPage` | H Q | - (via Cli, Cron, Rest) | Yes |
| `AmazonCatalog::raw` *(port)* (Application/Amazon/AmazonCatalog.php:73) | Amazon's answer for one item exactly as received (C1Q1, for recording real answers): status and body. | `(Credentials $credentials, Asin $asin, string $country, ?array $resources) : array` | H Q | Cli; wp affibloom amazon get --raw | NO - CLI only |
| `AmazonDataService::refresh_row` (Application/Amazon/AmazonDataService.php:65) | The scheduled refresh of one stored row (C1Q4b; Lasso's lasso_cron_update_amazon item, R39): fetches the item and stores Amazon's data only, never a product's name, image, description or features (D7). A newer answer keeps the... | `(string $asin, string $country, string $link) : bool` | H Q W | - (via Cron) | NO - cron/hook only (automatic) |
| `AmazonDataService::prefetch` (Application/Amazon/AmazonDataService.php:114) | Asks Amazon for up to ten items per store in one request each (C1Q6b) and keeps the answers for sync() and refresh_row(), so a job of many products spends a tenth of the requests. Items already kept are not asked again. | `(array $wanted) : void` | H Q (memo) | - (via Admin, Cron, Extension, Plugin.php, Rest) | Yes |
| `AmazonDataService::is_prefetched` (Application/Amazon/AmazonDataService.php:143) | Whether an item's answer is kept from prefetch(). | `(string $asin, string $country) : bool` | R | - (via Admin, Cron, Extension, Plugin.php, Rest) | Yes |
| `AmazonDataService::can_ask_amazon` (Application/Amazon/AmazonDataService.php:177) | Whether Amazon can be asked: the credentials are configured (R1, D4). The product page's Refresh and the bulk sync banner's button are enabled by it. | `() : bool` | R | Admin (via Cron, Extension, Plugin.php, Rest) | Yes |
| `AmazonDataService::usable` (Application/Amazon/AmazonDataService.php:185) | The credentials Amazon may be asked with: all four set (R1, D4) and not refused by Amazon (C1Q0); else null. The Amazon search (C1M) asks with them too. | `() : ?Credentials` | R | - (via Rest) | Yes |
| `AmazonDataService::sync` (Application/Amazon/AmazonDataService.php:199) | Bulk sync for one Amazon product with an ASIN (Lasso's sync_amazon_metadata_for_post, R44): the stored row for its ASIN and store when it has a name ("Amazon data already present."), else Amazon's answer, stored and read back.... | `(Product $product) : SyncOutcome` | H Q W | - (via Admin, Cron, Extension, Plugin.php, Rest) | Yes |
| `AmazonDataService::refresh` (Application/Amazon/AmazonDataService.php:274) | Refresh (R35): Amazon's current data for a product, stored; the product takes the image link, and Amazon's title when its name is a placeholder, and is saved. and whether a placeholder name was replaced. not configured, Amazon... | `(int $id) : array` | H Q W | Rest | Yes |
| `AmazonDataService::fill` (Application/Amazon/AmazonDataService.php:337) | A new Amazon product with Amazon's name and image, when Amazon's data can be had; else the product as it was. | `(Product $draft) : Product` | H Q W | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `AmazonDataService::on_link_changed` (Application/Amazon/AmazonDataService.php:366) | A product whose Primary URL now leads to another ASIN (C1O; Lasso's save_lasso_url, then apply_product_title_and_thumbnail_from_product_row, R33, D7): it takes the new item's image link always, unless a media library image is... | `(Product $product, bool $rename) : Product` | H Q W | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `AmazonDataService::keep` (Application/Amazon/AmazonDataService.php:412) | Stores an item Amazon gave elsewhere (a search result, C1M; Lasso's persist_amazon_product_from_selection, R71) when the store has no data for it yet and the item is complete, so the next add takes it and asks Amazon nothing... | `(CatalogItem $item, string $country) : void` | W | - (via Rest) | Yes |
| `AmazonDataService::stored_name` (Application/Amazon/AmazonDataService.php:428) | The name stored for a product's ASIN and store, or '' (R34; no request to Amazon). | `(Product $product) : string` | R | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `AmazonDataService::stored` (Application/Amazon/AmazonDataService.php:438) | The Amazon data stored for a product's ASIN and store, or null (C1Q5: the product page's Amazon Data card; no request to Amazon). | `(Product $product) : ?AmazonProduct` | R | Admin (via Cron, Extension, Plugin.php, Rest) | Yes |
| `AmazonSearchService::search` (Application/Amazon/AmazonSearchService.php:49) | One page of a search. Empty keywords ask Amazon nothing and give an empty page (the tab's check that the search can be used). | `(int $user, string $keywords, int $page) : SearchPage` | H Q W(transient) | Rest | Yes |
| `AmazonSearchService::selected` (Application/Amazon/AmazonSearchService.php:81) | The product links of selected search results, after storing their data where the store has none (R71; stored data is fuller than a search result, so it is kept). | `(int $user, array $asins) : array` | W | Rest | Yes |
| `AmazonSearchService::country` (Application/Amazon/AmazonSearchService.php:105) | The store searched: the Default Tracking ID's (Lasso's get_country_for_creators_api), else `us`. | `() : string` | R | Rest | Yes |
| `BannerDismissals::get` *(port)* (Application/Amazon/BannerDismissals.php:22) | The fingerprint a person dismissed, or ''. | `(int $user) : string` | R | - (via Admin, Cron, Extension, Plugin.php, Rest) | Yes |
| `BannerDismissals::set` *(port)* (Application/Amazon/BannerDismissals.php:30) | Remembers the fingerprint a person dismissed. | `(int $user, string $fingerprint) : void` | W(user meta) | - (via Admin, Cron, Extension, Plugin.php, Rest) | Yes |
| `BulkSyncService::pending_ids` (Application/Amazon/BulkSyncService.php:91) | The products the banner offers to sync, lowest ID first (the set a dismissal names). | `() : array` | R | Extension | Extension API only |
| `BulkSyncService::banner` (Application/Amazon/BulkSyncService.php:101) | The banner for a person, or null when it is hidden (R41): nothing is pending, or they dismissed this pending set. | `(int $user) : ?array` | R | Admin, Extension | Yes |
| `BulkSyncService::start` (Application/Amazon/BulkSyncService.php:120) | Starts a run with the pending products (Lasso's process(), R42-R43). | `() : array` | W S | Plugin.php, Rest | Yes |
| `BulkSyncService::status` (Application/Amazon/BulkSyncService.php:148) | How the last run stands, and how many products are pending now (Lasso's get_status_payload). While it is going, the job is woken too, as bulk add's progress does: a pass WordPress's spawn lock delayed runs while the banner... | `() : array` | R | Rest | Yes |
| `BulkSyncService::dismiss` (Application/Amazon/BulkSyncService.php:175) | Hides the banner for a person until the pending set changes (Lasso's dismiss_banner_for_user). | `(int $user) : void` | W(user meta) | Extension, Plugin.php, Rest | Yes |
| `BulkSyncService::process` (Application/Amazon/BulkSyncService.php:187) | One background pass: syncs products one at a time, saving the run after each and pausing a second between them, until none remain or the budget is spent; then wakes the job again if products remain. Nothing a product raises... | `() : void` | H Q W L S | Cron; add_action(AmazonBulkSyncCron::HOOK, [$sync, process]) | NO - cron/hook only (automatic) |
| `BulkSyncService::sync` (Application/Amazon/BulkSyncService.php:272) | One product (R44): not one, or not Amazon, is said so; an Amazon link without an ASIN is resolved first (an Amazon short link followed: its product link stored, or a search page's title given to a placeholder name); then... | `(int $id) : SyncOutcome` | H Q W | -; internal: process() | Internal only |
| `CatalogError::unavailable` (Application/Amazon/CatalogError.php:49) | Whether the service was unavailable (HttpError) rather than refusing (R21): stored data is then kept. | `() : bool` | P | - (via Admin, Cli, Rest) | Yes |
| `CredentialsService::stored` (Application/Amazon/CredentialsService.php:49) | The stored credentials, for the card (it prints the Partner tag and Version, never the other two). | `() : Credentials` | R | Admin, Cli | Yes |
| `CredentialsService::refusal` (Application/Amazon/CredentialsService.php:56) | Why and when Amazon refused the stored credentials, or null (C1Q0): the card and the command say it. | `() : ?Refusal` | R | Admin, Cli, Rest | Yes |
| `CredentialsService::state` (Application/Amazon/CredentialsService.php:64) | What the card says (D4): Not set up, Refused by Amazon (C1Q0), Saved (not validated), or Validated for the current country. | `() : CredentialsState` | R | Admin, Rest | Yes |
| `CredentialsService::validate` (Application/Amazon/CredentialsService.php:86) | Validate (R19-R22, D3): checks the typed values (a blank Credential ID or Secret means the stored one) by asking Amazon for a token. On success the four values and the country are saved with their signature, and nothing else.... | `(array $input, string $country) : CredentialsState` | H W | Rest | Yes |
| `CredentialsService::save` (Application/Amazon/CredentialsService.php:114) | Save Changes on the Amazon tab, after the tab's settings (the country among them) were saved: stores the four values (blank Credential ID or Secret keeps the stored one), then validates them when they are configured and not... | `(array $input) : ?string` | W (+H when validating) | Rest | Yes |
| `CredentialsService::default_country` (Application/Amazon/CredentialsService.php:162) | The saved Default Tracking ID country: the store the catalogue command asks by default. | `() : string` | R | Cli | NO - CLI only |
| `GuardedCatalog::verify` (Application/Amazon/GuardedCatalog.php:72) | Validate's token check, inside the wait and the pace (not counted: a token is not a catalogue request). | `(Credentials $credentials) : void` | H W(ledger) | Rest; via AmazonCatalog port: CredentialsService::validate (POST amazon/validate, settings save) | Yes |
| `GuardedCatalog::item` (Application/Amazon/GuardedCatalog.php:84) | One item, inside the wait, the pace and the quota. | `(Credentials $credentials, Asin $asin, string $country) : CatalogItem` | H Q W(ledger) | Cli, Cron, Rest; via AmazonCatalog port: AmazonDataService refresh/fill/sync, link checks, CLI | Yes |
| `GuardedCatalog::items` (Application/Amazon/GuardedCatalog.php:97) | Up to ten items in one request, inside the wait, the pace and the quota (counted once, as Amazon counts it). | `(Credentials $credentials, array $asins, string $country) : array` | H Q W(ledger) | Cron, Rest; via AmazonCatalog port: AmazonDataService::prefetch (bulk sync, price refresh) | Yes |
| `GuardedCatalog::search` (Application/Amazon/GuardedCatalog.php:110) | One search page, inside the wait, the pace and the quota (a catalogue request, so it counts). | `(Credentials $credentials, string $keywords, int $page, string $country) : SearchPage` | H Q W(ledger) | Rest; via AmazonCatalog port: AmazonSearchService (GET amazon/search) | Yes |
| `GuardedCatalog::raw` (Application/Amazon/GuardedCatalog.php:124) | Amazon's answer as received, inside the wait, the pace and the quota. | `(Credentials $credentials, Asin $asin, string $country, ?array $resources) : array` | H Q W(ledger) | Cli; via AmazonCatalog port, CLI only | NO - CLI only |
| `GuardedCatalog::left_today` (Application/Amazon/GuardedCatalog.php:131) | Item calls left today (UTC) under the quota. | `() : int` | R | - (via Cron) | NO - cron/hook only (automatic) |
| `LinkHealth::found` *(port)* (Application/Amazon/LinkHealth.php:25) | Amazon gave the item: out of stock (`000`) or in stock (any open issue is resolved, R57). | `(string $asin, string $country, bool $in_stock) : void` | W | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `LinkHealth::not_found` *(port)* (Application/Amazon/LinkHealth.php:33) | Amazon does not know the item (`404`). | `(string $asin, string $country) : void` | W | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `PriceRefreshService::enabled` (Application/Amazon/PriceRefreshService.php:84) | Whether the hourly event should be scheduled: "Update Amazon pricing daily" is on (R37). | `() : bool` | R | Cron; AmazonRefreshCron::schedule on init | NO - cron/hook only (automatic) |
| `PriceRefreshService::tick` (Application/Amazon/PriceRefreshService.php:92) | The hourly event: starts a run with Lasso's batch of the due rows and does its first pass. Nothing while switched off or without usable credentials, and nothing new while a run is still going. | `() : void` | H Q W L S | Cron; AmazonRefreshCron hourly hook | NO - cron/hook only (automatic) |
| `PriceRefreshService::process` (Application/Amazon/PriceRefreshService.php:117) | One background pass: refreshes the run's rows one a second until none remain or the budget is spent, then wakes the next pass. An Amazon failure, or anything a row raises, ends the run. | `() : void` | H Q W L S | Cron; AmazonRefreshCron PASS hook | NO - cron/hook only (automatic) |
| `SearchResults::remember` *(port)* (Application/Amazon/SearchResults.php:26) | Keeps a page's items with the ones the person was shown before. | `(int $user, array $items) : void` | W(transient) | - (via Rest) | Yes |
| `SearchResults::find` *(port)* (Application/Amazon/SearchResults.php:34) | A result the person was shown, or null. | `(int $user, string $asin) : ?CatalogItem` | R | - (via Rest) | Yes |
| `SyncOutcome::static succeeded` (Application/Amazon/SyncOutcome.php:46) | It worked. | `(string $reason) : self` | P | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `SyncOutcome::static skipped` (Application/Amazon/SyncOutcome.php:53) | Not an Amazon product: nothing to do (Lasso counts it skipped). | `() : self` | P | - (via Admin, Cron, Extension, Plugin.php, Rest) | Yes |
| `SyncOutcome::static failed` (Application/Amazon/SyncOutcome.php:62) | It did not work. | `(string $reason) : self` | P | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `SyncOutcome::static throttled` (Application/Amazon/SyncOutcome.php:71) | Amazon asked to wait (C1Q6b): not an outcome of the product, which waits; the run resumes after the wait. | `(int $seconds) : self` | P | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `TrackingIdLearning::learn` (Application/Amazon/TrackingIdLearning.php:34) | Learns tags. | `(array $tags) : array` | W(settings) | Hooks; TrackingIdHooks on affibloom_link_index_indexed | NO - cron/hook only (automatic) |

### Box

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `BoxBuilder::build` (Application/Box/BoxBuilder.php:110) | The view of one Single box. R12, R18); null is Single. | `(Product $product, DisplaySettings $display, Settings $settings, BoxOverrides $overrides, int $post_id = 0, ?BoxFields $fields = null, ?AmazonProduct $amazon = null, ?DisplayType $type = null) : BoxView` | R | Block, Rest (via Front) | Yes |
| `BoxBuilder::picture` (Application/Box/BoxBuilder.php:470) | The picture (R17, the parts that exist yet): the product's image, else the site's default thumbnail, else Affibloom's own. The structured data reads it too (SchemaMarkup, Task 20D). | `(Product $product, Settings $settings) : string` | R | Front | Yes (front render / block editor) |
| `BoxField::lines` (Application/Box/BoxField.php:56) | The value's non-empty lines (R30, R32, R34). | `() : array` | P | Front; templates/front/partials/fields.php | Yes (front render / block editor) |
| `BoxView::as_family` (Application/Box/BoxView.php:90) | A copy drawn by another template (the shortcode's lone button or image, F31 A10). | `(LayoutFamily $family) : self` | P | - (via Front, Rest) | Yes |
| `BoxView::with_inline` (Application/Box/BoxView.php:99) | A copy with a text link's or an inline value's data (F31 R11, A40). | `(array $inline) : self` | P | - (via Front, Rest) | Yes |
| `BoxView::with_buttons` (Application/Box/BoxView.php:108) | A copy with other buttons (the lone secondary button, F31 A34). | `(array $buttons) : self` | P | - (via Front, Rest) | Yes |
| `BoxView::with_anchor` (Application/Box/BoxView.php:117) | A copy with another container `id` (the shortcode's deterministic anchor, F31 D5). | `(string $anchor) : self` | P | - (via Front, Rest) | Yes |
| `BoxView::without_theme` (Application/Box/BoxView.php:124) | A copy without the theme's class (the lone button with a theme name outside the 8, F30 D10). | `() : self` | P | - (via Front, Rest) | Yes |
| `BoxView::compact` (Application/Box/BoxView.php:131) | A compact grid card (F30 R13, N1): no description, features or fields (its disclosure is already gone, as_card()). | `() : self` | P | - (via Front, Rest) | Yes |
| `BoxView::as_card` (Application/Box/BoxView.php:148) | A grid's card (F30 R16, R17): no container id of its own and no disclosure (the grid prints one after its cards; Lasso hides a card's by CSS), the wrapper saying so. | `() : self` | P | Rest (via Front) | Yes |
| `RepointResolver::product` (Application/Box/RepointResolver.php:39) | The published product a box with this ID draws, or null. | `(int $id) : ?Product` | R | Block, Front (via Rest) | Yes |
| `SchemaBuilder::static build` (Application/Box/SchemaBuilder.php:34) | The schema. | `(string $name, string $image, string $price, string $currency, string $rating, array $pros, array $cons, string $author, bool $review, bool $pros_cons) : array` | P | Front | Yes (front render / block editor) |

### Clicks

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `ClickInput::static from_body` (Application/Clicks/ClickInput.php:43) | The click a body describes, or null. | `(string $body) : ?self` | P | Rest | Yes |
| `ClickReport::totals_for` (Application/Clicks/ClickReport.php:37) | Each product's clicks in the last 30 days, 0 for none (the Dashboard's column, Task 34A). | `(array $product_ids, int $now) : array` | R | Admin, Rest | Yes |
| `ClickReport::total` (Application/Clicks/ClickReport.php:52) | All published products' clicks in the last 30 days (the Dashboard's Clicks (30 days), U9; Task 34B). | `(int $now) : int` | R | Admin | Yes |
| `ClickReport::by_location` (Application/Clicks/ClickReport.php:63) | Each location's clicks in the last 30 days, 0 for none (the Locations tab's Clicks, F12 R11 replaced; Task 34C). | `(array $location_ids, int $now) : array` | R | - (via Admin, Rest) | Yes |
| `ClickReport::static since` (Application/Clicks/ClickReport.php:78) | The first day counted. | `(int $now) : string` | R | - (via Admin, Plugin.php, Rest) | Yes |
| `ClickRetention::run` (Application/Clicks/ClickRetention.php:35) | Removes the rows of days older than 400 days. | `(int $now) : void` | D L | Cron; ClickRetentionCron on LinkCheckCron::DAILY | NO - cron/hook only (automatic) |
| `ClickTracker::track` (Application/Clicks/ClickTracker.php:45) | Counts the click, or ignores it; whether it was counted. | `(ClickInput $click, int $now, string $user_agent, string $reader) : bool` | W | Rest | Yes |
| `PostDirectory::is_public` *(port)* (Application/Clicks/PostDirectory.php:23) | Whether the post is published and public. | `(int $post_id) : bool` | R | - (via Rest) | Yes |
| `RepeatGuard::first` *(port)* (Application/Clicks/RepeatGuard.php:26) | Whether this is the first such click in the last 30 seconds; it is remembered for the next 30. | `(string $key) : bool` | W(transient) | - (via Rest) | Yes |

### Cloak

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `CloakResolver::product_for` (Application/Cloak/CloakResolver.php:37) | The product, or null. | `(string $slug) : ?Product` | R | Front | Yes (front render / block editor) |
| `CloakResolver::sends_to` (Application/Cloak/CloakResolver.php:48) | The product whose link an address sends readers to (F24 D3, the user's decision of 2026-11-24; deviation 165): a retired product that points at a published one sends them there, as Lasso's repoint does for its boxes; any other... | `(Product $product) : Product` | R | Front | Yes (front render / block editor) |
| `CloakResolver::product_for_variant` (Application/Cloak/CloakResolver.php:59) | The product a permalink variant's key belongs to, or null (F27 R18). | `(string $key) : ?Product` | R | Front | Yes (front render / block editor) |

### Dashboard

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `SavedViewService::list` (Application/Dashboard/SavedViewService.php:34) | This editor's views. | `(int $user) : SavedViews` | R | Admin, Extension, Rest | Yes |
| `SavedViewService::save` (Application/Dashboard/SavedViewService.php:45) | Saves a view, replacing the one with its ID or adding it. | `(int $user, SavedView $view) : SavedViews` | W(user meta) | Extension, Rest | Yes |
| `SavedViewService::delete` (Application/Dashboard/SavedViewService.php:60) | Deletes a view. One that is not there is refused, as Lasso's delete answers "Saved view not found." (Task 13J; F19 R15, D14), so a view deleted in another tab is reported instead of looking deleted here. | `(int $user, string $id) : SavedViews` | D(user meta) | Rest | Yes |

### Display

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `AiTextService::find` (Application/Display/AiTextService.php:35) | The stored text, or null. | `(string $prompt, string $format) : ?string` | R | Extension, Front | Yes (front render / block editor) |
| `AiTextService::store` (Application/Display/AiTextService.php:52) | Keeps a text for a prompt and format (Lasso's cached text, brought by the migrator; Task LM5); an empty prompt or text is not kept. | `(string $prompt, string $format, string $text) : void` | W | Extension | Extension API only |
| `DisplayPresentation::static wrapper` (Application/Display/DisplayPresentation.php:83) | The wrapper's attributes, in Lasso's order, ending with `style`. the box's hides and a product's own Show Price, R28, R60); null: the switches. | `(DisplayConfig $config, int $columns, bool $disclosure_shown, ?array $hidden = null) : array` | P | Rest (via Block, Front) | Yes |
| `DisplayPresentation::static root` (Application/Display/DisplayPresentation.php:123) | The page's `:root` block (F5 R43; Lasso's Helper::build_lasso_display_css_root_block): the same properties as a wrapper's, for the boxes' own CSS and the editor's Custom CSS, which key on them. Lasso takes the colours from the... | `(DisplayConfig $config, int $columns, bool $important) : string` | P | Front, Rest | Yes |
| `DisplaySettingsService::current` (Application/Display/DisplaySettingsService.php:53) | Every display type's configuration, as the screen and the box see it: Price that was never saved follows Show Price (requirements B5a). | `() : DisplaySettings` | R | Admin, Block, Extension, Front, Rest | Yes |
| `DisplaySettingsService::config` (Application/Display/DisplaySettingsService.php:69) | One display type's configuration, as current() describes it. | `(DisplayType $type) : DisplayConfig` | R | Admin, Front, Rest (via Block) | Yes |
| `DisplaySettingsService::reset` (Application/Display/DisplaySettingsService.php:76) | Every display type back to Lasso's factory defaults (Reset Settings). | `() : void` | W (all types to defaults) | Rest | Yes |
| `DisplaySettingsService::update_type` (Application/Display/DisplaySettingsService.php:88) | Saves one display type's theme, colours and labels, elements, density and layout, and the grid's column count. An invalid colour or label keeps the one it had. | `(DisplayType $type, array $input) : array` | W | Extension, Rest | Yes |
| `DisplaySettingsService::preview` (Application/Display/DisplaySettingsService.php:102) | The settings as the screen's unsaved values would make them, without saving (F5 R96, D11: the Display preview), Price that was never saved following Show Price, as current() gives them. | `(DisplayType $type, array $input) : DisplaySettings` | P | Rest | Yes |
| `PreviewProduct::static in_grid` (Application/Display/PreviewProduct.php:64) | How many samples a Grid preview draws (R95): one per column, at most the three samples. | `(int $columns) : int` | P | Rest | Yes |
| `PreviewProduct::static in_list` (Application/Display/PreviewProduct.php:71) | How many samples a List preview draws (R95): all three. | `() : int` | P | Rest | Yes |
| `PreviewProduct::static product` (Application/Display/PreviewProduct.php:81) | A sample product. | `(string $images, int $sample = 0) : Product` | P | Rest | Yes |
| `PreviewProduct::static overrides` (Application/Display/PreviewProduct.php:106) | Lasso's attributes for a sample (R95): Single draws Pros & Cons, Grid does not. | `(string $theme, bool $grid, int $sample = 0) : BoxOverrides` | P | Rest | Yes |

### Fields

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `FieldsService::all` (Application/Fields/FieldsService.php:50) | The whole library, for drawing a product's fields with their names and types. | `() : FieldLibrary` | R | Admin, Extension, Plugin.php, Rest | Yes |
| `FieldsService::library` (Application/Fields/FieldsService.php:64) | One page of the "Add from library" tab: the fields a product can take, which leaves out the six that comparison tables fill (F26 R24, D2); or a table's (F25 R27, Task T6): every field, those already in the table left out. | `(string $search, int $page, int $per_page = self::PER_PAGE, bool $table = false, array $exclude = array()) : FieldPage` | R | Rest | Yes |
| `FieldsService::list` (Application/Fields/FieldsService.php:74) | One page of the Fields list (F26 R7-R9): every field, searched by name, with how many products have each. | `(string $search, int $page) : FieldListing` | R | Admin, Rest | Yes |
| `FieldsService::create` (Application/Fields/FieldsService.php:87) | "Create Field": a new definition, stored. It is not added to any product: Lasso's dialog then shows the library, where the editor adds it. | `(string $name, string $type, string $description) : Field` | W | Extension, Plugin.php, Rest | Yes |
| `FieldsService::get` (Application/Fields/FieldsService.php:103) | One field, or null when there is none (a field's page, F26 R12). | `(int $id) : ?Field` | R | Admin, Extension, Plugin.php, Rest | Yes |
| `FieldsService::usage_of` (Application/Fields/FieldsService.php:112) | How many products have this field, in any status: what the Delete This Field button and rule go by. | `(int $id) : int` | R | Admin | Yes |
| `FieldsService::products_using` (Application/Fields/FieldsService.php:123) | One page of the Links tab (F26 R20, D7): the published products that have the field, by name, ten a page. The total is what the tab's number shows. | `(int $id, int $page) : ProductPage` | R | Admin | Yes |
| `FieldsService::edit` (Application/Fields/FieldsService.php:150) | Saves a field's Details (F26 R15-R17). A built-in field takes only its title; the kind and the description in the request are ignored (D4). A created field takes all three, and a changed kind touches no product's value. | `(int $id, string $name, string $type, string $description) : Field` | W | Extension, Rest | Yes |
| `FieldsService::delete` (Application/Fields/FieldsService.php:180) | Deletes a field, never a built-in one and never one a product has (F26 R18, D5): the server checks at this moment, where Lasso's checks nothing. No stored value is left behind to be orphaned. | `(int $id) : void` | D (permanent) | Rest | Yes |
| `FieldsService::fields` (Application/Fields/FieldsService.php:201) | A product's fields, or null when it is not a published product. | `(int $product) : ?ProductFields` | R | Admin, Extension, Rest | Yes |
| `FieldsService::attach` (Application/Fields/FieldsService.php:212) | Adds a field to a product (nothing changes if it has it already). | `(int $product, int $field) : ?ProductFields` | W | Extension, Rest | Yes |
| `FieldsService::update` (Application/Fields/FieldsService.php:232) | Saves a product's fields as the editor left them: order, values and toggles. | `(int $product, array $rows) : ?ProductFields` | W | Extension, Rest | Yes |
| `FieldsService::detach` (Application/Fields/FieldsService.php:244) | Removes a field from a product. | `(int $product, int $field) : ?ProductFields` | W | Rest | Yes |

### Groups

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `GroupService::list` (Application/Groups/GroupService.php:44) | One page of the list, newest first, searched by name with spaces as wildcards (R2). | `(SearchTerm $term, int $page, int $per_page = self::PER_PAGE) : GroupPage` | R | Admin, Rest | Yes |
| `GroupService::id_by_slug` (Application/Groups/GroupService.php:54) | The ID of the group with this slug, or null: a typed `[affibloom type="grid" group="…"]` in the editor's shortcode box (F4 R7, Task 24C), whose block keeps the group's ID. | `(string $slug) : ?int` | R | Extension, Rest (via Front) | Yes |
| `GroupService::all` (Application/Groups/GroupService.php:63) | Every group by name, for the picker. | `() : array` | R | Admin, Extension, Plugin.php, Rest | Yes |
| `GroupService::get` (Application/Groups/GroupService.php:72) | One group with its published products counted, or null when there is none. | `(int $id) : ?Group` | R | Admin, Block, Plugin.php, Rest (via Front, Hooks) | Yes |
| `GroupService::choose_filter` (Application/Groups/GroupService.php:87) | The Group filter to use for a value that came from an address or a saved view: all groups (0) and "Not in Groups" (-1) as they are, a group's ID only while the group exists, else all groups (F23 edge case 5). | `(int $value) : int` | R | Admin, Rest | Yes |
| `GroupService::create` (Application/Groups/GroupService.php:102) | Makes a group (R7). The name is required and may not repeat (D3); the description may be empty. | `(string $name, string $description) : Group` | W | Extension, Plugin.php, Rest | Yes |
| `GroupService::update` (Application/Groups/GroupService.php:123) | Changes a group's name and description; the slug is kept (R7). | `(int $id, string $name, string $description) : Group` | W | Extension, Rest | Yes |
| `GroupService::delete` (Application/Groups/GroupService.php:144) | Deletes a group, never one that has products (R8, D4): the server checks the published products at this moment. | `(int $id) : void` | D (permanent) | Rest (via Admin, Front, Hooks, Plugin.php) | Yes |
| `GroupService::members` (Application/Groups/GroupService.php:160) | A group's products in the group's order (D12). | `(int $id) : array` | R | Admin, Extension, Rest (via Front, Hooks, Plugin.php) | Yes |
| `GroupService::shown` (Application/Groups/GroupService.php:181) | The products a group display shows (F30 R6, R15; D2): the group's published products in its order, or newest first (by ID, Lasso's `p.ID DESC`), the first `limit` of them; none for an unknown group. | `(string $slug, ?int $limit, bool $latest) : array` | R | - (via Front, Rest) | Yes |
| `GroupService::has_member` (Application/Groups/GroupService.php:200) | Whether a product is in a group. | `(int $id, int $product) : bool` | R | Rest | Yes |
| `GroupService::add` (Application/Groups/GroupService.php:213) | Puts a product in a group, last (R20). | `(int $id, int $product) : Product` | W | Extension, Rest | Yes |
| `GroupService::remove` (Application/Groups/GroupService.php:234) | Takes products out of a group; the products stay (R18, D6). | `(int $id, array $products) : void` | W | Extension, Rest | Yes |
| `GroupService::reorder` (Application/Groups/GroupService.php:254) | Stores the order the editor made by dragging or with the Move buttons (R19, D7): the members, ranked by the list sent, so an ID that is not a member is ignored and a member left out comes last. | `(int $id, array $ids) : void` | W | Extension, Rest | Yes |
| `GroupService::resolve` (Application/Groups/GroupService.php:268) | Turns what the picker sent into group IDs (R14): a whole number is a group that exists, a name finds the group of that name or makes one. A group that does not exist, or a name WordPress refuses, is left out (edge case 4). | `(array $values) : array` | W (creates groups for names) | -; internal: set_for_product()/append() | Internal only |
| `GroupService::set_for_product` (Application/Groups/GroupService.php:286) | Makes a product's groups exactly these (R14): new ones are joined last, dropped ones leave their order. | `(int $product, array $values) : void` | W (may create groups) | Rest | Yes |
| `GroupService::append` (Application/Groups/GroupService.php:306) | Adds products to groups and keeps the ones they have (R23). | `(array $products, array $values) : int` | W (may create groups) | Rest | Yes |
| `GroupService::for_products` (Application/Groups/GroupService.php:331) | The groups of each product on a page, by name, in one query (R16). | `(array $products) : array` | R | Admin, Plugin.php, Rest | Yes |

### Icons

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `IconService::all` (Application/Icons/IconService.php:41) | The icon set. The first read on a site imports the icons its CSS defines and stores them, so a later change of that CSS does not silently change the list (F28 analysis, "Data"). | `() : IconSet` | R (W on first read: imports site CSS icons) | Admin, Front, Plugin.php | Yes |
| `IconService::add` (Application/Icons/IconService.php:61) | Adds an icon at the end of the set; returns it. | `(string $name, string $url, int $attachment) : Icon` | W | Rest | Yes |
| `IconService::remove` (Application/Icons/IconService.php:75) | Removes an icon added in Affibloom. | `(string $css_class) : void` | D | Rest | Yes |
| `SiteIcons::found` *(port)* (Application/Icons/SiteIcons.php:24) | The site's icons, in the order its CSS defines them, each marked imported. | `() : array` | R | - (via Admin, Front, Plugin.php, Rest) | Yes |

### Jobs

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `CpuGuard::busy` (Application/Jobs/CpuGuard.php:37) | Whether the server is too busy for a batch now. | `() : bool` | R | Cron | NO - cron/hook only (automatic) |
| `CpuGuard::static spacing` (Application/Jobs/CpuGuard.php:49) | Seconds between a job's chained batches: the Cron interval's hours (0-3). | `(SettingsRepository $settings) : int` | R | - (via Cli, Cron, Rest) | Yes |
| `DueJobs::run_due` (Application/Jobs/DueJobs.php:36) | Runs the due events, up to the limit. | `(int $now) : array` | L (runs due cron events) | Rest; POST jobs/run-due (only when WP-Cron looks broken) | Yes |
| `JobSlots::run` (Application/Jobs/JobSlots.php:36) | Runs the work in a free slot, or at once while the limit is off. | `(callable $work) : bool` | L (runs closure) | Cron | NO - cron/hook only (automatic) |
| `ScheduledEvents::due` *(port)* (Application/Jobs/ScheduledEvents.php:24) | The events of these hooks due by the given time, the oldest first. | `(array $hooks, int $now) : array` | R | - (via Rest) | Yes |
| `ScheduledEvents::run` *(port)* (Application/Jobs/ScheduledEvents.php:32) | Runs one event now, as WP-Cron would: a recurring one is scheduled again, a single one removed, then its hook fires. | `(array $event) : void` | L (runs a cron event) | - (via Rest) | Yes |

### LinkHealth

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `AlertDismissals::until` *(port)* (Application/LinkHealth/AlertDismissals.php:30) | Until when the bar stays closed; 0 when it was never closed. | `(int $product_id, string $bar) : int` | R | Extension (via Admin, Plugin.php, Rest) | Yes |
| `AlertDismissals::close` *(port)* (Application/LinkHealth/AlertDismissals.php:39) | Closes the bar until the given time. | `(int $product_id, string $bar, int $until) : void` | W | Extension (via Admin, Plugin.php, Rest) | Yes |
| `AmazonLinkHealth::found` (Application/LinkHealth/AmazonLinkHealth.php:40) | Amazon gave the item. | `(string $asin, string $country, bool $in_stock) : void` | W | Cron, Rest; via LinkHealth port from AmazonDataService (refresh REST, bulk sync, price refresh) | Yes |
| `AmazonLinkHealth::not_found` (Application/LinkHealth/AmazonLinkHealth.php:50) | Amazon does not know the item. | `(string $asin, string $country) : void` | W | Cron, Rest; via LinkHealth port from AmazonDataService | Yes |
| `AmazonProductCheck::is_configured` *(port)* (Application/LinkHealth/AmazonProductCheck.php:22) | Whether the product API can be asked (credentials configured and not refused). | `() : bool` | R | - (via Admin, Cli, Cron, Plugin.php, Rest) | Yes |
| `AmazonProductCheck::status` *(port)* (Application/LinkHealth/AmazonProductCheck.php:31) | What the product API says about the item: a certain 200, 000 (no stock) or 404 (not found), or no check when the API could not be asked. | `(string $asin, string $country) : CheckResult` | H Q | - (via Cli, Cron, Rest) | Yes |
| `CatalogProductCheck::is_configured` (Application/LinkHealth/CatalogProductCheck.php:39) | Whether the product API can be asked: all four credentials set and not refused by Amazon (C1 D4, C1Q0). | `() : bool` | R | Cli, Cron; via AmazonProductCheck port (LinkCheckService) | NO - cron/CLI/hook only |
| `CatalogProductCheck::status` (Application/LinkHealth/CatalogProductCheck.php:49) | What the product API says about the item. | `(string $asin, string $country) : CheckResult` | H Q | Cli, Cron; via AmazonProductCheck port (LinkCheckService) | NO - cron/CLI/hook only |
| `IssueLinksExport::rows` (Application/LinkHealth/IssueLinksExport.php:71) | The CSV's rows, the header first, in the list's order. | `(SearchTerm $term, LinkKind $link_kind, int $group, AlertListing $listing, Placement $placement = Placement::Any, TableFilter $tables = TableFilter::Any) : Generator` | R | Rest | Yes |
| `IssueLinksExport::static row` (Application/LinkHealth/IssueLinksExport.php:106) | One product's row, unguarded. | `(Product $product, ?LinkIssue $issue, array $groups, string $fields, int $locations) : array` | R | -; internal: rows() | Internal only |
| `LinkCheckJobStatus::progress` (Application/LinkHealth/LinkCheckJobStatus.php:32) | The pass's progress while it runs. | `() : ?JobProgress` | R | Rest; via JobStatus port -> JobBoard -> GET jobs | Yes |
| `LinkCheckService::start_pass` (Application/LinkHealth/LinkCheckService.php:75) | Starts the day's pass: rows of deleted products go, every covered product is queued and the first batch is scheduled. Nothing happens when the day's pass already ran. | `(string $day) : bool` | W D(rows of deleted products) S | Cron; LinkCheckCron::start (daily) / catch_up on admin_init | NO - cron/hook only (automatic) |
| `LinkCheckService::resume` (Application/LinkHealth/LinkCheckService.php:95) | Gives a pass that lost its chain its next batch back. WP-Cron removes an event before running it, so a batch whose request dies (a slow merchant, a worker killed) leaves the pass with work and nothing queued until the next... | `(bool $batch_waiting) : bool` | S | Cron; LinkCheckCron::catch_up (admin_init) | NO - cron/hook only (automatic) |
| `LinkCheckService::run_batch` (Application/LinkHealth/LinkCheckService.php:110) | Runs one batch: the queue first, then the second checks that are due; schedules the next batch. | `(int $limit = self::BATCH_SIZE, float $budget = self::BUDGET) : void` | H Q W L S | Cron; LinkCheckCron::batch via JobSlots | NO - cron/hook only (automatic) |
| `LinkCheckService::check_product` (Application/LinkHealth/LinkCheckService.php:152) | Checks one covered product now and stores the result. | `(int $product_id) : ?LinkIssue` | H Q W | Cron; LinkCheckCron::product (scheduled after a product save) | NO - cron/hook only (automatic) |
| `LinkCheckService::check` (Application/LinkHealth/LinkCheckService.php:164) | Checks one covered product now, stores the result and says what happened (Task 32A). | `(int $product_id) : ?CheckOutcome` | H Q W | Cli; wp affibloom check-links --product | NO - CLI only |
| `LinkCheckService::run_all` (Application/LinkHealth/LinkCheckService.php:185) | Runs the whole pass now, ignoring the once-a-day rule (D19: `wp affibloom check-links --all`). | `() : Generator` | H Q W L | Cli; wp affibloom check-links --all | NO - CLI only |
| `LinkCheckService::record` (Application/LinkHealth/LinkCheckService.php:203) | Files what C1's Amazon refresh learned about a product (R17; C1E, C1H): its code counts at once, as any answer of the product API. | `(int $product_id, string $url, string $issue_type) : ?LinkIssue` | W | Cron, Rest; from AmazonDataService (refresh REST, bulk sync, price refresh) | Yes |
| `LinkCheckService::resolve_out_of_stock` (Application/LinkHealth/LinkCheckService.php:215) | An item back in stock clears out of stock on every product of its ASIN in that store (R17: Lasso's resolve_product_out_of_stock); their other issues stay. | `(string $asin, string $country) : int` | W | -; NO CALLER anywhere (dead) | NO CALLER (dead) |
| `LinkCheckService::amazon_api` (Application/LinkHealth/LinkCheckService.php:231) | Whether Amazon products are checked (the product API is configured; D7). | `() : bool` | R | -; NO CALLER anywhere (dead) | NO CALLER (dead) |
| `LinkIssueQuery::for_products` (Application/LinkHealth/LinkIssueQuery.php:70) | Each product's Alert cell. | `(array $product_ids) : array` | R | Admin, Plugin.php, Rest | Yes |
| `LinkIssueQuery::listing` (Application/LinkHealth/LinkIssueQuery.php:92) | The list's Alert sort and tab as asked for. | `(string $order, string $tab) : AlertListing` | R | Admin, Plugin.php, Rest | Yes |
| `LinkIssueQuery::counts` (Application/LinkHealth/LinkIssueQuery.php:109) | The tabs' counts (F11 R24, D15, D16, D7): broken and out-of-stock products, and those with Link Opportunities, in the list as searched and filtered (the tab itself aside), whether the first day's checks may still change them,... | `(SearchTerm $term, LinkKind $link_kind, int $group = 0, int $post_id = 0, Placement $placement = Placement::Any, TableFilter $tables = TableFilter::Any) : array` | R | Admin, Rest | Yes |
| `LinkIssueQuery::notices` (Application/LinkHealth/LinkIssueQuery.php:132) | The product page's bars (F11 R29, D7, D14, D17; Task 31C): broken, and out of stock once its grace days have passed, each unless closed within the last 7 days; and, for an Amazon product while the Amazon API is not connected,... | `(int $product_id, bool $amazon) : array` | R | Admin | Yes |
| `LinkIssueQuery::dismiss` (Application/LinkHealth/LinkIssueQuery.php:152) | Closes a product page's bar for 7 days (R29). | `(int $product_id, string $bar) : int` | W | Plugin.php, Rest | Yes |
| `LinkStatusChecker::status` *(port)* (Application/LinkHealth/LinkStatusChecker.php:24) | What the link answered. | `(string $url) : CheckResult` | H | - (via Cli, Cron, Rest) | Yes |
| `ProductLinkChecks::last_saved` *(port)* (Application/LinkHealth/ProductLinkChecks.php:25) | When the product was last saved; null when that is not known. | `(int $product_id) : ?DateTimeImmutable` | R | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `ProductLinkChecks::schedule` *(port)* (Application/LinkHealth/ProductLinkChecks.php:32) | Schedules the product's link check to run now, in the background. | `(int $product_id) : void` | S | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |

### LinkIndex

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `ContentSource::read` *(port)* (Application/LinkIndex/ContentSource.php:25) | The host and its HTML by source, or null when the post is not indexed (missing, another type, a status outside D6's, a revision). | `(int $host_id) : ?HostContent` | R | - (via Admin, Cli, Cron, Hooks, Plugin.php, Rest) | Yes |
| `DisplayResolver::product` (Application/LinkIndex/DisplayResolver.php:40) | The display's product ID (0 when none). | `(DisplayCandidate $display) : int` | R | - (via Cli, Cron, Hooks, Plugin.php, Rest) | Yes |
| `DisplayResolver::reference` (Application/LinkIndex/DisplayResolver.php:62) | "group:<term id>" for a display of an existing group, "table:<id>" for one of an existing table, else null. | `(DisplayCandidate $display) : ?string` | R | - (via Cli, Cron, Hooks, Plugin.php, Rest) | Yes |
| `Hosts::ids` *(port)* (Application/LinkIndex/Hosts.php:22) | Every indexed post's ID, in ID order. | `() : array` | R | - (via Cli, Cron, Plugin.php, Rest) | Yes |
| `Hosts::changed_since` *(port)* (Application/LinkIndex/Hosts.php:30) | The indexed posts changed since a time, in ID order (the daily pass, Task 35F). | `(string $gmt) : array` | R | - (via Cli, Cron, Plugin.php, Rest) | Yes |
| `LinkIndexBuildingNotice::notices` (Application/LinkIndex/LinkIndexBuildingNotice.php:37) | The notice while a rebuild runs, else none. | `(string $page) : array` | R | Admin; via NoticeProvider port -> NoticeBoard | Yes |
| `LinkIndexJobStatus::progress` (Application/LinkIndex/LinkIndexJobStatus.php:31) | The rebuild's progress while it runs. | `() : ?JobProgress` | R | Rest; via JobStatus port -> JobBoard -> GET jobs | Yes |
| `LinkIndexRebuild::run_inline` (Application/LinkIndex/LinkIndexRebuild.php:51) | Indexes every post, or the one given, in this request, and says what was found. | `(int $post_id = 0, bool $dry_run = false) : LinkIndexStats` | R W L (dry-run: R) | Cli; wp affibloom links rebuild [--post] [--dry-run] | NO - CLI only |
| `LinkIndexRebuild::start` (Application/LinkIndex/LinkIndexRebuild.php:68) | Starts a full background rebuild (R15). False when one is already running (35G's "A rebuild is already running."). | `() : bool` | W S | Cron, Plugin.php, Rest; POST link-index/rebuild; LinkIndexCron::start; settings scan_* change closure | Yes |
| `LinkIndexRebuild::next_batch` (Application/LinkIndex/LinkIndexRebuild.php:84) | Indexes the next batch of a running rebuild and schedules the one after; finishes the run after the last. | `() : bool` | W L S | Cron; LinkIndexCron::batch via JobSlots | NO - cron/hook only (automatic) |
| `LinkIndexRebuild::daily` (Application/LinkIndex/LinkIndexRebuild.php:111) | The daily pass (R21): rows of posts that are no longer indexed go; posts changed in the last day are indexed. | `() : void` | W D(stale rows) L | Cron; LinkIndexCron::daily | NO - cron/hook only (automatic) |
| `LinkIndexRebuild::static batch_size` (Application/LinkIndex/LinkIndexRebuild.php:128) | Lasso's batch size (R16): up to 500 posts, half of them, between 100 and 250; more, a fifth, between 200 and 500. | `(int $total) : int` | P | -; internal | Internal only |
| `LinkIndexStatus::figures` (Application/LinkIndex/LinkIndexStatus.php:37) | The figures: status (idle, running), done, total, eta (seconds, null before the first batch), last_updated (UTC, '' when never) and links_indexed. | `(int $now) : array` | R | Admin, Rest | Yes |
| `LinkIndexer::index` (Application/LinkIndex/LinkIndexer.php:55) | Indexes a post: its rows now (stored unless a dry run), or null when the post is not indexed (its rows removed unless a dry run). | `(int $host_id, bool $dry_run = false) : ?array` | W D(old rows) (dry-run: R) | Hooks, Plugin.php (via Cli, Cron, Rest) | Yes |
| `LinkScanner::scan` *(port)* (Application/LinkIndex/LinkScanner.php:26) | The links. | `(string $html) : array` | P | - (via Cli, Cron, Hooks, Plugin.php, Rest) | Yes |
| `LinkScanner::displays` *(port)* (Application/LinkIndex/LinkScanner.php:34) | The displays (R27, deviation 146: Affibloom's shortcode and block only), blocks first, then shortcodes. | `(string $html) : array` | P | - (via Cli, Cron, Hooks, Plugin.php, Rest) | Yes |
| `ProductResolver::resolve` (Application/LinkIndex/ProductResolver.php:50) | The product's ID, or 0 when the link is no product's. | `(string $url) : int` | R | - (via Cli, Cron, Hooks, Plugin.php, Rest) | Yes |
| `RenderedLinks::for_host` (Application/LinkIndex/RenderedLinks.php:52) | A host's links. | `(int $host_id) : array` | R | Front | Yes (front render / block editor) |

### Locations

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `LocationCounts::of` (Application/Locations/LocationCounts.php:35) | Each product's count, 0 for a product used nowhere. | `(array $product_ids) : array` | R | Admin, Rest | Yes |
| `LocationCounts::known` (Application/Locations/LocationCounts.php:49) | Whether the counts are known: a full index has finished at least once (D21; Lasso's 24 hours after publishing is not copied, as Affibloom indexes a post when it is saved). | `() : bool` | R | Admin, Rest | Yes |
| `LocationPreview::of` (Application/Locations/LocationPreview.php:39) | The location, whether it is a display, and a link's paragraph; null when the row is gone (the index was rebuilt). | `(int $row_id) : ?array` | R | Rest | Yes |
| `LocationService::page` (Application/Locations/LocationService.php:39) | One page of the posts that use the product. | `(int $product_id, string $search, string $order, int $page) : LocationPage` | R | Admin, Rest | Yes |
| `LocationService::clicks` (Application/Locations/LocationService.php:50) | Each place's clicks in the last 30 days on this page (F12 AC13, Locations D25; Task 34C). | `(LocationPage $page, int $now) : array` | R | Admin, Rest | Yes |

### Logs

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `LogFiles::newest` *(port)* (Application/Logs/LogFiles.php:27) | The newest log of a type, as text, or '' when there is none. | `(LogType $type) : string` | R(file) | Admin; LogsScreen::render (Settings > Logs) | Yes |
| `LogFiles::prune` *(port)* (Application/Logs/LogFiles.php:35) | Deletes the logs older than KEEP_DAYS. | `(int $now) : int` | D(files) | Hooks; LogHooks on LinkCheckCron::DAILY | NO - cron/hook only (automatic) |
| `LoggedCatalog::verify` (Application/Logs/LoggedCatalog.php:42) | Checks the credentials. | `(Credentials $credentials) : void` | H W(log) | Rest; decorator inside GuardedCatalog (same reach) | Yes |
| `LoggedCatalog::item` (Application/Logs/LoggedCatalog.php:53) | One item. | `(Credentials $credentials, Asin $asin, string $country) : CatalogItem` | H Q W(log) | Cli, Cron, Rest; decorator inside GuardedCatalog (same reach) | Yes |
| `LoggedCatalog::items` (Application/Logs/LoggedCatalog.php:68) | Up to ten items of one store. | `(Credentials $credentials, array $asins, string $country) : array` | H Q W(log) | Cron, Rest; decorator inside GuardedCatalog (same reach) | Yes |
| `LoggedCatalog::search` (Application/Logs/LoggedCatalog.php:85) | One page of a search. | `(Credentials $credentials, string $keywords, int $page, string $country) : SearchPage` | H Q W(log) | Rest; decorator inside GuardedCatalog (same reach) | Yes |
| `LoggedCatalog::raw` (Application/Logs/LoggedCatalog.php:98) | An item's raw answer. | `(Credentials $credentials, Asin $asin, string $country, ?array $resources) : array` | H Q W(log) | Cli; via AmazonCatalog port, CLI only | NO - CLI only |
| `Logger::write` *(port)* (Application/Logs/Logger.php:27) | Writes one line. | `(LogType $type, string $message, bool $force = false) : void` | W(file) | Hooks (via Cli, Cron, Rest); LogHooks + LoggedCatalog + others | Yes |

### Monetize

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `AffiliateDetector::create_products` (Application/Monetize/AffiliateDetector.php:50) | Makes products for detected links without one (F35 R13, R14, D5; C2 AC1, AC2, AC8; Task C2C): through the add path, so a link that already is a product is reused (a trashed one is published again), a new one is named as a... | `(int $limit, Closure $still_on) : int` | H W L | Cron; AutoDetectCron::run | NO - cron/hook only (automatic) |
| `AffiliateDetector::detect` (Application/Monetize/AffiliateDetector.php:77) | Records a post's network links. | `(array $rows) : int` | W | Hooks; AutoDetectHooks on affibloom_link_index_indexed | NO - cron/hook only (automatic) |
| `AmazonImport::run` (Application/Monetize/AmazonImport.php:50) | One run. | `(int $limit, Closure $still_on, ?Closure $progress = null) : array` | H Q W L | Cron; AmazonImportCron::run | NO - cron/hook only (automatic) |
| `AmazonImportStatusService::card` (Application/Monetize/AmazonImportStatusService.php:53) | Settings → Amazon's "Amazon import status" card (R33; Task AM5): the status while Auto-Monetization is on. | `() : ?AmazonImportStatus` | R | Admin | Yes |
| `AmazonImportStatusService::general` (Application/Monetize/AmazonImportStatusService.php:62) | Settings → General's figures in the Link Index card (R34, D21; Task AM5), under R32's rule. | `(int $now) : ?AmazonImportStatus` | R | Admin | Yes |
| `AmazonImportStatusService::dashboard_notice` (Application/Monetize/AmazonImportStatusService.php:78) | The Dashboard's notice (R32; Task AM5): the import idle or complete, in the first 24 hours after activation, with more placements indexed than Dashboard links, and not dismissed for these counts. | `(int $user, int $now) : ?AmazonImportStatus` | R | Admin | Yes |
| `AmazonImportStatusService::status` (Application/Monetize/AmazonImportStatusService.php:111) | The status now. | `() : AmazonImportStatus` | R | Rest | Yes |
| `AmazonImportStatusService::notice` (Application/Monetize/AmazonImportStatusService.php:130) | The notice for a person, or null (R30): only with Auto-Monetization on, while the import has work, and not after they dismissed these counts. | `(int $user) : ?AmazonImportStatus` | R | Admin | Yes |
| `AmazonImportStatusService::dismiss` (Application/Monetize/AmazonImportStatusService.php:144) | Hides the notice for a person until the counts change (R35). | `(int $user) : void` | W(user meta) | Plugin.php, Rest | Yes |
| `AmazonShortLinks::resolve` (Application/Monetize/AmazonShortLinks.php:39) | The Amazon product page a short link leads to, or null when it is not (yet) known. | `(string $short_url) : ?string` | R | - (via Cron) | NO - cron/hook only (automatic) |
| `AmazonShortLinks::made` (Application/Monetize/AmazonShortLinks.php:60) | Records the product a short link's destination became. | `(string $short_url, int $product) : void` | W | - (via Cron) | NO - cron/hook only (automatic) |

### Opportunities

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `ContentExport::count` (Application/Opportunities/ContentExport.php:49) | How many anchors the file would hold (R58): the button is off at 0. | `(OpportunityQuery $query, ContentFilter $filter, int $now) : int` | R | Admin, Rest | Yes |
| `ContentExport::rows` (Application/Opportunities/ContentExport.php:62) | The file's lines: the header row, then each anchor's cells, guarded. The posts are read once in Content's order; their links, categories and stored content a chunk of posts at a time, each post's content parsed once. | `(OpportunityQuery $query, ContentFilter $filter, int $now) : Generator` | R L (generator, CSV) | Rest | Yes |
| `IntroBoxes::shows` (Application/Opportunities/IntroBoxes.php:36) | Whether a box is shown. | `(string $box) : bool` | R | Admin | Yes |
| `IntroBoxes::hide` (Application/Opportunities/IntroBoxes.php:47) | Closes a box for good; an unknown name changes nothing. | `(string $box) : void` | W | Rest | Yes |
| `IntroBoxes::reset` (Application/Opportunities/IntroBoxes.php:61) | Brings every closed box back (F38 R35; Task ON5): Lasso's `?reseteducation` on an opportunities page. | `() : void` | W | Admin | Yes |
| `OpportunityService::assign` (Application/Opportunities/OpportunityService.php:46) | Monetize (R64-R69, N1-A; Task O10): the link prints the product's link, `target` and `rel` at render time and counts as tied everywhere; the stored post does not change. A link tied by its own address is the post's to change... | `(int $row, int $product_id) : string` | W | Rest | Yes |
| `OpportunityService::unassign` (Application/Opportunities/OpportunityService.php:72) | Unmonetize (R72, N1-A; Task O10): the assignment is cleared, so readers see the stored link again; the post is indexed again, so the link is tied by its own address if it has one. A link tied by its own address is turned back... | `(int $row) : string` | W (reindexes post) | Rest | Yes |
| `OpportunityService::host_of` (Application/Opportunities/OpportunityService.php:93) | The post a row of the index is in, for the routes' `edit_post` check (D20); 0 when the row is gone. | `(int $row) : int` | R | Rest | Yes |
| `OpportunityService::dismiss` (Application/Opportunities/OpportunityService.php:104) | Dismisses an opportunity (R44-R46, D12): the row leaves Link Opportunities, the product tab and their counts, and stays dismissed across rescans (D10). Domains, Detected Links, Content and a post's links still list it. | `(int $row) : bool` | W | Plugin.php, Rest | Yes |
| `OpportunityService::restore` (Application/Opportunities/OpportunityService.php:114) | Brings a dismissed opportunity back: the notice's Undo (D11). | `(int $row) : bool` | W | Rest | Yes |
| `OpportunityService::links` (Application/Opportunities/OpportunityService.php:123) | One page of Link Opportunities. | `(OpportunityQuery $query) : OpportunityPage` | R | Admin, Rest | Yes |
| `OpportunityService::per_product` (Application/Opportunities/OpportunityService.php:135) | Each Dashboard row's opportunity count, the lightbulb's number (R52-R54, D13; Task O8): distinct posts on the Opportunities tab, rows on the others, as Lasso. | `(array $product_ids, bool $by_hosts) : array` | R | Admin, Rest | Yes |
| `OpportunityService::domains` (Application/Opportunities/OpportunityService.php:144) | One page of Domain Opportunities (R17-R19; Task O2). | `(OpportunityQuery $query) : OpportunityPage` | R | Admin, Rest | Yes |
| `OpportunityService::domain_links` (Application/Opportunities/OpportunityService.php:154) | One page of Detected Links for a domain (R20; Task O2). | `(string $domain, OpportunityQuery $query) : OpportunityPage` | R | Admin, Rest | Yes |
| `OpportunityService::content` (Application/Opportunities/OpportunityService.php:165) | One page of Content Opportunities (R24-R26; Task O3); Min link clicks reads F12's last 30 days (D17). | `(OpportunityQuery $query, ContentFilter $filter, int $now) : OpportunityPage` | R | Admin, Rest | Yes |
| `OpportunityService::post_links` (Application/Opportunities/OpportunityService.php:175) | One page of a post's links (R29-R31; Task O4). | `(int $post, OpportunityQuery $query) : OpportunityPage` | R | Admin, Rest | Yes |

### Products

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `BackgroundJob::dispatch` *(port)* (Application/Products/BackgroundJob.php:23) | Makes sure the job runs soon, or after a delay (C1Q6b: Amazon's wait). Calling it again while it is waiting does no harm. | `(int $delay = 0) : void` | S | Cron (via Admin, Cli, Extension, Plugin.php, Rest) | Yes |
| `BulkAddJobStatus::progress` (Application/Products/BulkAddJobStatus.php:33) | The run's progress while it is going. | `() : ?JobProgress` | R | Rest; via JobStatus port -> JobBoard -> GET jobs | Yes |
| `BulkAddService::start` (Application/Products/BulkAddService.php:60) | Starts a run with the first ten non-blank lines. | `(array $lines) : int` | W S | Plugin.php, Rest | Yes |
| `BulkAddService::progress` (Application/Products/BulkAddService.php:83) | How the run stands. While it is going, the job is woken too: a run that WordPress's spawn lock delayed, or whose next pass no visitor has triggered, finishes while the editor watches. | `() : array` | R S(wakes job) | Rest | Yes |
| `BulkAddService::process` (Application/Products/BulkAddService.php:104) | One background pass: adds links one at a time, saving the run after each, until none remain or the budget is spent; then wakes the job again if links remain. A link handled twice (two passes at once) is a duplicate the second... | `() : void` | H Q W L S | Cron; add_action(BulkAddCron::HOOK) | NO - cron/hook only (automatic) |
| `GeniusCleanupSchedule::next` *(port)* (Application/Products/GeniusCleanupSchedule.php:22) | Queues a run for the geni.us products below this ID, now; 0 starts from the newest. | `(int $before) : void` | S | - (via Cron, Rest) | Yes |
| `GeniusCleanupSchedule::cancel` *(port)* (Application/Products/GeniusCleanupSchedule.php:27) | Removes any queued run. | `() : void` | D(cron event) | - (via Cron, Rest) | Yes |
| `GeniusCleanupService::switched` (Application/Products/GeniusCleanupService.php:49) | The Amazon tab was saved: only a change of the switch acts, as Lasso compares it with the stored value. | `(bool $before, bool $after) : void` | S | Rest; SettingsRestController::save_tab (amazon tab) | Yes |
| `GeniusCleanupService::run` (Application/Products/GeniusCleanupService.php:65) | One run: the next ten geni.us products below $before are saved again; ten of them queue the next run. | `(int $before) : void` | H W L S | Cron; GeniusCleanupCron | NO - cron/hook only (automatic) |
| `LinkNormaliser::tagged` (Application/Products/LinkNormaliser.php:44) | An Amazon link with the site's tag rule applied (Lasso's get_amazon_product_url with $monetize): the tag whitelist and the Amazon variants' tags, "Shorten Amazon links"; short and protected links are left as they are. | `(AmazonUrl $amazon, Settings $settings) : AffiliateUrl` | P | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `LinkNormaliser::typed` (Application/Products/LinkNormaliser.php:55) | A link as typed: a bare ASIN becomes the product link in the Default Tracking ID country's store (Tasks 12E, GF2), anything else a link with `https://` added where it has no scheme (Lasso's add_https). | `(string $input) : AffiliateUrl` | P | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `LinkNormaliser::follows` (Application/Products/LinkNormaliser.php:69) | Whether a link is stored as where it leads rather than as typed: an Amazon short link (Task 12D), and a geni.us link while "Keep geni.us formatting" is off (Lasso's remove_genius_cloaking_from_url). | `(AffiliateUrl $url, Settings $settings) : bool` | P | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `LinkNormaliser::primary` (Application/Products/LinkNormaliser.php:103) | A Primary URL as the add flow stores it (F1 requirements 9, S7): followed when `follows()` says so, then the site's tag rule when it leads to Amazon. One request at most, and only for a link that is followed. | `(AffiliateUrl $typed, Settings $settings) : NormalizedLink` | H (one request when followed) | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `LinkNormaliser::button` (Application/Products/LinkNormaliser.php:118) | A button's link as Lasso stores `second_btn_url` (save_lasso_url 1152-1160, 1383; F1 requirements 9 S4, F29 D5): trimmed; a geni.us link becomes where it leads unless "Keep geni.us formatting" is on; `https://` added; an... | `(string $raw) : string` | H (geni.us follow) | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `LinkResolver::resolve` (Application/Products/LinkResolver.php:50) | In Lasso's order, each step ending the search: 1. a destination embedded in the link names it after that destination's site, with no request; 2. an Amazon store link is never requested; 3. otherwise one request, following... | `(AffiliateUrl $url) : ResolvedLink` | H | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `PageFetcher::fetch` *(port)* (Application/Products/PageFetcher.php:23) | The page the link ends at, or null when there was no answer (no connection, a time-out, too many redirects). | `(string $url) : ?FetchedPage` | H | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `ProductInput::changes` (Application/Products/ProductInput.php:88) | Clean values for Product::with(), only for the fields present. | `(array $input) : array` | P | - (via Admin, Cron, Extension, Hooks, Plugin.php, Rest) | Yes |
| `ProductInput::static icon_markup` (Application/Products/ProductInput.php:244) | Lasso's save_scalar_icon_markup: `<script>` and `<style>` blocks go with their content, then only icon spans stay. | `(mixed $value) : string` | P | Rest | Yes |
| `ProductService::list` (Application/Products/ProductService.php:88) | One page of the Dashboard list, most recently changed first. | `(SearchTerm $term, LinkKind $link_kind, int $page, int $per_page, int $group = 0, int $post_id = 0, ?AlertListing $alerts = null, Placement $placement = Placement::Any, ListOrder $order = new ListOrder(), TableFilter $tables = TableFilter::Any) : ProductPage` | R | Admin, Rest | Yes |
| `ProductService::count` (Application/Products/ProductService.php:95) | How many products the library holds, whatever is being searched for. | `() : int` | R | Admin, Rest | Yes |
| `ProductService::get` (Application/Products/ProductService.php:106) | The published product with this ID, or null (the product page, Task 14A). A product named exactly "Amazon" takes the name stored for its ASIN and store, and keeps it (Lasso renames it while reading it, R34; C1C). | `(int $id) : ?Product` | R (W: renames a product named "Amazon") | Admin, Extension, Plugin.php, Rest (via Cron) | Yes |
| `ProductService::delete` (Application/Products/ProductService.php:125) | Delete This Link on the product page (Task 17A; F1 requirements 11, X3, D33): the product is deleted for good, as Lasso's lasso_delete_post( id, true ). Only a published product can be deleted, and only while no post uses it... | `(int $id) : void` | D (permanent) | Rest | Yes |
| `ProductService::trash` (Application/Products/ProductService.php:145) | Delete on the Dashboard's selection bar (Task 17B; F1 requirements 11, X7, D33, D39): each published product among the IDs goes to the trash, once; an ID that is not one (gone, already trashed, another post type) is skipped,... | `(array $ids) : array` | D (trash, reversible in WP) | Extension, Rest | Yes |
| `ProductService::update` (Application/Products/ProductService.php:184) | Save Changes on the product page: the fields sent are cleaned by Lasso's rules (Task 15A) and a Primary URL by the add flow's (Task 15B), then stored on the same product, all or nothing; a field not sent keeps its stored... | `(int $id, array $input) : Product` | W S(link check) (+H on URL change) | Extension, Rest (via Cron) | Yes |
| `ProductService::check` (Application/Products/ProductService.php:222) | What Save Changes would refuse in these fields, nothing stored (the extension API's check_product, Task 25A): field => reason code, empty when every field is accepted. | `(array $input) : array` | R | Extension | Extension API only |
| `ProductService::import` (Application/Products/ProductService.php:243) | A product copied from another plugin's record (the extension API's import_product, Task 26A): the fields cleaned by Save Changes' rules and stored as given. Unlike adding a link, nothing is requested, no other product is... | `(array $input) : Product` | W | Extension | Extension API only |
| `ProductService::preview` (Application/Products/ProductService.php:334) | The product as the page's unsaved form would make it, for its live preview (F5 R100-R102, D11; Task 14E): the same changes Save applies, nothing stored. The link stays the stored one (the preview's links are inert) and a... | `(int $id, array $input) : Product` | R | Rest | Yes |
| `ProductService::repoint` (Application/Products/ProductService.php:498) | "This Product Already Exists" → Confirm (Lasso's lasso_confirm_repoint_merge, F1 requirements 9 S10, D14): this product is retired in favour of the one that has the link. Lasso's checks first, in its order: two different... | `(int $from, int $to, string $url) : Product` | W D(retires source) | Rest | Yes |
| `ProductService::create_from_url` (Application/Products/ProductService.php:553) | "Add A New Link" with one link (Lasso_Affiliate_Link::lasso_add_a_new_link): - a published product with the same link is returned instead of a new one (is_lasso_url_exist with check_duplicate_link on, its default and the live... | `(string $input, bool $cloaking_off = false) : AddedLink` | H Q W | Rest (via Cron, Hooks, Plugin.php) | Yes |

### Schema

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `RepairState::get` *(port)* (Application/Schema/RepairState.php:22) | The repairs so far and the time of the last one. | `() : array` | R | - (via Hooks) | NO - cron/hook only (automatic) |
| `RepairState::save` *(port)* (Application/Schema/RepairState.php:30) | Records a repair. | `(int $count, int $last) : void` | W | - (via Hooks) | NO - cron/hook only (automatic) |
| `Schema::recreate` *(port)* (Application/Schema/Schema.php:22) | Creates every table, or adds what its definition has and the table lacks. | `() : array` | W(DDL) | - (via Hooks) | NO - cron/hook only (automatic) |
| `TableRepair::after_error` (Application/Schema/TableRepair.php:50) | Logs an SQL error on an Affibloom table and repairs the tables when it can cure it and the limit allows. | `(string $error, string $query) : bool` | W(DDL) W(log) | Hooks; SqlErrorWatch at shutdown | NO - cron/hook only (automatic) |

### Settings

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `DetectionChoices::post_types` *(port)* (Application/Settings/DetectionChoices.php:24) | The post types that can be chosen: every public-or-not type except the always-scanned ones and Lasso's excluded list (F9 R25). | `() : array` | R | Admin (via Extension, Rest) | Yes |
| `DetectionChoices::custom_fields` *(port)* (Application/Settings/DetectionChoices.php:31) | The ACF fields that can be chosen; empty when ACF is not active (F9 R26). | `() : array` | R | Admin (via Extension, Rest) | Yes |
| `DetectionChoices::has_acf` *(port)* (Application/Settings/DetectionChoices.php:36) | Whether ACF is active, so the card shows its second field. | `() : bool` | R | Admin | Yes |
| `LinkDefaultsService::apply_to_all` (Application/Settings/LinkDefaultsService.php:44) | Sets one switch on every product, whatever its status. | `(string $key, bool $value) : int` | W (every product) | Rest | Yes |
| `SettingsService::current` (Application/Settings/SettingsService.php:152) | The current settings. | `() : Settings` | R | Admin, Extension, Rest | Yes |
| `SettingsService::tabs` (Application/Settings/SettingsService.php:161) | Tab keys, in display order. | `() : array` | R | Admin | Yes |
| `SettingsService::saves` (Application/Settings/SettingsService.php:170) | Whether the settings REST route saves this tab: the shown tabs and the hidden pages' (Logs, Task TL3). | `(string $tab) : bool` | R | Rest | Yes |
| `SettingsService::update_tab` (Application/Settings/SettingsService.php:182) | Saves the fields of one tab. Invalid values keep their old value. | `(string $tab, array $input) : array` | W (+S rebuild when scan_* change) | Rest | Yes |
| `SettingsService::import` (Application/Settings/SettingsService.php:196) | A tab saved from another plugin's values (the extension API's save_settings, Task 26C): the values given, and every switch of the tab not given at its current value, so a switch is never turned off by being left out; the... | `(string $tab, array $values) : array` | W | Extension | Extension API only |
| `SettingsService::set_tracking_id` (Application/Settings/SettingsService.php:286) | Sets the tracking ID alone, by the Amazon tab's rule: the product page's offer to save a link's tag as the site's (Lasso's amazon-url-detected notice, lasso_save_amazon_tracking_id; Task 14D). Every other setting stays as it... | `(string $id) : bool` | W | Rest | Yes |
| `SettingsService::reset_tab` (Application/Settings/SettingsService.php:303) | Puts every field of one tab back to its default, as Lasso's Reset Settings does for the Display tab. Keys shared with another tab (show_disclosure is also on General) are reset with it, as in Lasso. | `(string $tab) : void` | W | Rest | Yes |

### Shell

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `JobBoard::running` (Application/Shell/JobBoard.php:31) | The jobs that are running now. | `() : array` | R | Rest; GET jobs | Yes |
| `JobStatus::progress` *(port)* (Application/Shell/JobStatus.php:22) | How the job stands while it runs; null when it is not running. | `() : ?JobProgress` | R | - (via Rest) | Yes |
| `NoticeBoard::for_page` (Application/Shell/NoticeBoard.php:36) | The notices for a page. | `(string $page) : array` | R | Admin; templates/admin/partials/header.php | Yes |
| `NoticeProvider::notices` *(port)* (Application/Shell/NoticeProvider.php:26) | The notices to show now, on this page; none when its condition does not hold. | `(string $page) : array` | R | Admin, Hooks | Yes |
| `SetupFlag::get` *(port)* (Application/Shell/SetupFlag.php:20) | The state. | `() : string` | R | - (via Admin, Plugin.php, Rest) | Yes |
| `SetupFlag::set` *(port)* (Application/Shell/SetupFlag.php:27) | Stores the state. | `(string $state) : void` | W | - (via Admin, Plugin.php, Rest) | Yes |
| `SetupState::on_activation` (Application/Shell/SetupState.php:40) | At activation: due when the site has no Affibloom settings and the wizard was never due. | `(bool $configured) : void` | W | Plugin.php | NO - cron/hook only (automatic) |
| `SetupState::take_first_visit` (Application/Shell/SetupState.php:49) | Whether this visit should open the wizard; true once only, so it never opens by itself again. | `() : bool` | W | Admin | Yes |
| `SetupState::finish` (Application/Shell/SetupState.php:61) | The wizard was finished (Go to Dashboard). | `() : void` | W | Rest | Yes |
| `TourState::done` *(port)* (Application/Shell/TourState.php:21) | Whether the tour was ended with Done or Skip. | `() : bool` | R | Admin, Extension | Yes |
| `TourState::finish` *(port)* (Application/Shell/TourState.php:26) | Ends the tour for every user. | `() : void` | W | Extension, Rest | Yes |
| `UpdateAvailableNotice::notices` (Application/Shell/UpdateAvailableNotice.php:33) | The notice, or none. | `(string $page) : array` | R | Admin; via NoticeProvider port -> NoticeBoard | Yes |
| `UpdateSource::available` *(port)* (Application/Shell/UpdateSource.php:20) | Whether an update is listed and the current user may update plugins. | `() : bool` | R | - (via Admin) | Yes |
| `UpdateSource::update_url` *(port)* (Application/Shell/UpdateSource.php:25) | WordPress's own link that updates the plugin (with its nonce). | `() : string` | R | - (via Admin) | Yes |

### Shortcode

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `DisplayPreload::content` (Application/Shortcode/DisplayPreload.php:37) | Loads what the content's single boxes will draw. | `(string $content) : void` | R (memo) | Front | Yes (front render / block editor) |
| `ShortcodeRenderer::table` (Application/Shortcode/ShortcodeRenderer.php:92) | A comparison table (F25 R43-R51; Task T12): `id` (or the preview's `table_id`); `theme` overrides the table's (empty: the table's); `data_nosnippet="enable"`; `anchor_id`. Each product is drawn from its Single box view, so its... | `(DisplayRequest $request, int $number, int $post_id) : ?TableReaderView` | R | Front, Rest | Yes |
| `ShortcodeRenderer::grid` (Application/Shortcode/ShortcodeRenderer.php:178) | A group shown as a grid (F30 R13-R19, R55, R61; D5, D16, D17; N1): the group's shown products as Single boxes in the Grid settings (compact ones without description and fields), in rows of `columns` with classic settings, each... | `(DisplayRequest $request, int $number, int $post_id) : GridView` | R | Front, Rest | Yes |
| `ShortcodeRenderer::gallery` (Application/Shortcode/ShortcodeRenderer.php:219) | A group shown as an image gallery (F30 R25, R26; D3, D9): the group's shown products as lone images (the gallery's `image_url` on each; the alt text the product's name, as Lasso's), in rows of `columns` (2-5, else 4), inside... | `(DisplayRequest $request, int $number, int $post_id) : GridView` | R | Front | Yes (front render / block editor) |
| `ShortcodeRenderer::list` (Application/Shortcode/ShortcodeRenderer.php:247) | A group shown as a list (F30 R21-R23; D6, D7): the group's shown products as list cards in the List settings, each with the shortcode's per-box values (not its `tracking_id` or `anchor_id`) and its own disclosure; the list's... | `(DisplayRequest $request, int $number, int $post_id) : ListView` | R | Front, Rest | Yes |
| `ShortcodeRenderer::view` (Application/Shortcode/ShortcodeRenderer.php:389) | The box's view, or null when no product draws (R14). | `(DisplayRequest $request, int $number, int $post_id) : ?BoxView` | R | Front | Yes (front render / block editor) |
| `TableCell::static labelled` (Application/Shortcode/TableCell.php:60) | Whether a field's name label shows (R48, R49): a rating's when it is not the Primary Rating and the header row is off, or with Show Field Name; a price's in a Vertical table only; the image, the name and the buttons never; any... | `(Field $field, bool $horizontal, bool $show_headers, bool $show_field_name) : bool` | P | - (via Front, Rest) | Yes |

### Tables

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `TableService::list` (Application/Tables/TableService.php:66) | One page of the Tables list (R8). | `(SearchTerm $term, int $page, int $per_page = TablePage::PER_PAGE, bool $newest = false) : TablePage` | R | Admin, Rest | Yes |
| `TableService::create` (Application/Tables/TableService.php:77) | Creates a table (R12; Task T2). | `(string $name, TableStyle $style) : Table` | W | Plugin.php, Rest | Yes |
| `TableService::get` (Application/Tables/TableService.php:86) | One table, or null (Task T3). | `(int $id) : ?Table` | R | Admin, Plugin.php (via Front, Rest) | Yes |
| `TableService::update` (Application/Tables/TableService.php:101) | The builder's settings saved at once (R14, R15, D4; Task T3): any of title, style, theme, show_headers, show_field_name. The write must carry the stored revision; a blank title is refused; the revision moves on.... | `(int $id, int $revision, array $changes) : ?Table` | W | Rest | Yes |
| `TableService::add_product` (Application/Tables/TableService.php:116) | A product added last (R18-R22; Task T4): the first brings the starting layout; each cell starts with the product's value (TableValues); its badge starts as the product's own badge. moved on since the editor's copy. | `(int $id, int $revision, int $product) : ?Table` | W | Rest | Yes |
| `TableService::add_group` (Application/Tables/TableService.php:153) | A group's products added last, in the group's order (R24, D6; Task T5): its published products, each as Add Product adds one; those already in the table are skipped rather than added twice. copy. | `(int $id, int $revision, int $group) : ?Table` | W | Rest | Yes |
| `TableService::set_badge` (Application/Tables/TableService.php:192) | A product's badge (R21; Task T4). product is not in the table. | `(int $id, int $revision, int $product, string $badge) : ?Table` | W | Rest | Yes |
| `TableService::remove_product` (Application/Tables/TableService.php:206) | A product and its cells taken out (R23; Task T4). product is not in the table. | `(int $id, int $revision, int $product) : ?Table` | W | Rest | Yes |
| `TableService::add_line` (Application/Tables/TableService.php:219) | An empty row or column (R25; Task T6). `empty_group`. | `(int $id, int $revision) : ?Table` | W | Rest | Yes |
| `TableService::remove_group` (Application/Tables/TableService.php:232) | A whole row taken out (R33; Task T6). | `(int $id, int $revision, string $group) : ?Table` | W | Rest | Yes |
| `TableService::add_field` (Application/Tables/TableService.php:247) | A field added to a row or column for every product, each filled from its product (R28, R22, D7; Task T6). copy; the table's own refusals (R28). | `(int $id, int $revision, string $group, int $field) : ?Table` | W | Rest | Yes |
| `TableService::remove_field` (Application/Tables/TableService.php:277) | A field taken out of a row or column (R31, D7; Task T6); its values are kept. | `(int $id, int $revision, string $group, int $field) : ?Table` | W | Rest | Yes |
| `TableService::set_value` (Application/Tables/TableService.php:292) | One cell's value (R30, D11; Tasks T6-T8), cleaned by the caller for the field's kind. | `(int $id, int $revision, int $product, int $field, string $value) : ?Table` | W | Rest | Yes |
| `TableService::set_button` (Application/Tables/TableService.php:310) | A button cell's text and address (R35, D11; Task T8). The Primary Button goes to the product's link, so its address stays the one the cell has; the Secondary's is the one typed. Text is needed, and a Secondary's address too.... | `(int $id, int $revision, int $product, int $field, string $text, string $url) : ?Table` | W | Rest | Yes |
| `TableService::order` (Application/Tables/TableService.php:341) | A new order of the products, the rows or columns, or one cell's fields (R36-R38; Task T9). `group_missing`. | `(int $id, int $revision, array $order) : ?Table` | W | Rest | Yes |
| `TableService::move_field` (Application/Tables/TableService.php:374) | A field moved to another row or column (R39; Task T9). `field_missing`, `group_missing`. | `(int $id, int $revision, string $from, int $field, string $to, int $position) : ?Table` | W | Rest | Yes |
| `TableService::field` (Application/Tables/TableService.php:383) | A field of the library, or null (the cell's kind, for cleaning its value). | `(int $id) : ?Field` | R | Plugin.php, Rest | Yes |
| `TableService::builder` (Application/Tables/TableService.php:394) | What the builder draws besides the table (D5): each field the table shows (name, kind), each product's name and, for an Amazon product, its live price (R29: shown read only; Task T7). | `(Table $table) : array` | R | Admin, Rest | Yes |
| `TableService::untitled` (Application/Tables/TableService.php:477) | The name field's placeholder for a table not yet named (R14). | `() : string` | R | Admin | Yes |
| `TableService::count` (Application/Tables/TableService.php:484) | How many tables there are ("Search All <n> Tables"). | `() : int` | R | Admin | Yes |
| `TableService::places` (Application/Tables/TableService.php:496) | One page of the posts a table is used in (R40, D13; Task T10), six a page as Lasso's dialog shows them. table is gone. | `(int $id, int $page) : ?array` | R | Rest | Yes |
| `TableService::clone` (Application/Tables/TableService.php:521) | A copy of a table (R10, D8; Task T11), and the list page it appears on (the last: the list runs oldest first). | `(int $id) : ?array` | W | Rest | Yes |
| `TableService::delete` (Application/Tables/TableService.php:541) | Deletes a table that no content shows (R41, D12; Task T11); the locations are counted at this moment. | `(int $id) : bool` | D (permanent) | Rest | Yes |
| `TableService::remove_product_everywhere` (Application/Tables/TableService.php:560) | A product deleted for good leaves every table it was in, with its values (R60, D15; Task T17). Each table moves on a revision, so an open builder is told it changed. | `(int $product) : int` | W | Hooks; TableProductHooks on deleted_post | NO - cron/hook only (automatic) |
| `TableService::locations` (Application/Tables/TableService.php:575) | Each listed table's Locations count (R11). | `(TablePage $page) : array` | R | Admin, Rest | Yes |
| `TableValues::for` (Application/Tables/TableValues.php:42) | The starting value. | `(Product $product, ?ProductFields $own, int $field) : string` | P | Plugin.php (via Admin, Front, Hooks, Rest) | Yes |
| `TableValues::static button` (Application/Tables/TableValues.php:66) | A button cell's value, as Lasso stores it (also a table's 'Edit "<button>"', Task T8). | `(string $text, string $url) : string` | P | - (via Admin, Front, Hooks, Plugin.php, Rest) | Yes |

### Uninstall

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `PostsUsingAffibloom::first` *(port)* (Application/Uninstall/PostsUsingAffibloom.php:24) | The newest posts, and how many there are in all. | `(int $limit) : array` | R | Admin | Yes |

### Upgrade

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `Migrations::pending` *(port)* (Application/Upgrade/Migrations.php:20) | Whether a step after the one the site has reached exists. | `() : bool` | R | - (via Cli, Hooks) | NO - cron/CLI/hook only |
| `Migrations::run` *(port)* (Application/Upgrade/Migrations.php:28) | Runs every pending step in order, recording each one as it finishes. | `() : array` | W(DDL/data) L | - (via Cli, Hooks) | NO - cron/CLI/hook only |
| `UpgradeLock::acquire` *(port)* (Application/Upgrade/UpgradeLock.php:20) | Takes the lock. False when another request holds it and it has not expired. | `() : bool` | W | Cli, Hooks; Upgrader::run | NO - cron/CLI/hook only |
| `UpgradeLock::release` *(port)* (Application/Upgrade/UpgradeLock.php:25) | Gives the lock back. | `() : void` | W | Cli, Hooks; Upgrader::run | NO - cron/CLI/hook only |
| `UpgradeResult::static nothing` (Application/Upgrade/UpgradeResult.php:40) | Nothing was pending. | `() : self` | P | - (via Cli, Hooks) | NO - cron/CLI/hook only |
| `UpgradeResult::static locked` (Application/Upgrade/UpgradeResult.php:47) | Another request is running the upgrade. | `() : self` | P | - (via Cli, Hooks) | NO - cron/CLI/hook only |
| `UpgradeResult::static done` (Application/Upgrade/UpgradeResult.php:56) | These steps ran. | `(array $steps) : self` | P | - (via Cli, Hooks) | NO - cron/CLI/hook only |
| `UpgradeResult::static failed` (Application/Upgrade/UpgradeResult.php:66) | A step failed. | `(int $step, string $message) : self` | P | - (via Cli, Hooks) | NO - cron/CLI/hook only |
| `Upgrader::run` (Application/Upgrade/Upgrader.php:29) | Runs what is pending. Checked before the lock, so a request with nothing to do writes nothing. | `() : UpgradeResult` | W(DDL/data) L | Cli, Hooks; UpgradeCommand; UpgradeHooks (admin_init) | NO - cron/CLI/hook only |

### Variants

| Class::method (file:line) | What it does | Params & return | Side effects | Callers (entry points) | Reachable today? |
|---|---|---|---|---|---|
| `VariantService::list` (Application/Variants/VariantService.php:40) | A product's variants, in the order they were stored. | `(Product $product) : array` | R | Admin, Extension | Yes |
| `VariantService::replace` (Application/Variants/VariantService.php:53) | Stores the product's whole list (R11, R16) after Lasso's checks (R15): every row takes the product's kind now (R23). | `(Product $product, array $rows) : array` | W | Extension, Rest | Yes |
| `VariantService::forget` (Application/Variants/VariantService.php:69) | Forgets a deleted product's variants (edge case 3). | `(int $product_id) : void` | D | Rest | Yes |


## 3b. Constructors (94): dependencies each service needs

| Class (file:line) | Constructor parameters |
|---|---|
| `AmazonDataService` (Application/Amazon/AmazonDataService.php:46) | ` CredentialsRepository $credentials, AmazonCatalog $catalog, AmazonProductRepository $products, ProductRepository $library, ?LinkHealth $health = null ) {} /** * The scheduled refresh of one stored row (C1Q4b; Lasso's lasso_cron_update_amazon item, R39): fetches the item and * stores Amazon's data only, never a product's name, image, description or features (D7). A newer answer keeps the * older price when it has none (R27). Not found, or an answer Lasso would not store (no image), only moves the * row's time on, so it is not asked again for 24 hours. * * @param string $asin The ASIN. * @param string $country The store's country code. * @param string $link A product link for the ASIN, stored with a new row. * @return bool False when Amazon could not be asked or failed (the row is left as it was), else true. */ function refresh_row( string $asin, string $country, string $link ` |
| `AmazonSearchService` (Application/Amazon/AmazonSearchService.php:33) | ` AmazonDataService $data, AmazonCatalog $catalog, SettingsRepository $settings, SearchResults $results ) {} /** * One page of a search. Empty keywords ask Amazon nothing and give an empty page (the tab's check that the search * can be used). * * @param int $user The person's user ID. * @param string $keywords What to search for. * @param int $page The page, 1 to 10. * @throws SearchRefused Without credentials, or when Amazon is unavailable or answers with an error. */ function search( int $user, string $keywords, int $page ` |
| `BulkSyncRefused` (Application/Amazon/BulkSyncRefused.php:29) | ` string $reason ` |
| `BulkSyncService` (Application/Amazon/BulkSyncService.php:68) | ` PendingAmazonSync $pending, BulkSyncRunRepository $runs, BannerDismissals $dismissals, BackgroundJob $job, AmazonDataService $data, ProductRepository $library, LinkNormaliser $links, SettingsRepository $settings, ?Closure $clock = null, ?Closure $pause = null, ` |
| `CatalogError` (Application/Amazon/CatalogError.php:42) | ` string $kind, string $detail, string $reason = '', int $retry_after = 0 ` |
| `CredentialsNotValidated` (Application/Amazon/CredentialsNotValidated.php:30) | ` string $reason, array $missing = array() ` |
| `CredentialsService` (Application/Amazon/CredentialsService.php:40) | ` CredentialsRepository $credentials, AmazonCatalog $catalog, SettingsRepository $settings ) {} /** * The stored credentials, for the card (it prints the Partner tag and Version, never the other two). */ function stored(` |
| `GuardedCatalog` (Application/Amazon/GuardedCatalog.php:59) | ` AmazonCatalog $inner, RequestLedger $ledger, ?Closure $clock = null, ?Closure $pause = null ` |
| `PriceRefreshService` (Application/Amazon/PriceRefreshService.php:65) | ` DueAmazonData $due, RefreshRunRepository $runs, BackgroundJob $job, AmazonDataService $data, SettingsRepository $settings, GuardedCatalog $quota, ?Closure $clock = null, ?Closure $pause = null, ` |
| `RefreshFailed` (Application/Amazon/RefreshFailed.php:32) | ` string $reason, string $kind = '' ` |
| `SearchRefused` (Application/Amazon/SearchRefused.php:30) | ` string $reason ` |
| `TrackingIdLearning` (Application/Amazon/TrackingIdLearning.php:26) | ` SettingsRepository $settings ) {} /** * Learns tags. * * @param list<string> $tags The tags found. * @return list<string> The tags that joined the whitelist. */ function learn( array $tags ` |
| `BoxBuilder` (Application/Box/BoxBuilder.php:90) | ` string $default_thumbnail, ?\Closure $post_of_url = null, ?\Closure $clock = null, ?\Closure $public_link = null, ?VariantRepository $variants = null ` |
| `BoxButton` (Application/Box/BoxButton.php:25) | ` string $css_class, array $attributes, string $text, ` |
| `BoxField` (Application/Box/BoxField.php:44) | ` string $kind, int $id, string $name, string $value, ) {} /** * The value's non-empty lines (R30, R32, R34). * * @return list<string> */ function lines(` |
| `BoxFields` (Application/Box/BoxFields.php:27) | ` ProductFields $values, FieldLibrary $library, ` |
| `BoxStars` (Application/Box/BoxStars.php:25) | ` string $rating, string $value, string $label, ` |
| `BoxView` (Application/Box/BoxView.php:54) | ` LayoutFamily $family, string $anchor, string $theme, string $classes, array $wrapper, string $badge, bool $badge_override, array $link, string $image_src, string $image_alt, bool $image_hidden, string $title, bool $title_linked, string $title_tag, ?BoxStars $stars, string $price, string $discount, bool $price_block, bool $prime, ?string $description, array $fields, array $buttons, ?string $disclosure, ?string $date, array $inline = array(), string $name = '', string $slug = '', array $features = array(), ) {} /** * A copy drawn by another template (the shortcode's lone button or image, F31 A10). * * @param LayoutFamily $family The template. */ function as_family( LayoutFamily $family ` |
| `GridView` (Application/Box/GridView.php:29) | ` string $anchor, string $classes, array $wrapper, array $cards, ?string $disclosure, ?int $per_row = null, ` |
| `ListView` (Application/Box/ListView.php:28) | ` string $anchor, string $tag, string $classes, array $wrapper, array $cards, ` |
| `RepointResolver` (Application/Box/RepointResolver.php:32) | ` ProductRepository $products ) {} /** * The published product a box with this ID draws, or null. * * @param int $id The ID the box names. */ function product( int $id ` |
| `ClickInput` (Application/Clicks/ClickInput.php:31) | ` int $product_id, int $post_id, int $location, Button $button, ) {} /** * The click a body describes, or null. * * @param string $body The request's raw body. */ static function from_body( string $body ` |
| `ClickReport` (Application/Clicks/ClickReport.php:28) | ` ClickStore $clicks ) {} /** * Each product's clicks in the last 30 days, 0 for none (the Dashboard's column, Task 34A). * * @param list<int> $product_ids The products. * @param int $now Now, as a Unix time. * @return array<int, int> By product ID, in the order asked. */ function totals_for( array $product_ids, int $now ` |
| `ClickRetention` (Application/Clicks/ClickRetention.php:28) | ` ClickStore $clicks ) {} /** * Removes the rows of days older than 400 days. * * @param int $now Now, as a Unix time. */ function run( int $now ` |
| `ClickTracker` (Application/Clicks/ClickTracker.php:35) | ` ProductRepository $products, PostDirectory $posts, ClickStore $clicks, RepeatGuard $repeats, SettingsRepository $settings ) {} /** * Counts the click, or ignores it; whether it was counted. * * @param ClickInput $click The click. * @param int $now Now, as a Unix time. * @param string $user_agent The reader's User-Agent. * @param string $reader What tells readers apart for 30 seconds (their address); never stored as such. */ function track( ClickInput $click, int $now, string $user_agent, string $reader ` |
| `CloakResolver` (Application/Cloak/CloakResolver.php:30) | ` ProductRepository $products, ?VariantRepository $variants = null ) {} /** * The product, or null. * * @param string $slug The slug from the path. */ function product_for( string $slug ` |
| `SavedViewService` (Application/Dashboard/SavedViewService.php:27) | ` SavedViewRepository $views ) {} /** * This editor's views. * * @param int $user The editor's user ID. */ function list( int $user ` |
| `AiTextService` (Application/Display/AiTextService.php:27) | ` AiTextRepository $texts ) {} /** * The stored text, or null. * * @param string $prompt The shortcode's `prompt`. * @param string $format The shortcode's `format` ('' is `html`). */ function find( string $prompt, string $format ` |
| `DisplaySettingsService` (Application/Display/DisplaySettingsService.php:43) | ` DisplaySettingsRepository $repository, SettingsRepository $settings, ?\Closure $engine = null ) {} /** * Every display type's configuration, as the screen and the box see it: Price that was never saved follows * Show Price (requirements B5a). */ function current(` |
| `FieldListing` (Application/Fields/FieldListing.php:26) | ` FieldPage $page, FieldUsage $usage, ` |
| `FieldsService` (Application/Fields/FieldsService.php:41) | ` FieldRepository $library, ProductRepository $products, FieldUsageRepository $usage, ) {} /** * The whole library, for drawing a product's fields with their names and types. */ function all(` |
| `GroupService` (Application/Groups/GroupService.php:35) | ` GroupRepository $groups, ProductRepository $products ) {} /** * One page of the list, newest first, searched by name with spaces as wildcards (R2). * * @param SearchTerm $term What was typed in "Search Groups". * @param int $page Page number, from 1. * @param int $per_page Groups a page: the screen's ten, the editor's "Choose a Group" five (F4 R17). */ function list( SearchTerm $term, int $page, int $per_page = self::PER_PAGE ` |
| `IconService` (Application/Icons/IconService.php:35) | ` IconRepository $icons, SiteIcons $site ) {} /** * The icon set. The first read on a site imports the icons its CSS defines and stores them, so a later change of * that CSS does not silently change the list (F28 analysis, "Data"). */ function all(` |
| `CpuGuard` (Application/Jobs/CpuGuard.php:32) | ` Closure $load, SettingsRepository $settings ) {} /** * Whether the server is too busy for a batch now. */ function busy(` |
| `DueJobs` (Application/Jobs/DueJobs.php:28) | ` ScheduledEvents $events, array $hooks, SettingsRepository $settings ) {} /** * Runs the due events, up to the limit. * * @param int $now Unix time. * @return list<string> The hooks that ran. */ function run_due( int $now ` |
| `JobSlots` (Application/Jobs/JobSlots.php:28) | ` array $slots, SettingsRepository $settings ) {} /** * Runs the work in a free slot, or at once while the limit is off. * * @param callable(): mixed $work The batch (its return value is not used). * @return bool False when every slot was taken and the work did not run. */ function run( callable $work ` |
| `Lifecycle` (Application/Lifecycle.php:31) | ` Schedules $schedules, PluginState $state, Upgrader $upgrader, string $version, ?Closure $activated = null ) {} /** * Records the version and the activation time, runs the pending steps, then rebuilds the rewrite rules. A failed * step does not stop the activation: the next admin page runs it again and says why it failed. */ function activate(` |
| `AmazonLinkHealth` (Application/LinkHealth/AmazonLinkHealth.php:31) | ` LinkCheckService $checks, LinkIssueRepository $issues, ProductRepository $products ) {} /** * Amazon gave the item. * * @param string $asin The ASIN. * @param string $country The store's country code. * @param bool $in_stock Whether Amazon can sell it now. */ function found( string $asin, string $country, bool $in_stock ` |
| `CatalogProductCheck` (Application/LinkHealth/CatalogProductCheck.php:34) | ` CredentialsRepository $credentials, AmazonCatalog $catalog ) {} /** * Whether the product API can be asked: all four credentials set and not refused by Amazon (C1 D4, C1Q0). */ function is_configured(` |
| `CheckOutcome` (Application/LinkHealth/CheckOutcome.php:30) | ` int $product_id, string $url, CheckResult $result, ?LinkIssue $row, bool $changed, ` |
| `IssueLinksExport` (Application/LinkHealth/IssueLinksExport.php:52) | ` ProductRepository $products, LinkIssueRepository $issues, FieldsService $fields, Closure $groups, Closure $locations, ) {} /** * The CSV's rows, the header first, in the list's order. * * @param SearchTerm $term The search. * @param LinkKind $link_kind The link-type filter. * @param int $group The Group filter. * @param AlertListing $listing The tab and the sort. * @return Generator<int, list<string>> * @param Placement $placement The Placements filter (Task 36D). * @param TableFilter $tables The Comparison table filter (F25 R59, Task T16). */ function rows( SearchTerm $term, LinkKind $link_kind, int $group, AlertListing $listing, Placement $placement = Placement::Any, TableFilter $tables = TableFilter::Any ` |
| `LinkCheckJobStatus` (Application/LinkHealth/LinkCheckJobStatus.php:27) | ` CheckPassRepository $passes ) {} /** * The pass's progress while it runs. */ function progress(` |
| `LinkCheckService` (Application/LinkHealth/LinkCheckService.php:57) | ` LinkIssueRepository $issues, CheckPassRepository $passes, LinkStatusChecker $checker, AmazonProductCheck $amazon, BackgroundJob $job, SettingsRepository $settings, Closure $now, Closure $detected, ) {} /** * Starts the day's pass: rows of deleted products go, every covered product is queued and the first batch is * scheduled. Nothing happens when the day's pass already ran. * * @param string $day The site day (Y-m-d). * @return bool Whether a pass started. */ function start_pass( string $day ` |
| `LinkIssueQuery` (Application/LinkHealth/LinkIssueQuery.php:54) | ` LinkIssueRepository $issues, SettingsRepository $settings, Closure $now, ProductRepository $products, AmazonProductCheck $amazon, Closure $activated, AlertDismissals $dismissals, ) {} /** * Each product's Alert cell. * * @param list<int> $product_ids The products on screen. * @return array<int, AlertState> By product ID. */ function for_products( array $product_ids ` |
| `DisplayResolver` (Application/LinkIndex/DisplayResolver.php:33) | ` ProductRepository $products, GroupRepository $groups, ProductResolver $links, ?Closure $table = null ) {} /** * The display's product ID (0 when none). * * @param DisplayCandidate $display The display. */ function product( DisplayCandidate $display ` |
| `LinkIndexBuildingNotice` (Application/LinkIndex/LinkIndexBuildingNotice.php:29) | ` RebuildStateRepository $state, string $card_url ) {} /** * The notice while a rebuild runs, else none. * * @param string $page The Affibloom admin page slug being shown (every page shows it). * @return list<ShellNotice> */ function notices( string $page ` |
| `LinkIndexJobStatus` (Application/LinkIndex/LinkIndexJobStatus.php:26) | ` RebuildStateRepository $state ) {} /** * The rebuild's progress while it runs. */ function progress(` |
| `LinkIndexRebuild` (Application/LinkIndex/LinkIndexRebuild.php:37) | ` Hosts $hosts, LinkIndexer $indexer, RebuildStateRepository $state, BackgroundJob $job, LinkLocationRepository $rows, ) {} /** * Indexes every post, or the one given, in this request, and says what was found. * * @param int $post_id One post, or 0 for all. * @param bool $dry_run True to only report. */ function run_inline( int $post_id = 0, bool $dry_run = false ` |
| `LinkIndexStatus` (Application/LinkIndex/LinkIndexStatus.php:28) | ` RebuildStateRepository $state, LinkLocationRepository $rows ) {} /** * The figures: status (idle, running), done, total, eta (seconds, null before the first batch), last_updated (UTC, * '' when never) and links_indexed. * * @param int $now Now, as a Unix time. * @return array{status: string, done: int, total: int, eta: int\|null, last_updated: string, links_indexed: int} */ function figures( int $now ` |
| `LinkIndexer` (Application/LinkIndex/LinkIndexer.php:37) | ` ContentSource $content, LinkScanner $scanner, ProductResolver $resolver, DisplayResolver $displays, LinkClassifier $classifier, LinkLocationRepository $rows, ?Closure $indexed = null, ) {} /** * Indexes a post: its rows now (stored unless a dry run), or null when the post is not indexed (its rows removed * unless a dry run). * * @param int $host_id The post. * @param bool $dry_run True to only report. * @return list<LinkLocation>\|null */ function index( int $host_id, bool $dry_run = false ` |
| `ProductResolver` (Application/LinkIndex/ProductResolver.php:43) | ` ProductRepository $products, ?DetectedLinkRepository $detected = null, ?ShortLinkRepository $short = null ) {} /** * The product's ID, or 0 when the link is no product's. * * @param string $url The link as written. */ function resolve( string $url ` |
| `RenderedLinks` (Application/LinkIndex/RenderedLinks.php:44) | ` LinkLocationRepository $rows, ProductRepository $products ) {} /** * A host's links. * * @param int $host_id The post. * @return array<string, array{id: int, product: Product\|null, original: string}> */ function for_host( int $host_id ` |
| `LocationCounts` (Application/Locations/LocationCounts.php:27) | ` LinkLocationRepository $rows, RebuildStateRepository $state ) {} /** * Each product's count, 0 for a product used nowhere. * * @param list<int> $product_ids The products. * @return array<int, int> By product ID, in the order asked. */ function of( array $product_ids ` |
| `LocationPreview` (Application/Locations/LocationPreview.php:31) | ` LinkLocationRepository $rows, ContentSource $content ) {} /** * The location, whether it is a display, and a link's paragraph; null when the row is gone (the index was rebuilt). * * @param int $row_id The index row. * @return array{location: LinkLocation, display: bool, snippet: string\|null}\|null */ function of( int $row_id ` |
| `LocationService` (Application/Locations/LocationService.php:29) | ` LinkLocationRepository $rows, ?ClickReport $clicks = null ) {} /** * One page of the posts that use the product. * * @param int $product_id The product. * @param string $search What the editor typed. * @param string $order 'asc', 'desc', or '' for Lasso's default (the title descending). * @param int $page The page asked for. */ function page( int $product_id, string $search, string $order, int $page ` |
| `LoggedCatalog` (Application/Logs/LoggedCatalog.php:35) | ` AmazonCatalog $inner, Logger $log ) {} /** * Checks the credentials. * * @param Credentials $credentials Configured credentials. */ function verify( Credentials $credentials ` |
| `AffiliateDetector` (Application/Monetize/AffiliateDetector.php:38) | ` NetworkRegistry $networks, DetectedLinkRepository $detected, ?ProductService $products = null ) {} /** * Makes products for detected links without one (F35 R13, R14, D5; C2 AC1, AC2, AC8; Task C2C): through the add path, * so a link that already is a product is reused (a trashed one is published again), a new one is named as a pasted * link and takes the link defaults with Link Cloaking off, and its Primary URL is the link as written (D7). A link * the add path refuses is skipped; the run stops when the setting is switched off. * * @param int $limit At most this many (Lasso's 100). * @param Closure $still_on Whether Auto-Detect is still on: fn(): bool, asked before each link. * @return int How many products were recorded. */ function create_products( int $limit, Closure $still_on ` |
| `AmazonImport` (Application/Monetize/AmazonImport.php:40) | ` LinkLocationRepository $rows, ProductService $products, ProductRepository $library, ?AmazonShortLinks $short = null, ?TrackingIdLearning $learning = null ) {} /** * One run. * * @param int $limit At most this many links (Lasso's 100). * @param Closure $still_on Whether Auto-Monetization is still on: fn(): bool, asked before each link (D23). * @param Closure\|null $progress Told after the ASIN queue is read and after each of its links: fn( int $done, int $total ). * @return array{queued: int, done: int, made: int} The batch's size, the links handled, the products recorded. */ function run( int $limit, Closure $still_on, ?Closure $progress = null ` |
| `AmazonImportStatusService` (Application/Monetize/AmazonImportStatusService.php:41) | ` LinkLocationRepository $rows, ProductRepository $products, SettingsRepository $settings, BannerDismissals $dismissals, Closure $batch, ?Closure $activated = null, ) {} /** * Settings → Amazon's "Amazon import status" card (R33; Task AM5): the status while Auto-Monetization is on. */ function card(` |
| `AmazonShortLinks` (Application/Monetize/AmazonShortLinks.php:32) | ` ShortLinkRepository $map, LinkResolver $links ) {} /** * The Amazon product page a short link leads to, or null when it is not (yet) known. * * @param string $short_url The short link. */ function resolve( string $short_url ` |
| `ContentExport` (Application/Opportunities/ContentExport.php:40) | ` OpportunityRepository $opportunities, ContentSource $content, Closure $edit_url ) {} /** * How many anchors the file would hold (R58): the button is off at 0. * * @param OpportunityQuery $query The search and sort. * @param ContentFilter $filter The filter bar. * @param int $now Now, as a Unix time. */ function count( OpportunityQuery $query, ContentFilter $filter, int $now ` |
| `IntroBoxes` (Application/Opportunities/IntroBoxes.php:29) | ` SettingsRepository $settings ) {} /** * Whether a box is shown. * * @param string $box One of BOXES. */ function shows( string $box ` |
| `OpportunityService` (Application/Opportunities/OpportunityService.php:35) | ` OpportunityRepository $opportunities, LinkLocationRepository $locations, ?ProductRepository $products = null, ?Closure $reindex = null ) {} /** * Monetize (R64-R69, N1-A; Task O10): the link prints the product's link, `target` and `rel` at render time and * counts as tied everywhere; the stored post does not change. A link tied by its own address is the post's to * change (N3); a product that is not published cannot be chosen. * * @param int $row The row's ID. * @param int $product_id The product. * @return string '' when done; 'gone', 'in_content' or 'no_product' otherwise. */ function assign( int $row, int $product_id ` |
| `AddedLink` (Application/Products/AddedLink.php:25) | ` Product $product, bool $already_existed ` |
| `BulkAddJobStatus` (Application/Products/BulkAddJobStatus.php:28) | ` BulkRunRepository $runs, Closure $clock ) {} /** * The run's progress while it is going. */ function progress(` |
| `BulkAddService` (Application/Products/BulkAddService.php:43) | ` ProductService $products, BulkRunRepository $runs, BackgroundJob $job, ?Closure $clock = null, ` |
| `DuplicateLink` (Application/Products/DuplicateLink.php:26) | ` Product $other ` |
| `FetchedPage` (Application/Products/FetchedPage.php:24) | ` int $status, string $final_url, string $body, ` |
| `GeniusCleanupService` (Application/Products/GeniusCleanupService.php:37) | ` ProductRepository $products, ProductService $service, GeniusCleanupSchedule $schedule, ) {} /** * The Amazon tab was saved: only a change of the switch acts, as Lasso compares it with the stored value. * * @param bool $before "Keep Geni.us Formatting" before the save. * @param bool $after And after it. */ function switched( bool $before, bool $after ` |
| `LinkNormaliser` (Application/Products/LinkNormaliser.php:35) | ` LinkResolver $links, SettingsRepository $settings, ?VariantRepository $variants = null ) {} /** * An Amazon link with the site's tag rule applied (Lasso's get_amazon_product_url with $monetize): the tag * whitelist and the Amazon variants' tags, "Shorten Amazon links"; short and protected links are left as they are. * * @param AmazonUrl $amazon The link. * @param Settings $settings The site's settings. */ function tagged( AmazonUrl $amazon, Settings $settings ` |
| `LinkResolver` (Application/Products/LinkResolver.php:36) | ` PageFetcher $pages ` |
| `NormalizedLink` (Application/Products/NormalizedLink.php:30) | ` AffiliateUrl $typed, AffiliateUrl $destination, AffiliateUrl $stored, ?AmazonUrl $amazon, ` |
| `ProductInUse` (Application/Products/ProductInUse.php:25) | ` array $ids ` |
| `ProductInput` (Application/Products/ProductInput.php:79) | ` LinkNormaliser $links ) {} /** * Clean values for Product::with(), only for the fields present. * * @param array<string, mixed> $input Field => value, as sent. * @return array<string, mixed> * @throws ValidationFailed When the name is sent empty. */ function changes( array $input ` |
| `ProductService` (Application/Products/ProductService.php:56) | ` ProductRepository $products, LinkResolver $links, SettingsRepository $settings, ProductInput $input, LinkNormaliser $rules, AmazonDataService $amazon, ?LinkLocationRepository $locations = null, ?\Closure $own_link = null, ?ProductLinkChecks $link_checks = null, ) {} /** Products per Dashboard page on a fresh install: Lasso's default (Lasso_Helper::get_dashboard_page_size_options` |
| `RepointRefused` (Application/Products/RepointRefused.php:25) | ` string $reason ` |
| `ResolvedLink` (Application/Products/ResolvedLink.php:23) | ` string $url, string $title, ` |
| `ValidationFailed` (Application/Products/ValidationFailed.php:24) | ` array $errors ` |
| `TableRepair` (Application/Schema/TableRepair.php:41) | ` Schema $schema, RepairState $state, Logger $log, Closure $now ) {} /** * Logs an SQL error on an Affibloom table and repairs the tables when it can cure it and the limit allows. * * @param string $error The database's message. * @param string $query The query that failed. * @return bool Whether the tables were repaired. */ function after_error( string $error, string $query ` |
| `LinkDefaultsService` (Application/Settings/LinkDefaultsService.php:34) | ` ProductRepository $products ) {} /** * Sets one switch on every product, whatever its status. * * @param string $key One of KEYS. * @param bool $value The new value. * @return int How many products hold the value now. * @throws InvalidArgumentException For a key that is not one of KEYS. */ function apply_to_all( string $key, bool $value ` |
| `SettingsService` (Application/Settings/SettingsService.php:147) | ` SettingsRepository $repository, ?DetectionChoices $choices = null, ?Closure $scan_changed = null ) {} /** * The current settings. */ function current(` |
| `JobBoard` (Application/Shell/JobBoard.php:24) | ` array $jobs ) {} /** * The jobs that are running now. * * @return list<JobProgress> */ function running(` |
| `NoticeBoard` (Application/Shell/NoticeBoard.php:28) | ` array $providers, Closure $report ) {} /** * The notices for a page. * * @param string $page The Affibloom admin page slug being shown. * @return list<ShellNotice> */ function for_page( string $page ` |
| `SetupState` (Application/Shell/SetupState.php:33) | ` SetupFlag $flag ) {} /** * At activation: due when the site has no Affibloom settings and the wizard was never due. * * @param bool $configured Whether Affibloom's settings exist already. */ function on_activation( bool $configured ` |
| `UpdateAvailableNotice` (Application/Shell/UpdateAvailableNotice.php:25) | ` UpdateSource $updates ) {} /** * The notice, or none. * * @param string $page The Affibloom admin page slug being shown (every page shows it). * @return list<ShellNotice> */ function notices( string $page ` |
| `DisplayPreload` (Application/Shortcode/DisplayPreload.php:30) | ` ProductRepository $products, AmazonProductRepository $amazon ) {} /** * Loads what the content's single boxes will draw. * * @param string $content A post's content, before its blocks and shortcodes render. */ function content( string $content ` |
| `ShortcodeRenderer` (Application/Shortcode/ShortcodeRenderer.php:70) | ` ProductRepository $catalog, RepointResolver $products, FieldRepository $fields, AmazonProductRepository $amazon, DisplaySettingsService $display, SettingsRepository $settings, BoxBuilder $builder, GroupService $groups, TableService $tables, ) {} /** * A comparison table (F25 R43-R51; Task T12): `id` (or the preview's `table_id`); `theme` overrides the table's * (empty: the table's); `data_nosnippet="enable"`; `anchor_id`. Each product is drawn from its Single box view, so * its links carry the box's attributes (R50). A missing table draws nothing (null); one without products draws only * what goes under it (R51). The disclosure shows with customised settings and Show Disclosure in Tables on. * * @param DisplayRequest $request The shortcode's request. * @param int $number The display's number among the page's `[affibloom]` displays, from 1. * @param int $post_id The post it is in (0 outside one). */ function table( DisplayRequest $request, int $number, int $post_id ` |
| `TableCell` (Application/Shortcode/TableCell.php:41) | ` Field $field, string $value, Product $product, BoxView $box, bool $label, bool $prime_in_name, ) {} /** * Whether a field's name label shows (R48, R49): a rating's when it is not the Primary Rating and the header row is * off, or with Show Field Name; a price's in a Vertical table only; the image, the name and the buttons never; any * other field's with Show Field Name. * * @param Field $field The field. * @param bool $horizontal The Horizontal layout. * @param bool $show_headers Show Headers. * @param bool $show_field_name Show Field Name. */ static function labelled( Field $field, bool $horizontal, bool $show_headers, bool $show_field_name ` |
| `TableReaderView` (Application/Shortcode/TableReaderView.php:34) | ` string $anchor, string $classes, array $wrapper, bool $nosnippet, bool $horizontal, bool $show_headers, array $headers, array $rows, ?string $timestamp, ?string $disclosure, ` |
| `TableService` (Application/Tables/TableService.php:49) | ` TableRepository $tables, TableLocations $locations, ProductRepository $products, TableValues $values, Closure $library, GroupService $groups, ) {} /** * One page of the Tables list (R8). * * @param SearchTerm $term The search. * @param int $page The page, from 1. * @param int $per_page Tables per page (10; the editor's picker asks for 5). * @param bool $newest Newest first (the editor's "Choose a Table", R55; Task 23F). */ function list( SearchTerm $term, int $page, int $per_page = TablePage::PER_PAGE, bool $newest = false ` |
| `TableValues` (Application/Tables/TableValues.php:33) | ` Closure $public_link ) {} /** * The starting value. * * @param Product $product The product. * @param ProductFields\|null $own Its custom fields' values; null for none. * @param int $field The field. */ function for( Product $product, ?ProductFields $own, int $field ` |
| `StepFailed` (Application/Upgrade/StepFailed.php:26) | ` int $step, Throwable $previous ` |
| `Upgrader` (Application/Upgrade/Upgrader.php:24) | ` UpgradeLock $lock, Migrations $migrations ) {} /** * Runs what is pending. Checked before the lock, so a request with nothing to do writes nothing. */ function run(` |
| `VariantService` (Application/Variants/VariantService.php:32) | ` VariantRepository $variants, SlugTaken $taken ) {} /** * A product's variants, in the order they were stored. * * @param Product $product The product. * @return list<Variant> */ function list( Product $product ` |


## 4. Flagged operations: no user-facing (REST or admin) caller today

The table above marks all 67 of these. Below they are grouped by what they mean for the MCP plan. ★ marks operations that agents should get as abilities.

### 4.1 Dead code (no caller anywhere)

| Method | Note |
|---|---|
| `LinkCheckService::resolve_out_of_stock` (LinkHealth/LinkCheckService.php:215) | Clears out-of-stock on every product with the same ASIN and store. Nothing calls it. The refresh path uses `record()` instead. |
| `LinkCheckService::amazon_api` (LinkHealth/LinkCheckService.php:231) | Whether Amazon products are checked. Nothing calls it. |

### 4.2 CLI only (WP-CLI): user-meaningful operations with no REST or UI path

| Method | CLI command | Ability candidate |
|---|---|---|
| ★ `LinkCheckService::check` | `wp affibloom check-links --product=<id>` | Check one product's link now and report the result (H, Q) |
| ★ `LinkCheckService::run_all` | `wp affibloom check-links --all` | Run the whole broken-link pass now. Long-running, so expose it as start-a-pass (async), not inline. |
| ★ `LinkIndexRebuild::run_inline` | `wp affibloom links rebuild [--post=<id>] [--dry-run]` | Index one post now, or as a dry run, returning `LinkIndexStats`. A full inline rebuild is too long for one request; use `start()` for that. |
| `LinksCommand::detect` (Interface; NetworkRegistry) | `wp affibloom links detect <url>` | Find a URL's affiliate network. Read-only, cheap. |
| `AmazonCatalog::raw` / `GuardedCatalog::raw` / `LoggedCatalog::raw` | `wp affibloom amazon get <asin> --raw` | Raw Creators API answer. Debug only, uses quota. |
| `CredentialsService::default_country` | `wp affibloom amazon get` (default `--country`) | Trivial read |
| `Upgrader::run` (also UpgradeHooks) | `wp affibloom upgrade` | Run pending migrations. Admin-only diagnostic. |

### 4.3 Cron or hook only: automatic background work with no manual trigger

| Method | Trigger | Ability candidate |
|---|---|---|
| ★ `PriceRefreshService::tick` / `process` | hourly `affibloom_amazon_refresh` plus `_pass` | "Refresh due Amazon prices now", or report its status. The per-product manual refresh already exists (`AmazonDataService::refresh` via REST). |
| `AmazonDataService::refresh_row` | via PriceRefreshService | covered by the line above |
| ★ `LinkCheckService::start_pass` / `resume` / `run_batch` | daily `affibloom_daily`, `affibloom_link_check_batch`, catch-up on `admin_init` | "Start a broken-link check pass now". Progress is already visible through `JobBoard` (GET jobs). |
| `LinkCheckService::check_product` | `affibloom_link_check_product`, scheduled after a product save | covered by `check` |
| `LinkIndexRebuild::next_batch` / `daily` | `affibloom_link_index_batch` / `_daily` | `start()` is already exposed (POST link-index/rebuild) |
| ★ `AffiliateDetector::create_products` | `affibloom_auto_detect` / `_daily` (AutoDetectCron) | "Create products for detected network links now" (H, L) |
| `AffiliateDetector::detect` | `affibloom_link_index_indexed` action | automatic |
| ★ `AmazonImport::run` | `affibloom_amazon_import`, every 5 minutes while Auto-Monetization is on | Status is already reachable (`AmazonImportStatusService::status`, GET amazon-import). A "run a batch now" trigger does not exist. |
| `AmazonShortLinks::resolve` / `made` | via AmazonImport | internal |
| `GeniusCleanupService::run` | `affibloom_genius_cleanup` | queued by `switched()` when keep_genius_formatting changes |
| `BulkAddService::process` | `affibloom_bulk_add` | started via REST `products/bulk` (`start`) |
| `BulkSyncService::process` (+ `sync`) | `affibloom_amazon_bulk_sync` | started via REST `amazon/bulk-sync` (`start`) |
| `ClickRetention::run` | daily | deletes click rows older than 400 days (D) |
| `LogFiles::prune` | daily | deletes log files older than 14 days (D) |
| `TrackingIdLearning::learn` | `affibloom_link_index_indexed` | adds partner tags found in posts to `tracking_id_whitelist` |
| `TableService::remove_product_everywhere` | `deleted_post` | fires after a permanent product delete |
| `TableRepair::after_error`, `Schema::recreate`, `RepairState::get/save` | SqlErrorWatch at shutdown | self-repair. `DbStatusScreen` also calls `Table::create()` directly (Infrastructure). |
| `Lifecycle::activate/deactivate/watch_version`, `PluginState::*`, `Schedules::clear`, `SetupState::on_activation`, `Migrations::pending/run`, `UpgradeLock::*`, `UpgradeResult::*` | activation, deactivation, upgrade | must not be abilities |
| `CpuGuard::busy/spacing`, `JobSlots::run`, `GuardedCatalog::left_today`, `PriceRefreshService::enabled`, `AmazonProductCheck::status`, `LinkStatusChecker::status`, `Logger::write` | infrastructure of the jobs above | `left_today` is worth exposing as a read: "Amazon quota left today". |

### 4.4 Extension API only: third-party PHP can call these, users and REST cannot

| Method | Extension Api method | Note |
|---|---|---|
| ★ `ProductService::check` | `check_product` | Dry-run validation. Useful for agents before `update`. |
| ★ `ProductService::import` | `import_product` | Create a product from full field values without HTTP. Unlike `create_from_url`, it does no resolving, tagging or Amazon fetch. |
| `SettingsService::import` | `save_settings` | Like `update_tab`, but an absent switch keeps its value. It is **the safer write for agents** (partial updates), and it accepts the hidden `import` tab. |
| `AiTextService::store` | `store_ai_text` | Lasso migration cache |
| `BulkSyncService::pending_ids` | `bulk_sync_pending` | the IDs behind the banner count |

### 4.5 Internal-only helpers

These are not ability candidates:

- `BulkSyncService::sync`
- `GroupService::resolve`: names become new groups
- `IssueLinksExport::row`
- `LinkIndexRebuild::batch_size`

### 4.6 Reads that exist in services but have **no REST GET route**; admin screens render them server-side only

The ability layer must add these as new read operations:

- a single product, full (`ProductService::get` + `ProductResource::full` + `GroupService::for_products`)
- a product's custom-field rows (`FieldsService::fields`)
- a product's variants (`VariantService::list`)
- a product's link issue and alert bar state (`LinkIssueQuery::for_products` / `notices`)
- a product's Amazon data (`AmazonDataService::stored`)
- the settings values (`SettingsService::current()->to_array`, `tabs`)
- the display settings (`DisplaySettingsService::current/config`)
- the Amazon credentials state (`CredentialsService::state/refusal/stored`, never the secret)
- a field definition and its usage (`FieldsService::get/usage_of/products_using`); there is only a paged `fields/list` and a `fields` library
- a group's members (`GroupService::members`) and a single group (`get`)
- saved views (`SavedViewService::list`)
- one comparison table's full data (`TableService::get` + `builder`); only list and places pages and HTML exist
- the table list as data (`TableService::list` + `locations`)
- logs (`LogFiles::newest(LogType)`)
- dashboard counts (`LinkIssueQuery::counts`, `ClickReport::total`, `ProductService::count`)
- link-index stats (`LinkIndexStatus::figures` has a GET; `LinkLocationRepository` stats are CLI only)
- icons (`IconService::all`)
- setup and tour state (`SetupState`, `TourState::done`)
- per-product click totals and per-location clicks: `ClickReport::totals_for/by_location` only feed the dashboard and locations HTML. Clicks are kept for 400 days, but **only 30-day totals** are ever computed.

## 5. Extension API (`src/Extension`): Api method → Access class → target

`Api` is handed to `do_action('affibloom_ready', $api)` on `plugins_loaded`. "REST equivalent" names the route with the same semantics.

| Api method (Api.php line) | Access → target | Kind | REST equivalent |
|---|---|---|---|
| `version()` :56 | constant | R | none |
| `check_product(fields)` :68 | ProductAccess → `ProductService::check` | R | **none** |
| `settings()` :77 | SettingsAccess → `SettingsService::current()->to_array()` | R | **none** (no GET) |
| `save_settings(tab, values)` :91 | SettingsAccess → `SettingsService::import` | W | partial: `POST settings/tabs/{tab}` uses `update_tab`, where an absent bool means off. The `import` tab has no route. |
| `display_settings()` :101 | DisplayAccess → `DisplaySettingsService::current()->to_array()` | R | **none** |
| `save_display(type, config)` :114 | DisplayAccess → `DisplaySettingsService::update_type` | W | `POST settings/display` |
| `field_definitions()` :124 | FieldAccess → `FieldsService::all` | R | partial: `GET fields/list` is paged, `GET fields` is the library |
| `create_field(name,type,desc)` :137 | FieldAccess → `FieldsService::create` | W | `POST fields` |
| `rename_field(id,name)` :148 | FieldAccess → `FieldsService::edit` | W | `EDIT fields/{id}` |
| `product_field_rows(product)` :158 | FieldAccess → `FieldsService::fields()->to_array()` | R | **none** |
| `set_product_field_rows(product, rows)` :170 | FieldAccess → `FieldsService::attach` + `update` | W | `POST/EDIT products/{id}/fields` |
| `groups()` :179 | GroupAccess → `GroupService::all` | R | `GET groups` (paged list) |
| `create_group` :191 / `update_group` :203 | GroupAccess → `GroupService::create/update` | W | `POST groups`, `EDIT groups/{id}` |
| `group_members(id)` :213 | GroupAccess → `GroupService::members` | R | **none** |
| `set_group_members(id, products)` :224 | GroupAccess → `GroupService::remove` + `add` + `reorder` | W | partial: `POST/DELETE groups/{id}/products`, `groups/{id}/order` |
| `amazon_product(asin,country)` :236 | AmazonAccess → `AmazonProductRepository` (**bypasses services**) | R | **none** |
| `import_amazon_product(asin,country,data)` :249 | AmazonAccess → `AmazonProductRepository::save` (**bypasses services**) | W | **none** |
| `views(user)` :260 | ViewAccess → `SavedViewService::list` | R | **none** |
| `save_view(user, view)` :272 | ViewAccess → `SavedViewService::save` | W | `POST dashboard/views` |
| `tour_done()` :279 / `finish_tour()` :286 | ViewAccess → `TourState` | R/W | `POST tour/done` (write only) |
| `bulk_sync_pending()` :295 | ViewAccess → `BulkSyncService::pending_ids` | R | **none** (REST gives counts only) |
| `bulk_sync_dismissed(user)` :304 / `dismiss_bulk_sync(user)` :313 | ViewAccess → `BulkSyncService::banner/dismiss` | R/W | `POST amazon/bulk-sync/dismiss` (write only) |
| `sitestripe_notice_dismissed()` :320 / `dismiss_sitestripe_notice()` :327 | ViewAccess → SiteStripeNotice closures (option `affibloom_sitestripe_notice`) | R/W | **none** found |
| `import_product(fields, created, modified)` :342 | ProductAccess → `ProductService::import` + `WpPostDates::set` | W | **none** |
| `product_fields(id)` :352 | ProductAccess → `ProductResource::full` | R | **none** (no single-product GET) |
| `update_product(id, fields)` :363 | ProductAccess → `ProductService::update` | W | `EDIT products/{id}` (REST also handles groups) |
| `set_product_domain(id, domain)` :375 / `product_domain(id)` :385 | ProductAccess → `ProductRepository` (**direct**) | W/R | **none** |
| `retire_product(id, to)` :396 | ProductAccess → `ProductRepository::retire` (**direct**; no RepointRefused checks) | W/D | partial: `POST products/{id}/repoint` goes through `ProductService::repoint` |
| `date_product(id, created, modified)` :408 | ProductAccess → `WpPostDates` | W | **none** |
| `product_address(id)` :419 / `product_at_slug(slug)` :428 / `set_product_address(id, slug, old_slugs, cloak)` :476 | ProductAccess → `ProductRepository` (**direct**) | R/W | partial: `permalink`/`link_cloaking` through `EDIT products/{id}`; old_slugs cannot be set |
| `product_with_link(url)` :462 | ProductAccess → `ProductRepository` (**direct**) | R | partial: `GET products?search=` |
| `trash_product(id)` :696 | ProductAccess → `ProductRepository` (**direct**; skips the ProductInUse check) | D | partial: `DELETE products` → `ProductService::trash`, which has the in-use guard |
| `imported_clicks(id)` :437 / `import_clicks(id, n)` :449 | ClickAccess → `ImportedClicks` (TableClickStore) | R/W | **none** |
| `product_variants(id)` :487 | VariantAccess → `VariantService::list` | R | **none** |
| `set_product_variants(id, rows)` :499 | VariantAccess → `VariantService::replace` | W | `EDIT products/{id}/variants` |
| `link_issue(id)` :510 / `import_link_issue(id,row)` :521 | IssueAccess → `LinkIssueRepository` (**direct**) | R/W | **none** |
| `issue_dismissed_until(id,bar)` :531 / `dismiss_issue(id,bar,until)` :542 | IssueAccess → `AlertDismissals` (**direct**) | R/W | partial: `POST products/{id}/alerts/dismiss` (fixed 7 days) |
| `table(id)` :553 / `put_table(id,data)` :566 | TableAccess → `TableRepository` (**direct**; no revision lock or TableRuleBroken checks) | R/W | **none** for read. Writes go through the many `tables/*` routes on TableService. |
| `opportunity_dismissed(post,url)` :577 / `dismiss_opportunity(post,url)` :589 | OpportunityAccess → `LinkLocationRepository`, keyed by post+url | R/W | partial: `POST/DELETE opportunities/locations/{row}/dismiss`, keyed by row id |
| `original_link(post,url)` :634 / `set_original_link(post,url,original)` :647 | OpportunityAccess → `LinkLocationRepository` | R/W | **none** |
| `link_ties(post,url)` :660 / `tie_link` :674 / `untie_link` :686 | OpportunityAccess → `LinkLocationRepository` | R/W | partial: `EDIT/DELETE opportunities/locations/{row}/assignment` → `OpportunityService::assign/unassign`, which adds publish and in_content checks |
| `block_for_shortcode(attrs)` :601 | BlockAccess → `GroupService::id_by_slug` + `ShortcodeFormat` | P | partial: `editor/shortcode` goes the other way |
| `ai_text(prompt,format)` :611 / `store_ai_text` :623 | AiTextAccess → `AiTextService::find/store` | R/W | **none** |
| `add_page(slug, ...)` :712 / `capability()` :721 | ExtensionScreen / constant | UI | n/a |

**Api operations with no REST equivalent at all:**

- check_product
- settings (read)
- save_settings with import semantics, including the `import` tab
- display_settings (read)
- product_field_rows (read)
- group_members (read)
- amazon_product / import_amazon_product
- views (read)
- tour_done (read)
- bulk_sync_pending
- bulk_sync_dismissed (read)
- sitestripe_notice_dismissed / dismiss_sitestripe_notice
- import_product
- product_fields (read)
- set_product_domain / product_domain
- date_product
- product_address / product_at_slug / set_product_address (old_slugs)
- imported_clicks / import_clicks
- product_with_link (exact match)
- product_variants (read)
- link_issue / import_link_issue
- issue_dismissed_until, and dismiss_issue with a custom `until`
- table (read) / put_table
- opportunity operations keyed by post+url (REST keys them by row id)
- original_link / set_original_link
- ai_text / store_ai_text
- version

Of these, the migration-oriented writes (`import_*`, `put_table`, `retire_product`, `date_product`, `set_product_address`, `import_clicks`, `import_link_issue`, `set_original_link`) **bypass service rules**. Do not expose them as agent abilities without wrapping them in the service rules.

## 6. Data model (shapes for ability input and output schemas)

### 6.1 Storage inventory (`Domain/Lifecycle/DataInventory`)

- **Options:**
  - `affibloom_settings`
  - `affibloom_display`
  - `affibloom_fields`
  - `affibloom_icons`
  - `affibloom_ai_texts`
  - `affibloom_db_version`
  - `affibloom_version`
  - `affibloom_activated_at`
  - `affibloom_upgrade_lock`
  - `affibloom_amazon_credentials`
  - `affibloom_amazon_rate` (quota ledger)
  - `affibloom_amazon_refresh`
  - `affibloom_amazon_bulk_sync`
  - `affibloom_amazon_import_batch`
  - `affibloom_amazon_import_lock`
  - `affibloom_sitestripe_notice`
  - `affibloom_bulk_add`
  - `affibloom_link_check`
  - `affibloom_link_check_lock`
  - `affibloom_link_index_state`
  - `affibloom_link_index_lock`
  - `affibloom_auto_detect_lock`
  - `affibloom_repair`
  - `affibloom_setup`
  - `affibloom_tour_done`
  - plus intro-box and alert-dismissal stores
- **Transients:**
  - `affibloom_cron_health`
  - `affibloom_link_issue_counts`
  - prefixes `affibloom_amazon_token_`, `affibloom_amazon_search_`, `affibloom_c_` (click repeat guard)
- **User meta:**
  - `affibloom_per_page`
  - `affibloom_saved_views`
  - `affibloom_bulk_sync_dismissed`
  - `affibloom_amazon_import_dismissed`
- **Post types:**
  - `affibloom_product`: product meta is `_affibloom_*`
  - `affibloom_table`: one meta holds the whole table
- **Taxonomy:** `affibloom_group`
- **Custom tables (prefixed):**
  - `affibloom_link_locations`
  - `affibloom_link_issues`: product_id PK, issue_type char(3), checked_url, detection_date, resolved, resolved_at, last_checked_at, failures, first_failed_at, pending_type
  - `affibloom_clicks`: day, product_id, post_id, location_id, button varchar(8), clicks
  - `affibloom_amazon_products`: asin, country, name, price, currency, base_url, monetized_url, image, out_of_stock, is_prime, savings_amount, savings_percent, savings_basis, features, source, last_updated, price_amount, basis_amount
  - `affibloom_amazon_short_links`: id, short_url, product_id
  - `affibloom_url_variants`: id, parent_id, name, variant_key, variant_kind, created_at, updated_at
  - `affibloom_detected_links`: id, url, url_hash, network, affiliate_id, advertiser_id, deep_link, domain, product_id, detected_at
- **Cron hooks:**
  - `affibloom_daily`
  - `affibloom_link_check_batch`
  - `affibloom_link_check_product`
  - `affibloom_amazon_refresh`
  - `affibloom_amazon_refresh_pass`
  - `affibloom_amazon_bulk_sync`
  - `affibloom_amazon_import`
  - `affibloom_genius_cleanup`
  - `affibloom_link_index_start`
  - `affibloom_link_index_batch`
  - `affibloom_link_index_daily`
  - `affibloom_bulk_add`
  - `affibloom_auto_detect`
  - `affibloom_auto_detect_daily`
- **Log folder:** `uploads/affibloom-logs/`. Files are named `YYYY_MM_DD_<type>.log.php` and begin with an `<?php exit; ?>` guard line. They are kept for 14 days.

### 6.2 Product (`Domain/Product/Product`, post type `affibloom_product`)

| Field | Type | Stored as | Default / notes |
|---|---|---|---|
| id | ?int | post ID | |
| name | string | post_title | required non-empty. Placeholders: 'Add a Link Title', 'Amazon'. A product named exactly "Amazon" is renamed on read (`get()` writes). |
| slug | string | post_name | edited as input `permalink`, cleaned by ProductSlug::clean |
| old_slugs | list<string> | `_affibloom_old_slugs` | kept when the slug changes. Not editable via REST (Extension only). |
| url | AffiliateUrl | `_affibloom_url` | http/https with a host. InvalidField 'empty' / 'invalid_url'. A bare ASIN becomes an Amazon link. |
| type | ProductType | `_affibloom_type` | `other` \| `amazon` (derived from the URL) |
| asin, amazon_country, search_key | string | meta | derived for Amazon |
| new_tab, nofollow, sponsored, show_disclosure | bool | meta "1"/"0" | defaults copied from settings by `Product::draft()` |
| cloak | bool | `_affibloom_cloak` | input key `link_cloaking`. Missing reads as off. |
| detect_opportunities | bool | `_affibloom_detect_opportunities` | input key `is_opportunity`. Missing reads as on. |
| prime | bool | `_affibloom_prime` | on unless "0" |
| show_price | ?bool | meta | '' or null follows the site's Show Price |
| show_features | bool | meta | |
| show_description | ?bool | meta | **not editable through any input** (Lasso import only) |
| theme | ?Theme | meta | '' or null follows the display type's theme. Otherwise one of Cactus, Cutter, Flow, Geek, Lab, Llama, Money, Splash. |
| image_url / image_id | string / int | meta | a media item wins over a URL |
| button_text, badge | string | meta | icon-span markup only (`ProductInput::icon_markup`) |
| buttons | Buttons | `_affibloom_buttons` + `_affibloom_primary_position` | list of `{url, text, new_tab=true, nofollow=true}`. `primary_position` (0..n) places the default button among them. Button URLs pass `LinkNormaliser::button` (never refused). |
| price | string | meta | wp_kses with PRICE_TAGS (br, p, b, strong, i, em, u, s, strike, span, each with style/class) |
| description | string | meta | wp_kses_post plus emoji encoding |
| disclosure | string | meta | |
| features | list<string> | meta | |
| old_genius_url, old_genius_url2 | string | meta | geni.us history |
| groups | (taxonomy) | `affibloom_group` terms | REST `groups`: IDs or names. A name creates a group (`GroupService::set_for_product`). |
| custom fields | ProductFields | `_affibloom_fields` | list `{field:int, value:string, visible:bool=true, show_name:bool=false}`. show_name applies to ratings only. |

**REST output shapes:**

- `ProductResource::summary`: `{id, name, url}`.
- `ProductResource::full` adds: `type, asin, button_text, new_tab, nofollow, buttons[], primary_position, theme('' or name), image_url, image_id, badge, price, show_price, show_features, description, disclosure, sponsored, show_disclosure, prime, slug, cloak, detect_opportunities, public_link, groups[{id,name}]`.

**`EDIT products/{id}` input keys (ProductsController::field_args):**

- Strings: name, url, button_text, theme, image_url, badge, price, description, disclosure, permalink
- Booleans: new_tab, nofollow, sponsored, show_disclosure, prime, show_price, show_features, link_cloaking, is_opportunity
- Integers ≥0: image_id, primary_position
- Arrays: groups (int|string[]), features (string[]), buttons (object[] {url,text,new_tab,nofollow})

**ValidationFailed codes:** `name` => required; `url` => required | invalid_url | already_exists (revives a deleted product).

**Dashboard list filters (`ProductService::list`):**

- SearchTerm: free text; an ASIN pattern `/^B[A-Z0-9]{8,}$/i`; post id
- LinkKind: '' \| amazon \| non_amazon
- page
- per_page: 10 \| 25 \| 50, default 10
- group: 0 = all, -1 = not in a group, otherwise a term id
- post_id
- AlertListing: '' \| broken-links \| out-of-stock \| opportunities
- Placement: '' \| has_placements \| no_placements
- ListOrder:
  - columns `alert`, which sorts ascending first
  - columns `locations`, `clicks`, `opportunity_count`, which sort descending first
  - directions asc \| desc
- TableFilter: '' \| in_table \| not_in_table

**AddedLink:** `{product, already_existed}`. **Bulk add:** at most 10 non-blank lines per run. `progress` returns `{running, percent}`.

### 6.3 Variants (`affibloom_url_variants`)

- Variant fields: `{id, product_id, name, key, kind}`.
- VariantKind:
  - `permalink`: for non-Amazon products; the key is a slug
  - `amazon_tag`: for Amazon products; the key is a tracking tag
- `replace(product, rows[{name,key}])` replaces the whole list.
- InvalidField field `variants.<i>.key`, reasons:
  - `variant_key_empty`
  - `variant_key_twice`
  - `variant_key_own_slug`
  - `variant_key_other_variant`
  - `variant_key_post`
  - `variant_key_product`

### 6.4 Custom fields (option `affibloom_fields`)

- Field shape: `{id, name, type, description}`.
- FieldType values: `text`, `copy_clipboard`, `textarea`, `number`, `rating`, `bulleted_list`, `numbered_list`, `label`, `button`, `image`, `editor`, `product_name`. Only the first seven can be chosen when creating a field.
- Built-in fields (FieldBuiltIn: only the title can be renamed; they cannot be deleted):

| ID | Name | Type / note |
|---|---|---|
| 1 | Primary Rating | rating |
| 2 | Pros | textarea |
| 3 | Cons | textarea |
| 99989 | Description | editor, table-only |
| 99990 | Product name | |
| 99991 | Product Image | |
| 99992 | Primary Button | |
| 99993 | Secondary Button | |
| 99994 | Price | label |

- New field IDs start at 100.
- Rules:
  - name: 1-80 chars; reasons `field_title_required` / `invalid_name`
  - description: ≤1000 chars; reason `field_description_long`
  - value: ≤1000 chars; reason `rows.<id>` `field_value_long`
  - rating: clamped to 1-5 with 1 decimal
- Errors: FieldNotFound, FieldInUse (delete while any product has it), FieldBuiltIn.
- Lists are paged with PER_PAGE 10.

### 6.5 Groups (taxonomy `affibloom_group`)

- Group shape: `{id, name, slug, description, count}`. count is published products only.
- name: trimmed and required (`group_name_required`), unique (`group_name_taken`). The slug is kept when renaming.
- Members have an explicit order (`reorder`).
- Errors: GroupNotFound, GroupInUse (delete with products), AlreadyInGroup.
- Display use: `[affibloom type="grid|list|gallery" group="<slug>"]`.

### 6.6 Comparison tables (post type `affibloom_table`, one meta)

- Table fields:
  - `id`
  - `name` (post title)
  - `style`: `row` \| `column`
  - `theme`: one of the 8; default Cactus
  - `products`: list `{id, badge}`
  - `groups`: list `{id: string, fields: list<int>}` (the rows or columns)
  - `values[product][field] => string`
  - `show_headers`, `show_field_name`: bool
  - `revision`: int
- **Every write takes the stored `revision`.** A mismatch throws `TableChanged`, which REST answers with 409 `affibloom_table_changed`.
- Starting layout when the first product is added: fields 99991, 99990, 1, 99994, 99992.
- `order` input takes one of:
  - `{products:[ids]}`
  - `{groups:[ids]}`
  - `{cell:{group, fields:[ids]}}`
- TableRuleBroken rules:
  - `product_invalid`
  - `product_exists`
  - `product_missing`
  - `no_products`
  - `empty_group`
  - `group_missing`
  - `group_invalid`
  - `field_exists`
  - `field_missing`
  - `field_invalid`
  - `cell_missing`
  - `invalid_order`
- InvalidField reasons: `table_name_required`, `table_title_blank`, `table_button_text`, `table_button_url`.
- TableInUse is thrown on delete while content shows the table.
- `builder()` returns `{table, fields: id=>Field, names: product=>name, amazon: product=>live price}`.
- `clone()` returns `{table, page}`.
- `places()` returns `{items[{id,title}], total, page, pages}`, 6 per page.
- TablePage PER_PAGE is 10.

### 6.7 Display settings (option `affibloom_display`)

Stored as `{columns: 1-3 (default 3, site-wide), single|grid|list: {theme, palette, elements, density{preset, values}, layout{desktop..., mobile?}}}`.

**`update_type(type, input)` input:**

- `theme`: Cactus \| Cutter \| Flow \| Geek \| Lab \| Llama \| Money \| Splash
- `palette`:
  - colours: `main, title, background, button_text, pros, cons, button, secondary_button`. Each is hex 3/4/6/8, rgb/rgba/hsl/hsla, or a CSS keyword.
  - texts: `primary_button_text, secondary_button_text, badge_text`. Icon-span markup, ≤500 chars.
  - defaults: #000000, #000000, #ffffff, #ffffff, #22baa0, #e06470, #22baa0, #22baa0; 'Buy Now', 'Our Review', ''.
- `elements_present` + `elements{badge, image, title, price, prime, desc, proscons, primary, secondary, timestamp}` (bools)
- `density{preset: compact|balanced|spacious, base, values{gap, padding, spaceBetween, titleSize, titleLines, descSize, descLines, priceSize, buttonSize, imageHeight}}`
  - Limits:

    | Value | Range | Step |
    |---|---|---|
    | gap | 0-48 | 2 |
    | padding | 0-48 | 2 |
    | spaceBetween | 0-28 | |
    | titleSize | 11-40 | |
    | descSize | 10-22 | |
    | priceSize | 10-26 | |
    | buttonSize | 10-22 | |
    | imageHeight | 48-280 | 4 |
    | titleLines / descLines | one of 1, 2, 3, 0 | |

  - Presets (gap/padding/spaceBetween/titleSize/titleLines/descSize/descLines/priceSize/buttonSize/imageHeight):

    | Preset | Values |
    |---|---|
    | compact | 12/8/4/24/0/16/0/14/15/140 |
    | balanced | 20/16/10/26/0/16/0/16/15/280 |
    | spacious | 32/26/16/30/0/17/0/19/15/320 |

- `layout{desktop{...}, phone_present, phone{...}}`. `phone` takes the same keys as `desktop` except mobileOverflow. Desktop keys and values:

  | Key | Values |
  |---|---|
  | orientation | stacked \| side-by-side |
  | imagePosition | left \| right \| top \| bottom |
  | align | left \| center \| right |
  | buttonAlign | spread \| left \| center \| right |
  | ctaWidth | hug \| full |
  | mobileOverflow | stack \| swipe |
  | imageFit | contain \| cover |

  - Defaults for single and list: side-by-side, right, left, spread, hug, stack, contain.
  - Grid overrides: stacked, top, center.
- `columns`: 1-3

**Other methods and values:**

- Refused keys are returned. `preview(type, input)` stores nothing. `reset()` resets all types.
- DisplayType: `single` \| `grid` \| `list`.
- List bullets: ordered `decimal, alpha, roman`; unordered `square, circle, hide`.
- Grid columns: classic default 2, gallery default 4. Shortcode `columns` accepts 1-5.

**Shortcode overrides per display (`OverrideCatalog::FIELDS`):**

| Display | Overrides |
|---|---|
| single | title, title_url, title_type, description, badge, price, field, rating, theme, primary_url, primary_text, secondary_url, secondary_text, image_url, disclosure_text, anchor_id |
| button | theme, button_type(secondary), primary_url, primary_text, anchor_id |
| image | image_url, anchor_id |
| grid | columns, compact, limit, title, description, badge, price, field, rating, theme, title_type, anchor_id, disclosure |
| list | bullets, description, price, field, rating, theme, title_type, anchor_id |
| gallery | columns, limit, anchor_id |
| table | anchor_id, data_nosnippet |

- Toggle values: '' \| hide \| show \| enable \| disable.
- DisplayKind: single, button, image, link, field, grid, list, gallery, ai-text, table.
- FieldPart: title, image, thumb, button, price, list_price, amount_saved, percentage_saved, rating, star_rating, description, reviews, url, link, last_update.
- Schema attributes: schema_review, schema_pros_cons, schema_price, schema_price_currency.

### 6.8 Settings (option `affibloom_settings`; `SettingsService::FIELDS`)

- Shown tabs (`tabs()`): `general`, `display`, `amazon`.
- Hidden tabs: `logs`, `setup_display`, `setup_amazon`, `setup_analytics`, `import`.
- `saves(tab)` is true for the shown tabs and `logs`. `display` has its own REST route. An unknown tab throws `InvalidArgumentException`, which REST answers with 404 `affibloom_unknown_tab`.
- `update_tab`: an absent bool means **false**, and invalid values keep their old value. Refused keys are returned.
- `import`: an absent bool keeps its value.
- `reset_tab(tab)` restores the defaults. Keys shared with another tab are reset too.
- `set_tracking_id(id)` sets only `tracking_id`.

| Tab | Key | Type / allowed | Default |
|---|---|---|---|
| general | new_tab, nofollow, sponsored, show_disclosure, allow_duplicates, link_cloaking, detect_opportunities, auto_detect_links | bool | true |
| general | ga_tracking_id | GA ids, ≤200 chars | '' |
| general | ga_click_tracking, ga_pageview, ga_anonymize_ip | bool (analytics rules link them) | false |
| general | click_tracking | bool | true |
| general | link_prefix | slug ≤200 (sanitize_title); changes are kept in `cloak_prefix_history` | '' |
| general | smart_css | bool | true |
| general | permission | administrator \| editor \| author \| contributor \| subscriber (only `manage_options` users can change it via REST) | 'administrator' |
| general | cpu_threshold | int 1-100 | 65 |
| general | scan_post_types, scan_custom_fields | subsets of `DetectionChoices::post_types()` / `custom_fields()` (ACF). A change starts a link-index rebuild. | [] |
| general | disable_help_tips | bool | false |
| general | delete_data_on_uninstall | bool (manage_options only) | false |
| general (support view, only with the `_support` marker) | keep_original_domains (domains), cron_interval (0-3), manual_process_limit (clamped 1-3), process_limit (bool), fontawesome_svg (bool) | | [], 0, 2, false, false |
| display | disclosure_text | text ≤500 | 'We earn a commission if you make a purchase, at no additional cost to you.' |
| display | show_price | bool | true |
| display | show_disclosure | bool (shared with general) | true |
| display | show_disclosure_grid | bool | false |
| display | show_disclosure_table | bool | true |
| display | link_from_display_title | bool | true |
| display | keep_site_stripe_ui | bool | false |
| display | custom_css | CustomCss::clean | '' |
| amazon | tracking_id | `/^[a-zA-Z0-9-_.]+-\d{2,3}$/i` or '' | '' |
| amazon | multiple_tracking_ids | bool | true |
| amazon | tracking_id_whitelist | sorted set of tracking ids; removed ids go to the blacklist | [] |
| amazon | auto_monetize_amazon | bool | false |
| amazon | show_prime | bool | true |
| amazon | show_discount_pricing | bool | false |
| amazon | update_pricing_daily | bool | true |
| amazon | pricing_locations_only | bool | true |
| amazon | keep_title_when_url_replaced | bool | true |
| amazon | shorten_amazon_links | bool | true |
| amazon | keep_genius_formatting | bool (a change queues GeniusCleanup) | true |
| amazon | scan_sitestripe_in_post_content | bool | false |
| amazon | days_before_out_of_stock_alerts | int 0-30 | 0 |
| amazon | default_country | us, au, br, ca, cn, fr, de, in, it, jp, mx, nl, se, sg, es, tr, ae, gb | 'us' |
| logs | enable_logs | bool | false |
| import (hidden) | tracking_id_blacklist (tracking ids), default_thumbnail (url), education_hidden (⊂ links, domains, content) | | [], '', [] |
| setup_display / setup_amazon / setup_analytics | subsets of the above (wizard steps) | | |

- **Amazon credentials** are stored separately in `affibloom_amazon_credentials`. FIELDS: `credential_id, secret, version, partner_tag`.
- CredentialsState: `not-set-up` \| `saved` \| `validated` \| `refused`.
- `validate()` makes an HTTP call to the Creators API token endpoint. Failures throw `CredentialsNotValidated(amazon_missing|amazon_rejected|amazon_unavailable, missing[])`.
- `save()` returns null or a reason suffix, which REST reports as `amazon-unverified-<reason>`.
- **Never expose `secret` in ability output.**
- **LinkDefaultsService::apply_to_all(key, bool)** pushes one switch to every product. KEYS: `new_tab, nofollow, sponsored, show_disclosure, link_cloaking (→ product cloak), detect_opportunities`.

### 6.9 Saved views (user meta `affibloom_saved_views`)

- Limits: at most 30 per user; name ≤80.
- Reason codes: `view_name_empty`, `view_name_too_long`, `view_limit`.
- View fields: `{id, name, term, link_kind, per_page, group, filter ('broken-links'|'out-of-stock'|'opportunities'|''), placement, order, tables}`.
- Stored as `{id, name, filters{s, link_type, per_page, group, filter, placements, orderby, order, comparison_table}}`.
- `delete` throws `ViewNotFound`.

### 6.10 Link health

**IssueType:**

| Code | Meaning |
|---|---|
| '200' | ok |
| '000' | out of stock |
| '404' | not found |
| '500' | server error |
| '' | none |
| 400-511 | other HTTP codes, labelled in IssueDefinitions |

**LinkIssue fields:** `{product_id, issue_type, checked_url, detection_date, resolved, resolved_at, last_checked_at, failures, first_failed_at, pending_type}`.

**AlertState kinds:** broken, out-of-stock, checked, pending, none.

**LinkIssueQuery:**

- `counts` returns `{broken, out_of_stock, opportunities, warm_up, amazon_api}`.
- `notices` returns `{broken, out_of_stock, amazon_unchecked}`.
- `dismiss(product, bar)` closes the bar for 7 days. Bars are `AlertDismissals::BROKEN` / `OUT_OF_STOCK`; REST rejects other values with `affibloom_invalid_alert_type`.
- An issue is confirmed after 3600 s (CONFIRM_AFTER).
- `days_before_out_of_stock_alerts` delays out-of-stock alerts.

**Checks:** daily pass plus a per-product check after each save. Amazon products are checked through the Creators API (Q) when it is configured; other links get an HTTP status check (H).

### 6.11 Link index, locations and opportunities

**LinkLocation (`affibloom_link_locations` row):**

- Fields: `host_id, host_url, source, occurrence, product_id, link_type, display_type, url, url_md5, anchor_text, domain, asin, tracking_id, country, no_follow, new_window, affiliate_platform, detected_at, display_ref ("group:<id>"|"table:<id>"), original_url, is_ignored (dismissed), assigned_product_id (monetized), use_original`.
- LinkType: product, internal, external, sitestripe, WpRecipeMaker, MvCreate.
- Location display types: text, image, single, grid, list, gallery, table.

**Pages:**

- `LocationService::page(product, search, order, page)` returns a LocationPage `{items: LocationHost[], total, page, per_page=10}`.
- `clicks(page, now)` returns the 30-day clicks for each location.

**LinkIndexStatus::figures:**

- Returns `{status: idle|running, done, total, eta: ?int, last_updated: UTC|'', links_indexed}`.
- RebuildState: idle \| running. `start()` returns false while a rebuild is running; REST answers with `affibloom_rebuild_running`.

**LinkIndexStats (CLI):** `{hosts, links, tied, products, by_type, latest}`.

**OpportunityQuery:**

- kinds: links, domains, domain, content, post
- sort columns per kind:

  | Kind | Sort columns |
  |---|---|
  | links | url, post_title, suggestion |
  | domains | domain, count |
  | domain | url, post_title |
  | content | post_modified, detection_title, detection_slug, count |

- OpportunityPage: `{items, total, page, per_page=10}`. Items are Opportunity, DomainCount, DetectedLink or ContentRow.

**ContentFilter:** `{show: all|unmonetized, post_type, category, min_clicks}`. min_clicks uses 30-day clicks.

**OpportunityService:**

- `assign(row, product)` returns '' \| gone \| in_content \| no_product.
- `unassign(row)` returns '' \| gone \| in_content.
- `dismiss` / `restore(row)` return a bool; false means the row is gone.
- `host_of(row)` gives the post id for the `edit_post` check.

**IntroBoxes BOXES:** links, domains, content.

**ContentExport:** CSV generator. `count()` is 0 when there is nothing to export.

### 6.12 Clicks (`affibloom_clicks`)

- Rows are aggregated per day, product, post, location and button. Button values: `title`, `image`, `link`.
- The tracker reads the POST body `{p: product, h: host post, l: location row, b: button}` (≤1024 bytes) and applies these filters:
  - a bot filter
  - `click_tracking` must be on
  - the post must be public
  - a repeat guard drops repeats within 30 s
- ClickReport: `totals_for(ids)`, `total()`, `by_location(ids)`, `since()`. **Always the last 30 days.**
- Retention: 400 days.
- Imported Lasso click totals are kept separately (`ImportedClicks`, Extension only).

### 6.13 Amazon

- **AmazonProduct (row):** `asin, country, name, price, currency, base_url, monetized_url, image, out_of_stock, savings_amount, savings_percent, savings_basis, features, source, last_updated, is_prime, price_amount, basis_amount`.
- **Data freshness:** RefreshPolicy MAX_AGE_HOURS is 24.
- **AmazonDataService::refresh(product)** returns `{product, data, renamed}`. Failures throw `RefreshFailed(reason)`, where reason is one of `not_found`, `not_amazon`, `amazon_not_configured`, `amazon_failed`, `amazon_no_image`.
- **Search:**
  - `AmazonSearchService::search(user, keywords, page)` returns a SearchPage of SIZE 10, up to page 10.
  - Results are remembered per user. `selected(user, asins)` returns the URLs to create.
  - Failures throw `SearchRefused(not_configured|unavailable|failed|invalid_selection)`.
- **Bulk sync:**
  - `start()` fails with `BulkSyncRefused(running|nothing|not_configured)`. A run holds at most 500 products (LIMIT).
  - `status()` returns `{running, percent, total, counts{succeeded, skipped, failed}, failures[{id, reason}], completed, pending}`.
  - `banner(user)` returns `{pending, running, can_sync}` or null.
- **Amazon import:**
  - `AmazonImportStatus::to_array()` returns `{running, queue_count, dashboard_count, links_indexed, complete, batch_total, batch_completed, batch_percent}`.
  - The import runs every 5 minutes while `auto_monetize_amazon` is on.
- **CatalogError** carries a kind: AuthFailed, HttpError, ApiError, NotFound, Throttled or ItemNotAccessible. Throttled also carries `retry_after`. The quota guard is 8640 calls per day, of which 864 are reserved; the per-run budget is 1 s per call.

### 6.14 Jobs, logs, icons, setup

- **Jobs:** `JobBoard::running()` returns `list<JobProgress{name, done, total}>`. GET jobs adds `line` and `count`. Job names:
  - 'Bulk Add Links'
  - 'Scan all links'
  - 'Checking for broken links'
- **Due jobs:** `DueJobs::run_due(now)` runs the due Affibloom cron events. It is reached through POST jobs/run-due, which answers `{status:false, message, ran}` when WP-Cron looks broken.
- **Logs:**
  - LogType: `link_database`, `amazon`, `amazon_api_error`, `url_issue_check`, `duplicated_slug`, `sql_errors`.
  - `LogFiles::newest(type)` returns the text of the newest log, or ''.
  - `prune` removes logs older than 14 days.
  - Logs are only written when `enable_logs` is on, unless forced.
- **Icons:**
  - Icon fields: `{css_class (/^[a-z0-9]+(?:-[a-z0-9]+)*-icon$/), name (≤40), url, attachment, imported}`.
  - InvalidField reasons: invalid_class, invalid_name, invalid_image. IconSet errors: not_found, imported (site-CSS icons cannot be removed).
  - The first `all()` call imports the icons defined in the site's CSS.
- **Setup and tour:**
  - SetupFlag holds a state string. SetupState offers `on_activation`, `take_first_visit` (true once) and `finish`.
  - TourState offers `done` and `finish`; it applies site-wide.

## 7. Error handling conventions

### 7.1 Exceptions thrown by Application and Domain code

| Exception | Payload | Thrown by |
|---|---|---|
| `Domain\...\InvalidField` (extends DomainException) | `field`, `reason` | product URL, fields, groups, views, icons, variants, tables, bulk add (`urls`/`empty`) |
| `ValidationFailed` | `errors` field => code | `ProductService::update/import`, `ProductInput::changes` |
| `DuplicateLink` | `other` Product | `ProductService::update` |
| `ProductNotFound` | | update, delete, preview |
| `ProductInUse` | `ids` | delete, trash (all-or-nothing) |
| `RepointRefused` | `reason`: repoint_ids \| repoint_source \| repoint_target \| repoint_url \| repoint_mismatch | repoint |
| `BulkAddRunning` | | `BulkAddService::start` |
| `FieldNotFound` / `FieldInUse` / `FieldBuiltIn` | | FieldsService |
| `GroupNotFound` / `GroupInUse` / `AlreadyInGroup` | | GroupService |
| `ViewNotFound` | | SavedViewService::delete |
| `TableInUse` / `TableChanged` / `TableRuleBroken(rule)` | | TableService |
| `BulkSyncRefused(reason)` | running \| nothing \| not_configured | BulkSyncService::start |
| `CatalogError(kind, retry_after)` | | Amazon catalog |
| `CredentialsNotValidated(reason, missing[])` | | CredentialsService::validate |
| `RefreshFailed(reason, kind)` | | AmazonDataService::refresh |
| `SearchRefused(reason)` | | AmazonSearchService |
| `StepFailed(step)` | | Migrations::run |
| `InvalidArgumentException` | | unknown settings tab; `LinkDefaultsService` unknown key |
| `RuntimeException` | | storage refused (product insert or delete, variants) |

**Non-exception results:**

- Several services return reason strings instead of throwing. `OpportunityService::assign/unassign` returns '' or a code. `SettingsService::update_tab`, `SettingsService::import` and `DisplaySettingsService::update_type` return refused keys.
- Several return null for "gone": `TableService::*` returns `?Table`, `ProductService::get`, `FieldsService::get`, `GroupService::get`.
- Several return bool: `LinkIndexRebuild::start` (false when running), `TableService::delete` (false when gone), `OpportunityService::dismiss/restore`.

### 7.2 WP_Error conventions in the REST layer (reuse them in abilities)

- `FieldError::from(InvalidField)` builds `WP_Error('affibloom_invalid_field', <message>, ['status'=>422, 'fields'=>[field => message]])`. `Messages::for_reason(code)` turns every reason code above into human text, so abilities should reuse both.
- `affibloom_invalid` returns 422 with `fields` (ValidationFailed).
- Other codes, with statuses verified in `src/Interface/Rest`:

| Status | Codes |
|---|---|
| 400 | `affibloom_repoint_refused`, `affibloom_invalid_selection`, `affibloom_invalid_display`, `affibloom_invalid_alert_type`, `affibloom_export_filter` |
| 401 / 503 | credentials failure `affibloom_<reason>` (amazon_rejected → 401, amazon_unavailable → 503) |
| 404 | `affibloom_not_found`, `affibloom_product_not_found`, `affibloom_unknown_tab`, `affibloom_location_gone`, `affibloom_location_not_found`, `affibloom_table_not_found`, `affibloom_table_product_missing`, `affibloom_table_field_missing`, `affibloom_table_cell_missing` |
| 409 | `affibloom_duplicate` (data `from`/`to` offers), `affibloom_in_use` (data `ids`), `affibloom_group_in_use`, `affibloom_field_in_use`, `affibloom_field_built_in`, `affibloom_already_in_group`, `affibloom_bulk_running`, `affibloom_rebuild_running`, `affibloom_tied_in_content`, `affibloom_table_changed`, `affibloom_table_in_use`, `affibloom_table_product_exists`, `affibloom_table_no_products`, `affibloom_table_empty_group`, `affibloom_table_field_exists`, `affibloom_table_invalid_order` |
| 422 | `affibloom_invalid_field`, `affibloom_invalid` (ValidationFailed), `affibloom_invalid_product` (assign with an unpublished product), `affibloom_amazon_missing`, `affibloom_unknown_default` (LinkDefaults key), `affibloom_table_product_invalid`, `affibloom_table_group_invalid`, `affibloom_table_field_invalid` |
| 500 | `affibloom_not_deleted`, `affibloom_variants_not_saved` |
| computed per reason | `affibloom_search_<reason>`, `affibloom_bulk_sync_<reason>`, `affibloom_<refresh reason>` (AmazonController maps each reason to a status) |
- Status codes in use: 400, 401, 404, 409, 422, 500, 503. Bulk sync start answers 202.
- Successful responses are wrapped as `{data: ...}`. Many also carry `html` or `redirect_to`, which are UI-only.

## 8. Ten most important findings for the Abilities/MCP plan

1. **There is no DI container.** All wiring is in `Plugin::modules()` (src/Plugin.php:593). The registrar must be a new `Module` added to that return array next to `ReadyAction` (:714). It receives the local service instances and private getters and hooks `wp_abilities_api_categories_init` and `wp_abilities_api_init`. About 20 services exist only inline inside a controller's constructor arguments: LinkDefaultsService, ClickReport, PriceRefreshService, JobBoard, DueJobs, IssueLinksExport, LocationPreview, AmazonImport, SetupState, TourState, AiTextService and others. Promote them to memoised getters first so that REST and abilities share them.
2. **Many reads have no REST GET.** Missing reads include a single product, settings values, display config, credentials state, product field rows, variants, group members, a group, a field and its usage, saved views, table data, logs, icons, dashboard counts, and per-product clicks. Admin screens render them server-side. Abilities must call the services directly; REST cannot serve as the reference.
3. **REST controllers orchestrate several services per request and return HTML.** Examples: product update plus groups plus slug-conflict warning; settings save plus credentials plus geni.us cleanup; Amazon search selection plus create loop. Abilities must replicate this orchestration in a shared application-level "use case" layer, or a thin adapter, and return structured data (`ProductResource`, `to_array()`), not templates.
4. **Seven user-meaningful operations are CLI-only or cron-only:** check one product's link now, run the full link check, index one post inline or dry-run, run Amazon price refresh now, run the Amazon import batch now, create products for auto-detected links now, and the Amazon quota left today. Also five are Extension-only: `check_product`, `import_product`, `save_settings` with import semantics, `bulk_sync_pending`, and `store_ai_text`. These are the gaps to close for "100% of functionality".
5. **The Extension Api bypasses service rules for several writes:** `trash_product` skips ProductInUse, `put_table` skips the revision lock and rules, `retire_product` skips the repoint checks, and `import_amazon_product`, `import_link_issue`, `set_product_address`, `date_product`, `import_clicks` and `set_original_link` are direct repository writes. They are migration tools. Do not mirror them as agent abilities without service-level guards.
6. **Several operations make outbound HTTP calls or spend the shared Amazon quota** of 8640 per day (864 reserved, at least 1 s per call): `create_from_url`, `update` when the URL changes, Amazon `refresh`/`search`/`validate`, bulk sync, price refresh, link checks, and `AmazonImport`. Abilities must be annotated non-idempotent or expensive, and should show `GuardedCatalog::left_today()`. Long jobs (bulk add, bulk sync, link index rebuild, link check pass) are asynchronous through WP-Cron with progress via `JobBoard` and status methods. Expose them as start plus status pairs, never inline.
7. **Settings writes have two semantics.** `update_tab` treats an absent boolean as **false**, which is dangerous for partial agent updates. `import` keeps absent booleans. `permission` and `delete_data_on_uninstall` are protected for non-`manage_options` users only in the controller, not in the service, so the ability must re-apply that check. Credentials (`secret`) must never be returned.
8. **Comparison-table writes need the optimistic-lock `revision`.** Every TableService mutator takes `(id, revision, ...)` and throws `TableChanged`, so abilities must read before writing and return the new revision. TableRuleBroken and InvalidField carry stable reason codes that map to `Messages::for_reason`.
9. **Some reads have hidden writes:**
   - `ProductService::get` renames a product titled "Amazon" to its stored Amazon name.
   - `IconService::all` imports site CSS icons on the first call.
   - `BulkAddService::progress` wakes the background job.
   - `RepeatGuard::first` writes a transient.

   `readonly` and `idempotent` annotations must account for this. `ProductService::delete` and `FieldsService::delete`, `GroupService::delete` and `TableService::delete` are permanent (`destructive: true`). `trash` is reversible.
10. **Data-model gaps and dead code:**
    - `show_description` and `old_slugs` cannot be edited through any input except Extension imports.
    - Clicks are kept for 400 days but only 30-day totals are ever computed. A "clicks over a date range" ability needs a new query.
    - `LinkCheckService::resolve_out_of_stock` and `::amazon_api` have no caller.
    - Errors are well-structured: exceptions carry reason codes, `FieldError` gives 422 with `fields`, and `Messages::for_reason` maps codes. Abilities should map exceptions to `WP_Error` with the same codes and statuses.
