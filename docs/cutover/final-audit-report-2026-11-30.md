# Lasso → Affibloom: final migration audit, live against staging (2026-11-30)

Live (volleyballvault.com, Lasso 370) is the source of truth and was only read: its public pages over HTTPS, without
signing in to its admin (Lasso's admin screens start background jobs that write). Lasso's data was read from staging,
a WPX copy of live made the same day, whose Lasso tables are live's. Staging was migrated with Affibloom 1.0.8 and the
Lasso Migrator (1.0.6 for the run, 1.0.7 installed after) by the runbook as written, then audited record by record,
setting by setting and page by page. Details of each run: [`migration-audit-2026-11-30.md`](migration-audit-2026-11-30.md).

**Second full run, 2026-12-02:** staging made again from live and migrated by the runbook; every page (HTML and
screenshots at 1280 and 375 px), redirect, record and the admin screens compared with live. Three more defects (#19
link index stall, #20 Convert stopping, #21 dismissed notices shown again) were fixed in Affibloom 1.0.12 and the
migrator 1.0.10, which replace the releases named below: [`full-audit-2026-12-02.md`](full-audit-2026-12-02.md).

## A. Overall status

- **Migration accuracy:** every record, relationship, setting, statistic and link matches live, apart from the
  differences listed in D, each explained and either intentional or pre-existing on live.
- **Issues discovered:** 18 (migration and plugin defects, across the three staging runs and the check of live's
  Lasso screens on 2026-12-01).
- **Fixed and reverified on staging:** 17; 1 partly (the banner of #15 for the other administrator).
- **Unresolved:** 1 minor (#15 for user 2).
- **Not verified:** 2 items (C, last table).

## B. Issues

| # | Issue | Live | Staging before | Fix | Verified | Severity |
|---|---|---|---|---|---|---|
| 1 | Links 264 vs 255 | 264 published records | 9 records with no link skipped | Migrator makes them from the ASIN in their slug (1.0.2) | 264 = 264 | High |
| 2 | Order differed | `post_modified` order | 242 products stamped with the migration's time | Address/field writes keep dates; updates take the record's (Affibloom 1.0.6, migrator 1.0.2) | 254/264 in place, 10 inside equal date-times | High |
| 3 | Locations of table products | Table counted for each product | Tables indexed as a Single with no product | Table rows counted per product (1.0.6) | 237 equal, 27 higher (D3), 0 lower | Medium |
| 4 | Clicks all 0 | 30-day figures (2,298) | 0 | Clicks family imports `lasso_url_details.clicks` (1.0.6 / 1.0.2) | 2,298 = 2,298, 0 products differ | High |
| 5 | 238 extra addresses | Only Lasso's slugs and old slugs answer | Generated import slugs kept as old slugs | Kept only for one-time-import products (migrator 1.0.4) | 265/265 addresses equal | Medium |
| 6 | 9 ASIN-made products' switches | Empty meta = off | New tab, nofollow, disclosure, Prime on | Read as Lasso reads them (migrator 1.0.3) | All off | Low |
| 7 | 9 ASIN-made redirects untagged | Home page (no link) | `amazon.com/dp/<asin>` with no tag | Bare ASIN import tagged (Affibloom 1.0.7) | `?tag=vbvault-20` | Medium |
| 8 | Setup wizard after the migrator | n/a | Opened on the first Affibloom page after deactivation; could overwrite settings | First visit used up while declined (1.0.7) | Logs page opened, no wizard | Medium |
| 9 | Cloaked redirects cached | Same flaw in Lasso | LiteSpeed served 302s from cache | `litespeed_control_set_nocache` (1.0.7) | No cache header on repeat requests | Medium |
| 10 | Redirect query decoding | Lasso decodes (same flaw) | A reader's query decoded the destination's (`u=` of Walmart) | Destination bytes kept, added values encoded (1.0.8) | `u=` stays encoded, `a=b%26c` kept | Low |
| 11 | Cloaking-off records could not take Lasso updates | n/a | 27 records "changed on both sides" | Switch brought at import (migrator 1.0.6) | Cloaking equal 264/264 | Low |
| 12 | Convert's raw error | n/a | `Unexpected token '<' …` | Plain "press Convert again" (migrator 1.0.7) | Faked 503, 504 and dropped connection on Local | Low |
| 13 | Product page proportions (user request) | Lasso: form 5/12, preview 7/12 | 58/42 the other way | 42/58 (1.0.8) | Ratio 0.419 on staging | Low |
| 14 | Amazon prices hidden after credentials | Lasso shows its cached price | "Update Amazon pricing daily" off (from Lasso): nothing asks Amazon | Switched on (staging), runbook step 8 | With #16: prices filled in (below) | Medium |
| 15 | Bulk-sync banner shown again | Dismissed by users 2 and 12 | Shown | Dismissed for user 12 | Gone after reload; user 2 must dismiss once | Cosmetic |
| 17 | Link Opportunities missed redirect links (2026-12-01) | 9 Mizuno products with opportunities: their `mizunousa.sjv.io` links are matched by Lasso's `base_domain`, `usa.mizuno.com` | 2 | Affibloom 1.0.10 keeps a product's domain and the add flow takes a redirect's destination; the migrator 1.0.8 copies Lasso's (deviation 174) | 7 domains copied; the same 9 products as live | Medium |
| 18 | False broken links for Amazon (2026-12-01) | 1 (live's Lasso has no Amazon credentials, so it checks no Amazon link) | 12: 7 ItemNotAccessible (pages answer), 5 InvalidParameterValue | ItemNotAccessible is a healthy link (Affibloom 1.0.10, the user's decision, deviation 174) | 5 left, all InvalidParameterValue: 4 "Page Not Found" on amazon.com, 1 moved to another ASIN | Medium |
| 16 | The hourly Amazon refresh never ran on MariaDB | n/a | Its due list ordered by an alias of `MIN()` in an expression; MariaDB (the host's) refuses it ("Reference 'updated' not supported"), so the list was empty and Amazon was never asked; MySQL (Local) accepts it | Ordered by the aggregate itself (Affibloom 1.0.9) | Staging: 31 due rows fetched = 31 counted; one run refreshed 30 products from the Creators API; "Active Ankle T2" shows $26.26 | High |

## C. Verification summary

| Area | Status | Evidence |
|---|---|---|
| Product count, records → products | MATCH | 268 → 268, 264 published; 0 missing, 0 extra, 0 duplicates |
| Names, slugs, images, buttons, badges, themes, flags, disclosures, ASINs | MATCH | Field by field; differences only of D7-D9 |
| Dates, status, order | MATCH | 0 dates differ; 254/264 + 10 ties |
| Clicks | MATCH | 2,298 = 2,298 (+1 test click on staging) |
| Locations | MATCH (D3) | 237 equal, 27 higher, 0 lower |
| Addresses and redirects | MATCH / FIXED | 266 addresses to Lasso's destination; 14771 by D5 |
| Custom fields (definitions and values) | MATCH | DETAILS field; 6 products' values |
| Groups | MATCH | 1 group, same name, empty on both |
| Tables | MATCH | 3 tables: theme, style, products, order, badges, 4/4/3 field groups, 37/37 cells |
| Opportunity switches | MATCH | 264/264 |
| Link alerts | MATCH | 90 open on each, same products and types |
| Amazon data rows | MATCH | 227/227, every field |
| Settings | MATCH | 45/47 equal; 2 explained (D6, D10) |
| Display settings | MATCH | 36/36 theme, colour and text values |
| Tracking IDs | MATCH | Whitelist, blacklist; no international IDs on live |
| Pages | MATCH (D1, D2) | 148 pages, 250 boxes, 3,596 links |
| Box layout, desktop and phone | MATCH | 10 boxes on 3 guides and 13 on one guide equal to live's unoptimised boxes within 1 px, but for D1 |
| Click tracking | MATCH | Beacon 204, GA `affibloom_primary_click` |
| Editor | MATCH | 0 invalid blocks in 4 converted guides |
| Leaks (search, feed, sitemap, REST) | MATCH | None on staging (live exposes `lasso-urls` in REST) |
| Amazon prices from the API | FIXED (#16) | 31 products refreshed from the Creators API; the rest of the used products become due as their Lasso data turns 24 hours old, and the hourly run takes them |
| Live's Lasso admin screens | MATCH / FIXED (#17, #18) | Read only at the user's word (2026-12-01): Dashboard order and Locations equal; General settings equal value by value; Tables list equal; alert tiles explained by #17, #18 and D11, D12 |
| Tables on live | MATCH | Draft "sweet new post" previewed on live: 2 tables, same columns and products; live's Lasso clips the cells' content and labels its first column "Product Name" over the images (Lasso's own fault); staging shows them whole |
| GA4 receipt | NOT VERIFIED | Staging's click reached gtag (`affibloom_link_click` in the dataLayer, beside the site's own G-K7T3M99G7Q, as on live); Brave blocks Google's collect request, so Google's receipt was not seen: GA4 Realtime shows it |
| Staging UCSS look | NOT VERIFIED | Staging shares live's QUIC.cloud account, whose Page Optimization quota is spent (0/2 a day, 163 queued); forcing it would spend live's quota. Runbook step 5 covers live |

## D. Remaining differences (not defects, or pre-existing on live)

1. **Titles with ’ and “ ”** (4 products, 3 guides): live prints "Men s", "Tachikara TB-18 The Setter" (Lasso strips
   them); staging prints the stored names. Kept: matching would print wrong text.
2. **Live's boxes are partly unstyled today** by QUIC.cloud UCSS; live unoptimised and staging look the same.
3. **27 products count more Locations** than live: boxes Lasso's own index never recorded.
4. **Two internal 404s**, on live too: a "Check Price On UA Website" button on best-high-top-volleyball-shoes
   (`…-available` for `…-available-2`) and `/recommends/adidas-dame-8-all-volleyball/` (E13). Content work.
5. **The 9 ASIN-made addresses** go to their tagged Amazon page; live sends them to its home page.
6. **"Update Amazon pricing daily"** is on (staging, at the user's word; live off).
7. 68 descriptions keep their text and markup without Lasso's inline colour styles (Lasso drops them when it prints);
   `&` stored as `&amp;` in 7 badges; badge 9802 is a broken fragment in Lasso's data and in no box.
8. 9 Amazon links that live prints in Lasso's August `/dp/<asin>?tag=` form; same product and tag. `noreferrer`
   dropped on 9 links.
9. The Amazon price field on the product page stays empty until fresh API data (E6, the user: "Keep it empty").
10. Scan post types: Lasso lists post and page; Affibloom always scans them and stores none.
11. Live's Opportunities tile counts 3 more products (`amzn.to` links: Nike React Hyperset, UA Curry Flow 10, Nike Zoom
    HyperAce 2) that live's own Opportunities screen does not list; Affibloom keeps Amazon out (F22 R71).
12. Out of stock: live 89 (Lasso's stale data), staging 106 (Amazon's data of 2026-12-01).
13. Staging sends its page views to the site's GA4 property (G-K7T3M99G7Q is in the header code it copied).

## E. Confirmation

1. Live was never modified: its public pages were requested (HTTPS GET, LiteSpeed's `before_optm` view) and, at the
   user's word on 2026-12-01, its Lasso screens and a draft's preview were read; nothing was saved or sent there (one
   Dashboard filter click, which only lists).
2. Every fix was made on staging (and in the plugins' code, released as Affibloom 1.0.10 and the migrator 1.0.8).
3. Every fix listed as fixed was reverified on staging after it was made.
4. The remaining differences and the unverified items are listed above.
