# Second full staging migration and audit (2026-12-02)

The user had staging made again from live and asked for the migration to be run once more and every page checked
against live. Live was only read: its public pages (HTTP GET, one at a time), its Lasso Dashboard and Opportunities
screens, nothing saved. Staging was migrated by [`production-runbook.md`](production-runbook.md) as written, with the
releases of 2026-12-01 (Affibloom 1.0.10, migrator 1.0.8); the three defects found were fixed, released (Affibloom
1.0.12, migrator 1.0.10) and checked on staging (deviation 175).

## How it was compared

| What | Before (staging on Lasso, the fresh copy) | After (staging on Affibloom) | Against |
|---|---|---|---|
| Server HTML of every public post and page | 148 pages: 250 boxes, 3,596 links | 148 pages: 250 boxes, 3,596 links | live (148 pages, same day) |
| Screenshots, 1280 and 375 px | 296 full pages, 500 boxes and tables | the same | staging on Lasso (its HTML equals live's) |
| Cloaked addresses (redirect not followed) | 273 slugs and old slugs, as Lasso answered | the same addresses | staging on Lasso |
| Lasso's data against Affibloom's | read-only dump, every record and table | the same | field by field |
| Editor | | every post, page and reusable block parsed and validated | the migrator's own pre-conversion copies |
| Admin screens | | Dashboard, Opportunities, the migrator's report | live's Lasso screens |

Before anything was installed, staging on Lasso equalled live on all 148 pages but for staging's `noindex` (after a
LiteSpeed purge: the server still held pages cached by the previous staging, with Affibloom 1.0.10 in them).

## Defects found and fixed

| # | Defect | Fix | Checked on staging |
|---|---|---|---|
| 19 | Link index at "0 completed of 200" after the migration, no batch queued; Rebuild Database would have answered "already running" until the daily pass | Affibloom 1.0.11: an admin page load restarts a lost chain with WP-Cron on | one page load, then 200 of 200, 2,790 links, in 20 s; Rebuild Database ran in 9 s |
| 20 | Convert stopped at 171 of 181 (dropped request on the busy host) | migrator 1.0.9: Run migration and Convert retry a step after 5, 15, 30 s | a dropped request injected: "Trying again in 5 seconds…", then finished |
| 21 | "Migrating from Amazon SiteStripe?" and the bulk Amazon sync banner shown again, though dismissed in live's Lasso | Affibloom 1.0.12 (extension API) and migrator 1.0.10 (views family) | dry run "dismissed, as in Lasso" for the notice and users 2 and 12; both gone; second run unchanged |

## Results

| Area | Result |
|---|---|
| Records → products | 268 = 268; 0 missing, 0 extra, 0 duplicates |
| Fields of every product | equal but the explained ones: 68 descriptions (Lasso's inline colours), 8 badges `&` as `&amp;`, 22 Amazon links with `ref_` (what live redirects to), 4 names decoded, the 9 ASIN-made products' ASIN, trashed 15113's slug |
| Prices | 173 equal Lasso's Amazon table, 2 Walmart equal Lasso's `lasso_extend_products` (what Lasso prints) |
| Clicks (30 days) | 2,308 = 2,308 |
| Link alerts | 90 open on each (89 out of stock, 1 broken: 9952); Lasso's 91st is trashed 15113 |
| Dashboard | Products 264, Broken 1, Out of stock 89 = live; Opportunities 9 (live's tile 12: D11) |
| Opportunities list | 27 rows = live's 30 but for the retired 14771 ("Neo Jump"), which Lasso still suggests (D17) |
| Pages, HTML | 148 = 148, 250 boxes, 3,596 links; differences only D1, D8, D18 |
| Pages, screenshots | 500 boxes and tables: equal but D1 (2 boxes) and D14 (1 box, 375 px); full pages equal in height once images load (the rest: lazy-loaded images and GIF frames caught at other moments) |
| Redirects | 252 equal; 12 known (9 ASIN-made D5, retired 14771, 3 Walmart with the test's `nocache` query, #10); D15, D16 |
| Click | beacon 204, `affibloom_primary_click` with the `affibloom_*` fields |
| Editor | 200 places, 27,907 blocks: 253 Affibloom blocks, 0 Lasso blocks or shortcodes, 0 invalid Affibloom blocks; 56 invalid blocks of other plugins (images, Rank Math FAQ, GenerateBlocks) were invalid before the conversion too, and fewer now (e.g. 4701: 20 → 4) |
| Leaks | none (live exposes `lasso-urls` in REST and `?post_type=lasso-urls`) |
| Checks | Affibloom 1,281 unit tests, migrator 166; lint and static analysis clean on both |

## New remaining differences (not defects)

14. **`title_type="Best Lightweight"`** in one box's shortcode (best-volleyball-shoes-for-setters, ASICS Gel-Rocket 12):
    Lasso prints it as the tag `<Best Lightweight>`, which adds 16 px above the title on phones; Affibloom takes only
    heading tags (R79). Content to fix by hand.
15. **Two old slugs** (`aircat-volleyball-serving-machine`, `amzn-nike-mens-lebron-xxi-shoes`), in Lasso's own data,
    answer 404 in Lasso 370 and redirect to their product in Affibloom.
16. **Three trashed records' `__trashed` slugs:** Lasso redirects to an empty address (`://`), Affibloom answers 404.
17. **Opportunities:** live lists 30 rows, staging 27: Lasso still suggests the deleted record 14771; Affibloom does not
    suggest a retired product.
18. **Home page, "Learn more about me…" (`/about/`):** live prints `rel="noopener noreferrer"` on a link that opens in
    the same tab; Affibloom drops `noreferrer` as on the other links (D8).
19. **"N product links look broken"** shows on Affibloom's pages (an Affibloom addition, F11 D20).
20. **GA Tracking ID `371244810`** (Settings → General), as in live's Lasso: not a measurement ID and no property the
    user can see; it only loads an extra gtag.js. Click Tracking needs an ID (C3 R3), so the field cannot be emptied
    without stopping click events. After the cutover the user chose the tidy option (2026-12-02): `G-K7T3M99G7Q` with Pageview off (the header code
    already counts page views). Checked on live: no `371244810` left, one `page_view` per load, the click event sent.

## Google Analytics (with GA access, 2026-12-02)

- **The site's tag:** `G-K7T3M99G7Q`, in the `<head>` of every page on live and staging (the site's header code:
  `gtag/js?id=G-K7T3M99G7Q` and `gtag('config','G-K7T3M99G7Q')`). In GA it is the measurement ID of the web stream
  "volleyballvault.com" (stream 3472054567) of property 312587692, account "Volleyball Vault" (226977444), receiving
  data. Correct and in the right place.
- **Lasso's GA setting, copied into Affibloom:** `371244810`. Live's Lasso and staging's Affibloom both load
  `gtag/js?id=371244810` at the end of the body and configure it. It is not a measurement ID (those start `G-`), and
  no property with that number is in any account the user's Google login sees (all result, Rupash das, Venturekite,
  Volleyball Vault). Nothing is sent to it: the page's collect requests all go to `G-K7T3M99G7Q`. It only loads a
  second copy of gtag.js (D20).
- **Receipt:** one real reader on staging (Chromium, Google not blocked): `page_view` and `affibloom_primary_click`
  sent to `G-K7T3M99G7Q`, both answered 204; GA4 Realtime then listed `affibloom_primary_click` 1 beside the page view
  "Best Colorful Volleyball Shoes". Affibloom's events go with `gtag('event', …)` to every configured ID, so they reach
  the site's property.

## Not verified

- Staging's UCSS look (QUIC.cloud quota shared with live).

## Staging as left

Affibloom 1.0.12 active; the migrator 1.0.10 installed, inactive; Lasso 370 inactive. Snippet "Staging only: no mail,
no Lasso cloud (retest 2026-12-02)" (#19) active; the read-only audit dump (#20) deactivated and deleted. Its pages answer
`noindex, nofollow`. For a fresh staging copy next time: purge LiteSpeed first, the server
keeps the previous staging's cached pages.
