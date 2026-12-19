# Affibloom × MCP: full audit, design and implementation plan

Status: **approved by Rupash on 2026-12-18; revised the same day to be connector-neutral (section 0, which wins wherever the rest of this document differs).** Parts 1 and 2 (the foundation and the 39 reads) are built; part 3 (cleanup and the 67 writes) is planned in `docs/plans/phase-a-ai-agents.md` and waits for Rupash's approval.
Date: 2026-12-18. Plugin audited: Affibloom **1.0.13** (the copy on the Local site `plugin-dev`, the same code as `affibloom-1.0.13.zip`).
Detailed audit reports (every route, action, method and setting, with file:line): `audit/` next to this file.

| File | What it holds |
|---|---|
| `audit/rest.md` | The 74 REST routes and 90 method-endpoints, each with args, returns, permission, side effects, the service it calls, and logic that sits in the controller |
| `audit/admin.md` | The 16 admin screens and 189 user actions, the 13 actions not backed by REST, every setting key, every notice, the UI-only features |
| `audit/runtime.md` | WP-CLI, cron, the front-end runtime, shortcodes (62 attributes), the block (42 attributes), editor integrations, hooks, lifecycle, the Extension API, the data model |
| `audit/services.md` | The 334 public service methods and who calls them, how services are wired, the data model and its enums, error conventions |
| `audit/mcp-research.md` | The Abilities API (WP 7.1/7.2), MCP Adapter 0.7.4, client setup for Claude Code, Codex, Antigravity and OpenCode, handling many tools, security |

---

## 0. Revision: connector-neutral abilities, no Affibloom MCP servers (2026-12-18)

**Decision (Rupash, 2026-12-18):** Affibloom ships **WordPress abilities only**. It does not set up, run or configure any MCP server. Any MCP connector that supports the WordPress Abilities API can then reach all of Affibloom. Examples include Easy MCP AI, the official MCP Adapter, and the WordPress connectors already on Rupash's sites. **Goal:** everything Affibloom can do is doable through any such connector, not just one.

**Why this works.** Both connectors were read in their source on plugin-dev (Easy MCP AI 2.7.1, MCP Adapter 0.7.4) and Easy MCP was run against the 39 read abilities:
- **Easy MCP** turns every ability that `wp_get_abilities()` returns into a tool named `wp_ability_<name>` (`includes/tools/class-dynamic-tool-registrar.php`). It runs the ability's own input check, `permission_callback` and `execute` as the signed-in user, and needs no Affibloom code. Its admin switches tools on; by default it holds writes for the admin and asks before destructive ones, based on the ability's annotations.
- **MCP Adapter**'s default server lists abilities with `meta.mcp.public = true` whose `meta.mcp.type` is `tool` (the default). It skips `resource` and `prompt` types (`includes/Abilities/DiscoverAbilitiesAbility.php:93-98`).
- **Other connectors** may reach abilities through core's REST API (`wp-abilities/v1`), which needs `show_in_rest`.

**Rules every ability follows from now on:**
1. **No connector dependency.** Abilities register on `wp_abilities_api_init` whenever the Abilities API exists, whether or not any connector is installed. No Affibloom code names, detects or calls a connector.
2. **Every ability is reachable by every kind of connector:** `meta.show_in_rest = true`, `meta.mcp.public = true` (all 106, the migration abilities included), and `meta.mcp.type` left at its default (`tool`).
3. **Safety lives in the ability, never in the connector:**
   - its own `permission_callback`, built on the same capability as the screen (`Permissions`);
   - a strict `input_schema` and an `output_schema` checked by tests;
   - honest annotations: `readonly`, `destructive`, `idempotent`, `open_world`;
   - `confirm` and `dry_run` follow one rule, enforced by the `Runner` (§4.3 "Confirm and dry run"). A destructive ability, and a call that would remove existing items or change who may use Affibloom, runs only with `confirm: true`. The refusal lists what would be removed or changed. A `dry_run: true` call only reads and never needs `confirm`;
   - `open_world` abilities pass `RateGuard`, and secrets never appear in output or the agent log.

   A connector that asks for approval is a bonus; Affibloom never relies on it.
4. **Reuse, never copy:** every ability calls the Application service the screen or REST route calls. Logic still inside a controller moves into a service first, pinned by characterization tests (as in part 2).
5. **The Extension API stays a trusted code API.** It is how helper plugins, the Affibloom Lasso Migrator first among them, write to Affibloom, often from WP-CLI with no signed-in user.
   - No capability check is added to it, and no shared service checks the current user: capability checks live in abilities and REST routes.
   - Each method keeps its signature, answer and exception contract (`InvalidArgumentException`).
   - A method changes only to stop it damaging data. Plan part 3, task AG58, lists every such change and tests the Migrator against them.

**What this changes in the rest of this document:**

| Part of this document | Now |
|---|---|
| §1 non-goal "The MCP Adapter does that" | Any connector does that; Affibloom names none. |
| §3 approach A (Affibloom's own servers + default-server fallback) | Replaced by approach F below. |
| §4 diagram, §4.1 `McpServers`, the two endpoints, transport gates, `requiresUserInteraction` | **Removed.** No Affibloom MCP server, endpoint or server setting exists. |
| §4.1 / Ability `toolset` (`affibloom` / `affibloom-admin` / migration) | **Removed** (`Toolset` enum and every use). Abilities are grouped only by their `category`. |
| §4.1 `AgentAccess`, "Allow AI agents" (option `affibloom_agent_access`, error `affibloom_agents_off`) | **Removed.** It was never released (added after 1.0.13), so no upgrade step is needed. Who may do what is decided by each ability's permission, as on the screens. |
| §4.1 `AgentLog` | Kept: every `affibloom/*` run and refusal is logged, whichever connector made the call. |
| §4.1 `RateGuard` | Kept, inside the `Runner`, for every `open_world` ability: the per-user rate limit, the quota reserve for spenders, and the job slots for background jobs. |
| §4.3 "Confirmation" via `requiresUserInteraction` on the direct servers | Replaced by rule 3 and §4.3 "Confirm and dry run": `confirm: true` in the input, enforced by the `Runner`. |
| §5 "server" labels on every table | Ignore them; there are no servers. |
| §5.8 `guide` and `shortcode-reference` as MCP resources (`mcp.type = resource`, `affibloom://` URIs) | **Plain read abilities** (type `tool`), so every connector lists them. The Adapter's default server skips resources, and Easy MCP treats them as tools anyway. |
| §5.8 `get-system-status` "agent access on/off, MCP Adapter present" | **Removed** (`mcp_adapter_active`, the agent-access field). The queue, quota and SiteStripe fields stay. |
| §5.8 `reset-intro-boxes` | **Not exposed** (Rupash): a screen-only preference (bring back the Opportunities intro boxes); added to §5.10. |
| §5.9 migration toolset, "off by default", hidden from MCP, setting `agent_migration_tools` | **All 8 are ordinary abilities**, `mcp.public = true`, with no switch. Permission `manage_options` only, and all 8 are `destructive` with `confirm: true`, because they skip the rules the screens enforce. They stay because six features are reachable **only** through them (§8): stored AI texts, "use original URL", old slugs, product dates and domain, imported clicks, custom alert dismiss-until. |
| §5.7 `lookup-amazon-item` marked R | **Not** `readonly`: it spends shared Amazon quota. `open_world: true`. The same for `search-amazon`, which also stores results. |
| §5.6 `delete-view` marked W | `destructive`: it deletes a saved view for good. |
| §7 Phase 4 (servers, AI agents card, endpoint URLs, client snippets, `?rest_route=` notes) and the MCP-server parts of Phases 5–6 | **Removed.** Connector setup belongs to the connector. The admin guide gets one short connector-neutral paragraph. |
| §7 Phase 5 verification | Replaced by the part 3 end-to-end task: read, write and delete through **Easy MCP alone** and through **MCP Adapter alone** (never both active), plus a low-permission user who must be refused everything outside their role. |

**Approach F (chosen):** abilities for every operation, connector-neutral. One ability per user-meaningful operation, the same catalog as approach A (§5), without Affibloom's servers.
- Gains: works with any Abilities-API connector, needs nothing installed to register, and adds no settings screen. With no transport or login of its own, the review surface is smaller.
- Costs: Affibloom cannot tune how a connector shows its tools (e.g. tool limits per server). Agents see whatever the connector lists. With 106 abilities, a connector that caps tools at 100 must let the admin switch some off, which Easy MCP does.

**The catalog after this revision: 106 abilities.**
- 39 reads, built in parts 1–2.
- 67 writes, planned in part 3: the 59 writes of §5.1–5.8, without `reset-intro-boxes`, plus the 8 migration abilities of §5.9.

Section 6 maps every audited entry point to one of them. The coverage test (`CoverageManifestTest`) fails until the ledger's `pending` list is empty.

---

## 1. Intent

**Goal:** anything Affibloom can do, an AI agent (Claude Code, Codex, Antigravity, OpenCode) can do through MCP in plain language. That means reading, creating, changing and deleting every kind of Affibloom data, running every job, and changing every setting.

**Goals**
- 100% coverage. Every operation reachable from wp-admin, REST, WP-CLI, cron or the Extension API has an MCP path, or this document says why it must not have one (section 5.10).
- Reuse, never copy. Abilities call the same Application services as REST, and logic now trapped in REST controllers moves into shared services first, so REST and MCP behave the same and cannot drift apart.
- It works with the official stack: core **Abilities API** (in WordPress 7.1.4, Affibloom's minimum) and the official **MCP Adapter** plugin.
- It is safe by default. Permissions match the screens, destructive tools are marked as such, secrets never leave the site, and agent actions are logged.

**Non-goals**
- Affibloom does not ship its own MCP server, transport or login system. The MCP Adapter does that.
- No AI features inside Affibloom (no LLM calls from the plugin).
- No editing of posts by Affibloom. Affibloom never wrote post content; agents get shortcode or block markup from Affibloom and use WordPress's own post tools to insert it.

**Anti-goals (failure even if it "works")**
- An ability that skips a rule the screen enforces (for example the product save without its group save and slug-conflict warning, or a settings save that turns off switches the agent did not mention).
- Exposing the Amazon secret, credential ID or Application Passwords.
- Agents faking reader clicks, or quietly spending the Amazon API quota.
- Anything that fails WordPress.org plugin review (bundled MCP libraries, phoning home).

---

## 2. What the audit found

### 2.1 Every surface Affibloom has

| Surface | Count | Notes |
|---|---|---|
| REST routes (`affibloom/v1`) | 74 routes / 90 method-endpoints in 27 controllers | Plus one change to core `GET /wp/v2/search` (products in the block editor's link search) |
| wp-admin screens | 16 Affibloom screens + 4 integrations in core screens | 189 user actions: about 131 call REST, about 45 are browser-only (admin.md §6), 13 are server operations outside REST (N1–N13) |
| WP-CLI | 6 commands (8 distinct operations) | 6 operations are CLI-only; a 7th (`links status`) is only partly in REST |
| Cron | 14 hooks, 16 callbacks | 10 operations are cron-only |
| Front end | 14 behaviours | cloaked redirects, link rewriting, click beacon, GA, JSON-LD, SiteStripe conversion, assets |
| Shortcodes | `[affibloom]` (62 attributes, 10 display kinds) + an internal wrapper | |
| Block | `affibloom/product-box` (42 attributes) | |
| Editor integrations | 6 | display modal, block sidebar, Classic/TinyMCE button, Elementor widget, Rank Math analyser, location selector |
| Developer hooks | 8 actions, 5 filters, 1 JS action | |
| Extension API (`affibloom_ready`) | 61 methods | about 12 have no REST equivalent |
| Application services | 334 public methods | 267 reachable by users today; 67 not |
| Data | 2 post types, 1 custom status, 1 taxonomy, 7 custom tables, several options and user meta | Post types and taxonomy have `show_ui` and `show_in_rest` **off**, so core WordPress tools cannot reach any Affibloom data |

### 2.2 Findings that shape the design

1. **All writes already go through REST.** There are no admin-post, admin-ajax, `register_setting` or `save_post` handlers. Every admin form posts to `affibloom/v1` via JavaScript. So the REST controllers, plus the 13 non-REST actions, CLI, cron and the Extension API, are the complete list of operations.
2. **The REST layer is built for the admin screens, not for agents.**
   - Many reads come back as **HTML fragments**: dashboard rows, field, group and location lists, opportunities, table builder writes.
   - Many reads have **no route at all**: a single product, settings values, display settings, a group's members, a table's structure and cells, a product's field rows, variants, icons, saved views, logs, click figures, link issues as data.
   - Abilities must return structured data, so this work is required.
3. **Real logic sits inside 22 REST controllers** (audit/rest.md §4). The biggest:
   - **product update:** groups saved after the product, slug-conflict detection, the `affibloom_slug_conflict` action, the duplicate offer
   - **settings save:** the admin-only guard on `permission` and `delete_data_on_uninstall`, the geni.us job switch, credential save and validate, the `affibloom_settings_saved` action
   - **dashboard listing:** parses every filter and joins 10 services
   - **editor schema:** price and currency parsing
   - **shortcode parsing**
   - **table cell cleaning**
   - **field row and variant sanitising**
   - **icon attachment checks**

   These must move into Application services that REST and abilities both call.
4. **The two settings saves behave differently.**
   - `SettingsService::update_tab` (used by REST) treats a missing switch as **off**.
   - `SettingsService::import` (used by the Extension API) **keeps** a missing switch as it is.

   Agents send partial updates, so abilities must use the `import` behaviour. Otherwise an agent turning on one switch would turn off the rest.
5. **Some reads write.**
   - GET `/dashboard/products` saves the page size to user meta.
   - GET bulk-sync and bulk-add status wake background jobs.
   - The Amazon search stores results per user.
   - `ProductService::get` renames a product titled "Amazon".
   - `IconService::all` imports CSS icons on first use.

   Read-only marks must be honest about these.
6. **Amazon quota is shared and limited:** 8,640 Creators API calls a day and at least 1 second between calls, all through `GuardedCatalog`. Its 864-call `RESERVE` is kept **for people's own adds and refreshes on the screens**: today only the hourly price refresh stops short of it (`PriceRefreshService.php:105`); the abilities do too (see 4.1 `RateGuard`).
   - Seven operations spend it: search, refresh, create from URL, update when the ASIN changes, bulk add, bulk sync, and running due jobs.
   - Abilities must say so (`open_world`), go through the same guard, and report the quota left.
7. **Long jobs** run as WP-Cron chains with locks, `JobSlots` and `CpuGuard`: bulk add, bulk sync, link-index rebuild, link-check pass, price refresh, Amazon import, geni.us clean-up. Abilities must start them and report status. They must never run a whole job inside one request.
8. **There are 13 operations agents cannot reach today (6 CLI-only, 7 cron-only):**
   - CLI-only: Amazon item lookup, link-check one product now, run the full link-check pass, inline or dry-run index of one post, affiliate-network detection, run upgrade
   - cron-only: Amazon import batch, price refresh, auto-detect product creation, daily index pass, click purge, log prune, geni.us clean-up
   - `POST /jobs/run-due` runs due events only when WP-Cron is **broken**, so on a healthy site there is no manual trigger.
9. **The Extension API writes straight to repositories** in its migration methods:
   - `put_table`, `retire_product`, `import_amazon_product`, `import_link_issue`, `set_product_address`, `date_product`, `import_clicks` and `set_original_link`
   - These skip the table revision lock, repoint checks and validation.
   - They exist for the Lasso migrator and are unsafe as everyday agent tools (decision in 5.8).
10. **Permissions come down to one capability.**
    - `affibloom_products` and `affibloom_settings` are granted together, based on the role chosen in Settings → Permission.
    - `manage_options` guards `permission` and `delete_data_on_uninstall`.
    - `edit_posts` lets authors insert displays.
    - Opportunity assign and dismiss also need `edit_post` on the host post.
11. **The service wiring has no container.**
    - `Plugin::modules()` builds everything by hand.
    - About 20 services exist only as constructor arguments of one controller.
    - The abilities module plugs in next to `ReadyAction` in `Plugin::modules()`, after those services become shared getters.
12. **The platform is ready, with one caveat.**
    - The Abilities API is core and supports schemas, permission callbacks, annotations (`readonly`, `destructive`, `idempotent`, `open_world`) and `meta.mcp`.
    - MCP Adapter 0.7.4 is a WordPress.org plugin. Bundling it is **deprecated** by its authors; the recommended route is to depend on the plugin.
    - Its default server exposes every public ability through 3 meta-tools (discover, info, execute). That hides read and delete differences from clients.
    - A custom server exposes one real tool per ability, with annotations.
    - Antigravity has been reported to cap a server at **100 tools**.
    - MCP is not in core before WordPress 7.3.

---

## 3. Approaches considered

| | Approach | Trade-offs | Verdict |
|---|---|---|---|
| A | **Abilities for every operation + MCP Adapter as an optional plugin, with Affibloom's own MCP servers** (one real tool per ability, split into two servers of fewer than 100 tools) and every ability also public on the Adapter's default server | Uses the official stack, as you asked. Real per-tool read and delete hints. Works on any client, including the 100-tool cap. Abilities also serve core REST (`wp-abilities/v1`), `wp ability` CLI and other MCP bridges, such as the WordPress MCP connectors already on your sites, which list `wp_ability_*` tools from AAWP, Rank Math and others. Needs the extraction refactor (needed anyway). | **Recommended** |
| B | Abilities, default server only (3 meta-tools) | Least work for the MCP part. Clients cannot tell a read from a delete, Codex's "approve writes" mode can't work, and every call costs 2 extra round trips. | Rejected for writes and deletes; kept as a fallback, since approach A includes it |
| C | Bundle MCP Adapter in Affibloom via Composer | One install for users, but deprecated by the Adapter's authors, conflicts with sites that run the Adapter plugin, and adds review risk | Rejected |
| D | Own MCP server inside Affibloom (custom transport and auth) | Full control, but duplicates the Adapter, is a large security surface, and is unlikely to pass review | Rejected |
| E | One ability per REST route, wrapping the routes | Fast, but would return HTML, inherit "a missing switch is off", miss the 17 unreachable operations and the missing reads, and give about 150 thin tools | Rejected |

**Design choice for "how many tools":** one ability per **user-meaningful operation**, not per route. Where REST splits one idea across routes, they become one tool. Examples:
- the 5 opportunity lists become one tool with a `kind` choice
- the 3 CSV exports become one `export-data` tool
- dismiss and undo become one tool with a `dismissed` flag

Every route still maps to a tool (section 6.1). Result: **107 abilities** (105 tools + 2 read-only resources).
- `affibloom` server: 74 everyday tools.
- `affibloom-admin` server: 23 settings and system tools.
- Migration toolset: 8 tools, off by default.

**Recommendation: A.** The rest of this document describes A.

---

## 4. Architecture

```
AI agent (Claude Code / Codex / Antigravity / OpenCode)
   │  MCP over Streamable HTTP + Application Password (or STDIO via `wp mcp-adapter serve`)
   ▼
MCP Adapter plugin (WordPress.org, optional dependency)
   ├─ /wp-json/affibloom/mcp         → "affibloom" server: 74 direct tools (everyday work) + 2 resources
   ├─ /wp-json/affibloom/mcp-admin   → "affibloom-admin" server: 23 direct tools (+8 migration when switched on)
   └─ /wp-json/mcp/mcp-adapter-default-server → every public ability via discover/execute (fallback)
   ▼
WordPress Abilities API (core)  ── also serves /wp-json/wp-abilities/v1 and `wp ability run`
   ▼
Affibloom  src/Interface/Abilities/   (NEW: definitions, schemas, permissions, annotations, output shaping)
   ▼
Affibloom  src/Application/**         (EXISTING services + NEW use-case services moved out of REST controllers)
   ▲
Affibloom  src/Interface/Rest/        (EXISTING, slimmed to call the same use cases; behaviour unchanged)
```

### 4.1 New code (Interface layer)

- `src/Interface/Abilities/AbilitiesModule.php` implements `Module` and is added to `Plugin::modules()` beside `ReadyAction`.
  - On `wp_abilities_api_categories_init` it registers the categories:
    - `affibloom-products`
    - `affibloom-groups`
    - `affibloom-fields`
    - `affibloom-tables`
    - `affibloom-content`
    - `affibloom-reports`
    - `affibloom-amazon`
    - `affibloom-settings`
    - `affibloom-system`
    - `affibloom-migration`
  - On `wp_abilities_api_init` it registers every ability from the catalog.
  - Both are guarded by `function_exists( 'wp_register_ability' )`.
- `Ability.php`: one value object per ability, holding:
  - the name (`affibloom/<verb>-<noun>`) and label
  - a description written for a model: when to use it, what it costs, "confirm with the user first" for destructive tools
  - the category
  - `input_schema` (root is always `type: object`, `additionalProperties: false`, with enums and bounds; no root `anyOf`, because Claude Code drops such tools) and `output_schema`
  - the permission and the annotations
  - the toolset (`affibloom` | `affibloom-admin` | `migration`)
  - an `execute(array $input): array|WP_Error` closure
- `Catalog.php`: the single list of all abilities.
  - It is used to register the abilities, to build both MCP servers' tool lists, and by the coverage test (section 7.2).
- One definitions class per area under `src/Interface/Abilities/Definitions/`:
  - `ProductAbilities`, `GroupAbilities`, `FieldAbilities`, `TableAbilities`
  - `ContentAbilities`, `ReportAbilities`, `AmazonAbilities`, `SettingsAbilities`
  - `SystemAbilities`, `MigrationAbilities`
- `Permissions.php` has reusable checks: `products()`, `settings()`, `insert_boxes()`, `admin()` (`manage_options`), `products_and_edit_post(int $post)`.
  - They are built on `Interface\Admin\Capabilities`, so the role chosen in Settings → Permission applies to agents exactly as to people.
- `Errors.php`: one map from Affibloom exceptions and reason codes to `WP_Error`.
  - It uses the same codes and HTTP statuses REST uses today (`affibloom_not_found` 404, `affibloom_invalid_field` 422 + `fields`, `affibloom_table_changed` 409, …) and the `Messages::for_reason` text.
  - REST controllers switch to it too, so the errors can never differ.
- `McpServers.php`: hooks `mcp_adapter_init` **only when** `class_exists( 'WP\MCP\Core\McpAdapter' )`, and calls `create_server()` twice:
  - `affibloom` at `/wp-json/affibloom/mcp`. Transport gate: `edit_posts` **or** `affibloom_products` (with Permission set to subscriber, Affibloom users may lack `edit_posts`). Each tool still checks its own permission.
  - `affibloom-admin` at `/wp-json/affibloom/mcp-admin`. Transport gate: `affibloom_settings`.

  Migration tools join `affibloom-admin` only while switched on (5.8).
- `AgentAccess.php`: a site-level switch, **Allow AI agents** (new option `agent_access`, **off by default**, changeable by `manage_options` only). While off, every Affibloom ability's permission callback refuses with `affibloom_agents_off` (REST `wp-abilities/v1`, `wp ability`, the default server and Affibloom's servers alike), and the Affibloom MCP servers are not created. Sites that never use agents get no new way in.
- `AgentLog.php`: hooks `wp_after_execute_ability` (7.1 passes the ability) for `affibloom/*` only.
  - It writes user, ability, outcome and error code, with secrets redacted, to Affibloom's existing `FileLog` under a new `LogType::Agent`.
  - So the existing Logs screen shows agent activity and the existing 14-day prune applies.
  - It writes whenever agent access is on, **whether or not** general logging (`enable_logs`) is on, so every agent action is recorded. Nothing leaves the site.
- `RateGuard.php` runs inside the `Runner` (see the plan's "Quota and jobs"). Ability calls never use the Amazon reserve; the screens and REST keep using it:
  - **Interactive** quota spenders (`create-products`, `search-amazon`, `lookup-amazon-item`, `refresh-product-amazon`, `check-product-link`, `update-product`) are refused with 429 `affibloom_quota_low` once `left_today()` is at or below `RESERVE`. `update-product` is refused only when the call may spend quota (`Ability::$spends_quota_when`): its `url` may ask Amazon (`ProductService::may_spend_quota()`), or the stored product is an Amazon product with an ASIN while the Amazon API is set up (`ProductService::may_check_amazon()`; the save schedules a link check that asks Amazon). Any other edit still works.
  - **Background and bulk** spenders (`start-bulk-add`, `start-amazon-bulk-sync`, `run-due-jobs`, `run-background-task` with `price_refresh` or `amazon_import`) are refused with 429 `affibloom_quota_low` at the same line, the one the hourly refresh keeps, and with 429 `affibloom_busy` when the job slots are full.
  - **Per-user rate limit:** every `open_world` ability (spenders and page fetches) allows 30 calls a minute per user, then answers 429 `affibloom_rate_limited` with `retry_after`. A dry run and an unconfirmed call never count. The count is the transient `affibloom_ability_rate_<user ID>`; it is approximate under parallel calls (a read then a write), so a burst can pass a few over 30. `Runner` meters an ability that is `open_world` or spends quota.

### 4.2 New Application services (extracted from REST controllers)

Each one moves logic that is in a controller today. Afterwards the controller calls the service and its behaviour stays byte-for-byte the same, which existing tests confirm. The abilities call the same service.

| New service (Application) | Moves logic out of | Used by abilities |
|---|---|---|
| `Products/ProductSave` | `ProductsController::update`: groups after save, slug-conflict check + `affibloom_slug_conflict`, duplicate offer, `ProductResource::full` | `update-product` |
| `Products/ProductAdd` | `ProductsController::create/create_selected`: URL or ASIN vs search selections | `create-products` |
| `Products/ProductView` | `ProductResource` (now in `Interface/Rest`) + groups + field rows + variants + issue/alerts + Amazon data + public link + clicks + locations count | `get-product`, `list-products`, `export-data` |
| `Products/ProductFieldRowsInput` | `ProductFieldsController::update` row cleaning by field type | `set-product-fields` |
| `Variants/VariantInput` | `VariantsController` key normalisation; the `deleted_post` → `VariantService::forget` hook moves to `Interface/Hooks` | `set-product-variants` |
| `Dashboard/DashboardQuery` | `DashboardController::products` filter parsing + 10-service join, returning **rows as data** (HTML stays a REST concern) | `list-products`, `get-dashboard-summary`, `save-view` |
| `Settings/SettingsSave` | `SettingsRestController::save_tab` + `save_display`: admin-only keys, geni.us switch, credentials save, scan-scope rebuild, `affibloom_settings_saved`; offers **both** "missing switch is off" (REST forms) and "missing switch kept" (agents, Extension). For display settings the keep mode also merges `elements` and phone `layout` overrides with the current config (`DisplaySettingsService::applied` replaces them wholesale today) and takes an explicit `clear_phone_overrides` ("Use desktop layout") | `update-settings`, `update-display-settings` |
| `Display/DisplayPreviewBuilder` | `DisplayPreviewController` grid/list/sample composition | `preview-display` |
| `Products/ProductPreviewBuilder` | `ProductPreviewController` box composition | `preview-product` |
| `Schema/EditorSchema` | `EditorController::schema` price, currency, author, pros/cons | `get-schema-preview` |
| `Shortcode/ShortcodeCodec` | `EditorController::shortcode`, `edit_url`, `shortcode_text`; adds the **missing inverse** (spec → shortcode text and block markup) | `parse-shortcode`, `build-shortcode`, `render-display` |
| `Tables/TableCellInput` | `TableCellValue::clean` (Rest helper), button JSON parse, badge `icon_markup` | `set-table-cell`, `set-table-product-badge` |
| `Tables/TableView` | `TableService::builder` as data + `TablesController::places` shaping | `get-table`, `list-table-locations` |
| `Icons/IconUpload` | `IconsController::add` attachment checks | `add-icon` |
| `Opportunities/OpportunityQueryBuilder` | `OpportunitiesScreen::query/filter` statics (Admin) | `list-opportunities`, `export-data` |
| `Locations/LocationPreviewBuilder` | `LocationPreviewController` kses, drawing, new-tab rewriting | `preview-location` |
| `LinkHealth/AlertDismissal` | `ProductAlertsController` type check + existence | `dismiss-product-alert` |
| `Amazon/AmazonResults` | `AmazonController` `search_item()` shaping, sync failure messages, validate input cleaning | `search-amazon`, `get-amazon-status`, `validate-amazon-credentials` |
| `Exports/CsvBuilder` | the three CSV controllers' row loops and `SpreadsheetCell::guard` | `export-data` |
| `Shell/SystemStatus` | DB Status screen loop (`Table::create`), `WpCronHealth`, upgrade pending, setup and tour state | `get-system-status`, `repair-database` |
| `Jobs/RunNow` | (new) starts one bounded pass of a cron-only job now, respecting its lock, `JobSlots` and `CpuGuard`; the rest chains through cron as today | `run-background-task`, `run-cleanup-task` |
| `Links/PostLinkInspector` | (new) runs `LinkAttributesFilter`, SiteStripe conversion, `BoxDetector` and `ClickScript` checks on a post's content without saving | `inspect-post-links` |
| `Cloak/CloakTargetPreview` | (new) `CloakedLinkRedirect::target` + `RedirectQuery::apply` without an HTTP request (named so as not to clash with the existing `Cloak/CloakResolver`) | `resolve-cloaked-link` |
| `Products/TrackingOffer` | `ProductScreen::tracking_offer` (Admin): the "make this the site's tracking ID" offer for Amazon products when the site has none | `get-product` |
| `Variants/VariantUrls` | `VariantUrl::of` / `Adm\VariantRows` shaping: each variant's URL | `get-product` |
| `Shell/SiteStripeNotice` | `Interface/Admin/SiteStripeNotice::dismiss` and its state (a static in the Admin layer today) | `dismiss-notice`, `get-system-status` |
| `Products/ProductRestore` | (new) untrash products and re-index them; trashed and retired products become listable | `restore-products`, `list-products` (status) |
| `Uninstall/PostsUsingAffibloom` port | (new method) a paged read (`page(offset, limit)`), as `first(int $limit)` has no offset | `list-posts-using-affibloom` |
| `Jobs/BackgroundTaskStatus` | (new) status of the geni.us clean-up and auto-detect queues, which have none today | `get-system-status`, `list-jobs` |

Also: the ~20 services that exist only inside one controller's constructor become memoised getters in `Plugin.php`, so REST, admin and abilities share one instance and one definition.

**Added in the 2026-12-18 revision** (from mapping each write's code path; plan part 3 gives the details):

| New service or method (Application) | Moves logic out of | Used by abilities |
|---|---|---|
| `Amazon/AmazonLookup` | `AmazonCommand` (CLI): the ASIN, store, "not set up" and "refused" checks, and `--raw` | `lookup-amazon-item` |
| `Monetize/AutoDetectRun` | `AutoDetectCron::run`: the setting check, the 5-minute lock, the batch of 100 | `create-products-from-detected-links` |
| `Jobs/DueJobsRun` | `JobsController::run_due`: the cron-health check and answer | `run-due-jobs` |
| `Dashboard/SavedViewInput` | `DashboardController::save_view` filter cleaning, including the check that the group exists. The Extension's `ViewAccess::save` is unchanged (rule 5) | `save-view` |
| `Shell/TableSetup` | the DB Status screen's `Table::create` loop. This replaces the `Shell/SystemStatus` row above for repairs | `repair-database` |
| `GroupService::change`, `::set_members` | `GroupAccess::set_members` (Extension). Partial update: a key not sent is kept | `update-group`, `set-group-products` |
| `FieldsService::change` | the merge `FieldAccess::rename` does | `update-field` |
| `OpportunityService::row_for` | (new) finds an index row by post and link, so abilities can be addressed like the Extension. `OpportunityAccess` keeps its own tie, untie and dismiss (rule 5): they are the migration operations, and the Migrator's link conversion and its revert depend on them | `set-opportunity-dismissed`, `assign-opportunity-product` |
| `AiTextService::all` | (new) the list of stored prompts | `manage-ai-text` |
| `LinkDefaultsService::count_affected` | (new) the count behind `dry_run` | `apply-link-default-to-all` |

Where an ability wraps an Extension adapter (the migration abilities, §5.9), it calls the adapter's own code, so helper plugins and agents share one path. Under rule 5 the adapters change only to stop data damage:
- `trash_product`, `date_product`, `dismiss_issue` and `import_clicks` refuse an ID that is not an Affibloom product. Any status passes, because the Migrator dates and dismisses trashed and retired products.
- `retire_product` stays a plain retire. It now refuses a `to` that is not 0, is the product itself, or is not an Affibloom product, and still accepts `to = 0` ("retired with no pointer").
  - It does **not** go through `ProductService::repoint`. Repoint refuses `to = 0` and needs a typed link owned by the target. The Migrator retires with no pointer whenever Lasso's target has no product, so going through repoint would turn those rows into errors.
  - `migrate-product-meta` uses this same path. `repoint-product` is the ability with the screen's rules.
- `set_group_members` checks every product before it changes anything (all or nothing), with the same exception and message.
- `save_settings` is unchanged. It is not a security gap: a plugin calling it runs in-process and could write the option directly, and the Migrator checks the user on its own screens. The administrator-only rule for `permission` and `delete_data_on_uninstall` applies to abilities and REST.

### 4.3 Conventions every ability follows

- **Naming:** `affibloom/<verb>-<noun>`, lowercase with hyphens. MCP tool names become `affibloom-<verb>-<noun>`; with client prefixes they stay under 64 characters.
- **Output:** structured data only. HTML appears only where it is the point (render and preview tools return `html`, `styles`, `script`).
- **Paging:** every list takes `page` and `per_page` (max 50) and returns `total` and `pages`, so answers stay under client limits (Claude Code: 25k tokens).
- **Partial updates:** a field that is not sent is not changed. This applies everywhere: products, settings, display, tables.
- **Confirm and dry run (one rule; revised 2026-12-18):**
  - **Declared per ability.** Each ability declares a confirm policy and, optionally, a `preview`:
    - `Always`: the destructive abilities;
    - `When`: a check that reads the current state and lists what this call would remove or change;
    - `Never`.
  - **Schema.** `confirm` and `dry_run` are optional booleans, never in `required`. `confirm` exists unless the policy is `Never`; `dry_run` exists only where there is a preview.
  - **Runner, after the input schema and the permission check:**
    1. `dry_run: true` calls the preview and never the execute callback. It needs no `confirm`, and wins over `confirm: true`. A preview only reads.
    2. Otherwise, `Always` needs `confirm: true`. `When` needs it only when its check lists something.
    3. Without it: 400 `affibloom_confirm_required`, nothing written, with `data.would_remove` or `data.would_change` listing the items.
  - **`When` abilities:**
    - `set-group-products`, `set-product-variants`, `set-product-fields`: when the new list drops existing members, variants or rows;
    - `update-settings`: when it changes `permission` or `delete_data_on_uninstall`.
  - **Dry-run abilities:** `update-product` (`ProductService::check`), `apply-link-default-to-all`, `rebuild-link-index` (post scope), `start-bulk-add`, `start-amazon-bulk-sync`, `run-cleanup-task`. They return what would change and the quota it would use.
  - **Annotations.** `destructive` when the policy is `Always`, or `When` guarding a removal. A `When` that guards a sensitive change and deletes nothing (`update-settings`) is not destructive.
  - **Descriptions** say when `confirm` is needed and tell the agent to ask the user first.
- **Optimistic locking:** table writes take the `revision` from `get-table`. A stale one returns 409 `affibloom_table_changed` with the current revision.
- **Quota:** tools that call Amazon are `open_world: true`, return `quota_left_today`, never use the reserve (429 `affibloom_quota_low` at or below it) and share a 30-a-minute per-user limit with every other `open_world` tool (429 `affibloom_rate_limited`, `retry_after`) (4.1 `RateGuard`).
- **Secrets:** never output. Credentials state is `not-set-up` | `saved` | `validated` | `refused`, plus `has_credential_id` and `has_secret`. The secret is write-only input to `validate-amazon-credentials` and is redacted in the agent log.
- **Hooks:** abilities fire the same developer hooks as the screens (`affibloom_settings_saved`, `affibloom_slug_conflict`, `affibloom_link_issue_detected`, …), because they run the same services.

---

## 5. The ability catalog (107)

Columns:
- **Ann.** (annotations): R = readonly, W = writes, I = idempotent, D = destructive (needs `confirm`), O = open world (external HTTP; Q = spends Amazon quota)
- **Perm.** (permission): P = `affibloom_products`, S = `affibloom_settings`, IB = `edit_posts`, M = `manage_options`, +EP = also `edit_post` on the post
- **Reuses:** the service(s) it calls

### 5.1 Products: `affibloom` server (15)

| Ability | Does | Ann. | Perm. | Reuses |
|---|---|---|---|---|
| `list-products` | Search and filter the library like the Dashboard: text, link type, group (incl. "not in a group"), placements, in-table, alert tab (broken / out-of-stock / opportunities), used in `post_id`, `status` (published, trash, retired), sort; rows include public (cloaked) link, alerts, groups, `in_group` for a given group, location count, 30-day clicks, opportunity count. Authors (IB) get the basic columns only, as today. | R | IB (dashboard columns, trash and retired: P) | `DashboardQuery`, `ProductService::list/count`, `ProductView` |
| `get-product` | One product in full, found by `id`, `url`, `slug` or `asin`: every field, buttons, features, groups, field rows, variants with their URLs, link issue + alert state, Amazon data, public/cloaked link, old slugs, domain, the tracking-ID offer, shortcodes to copy | R | P | `ProductView`, `TrackingOffer`, `VariantUrls`, `ProductAccess::with_link/holder` |
| `create-products` | Add products from a `url` or bare ASIN (resolves the link, tags it, fetches Amazon data), or from up to 10 `search_selections` of this user's last `search-amazon` (no extra quota). Returns `duplicate` when the link already exists. | W O Q | P | `ProductAdd` → `ProductService::create_from_url`, `AmazonSearchService::selected` |
| `update-product` | Change any product field (name, url, buttons, features, image, badge, price, description, disclosure, theme, permalink, switches, primary position, groups by id or new name…). Returns the saved product, warnings (slug conflict) or the duplicate offer. `dry_run` validates only. | W I (O Q if URL→new ASIN) | P | `ProductSave` → `ProductService::update/check`, `GroupService::set_for_product` |
| `trash-products` | Move 1–50 products to the trash (refused while any is in use) | W D | P | `ProductService::trash` |
| `restore-products` | Take 1–50 products out of the trash and re-index them. **The one new feature in this plan:** without it, `trash-products` could not be undone by an agent, because core tools cannot see Affibloom products | W I | P | `ProductRestore` |
| `delete-product` | Delete one product permanently (refused while in use), with its variants | D | P | `ProductService::delete` |
| `repoint-product` | Retire this product in favour of the one that owns its URL ("This product already exists → Confirm") | D | P | `ProductService::repoint` |
| `start-bulk-add` | Start adding up to N pasted URLs/ASINs in the background | W O Q | P | `BulkAddService::start` |
| `get-bulk-add-status` | Progress of the bulk add | R | P | `BulkAddService::progress` (without waking the job) |
| `preview-product` | Render the product's box with unsaved values; nothing saved | R | P | `ProductPreviewBuilder` |
| `dismiss-product-alert` | Hide a broken-link or out-of-stock bar for 7 days | W I | P | `AlertDismissal` → `LinkIssueQuery::dismiss` |
| `set-product-variants` | Replace the product's URL variants (name + slug or tracking ID). Needs `confirm: true` when it drops an existing variant; the refusal lists them | D I | P | `VariantInput`, `VariantService::replace` |
| `set-product-fields` | Set the product's custom-field rows in order (attach, detach, values, visible, show name); needs `confirm: true` when it drops an existing row; the refusal lists them (no `add_rating_field`: no such code, plan part 3) | D I | P | `ProductFieldRowsInput`, `FieldsService::update/attach/detach` |
| `list-product-locations` | Where the product is used (posts, places, clicks), paged, searchable | R | P | `LocationService::page/clicks` |

### 5.2 Groups: `affibloom` server (9)

| Ability | Does | Ann. | Perm. | Reuses |
|---|---|---|---|---|
| `list-groups` | Groups with product counts, search, paging | R | IB | `GroupService::list` |
| `get-group` | One group with its products in display order | R | P | `GroupService::get/members` |
| `create-group` | Create a group | W | P | `GroupService::create` |
| `update-group` | Rename or describe it (slug kept) | W I | P | `GroupService::update` |
| `delete-group` | Delete a group with no published products | D | P | `GroupService::delete` |
| `add-group-products` | Add products to a group, at the end | W | P | `GroupService::add` |
| `remove-group-products` | Remove products from a group (not from the library) | W | P | `GroupService::remove` |
| `set-group-products` | Set the full member list in order (reorder or replace). Needs `confirm: true` when it drops an existing member; the refusal lists them | D I | P | `GroupService::set_members` (moved from `GroupAccess::set_members`, which now calls it) |
| `add-products-to-groups` | Bulk: add up to 50 products to groups by ID or new name (creates them) | W | P | `GroupService::append` |

### 5.3 Fields: `affibloom` server (5)

| Ability | Does | Ann. | Perm. | Reuses |
|---|---|---|---|---|
| `list-fields` | The field library (built-in + custom), for products or tables, search, omit | R | P | `FieldsService::library/list` |
| `get-field` | One field with its usage and the products using it, paged | R | P | `FieldsService::get/usage_of/products_using` |
| `create-field` | Create a field. Types are the 7 a person can choose (`FieldType::choosable()`: text, copy_clipboard, textarea, number, rating, bulleted_list, numbered_list); the other 5 are built-in only and `FieldsService::edit` refuses them | W | P | `FieldsService::create` |
| `update-field` | Rename / retype / describe (built-ins: name only) | W I | P | `FieldsService::edit` |
| `delete-field` | Delete an unused custom field | D | P | `FieldsService::delete` |

### 5.4 Comparison tables: `affibloom` server (18)

"Row" means a row in column style and a column in row style; REST calls these "groups" (`TableService::add_line`).

| Ability | Does | Ann. | Perm. | Reuses |
|---|---|---|---|---|
| `list-tables` | Tables with where they are used | R | P or IB | `TableService::list/locations` |
| `get-table` | Full structure as data: settings, products + badges, rows, fields per row, every cell value, **revision** | R | P | `TableView` |
| `create-table` | Create a table (title, style) | W | P | `TableService::create` |
| `update-table` | Title, style, theme (Cactus…Splash), show headers, show field names | W I | P | `TableService::update` |
| `clone-table` | Copy a table | W | P | `TableService::clone` |
| `delete-table` | Delete a table no content shows | D | P | `TableService::delete` |
| `list-table-locations` | Posts the table appears in | R | P | `TableService::places`, `TableView` |
| `preview-table` | The table as readers see it | R | P | `ShortcodeRenderer::table` |
| `add-table-products` | Add a product, or all products of a group | W | P | `TableService::add_product/add_group` |
| `remove-table-product` | Remove a product and its cells | D | P | `TableService::remove_product` |
| `set-table-product-badge` | Set a product's badge in the table | W I | P | `TableCellInput`, `TableService::set_badge` |
| `add-table-row` | Add an empty row (column) | W | P | `TableService::add_line` |
| `remove-table-row` | Remove a whole row (column) | D | P | `TableService::remove_group` |
| `add-table-row-field` | Add a field to a row | W | P | `TableService::add_field` |
| `remove-table-row-field` | Remove a field from a row (values kept) | W | P | `TableService::remove_field` |
| `move-table-field` | Move a field to another row / position | W | P | `TableService::move_field` |
| `reorder-table` | Reorder products, rows, or one cell's fields | W I | P | `TableService::order` |
| `set-table-cell` | Set one cell (button cells take `{button_text, url}`) | W I | P | `TableCellInput`, `TableService::set_value/set_button` |

### 5.5 Content, links and opportunities: `affibloom` server (13)

| Ability | Does | Ann. | Perm. | Reuses |
|---|---|---|---|---|
| `list-opportunities` | `kind`: links, domains, domain_links, content, post_links, with every filter and sort of the Opportunities screen; rows include post, URL, anchor, suggestion, dismissed/assigned state, row id | R | P | `OpportunityQueryBuilder`, `OpportunityService::*` |
| `set-opportunity-dismissed` | Dismiss or restore a link opportunity, by `row` or by `post`+`url` | W I | P +EP | `OpportunityService::dismiss/restore`, `OpportunityAccess` |
| `assign-opportunity-product` | Monetize a link with a product (`product: 0` undoes it), by `row` or `post`+`url`; post content is not edited | W I | P +EP | `OpportunityService::assign/unassign`, `OpportunityAccess::tie/untie` |
| `create-products-from-detected-links` | Run auto-detect now: create products for affiliate links found in content | W O | P | `AffiliateDetector::create_products` |
| `render-display` | Render any display (box, button, image, link, field, grid, list, gallery, table, AI text) from block attributes or shortcode text; returns html, styles, the shortcode and the edit URL | R | IB | `ShortcodeCodec`, `ProductBoxBlock` render |
| `parse-shortcode` | `[affibloom …]` text → structured attributes | R | IB | `ShortcodeCodec::read` |
| `build-shortcode` | Structured spec (any of the 62 shortcode attributes) → `[affibloom …]` text, validated. Also returns block markup: `<!-- wp:affibloom/product-box … -->` when the block can express the spec, or else a `core/shortcode` block. The block cannot express the `link`, `field`, `ai-text` and `image-link` kinds or several overrides (pros/cons, prime, basis price, tracking ID, schema, SiteStripe, …). The output says which form it used and why | R | IB | `ShortcodeCodec` (new inverse), `ShortcodeAttributes`, `OverrideCatalog`, `DisplayRequest::names_display` |
| `get-schema-preview` | The JSON-LD a Single display would print for a product (author, price, currency, rating, pros, cons), or that a given post prints | R | IB (+EP for a post) | `EditorSchema`, `SchemaMarkup`, `SchemaBuilder::build` |
| `inspect-post-links` | For a post: every link as readers will get it (href, rel, target, tied product, original URL, cloaking), SiteStripe conversions, and whether box CSS and the click script load | R | P | `PostLinkInspector` |
| `resolve-cloaked-link` | Where a cloaked URL or slug goes (destination, status, final query string), without requesting it | R | P | `CloakResolver` |
| `list-posts-using-affibloom` | Posts that contain Affibloom displays or links, paged | R | P | `PostsUsingAffibloom` (new paged method) |
| `preview-location` | One indexed link or display shown in its paragraph or rendered | R | P | `LocationPreviewBuilder` |
| `detect-affiliate-network` | Which affiliate network a URL belongs to: affiliate ID, advertiser ID, deep link, domain | R | P | `NetworkRegistry::match`, `NetworkExtractor::read` |

### 5.6 Reports and link health: `affibloom` server (10)

| Ability | Does | Ann. | Perm. | Reuses |
|---|---|---|---|---|
| `get-dashboard-summary` | Library size, tab counts (broken, out-of-stock, opportunities), 30-day clicks, running jobs, notices showing | R | P | `DashboardQuery`, `LinkIssueQuery::counts`, `ClickReport::total`, `JobBoard` |
| `list-link-issues` | Broken or out-of-stock products as data, with the Dashboard filters | R | P | `LinkIssueQuery::listing`, `IssueLinksExport::rows` |
| `check-product-link` | Check one product's link now and return the result | W O (Q for Amazon) | P | `LinkCheckService::check` |
| `get-click-report` | Clicks: site total, per product, per product location (30 days, as stored reports compute), plus clicks imported from Lasso | R | P | `ClickReport::total/totals_for/by_location`, `ImportedClicks` |
| `export-data` | `dataset`: products, broken-links, out-of-stock, content-opportunities; `format`: json (paged) or csv (text); takes the same filters as the screen it comes from (issues: search, link type, group, placements, in-table, sort; content: search, sort, show, content type, category, minimum clicks) | R | P | `CsvBuilder`, `ProductView`, `IssueLinksExport`, `ContentExport` |
| `list-saved-views` | This user's saved Dashboard views | R | P | `SavedViewService::list` |
| `save-view` | Save or replace a named view (max 30) | W | P | `SavedViewService::save` |
| `delete-view` | Delete a saved view | W | P | `SavedViewService::delete` |
| `list-jobs` | Running background jobs and progress | R | P | `JobBoard::running` |
| `run-due-jobs` | The WP-Cron fallback: run 1–3 due Affibloom events now (when cron is broken) | W O Q | P | `DueJobs::run_due`, `WpCronHealth` |

### 5.7 Amazon: `affibloom` server (4) + `affibloom-admin` server (3)

| Ability | Server | Does | Ann. | Perm. | Reuses |
|---|---|---|---|---|---|
| `search-amazon` | affibloom | Keyword search of Amazon (10 per page, ≤10 pages); remembers results for `create-products` | W O Q | P | `AmazonSearchService::search`, `AmazonResults` |
| `lookup-amazon-item` | affibloom | One ASIN live (or `cached_only`) in a `country` (default: the site's), normalised; `raw` with `resources` or `all_resources` for the full API answer (raw needs S) | R O Q | P (raw: S) | `AmazonCatalog::raw`, `GuardedCatalog`, `AmazonAccess::product` |
| `refresh-product-amazon` | affibloom | Refresh a product's Amazon name, image, features, price and stock now | W O Q | P | `AmazonDataService::refresh` |
| `start-amazon-bulk-sync` | affibloom | Sync up to 500 pending products in the background | W O Q | P | `BulkSyncService::start` |
| `get-amazon-status` | admin | Credentials state, partner tag, API version, refusal reason and time (never the secret or credential ID), countries, default country, **quota left today**, bulk-sync status + pending IDs + failures + whether this user dismissed the banner, import status, price-refresh status | R | P | `CredentialsService::state`, `GuardedCatalog::left_today`, `BulkSyncService::status/pending_ids`, `AmazonImportStatusService::status`, `PriceRefreshService` |
| `validate-amazon-credentials` | admin | Save and validate Creators API credentials (`credential_id`, `secret`, `partner_tag`, `version`, `country`); `confirm` when it would replace stored credentials (owner's decision after C.8) | D O | S | `CredentialsService::validate`, `AmazonResults` |
| `set-default-tracking-id` | admin | Make a tracking ID the site default | W I | S | `SettingsService::set_tracking_id` |

### 5.8 Settings and system: `affibloom-admin` server (20 tools + 2 resources)

| Ability | Does | Ann. | Perm. | Reuses |
|---|---|---|---|---|
| `get-settings` | Every setting of every tab (general, display, amazon, logs, import + support keys), with allowed values, defaults and the detection choices (post types, custom/ACF fields) | R | S | `SettingsService::current/tabs`, `DetectionChoices` |
| `update-settings` | Change some settings of one tab; missing switches **kept**; returns refused keys. `permission` and `delete_data_on_uninstall` need M (refused with a clear error, not silently kept), and changing either needs `confirm: true` (the refusal lists `key`, `from`, `to`). Side effects as the screen: geni.us job, index rebuild on scan-scope change, credentials | W I | S (+M) | `SettingsSave` (import semantics) |
| `get-display-settings` | Single, grid and list settings (theme, palette, elements, density, layout, columns) + display-tab keys | R | S | `DisplaySettingsService::current/config` |
| `update-display-settings` | Change one display type's settings and display-tab keys, partially (element flags and phone overrides not sent are kept); `clear_phone_overrides` = "Use desktop layout" | W I | S | `SettingsSave` → `DisplaySettingsService::update_type` |
| `reset-display-settings` | Reset every Display setting to factory defaults | D | S | `DisplaySettingsService::reset`, `SettingsService::reset_tab` |
| `preview-display` | Render sample box, grid or list with unsaved display values | R | S | `DisplayPreviewBuilder` |
| `apply-link-default-to-all` | Set one link switch (new_tab, nofollow, sponsored, show_disclosure, link_cloaking, detect_opportunities) on **every** product; `dry_run` gives the count and writes nothing; otherwise `confirm: true` | W D | S | `LinkDefaultsService::apply_to_all` |
| `list-icons` | Button icons (site CSS + added) | R | S | `IconService::all` |
| `add-icon` | Add an icon from a media-library image (SVG/PNG/WebP) | W | S | `IconUpload`, `IconService::add` |
| `remove-icon` | Remove an added icon | D | S | `IconService::remove` |
| `get-link-index-status` | Index figures, rebuild progress/ETA, counts by link type | R | S | `LinkIndexStatus::figures`, `LinkLocationRepository` stats |
| `rebuild-link-index` | `scope: all` (background) or `post` (index one post now); `dry_run` | W | S | `LinkIndexRebuild::start/run_inline` |
| `run-background-task` | Run one bounded pass now of: `amazon_import`, `price_refresh`, `link_check_pass`, `link_index_daily`, `genius_cleanup`; returns progress; the rest continues by cron | W O Q | S | `RunNow` → `AmazonImport::run`, `PriceRefreshService::tick/process`, `LinkCheckService::run_all/start_pass`, `LinkIndexRebuild::daily`, `GeniusCleanupService::run` |
| `run-cleanup-task` | `click_retention` (delete clicks > 400 days) or `log_prune` (logs > 14 days) now; `dry_run` gives the count and writes nothing; otherwise `confirm: true` | D | S | `ClickRetention::run`, `LogFiles::prune` |
| `get-logs` | Newest log lines of a log type (incl. the new agent log) | R | S | `LogFiles::newest` |
| `get-system-status` | Version, requirements, WP-Cron health, upgrade pending or failed, update available, custom tables status, setup and tour state, SiteStripe notice state, status of every background queue (incl. geni.us clean-up and auto-detect), agent access on/off, MCP Adapter present, quota left | R | S | `SystemStatus`, `BackgroundTaskStatus`, `SiteStripeNotice` |
| `repair-database` | Create or repair Affibloom's tables (as the DB Status page does on view) | W I | S | `SystemStatus` → `Table::create` |
| `run-upgrade` | Run pending upgrade steps now | W | M | `Upgrader::run` (+ `UpgradeLock`) |
| `dismiss-notice` | `notice`: amazon_bulk_sync, amazon_import, sitestripe, intro_links, intro_domains, intro_content, dashboard_tour, setup_wizard | W I | P (sitestripe, setup_wizard: S) | `BulkSyncService::dismiss`, `AmazonImportStatusService::dismiss`, `SiteStripeNotice` (moved to App), `IntroBoxes::hide`, `TourState::finish`, `SetupState::finish` |
| ~~`reset-intro-boxes`~~ | Not exposed (§0, §5.10): a screen-only preference | — | — | — |

With the 3 admin Amazon tools from 5.7, the `affibloom-admin` server has 23 tools. The two resources below are served by both Affibloom servers and the default server.

**MCP resources (read-only abilities with `meta.mcp.type = resource`)** help agents understand Affibloom before acting:

| Ability | URI | Content |
|---|---|---|
| `guide` | `affibloom://guide` | What products, groups, fields, tables, displays, cloaking, opportunities and link health are; which tool to use for common requests ("add these Amazon products to a comparison table and put it in my post") |
| `shortcode-reference` | `affibloom://reference/shortcode` | All `[affibloom]` attributes and block attributes with allowed values (generated from `ShortcodeAttributes`, so it never drifts) |

### 5.9 Migration toolset: `affibloom-admin`, **off by default** (8)

These wrap the Extension API's raw import writes. They skip the normal rules on purpose: they exist to move data in from Lasso and similar tools. Each needs M. They are registered but hidden from MCP (`meta.mcp.public = false`, not in the server list) until an admin turns on **Settings → General → AI agents → Allow migration tools** (a new option, `agent_migration_tools`).

| Ability | Wraps (Extension API) |
|---|---|
| `import-product` | `import_product` + `set_product_domain`: create a product from full field values with no HTTP. Moved here because it skips rules the screen enforces (no duplicate check against `allow_duplicates`, no tracking-tag rule, nothing fetched) |
| `migrate-product-meta` | `set_product_address` (slug, old slugs, cloak), `date_product`, `set_product_domain`, `retire_product` (a plain retire, `to = 0` allowed; not `ProductService::repoint`, §4.2) |
| `import-amazon-data` | `import_amazon_product` |
| `import-link-issue` | `import_link_issue`, `dismiss_issue` with custom until |
| `import-clicks` | `import_clicks` |
| `set-original-link` | `set_original_link` |
| `manage-ai-text` | `ai_text`, `store_ai_text`, plus a list of stored prompts. AI-text displays already on a site render normally through `render-display`; new texts can only come in this way, as today |
| `put-table` | `put_table` (whole table at once) |

### 5.10 Not exposed, on purpose

| Item | Why |
|---|---|
| `POST /clicks` reader beacon | An agent calling it would fake reader clicks. Click data is readable via `get-click-report`. |
| Plugin activation, deactivation, uninstall, `DataEraser::run` | Lifecycle belongs to WordPress (core plugin tools). Data erase on uninstall is controlled by the `delete_data_on_uninstall` setting, which agents can change (M only). |
| Table self-repair after SQL errors (`TableRepair`), upgrade-on-`admin_init`, version watch, activation scheduling, cron rescheduling | Automatic safety mechanisms, not operations; `repair-database` and `run-upgrade` give the manual equivalents. |
| `Extension\Api::add_page`, `capability`, `version` | PHP integration points for helper plugins (`version` is in `get-system-status`). |
| Dead code: `LinkCheckService::resolve_out_of_stock`, `::amazon_api` | Nothing calls them; flag for removal instead. |
| UI-only features (audit/admin.md §6: copy buttons, panel state, tours' steps, unsaved-change guards, device toggles, localStorage memory, per-page memory N1) | No server operation. The per-page choice is a UI preference; `list-products` takes `per_page` without storing it. |
| Front-end rendering on page view (redirects, link rewriting, GA tag, JSON-LD output, asset loading) | Happens for readers, not operations. Agents configure them via settings and **verify** them with `resolve-cloaked-link`, `inspect-post-links`, `get-schema-preview`, `render-display`. |
| Editor UI integrations (display modal, block sidebar, Classic button, Elementor widget, Rank Math analyser, location selector, command palette, core link search) | Human editor UIs. Their server operations are covered: product/group/table search (`list-*`), rendering (`render-display`), shortcode conversion (`parse-`/`build-shortcode`). Placing a display in a post is done with WordPress's post tools using `build-shortcode` output. |
| Extension pages added by helper plugins (N12) | Owned by the helper plugin. |
| `reset-intro-boxes` (bring back the Opportunities intro boxes) | A screen-only preference (Rupash, §0); nothing an agent needs to do. |

---

## 6. Coverage check

Every row below maps to a catalog entry. Numbers match the audit files.

### 6.1 REST (audit/rest.md, #1–#91)

| # | Endpoint | Ability |
|---|---|---|
| 1 | POST amazon/validate | `validate-amazon-credentials` |
| 2 | POST products/{id}/amazon/refresh | `refresh-product-amazon` |
| 3 | GET amazon/bulk-sync | `get-amazon-status` |
| 4 | POST amazon/bulk-sync | `start-amazon-bulk-sync` |
| 5 | POST notices/sitestripe/dismiss | `dismiss-notice` (sitestripe) |
| 6 | GET amazon/search | `search-amazon` |
| 7 | POST amazon/bulk-sync/dismiss | `dismiss-notice` (amazon_bulk_sync) |
| 8 | GET amazon-import | `get-amazon-status` |
| 9 | POST amazon-import/dismiss | `dismiss-notice` (amazon_import) |
| 10 | POST products/bulk | `start-bulk-add` |
| 11 | GET products/bulk | `get-bulk-add-status` |
| 12 | POST clicks | not exposed (5.10) |
| 13 | GET opportunities/content/export | `export-data` (content-opportunities) |
| 14 | GET dashboard/products | `list-products` + `get-dashboard-summary` |
| 15 | POST dashboard/views | `save-view` |
| 16 | DELETE dashboard/views/{id} | `delete-view` |
| 17 | GET dashboard/export | `export-data` (broken-links / out-of-stock), `list-link-issues` |
| 18 | POST display-preview | `preview-display` |
| 19 | POST editor/preview | `render-display` |
| 20 | GET editor/schema | `get-schema-preview` |
| 21 | POST editor/shortcode | `parse-shortcode` |
| 22 | POST editor/schema/rating | `set-product-fields` (`add_rating_field`) |
| 23 | GET fields/list | `list-fields` |
| 24 | GET fields | `list-fields` |
| 25 | POST fields | `create-field` |
| 26 | POST/PUT/PATCH fields/{id} | `update-field` |
| 27 | DELETE fields/{id} | `delete-field` |
| 28 | GET groups | `list-groups` |
| 29 | POST groups | `create-group` |
| 30 | POST/PUT/PATCH groups/{id} | `update-group` |
| 31 | DELETE groups/{id} | `delete-group` |
| 32 | POST groups/{id}/products | `add-group-products` |
| 33 | DELETE groups/{id}/products | `remove-group-products` |
| 34 | POST/PUT/PATCH groups/{id}/order | `set-group-products` |
| 35 | POST products/groups | `add-products-to-groups` |
| 36 | POST icons | `add-icon` |
| 37 | DELETE icons/{class} | `remove-icon` |
| 38 | GET jobs | `list-jobs` |
| 39 | POST jobs/run-due | `run-due-jobs` |
| 40 | GET link-index | `get-link-index-status` |
| 41 | POST link-index/rebuild | `rebuild-link-index` (scope all) |
| 42 | GET locations/{id}/preview | `preview-location` |
| 43 | GET products/{id}/locations | `list-product-locations` |
| 44–48 | GET opportunities/links, /domains, /domains/{d}/links, /content, /posts/{p}/links | `list-opportunities` (kind) |
| 49–50 | POST / DELETE opportunities/locations/{row}/dismiss | `set-opportunity-dismissed` |
| 51–52 | PUT / DELETE opportunities/locations/{row}/assignment | `assign-opportunity-product` |
| 53 | POST opportunities/intros/{box} | `dismiss-notice` (intro_*) |
| 54 | POST products/{id}/alerts/dismiss | `dismiss-product-alert` |
| 55–57 | POST, PUT, DELETE products/{id}/fields[/{field}] | `set-product-fields` |
| 58 | POST products/{id}/preview | `preview-product` |
| 59 | GET products | `list-products` |
| 60 | POST products | `create-products` |
| 61 | DELETE products | `trash-products` |
| 62 | POST/PUT/PATCH products/{id} | `update-product` |
| 63 | DELETE products/{id} | `delete-product` |
| 64 | POST products/{id}/repoint | `repoint-product` |
| 65 | GET products/export | `export-data` (products) |
| 66 | POST settings/link-defaults/apply | `apply-link-default-to-all` |
| 67 | POST settings/tabs/{tab} | `update-settings` (+ `validate-amazon-credentials` for the credential fields) |
| 68 | POST settings/display | `update-display-settings` |
| 69 | POST settings/display/reset | `reset-display-settings` |
| 70 | POST settings/tracking-id | `set-default-tracking-id` |
| 71 | POST setup/done | `dismiss-notice` (setup_wizard) |
| 72 | GET tables/{id}/preview | `preview-table` |
| 73 | POST tables/{id}/clone | `clone-table` |
| 74 | GET tables/{id}/locations | `list-table-locations` |
| 75 | PUT tables/{id}/order | `reorder-table` |
| 76 | POST …/fields/{f}/move | `move-table-field` |
| 77 | POST tables/{id}/groups | `add-table-row` |
| 78 | DELETE tables/{id}/groups/{g} | `remove-table-row` |
| 79 | POST tables/{id}/groups/{g}/fields | `add-table-row-field` |
| 80 | DELETE tables/{id}/groups/{g}/fields/{f} | `remove-table-row-field` |
| 81 | PUT tables/{id}/values/{p}/{f} | `set-table-cell` |
| 82 | POST tables/{id}/products | `add-table-products` |
| 83 | PATCH tables/{id}/products/{p} | `set-table-product-badge` |
| 84 | DELETE tables/{id}/products/{p} | `remove-table-product` |
| 85 | PATCH tables/{id} | `update-table` |
| 86 | DELETE tables/{id} | `delete-table` |
| 87 | POST tables | `create-table` |
| 88 | GET tables | `list-tables` |
| 89 | POST tour/done | `dismiss-notice` (dashboard_tour) |
| 90 | POST/PUT/PATCH products/{id}/variants | `set-product-variants` |
| 91 | core GET wp/v2/search (product link search) | `list-products` |

### 6.2 wp-admin actions (audit/admin.md)

- **About 131 of the 189 actions** call one of the REST endpoints above; audit/admin.md §2 names the endpoint for each, so each is covered through 6.1.
- **About 45** are browser-only (audit/admin.md §6: copy buttons, panel state, unsaved-change guards, device toggles…). They have no server operation and need no tool (5.10).
- The **13 actions not backed by REST:**

| # | Action | Ability |
|---|---|---|
| N1 | Dashboard per-page memory | `list-products` `per_page` (UI preference not stored, 5.10) |
| N2 | DB Status page (create/repair tables) | `get-system-status`, `repair-database` |
| N3 | `?reseteducation` | `reset-intro-boxes` |
| N4 | Setup first-visit redirect | UI only; setup state in `get-system-status`, `dismiss-notice` (setup_wizard) |
| N5 | "Edit in post" handoff | UI only; the location's post, URL and row in `list-opportunities` / `preview-location` |
| N6 | Classic editor link search | `list-products` |
| N7 | Broken-links notice count | `get-dashboard-summary` |
| N8 | Logs page | `get-logs` |
| N9 | Uninstall card: posts using Affibloom | `list-posts-using-affibloom` |
| N10 | Field page: products using it | `get-field` |
| N11 | Settings form refresh (JS) | n/a (`get-settings` reads values) |
| N12 | Helper-plugin pages | not exposed (5.10) |
| N13 | Link-detection choices | `get-settings` (allowed values) |

- **Screen reads** rendered only in PHP (Amazon API card, import card, current settings, field usage, uninstall list) → `get-amazon-status`, `get-settings`, `get-field`, `list-posts-using-affibloom`.
- **Every setting key** (audit/admin.md §4, audit/services.md §6.8) goes through `get-settings` / `update-settings`, `get-display-settings` / `update-display-settings`, or `validate-amazon-credentials`. This includes the hidden `import` tab and the support keys (`keep_original_domains`, `cron_interval`, `manual_process_limit`, `process_limit`, `fontawesome_svg`).
- **Every notice:**
  - dismissible ones → `dismiss-notice` or `dismiss-product-alert`
  - non-dismissible ones (update available, upgrade failed, link index building, broken links) → shown in `get-system-status` / `get-dashboard-summary`
  - the tracking-ID offer → `set-default-tracking-id`

### 6.3 WP-CLI (audit/runtime.md §1)

| Command | Ability |
|---|---|
| `amazon get <asin> [--raw --all --resources --country]` | `lookup-amazon-item` |
| `check-links --product` | `check-product-link` |
| `check-links --all` | `run-background-task` (link_check_pass) |
| `links rebuild` (all / `--post` / `--dry-run`) | `rebuild-link-index` (all runs in the background; one post runs inline) |
| `links status` | `get-link-index-status` |
| `links detect <url>` | `detect-affiliate-network` |
| `upgrade` | `run-upgrade` |

### 6.4 Cron (audit/runtime.md §2)

| Hook | Ability |
|---|---|
| `affibloom_amazon_bulk_sync` | `start-amazon-bulk-sync` (passes chain) |
| `affibloom_amazon_import` | `run-background-task` (amazon_import) |
| `affibloom_amazon_refresh`, `_pass` | `run-background-task` (price_refresh) |
| `affibloom_auto_detect`, `_daily` | `create-products-from-detected-links` |
| `affibloom_bulk_add` | `start-bulk-add` |
| `affibloom_daily` → link check start | `run-background-task` (link_check_pass) |
| `affibloom_daily` → click retention | `run-cleanup-task` (click_retention) |
| `affibloom_daily` → log prune | `run-cleanup-task` (log_prune) |
| `affibloom_link_check_batch` | part of link_check_pass |
| `affibloom_link_check_product` | `check-product-link` |
| `affibloom_genius_cleanup` | `run-background-task` (genius_cleanup) |
| `affibloom_link_index_start`, `_batch` | `rebuild-link-index` |
| `affibloom_link_index_daily` | `run-background-task` (link_index_daily) |
| `cron_interval` rescheduler, `admin_init` catch-ups | automatic; the interval is a setting (`update-settings`) |

### 6.5 Extension API (61 methods; audit/runtime.md §10)

| Methods | Ability |
|---|---|
| `version` | `get-system-status` |
| `check_product`, `update_product`, `product_fields` | `update-product` (dry_run), `get-product` |
| `settings`, `save_settings` | `get-settings`, `update-settings` |
| `display_settings`, `save_display` | `get-display-settings`, `update-display-settings` |
| `field_definitions`, `create_field`, `rename_field` | `list-fields`, `create-field`, `update-field` |
| `product_field_rows`, `set_product_field_rows` | `get-product`, `set-product-fields` |
| `groups`, `create_group`, `update_group`, `group_members`, `set_group_members` | `list-groups`, `create-group`, `update-group`, `get-group`, `set-group-products` |
| `amazon_product`, `import_amazon_product` | `lookup-amazon-item` (cached_only), `import-amazon-data` (migration) |
| `views`, `save_view` | `list-saved-views`, `save-view` |
| `tour_done`, `finish_tour` | `get-system-status`, `dismiss-notice` |
| `bulk_sync_pending`, `bulk_sync_dismissed`, `dismiss_bulk_sync` | `get-amazon-status`, `dismiss-notice` |
| `sitestripe_notice_dismissed`, `dismiss_sitestripe_notice` | `get-system-status`, `dismiss-notice` |
| `import_product` | `import-product` (migration) |
| `set_product_domain`, `product_domain`, `retire_product`, `date_product`, `set_product_address` | `migrate-product-meta` (migration); reads in `get-product` |
| `product_address`, `product_at_slug`, `product_with_link` | `get-product` (by slug / url) |
| `imported_clicks`, `import_clicks` | `get-click-report`, `import-clicks` (migration) |
| `product_variants`, `set_product_variants` | `get-product`, `set-product-variants` |
| `link_issue`, `import_link_issue`, `issue_dismissed_until`, `dismiss_issue` | `get-product`, `import-link-issue` (migration), `dismiss-product-alert` |
| `table`, `put_table` | `get-table`, `put-table` (migration) |
| `opportunity_dismissed`, `dismiss_opportunity` | `list-opportunities`, `set-opportunity-dismissed` |
| `block_for_shortcode` | `parse-shortcode` |
| `ai_text`, `store_ai_text` | `manage-ai-text` (migration) |
| `original_link`, `set_original_link` | `inspect-post-links`, `set-original-link` (migration) |
| `link_ties`, `tie_link`, `untie_link` | `inspect-post-links`, `assign-opportunity-product` (post+url) |
| `trash_product` | `trash-products` |
| `add_page`, `capability` | not exposed (5.10) |

### 6.6 Service reads with no REST route (audit/services.md §4.6)

All are covered:

| Read | Ability |
|---|---|
| a single product | `get-product` |
| a product's field rows | `get-product` |
| variants | `get-product` |
| issue / alerts | `get-product`, `list-link-issues` |
| Amazon data | `get-product`, `lookup-amazon-item` |
| settings | `get-settings` |
| display | `get-display-settings` |
| credentials state | `get-amazon-status` |
| a field and its usage | `get-field` |
| a group's members | `get-group` |
| saved views | `list-saved-views` |
| one table's data | `get-table` |
| tables as data | `list-tables` |
| logs | `get-logs` |
| dashboard counts | `get-dashboard-summary` |
| link-index stats | `get-link-index-status` |
| icons | `list-icons` |
| setup and tour state | `get-system-status` |
| clicks | `get-click-report` |
| quota left | `get-amazon-status` |

### 6.7 Front end, shortcodes, block (audit/runtime.md §3–5, §14)

| Item | Ability |
|---|---|
| Render any display | `render-display`, `preview-*` |
| Make shortcode / block markup | `build-shortcode` (all 62 / 42 attributes) |
| Read shortcode text | `parse-shortcode` |
| Cloaked redirect destination | `resolve-cloaked-link` |
| Rendered links, SiteStripe conversion, CSS / click-script loading | `inspect-post-links` |
| JSON-LD | `get-schema-preview` |
| Click statistics | `get-click-report` |
| GA, cloaking, disclosure, lazy-load and CSS behaviour | configured via `update-settings` / `update-display-settings` |

### 6.8 Developer hooks (audit/runtime.md §7)

These are not operations. Parity rule: abilities fire the same hooks because they go through the same services.

---

## 7. Implementation plan

Work happens in the Affibloom source repository, https://github.com/Rupashdas/Affibloom (answered by Rupash, 2026-12-18; `main` at `e8aa7f7` matches the audited 1.0.13 code). Phases 0–1 are planned task by task in [`../../plans/phase-a-ai-agents.md`](../../plans/phase-a-ai-agents.md), which moves three Phase 1 items to the tasks that first need them and says why.

Each phase ends with: tests passing, PHPCS clean with `--ignore-annotations` (the review team's way, per `AFFIBLOOM-REVIEW-HANDOFF.md`) and Plugin Check clean.

### Phase 0: Ground work (small)
1. Pin versions: WordPress 7.1.4+ (Abilities API with lifecycle filters), MCP Adapter ≥ 0.7.4 for the server features.
2. Add `wp ability` CLI (WP-CLI 3.0) and MCP Inspector to the dev setup.
3. Write the **coverage manifest** test first. It reads `Catalog` and checks that:
   - (a) every `register_rest_route` route + method appears in an ability's `covers` list or the explicit exclusion list
   - (b) every CLI subcommand does too
   - (c) every cron hook does too
   - (d) every `Extension\Api` public method does too
   - (e) every catalog name is unique and valid (`^[a-z0-9-]+/[a-z0-9-]+$`)

   The test fails until the plan is complete and fails again if someone later adds a route without an ability. This is what keeps it at "100%".

### Phase 1: Shared foundation
1. Promote the ~20 controller-only services to memoised getters in `Plugin.php` (no behaviour change).
2. Add `src/Interface/Abilities/` with `AbilitiesModule`, `Ability`, `Catalog`, `Permissions`, `Errors`; register the categories.
3. Move error mapping out of controllers into `Errors` and switch the controllers to it (REST answers unchanged; pinned by tests).
4. Add `AgentLog` (+ `LogType::Agent`) and `RateGuard`.
5. One end-to-end ability (`get-system-status`) proves registration, REST `wp-abilities/v1`, `wp ability run`, and (with the Adapter installed) the default server.

### Phase 2: Extract use cases from REST controllers
Do each row of the table in 4.2, one at a time:
- write characterization tests on the REST route first
- move the logic into the new service
- point the controller at it
- confirm the tests still pass

Order, so the riskiest go first:
1. `ProductSave`
2. `SettingsSave` (adds the keep-missing-switches mode)
3. `DashboardQuery`
4. `ProductView`
5. `ShortcodeCodec` (+ the new inverse)
6. `TableCellInput` / `TableView`
7. `OpportunityQueryBuilder`
8. the rest

### Phase 3: Abilities, in waves
Each ability gets PHPUnit tests for:
- schema accept and reject
- permission (allowed role, refused role)
- delegation (the service is called with cleaned input)
- output shape (validated against `output_schema`)
- error mapping

Plus one `wp ability run` smoke test.

| Wave | Abilities | Why this order |
|---|---|---|
| 3a Reads | every `list-*`, `get-*`, `preview-*`, `render-display`, `parse-shortcode`, `build-shortcode`, `get-schema-preview`, `resolve-cloaked-link`, `inspect-post-links`, `detect-affiliate-network`, `export-data`, `get-*-status`, `get-logs`, resources | Zero risk; agents can explore immediately |
| 3b Library writes | products (15), groups (9), fields (5), saved views, dismissals | Core everyday work |
| 3c Tables | 18 table abilities (revision handling) | Most intricate rules |
| 3d Content & opportunities | `set-opportunity-dismissed`, `assign-opportunity-product`, `create-products-from-detected-links` | Changes what readers see |
| 3e Amazon | search, lookup, refresh, bulk sync, credentials, tracking ID | Quota and secrets |
| 3f Settings | `update-settings`, display, icons, link defaults | Site-wide effects |
| 3g System & jobs | `RunNow`, background tasks, cleanup, repair, upgrade, link index, jobs | Operational |
| 3h Migration toolset | the 8 migration abilities + the opt-in setting | Off by default |

### Phase 4: MCP Adapter integration and the "AI agents" settings card
1. `McpServers`: the `affibloom` and `affibloom-admin` servers with transport gates, `requiresUserInteraction` on destructive tools, and tool lists from `Catalog`.
2. Make every non-migration ability public on the default server (`meta.mcp.public = true`, `show_in_rest = true`).
3. A new card under Settings → General → **AI agents** with:
   - whether MCP Adapter is active, with a link to install it from WordPress.org (no bundling, no auto-install)
   - the two endpoint URLs
   - a button that opens core's Application Passwords section on the user's profile
   - copyable setup snippets for Claude Code, Codex, Antigravity, OpenCode and the `@automattic/mcp-wordpress-remote` fallback (from audit/mcp-research.md §4)
   - the **Allow AI agents** switch and the migration-tools switch
4. Plain-permalink fallback (`?rest_route=`), and a note on Apache stripping `Authorization`.

### Phase 5: Verification
1. Coverage manifest test green (Phase 0).
2. MCP Inspector: list and call every tool on both servers and the default server, checking schemas and annotations.
3. **Real-client scenarios** in Claude Code, Codex, Antigravity and OpenCode, run against the Local site:
   - add three Amazon products by ASIN
   - group them
   - build a comparison table with a rating row
   - make the shortcode
   - inspect a post's links
   - monetize an opportunity
   - change a setting
   - check quota
   - trash and restore

   Check that destructive tools ask for confirmation and Codex "writes" approval prompts on writes only.
4. Security review: permission matrix test (administrator, editor, author with each Permission setting), secrets never in output or logs, quota guard, migration tools hidden when off.
5. WordPress.org compliance:
   - PHPCS `--ignore-annotations`, Plugin Check
   - readme: new "AI agents (MCP)" section and FAQ; no new external services (MCP Adapter is a separate plugin; Affibloom makes no new outbound calls)
   - `Tested up to`

### Phase 6: Docs and release
- `docs/mcp.md` (developer): the catalog with schemas, generated from `Catalog`.
- A user guide for connecting each client.
- Changelog entry and a version bump; build the zip as today, leaving out tests and dev files.

### Sizing
This is a project, not a small change.
- Roughly: 30 extracted or new services, 107 abilities, 2 MCP servers, 1 settings card, and tests for each.
- Phases 1–3a give agents read-only use of everything early. Phase 3b makes the everyday library work possible.

---

## 8. Decisions in this document

| Decision | Made by | Choice |
|---|---|---|
| Use the Abilities API + official MCP Adapter | Rupash | Yes |
| Coverage target | Rupash | 100% of features; exclusions only where 5.10 explains |
| Bundle the Adapter or depend on it | Claude → Rupash (§0) | Neither: Affibloom depends on **no** connector. Abilities register with none installed; any Abilities-API connector (Easy MCP, MCP Adapter, others) reaches them |
| Tool shape | Claude | One ability per user-meaningful operation (107), not per REST route |
| Servers | Rupash (§0) | None. Affibloom ships abilities only; servers, endpoints, toolsets and the setup card are removed |
| Partial-update meaning for settings | Claude | Missing switches are kept (Extension `import` semantics) |
| Admin-only setting keys from a non-admin agent | Claude | Refuse with an error instead of silently keeping (REST keeps its current silent behaviour) |
| Raw migration writes (incl. `import-product`) | Claude → Rupash (§0) | Ordinary abilities, `mcp.public`, no switch; `manage_options` only, `destructive` + `confirm: true`. Features reachable only there (stored AI texts, "use original URL", old slugs, product dates and domain, imported clicks, custom alert dismiss-until) count as covered |
| Agent access | Claude → Rupash (§0) | No site switch (removed, never released). Each ability's own permission decides, as on the screens |
| Quota reserve | Rupash (changed 2026-12-19) | No agent call uses the 864-call reserve: interactive and background spenders are refused at it, and only the screens and REST use it. Every `open_world` ability is limited to 30 calls a minute per user |
| Trash restore | Claude | Add `restore-products` (the only new feature), since agents could not otherwise undo a trash |
| Reader click beacon | Claude | Not exposed |
| Inserting displays into posts | Claude | Not in Affibloom; agents use WordPress post tools with `build-shortcode` output |
| Agent activity log | Claude | Existing Affibloom log files (`LogType::Agent`), always on |
| Permission oddities in REST (authors reading products, GET routes that write) | Claude | Abilities match the screens' permissions; GET-side writes are not copied |
| Connector | Rupash (§0) | Any connector that supports the Abilities API; tested with Easy MCP alone and MCP Adapter alone |
| Every ability public | Rupash (§0) | `show_in_rest` and `mcp.public` on all 106; `guide` and `shortcode-reference` are plain tools, not resources |
| Approval | Rupash (§0) | Never left to the connector: permission, schemas, annotations and `confirm: true` live in each ability |
| Write coverage | Rupash (§0) | All 59 writes plus the 8 migration abilities; only `reset-intro-boxes` stays out |
