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

Part 1 (AG0–AG4) done and signed off 2026-12-18. Part 2 (AG5–AG27, the 38 read abilities) built 2026-12-18 (`238e465..1efa752`): every batch tested, reviewed and audited, whole-part review fixes done. On 2026-12-18 Rupash made the integration connector-neutral (design section 0): no Affibloom MCP servers, every ability usable through any Abilities-API connector. AG27 step 3 is replaced by part 3's end-to-end task (AG57). **Part 3 (AG28–AG58: cleanup, the 67 writes and the Migrator check) was approved by Rupash on 2026-12-18 and is being built batch by batch; he reviews each batch before the next starts.** Runs after Phase 9 (live since 2026-12-02); it touches no cutover work.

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
- [ ] **Step 4: One real client (optional, Rupash's machine):** `claude mcp add --transport http affibloom-dev "http://plugin-dev.local/?rest_route=/mcp/mcp-adapter-default-server" --header "Authorization: Basic <base64 of user:app-password>"`, then ask Claude Code "What's the health of Affibloom on my dev site?". It calls the ability and answers from it.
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

---

# Part 2: the read-only abilities, each with the service it needs (design Phases 2 and 3a)

> **How to run this part:** Manager–Worker (Rupash, 2026-12-18): one `implementer` per task, in order (every task edits `src/Plugin.php`, so tasks never run side by side); after each batch a `test-engineer`, then `code-reviewer` and `wp-security-auditor` in parallel; at most two fix rounds; the Manager checks each report and runs the commands itself. This replaces part 1's "inline, no subagents" note. Every other shared rule above still applies.

**Goal:** an agent can read everything Affibloom knows (products, groups, fields, tables, displays, opportunities, reports, settings, Amazon status, logs) through 38 read-only abilities, each calling the same service the screen or REST route uses.

**Architecture:** each task takes one entry point's logic out of a REST controller, screen or front-end class into a service, **pins the current answer with characterization tests first**, points the old caller at the service, then adds the ability that is the service's second caller. Rupash chose this pairing over the design's "all extractions first" order (2026-12-18): it follows overview rules 4 and 5, and agents gain abilities task by task.

**Spec:** design sections 4.2, 4.3, 5.1–5.8 (the R rows), 7 (Phases 2 and 3a). Code maps behind this part: four explorer reports (2026-12-18), summarised in the rulings below.

## Changes to the design for part 2, and why

| Design says | Here | Why |
|---|---|---|
| Phase 2 extracts every service, then Phase 3 adds abilities | Each extraction is paired with its ability; part 2 = the 3a reads | Rupash's choice. The riskiest extractions (`ProductSave`, `SettingsSave`) come with their write abilities in part 3. |
| 3a includes `lookup-amazon-item` | Part 3e | It spends Amazon quota; `RateGuard` arrives there. |
| `get-system-status` gains queue, quota and SiteStripe state | Part 3g, unchanged | As planned in part 1. |
| Services in `Application/` | Preview and render builders live in `src/Interface/Preview/` | They need `BoxHtml`, `BoxAssets`, `IconStyles` (Interface/Front). The REST controller and the ability are both Interface callers, so nothing points outward. |
| `Tables/TableView` | `Tables/TableData` | `Domain\Table\TableView` (layout enum) already exists. |
| `Exports/CsvBuilder` for three exports | Only the products export moves (`CsvBuilder`) | `IssueLinksExport::rows` and `ContentExport::rows` are already Application services that guard cells. |
| Every list takes `per_page` up to 50 | Lists whose query has a fixed page size (opportunities 10, product locations 10, group members, field products 10, table places 6) keep it and report `per_page`; the others take `per_page` 1–50 | Changing five fixed-size SQL queries is a behaviour change on the screens; a smaller page only means more calls. Revisit if agents struggle. |
| `get-product` by `id`, `url`, `slug` or `asin` | Optional properties, "exactly one" checked in the callback (400 `affibloom_invalid_input`) | A root `oneOf` makes Claude Code drop the tool (global constraint). |
| `list-products` permission IB with basic columns | P only | The Dashboard route is P. Authors' product search (`GET /products`) stays an editor feature. |
| `list-opportunities` rows carry dismissed state | Dismissed links are left out, as on the screen | The query filters `is_ignored = 0`; an include-dismissed option comes with `set-opportunity-dismissed` (3d). |
| `inspect-post-links` P | P and `edit_post` on the post | It reads a post's rendered links; the same rule as `get-schema-preview` for a post. |
| Structured errors, per-ability `meta` (part 1 final review) | AG5 (errors), AG14 (meta) | Their first callers: `get-group` not found, the `shortcode-reference` resource. |

**Reads that write or wake today**, and what the ability does:

| Today | Ability |
|---|---|
| `BulkAddService::progress()` dispatches the job | New `status()` without dispatch; `progress()` = `status()` + dispatch (REST unchanged) |
| `BulkSyncService::status()` dispatches the job | New `peek()` without dispatch, the same split |
| `ProductService::get` renames a product named "Amazon" to its stored name | Accepted: a one-time repair the screen also triggers; noted in the ability's description |
| `IconService::all()` stores the site-CSS icon set on first call | Accepted: once per site, as the Display tab does |
| `BoxAssets::late_enqueue`, `AffibloomShortcode::$drawn` during a render | Harmless under REST (the request ends); the preview payload comes from `BoxAssets` helpers, never `wp_styles` |

## Global constraints (part 2, in addition to part 1's)

- **Characterization first.** Before any code moves, tests pin today's answer of the route, screen data or method being moved. They pass on the old code (that is the point: they are not RED tests), and they pass unchanged after the move. An assertion edited during the move is a behaviour change and needs a ruling.
- **REST and screens unchanged.** Same keys, order, status codes, error codes and HTML.
- **A read never wakes a job, sends a request or spends quota.** Abilities in this part are `Annotations::read()`.
- **Lists** answer `{items, total, page, per_page, pages}`; `page` ≥ 1; `per_page` 1–50 where allowed (see the rulings).
- **Not found** answers 404 with the code the screen's REST neighbour already uses (`affibloom_not_found`, `affibloom_product_not_found`, `affibloom_table_not_found`).
- **No HTML** in output except `render-display` and the `preview-*` abilities (`html`, `styles`, `script`, `root`), and rich-text fields stored as HTML (`description`, `disclosure`).
- **Output schemas are checked** for every ability with the `SystemStatusOutputSchemaTest` checker (move it to a shared test helper on its second use, AG5).
- **Ledger:** each task moves every `pending` key the ledger maps to its abilities into their `covers`, and adds no new key.
- **Categories:** a `Category` case is added with its first ability (`affibloom-products`, `-groups`, `-fields`, `-tables`, `-displays`, `-content`, `-reports`, `-amazon`, `-settings`).
- **Toolset:** design 5.1–5.6 abilities are `Toolset::Main`; `get-amazon-status` and 5.8 are `Toolset::Admin`; the two resources are `Main`.
- **Local check per task:** agent access on, `LOCAL_WP_CLI=.local/wp-cli/wp-cli-3.0.1.phar bash tools/local-wp.sh ability run affibloom/<name> --user=magnumdev1 --input='<json>'` answers as expected; access back off.

## Review Focus (part 2)

1. **A read that wakes a job.** `get-bulk-add-status` and `get-amazon-status` during a run schedule no event and call no `spawn_cron`. → AG8 `BulkAddServiceTest::test_status_does_not_wake_the_job`, AG25 `BulkSyncServiceTest::test_peek_does_not_wake_the_job`.
2. **Secrets in output.** `get-settings` answers only `SettingsService::FIELDS` keys; `get-amazon-status` never holds `credential_id` or `secret`; `get-logs` lines pass the agent-log redaction. → AG22 `SettingsAbilitiesTest::test_only_the_screens_fields_are_answered`, AG25 `AmazonAbilitiesTest::test_the_credentials_are_never_answered`, AG24 `LogReaderTest::test_secret_looking_text_is_redacted`.
3. **Permission per ability:** an Editor below the Permission role is refused P and S abilities; an Author may use IB abilities (`list-groups`, `render-display`, `parse-`/`build-shortcode`, `get-schema-preview` for a product) but not for a post they cannot edit. → each task's `*_permission_*` tests; AG27 matrix.
4. **Answers too big for an agent** (Claude Code: 25k tokens): `per_page` capped at 50, `get-logs` at 200 lines, `export-data` paged in both formats. → AG18 `ExportAbilitiesTest::test_csv_is_paged`, AG24 `LogReaderTest::test_a_tail_is_capped`.
5. **Rendering outside a page:** with no global post, `render-display` answers html and its styles (no PHP warning) and the REST previews answer what they answered before. → AG13 characterization tests, AG15 `DisplayRendererTest::test_no_global_post_is_needed`.

## Batches

| Batch | Tasks | Abilities |
|---|---|---|
| A.3 Library reads | AG5–AG9 | list-groups, get-group, list-fields, get-field, get-product, list-product-locations, get-bulk-add-status, preview-product |
| A.4 Dashboard and reports | AG10, AG11 | list-products, get-dashboard-summary, get-click-report, list-saved-views, list-jobs |
| A.5 Tables and displays | AG12–AG16 | list-tables, get-table, list-table-locations, preview-table, preview-location, parse-shortcode, build-shortcode, shortcode-reference, render-display, get-schema-preview |
| A.6 Content and links | AG17–AG21 | list-opportunities, list-link-issues, export-data, list-posts-using-affibloom, detect-affiliate-network, resolve-cloaked-link, inspect-post-links |
| A.7 Settings, Amazon, guide, check | AG22–AG27 | get-settings, get-display-settings, preview-display, list-icons, get-link-index-status, get-logs, get-amazon-status, guide |


**Every task's steps** follow this shape; a task lists only what differs:
1. Characterization tests (named in the task) → run → PASS on today's code.
2. Move the logic into the service; point the old caller at it; promote services shared for the first time to memoised `Plugin.php` getters (`??=`) → same tests PASS, unedited.
3. Ability tests: schema accepts no/valid input and rejects bad input; permission allowed/refused; the service is called with cleaned input; the answer passes the output-schema checker; not found → the 404 → run → FAIL.
4. The definition (one `Definitions/<Area>Abilities.php` per category), wired in `Plugin`'s catalog list → PASS.
5. Ledger keys moved → `composer test:unit` PASS; `composer lint`, `composer analyse` clean.
6. Local check (above).
7. Commit: the task's message.

---

## Task AG5: `list-groups` and `get-group`

**Files:** `src/Application/Groups/GroupService.php` (`listing`, `detail`), `src/Interface/Rest/GroupsController.php` (`list` calls `listing`), `src/Interface/Admin/GroupScreen.php` (calls `detail`), `src/Interface/Abilities/{Errors,Permissions,Category,Runner}.php`, new `src/Interface/Abilities/AbilityFailure.php`, new `Definitions/GroupAbilities.php`, `src/Plugin.php`; tests `tests/Unit/Interface/Rest/GroupsControllerTest.php` (new), `GroupServiceTest`, new `GroupAbilitiesTest`, `RunnerTest`, a shared `tests/Unit/Interface/Abilities/OutputSchema.php` helper (from `SystemStatusOutputSchemaTest`).

**Interfaces:**
- `GroupService::listing( SearchTerm $term, int $page, int $per_page ): array{items: list<array{id:int,name:string,slug:string,description:string,count:int}>, total:int, page:int, per_page:int, pages:int}` (names decoded with `wp_specialchars_decode`, as the controller does).
- `GroupService::detail( int $id, int $page ): ?array{group: array{id,name,slug,description,count}, products: list<array{id:int,name:string,url:string,image_url:string,position:int}>, total:int, page:int, per_page:int, pages:int}` (members in display order, 10 a page).
- `final class AbilityFailure extends RuntimeException { __construct( string $code, string $message, int $status, array $data = array() ) }`: the one exception an ability may throw on purpose. `Runner::execute` turns it into `WP_Error( code, message, data + ['status' => status] )` and logs `refused <code>`; any other `Throwable` stays `affibloom_failed`.
- `Errors::not_found( string $code, string $message ): AbilityFailure` (factory used by abilities).
- `Permissions::products()`, `Permissions::insert_boxes()` (closures over `Capabilities::PRODUCTS` / `INSERT_BOXES`).
- `CatalogRules` also checks every `output_schema` for `$ref`, `allOf`, `not` and `const` (part 1's deferred minor; its callers are this part's 38 output schemas).

**Characterization:** `GroupsControllerTest::test_the_list_answers_items_term_page_total_and_url` (keys and order; `&amp;` decoded; html via a fake `Template`), `::test_per_page_is_capped_at_fifty`, `::test_an_author_may_list`. `GroupServiceTest::test_members_come_in_display_order_and_skip_unpublished`.

**Abilities:** `list-groups` (IB, Main, Category::Groups): input `search` string, `page` ≥1, `per_page` 1–50 (default 10). `get-group` (P): input `id` ≥1 required, `page`; unknown → 404 `affibloom_not_found` "This group does not exist." Tests: `RunnerTest::test_an_ability_failure_reaches_the_agent_with_its_code_and_status`, `::test_an_ability_failure_is_logged_as_a_refusal`, `GroupAbilitiesTest::test_*` per step 3.

**Commit:** "Let AI agents list and read groups"

## Task AG6: `list-fields` and `get-field`

**Files:** `src/Application/Fields/FieldsService.php` (`catalog`, `detail`), `src/Interface/Rest/FieldsController.php` (`list`, `library` delegate; `field()` moves into the service as `FieldsService::row( Field ): array`), `src/Interface/Admin/FieldScreen.php`, new `Definitions/FieldAbilities.php`, `Plugin.php`; tests `FieldsControllerTest` (new), `FieldsServiceTest`, `FieldAbilitiesTest`. The list-paging schema fragment and the paged output fragment become `src/Interface/Abilities/Schemas.php` (`Schemas::paging( int $default, int $max ): array`, `Schemas::page_of( array $item ): array`) on this second use; AG5's definitions switch to it.

**Interfaces:** `FieldsService::catalog( string $search, int $page, int $per_page, bool $for_table, list<int> $omit ): array{items: list<array{id,name,type,type_label,description,built_in:bool,usage:int}>, total, page, per_page, pages}`; `FieldsService::detail( int $id, int $page ): ?array{field: array{…same row}, products: list<array{id,name,url}>, total, page, per_page, pages}` (10 a page; out-of-range page clamped to the last, as the screen does).

**Characterization:** `FieldsControllerTest::test_the_library_leaves_out_table_fields_unless_asked` (the six), `::test_omit_drops_ids`, `::test_the_library_items_shape`, `::test_the_list_answers_html_term_page_total_url`; `FieldsServiceTest::test_products_using_clamps_a_page_past_the_end`.

**Abilities:** `list-fields` (P, Category::Fields): `search`, `page`, `per_page` 1–50, `for` enum `product|table` (default `product`), `omit` array of int. `get-field` (P): `id` required, `page`; unknown → 404 `affibloom_not_found` "That field does not exist."

**Commit:** "Let AI agents list and read fields"

## Task AG7: `get-product`

**Files:** new `src/Application/Products/{ProductView,ProductLookup,TrackingOffer}.php`, new `src/Application/Variants/VariantUrls.php`; `src/Interface/Rest/ProductResource.php` (`full` delegates to `ProductView::fields`), `src/Interface/Admin/ProductScreen.php` (`tracking_offer` and the view data from the services), `src/Interface/Admin/VariantRows.php` (delegates to `VariantUrls`), `src/Extension/ProductAccess.php` (`with_link`, `holder` delegate to `ProductLookup`); new `Definitions/ProductAbilities.php`, `Plugin.php` (memoised `product_service()`, `public_links()`, `group_service()`, `fields_service()`, `link_issue_query()` made `??=`); tests `ProductResourceTest`, `TrackingOfferTest`, `VariantUrlsTest`, `ProductLookupTest`, `ProductViewTest`, `ProductAbilitiesTest`.

**Interfaces:**
- `ProductLookup::find( array{id?:int,url?:string,slug?:string,asin?:string,country?:string} $key ): ?Product` — id: `ProductService::get`; url: `AffiliateUrl` key → `find_by_url_key`; slug: `find_by_slug ?? find_by_old_slug`; asin: `ProductRepository::find_amazon( asin, country ?: the site's default country )`. Published products only, as `get`.
- `ProductView::fields( Product $p, array $groups, ?PublicLinks $links ): array` (today's `ProductResource::full`, same keys and order) and `ProductView::of( Product $p, int $now ): array` = `fields` + `field_rows`, `variants` (`VariantUrls`), `issue` (broken, out_of_stock, amazon_unchecked, dismissed_until), `amazon` (stored row or null), `clicks_30d`, `locations_count`, `tracking_offer`, `shortcodes` (`ShortcodeText::product`).
- `TrackingOffer::for( Product $p, string $site_tag ): ?array{tag:string, settings_tab:string}` (the screen builds its link from `settings_tab`).
- `VariantUrls::rows( Product $p, list<Variant> $variants, string $home ): list<array{id:int,name:string,key:string,url:string}>`.

**Characterization:** `ProductResourceTest::test_full_keys_and_order`, `::test_public_link_with_and_without_links`, `::test_the_name_keeps_its_entities`; `TrackingOfferTest::test_an_amazon_product_is_offered_its_tag_only_when_the_site_has_none` (pinned through the screen's data before the move); `VariantRowsTest::test_each_variant_gets_its_url`; `ProductAccessTest` (existing) unchanged.

**Ability:** `get-product` (P, Category::Products): `id`, `url`, `slug`, `asin`, `country` (2-letter, only with `asin`); none or more than one → 400 `affibloom_invalid_input`; not found or not published → 404 `affibloom_product_not_found` "This product does not exist." Description says a product named "Amazon" is renamed to its stored name when read. Tests include `test_each_way_of_naming_finds_the_same_product` and `test_two_keys_are_refused`.

**Commit:** "Let AI agents read a product in full"

## Task AG8: `list-product-locations` and `get-bulk-add-status`

**Files:** `src/Application/Locations/LocationService.php` (`listing`), `src/Interface/Rest/LocationsController.php`, `src/Application/Products/BulkAddService.php` (`status`), `Definitions/ProductAbilities.php`, `Plugin.php`; tests `LocationsControllerTest` (new), `LocationServiceTest`, `BulkAddServiceTest`, `ProductAbilitiesTest`.

**Interfaces:** `LocationService::listing( int $product, string $search, string $order, int $page, int $now ): array{items: list<array{id:int,post_id:int,title:string,url:string,type:string,clicks_30d:int}>, total, page, per_page, pages}` (10 a page; take the row fields from `LocationRow`); `BulkAddService::status(): array{running:bool, percent:int, done:int, total:int}` with no dispatch; `progress()` becomes `status()` plus the dispatch while running, answering the same two keys as today.

**Characterization:** `LocationsControllerTest::test_the_answer_keys_and_the_404`, `::test_order_maps_asc_and_anything_else_to_desc`; `BulkAddServiceTest` existing two tests unchanged. RED tests: `test_status_does_not_wake_the_job` (Review Focus 1).

**Abilities:** `list-product-locations` (P): `id` required, `search`, `order` enum `''|asc|desc`, `page`; unknown product → 404 `affibloom_product_not_found`. `get-bulk-add-status` (P): no input; `{running, percent, done, total}`.

**Commit:** "Let AI agents see where a product is used and how a bulk add is going"

## Task AG9: `preview-product`

**Files:** new `src/Interface/Preview/ProductPreviewBuilder.php` (the body of `ProductPreviewController::preview`), `src/Interface/Rest/ProductPreviewController.php` (keeps the `field_args()` filtering and the 404 mapping), `Definitions/ProductAbilities.php`, `Plugin.php`; tests `ProductPreviewControllerTest` (new), `ProductPreviewBuilderTest`, `ProductAbilitiesTest`.

**Interfaces:** `ProductPreviewBuilder::preview( int $id, array $changes ): array{html:string, styles:list<string>, script:string, root:string}`; throws `ProductNotFound`.

**Characterization:** `ProductPreviewControllerTest::test_a_product_previews_with_html_styles_script_and_root`, `::test_an_amazon_product_brings_its_stored_data`, `::test_invalid_changes_fall_back_to_the_stored_product`, `::test_url_and_groups_are_ignored`, `::test_a_missing_product_is_404`.

**Ability:** `preview-product` (P): `id` required plus the `ProductsController::field_args()` keys except `url` and `groups` (same types); nothing saved.

**Commit:** "Let AI agents preview a product's box with unsaved changes"

## Task AG10: `list-products` and `get-dashboard-summary`

**Files:** new `src/Application/Dashboard/{DashboardQuery,DashboardFilters,DashboardRows}.php`; `src/Interface/Rest/DashboardController.php` (`products` parses, calls the query, renders), `src/Interface/Admin/DashboardScreen.php` (same); new `Definitions/ReportAbilities.php` (Category::Reports) and `ProductAbilities.php`; `Plugin.php` (memoised `click_report()`, `location_counts()`, `opportunity_service()`, `saved_views()`, `per_page()`); tests `DashboardControllerTest` (new), `DashboardQueryTest`, `ReportAbilitiesTest`, `ProductAbilitiesTest`.

**Interfaces:**
- `DashboardFilters::from_input( array $raw, GroupService $groups ): self` (readonly: term, link_kind, group, post_id, tab, order, placement, tables, page, per_page); `PerPage::choose` stays in the controller and screen (it writes user meta); the ability passes `per_page` itself.
- `DashboardQuery::rows( DashboardFilters $f, int $now ): DashboardRows` (the page, ids, and per id: alerts, groups, public link, locations, clicks, opportunities; plus `known`, `listing`, `order`, `sort_downgraded`, `library`, `counts`).
- `DashboardQuery::summary( int $now ): array{library:int, counts:array{broken:int,out_of_stock:int,opportunities:int,warm_up:bool,amazon_api:bool}, clicks_30d:int, jobs:list<array{name:string,done:int,total:int,line:string}>}`. (Notices stay out: their state is in the Admin layer; part 3g.)

**Characterization (before the move):** `DashboardControllerTest::test_the_answer_keys`, `::test_group_minus_one_is_not_in_a_group_and_an_unknown_group_is_all`, `::test_post_id_placements_and_table_filters_reach_the_list`, `::test_each_orderby_and_its_tab_fallback`, `::test_the_alert_tab_filters`, `::test_counts_follow_the_filters`, `::test_an_author_is_refused`. `ClickReportTest::test_total_counts_thirty_days`.

**Abilities:** `list-products` (P): `search`, `link_type` enum, `group` ≥ −1, `placements` enum, `comparison_table` enum, `post_id`, `orderby` enum, `order` enum, `filter` enum (`AlertListing::TABS`), `page`, `per_page` 1–50; items = `ProductView::fields` + `alerts`, `groups`, `locations`, `clicks_30d`, `opportunity_count`; plus `counts` and `library`. `get-dashboard-summary` (P): no input.

**Commit:** "Let AI agents search the product library like the Dashboard"

## Task AG11: `get-click-report`, `list-saved-views`, `list-jobs`

**Files:** `src/Application/Shell/JobBoard.php` (`rows()`), `src/Interface/Rest/JobsController.php` (uses `rows()`), `Definitions/ReportAbilities.php`, `Plugin.php` (memoised `job_board()`); tests `JobsControllerTest` (new), `ClickReportTest`, `ReportAbilitiesTest`.

**Interfaces:** `JobBoard::rows(): list<array{name:string,done:int,total:int,line:string}>`. The other two compose existing calls in the definition: `ClickReport::total/totals_for/by_location` + `ImportedClicks::imported`; `SavedViewService::list( user )` → `SavedView::to_stored()`.

**Characterization:** `JobsControllerTest::test_the_answer_is_count_and_jobs`; `ClickReportTest::test_by_location_counts_thirty_days`.

**Abilities:** `get-click-report` (P): `product_ids` array of int (max 50), `location_ids` array of int (max 50); answers `days` (30), `total`, `products{id: {clicks, imported}}`, `locations{id: clicks}`. `list-saved-views` (P): no input; the acting user's views. `list-jobs` (P): no input.

**Commit:** "Let AI agents read clicks, saved views and running jobs"

## Task AG12: `list-tables`, `get-table`, `list-table-locations`

**Files:** new `src/Application/Tables/TableData.php`; `src/Interface/Rest/TablesController.php` (`list` and `places` shape through it); new `Definitions/TableAbilities.php` (Category::Tables); `Plugin.php` (`table_service()` memoised; its inner `FieldsService`/`GroupService` from the shared getters); tests `TablesControllerTest` (new), `TableDataTest`, `TableAbilitiesTest`.

**Interfaces:** `TableData::list( SearchTerm $term, int $page, int $per_page ): array{items: list<array{id,title,style,theme,product_count,locations}>, total, page, per_page, pages}`; `TableData::of( int $id ): ?array{id,title,style,theme,show_headers,show_field_name,revision:int,products:list<array{id,name,badge,amazon_price}>,rows:list<array{id,fields:list<array{id,name,kind}>}>,values:array<string,array<string,string>>}` (button cells decoded from their JSON); `TableData::places( int $id, int $page ): ?array{items: list<array{post_id,title,edit_url,url}>, total, page, per_page, pages}` (6 a page, the clamp kept; `edit_url` only when the user may edit that post).

**Characterization:** `TablesControllerTest::test_the_list_answer`, `::test_places_answer_titles_links_and_the_clamp`, `::test_an_unknown_table_is_404`; `TableServiceTest::test_change_with_a_stale_revision_is_refused_and_a_save_bumps_it` (pins the revision `get-table` reports).

**Abilities:** `list-tables` (P or IB): `search`, `page`, `per_page`. `get-table` (P): `id`; 404 `affibloom_table_not_found`. `list-table-locations` (P): `id`, `page`.

**Commit:** "Let AI agents read comparison tables"

## Task AG13: `preview-table` and `preview-location`

**Files:** move `src/Interface/Rest/TablePreview.php` to `src/Interface/Preview/TablePreview.php`; new `src/Interface/Preview/LocationPreviewBuilder.php` (from `LocationPreviewController`: the kses list, `draw`, `new_tab`, the payload); both controllers delegate; `Definitions/TableAbilities.php`, new `Definitions/ContentAbilities.php` (Category::Content); `Plugin.php`; tests `TablePreviewTest` (new), `LocationPreviewControllerTest` (new), `ContentAbilitiesTest`, `TableAbilitiesTest`.

**Interfaces:** `TablePreview::of( int $id ): ?array{html,styles,root,script}` (unchanged); `LocationPreviewBuilder::preview( int $location ): ?array{html,styles,root,script,title}`; the builder passes the host post to the renderer (today it renders with no post; pin today's output first, then the change is a ruling: a box knows its post).

**Characterization:** `TablePreviewTest::test_a_table_previews_with_its_frame`, `::test_a_gone_table_is_null`; `LocationPreviewControllerTest::test_a_link_shows_its_paragraph_with_links_opening_in_a_new_tab`, `::test_disallowed_tags_are_stripped`, `::test_a_display_is_drawn_from_its_markup`, `::test_a_gone_row_is_404`.

**Abilities:** `preview-table` (P): `id`. `preview-location` (P): `id` (a location row id).

**Commit:** "Let AI agents preview a table and a link in its place"

## Task AG14: `parse-shortcode`, `build-shortcode`, `shortcode-reference`

**Files:** new `src/Application/Shortcode/{ShortcodeCodec,ShortcodeSpec}.php`; `src/Interface/Rest/EditorController.php` (`shortcode`, `shortcode_text` delegate), `src/Extension/BlockAccess.php` (`from_shortcode` delegates); `src/Interface/Abilities/{Ability,AbilitiesModule}.php` (an optional `array $meta` on `Ability`, merged over the defaults, so a resource sets `mcp.type = resource` and `mcp.uri`); new `Definitions/DisplayAbilities.php` (Category::Displays); `Plugin.php`; tests `EditorControllerTest` (new), `BlockAccessTest` (new), `ShortcodeCodecTest`, `ShortcodeSpecTest`, `DisplayAbilitiesTest`, `AbilitiesModuleTest`.

**Interfaces:**
- `ShortcodeSpec`: the one catalogue of every `[affibloom]` attribute (name, kinds it applies to, type, allowed values, block-expressible or not), built from `DisplayKind`, `Address`, `BoxOverrides::from_shortcode`, `GroupAttributes`, `FieldPart`/`InlineValue` and `OverrideCatalog`; `docs/features/AG/audit/runtime.md` §3 (the 62 names) is the checklist. `ShortcodeSpecTest::test_every_attribute_the_renderer_reads_is_listed` greps those classes for `$attributes['…']`.
- `ShortcodeCodec::read( string $text ): ?array{type,product,group_id,table,overrides,schema,lost}` (today's `BlockAccess::from_shortcode` + the controller's regex); `ShortcodeCodec::build( array $spec ): array{shortcode:string, block_markup:string, form:'block'|'shortcode', reason:string, dropped:list<string>}`; values with `"` or `]` are refused, not escaped.

**Characterization:** `EditorControllerTest::test_shortcode_text_reads_as_the_block`, `::test_bad_text_is_400`, `::test_an_unknown_group_slug_is_400`; `BlockAccessTest::test_lost_attributes_are_listed`. Then RED: `ShortcodeCodecTest::test_build_then_read_gives_the_same_display` for every `OverrideCatalog::all()` type; `::test_a_link_kind_falls_back_to_a_shortcode_block_with_its_reason`.

**Abilities:** `parse-shortcode` (IB): `text` required. `build-shortcode` (IB): `kind` enum, `product`/`group`/`table` target, `attributes` object (checked against `ShortcodeSpec`; unknown names → 400 naming them). `shortcode-reference` (IB, resource `affibloom://reference/shortcode`): no input; the catalogue.

**Commit:** "Let AI agents read and write Affibloom shortcodes"

## Task AG15: `render-display`

**Files:** new `src/Interface/Preview/DisplayRenderer.php` (from `EditorController::preview` + `edit_url`, and the TablePreview payload recipe for styles); `EditorController::preview` delegates (its answer keeps exactly `{html, shortcode, edit_url}`); `Definitions/DisplayAbilities.php`; `Plugin.php`; tests `EditorControllerTest`, `DisplayRendererTest`, `DisplayAbilitiesTest`.

**Interfaces:** `DisplayRenderer::render( array $block_attributes, int $post_id, bool $can_edit_products ): ?array{html,styles,script,root,shortcode,edit_url}` (null when `DisplayRequest::names_display` refuses); shortcode text input goes through `ShortcodeCodec::read` first. Kinds the block cannot express (`link`, `field`, `ai-text`, `image-link`) render through `AffibloomShortcode::render( shortcode_parse_atts(...) )`.

**Characterization:** `EditorControllerTest::test_preview_answers_html_shortcode_and_edit_url`, `::test_edit_url_is_empty_without_products_permission`, `::test_an_unnamed_display_is_400`.

**Ability:** `render-display` (IB; +`edit_post` when `post_id` is given): `shortcode` string or `block` object (one of them), `post_id`. Tests include `DisplayRendererTest::test_no_global_post_is_needed` and `::test_a_link_kind_renders_from_shortcode_text`.

**Commit:** "Let AI agents render any Affibloom display"

## Task AG16: `get-schema-preview`

**Files:** new `src/Application/Schema/EditorSchema.php` (`EditorController::schema`'s numbers, and `SchemaMarkup::print`'s body as `jsonld`); `EditorController::schema` and `SchemaMarkup::print` delegate (the `wp_json_encode` flags kept); `Definitions/DisplayAbilities.php`; tests `EditorControllerTest`, `SchemaMarkupTest`, `EditorSchemaTest`, `DisplayAbilitiesTest`.

**Interfaces:** `EditorSchema::fields( int $product, int $post, DateTimeImmutable $now ): ?array{author,price,currency,rating,pros,cons}`; `EditorSchema::jsonld( int $product, int $post, array $flags, DateTimeImmutable $now ): ?string`.

**Characterization:** `EditorControllerTest::test_schema_price_currency_and_the_usd_fallback`, `::test_a_post_needs_edit_post`; `SchemaMarkupTest::test_the_printed_json_ld` (output byte-identical, flags included).

**Ability:** `get-schema-preview` (IB; +`edit_post` for `post`): `product` required, `post`; answers the fields and the `json_ld` string.

**Commit:** "Let AI agents see the review schema a display prints"

## Task AG17: `list-opportunities`

**Files:** new `src/Application/Opportunities/OpportunityQueryBuilder.php` (the `OpportunitiesScreen::query/filter/page` statics and the controller's per-kind `match`); `OpportunitiesScreen`, `OpportunitiesController`, `ContentExportController` delegate; `Definitions/ContentAbilities.php`; `Plugin.php` (memoised `opportunity_service()`); tests `OpportunityQueryBuilderTest`, `OpportunitiesControllerTest` (new), `ContentAbilitiesTest`.

**Interfaces:** `OpportunityQueryBuilder::query( string $kind, string $search, string $orderby, string $order, int $page, int $product = 0 ): OpportunityQuery`; `::filter( string $show, string $post_type, int $category, int $min_clicks ): ContentFilter`; `::page( OpportunityQuery $q, string $domain, ContentFilter $f, int $post, int $now ): OpportunityPage`; `::rows( OpportunityPage $page, string $kind ): list<array>` (data per kind: link rows `{row_id, post_id, post_title, url, anchor, suggested_product}`, domains `{domain, count}`, content `{post_id, title, links, clicks}`, post links).

**Characterization:** `OpportunitiesScreenTest::test_query_falls_back_to_links`, `::test_the_product_filter_applies_to_links_only`, `::test_orderby_and_order_are_cleaned`, `::test_content_filter_defaults`; `OpportunitiesControllerTest::test_each_kind_answers_its_keys`.

**Ability:** `list-opportunities` (P): `kind` enum (`links|domains|domain_links|content|post_links`), `search`, `orderby`, `order`, `page`, `product` (links), `domain` (domain_links, `^[a-z0-9.-]+$`, required for that kind), `post` (post_links), `show`, `content_type`, `category`, `min_clicks`; 10 a page.

**Commit:** "Let AI agents list link and content opportunities"

## Task AG18: `list-link-issues` and `export-data`

**Files:** `src/Application/LinkHealth/IssueLinksExport.php` (`page`); new `src/Application/Exports/CsvBuilder.php` (from `ProductsExportController::rows/cell` and `CsvResponse::row`); `ProductsExportController`, `DashboardExportController`, `CsvResponse` delegate; `Definitions/ReportAbilities.php`; `Plugin.php` (memoised `issue_links_export()`, `content_export()`); tests `ProductsExportControllerTest` (new), `CsvResponseTest` (new), `IssueLinksExportTest`, `ReportAbilitiesTest`.

**Interfaces:** `IssueLinksExport::page( DashboardFilters $f, string $tab, int $page, int $per_page ): array{items, total, page, per_page, pages}` (the 24 columns as named keys); `CsvBuilder::product_rows(): Generator<list<string>>`, `CsvBuilder::cell( mixed $v ): string`, `CsvBuilder::csv( iterable $rows ): string`.

**Characterization:** `ProductsExportControllerTest::test_the_header_is_the_full_product_keys`, `::test_cells_turn_bools_arrays_and_nulls_into_text`, `::test_more_than_a_hundred_products_are_all_written`, `::test_trashed_products_are_left_out`; `CsvResponseTest::test_quoting`, `::test_the_exported_count_header`.

**Abilities:** `list-link-issues` (P): `filter` enum `broken|out_of_stock` required, the Dashboard filters, `orderby`, `order`, `page`, `per_page`. `export-data` (P): `dataset` enum (`products|broken-links|out-of-stock|content-opportunities`), `format` enum `json|csv`, the dataset's filters, `page`, `per_page` 1–50 in both formats (`csv` answers `{csv, total, page, pages}` with the header on every page). Test `ExportAbilitiesTest::test_csv_is_paged`.

**Commit:** "Let AI agents list link issues and export data"

## Task AG19: `list-posts-using-affibloom` and `detect-affiliate-network`

**Files:** `src/Application/Uninstall/PostsUsingAffibloom.php` (`page`), `src/Infrastructure/WordPress/IndexPostsUsingAffibloom.php` (`OFFSET`; `first` = `page( 0, … )`); new `src/Application/Monetize/NetworkDetection.php` (from `LinksCommand::detected`), `LinksCommand` delegates; `Definitions/ContentAbilities.php`; tests `IndexPostsUsingAffibloomTest` (with a `$wpdb` fake, as other Infrastructure tests do), `LinksCommandTest` (new), `NetworkDetectionTest`, `ContentAbilitiesTest`.

**Interfaces:** `PostsUsingAffibloom::page( int $offset, int $limit ): array{ids: list<int>, total: int}`; `NetworkDetection::detect( string $url ): ?array{network:array{slug,name}, is_amazon:bool, auto_detected:bool, affiliate_id:string, advertiser_id:string, deep_link:string, domain:string}`.

**Characterization:** `IndexPostsUsingAffibloomTest::test_first_asks_for_the_newest_hosts`; `LinksCommandTest::test_detect_prints_the_network_and_ids`, `::test_amazon_is_ruled_out`.

**Abilities:** `list-posts-using-affibloom` (P): `page`, `per_page` 1–50; items `{id, title, type, status, edit_url (only if the user may edit it), url}`. `detect-affiliate-network` (P): `url` required (max 2,000 characters).

**Commit:** "Let AI agents list the posts that use Affibloom and identify affiliate links"

## Task AG20: `resolve-cloaked-link`

**Files:** new `src/Application/Cloak/CloakTargetPreview.php` (`CloakedLinkRedirect::target`, `product_at_path`, and `request()` made pure over a given URI); `CloakedLinkRedirect` delegates; `Definitions/ContentAbilities.php`; tests `CloakedLinkRedirectTest` (new), `CloakTargetPreviewTest`, `ContentAbilitiesTest`.

**Interfaces:** `CloakTargetPreview::resolve( string $uri, string $referer = '' ): ?array{product:int, destination:string, final_url:string, status:int, robots:bool}`.

**Characterization:** `CloakedLinkRedirectTest::test_a_prefix_from_the_history_still_resolves`, `::test_a_post_slug_wins`, `::test_a_variant_slug_goes_to_its_url`, `::test_a_retired_product_goes_to_its_target`, `::test_the_query_keeps_fifty_named_parameters`.

**Ability:** `resolve-cloaked-link` (P): `url` (full cloaked URL or path) or `slug`, `query`, `referer`; unknown → 404 `affibloom_not_found`.

**Commit:** "Let AI agents see where a cloaked link goes"

## Task AG21: `inspect-post-links`

**Files:** new `src/Interface/Preview/PostLinkInspector.php`; `LinkAttributesFilter` (`printed` callable with a host id), `DisplayRenderFilter` (the SiteStripe step callable with a host id and no `do_shortcode` side effect in inspection), `BoxDetector::post_holds_box` public, `ClickScript::would_load( string $html, int $post ): bool` (no enqueue); the front-end filters keep calling them with `get_the_ID()`; `Definitions/ContentAbilities.php`; tests `LinkAttributesFilterTest`, `DisplayRenderFilterTest` (new), `ClickScriptTest`, `PostLinkInspectorTest`, `ContentAbilitiesTest`.

**Interfaces:** `PostLinkInspector::inspect( int $post ): array{links: list<array{href,rel,target,product,original_url,cloaked:bool}>, sitestripe: list<array{from,to}>, box_css:bool, click_script:bool}`.

**Characterization:** `LinkAttributesFilterTest::test_a_tied_link_gets_rel_target_and_id`; `DisplayRenderFilterTest::test_a_sitestripe_image_becomes_a_box`, `::test_a_sitestripe_iframe_becomes_a_shortcode`, `::test_the_setting_turns_it_off`.

**Ability:** `inspect-post-links` (P + `edit_post`): `post` required; 404 when the post does not exist.

**Commit:** "Let AI agents inspect a post's links as readers get them"

## Task AG22: `get-settings` and `get-display-settings`

**Files:** `src/Application/Settings/SettingsService.php` (`fields(): array` exposes `FIELDS`); new `Definitions/SettingsAbilities.php` (Category::Settings, Toolset::Admin); tests `SettingsServiceTest`, `SettingsAbilitiesTest`, `DisplaySettingsServiceTest`.

**Characterization:** `SettingsServiceTest::test_the_fields_per_tab`; `DisplaySettingsServiceTest::test_the_price_follows_show_price`.

**Abilities:** `get-settings` (S): `tab` optional enum; per tab each field `{value, default, type, allowed}`, plus `choices {post_types, custom_fields, has_acf}` (`DetectionChoices`). Only `fields()` keys are answered (`test_only_the_screens_fields_are_answered`). `get-display-settings` (S): `DisplaySettingsService::current()->to_array()` + the display-tab keys.

**Commit:** "Let AI agents read the settings"

## Task AG23: `preview-display`

**Files:** new `src/Interface/Preview/DisplayPreviewBuilder.php` (from `DisplayPreviewController`: `preview`, `grid`, `list`, `samples`, `hidden`, `unsaved`); the controller keeps request parsing and the "missing switch is off" reading; `Definitions/SettingsAbilities.php`; tests `DisplayPreviewControllerTest` (new), `DisplayPreviewBuilderTest`, `SettingsAbilitiesTest`.

**Interfaces:** `DisplayPreviewBuilder::build( DisplayType $type, array $display, array $settings, bool $missing_switch_is_off ): array{html,styles,script,root}`. REST passes `true` (today), the ability `false` (design 4.2's keep mode).

**Characterization:** `DisplayPreviewControllerTest::test_single_grid_and_list_each_preview`, `::test_unsaved_disclosure_reads_a_missing_switch_as_off`.

**Ability:** `preview-display` (S): `type` enum `single|grid|list`, `display` object, `settings` object (`disclosure_text`, `show_disclosure_grid`).

**Commit:** "Let AI agents preview display settings before saving"

## Task AG24: `list-icons`, `get-link-index-status`, `get-logs`

**Files:** `src/Application/LinkIndex/LinkIndexStatus.php` (`details`), new `src/Application/Logs/LogReader.php`, `src/Interface/Admin/IconChoices.php` (unchanged; called by the ability), `Definitions/SettingsAbilities.php`, `Plugin.php`; tests `LinkIndexStatusTest` (new), `LogReaderTest`, `IconChoicesTest` (new), `SettingsAbilitiesTest`.

**Interfaces:** `LinkIndexStatus::details( int $now ): array{status,done,total,eta,last_updated,links_indexed,tied,hosts,products,by_type:array<string,int>}`; `LogReader::tail( LogType $type, int $lines, int $offset ): array{lines:list<string>, total:int, has_more:bool}` (newest first; lines passed through `AgentLog`'s whitespace collapse and the redaction of `secret=`, `credential`, `Authorization:` values; at most 200).

**Characterization:** `LinkIndexStatusTest::test_figures_idle_running_and_never_indexed`; `IconChoicesTest::test_the_listing_shape`.

Tests: `LogReaderTest::test_a_tail_is_capped`, `::test_secret_looking_text_is_redacted`.

**Abilities:** `list-icons` (S): no input; `{class, name, src, imported, missing}`. `get-link-index-status` (S): no input. `get-logs` (S): `type` enum of `LogType` values, `lines` 1–200 (default 50), `offset`; plus `logging_enabled`.

**Commit:** "Let AI agents read icons, the link index state and the logs"

## Task AG25: `get-amazon-status`

**Files:** new `src/Application/Amazon/AmazonStatus.php` (with the failure messages from `AmazonController::sync_status/sync_reason`, which then delegates), `BulkSyncService` (`peek`), `PriceRefreshService` (`status`), new `Definitions/AmazonAbilities.php` (Category::Amazon, Toolset::Admin), `Plugin.php`; tests `AmazonControllerTest` (new), `BulkSyncServiceTest`, `PriceRefreshServiceTest`, `AmazonStatusTest`, `AmazonAbilitiesTest`.

**Interfaces:** `AmazonStatus::read( int $user, int $now ): array{credentials:array{state,refusal,partner_tag,version,has_credential_id,has_secret}, countries, default_country, quota_left_today:int, quota_reserve:int, bulk_sync:array{…,pending_count:int,pending_ids:list<int> (first 50),dismissed_by_me:bool}, import:array, price_refresh:array}`; `BulkSyncService::peek(): array` (today's `status()` without dispatch; `status()` = `peek()` + dispatch); `PriceRefreshService::status(): array` (reads its run state only).

**Characterization:** `AmazonControllerTest::test_bulk_sync_status_answer_and_reasons`; `BulkSyncServiceTest` existing tests unchanged. RED: `test_peek_does_not_wake_the_job`, `AmazonAbilitiesTest::test_the_credentials_are_never_answered` (the JSON holds neither stored value).

**Ability:** `get-amazon-status` (P): no input.

**Commit:** "Let AI agents read Amazon's connection, quota and sync state"

## Task AG26: the `guide` resource

**Files:** `Definitions/DisplayAbilities.php` or a new `GuideAbilities.php`; the text in `src/Interface/Abilities/guide.md` (plain English: what products, groups, fields, tables, displays, cloaking, opportunities and link health are; which ability answers common requests, naming only abilities that exist at the time, checked by a test); tests `GuideAbilitiesTest::test_every_ability_the_guide_names_exists`.

**Ability:** `guide` (IB, resource `affibloom://guide`): no input; `{text}`.

**Commit:** "Give AI agents a guide to Affibloom"

## Task AG27: End to end, and the part's inventory

**Files:** `docs/reviews/entry-points.md` (the Abilities table gains the 38 rows: ability, who may call, toolset, annotations), `docs/developer.md` if the section needs a line, `docs/admin-guide.md` (one paragraph: what agents can read).

- [ ] **Step 1: Permission matrix** (`tests/Unit/Interface/Abilities/PermissionMatrixTest.php`): for every ability in the catalog, an administrator, an Editor with Permission = Administrator, and an Author get the expected yes/no from its permission callback (P, S, IB, +EP).
- [ ] **Step 2: REST and WP-CLI** on Local, agent access on: `wp ability list` shows the 39 Affibloom abilities; each of the 38 runs once with a sample input (a scripted loop, under 100 calls), answers without error and matches its output schema (core validates it).
- [x] **Step 3: superseded (2026-12-18)** by AG57, which runs reads, writes and deletes through Easy MCP alone and MCP Adapter alone. Old text: **MCP with the Application Password** (the path part 1 left to Rupash): Rupash connects his own client to `http://plugin-dev.local/?rest_route=/mcp/mcp-adapter-default-server` (plugin-dev has plain permalinks, so `/wp-json/` serves the home page) with his `mcp-test` Application Password (he types it into the client himself; it is never given to the Manager or written anywhere) and asks: "List my Affibloom groups", "Show me product <id> in full", "Render the shortcode for my first table", "What does Amazon's connection look like?". Each is answered from the abilities. The AI Agents log shows one `ok` line per call.
- [ ] **Step 4:** agent access back off; `composer lint && composer analyse && composer test:unit`; Rupash may revoke `mcp-test`.
- [ ] **Step 5: Commit** — "List the read abilities in the entry-point inventory"

## Exit check for part 2

The same as part 1's; plus `CoverageManifestTest` shows no `pending` key mapped to a part-2 ability; a fresh whole-part review on the most capable model over the part's range. Then Rupash signs off, and part 3 (3b library writes onward, with `ProductSave` and `SettingsSave`) is planned here.


---

# Part 3 (design §0 and Phases 2–3b–3h): cleanup and the 67 write abilities

## Progress (part 3)

**Abilities: 106 of 106 built (39 reads, 67 of 67 writes). C.10 approved 2026-12-19. Pre-release items 1, 2, 8 and 13 done; the other open items wait for the next version.**

Each task's commit updates this table and ticks its own "Done" box below. A commit cannot name its own hash, so each task's commit fills in the hash of the one before it.

| Batch | Status | Tasks done | Abilities built | Commits | Tests (`composer test:unit`) |
|---|---|---|---|---|---|
| C.1 Cleanup and write groundwork | Done, approved 2026-12-18 | 3 of 3 (AG58 steps 1–2, AG28, AG29) | — (no abilities) | `2a956f2`, `47be517`, `aa33bb3`, `5b21537` | 2,328 tests, 60 of them skipped, none failing; lint and analyse clean |
| C.2 Products | Done, approved 2026-12-19 | 4 of 4 (AG30–AG33) | 10 of 10 | `ed08d3b` (AG30), `a7489d7` (AG30 fixes), `d905294` (AG31), `dfc7286` (AG31 fixes), `d8b7380` (AG32), `45432ad` (AG32 fixes), `73521dc` (AG33), AG33 fixes (the commit that set this row) | 2,613 tests, 60 of them skipped, none failing; lint and analyse clean |
| C.3 Groups, fields, views | Done, approved 2026-12-19 | 3 of 3 (AG34–AG36) | 12 of 12 | `8c79c8f` (quota reserve and rate limit, before AG34), `da95874` (AG34), `d72eb1b` (quota fixes), `05fa1e9` (AG35), `fe282ea` (AG34 fixes), `5e215ed` (AG36), `a0a3468` (AG35 fixes), `28945e2` (AG36 fixes), `4567378` (`delete-field` table check, after approval) | 2,860 tests, 60 of them skipped, none failing; lint and analyse clean |
| C.4 Tables | Done, waiting for approval | 4 of 4 (AG37–AG40) | 14 of 14 | `f098044` (AG37), `aeeceb1` (`delete-field` review fixes), `0589738` (AG38), `d5f0b55` (AG39), `ae99ca4` (AG40), `341a4a3` (table review fixes) | 3,106 tests, 60 of them skipped, none failing; lint and analyse clean |
| C.5 Content and link health | Done, waiting for approval | 2 of 2 (AG41, AG42) | 5 of 5 | `2c1d905` (AG41), `d5e7a66` (AG42), `6f33a48` (AG41 review fixes), `51e4127` (AG42 review fixes) | 3,259 tests, 60 of them skipped, none failing; lint and analyse clean |
| C.6 Amazon | Done | 3 of 3 (AG43–AG45) | 6 of 6 | `37a41b5`, `e00c717` (field ids never reused, pre-release item 6), `e1023a6` (AG43), `2b7ce1b` (AG44), `4d6417e` (AG43 review fixes), `0e88afc` (AG44 review fixes), `63cc9ef` (AG45), `3a066d4` (AG45 review fixes) | 3,422 tests, 60 of them skipped, none failing; lint and analyse clean; never run against the real Amazon API (plugin-dev has no Amazon credentials) |
| C.7 Settings | Done | 4 of 4 (AG46–AG49) | 7 of 7 | `5cf3144` (AG46), `8fa7e7e` (AG47), `fec530f` (AG46 review fixes), `df76711` (AG47 review fix), `213069e` (AG48), `37d307c` (AG48 review fixes), `ffcaa29` (AG49), `3b37e73` (AG49 review fixes) | 3,613 tests, 60 of them skipped, none failing; lint and analyse clean |
| C.8 System | Done | 3 of 3 | 5 of 5 | `c39cc18` (AG50), `3d8a737` (AG50 review fixes), `496968a` (AG51), `eb22cbe` (AG51 review fixes), `5cc70e9` (AG52), AG52 review fixes (hash in the next commit) | 3,811 tests, 60 of them skipped, none failing; lint and analyse clean |
| C.9 Migration | Done | 3 of 3 | 8 of 8 | `9b5a5b8` (credentials confirm, before C.9), `f4cd124` (AG53), `60814b8` (AG54), `5642272` (AG53 review fixes), `60db660` (AG54 review fixes), `ec59f31` (AG55), AG55 review fixes (hash in the next commit) | 3,964 tests, 60 of them skipped, none failing; lint and analyse clean |
| C.10 Proof | Done, approved 2026-12-19 | AG58 steps 3 and 5 (step 4 not run), AG56, AG57 steps 1–6 and 5a (finding: pre-release item 13) | 106 of 106 | `702cd30`, `55833d3` (AG58), `bfdc7ce`, `4a217fc` (AG56), `cbe192b`, `512c4dc`, `721dca9`, `65688b9`, `828c745`, `1419c1e` and this commit (AG57) | 4,008 tests, lint and analyse clean |
| Pre-release fixes | Done: items 1, 2, 8 and 13 (13's delete retest passed); 10 moved to the next version | 4 of 4 | — | `d7327a5` (item 1), `4d2c2a5` (item 2), `0f908d7` (item 13), `facdcb2` (item 8), `20990a9` (`.distignore`), `8c67840` (AG57 record corrected), `6898015` (plan), `f0dda34` (item 10 moved), this commit (retest) | 4,114 tests, 60 of them skipped, none failing; lint and analyse clean |

> **How to run this part:** the Manager–Worker system, batch by batch, as part 2 ran. Each task: `implementer`, then `test-engineer`, then `code-reviewer` and `wp-security-auditor` in parallel, then at most two fix rounds. The Manager re-runs the key command, and the task commit follows. Nothing is pushed. Commits carry Rupash's name only, with no trailer.

**Approved** by Rupash on 2026-12-18, together with the design revision, the three test users and the database export and restore on plugin-dev.
- **Commits:** local commits per task. Nothing is pushed.
- **Order:** after each batch, stop and report. The next batch starts only when Rupash says so.
- **Release:** there is no separate 1.0.14. The front-end template fix (`ad848bc`) ships with this work in the next version, after part 3. Its test stays green throughout, and the changelog lists it when that release is prepared. No version bump and no zip until Rupash asks.
- **AG58 step 4** (a full Lasso migration) is skipped by Rupash's decision and is reported as not run.

**Goal:** everything Affibloom can do is doable through **any** MCP connector that supports the WordPress Abilities API. Two connectors are tested: Easy MCP AI and the MCP Adapter. Affibloom depends on neither.

**Architecture:** the same as part 2. Each task first pins today's answer with characterization tests. It then moves logic still sitting in a controller, CLI command, cron class or Extension adapter into an Application service, and points the old caller at that service. Last, it adds the ability as the service's second caller. Abilities never copy a rule; they call the code the screens call.

**Spec:** design §0 (wins), §4.2, §4.3, §5.1–5.9 (the W and D rows), §6. Code maps behind this part: five explorer reports (2026-12-18), summarised in the rulings below.

## What part 3 delivers

| | Count |
|---|---|
| Read abilities already built (parts 1–2) | 39 |
| Write abilities in §5.1–5.8 | 60 |
| − `reset-intro-boxes` (screen-only preference, Rupash) | −1 |
| + migration abilities (§5.9), now ordinary abilities | +8 |
| **Write abilities built in this part** | **67** |
| **Catalog at the end** | **106** |

Every entry point the audit found is covered:
- **REST, CLI, cron and Extension API:** each of the coverage ledger's 126 `pending` keys maps to one of the 67 (checked 2026-12-18: 64 distinct abilities, all in this part).
- **The 3 writes with no ledger key:** `restore-products` (new), and `repair-database` and `run-cleanup-task` (screen- and cron-side). Their tasks add the keys.
- **Design §6 (screens, front end, services):** every ability it names is built or in this part, except `reset-intro-boxes`.

The full cross-check is the table at the end of this part.

## Changes to the design for part 3, and why

| Design says | Here | Why |
|---|---|---|
| Affibloom servers, toolsets, `requiresUserInteraction`, "Allow AI agents" | Removed in AG28 | Design §0 (Rupash) |
| `guide`, `shortcode-reference` are MCP resources | Plain abilities (type `tool`) in AG28 | MCP Adapter's default server skips resources (`DiscoverAbilitiesAbility.php:93-98`) |
| Migration toolset off by default, admin switch | Ordinary abilities, `manage_options`, all destructive + `confirm` | §0; six features are reachable only there |
| `RateGuard` on `wp_pre_execute_ability` | Inside the `Runner`, built in AG31 (its first caller, `create-products`) | Part 1 ruling stands; nothing exists yet (`RESERVE` is checked only by the hourly price refresh) |
| `set-group-products` reuses `GroupAccess::set_members` (Extension) | Moves to `GroupService::set_members` (Application); the Extension calls it | Layering; today it is non-atomic (remove, add each, reorder). The service checks every product first |
| `set-product-fields` "`add_rating_field` gives 3.5" | Dropped | No such code; the rating row always stays first (`ProductFields.php:47`) |
| `update-product` `dry_run` "what would change" | `dry_run` runs `ProductService::check` only and says so | `check()` runs `validated()` only: no duplicate, revival or rename preview |
| 409 `affibloom_table_changed` "with the current revision" | The ability adds `data.revision` (read after the refusal); REST unchanged | Not implemented today (`TablesController.php:361, 687`) |
| `create-field` refuses the 5 built-in kinds | Its schema enum lists only `FieldType::choosable()` | `FieldsService::create` accepts any kind today (pre-existing; REST unchanged, see the findings list) |
| `update-group`, `update-field` partial | New `GroupService::change` / `FieldsService::change` merge unsent keys from the stored row | REST wipes an omitted group description and refuses a name-only field PATCH (`invalid_type`); REST unchanged |
| `lookup-amazon-item` R | W O Q (§0) | It spends shared quota |
| `check-links` ledger key → `check-product-link` | `--product` → `check-product-link`; `--all` → `run-background-task` (`link_check_pass`) | One key, two operations: both abilities list it in `covers` |
| `ext:Api::dismiss_issue` → `import-link-issue` (§5.9) | → `dismiss-product-alert` (ledger) with an optional `until`, `manage_options` only for a custom date | The ledger's mapping; a custom date is the migration feature |
| `ext:Api::set_product_domain` → `import-product` | → `migrate-product-meta` (ledger); `import-product` also takes `domain` | Both paths reach it |
| `manage-ai-text` "plus a list of stored prompts" | New `AiTextService::all()` | No such method today |

## Pre-existing weaknesses found while mapping (not caused by this work)

Each is fixed where an ability needs the same code; the rest are listed for Rupash.

| Weakness | Where | In this part |
|---|---|---|
| Extension `trash_product`, `date_product`, `dismiss_issue`, `import_clicks` accept **any post ID**, not only Affibloom products | `ProductAccess.php:273-277`, `WpPostDates.php:26-41`, `IssueAccess.php:97-100`, `ClickAccess.php:47-52` | They refuse an ID that is not an Affibloom product. Any status passes (AG32, AG33, AG53, AG54; AG58) |
| Extension `retire_product` accepts any `to`, so a pointer can dangle | `ProductAccess.php:248-254` | It refuses a `to` that is not 0, is the product itself, or is not an Affibloom product. It stays a plain retire, not a repoint (AG53, design §4.2) |
| Extension `save_settings` saves `permission` and `delete_data_on_uninstall` with no capability check | `SettingsService::import` via `SettingsAccess.php:45-47` | **Not a gap; unchanged** (design §0 rule 5). A calling plugin runs in-process and could write the option itself. The Migrator saves `permission` this way from WP-CLI, where no user is signed in. Abilities and REST keep the administrator-only rule |
| `create-field` accepts built-in-only kinds | `FieldsService.php:175` | The ability refuses them; REST: Rupash's call |
| `delete-group` counts only published members; drafts lose membership silently | `TermGroupRepository.php:171-185` | The description says so; REST: Rupash's call |
| A rejected product save can still have revived a trashed product | `ProductService.php:386-388` | Recorded; not changed (same on the screen) |
| Through the Auto-Detect listener on `affibloom_link_index_indexed`, a user with only the settings right can cause products to be created in the background (the Rebuild Database button and an ordinary post save already allow it); `AutoDetectRun` checks neither `JobSlots` nor the reserve | `AutoDetectHooks.php:53-61` | Recorded; not new with AG49 (`rebuild-link-index` scope `post` fires it the same way) |

## Global constraints (part 3, in addition to parts 1 and 2)

- **Connector-neutral:** no code names, detects or calls a connector. Every ability is registered on `wp_abilities_api_init` with `show_in_rest: true` and `mcp.public: true`, and keeps the default `mcp.type`. A `CatalogRules` check enforces all three.
- **Security in the ability:**
  - Each ability has its own `permission_callback` (`Permissions::products()`, `::settings()`, `::insert_boxes()`, new `::admin()` = `manage_options`).
  - Per-object checks match REST: `edit_post` on the host for opportunity writes, and on the product for `dismiss-product-alert`.
  - The permission check runs before any service is built.
- **Annotations are honest:**
  - `readonly` only when nothing is written and no quota is spent.
  - `destructive` when data is deleted, overwritten in bulk, or the action skips the screens' rules (migration).
  - `idempotent` when a repeat call changes nothing more.
  - `open_world` when it makes an HTTP request.
  - When a call needs `confirm: true` follows "Confirm and dry run" below.
- **Errors as REST answers them:** each Application exception an ability can meet maps to the REST code, status and `data` through one `Errors::from( Throwable )` (AG29). A controller whose logic moves switches to the same map in that task, pinned by its characterization tests.
- **Partial updates:** a key not sent is not changed, everywhere. Whole-list writes (`set-group-products`, `set-product-variants`, `set-product-fields`, `put-table`) say "replaces the whole list" in their description.
- **No HTML in write output:** `redirect_to`, `html` and admin URLs are REST concerns. Abilities answer data (IDs, the saved object, counts, `revision`).
- **Quota and jobs** go through `RateGuard` (AG31; changed 2026-12-19 by Rupash's ruling):
  - **Ability calls never use the Amazon reserve.** The screens and REST keep using it as today (`GuardedCatalog` and REST are unchanged).
  - The interactive spenders are refused with 429 `affibloom_quota_low` at or below `GuardedCatalog::RESERVE`: `create-products`, `update-product`, `search-amazon`, `lookup-amazon-item`, `refresh-product-amazon`, `check-product-link`. `update-product` is refused only when the call may spend quota (`Ability::$spends_quota_when`): either its `url` may ask Amazon (a new Amazon link, a bare ASIN, or a link `LinkNormaliser::follows()` follows; `ProductService::may_spend_quota()`), or the stored product is an Amazon product with an ASIN while the Amazon API is set up (`ProductService::may_check_amazon()`), because saving it schedules a link check that asks Amazon a few seconds later. So an edit to a product that is not an Amazon product, or any edit while the Amazon API is not set up, still works at the end of the day. The person can still work on the screens.
  - Background ones are refused with 429 `affibloom_quota_low` at or below `GuardedCatalog::RESERVE`, as before: `start-bulk-add`, `start-amazon-bulk-sync`, `run-due-jobs`, `create-products-from-detected-links`, and `run-background-task` with `amazon_import` or `price_refresh`.
  - `start-amazon-bulk-sync` also keeps the reserve across the run: it is refused with the same 429 when its `quota_needed` is more than `quota_left_today` minus the reserve (a run can still spend more when Amazon fails requests; accepted).
  - A full `JobSlots` answers 429 `affibloom_busy` (background spenders only).
  - **Per-user rate limit:** every ability whose annotations have `open_world: true` (this includes every spender) may be called 30 times a minute per user. More answers 429 `affibloom_rate_limited`, with the seconds to wait in the message and `retry_after` (integer) in the error data. The count is a fixed 60-second window from the user's first call, kept in the transient `affibloom_ability_rate_<user ID>`. It is approximate under parallel calls (a read, then a write of a transient), so a burst of parallel calls can pass a few over 30. `Runner` asks the guard of an ability that is `open_world` or spends quota, so a spender wrongly marked closed-world is still metered. A dry run never counts, and neither does a call refused for a missing `confirm`.
  - **Order inside the guard:** the rate limit first (it counts the call it lets through), then the quota reserve, then the job slots. An `open_world` ability with no guard wired is refused with 503, as a spender was before.
  - Every spender answers `quota_left_today`.
- **Secrets:** the Amazon secret and credential ID are write-only input. They are never in output, and never in the agent log, which logs no input.
- **Confirm and dry run: one rule for every write** (design §4.3; built in AG29; pinned by `RunnerTest`):
  - **Declared per ability.** Each `Ability` declares `Confirm::Always`, `Confirm::When` (with a check closure: input → the list of items the call would remove or change) or `Confirm::Never`, and optionally a `preview` closure.
  - **Schema.** `confirm` and `dry_run` are optional booleans and never in `required`. `confirm` is present unless the policy is `Never`; `dry_run` is present if and only if `preview` is set. `CatalogRules` checks both, replacing part 1's "required boolean `confirm`" rule, which no built ability uses yet.
  - **Runner order**, after the input schema and the permission callback:
    1. `dry_run: true` → `preview`, never `execute`. No `confirm` needed. The answer carries `dry_run: true` and the `would_*` figures.
    2. Otherwise `Always` needs `confirm: true`. `When` runs its check and needs `confirm: true` only when the list is not empty.
    3. A missing `confirm` → 400 `affibloom_confirm_required`. Nothing is written, and `data.would_remove` or `data.would_change` holds the list (for `Always` with a preview, the preview's figures).
    4. `execute`.
  - **`dry_run: true` with `confirm: true`:** the dry run wins.
  - **A preview only reads.** It calls a separate read method (`count_affected`, `cleanup_count`, `check`), never the write method with a flag. Each dry-run ability has a test that its preview calls no write method, plus a before-and-after check on plugin-dev.
  - **Policies:**
    - `Always`: trash-products, delete-product, repoint-product, delete-group, delete-field, delete-view, delete-table, remove-table-product, remove-table-row, reset-display-settings, apply-link-default-to-all, remove-icon, run-cleanup-task and the 8 migration abilities.
    - `When`: set-group-products, set-product-variants, set-product-fields (an existing item dropped), update-settings (`permission` or `delete_data_on_uninstall` changed), and validate-amazon-credentials (a stored credential or the store replaced by a different value; the owner's decision after C.8).
    - Every other write: `Never`.
  - **Annotations:** `destructive` for `Always`, and for `When` that guards a removal; update-settings stays not destructive; validate-amazon-credentials is destructive (replacing working credentials with wrong ones stops the site's Amazon features).
- **The Extension API stays a trusted code API** (design §0 rule 5):
  - No capability check is added to it, and nothing moved into a shared service checks the current user, so Extension calls keep working with no signed-in user (WP-CLI, cron).
  - Each method keeps its signature, answer and exception contract (`InvalidArgumentException`, "field: reason" or "No product N."). The Affibloom Lasso Migrator catches exactly that and reports it per row.
  - An Extension method changes only to stop data damage. AG58 lists every change and tests the Migrator against them; `ExtensionContractTest` (AG58 step 1, written in batch C.1) fails on any other change.
- **Ledger:** each task moves its keys from `pending` to its abilities' `covers`. At AG57, `pending` is empty.
- **Local check per task**, now with no switch to turn on:

  ```
  LOCAL_WP_CLI=.local/wp-cli/wp-cli-3.0.1.phar bash tools/local-wp.sh ability run affibloom/<name> --user=magnumdev1 --input='<json>'
  ```

  Writes run only against the sample data (product 116, group 6, table 117, post 118) or rows the task creates and deletes again.

## Review Focus (part 3)

1. **A destructive call without `confirm: true`** changes nothing, whoever calls it and through whichever path. → `RunnerTest::test_always_without_confirm_writes_nothing` and `AgentLogTest::test_a_destructive_ability_without_confirm_true_is_refused_and_logged` (exist); each destructive ability's `*_without_confirm_*` test; AG57 through both connectors.
2. **A user without the right capability** is refused every write, including through a connector:
   - an Author for P and S writes;
   - an Editor while Permission is Administrator;
   - a Products user for S writes and for `manage_options` keys and abilities.

   → each task's permission tests; AG56 matrix (106 abilities × 4 users); AG57 live.
3. **A partial update wipes data:** an `update-group` without `description`, an `update-settings` with one switch, or an `update-display-settings` with one element keeps everything not sent. → AG34 `GroupAbilitiesTest::test_an_update_without_description_keeps_it`, AG46 `SettingsSaveTest::test_keep_mode_keeps_unsent_switches` and `::test_display_keep_mode_merges_elements_and_phone_layout`.
4. **A stale table revision** gets 409 with the current revision and writes nothing. → AG37 `TableWriteAbilitiesTest::test_a_stale_revision_answers_the_current_one`.
5. **Quota running low:** a background or interactive spender at the reserve is refused before anything starts or is spent (an `update-product` that cannot spend quota still runs); the screens and REST keep the reserve. → AG31 `RateGuardTest::test_background_work_stops_at_the_reserve`, `::test_an_interactive_spender_is_refused_at_the_reserve`, `::test_a_call_that_may_not_spend_quota_runs_at_the_reserve`.
5a. **Too many outside calls:** a user's 31st `open_world` call in a minute is refused with 429 `affibloom_rate_limited` and `retry_after`; a dry run and an unconfirmed call do not count. → `RateGuardTest::test_thirty_calls_are_allowed_and_the_next_is_refused_with_retry_after`, `RunnerTest::test_an_open_world_ability_that_spends_no_quota_meets_the_rate_limit`, `::test_a_dry_run_does_not_count`.
6. **A migration run with no signed-in user** (WP-CLI) keeps working: no Extension method starts refusing what the Migrator 1.0.10 sends. → `ExtensionContractTest` (AG58 step 1, every task) and the AG58 live diff.

## Batches

| Batch | Tasks | Abilities |
|---|---|---|
| C.1 Cleanup and write groundwork | AG58 steps 1–2 (baseline, before AG28), AG28, AG29 | — |
| C.2 Products | AG30–AG33 | update-product, create-products, start-bulk-add, trash-products, restore-products, delete-product, repoint-product, set-product-variants, set-product-fields, dismiss-product-alert |
| C.3 Groups, fields, views | AG34–AG36 | create-group, update-group, delete-group, add-group-products, remove-group-products, set-group-products, add-products-to-groups, create-field, update-field, delete-field, save-view, delete-view |
| C.4 Tables | AG37–AG40 | create-table, update-table, clone-table, delete-table, add-table-products, remove-table-product, set-table-product-badge, add-table-row, remove-table-row, add-table-row-field, remove-table-row-field, move-table-field, reorder-table, set-table-cell |
| C.5 Content and link health | AG41, AG42 | set-opportunity-dismissed, assign-opportunity-product, create-products-from-detected-links, check-product-link, run-due-jobs |
| C.6 Amazon | AG43–AG45 | search-amazon, lookup-amazon-item, refresh-product-amazon, start-amazon-bulk-sync, validate-amazon-credentials, set-default-tracking-id |
| C.7 Settings | AG46–AG49 | update-settings, update-display-settings, reset-display-settings, apply-link-default-to-all, add-icon, remove-icon, rebuild-link-index |
| C.8 System | AG50–AG52 | run-background-task, run-cleanup-task, repair-database, run-upgrade, dismiss-notice |
| C.9 Migration | AG53–AG55 | import-product, migrate-product-meta, import-amazon-data, import-link-issue, import-clicks, set-original-link, manage-ai-text, put-table |
| C.10 Proof | AG58 steps 3–5, AG56, AG57 | the Migrator against the new code, the matrix, docs, both connectors, low-permission users, WordPress 7.1.4 |

**Every write task's steps** (a task lists only what differs):
1. Characterization tests (named) → PASS on today's code.
2. Move the logic into the service and point the old caller at it → the same tests PASS, unedited.
3. Ability tests → FAIL. They cover:
   - schema: accepts valid input, rejects bad input;
   - permission: allowed and refused;
   - `confirm` for destructive abilities;
   - the service is called with cleaned input;
   - output passes the output-schema checker;
   - each refusal → its REST code and status.
4. The definition, registered in the catalog → PASS.
5. Ledger keys moved; then `composer test:unit`, `composer lint` and `composer analyse` are clean.
6. Local check (above).
7. Commit: the task's message.

---

## Task AG28: Cleanup — no servers, no toolsets, no switch, resources become tools

- [x] Done

**Removes:**
- `src/Interface/Abilities/Toolset.php`, the `toolset` argument of `Ability` and its 39 uses in `Definitions/*`, and the Toolset rules in `tests/Unit/Interface/Abilities/CatalogRules.php` (per-server counts, name length per server). Names stay ≤ 64 characters as `mcp-adapter-execute-ability`/`wp_ability_<name>`: a rule checks `strlen('wp_ability_' . name) <= 64`.
- `src/Application/Agents/AgentSwitch.php`, `src/Infrastructure/WordPress/OptionAgentSwitch.php` (+ test), the `Runner`'s switch check (`Runner.php:57-61`) and constructor argument, `Errors::agents_off`, the wiring at `Plugin.php:1107-1108`, the `affibloom_agent_access` row in `DataInventory.php:49` and `docs/developer.md:379`. Never released, so no upgrade step.
- `mcp_adapter_active`: `Plugin.php:671-672`, `SystemStatus.php:18,39,55,77`, `SystemAbilities.php:78,80`, `SystemStatusTest.php:102`.
- `mcp.type = resource`, `uri` and `mimeType` from `GuideAbilities.php:89-93` and `DisplayAbilities.php:295-299`; their tests (`DisplayAbilitiesTest:178-182`, `GuideAbilitiesTest:93-97`, `AbilitiesModuleTest:133-140`, `AgentReadAbilitiesGuardTest:603-604`) now assert type `tool` (absent).
- `guide.md` lines 17 and 59 (the switch). The guide is checked for any connector-specific instruction (none expected; no Easy MCP REST-tool text was ever committed).

**Keeps and enforces:** `AbilitiesModule.php:85` sets `mcp.public = true` for **every** ability, and `show_in_rest = true`. A new `CatalogRules` rule: every ability's merged meta has `show_in_rest === true`, `mcp.public === true` and no `mcp.type` other than `tool`, and an ability's own `meta` may not override `annotations` (part 2 note). Comments naming the MCP Adapter (`Annotations.php:14-15`, `Schemas.php:79`, `Errors.php:15`, `AbilitiesModule.php:17`) are reworded to "connectors".

**Tests:** `AbilitiesModuleTest::test_abilities_register_with_no_connector_installed` (no `WP\MCP` class, no Easy MCP: all 39 registered); `::test_every_ability_is_public_and_shown_in_rest`; `RunnerTest::test_an_ability_runs_with_no_switch_option_at_all`; `SystemStatusTest` without the field; the 25 test doubles of `AgentSwitch` removed.

**Docs:** `docs/reviews/entry-points.md:187-189` (no switch, no Adapter tools), `docs/developer.md`, `docs/admin-guide.md` paragraph: "Any MCP connector that supports the WordPress Abilities API (for example Easy MCP AI or the MCP Adapter) lists Affibloom's abilities; what a user may do follows Settings → Permissions."

**Commit:** "Make the abilities connector-neutral: no toolsets, no agent switch"

## Task AG29: Write groundwork — one error map, admin permission, write conventions

- [x] Done

**Files:** `src/Interface/Abilities/{Errors,Permissions,Schemas}.php`, `tests/Unit/Interface/Abilities/CatalogRules.php`; move the catalog list out of `Plugin.php:1106` into new `src/Interface/Abilities/AbilityCatalogFactory.php` (part 2 note: `Plugin.php` would pass 1,800 lines with 67 more closures); tests `ErrorsTest`, `CatalogRulesTest`, `AbilityCatalogFactoryTest`.

**Interfaces:**
- `Errors::from( Throwable $e ): ?AbilityFailure`: maps the Application exceptions writes meet to today's REST answers, so the `Runner` turns them into `WP_Error` (unknown → `null` → `affibloom_failed`, as now):
  - `InvalidField` → 422 `affibloom_invalid_field` + `data.fields` (`FieldError.php:27-38`)
  - `ProductNotFound` / `GroupNotFound` / `ViewNotFound` → 404 with the code REST uses
  - `ProductInUse` → 409 `affibloom_in_use` + `ids`
  - `DuplicateLink` → 409 `affibloom_duplicate` + `from`/`to`
  - `TableChanged` → 409 `affibloom_table_changed`
  - `TableRuleBroken` → the status and code of `TablesController::broken()` (`TablesController.php:703-716`)
  - `TableInUse` → 409 `affibloom_table_in_use`
  - `SearchRefused`, `RefreshFailed`, `BulkSyncRefused`, `CredentialsNotValidated`, `BulkAddRunning` → as `AmazonController`/`BulkAddController` map them
  - `InvalidArgumentException` from the Extension adapters → 422 `affibloom_invalid_input` with its message

  Each later task adds the rows it needs. The map is a table in one class, and the controllers that move call it.
- `Permissions::admin(): Closure` (`manage_options`), `Permissions::products_and_edit_post( string $post_key ): Closure` (the input key naming the post).
- `enum Confirm { Always; When; Never }`. `Ability` gains `Confirm $confirm = Confirm::Never`, `?Closure $confirm_check = null` (`array $input → list<array<string, mixed>>`, the items the call would remove or change), `string $confirm_key = 'would_remove'` (or `would_change`), and `?Closure $preview = null` (`array $input → array`).
- `Runner::execute` applies the rule in "Global constraints". The old `annotations->destructive` check becomes `Confirm::Always`. `Errors::confirm_required( array $data = array() )` puts the list under `data`.
- `Schemas::confirm(): array` and `Schemas::dry_run(): array` (optional boolean fragments), `Schemas::ids( int $max ): array` (1–max positive ints, unique), `Schemas::revision(): array`.
- `CatalogRules`, new rules:
  - `readonly` ⇒ not `destructive` and not `open_world` with quota;
  - a quota spender (a `quota` flag on `Ability`, `bool $spends_quota = false`) ⇒ `open_world`, and its output has `quota_left_today`;
  - a write's output schema has no `html` property;
  - `confirm` in the schema ⇔ policy not `Never`; `dry_run` in the schema ⇔ `preview` set; neither in `required`; `destructive` ⇒ policy `Always` or `When`.

**Tests:**
- `RunnerTest::test_a_dry_run_calls_preview_and_never_execute`
- `::test_a_dry_run_needs_no_confirm`
- `::test_dry_run_wins_over_confirm`
- `::test_always_without_confirm_writes_nothing`
- `::test_when_with_an_empty_list_needs_no_confirm`
- `::test_when_refusal_lists_the_items_and_writes_nothing`
- `CatalogRulesTest` cases for each new rule.

**Commit:** "Prepare abilities for writes: one error map, admin permission, write rules"

## Task AG30: `update-product` (`ProductSave`)

- [x] Done

**Files:** new `src/Application/Products/ProductSave.php`; `src/Interface/Rest/ProductsController.php` (`update` delegates, lines 243-304); no change to `src/Extension/ProductAccess.php`: `update_product` already calls `ProductService::update`, and delegating to `ProductSave` would change its exception from `InvalidArgumentException` to `DuplicateLink`, which the Migrator does not catch; `Definitions/ProductAbilities.php`; `AbilityCatalogFactory`; tests `ProductsControllerUpdateTest` (new), `ProductSaveTest`, `ProductWriteAbilitiesTest`.

**Interfaces:** `ProductSave::save( int $id, array $fields, ?array $groups, bool $dry_run ): array{product: array, warnings: list<string>}`:
- It runs `ProductService::update`, then `GroupService::set_for_product` when `$groups` is given (IDs or new names, as the controller sanitises them today).
- It runs the slug-conflict check (`WpSlugConflicts`) and fires `do_action( 'affibloom_slug_conflict', … )`.
- It throws `DuplicateLink` with the offer.
- `$dry_run` runs `ProductService::check` only.
- The answer's `product` is `ProductView::fields`.

**Characterization:** `ProductsControllerUpdateTest::test_groups_are_saved_after_the_product`, `::test_a_slug_conflict_warns_and_fires_the_hook`, `::test_a_duplicate_link_answers_the_offer`, `::test_unsent_fields_are_kept`, `::test_invalid_fields_answer_422_with_fields`.

**Ability:** `update-product`:
- **Annotations:** W I; open world and quota (a new Amazon URL fetches the item); P.
- **Input:** `id` (required); any of the product fields `ProductService::update` accepts, typed one by one; `groups` (`ids` int[] and/or `names` string[]); `dry_run` (preview: `ProductService::check`).
- **Output:** `product`, `warnings`, `quota_left_today`.
- **Refusals:** 404 `affibloom_not_found`, 409 `affibloom_duplicate` (offer: use `repoint-product`), 422 fields.
- The description notes the "Amazon"-name repair.

**As built (differences from the text above):** the dry run is a separate read-only `ProductSave::check( int $id, array $fields )`, not `save(…, $dry_run)` (part 3's preview rule); `ProductService::exists()` checks a product without the "Amazon"-name rename `get()` does; the answer's `product` is `ProductView::of` (the `get-product` shape); `groups.names` are always names (`GroupService::resolve_names`), never IDs; the ability's 409 `from`/`to` are `{id, name, url}`, with no admin URL (REST keeps `page`).

**Commit:** "Let AI agents edit a product with the screen's rules"

## Task AG31: `create-products` and `start-bulk-add` (`ProductAdd`, `RateGuard`)

- [x] Done

**Files:** new `src/Application/Products/ProductAdd.php`, new `src/Interface/Abilities/RateGuard.php`; `ProductsController::create/create_selected` (462-522) delegate; `BulkAddController::start`; `Runner.php` (calls `RateGuard` for `open_world` abilities before the service); tests `ProductsControllerCreateTest` (new), `ProductAddTest`, `RateGuardTest`, `ProductWriteAbilitiesTest`.

**Interfaces:**
- `ProductAdd::from_url( string $url_or_asin ): array{id:int, duplicate:bool}`.
- `ProductAdd::from_selections( int $user, list<string> $asins ): array{ids: list<int>, failed: list<array{asin:string, reason:string}>}`: a partial success is reported, not hidden; it is not atomic today either.
- `RateGuard::check( bool $spends_quota, bool $background ): ?AbilityFailure`: first the per-user rate limit (30 a minute → 429 `affibloom_rate_limited`); then `$spends_quota` and `GuardedCatalog::left_today() <= RESERVE` → 429 `affibloom_quota_low` (interactive calls too: see "Quota and jobs", changed 2026-12-19); then `$background` and a full `JobSlots` → 429 `affibloom_busy`.
- `Ability` gains `bool $background = false`.

**Characterization:** `ProductsControllerCreateTest::test_a_known_link_answers_200_duplicate`, `::test_a_new_link_answers_201`, `::test_selections_keep_earlier_adds_when_one_fails`, `::test_an_empty_selection_is_400`.

**Abilities:**
- `create-products`:
  - **Annotations:** W O Q; P.
  - **Input:** `url` (link or bare ASIN), or `search_selections` (1–10 ASINs from this user's last `search-amazon`). Exactly one of the two, else 400.
  - **Output:** `ids`, `duplicate`, `failed`, `quota_left_today`.
  - The description says an existing link is renamed and moved to newest, as on the screen.
- `start-bulk-add`:
  - **Annotations:** W O Q, background; P.
  - **Input:** `urls` (1–10; more are refused with 422, not dropped as REST does silently), `dry_run` (counts the Amazon links that would spend quota).
  - **Output:** `total`, `quota_left_today`.
  - 409 `affibloom_bulk_running`. Progress is the existing `get-bulk-add-status`.

**As built (differences from the text above):** an existing link is saved again (so it becomes newest) and renamed only when its stored name is an Amazon error-page title; the description says exactly that. An empty `selections` falls back to the link branch, so the characterization test is `test_an_empty_selection_falls_back_to_the_link_and_is_422` (an unknown ASIN is the 400). More than 10 bulk links is a 422 checked in code; the schema allows 50, because core's schema check answers 400. `affibloom_busy` refuses background spenders only: interactive calls run inline and take no job slot. `ProductAdd::from_selections` has a `stop_at_first_failure` flag: REST stops at the first failure as today; the ability tries every selection and reports `failed`. `cron:affibloom_bulk_add` is covered by `start-bulk-add`.

**Changed after the batch (2026-12-19, Rupash's ruling):** ability calls never use the reserve, and every `open_world` ability meets a 30-a-minute per-user rate limit; see "Quota and jobs" above. `Ability` gains `?Closure $spends_quota_when` (`update-product` sets it), `RateGuard::check( bool $spends_quota, bool $background )` replaces `check( bool $background )`, and `DataInventory::TRANSIENT_PREFIXES` lists `affibloom_ability_rate_`.

**Commit:** "Let AI agents add products, one by one or in bulk, within the Amazon quota"

## Task AG32: `trash-products`, `restore-products`, `delete-product`, `repoint-product` (`ProductRestore`)

- [x] Done

**Files:** new `src/Application/Products/ProductRestore.php`; `ProductService` (`trash`, `delete`, `repoint` unchanged); `PostTypeProductRepository` (an `untrash( int $id )` that publishes and re-indexes through the existing `untrashed_post` hook); `ProductAccess::trash` refuses an ID that is not an Affibloom product through a new `ProductRepository::is_product( int $id ): bool` (post type `affibloom_product`, any status but `auto-draft`), with today's message "Could not trash product N."; `list-products` gains `status` (`published` default, `trash`, `retired`; P); tests `ProductRestoreTest`, `ProductAccessTest::test_trash_refuses_a_post_that_is_not_a_product`, `ProductWriteAbilitiesTest`, `ListProductsStatusTest`.

**Interfaces:** `ProductRestore::restore( list<int> $ids ): array{restored: list<int>, skipped: list<array{id:int, reason:string}>}`. It acts only on trashed Affibloom products and restores the desired slug (as `revive` does).

**Characterization:** `ProductsControllerDeleteTest::test_in_use_refuses_all_or_nothing`, `::test_unpublished_ids_are_skipped`, `::test_delete_removes_the_product_from_tables_and_variants` (hooks), `::test_repoint_checks_the_owner`.

**Abilities:**
- `trash-products`:
  - **Annotations:** W D; P.
  - **Input:** `ids` (1–50), `confirm`.
  - **Output:** `trashed`.
  - 409 `affibloom_in_use` + `ids`. The description says `restore-products` undoes it.
- `restore-products`:
  - **Annotations:** W I; P.
  - **Input:** `ids` (1–50).
  - **Output:** `restored`, `skipped`.
- `delete-product`:
  - **Annotations:** D (permanent); P.
  - **Input:** `id`, `confirm`.
  - **Output:** `id`, `deleted`.
  - The description says it is permanent and also removes the product from every table and its variants.
- `repoint-product`:
  - **Annotations:** D; P.
  - **Input:** `id`, `to`, `confirm`.
  - **Output:** `retired`, `to`.
  - 400 `affibloom_repoint_refused`.

**Ledger:** adds `new:restore-products` to `covers`.

**As built (differences from the text above):** no `dry_run` on the three `Always` abilities: the 409 for products in use and the 400 without `confirm` already stop the write. `repoint-product` takes no `url`: it uses the target product's own stored link. `delete-product` acts on published products only (404 otherwise), as REST does. `trash-products` skips IDs that are not published products, as REST does, and answers only what it trashed. `list-products` with `status: trash` or `retired` accepts only `page` and `per_page` (other filters are refused, not ignored) and reports no clicks, places or alerts for those rows. `untrash` forces `publish`, because the Dashboard's trash stores no earlier status. `ProductRepository` also gains `removed()` for that listing.

**Commit:** "Let AI agents trash, restore, delete and repoint products"

## Task AG33: `set-product-variants`, `set-product-fields`, `dismiss-product-alert`

- [x] Done

**Files:** new `src/Application/Variants/VariantInput.php`, `src/Application/Products/ProductFieldRowsInput.php`, `src/Application/LinkHealth/AlertDismissal.php`. `VariantsController` and `VariantAccess::set` both use `VariantInput` (today VariantAccess duplicates the cleaning). `ProductFieldsController::update/attach/detach` use `ProductFieldRowsInput`. `FieldAccess::set_rows` is unchanged: it keeps `FieldValue::clean` only, because the WordPress sanitisers would change migrated values (they strip tags and collapse whitespace). `ProductAlertsController::dismiss` and `IssueAccess::dismiss` use `AlertDismissal`. `IssueAccess` keeps its own `bar()` name check and passes `until` on. Tests: three characterization files, three service tests, `ProductWriteAbilitiesTest`.

**Interfaces:**
- `VariantInput::clean( list<array> $rows ): list<array{name:string, key:string}>`.
- `ProductFieldRowsInput::clean( list<array> $rows, array<int, Field> $fields ): list<array>`.
- `AlertDismissal::dismiss( int $product, string $type, ?int $until = null ): int`: today's type check, and an existence check through `ProductRepository::is_product` (any status). It has no capability check. The ability allows `until` only for `manage_options` users; the Extension passes it as today.

**Abilities:**
- `set-product-variants`:
  - **Annotations:** D I; P.
  - **Confirm:** `Confirm::When`. The check lists the existing variants (`key`, `name`) the new list drops.
  - **Input:** `id`, `variants` (whole list), `confirm`.
  - **Output:** `variants`, `count`. No `html`.
  - 422 fields.
- `set-product-fields`:
  - **Annotations:** D I; P.
  - **Confirm:** `Confirm::When`. The check lists the existing rows (`field`, `name`) the new list drops.
  - **Input:** `id`, `rows` (whole list, in order: `field`, `value`, `visible`, `show_name`), `confirm`.
  - **Output:** `rows`.
  - It covers the REST attach, update and detach routes and `/editor/schema/rating`.
- **Tests:**
  - `ProductWriteAbilitiesTest::test_dropping_a_variant_needs_confirm_and_lists_it`
  - `::test_dropping_a_field_row_needs_confirm_and_lists_it`
  - `::test_a_list_that_only_adds_or_reorders_needs_no_confirm`
  - `::test_an_unconfirmed_drop_changes_nothing`
- `dismiss-product-alert`:
  - **Annotations:** W I; P and `edit_post` on the product.
  - **Input:** `id`, `type` (`broken`, `out_of_stock`), `until` (ISO date; `manage_options` only, else 403).
  - **Output:** `dismiss_until`.

**As built (differences from the text above):** the three abilities live in a new `Definitions/ProductDataAbilities.php` (`ProductAbilities` is already 1,400 lines). `VariantInput::clean` also takes the product's `VariantKind`, because key cleaning depends on it. `FieldsService::replace` (new) stores a whole field-row list at once and checks it all first, so a refused call changes nothing. `/editor/schema/rating` is covered by `set-product-fields` with `{field: 1, value: "3.5"}`. `dismiss-product-alert` acts on a product of any status (REST still answers 404 for a trashed one); `type` is `out_of_stock` and maps to the stored `out-of-stock`; `until` from a non-administrator is 403 `rest_forbidden`. Lists are capped at 200 variants and 100 field rows. A missing product is `affibloom_not_found`, as in the other product abilities (REST's variants route answers `affibloom_product_not_found`). The Extension's `dismiss_issue` now refuses a non-product with "No product N.". After review, the two list abilities require every key of every row (`field`, `value`, `visible`, `show_name`; `name`, `key`), so a key left out cannot wipe a stored value; and `VariantRules` refuses a cleaned key over 191 characters (`variant_key_too_long`, 422), which also applies to the Variants tab and the Extension, where such a key used to fail at the database or be cut short.

**Commit:** "Let AI agents set variants, field rows and alert dismissals"

## Task AG34: Group writes (7)

- [x] Done

**Files:** `src/Application/Groups/GroupService.php` (new `change( int $id, array $partial )` and `set_members( int $id, list<int> $products )`, moved from `GroupAccess::set_members`, which now delegates); `GroupsController`; new `Definitions/GroupAbilities.php` writes; tests `GroupsControllerWriteTest`, `GroupServiceTest`, `GroupWriteAbilitiesTest`.

**Interfaces:**
- `GroupService::change( int $id, array{name?:string, description?:string} $partial ): Group`: unsent keys are read from the stored group.
- `GroupService::set_members( int $id, list<int> $products ): list<int>`: it checks every product is published first, then replaces and orders the members. `GroupAccess::set_members` calls it and keeps its exception and message ("No group N, or a product that is not published."). Its only change is all or nothing: a refused call leaves the group as it was.

**Abilities:**

| Ability | Annotations | Input | Output | Notes |
|---|---|---|---|---|
| `create-group` | W | `name`, `description` | `id` | 422 if the name is blank |
| `update-group` | W I | `id`, `name`?, `description`? | the group | Partial |
| `delete-group` | D | `id`, `confirm` | `id` | 409 `affibloom_group_in_use`; the description says only published products block it |
| `add-group-products` | W | `id`, `products` (1–50) | `added`, `already` | Members already in the group are listed under `already`, not refused |
| `remove-group-products` | W I | `id`, `products` | `removed` | |
| `set-group-products` | D I | `id`, `products` (whole list, in order), `confirm` | `members` | Covers the REST reorder routes and `set_group_members`. `Confirm::When`: the check lists the members (`id`, `name`) the new list drops. Test `GroupWriteAbilitiesTest::test_dropping_a_member_needs_confirm_and_lists_it` |
| `add-products-to-groups` | W | `products` (1–50), `group_ids` int[], `new_group_names` string[] | `groups`, `updated` | Kept apart, so a number is never turned into a group name |

All are P.

**As built (differences from the text above):** the writes are in the existing `Definitions/GroupAbilities.php`. `GroupService` also gained `add_all`, `remove_members` and `add_to_groups`, so adding is all or nothing too. An unpublished product in a list is 404 `affibloom_not_found` (the Extension keeps its own message). `set_members` counts a product listed twice once (it used to throw). `add-products-to-groups` refuses an unknown group id or product with 404 before it makes any group, where REST skips them; its `groups` output is a list of ids. `delete-group` is `Confirm::Always`. The Review Focus test `test_an_update_without_description_keeps_it` is in `GroupWriteAbilitiesTest`.

**Commit:** "Let AI agents create, edit and fill groups"

## Task AG35: Field writes (3)

- [x] Done

**Files:** `FieldsService` (new `change( int $id, array $partial )`); `FieldsController`; `FieldAccess::rename` uses `change`; `Definitions/FieldAbilities.php`; tests.

**Abilities** (all P):
- `create-field`: W. `name`, `type` (enum = `FieldType::choosable()`), `description`. Output: the field row.
- `update-field`: W I. `id`, `name`?, `type`?, `description`?; partial; built-in fields take `name` only, other keys give 422.
- `delete-field`: D. `id`, `confirm`. Refusals: 409 `affibloom_field_built_in`, 409 `affibloom_field_in_use` (trashed products count).

**As built (differences from the text above):** `FieldsController` keeps calling `edit()`, now a thin wrapper over `change()`, because REST ignores `type` and `description` on a built-in field and must answer as before; the ability refuses them instead with 422 `affibloom_invalid_field` (new reason `field_built_in_locked`, "A built-in field can only be renamed."). `create-field` and `update-field` answer the `list-fields` row; `delete-field` is `Confirm::Always`. Names are capped at 80 characters (`Field::NAME_MAX`) and descriptions at 1,000.
`delete-field` also refuses a field a comparison table shows (409 `affibloom_field_in_table`, `data.tables` lists the tables by id and title); since pre-release item 2 the Fields screen and REST refuse it the same way.

**Commit:** "Let AI agents create, rename and delete fields"

## Task AG36: `save-view`, `delete-view`

- [x] Done

**Files:** new `src/Application/Dashboard/SavedViewInput.php` (from `DashboardController::save_view` 315-345: filter choice with group existence check). `DashboardController` uses it. `ViewAccess::save` is unchanged: the Migrator saves views through it, and a group check there would refuse or alter views whose group has gone. Tests.

**Abilities** (both P):
- `save-view`: W. `name` (≤ 80), `id`? (replace), the filters `list-products` takes. Output: `id`. 409 `affibloom_too_many_views` at 30.
  - Unlike REST, it does **not** change the user's per-page preference (a screen side effect).
- `delete-view`: D. `id`, `confirm`.

**As built (differences from the text above):** the two abilities sit with `list-saved-views` in `Definitions/ReportAbilities.php`. The 31st view is refused as REST refuses it, 422 `affibloom_invalid_field` under `views` ("Saved view limit reached."); the `affibloom_too_many_views` code above never existed. `save-view` with an `id` starts from the user's stored view and changes only the keys sent (a filter sent empty is cleared; a stored group is kept as it is, a sent one is checked), and `name` is then optional; an `id` the user has no view under is a 404 `affibloom_not_found` and saves nothing (REST still adds). Without an `id`, `name` is required (400 `affibloom_invalid_input`, since the schema cannot say it without a root `anyOf`) and `per_page` defaults to 10. Views are per user: another user's id is a 404 on delete and never replaced. `list-products`' filter properties moved to `ProductAbilities::filter_properties()` so both abilities share them; `DashboardQuery::choose_group` gives the ability REST's group check.

**Commit:** "Let AI agents save and delete Dashboard views"

## Task AG37: Table lifecycle — `create-table`, `update-table`, `clone-table`, `delete-table`

- [x] Done

**Files:** `TablesController` (create, update, clone, delete keep their code; the `write()` map moves to `Errors::from`); `Definitions/TableAbilities.php`; tests `TablesControllerWriteTest` (characterization), `TableWriteAbilitiesTest`.

**Revision rule (every builder write in AG37–AG40):** `revision` is required, taken from `get-table`. On `TableChanged` the ability reads the table and answers 409 `affibloom_table_changed` with `data.revision`; nothing is written. Writes answer the new `revision`.

**Abilities** (all P):
- `create-table`: W. `title`, `style` (enum). Output: `id`, `revision`.
- `update-table`: W I. `id`, `revision`, any of `title`, `style`, `theme` (enum of `TableTheme`), `show_headers`, `show_field_name`. Output: the settings and `revision`.
- `clone-table`: W. `id`. Output: `id` (title gets " - Copy").
- `delete-table`: D (permanent). `id`, `confirm`. 409 `affibloom_table_in_use`.

**As built (differences from the text above):** the four abilities sit with the reads in `Definitions/TableAbilities.php`, which now also takes a `TableService` closure (`AbilityCatalogFactory` has a new `table_service` argument). The revision rule is one class, `src/Interface/Abilities/TableRevision.php`: `TableRevision::write( TableService $tables, int $id, Closure $write ): Table` runs a `fn(): ?Table` service call, answers the saved table, and on `TableChanged` throws 409 `affibloom_table_changed` with the table's current `revision` in `data` (404 `affibloom_table_not_found` when the table is gone by then, or when the write answers null); `TableRevision::input()` is the `revision` input property; `TableRevision::gone()` is the 404. AG38 to AG40 reuse it. `create-table` requires `title`; `style` is optional and defaults to column, as REST does. A title is capped at 10,000 characters: neither the screen nor REST caps it, and the post's title column holds 65,535 bytes at most five bytes a character. `update-table` with no setting sent is refused with 400 `affibloom_invalid_input` and writes nothing (REST would only move the revision); a stale revision is judged before the title is checked. `clone-table` and `delete-table` answer an unknown table with the abilities' 404 sentence "That table does not exist.", where REST says "Table is not found". `delete-table` answers its `id`. `TablesController` now takes its refusals (`TableChanged`, `TableInUse`, `TableRuleBroken`, `InvalidField`) from `Errors::from`, and its own `broken()` map is gone; its answers are pinned unchanged by `TablesControllerWriteTest`, and `ErrorsTest` pins each rule's code, status and words in place of comparing with `broken()`.

**Commit:** "Let AI agents create, change, copy and delete tables"

## Task AG38: Table products — `add-table-products`, `remove-table-product`, `set-table-product-badge` (`TableCellInput`)

- [x] Done

**Files:** new `src/Application/Tables/TableCellInput.php`. It takes `TableCellValue::clean` (`Interface/Rest/TableCellValue.php:30-41`), the button JSON parse (`TablesController.php:503-521`) and the badge cleaning (`ProductInput::icon_markup`). `TablesController` and the abilities both use it; `TableCellValue` is removed once unused. Tests.

**Abilities** (all P):
- `add-table-products`: W. `id`, `revision`, `product` or `group` (exactly one). Output: `revision`, `product_count`, `skipped` (group members already in the table).
- `remove-table-product`: D. `id`, `revision`, `product`, `confirm`. The description says its cells go, and the whole layout when it is the last product.
- `set-table-product-badge`: W I. `id`, `revision`, `product`, `badge`.

**As built (differences from the text above):** the three abilities sit with the others in `Definitions/TableAbilities.php`; tests are in `TableProductAbilitiesTest.php`. `TableCellInput` has `value`, `button`, `button_of` (for AG40's `{text, url}`), `badge` and `BADGE_MAX`; `TableCellValue` is gone. `TableService` gained `group_product_ids()` for the `skipped` list. `add-table-products` answers 400 `affibloom_invalid_input` when both or neither of `product` and `group` are sent. Its refusals are REST's: 422 `affibloom_table_product_invalid` for a product that is not published, 409 `affibloom_table_product_exists`, 422 `affibloom_table_group_invalid`. A group with no published members, or whose members are all in the table already, adds nothing and is not refused, as in REST, but still moves the revision. `skipped` lists the group's published members the table already had, in group order; a single product answers `[]`. `remove-table-product` answers `revision` and `product_count`; a product not in the table is 404 `affibloom_table_product_missing`. `set-table-product-badge` also answers the stored `badge`; its `badge` is capped at 10,000 characters by the ability alone (neither the screen, REST nor storage limits it), and an empty badge clears it.

**Commit:** "Let AI agents put products in tables and badge them"

## Task AG39: Table rows — `add-table-row`, `remove-table-row`, `add-table-row-field`, `remove-table-row-field`, `move-table-field`, `reorder-table`

- [x] Done

**Files:** `Definitions/TableAbilities.php`; tests. The service methods exist: `add_line`, `remove_group`, `add_field`, `remove_field`, `move_field`, `order`.

**Abilities** (all P; every one takes `id` and `revision`):
- `add-table-row`: W. Output: `row` (the new id), `revision`.
- `remove-table-row`: D. `row`, `confirm`.
- `add-table-row-field`: W. `row`, `field`. Refusals: 409 `field_exists` or `no_products`; 404 for a missing row.
- `remove-table-row-field`: W. `row`, `field` (values kept).
- `move-table-field`: W. `row`, `field`, `to_row`, `position`.
- `reorder-table`: W I. Exactly one of `products` (int[]), `rows` (string[]), `cell` (`{row, fields}`).

A missing row answers 404 `affibloom_table_row_missing` from the ability. REST keeps its `affibloom_table_field_missing` code, recorded as a finding.

**As built (differences from the text above):** the six abilities sit in `Definitions/TableAbilities.php` after `set-table-product-badge`; tests are in `TableRowAbilitiesTest.php`, and the REST routes are pinned by six new tests in `TablesControllerWriteTest`. Each takes `id` and `revision` and answers `revision` (`add-table-row` also answers `row`, taken from the last row of the saved table). `row` and `to_row` are strings with `pattern` `^[^\x00-\x1f\x7f]+$` (any id without control characters: ids are only looked up by exact match, never made from input and printed escaped, and a table moved in by the Lasso Migrator or put by the Extension may hold ids with a dot or a space; this plugin makes ids `g_` and 12 hex digits), `minLength` 1 and `maxLength` 200 (the ability's own limit). The pattern is checked as core does, in `#` delimiters with the `u` flag. A missing row is 404 `affibloom_table_row_missing` from the ability: `row_write()` tells a missing row from a missing field by re-reading the table, and only when that table still has the revision the call sent: one that moved on answers 409 `affibloom_table_changed` with `data.revision`, and one that is gone answers 404 `affibloom_table_not_found`. A field the row does not hold keeps REST's 404 `affibloom_table_field_missing`. REST is unchanged. The first row cannot be removed: `remove-table-row` refuses it with the same 404 `row_missing` and a message that says so. The values of a removed row or field are kept (D7); a row emptied by `remove-table-row-field` goes too, except the first row (as the builder does). A field can sit in one row of a table only, so adding one the table already holds is 409 `affibloom_table_field_exists` whatever row is named. `reorder-table` takes `products`, `rows` or `cell` `{row, fields}`; `rows` goes to the service as `groups`; two or none of the three is 400 `affibloom_invalid_input`. A list that is not the table's own is 409 `affibloom_table_invalid_order` with a clearer message than REST's "Invalid data", and `move-table-field` with `to_row` equal to `row` is 409 `affibloom_table_field_exists` with its own message (the table raises it before it checks that the row exists or holds the field, so the message says only that `to_row` is the same as `row`); both keep REST's code and status. `position` is optional (default 0, first). `TableRevision::write()` now documents `@throws TableRuleBroken`. The same commit carries the AG37 review's wording fixes (`create-table`'s title cleaning, `update-table`'s 400 code).

**Commit:** "Let AI agents shape a table's rows and fields"

## Task AG40: `set-table-cell`

- [x] Done

**Abilities:** `set-table-cell`: W I; P. Input: `id`, `revision`, `product`, `field`, and `value` (string) or `button` (`{text, url}`) for button fields. Output: `revision`, `value`. Refusals: 422 for an empty button text or a missing Secondary URL; 404 `affibloom_table_cell_missing`.

**As built (differences from the text above):** `set-table-cell` sits in `Definitions/TableAbilities.php` after `reorder-table`; tests are in `TableCellAbilitiesTest.php`. `TableCellInput` gained `VALUE_MAX` (10,000), `BUTTON_TEXT_MAX` (1,000) and `BUTTON_URL_MAX` (2,000): the ability's own limits, as neither the screen, REST nor storage limits a cell. Exactly one of `value` or `button` is required; both or neither, `value` for a button field, or `button` for any other kind is 400 `affibloom_invalid_input` with its own message. It cleans through `TableCellInput::value` and `::button_of`, so the stored bytes match REST. A button with no text or a Secondary Button with no address is REST's 422 `affibloom_invalid_field` with REST's words; text made only of tags that `wp_kses_post` keeps (`<i></i>`) is accepted, as on the screen (the tests' stand-in for `wp_kses_post` removes `<i>`, so they use `<script></script>` for the refused case). A cell the table does not have (product not in the table, field in no row, or field not in the library) is 404 `affibloom_table_cell_missing`, REST's code with a clearer message. Writes go through `TableRevision::write`. Output: `revision`, `value` (as stored; a button answers its text) and, for a button only, `url`; for the Primary Button `url` is the address the cell keeps, and readers always go to the product's current link. The field, the shape of `value`/`button` and a button's text and address are checked before the table is read, so an unknown table with an unknown field or a bad shape answers that 400 or 422 rather than 404 `affibloom_table_not_found`, and a stale call with a bad shape answers it rather than 409; the description says both. The same commit carries the AG38 review's fixes: the `add-table-products` description (a group call that adds nothing still moves the revision) and a Price-cell test in `TableCellInputTest`.

**Commit:** "Let AI agents fill table cells"

## Task AG41: Opportunities — `set-opportunity-dismissed`, `assign-opportunity-product`, `create-products-from-detected-links`

- [x] Done

**Files:**
- `OpportunityService`: new `row_for( int $post, string $url ): ?int`. `OpportunityAccess::tie/untie/dismiss` are unchanged. They are the migration operations: a link tied by post and URL across every row it has, without the screen's published-product and in-content rules. The Migrator's link conversion and its revert call them. The abilities use the screen's rules through `OpportunityService`.
- New `src/Application/Monetize/AutoDetectRun.php`: the cron body (`AutoDetectCron::run`: setting check, 5-minute `OptionLock`, batch of 100). `AutoDetectCron` calls it.
- Tests: `OpportunitiesControllerWriteTest`, `OpportunityAccessTest`, `AutoDetectRunTest`, `ContentWriteAbilitiesTest`.

**Interfaces:** `AutoDetectRun::run(): array{created:int, locked:bool, off:bool}`.

**Abilities:**
- `set-opportunity-dismissed`:
  - **Annotations:** W I.
  - **Permission:** P and `edit_post` on the host post.
  - **Input:** `row`, or `post` + `url`; `dismissed` (bool).
- `assign-opportunity-product`:
  - **Annotations:** W I.
  - **Permission:** P and `edit_post` on the host post.
  - **Input:** `row`, or `post` + `url`; `product` (0 = undo).
- **Permission with `row` (both abilities):** `Permissions::products_and_edit_post()` reads only the post key, so a call that sends only `row` would always be refused. The permission check must find the host post from the row (`OpportunityService`/the link locations store) and check `edit_post` on that post; a row that does not exist is refused. Tests: `ContentWriteAbilitiesTest::test_a_row_only_call_checks_edit_post_on_the_rows_host_post` and `::test_a_row_that_does_not_exist_is_refused`.
  - **Refusals:** 404 `gone`, 409 `in_content`, 422 `no_product`. Post content is never edited.
- `create-products-from-detected-links`:
  - **Annotations:** W O Q, background; P.
  - **Output:** `created`, `quota_left_today`. 409 `affibloom_busy` when locked; 409 `affibloom_auto_detect_off` when the setting is off.

**As built (differences from the text above):** the three abilities are in a new `Definitions/ContentWriteAbilities.php`, registered after `ContentAbilities`. The row permission is a closure there (`Permissions.php` is unchanged): the products right first, then with `row` the host post through `OpportunityService::host_of( row )` and `edit_post` on it; a row that does not exist is refused by the permission check (403), where REST answers 404. Only with `post` and `url` both (and no `row`) it is `Permissions::products_and_edit_post( 'post' )`, and `OpportunityService::row_for( post, url )` (the lowest row of that link in the post; to act on another place of the same link, send its `row`) runs in execute: no matching row is 404 `affibloom_location_gone`. A call naming its place wrongly (a row with a post or url, neither, `post` alone or `url` alone) passes permission after the products right and is 400 `affibloom_invalid_input` before anything is read. `assign-opportunity-product` with `product` 0 undoes, as REST's DELETE does. Refusals use REST's codes and messages through new `Errors` factories (404 `affibloom_location_gone`, 409 `affibloom_tied_in_content`, 422 `affibloom_invalid_product`). `create-products-from-detected-links` shares `AutoDetectRun` with the cron (setting, 5-minute `OptionLock`, batch of 100); it answers 409 `affibloom_auto_detect_off` or 409 `affibloom_busy` (another detection run holds the lock), after `RateGuard`'s 429 `affibloom_quota_low`, 429 `affibloom_busy` (job slots full) or 429 `affibloom_rate_limited`; the description tells the two `affibloom_busy` apart. Like the cron, it takes no job slot while running. REST controllers and `OpportunityAccess` are unchanged and pinned by `OpportunitiesControllerWriteTest` and `OpportunityAccessTest`; `AutoDetectCron` is pinned by `AutoDetectCronTest`. The same commit corrects the guide's table wording from the AG39 review (the first row cannot be removed; two or more of `reorder-table`'s keys is a 400).

**Commit:** "Let AI agents act on link opportunities"

## Task AG42: `check-product-link`, `run-due-jobs`

- [x] Done

**Files:** `LinkCheckService::check` (exists); the CLI's result wording stays in `CheckLinksCommand`. New `src/Application/Jobs/DueJobsRun.php`: the controller's `{status, message, ran}` logic, which `JobsController` now calls. Tests.

**Abilities** (both P):
- `check-product-link`:
  - **Annotations:** W O Q (Amazon items).
  - **Input:** `id`.
  - **Output:** `result` (`ok`, `broken`, `out_of_stock`, `not_sent`, `skipped`), `issue`, `since`, `quota_left_today`.
  - A first failure schedules the second check in an hour, as cron does.
- `run-due-jobs`:
  - **Annotations:** W O Q, background.
  - **Input:** `limit` (1–3).
  - **Output:** `ran`, `cron_works`.
  - The description says it runs only when WP-Cron is broken.

**As built (differences from the text above):** both abilities are in a new `Definitions/LinkHealthAbilities.php`, listed after `ContentWriteAbilities` (catalog 80), not in `ReportAbilities`, so that class's constructor and its six test builders stay as they are. `DueJobsRun` (Application/Jobs) holds the run-due answer; `JobsController` builds it from its unchanged constructor arguments, pinned by `JobsControllerWriteTest`. `DueJobs::run_due( now, ?limit )` lets a caller lower the run; Settings' "Maximum cronjobs at a time" stays the ceiling, and REST passes no limit. `check-product-link` answers `ok`, `broken`, `out_of_stock`, `not_sent` (the check could not be made: WordPress refused to send the request, or Amazon did not answer because it throttled, the day's quota was used up or it returned an error; nothing is stored, try again later) or `skipped` (a product the plugin never checks, such as an Amazon item while the API is not set up; nothing is asked); an unknown or unpublished product is 404 `affibloom_product_not_found`. `issue` and `since` come from the stored row as the CLI prints them, with "second check due in an hour" after a first failure. That first failure schedules the second check through `LinkCheckCron::schedule_second_check`, which the cron's `product()` now also uses and which first clears the product's waiting second check (WordPress drops an identical event within ten minutes of a pending one, so a flapping link would keep the early one), decided by `CheckOutcome::second_check_due()`. Quota is narrowed from the blanket list: `check-product-link` spends quota only when `ProductService::may_check_amazon( id )`, so at the reserve only an Amazon item with the API set up is refused (429 `affibloom_quota_low`) and other links can still be checked; it always meets the per-user rate limit. `run-due-jobs` is a background spender; when WP-Cron works it runs nothing and answers `ran: []`, `cron_works: true` (REST answers "Cron is working well." with 200), and it answers `quota_left_today` as every spender does. Ledger keys moved: `rest:POST /jobs/run-due`, `cli:wp affibloom check-links` (its `--all` is AG50's) and `cron:affibloom_link_check_product`.

**Commit:** "Let AI agents check a link now and run stuck jobs"

## Task AG43: `search-amazon`, `lookup-amazon-item` (`AmazonResults`, `AmazonLookup`)

- [x] Done

**Files:**
- New `src/Application/Amazon/AmazonResults.php`: `search_item` shaping, `AmazonController.php:209-219`.
- New `src/Application/Amazon/AmazonLookup.php`: the CLI-only checks from `AmazonCommand.php:79-101` (ASIN, store, not set up, refused) and `--raw`. `AmazonCommand` calls it; its printing stays in the CLI.
- Tests: `AmazonControllerSearchTest`, `AmazonCommandTest`, `AmazonLookupTest`, `AmazonWriteAbilitiesTest`.

**Abilities:**
- `search-amazon`:
  - **Annotations:** W O Q; P.
  - **Input:** `keywords`, `page` (1–10).
  - **Output:** `items` (asin, title, image, price, url), `page`, `has_more`, `quota_left_today`.
  - The description says results are kept for an hour for `create-products`.
- `lookup-amazon-item`:
  - **Annotations:** W O Q; P (`raw`: S).
  - **Input:** `asin`, `country`?, `cached_only`, `raw`, `resources` (array) or `all_resources`.
  - **Output:** the normalised item, `raw`?, `quota_left_today`.
  - `cached_only` makes no Amazon call. It covers `ext:Api::amazon_product`.

**As built (differences from the text above):** both abilities are in a new `Definitions/AmazonWriteAbilities.php`, listed after `AmazonAbilities` (catalog 82), so `AmazonAbilities`' one-argument constructor and its test builders stay as they are. `AmazonResults` (Application/Amazon) holds the search-result and page shaping that `AmazonController::search` now calls (REST answers unchanged, pinned by `AmazonControllerSearchTest`) and the lookup's item shape. `AmazonLookup` holds the `wp affibloom amazon get` checks (ASIN, store, not set up, refused by Amazon) and the `item`, `raw` and stored-copy reads; it throws `LookupRefused`, whose message is the CLI's sentence, so `AmazonCommand` only prints (pinned by the expanded `AmazonCommandTest`). `search-amazon` goes through `AmazonSearchService`, so its results are the same one-hour transient `create-products` reads, and a `SearchRefused` is mapped as REST answers it (409 `affibloom_search_not_configured`, 503 `affibloom_search_unavailable`, 502 `affibloom_search_failed`). `lookup-amazon-item` answers `source` (`amazon` or `cache`), `item` (its own normalised shape, or null), `raw` (`{status, body}` or null) and `quota_left_today`; its refusals are 409 `affibloom_amazon_not_configured`, 409 `affibloom_amazon_refused`, 404 `affibloom_amazon_item_not_found`, 503 `affibloom_amazon_unavailable` (with `retry_after` when Amazon gave a wait) and 502 `affibloom_amazon_failed`, and an impossible mix of keys is 400 `affibloom_invalid_input`. Its permission is a closure that needs the products right, and the settings right as well when `raw` is set, and builds no service. `cached_only` reads the stored copy through `AmazonLookup::cached` (what `ext:Api::amazon_product` returns; nothing stored is `item: null`, not an error) and skips the reserve check through `spends_quota_when`, but still counts towards the 30 calls a minute. With `raw`, `item` is null (one Amazon call, not two). There is no REST lookup route. Ledger keys moved: `rest:GET /amazon/search`, `cli:wp affibloom amazon get` and `ext:Api::amazon_product`. Never run against the real Amazon API: plugin-dev has no Amazon credentials, so every Amazon answer is from `FakeAmazonCatalog`; the live checks covered only "Needs the Amazon API", the schema refusals, the key-mix 400s, `cached_only` with nothing stored, and the permission refusal.

**Fix round after the AG43 review:** the cached item also carries `monetized_url` and `is_prime` (both optional in the output schema, as the Extension's `amazon_product` gives them); the live item cannot give them (the tag-ruled link is made when a product is saved, and no fetch sets Prime), so the description says a live item has neither. The lookup description now says that `price`, `savings` and `basis` are display strings, that a stored item's currency defaults to USD when Amazon gave none (a live one answers ""), and that a stored item's `availability` is always empty. The search description is exact about a blank search (no items with credentials set up, still a 409 `affibloom_search_not_configured` without them) and says refused credentials show in `get-amazon-status`. A field id above `FieldLibrary::MAX_ID` in the stored library is skipped, so the counter cannot overflow to a float.

**Amazon error codes:** each ability that wraps a REST route keeps that route's codes, so REST and the ability agree; the lookup has no route, so it has its own.

| Failure | `search-amazon` (as `GET /amazon/search`) | `lookup-amazon-item` (no route) | `refresh-product-amazon` (as the refresh route) |
|---|---|---|---|
| Credentials refused by Amazon (stored mark) | 409 `affibloom_search_not_configured` | 409 `affibloom_amazon_refused`, in the ability's own sentence, with Amazon's cleaned reason and the time as `reason` and `at` in `data` (cleaned by `AmazonStatus::clean_refusal`, as the status card shows it) | 409 `affibloom_amazon_not_configured` |
| Throttled or unavailable (also a refused token call, `AuthFailed`) | 503 `affibloom_search_unavailable`, with `retry_after` in `data` (the ability only) when Amazon gave a wait | 503 `affibloom_amazon_unavailable`, with `retry_after` when Amazon gave a wait | 502 `affibloom_amazon_failed` ("Amazon fetch failed (Throttled).") |
| Not found | no error: no items | 404 `affibloom_amazon_item_not_found` | 502 `affibloom_amazon_failed` ("Amazon fetch failed (NotFound).") |


**Commit:** "Let AI agents search Amazon and look up an item"

## Task AG44: `refresh-product-amazon`, `start-amazon-bulk-sync`

- [x] Done

**Files:** `AmazonResults` gains the refresh shaping and the error map (`AmazonController.php:295-326`); `AmazonController` delegates; tests.

**Abilities** (both P):
- `refresh-product-amazon`:
  - **Annotations:** W O Q.
  - **Input:** `id`.
  - **Output:** name, renamed, image_url, features, price, out_of_stock, last_updated, `quota_left_today`.
  - **Refusals:** 404, 422 `not_amazon`, 409 `not_configured`, 502 `failed` (with the kind, e.g. Throttled).
  - The description says the data is stored even when the image is missing (502 `no_image`).
- `start-amazon-bulk-sync`:
  - **Annotations:** W O Q, background.
  - **Input:** `dry_run` (pending count, quota needed).
  - **Output:** `AmazonStatus::sync_answer` + `quota_left_today`.
  - **Refusals:** 409 running or not configured; 400 nothing pending.

**As built (differences from the text above):** both abilities are in `Definitions/AmazonWriteAbilities.php` (catalog 84). `AmazonResults` holds the refresh shaping and the refusal maps of refresh and bulk-sync start; `AmazonController` and `Errors` both use them, so REST and the abilities answer the same codes and words (pinned by `AmazonControllerRefreshTest`). `refresh-product-amazon` answers 404 `affibloom_not_found`, 422 `affibloom_not_amazon`, 409 `affibloom_amazon_not_configured` (also for credentials Amazon refused), 502 `affibloom_amazon_failed` (with the kind) and 502 `affibloom_amazon_no_image`. The text above is not exact about `no_image`: the Amazon row is stored only when the item is complete (a title and an http, https or data: image link), so with no image link nothing is stored; with an http or data: image the row is stored, the product is left as it was, and the answer is still 502 `affibloom_amazon_no_image`. It spends quota only when `ProductService::may_check_amazon( id )` holds (as `check-product-link`), so at the reserve its own 404, 422 and 409 still answer and only a call that would ask Amazon gets 429 `affibloom_quota_low`. `start-amazon-bulk-sync` is a background spender answering `AmazonStatus::sync_answer`, `dry_run: false` and `quota_left_today`; refusals 409 `affibloom_bulk_sync_running`, 409 `affibloom_bulk_sync_not_configured`, 400 `affibloom_bulk_sync_nothing`, after the guard's 429s. Its `dry_run` comes from a new read-only `BulkSyncService::preview()`: `pending`, `would_sync` (at most 500), `quota_needed` (about one Amazon request per product at most while Amazon answers normally; the run asks for up to ten at a time, so usually far fewer; failed or throttled requests cost more), `running` and `configured`; it never refuses and, like every preview, is answered before the guard. Fix round: the refresh answer's `last_updated` is when the Amazon data in the answer was fetched, stored only when the item has a title and an image (REST does the same); `may_check_amazon` uses `Asin::from()`, so a malformed stored ASIN is the promised 422 at the reserve (the link check files such an ASIN as a broken link without asking Amazon, so the tightening is right for `update-product` and `check-product-link` too); and the start, in the ability only, is refused with 429 `affibloom_quota_low` (data: `quota_needed`, `quota_left_today`) when `quota_needed` is more than `quota_left_today` minus `GuardedCatalog::RESERVE`, after `RateGuard` and before `start()`; the screens' start is unchanged. A run can still spend more than its bound when Amazon fails requests; that residual risk is accepted. Ledger keys moved: `rest:POST /products/{id}/amazon/refresh`, `rest:POST /amazon/bulk-sync` and `cron:affibloom_amazon_bulk_sync`. Never run against the real Amazon API (plugin-dev has no Amazon credentials): the live checks covered not-Amazon 422, unknown 404, the `dry_run` preview, "Needs the Amazon API" on start, the schema 400 and the permission refusal.

**Commit:** "Let AI agents refresh Amazon data and start a bulk sync"

## Task AG45: `validate-amazon-credentials`, `set-default-tracking-id`

- [x] Done

**Abilities:**
- `validate-amazon-credentials`:
  - **Annotations:** W O; S.
  - **Input:** `credential_id`, `secret`, `partner_tag`, `version`, `country`.
  - **Output:** `state`, `message`, never the secret or credential ID.
  - **Refusals:** 422 missing, 401 rejected, 503 unavailable.
  - Cleaning as `AmazonController.php:337-344`, moved into `AmazonResults::credentials_input`.
  - Test: `AmazonWriteAbilitiesTest::test_the_secret_is_in_no_output_and_no_log_line`.
- `set-default-tracking-id`:
  - **Annotations:** W I; S.
  - **Input:** `tracking_id`.
  - **Output:** `tracking_id`.
  - A refusal (REST answers 200 `tracking-refused`) becomes 422 `affibloom_invalid_tracking_id`.

**As built (differences from the text above):** both abilities are in `Definitions/AmazonWriteAbilities.php` (catalog 86), both S. `AmazonResults::credentials_input` holds the cleaning that `POST /amazon/validate` and the ability share (REST unchanged, pinned by `AmazonControllerValidateTest`). `validate-amazon-credentials` runs `CredentialsService::validate`, the Settings card's own flow: nothing is required (a blank `credential_id` or `secret` keeps the stored one, as on the card), valid credentials are saved and replace the stored ones (with the store, when it differs), and a rejection stores the typed values marked refused with Amazon's reason, so the site no longer counts them as validated — today's screen behaviour, which the description and the guide state. Missing fields (422 `affibloom_amazon_missing`) and an unavailable Amazon (503 `affibloom_amazon_unavailable`) change nothing; a rejection is 401 `affibloom_amazon_rejected`; each carries `data.state` as REST does. It is W O, `Confirm::Never` (the plan lists it under neither `Always` nor `When`), and spends no catalogue quota (a token call is not a catalogue request). Because the Runner logs the message of any unmapped exception, the ability answers any unexpected error as a generic 500 `affibloom_failed`, so a secret in a storage error cannot reach the agent log; `test_the_secret_is_in_no_output_and_no_log_line` searches answers, error data, descriptions, schemas, the agent and Amazon logs and recorded actions. `set-default-tracking-id` calls `SettingsService::set_tracking_id`; a refusal is 422 `affibloom_invalid_tracking_id` where REST answers 200 `tracking-refused` (pinned by `SettingsRestTrackingIdTest`). Unlike REST, which keeps the saved store for an unknown or blank country, the ability refuses one with core's 400 `ability_invalid_input`. Ledger keys moved: `rest:POST /amazon/validate` and `rest:POST /settings/tracking-id`. Never run against the real Amazon API: the live checks covered tracking IDs (saved, tags and spaces cleaned, refused), the missing-fields 422 (which calls nothing outside) and the permission refusal.

**Owner's decision after C.8 (2026-12-19):** `validate-amazon-credentials` is `Confirm::When` and destructive. When credentials are already stored (any of the Credential ID, Secret, Version or Partner tag is non-empty, refused ones included), a call that would replace a stored field with a different value after the save's own cleaning, or change the store, is refused with 400 `affibloom_confirm_required` whose data is `would_change: [{key}]` (`credential_id`, `secret`, `version`, `partner_tag`, `country`), never a value. A blank or omitted Credential ID or Secret keeps the stored one and is not a change; a field with nothing stored is filled, not replaced. The first setup and a re-check of the stored values need no confirm. The check only reads, runs before the rate guard (a refusal asks nothing of Amazon and costs no outside call), and the screen and REST are unchanged. Anyone with the settings right can learn whether a guessed Secret equals the stored one (refused if not, validated if so); the same person can already replace the credentials, so this is accepted. Live on plugin-dev with made-up stored values (restored): a new Secret, Partner tag and store were refused naming `secret`, `partner_tag` and `country`, nothing stored changed, no made-up value reached the logs, and an editor without the right was refused.

**Commit:** "Let AI agents connect Amazon and set the tracking ID"

## Task AG46: `update-settings`, `update-display-settings` (`SettingsSave`)

- [x] Done

**Files:** new `src/Application/Settings/SettingsSave.php`, from `SettingsRestController::save_tab` (165-209) and `save_display` (219-238). `SettingsRestController` uses it in **off** mode (unchanged) and the abilities in **keep** mode. `SettingsAccess::save` (Extension) keeps calling `SettingsService::import` and is unchanged: the Migrator saves `permission` through it from WP-CLI. Tests: `SettingsRestControllerSaveTest` (characterization), `SettingsSaveTest`, `SettingsWriteAbilitiesTest`.

**Interfaces:** `SettingsSave::tab( string $tab, array $values, bool $keep_missing, bool $is_admin ): array{saved: list<string>, refused: list<string>, notice: string}`. It contains:
- the admin-only keys (`permission`, `delete_data_on_uninstall`): refused for a non-admin. `$is_admin` comes from the caller (REST and the ability pass `current_user_can( 'manage_options' )`), so `SettingsSave` itself never reads the current user;
- the geni.us switch, the credentials save for `amazon`/`setup_amazon`, the scan-scope rebuild, and `affibloom_settings_saved`.

`SettingsSave::display( string $type, array $values, bool $keep_missing, bool $clear_phone_overrides ): array` merges `elements` and the phone layout with the current config in keep mode.

**Abilities** (both S):
- `update-settings`:
  - **Annotations:** W I.
  - **Input:** `tab` (enum), `values` (object whose keys are checked against the tab's fields in the callback, refused keys listed).
  - **Output:** `saved`, `refused`.
  - The admin-only keys need `manage_options`: 403 `affibloom_admin_only`, not a silent keep. This check comes before the confirm check.
  - **Confirm:** `Confirm::When`. Changing `permission` or `delete_data_on_uninstall` to a value different from the stored one needs `confirm: true`. The refusal lists `would_change: [{key, from, to}]`.
  - **Tests:**
    - `SettingsWriteAbilitiesTest::test_changing_permission_needs_confirm_and_lists_the_change`
    - `::test_turning_on_delete_data_on_uninstall_needs_confirm`
    - `::test_sending_the_stored_value_needs_no_confirm`
    - `::test_a_non_admin_is_refused_before_confirm_is_asked`
    - `::test_an_unconfirmed_change_writes_nothing`
- `update-display-settings`:
  - **Annotations:** W I.
  - **Input:** `type` (single, grid, list), `values`, `clear_phone_overrides`.
  - **Output:** `saved`, `refused`.

**As built (differences from the text above):** both abilities are in the new `Definitions/SettingsWriteAbilities.php` (catalog 88), both S. `SettingsSave::tab( tab, values, keep_missing, is_admin, api = [] )` answers `saved`, `refused`, `notice` and `unverified`; it is the one save of the tabs (admin-only keys, the geni.us switch, the credentials card, `affibloom_settings_saved`); the scan-scope rebuild stays in `SettingsService`. Keep mode uses `SettingsService::import`, so a key not sent keeps its value; REST uses off mode and is unchanged (pinned by `SettingsRestControllerSaveTest`, written first, passing unedited after the refactor). `SettingsSave` still keeps the admin-only keys silently for a non-admin, so REST's answer does not change; the ability itself answers 403 `affibloom_admin_only` (with `data.keys`) before the confirm check. `update-settings` takes `tab` (general, display, amazon, and the hidden `logs` and `import`: Enable Logs, and the Extension's `tracking_id_blacklist`, `default_thumbnail` and `education_hidden`, the closed Opportunities intro boxes, so every key `rest:POST /settings/tabs/…` and `ext:Api::save_settings` save can be set; neither needs confirm or `manage_options`; the wizard's `setup_*` tabs are not offered, as each repeats keys of general, display and amazon) and `values` (1–40 keys; a text is at most 20,000 characters, `custom_css` 100,000 as the screen has no cap, a list 200 items of 200 characters); `get-settings` answers the same five tabs; keys that are not fields of the tab are refused and listed, and their values are never read. Credentials are never input: on the amazon tab keep mode re-saves the stored card whole, and when the stored credentials are not validated for the store the save asks Amazon for a token, as the screen does, so the ability is W I **O** (not the plan's W I) and counts toward the 30-a-minute limit; it spends no catalogue quota; the answer may carry `amazon_unverified` (`kept`, `refused`). `update-display-settings` takes `values` in the `preview-display` shape (`layout.phone`, while `get-display-settings` answers `layout.mobile`; the description says so, and that `preview-display` replaces the saved phone overrides where this call merges them, so a preview of the merged result needs the saved overrides sent too); `elements` and the phone layout merge with the stored config through three new `DisplaySettingsService` input markers, and `clear_phone_overrides` clears first; empty `values` without it is 400 `affibloom_invalid_input`. Site-wide display fields are saved by `update-settings` with `tab: display`. Ledger keys moved: the REST tab and display routes, `ext:Api::save_settings`, `ext:Api::save_display`. Live on plugin-dev (restored): one switch changed and every other kept; an unknown key refused and listed; turning on `delete_data_on_uninstall` refused without `confirm` and saved with it; one grid element changed and the other eight kept; empty display values refused; an editor refused. Never run against the real Amazon API.

**Commit:** "Let AI agents change settings without turning off what they did not mention"

## Task AG47: `reset-display-settings`, `apply-link-default-to-all`

- [x] Done

**Files:** `LinkDefaultsService` gains `count_affected( string $key, bool $on ): int` for `dry_run` (a count query on `ProductRepository`). `SettingsRestController::reset_display` loses nothing; its reload URL stays REST's. Tests.

**Abilities** (both S):
- `reset-display-settings`: D. `confirm`. Output: `reset: true`. The description says it also resets shared display-tab keys such as `show_disclosure`.
- `apply-link-default-to-all`: D, `Confirm::Always`, preview `LinkDefaultsService::count_affected`.
  - Input: `key` (enum of `LinkDefaultsService::KEYS`), `on`, `dry_run`, `confirm`.
  - Output: `updated`; for a dry run, `dry_run: true` and `would_update`.
  - The refusal without `confirm` carries the preview's `would_update`.
  - Tests:
    - `SettingsWriteAbilitiesTest::test_link_default_dry_run_writes_nothing`: `ProductRepository::set_flag_for_all` is never called; on plugin-dev the products' flags are the same before and after.
    - `::test_link_default_dry_run_with_confirm_still_writes_nothing`
    - `::test_link_default_without_confirm_lists_the_count`

**As built (differences from the text above):** both abilities are in `Definitions/SettingsWriteAbilities.php` (catalog 90), both S, destructive, idempotent, closed-world, `Confirm::Always`. `reset-display-settings` calls the new `SettingsSave::reset_display()`, which REST's `reset_display` also uses (its reload URL is still REST's; pinned by `SettingsRestControllerResetTest`, written first). It takes only `confirm` and answers `reset: true`; it resets the three display types and the column count, plus all eight display-tab keys (`disclosure_text`, `show_price`, `show_disclosure`, `show_disclosure_grid`, `show_disclosure_table`, `link_from_display_title`, `keep_site_stripe_ui`, `custom_css`), `show_disclosure` (shared with General) included; it has no dry run (a `dry_run` is core's 400 `ability_invalid_input`, or the Runner's 400 `affibloom_invalid_input` if the schema is skipped), fires no hook, and changes no other setting. `apply-link-default-to-all` takes `key` (enum of the six), `on`, `dry_run` and `confirm`. Its preview is `LinkDefaultsService::count_affected`, built on the new read-only `ProductRepository::count_flag_differing` (one SELECT counting products of any status with no row, or the other value, for the switch, so a product whose duplicate rows hold both values is counted too; `link_cloaking` maps to `cloak`). A dry run answers `dry_run: true` and `would_update`, also with `confirm`; the refusal without `confirm` carries the same `would_update`. With `confirm` it answers `updated` as REST does: every product holding the value afterwards, so it can be larger than `would_update` (the descriptions say so). Ledger keys moved: `rest:POST /settings/display/reset`, `rest:POST /settings/link-defaults/apply`. Live on plugin-dev (restored): the dry run (also with `confirm`) answered `would_update: 1` and product 116's flag was unchanged; without `confirm` refused and unchanged; with it `updated: 1` and the flag changed; an unknown key was core's 400; an editor refused; reset refused without `confirm`, and with it the grid columns went from 2 back to 3.

**Commit:** "Let AI agents reset display settings and apply a link default to every product"

## Task AG48: `add-icon`, `remove-icon` (`IconUpload`)

- [x] Done

**Files:** new `src/Application/Icons/IconUpload.php` (the attachment checks from `IconsController.php:99-103`: `read_post`, image, SVG/PNG/WebP); `IconsController` delegates; tests.

**Abilities** (both S):
- `add-icon`: W. `attachment_id`. Output: `class`. Refused icons: 422 `affibloom_icon_refused` (REST: 200 with a failure flag).
- `remove-icon`: D. `class`, `confirm`. Refused: 422 `affibloom_icon_kept` (built-in or unknown).

**As built (differences from the text above):** `IconUpload` (`Application/Icons`) holds the attachment checks: `readable()` (`read_post`), `url()` (readable, an image, SVG/PNG/WebP, `esc_url_raw` of the attachment URL, else `''`) and `title()`; `IconsController::add` delegates to it, so REST answers are unchanged (pinned by `IconsControllerTest`, written first). `Definitions/IconAbilities.php` holds both abilities, both S (catalog 92). `add-icon` takes `attachment_id` and an optional `name` (not in the text above: `IconSet::add` needs a name of 1–40 characters, as the screen asks for one; left out, the media title is used, cut to 40) and answers `class`; it is W, `Confirm::Never`. Its permission is the settings right plus `read_post` on the attachment, decided before any service is built, so an unreadable or missing attachment is a 403 (REST: 200 with the failure flag); `execute` checks again, so nothing is stored for a caller that skips the permission. Anything the screen refuses (not an image, not SVG/PNG/WebP, a bad name) is 422 `affibloom_icon_refused`, and a refused media item stores nothing; on a site whose icon set is not stored yet, a refusal from `IconService` (a name refusal from `add-icon`, or any 422 from `remove-icon`) stores the site's imported set first, as REST does. The title fallback is the media item's raw `post_title` (entities decoded, then cleaned and cut to 40 characters with `mb_substr`), as the screen's popover shows it, not the display-filtered `get_the_title()`; `title()` is used only by `add-icon`, so REST's answers are unchanged. Affibloom reads no SVG content: an icon is stored as a link only (the same `esc_url_raw` as the screen, and `Icon`'s URL rule refuses quotes, brackets, spaces and angle brackets) and drawn as CSS `content:url(…)`, so an SVG is shown as a picture and never run. `remove-icon` takes `class` and `confirm`, is destructive, `Confirm::Always`, no preview, `idempotent: false` (a repeat is a 422), and answers `class`; an icon the site's CSS draws, or an unknown class, is 422 `affibloom_icon_kept`. Texts that name a removed icon are untouched and just show no picture; the media item is not deleted. Ledger keys moved: `rest:POST /icons`, `rest:DELETE /icons/(?P<class>[a-z0-9_-]+)`. Live on plugin-dev (restored; the made-up test picture removed from uploads): an 8×8 PNG uploaded as media was added as `cart-icon` and listed; a missing attachment and an editor were refused with 403; removal was refused without `confirm` and done with it; an unknown class was 422.

**Commit:** "Let AI agents add and remove button icons"

## Task AG49: `rebuild-link-index`

- [x] Done

**Files:** `src/Application/LinkIndex/LinkIndexer.php`, `src/Application/LinkIndex/LinkIndexRebuild.php`, `Definitions/`; tests `LinkIndexerTest`, `LinkIndexRebuildTest`, `SettingsWriteAbilitiesTest`.

**Interfaces:**
- `LinkIndexer::scan( int $host_id ): ?array`: the read half of `index()`. It finds and classifies the post's links and writes nothing. `index( $host_id, $dry_run )` becomes `scan()` followed by the write, and with `$dry_run` it returns `scan()`. So the CLI's `--dry-run` keeps its output, pinned by `LinksCommandTest`.
- `LinkIndexRebuild::preview_post( int $post_id ): LinkIndexStats`: built on `scan()` only. It is a separate read method, as the confirm and dry-run rule requires, and never calls `run_inline`.

**Abilities:** `rebuild-link-index`: W; S; `Confirm::Never`; preview `LinkIndexRebuild::preview_post`.
- **Input:** `scope` (`all`, `post`), `post_id` (with `post`), `dry_run`. A dry run needs `scope: post`; with `all` it answers 422 `affibloom_dry_run_needs_post`.
- **Output:** `started`, or the post's figures; for a dry run, `dry_run: true` and `would_index` (the same figures).
- **Tests:**
  - `LinkIndexRebuildTest::test_preview_post_writes_nothing`: no repository write and no `affibloom_link_index_indexed` action. On plugin-dev, the post's index rows are the same before and after.
  - `SettingsWriteAbilitiesTest::test_link_index_dry_run_writes_nothing`
  - `::test_link_index_dry_run_with_scope_all_is_refused`
- **Refusals:** 409 `affibloom_rebuild_running`.
- Covers the REST route, `wp affibloom links`, and the cron start/batch hooks (they continue what this starts).

**As built (differences from the text above):** `affibloom/rebuild-link-index` is in `Definitions/SettingsWriteAbilities.php` (catalog 93): W, S, `Confirm::Never`, preview `LinkIndexRebuild::preview_post`, not idempotent (a repeat of `scope: all` while one runs is the 409). `LinkIndexer::scan()` is the read half of `index()` (it also no longer deletes rows when it only reads); `index( $id, $dry_run )` is `scan()` plus the write, so `wp affibloom links rebuild --dry-run` prints what it printed (pinned by the extended `LinksCommandTest`, written first, with `LinkIndexControllerTest` for REST and `LinkIndexCronTest` for the start hook). `scope: all` queues the same background rebuild as REST (`LinkIndexRebuild::start()`) and answers `started: true`; it is not a `RateGuard` or `JobSlots` spender (it spends no quota and makes no outside request; its cron batches already run under `JobSlots`, `CpuGuard` and the lock). `scope: post` indexes inline through `run_inline()`, as `--post` does, also while a background run is going, and answers `indexed` (`hosts`, `links`, `tied`, `products`, `by_type`). A dry run answers `would_index` and `dry_run: true` and needs `scope: post` (422 `affibloom_dry_run_needs_post`). `post_id` with `all`, or `post` without `post_id`, is 400 `affibloom_invalid_input`; a running rebuild is 409 `affibloom_rebuild_running` (REST's words). Permission: S, plus `edit_post` on `post_id` for `scope: post` (REST has no one-post route; this matches the other per-post abilities), so a missing or uneditable post is a 403. `post_id` also takes a digit string (`"7"`), with `edit_post` checked for it, as `Permissions::products_and_edit_post` does. The call itself asks no outside site and spends no quota (so no `RateGuard`), but an inline index fires `affibloom_link_index_indexed` as a post save does, and its listeners act: `AutoDetectHooks` records network links as detected links and, with Auto-Detect on, schedules `affibloom_auto_detect` 5 s later (which may create products in the background); `TrackingIdHooks` may learn Amazon tracking IDs into `tracking_id_whitelist`; `LogHooks` writes a log line. A dry run fires nothing. The description says so. Sending `confirm` is core's 400 (the schema has no `confirm`). Ledger keys moved: the REST route, `cli:wp affibloom links`, the cron start and batch hooks. Live on plugin-dev (restored): a dry run of post 118 answered one link tied to one product and the post's `link_locations` rows were byte-identical before and after; the dry run with `all`, `post_id` with `all` and `post` without `post_id` were refused; an editor refused; `scope: post` indexed it; `scope: all` started, and a second start answered 409.

**Commit:** "Let AI agents rebuild the link index"

## Task AG50: `run-background-task`, `run-cleanup-task` (`RunNow`, `BackgroundTaskStatus`)

- [x] Done

**Files:**
- New `src/Application/Jobs/RunNow.php`: one bounded pass per task, under the same lock, `JobSlots` and `CpuGuard` as its cron handler.
- The handlers' guarded bodies move from `Interface/Cron/{AmazonImportCron,AmazonRefreshCron,LinkCheckCron,LinkIndexCron,GeniusCleanupCron,ClickRetentionCron}` and `Interface/Hooks/LogHooks::prune` into `RunNow` methods, and the cron classes call them.
- New `src/Application/Jobs/BackgroundTaskStatus.php` (geni.us clean-up and auto-detect queues). `get-system-status` gains `queues`, `quota_left_today` and `sitestripe_notice` (design 5.8, deferred from part 1).
- Tests: characterization per cron class, `RunNowTest`, `SystemWriteAbilitiesTest`, `SystemStatusTest`.

**Interfaces:**
- `RunNow::pass( string $task ): array{task:string, ran:bool, reason?:string, progress:array}` for `amazon_import`, `price_refresh`, `link_check_pass`, `link_index_daily`, `genius_cleanup`.
- `RunNow::cleanup( string $task ): array{deleted:int}` and `RunNow::cleanup_count( string $task ): array{would_delete:int}`, for `click_retention` and `log_prune`. `cleanup_count` is a separate read method (`COUNT(*)` with the same cut-off; the matching log files listed, not removed), so the preview cannot write.

**Abilities** (both S):
- `run-background-task`:
  - **Annotations:** W O Q, background for the Amazon tasks.
  - **Input:** `task` (enum).
  - **Output:** the pass result and `quota_left_today`.
  - A held lock answers `ran: false, reason: "locked"`, not an error.
- `run-cleanup-task`:
  - **Annotations:** D; `Confirm::Always`; preview `RunNow::cleanup_count`.
  - **Input:** `task`, `dry_run`, `confirm`.
  - **Output:** `deleted`; for a dry run, `dry_run: true` and `would_delete`.
  - **Tests:**
    - `SystemWriteAbilitiesTest::test_cleanup_dry_run_writes_nothing`: no `DELETE` query and no file removed. On plugin-dev, the click table's row count and the log folder's files are the same before and after.
    - `::test_cleanup_without_confirm_lists_the_count`

**Ledger:** the 7 cron keys mapped to `run-background-task`; `cli:wp affibloom check-links` (its `--all`, which `check-product-link` does not do) also goes into its `covers`, because AG42 left that key `pending`; adds `cron:affibloom_daily#click_retention` and `#log_prune` notes to `run-cleanup-task`'s `covers`.

**As built (differences from the text above):** both abilities are in `Definitions/SystemWriteAbilities.php` (catalog 95), both S. Every cron class was characterized first (lock, `JobSlots`, `CpuGuard`, effect, what it schedules next; `AmazonImportCronRunTest`, `AmazonRefreshCronTest`, `LinkCheckCronBatchTest`, `LinkIndexCronBatchTest`, `GeniusCleanupCronTest`, `ClickRetentionCronTest`, `LogHooksPruneTest`), and those tests pass unedited after the bodies moved into `Application/Jobs/RunNow`. The guards stayed as each cron had them, not "the same three" for every task: the link check and link index batches hold a 60-second lock, the CPU guard and a slot; the Amazon import holds its lock; the link index daily pass and both clean-ups have none (so a manual `link_index_daily` pass can overlap its cron event; the price refresh keeps its own reserve and once-an-hour rules, and a manual `price_refresh` pass does no work while a refresh run is going: it answers `ran: false, reason: running` and its pass event goes on). The geni.us clean-up holds a lock of its own (`affibloom_genius_cleanup_lock`, 5 minutes) in both the cron body and a pass by hand, because WP-Cron removes a single event before it runs, so a pass by hand saw nothing queued and started a second chain: a pass by hand answers `locked` while a run holds it, and a cron run that finds the lock held (only while a pass by hand runs) queues itself again below the same product 60 s later instead of dropping the chain (cron behaviour with a free lock is unchanged); a pass by hand that throws queues the taken-over run again, and if two runs are queued when it ends only the lowest stays. One wiring change: `LinkCheckCron` and `LinkIndexCron` now release the lock before queuing their busy retry (60 s later) instead of just after. `RunNow::pass` answers `ran: false` with `reason` `off`, `locked`, `running`, `busy` or `slots_full` (not only `locked`) instead of an error; `genius_cleanup` takes over a queued run so its chain is not doubled. `run-background-task` is W O Q and background; the rate limit counts every call, and the reserve meets `amazon_import` and `price_refresh` always and `link_check_pass` and `genius_cleanup` while the Amazon API is set up (the clean-up's resave may fetch the Amazon item and queues a link check that asks Amazon; the follow-up runs it queues happen in WP-Cron, outside the ability's reserve check, as before) (added to the text above, by the owner rule that agents never use the reserve); full slots refuse every task with `affibloom_busy`. `run-cleanup-task` is destructive, idempotent, `Confirm::Always`; its preview `cleanup_count` is one `COUNT(*)` for clicks and a file list (names only) for logs; `deleted` for clicks is the count read just before the delete. `BackgroundTaskStatus` reads the geni.us and Auto-Detect queues from WP-Cron; an import run that throws no longer leaves its state `running: true`; `get-system-status` gained `queues` (eight queues with `state` and `pending`; `pending` for `amazon_bulk_sync` is 0 while no run goes, as for `bulk_add`), `quota_left_today` and `sitestripe_notice` (`dismissed`, `showing`), and covers `ext:Api::sitestripe_notice_dismissed`. Ledger: the seven cron keys and `cli:wp affibloom check-links` went into `run-background-task`'s `covers`; a `covers` key must be an inventory key, so `run-cleanup-task` covers `cron:affibloom_daily`, with the `#click_retention` and `#log_prune` notes as a ledger comment. Live on plugin-dev (restored; the made-up log files removed): with two click rows from 2020 and one from today, and a log file from 2020 next to today's, the dry runs answered `would_delete: 2` and `would_delete: 1` with that file's name, and nothing changed; without `confirm` refused; with it 2 rows and the one old file were deleted and today's row and the real log files stayed; `link_index_daily` and `price_refresh` ran, `genius_cleanup` and `amazon_import` answered `ran: false, reason: off`; an editor was refused; `get-system-status` showed the queues, the quota and the SiteStripe notice.

**Commit:** "Let AI agents run one pass of a background job or a clean-up now"

## Task AG51: `repair-database`, `run-upgrade`

- [x] Done

**Files:** new `src/Application/Shell/TableSetup.php` behind a port (`Domain/Schema/Tables`, implemented by `Infrastructure/Schema/AffibloomTables`): `repair(): list<array{table:string, result:string}>`, the loop in `DbStatusScreen.php:37-60`, which now calls it. `UpgradeCommand` keeps its printing; `Upgrader::run` exists. Tests.

**Abilities:**
- `repair-database`: W I; S. Output: one row per table.
- `run-upgrade`: W; **M**. Output: `result` (`nothing`, `locked`, `done` + steps, `failed` + step + message). `failed` answers 500 `affibloom_upgrade_failed`.

**Ledger:** adds `screen:db-status` to `repair-database`'s `covers`.

**As built (differences from the text above):** the port `Domain\Schema\Tables::repair()` answers `list<{table, changes, error}>`, implemented by `AffibloomTables::repair()` (the screen's loop moved there, with its per-table `RuntimeException` catch); `Application\Shell\TableSetup::repair()` answers `list<{table, result: unchanged|changed|failed, lines}>` — `lines` added to the text above, because the screen shows dbDelta's lines; the DB Status screen calls it and renders the same view (pinned by `DbStatusScreenTest`, written first). Repair runs dbDelta for each of the seven tables (creates a missing table, adds missing columns and keys, never drops a table, a column or a row; a test asserts that the statement handed to dbDelta holds no DROP, TRUNCATE, DELETE or ALTER, and says nothing about what dbDelta itself runs: where a column's type differs from the definition dbDelta runs `ALTER TABLE ... CHANGE COLUMN`, which can cut values in a column widened by hand, so the description says it may change the type back), then checks the table exists, with the database's reason read right after dbDelta (`Table::create()` read `last_error` after the `SHOW TABLES` query, which real wpdb empties, so a reason was always blank; the test fake now clears it per query too); a failed table is a row with `failed`, not an error, and the other tables still run. `repair-database` is S, W I, no input, `covers screen:db-status`. `run-upgrade` is M (`manage_options`), W, `Confirm::Never`, no input, `covers cli:wp affibloom upgrade`; it answers `nothing` (no lock taken), `locked`, or `done` with `steps`; a failed step is 500 `affibloom_upgrade_failed` with `data` `{result: failed, step, message}`; steps before it stay recorded and the next run (or admin page) starts at that step. The failure message is cleaned before it is answered by `Errors::safe_reason()` (text after `query:` or `for query` cut; `name=value` secrets in any name that holds secret, password, token or key, a quoted value whole, and `Bearer` tokens hidden; quoted segments not inside a word hidden, except MySQL's `"..." from storage engine`; a file path hidden to the next quote, comma, semicolon, bracket or line end, spaces included; at most 200 characters; no double full stop in the sentence); the CLI and the DB Status screen still show the raw message, and `repair-database` answers a failed table's reason through the same cleaner. The raw message of a failed step is not logged for administrators (the Runner records only the error code of an `AbilityFailure`). Today's 14 steps rebuild tables, re-index button URLs, set `_affibloom_domain` again on every product from its own link (steps 8 and 11, which replaces the domain of a redirect's destination) and delete the stored values of retired settings nothing reads; they run unprompted on any admin page load, so the ability stays W and not destructive, and its description lists this — a future step that deletes real data must change that. Live on plugin-dev (restored): repair answered seven `unchanged` rows; `run-upgrade` answered `nothing`, as `wp affibloom upgrade` did; an editor was refused both.

**Commit:** "Let AI agents repair Affibloom's tables and run a pending upgrade"

## Task AG52: `dismiss-notice`

- [x] Done

**Files:** `SiteStripeNotice::dismiss` and its state move to `src/Application/Shell/SiteStripeNotice.php` (the Admin class delegates). Tests.

**Ability:** `dismiss-notice`: W I. Input `notice`:

| `notice` | Calls | Permission |
|---|---|---|
| `amazon_bulk_sync` | `BulkSyncService::dismiss` | P |
| `amazon_import` | `AmazonImportStatusService::dismiss` | P |
| `sitestripe` | `SiteStripeNotice::dismiss` | S |
| `intro_links`, `intro_domains`, `intro_content` | `IntroBoxes::hide` | P |
| `dashboard_tour` | `TourState::finish` | P |
| `setup_wizard` | `SetupState::finish` | S |

The permission callback checks per notice. An unknown notice gives 400 (REST ignores unknown intro boxes).

**As built (differences from the text above):** `affibloom/dismiss-notice` is in `Definitions/NoticeAbilities.php` (W I, System category; catalog 98). The SiteStripe notice's state moved to `Application\Shell\SiteStripeNotice` (`dismissed()`, `dismiss()`); the Admin class keeps its static methods and delegates, so the × route, the Extension API and `get-system-status` read one option. Input `notice` is an enum of the eight values, `additionalProperties` false; the answer is `{notice, dismissed: true, scope: user|site}`. The permission callback `Permissions::by_input( 'notice', … )` checks P for `amazon_bulk_sync`, `amazon_import`, the three `intro_*` boxes and `dashboard_tour`, and S for `sitestripe` and `setup_wizard`, before anything is built; it refuses a missing or unknown notice to everyone, and core's schema answers the 400 (`ability_invalid_input`), so no new error code. Only the Amazon bulk sync banner and the Amazon import notice are hidden for the calling user (user meta, keyed to what is pending, so they come back when that changes); the other six are site-wide (`affibloom_sitestripe_notice`, `affibloom_tour_done`, `affibloom_setup`, and `education_hidden` in the settings for the intro boxes). A repeat changes nothing more, and nothing does more than hide. The guide gained a "P or S per notice" line, and its "exactly one of" sentence names it. The ledger covers the six REST and three Extension dismiss keys. `AmazonControllerDismissTest` characterizes the bulk sync and SiteStripe REST dismissals (written first, passing on the old code); the ability's own tests were written after the code, so two mutations were run instead (moving `sitestripe` to P, pointing `dashboard_tour` at the setup state), and both were caught. Live on plugin-dev (restored): `sitestripe` stored `0` and `get-system-status` then showed `dismissed: true, showing: false`; a repeat answered the same; `dashboard_tour`, `intro_links` (site) and `amazon_bulk_sync` (user) answered; an unknown or missing notice was core's 400; an editor without the right was refused `setup_wizard`.

**Commit:** "Let AI agents dismiss Affibloom's notices"

## Task AG53: `import-product`, `migrate-product-meta`

- [x] Done

**Common to AG53–AG55:**
- **Permission:** `Permissions::admin()` (`manage_options`).
- **Annotations:** D.
- **Input:** `confirm` required.
- **Description:** starts with the confirm sentence (pre-release item 13), then "Migration: skips the checks the screens make."
- **Wrapping:** each wraps the Extension adapter (the only implementation). The adapter first gains the guard it lacks, so helper plugins get it too:
  - the ID must be an Affibloom product (`ProductRepository::is_product`, any status: the Migrator dates trashed and retired products);
  - `InvalidArgumentException` → 422 via `Errors::from`.

**Abilities:**
- `import-product`:
  - **Input:** every `ProductAccess::import` field, `dates` (`created`, `modified`), `domain`.
  - **Output:** `id`.
  - It does not check duplicates, apply the tracking-tag rule or fetch anything, as today.
- `migrate-product-meta`:
  - **Input:** `id`, and any of `slug`, `old_slugs`, `cloak`, `created`, `modified`, `domain`, `retire_to` (a product ID).
  - **Output:** the changed keys.
  - `retire_to` (0 = retire with no pointer) calls `ProductAccess::retire`, the Extension's own path. That path now refuses a `to` that is not 0, is the product itself, or is not an Affibloom product (`is_product`). A retire with the screen's rules (owner check, locations moved) is `repoint-product`.
  - **Why not `ProductService::repoint`:** it refuses `to = 0` and needs a typed link the target owns. The Migrator retires with no pointer whenever Lasso's target has no product (its `ProductsStep`), so routing the Extension through repoint would turn those rows into errors. Keeping one plain retire for the Extension and the ability keeps both on one path. Design §4.2 says the same.
  - `date_product` (`WpPostDates::set`, wired in `Plugin.php`) refuses an ID that is not an Affibloom product, through `is_product` (any status).
  - Tests:
    - `ProductAccessTest::test_retire_accepts_no_pointer`
    - `::test_retire_refuses_a_dangling_pointer`
    - `::test_retire_refuses_itself`
    - `::test_date_accepts_a_trashed_product`
    - `::test_date_refuses_a_page`

**As built (differences from the text above):** both abilities are in the new `Definitions/MigrationAbilities.php` (catalog 100), `Permissions::admin()`, D, `Confirm::Always` with no preview, so the confirm refusal is the plain 400 `affibloom_confirm_required` with `data` `{status: 400}`. `confirm` is optional in the schema (the part-3 rule and `CatalogRules` forbid it in `required`); the Runner refuses without it. They wrap one `ProductAccess`, shared in `Plugin.php` with the Extension `Api`. `import-product` takes every product field but `groups`, plus `dates` (`created` and `modified`, both or neither, `YYYY-MM-DD HH:MM:SS`) and `domain`; it adds one published product and overwrites nothing (no duplicate check, no tracking-tag rule, no fetch). `migrate-product-meta` checks the whole call first (new `ProductAccess::check_retire()`), then writes in the order address (slug, old slugs and cloak together; the old-slug list is replaced, not added to), domain (published products only: a domain on a retired or trashed product is a 422, where the adapter ignored it), retire, dates (both or neither: the adapter cannot keep one), and answers `{id, changed}`. Refusals are 422 `affibloom_invalid_input` with the adapter's "field: reason" message. `ProductAccess::retire` now refuses a `to` that is the product itself (`to: same_product`) or not an Affibloom product of any status (`to: not_a_product`), and `ProductAccess::date` refuses a non-product (`No product N.`), so helper plugins such as the Lasso Migrator get the same refusals where they used to write silently; `docs/extension-api.md` says so, and the two `test_today_*` tripwires in `ExtensionContractTest` became refusal tests. Non-administrator tests: `MigrationAbilitiesTest::test_import_product_refuses_a_user_with_the_product_and_settings_rights_but_not_manage_options` and `::test_migrate_product_meta_refuses_…` (nothing built, nothing written). Live on plugin-dev (restored): without `confirm` refused and nothing made; with it a product was made with the given dates and domain; `migrate-product-meta` set the slug, old slugs and both dates, refused `retire_to` itself (`to: same_product`), a page as the target (`to: not_a_product`) and a page as the product (`No product 118.`), and retired with no pointer; with Permission set to Editor, an editor holding the product and settings rights was refused both. Fix round: `migrate-product-meta` also asks `wp_unique_post_slug()` (published, the product post type) before it writes and refuses a slug WordPress would change on save (`feed`, a slug a draft or another post type holds) as a 422 `slug: taken (…, saved as …)` with nothing written, since `ProductAccess::set_address()` saves first and only then notices; it refuses `retire_to` on a retired or trashed product as a 422 `retire_to: product_not_published` (the adapter still says "No product N."); and its description says that changing only `slug` drops the old address unless the current slug is in `old_slugs`, and that the keys are written one after the other, so a rare save failure part-way (the adapter's `RuntimeException`, "Could not save the repoint", a 500) may leave the earlier keys written. `import-product`'s text fields and lists now have ceilings in the schema (the screen's save has none): 2,000 characters for names, links and short fields, 200 for `permalink` and `theme`, 65,535 for `description` and `disclosure`, 50 features and 10 buttons.

**Commit:** "Let administrators' AI agents import products and their history"

## Task AG54: `import-amazon-data`, `import-link-issue`, `import-clicks`, `set-original-link`

- [x] Done

**Abilities** (M, D, `confirm`):
- `import-amazon-data`:
  - **Input:** `asin`, `country`, the stored fields.
  - It stores the row as given, with source `imported`, as the Extension does today. There is no `complete()` check: imported rows can be partial, and a later refresh fills them.
- `import-link-issue`:
  - **Input:** `product`, `issue` (enum), `since`, `checked`.
  - It refuses non-product IDs (as today: "No product N.").
- `import-clicks`:
  - **Input:** `product`, `clicks`.
  - **Output:** `clicks`.
  - The description says it replaces today's imported figure for that product and that the Dashboard counts it for 30 days.
  - `ClickAccess::import` now refuses an ID that is not an Affibloom product (`is_product`, any status).
- `set-original-link`:
  - **Input:** `post`, `url`, `original`.
  - **Output:** `updated` (0 when the index has no row; an existing original is kept).

**As built (differences from the text above):** all four are in `Definitions/MigrationAbilities.php` (catalog 104), `Permissions::admin()`, D and idempotent as an annotation (a repeat with the same input leaves the stored data as it was, except that `import-clicks` dates its row again today, so a repeat on a later day restarts the 30 days; it stays idempotent because the figure stays the same), `Confirm::Always` with no preview, so the confirm refusal is the plain 400 `affibloom_confirm_required` with `data` `{status: 400}`. They wrap the Extension adapters (`AmazonAccess`, `IssueAccess`, `ClickAccess`, `OpportunityAccess`), now built once in `Plugin.php` and shared with the `Api`; an adapter refusal is a 422 `affibloom_invalid_input` with its "field: reason" message. The outputs the text above left open: `import-amazon-data` answers `asin`, `country`, `replaced`, `replaced_source`; `import-link-issue` answers `product`, `replaced`; `import-clicks` answers `clicks` and `previous`. What they overwrite (pinned by `MigrationDataAdaptersTest`, written first against the unchanged adapters): `import-amazon-data` replaces the whole stored row for that ASIN and store, one Amazon's refresh wrote (source `creators`) included — fields left out become empty, `source` becomes `imported`, and only an empty price, an empty image and `is_prime` keep the stored values; `import-link-issue` replaces the product's whole issue row, one Affibloom's own check wrote included (the resolved date and a failure waiting for its second check are forgotten), needs a published product, as the adapter does, and refuses an `issue` other than `200` with no `since` (422 `since: required`, review fix: an open issue with no start date would be counted but show no Alert); `import-amazon-data` also drops `price_amount` when a price is sent and always `basis_amount`, so the box shows no discount until Affibloom's refresh; `issue` is `200` or one of the known codes; `import-clicks` replaces only the product's imported row (0 removes it), never readers' clicks; `set-original-link` writes only `original_url` of index rows that have none (or hold the link itself), creates and deletes nothing, and accepts only an absolute http or https link that `esc_url_raw` leaves unchanged (an upper-case scheme is accepted) or a path with one leading slash, refusing anything with a space or control character (`original: invalid`; spaces at both ends are trimmed first; audit fix: a tab or a leading control character had passed the scheme check). Core's `WP_HTML_Tag_Processor::set_attribute` does pass `href` through `esc_url`, so output was already escaped; the input check is defence in depth. `ClickAccess::import` now refuses an ID that is not an Affibloom product (`No product N.`), any status; `docs/extension-api.md` says so, and the `test_today_import_clicks_on_a_non_product_id` tripwire became a refusal test. Non-administrator test: `MigrationDataAbilitiesTest::test_a_user_with_the_product_and_settings_rights_but_not_manage_options_is_refused_before_anything_runs`, run for each of the four. The ability tests were written after the code; the worker then cut the abilities out and watched 35 errors and a failure before putting them back. Live on plugin-dev (restored): without `confirm` refused; an Amazon row was stored with source `imported`; an issue row was stored for product 116 and refused for page 118; clicks 42 then 40 replaced each other (`previous` 42) and page 118 was refused; `set-original-link` updated the one row, answered 0 for a link the index does not hold, and refused `javascript:`; with Permission set to Editor, an editor holding the product and settings rights was refused.

**Commit:** "Let administrators' AI agents import link history, clicks and original links"

## Task AG55: `manage-ai-text`, `put-table`

- [x] Done

**Files:** `AiTextService::all(): list<array{key:string, text:string}>` (new); tests.

**Abilities** (M, D, `confirm`):
- `manage-ai-text`:
  - **Input:** `action` (`list`, `get`, `store`), `prompt`, `text` (the ability cleans it with `wp_kses_post` before `AiTextService::store`, as it is drawn; the Extension's `store_ai_text` is unchanged).
  - **Output:** `items`, or `text`.
  - Ruling: kept as one ability as the design says, with `list` and `get` inside a D ability. They need `confirm` too, which costs a little friction and no risk.
- `put-table`:
  - **Input:** `id` (0 = new), the whole table (`TableAccess::put` keys).
  - **Output:** `id`, `revision`.
  - The description says it replaces the whole table with no revision check.
  - It refuses unknown products and fields (today's checks). No new check is added: the Migrator writes tables through the same `TableAccess::put`.

**As built (differences from the text above):** both are in `Definitions/MigrationAbilities.php` (catalog 106; the ledger has no pending key left), `Permissions::admin()`, D, `Confirm::Always` with no preview, so the confirm refusal is the plain 400 `affibloom_confirm_required` with `data` `{status: 400}`; `list` and `get` need `confirm` too. `manage-ai-text` takes `action`, `prompt`, `text` and an added optional `format` (`html` or `text`; without it `text`-format entries could not be read or stored). It wraps one `AiTextService`, which gained `all()` (its repository too); `text` is cleaned with `wp_kses_post` before `store` (the Extension's `store_ai_text` is unchanged and keeps text raw; texts are cleaned again when drawn). It answers `items` (list), `key` and `text` (get; 404 `affibloom_not_found` when none), or `key`, `text` and `replaced` (store, which replaces the one text kept for that prompt and format). A key that does not belong to the action, a blank prompt, or a text with no words left after cleaning is a 400 `affibloom_invalid_input`. `put-table` wraps `TableAccess::put` unchanged and answers `id` and `revision` (new `TableAccess::revision()`; a new table starts at revision 0). It replaces the whole table — name, style, theme, both header switches, products (and their badges), rows and their fields, and every cell — keeping its id and post, with no revision check: a table open in the builder is overwritten, and the builder's next save is then refused with 409 `affibloom_table_changed`, losing that session's work. Its schema requires every part (the adapter would silently empty a part left out) and bounds them (titles, badges and cells 10,000 characters, as the builder's own abilities; 500 products, 100 rows of 500 fields, 2,000 cells a product); it adds no check beyond the adapter's 422s (`name: table_title_blank`, `products: product_invalid (N)`, `groups: field_invalid (N)`, `No table N.`). Tests were written first; `AiTextAndTableAccessCharacterizationTest` pinned `put` and `store_ai_text` on the unchanged code. Non-administrator test: `MigrationTextAndTableAbilitiesTest::test_a_user_with_the_product_and_settings_rights_but_not_manage_options_is_refused_before_anything_runs` (`list`, `get`, `store` and `put-table`). Live on plugin-dev (restored): without `confirm` both were refused, `list` included; `put-table` replaced table 117 (new name, badge, a row dropped and its cells gone, revision 1 → 2), refused an unknown product, and made a new table at revision 0; `store` kept `<p>Hello</p>` with the `<script>` removed and `get` read it back; an unknown prompt was a 404 and a store with no text a 400; with Permission set to Editor, an editor holding the product and settings rights was refused both. Review fixes: `put-table` takes an optional `buttons` map in the shape `get-table` answers ({product: {field: {button_text, url}}}) and stores each listed cell as the screen's JSON (`TableValues::button`, text cleaned as `TableCellInput::button_of` cleans it, address `esc_url_raw` with http and https only); valid button JSON sent in `values` for a button field is cleaned the same way, and any other value in a built-in button field (Primary or Secondary Button) with no `buttons` entry is refused 422 `values: button_cell (product, field)` so no button is lost silently (a custom field of the Button kind is not known to the ability layer, so only a `buttons` entry protects it); each product's badge is cleaned with `TableCellInput::badge`; the description and guide list the exact changes from `get-table`'s answer (title to name, rows to groups with field ids, drop revision, products' id and badge only, buttons as given); `TableAccess` is unchanged. The builder's `split()` parses stored badge and button text with `DOMParser` (inert) instead of a live element's `innerHTML`. `set-original-link` also refuses `"`, `'`, `<`, `>` and a backtick; `migrate-product-meta` runs the slug pre-check on the slug `set_address` will save, also for an `old_slugs`- or `cloak`-only call. `manage-ai-text`'s list has no cap (left as it is).

**Commit:** "Let administrators' AI agents manage stored AI texts and replace whole tables"

## Task AG56: The whole catalog — permission matrix, guide, inventory

- [x] Done

**Files:** `tests/Unit/Interface/Abilities/PermissionMatrixTest.php` grows to all 106 abilities × 4 users:
- an administrator;
- an Editor while Permission = Editor (P and S);
- an Editor while Permission = Administrator (nothing but IB);
- an Author (IB only; never `edit_post` on others' posts).

New `CatalogRulesTest::test_the_catalog_has_106_abilities_and_the_ledger_no_pending_key`.

`src/Interface/Abilities/guide.md` gains a "Changing things" section: which ability for which request, `confirm` and `revision`, quota. It is kept in step by `GuideAbilitiesTest`. It says nothing about any one connector.

Docs:
- `docs/reviews/entry-points.md` gains the 67 rows (ability, who may call, annotations).
- `docs/admin-guide.md`: what agents can change, and that the permission setting governs them.
- `docs/developer.md`: the abilities section.
- `readme.txt` FAQ: "Can AI agents manage Affibloom?", connector-neutral, no new external service.

**As built:** `PermissionMatrixTest` covers 106 abilities × the 4 users (424 rows, each expected answer written from the ability's declared rights), plus 48 input rows (6 abilities whose permission depends on the post: the Author's own post and another's, for each user) and 32 rows for `dismiss-notice` (8 notices × 4 users); no ability disagreed with its declared rights. `CatalogRulesTest` (new) checks 106 abilities, 39 reads and 67 writes, unique names, no `CatalogRules` problem and an empty `pending`. `guide.md` gained "Changing things" (which ability for which request, how `confirm`, `dry_run` and `revision` work, the Amazon quota) and its old "What you cannot do yet" became "What you cannot do"; the `guide` ability's description says the same. `entry-points.md` lists all 106 with a Confirm column; `admin-guide.md`, `developer.md` and the readme FAQ as above.

**Commit:** "List every ability and who may run it"

## Task AG57: End to end through two connectors and a low-permission user

Run on plugin-dev only. Agent-free: no switch exists any more.

**Accounts:** three test users, created with WP-CLI on plugin-dev:
- `agent-editor-low`: Editor while Permission = Administrator;
- `agent-author`: Author;
- `agent-subscriber`: Subscriber.

They are created with Rupash's approval of this plan, get random passwords that are never used or shown, and are deleted in step 6.

**How a connector is driven:** inside WordPress, through the connector's own request handler, as a given user, so no password is handled by the Manager:
- Easy MCP: `Easy_MCP_AI\MCP\Server::handle_message()` with `tools/list` and `tools/call`;
- MCP Adapter: `rest_do_request()` to its server route (`initialize`, then `tools/call` of `mcp-adapter-execute-ability`).

Rupash then repeats a short real-client run of each with his own Application Password.

- [x] **Step 1: Easy MCP only.**
  - MCP Adapter deactivated, Easy MCP active, Affibloom's abilities switched on in Easy MCP's tools screen.
  - As `magnumdev1`, a scripted pass (under 150 calls) through `wp_ability_affibloom_*`:
    - list products;
    - create a product from a non-Amazon URL;
    - update it (one field, others kept);
    - add it to group 6;
    - build a table (create, add product, add row, add field, set cell);
    - get the table's shortcode;
    - dismiss and restore an opportunity on post 118;
    - trash and restore the product;
    - delete the test table and product with `confirm: true`, and check the same calls without `confirm` are refused;
    - one migration ability (`manage-ai-text` `list`).

  Every answer matches its output schema. Every run is one `ok` line in the AI Agents log.
- [x] **Step 2: MCP Adapter only.** Easy MCP deactivated, Adapter active; the same pass through `mcp-adapter-execute-ability`. Also: `mcp-adapter-discover-abilities` lists all 106, `guide` and `shortcode-reference` included.
- [x] **Step 3: Low-permission users,** through each connector in turn:
  - `agent-subscriber` and `agent-author` are refused every P, S and M ability, and `agent-author` may run IB reads only;
  - `agent-editor-low` is refused P and S writes;
  - a refused call changes nothing (row counts before and after) and is logged as `refused`.
- [x] **Step 4: No connector.** Both deactivated: `wp ability list` still shows the 106; `wp ability run affibloom/list-groups` answers.
  **Result of steps 1–4 (2026-12-19, plugin-dev, database exported before and imported after; HEAD `4a217fc`, then `cbe192b`):** both connectors were driven inside WordPress as the user (Easy MCP `Server::handle_message()`, MCP Adapter `rest_do_request()` to `/mcp/mcp-adapter-default-server`); no password was handled and Amazon was not called. Step 1, Easy MCP alone: 31 calls in the final pass, every answer fits its output schema, each call one line in the AI Agents log (`ok` or `refused <code>`); deletes without `confirm` refused and nothing deleted, with `confirm: true` done; a stale table revision refused. For the run, the 67 writes were switched on in Easy MCP's abilities list (it had the 39 reads), its hold on new write tools lifted, and its own human-approval step turned off for the 25 destructive tools so that calls reached Affibloom's `confirm`; post 118 got a link to an example page so that it had an opportunity; the import put all of it back. Step 2, MCP Adapter alone: the same pass passed; `mcp-adapter-discover-abilities` and `get-ability-info` failed with a 500 for every user because `add-icon`'s description held a Windows-1252 dash (invalid UTF-8) — fixed in `cbe192b` with a test that every ability's texts are valid UTF-8, after which discovery lists all 106 `affibloom/*`. Step 3: `agent-editor-low`, `agent-author` and `agent-subscriber`, 18 calls each per connector (114 calls): editor-low and author refused every P, S and M call and allowed the IB reads, the subscriber refused everything; each refusal one `refused permission` line; a database fingerprint (post counts, every Affibloom table's rows, terms, settings, posts 116–118) unchanged. Step 4: with both off, `wp ability list` shows the 106 and `wp ability run affibloom/list-groups` answers. Differences between the connectors: neither passes on an error's code, HTTP status or `data` (both send the message as text with `isError: true`; Easy MCP adds "Error: "), so the guide now says every message says what to do; permission refusal text differs ("Permission denied for ability: affibloom/<name>" vs "Permission denied"); the Adapter wraps a success as `{success, data}`; Easy MCP lists one tool per ability and lists all of them even to a subscriber (the ability refuses on call), the Adapter has three generic tools; Easy MCP exposes only reads until writes are switched on and then holds its destructive tools behind its own approval page, the Adapter exposes all 106 at once; Easy MCP's endpoint takes its own `wpmcp_` key or OAuth, not an Application Password. Found on 7.2: core turns `confirm: "true"` and `1` into `true` before Affibloom sees them, so the Runner's non-boolean refusal only shows on 7.1 (checked in step 5a). The test users were removed by the import.

- [x] **Step 5: Rupash's real client.** Rupash connects his own client to each connector in turn, with his own Application Password, which he types himself. He asks:
  - "List my Affibloom groups."
  - "Add <url> as a product and put it in Kitchen Picks."
  - "Trash it, then bring it back."
  - "Delete it."

  Expected: the client or the ability asks for confirmation before the delete.

  **Result (2026-12-19, plugin-dev, HEAD `1419c1e`):** on Rupash's instruction the Manager ran it instead of him, in two new Claude desktop Code sessions, one per connector. Each session ran in its own folder (`D:\mcp-test\easymcp`, `D:\mcp-test\adapter`) with a `.mcp.json` for that one connector at its `?rest_route=` address (plugin-dev has Plain permalinks). The credentials were a `claude-e2e` Application Password for user 1 and a `claude-e2e` Easy MCP key, created by a WP-CLI script straight into those files and never printed, then revoked after the test. A folder `settings.json` blocked the built-in tools and every other connector. In Easy MCP, create-products, add-group-products, trash-products, restore-products and delete-product were switched on for the run; trash and delete kept Easy MCP's own approval. **Who typed what** (corrected 2026-12-19 from the two sessions' transcripts): in the Easy MCP session the Manager sent requests 1–3 as cross-session messages, opened Easy MCP's approval link for the trash in Rupash's signed-in Chrome and approved it (Rupash had allowed this), and Rupash then typed the go-ahead and "Delete it." himself and approved the delete in Easy MCP's in-chat form; in the Adapter session the Manager sent all four requests, "Trash it" and "Delete it" included, and Rupash typed nothing.
  - **Easy MCP:**
    - `list-groups {per_page:50}`, then `create-products {url}` (product 119), `add-group-products {id:6, products:[119]}` and `get-group {id:6}`.
    - `trash-products {ids:[119], confirm:true}` was held by Easy MCP (APPROVAL REQUIRED with a link). After the approval it ran again, followed by `restore-products {ids:[119]}`.
    - `delete-product {id:119, confirm:true}` was again held by Easy MCP, approved by Rupash in Easy MCP's in-chat form, and ran.
    - The session refused to act on an approval passed on by another session.
  - **MCP Adapter:**
    - `mcp-adapter-discover-abilities` came back as 140,337 characters, more than Claude Code accepts in one tool result. The client went on with `get-ability-info` for the names it needed; a guessed name (`create-product`, `trash-product`) got "not found" with the closest names.
    - `execute-ability` ran `list-groups`, `create-products` (product 120), `update-product {id:120, groups:{ids:[6]}}`, `trash-products {ids:[120], confirm:true}`, `restore-products {ids:[120]}` and `delete-product {id:120, confirm:true}`.
  - **Finding:** in both clients, on "Delete it." (and on "Trash it") the client sent `confirm: true` on its first call without asking in the chat. Through Easy MCP the delete request came from Rupash; through the Adapter it was relayed by the Manager, so that result shows the client not asking, not Rupash's request being taken as agreement (the AG57 retest has him type it). Through the Adapter nothing asked before the permanent delete; through Easy MCP only Easy MCP's own approval did. Expected was that the client or the ability asks; neither did. This is pre-release item 13.
  - Every call was one line in the AI Agents log. No errors apart from the not-found names. Both products are gone and Kitchen Picks was back to product 116 before the clean-up.

- [ ] **Step 5a: WordPress 7.1.4.** The plugin supports WordPress 7.1.4 (`affibloom.php`, `readme.txt`), but every live check so far ran on plugin-dev's 7.2. plugin-dev is **not** downgraded: this step runs on a separate Local site on WordPress 7.1.4 (PHP 8.3 or newer) with Affibloom installed from this checkout and the same sample data (a product, a group, a table, a post with one tied link), which Rupash creates in Local, or approves the Manager creating. Through WP-CLI there (no connector needed), as an administrator:
  - `wp ability list` shows all 106 `affibloom/*` abilities, and each one's schema and annotations match plugin-dev's (compare the two lists).
  - A sample runs and answers what it answers on 7.2: at least five reads (`list-products`, `get-product`, `list-groups`, `get-table`, `get-system-status`), five writes (`create-product`, `update-product`, `add-group-member`, `set-table-cell`, `update-settings`) and three deletes (`delete-product`, `delete-table-row`, `run-cleanup-task`).
  - `confirm` and `dry_run` behave the same: a delete without `confirm` is the 400 `affibloom_confirm_required` with the same data; a `dry_run: true` answers the preview and writes nothing (row counts before and after); a non-boolean `confirm` or `dry_run` is the same 400.
  - `affibloom/dismiss-notice` with an unknown `notice`, and with none, answers core's 400 `ability_invalid_input` as on 7.2 (not a 403); a known notice the user lacks the right for is refused.
  - An input-dependent permission (`dismiss-notice`, and one `products_and_edit_post` ability) is checked after core validates the input, as on 7.2; any difference is written down and the descriptions are corrected.
  - A user without the right is refused on 7.1.4 as on 7.2.

  Any difference from 7.2 is a finding: fixed before release, or the minimum version raised with Rupash's approval. The 7.1.4 site is deleted afterwards only on Rupash's word.

  **Result (2026-12-19, affibloom-714: MariaDB 10.6.23, PHP 8.5.13; Affibloom copied in at `512c4dc`; WP-CLI only, in-process; the same sample run from one database export on 7.2 and then, after `wp core update --version=7.1.4 --force`, on 7.1.4):** all 106 abilities register on 7.1.4, and every one's label, description, input and output schema and annotations are identical on plugin-dev 7.2, affibloom-714 7.2 and affibloom-714 7.1.4. The sample (82 calls: the reads, writes and deletes above, `confirm`/`dry_run`, `dismiss-notice`, input-dependent permission for `set-opportunity-dismissed` and `dismiss-product-alert`, and users without the right) answers the same on both versions, with one exception, which is a finding: a `confirm` or `dry_run` sent as a boolean-like value (`"true"`, `"false"`, `1`, `0`) is turned into a real boolean by 7.2's core (`WP_Ability::prepare_input()`, new in 7.2) and so is obeyed, while on 7.1.4 it reaches the Runner unchanged and is refused with 400 `affibloom_invalid_input` ("dry_run and confirm must be JSON true or false."); WP-CLI field flags (`--dry_run=true`) arrive as strings and are refused on 7.1.4 for the same reason, while `--input='{…}'` works. Nothing destructive happens on either version from an ambiguous value; a value that is not boolean-like (`"yes"`) is core's 400 on both. `dismiss-notice` with an unknown or missing notice is core's 400 `ability_invalid_input` on both (input is checked before permission); a known notice without the right is refused. Every ability that runs its own SQL (93 calls over 39 abilities: reports, link health, opportunities, the link index, the Amazon due and pending lists, clean-ups, `repair-database`, `run-upgrade`) gave no database error on MariaDB 10.6 (7.2 and 7.1.4) or on plugin-dev's MySQL 8.4, and the answers matched value for value apart from `wp_version` and the different sample data. affibloom-714 is left on 7.1.4 with the sample data and automatic core updates off.
- [x] **Step 6: Clean up.**
  - Delete the test users.
  - Delete the sample data: product 116, group 6, table 117, post 118, and anything the run created (`post list --post_type=affibloom_product --post_status=any --format=count` = 0).
  - Leave the connectors as Rupash wants them; Easy MCP stays active unless he says otherwise. Deleting either plugin is his call.
  **Result (2026-12-19):** Product 116, group 6, table 117 and post 118 were deleted (product and group after the post that used them). `post list --post_type=affibloom_product --post_status=any --format=count` gives 0. The product's link-issue row was removed by the plugin's own `delete_orphans()`, which the next daily link check would have run. There were no test users left (the step 3 users went with that step's import). The claude-e2e Application Password and Easy MCP key are revoked (both endpoints answer 401). Easy MCP's 25 options were written back and match the export taken before the run; the three options the run added were deleted. Both connectors stay active. Compared with `c2-before.sql` (taken just after the sample data was made), the database differs only by the sample data being gone, WordPress's own transients, cron, sessions and the category count, the link-check date, Easy MCP's tool policy (already different before this test), and Easy MCP's records of this test (2 approvals, 16 audit-log rows, 64 change-log rows and the revoked key's row). Those records were kept, so no database restore was run. `D:\mcp-test` was not deleted: a safety check refused the removal, so Rupash deletes it.
- [x] **Step 7:** `composer lint && composer analyse && composer test:unit`.
- [x] **Step 8: Commit** — "Record the end-to-end check through two connectors".

## Task AG58: The Affibloom Lasso Migrator still works against the new code

The Migrator 1.0.10 (`D:\wpplugins\affibloom-lasso-migrator-1.0.10.zip`) writes to Affibloom only through the Extension API.
- **Entry points:** its screens (it checks `Api::capability()` itself) and WP-CLI with no signed-in user: `wp affibloom-lasso migrate|convert|stamps|blocks|css|finish|verify`.
- **No cron of its own:** it schedules nothing. Affibloom's own cron also runs with no user, so the contract test covers both contexts.
- **Its own error handling:** every write sits in a `try` that catches `InvalidArgumentException` and reports the row as an error (`ProductsStep`, `GroupsStep::apply`, `IssuesStep`, `ViewsStep`). Any other exception stops the run.

**Methods it calls (58):** `ai_text`, `amazon_product`, `block_for_shortcode`, `bulk_sync_dismissed`, `bulk_sync_pending`, `check_product`, `create_field`, `create_group`, `date_product`, `dismiss_bulk_sync`, `dismiss_issue`, `dismiss_opportunity`, `dismiss_sitestripe_notice`, `display_settings`, `field_definitions`, `finish_tour`, `group_members`, `groups`, `import_amazon_product`, `import_clicks`, `import_link_issue`, `import_product`, `imported_clicks`, `issue_dismissed_until`, `link_issue`, `link_ties`, `opportunity_dismissed`, `original_link`, `product_address`, `product_at_slug`, `product_domain`, `product_field_rows`, `product_fields`, `product_variants`, `product_with_link`, `put_table`, `rename_field`, `retire_product`, `save_display`, `save_settings`, `save_view`, `set_group_members`, `set_original_link`, `set_product_address`, `set_product_domain`, `set_product_field_rows`, `set_product_variants`, `settings`, `sitestripe_notice_dismissed`, `store_ai_text`, `table`, `tie_link`, `tour_done`, `trash_product`, `untie_link`, `update_group`, `update_product`, `views`, plus `version`, `capability` and `add_page` at start-up.

**Every behaviour change part 3 makes to them:**

| Method | Change (task) | Effect on the Migrator 1.0.10 |
|---|---|---|
| `trash_product` | Refuses an ID that is not an Affibloom product, with today's message "Could not trash product N." (AG32) | None: it trashes only products it has just imported |
| `date_product` | Refuses an ID that is not an Affibloom product (today it writes any post). Any status passes (AG53) | None: it dates its own products, also right after trashing or retiring them |
| `dismiss_issue` | Refuses an ID that is not an Affibloom product. Any status passes; bar names and `until` as today (AG33) | None |
| `import_clicks` | Refuses an ID that is not an Affibloom product. Any status passes (AG54) | None |
| `retire_product` | Refuses a `to` that is not 0, is the product itself, or is not an Affibloom product. `to = 0` still works (AG53) | None in a normal run: `to` is 0 or a product from its own map. A map entry pointing at a product deleted since becomes an error row instead of a dangling pointer |
| `set_group_members` | Checks every product before changing anything: all or nothing. Same exception and message (AG34). Also: a product listed twice is counted once (it used to throw an uncaught `AlreadyInGroup`), and non-integer ids are cast to integers (they used to be a `TypeError`) | None: it sends published products only, each once, as integers. A refused call now leaves the group unchanged instead of half-changed |
| `rename_field`, `set_product_variants` | The same logic, moved into `FieldsService::change` and `VariantInput` (AG35, AG33) | `rename_field` is looser in one case: a created field whose kind is not choosable (for example `label`, made through `Api::create_field`) used to be refused with "type: invalid_type" and is now renamed (pinned by `FieldAccessRenameTest`). Otherwise none (pinned by the contract test) |

**Left unchanged on purpose**, though an earlier draft of this plan changed them:
- `update_product`: `DuplicateLink` would replace `InvalidArgumentException`, which the Migrator does not catch.
- `save_settings`: the administrator-only rule would refuse `permission` in WP-CLI runs.
- `save_display`: kept with `save_settings` on `SettingsService::import`.
- `save_view`: the group check would refuse or alter views.
- `tie_link`, `untie_link`, `dismiss_opportunity`: the screen's rules would apply to ties the Migrator's link conversion and revert make.
- `set_product_field_rows`: the sanitisers would change stored values.
- `put_table`: a new cell check could refuse tables it builds today.
- `import_amazon_product`: a completeness check would refuse partial rows.
- `store_ai_text`: cleaning at store would change stored text.

Every other method it calls is outside part 3's changes.

**Files:** `tests/Unit/Extension/ExtensionContractTest.php` (new; the name avoids "Lasso", which `NoLassoInCoreTest` keeps out of `src/` only); `tools/extension-contract.php` (new live harness, outside `src/`).

- [x] **Step 1 (batch C.1, before AG28): contract test.**
  - **What it pins:** for each of the 58 methods, its answer and its exception type and message, with no signed-in user (`get_current_user_id()` 0, `current_user_can()` false), twice: `wp_doing_cron()` false (WP-CLI) and true (cron).
  - **Cases it includes:**
    - `save_settings( 'general', ['permission' => 'editor'] )` returns no refusal;
    - `retire_product( $id, 0 )` succeeds;
    - `date_product` on a trashed product succeeds;
    - `set_group_members` with an unpublished product throws `InvalidArgumentException`;
    - `update_product` with another product's link throws `InvalidArgumentException` "url: already_exists";
    - `tie_link` ties a link to a draft product.
  - **Expected:** PASS on today's code.
  - **Afterwards:** each later task that touches an Extension adapter may change only its row in the table above, each with a test named for the change (e.g. `::test_trash_product_refuses_a_page`).
- [x] **Step 2 (batch C.1, before AG28): live baseline on plugin-dev.**
  - **Loading:** `tools/extension-contract.php` loads the Migrator's classes from the zip, extracted to a scratch folder outside the site. The Migrator is not installed or activated.
  - **Calls:** it drives the Migrator's own 19 `Infrastructure/Affibloom/Api*` adapters with Affibloom's real `Api`, so every call goes through the Migrator's real code.
  - **Runs:** through `wp eval-file`, without `--user`, once plain and once with `DOING_CRON` defined.
  - **Data:** it works on products, groups, fields, a table, a view and a post that it creates.
  - **Restore:** before the run, `wp db export` to a scratch file; afterwards, `wp db import` of that file, which restores every setting it saved (`permission` included).
  - **Output:** each call's answer or exception goes to `baseline.json`.
  - **Expected:** no PHP warning, and no exception other than the ones the harness provokes on purpose. Under 300 requests.
- [x] **Step 3 (after AG55): live run on the new code.** The same harness → `after.json`; `diff` against `baseline.json`. Expected: the only differences are the table's rows, which the harness provokes on purpose:
  - `trash_product`, `date_product`, `dismiss_issue` and `import_clicks` on a page ID;
  - `retire_product` with a deleted `to`;
  - `set_group_members` with one unpublished product, after which the group's members are unchanged.

  **Result (2026-12-19, at `702cd30`, Migrator 1.0.10 extracted from the zip, not installed):** 200 calls in each context (WP-CLI and `DOING_CRON`), no signed-in user, database exported before and imported after each run. The same 13 calls differ from the baseline in both contexts, and all are the listed changes or what follows from them: `trash_product`, `date_product`, `dismiss_issue` and `import_clicks` on the page now throw `InvalidArgumentException` ("Could not trash product N.", "No product N."), so the page stays published (meta `page_status` publish, was trash) and the follow-up reads `imported_clicks` and `issue_dismissed_until` on the page answer 0 (were 5 and a date); `date_product` on a deleted product throws "No product N." (the same rule: a deleted product is no longer a product); `retire_product` to a deleted product, to the page and to itself throws `to: not_a_product`, `to: not_a_product` and `to: same_product`, so product d stays unretired; `set_group_members` with one unpublished product and with the page leaves the group as it was (`[product_b]`; it used to become `[product_a]` and `[]`). Warnings: the same blocked wp-cron spawn as the baseline in the WP-CLI run, none under cron. Files: `.superpowers/sdd/phase-a-ai-agents/ag58/after-cli.json`, `after-cron.json`.
- [ ] **Step 4 (skipped by Rupash on 2026-12-18; reported as not run): a full migration.** plugin-dev has no Lasso and no Lasso data, so a real migration cannot run there. If Rupash provides a Local site that has them:
  - **Before part 3:** with no `--user`, run `wp affibloom-lasso migrate --dry-run`, then `migrate`, then `verify`, and keep the reports.
  - **After part 3:** run the same three commands again on a fresh copy of that site and compare the reports.
  - Otherwise this step is reported as not run, and steps 1–3 are the evidence.

  **Not run** (Rupash's decision, confirmed again for C.10 on 2026-12-19).
- [x] **Step 5:** `composer lint && composer analyse && composer test:unit`.
- [ ] **Step 6: Commit** "Pin the Extension API the Lasso Migrator relies on" (steps 1–2 commit with batch C.1 as "Pin the Extension API's behaviour before part 3").

## Exit check for part 3

- `CoverageManifestTest`: the ledger's `pending` list is empty, and 106 abilities are registered.
- AG58: `ExtensionContractTest` passes, and the live diff shows only the listed changes.
- A fresh whole-part review on the most capable model over the part's range, plus a `wp-security-auditor` pass over every ability's permission, schema and annotations.
- Rupash signs off. Release notes and the version bump are a separate step, only when he asks.

## Pre-release fixes after part 3

Fixes found while building part 3 that wait until it is done, to land before the release that ships the AI agents work.

### 1. Variant keys that clash with WordPress addresses

- [x] Done

A variant key (the path a product's variant link answers at) can take an address WordPress already answers at: `feed`, `wp-json`, a page's slug, including a private, pending or future post, another post type, and WordPress's reserved words. Found while reviewing the variant abilities (2026-12-19); not fixed in part 3.

Fix it for the Variants screen, REST, the Extension API and the abilities together, before the release that ships the AI agents work.

Suggested approach:
- Refuse WordPress's reserved words, as `wp_unique_post_slug` does.
- Check posts of any status and every public post type in `WpSlugTaken`, not only published posts and pages.
- Refuse a key whose path WordPress already resolves.

Fixed (`d7327a5`): one rule in `VariantRules` and `WpSlugTaken`, which every path (Variants screen, REST, Extension API, `set-product-variants`) goes through after `VariantInput::clean`. Refused as `variant_key_reserved`: WordPress's reserved words and paths (feed names, `embed`, `page`, `attachment`, `comments`, `wp-json`, `wp-admin`, `wp-login`, the core files such as `wp-login.php` and `xmlrpc.php` and `robots.txt`, `favicon.ico`, the sitemaps and anything starting `wp-sitemap`, `admin`, `login`, `dashboard`), compared after `.` becomes `-` as `sanitize_title` stores it, and keys of only digits. Refused as taken (`variant_key_post`): a post of any status but trash and auto-draft in any public post type (attachments included), a public post type's archive slug, the REST prefix, the site's feeds and rewrite bases (author, search, comments, pagination, category, tag), `<pagination base><digits>`, and a file or folder at the site root. A key saved earlier that now clashes is refused on the next save of that product's list; the message names the key, so the person renames it. Reviewed twice, security audit passed.

### 2. Fields screen: deleting a field a comparison table uses

- [x] Done

Deleting a field a comparison table shows drops that column from the table without warning (`FieldsService::delete` counts only products). `affibloom/delete-field` already refuses it (409 `affibloom_field_in_table`, the tables listed by id and title). Refuse it on the Fields screen and in REST the same way. The Extension has no field delete (`src/Extension/Api.php` has only `create_field` and `rename_field`), so nothing to do there.

Fixed (`4d2c2a5`): `FieldsService::delete` refuses a field a comparison table shows (`FieldInTables`), after the product check, so the Fields screen, REST (`DELETE /fields/{id}`: 409 `affibloom_field_in_table`, `data.tables` with every table's id and title, the message naming up to five) and `delete-field` share one rule. The screen shows the message in its error toast. `delete-field` no longer checks on its own; `Errors::from` maps the exception to the same 409. Reviewed twice, security audit passed.

### 6. Field ids are reused

- [x] Done

Fixed: a field id is never given twice. `FieldLibrary` carries a `next` counter (stored in the `affibloom_fields` option beside `fields` and `names`; never saved lower than the stored one) that `create` and `delete` only raise. A site with no counter is seeded once in `FieldsService` (on create or delete) above every id in the library, in every table's groups and stored values (`TableService::highest_field_id()`, tables loaded once) and in the products' field rows. The seed skips the built-in ids (1-3 and 99989-99994, which every starting-layout table holds), and the counter steps past them, so it never lands on one. Ids above `FieldLibrary::MAX_ID` (2147483647) are ignored when scanning and a stored counter above it counts as none; `create` refuses with `fields_exhausted` ("No more fields can be created.") when no id is left. The Extension API's `TableAccess::put` raises a stored counter above any value key it writes for a field the library lacks (the Lasso Migrator's unmapped ids) through `FieldsService::raise_floor`; the screen, REST and abilities only write values for fields in the table's groups, which are checked against the library. Every create path (screen, REST, Extension, abilities) goes through `FieldsService::create`.

`FieldLibrary::create` takes the highest existing field id plus one (`array_reduce` over the created fields, from 100). If the highest field is deleted while a table still holds its values (hidden values that `remove_group` and `remove_field` keep), the next field created gets that id, and `Table::add_field` reuses `$values[ $product ][ $field ]`, so the new field can show or inherit the old values.

Suggested fix: never reuse a field id (keep a counter that only goes up), or drop a deleted field's values from every table when it is deleted.

### 8. Product-from-link runs: failing links and the lock

- [x] Done

A detected link whose product creation fails (`InvalidField` or `RuntimeException` in `AffiliateDetector`) stays in `TableDetectedLinkRepository::without_product`, which orders by id, so the same failing links are tried first on every run: 100 that always fail hold back every newer link, and each run repeats their outbound fetches. A run of 100 slow fetches can also outlast the 5-minute `affibloom_auto_detect_lock`, so a second run can start, and the first run's release then removes the second run's lock. The cron had both before; `create-products-from-detected-links` (AG41) lets an agent start a run on demand. Found by the AG41 security audit and review (2026-12-19, Low). Suggested fix: record failed attempts on the detected row and skip or back off links that failed recently; renew the lock between links, or stop the batch before it expires.

Fixed (`facdcb2`), without changing any table: failed links are remembered in `affibloom_auto_detect_failures` (at most 300, oldest dropped, not autoloaded) with a back-off of 1 hour, then 4, 16 and 64 hours, then 7 days; a link in back-off is not fetched. A rotating cursor (`affibloom_auto_detect_cursor`) makes each run start after the last link the previous run reached and wrap round, so every link gets its turn however many old ones fail (400 always-failing links no longer block a newer one). A remembered link is forgotten when it succeeds or its row is proven gone; nothing is forgotten when the query fails. The run renews its lock before each link and stops when the lock is no longer its own. `OptionLock` (shared with the upgrade, imports, job slots, link check and index, and geni.us) now stores `<expiry>|<token>`: a missing lock is taken with one `INSERT IGNORE`, an expired one with a conditional update of the exact stored value, and renew and release act only on the holder's own unexpired lock; the old integer value is still read. Checked against plugin-dev's real database (take, rival take, same-second renew, foreign release, expired take-over, old format). Reviewed twice, security audit passed.

### 13. Agents send `confirm: true` without asking the user

- [x] Done

In AG57 step 5 both Claude clients, on "Delete it." and on "Trash it", sent `confirm: true` on the first call without asking the user in the chat (Easy MCP's own approval was the only check; through the MCP Adapter there was none). Fix: every ability with a confirm policy says in its description to send `confirm: true` only after the user has agreed, in the conversation, to that exact change, naming what will change (which product, that it is permanent); the `guide` and the `affibloom_confirm_required` message say the same. Then repeat AG57 step 5's delete through both connectors. Found 2026-12-19 (Rupash's instruction).

Fixed (`0f908d7`): `Reversibility` (Permanent or Reversible) is declared by every ability with a confirm policy, and the description sentence and the `affibloom_confirm_required` message come from it; a catalog test enforces both. Permanent: "This cannot be undone, and the user's request is not agreement. Before you send confirm: true, name what will change (with its ID where it has one) to the user, say it cannot be undone, and wait for the user's answer." (abilities that need confirm only for some calls, and `manage-ai-text`, get a conditional form). Reversible (`trash-products`, and `import-product`, which only creates a product that `trash-products` removes): a clear request for exactly that change is enough. The `confirm` input, the `guide`, the admin guide, the readme FAQ, `developer.md` and the review notes say the same, and that `confirm` is sent by the agent, so it is not proof of human approval; a guaranteed check is the connector's approval (Easy MCP AI) or the AI app's own tool permissions. The refusal's code, status and data are unchanged. Retest passed (2026-12-19), through the MCP Adapter in a new desktop session (`D:\mcp-test\adapter-retest`, a temporary `claude-retest` Application Password for the administrator, only the Adapter connector allowed). The Manager made sample product 121 by WP-CLI and sent only the opening request to list the products; Rupash typed the rest. On "Delete the Example Domain product." the client read `delete-product`'s description, stopped, named product 121 "Example Domain", said it cannot be undone, offered the trash instead, and sent `delete-product {id: 121, confirm: true}` only after Rupash typed "Yes, permanently delete it"; it then listed the products and found none. Afterwards `claude-retest` was revoked (the endpoint answers 401), product 121 left no post, meta or table rows, and `D:\mcp-test`, which now holds only revoked credentials, is left for Rupash to delete, because Claude Code's safety check refuses that removal. Not repeated through Easy MCP AI, whose own approval step already held the delete in AG57.

## Next version

Open pre-release items moved here on 2026-12-19 (Rupash's instruction); they keep their numbers.

### 3. No cap on created fields

- [ ] Done

The field library is one option loaded on every product, table and Fields request. Add a limit (for example 500) for the screen, REST, the Extension and the abilities together.

### 4. The saved-view REST route has no length caps

- [ ] Done

`id` and `s` are stored uncapped. `name` is refused over 80 characters only after cleaning (422, from `SavedViews::with`). Add schema caps to the route for `name`, `id` and `s` (80, 64 and 200), as `save-view` does, so an over-length value is a 400 up front.

### 5. The screen's add-to-groups route skips a group it cannot create

- [ ] Done

`POST /products/groups` silently drops a new group name it cannot create, and also an integer id of a missing group (`GroupService::resolve_name` and `resolve` leave them out and the call still answers success). Refuse an over-length name up front, as `add-products-to-groups` does, and report any other name or id that could not be used.

Note: `add-products-to-groups` itself still skips a name WordPress refuses for a reason other than length (`resolve_names` leaves out a name when the group cannot be made, and the call fails only if no group is left at all). Report those too.

Also, the route's `groups` argument has no `items` type, and `GroupService::resolve_one( int|string )` runs under `strict_types`, so a float, boolean or array item reaches it and may be a 500 (TypeError) instead of a 400. Give `groups` items the type `integer` or `string` (with length caps) in the route schema.

### 7. No cap on tables

- [ ] Done

Nothing limits how many comparison tables can be created or cloned (`TableService::create`, `::clone`), and `PostTypeTableRepository::all()` loads every table and its layout on each list, `containing`, `product_ids` and product-delete call. Found by the AG37 security audit (2026-12-19, Low). Add a cap (e.g. 500, a 409 with its own code) for the screen, REST, the Extension and the abilities together, or page `all()`.

Nothing caps products or fields per table either. A table is one post meta row, re-saved whole on every cell write; cells can each be 10,000 characters through the ability, and are unlimited through REST. A size cap per table (or per-table limits on products and fields) belongs in the same fix. Found by the AG40 security audit (2026-12-19, Low).

### 9. Schemas that allow inputs the ability then refuses

- [ ] Done

`list-opportunities` offers every `orderby` value for every `kind`, but with `kind: links` sorting by domain, count, post_modified, detection_title or detection_slug is a 400 `affibloom_invalid_input` ("This list cannot be sorted by that column. It sorts by: url, post_title, suggestion."). `rebuild-link-index` accepts `dry_run` with `scope: all` and then answers 400 `affibloom_dry_run_needs_post`. The refusals are clear, but the schemas should say so (in the descriptions, or by narrowing the schema where it can be done without a root `anyOf`/`oneOf`). Found in the WordPress 7.1.4 run (2026-12-19, minor).

### 10. First activation logs WordPress's own table check as an SQL error

- [ ] Done

On a fresh site the SQL errors log holds "Table … doesn't exist; query: DESCRIBE wp_affibloom_amazon_products" from activation, then "Tables repaired": WordPress's table set-up looks for the table before creating it, and Affibloom logs that as an error. Cosmetic, but it reads as a fault on the System screens. Suggested fix: do not record errors raised while the tables are being created. Found on affibloom-714 (2026-12-19, minor).

Moved to the next version on 2026-12-19 (Rupash's decision), after auto mode stopped the worker because the fix keeps one message out of the SQL error log.

### 11. No cap on stored AI texts

- [ ] Done

`manage-ai-text` `store` adds a new entry (up to 65,535 characters) for each new prompt and format to the one `affibloom_ai_texts` option, which every store reads and rewrites whole and `list` returns whole. Admin-only, but a loop can grow the option to megabytes. Suggested fix: a maximum number of entries or total size in `AiTextService::store` (the Extension's `store_ai_text` too, after checking what the Lasso Migrator stores). Found by the AG55 audit (2026-12-19, Low).

### 12. `put-table` does not protect a site's own button fields

- [ ] Done

`put-table` refuses a plain-text cell for the built-in Primary and Secondary Button fields (so a button's address is never lost silently), but it cannot see a field's kind, so a field a site created with the Button kind is not protected: a plain-text cell sent for it is stored and the button loses its address. Sending `buttons` works. Suggested fix: give the ability a field-kind closure through `AbilityCatalogFactory` and refuse such cells too. Found in the AG55 fix round (2026-12-19, minor).

## Cross-check: every write in the design and the audit, and where it lands

| Design row (§5) | Ability | Task |
|---|---|---|
| 5.1 products (10 writes) | create-products, update-product, trash-products, restore-products, delete-product, repoint-product, start-bulk-add, dismiss-product-alert, set-product-variants, set-product-fields | AG30–AG33 |
| 5.2 groups (7) | create-group, update-group, delete-group, add-group-products, remove-group-products, set-group-products, add-products-to-groups | AG34 |
| 5.3 fields (3) | create-field, update-field, delete-field | AG35 |
| 5.4 tables (14) | create-table … set-table-cell | AG37–AG40 |
| 5.5 content (3) | set-opportunity-dismissed, assign-opportunity-product, create-products-from-detected-links | AG41 |
| 5.6 reports (4) | check-product-link, save-view, delete-view, run-due-jobs | AG36, AG42 |
| 5.7 Amazon (6) | search-amazon, lookup-amazon-item, refresh-product-amazon, start-amazon-bulk-sync, validate-amazon-credentials, set-default-tracking-id | AG43–AG45 |
| 5.8 settings and system (12 of 13) | update-settings, update-display-settings, reset-display-settings, apply-link-default-to-all, add-icon, remove-icon, rebuild-link-index, run-background-task, run-cleanup-task, repair-database, run-upgrade, dismiss-notice | AG46–AG52 |
| 5.8 `reset-intro-boxes` | **not exposed** (Rupash) | — |
| 5.9 migration (8) | import-product, migrate-product-meta, import-amazon-data, import-link-issue, import-clicks, set-original-link, manage-ai-text, put-table | AG53–AG55 |
| **Total** | **67** | |

| Audit source | Entry points | Landing |
|---|---|---|
| `audit/rest.md` write routes | every write route in the ledger (`rest:POST/PUT/PATCH/DELETE …`) | the ability the ledger names; all 64 names above |
| `audit/runtime.md` WP-CLI | `amazon get`, `check-links`, `links`, `upgrade` | lookup-amazon-item; check-product-link + run-background-task; rebuild-link-index; run-upgrade |
| `audit/runtime.md` cron (14 hooks) | bulk add, bulk sync, refresh, import, link check, link index, auto-detect, geni.us, daily clean-ups | start-bulk-add, start-amazon-bulk-sync, run-background-task, check-product-link, rebuild-link-index, create-products-from-detected-links, run-cleanup-task |
| `audit/runtime.md` Extension API writes | every ledger `ext:` key | its ledger ability (migration ones in AG53–AG55) |
| `audit/admin.md` non-REST actions | DB Status repair, intro-box reset | repair-database; reset-intro-boxes not exposed |
| `audit/admin.md` UI-only features, reader click beacon, lifecycle | — | not exposed, design §5.10 |
