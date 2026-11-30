# Migration audit: live (Lasso) against staging (Affibloom), record by record (2026-11-30)

The user's request (2026-11-30): live showed 264 links, staging 255; the order, the Locations counts and the clicks
differed. Compare every product, find the causes in the data and in the code, fix them, and verify again.
**The live site was only read**: its public pages over HTTPS and its plugin list. Staging, a fresh copy of live, holds
Lasso's tables as live has them; they were read through a temporary admin-only, read-only snippet ("Staging only:
migration audit dump", Code Snippets #20; fixed SELECTs on Lasso's and Affibloom's tables, no secrets).

## What Lasso's Dashboard shows (from its code, `D:\lasso\lasso`)

| Figure | Lasso's rule |
|---|---|
| Links (264) | Every published `lasso-urls` post, with or without a link (`class-lasso-db.php` 150-173) |
| Order | `post_modified DESC`, no second key (`class-ajax.php` 156-171) |
| Locations | Every occurrence in `lasso_link_locations` (each link, each box) plus one per product of a shown group or table (`lasso_link_locations_map`), drafts and dismissed rows included (`class-lasso-db.php` 364-389) |
| Clicks | `lasso_url_details.clicks`: one 30-day total per link, overwritten daily from `lasso.link/clicks`; no click history and no per-post clicks outside Lasso's cloud |

## Findings on staging (Affibloom 1.0.5, the migrator 1.0.1) and their causes

| # | Difference | Cause | Fix |
|---|---|---|---|
| 1 | 255 links against 264 | The 9 records with no link (`amzn-<asin>`, 14837-14845) were skipped (F10 N4, 2026-11-14) | Made from the ASIN in their slug (migrator `a4cb928`; deviation 171 reverses N4 at the user's word) |
| 2 | Order | 242 products had the migration's time as their date changed: the slugs family's address write saves the product, which stamps `post_modified` | An address set or a field changed through the extension API keeps the product's dates (`b952506`, `75884c6`); a product the migration updates gets its record's dates (migrator `a4cb928`) |
| 3 | Locations: 7 products in comparison tables | Affibloom indexed a table as a Single display with no product; the Tables screen's Locations were always 0 too | A table is a Table row `table:<id>`, counted once for each of its products and listed on their Locations tab (`35c37dc`) |
| 4 | Clicks all 0 | Decision E1 (start from zero) | A clicks family gives each record's 30-day figure to its product as one row dated the run's day (`2a13d09`, migrator `a6ccd81`; deviation 171 reverses E1 at the user's word) |
| 5 | Locations: about 35 products higher on staging | **Lasso's own index misses many box blocks**: e.g. none of the 11 boxes of best-basketball-shoes-for-volleyball (last scanned 2026-09-06), 15 of 17 in best-colorful-volleyball-shoes. Their text and image links match exactly | None: Affibloom counts what the posts hold; lowering it to Lasso's stale figure would be wrong data |

**Checked and equal (staging, 1.0.5 run):** every record maps to exactly one product, none extra; names, slugs,
images, badges, button texts and second buttons, flags (new tab, nofollow, sponsored, disclosure, cloaking), disclosure
texts, themes, ASINs; groups (one, empty); the 3 comparison tables and their products; link alerts (90 open on each
side, same products, same detection dates); 250 boxes and 3,596 article links on the 148 pages; modified dates of
every post; editor validity.

**Equal in effect, different in storage (not defects):**
- Prices of Amazon products: Lasso shows the cached Amazon price (`lasso_amazon_products`), not its `price` meta; so
  does Affibloom.
- 13 Amazon products' URL keeps `&ref_=as_li_ss_tl`: Lasso shortens the cached URL and keeps `ref_` (`keep_args()`),
  so this is Lasso's own target URL.
- Descriptions: Lasso stores inline `color: rgb(...)` styles and drops them when it prints (`wp_kses_post`); Affibloom
  stores them dropped.
- `&` stored as `&amp;` in 8 badges; printed the same.
- 11 article links on 2 guides: live prints Lasso's August rewrite (`/dp/<asin>?tag=`), the rehearsal of 2026-11-24
  captured live printing the full product URL, as Affibloom does; same product and tag.

## Verification on Local (the development site), from zero, with the fixes

Affibloom's and the migrator's data erased with their own uninstall code, Affibloom 1.0.6 activated beside Lasso, the
link index and Auto-Detect run first (41 products made, 8 with a Lasso record's link), then the migrator 1.0.2:

- products: 265 records, 255 created, 8 taken over, **0 skipped**, 0 errors; every family 0 errors; clicks 176 imported;
- database check, record by record: Lasso published 263, Affibloom products from Lasso 263, **missing 0, duplicates
  0, status 0 differ, dates 0 differ**; **clicks 2,839 = 2,839**, every product equal; **order 263 of 263** in Lasso's
  position;
- a second run: every family unchanged, the same checks.
- Tables: a draft with two table blocks and a table shortcode gives Table rows; each product of a table counts its
  places (2 and 1), the Tables screen reads 2 and 1 (was 0), the Locations tab lists them with the table icon.

Checks: Affibloom lint, analyse, unit 1,269; the migrator lint, analyse, unit 160.

## Still to do

The same migration on a fresh staging copy of live with Affibloom 1.0.6 and the migrator 1.0.2, then the full
comparison with live again: links 264 = 264, order, clicks, Locations (equal but for finding 5), every field.
