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

Part 1 (AG0–AG4) done and signed off 2026-12-18. Part 2 (AG5–AG27, the 38 read abilities) built 2026-12-18 (`238e465..1efa752`): every batch tested, reviewed and audited, whole-part review fixes done; waiting for AG27 step 3 (Rupash's own MCP client) and Rupash's sign-off. Runs after Phase 9 (live since 2026-12-02); it touches no cutover work.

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
- [ ] **Step 3: MCP with the Application Password** (the path part 1 left to Rupash): Rupash connects his own client to `http://plugin-dev.local/wp-json/mcp/mcp-adapter-default-server` with his `mcp-test` Application Password (he types it into the client himself; it is never given to the Manager or written anywhere) and asks: "List my Affibloom groups", "Show me product <id> in full", "Render the shortcode for my first table", "What does Amazon's connection look like?". Each is answered from the abilities. The AI Agents log shows one `ok` line per call.
- [ ] **Step 4:** agent access back off; `composer lint && composer analyse && composer test:unit`; Rupash may revoke `mcp-test`.
- [ ] **Step 5: Commit** — "List the read abilities in the entry-point inventory"

## Exit check for part 2

The same as part 1's; plus `CoverageManifestTest` shows no `pending` key mapped to a part-2 ability; a fresh whole-part review on the most capable model over the part's range. Then Rupash signs off, and part 3 (3b library writes onward, with `ProductSave` and `SettingsSave`) is planned here.
