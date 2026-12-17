# Affibloom 1.0.13: admin UI audit (wp-admin screens, actions, settings, notices)

Read-only audit. No plugin file was changed.

Plugin root: `C:\Users\DevRupash\Local Sites\plugin-dev\app\public\wp-content\plugins\affibloom`. Unless stated otherwise, paths below are relative to it.

REST routes are listed only as "what this screen calls". The REST layer itself is audited separately. All REST paths sit under `/affibloom/v1`, and that prefix is left off below. Every call goes through `wp.apiFetch`, which sends the `wp_rest` nonce. The route's own `permission_callback` does the capability check; it was not inventoried here.

---

## 0. Architecture facts that shape the whole UI

1. **No core admin screens for the post types.**
   - `affibloom_product` is registered at src/Infrastructure/WordPress/ProductPostType.php:66. `affibloom_table` is registered at TablePostType.php:44.
   - Both have `show_ui => false` and `show_in_rest => false`. ProductPostType also registers a hidden "retired" status.
   - So there are no `edit.php?post_type=` list tables, metaboxes, row actions, bulk actions, quick edit, views or column filters.
   - There is no product or table `save_post` handler.
   - The only `save_post` hook is `LinkIndexHooks` (src/Interface/Hooks/LinkIndexHooks.php:46, plus `save_post_wprm_recipe` at :51). It re-indexes links when any post is saved. It is not an admin action.
   - The group taxonomy (`affibloom_group`) has no core term screen either. Groups are edited only on Affibloom's own pages.
2. **No `admin-post.php` handlers, no `wp_ajax_*` handlers, no `register_setting`, no `options.php` posts.**
   - Every form marked `method="post"` is intercepted by JS and sent to its `data-rest-save` REST path. This covers Settings, Logs, the Display tab, the icon-set add form and the setup steps.
   - `settings-save.js` reads `window.ajaxurl` only to work out the admin base URL (settings-save.js:49).
   - The one admin-ajax transport in play is core's own `wp-link-ajax`, used by `ClassicLinkSearch` (see N6).
3. **Capabilities** (src/Interface/Admin/Capabilities.php):

   | Constant | Capability |
   |---|---|
   | `PRODUCTS` | `affibloom_products` |
   | `SETTINGS` | `affibloom_settings` |
   | `PERMISSION` | `manage_options` |
   | `INSERT_BOXES` | `edit_posts` |

   - Both virtual capabilities are granted on each request by `PermissionCaps::grant` (PermissionCaps.php:35/44), a `user_has_cap` filter.
   - A user gets them when they hold the capability of the role chosen in the `permission` setting:

     | `permission` value | Capability required |
     |---|---|
     | administrator | `manage_options` |
     | editor | `edit_others_posts` |
     | author | `publish_posts` |
     | contributor | `edit_posts` |
     | subscriber | `read` |

   - Mapping is in src/Domain/Settings/Permission.php:28.
4. **`AdminRequest`** reads `$_GET` only for users who hold PRODUCTS or SETTINGS. It is display-only and has no nonce.
5. **Menu** (src/Interface/Admin/AdminMenu.php:124, `add_pages`):
   - Top-level slug `affibloom`, position 58.6, capability PRODUCTS.
   - Submenu order comes from `AdminNavigation::MENU`: dashboard, opportunities, tables, groups, fields, import, settings, history.
   - Header tab order: dashboard, opportunities, tables, groups, fields, settings.
   - Detail pages are registered, then hidden on `admin_head` (AdminMenu.php:125, :184-185). Each has a `load-` guard (AdminMenu.php:231).
   - The `import` slot is filled only by a helper plugin through `Extension\Api::add_page` (src/Extension/Api.php:712). The `history` slot is unused.
6. **Shared assets on every Affibloom screen** (AdminAssets.php:32): admin.js, shell.js, amazon-bulk-sync.js and amazon-import-status.js. `ForeignNotices` (ForeignNotices.php:33) removes all other plugins' `admin_notices` and `in_admin_header` callbacks on Affibloom pages.

---

## 1. Screens table

There are 16 Affibloom screens, plus 4 places where Affibloom acts inside core WordPress screens. Action IDs (S1, D1 and so on) are listed in full in section 2.

| # | Screen (menu slug) | Purpose | User actions (IDs, section 2) | How carried out | Permission check | File:line |
|---|---|---|---|---|---|---|
| 0 | Shell on every Affibloom page (header, notices, add modal, palette, toasts) | Navigation, add links, job status, notices | S1-S22 | REST (products, products/bulk, amazon/search, products/{id}/repoint, jobs, jobs/run-due, amazon/bulk-sync, amazon-import, notices/*/dismiss). Some are JS-only | Nav tabs filtered per capability; each REST route checks its own | templates/admin/partials/header.php, notices.php, add-modal.php, palette.php; assets/admin/admin.js, shell.js, palette.js |
| 1 | Dashboard `affibloom` | Product (link) library: search, filter, sort, bulk, quick edit, export, saved views, tour | D1-D23 | REST `GET dashboard/products`, `dashboard/views`, `products`, `products/groups`, `PATCH products/{id}`, `dashboard/export`, `products/export`, `tour/done`. **Non-REST:** per-page user meta written on the GET render (N1) | PRODUCTS (menu) | src/Interface/Admin/DashboardScreen.php:75; templates/admin/dashboard.php; assets/admin/dashboard.js, tour.js |
| 2 | Link Details `affibloom-product&id=N[&tab=details\|locations\|opportunities\|variants]` | Edit one product: content, buttons, features, custom fields, preview, Amazon refresh, locations, opportunities, variants, delete | P1-P32 | REST `PATCH/DELETE products/{id}`, `products/{id}/preview`, `/amazon/refresh`, `/alerts/dismiss`, `/repoint`, `/fields`, `/variants`, `/locations`; `fields`; `settings/tracking-id`; `opportunities/*`; `locations/{id}/preview` | PRODUCTS. `ProductScreen::guard` (:155) redirects to Dashboard when the id is missing or invalid (:159) | src/Interface/Admin/ProductScreen.php:208; templates/admin/product.php, product-locations.php, product-opportunities.php, product-variants.php |
| 3 | Opportunities `affibloom-opportunities[&tab=links\|domains\|content][&domain=][&post=]` | Unmonetized links, domains and content; monetize, dismiss | O1-O16 | REST `opportunities/links\|domains\|domains/{d}/links\|content\|posts/{p}/links`, `opportunities/content/export`, `opportunities/locations/{id}/assignment` (PUT/DELETE), `.../dismiss` (POST/DELETE), `opportunities/intros/{box}`, `locations/{id}/preview`, `products`. **Non-REST:** `?reseteducation` (N3), "Edit in post" nonce link (N5) | PRODUCTS | src/Interface/Admin/OpportunitiesScreen.php:148 (render), :87 (edit_in_post_url), :150 (reseteducation) |
| 4 | Tables `affibloom-tables` | List comparison tables, create, clone, see locations | T1-T6 | REST `tables` (list, POST), `tables/{id}/locations?page`, `tables/{id}/clone` | PRODUCTS | src/Interface/Admin/TablesScreen.php:72; templates/admin/tables.php; assets/admin/tables.js |
| 5 | Table builder `affibloom-table&id=N` (id 0 = new) | Build a comparison table: products, groups, rows or columns, fields, cell values, badges, buttons, order, preview, delete | B1-B23 | REST `tables` (POST), `tables/{id}` (PATCH/DELETE), `tables/{id}/preview`, `/locations`, `/products`, `/products/{p}` (PATCH/DELETE), `/groups`, `/groups/{g}` (DELETE), `/groups/{g}/fields`, `/groups/{g}/fields/{f}` (DELETE), `/groups/{g}/fields/{f}/move`, `/order`, `/values/{p}/{f}`; `fields`; `groups`; `products`; `icons`. Every change carries `revision` | PRODUCTS. `TableScreen::guard` (:42) redirects to Tables when the id is unknown (:49) | src/Interface/Admin/TableScreen.php:57; templates/admin/table.php; assets/admin/table-builder*.js |
| 6 | Groups `affibloom-groups` | List and search groups | G1-G3 | REST `GET groups?args` (in-place, pushState) | PRODUCTS | src/Interface/Admin/GroupsScreen.php:40; templates/admin/groups.php; assets/admin/groups.js |
| 7 | Group `affibloom-group&id=N[&tab=links\|details]` (id 0 = new) | Create, rename and describe a group; manage and order its members; delete | GR1-GR10 | REST `groups` (POST), `groups/{id}` (PATCH/DELETE), `groups/{id}/products` (POST/DELETE), `groups/{id}/order` (PUT), `products` (search) | PRODUCTS. `GroupScreen::guard` (:67) redirects to Groups when the group is missing (:75) | src/Interface/Admin/GroupScreen.php:83; templates/admin/group.php; assets/admin/groups.js, group-members.js |
| 8 | Fields `affibloom-fields` | List and search custom fields with usage counts | F1-F3 | REST `GET fields/list` (in-place) | PRODUCTS | src/Interface/Admin/FieldsScreen.php:40; templates/admin/fields.php; assets/admin/fields.js |
| 9 | Field `affibloom-field&id=N[&tab=links\|details]` (id 0 = new) | Create or edit a field; see the products using it; delete | FD1-FD4 | REST `fields` (POST), `fields/{id}` (PATCH/DELETE). **Non-REST read:** Links tab product list (N10) | PRODUCTS. `FieldScreen::guard` (:68) redirects when the field is missing (:76) | src/Interface/Admin/FieldScreen.php:84; templates/admin/field.php, partials/field-form.php, field-links.php |
| 10 | Settings, General `affibloom-settings[&tab=general][&support=1]` | Site-wide link defaults, analytics, tracking, prefix, CSS, permissions, uninstall, detection, performance, notifications, link index, support fields | SG1-SG12 | REST `POST settings/tabs/general`, `settings/link-defaults/apply`, `link-index/rebuild`, `GET link-index`. **Non-REST reads:** uninstall post list (N9), detection choices (N13), value refresh (N11) | SETTINGS (menu). Inside the save, `permission` and `delete_data_on_uninstall` are kept as stored unless the user has `manage_options` (SettingsRestController.php:165+) | src/Interface/Admin/SettingsScreen.php:59; templates/admin/settings.php |
| 11 | Settings, Display `affibloom-settings&tab=display[&type=single\|grid\|list]` | Per-type display design (theme, palette, labels, elements, density, layout, columns), site-wide display behaviour, button icon set | SD1-SD11 | REST `POST settings/display`, `settings/display/reset`, `display-preview`, `icons` (POST), `icons/{css}` (DELETE) | SETTINGS | src/Interface/Admin/DisplayScreen.php:44; templates/admin/settings-display.php; assets/admin/display-settings.js |
| 12 | Settings, Amazon `affibloom-settings&tab=amazon` | Tracking IDs, whitelist, Amazon preferences, Product Data API credentials, auto-monetize, import status | SA1-SA7 | REST `POST settings/tabs/amazon` (saves `settings[...]` and `amazon_api[...]` together), `amazon/validate`, `GET amazon-import` | SETTINGS | templates/admin/settings-amazon.php; assets/admin/amazon-settings.js, amazon-auto-monetize.js |
| 13 | Logs `affibloom-logs` (hidden) | Enable logging; read the newest log of each type | L1-L2 | REST `POST settings/tabs/logs`. **Non-REST read:** log file contents (N8) | SETTINGS | src/Interface/Admin/LogsScreen.php:39; templates/admin/logs.php |
| 14 | DB Status `affibloom-db-status` (hidden) | Shows the plugin's custom tables and repairs them | DB1 | **Non-REST: runs `Table::create()` (dbDelta) on every GET** (N2) | SETTINGS | src/Interface/Admin/DbStatusScreen.php:38-44 |
| 15 | Setup wizard `affibloom-setup` (hidden) | Onboarding: theme, Customize, Amazon, Analytics, Done | W1-W9 | REST `POST settings/display` (tab=setup_display), `settings/tabs/setup_amazon`, `settings/tabs/setup_analytics`, `display-preview`, `setup/done`. **Non-REST:** first-visit redirect writes an option (N4) | SETTINGS (page). The redirect also checks SETTINGS (SetupRedirect.php:42) | src/Interface/Admin/SetupScreen.php:43; SetupRedirect.php:39; templates/admin/setup.php; assets/admin/setup.js |
| 16 | Extension pages `affibloom-<slug>` (from a helper plugin, "import" menu slot) | Whatever the helper plugin renders | X1 | Whatever the helper's closures do. Affibloom adds no actions (N12) | SETTINGS | src/Interface/Admin/ExtensionScreen.php:44 (add), :81 (render); src/Extension/Api.php:712; templates/admin/extension.php |
| I-a | Core WP Dashboard (`index.php`) | Broken-links notice | I1 | `admin_notices`; transient cache (N7) | PRODUCTS | src/Interface/Admin/BrokenLinksNotice.php:45, :80, :131 |
| I-b | Classic editor "Insert/edit link" dialog | Affibloom products in link search results | I2 | Core admin-ajax `wp-link-ajax` plus the `wp_link_query` filter (N6) | `edit_posts` | src/Interface/Admin/ClassicLinkSearch.php:41, :51 |
| I-c | Post editor `post.php?post=&affibloom_location=&affibloom_nonce=` | Highlights the link occurrence picked on Opportunities | I3 | Script enqueue after nonce verification (N5) | `edit_post` on that post plus the nonce | src/Interface/Editor/LocationSelector.php:44-58 |
| I-d | edit.php, post.php, post-new.php | Command palette (Ctrl+Shift+L) | I4 | REST `GET products?per_page=10&search=` | PRODUCTS | src/Interface/Admin/CommandPalette.php:45-46; assets/admin/palette.js:82 |

---

## 2. Every user action, by screen

Each row gives: ID, action, how it is carried out, then file:line. REST means `wp.apiFetch` to the path shown. "JS-only" means there is no server operation.

### 2.0 Shell (every Affibloom page)

| ID | Action | How | File:line |
|---|---|---|---|
| S1 | Header navigation tabs (Dashboard, Opportunities, Tables, Groups, Fields, Settings; filtered by capability) | Links | partials/header.php |
| S2 | Automations menu: list running background jobs ("name (done/total)"); the badge spins with a count | REST `GET jobs` at load, then every 15 s for 5 min; another tab's answer is reused through localStorage | shell.js:66 |
| S3 | Browser-driven cron: runs due background jobs while an Affibloom page is open | REST `POST jobs/run-due`, throttled through localStorage `CRON_AT` | shell.js:105 |
| S4 | Add New Link, single URL | REST `POST products {url}` → go to `redirect_to` | admin.js:755 |
| S5 | "Continue Anyway" after an add error (the URL is sent again) | REST `POST products` | admin.js:755 |
| S6 | Bulk add, up to `BulkRun::LIMIT` = 10 lines, after a `confirm()` | REST `POST products/bulk {urls}`, then polls `GET products/bulk` every 3 s. `affibloom_bulk_running` locks the form and offers Reload | admin.js:792, :494 |
| S7 | Bulk-add status check when the modal opens | REST `GET products/bulk` | admin.js:467 |
| S8 | Amazon search in the add modal; paging | REST `GET amazon/search?q=&page=`. An empty `q` is used as an availability check | admin.js:648, :666 |
| S9 | Add the selected Amazon results (up to 10 in bulk mode) | REST `POST products {selections:[asins]}` | admin.js:526 |
| S10 | Duplicate-URL offer: repoint the existing product | REST `POST products/{from}/repoint {to,url}` | admin.js:1079 |
| S11 | × on a notice that has a `dismiss_path` | REST `POST <dismiss_path>` | admin.js:235 |
| S12 | × on a notice without a `dismiss_path` | JS-only DOM removal; the notice comes back on the next load | admin.js:235 |
| S13 | Command palette (Ctrl+Shift+L): search products and jump to one | REST `GET products?per_page=10&search=` | palette.js:82 |
| S14 | Flash toast from `?affibloom_notice=<code>` | UI-only; JS removes the parameter (settings-save.js:22-30) | src/Interface/Admin/Notice.php |
| S15 | Unsaved-changes guard and its modal (Leave Without Saving / Save Changes) | JS-only | settings-guard.js; partials/unsaved-modal.php |
| S16 | Amazon bulk-sync banner: read its status | REST `GET amazon/bulk-sync` (every 3 s while running) | amazon-bulk-sync.js:67 |
| S17 | Banner "Sync Amazon data" | REST `POST amazon/bulk-sync` | amazon-bulk-sync.js:89 |
| S18 | Banner × (hidden for this user until the pending set changes) | REST `POST amazon/bulk-sync/dismiss` | amazon-bulk-sync.js:102 |
| S19 | Amazon import status block: refreshes every 15 s | REST `GET amazon-import` | amazon-import-status.js:21 |
| S20 | Amazon import banner × | REST `POST amazon-import/dismiss` | amazon-import-status.js:53 |
| S21 | SiteStripe notice × | REST `POST notices/sitestripe/dismiss` → `SiteStripeNotice::dismiss` sets option `affibloom_sitestripe_notice`='0' | src/Interface/Admin/SiteStripeNotice.php:74-75 |
| S22 | Help tooltips (`?` icons) | UI-only. Hidden when `disable_help_tips` is on (HelpTips.php:35 body class) | partials/help.php |

The add modal's "Monetize" mode (opened from Opportunities) does not redirect after creating. It dispatches `affibloom:link-created` instead, and the monetize flow picks the new product up. This is covered by O8.

### 2.1 Dashboard `affibloom`

GET parameters: `per_page`, `paged`, `s`, `link_type` (all, amazon, non-amazon), `group` (0 = all, -1 = Not in Groups, or an id), `post_id`, `orderby`/`order` (alert, locations, clicks, opportunity_count), `filter` (broken-links, out-of-stock, opportunities), `placements` (any, in content, not in content), `comparison_table` (any, in table, not in table).

| ID | Action | How | File:line |
|---|---|---|---|
| D1 | Search (also via the Ctrl+Shift+L shortcut) | GET form (dashboard-search.php). The list redraws in place through REST `GET dashboard/products?args` | dashboard.js:195, :386 |
| D2 | Filters panel: group, link type, placements, comparison table (applied as you toggle) | REST `GET dashboard/products` | dashboard.js:386 |
| D3 | Reset filters | JS back to defaults, then the D2 call | dashboard.js |
| D4 | Open or close the filters panel | UI-only; state kept in localStorage `PANEL_KEY` | dashboard.js |
| D5 | Header tiles (broken links, out of stock, opportunities) set `filter` | Links / REST `GET dashboard/products` | partials/dashboard-tiles.php |
| D6 | Sort by alert, locations, clicks or opportunity count | Links / REST `GET dashboard/products` | dashboard.js |
| D7 | Pagination | Links / REST `GET dashboard/products` | dashboard.js |
| D8 | Per-page select (10/25/50) | Remembered as user meta `affibloom_per_page`. The meta is written on the **GET page render** (N1) and also by REST `GET dashboard/products` | PerPage.php:30; DashboardScreen.php:88; DashboardController.php:231, :303 |
| D9 | Saved-view pills | Links built by `DashboardUrl` | partials/saved-views.php |
| D10 | Save current view | REST `POST dashboard/views` (user meta `affibloom_saved_views`) | dashboard.js:786 |
| D11 | Delete a saved view (after a modal) | REST `DELETE dashboard/views/{id}` | dashboard.js:737; partials/view-delete-modal.php |
| D12 | Select page, Select All, Clear Selection | JS-only | partials/selection-bar.php |
| D13 | Bulk Delete (trash). A row with locations > 0 cannot be ticked | REST `DELETE products?ids[]=` | dashboard.js:1181 |
| D14 | Bulk Add to Group | REST `POST products/groups` | dashboard.js:1239 |
| D15 | Quick Edit: name, URL, groups, image | REST `PATCH products/{id}`. `affibloom_duplicate` opens the repoint offer (S10) | dashboard.js:927 |
| D16 | Quick Edit image from the media library | JS (wp.media); stored by D15 | dashboard.js |
| D17 | Quick Edit group picker. A typed name creates a group | Sent within D15 | group-picker.js |
| D18 | Copy shortcode `[affibloom id="N"]` | JS-only clipboard | dashboard.js |
| D19 | Export CSV of the filtered list (broken or out-of-stock tabs) | REST `GET dashboard/export?args`; downloaded through `affibloomCsvDownload` (reads the `X-Affibloom-Exported` header) | dashboard.js:463; admin.js:1357 |
| D20 | Export CSV of the whole library | REST `GET products/export` | dashboard.js:463; admin.js:1357 |
| D21 | Onboarding tour: 8 client-side steps, shown while `TourState::done()` is false | JS-only | partials/tour.php; tour.js |
| D22 | Tour Done or Skip | REST `POST tour/done` (option `affibloom_tour_done`='1') | tour.js:136 |
| D23 | Open a product (row name) | Link to `affibloom-product&id=` | partials/product-row.php |

### 2.2 Link Details `affibloom-product&id=N`

Details tab. One form; P1 saves it.

| ID | Action | How | File:line |
|---|---|---|---|
| P1 | Save Changes | REST `PATCH products/{id}`. Fields sent: name, url, button_text, badge, disclosure, theme, image_url, permalink; switches new_tab, nofollow, sponsored, show_disclosure, prime, show_price, show_features, link_cloaking, is_opportunity; groups (ids, or names that create new groups); primary_position; features[]; buttons[] {url,text,new_tab,nofollow}; description and price only when edited (an Amazon product's price is never sent); image_id | product-save.js:285 |
| P2 | Live preview of the box from unsaved data | REST `POST products/{id}/preview` | product.js:417 |
| P3 | Image URL "Apply" | JS-only validation ("Image URL is required." / "Invalid image url."); stored by P1 | partials/product-display-card.php:109 |
| P4 | Choose an image from the media library | JS (wp.media); `image_id` stored by P1 | product-display-card.php:53, :123 |
| P5 | Amazon "Refresh" (image, features, price, name). Disabled with "Needs the Amazon API" when not configured | REST `POST products/{id}/amazon/refresh`; the server saves | product.js:344 |
| P6 | Tracking-ID offer "Yes" | REST `POST settings/tracking-id {tracking_id}` → `SettingsService::set_tracking_id` | product.js:263; SettingsService.php:286 |
| P7 | Tracking-ID offer "No" | JS-only hide; the offer comes back next visit | partials/tracking-id-notice.php |
| P8 | Issue bar ×, hidden for 7 days | REST `POST products/{id}/alerts/dismiss` | product-save.js:499 |
| P9 | Delete This Link (deletes for good). If the link is in use, a Hold Up modal lists the host posts and nothing is deleted | REST `DELETE products/{id}` → Dashboard | product-save.js:418 |
| P10 | Duplicate-URL dialog: repoint | REST `POST products/{id}/repoint` | admin.js:1079 |
| P11 | Extra buttons: add, remove, drag order, primary position | JS until P1 | product-buttons.js; drag-rows.js |
| P12 | Features: add, remove, drag order | JS until P1 | product.js; partials/feature-row.php |
| P13 | Share kit: copy public link, destination, shortcode, block, disclosure | JS-only clipboard | product.js:17; partials/share-kit.php |
| P14 | Custom field: edit the value or the show_name / visible switches (saves itself) | REST `PUT products/{id}/fields` | product-fields.js |
| P15 | Custom field: remove the row | REST `DELETE products/{id}/fields/{fieldId}` | product-fields.js |
| P16 | Custom field: add from the library (search) | REST `GET fields?args`, then `POST products/{id}/fields {field}` | field-dialog.js:48; product-fields.js |
| P17 | Custom field: create a new field from the dialog (name, type) | REST `POST fields` | field-dialog.js:154 |
| P18 | Custom field: drag order (field 1, Rating, is fixed) | Saved with the fields PUT (P14) | product-fields.js; drag-rows.js |
| P19 | Opportunities tab badge count | REST `GET opportunities/links?product=` | product-opportunity-count.js:28 |
| P20 | Product type change | The page reloads after saving | product-save.js |
| P21 | Unsaved-changes guard and modal | JS-only | product-save.js |
| P22 | Framed mode `&affibloom_frame=1` (editor Quick Detail iframe) | UI-only body class | AdminAssets.php:33 |

Locations tab (`&tab=locations`):

| ID | Action | How | File:line |
|---|---|---|---|
| P23 | Locations list: search (GET form), sort by content asc/desc, pages | REST `GET products/{id}/locations` (`data-locations-path`) | product-locations.js:19 |
| P24 | Expand or collapse grouped rows | JS-only | product-locations.js |
| P25 | Preview a link in its context | REST `GET locations/{id}/preview` | location-preview.js:33 |

Opportunities tab (`&tab=opportunities`):

| ID | Action | How | File:line |
|---|---|---|---|
| P26 | List this product's opportunities | REST `GET opportunities/links?product=&context=product` | opportunities.js:32 |
| P27 | Monetize switch on or off | Same as O7 and O9 | opportunities.js:150, :181 |
| P28 | Dismiss and Undo | Same as O10 and O11 | opportunities.js:256, :270 |

Variants tab (`&tab=variants`):

| ID | Action | How | File:line |
|---|---|---|---|
| P29 | Search variants | JS-only client filter | variants.js |
| P30 | Add, edit or remove a variant. Kind is an Amazon tracking ID (AmazonTag) or a permalink slug; URLs are built by `VariantUrl::of` | JS assembles the whole list, then REST `PUT products/{id}/variants` | variants.js:158; src/Interface/Admin/VariantRows.php |
| P31 | Copy a variant URL | JS-only clipboard | variants.js |
| P32 | Switch tab (details, locations, opportunities, variants) | Links | ProductScreen.php |

### 2.3 Opportunities `affibloom-opportunities`

| ID | Action | How | File:line |
|---|---|---|---|
| O1 | Switch kind: links (default), domains, content | Links. Each list is REST `GET opportunities/links`, `opportunities/domains` or `opportunities/content` | opportunities.js:32 (`data-list-path`) |
| O2 | Drill into one domain's links (`domain=`; default example.com) | REST `GET opportunities/domains/{domain}/links` | OpportunitiesScreen.php:52 |
| O3 | Drill into one post's links (`post=`) | REST `GET opportunities/posts/{post}/links` | OpportunitiesScreen.php:52 |
| O4 | Search, sort and page any list (in-place, address kept current) | REST list GETs above | in-place-list.js:77 |
| O5 | Content filters: show (all, unmonetized), content_type ('', post, page), category, min_clicks. Every change reloads page 1 | REST `GET opportunities/content?...` | partials/opportunity-content-filters.php |
| O6 | Content Export CSV (disabled when the count is 0) | REST `GET opportunities/content/export` | opportunities.js:63 |
| O7 | Monetize switch on → modal → search products → Monetize | REST `GET products` (product-search), then `PUT opportunities/locations/{id}/assignment {product}` | opportunities.js:150 |
| O8 | "Create a Link" inside the monetize modal → add modal (S4/S9, URL pre-filled for Amazon) → assign | REST as S4/S9, then O7 | opportunities.js:208 |
| O9 | Monetize switch off. State `content` means the link is in post content and the switch is disabled | REST `DELETE opportunities/locations/{id}/assignment` | opportunities.js:181 |
| O10 | Dismiss an opportunity (confirm modal) | REST `POST opportunities/locations/{id}/dismiss` | opportunities.js:270 |
| O11 | Undo the dismiss (toast) | REST `DELETE opportunities/locations/{id}/dismiss` | opportunities.js:256 |
| O12 | Close an intro box for good (boxes: links, domains, content) | REST `POST opportunities/intros/{box}` → `IntroBoxes::hide` (setting `education_hidden`) | opportunities.js:301 |
| O13 | Bring every intro box back: `?reseteducation` plus nonce `affibloom_reseteducation` | **Non-REST**, on the GET render (N3). No UI element creates this nonce, so in practice it cannot be reached | OpportunitiesScreen.php:150 |
| O14 | "Edit in post": opens the post editor and highlights the exact link | **Non-REST** link with nonce `affibloom_location_{row}` (N5) | OpportunitiesScreen.php:87, :93 |
| O15 | Preview a link in context | REST `GET locations/{id}/preview` | location-preview.js:33 |
| O16 | "Filter by URL", "Filter by Content", "Filter by Link" | Links | partials/opportunities-actions.php |

### 2.4 Tables `affibloom-tables`

| ID | Action | How | File:line |
|---|---|---|---|
| T1 | Search tables ("Search All N Tables") | GET form plus in-place REST list (`data-list-path` = `tables`) | tables.js:162 |
| T2 | Page through. Each table's page is remembered in localStorage per viewer | In-place REST list; localStorage | tables.js:58-80 |
| T3 | Create Table modal: name and style (Vertical = column, Horizontal = row) | REST `POST tables {title, style}` → `redirect_to` the builder | tables.js:41 |
| T4 | Locations count → "Table Locations" modal with pages | REST `GET tables/{id}/locations?page=` | tables.js:100 |
| T5 | Clone (confirm "Do you want to clone %s") | REST `POST tables/{id}/clone` | tables.js:186 |
| T6 | Open a table / open a product from its product list | Links | partials/table-row.php |

Columns shown: Name, Products (published only), Theme, Style, Locations, Clone.

### 2.5 Table builder `affibloom-table&id=N`

| ID | Action | How | File:line |
|---|---|---|---|
| B1 | New table: type a name to create it (theme and options appear once it exists) | REST `POST tables {title, style}` → `redirect_to` | table-builder-settings.js:53, :59 |
| B2 | Settings: Name (title), Show Field Name, Show Headers (Horizontal only), Style (row, column), Theme (`TableTheme::ALL`: Cactus, Cutter, Flow, Geek, Lab, Llama, Money, Splash) | REST `PATCH tables/{id} {revision, ...}` | table-builder-settings.js:55 |
| B3 | Copy Shortcode | JS-only clipboard (`ShortcodeText::table`) | partials/table-head-actions.php:13 |
| B4 | Add Product (picker searches products) | REST `GET products`, then `POST tables/{id}/products {revision, product}` | table-builder-cells.js:123 |
| B5 | Add Group (picker searches groups) | REST `GET groups`, then `POST tables/{id}/products {revision, group}` | table-builder-cells.js:157, :170 |
| B6 | Add Row (Vertical) / Add Column (Horizontal) | REST `POST tables/{id}/groups {revision}` | table-builder-cells.js:445 |
| B7 | Add a field to a row or column (field dialog: library search, or create a new field with a type from `FieldType::choosable()`) | REST `GET fields`, optionally `POST fields`, then `POST tables/{id}/groups/{g}/fields {revision, field}` | table-builder-cells.js:215; field-dialog.js |
| B8 | Edit a cell value inline | REST `PUT tables/{id}/values/{product}/{field} {revision, value}` | table-builder-cells.js:44 |
| B9 | Description cell → "Description Editor" modal (TinyMCE `affibloom_table_description`) → Save | REST `PUT tables/{id}/values/{product}/{field}` | table-builder-cells.js:412 |
| B10 | Image cells: media library picker ("Select an Image"); price cells use a TinyMCE price editor | Value saved through B8's PUT | table.php:44-45 |
| B11 | Remove a product from the table (confirm) | REST `DELETE tables/{id}/products/{p}?revision=` | table-builder-cells.js:270 |
| B12 | Remove a field from every product (confirm; values are kept) | REST `DELETE tables/{id}/groups/{g}/fields/{f}?revision=` | table-builder-cells.js:273 |
| B13 | Remove a row or column (confirm; values are kept) | REST `DELETE tables/{id}/groups/{g}?revision=` | table-builder-cells.js:276 |
| B14 | Drag, or move with the keyboard, a product or a row/column | REST `PUT tables/{id}/order {revision, ...}` | table-builder-drag.js:481, :502 |
| B15 | Drag a field into another row/column (applies to every product) | REST `POST tables/{id}/groups/{g}/fields/{f}/move` | table-builder-drag.js:492 |
| B16 | Inspector: product badge (text plus optional icon); saved on blur or icon pick | REST `PATCH tables/{id}/products/{p} {revision, badge}` | table-builder-inspector.js:215 |
| B17 | Inspector: button text (with icon) and URL for one product | REST `PUT tables/{id}/values/{p}/{f}` | table-builder-inspector.js:295 |
| B18 | Inspector icon popover: add a new icon from the media library | REST `POST icons {name, attachment}` | icon-popover.js:198 |
| B19 | Preview Table / Edit Table toggle | REST `GET tables/{id}/preview` | table-builder-settings.js:150 |
| B20 | Delete This Table | REST `GET tables/{id}/locations`. If in use, a Hold Up modal and no delete; otherwise confirm, then `DELETE tables/{id}` → `redirect_to` | table-builder-settings.js:207, :217 |
| B21 | Revision conflict → "Reload" | `window.location.reload()` | table-builder.js:37, :57 |
| B22 | Select or clear in the inspector; links "Edit product", "Manage icons" (Settings → Display), "Manage Fields" | JS-only and links | partials/table-inspector.php |
| B23 | "Create Table" button in the builder header | Same as T3 (`POST tables`) | table-head-actions.php:19 |

### 2.6 Groups `affibloom-groups`

| ID | Action | How | File:line |
|---|---|---|---|
| G1 | Search groups | GET form plus in-place REST `GET groups?args` with history.pushState | groups.js:50, :59 |
| G2 | Page through | Same | groups.js |
| G3 | Add New Group | Link to `affibloom-group` (id 0) | groups.php:31 |

Columns shown: Name, Description, Links (count).

### 2.7 Group `affibloom-group&id=N`

| ID | Action | How | File:line |
|---|---|---|---|
| GR1 | Create a group (Name required, Description) | REST `POST groups` → `redirect_to` | groups.js:150-155 |
| GR2 | Save Details (Name, Description). The slug is shown read-only | REST `PATCH groups/{id}` | groups.js:150 |
| GR3 | Delete This Group. With members > 0, a Hold Up modal (JS, from `data-members`); otherwise confirm, then delete | REST `DELETE groups/{id}` → `redirect_to` | groups.js:193 |
| GR4 | Links tab "Add a Link" (search products) | REST `GET products`, then `POST groups/{id}/products {product}` | group-members.js:226 |
| GR5 | Remove one link from the group (confirm) | REST `DELETE groups/{id}/products?ids` | group-members.js:126 |
| GR6 | Remove the selected links (confirm) | REST `DELETE groups/{id}/products?ids` | group-members.js:126 |
| GR7 | Reorder members (drag grip, or Move up / Move down) | REST `PUT groups/{id}/order {ids}` | group-members.js:153 |
| GR8 | Select All, Clear Selection | JS-only | group.php:112-113 |
| GR9 | Copy Shortcode (group shortcode) | JS-only clipboard | partials/group-head-actions.php:19 |
| GR10 | Switch tab (links, details) | Links | group.php:34-47 |

### 2.8 Fields `affibloom-fields`

| ID | Action | How | File:line |
|---|---|---|---|
| F1 | Search fields | GET form plus in-place REST `GET fields/list` | fields.js:21 |
| F2 | Page through | Same | fields.js |
| F3 | Add New Field | Link to `affibloom-field` (id 0) | fields.php:32 |

Columns shown: Name (with description), Type, Usage.

### 2.9 Field `affibloom-field&id=N`

| ID | Action | How | File:line |
|---|---|---|---|
| FD1 | Create a field: Title (required), Type, Description | REST `POST fields` → `redirect_to` | fields.js:73-80 |
| FD2 | Save a field. A built-in field allows only the title (type and description are disabled) | REST `PATCH fields/{id}` | fields.js:73 |
| FD3 | Delete This Field. When usage > 0 the server shows the Hold Up modal instead; otherwise confirm | REST `DELETE fields/{id}` → `redirect_to` | fields.js:106; field-form.php:105 |
| FD4 | Links tab: products using this field (image, name, permalink), paged | **Server-rendered** by `FieldsService::products_using`. No REST call from the UI (N10) | FieldScreen.php:84; src/Application/Fields/FieldsService.php:123 |

### 2.10 Settings, General `affibloom-settings`

| ID | Action | How | File:line |
|---|---|---|---|
| SG1 | Save Changes (every General card) | REST `POST settings/tabs/general`, FormData `settings[...]` → `SettingsService::update_tab('general')`. Fields the server refused are marked | settings-save.js:150; SettingsService.php:182 |
| SG2 | "Update Link Settings" modal, opened when a carried link default is switched: "Override All Links" | REST `POST settings/link-defaults/apply {key, value}` → `LinkDefaultsService::apply_to_all`. Applied at once, apart from Save. Accepted keys: new_tab, nofollow, sponsored, show_disclosure, link_cloaking, detect_opportunities | general-settings.js:58; LinkDefaultsService.php:44 |
| SG3 | "Only New Links" | JS closes the modal; the change waits for SG1 | update-link-settings-modal.php:28 |
| SG4 | Google Analytics rules: Click Tracking needs an ID; Pageview and IP Anonymization need Click Tracking | JS; the server applies the same rule (`analytics_rules`) | general-settings.js:161; SettingsService.php:319 |
| SG5 | Pageview "Enable" confirm modal | JS-only | ga-pageview-modal.php |
| SG6 | Cloaked Link Prefix: live slug form and example line | JS-only; the server keeps old prefixes in `cloak_prefix_history` | general-settings.js:239; SettingsService.php:256 |
| SG7 | "Rebuild Database" (only shown with `&support=1`) → "Ready to rebuild?" confirm | REST `POST link-index/rebuild` | general-settings.js:105; settings-general-link-index.php:39-43 |
| SG8 | Link Index card figures (progress, ETA, last updated, links indexed), polled every 5 s | REST `GET link-index` | general-settings.js:156 |
| SG9 | Support view `&support=1` (Keep Original URL, Cron, Cronjob Manually, Optional Settings) | URL parameter. The posted hidden `settings[_support]=1` lets those keys save | SettingsScreen.php:82; settings-general-support.php:21 |
| SG10 | Uninstall card: "Posts that still use Affibloom" (first 20, edit links) | **Server-rendered read** (N9) | SettingsScreen.php:88 |
| SG11 | "Disable Help Tooltips" takes effect at once after save | JS body class; HelpTips on the next load | general-settings.js:257 |
| SG12 | After a save, text fields take the stored, cleaned values | **Non-REST** `window.fetch(location.href)` of the admin page HTML (N11) | settings-save.js:107 |

General cards, in layout order: Google Analytics, Advanced Click Tracking, Cloaked Link Prefix, Smart CSS Loading, Permissions, Uninstall, Support (only with `&support=1`) | Link Index (plus Amazon import figures when an import exists), Custom Link Detection, Performance, Link Defaults, Notifications.

### 2.11 Settings, Display `affibloom-settings&tab=display`

| ID | Action | How | File:line |
|---|---|---|---|
| SD1 | Choose the display type: Single, Grid, List (`&type=`) | Links and hidden `type` field. All three types' fields are on the page (`display[<type>][…]`), so one save carries every type that was edited | settings-display.php:21-48 |
| SD2 | Rail panels "Layout & spacing" / "Colors & labels" (hidden `panel` field) | JS-only | display-settings.js:43 |
| SD3 | Preview device toggle: Desktop (1280px) / Mobile (390px) | JS-only | settings-display.php:95-99 |
| SD4 | Live preview while editing | REST `POST display-preview` (FormData) | display-settings.js:585 |
| SD5 | Save Changes | REST `POST settings/display` → `DisplaySettingsService::update_type` per type, plus `SettingsService::update_tab('display')` for `settings[...]` | display-settings.js; SettingsRestController.php:219-234 |
| SD6 | Reset Settings (button hidden until something is customised) | REST `POST settings/display/reset` → `DisplaySettingsService::reset()` (**every type**) plus `reset_tab('display')`. The answer's `reload` URL is loaded | settings-display.php:188, :200; SettingsRestController.php:258-271 |
| SD7 | Button icons: Add icon (name up to 40 characters, plus image from the media library) | REST `POST icons` (FormData name, attachment) | display-settings.js:514; partials/icon-set.php:29-36 |
| SD8 | Button icons: Remove | REST `DELETE icons/{css}` | display-settings.js:541; icon-set-item.php:32 |
| SD9 | Density: preset chips and steppers | JS writes the fields; saved by SD5 | display-settings.js:93 |
| SD10 | Phone layout override and "Use desktop layout" | JS; saved by SD5 (`layout[phone_present]`) | display-layout-accordion.php:113-118 |
| SD11 | Element "Disclosure" row mirrors `show_disclosure` (single) or `show_disclosure_grid` (grid); List has none | JS mirror; saved by SD5 | display-settings.js:398 |

### 2.12 Settings, Amazon `affibloom-settings&tab=amazon`

| ID | Action | How | File:line |
|---|---|---|---|
| SA1 | Save Changes: `settings[...]` plus `amazon_api[credential_id, secret, partner_tag, version]` | REST `POST settings/tabs/amazon`. Saves the tab, then `CredentialsService::save`. Answer codes are `saved`, `partly-saved` and `amazon-unverified-kept/refused`; the API card is re-drawn from the returned HTML. Changing `keep_genius_formatting` queues or clears a geni.us re-save job | SettingsRestController.php:183-203 |
| SA2 | Product Data API "Validate" | REST `POST amazon/validate` | amazon-settings.js:218 |
| SA3 | Live tracking-ID format check (regex `^[a-zA-Z0-9-_.]+-\d{2,3}$`) | JS; the same check runs on the server | amazon-settings.js; SettingsService.php:444 |
| SA4 | Whitelist as removable tags; disabled while Allow Multiple Tracking IDs is off | JS | amazon-settings.js |
| SA5 | Enable Amazon Auto-Monetization guard: needs a tracking ID; forces Multiple IDs on; "Enable Auto-Amazon" dialog | JS; saved by SA1. The server then starts or stops the import (AmazonImportCron) | amazon-auto-monetize.js; amazon-enable-dialog.php |
| SA6 | Dialog "Create a Backup First" (turns the switch back off and opens WordPress's backup guide in a new tab) | JS-only, external link | amazon-enable-dialog.php:12, :26 |
| SA7 | Import status card, refreshed every 15 s | REST `GET amazon-import` | amazon-import-status.js:21 |

### 2.13 Logs `affibloom-logs`

| ID | Action | How | File:line |
|---|---|---|---|
| L1 | Enable Logs switch, then Save | REST `POST settings/tabs/logs` | logs.php:40-50 |
| L2 | Read the newest log of each type: link_database, amazon, amazon_api_error, url_issue_check, duplicated_slug, sql_errors (read-only text areas; logs kept 14 days) | **Server-rendered read** `LogFiles::newest` (N8) | LogsScreen.php:39; src/Infrastructure/Logs/FileLog.php:80 |

### 2.14 DB Status `affibloom-db-status`

| ID | Action | How | File:line |
|---|---|---|---|
| DB1 | Open the page: every Affibloom custom table is created or repaired; shows "Table already exists." or the dbDelta changes or error | **Non-REST write on GET** (N2) | DbStatusScreen.php:38-44; src/Infrastructure/Schema/Table.php:44 |

### 2.15 Setup wizard `affibloom-setup`

| ID | Action | How | File:line |
|---|---|---|---|
| W1 | First visit to any Affibloom page redirects here (once). Filter `affibloom_setup_wanted` | **Non-REST**, `admin_init` (N4) | SetupRedirect.php:39-49 |
| W2 | Step bar: go back to any step already reached | JS-only | setup.js |
| W3 | Theme step: pick a theme card (`Theme::NAMES`) | JS sets `display[single][theme]` | setup.php:57, :73 |
| W4 | Customize: Save and Continue (single type's display fields plus show_price, show_disclosure, disclosure_text) | REST `POST settings/display` with `tab=setup_display` | setup.php:70-72; setup.js:136 |
| W5 | Customize live preview | REST `POST display-preview` | setup.js:77, :170 |
| W6 | Amazon step: tracking_id, auto_monetize_amazon, show_prime, show_discount_pricing | REST `POST settings/tabs/setup_amazon` (also passes through the credentials save branch) | setup.php:129; SettingsRestController.php:186 |
| W7 | Analytics step: ga_tracking_id, ga_click_tracking, ga_pageview, ga_anonymize_ip | REST `POST settings/tabs/setup_analytics` | setup.php:185 |
| W8 | Skip a step | JS-only | setup.php:120, :175, :189 |
| W9 | Go to Dashboard | REST `POST setup/done` (option `affibloom_setup`='done'), then navigate | setup.js:123 |

### 2.16 Extension pages

| ID | Action | How | File:line |
|---|---|---|---|
| X1 | View a helper plugin's page in the "import" slot (listed or unlisted) | Its closures render title, subtitle and body. Affibloom provides no actions (N12) | ExtensionScreen.php:44, :81; Api.php:712 |

### 2.17 Inside core WordPress screens

| ID | Action | How | File:line |
|---|---|---|---|
| I1 | Core Dashboard shows the broken-links notice (links to Dashboard `filter=broken-links`); not dismissible | `admin_notices`; count cached in transient `affibloom_link_issue_counts` for 1 h, cleared on post status change and delete (N7) | BrokenLinksNotice.php:45-48, :80, :131 |
| I2 | Classic editor link dialog search returns up to 20 Affibloom products | Core admin-ajax `wp-link-ajax` plus the `wp_link_query` filter (N6) | ClassicLinkSearch.php:27, :41, :51-58 |
| I3 | Post editor opened from O14 highlights the link occurrence | Script `assets/editor/select-location.js` with `{url, occurrence}` (N5) | LocationSelector.php:44-68 |
| I4 | Command palette on edit.php, post.php, post-new.php | REST `GET products?per_page=10&search=` | CommandPalette.php:45; palette.js:82 |

Editor integrations are outside this audit's scope but were seen. They call REST:
- classic-button.js: `POST editor/preview`.
- elementor.js: `POST editor/shortcode`.
- display-modal.js: searches `products`, `tables` and `groups`; creates with `POST groups`, `POST groups/{id}/products` and `POST products`.

---

## 3. Actions NOT backed by REST

These are server operations reached through a page load, a core hook or core admin-ajax, not through an Affibloom REST route. An MCP ability layer has to call the service directly, or a REST route has to be added, for each one.

| # | Action | What it does | Inputs | Side effects | Service method that does the work | Logic in the admin class? |
|---|---|---|---|---|---|---|
| N1 | Dashboard per-page choice on a GET render | Remembers the page size per user | `per_page` ∈ {10, 25, 50} (ProductService::PER_PAGE_OPTIONS; default 10, src/Application/Products/ProductService.php:69-72) | `update_user_meta(user, 'affibloom_per_page', n)` on a plain GET page view | `PerPage::choose` src/Interface/Admin/PerPage.php:30. Called from DashboardScreen::render (DashboardScreen.php:88) and also from DashboardController (Rest/DashboardController.php:231, :303) | **Yes**: PerPage sits in Interface/Admin and holds the meta write itself |
| N2 | DB Status page view | Creates or repairs every custom table | none (GET) | dbDelta schema changes on each visit | `DbStatusScreen::render` DbStatusScreen.php:38 loops `AffibloomTables::all()` and calls `Table::create()` src/Infrastructure/Schema/Table.php:44 | **Yes**: the loop and error handling are in the screen |
| N3 | `?reseteducation` on Opportunities | Brings back every closed intro box | `reseteducation` plus `_wpnonce` for `affibloom_reseteducation` | `affibloom_settings.education_hidden` = [] | `IntroBoxes::reset` src/Application/Opportunities/IntroBoxes.php:61, called at OpportunitiesScreen.php:150 | No (service). The trigger is in render. No UI produces the nonce. REST can only hide (`opportunities/intros/{box}`); the hidden `import` settings tab can set `education_hidden` (SettingsService.php:106-110) |
| N4 | Setup first-visit redirect | Sends the first SETTINGS-capable visit to the wizard once | any `affibloom*` page; filter `affibloom_setup_wanted` | Option `affibloom_setup`: pending → shown; `wp_safe_redirect` | `SetupState::take_first_visit` src/Application/Shell/SetupState.php:49 (flag in OptionSetupFlag, option `affibloom_setup`), from `SetupRedirect::maybe_open` SetupRedirect.php:39 | Partly: the guard conditions are in SetupRedirect |
| N5 | "Edit in post" link-occurrence handoff | Opens post.php and loads select-location.js to pick the exact link | `affibloom_location` (row id), `affibloom_nonce` (`affibloom_location_{row}`), `post` | None (read-only, enqueues a script) | URL built by `OpportunitiesScreen::edit_in_post_url` OpportunitiesScreen.php:87-93; checked and resolved in `LocationSelector::enqueue` src/Interface/Editor/LocationSelector.php:44 via `LinkLocationRepository::find` | Partly: the nonce URL is built in the admin screen class |
| N6 | Classic editor link-dialog product search | Adds up to 20 products (public link) to core's link search | `s` query, offset 0 only | None (read) | `ClassicLinkSearch::results` src/Interface/Admin/ClassicLinkSearch.php:51, through the product repository's `page(SearchTerm, LinkKind::All, 1, 20)` | Yes (filter callback in Interface/Admin) |
| N7 | Broken-links notice (core Dashboard and Affibloom notice board) | Shows the broken-link count | none | Writes transient `affibloom_link_issue_counts` (1 h); deletes it on `transition_post_status` and `after_delete_post` | `BrokenLinksNotice::dashboard_notice` :80, cache at :131 (counts from LinkIssueQuery) | Yes: caching is in the admin class |
| N8 | Logs page contents | Shows the newest log for each LogType | none | None (read) | `LogFiles::newest` (interface src/Application/Logs/LogFiles.php:27; FileLog.php:80), called in LogsScreen::render :39 | No |
| N9 | Uninstall card: posts still using Affibloom | Lists the first 20 posts with Affibloom content | none | None (read) | `PostsUsingAffibloom::first` (src/Application/Uninstall/PostsUsingAffibloom.php:24; impl src/Infrastructure/WordPress/IndexPostsUsingAffibloom.php:27), from SettingsScreen::render :88 | No |
| N10 | Field page Links tab | Products that use a field, paged | field id, `paged` | None (read) | `FieldsService::products_using` src/Application/Fields/FieldsService.php:123 (and `usage_of`), from FieldScreen::render :84 | No |
| N11 | Settings value refresh after a save | Re-reads the stored, cleaned values into the form | none | None (read); fetches the admin page HTML | settings-save.js:107 (`window.fetch(location.href)`) | n/a (JS) |
| N12 | Extension page render | Helper plugin's page | whatever the helper defines | whatever the helper does | `ExtensionScreen::render` ExtensionScreen.php:81; registered through `Api::add_page` src/Extension/Api.php:712 (reached through the `affibloom_ready` action) | n/a |
| N13 | Custom Link Detection choices (offered post types, custom fields, ACF fields) and the `has_acf` flag | Builds the list of values `scan_post_types` and `scan_custom_fields` may take | none | None (read) | `DetectionChoices::post_types/custom_fields/has_acf` src/Application/Settings/DetectionChoices.php:24-36 (impl WpDetectionChoices), from SettingsScreen::render :83-85. The same object validates the save (SettingsService.php:544-545) | No |

Reads that are rendered only in PHP and whose REST equivalent this audit did not confirm (cross-check them with the REST audit):
- the current settings values on each tab;
- the Amazon API card state (`SettingsScreen::api_card` SettingsScreen.php:110): state, refusal, partner_tag, version, has_credential_id, has_secret and countries;
- the Amazon import card (`AmazonImportStatusService::card/general`);
- the uninstall list (N9);
- the logs (N8);
- the field products (N10);
- the detection choices (N13);
- the DB status (N2).

---

## 4. Every setting key

### 4.1 Option `affibloom_settings`

Domain: src/Domain/Settings/Settings.php:20-94. Validation: src/Application/Settings/SettingsService.php:29-118, :523-547.

A stored value of the wrong type falls back to the default (`Settings::from_array` / `same_type`). A `bool` accepts true, 1, "1", "on", "true" or "yes"; anything else, including absent, saves as false. A non-bool key that is not posted keeps its stored value.

| Key | Tab(s) / screen | Type | Allowed values | Default |
|---|---|---|---|---|
| new_tab | General → Link Defaults ("New Window / Tab") | bool | | true |
| nofollow | General → Link Defaults ("NoFollow / NoIndex") | bool | | true |
| sponsored | General → Link Defaults | bool | | true |
| show_disclosure | General → Link Defaults ("Show Disclosure") **and** Display → "Disclosure in Single Display" **and** setup_display | bool | | true |
| allow_duplicates | General → Link Defaults ("Allow duplicate destinations") | bool | | true |
| link_cloaking | General → Link Defaults | bool | | true |
| detect_opportunities | General → Link Defaults | bool | | true |
| auto_detect_links | General → Link Defaults ("Auto-Detect Affiliate Links") | bool | | true |
| ga_tracking_id | General → Google Analytics; setup_analytics | ga_ids | string ≤ 200 characters, sanitize_text_field; "UA-…" or "G-…", comma-separated | '' |
| ga_click_tracking | General → GA; setup_analytics | bool | Forced false when ga_tracking_id is empty | false |
| ga_pageview | General → GA; setup_analytics | bool | Forced false unless click tracking is on | false |
| ga_anonymize_ip | General → GA; setup_analytics | bool | Forced false unless click tracking is on | false |
| click_tracking | General → Advanced Click Tracking ("Page and Link-Level Tracking") | bool | | true |
| link_prefix | General → Cloaked Link Prefix | slug | string ≤ 200 characters → sanitize_title | '' |
| cloak_prefix_history | none (kept by the General save) | list<string> | earlier prefixes | [] |
| smart_css | General → Smart CSS Loading | bool | | true |
| permission | General → Permissions (select; disabled unless `manage_options`) | permission | administrator, editor, author, contributor, subscriber | administrator |
| cpu_threshold | General → Performance ("CPU level") | percent | integer 1-100 | 65 |
| scan_post_types | General → Custom Link Detection | post_types | subset of `DetectionChoices::post_types()` keys; an empty list means the built-in defaults | [] |
| scan_custom_fields | General → Custom Link Detection | custom_fields | subset of `DetectionChoices::custom_fields()` keys | [] |
| disable_help_tips | General → Notifications ("Disable Help Tooltips") | bool | | false |
| delete_data_on_uninstall | General → Uninstall (admin-only to change) | bool | | false |
| enable_logs | Logs page (tab `logs`) | bool | | false |
| education_hidden | none (intro-box ×; N3; hidden `import` tab) | boxes | subset of links, domains, content | [] |
| keep_original_domains | General support view ("Keep Original URL" → Domains) | domains | one host per line; scheme stripped; must contain a dot; de-duplicated | [] |
| cron_interval | General support view ("Time interval (hours)") | cron_interval | integer 0-3 | 0 |
| manual_process_limit | General support view ("Maximum cronjobs") | process_limit | integer, clamped to 1-3 | 2 |
| process_limit | General support view ("Processes Execute Limit") | bool | | false |
| fontawesome_svg | General support view ("Font Awesome JS Render SVG") | bool | | false |
| disclosure_text | Display → behaviour ("Disclosure text"); setup_display | text | ≤ 500 characters, sanitize_text_field | "We earn a commission if you make a purchase, at no additional cost to you." |
| link_from_display_title | Display → behaviour | bool | | true |
| show_price | Display → behaviour ("Show Price"); setup_display. Also the inherited default of each type's `price` element | bool | | true |
| show_disclosure_grid | Display → "Disclosure in Grids" | bool | | false |
| show_disclosure_table | Display → "Disclosure in Tables" | bool | | true |
| keep_site_stripe_ui | Display → "Keep Site Stripe UI" | bool | | false |
| custom_css | Display → Custom CSS | css | `CustomCss::clean` | '' |
| default_thumbnail | none (hidden `import` tab only) | url | '' or a valid URL | '' |
| tracking_id | Amazon → Associates Accounts; setup_amazon; product page offer (`settings/tracking-id`) | tracking_id | '' or `^[a-zA-Z0-9-_.]+-\d{2,3}$` | '' |
| multiple_tracking_ids | Amazon ("Allow Multiple Tracking IDs") | bool | | true |
| tracking_id_whitelist | Amazon (tag list) | tracking_ids | each must match the tracking-ID rule; sorted, unique | [] |
| tracking_id_blacklist | none. Gets the IDs removed from the whitelist on an Amazon save; hidden `import` tab | tracking_ids | as above | [] |
| auto_monetize_amazon | Amazon → Auto-Monetize; setup_amazon | bool | | false |
| show_prime | Amazon → Preferences ("Show Prime Logo In Displays"); setup_amazon | bool | | true |
| show_discount_pricing | Amazon → Preferences; setup_amazon | bool | | false |
| update_pricing_daily | Amazon → Preferences | bool | | true |
| pricing_locations_only | Amazon → Preferences ("Only update products with Locations") | bool | | true |
| keep_title_when_url_replaced | Amazon → Preferences | bool | | true |
| shorten_amazon_links | Amazon → Preferences | bool | | true |
| keep_genius_formatting | Amazon → Preferences ("Keep Geni.us Formatting"); a change queues or clears a re-save job | bool | | true |
| scan_sitestripe_in_post_content | Amazon → Preferences | bool | | false |
| days_before_out_of_stock_alerts | Amazon → Preferences | days | integer 0-30 | 0 |
| default_country | Amazon → Product Data API card ("Default Tracking ID" country) | country | `Marketplace::is_country` (two-letter store codes such as us, ca, gb, de, fr, it, es, jp, in, au, br, mx, nl, se, sg, tr, ae) | us |

Settings save "tabs" (`SettingsService::FIELDS`). The REST save path is `settings/tabs/{tab}`, except Display, which has its own route.

| Tab | Visible in UI | Keys |
|---|---|---|
| general | yes | new_tab, nofollow, sponsored, show_disclosure, allow_duplicates, link_cloaking, detect_opportunities, auto_detect_links, ga_tracking_id, ga_click_tracking, ga_pageview, ga_anonymize_ip, click_tracking, link_prefix, smart_css, permission, cpu_threshold, scan_post_types, scan_custom_fields, disable_help_tips, delete_data_on_uninstall, plus keep_original_domains, cron_interval, manual_process_limit, process_limit, fontawesome_svg (only when `settings[_support]` is posted) |
| display | yes (through `settings/display`) | disclosure_text, show_price, show_disclosure, show_disclosure_grid, show_disclosure_table, link_from_display_title, keep_site_stripe_ui, custom_css |
| amazon | yes | tracking_id, multiple_tracking_ids, tracking_id_whitelist, auto_monetize_amazon, show_prime, show_discount_pricing, update_pricing_daily, pricing_locations_only, keep_title_when_url_replaced, shorten_amazon_links, keep_genius_formatting, scan_sitestripe_in_post_content, days_before_out_of_stock_alerts, default_country |
| logs | hidden (Logs page) | enable_logs |
| setup_display | hidden (wizard) | disclosure_text, show_price, show_disclosure |
| setup_amazon | hidden (wizard) | tracking_id, auto_monetize_amazon, show_prime, show_discount_pricing |
| setup_analytics | hidden (wizard) | ga_tracking_id, ga_click_tracking, ga_pageview, ga_anonymize_ip |
| import | hidden (no screen; Extension API `save_settings`) | tracking_id_blacklist, default_thumbnail, education_hidden |

### 4.2 Amazon Product Data API credentials, option `affibloom_amazon_credentials`

Saved by SA1 and W6 as `amazon_api[...]`:

| Field | Input | Notes |
|---|---|---|
| credential_id | password | A blank field keeps the stored value (shown as "kept") |
| secret | password | A blank field keeps the stored value |
| partner_tag | text | Placeholder "yourtag-20" |
| version | text | Placeholder "3.1" |

Validation and the "unverified kept/refused" outcome are in `CredentialsService::save` (SettingsRestController.php:193).

### 4.3 Option `affibloom_display`

Display model: src/Domain/Display/*. Saved by SD5, W4; reset by SD6.

Structure: `{ columns: int, single: Config, grid: Config, list: Config }`.

`columns`: Grid columns, 1-3, default 3 (DisplaySettings.php:20-21, clamped).

Each Config holds:

- **`theme`**: one of Cactus, Cutter, Flow, Geek, Lab, Llama, Money, Splash. Default Cactus (Theme.php:22-25).
- **`palette`** (Palette.php:28-58).
  - Colour keys:

    | Key | Default |
    |---|---|
    | main | #000000 |
    | title | #000000 |
    | background | #ffffff |
    | button | #22baa0 |
    | secondary_button | #22baa0 |
    | button_text | #ffffff |
    | pros | #22baa0 |
    | cons | #e06470 |

    Accepted forms: hex (3, 4, 6 or 8 digits), `rgb()`, `rgba()`, `hsl()`, `hsla()`, or a CSS name of 3-20 letters (DisplaySettingsService.php:263).
  - Text keys:

    | Key | Default |
    |---|---|
    | primary_button_text | "Buy Now" |
    | secondary_button_text | "Our Review" |
    | badge_text | "" |

    Up to 500 characters. The only markup kept is `<span class>`, used for icons.
- **`elements`**: booleans for badge, image, title, price, prime, desc, proscons, primary, secondary, timestamp. All default true. `price` inherits `show_price` until it is set explicitly (Elements.php:30-61). The save sends `elements_present=1` plus the ticked elements.
- **`density`**: `preset` is compact, balanced (default) or spacious; a changed value makes it `custom`. The save posts `preset`, `base` and `values`.

  | Value | Range (step) | compact | balanced | spacious |
  |---|---|---|---|---|
  | gap | 0-48 (2) | 12 | 20 | 32 |
  | padding | 0-48 (2) | 8 | 16 | 26 |
  | spaceBetween | 0-28 (1) | 4 | 10 | 16 |
  | titleSize | 11-40 (1) | 24 | 26 | 30 |
  | descSize | 10-22 (1) | 16 | 16 | 17 |
  | priceSize | 10-26 (1) | 14 | 16 | 19 |
  | buttonSize | 10-22 (1) | 15 | 15 | 15 |
  | imageHeight | 48-280 (4) | 140 | 280 | 320 |
  | titleLines | 1, 2, 3 or 0 (0 = no limit) | 0 | 0 | 0 |
  | descLines | 1, 2, 3 or 0 (0 = no limit) | 0 | 0 | 0 |

  Source: Density.php:25-131.
- **`layout`** (Layout.php:33-73):
  - `desktop` keys and allowed values:

    | Key | Allowed values |
    |---|---|
    | orientation | stacked, side-by-side |
    | imagePosition | left, right, top, bottom (coerced to suit the orientation) |
    | align | left, center, right |
    | buttonAlign | spread, left, center, right |
    | ctaWidth | hug, full |
    | mobileOverflow | stack, swipe |
    | imageFit | contain, cover |

  - Defaults:

    | Key | Single / List | Grid |
    |---|---|---|
    | orientation | side-by-side | stacked |
    | imagePosition | right | top |
    | align | left | center |
    | buttonAlign | spread | spread |
    | ctaWidth | hug | hug |
    | mobileOverflow | stack | stack |
    | imageFit | contain | contain |

  - `phone` holds overrides for orientation, imagePosition, align, buttonAlign, ctaWidth and imageFit. It is sent with `phone_present=1`.

Display tab form fields:
- `type`, `panel` (UI state);
- `display[<type>][theme|palette[...]|elements_present|elements[...]|density[preset|base|values[...]]|layout[desktop[...]|phone_present|phone[...]]|columns]`;
- `settings[<display keys>]`.

### 4.4 Other stores the admin UI reads or writes

Options:

| Option | Written by |
|---|---|
| `affibloom_icons` | SD7, SD8, B18 |
| `affibloom_fields` | FD1-FD3, P17, B7 |
| `affibloom_tour_done` ('1') | D22 |
| `affibloom_setup` ('' → pending → shown → done) | N4, W9 |
| `affibloom_sitestripe_notice` ('0' = dismissed) | S21 |
| `affibloom_bulk_add` | S6 |
| `affibloom_amazon_bulk_sync` | S17 |
| `affibloom_link_index_state` | SG7 |

User meta:

| Meta key | Written by |
|---|---|
| `affibloom_per_page` | D8, N1 |
| `affibloom_saved_views` | D10, D11 |
| `affibloom_bulk_sync_dismissed` | S18 |
| `affibloom_amazon_import_dismissed` | S20 |

Transient: `affibloom_link_issue_counts` (N7).

Browser localStorage (UI-only):
- the Dashboard filter panel state;
- the Tables page per table;
- the jobs answer cache;
- `CRON_AT`.

The full list of stores is in `DataInventory` (src/Domain/Lifecycle/DataInventory.php:21-70).

---

## 5. Notices and banners, and how each is dismissed

The NoticeBoard order is set in Plugin.php:1030-1040. Notices render through partials/notices.php and shell-notice.php.

| Notice | Source | Who sees it | Dismissal |
|---|---|---|---|
| update_available | `UpdateAvailableNotice` (src/Application/Shell/UpdateAvailableNotice.php:18) | Affibloom pages | Not dismissible; links to the update URL |
| upgrade_failed | `UpgradeHooks:83` | Affibloom pages, and core `admin_notices` | Not dismissible; the upgrade is retried on the next admin page |
| amazon_bulk_sync banner | `AmazonNotices` (`BulkSyncService::banner`, per user) | Affibloom pages | × → `POST amazon/bulk-sync/dismiss`, per user until the pending set changes (S18). The Sync button runs S17 |
| amazon_import | `AmazonImportNotice` | Affibloom pages. On the Dashboard, a first-day explanation stays once idle | × → `POST amazon-import/dismiss`, per user (S20); fades out at completion |
| sitestripe | `SiteStripeNotice` | SETTINGS users while `auto_monetize_amazon` is off | × → `POST notices/sitestripe/dismiss` → option `affibloom_sitestripe_notice`='0', site-wide (S21) |
| link_index_building | `LinkIndexBuildingNotice` | Affibloom pages while the index builds | Not dismissible; links to General → Link Index |
| broken_links | `BrokenLinksNotice` | Affibloom pages and the core Dashboard (`admin_notices`, screen `dashboard`) | Not dismissible; goes away when the count is 0; links to Dashboard `filter=broken-links` |
| Product issue bars (broken, out of stock and others) | product page, `partials/issue-notice.php` | Product page | × → `POST products/{id}/alerts/dismiss`, hidden for 7 days (P8) |
| Tracking-ID offer | `partials/tracking-id-notice.php` | Product page (shown by the product screen; exact condition not traced) | Yes → `POST settings/tracking-id` (P6); No → JS hide, back next visit (P7) |
| Opportunities intro boxes (links, domains, content) | `partials/opportunity-intro.php` | Opportunities (hidden when `disable_help_tips` is on) | × → `POST opportunities/intros/{box}`, for good (O12); restored only by `?reseteducation` (N3) |
| Onboarding tour | partials/tour.php | Dashboard until done | Done or Skip → `POST tour/done` (D22) |
| Flash toasts (`?affibloom_notice=`): saved, partly-saved, reset, icon-added, icon-removed, icon-refused, icon-kept, tracking-saved, tracking-refused, product-saved, repointed, deleted, group-saved, group-deleted, field-saved, field-deleted, amazon-unverified-kept, amazon-unverified-refused | src/Interface/Admin/Notice.php | All screens | Auto toast; JS strips the parameter so a reload does not repeat it |
| Any notice from another plugin | none | Affibloom pages | Removed by `ForeignNotices` (ForeignNotices.php:33) |

---

## 6. UI-only features (no server operation)

- S1: header navigation.
- S12: removing a notice that has no `dismiss_path`.
- S14: flash-toast parameter cleanup.
- S15, P21: the unsaved-changes guards.
- S22: help tooltips.
- D3: the reset part; the list reload is REST.
- D4: filter panel state (localStorage).
- D12: selection.
- D16: the media modal; saved by D15.
- D18: copy shortcode.
- D21: tour steps.
- P3: image Apply validation.
- P4: media pick, saved by P1.
- P7: tracking-ID "No".
- P11, P12: button and feature editing until Save.
- P13: share kit copies.
- P22: framed body class.
- P24: expand location groups.
- P29: variant search.
- P31: copy variant URL.
- T2: tables page memory (localStorage).
- B3: copy table shortcode.
- B21: reload.
- B22: inspector selection and links.
- GR8: select all / clear.
- GR9: copy group shortcode.
- SG3: Only New Links.
- SG4: GA rules (the server repeats them).
- SG5: Pageview modal.
- SG6: prefix slug preview.
- SG11: help-tips body class.
- SD2: rail panels.
- SD3: device toggle.
- SD9, SD10, SD11: these only change form fields; SD5 saves them.
- SA3, SA4, SA5: tracking-ID check, whitelist tags, auto-monetize guard (the server repeats the checks).
- SA6: external backup guide.
- W2: step navigation.
- W3: theme pick; saved by W4.
- W8: Skip.
- The Ctrl+Shift+L shortcut: opening the palette is UI; the search is REST.

---

## 7. Notes for the Abilities and MCP design

1. Because there is no admin-post or ajax layer, close to everything can map one-to-one onto the services behind the existing REST controllers. The gaps are N1-N13.
2. The table builder's write routes need `revision`. An MCP client has to read the table first and handle conflicts.
3. Bulk add (S6) and the Amazon bulk sync (S17) are background jobs with status polling. The same is true of the link-index rebuild (SG7). Abilities need start and status pairs for each.
4. `jobs/run-due` (S3) is a browser-driven cron trigger. It is an operational ability, not a user-facing feature.
5. The hidden `import` settings tab (`tracking_id_blacklist`, `default_thumbnail`, `education_hidden`) has no screen but is saveable. The extension API saves it, and `settings/tabs/{tab}` accepts any tab in `FIELDS`.
6. Three settings belong to two screens. `show_disclosure` is both a General link default and the Display "Disclosure in Single Display" switch. `show_price` is both a Display default and the inherited element flag. `disclosure_text` is both a Display field and a setup_display field.
7. Display reset (SD6) resets **all three types** and the display tab's keys in `affibloom_settings`, although the form posts one `type`.
8. The `permission` and `delete_data_on_uninstall` keys are silently kept unless the caller has `manage_options`, even when PermissionCaps has granted SETTINGS.
