# Affibloom guide for AI agents

Affibloom is a WordPress plugin that manages affiliate links and draws them as boxes, buttons and tables. This guide says what its things are, which ability answers which request, and what you cannot do yet.

## What Affibloom's things are

- **Product**: one affiliate link with a name, an image, a button, a price and display settings. A product has an address (its slug) and may be **cloaked**. It can have **variants** (other addresses for the same product, such as another store). A **retired product** is one that was merged away or replaced: it may point at the product that took its place, so old displays and cloaked addresses keep working. The read abilities answer published products only.
- **Group**: a named set of products in a set order. Grid, list and gallery displays draw a group.
- **Field**: a custom piece of information a product can carry (a rating, a pro, a size). Built-in fields cannot be removed.
- **Table**: a comparison table of products and fields, with a layout (column or row) and a theme.
- **Display**: how a product, group or table is drawn in a post. The kinds are single (the full box), button, image, link, field, grid, list, gallery, table and ai-text. A display is placed in a post as a `[affibloom ...]` **shortcode** or as the **Product box block**. The block holds most kinds and most attributes; link, field and ai-text can only be shortcodes.
- **Cloaked link**: a product's address on this site (for example `/go/some-product`) that redirects the reader to the real destination, so the destination can change without editing posts.
- **Opportunity**: a link in a post that goes to a site Affibloom has a product for, but is not tied to that product. Opportunities are chances to monetize or tidy links.
- **Link health**: Affibloom checks product links. A product is **broken** (the link fails) or **out of stock** (the store says so), or is fine, pending or checked.
- **Link index**: the stored list of every link in every post, and which product each is tied to. Where-used answers read it; while it is still being built, counts can be too low.
- **Amazon**: when credentials are saved and validated, Amazon products carry stored data (price, image, availability). There is a daily quota of Amazon calls, a **bulk sync** of stored data, and a **price refresh**. Reading never spends quota.
- **AI Agents switch**: a setting (Settings, General, AI agents). While it is off, every ability refuses. Every call by an agent is written to the **agent log**.

## Which ability answers what

Common requests, with the key inputs. Lists answer `{items, total, page, per_page, pages}`.

- **Find a product**: `affibloom/list-products` with `search` (also `group`, `filter` of broken-links, out-of-stock or opportunities, `orderby`, `page`, `per_page`).
- **Show product X in full**: `affibloom/get-product` with exactly one of `id`, `url`, `slug` or `asin` (with an optional two-letter `country`).
- **What is broken or out of stock**: `affibloom/list-link-issues` with `filter` of `broken` or `out_of_stock`; `affibloom/get-dashboard-summary` for the counts; `affibloom/list-jobs` and `affibloom/get-bulk-add-status` for what is running.
- **Where is product X used**: `affibloom/list-product-locations` with the product `id`; `affibloom/preview-location` with a location `id` from that list; `affibloom/get-click-report` with `product_ids` or `location_ids` for clicks.
- **Where is a group, field or table used**: `affibloom/list-groups` then `affibloom/get-group` (`id`); `affibloom/list-fields` then `affibloom/get-field` (`id`); `affibloom/list-tables`, `affibloom/get-table` (`id`) and `affibloom/list-table-locations` (`id`).
- **Which posts use Affibloom at all**: `affibloom/list-posts-using-affibloom`.
- **Render a box for product X**: `affibloom/render-display` with `shortcode`, or with `block` (`type`, `productId`, `groupId`, `tableId`, `overrides`). To try changes that are not saved: `affibloom/preview-product` (`id` plus the fields to try) or `affibloom/preview-table` (`id`).
- **Build a shortcode**: read `affibloom/shortcode-reference` (every attribute and kind), then `affibloom/build-shortcode` with `kind`, a target (`product`, `group` slug or `table`) and `attributes`. It answers the shortcode text and the block markup, and nothing is saved. To read one: `affibloom/parse-shortcode` with `text`.
- **What the review schema says**: `affibloom/get-schema-preview` with `product` (and `post`).
- **What does this cloaked link do**: `affibloom/resolve-cloaked-link` with exactly one of `url` or `slug` (optionally `query`). It follows nothing and requests nothing.
- **Which network is this link**: `affibloom/detect-affiliate-network` with `url`. It reads the text of the link only.
- **Inspect a post's links**: `affibloom/inspect-post-links` with the `post` id: each link as printed, the product it is tied to, and what Affibloom changes in the content.
- **Opportunities**: `affibloom/list-opportunities` with `kind` of links, domains, domain_links, content or post_links (10 a page).
- **Export my products or issues**: `affibloom/export-data` with `dataset` (products, broken-links, out-of-stock or content-opportunities), `format` of json or csv, and `page`.
- **What are my settings**: `affibloom/get-settings` (`tab` of general, display or amazon); `affibloom/get-display-settings`; `affibloom/preview-display` to draw sample boxes with unsaved values; `affibloom/list-icons` for button icons; `affibloom/list-saved-views` for the Dashboard views you have saved.
- **How is Amazon connected**: `affibloom/get-amazon-status` (credentials state, stores, quota left, bulk sync).
- **How is the link index doing**: `affibloom/get-link-index-status`.
- **Is Affibloom healthy**: `affibloom/get-system-status`; start here when something seems wrong.
- **What did agents do, or what went wrong**: `affibloom/get-logs` with `type` (link_database, amazon, amazon_api_error, url_issue_check, duplicated_slug, sql_errors or agent), `lines` and `offset`.

## What you cannot do yet

This part of Affibloom is read-only. You cannot create, change, retire or delete a product, group, field or table, save settings, dismiss an opportunity, connect Amazon, look up an Amazon item, start a sync, refresh prices, rebuild the link index, or put a display into a post. Writes come in a later version. `build-shortcode` only writes text; put the shortcode or block markup into a post with WordPress's own tools, and tell the person what you did. Do not guess that an ability exists: use only the ones named here.

## Rules you will meet

- **Agent access**: when the AI Agents switch is off, every ability is refused. Ask the person to turn it on rather than looking for another way in.
- **Permissions**: each ability checks what the acting user may do. Reading the library, reports, settings and logs needs the right to manage products or settings. Building and drawing displays only needs the right to insert boxes. A refusal is final for that user.
- **Posts you cannot read are hidden**: drafts and private posts appear only if the acting user may read them. In location lists such a post keeps its row but loses its title and addresses, or is left out with the counts kept.
- **Paging**: lists take `page` from 1 and, where they allow it, `per_page` from 1 to 50 (never more than 50). Some lists have a fixed size and report it (10 for opportunities, product locations, group members and field products, 6 for table places). Ask for the next page rather than a larger one.
- **Reads are quiet**: a read never starts a job, sends a request to Amazon or any other site, or spends quota.
- **Errors**: a bad input is a 400 that says which input; a thing that does not exist is a 404; a refusal is a 403. Read the message and fix the input.
