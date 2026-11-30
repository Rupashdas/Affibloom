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

## Second run: a fresh staging copy, Affibloom 1.0.6 and the migrator 1.0.2 (2026-11-30, afternoon)

Staging deleted and made again from live in WPX; the snippet "Staging only: no mail, no Lasso cloud" first. Runbook
steps 2-5: dry run 268 records, 256 to create, 8 to update (taken over), 0 skipped, 1 to retire, 3 to trash; the run
268 migrated, every family 0 to import, 155 click figures; link index rebuilt; Lasso deactivated; Convert 181 places
(it stopped once at 45 when the page was left, and went on with Convert), Check "Nothing left". Read back with the
audit snippet (#20) and compared record by record with Lasso's tables:

| Check | Result |
|---|---|
| Records → products | 268 → 268; 264 published = Lasso's Dashboard; missing 0, duplicates 0, extra 0; status 0 differ |
| Dates and order | 0 dates differ; 254 of 264 in Lasso's position, the other 10 only inside equal date-times (Lasso's order leaves them open) |
| Clicks (30 days) | 2,298 = 2,298; 0 products differ (155 rows, button `import`) |
| Locations | 237 equal; 27 higher, never lower: the boxes Lasso's index misses (finding 5); tables now counted |
| Custom fields | 6 products, values and visibility equal |
| Addresses | slug and old slugs equal for all 265 records outside Lasso's trash (after the fix below) |

**Found and fixed (deviation 172):**
- **238 products answered at an address Lasso never had:** the slugs family kept the slug Affibloom gave a product
  moments before as an old slug. Migrator 1.0.4 keeps that only for the one-time import's products; "Update from
  Lasso" on staging removed the 236 left (the other 2 old slugs are Lasso's own, `lasso_old_slug`).
- **The 9 ASIN-made products** came in with Affibloom's defaults (new window, nofollow, disclosure, Prime on); Lasso
  reads their empty meta as off. Migrator 1.0.3. On staging they were corrected through Affibloom's extension API (a
  one-shot snippet, #21, trashed): an update run cannot, because the slugs family's cloaking write counts as an edit in
  Affibloom (follow-up in deviation 172). On Local the 9 were deleted and made again by 1.0.4: Lasso's slugs and dates,
  every switch off, no old slug; a second run changed nothing.

**Equal in effect (not changed):**
- **Price** (the user's question on product 15419, Adidas Ligra 8): all 226 Amazon products hold Lasso's cached price
  (226 of 226 equal, e.g. $30.59 on the Amazon Data card). Decision E6 (2026-11-14) shows an Amazon price only from
  Amazon API data younger than 24 hours, so the product page's read-only Price field is empty, where Lasso's showed the
  cached one. No box shows it on either site: Show Price is off in the settings and on every Amazon product. Two
  Walmart records show their store's cached price, as Lasso does. **The user, 2026-11-30: "Keep it empty"** (E6
  confirmed: the field stays empty until the Amazon API refreshes the price).
- 68 descriptions: the same text and markup; only the inline colour styles Lasso drops when it prints.
- Badges: 7 with `&` stored as `&amp;` (printed the same); 9802's badge is a broken fragment in Lasso's own data
  (`<span class=`), stored escaped, used in no box.
- 22 Amazon links keep the cached product URL (with `ref_`), which is what live prints and redirects to.
- 4 names: `&#x27;` decoded to `'`, a double space made one (printed the same).
- The trashed record 15113 keeps its own slug: a record in Lasso's trash answers nowhere.

### Pages, links and redirects against live (second run, after Convert and LiteSpeed Purge All)

- **148 pages** snapshotted on both sites (server HTML): 250 boxes on each (0 Lasso boxes left on staging), 3,596
  article links, 0 errors. Every page differs only as expected (staging's noindex and canonical; Lasso's classes,
  `data-lasso-*` and getlasso references replaced), plus: `noreferrer` dropped on 9 links (expected); 9 Amazon links
  on 2 guides that live prints in Lasso's short `/dp/<asin>?tag=` form (same product and tag); one Amazon search link
  where live repeats `&tag=vbvault-20`; 4 titles on 3 guides where live prints "Men s" and "Tachikara TB-18 The
  Setter": Lasso strips ’ and “ ” from the stored names, which Affibloom prints as stored.
- **267 cloaked addresses** (slugs and Lasso's old slugs, trash left out), redirect not followed: every one 302 to
  the link Lasso sends it to; the retired 14771 to its Amazon product (deviation 165); the 9 ASIN-made products to
  their tagged store link (after 1.0.7, below). Live's own cloaked addresses were not requested (a request could count
  a click there).
- **Internal links:** 138 distinct paths, 2 answer 404, both on live too: `/recommends/adidas-dame-8-all-volleyball/`
  (E13) and a "Check Price On UA Website" button on best-high-top-volleyball-shoes that points at
  `/under-armour-official-store-free-shipping-available/` (the record's slug ends `-2`): content to fix by hand.
- **A reader's click** on best-colorful-volleyball-shoes: the Amazon link with `tag=vbvault-20`, a 204 click beacon and
  GA's `affibloom_primary_click`; the Dashboard's Clicks went from 2,298 to 2,299.
- **Editor:** two converted guides (511 and 654 blocks) open with 0 invalid blocks and no Lasso block.
- **No leak:** no Affibloom product in search, feed, sitemap or the REST API (live exposes `lasso-urls` in REST).
- **Look:** live serves QUIC.cloud UCSS today ("UCSS loaded"), which leaves Lasso's boxes partly unstyled (desktop:
  a full-width image over a small button; phone: titles broken mid-word). Staging, purged, served the full stylesheet
  ("UCSS in queue"), so its boxes show the designed layout; once UCSS is built for Affibloom's pages, runbook step 5.5
  applies.

### Deep dive: bugs and edge cases (the user, 2026-11-30)

| # | Finding | Where | Status |
|---|---|---|---|
| D1 | The 9 ASIN-made products redirected to `amazon.com/dp/<asin>` with no `tag` (live sends them to the home page) | Affibloom import of a bare ASIN | Fixed, 1.0.7: tagged as the add flow does; staging's 9 corrected through the API (snippet #22, trashed) |
| D2 | The setup wizard opened on the first Affibloom page after the migrator was deactivated; its steps would overwrite the migrated settings | `SetupRedirect` | Fixed, 1.0.7 (unit test) |
| D3 | LiteSpeed served cloaked-link 302s from its cache despite `no-store` (Lasso's too) | `CloakedLinkRedirect` | Fixed, 1.0.7: no cache header on staging after it |
| D4 | 238 extra old addresses; the 9 ASIN-made products' switches | the migrator | Fixed, 1.0.3/1.0.4 (above) |
| D5 | A reader's query string passes on and its rebuild decodes the destination's query (Lasso's rule; live too) | `RedirectQuery` | Fixed after the audit: the destination's query keeps its bytes (deviation 173) |
| D6 | The 27 records with cloaking off cannot take a later "Update from Lasso" without `--force` | the migrator's marks | Fixed after the audit: migrator 1.0.6 brings the switch at import and still reads 1.0.5's marks |
| D7 | Two broken links in content (404 on live too) | posts | Content work |

Builds: Affibloom 1.0.7 (`6df9435`), the migrator 1.0.5 (`f32fc7e`), in `D:\wpplugins`. Checks: Affibloom lint,
analyse, unit 1,271; the migrator lint, analyse, unit 161; on Local the 9 ASIN-made products made again by 1.0.5 with
1.0.7: Lasso's slugs and dates, switches off, `tag=vbvault-20`, a second run unchanged. Then Affibloom 1.0.8 (D5, the
product page's 42% / 58% columns) and the migrator 1.0.6 (D6), installed on staging the same day.

## Third run: a fresh staging copy, Affibloom 1.0.8 and the migrator 1.0.6 (2026-11-30, evening)

The user's retest: staging deleted and made again from live in WPX (the copy first redirected to live's addresses for
about a minute while WPX rewrote them; nobody signed in there), the safety snippet first, then the runbook as written,
with no hand correction of any product. Live was only read (its public pages, a fresh snapshot of 148 pages).

| Check | Result |
|---|---|
| Dry run | 268 records, 256 to create, 8 to take over, 0 skipped, 1 to retire, 3 to trash |
| Run | 268 migrated, every family 0 to import, 155 click figures; index rebuilt; Convert 181 places, "Nothing left" |
| Records | 264 published = 264; missing 0, duplicates 0, extra 0; dates and status equal |
| Order, clicks | 254 of 264 in Lasso's position, 10 inside equal date-times; clicks 2,298 = 2,298, 0 differ |
| Addresses | 265 of 265 equal (slug and Lasso's old slugs), no address Lasso never had (1.0.4) |
| ASIN-made 9 | `tag=vbvault-20`, every switch off (1.0.3, 1.0.7); cloaking equal on all 264 (1.0.6) |
| Fields | only the groups equal in effect (above); descriptions 68 style-only; Amazon prices 226 = 226 |
| Locations | 237 equal, 27 higher (finding 5), 0 lower |
| Pages | 148 against live's fresh snapshot: 250 boxes, 3,596 links, the same explained differences as the second run |
| Redirects | 266 addresses where Lasso sends them, query strings kept encoded (1.0.8); 14771 to its Amazon product; not cached |
| Other | the wizard stayed shut after the migrator's deactivation (1.0.7); a click: tagged link, beacon 204, GA event; editor 0 invalid blocks; no leak; product page 42% / 58% |

**New finding (minor):** Convert stopped twice at 171 of 181 with the browser's raw `Unexpected token '<',
"<!DOCTYPE "... is not valid JSON`: the server answered one request with an HTML page (on the third press it went
on and finished). The place, "What is a Lucky Loser in Beach Volleyball?", converted correctly (52 blocks, 0 invalid,
no Lasso stamp left). The runbook's "press Convert again" holds; the message should say so in words (a follow-up for
the migrator's `migrate.js`).
