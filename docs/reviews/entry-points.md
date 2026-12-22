# Entry points (Task 37A inventory)

Generated 2026-11-22 from the running Local site, not from the analyses: the REST server's route table
(`tests/E2E/fixtures/entry-points.php`, which `tests/E2E/security.spec.ts` reads on every run), a grep of `src/` and
`affibloom.php` for hooks, and `wp cron event list`. The verdicts are in [`security.md`](security.md). When a route is
added or removed, `security.spec.ts`'s first test fails until this file and its count are updated.

**Capabilities** (`Interface\Admin\Capabilities`): `PRODUCTS` and `SETTINGS` are `manage_options` (administrators;
TL6 makes them the Permissions setting); `edit_posts` is `INSERT_BOXES`, anyone who writes posts, to place displays
(F4 D8). Every route with a capability also needs WordPress's REST nonce (cookie authentication).

## REST routes: `/wp-json/affibloom/v1` (103 route and method pairs)

The index `/affibloom/v1` itself is WordPress's, public, and lists the routes. A method listed by two handlers of one
route is answered by the first (WordPress's rule), so it appears once.

| Method | Route | Who may call |
|---|---|---|
| `POST` | `/products/(?P<id>\d+)/preview` | PRODUCTS |
| `POST` | `/clicks` | anyone (public) |
| `GET` | `/locations/(?P<id>\d+)/preview` | PRODUCTS |
| `POST` | `/display-preview` | SETTINGS |
| `POST` | `/editor/preview` | edit_posts |
| `GET` | `/editor/schema` | edit_posts, and edit_post on the post when given |
| `POST` | `/editor/shortcode` | edit_posts |
| `POST` | `/editor/schema/rating` | PRODUCTS |
| `POST` | `/amazon/validate` | SETTINGS |
| `POST` | `/products/(?P<id>\d+)/amazon/refresh` | PRODUCTS |
| `GET` | `/amazon/bulk-sync` | PRODUCTS |
| `POST` | `/amazon/bulk-sync` | PRODUCTS |
| `POST` | `/notices/sitestripe/dismiss` | SETTINGS |
| `GET` | `/amazon/search` | PRODUCTS |
| `POST` | `/amazon/bulk-sync/dismiss` | PRODUCTS |
| `POST` | `/settings/link-defaults/apply` | SETTINGS |
| `POST` | `/settings/tabs/(?P<tab>[a-z_]+)` | SETTINGS |
| `POST` | `/settings/display` | SETTINGS |
| `POST` | `/settings/display/reset` | SETTINGS |
| `POST` | `/settings/tracking-id` | SETTINGS |
| `GET` | `/products` | edit_posts |
| `POST` | `/products` | PRODUCTS |
| `DELETE` | `/products` | PRODUCTS |
| `POST` | `/products/(?P<id>\d+)` | PRODUCTS |
| `PUT` | `/products/(?P<id>\d+)` | PRODUCTS |
| `PATCH` | `/products/(?P<id>\d+)` | PRODUCTS |
| `DELETE` | `/products/(?P<id>\d+)` | PRODUCTS |
| `POST` | `/products/(?P<id>\d+)/repoint` | PRODUCTS |
| `POST` | `/products/bulk` | PRODUCTS |
| `GET` | `/products/bulk` | PRODUCTS |
| `POST` | `/products/(?P<id>\d+)/variants` | PRODUCTS |
| `PUT` | `/products/(?P<id>\d+)/variants` | PRODUCTS |
| `PATCH` | `/products/(?P<id>\d+)/variants` | PRODUCTS |
| `GET` | `/opportunities/links` | PRODUCTS |
| `GET` | `/opportunities/domains` | PRODUCTS |
| `GET` | `/opportunities/domains/(?P<domain>[a-z0-9.-]+)/links` | PRODUCTS |
| `GET` | `/opportunities/content` | PRODUCTS |
| `GET` | `/opportunities/posts/(?P<post>\d+)/links` | PRODUCTS |
| `POST` | `/opportunities/locations/(?P<row>\d+)/dismiss` | PRODUCTS, and edit_post on the host post |
| `DELETE` | `/opportunities/locations/(?P<row>\d+)/dismiss` | PRODUCTS, and edit_post on the host post |
| `POST` | `/opportunities/locations/(?P<row>\d+)/assignment` | PRODUCTS, and edit_post on the host post |
| `PUT` | `/opportunities/locations/(?P<row>\d+)/assignment` | PRODUCTS, and edit_post on the host post |
| `PATCH` | `/opportunities/locations/(?P<row>\d+)/assignment` | PRODUCTS, and edit_post on the host post |
| `DELETE` | `/opportunities/locations/(?P<row>\d+)/assignment` | PRODUCTS, and edit_post on the host post |
| `POST` | `/opportunities/intros/(?P<box>[a-z]+)` | PRODUCTS |
| `GET` | `/amazon-import` | PRODUCTS |
| `POST` | `/amazon-import/dismiss` | PRODUCTS |
| `GET` | `/tables/(?P<id>\d+)/preview` | PRODUCTS |
| `POST` | `/tables/(?P<id>\d+)/clone` | PRODUCTS |
| `GET` | `/tables/(?P<id>\d+)/locations` | PRODUCTS |
| `PUT` | `/tables/(?P<id>\d+)/order` | PRODUCTS |
| `POST` | `/tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields/(?P<field>\d+)/move` | PRODUCTS |
| `POST` | `/tables/(?P<id>\d+)/groups` | PRODUCTS |
| `DELETE` | `/tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)` | PRODUCTS |
| `POST` | `/tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields` | PRODUCTS |
| `DELETE` | `/tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields/(?P<field>\d+)` | PRODUCTS |
| `PUT` | `/tables/(?P<id>\d+)/values/(?P<product>\d+)/(?P<field>\d+)` | PRODUCTS |
| `POST` | `/tables/(?P<id>\d+)/products` | PRODUCTS |
| `PATCH` | `/tables/(?P<id>\d+)/products/(?P<product>\d+)` | PRODUCTS |
| `DELETE` | `/tables/(?P<id>\d+)/products/(?P<product>\d+)` | PRODUCTS |
| `PATCH` | `/tables/(?P<id>\d+)` | PRODUCTS |
| `DELETE` | `/tables/(?P<id>\d+)` | PRODUCTS |
| `POST` | `/tables` | PRODUCTS |
| `GET` | `/tables` | PRODUCTS or edit_posts |
| `GET` | `/opportunities/content/export` | PRODUCTS |
| `GET` | `/products/(?P<id>\d+)/locations` | PRODUCTS |
| `GET` | `/dashboard/products` | PRODUCTS |
| `POST` | `/dashboard/views` | PRODUCTS |
| `DELETE` | `/dashboard/views/(?P<id>[A-Za-z0-9_-]{1,64})` | PRODUCTS |
| `GET` | `/dashboard/export` | PRODUCTS |
| `GET` | `/products/export` | PRODUCTS (Task 38) |
| `POST` | `/setup/done` | SETTINGS (Task ON7) |
| `POST` | `/tour/done` | PRODUCTS (Task ON8) |
| `POST` | `/notices/broken-links/dismiss` | PRODUCTS |
| `POST` | `/icons` | SETTINGS |
| `DELETE` | `/icons/(?P<class>[a-z0-9_-]+)` | SETTINGS |
| `POST` | `/fields/(?P<id>\d+)` | PRODUCTS |
| `PUT` | `/fields/(?P<id>\d+)` | PRODUCTS |
| `PATCH` | `/fields/(?P<id>\d+)` | PRODUCTS |
| `DELETE` | `/fields/(?P<id>\d+)` | PRODUCTS |
| `GET` | `/fields/list` | PRODUCTS |
| `GET` | `/fields` | PRODUCTS |
| `POST` | `/fields` | PRODUCTS |
| `GET` | `/groups` | edit_posts |
| `POST` | `/groups` | PRODUCTS |
| `POST` | `/groups/(?P<id>\d+)` | PRODUCTS |
| `PUT` | `/groups/(?P<id>\d+)` | PRODUCTS |
| `PATCH` | `/groups/(?P<id>\d+)` | PRODUCTS |
| `DELETE` | `/groups/(?P<id>\d+)` | PRODUCTS |
| `POST` | `/groups/(?P<id>\d+)/products` | PRODUCTS |
| `DELETE` | `/groups/(?P<id>\d+)/products` | PRODUCTS |
| `POST` | `/groups/(?P<id>\d+)/order` | PRODUCTS |
| `PUT` | `/groups/(?P<id>\d+)/order` | PRODUCTS |
| `PATCH` | `/groups/(?P<id>\d+)/order` | PRODUCTS |
| `POST` | `/products/groups` | PRODUCTS |
| `GET` | `/link-index` | SETTINGS |
| `POST` | `/link-index/rebuild` | SETTINGS |
| `GET` | `/jobs` | PRODUCTS |
| `POST` | `/jobs/run-due` | PRODUCTS |
| `POST` | `/products/(?P<id>\d+)/fields` | PRODUCTS |
| `PUT` | `/products/(?P<id>\d+)/fields` | PRODUCTS |
| `PATCH` | `/products/(?P<id>\d+)/fields` | PRODUCTS |
| `DELETE` | `/products/(?P<id>\d+)/fields/(?P<field>\d+)` | PRODUCTS |
| `POST` | `/products/(?P<id>\d+)/alerts/dismiss` | PRODUCTS and edit_post on the product |
## admin-post.php and admin-ajax.php

| Hook | Whose | Who may call |
|---|---|---|
| `wp_ajax_add-affibloom_group` | WordPress core (added for every taxonomy; Affibloom's screens never call it) | the taxonomy's `edit_terms`, `manage_options` (`GroupTaxonomy`), and core's nonce |

Affibloom has **no `admin_post_*` and no `wp_ajax_*` handler of its own**: every save goes over REST (deviation 143).
The plan's list named `affibloom_save_settings`, `affibloom_tracking_id`, `affibloom_add_icon`, `affibloom_remove_icon`
and `affibloom_export`; they are `POST /settings/tabs/{tab}`, `POST /settings/tracking-id`, `POST /icons`,
`DELETE /icons/{class}` and `GET /dashboard/export` above. Task 38 adds the product export.

## Admin screens (all `manage_options`, through `add_menu_page` / `add_submenu_page`)

`affibloom` (Dashboard), `affibloom-opportunities` (Links, Domains, Content tabs), `affibloom-tables`,
`affibloom-groups`, `affibloom-fields`, `affibloom-settings` (General, Display, Amazon tabs), and the hidden detail
pages `affibloom-product`, `affibloom-group`, `affibloom-field`, `affibloom-table` (each with a `guard()` for a missing
ID), `affibloom-logs`, `affibloom-db-status` and `affibloom-setup` (Settings capability, Tasks TL3, TL4, ON6).

## Public entry points (readers, no sign-in)

| Entry point | Code | Writes |
|---|---|---|
| `POST /affibloom/v1/clicks` | `Rest\ClicksController`, `Application\Clicks\ClickTracker` | one count row per valid click |
| The cloaked link (`template_redirect`, priority 5) | `Front\CloakedLinkRedirect` | nothing (fires `affibloom_before_link_redirect`) |
| The `[affibloom]` shortcode (`init`) | `Front\AffibloomShortcode` | nothing |
| The block `affibloom/product-box` (server render) | `Block\ProductBoxBlock` | nothing |
| `the_content` 20: link attributes and cloaked addresses | `Front\LinkAttributesFilter` (also `widget_text`, `widget_block_content`, `tablepress_table_output`) | nothing |
| `the_content` 21: SiteStripe images and iframes | `Front\DisplayRenderFilter` | nothing |
| `the_content` 999: the click script, where a box is drawn | `Front\ClickScript` | nothing |
| The Elementor widget "Affibloom" (only with Elementor active) | `Editor\ElementorDisplayWidget` | nothing |
| `redirect_canonical`, Rank Math's redirect guard | `Front\CloakedLinkRedirect` | nothing |

There is no `[lasso]` shortcode in Affibloom (deviation 146; the migrator converts boxes, Phase M).

## Cron hooks (`CronRegistry`, from each cron module's `HOOKS`)

| Hook | Kind | Started by |
|---|---|---|
| `affibloom_daily` | daily | `LinkCheckCron::schedule_daily` (on `init` when missing) |
| `affibloom_link_check_batch` | single, chained | the daily pass, `POST /jobs/run-due` |
| `affibloom_link_check_product` | single | a product's save, and its recheck an hour later (`CONFIRM_AFTER`) |
| `affibloom_amazon_refresh` | hourly | `AmazonRefreshCron::schedule` |
| `affibloom_amazon_refresh_pass` | single, chained | the hourly event |
| `affibloom_amazon_bulk_sync` | single, chained | `POST /amazon/bulk-sync` |
| `affibloom_amazon_import` | every 5 min while there is work | `AmazonImportSchedule` (Auto-Monetization) |
| `affibloom_genius_cleanup` | single | `GeniusCleanupService` (C1P, the Geniuslink clean-up run) |
| `affibloom_link_index_start`, `affibloom_link_index_batch` | single, chained | activation (the first rebuild), `POST /link-index/rebuild` |
| `affibloom_link_index_daily` | daily | `LinkIndexCron::schedule_daily` |
| `affibloom_bulk_add` | single, chained | `POST /products/bulk` |
| `affibloom_auto_detect`, `affibloom_auto_detect_daily` | single / daily | a post's save, `AutoDetectCron::schedule_daily` |

Present on Local today (`wp cron event list`): `affibloom_daily`, `affibloom_amazon_refresh`,
`affibloom_link_index_daily`, `affibloom_auto_detect_daily`; the chained events exist only while they have work.
`affibloom_import_batch` from the plan's list does not exist (no imports, deviation 146).

## WP-CLI (only from a shell on the server)

`wp affibloom amazon get`, `wp affibloom check-links`, `wp affibloom links`, `wp affibloom upgrade`.

## Abilities (WordPress Abilities API)

Registered on `wp_abilities_api_init` by `Interface\Abilities\AbilitiesModule` from the catalog
(`Interface\Abilities\Catalog`). WordPress serves each one under `/wp-json/wp-abilities/v1/abilities/<name>` (its
schemas) and `…/<name>/run` (a readonly ability answers GET), and through WP-CLI 3.0's `wp ability`. Any MCP
connector that supports the Abilities API lists every ability as a plain tool; Affibloom ships no MCP server and has no
agent switch. Every call needs a signed-in user with the ability's capability (signed out: 401; without it: WordPress's
permission error). Every call that reaches Affibloom, refused or not, is a line in the AI Agents log (core's own invalid-input refusals
never reach it). Checked on Local 2026-12-18 through REST
and WP-CLI 3.0.1 (Phase A, Task AG4).

The catalog has 106 abilities: 39 reads (readonly) and 67 writes (Task AG56 lists the writes; generated from the
catalog). "write" means not readonly. The Amazon abilities that ask Amazon (`search-amazon`, `lookup-amazon-item`) are
writes because they spend Amazon quota. Confirm is the agent's own flag, not proof of human approval: an ability that cannot be undone tells the agent that the user's request is not agreement (it must name what will change, with its ID where it has one, say so and wait for the answer), and only `trash-products` and `import-product` (it only adds a product) are reversible, where a clear request is enough. Confirm: `always` refuses without `confirm: true` (a 400
`affibloom_confirm_required`); `when` refuses only when the call would remove or change something stored; a `dry_run`
is never counted and writes nothing. SETTINGS and PRODUCTS follow the Settings, Permissions setting (administrators by
default); INSERT_BOXES is `edit_posts`; the `manage_options` rows never open for anyone else.

| Ability | Who may call | Annotations | Confirm |
|---|---|---|---|
| `affibloom/get-system-status` | SETTINGS | readonly, idempotent | none |
| `affibloom/get-amazon-status` | PRODUCTS | readonly, idempotent | none |
| `affibloom/preview-location` | PRODUCTS | readonly, idempotent | none |
| `affibloom/list-opportunities` | PRODUCTS | readonly, idempotent | none |
| `affibloom/list-posts-using-affibloom` | PRODUCTS | readonly, idempotent | none |
| `affibloom/parse-shortcode` | INSERT_BOXES | readonly, idempotent | none |
| `affibloom/build-shortcode` | INSERT_BOXES | readonly, idempotent | none |
| `affibloom/shortcode-reference` | INSERT_BOXES | readonly, idempotent | none |
| `affibloom/render-display` | INSERT_BOXES (and `edit_post` on `post_id`, when given) | readonly, idempotent | none |
| `affibloom/get-schema-preview` | INSERT_BOXES (and `edit_post` on `post`, when given) | readonly, idempotent | none |
| `affibloom/list-fields` | PRODUCTS | readonly, idempotent | none |
| `affibloom/get-field` | PRODUCTS | readonly, idempotent | none |
| `affibloom/list-groups` | INSERT_BOXES | readonly, idempotent | none |
| `affibloom/get-group` | PRODUCTS | readonly, idempotent | none |
| `affibloom/guide` | INSERT_BOXES | readonly, idempotent | none |
| `affibloom/detect-affiliate-network` | PRODUCTS | readonly, idempotent | none |
| `affibloom/resolve-cloaked-link` | PRODUCTS | readonly, idempotent | none |
| `affibloom/inspect-post-links` | PRODUCTS (and `edit_post` on `post`, else 403) | readonly, idempotent | none |
| `affibloom/list-products` | PRODUCTS | readonly, idempotent | none |
| `affibloom/get-product` | PRODUCTS | readonly, idempotent | none |
| `affibloom/list-product-locations` | PRODUCTS | readonly, idempotent | none |
| `affibloom/get-bulk-add-status` | PRODUCTS | readonly, idempotent | none |
| `affibloom/preview-product` | PRODUCTS | readonly, idempotent | none |
| `affibloom/get-dashboard-summary` | PRODUCTS | readonly, idempotent | none |
| `affibloom/get-click-report` | PRODUCTS | readonly, idempotent | none |
| `affibloom/list-saved-views` | PRODUCTS | readonly, idempotent | none |
| `affibloom/list-jobs` | PRODUCTS | readonly, idempotent | none |
| `affibloom/list-link-issues` | PRODUCTS | readonly, idempotent | none |
| `affibloom/export-data` | PRODUCTS | readonly, idempotent | none |
| `affibloom/get-settings` | SETTINGS | readonly, idempotent | none |
| `affibloom/get-display-settings` | SETTINGS | readonly, idempotent | none |
| `affibloom/preview-display` | SETTINGS | readonly, idempotent | none |
| `affibloom/list-icons` | SETTINGS | readonly, idempotent | none |
| `affibloom/get-link-index-status` | SETTINGS | readonly, idempotent | none |
| `affibloom/get-logs` | SETTINGS | readonly, idempotent | none |
| `affibloom/list-tables` | PRODUCTS or INSERT_BOXES | readonly, idempotent | none |
| `affibloom/get-table` | PRODUCTS | readonly, idempotent | none |
| `affibloom/list-table-locations` | PRODUCTS | readonly, idempotent | none |
| `affibloom/preview-table` | PRODUCTS | readonly, idempotent | none |
| `affibloom/search-amazon` | PRODUCTS | write, open-world | none |
| `affibloom/lookup-amazon-item` | PRODUCTS (`raw: true` also SETTINGS) | write, open-world | none |
| `affibloom/refresh-product-amazon` | PRODUCTS | write, open-world | none |
| `affibloom/start-amazon-bulk-sync` | PRODUCTS | write, open-world | none; `dry_run` previews |
| `affibloom/validate-amazon-credentials` | SETTINGS | write, destructive, open-world | when it would remove or change something (`confirm: true`) |
| `affibloom/set-default-tracking-id` | SETTINGS | write, idempotent | none |
| `affibloom/set-opportunity-dismissed` | PRODUCTS (and `edit_post` on the post the link is in) | write, idempotent | none |
| `affibloom/assign-opportunity-product` | PRODUCTS (and `edit_post` on the post the link is in) | write, idempotent | none |
| `affibloom/create-products-from-detected-links` | PRODUCTS | write, open-world | none |
| `affibloom/create-field` | PRODUCTS | write | none |
| `affibloom/update-field` | PRODUCTS | write, idempotent | none |
| `affibloom/delete-field` | PRODUCTS | write, destructive | always (`confirm: true`) |
| `affibloom/create-group` | PRODUCTS | write | none |
| `affibloom/update-group` | PRODUCTS | write, idempotent | none |
| `affibloom/delete-group` | PRODUCTS | write, destructive | always (`confirm: true`) |
| `affibloom/add-group-products` | PRODUCTS | write | none |
| `affibloom/remove-group-products` | PRODUCTS | write, idempotent | none |
| `affibloom/set-group-products` | PRODUCTS | write, destructive, idempotent | when it would remove or change something (`confirm: true`) |
| `affibloom/add-products-to-groups` | PRODUCTS | write | none |
| `affibloom/add-icon` | SETTINGS (and `read_post` on `attachment_id`) | write | none |
| `affibloom/remove-icon` | SETTINGS | write, destructive | always (`confirm: true`) |
| `affibloom/check-product-link` | PRODUCTS | write, open-world | none |
| `affibloom/run-due-jobs` | PRODUCTS | write, open-world | none |
| `affibloom/import-product` | `manage_options` (administrators only) | write, destructive | always (`confirm: true`) |
| `affibloom/migrate-product-meta` | `manage_options` (administrators only) | write, destructive | always (`confirm: true`) |
| `affibloom/import-amazon-data` | `manage_options` (administrators only) | write, destructive, idempotent | always (`confirm: true`) |
| `affibloom/import-link-issue` | `manage_options` (administrators only) | write, destructive, idempotent | always (`confirm: true`) |
| `affibloom/import-clicks` | `manage_options` (administrators only) | write, destructive, idempotent | always (`confirm: true`) |
| `affibloom/set-original-link` | `manage_options` (administrators only) | write, destructive, idempotent | always (`confirm: true`) |
| `affibloom/manage-ai-text` | `manage_options` (administrators only) | write, destructive, idempotent | always (`confirm: true`) |
| `affibloom/put-table` | `manage_options` (administrators only) | write, destructive | always (`confirm: true`) |
| `affibloom/dismiss-notice` | PRODUCTS for `amazon_bulk_sync`, `amazon_import`, `intro_links`, `intro_domains`, `intro_content`, `dashboard_tour`; SETTINGS for `sitestripe`, `setup_wizard` | write, idempotent | none |
| `affibloom/update-product` | PRODUCTS | write, idempotent, open-world | none; `dry_run` previews |
| `affibloom/create-products` | PRODUCTS | write, open-world | none |
| `affibloom/start-bulk-add` | PRODUCTS | write, open-world | none; `dry_run` previews |
| `affibloom/trash-products` | PRODUCTS | write, destructive | always (`confirm: true`) |
| `affibloom/restore-products` | PRODUCTS | write, idempotent | none |
| `affibloom/delete-product` | PRODUCTS | write, destructive | always (`confirm: true`) |
| `affibloom/repoint-product` | PRODUCTS | write, destructive | always (`confirm: true`) |
| `affibloom/set-product-variants` | PRODUCTS | write, destructive, idempotent | when it would remove or change something (`confirm: true`) |
| `affibloom/set-product-fields` | PRODUCTS | write, destructive, idempotent | when it would remove or change something (`confirm: true`) |
| `affibloom/dismiss-product-alert` | PRODUCTS (and `edit_post` on the product, `id`) | write, idempotent | none |
| `affibloom/save-view` | PRODUCTS | write | none |
| `affibloom/delete-view` | PRODUCTS | write, destructive | always (`confirm: true`) |
| `affibloom/update-settings` | SETTINGS | write, idempotent, open-world | when it would remove or change something (`confirm: true`) |
| `affibloom/update-display-settings` | SETTINGS | write, idempotent | none |
| `affibloom/reset-display-settings` | SETTINGS | write, destructive, idempotent | always (`confirm: true`) |
| `affibloom/apply-link-default-to-all` | SETTINGS | write, destructive, idempotent | always (`confirm: true`); `dry_run` previews |
| `affibloom/rebuild-link-index` | SETTINGS (and `edit_post` on `post_id` when `scope` is `post`) | write | none; `dry_run` previews |
| `affibloom/run-background-task` | SETTINGS | write, open-world | none |
| `affibloom/run-cleanup-task` | SETTINGS | write, destructive, idempotent | always (`confirm: true`); `dry_run` previews |
| `affibloom/repair-database` | SETTINGS | write, idempotent | none |
| `affibloom/run-upgrade` | `manage_options` (administrators only) | write | none |
| `affibloom/create-table` | PRODUCTS | write | none |
| `affibloom/update-table` | PRODUCTS | write, idempotent | none |
| `affibloom/clone-table` | PRODUCTS | write | none |
| `affibloom/delete-table` | PRODUCTS | write, destructive | always (`confirm: true`) |
| `affibloom/add-table-products` | PRODUCTS | write | none |
| `affibloom/remove-table-product` | PRODUCTS | write, destructive | always (`confirm: true`) |
| `affibloom/set-table-product-badge` | PRODUCTS | write, idempotent | none |
| `affibloom/add-table-row` | PRODUCTS | write | none |
| `affibloom/remove-table-row` | PRODUCTS | write, destructive | always (`confirm: true`) |
| `affibloom/add-table-row-field` | PRODUCTS | write | none |
| `affibloom/remove-table-row-field` | PRODUCTS | write | none |
| `affibloom/move-table-field` | PRODUCTS | write | none |
| `affibloom/reorder-table` | PRODUCTS | write, idempotent | none |
| `affibloom/set-table-cell` | PRODUCTS | write, idempotent | none |

## Hooks on every request (`init`, `admin_init`)

`init`: the post types, the group taxonomy, the block, the shortcode, the text domain, and the four "schedule if
missing" calls above (they add an event, no work). `admin_init` (WordPress also runs it for a visitor's
`admin-ajax.php` and `admin-post.php`): `UpgradeHooks::upgrade` (skips AJAX and cron; runs a pending schema upgrade
once, under a lock) and `LinkIndexCron::catch_up` (since finding S4: only for a user with `PRODUCTS`).
