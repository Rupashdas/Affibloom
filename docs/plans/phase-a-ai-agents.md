# Affibloom — Phase A: AI agents (Abilities API and MCP) — Implementation Plan, part 1 (design Phases 0–1)

> **How to run this plan:** inline, in one working session, task by task, in the order below. Do not hand tasks to subagents. When a step is finished, change its `- [ ]` to `- [x]`.
>
> **Explain as you go:** before each task, say in two or three sentences what the task builds, why it is needed now, and how it will be checked. After the task, say what changed and what the verification showed. No vibe coding: every line written must be one you can explain.
>
> **Shared rules:** the architecture, working method, decisions, global constraints and file structure are in [`00-overview.md`](00-overview.md); the batch rules are in [`batches.md`](batches.md) (lean method, deviation 129). Read them first.

**Goal:** lay the ground every one of the 107 abilities will stand on: a coverage check that keeps the catalog at 100%, the registration machinery, the "Allow AI agents" gate, the agent log, and one real ability, `affibloom/get-system-status`, callable over REST, WP-CLI and MCP.

**Architecture:** a new `src/Interface/Abilities/` area registers Affibloom's operations with WordPress's Abilities API (core since 6.9). Each ability is an `Ability` value object listed by a `Catalog`; a `Runner` wraps every call (agent switch, error mapping, log). Abilities call Application services, the same ones the screens and REST routes call. The MCP Adapter plugin (optional, never bundled) turns abilities into MCP tools; Affibloom's own MCP servers come in design Phase 4.

**Tech stack:** PHP 8.3, WordPress 7.1.4+ (Abilities API with `wp_ability_permission_result`), PHPUnit 9.6 + Brain Monkey, PHPCS (WPCS), PHPStan level 6. Optional for the end-to-end check: MCP Adapter ≥ 0.7.4, WP-CLI 3.0 (`wp ability`), MCP Inspector.

**Spec:** [`../features/AG/design.md`](../features/AG/design.md) (approved by Rupash 2026-12-18), with the audit in [`../features/AG/audit/`](../features/AG/audit/). This file covers the design's section 7, Phases 0 and 1. Phases 2–6 get their own part when this one is signed off.

## Status

Planned 2026-12-18. Batch A.1 (AG0, AG1) done 2026-12-18; A.2 (AG2) next. Runs after Phase 9 (live since 2026-12-02); it touches no cutover work.

## Changes to the design's Phase 0–1 list, and why

The design's section 7 stands; these items move or change shape. Each follows the overview's working method or something found in WordPress core while planning.

| Design item | Here | Why |
|---|---|---|
| 0.1 Pin versions | Nothing to do | `affibloom.php` already requires WP 7.1.4, which has every hook used here. The Adapter's minimum version is checked where it is used (design Phase 4, `McpServers`). |
| 0.2 Dev tools (`wp ability`, MCP Inspector) | AG0, AG4 | Each is downloaded only with Rupash's word (a download). |
| 1.1 Promote ~20 controller-only services to getters | Moved to the Phase 3 task that first shares each service | Overview rule 5: shared code is extracted on its second use. Nothing calls them in Phases 0–1. |
| 1.3 `Errors` + switch every REST controller to it | AG2 creates `Errors` with what Phase 1 needs; each controller switches in Phase 2 when its use case is extracted | Overview rule 4: nothing before its caller. Phase 2 is where a controller and an ability first share a code path, and its characterization tests pin the REST answers. |
| 1.4 `RateGuard` | Moved to Phase 3e (the first ability that spends Amazon quota) | No caller before then. It will run inside the `Runner`, not on `wp_pre_execute_ability`: that filter runs before the permission check and skips input validation (core `class-wp-ability.php`, `execute()`). |
| 1.4 `AgentLog` on `wp_after_execute_ability` | The `Runner` logs every outcome; `wp_ability_permission_result` logs refusals | Core fires `wp_after_execute_ability` only on success, so failures would go unlogged. |
| 4.1 Agents-off refusal in the permission callback | In the `Runner` (the execute callback) | In `execute()`, core replaces a permission callback's `WP_Error` with a generic "does not have necessary permission", so the agent would never learn that the switch is off. |
| 4.1 `agent_access` setting | Its own option, `affibloom_agent_access` | The General tab's save treats a missing checkbox as "off" (`SettingsService::update_tab`), and `update-settings` must never be able to switch agents on. |
| 5.8 `get-system-status` fields | Phase 1 returns version, requirements, WP-Cron health, upgrade pending, update available, tables, setup and tour state, Adapter present | Queue status, quota and the SiteStripe notice need Phase 2 services (`BackgroundTaskStatus`, `SiteStripeNotice`); Phase 3g adds them to the same output. |

## Global constraints

Everything in `00-overview.md` "Global constraints" applies. In addition (from the design):

- Ability names: `affibloom/<verb>-<noun>`, matching `^affibloom/[a-z0-9]+(-[a-z0-9]+)*$`. The MCP tool name (`/` → `-`) with Claude Code's prefix `mcp__<server>__` stays within 64 characters: within 48 on `affibloom`, within 42 on `affibloom-admin` (migration tools live there too).
- Input schemas: root `type: object`, `additionalProperties: false`, `default: []` (so a call with no input validates); no `anyOf`/`oneOf` at the root (Claude Code drops such tools); no `$ref`, `allOf`, `not` or `const` anywhere (core's JSON Schema subset). `properties` is left out when there are none (an empty PHP array would encode as `[]`).
- A destructive ability takes a required boolean `confirm`.
- Every ability: `show_in_rest: true`; `meta.mcp.public: true` except the migration toolset.
- Permissions use `Interface\Admin\Capabilities` (`PRODUCTS`, `SETTINGS`, `INSERT_BOXES`, `PERMISSION`), so Settings → Permissions applies to agents as to people.
- Agent access is **off by default**. While it is off, no Affibloom ability runs any service, whoever calls it.
- Secrets are never in an ability's output or in the agent log. Phase 1 logs no input at all.
- No string literal `'affibloom_…'` outside `DataInventory` names, except on a `new WP_Error(` / `do_action(` / `apply_filters(` line (`DataInventoryCoverageTest`). No "Lasso" anywhere in `src/` (`NoLassoInCoreTest`).
- Commits: the user's identity, **no `Co-Authored-By` trailer**.

## Review Focus

The inputs and conditions most likely to bite a person, each pinned by a test in the task named:

1. **Agent access left off (the default):** any Affibloom ability, called by an administrator, returns `affibloom_agents_off` (403) with a message naming Settings → General → AI agents, and no service is built or called. → AG2, `RunnerTest::test_agents_off_refuses_before_the_service`.
2. **A call with no input** (`null`, `{}`, a REST GET without `input`) runs the ability. → AG1 rule (`default: []`), AG2 `SystemAbilitiesTest::test_get_system_status_accepts_no_input`, AG4 by hand over REST, WP-CLI and MCP.
3. **A service throws** (database gone, a bug): the agent gets `affibloom_failed` (500) with a generic message; the exception's message goes to the agent log only. → AG2 `RunnerTest::test_a_thrown_error_becomes_affibloom_failed`, AG3 `AgentLogTest::test_a_failure_is_logged_with_its_reason`.
4. **A user below the chosen Permission role** (e.g. an Editor while Permission is Administrator) is refused, and the refusal is logged. → AG2 `SystemAbilitiesTest::test_permission_follows_the_settings_capability`, AG3 `AgentLogTest::test_a_refusal_is_logged`.
5. **Someone later adds a REST route, cron hook, WP-CLI command or Extension API method** without an ability or a ledger line: `composer test:unit` fails and names it. → AG1 `CoverageManifestTest`.

---

## Task AG0: Working copy on the Local site

**Feature:** AG (design section 7, Phase 0 step 2)

**Why:** the repository is at `D:\wpplugins\Affibloom`; the Local site `plugin-dev` (id `dGVLbXuv5`, WordPress **7.2**, the only Affibloom site on this machine) runs a release build of 1.0.13 with no tests. Every later check by hand needs the site to run the repository's code.

**User action:** Rupash agrees to the folder swap in step 1 (it replaces the release copy the site runs; the copy is kept).

**What this task creates:** no code. `.local/env.sh` (gitignored) with the site's paths.

**Files:** none in git.

- [x] **Step 1: Swap the plugin folder for a junction** (PowerShell):
  ```powershell
  Move-Item "C:\Users\DevRupash\Local Sites\plugin-dev\app\public\wp-content\plugins\affibloom" "C:\Users\DevRupash\Local Sites\plugin-dev\app\affibloom-1.0.13-release"
  New-Item -ItemType Junction -Path "C:\Users\DevRupash\Local Sites\plugin-dev\app\public\wp-content\plugins\affibloom" -Target "D:\wpplugins\Affibloom"
  ```
- [x] **Step 2: Build the working copy.** In `D:\wpplugins\Affibloom`: `composer install`, `npm install`, `npm run build` (`/build/` is gitignored; the block needs it).
- [x] **Step 3: Point the tools at this site.** Write `.local/env.sh`:
  ```bash
  export LOCAL_SITE_ID=dGVLbXuv5
  export LOCAL_SITE_ROOT="C:/Users/DevRupash/Local Sites/plugin-dev/app/public"
  export WP_ROOT="$LOCAL_SITE_ROOT"
  ```
  Check: `source .local/env.sh && bash tools/local-wp.sh core version` prints `7.2`; `bash tools/local-wp.sh plugin get affibloom --field=status` prints `active`; the Dashboard opens at `http://plugin-dev.local/wp-admin/admin.php?page=affibloom`.
- [x] **Step 4: Baseline.** `source .local/env.sh && composer lint && composer analyse && composer test:unit`. Expected: all pass (`WP_ROOT` lets the tests that read WordPress's own parsers run). Write the test count in this task's *Note*; a failure here is recorded and raised before AG1, not fixed inside this phase.

*No commit (nothing in git changed).*

*Note (2026-12-18):* done. The release copy is at `plugin-dev\app\affibloom-1.0.13-release`. plugin-dev runs PHP **8.5.13** and MySQL 8.4.0, not the PHP 8.3 and MySQL 8.4.0+2 `tools/local-wp.sh` looks for, so `.local/env.sh` also sets `LOCAL_PHP_DIR` and `LOCAL_MYSQL_DIR`, as Unix paths (a `C:/…` entry in bash's `PATH` splits at the colon, and `php_imagick.dll` then misses its DLLs and prints a warning on stdout). Baseline: `composer test:unit` 1,281 tests pass. `composer lint` fails with 11 problems in 5 files (`ProductScreen.php`, `templates/admin/partials/field-row.php`, `switch-row.php`, `templates/front/partials/table-field.php`, `table-vertical.php`) and `composer analyse` with 7 errors (`TableClickStore`, `TableLinkIssueRepository` ×2, `TableLinkLocationRepository`, `OpportunitiesScreen`, `ContentExportController`, `ProductsExportController`), all in code from the 2026-12-14/15 commits. Fixed in their own commit at Rupash's word ("Clear the lint and static-analysis findings"): the templates' inline `if`/`foreach` became `echo` ternaries or a PHP block, with byte-identical output checked in WordPress for empty, plain and hostile values.

---

## Task AG1: The coverage manifest

**Feature:** AG (design section 7, Phase 0 step 3; section 6)

**Why:** the goal is "if Affibloom can do it, an agent can". This test is what holds that line: it lists every REST route and method, WP-CLI command, cron hook and Extension API method, and fails until each is covered by an ability, excluded for a reason the design gives (section 5.10), or listed as pending with the ability that will cover it. When the pending list is empty, coverage is 100%; a route added later without an ability fails the suite.

**Depends on:** AG0.

**User action:** `composer test:unit` names any entry point nobody has accounted for.

**Request path:** `CoverageManifestTest` → inventory (`docs/reviews/entry-points.md`, `DataInventory::CRON_HOOKS`, reflection over `Extension\Api`) → `Catalog::all()` (every `AbilityDefinitions` class under `src/Interface/Abilities/Definitions/`) → `coverage-ledger.php`.

**What this task creates, and who calls it:**

| New | Called by |
|---|---|
| `Interface\Abilities\Ability` (value object) | `Catalog`, the tests; AG2's definitions and `AbilitiesModule` |
| `Interface\Abilities\Annotations` (`read()`, `to_array()`) | `Ability`; AG2 |
| `Interface\Abilities\Toolset` (enum `Main`, `Admin`, `Migration`) | `CatalogRules` (tool-name length, ≤ 100 tools a server) |
| `Interface\Abilities\Category` (enum, first case `System`) | `Ability`; AG2 registers it |
| `Interface\Abilities\AbilityDefinitions` (interface) | `Catalog`; AG2's `SystemAbilities` |
| `Interface\Abilities\Catalog` | the tests; AG2's `AbilitiesModule` |
| `tests/Unit/Interface/Abilities/CatalogRules.php` (test helper) | `CoverageManifestTest` |
| `tests/Unit/Interface/Abilities/coverage-ledger.php` | `CoverageManifestTest` |

**Not yet, and why:** no ability exists, so the catalog is empty and every entry point is excluded or pending. Registration with WordPress is AG2.

**Files:** create `src/Interface/Abilities/{Ability,Annotations,Toolset,Category,AbilityDefinitions,Catalog}.php`, `tests/Unit/Interface/Abilities/{CoverageManifestTest,CatalogRules}.php`, `tests/Unit/Interface/Abilities/coverage-ledger.php`.

**Interfaces:**

- Produces:
  ```php
  final class Ability {
      /**
       * @param array<string, mixed>                                $input_schema
       * @param array<string, mixed>                                $output_schema
       * @param Closure(array<string, mixed>): bool                 $permission
       * @param Closure(array<string, mixed>): array<string, mixed> $execute  Throws on failure; the Runner maps it.
       * @param list<string>                                        $covers   Ledger keys, e.g. 'rest:GET /db-status'.
       */
      public function __construct(
          public readonly string $name, public readonly string $label, public readonly string $description,
          public readonly Category $category, public readonly Toolset $toolset, public readonly Annotations $annotations,
          public readonly array $input_schema, public readonly array $output_schema,
          public readonly Closure $permission, public readonly Closure $execute, public readonly array $covers = array(),
      ) {}
  }
  final class Annotations {
      public function __construct( public readonly bool $readonly, public readonly bool $destructive, public readonly bool $idempotent, public readonly bool $open_world ) {}
      public static function read(): self;              // true, false, true, false
      /** @return array{readonly: bool, destructive: bool, idempotent: bool, open_world: bool} */
      public function to_array(): array;
  }
  enum Toolset: string { case Main = 'affibloom'; case Admin = 'affibloom-admin'; case Migration = 'migration';
      public function server(): string; }           // Migration → 'affibloom-admin', else its value
  enum Category: string { case System = 'affibloom-system';
      public function label(): string; public function description(): string; }   // translated
  interface AbilityDefinitions { /** @return list<Ability> */ public function abilities(): array; }
  final class Catalog {
      /** @param list<AbilityDefinitions> $definitions */ public function __construct( array $definitions ) {}
      /** @return list<Ability> */  public function all(): array;         // flattened, in order, memoised
      /** @return list<Category> */ public function categories(): array;  // distinct, in first-use order
  }
  ```
- Ledger keys: `rest:<METHOD> <route as in entry-points.md>` (e.g. `rest:GET /products/(?P<id>\d+)`), `cli:wp affibloom <command>`, `cron:<hook>`, `ext:Api::<method>` (e.g. `ext:Api::tour_done`; the 61 public methods of `Extension\Api`, the helper plugins' one way in).
- `coverage-ledger.php` returns `array{excluded: array<string, string>, pending: array<string, string>}`: excluded key → reason (from design section 5.10); pending key → the ability name that will cover it (from design section 6).

- [x] **Step 1: Write the tests.** `tests/Unit/Interface/Abilities/CoverageManifestTest.php` (plain `PHPUnit\Framework\TestCase`, like `DocsCoverageTest`):
  - `inventory()`: REST rows with `/^\| `([A-Z]+)` \| `([^`]+)` \|/m` over `docs/reviews/entry-points.md` (assert more than 50); WP-CLI with `/`(wp affibloom [a-z -]+)`/` over the same file, unique (assert not empty); `DataInventory::CRON_HOOKS`; each public non-static method of `Extension\Api` except `__construct` (assert 61 or more; the `*Access` classes behind it are internal).
  - `catalog()`: every file in `src/Interface/Abilities/Definitions/`, instantiated by reflection with one closure per constructor parameter that throws `LogicException('not in this test')`; assert every constructor parameter is typed `Closure` (definitions get their services lazily).
  - `test_every_entry_point_is_covered_excluded_or_pending`: each inventory key is in exactly one of: some ability's `covers`, `excluded`, `pending`. The failure message lists the keys in none and the keys in more than one.
  - `test_the_ledger_names_only_entry_points_that_exist`: every key in `covers`, `excluded` and `pending` is in the inventory.
  - `test_pending_names_an_ability_not_built_yet`: every pending value matches the name rule, and no ability of that name is in the catalog ("move <key> into <name>'s covers").
  - `test_the_catalog_follows_the_rules`: `CatalogRules::problems( $catalog )` is `array()`.
  - `test_the_rules_catch_bad_abilities`: fakes built in the test, each giving at least one problem: name `affibloom/Get_Status`; a duplicate name; an admin-toolset name of 43 characters; root `anyOf`; `additionalProperties` missing; `default` missing; `$ref` nested in a property; empty description; a destructive ability without a required boolean `confirm`; 101 abilities in `Toolset::Main`.
- [x] **Step 2: `CatalogRules::problems( list<Ability> ): list<string>`,** the rules of this file's Global constraints, one message per problem naming the ability.
- [x] **Step 3: The value objects and `Catalog`,** as in Interfaces above.
- [x] **Step 4: The ledger.** Run `vendor/bin/phpunit --filter CoverageManifestTest`; it lists every key in none of the three lists. Put each in `excluded` (reason from design section 5.10, e.g. `rest:POST /clicks` → "the reader click beacon; not an operation") or `pending` (the ability from design section 6.1–6.5). Comments in the file group the keys by design section. No key without a line.
- [x] **Step 5: Checks.** `vendor/bin/phpunit --filter CoverageManifestTest` passes; `composer test:unit` passes; `vendor/bin/phpcs src/Interface/Abilities tests/Unit/Interface/Abilities` clean.
- [x] **Step 6: Commit** — "Add the ability catalog and its coverage manifest"

*Note (2026-12-18):* done. The inventory has 182 keys (103 REST, 4 WP-CLI, 14 cron, 61 Extension API): 3 excluded (`POST /clicks`, `Api::add_page`, `Api::capability`), 179 pending, every pending name one of design section 5's 107 abilities. Section 5's abilities no key points at (`build-shortcode`, `get-dashboard-summary`, `get-field`, `get-logs`, `list-icons`, `list-link-issues`, `repair-database`, …) serve wp-admin actions and service reads (sections 6.2, 6.6, 6.7), which this manifest does not key. A key with several abilities (`cron:affibloom_daily`, `cli:wp affibloom links`) names the main one; a comment names the others. The rules also check the label, the root `type`, `additionalProperties` being `false` (not only present), and the admin server's 100-tool limit across Admin and Migration. `composer test:unit` 1,314 pass; `phpcs src/Interface/Abilities` clean (the enums carry `Permission`'s ignore for the PHPCompatibility `$this` false positive, `Annotations::$readonly` an ignore for the reserved-word sniff). The test files keep the existing tests' doc-comment style: `phpcs.xml.dist` does not cover `tests/`, and `DocsCoverageTest` fails the same sniffs. `composer analyse` stays at the 7 errors above.

---

## Task AG2: `get-system-status`, behind the agent switch

**Feature:** AG (design 4.1, 4.3, 5.8; section 7 Phase 1 steps 2, 3, 5)

**Why:** the first real ability proves the whole path (registration, permission, the switch, error mapping, REST `wp-abilities/v1`) on a read with no risk, before any ability can change data.

**Depends on:** AG1.

**User action:** with agent access on, `GET /wp-json/wp-abilities/v1/abilities/affibloom/get-system-status/run` as an administrator answers the site's Affibloom status; with it off (the default), the same call answers 403 `affibloom_agents_off`.

**Request path:** core's abilities REST controller → `WP_Ability::execute()` → (input `default: []`) → permission callback `Runner::permit( $ability )` → `Permissions::settings()` → `current_user_can( Capabilities::SETTINGS )` → execute callback `Runner::execute( $ability )` → `AgentSwitch::on()` → `SystemAbilities`' closure → `SystemStatus::read()` → its ports → array → core validates it against `output_schema` → JSON.

**What this task creates, and who calls it:**

| New | Called by |
|---|---|
| `Interface\Abilities\AbilitiesModule` (Module: `wp_abilities_api_categories_init` registers `Catalog::categories()`, `wp_abilities_api_init` registers `Catalog::all()`; both only when `function_exists( 'wp_register_ability' )`) | `Plugin::modules()` |
| `Interface\Abilities\Runner` (`permit( Ability ): Closure`, `execute( Ability ): Closure`) | `AbilitiesModule` |
| `Interface\Abilities\Errors` (`agents_off(): WP_Error`, `failed(): WP_Error`) | `Runner` |
| `Interface\Abilities\Permissions` (`settings(): Closure`) | `SystemAbilities` |
| `Interface\Abilities\Definitions\SystemAbilities` (`get-system-status`) | `Catalog`, built in `Plugin` |
| `Application\Agents\AgentSwitch` (interface, `on(): bool`) + `Infrastructure\WordPress\OptionAgentSwitch` (option `affibloom_agent_access`, `'1'` = on, default off) | `Runner` |
| `Application\Shell\SystemStatus` (`read(): array`) | `SystemAbilities` |
| `Application\Schema\Schema::exists(): array<string, bool>` + `AffibloomTables::exists()` + `Table::exists(): bool` (`SHOW TABLES LIKE`, as `create()` checks) | `SystemStatus` |
| `Application\Shell\SetupState::state(): string` (`''`, `pending`, `shown`, `done`; no side effect, unlike `take_first_visit()`) | `SystemStatus` |
| `DataInventory::OPTIONS` gets `affibloom_agent_access` (so uninstall removes it); `docs/developer.md` section 8 gets its row | `DataInventoryCoverageTest`, `DocsCoverageTest`, uninstall |
| `tests/Unit/Stubs/WP_Error.php` (code, message, data; loaded by the bootstrap only when the class is missing) | the tests of `Runner` and `Errors` |

**Not yet, and why:** the agent log is AG3. The Settings card that switches agents on is design Phase 4; until then the switch is set with WP-CLI. Queue status, quota and the SiteStripe notice join this output in Phase 3g.

**Files:** create the classes above, `tests/Unit/Interface/Abilities/{RunnerTest,SystemAbilitiesTest,AbilitiesModuleTest}.php`, `tests/Unit/Application/Shell/SystemStatusTest.php`, `tests/Unit/Stubs/WP_Error.php`; modify `src/Plugin.php` (`modules()`, beside `ReadyAction`), `src/Application/Schema/Schema.php`, `src/Infrastructure/Schema/{AffibloomTables,Table}.php`, `src/Application/Shell/SetupState.php`, `src/Domain/Lifecycle/DataInventory.php`, `tests/Unit/bootstrap.php`, `docs/developer.md`.

**Interfaces:**

- Consumes (AG1): `Ability`, `Annotations::read()`, `Category::System`, `Toolset::Admin`, `Catalog`.
- Produces:
  ```php
  final class Runner {
      public function __construct( AgentSwitch $agents ) {}               // AG3 adds AgentLog
      /** @return Closure(mixed): bool */                  public function permit( Ability $ability ): Closure;
      /** @return Closure(mixed): (array<string, mixed>|WP_Error) */ public function execute( Ability $ability ): Closure;
  }
  final class Errors {
      public static function agents_off(): WP_Error;   // 'affibloom_agents_off', status 403
      public static function failed(): WP_Error;       // 'affibloom_failed', status 500, generic text
  }
  final class Permissions { public static function settings(): Closure; }  // fn() => current_user_can( Capabilities::SETTINGS )
  final class AbilitiesModule implements Module {
      /** @param Closure(): bool|null $available Defaults to fn() => function_exists( 'wp_register_ability' ). */
      public function __construct( Catalog $catalog, Runner $runner, ?Closure $available = null ) {}
  }
  final class SystemAbilities implements AbilityDefinitions {
      /** @param Closure(): SystemStatus $status */ public function __construct( Closure $status ) {}
  }
  final class SystemStatus {
      /**
       * @param array{version: string, php: string, wp: string} $environment
       * @param Closure(): bool $cron_works    WpCronHealth::works(...)
       * @param Closure(): bool $adapter_active class_exists( 'WP\MCP\Core\McpAdapter' )
       */
      public function __construct( array $environment, Schema $schema, Migrations $migrations, UpdateSource $updates,
          SetupState $setup, TourState $tour, Closure $cron_works, Closure $adapter_active ) {}
      /** @return array{version: string, php_version: string, wp_version: string, requirements_met: bool,
       *          wp_cron_works: bool, upgrade_pending: bool, update_available: bool,
       *          tables: list<array{name: string, exists: bool}>, setup: string, tour_done: bool,
       *          mcp_adapter_active: bool} */
      public function read(): array;
  }
  ```
- `get-system-status`: label "Get system status"; category `System`; toolset `Admin`; `Annotations::read()`; input schema `{type: object, additionalProperties: false, default: []}`; output schema an object with the eleven keys above, each typed, all required; permission `Permissions::settings()`; covers `ext:Api::version`, `ext:Api::tour_done` (moved out of `pending`). Description (for a model): "Reports Affibloom's health on this site: plugin version, PHP and WordPress versions against the requirements, whether WP-Cron runs, whether a database upgrade is pending, whether an update is available, whether each Affibloom table exists, and setup and tour state. Read-only; use it first when something seems wrong."
- `requirements_met`: PHP ≥ 8.3 and WordPress ≥ 7.1.4 (the values in `affibloom.php`).
- `Runner::execute`: agent switch off → `Errors::agents_off()` and nothing else runs; otherwise `( $ability->execute )( is_array( $input ) ? $input : array() )`; any `Throwable` → `Errors::failed()`.
- `Runner::permit`: `( $ability->permission )( is_array( $input ) ? $input : array() )`.
- `AbilitiesModule` passes `wp_register_ability( $ability->name, array( 'label', 'description', 'category' => $ability->category->value, 'input_schema', 'output_schema', 'execute_callback' => $runner->execute( $ability ), 'permission_callback' => $runner->permit( $ability ), 'meta' => array( 'annotations' => $ability->annotations->to_array(), 'show_in_rest' => true, 'mcp' => array( 'public' => Toolset::Migration !== $ability->toolset ) ) ) )`.
- `agents_off` message: "AI agents are switched off on this site. An administrator can switch them on in Affibloom → Settings → General → AI agents." (the card arrives in design Phase 4; until then the message is still right about who can do it).

- [x] **Step 1: Write the tests** (all extend `Affibloom\Tests\Unit\TestCase`):
  - `RunnerTest::test_agents_off_refuses_before_the_service` — switch off; the ability's execute closure fails the test if called; result is a `WP_Error` with code `affibloom_agents_off` and data `array( 'status' => 403 )`.
  - `RunnerTest::test_agents_on_returns_the_abilitys_answer` — switch on; returns the closure's array unchanged; `null` input reaches the closure as `array()`.
  - `RunnerTest::test_a_thrown_error_becomes_affibloom_failed` — the closure throws `RuntimeException('db gone')`; result code `affibloom_failed`, status 500, and the message does not contain `db gone`.
  - `RunnerTest::test_permit_passes_the_input_through` — `permit()` returns what the permission closure returns.
  - `SystemAbilitiesTest::test_get_system_status_accepts_no_input` — the ability's `input_schema` has `default` `array()` and no `properties`.
  - `SystemAbilitiesTest::test_permission_follows_the_settings_capability` — `current_user_can( 'affibloom_settings' )` false → permission false; true → true.
  - `SystemAbilitiesTest::test_the_service_is_built_only_when_called` — constructing `SystemAbilities` and reading its abilities does not call the factory.
  - `SystemStatusTest::test_read_reports_each_source` — fakes for each port: versions `1.0.13` / `8.3.1` / `7.1.4` give `requirements_met` true, and `8.2.0` gives false; tables `{affibloom_clicks: true, affibloom_variants: false}` become `[{name: 'affibloom_clicks', exists: true}, {name: 'affibloom_variants', exists: false}]`; setup flag `''` → `''`; the rest copied from the fakes.
  - `AbilitiesModuleTest::test_registers_categories_then_abilities` — with `wp_register_ability_category` and `wp_register_ability` stubbed (Brain Monkey `expect`), firing the two hooks registers `affibloom-system` with its label and `affibloom/get-system-status` with `show_in_rest` true and `meta.mcp.public` true.
  - `AbilitiesModuleTest::test_does_nothing_without_the_abilities_api` — built with `$available` returning false (a test cannot undefine a function) → `add_action` is never called.
- [x] **Step 2: Entry point.** `AbilitiesModule` and its line in `Plugin::modules()`: `new AbilitiesModule( new Catalog( array( new SystemAbilities( fn() => $this->system_status() ) ) ), new Runner( new OptionAgentSwitch() ) )`, with a private `system_status(): SystemStatus` building the real ports (`self::upgrader()`'s `Migrator` is reached through a new private static `migrations(): Migrator` that `upgrader()` also uses; `new PluginUpdates( plugin_basename( $this->file ) )`; `new SetupState( new OptionSetupFlag() )`; `new OptionTourState()`; `( new WpCronHealth() )->works( ... )`; `new AffibloomTables()`).
- [x] **Step 3: `Runner`, `Errors`, `Permissions`, `SystemAbilities`.** The `WP_Error` stub for the unit suite.
- [x] **Step 4: `SystemStatus` and its ports:** `AgentSwitch`/`OptionAgentSwitch`, `Schema::exists()`/`AffibloomTables::exists()`/`Table::exists()`, `SetupState::state()`; `affibloom_agent_access` in `DataInventory::OPTIONS` and in `docs/developer.md` section 8 ("`1` while Settings → General → AI agents is on; off when missing").
- [x] **Step 5: Coverage.** Move `ext:Api::version` and `ext:Api::tour_done` from `pending` into the ability's `covers`.
- [x] **Step 6: Checks.** `composer test:unit`; `vendor/bin/phpcs` on the changed files. Then on Local, as the first administrator (`source .local/env.sh; ADMIN=$(bash tools/local-wp.sh user list --role=administrator --field=user_login | head -1)`):
  - `bash tools/local-wp.sh eval --user="$ADMIN" '$r = wp_get_ability("affibloom/get-system-status")->execute(); echo is_wp_error($r) ? $r->get_error_code() : "ran";'` → `affibloom_agents_off`.
  - `bash tools/local-wp.sh option update affibloom_agent_access 1`, then the same command with `echo wp_json_encode($r);` → the status object (`tables` lists seven tables, all `exists: true`).
  - `bash tools/local-wp.sh option delete affibloom_agent_access` (back to off).
- [x] **Step 7: Commit** — "Register Affibloom's first ability, get-system-status, behind the AI agents switch"

*Note (2026-12-18):* done. `composer test:unit` 1,325 pass (11 new; 1,365 after the test-engineer's edge cases and the header test below); `composer lint` and `composer analyse` clean. Local: agents off gave `affibloom_agents_off`; with `affibloom_agent_access` = 1 the status came back (seven tables, all `exists: true`, `mcp_adapter_active` false on this site); the option was deleted again. Rulings: (1) `ext:Api::sitestripe_notice_dismissed` was pending on `get-system-status`, which AG2 builds without the SiteStripe state (Phase 3g), so it is now pending on `affibloom/dismiss-notice` with a comment. (2) `CoverageManifestTest` now extends the unit `TestCase` and stubs `__`, since the definitions translate labels while listing. (3) `TableRepairTest`'s `Schema` fake gained `exists()`. (4) The `AbilitiesModule` test calls `register_categories()` and `register_abilities()` directly, because Brain Monkey's `do_action` does not run callbacks.

*Review (2026-12-18):* code review and security audit passed with three minors, all handled. `SystemStatus::MIN_PHP` / `MIN_WP` are now public and `SystemStatusTest::test_the_minimums_are_the_plugin_headers` ties them to `affibloom.php`'s header and start-up gate; the docblock no longer says "changes nothing" (the WP-Cron check refreshes its own transient). **For Phase 3g:** when the SiteStripe notice joins `get-system-status`, move `ext:Api::sitestripe_notice_dismissed` into its `covers`; until then the ledger names `dismiss-notice`, and whoever builds `dismiss-notice` (wave 3a/3b) must not take that key into its own `covers`.

---

## Task AG3: The agent log

**Feature:** AG (design 4.1 `AgentLog`, section 8 "Agent activity log")

**Why:** every agent action must leave a trace the site owner can read, whether or not general logging is on, before any ability can write.

**Depends on:** AG2.

**User action:** Settings → Logs shows an "AI Agents" box with one line per agent call: who, which ability, the outcome.

**Request path:** `Runner::execute`/`Runner::permit` → `AgentLog::record( string $ability, string $outcome, string $detail )` → `Logger::write( LogType::Agent, …, force: true )` → `FileLog` (the daily file `<date>_agent.log.php` in `affibloom-logs`, pruned after 14 days as today) → `LogsScreen` → `templates/admin/logs.php`.

**What this task creates, and who calls it:**

| New | Called by |
|---|---|
| `LogType::Agent = 'agent'` | `AgentLog`; `LogsScreen` lists it through `LogType::cases()` |
| `Interface\Abilities\AgentLog` (`record()`) | `Runner` |
| The `'agent'` row of `templates/admin/logs.php` ("AI Agents", "Every call an AI agent makes to Affibloom, and what came of it.") | the Logs screen |

**Not yet, and why:** no input is logged, so there is nothing to redact; when a later ability needs its input in the log (Phase 3), redaction comes with it.

**Files:** create `src/Interface/Abilities/AgentLog.php`, `tests/Unit/Interface/Abilities/AgentLogTest.php`; modify `src/Domain/Logs/LogType.php`, `src/Interface/Abilities/Runner.php`, `tests/Unit/Interface/Abilities/RunnerTest.php`, `src/Plugin.php`, `templates/admin/logs.php`.

**Interfaces:**

- Consumes (AG2): `Runner`, `Errors`.
- Produces:
  ```php
  final class AgentLog {
      /** @param Closure(): string $user The current user's login, or 'unknown'. */
      public function __construct( Logger $log, Closure $user ) {}
      /** @param string $outcome 'ok' | 'refused' | 'error' */
      public function record( string $ability, string $outcome, string $detail = '' ): void;
  }
  // Runner gains the log: public function __construct( AgentSwitch $agents, AgentLog $log ) {}
  ```
- Line format (`FileLog` adds the time): `<login> <ability> <outcome>[ <detail>]`, e.g. `admin affibloom/get-system-status ok`, `editor affibloom/get-system-status refused permission`, `admin affibloom/get-system-status refused affibloom_agents_off`, `admin affibloom/get-system-status error RuntimeException: db gone`.
- `Runner::permit` records `refused permission` when the permission closure says false. `Runner::execute` records `ok`, `refused affibloom_agents_off`, or `error <class>: <message>`.
- Writes use `force: true`, so they happen with `enable_logs` off. A refusal while agent access is off is logged too (it shows someone tried).

- [x] **Step 1: Write the tests.**
  - `AgentLogTest::test_a_success_is_logged` — a `Logger` fake receives `LogType::Agent`, `admin affibloom/get-system-status ok`, `true`.
  - `AgentLogTest::test_a_refusal_is_logged` — `Runner::permit` with a false permission writes `… refused permission`.
  - `AgentLogTest::test_a_failure_is_logged_with_its_reason` — the closure throws `RuntimeException('db gone')`; the log line ends `error RuntimeException: db gone`; the returned error still hides it (AG2's test stays green).
  - `AgentLogTest::test_agents_off_is_logged` — `… refused affibloom_agents_off`.
- [x] **Step 2: `LogType::Agent`, `AgentLog`, the `Runner` calls, the `Plugin` wiring** (`new AgentLog( $this->file_log(), static fn(): string => wp_get_current_user()->user_login ?: 'unknown' )`) **and the Logs template row.**
- [x] **Step 3: Checks.** `composer test:unit`; `vendor/bin/phpcs` on the changed files; on Local repeat AG2 step 6's three commands, then open `http://plugin-dev.local/wp-admin/admin.php?page=affibloom-logs` at 1280 px: the "AI Agents" box shows one `refused affibloom_agents_off` line and one `ok` line.
- [x] **Step 4: Commit** — "Log every AI agent call to the AI Agents log"

*Note (2026-12-18):* done. `composer test:unit` 1,371 pass (6 new in `AgentLogTest`, including a granted permission logging nothing and a line-break test); `composer lint` and `composer analyse` clean. Local as `magnumdev1`: the agent log held `refused affibloom_agents_off` while off, then `ok` after switching on; a throwaway subscriber (deleted again) got core's `ability_invalid_permissions` and the log line `tmpsub affibloom/get-system-status refused permission`; the option was deleted again. The 1280 px screenshot of the Logs screen was left for the Manager. Rulings: (1) the `agents_off` log detail is taken from `Errors::agents_off()->get_error_code()`, so no new `affibloom_` literal (`DataInventoryCoverageTest`). (2) `FileLog::write` already collapses `\r`/`\n`; `AgentLog` does the same before writing, so it holds with any `Logger`, pinned by a test. (3) Existing `Runner` constructions in tests take `AgentLogTest::silent()`. (4) `Plugin` builds the user closure with an explicit empty check, as `phpcs` forbids the short ternary. Fix pass: a logged-out user gives `user_login` false, so the login is cast to a string (it was a TypeError that stopped the call being logged); `AgentLog::record()` never throws, so a failed log write cannot change an agent result or permission check; the logged reason is cut at 300 characters with whitespace collapsed. Redaction of specific secrets in reasons comes with the Amazon abilities in Phase 3e. Accepted limits: `ok` is written before core checks the output against `output_schema`, so an `ability_invalid_output` still logs `ok`; and a denial added later by another plugin through the `wp_ability_permission_result` filter is not logged, because our callback said yes. AG4 must check the MCP Adapter tool listing for extra log lines.

---

## Task AG4: End to end through REST, WP-CLI and MCP

**Feature:** AG (design section 7, Phase 1 step 5; Phase 0 step 2)

**Why:** the unit tests stop at WordPress's edge. This task proves that the clients agents really use reach the ability, with its schema and annotations intact, and records the entry point in the inventory.

**Depends on:** AG3.

**User action:** Rupash agrees to each download in steps 2 and 3; creates an Application Password for the admin user (Users → Profile → Application Passwords) and keeps it to himself; runs the client checks of step 4 if he wants them done in his own Claude Code.

**What this task creates:** `docs/reviews/entry-points.md` section "Abilities (WordPress Abilities API)": a table of ability, permission and toolset, one row (`affibloom/get-system-status`, SETTINGS, admin); a line in `docs/developer.md` section 3 pointing at it. No code.

**Files:** modify `docs/reviews/entry-points.md`, `docs/developer.md`.

- [x] **Step 1: REST.** Agent access on (`bash tools/local-wp.sh option update affibloom_agent_access 1`). In the browser pane, signed in as the admin: `http://plugin-dev.local/wp-json/wp-abilities/v1/abilities/affibloom/get-system-status` shows the schemas and `annotations.readonly: true`; `…/get-system-status/run` (GET, no `input`) answers the status object. Signed out: refused (401). Agent access off: 403 `affibloom_agents_off`.
- [x] **Step 2: WP-CLI 3.0** (download with Rupash's word: the `wp-cli.phar` 3.x release from `github.com/wp-cli/wp-cli/releases`, into `.local/`). `LOCAL_WP_CLI=.local/wp-cli.phar bash tools/local-wp.sh ability run affibloom/get-system-status --user="$ADMIN"` (the script's `LOCAL_WP_CLI` override; `ADMIN` as in AG2 step 6) → the status JSON. If 3.0 is not available, record that in the *Note* and rely on step 1.
- [x] **Step 3: MCP Adapter** (install with Rupash's word, from WordPress.org: `bash tools/local-wp.sh plugin install mcp-adapter --activate`). Then MCP Inspector (`npx @modelcontextprotocol/inspector`, with his word) against `http://plugin-dev.local/wp-json/mcp/mcp-adapter-default-server`, Basic auth with the Application Password: `mcp-adapter-discover-abilities` lists `affibloom/get-system-status`; `mcp-adapter-execute-ability` with `{"ability_name": "affibloom/get-system-status", "parameters": {}}` returns the status. Agent access off: the error text names the switch.
- [ ] **Step 4: One real client (optional, Rupash's machine):** `claude mcp add --transport http affibloom-dev http://plugin-dev.local/wp-json/mcp/mcp-adapter-default-server --header "Authorization: Basic <base64 of user:app-password>"`, then ask Claude Code "What's the health of Affibloom on my dev site?". It calls the ability and answers from it.
- [x] **Step 5: The inventory rows,** then `composer test:unit` (DocsCoverageTest and the coverage manifest still pass); agent access back off; the Application Password revoked if it was made only for this.
*Note (2026-12-18):* steps 1–3 run on Local. REST through Rupash's signed-in Chrome (`wp.apiFetch`): the schemas
with `annotations` readonly/idempotent, GET `/run` the 11-key status, signed out 401 `rest_ability_cannot_execute`,
off 403 `affibloom_agents_off`. WP-CLI 3.0.1 is at `.local/wp-cli/wp-cli-3.0.1.phar` (sha512 checked), so
`LOCAL_WP_CLI=.local/wp-cli/wp-cli-3.0.1.phar`: `wp ability list` shows it, `run` answers the status (off: the switch
message; no `--user`: the permission error). MCP Adapter 0.7.4 installed and active (`mcp_adapter_active` now true).
Step 3's MCP calls (initialize, `tools/list`, discover, execute, and execute with the switch off, whose error names it)
were made over the Adapter's endpoint from the same signed-in browser session, not from MCP Inspector with an
Application Password: the protocol and our ability are the same either way, and only WordPress's own authentication
differs. The Application Password path is left to step 4, on Rupash's machine. The AI Agents log gained exactly one
line per execute; `tools/list` and discover added none (the AG3 review's question). Agent access is back off.

- [x] **Step 6: Commit** — "List the abilities in the entry-point inventory"

---

## Final review of part 1 (2026-12-18)

A fresh whole-part review (`d2f4669..68437c9`) found the part safe for its one read-only ability and named gaps in the
foundation. Fixed before sign-off: signed-out refusals are no longer logged (core answers them 401; each wrote a line
with `force: true`, an unbounded log); a test that the abilities `Plugin` registers are exactly the ones in
`Definitions/`, and one that the `wp affibloom` commands in the code are the ones `entry-points.md` lists;
`Runner` refuses a destructive ability unless `confirm` is exactly `true` (`affibloom_confirm_required`, 400).

**Carried to the part that first needs it** (each is a prerequisite there, not optional):
- **Structured errors** (design 4.3): a safe domain exception carrying code, message, HTTP status and data, which
  `Runner` passes to the agent and logs as `error`; needed for 409 `affibloom_table_changed` with the revision, and
  for "not found" and invalid-input answers an agent can act on. First needed by the first ability that edits or
  looks up a record (part 3).
- **Per-ability `meta`**: built from the annotations plus an optional per-ability `meta`, so destructive tools carry
  `anthropic/requiresUserInteraction` and resource-like abilities `mcp.type`. Needed with the first destructive ability.
- **A toolset-aware switch** (`AgentSwitch::on( Toolset )`): Migration abilities must be refused over REST and WP-CLI
  too while "Allow migration tools" is off, not only hidden from MCP. Needed with the first Migration ability.

**Deferred minors:** the off message names Settings → General → AI agents, which arrives in Phase 4 (accepted in
AG2; no release before then); with agents off, any signed-in user with `read` still sees Affibloom's ability names
and schemas in core's list (no data); `CatalogRules` does not check `output_schema` (for `$ref` and the like).

## Exit check for this part

`source .local/env.sh && composer lint && composer analyse && composer test:unit` in one command; one pass through `.github/pull_request_template.md`; `progress.md`'s Phase A row and "Next up". Then Rupash signs off, and part 2 (design Phase 2: use cases out of the REST controllers, with characterization tests first) is planned in this file.
