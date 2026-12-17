# MCP for Affibloom: research on the Abilities API, MCP Adapter and agent clients

Researched 2026-12-17. Versions as of today: WordPress 7.1.x stable (7.2 is in trunk). MCP Adapter **0.7.4** (released 2026-12-16 on WordPress.org and Packagist as `wordpress/mcp-adapter`). MCP protocol revisions **2025-11-25** and **2026-07-28**.
Confidence markers: **[confirmed]** means read in source or official docs. **[uncertain]** means secondary sources only, or the docs conflict.

---

## 1. Abilities API (core since 6.9; state in 7.0, 7.1 and 7.2 trunk)

### Registration
- **Hooks [confirmed]**
  - Register categories on `wp_abilities_api_categories_init` with `wp_register_ability_category( $slug, [ 'label', 'description' ] )`.
  - Register abilities on `wp_abilities_api_init` with `wp_register_ability( $name, $args )`.
  - Registering outside these hooks, or before `init`, causes `_doing_it_wrong()` and returns `null`.
  - Other functions: `wp_unregister_ability`, `wp_has_ability`, `wp_get_ability`, `wp_get_abilities`, plus the `*_ability_category` equivalents.
  - Filters: `wp_register_ability_args`, `wp_register_ability_category_args`, `wp_get_abilities_item_include`, `wp_get_abilities_result`.
- **Naming [confirmed]**
  - The registry regex is `^[a-z0-9-]+\/[a-z0-9-]+$`: exactly one slash, lowercase letters, digits and dashes only (no underscores), and no length cap in core.
  - Registering a duplicate name fails with `_doing_it_wrong` ("already registered"). The existing ability is not replaced.
  - The category must already be registered, or the ability is rejected.
  - Category slugs use lowercase letters, digits and dashes **[uncertain on the exact regex]**.
- **Arguments [confirmed from trunk `class-wp-ability.php`]**
  - `label`, `description` and `category` are required non-empty strings.
  - `execute_callback` is required (callable).
  - `permission_callback` is a callable. In 7.2 trunk it may be omitted if `required_capabilities` is given.
  - `input_schema` and `output_schema` are arrays.
  - `ability_class` takes a `WP_Ability` subclass.
  - `meta` holds:
    - `annotations`, with keys `readonly`, `destructive`, `idempotent` and `open_world`. All four default to `null`. `open_world` is newer, and the adapter has mapped it since 0.7.3.
    - `show_in_rest` (bool). It defaults to the value of `public`, otherwise `false`.
    - `public` (bool, default `false`). This is a high-level "expose to clients" flag, which 7.1 uses for core abilities.
    - `mcp`, an array that the MCP Adapter reads: `public`, `type` (`tool`|`resource`|`prompt`), `uri`, `_meta`, `icons`.
  - Unknown top-level keys cause `_doing_it_wrong` and are dropped.
  - **7.2 (trunk, Trac #66325, changeset 64500):** adds `required_capabilities => [ 'manage_options', … ]`, `WP_Ability::get_required_capabilities()`, and a `current_user_can` filter on `wp_get_abilities()` and the REST list route. The 7.2 dev note was still pending when checked. Do not rely on this argument while the plugin's minimum is 7.1. Use `permission_callback`.
- **JSON Schema [confirmed]**
  - Validation is core's REST validator, which supports "a subset of JSON Schema v4".
  - Supported keywords: `type` (required, can be a multi-type array), `enum`, `properties`, `required` (v4 array or v3 per-property `true`), `additionalProperties` (bool or schema), `patternProperties`, `min/maxProperties`, `items`, `min/maxItems`, `uniqueItems`, `minimum`, `maximum`, `exclusive*` (boolean form), `multipleOf`, `minLength`, `maxLength`, `pattern` (no flags), `format` (`date-time`, `uri`, `email`, `ip`, `uuid`, `hex-color`), `oneOf` and `anyOf`.
  - **Not supported:** `$ref`, `allOf`, `not`, `const`, `if/then/else`.
  - Input runs through normalize (schema `default`), then `rest_validate_value_from_schema`, then `rest_sanitize_value_from_schema`. Output is validated against `output_schema`.
  - In 7.1, REST `validate_callback` and `sanitize_callback` keywords inside ability schemas are **not executed**. Use the `wp_ability_validate_input` and `wp_ability_validate_output` filters instead.
  - An empty `input_schema` means only `null` input is valid. Any other input returns `ability_missing_input_schema`.
  - Client compatibility: Claude Code drops tools whose input schema has a root-level `anyOf`, `oneOf` or `allOf`, or that fails the draft 2020-12 meta-schema. Keep root schemas as plain `type: object`.
- **Execution pipeline and errors (7.1) [confirmed]**
  1. `do_action('wp_ability_invoked', $name, $raw_input, $ability)` fires on every call. It receives raw input, which may contain secrets.
  2. The `wp_pre_execute_ability` filter can short-circuit, for caching, rate limits, maintenance mode or approval gates. It uses the `WP_Filter_Sentinel` default.
  3. `wp_ability_normalize_input`
  4. Validate, then `wp_ability_validate_input`.
  5. Sanitize.
  6. `required_capabilities` (7.2), then `permission_callback`, then the `wp_ability_permission_result` filter. This filter applies to REST, WP-CLI and MCP alike.
  7. `wp_before_execute_ability`
  8. The callback runs, then `wp_ability_execute_result`.
  9. `validate_output`, then `wp_ability_validate_output`.
  10. `wp_after_execute_ability`. Since 7.1 the before and after actions also receive the `WP_Ability` instance.

  Every failure returns a `WP_Error` and nothing is thrown. Callback exceptions are caught and become `ability_callback_exception`. Core error codes: `ability_invalid_input`, `ability_missing_input_schema`, `ability_invalid_permissions`, `ability_callback_exception`, `ability_output_schema_mismatch`, `ability_output_rejected`.
- **REST `wp-abilities/v1` [confirmed]**
  - Routes: `GET /categories`, `GET /categories/{slug}`, `GET /abilities`, `GET /abilities/{name}`, and `/abilities/{name}/run`. All require authentication, and the ability needs `show_in_rest`.
  - The run method follows the annotations:
    - readonly: `GET` only, with input in the query string.
    - destructive and idempotent: `PUT` or `DELETE`, with `DELETE` input in the query string.
    - everything else: `POST`, with input in the JSON body.
  - Errors: `rest_ability_not_found` 404, `rest_ability_invalid_method` 405, `rest_ability_invalid_input_location` 400, `rest_ability_cannot_execute` 401/403. 7.1 adds type coercion of GET and DELETE query input to the schema.
- **WP-CLI [confirmed]:** WP-CLI 3.0 adds `wp ability list|get|run|validate|can-run|exists|category`, with `--input=<json>` and `--user=`. This is useful for testing every ability without MCP.
- **WP 7.0** added the client-side JS Abilities API (`@wordpress/abilities`, `@wordpress/core-abilities`). It does not matter for MCP.
- **Is MCP in core? No [confirmed].**
  - The AI team's "WordPress for the Agentic Web" post (2026-10-28) targets **7.3** for MCP in core, "either by direct merge or a bundled approach".
  - The same post targets OAuth for 7.3, with the stated goal that users "should not have to manually generate and share Application Passwords".
  - One adapter maintainer argues for keeping it a separate plugin.
  - Plan for 7.1 and 7.2 with the adapter as a separate plugin.

## 2. MCP Adapter (0.7.4)

- **Distribution [confirmed]**
  - On WordPress.org as `mcp-adapter` since 0.7.0 (2026-10-02). Requires WP 6.9+ and PHP 7.4+, tested up to 7.2, 100k+ active installs, author WordPress.org.
  - Still pre-1.0. A 1.0 release was proposed around December 2026 **[uncertain]**.
  - The v0.7.0 changelog says: "Bundled-library use is deprecated in favor of the canonical plugin" and that it "will be removed in a future version".
- **How abilities are picked up [confirmed]**
  - **Default server** `mcp-adapter-default-server` at `POST /wp-json/mcp/mcp-adapter-default-server`. Its transport check is `is_user_logged_in()`, and the meta-tools need the `read` capability by default.
  - It exposes only **3 meta-tools**:
    - `mcp-adapter-discover-abilities`
    - `mcp-adapter-get-ability-info` (takes `ability_name`)
    - `mcp-adapter-execute-ability` (takes `ability_name` and `parameters`)
  - An ability is reachable through them only if `meta.public === true` or `meta.mcp.public === true`. `meta.mcp.public = false` opts an otherwise public ability out.
  - Public abilities with `meta.mcp.type` set to `resource` (requires `meta.mcp.uri`) or `prompt` are auto-exposed as real MCP resources or prompts.
  - Filters: `mcp_adapter_create_default_server` (false disables it), `mcp_adapter_default_server_config`, `mcp_adapter_{discover_abilities|get_ability_info|execute_ability}_capability`, and the session limits `mcp_adapter_session_max_per_user` (32), inactivity (24h) and so on.
  - **Custom server, with one direct MCP tool per ability:**

    ```php
    add_action( 'mcp_adapter_init', function ( $adapter ) {
        $adapter->create_server(
            'affibloom',                              // server id (used by `wp mcp-adapter serve --server=`)
            'affibloom',                              // REST namespace
            'mcp',                                    // route -> /wp-json/affibloom/mcp
            'Affibloom',                              // name shown in clients
            'Manage Affibloom …',                     // description
            'v1.0.0',
            [ \WP\MCP\Transport\HttpTransport::class ],
            \WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
            \WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
            [ 'affibloom/list-products', … ],         // tools (abilities)
            [ /* resources */ ],
            [ /* prompts */ ],
            fn( \WP_REST_Request $r ) => current_user_can( 'manage_options' ) // transport permission callback (optional)
        );
    } );
    ```

    Namespaced class paths are as given in the docs. Abilities listed on a custom server do not need `mcp.public`.
- **Tool name derivation [confirmed]**
  - `McpNameSanitizer`: `/` becomes `-`, accents are transliterated, invalid characters become `-`, runs of `-` collapse, and the name is capped at 128 characters (over the cap: 115 characters plus `-` plus a 12-character md5).
  - The `mcp_adapter_tool_name` filter can override the result. Example: `affibloom/list-products` becomes `affibloom-list-products`.
  - The client adds its own prefix. For example, Claude Code uses `mcp__<server>__<tool>`, and the full name must be 128 characters or fewer, so keep ability names short.
- **Field mapping [confirmed in `RegisterAbilityAsMcpTool.php`]**
  - Tool `title` comes from `label`, and `description` from `description`.
  - `inputSchema` and `outputSchema` come from the ability's schemas. Non-object schemas are wrapped as `{input}` or `{result}`.
  - `annotations` come from `meta.annotations`, mapped to `readOnlyHint`, `destructiveHint`, `idempotentHint` and `openWorldHint`, plus `title`.
  - `_meta` and `icons` are passed through from `meta.mcp`. This lets you set client-specific hints such as `anthropic/requiresUserInteraction` and `anthropic/maxResultSizeChars`.
  - **These per-tool hints exist only for direct tools.** Through the default server, every call is `mcp-adapter-execute-ability`, so clients cannot tell reads from deletes.
- **Errors**
  - A `WP_Error` from an ability is returned to the client as a tool execution failure (`isError: true`) with its message.
  - Exceptions return the generic "The callback threw an exception.", and the real text goes to the error handler (0.7.4).
  - Unknown tools return `-32602`. Invalid output returns `-32603`.
- **Transports [confirmed]**
  - HTTP (Streamable HTTP). It is POST only; GET returns 405, and there is no SSE stream.
  - STDIO through `wp mcp-adapter serve --server=<id> --user=<login>`. List servers with `wp mcp-adapter list [--protocol=2026-07-28]`.
  - Interactive confirmation (MRTR or elicitation) works only for **direct `McpTool::fromArray()` tools** on revision 2026-07-28. Ability-backed tools stay non-interactive.
- **Authentication [confirmed]**
  - Anything that authenticates a WordPress REST request works. In practice that means **Application Passwords** (HTTPS required) sent as `Authorization: Basic base64(user:app-pass)`.
  - No built-in OAuth. claude.ai and ChatGPT web need OAuth and cannot connect without an OAuth plugin.
  - Custom auth (API key, JWT and so on) can be added through the transport permission callback or a REST authentication plugin.
- **Resources and prompts:** supported (resources, `resources/templates/list`, prompts). Prompts use `input_schema`, which is converted to arguments.
- **Limits:** the adapter imposes no tool-count limit. Session init parameters are capped at 4 KiB, and sessions are stored in user meta.

## 3. Bundle the adapter, or depend on it

- **The official docs say to depend on it [confirmed]**
  - The installation guide says Composer bundling "is not recommended… strongly recommended to use the plugin dependency method".
  - The v0.7.0 migration guide says bundled use is **deprecated** and will be removed. It also says to add `Requires Plugins: mcp-adapter`, or, if MCP is optional, to check `class_exists( 'WP\MCP\Core\McpAdapter' )` and `WP_MCP_VERSION` instead.
  - If a bundled copy and the canonical plugin are both present, the adapter logs `_doing_it_wrong` and shows an admin notice.
  - The installation page still says Requires Plugins "is not currently supported" (issue #178). That is stale: the plugin has been on WordPress.org since 0.7.0, and the WordPress.org page explicitly gives `Requires Plugins: mcp-adapter`.
- **WooCommerce precedent [confirmed]:** its 10.9+ canonical abilities (`woocommerce/products-query`, `product-create`, `product-update`, `product-delete`, `orders-query`, `order-update-status`, `order-add-note`) use `show_in_rest` and `meta.mcp.public=true`, `type=tool`. They run through the adapter's **default server**, and the docs say to install the `mcp-adapter` plugin. WooCommerce's own `/wp-json/woocommerce/mcp` endpoint is deprecated (one report says it was removed in 11.3 **[uncertain]**).
- **WordPress.org review implications**
  - Guideline 13 says not to ship your own copy of libraries core provides. The Abilities API is core, so never polyfill it.
  - Bundling a library that registers REST routes, sessions in user meta and a WP-CLI command, in a deprecated mode that causes duplicate notices, invites reviewer pushback and real conflicts. Before 0.6.0, the Jetpack Autoloader was the only safeguard.
  - `Requires Plugins` takes WordPress.org slugs only. `mcp-adapter` qualifies.
  - **Trade-off:** a hard `Requires Plugins` dependency blocks activating Affibloom until MCP Adapter is installed. For an affiliate plugin whose users mostly don't use agents, that is a strong imposition.
- **Recommendation**
  - Register all abilities unconditionally. They are core and also serve REST, WP-CLI and any other MCP bridge.
  - Treat MCP Adapter as an **optional (soft) dependency**: detect the class on `plugins_loaded`, show an admin notice or settings-page CTA ("Install MCP Adapter"), and hook `mcp_adapter_init` only when it is present.
  - Do not bundle the adapter.

## 4. Client setup (remote WordPress endpoint)

Use either the default server URL `https://SITE/wp-json/mcp/mcp-adapter-default-server` or the custom one, for example `https://SITE/wp-json/affibloom/mcp`. Auth is `Authorization: Basic <base64(username:application-password)>`.

- **Claude Code [confirmed]**

  ```bash
  claude mcp add --transport http affibloom https://SITE/wp-json/affibloom/mcp \
    --header "Authorization: Basic $WP_AUTH_B64"        # --scope project|user|local
  ```

  `.mcp.json`:

  ```json
  { "mcpServers": { "affibloom": { "type": "http", "url": "https://SITE/wp-json/affibloom/mcp",
      "headers": { "Authorization": "Basic ${WP_AUTH_B64}" } } } }
  ```

  Local STDIO: `claude mcp add affibloom -- wp --path=/path/to/wp mcp-adapter serve --server=affibloom --user=admin`
- **OpenAI Codex CLI [confirmed]**, in `~/.codex/config.toml` or a trusted project's `.codex/config.toml`:

  ```toml
  [mcp_servers.affibloom]
  url = "https://SITE/wp-json/affibloom/mcp"
  env_http_headers = { "Authorization" = "WP_AUTH_HEADER" }   # env var holds "Basic xxx"
  # or: http_headers = { "Authorization" = "Basic xxx" }
  default_tools_approval_mode = "writes"   # prompts for tools not marked readOnly -> needs real annotations
  tool_timeout_sec = 120
  ```

  `bearer_token_env_var` sends `Bearer`, which does not suit Basic auth. Use `env_http_headers`. The `auth` key defaults to `oauth`; whether a static header suppresses the OAuth attempt is **[uncertain]**.
- **Google Antigravity [confirmed]**, in `~/.gemini/config/mcp_config.json` or the workspace's `.agents/mcp_config.json`:

  ```json
  { "mcpServers": { "affibloom": { "serverUrl": "https://SITE/wp-json/affibloom/mcp",
      "headers": { "Authorization": "Basic xxx" }, "timeoutSeconds": 300 } } }
  ```

  `enabledTools` and `disabledTools` filter tools. Tools are loaded lazily by default, with a per-tool `"eager": true` option. STDIO entries use `command`, `args` and `env`.
- **OpenCode [confirmed for current docs]**, in `opencode.jsonc`:

  ```jsonc
  { "$schema": "https://opencode.ai/config.json",
    "mcp": { "servers": { "affibloom": { "type": "remote", "url": "https://SITE/wp-json/affibloom/mcp",
      "oauth": false, "headers": { "Authorization": "Basic {env:WP_AUTH_B64}" } } } } }
  ```

  Set `"oauth": false`, because OAuth is on by default. Local servers use `{ "type": "local", "command": ["wp", "--path=…", "mcp-adapter", "serve", "--server=affibloom", "--user=admin"] }`. Older OpenCode versions put servers directly under `mcp` without `servers` **[the schema changed; verify against the installed version]**.
- **Proxy for clients that lack HTTP or headers**, `@automattic/mcp-wordpress-remote` (Node 22+):

  ```json
  { "mcpServers": { "affibloom": { "command": "npx", "args": ["-y", "@automattic/mcp-wordpress-remote@latest"],
      "env": { "WP_API_URL": "https://SITE/wp-json/affibloom/mcp", "WP_API_USERNAME": "admin",
               "WP_API_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx", "OAUTH_ENABLED": "false" } } } }
  ```

  The proxy also supports `JWT_TOKEN`, `OAUTH_ENABLED=true` (OAuth 2.1 PKCE, which needs server support), `CUSTOM_HEADERS` and `LOG_FILE`. Its own README says clients that support Streamable HTTP should connect directly.
- **Common setup issues:** Apache can strip the `Authorization` header. Application Passwords require HTTPS. With plain permalinks, use `?rest_route=/affibloom/mcp`.
- **Plugin UX suggestion:** add a "Connect AI agent" screen that generates an Application Password and prints ready-made snippets for all four clients plus the proxy. The adapter's 0.7.1 site-owner guide follows the same flow.

## 5. Large tool counts (150+)

- **Client behaviour**
  - **Claude Code:** MCP tool search is on by default. Only tool names and server instructions load upfront. There is "no fixed per-server tool cap; the practical limit is your context window". Per-server and per-tool `alwaysLoad` settings exist. Tool descriptions are capped at 16,384 characters when loaded through search. Output: a warning appears at 10k tokens and the default limit is 25k (`MAX_MCP_OUTPUT_TOKENS`). Text results over 50k characters are spilled to a file unless the tool declares `_meta["anthropic/maxResultSizeChars"]` (up to 500k).
  - **Antigravity:** current docs state no cap and load tools lazily. A May 2026 forum report described a hard limit of **100 tools per server** ("enabled tools would exceed max limit of 100"). Whether it is fixed is **[uncertain]**. Either stay at 100 or fewer per server, or give users `enabledTools` presets.
  - **Codex:** no documented cap. It offers `enabled_tools` and `disabled_tools` plus per-tool approval and output limits.
  - **OpenCode:** no cap, but it warns that "MCP tools consume model context". Code Mode is on by default, which wraps tools; `codemode:false` exposes them directly. Permission globs such as `affibloom_*` can deny tools.
  - **VS Code Copilot (for reference):** hard limit of 128 tools per request.
- **Patterns**
  1. **Meta-tools (discover, get-info, execute)**, which is the adapter's default server. It has a constant 3-tool footprint and scales without limit. Costs: two extra round-trips per new operation, and client-side approval and annotations are lost because everything is one "execute" tool.
  2. **Direct tools per ability on a custom server.** These give the best model accuracy, schemas visible upfront, and real per-tool approval hints. They risk the Antigravity 100-per-server cap and add context cost in clients without tool search.
  3. **Grouping into toolsets:** several custom servers (for example `affibloom-content`, `affibloom-products`, `affibloom-admin`), each under about 60–80 tools, with stricter transport permissions on admin.
  4. **Coarser abilities:** an action enum per resource (CRUD in one tool), or a settings section per tool with partial-update semantics.
- **What big plugins do** (observed in their live ability registrations on a site, via ability names and descriptions, plus WooCommerce docs):
  - **WooCommerce:** 7 per-operation canonical abilities on the shared default server (meta-tools). Designed around business operations rather than REST routes ("REST-derived bridge … added names and schemas without adding a domain capability").
  - **AAWP:** 9 abilities, mostly read: get-products, list-comparison-tables, get-click-stats, find-product-usage, refresh-products, list-invalid-products and so on. **It does not cover all features.**
  - **Rank Math:** about 29 abilities, plus 6 marketplace abilities. Reads are per-report (get-redirections, get-404-logs). Writes are **one ability per settings section** (`set-global-seo-settings`, `set-sitemap-settings`, …), with all fields optional and omitted fields kept unchanged. There are also task-level abilities (`audit-site-seo`, `fix-site-seo`).
  - **Elementor:** about 25 abilities. Several are coarse multi-operation tools, for example `manage-elements` (an array of `{action: update|delete|move|duplicate}`, up to 50 operations per call).
  - **WP Rocket:** 10 abilities. Destructive ones say in the description "Confirmation is required before calling".
  - None of them aims for 1:1 coverage of REST routes. They use task-oriented, partly coarse abilities.
- **Implication for "100% of features":**
  - Full coverage does not need 150–180 tools. Aim for about 60–100 abilities: CRUD collapsed per entity where the shapes match, settings per section, bulk operations with array inputs, and reports with a `type` enum.
  - Mark them all `mcp.public` so the default server's discover/execute path reaches everything.
  - Also optionally offer a custom "Affibloom" server with direct tools, either for a curated set under 100, or for everything split into toolsets.

## 6. Security guidance

- **Permissions**
  - Every ability needs its own `permission_callback` mirroring the existing REST route's capability check. Reuse the same capability helpers, and never `__return_true` on writes.
  - The transport permission callback is a coarse server-wide gate. The ability callback is authoritative.
  - `wp_ability_permission_result` lets site owners add policy.
  - Recommend a dedicated low-privilege user or role for agents.
- **Annotations**
  - Set `readonly`, `destructive` and `idempotent` accurately on every ability, and `open_world` for anything calling Amazon or other external APIs. They drive the REST HTTP method, Codex `writes` approval mode, Claude Code parallelisation and retry, and client confirmation UIs.
  - Annotations are **hints, not enforcement**: the MCP spec says clients must not trust them from untrusted servers.
- **Confirmation patterns**
  1. Make destructive operations soft by default: trash rather than delete, and require `force: true` for permanent deletion (as WooCommerce does).
  2. Offer a `dry_run`/`preview` input on bulk or destructive abilities.
  3. Say "confirm with the user first" in the description (WP Rocket does this).
  4. For direct tools, set `meta.mcp._meta['anthropic/requiresUserInteraction'] = true` on the worst operations, which makes Claude Code prompt on every call.
  5. MRTR/elicitation confirmation needs a direct `McpTool::fromArray()` wrapper and the 2026-07-28 revision. The adapter does not verify human approval.
  6. A server-side approval gate through `wp_pre_execute_ability` (park the call, return "approval pending") is possible. Third-party "MCP Abilities Guard"-style plugins do this.
- **Audit logging**
  - Hook `wp_before_execute_ability` and `wp_after_execute_ability` (7.1 passes the ability), or `wp_ability_invoked` for every attempt including denied ones.
  - Log user, ability, sanitized input (`wp_ability_invoked` gets raw input, so redact secrets), result or error code, and source. Telling MCP apart from REST or WP-CLI needs request context, which the adapter observability handler (`mcp.request` events) or a custom `McpObservabilityHandlerInterface` provides.
  - Keep the log local; Guideline 7 forbids phoning home.
- **Rate limiting:** use `wp_pre_execute_ability` or `wp_ability_normalize_input` and return a `WP_Error` with status 429 (the dev note gives this example). This matters most for abilities that spend Amazon PA-API or Creators API quota.
- **Secrets and output size**
  - Never return API keys or license keys in outputs. Mask them, and make write-only settings write-only.
  - Paginate list abilities to stay under the client output limits (25k tokens or 50k characters in Claude Code) and the 16 MiB HTTP response limit.
- **Validation:** define strict `input_schema` (enums, `additionalProperties:false`, bounds). Add `wp_ability_validate_input` for cross-field rules, because schema `validate_callback` is ignored.

---

## Sources
- Abilities API 6.9 dev note: https://make.wordpress.org/core/2025/11/10/abilities-api-in-wordpress-6-9/
- Abilities API improvements in 7.1: https://make.wordpress.org/core/2026/07/31/abilities-api-improvements-in-wordpress-7-1/
- Execution lifecycle filters, 7.1: https://make.wordpress.org/core/2026/07/29/new-execution-lifecycle-filters-for-the-abilities-api-in-wordpress-7-1/
- Client-side Abilities API, 7.0: https://make.wordpress.org/core/2026/03/24/client-side-abilities-api-in-wordpress-7-0/
- `WP_Ability` source (trunk): https://github.com/WordPress/wordpress-develop/blob/trunk/src/wp-includes/abilities-api/class-wp-ability.php
- `WP_Abilities_Registry` source: https://github.com/WordPress/wordpress-develop/blob/trunk/src/wp-includes/abilities-api/class-wp-abilities-registry.php
- REST run controller: https://github.com/WordPress/wordpress-develop/blob/trunk/src/wp-includes/rest-api/endpoints/class-wp-rest-abilities-v1-run-controller.php
- Trac #66325 (`required_capabilities`, 7.2): https://core.trac.wordpress.org/ticket/66325
- Abilities API handbook: https://developer.wordpress.org/apis/abilities-api/
- REST schema reference: https://developer.wordpress.org/rest-api/extending-the-rest-api/schema/
- `wp ability` command (WP-CLI 3.0): https://developer.wordpress.org/cli/commands/ability/
- MCP Adapter repo: https://github.com/WordPress/mcp-adapter
- Changelog (0.7.4): https://github.com/WordPress/mcp-adapter/blob/trunk/CHANGELOG.md
- docs/getting-started/installation.md, docs/getting-started/site-owners.md, docs/guides/default-server.md, docs/guides/creating-abilities.md, docs/guides/transport-permissions.md, docs/guides/error-handling.md, docs/guides/mrtr.md, docs/guides/cli-usage.md, docs/migration/v0.7.0.md (all under https://github.com/WordPress/mcp-adapter/tree/trunk/docs)
- `RegisterAbilityAsMcpTool.php`: https://github.com/WordPress/mcp-adapter/blob/trunk/includes/Domain/Tools/RegisterAbilityAsMcpTool.php
- MCP Adapter on WordPress.org: https://wordpress.org/plugins/mcp-adapter/
- "From Abilities to AI Agents: Introducing the WordPress MCP Adapter": https://developer.wordpress.org/news/2026/02/from-abilities-to-ai-agents-introducing-the-wordpress-mcp-adapter/
- "WordPress for the Agentic Web" (2026-10-28): https://make.wordpress.org/ai/tag/mcp-adapter/
- AI contributor summary, 21 Oct 2026: https://make.wordpress.org/ai/2026/10/22/ai-contributor-weekly-summary-21-october-2026/
- `@automattic/mcp-wordpress-remote`: https://github.com/Automattic/mcp-wordpress-remote
- WooCommerce canonical abilities (10.9): https://developer.woocommerce.com/2026/05/12/mcp-abilities-api-10-9/
- WooCommerce MCP docs: https://developer.woocommerce.com/docs/features/mcp/
- Rank Math MCP tools knowledge base: https://rankmath.com/kb/mcp-tools/
- WordPress.org Detailed Plugin Guidelines: https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/
- Plugin header requirements (`Requires Plugins`): https://developer.wordpress.org/plugins/plugin-basics/header-requirements/
- Claude Code MCP docs: https://code.claude.com/docs/en/mcp
- Codex MCP docs: https://learn.chatgpt.com/docs/extend/mcp?surface=cli (redirect from developers.openai.com/codex/mcp)
- Antigravity MCP docs: https://antigravity.google/docs/mcp
- OpenCode MCP docs: https://opencode.ai/docs/mcp-servers/
- Antigravity 100-tool limit report: https://discuss.ai.google.dev/t/critical-dx-issue-antigravity-ide-hardcoded-mcp-tool-limit-100-configuration-fragmentation-with-gemini-cli/143969
- Cursor tool-limit thread (historical 40-tool cap): https://forum.cursor.com/t/cli-mcp-tool-limits/165642
- Observed ability sets for AAWP, Rank Math, Elementor and WP Rocket: their live registrations (ability names and descriptions) as exposed through an MCP connection to a WordPress site in this environment.
