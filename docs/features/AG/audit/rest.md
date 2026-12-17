# Affibloom 1.0.13 — REST layer inventory (`src/Interface/Rest/`)

Read-only audit. Every file in `src/Interface/Rest/` (34 files, 6,500 lines) was read in full. Plugin root:
`C:\Users\DevRupash\Local Sites\plugin-dev\app\public\wp-content\plugins\affibloom`.

## 0. Totals and conventions

- **Namespace:** every route is `affibloom/v1` (`ProductsController::NAMESPACE`, `ProductsController.php:169`). No other namespace is registered by the plugin. `register_rest_route` appears nowhere outside `src/Interface/Rest/`. The three post types/taxonomy have `show_in_rest => false` (`ProductPostType.php:72`, `TablePostType.php:50`, `GroupTaxonomy.php:43`), so **no core `/wp/v2/*` CRUD exists for products, tables or groups**.
- **74 routes, 90 method-endpoints** across **27 route-registering controllers**. The other 7 files are helpers (section 3).
- One more surface: **`ProductLinkSearch` + `ProductSearchHandler`** change core `GET /wp/v2/search` so products appear in Gutenberg's link popover. That is not a new route and is not counted (row 91).
- WordPress method constants: `READABLE` = GET (HEAD too). `CREATABLE` = POST. `EDITABLE` = **POST, PUT, PATCH** (any of the three works). `DELETABLE` = DELETE. Literal `'PUT'` and `'PATCH'` strings appear only in TablesController.
- Response envelope: most JSON answers are `{ data: {...} }`. Exceptions with no envelope: `/jobs`, `/jobs/run-due`, `/link-index`, `/link-index/rebuild`, `/display-preview`, `/products/{id}/preview`, `/locations/{id}/preview`. 204-no-body answers: `/clicks`, `/notices/sitestripe/dismiss`, `/amazon/bulk-sync/dismiss`, `/amazon-import/dismiss`, `/opportunities/intros/{box}`, `/setup/done`, `/tour/done`.
- Errors are `WP_Error` with code `affibloom_*`, `data.status`, and sometimes `data.fields` (map from field to message), `data.state`, `data.ids`, `data.from`, `data.to`.
- **Auth:** there is no custom nonce check anywhere. The routes rely on core REST cookie auth (`X-WP-Nonce`), so Application Passwords / an MCP adapter calling the services as a logged-in user pass the same `current_user_can` checks.
- Abbreviations used in the table:
  - **P** = `current_user_can( Capabilities::PRODUCTS )` → `'affibloom_products'`
  - **S** = `current_user_can( Capabilities::SETTINGS )` → `'affibloom_settings'`
  - **IB** = `current_user_can( Capabilities::INSERT_BOXES )` → `'edit_posts'`
  - **PERM** = `Capabilities::PERMISSION` → `'manage_options'`
  - `App/` = `src/Application/`, `Dom/` = `src/Domain/`, `Inf/` = `src/Infrastructure/`, `Adm/` = `src/Interface/Admin/`
  - "HTML" means the answer carries markup rendered from a `templates/admin/partials/*` file through `Interface\Template::fetch`. An agent cannot use that markup; it needs structured data.
  - **Quota** = a call through `App/Amazon/GuardedCatalog.php` that counts against the Creators API daily limit: `DAILY_LIMIT = 8640`, `RESERVE = 864`, at least 1 s between calls, global 429 back-off. `verify()` (the token check) is paced but **not** counted. The plugin has **no PA-API 5 code**: every Amazon call goes to `Inf/Http/CreatorsApiCatalog.php` (`creatorsapi.amazon`, Cognito/LwA token).

## 1. Capability model

- `Adm/Capabilities.php`:
  - `PRODUCTS = 'affibloom_products'`: products, dashboard and every Affibloom screen.
  - `SETTINGS = 'affibloom_settings'`: site-wide settings.
  - `PERMISSION = 'manage_options'`: who may use Affibloom. Administrators only.
  - `INSERT_BOXES = 'edit_posts'`: place displays in posts (search products/groups/tables, previews).
- `Adm/PermissionCaps.php`: a `user_has_cap` filter. When the user holds the capability of the role named by the `permission` setting, it grants **both** PRODUCTS and SETTINGS, per request. Nothing is written to roles.
  - The setting is mapped by `Dom/Settings/Permission.php`: administrator → `manage_options`, editor → `edit_others_posts`, author → `publish_posts`, contributor → `edit_posts`, subscriber → `read`. An unknown value falls back to administrator.
  - **In practice PRODUCTS and SETTINGS are always held together: there is one effective Affibloom capability.** Only PERMISSION (`manage_options`) and IB (`edit_posts`) differ from it.
- `Inf/WordPress/PostTypeCapabilities.php::only($cap)`: maps every primitive capability of the product and table post types (`edit_posts`, `delete_others_posts`, `create_posts`, …) to PRODUCTS, with `map_meta_cap => true` (`ProductPostType.php:78-80`, `TablePostType.php:55-56`). So `current_user_can('edit_post', $product_id)` resolves to PRODUCTS.
- How the permission callbacks use these:
  - **PRODUCTS**: most routes.
  - **SETTINGS**: `/amazon/validate`, `/notices/sitestripe/dismiss`, `/display-preview`, `/icons` (POST and DELETE), `/link-index` (GET), `/link-index/rebuild`, all 5 `/settings/*` routes, `/setup/done`.
  - **IB (`edit_posts`)**: `/editor/preview`, `/editor/schema`, `/editor/shortcode`, GET `/groups`, GET `/products`.
  - **P || IB**: GET `/tables`.
  - **Compound checks:**
    - `/editor/schema`: IB && (post == 0 || `edit_post` on post).
    - `/products/{id}/alerts/dismiss`: P && `edit_post` on the product. The `edit_post` part is redundant because it maps to PRODUCTS.
    - `/opportunities/locations/{row}/dismiss|assignment`: P && (host == 0 || `edit_post` on the host post).
  - **Public**: POST `/clicks` (`__return_true`).
  - **PERMISSION inside a handler**: `SettingsRestController::save_tab` (`SettingsRestController.php:290`). A non-admin's save keeps `permission` and `delete_data_on_uninstall` at their stored values.

## 2. Route table (every route × every method)

### 2.1 AmazonController (`AmazonController.php`) — 6 routes, 7 endpoints

Constructor: `CredentialsService`, `AmazonDataService`, `BulkSyncService`, `AmazonSearchService`.

| # | Method + path | What it does | Args | Returns | permission_callback | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 1 | POST `affibloom/v1/amazon/validate` | Validates the typed Creators API credentials (the "Product Data API" card's Validate). Saves them as validated and may change `default_country`. | `credential_id`: string, opt, default `''`; `secret`: string, opt, default `''`; `partner_tag`: string, opt, default `''`; `version`: string, opt, default `''` (`2.1`/`2.2`/`2.3`/LwA); `country`: string, opt, default `''` | 200 `{data:{message, state:"validated"}}`. 422 `affibloom_amazon_missing` with `data.state`. 401 `affibloom_<reason>` (refused, kept and marked refused). 503 (Amazon unavailable). Never echoes the secret or the credential ID. | S (`can_change_settings`, L293) | **write** (stored credentials + signature, `default_country`). **External HTTP**: Cognito/LwA OAuth token via `GuardedCatalog::verify` (paced, **not quota**). | `CredentialsService::validate` App/Amazon/CredentialsService.php:86; on refusal `CredentialsService::state` :64 | **yes**: input sanitising (L360-366), missing-field label mapping and status mapping (`refusal()` L388-421) |
| 2 | POST `affibloom/v1/products/(?P<id>\d+)/amazon/refresh` | The product page's Refresh: fetches the Amazon item for the product's ASIN and stores name/image/features/price/stock. | `id`: integer, **required** (path) | 200 `{data:{name, renamed, image_url, features[], price, out_of_stock, last_updated}}`. 404 not found. 422 not Amazon/no ASIN. 409 no credentials. 502 Amazon failed (`Amazon fetch failed (<kind>)`) or no image. | P (`can_edit_products`, L300) | **write** (product + Amazon data row). **External HTTP**: Creators API getItems. **Spends 1 quota.** May record the ASIN as not-found (health). | `AmazonDataService::refresh` App/Amazon/AmazonDataService.php:274 | **yes**: error→status/message mapping `refresh_error()` L339-350 |
| 3 | GET `affibloom/v1/amazon/bulk-sync` | The bulk-sync banner's status. | none | `{data:{running, percent, total, counts:{succeeded,skipped,failed}, failures:[{id,message}], completed, pending}}` | P | **read**, **but it wakes the background job** (`$this->job->dispatch()`) while a run is going. Counts pending products (query). | `BulkSyncService::status` App/Amazon/BulkSyncService.php:148 | **yes**: `sync_status()`/`sync_reason()` translate `SyncOutcome` reasons into messages (L262-288) |
| 4 | POST `affibloom/v1/amazon/bulk-sync` | Starts a bulk Amazon sync of up to 500 pending products (`BulkSyncRun::LIMIT`). | none | 202 `{data:<status as #3>}`. 409 `affibloom_bulk_sync_running`. 400 `affibloom_bulk_sync_nothing`. 409 not configured. | P | **write** (run state). **Long-running background job.** **External HTTP**: Creators API getItems, batched 10 per call. **Spends quota** (up to about 50 calls per 500 products). | `BulkSyncService::start` :120 | **yes**: refusal→status mapping L235-241 |
| 5 | POST `affibloom/v1/notices/sitestripe/dismiss` (`SiteStripeNotice::DISMISS_ROUTE`, Adm/SiteStripeNotice.php:31) | Hides the SiteStripe notice **for the whole site**. | none | 204 | S | **write** (option) | `SiteStripeNotice::dismiss` Adm/SiteStripeNotice.php:74 (an **Interface/Admin static**, not a service) | no (but the "service" lives in the Interface layer) |
| 6 | GET `affibloom/v1/amazon/search` | "Add A New Link" → Amazon tab: keyword search of the Amazon catalogue. | `q`: string, opt, default `''`; `page`: integer, opt, min 1, max 10 (`SearchPage::LAST`), default 1 | `{data:{items:[{asin,title,image,price,url}], page, has_more}}`. 409 `affibloom_search_not_configured`. 503 `…_unavailable`. 502 `…_failed`. Empty `q` → no items and no call. | P | **External HTTP**: Creators API searchItems. **Spends 1 quota per page.** **write**: stores the results per user (`results->remember`) for later `selections` in POST /products. | `AmazonSearchService::search` App/Amazon/AmazonSearchService.php:49; `::country` :105 | **yes**: `search_item()` L209-219 keeps https links only, falls back to `https://<store>/dp/<ASIN>`, upper-cases the ASIN |
| 7 | POST `affibloom/v1/amazon/bulk-sync/dismiss` | Hides the bulk-sync banner for **this user** until the pending set changes. | none | 204 | P | **write** (user meta / fingerprint) | `BulkSyncService::dismiss` :175 | no |

### 2.2 AmazonImportController (`AmazonImportController.php`) — 2 routes, 2 endpoints

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 8 | GET `affibloom/v1/amazon-import` | Status of the Amazon auto-monetize import (queue size, Amazon product count, links indexed, batch progress). Polled every 15 s. | none | `{data: AmazonImportStatus::to_array() + {html}}` (HTML = `admin/partials/amazon-import-status`) | P (closure) | read | `AmazonImportStatusService::status` App/Monetize/AmazonImportStatusService.php:111 | no (HTML only) |
| 9 | POST `affibloom/v1/amazon-import/dismiss` | Hides the import notice for this user until the counts change. | none | 204 | P | **write** (per-user fingerprint) | `AmazonImportStatusService::dismiss` :144 | no |

### 2.3 BulkAddController (`BulkAddController.php`) — 1 route, 2 endpoints

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 10 | POST `affibloom/v1/products/bulk` | Starts a bulk add of many URLs/ASINs as products, in the background. | `urls`: array of string, **required** | 202 `{data:{total}}`. 422 `affibloom_invalid_field` (empty). 409 `affibloom_bulk_running`. | P (`can_manage`) | **write** (run state), then products are created. **Long-running background job.** **External HTTP** per link (`LinkResolver` page fetch; Creators API `fill` for Amazon links → **quota** per uncached ASIN). | `BulkAddService::start` App/Products/BulkAddService.php:60 | no |
| 11 | GET `affibloom/v1/products/bulk` | Progress of the bulk-add run. | none | `{data:{running, percent, redirect_to}}` | P | read, **but it wakes the background job** while running | `BulkAddService::progress` :83 | trivial (`redirect_to` admin URL) |

### 2.4 ClicksController (`ClicksController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 12 | POST `affibloom/v1/clicks` | The readers' click beacon (`clicks.js`). Counts a click on a published product in a public post. | no schema args. Raw text body `{p,h,l,b}` (≤1 KB), parsed by `ClickInput::from_body`; header `User-Agent` | 204 always | **public** `__return_true` | **write** (click table; repeat guard transient) | `ClickInput::from_body` App/Clicks/ClickInput.php:43; `ClickTracker::track` App/Clicks/ClickTracker.php:45 | **yes**: `reader_address()` L186-190 reads `REMOTE_ADDR` through the filter `affibloom_user_ip_address` |

*MCP note: a reader-side beacon. It should not become an agent tool (it would fake clicks). Click **reports** have no REST read route (section 6).*

### 2.5 ContentExportController (`ContentExportController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 13 | GET `affibloom/v1/opportunities/content/export` | Content Opportunities as a CSV, one line per unmonetized anchor, searched/filtered/sorted like the list. | `OpportunitiesController::list_args(CONTENT)`: `search`: string, default `''`; `page`: int ≥1, default 1 (ignored, forced to 1/0); `orderby`: enum `'' \| post_modified \| detection_title \| detection_slug \| count`; `order`: enum `'' \| asc \| desc`; `show`: string, default `''`; `content_type`: string, default `''`; `category`: int ≥0, default 0; `min_clicks`: int ≥0, default 0 | **CSV file** `affibloom-content-opportunities-<Y-m-d>.csv`, header `X-Affibloom-Exported: N` | P (closure) | read; **file download** | `ContentExport::rows` App/Opportunities/ContentExport.php:62 | **yes**: builds `OpportunityQuery`/`ContentFilter` through `OpportunitiesScreen::query` Adm/OpportunitiesScreen.php:109 and `::filter` :141 (Interface statics) |

### 2.6 DashboardController (`DashboardController.php`) — 3 routes, 3 endpoints

Constructor: `ProductService`, `PerPage`, `SavedViewService`, `Template`, `GroupService`, `PublicLinks`, `LinkIssueQuery`, `LocationCounts`, `ClickReport`, `OpportunityService`.

Shared list args (`$list`, L94-128):
- `s`: string, default `''`
- `link_type`: enum `'' \| amazon \| non_amazon`, default `''`
- `group`: int ≥ -1, default 0 (0 all, -1 "Not in Groups", else a group ID)
- `placements`: enum `'' \| has_placements \| no_placements`
- `comparison_table`: enum `'' \| in_table \| not_in_table`
- `per_page`: int ≥0, default 0 (0 = the user's last choice; honoured values 10/25/50)

Alert args (`alert_args()`, L196-214):
- `orderby`: enum `'' \| alert \| locations \| clicks \| opportunity_count`
- `order`: enum `'' \| asc \| desc`
- `filter`: enum `'' \| broken-links \| out-of-stock \| opportunities`

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 14 | GET `affibloom/v1/dashboard/products` | One page of the Dashboard product list, with alerts, groups, locations, clicks and opportunity counts. | `$list` + alert args + `paged`: int ≥1, default 1; `post_id`: int ≥0, default 0 | `{data:{html, term, link_type, group, placements, comparison_table, page, per_page, total, library, post_id, orderby, order, filter, notice, alerts:{tab counts}, url}}`. **The per-row data exists only inside `html`** (partial `admin/partials/product-list`). | P | read, **but `PerPage::choose` writes user meta `affibloom_per_page`** when `per_page ∈ {10,25,50}` (Adm/PerPage.php:30) | `ProductService::list` App/Products/ProductService.php:88, `::count` :95; `LinkIssueQuery::listing` App/LinkHealth/LinkIssueQuery.php:92, `::for_products` :70, `::counts` :109; `GroupService::choose_filter` App/Groups/GroupService.php:87, `::for_products` :331; `PublicLinks::of`; `LocationCounts::of` App/Locations/LocationCounts.php:35, `::known` :49; `ClickReport::totals_for` App/Clicks/ClickReport.php:37; `OpportunityService::per_product` App/Opportunities/OpportunityService.php:135 | **YES, heavy**: parses every filter into domain values (`SearchTerm`, `LinkKind`, `ListOrder::from_input()->for_tab()`, `Placement`, `TableFilter`), builds the alert listing, joins 6 services per row, computes the "opportunity sort" notice. No service returns "a dashboard page" as data. |
| 15 | POST `affibloom/v1/dashboard/views` | Saves a named Dashboard view (Lasso "Save as"); an existing `id` replaces it. At most 30 views per user. | `$list` + alert args + `name`: string, **required**; `id`: string, default `''` (new UUID when empty) | `{data:{html (saved-views bar), id}}`. 422 `affibloom_invalid_field` with `data.fields`. | P | **write** (user meta) | `SavedViewService::save` App/Dashboard/SavedViewService.php:45 | **yes**: builds the `SavedView` value object from params (L297-310, `wp_generate_uuid4`, `PerPage::choose` writes meta too); renders the bar |
| 16 | DELETE `affibloom/v1/dashboard/views/(?P<id>[A-Za-z0-9_-]{1,64})` | Deletes one of the user's saved views. | `id` (path) | `{data:{html, id:''}}`. 404 `affibloom_not_found`. | P | **write** (user meta) | `SavedViewService::delete` :60 | HTML rendering only |

### 2.7 DashboardExportController (`DashboardExportController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 17 | GET `affibloom/v1/dashboard/export` | CSV of the Dashboard's broken-links or out-of-stock tab, as filtered. | `s`: string, default `''`; `link_type`: string, default `''`; `group`: int, default 0; `filter`: string, default `''` (**must be** `broken-links` or `out-of-stock`); `placements`, `comparison_table`, `orderby`, `order`: string, default `''` (**no enums here**, unlike #14) | **CSV** `affibloom-<filter>-<Y-m-d>.csv` + `X-Affibloom-Exported`. 400 `affibloom_export_filter`. | P (closure) | read; **file download** | `IssueLinksExport::rows` App/LinkHealth/IssueLinksExport.php:71; `LinkIssueQuery::listing` :92; `GroupService::choose_filter` :87 | **yes**: the tab allow-list check (L493-495) and the parsing of all filters |

### 2.8 DisplayPreviewController (`DisplayPreviewController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 18 | POST `affibloom/v1/display-preview` | Renders the sample box (Single), grid or list with the Display screen's **unsaved** values. Nothing is saved. | `type`: enum `single \| grid \| list`, default `single`; untyped (no schema): `display[<type>][…]` (unsaved per-type values), `settings[disclosure_text]`, `settings[show_disclosure_grid]` | `{html, styles[], script, root}` (no `data` envelope) | S (closure) | none (pure render) | `DisplaySettingsService::preview` App/Display/DisplaySettingsService.php:102; `BoxBuilder::build`; `BoxHtml::render`; `DisplayHtml::grid/list`; `BoxAssets`; `IconStyles::preview_css`; `PreviewProduct` | **YES, heavy**: all grid/list/sample composition (`grid()`, `list()`, `samples()`, `hidden()`, `unsaved()` L141-245) |

### 2.9 EditorController (`EditorController.php`) — 4 routes, 4 endpoints

Constructor: `ProductRepository`, `AmazonProductRepository`, `FieldsService`, `GroupService`.

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 19 | POST `affibloom/v1/editor/preview` | Renders a Product box block from its attributes with the block's own render callback (any Affibloom display: single/button/image/grid/list/table/…). | `attributes`: object, **required** | `{data:{html, shortcode, edit_url}}`. 400 `affibloom_invalid_display`. | IB (closure) | none (render) | `WP_Block_Type::render` for `ProductBoxBlock::NAME`; `DisplayRequest::names_display`; `GroupService::get` App/Groups/GroupService.php:72; `ShortcodeFormat::format` | **yes**: `edit_url()` L505-517 (decides the admin URL per type), `shortcode_text()` L524-535 (block attributes → `[affibloom …]` text) |
| 20 | GET `affibloom/v1/editor/schema` | What a Single display's JSON-LD would say for a product: author, price, currency, rating, pros, cons. | `product`: int ≥1, **required**; `post`: int ≥0, default 0 | `{data:{author, price ("0.00" or ''), currency (Amazon's or USD), rating, pros[], cons[]}}`. 404 `affibloom_not_found`. | IB && (post==0 \|\| `edit_post` on post) | read | `ProductRepository::get`, `::fields`; `AmazonProductRepository::find`; `ShownPrice::of`; `ProductFields::lines/shown_rating` (**repositories directly, no service**) | **YES**: the price regex parse, the currency default, the author lookup and the pros/cons line filtering (L397-419). Duplicates what `SchemaMarkup` computes for the front end. |
| 21 | POST `affibloom/v1/editor/shortcode` | Parses typed `[affibloom …]` text into block attributes. | `text`: string, **required** | `{data:{type, productId, groupId, tableId, overrides{}}}`. 400 `affibloom_invalid_display`. | IB | none | `ShortcodeFormat::read`, `ShortcodeAttributes::repaired`, `GroupService::id_by_slug` :54 | **yes**: the regex `/^\[affibloom(\s[^\]]*)?\]$/` + `shortcode_parse_atts` + group validation (L477-484) |
| 22 | POST `affibloom/v1/editor/schema/rating` | Gives a product without a Primary Rating Lasso's default 3.5 (attaches the rating field). | `product`: int ≥1, **required** | `{data:{rating}}`. 404. | P | **write** (product fields) | `FieldsService::attach(product, ProductFields::RATING_ID)` App/Fields/FieldsService.php:212 | no |

### 2.10 FieldsController (`FieldsController.php`) — 3 routes, 5 endpoints

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 23 | GET `affibloom/v1/fields/list` | One page of the Fields admin list (as the screen prints it). | `search`: string, default `''` (`sanitize_text_field`); `page`: int ≥1, default 1 | `{data:{html, term, page, total, url}}`. **Rows only in HTML.** | P | read | `FieldsService::list` App/Fields/FieldsService.php:74 | HTML only |
| 24 | GET `affibloom/v1/fields` | The field library as data (Add Field dialog; a table's Add Field). | `search`: string, default `''`; `page`: int ≥1, default 1; `for`: enum `product \| table`, default `product`; `per_page`: int 1-50, default 10 (`FieldsService::PER_PAGE`); `omit`: int[], default `[]` | `{data:{items:[{id,name,type,type_label,description}], total, page, pages}}` | P | read | `FieldsService::library` :64 | no (`field()` L320 is a plain mapper) |
| 25 | POST `affibloom/v1/fields` | Creates a custom field. | `name`: string, **required**; `type`: string, **required** (FieldType: `text \| copy_clipboard \| textarea \| number \| rating \| bulleted_list \| numbered_list \| label \| button \| image \| editor \| product_name`; not enum-validated at schema level); `description`: string, default `''` | 201 `{data:{id,name,type,type_label,description,redirect_to}}`. 422 with `fields`. | P | **write** | `FieldsService::create` :87 | no |
| 26 | EDITABLE (POST/PUT/PATCH) `affibloom/v1/fields/(?P<id>\d+)` | Edits a field's name/type/description. A built-in field takes only its title. | `name`: string, **required**; `type`: string, default `''`; `description`: string, default `''` | `{data:{field}}`. 404. 422. | P | **write** | `FieldsService::edit` :150 | no |
| 27 | DELETE `affibloom/v1/fields/(?P<id>\d+)` | Deletes a field. | `id` (path) | `{data:{redirect_to}}`. 404. 409 `affibloom_field_built_in` / `affibloom_field_in_use`. | P | **destructive** | `FieldsService::delete` :180 | no |

### 2.11 GroupsController (`GroupsController.php`) — 5 routes, 8 endpoints

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 28 | GET `affibloom/v1/groups` | Lists groups (the Groups screen and the editor's "Choose a Group"). | `search`: string, default `''`; `page`: int ≥1, default 1; `per_page`: int 1-50, default 10 | `{data:{html, term, page, pages, total, items:[{id,name,count}], url}}` | **IB** (edit_posts) | read | `GroupService::list` App/Groups/GroupService.php:44 | minor (`items` shaping with `wp_specialchars_decode`) |
| 29 | POST `affibloom/v1/groups` | Creates a group (taxonomy term). | `name`: string, **required**; `description`: string, default `''` | 201 `{data:{id, redirect_to}}`. 422. | P | **write** | `GroupService::create` :102 | no |
| 30 | EDITABLE `affibloom/v1/groups/(?P<id>\d+)` | Renames a group / edits its description; the slug is kept. | `name`: string, **required**; `description`: string, default `''` | `{data:{id, redirect_to}}`. 404. 422. | P | **write** | `GroupService::update` :123 | no |
| 31 | DELETE `affibloom/v1/groups/(?P<id>\d+)` | Deletes a group that has no published products. | `id` (path) | `{data:{redirect_to}}`. 404. 409 `affibloom_group_in_use`. | P | **destructive** | `GroupService::delete` :144 | no |
| 32 | POST `affibloom/v1/groups/(?P<id>\d+)/products` | Adds a product to the group, last. | `product`: int ≥1, **required** | 201 `{data:{html (member row), count}}`. 404. 409 `affibloom_already_in_group`. | P | **write** | `GroupService::add` :213; `::members` :160 | HTML |
| 33 | DELETE `affibloom/v1/groups/(?P<id>\d+)/products` | Removes products from the group (not from the library). | `ids`: int[] (each ≥1), **required** | `{data:{removed[], count}}`. 404. | P | **write** | `GroupService::remove` :234; `::members` :160 | no |
| 34 | EDITABLE `affibloom/v1/groups/(?P<id>\d+)/order` | Saves the whole order of the group's products. | `ids`: int[] (≥1), **required** | `{data:{saved:true}}`. 404. | P | **write** | `GroupService::reorder` :254 | no |
| 35 | POST `affibloom/v1/products/groups` | Dashboard bulk "Add to Group": appends groups (by ID, or a new name that creates the group) to many products. | `ids`: int[] (≥1), **required**, minItems 1, maxItems 50; `groups`: array (int\|string), **required**, minItems 1 | `{data:{updated}}` | P | **write**. Can **create groups** from names. | `GroupService::append` :306 | minor (sanitizes string values) |

### 2.12 IconsController (`IconsController.php`) — 2 routes, 2 endpoints

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 36 | POST `affibloom/v1/icons` | Adds a button icon from a media-library image (SVG/PNG/WebP) under a name. | `name`: string, default `''`; `attachment`: int, default 0 | **Always 200**: `{data:{message, failed, class?, row (HTML), item (HTML)}}`. A refusal is `failed:true` with code `icon-refused`, **not an HTTP error**. | S (`can_change`) | **write** (icon set option) | `IconService::add` App/Icons/IconService.php:61; `IconChoices::rows` (Adm) | **YES**: attachment validation (L96-98: `read_post` cap, `wp_attachment_is_image`, MIME allow-list `image/svg+xml,image/png,image/webp`, URL lookup) |
| 37 | DELETE `affibloom/v1/icons/(?P<class>[a-z0-9_-]+)` | Removes an icon added here; icons from the site's CSS stay. | `class` (path) | 200 `{data:{message, failed}}` (`icon-removed` / `icon-kept`) | S | **write/destructive** | `IconService::remove` :75 | no |

### 2.13 JobsController (`JobsController.php`) — 2 routes, 2 endpoints

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 38 | GET `affibloom/v1/jobs` | The running background jobs (Automations widget). | none | `{count, jobs:[{name, done, total, line}]}` (no envelope) | P | read | `JobBoard::running` App/Shell/JobBoard.php:31 | minor (mapping; `JobProgress::line()`) |
| 39 | POST `affibloom/v1/jobs/run-due` | The WP-Cron fallback. When WP-Cron is healthy it only answers "Cron is working well.". Otherwise it **runs 1-3 due Affibloom cron events inline** (`manual_process_limit`). | none | `{status:true, message}` or `{status:false, message:"WP cron is disabled", ran:[hooks]}` | P | **write; long-running; may do external HTTP and spend quota.** The due events can include link checks (HTTP GET of every product URL), Amazon price updates (Creators API, quota), link-index batches, bulk add/sync passes. | `WpCronHealth::works` Inf/WordPress/WpCronHealth.php:29; `DueJobs::run_due` App/Jobs/DueJobs.php:36 | **yes**: the health branch (L233-250) |

### 2.14 LinkIndexController (`LinkIndexController.php`) — 2 routes, 2 endpoints

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 40 | GET `affibloom/v1/link-index` | The Link Index card's figures (status, done/total, ETA, last updated, links indexed), formatted for display. | none | `LinkIndexText::of(figures)` (no envelope) | S (`can_see`) | read | `LinkIndexStatus::figures` App/LinkIndex/LinkIndexStatus.php:37; `LinkIndexText::of` Adm/LinkIndexText.php:25 (**Interface formatter**) | formatting lives in Adm |
| 41 | POST `affibloom/v1/link-index/rebuild` | Starts a full background rebuild of the link index (scans every post). | none | 202 `{message:"Rebuild started.", status:{…}}`. 409 `affibloom_rebuild_running`. | S | **write; long-running background job** (local DB scan, no external HTTP) | `LinkIndexRebuild::start` App/LinkIndex/LinkIndexRebuild.php:68 | no |

### 2.15 LocationPreviewController (`LocationPreviewController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 42 | GET `affibloom/v1/locations/(?P<id>\d+)/preview` | Previews one link-index row. A link: its paragraph with the link marked. A display: the rendered shortcode/block. | `id`: int ≥1 (path) | link: `{kind:"link", host, html}`; display: `{kind:"display", host, html, styles, script, root}`. 404 `affibloom_location_not_found`. | P | read (renders `do_shortcode`/`do_blocks`) | `LocationPreview::of` App/Locations/LocationPreview.php:39; `DisplaySettingsService::current` :53 | **YES**: `wp_kses` allow-list (`KEPT`), `draw()` (shortcode vs block markup parse + `do_shortcode`/`do_blocks`), `new_tab()` (`WP_HTML_Tag_Processor` rewrite), fallback link markup (L125-167) |

### 2.16 LocationsController (`LocationsController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 43 | GET `affibloom/v1/products/(?P<id>\d+)/locations` | A product's Locations tab: the posts and places where it is used, with clicks. | `id`: int ≥1; `page`: int ≥1, default 1; `order`: enum `'' \| asc \| desc`; `search`: string, default `''` | `{data:{html, term, page, order, total, url}}`. **Rows only in HTML.** 404 `affibloom_product_not_found`. | P | read | `ProductService::get` :106; `LocationService::page` App/Locations/LocationService.php:39; `::clicks` :50 | HTML only |

### 2.17 OpportunitiesController (`OpportunitiesController.php`) — 8 routes, 10 endpoints

`list_args($kind)` (L240-300):
- every list: `search`: string, default `''`; `page`: int ≥1, default 1; `orderby`: enum `'' + keys of OpportunityQuery::COLUMNS[kind]`; `order`: enum `'' \| asc \| desc`
- LINKS adds `product`: int ≥0, default 0, and `context`: enum `'' \| product`
- CONTENT adds `show`: string, `content_type`: string, `category`: int ≥0, `min_clicks`: int ≥0

orderby keys per kind:
- links: `url`, `post_title`, `suggestion`
- domains: `domain`, `count`
- domain_links: `url`, `post_title`
- content: `post_modified`, `detection_title`, `detection_slug`, `count`
- post_links: none

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 44 | GET `affibloom/v1/opportunities/links` | Link Opportunities: unmonetized links in content, with product suggestions. | list_args(links) | `{data:{html, term, page, orderby, order, total, url, exports:null}}`. **Rows only in HTML.** | P | read | `OpportunityService::links` App/Opportunities/OpportunityService.php:123 | **yes**: query building through `OpportunitiesScreen::query/filter` (Adm statics); per-kind dispatch duplicated with `OpportunitiesScreen::page` |
| 45 | GET `affibloom/v1/opportunities/domains` | Domain Opportunities: link counts per domain. | list_args(domains) | same | P | read | `OpportunityService::domains` :144 | same |
| 46 | GET `affibloom/v1/opportunities/domains/(?P<domain>[a-z0-9.-]+)/links` | The links of one domain. | list_args(domain_links) + `domain` (path) | same | P | read | `OpportunityService::domain_links` :154 | same |
| 47 | GET `affibloom/v1/opportunities/content` | Content Opportunities: posts with unmonetized anchors. | list_args(content) | same, plus `exports` = `ContentExport::count` | P | read | `OpportunityService::content` :165; `ContentExport::count` App/Opportunities/ContentExport.php:49 | same |
| 48 | GET `affibloom/v1/opportunities/posts/(?P<post>\d+)/links` | One post's links (0 = every published post's). | list_args(post_links) + `post` (path, not schema-declared) | same | P | read | `OpportunityService::post_links` :175 | same |
| 49 | POST `affibloom/v1/opportunities/locations/(?P<row>\d+)/dismiss` | Dismisses a Link Opportunity row. | `row`: int ≥1 (path) | `{data:{id, dismissed:true}}`. 404 `affibloom_location_gone`. | `can_dismiss`: P && (host==0 \|\| `edit_post` host) | **write** | `OpportunityService::host_of` :93, `::dismiss` :104 | method switch (POST vs DELETE share one callback) |
| 50 | DELETE `affibloom/v1/opportunities/locations/(?P<row>\d+)/dismiss` | Undoes the dismissal. | `row` | `{data:{id, dismissed:false}}`. 404. | same | **write** | `OpportunityService::restore` :114 | same |
| 51 | EDITABLE `affibloom/v1/opportunities/locations/(?P<row>\d+)/assignment` | "Monetize": a link prints the product's link at render time. Post content is not edited. | `row`: int ≥1; `product`: int ≥1, **required** | `{data:{id, product}}`. 404 gone. 409 `affibloom_tied_in_content`. 422 `affibloom_invalid_product`. | same | **write** (changes what readers see on the live site) | `OpportunityService::assign` :46 | **yes**: string-result → error mapping (L190-202) |
| 52 | DELETE `affibloom/v1/opportunities/locations/(?P<row>\d+)/assignment` | Undoes the monetization. | `row` | `{data:{id, product:0}}`. 404. 409. | same | **write** | `OpportunityService::unassign` :72 | same mapping |
| 53 | POST `affibloom/v1/opportunities/intros/(?P<box>[a-z]+)` | Closes an Opportunities intro box for good. | `box`: enum `links \| domains \| content` | 204 | P | **write** (setting `education_hidden`) | `IntroBoxes::hide` App/Opportunities/IntroBoxes.php:47 | no |

### 2.18 ProductAlertsController (`ProductAlertsController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 54 | POST `affibloom/v1/products/(?P<id>\d+)/alerts/dismiss` | Closes a product's broken-link or out-of-stock bar for 7 days. | `type`: string, **required** (accepted values `broken` \| `out-of-stock`, checked in the handler, not by an enum) | `{data:{dismiss_until}}`. 400 `affibloom_invalid_alert_type`. 404 `affibloom_product_not_found`. | P && `edit_post` on the product (redundant: maps to P) | **write** | `LinkIssueQuery::dismiss` App/LinkHealth/LinkIssueQuery.php:152; `ProductRepository::get` | **yes**: type validation + existence check (L365-372) |

### 2.19 ProductFieldsController (`ProductFieldsController.php`) — 2 routes, 3 endpoints

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 55 | POST `affibloom/v1/products/(?P<id>\d+)/fields` | Attaches a library field to a product. | `id`: int ≥1; `field`: int, **required** | `{data:{html}}` (rows partial). 404. 422. | P | **write** | `FieldsService::attach` App/Fields/FieldsService.php:212; `::all` :50 | HTML only |
| 56 | EDITABLE `affibloom/v1/products/(?P<id>\d+)/fields` | Saves the product's field rows: order, values, visible, show_name. | `id`; `rows`: array of `{field:int, value:string, visible:bool, show_name:bool}`, **required** | `{data:{fields: ProductFields::to_array()}}`. 404. 422 (`rows.<field>`, value > 1000 chars). | P | **write** | `FieldsService::all` :50, `::update` :232 | **YES**: per-row sanitising by field kind (`is_multiline` → `sanitize_textarea_field` else `sanitize_text_field`) and `ProductField` construction with defaults visible=true, show_name=false (L506-518) |
| 57 | DELETE `affibloom/v1/products/(?P<id>\d+)/fields/(?P<field>\d+)` | Detaches a field from a product. | `id`, `field` (path) | `{data:{html}}`. 404. | P | **write** (removes the value) | `FieldsService::detach` :244 | no |

### 2.20 ProductPreviewController (`ProductPreviewController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 58 | POST `affibloom/v1/products/(?P<id>\d+)/preview` | Renders the product's real box with unsaved form values. Nothing is saved. | `id` (path); any keys from `ProductsController::field_args()` (not declared as schema args; filtered with `array_intersect_key`) | `{html, styles, script, root}` (no envelope). 404. | P | none (render) | `ProductService::preview` App/Products/ProductService.php:334; `ProductRepository::fields`; `FieldRepository::load`; `AmazonProductRepository::find`; `DisplaySettingsService::current`; `BoxBuilder::build`; `BoxHtml::render` | **YES**: box composition (L103-122) |

### 2.21 ProductsController (`ProductsController.php`) — 3 routes, 6 endpoints

Constructor: `ProductService`, `ProductResource`, `GroupService`, `AmazonSearchService`, `WpSlugConflicts`.

`field_args()` (L318-360), every field optional:
- strings: `name`, `url`, `button_text`, `theme`, `image_url`, `badge`, `price`, `description`, `disclosure`, `permalink`
- booleans: `new_tab`, `nofollow`, `sponsored`, `show_disclosure`, `prime`, `show_price`, `show_features`, `link_cloaking`, `is_opportunity`
- `image_id`: int ≥0
- `primary_position`: int ≥0
- `groups`: (int\|string)[] (a string name creates the group)
- `features`: string[]
- `buttons`: `{url, text, new_tab, nofollow}`[]

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 59 | GET `affibloom/v1/products` | Product search (the editor's "Choose a Link", the group dialog's "Add to Group"), newest changed first, each flagged in_group. | `search`: string, default `''`; `page`: int ≥1, default 1; `group`: int ≥0, default 0; `per_page`: int 1-50, default 10 | `{data:{items:[{id,name,url,image_url,in_group}], total, page, pages}}` | **IB** (`can_insert`, edit_posts) | read | `ProductService::list` :88; `GroupService::has_member` App/Groups/GroupService.php:200 (once per item) | **yes**: item shaping, N+1 `has_member` (L440-453) |
| 60 | POST `affibloom/v1/products` | "Add A New Link". (a) `url`: makes a product from a pasted URL or bare ASIN; an existing product for that link is returned as `duplicate`. (b) `selections`: adds up to 10 ASINs picked from this user's last Amazon search. | `url`: string, default `''` (kept raw); `selections`: string[], maxItems 10 (`SearchPage::SIZE`), default `[]` | (a) 201 new / 200 duplicate `{data:{id,name,url,duplicate?,redirect_to}}`; 422 `affibloom_invalid_field`. (b) 201 `{data:{ids[], redirect_to}}`; 400 `affibloom_invalid_selection`. | P (`can_manage`) | **write** (product post, may republish a trashed one, sets domain). **External HTTP**: `LinkResolver::resolve` does one GET (follows redirects, reads the page title) for non-Amazon and Amazon-short links; Amazon store links are not fetched. For an Amazon product with no stored data, `AmazonDataService::fill` → Creators API getItems (**1 quota per new ASIN**). (b) selections reuse stored search data (no Amazon call). | `ProductService::create_from_url` :553; `AmazonSearchService::selected` App/Amazon/AmazonSearchService.php:81 | **yes**: the url-vs-selections branch and the loop over selections (`create_selected()` L622-647), duplicate → redirect logic |
| 61 | DELETE `affibloom/v1/products` | Dashboard bulk delete: **moves** products to the **trash** (all-or-nothing while any is in use). | `ids`: int[] (≥1), **required**, 1-50 | `{data:{deleted:[ids trashed]}}`. 409 `affibloom_in_use` with `data.ids`. | P | **destructive (trash, recoverable)** | `ProductService::trash` :145 | no |
| 62 | EDITABLE `affibloom/v1/products/(?P<id>\d+)` | Save Changes on the product page: partial update; only the fields sent change. | `field_args()` (all optional) | `{data: ProductResource::full(product, groups)}` + optional `warnings:[{text, link}]` (slug conflict). 404. 409 `affibloom_duplicate` with `data.from`/`data.to` (the repoint offer). 422 `affibloom_invalid` with `data.fields`. | P | **write** (product; groups; old_slugs; pins index rows). Fires `do_action('affibloom_slug_conflict', id, slug, type)` (logged). May **schedule a link check** (background HTTP). If the URL moves to another ASIN → Creators API fetch (**quota**). | `ProductService::update` :184; `GroupService::set_for_product` :286, `::for_products` :331; `WpSlugConflicts::used_by` Inf/WordPress/WpSlugConflicts.php:25; `ProductResource::full` | **YES**: groups are saved **after** the product, outside the service (L370-411); slug-conflict detection + the action hook + the warning message (L416-426); duplicate → offer payload (L377-388); `ValidationFailed` → messages |
| 63 | DELETE `affibloom/v1/products/(?P<id>\d+)` | Delete This Link: **permanent delete** (refused while posts use it). | `id` (path) | `{data:{id, deleted:true}}`. 404. 409 `affibloom_in_use`. 500 `affibloom_not_deleted`. | P | **destructive (permanent)**. The `deleted_post` hook in VariantsController also deletes the product's variants (row 90). | `ProductService::delete` :125 | no |
| 64 | POST `affibloom/v1/products/(?P<id>\d+)/repoint` | "This Product Already Exists" → Confirm: retires this product in favour of the one that owns the URL. | `to`: int, **required**; `url`: string, **required** | `{data:{redirect_to}}`. 400 `affibloom_repoint_refused`. | P | **destructive-ish write** (retires the source product) | `ProductService::repoint` :498 | no |

### 2.22 ProductsExportController (`ProductsExportController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 65 | GET `affibloom/v1/products/export` | CSV of **every** published product with every field (the columns are `ProductResource::full` keys). | none | **CSV** `affibloom-products-<Y-m-d>.csv` + `X-Affibloom-Exported` | P (closure) | read; **file download**; paged 100 at a time but the whole file is built in memory | `ProductService::list` :88; `GroupService::for_products` :331; `ProductResource::full` | **yes**: the pagination loop, `cell()` formatting (bool→1/0, arrays→JSON) and `SpreadsheetCell::guard` (L80-112) |

### 2.23 SettingsRestController (`SettingsRestController.php`) — 5 routes, 5 endpoints

Constructor: `LinkDefaultsService`, `SettingsService`, `DisplaySettingsService`, `CredentialsService`, `GeniusCleanupService`, `Template`.

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 66 | POST `affibloom/v1/settings/link-defaults/apply` | "Override All Links": sets one link switch on **every** product. | `key`: string, **required** (`new_tab \| nofollow \| sponsored \| show_disclosure \| link_cloaking \| detect_opportunities`, checked by the service); `value`: boolean, **required** | `{data:{updated}}`. 422 `affibloom_unknown_default`. | S (`can_change`) | **mass write** (every product, any status) | `LinkDefaultsService::apply_to_all` App/Settings/LinkDefaultsService.php:44 | no |
| 67 | POST `affibloom/v1/settings/tabs/(?P<tab>[a-z_]+)` | Saves one settings tab. Tabs (`SettingsService::FIELDS`): `general`, `amazon`, `logs`, `setup_display`, `setup_amazon`, `setup_analytics`, `import` (`display` → 404, it has its own route). | `tab` (path); untyped multipart `settings[…]` (the tab's keys); for amazon/setup_amazon also `amazon_api[credential_id\|secret\|partner_tag\|version]`. **Form semantics: a checkbox left out = off.** | `{data:{message, failed, refused:[keys]}}`; amazon tabs add `api_card` (HTML). 404 `affibloom_unknown_tab`. | S, + PERM in the handler for `permission` and `delete_data_on_uninstall` | **write** (settings option). Fires `do_action('affibloom_settings_saved', tab, settings)`. Amazon: credentials save → **external HTTP** token verify (not quota) when not yet validated; Geni.us cleanup **job queued/cleared**. General: a change to the scan scope triggers a **link-index rebuild** (`scan_changed` closure). | `SettingsService::saves` App/Settings/SettingsService.php:170, `::current` :152, `::update_tab` :182; `GeniusCleanupService::switched` App/Products/GeniusCleanupService.php:49; `CredentialsService::save` App/Amazon/CredentialsService.php:114; `SettingsScreen::api_card` (Adm) | **YES, heavy**: the non-admin guard for permission/uninstall (L290-294); before/after of `keep_genius_formatting` + `genius->switched`; credentials save sequencing + notice-code choice; the `affibloom_settings_saved` hook (`announce_saved` L360); `api_fields()` sanitising (L447-456) |
| 68 | POST `affibloom/v1/settings/display` | Saves the Display screen: the per-type display model (single/grid/list/…) **and** the `display` settings tab (disclosure text, show price, SiteStripe, custom CSS). `tab=setup_display` saves only the wizard's switches. | untyped: `display[<type>][…]`, `settings[…]`, `tab` (`setup_display` or anything else) | `{data:{message, failed, refused}}` | S | **write** (two stores) + `affibloom_settings_saved` hook | `DisplaySettingsService::update_type` App/Display/DisplaySettingsService.php:88; `SettingsService::update_tab` :182 | **YES**: the loop over `DisplayType::all()`, merging refusals, the tab choice (L333-350) |
| 69 | POST `affibloom/v1/settings/display/reset` | Resets every Display setting (model + display tab) to the factory defaults. | `type`: string (untyped; only used to build the reload URL) | `{data:{message, failed, refused:[], reload}}` | S | **destructive** (settings) | `DisplaySettingsService::reset` :76; `SettingsService::reset_tab` :303 | small (two calls + URL) |
| 70 | POST `affibloom/v1/settings/tracking-id` | Saves a link's Amazon tracking ID as the site's default `tracking_id`. | `tracking_id`: string, **required** | `{data:{message, failed, refused:[]}}` (`tracking-saved` / `tracking-refused`; **always 200**) | S | **write** | `SettingsService::set_tracking_id` :286 | no |

### 2.24 SetupController (`SetupController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 71 | POST `affibloom/v1/setup/done` | Ends the setup wizard for good. | none | 204 | S | **write** (option) | `SetupState::finish` App/Shell/SetupState.php:61 | no |

### 2.25 TablesController (`TablesController.php`) — 14 routes, 17 endpoints

- Constructor: `TableService`, `Template`, `TablePreview`, `IconChoices`.
- Every builder write takes `revision`: int ≥0, **required** (optimistic lock). A stale revision → 409 `affibloom_table_changed`.
- Every builder write goes through `write()` (L669-682) and answers with the builder redrawn as HTML (`admin/partials/table-builder`, from `TableService::builder` :394).
- Rule errors are mapped by `broken()` (L689-703):
  - `product_exists` → 409
  - `product_invalid` → 422
  - `group_invalid` → 422
  - `no_products` → 409
  - `empty_group` → 409
  - `field_exists` → 409
  - `field_invalid` → 422
  - `group_missing` / `field_missing` → 404
  - `cell_missing` → 404
  - `invalid_order` → 409
  - anything else (`product_missing`) → 404
- All builder routes use P (closure `$can`).

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 72 | GET `affibloom/v1/tables/(?P<id>\d+)/preview` | The table as readers see it. | `id` (path) | `{data:{html, styles, root, script}}`. 404. | P | read (render) | `TablePreview::of` (Rest helper) → `ShortcodeRenderer::table` App/Shortcode/ShortcodeRenderer.php:92 | rendering composition in a Rest helper |
| 73 | POST `affibloom/v1/tables/(?P<id>\d+)/clone` | Copies a table ("<name> - Copy"). | `id` | 201 `{data:{id, page}}`. 404. | P | **write** | `TableService::clone` App/Tables/TableService.php:521 | no |
| 74 | GET `affibloom/v1/tables/(?P<id>\d+)/locations` | The posts a table is in, 6 per page. | `id`; `page`: int ≥1, default 1 | `{data:{items:[{title, edit_url, url}], …paging}}`. 404. | P | read | `TableService::places` :496 | **yes**: item shaping with `get_edit_post_link`/`get_permalink`/"(no title)" (L570-577) |
| 75 | PUT `affibloom/v1/tables/(?P<id>\d+)/order` | Reorders products, rows/columns (groups), or one cell's fields. | `revision` **req**; `products`: int[]; `groups`: string[]; `cell`: object `{group, fields}` | `{data:{revision, html}}` | P | **write** | `TableService::order` :341 | filters params only |
| 76 | POST `affibloom/v1/tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields/(?P<field>\d+)/move` | Moves a field to another row/column. | `revision` **req**; `to_group`: string, **required**; `position`: int ≥0, default 0 | `{data:{revision, html}}` | P | **write** | `TableService::move_field` :374 | no |
| 77 | POST `affibloom/v1/tables/(?P<id>\d+)/groups` | Add Row / Add Column (an empty one, last). | `revision` **req** | `{data:{revision, html}}` | P | **write** | `TableService::add_line` :219 | no |
| 78 | DELETE `affibloom/v1/tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)` | Removes a whole row/column. | `revision` **req** | `{data:{revision, html}}` | P | **destructive** (table part) | `TableService::remove_group` :232 | no |
| 79 | POST `affibloom/v1/tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields` | Adds a field to a row/column (for every product). | `revision` **req**; `field`: int ≥1, **required** | `{data:{revision, html}}` | P | **write** | `TableService::add_field` :247 | no |
| 80 | DELETE `affibloom/v1/tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields/(?P<field>\d+)` | Removes a field from a row/column (its values are kept). | `revision` **req** | `{data:{revision, html}}` | P | **write** | `TableService::remove_field` :277 | no |
| 81 | PUT `affibloom/v1/tables/(?P<id>\d+)/values/(?P<product>\d+)/(?P<field>\d+)` | Sets one cell. For a Button field the value is the JSON `{"button_text","url"}`. | `revision` **req**; `value`: string, **required** | normal: `{data:{revision, value}}`; button: `{data:{revision, html}}`. 404 `affibloom_table_cell_missing`. 422. | P | **write** | `TableService::field` :383, `::set_value` :292, `::set_button` :310 | **YES**: field-type branch, JSON decode, `wp_kses_post`/`esc_url_raw` for buttons (L493-516), `TableCellValue::clean` (Rest helper: rating clamp 1-5, number, image URL, price-label kses, multiline trimming) |
| 82 | POST `affibloom/v1/tables/(?P<id>\d+)/products` | Adds a product, or all of a group's products (`group` > 0 wins). | `revision` **req**; `product`: int ≥0, default 0; `group`: int ≥0, default 0 | `{data:{revision, html, product_count}}` | P | **write** | `TableService::add_product` :116 / `::add_group` :153 | the branch |
| 83 | PATCH `affibloom/v1/tables/(?P<id>\d+)/products/(?P<product>\d+)` | Sets a product's badge in the table. | `revision` **req**; `badge`: string, **required** | `{data:{revision}}` | P | **write** | `TableService::set_badge` :192 | **yes**: `ProductInput::icon_markup` badge sanitising (L406) |
| 84 | DELETE `affibloom/v1/tables/(?P<id>\d+)/products/(?P<product>\d+)` | Removes a product and its cells from the table. | `revision` **req** | `{data:{revision, html, product_count}}` | P | **destructive** (cells) | `TableService::remove_product` :206 | no |
| 85 | PATCH `affibloom/v1/tables/(?P<id>\d+)` | Saves the builder settings. | `revision` **req**; `title`: string; `style`: enum `column \| row`; `theme`: enum `Cactus \| Cutter \| Flow \| Geek \| Lab \| Llama \| Money \| Splash`; `show_headers`: bool; `show_field_name`: bool | `{data:{id, revision, title, style, html}}`. 404. 409. 422. | P | **write** | `TableService::update` :101 | filters params + `sanitize_text_field(title)` |
| 86 | DELETE `affibloom/v1/tables/(?P<id>\d+)` | Deletes a table that no content shows. | `id` | `{data:{redirect_to}}`. 404. 409 `affibloom_table_in_use`. | P | **destructive** | `TableService::delete` :541 | no |
| 87 | POST `affibloom/v1/tables` | Creates a table. | `title`: string, default `''`; `style`: enum `column \| row`, default `column` | 201 `{data:{id, redirect_to}}`. 422 (blank name). | P (closure) | **write** | `TableService::create` :77 | no |
| 88 | GET `affibloom/v1/tables` | Lists tables (the Tables screen; the editor's "Choose a Table"). | `search`: string, default `''`; `page`: int ≥1, default 1; `per_page`: enum `5 \| 10`, default 10; `order`: enum `asc \| desc`, default `asc` | `{data:{html, items:[{id,title}], term, page, pages, total, url}}` | **P \|\| IB** | read | `TableService::list` :66, `::locations` :575 | HTML + minimal items |

### 2.26 TourController (`TourController.php`) — 1 route, 1 endpoint

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 89 | POST `affibloom/v1/tour/done` | Ends the Dashboard tour **for every user**. | none | 204 | P | **write** (global option) | `TourState::finish` App/Shell/TourState.php:26 (interface; `OptionTourState`) | no |

### 2.27 VariantsController (`VariantsController.php`) — 1 route, 1 endpoint (+ a `deleted_post` hook)

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 90 | EDITABLE `affibloom/v1/products/(?P<id>\d+)/variants` | Replaces a product's whole list of URL variants (name + key; the key is a permalink slug or a tracking ID, depending on the product's kind). | `id`: int ≥1; `variants`: array of `{name:string, key:string}`, **required** | `{data:{variants: VariantRows::of(...), count, html}}`. 404. 422 (`variants.<i>.key`). 500 `affibloom_variants_not_saved`. | P | **write** (replaces all variants) | `ProductService::get` :106; `VariantService::replace` App/Variants/VariantService.php:53; `VariantRows::of` Adm/VariantRows.php:30 | **YES**: key normalisation by `VariantKind` (`sanitize_title` for a permalink, else `sanitize_text_field`) + `wp_kses_post` on names (L170-178). **Plus a domain side effect in the controller**: `register()` hooks `deleted_post` → `VariantService::forget` :69 (variants are removed when a product is permanently deleted). |

### 2.28 Core route modified (not counted)

| # | Method + path | What it does | Args | Returns | permission | Side effects | Delegates to | Logic in controller |
|---|---|---|---|---|---|---|---|---|
| 91 | GET `wp/v2/search` (core) | `ProductLinkSearch` swaps core's `WP_REST_Post_Search_Handler` for `ProductSearchHandler`, so products appear in Gutenberg's link popover with their **public (cloaked) link** and the subtype "Product". | core's (`search`, `type`, `subtype`, …) | core shape | core (public route); products only when `current_user_can('edit_posts')` | read | `ProductRepository::get`; `PublicLinks::for` | yes (query filter + result rewrite), but not needed for MCP: GET `/products` covers search |

## 3. Shared helpers / base classes (no routes)

- There is **no base controller class**. Each controller is `final` and `implements Affibloom\Module` (`register(): void`, which hooks `rest_api_init` → `routes()`).
- The permission callbacks are small methods (`can_manage`, `can_change`, `can_insert`, `can_edit_products`, `can_change_settings`, `can_see`, `can_dismiss`) or static closures, all built on `Capabilities` constants.
- `ProductsController::NAMESPACE` is the shared namespace constant.
- Helper files:
  - **`CsvResponse`** (`CsvResponse.php`): CSV writer for the 3 exports.
    - `of(iterable $rows, string $filename)` concatenates every row into **one in-memory string** (RFC-4180 quoting in `row()`). It sets `Content-Type: text/csv`, `Content-Disposition: attachment`, no-cache, and `X-Affibloom-Exported` (the row count, exposed to CORS).
    - `serve()` is a `rest_pre_serve_request` filter: for 200 + `text/csv` it `echo`es the body raw instead of JSON. It is added by each of the 3 export controllers (identical callback, de-duplicated by WP).
    - **Not a true stream.** The generator is consumed fully before the response is sent.
    - The cells are formula-guarded upstream (`CsvRow`, `SpreadsheetCell::guard`).
  - **`FieldError`**: `from(InvalidField)` → `WP_Error('affibloom_invalid_field', msg, {status:422, fields:{field: msg}})`, with the words from `Interface\Messages::for_reason`. DashboardController::save_view builds the same error inline instead of using it.
  - **`ProductResource`**: `summary()` = `{id,name,url}`. `full()` = every stored field plus `public_link` and `groups[{id,name}]` (the canonical product shape). Used by PATCH `/products/{id}` and the products export. **It is the only structured "read a product" shape, and no GET route returns it.**
  - **`ProductSearchHandler`** / **`ProductLinkSearch`**: the core search integration (row 91).
  - **`TableCellValue::clean(Field, value)`**: cleans a table cell for its field type. Business rules living in Interface/Rest.
  - **`TablePreview::of(int)`**: renders a table plus the frame assets (`ShortcodeRenderer::table`, `DisplayHtml::table`, `BoxAssets`, `IconStyles`, `DisplaySettingsService`).
- Interface-layer helpers that the controllers depend on, which an Abilities layer would also need or should bypass:
  - `Interface\Template::fetch` (HTML partials)
  - `Interface\Messages::for_reason` / `::slug_in_use` (reason code → human text)
  - `Adm\Notice::text` / `::failure` (toast text, failure flag)
  - `Adm\OpportunitiesScreen::query` / `::filter` (query construction)
  - `Adm\PerPage::choose` (writes user meta)
  - `Adm\DashboardUrl`, `GroupsUrl`, `FieldsUrl`, `ProductScreen::url`, `TablesScreen::url`, `GroupScreen::url` (redirect_to addresses)
  - `Adm\LinkIndexText::of`, `Adm\VariantRows::of` (formatters)
  - `Adm\SiteStripeNotice::dismiss` (a state change in an Interface static)
  - `Adm\IconChoices` (icon rows)
  - `Adm\SettingsScreen::api_card`

## 4. Routes whose handler does real work itself (reuse risk)

Listed by weight. Each needs a thin Application-layer method so that an Ability and the REST route share one code path.

1. **`ProductsController::update` (#62)**:
   - group assignment runs after the product save (`GroupService::set_for_product`)
   - slug-conflict detection (`WpSlugConflicts::used_by`) and the `affibloom_slug_conflict` action (which feeds the logs) live in the controller
   - so does the 409 duplicate "offer" payload
   - An Ability that calls only `ProductService::update` would silently drop the groups, the warning and the log entry.
2. **`ProductsController::create` / `create_selected` (#60)**: the url-vs-selections orchestration and the loop of `create_from_url` over selected ASINs.
3. **`SettingsRestController::save_tab` (#67)**:
   - the non-admin guard (PERMISSION) on `permission` and `delete_data_on_uninstall`
   - the Geni.us job switch (before/after compare)
   - the credentials save + validate sequencing and the notice-code choice
   - the `affibloom_settings_saved` action
   - the `api_fields` sanitising
   - It also inherits **form semantics: a missing checkbox = false**. `SettingsService::import(tab, values)` (App/Settings/SettingsService.php:196, used by the extension API) already merges switches that were left out, and is the safer base for agents.
4. **`SettingsRestController::save_display` (#68)**: the loop over display types + two stores + the hook.
5. **`DashboardController::products` (#14)**: the filter parsing and the 10-service join. The per-product data reaches the client only as HTML. There is no "dashboard rows as data" service.
6. **`DashboardController::save_view` (#15)**: builds `SavedView` from params (UUID, normalisation through `ListOrder::for_tab`, `PerPage::choose`).
7. **`EditorController::schema` (#20)**: price parsing, currency default, author, pros/cons, straight from repositories.
8. **`EditorController::shortcode` (#21)** + `edit_url` / `shortcode_text` (#19): shortcode text ↔ attributes conversion.
9. **`TablesController::set_value` (#81)** + `TableCellValue::clean`: the cell-cleaning rules and the Button JSON parse. **`badge` (#83)**: `ProductInput::icon_markup`.
10. **`ProductFieldsController::update` (#56)**: sanitising of each row's value by field type.
11. **`VariantsController::replace` (#90)**: key normalisation by `VariantKind`. **`VariantsController::deleted`**: the `deleted_post` cleanup hook is a lifecycle rule that lives in a REST controller.
12. **`IconsController::add` (#36)**: the attachment checks (`read_post`, image, MIME allow-list).
13. **`AmazonController::search` (#6)** `search_item()` shaping; **`bulk_sync_status` (#3)** failure reason messages; **`validate` (#1)** input sanitising and error mapping.
14. **`DashboardExportController::export` (#17)**: the tab allow-list (`broken-links` / `out-of-stock` only) and the filter parsing.
15. **`ContentExportController` (#13)** and **`OpportunitiesController::list` (#44-48)**: query/filter construction through `OpportunitiesScreen` statics; the per-kind dispatch is duplicated in `OpportunitiesScreen::page`.
16. **`LocationPreviewController::preview` (#42)**: kses allow-list, shortcode/block drawing, new-tab rewriting.
17. **`DisplayPreviewController::preview` (#18)** and **`ProductPreviewController::preview` (#58)**: box/grid/list composition.
18. **`ProductsExportController::rows` (#65)**: the paging loop and cell formatting.
19. **`ProductAlertsController::dismiss` (#54)**: type validation and the existence check.
20. **`JobsController::run_due` (#39)**: the WP-Cron health branch.
21. **`TablesController::places` (#74)**: item shaping with edit/permalink URLs.
22. **`ProductsController::search` (#59)**: item shaping and the per-item `has_member` lookups.
23. **`ClicksController::reader_address` (#12)**: IP extraction (not needed for MCP).

Thin handlers (no meaningful logic):
- AmazonImport (#8, #9)
- BulkAdd (#10, #11)
- Fields CRUD (#24-27)
- Groups CRUD (#29-35)
- LinkIndex (#40, #41)
- Locations (#43, apart from HTML)
- Opportunities dismiss/assign/intros (#49-53)
- ProductFields attach/detach (#55, #57)
- Products trash/delete/repoint (#61, #63, #64)
- link-defaults (#66)
- display reset (#69)
- tracking-id (#70)
- setup (#71)
- tables CRUD and builder writes, apart from #81 and #83
- tour (#89)

## 5. File / CSV responses

| # | Route | Filename | Mechanism |
|---|---|---|---|
| 13 | GET `/opportunities/content/export` | `affibloom-content-opportunities-<Y-m-d>.csv` | `ContentExport::rows` generator → `CsvResponse::of` (string) → `CsvResponse::serve` echo |
| 17 | GET `/dashboard/export` | `affibloom-<broken-links\|out-of-stock>-<Y-m-d>.csv` | `IssueLinksExport::rows` generator → same |
| 65 | GET `/products/export` | `affibloom-products-<Y-m-d>.csv` | controller generator over `ProductService::list` (100 per page) → same |

All three:
- send `X-Affibloom-Exported: <rows>` and `Access-Control-Expose-Headers`
- build the body fully in memory
- are only special-cased by the `rest_pre_serve_request` filter. Through an internal `rest_do_request` or an Ability, the CSV comes back as a plain string in `$response->get_data()`.

For MCP: return the rows as JSON (the generators are reusable), or return the CSV text. There are no binary downloads.

## 6. Gaps an MCP layer must fill (functionality with no REST read or write)

**Reads**
- **No GET for a single product.** `ProductResource::full` is reachable only as the response of PATCH and through the CSV export.
- **No GET of settings.** There is no read of any tab's values, of display settings per type, or of the Amazon credential state. The state is only returned by validate.
- **No GET of a group's details or members** as data. Members appear only on the admin screen (`GroupService::members` :160 exists).
- **No GET of a table's structure** (products, rows/columns, fields, cell values, badges) as data. Only builder HTML and reader HTML. `TableService::builder` :394 returns the array the template uses.
- **No GET of a product's custom field values**. They come back only as HTML (POST/DELETE) or as `fields` from PUT.
- **No GET of variants.**
- **No GET of the icon set.**
- **No GET of a single field.**
- **No GET of saved views.** Save/delete answer with HTML only.
- **No click report or stats read.** `ClickReport` exists.
- **No logs read.** There is a `logs` settings tab, but no log listing.
- **No alert/issue listing as data**: Dashboard HTML or CSV only.
- **No list of trashed or retired products, and no restore.**

**Writes and undo**
- No undo of a product alert dismissal.
- No reset of the Opportunities intro boxes (admin-page `?reseteducation` only).
- No reset of the tour or the wizard.
- No re-show of the SiteStripe notice.

**Not in REST at all**
- The **extension API** (`src/Extension/*`, about 2,300 lines; `Api.php` + `ProductAccess`, `SettingsAccess`, `DisplayAccess`, `FieldAccess`, `GroupAccess`, `AmazonAccess`, `ViewAccess`, `VariantAccess`, `IssueAccess`, `TableAccess`, `OpportunityAccess`, `BlockAccess`, `AiTextAccess`, `ClickAccess`). It already exposes capability-checked, structured operations, for example `ProductService::check`/`import` (:222/:243) and `SettingsService::import`. **It is likely the best existing seam for Abilities.** It is outside this REST audit, so it must be inventoried separately.
- Many responses are built for the admin UI (`html`, `redirect_to`, `url`, `reload`, `api_card`, toast `message`/`failed`). An Ability should return the underlying structured values instead.

## 7. Notable permission / behaviour oddities

- **One effective capability.** PRODUCTS and SETTINGS are always granted together by `PermissionCaps`, so "settings-only" routes are not more restricted in practice. Only `manage_options` (in the `save_tab` guard) and `edit_posts` (IB routes) differ.
- **Contributor-level reads.** `edit_posts` (IB) can read:
  - GET `/products`: product names, destination `url`s, images
  - GET `/groups`: the admin list HTML as well
  - GET `/tables`
  - `/editor/schema`, `/editor/preview`, `/editor/shortcode`

  This holds even when the Permissions setting is Administrator.
- **Quota spenders.** `/amazon/search` (#6), `/products/{id}/amazon/refresh` (#2), POST `/products` (#60, new Amazon ASIN), POST `/products/bulk` (#10), POST `/amazon/bulk-sync` (#4), PATCH `/products/{id}` (#62, the URL moves to a new ASIN) and `/jobs/run-due` (#39, indirectly) consume the 8,640/day Creators API quota. `/amazon/validate` (#1) and the amazon settings save (#67) make token calls (paced, not counted). All are gated only by P/S.
- **GET routes that write.**
  - GET `/dashboard/products` (#14): writes user meta through `PerPage::choose`.
  - GET `/amazon/bulk-sync` (#3) and GET `/products/bulk` (#11): **dispatch background jobs**.
  - GET `/amazon/search` (#6): stores the results per user.
  - Do not annotate these as purely `readonly` without care.
- **POST `/jobs/run-due` (#39)**: a PRODUCTS user can force-run 1-3 due Affibloom cron events inline. These are long-running, do external HTTP and spend quota.
- **Site-wide effects from P-level routes**: `/tour/done` (#89) ends the tour for every user. `/notices/sitestripe/dismiss` (#5) is S-level but also site-wide.
- **Errors as 200.** Icons (#36, #37) and `/settings/tracking-id` (#70) report failure as 200 with `failed:true`, not as HTTP errors. An Ability wrapper must check `failed`.
- **Validation only in handlers.** `/products/{id}/alerts/dismiss` `type`, `/settings/link-defaults/apply` `key`, `/fields` `type` and `/dashboard/export` `filter` are not schema enums. Their accepted values are checked in the handlers or services (listed above).
- **Untyped request bodies.** `/settings/tabs/{tab}`, `/settings/display`, `/display-preview` and `/products/{id}/preview` accept bodies with no schema (`settings[…]`, `display[…]`, `amazon_api[…]`, field_args by `array_intersect_key`). An Ability needs explicit input schemas built from `SettingsService::FIELDS`, `DisplaySettingsService` and `ProductsController::field_args()`.
- **Redundant check.** `ProductAlertsController` checks `edit_post` on a product ID. Because of `PostTypeCapabilities` + `map_meta_cap`, that equals P.
- **Destructive operations**:
  - DELETE `/products/{id}` (#63): permanent, and cascades to the variants
  - DELETE `/products` (#61): trash
  - POST `/products/{id}/repoint` (#64): retires the product
  - DELETE `/fields/{id}` (#27), `/groups/{id}` (#31), `/tables/{id}` (#86), table rows/fields/products (#78, #80, #84), `/icons/{class}` (#37)
  - `/settings/display/reset` (#69)
  - `/settings/link-defaults/apply` (#66): mass overwrite of every product
  - These need `destructive: true` annotations and confirmation semantics in MCP.

## 8. Controller → route count summary

| Controller | Routes | Endpoints |
|---|---|---|
| AmazonController | 6 | 7 |
| AmazonImportController | 2 | 2 |
| BulkAddController | 1 | 2 |
| ClicksController | 1 | 1 |
| ContentExportController | 1 | 1 |
| DashboardController | 3 | 3 |
| DashboardExportController | 1 | 1 |
| DisplayPreviewController | 1 | 1 |
| EditorController | 4 | 4 |
| FieldsController | 3 | 5 |
| GroupsController | 5 | 8 |
| IconsController | 2 | 2 |
| JobsController | 2 | 2 |
| LinkIndexController | 2 | 2 |
| LocationPreviewController | 1 | 1 |
| LocationsController | 1 | 1 |
| OpportunitiesController | 8 | 10 |
| ProductAlertsController | 1 | 1 |
| ProductFieldsController | 2 | 3 |
| ProductPreviewController | 1 | 1 |
| ProductsController | 3 | 6 |
| ProductsExportController | 1 | 1 |
| SettingsRestController | 5 | 5 |
| SetupController | 1 | 1 |
| TablesController | 14 | 17 |
| TourController | 1 | 1 |
| VariantsController | 1 | 1 |
| **Total (27 controllers)** | **74** | **90** |

Helper files without routes (7): CsvResponse, FieldError, ProductResource, ProductSearchHandler, ProductLinkSearch (it modifies core `/wp/v2/search`), TableCellValue, TablePreview.

All controllers are wired in `src/Plugin.php` (L668-810).
