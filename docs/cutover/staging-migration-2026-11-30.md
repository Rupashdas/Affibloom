# Staging migration with the release builds (2026-11-30)

The user's request (2026-11-30): migrate staging from Lasso to Affibloom with the latest builds, test it, compare it with
the live site and report whether staging is ready for production. **Production was not changed:** only read (public
pages over HTTPS, and the read-only WordPress connector's plugin list). No cloaked address was requested on the live
site, so Lasso's click data there is untouched.

Staging: a fresh copy of the live site made by the user the same day. Everything ran in wp-admin in Brave, following
[`production-runbook.md`](production-runbook.md). Builds: **Affibloom 1.0.4** (`D:\wpplugins\affibloom-1.0.4.zip`,
md5 `fb782b91…`, the same as `.local/affibloom-1.0.4.zip`) and **Affibloom Lasso Migrator 1.0.0**
(`D:\wpplugins\affibloom-lasso-migrator-1.0.0.zip`, md5 `3744d47d…`, repo head `add8193`).

## Verdict

**Second run (afternoon, Affibloom 1.0.5 and the migrator 1.0.1 on a new fresh copy of live): ready for production,
on the user's approval.** Every check passed; what still differs from live is the accepted list in
[Second run](#second-run-affibloom-105-and-the-migrator-101). Watch D (LiteSpeed UCSS) after the live purge, as the
runbook now says.

First run (morning, 1.0.4 and 1.0.0): not ready. One issue (A below) changed cloaked addresses and duplicated products,
and it would have happened on production in the same way, because it comes from the runbook's order of steps.

## Second run: Affibloom 1.0.5 and the migrator 1.0.1

A new fresh copy of live (the user, afternoon of 2026-11-30); the same steps in wp-admin in Brave; the zips
`affibloom-1.0.5.zip` (md5 `9e7caecf…`) and `affibloom-lasso-migrator-1.0.1.zip` (md5 `1240f7c1…`, `68e2204`).

| Step | Result |
|---|---|
| Baseline | Staging equal to live on all 148 pages (250 Lasso boxes, 3,596 links) but `noindex` |
| Safety | "Discourage search engines" on; snippet #19 "Staging only: no mail, no Lasso cloud" added and active |
| Beside Lasso | 250 Lasso boxes and every `href` unchanged; the body class and `noreferrer` on 8 links, as expected |
| The race | Before the migration, Auto-Detect had made **8 products** again from the posts' Impact and Rogue links |
| Dry run | 268 records: **247 to create, 8 to update** (the 8 taken over), 9 skipped, 1 to retire, 3 to trash |
| Migrate | No error; 259 already migrated, every family 0 to import; cloaked addresses 13 left (9 records with no link, 3 in Lasso's trash, the prefix note), **none "differs"** |
| Products | **255 published, each tied to its own Lasso record, no duplicate** (morning: 263). Record 14801's product is #15161, one Auto-Detect made |
| Link index | Rebuilt with `&support=1` (2,790 links) |
| Convert | Lasso off; 181 places, 253 boxes, 180 posts' stamps, **4 links tied** (morning 19), 690 buttons, 32 CSS rules, 0 blocked; Check "Nothing of Lasso is left" |
| Switch | Migrator off (installed), LiteSpeed Purge All. The host answered 503 for a few minutes after the purge, then normally |

**Checks against live:**
- **Boxes 250/250**, same order, every field equal but the 5 curly-quote titles (accepted, `docs/parity.md`).
- **Links 3,596 on both**; `href` differs only for 2 products' Amazon long form (same ASIN and tag) and 1 doubled
  `tag` now single (F4). **The Mizuno guides' links now equal live's** (morning: 6 printed as `-2`/`-3` addresses).
  `rel`: `noreferrer` on 9 links and the home page's GenerateBlocks button (expected).
- Text, headings, images, titles, descriptions, H1, schema: equal; **modified dates: 0 changed**.
- **Cloaked addresses:** 241 of 254 exactly as Lasso's target, including both Wave Stealth Neo 2 addresses
  (`…-shoe/` → `jR4ZQP`, `…-shoe-2/` → `3k03Oy`), Rogue and Cyclone; the other 13 are Amazon's long form or
  `amzn.to`, all the same ASIN and `tag=vbvault-20` (E). The 9 records with no link: 404 (no article links to them).
- Same-site links: 138 distinct paths, all answer but the 2 that are 404 on live too.
- Editor: guides 4375, 4583, 3488: **0 invalid blocks**, no Lasso block.
- Clicks: the beacon answered 204, GA got `affibloom_primary_click`; Dashboard Clicks (30 days) 1.
- **PHP log: no new entry at all** (morning: 4 open_basedir warnings).
- Dashboard: 255 products, 1 broken link (Adidas Dame 7, broken since Sep 8 in Lasso), 89 out of stock (Lasso's).

**Staging as left:** Affibloom 1.0.5 active alone with the migrated data and converted content; the migrator 1.0.1
and Lasso 370 installed and inactive; snippet #19 active; LiteSpeed and Mediavine active.

**Still differs from live, accepted or not caused by the migration:** curly quotes in 5 titles; Amazon's long URL
form for 12 cloaked addresses and 2 products' box links (same ASIN and tag); `noreferrer`; the 9 no-link addresses
answer 404 instead of the home page; the two broken content links (`/under-armour-official-store-free-shipping-available/`,
`/recommends/…`, E13), broken on live today too. **Risk to watch:** D, the boxes once LiteSpeed's UCSS is rebuilt
on live after the purge (runbook step 5.5).

## What was done on staging

| Step | Result |
|---|---|
| Baseline | 148 published posts and pages read on live and on staging (server HTML, no JavaScript): **identical** (250 Lasso boxes, 3,596 links in articles); only staging's `noindex` differs |
| Safety | "Discourage search engines" was already on. Code Snippets #19 **"Staging only: no mail, no Lasso cloud (migration 2026-11-30)"** added and active (blocks `wp_mail` and requests to Lasso and Sentry hosts). Never copy it to live |
| Install beside Lasso | Both zips installed and activated. All 250 Lasso boxes and every link `href` unchanged; invisible: body class `affibloom-v1.0.4`, `noreferrer` dropped from 8 links that open in a new tab (F21 D13, expected) |
| Dry run | 268 records: 255 to create, 9 skipped (no link), 1 to retire, 3 to trash; settings 10, display 11, fields 1, groups 2, tables 3, Amazon 227; content 181 places, 253 boxes |
| Migrate | ~45 s, no error. Then 259 products "already migrated", 9 skipped, every family 0 to import. Left by design: 18 cloaked addresses, 7 link alerts, 3 Amazon rows, 1 view, 8 opportunities, 237 original links (each with its reason in the report CSV) |
| Link index | Rebuilt (2,790 links). The **Rebuild Database** button only shows with `&support=1` on Settings → General (runbook gap, C) |
| Convert | Lasso deactivated first. ~3.5 min: 181 places, 253 boxes, 180 posts' stamps, 19 links tied, 690 buttons, 32 CSS rules, 0 blocked. Check: **"Nothing of Lasso is left in your content."** |
| Switch | Migrator deactivated (kept installed for the way back), LiteSpeed Purge All |

**Staging as left:** Affibloom 1.0.4 active alone; migrator and Lasso installed and inactive (Lasso's data untouched);
snippet #19 active; LiteSpeed and Mediavine active, as on live.

## Checks after the conversion (staging against live)

| Check | Result |
|---|---|
| Boxes | **250 of 250**, same order on desktop and phone. All fields equal (title, badge, description, image, rating, Prime, disclosure, buttons) except 5 titles where Lasso drops curly quotes ("Men s") and Affibloom prints them ("Men’s"), already accepted (`docs/parity.md`) |
| Article links | 3,596 on both. `href` differs on 5 pages: 2 products print Amazon's long URL form (same ASIN and `tag=vbvault-20`); 1 Lasso link with a doubled `tag` now has one (F4); **6 links on 2 Mizuno guides** (issue A). `rel`: `noreferrer` dropped on 9 links (expected); the home page's GenerateBlocks button loses Lasso's `rel` (LM6A, expected) |
| Article text, headings, images, SEO | Equal on all 148 pages, apart from the quote titles. Titles, descriptions, H1, JSON-LD types: equal. **"Updated on" / modified dates: 0 changed** |
| Editor | 5 converted guides (4583, 3488, 4375, 10456 and their 8-17 boxes): **0 invalid blocks**, no Lasso block left |
| Cloaked addresses | 254 published Lasso addresses: 239 redirect exactly to Lasso's target; 12 Amazon ones to the long form of the same product and tag; 1 `amzn.to` resolved to its Amazon page; **2 swapped** (issue A); the retired Mizuno address as in the rehearsal. The 9 records with no link answer 404 (Lasso sent them to the home page); no article links to them |
| Same-site links | 140 distinct paths in articles: 131 answer 200, 6 Affibloom redirects, 1 WordPress redirect, 2 answer 404, and both are 404 on live too (`/under-armour-official-store-free-shipping-available/`, `/recommends/adidas-dame-8-all-volleyball/`, E13) |
| Clicks and GA | As a signed-out reader (GA stubbed, the trip to Amazon stopped): the beacon to `/wp-json/affibloom/v1/clicks` answered 204, GA got `affibloom_primary_click` with the `affibloom_*` parameters, Dashboard **Clicks (30 days) 0 → 1**; a headless browser's click is filtered as a bot (33B); no request to Lasso's hosts |
| Settings | As Lasso's: GA `371244810`, tracking ID `vbvault-20`, US store, nofollow and new tab on, cloaking on, disclosure text, Lab theme and colours, Auto Amazon off, Auto-Detect on |
| Plugins | Live's 23 plugins unchanged (versions equal); Affibloom and the migrator added; Lasso inactive |
| Dashboard | 263 products (259 migrated + 8 duplicates, A), 1 broken link (Adidas Dame 7, broken since Sep 8 in Lasso), 89 out of stock (Lasso's alerts), Amazon sync "needs the Amazon API" (no Creators credentials, as live) |
| PHP log | New from this run: only 4 warnings from Affibloom (B). The rest (Rank Math, LuckyWP, deprecations) came from live's log with the copy |

## Issues found

**A. Products auto-created before the migration take Lasso's addresses (Affibloom and the migrator; high, fix before
production).** "Auto-Detect Affiliate Links" is on by default (`auto_detect_links`). Activation starts the link index at
once; the index found the Impact (`mizunousa.sjv.io`) and Rogue links in posts and AutoDetectCron made **8 products**
(15154-15161) before the migration ran, named after the destination pages' titles. Those titles give the same slugs as
Lasso's records. Effects:
- the migrated products got `-2`/`-3` addresses (Rogue Seal Row Bench, Cyclone Speed 5, the two Wave Stealth Neo 2);
- **Lasso's two "Wave Stealth Neo 2" addresses are swapped**: `/mizuno-unisex-adult-wave-stealth-neo-2-volleyball-shoe/`
  goes to `3k03Oy` (Lasso: `jR4ZQP`) and `…-shoe-2/` to `jR4ZQP` (Lasso: `3k03Oy`), because both records have the
  same title;
- 6 links on `/best-mizuno-volleyball-shoes/` and `/best-womens-volleyball-shoes/` print `…-shoe-3/` and
  `…-mizuno-usa-2/` instead of Lasso's direct Impact links (they still land on the right page);
- the index ties those links to the duplicates (lowest ID first), so their Locations and clicks are split, and the
  duplicates cannot be deleted ("in use");
- the slugs family then reports "Affibloom's address differs: kept" and does not repair it.

The rehearsals ran the migration seconds after activation (WP-CLI); in wp-admin, there are minutes between the two,
long enough for the race. Possible fixes (to decide): the migrator's products family adopts an existing product with
the same link that no Lasso record owns, instead of creating a second one; and/or Affibloom makes no detected-link
products until the site is set up (wizard done or settings saved by the migration). Switching Auto-Detect off by hand
right after activation would be a race in the runbook, not a fix.

**B. A PHP warning on each CPU check on this host (Affibloom; low).** `CpuLoad::processors()` calls
`is_readable('/proc/cpuinfo')`, which logs "open_basedir restriction in effect" on hosts with `open_basedir` (staging,
and production is the same type). Behaviour is right (S1's fallback); only the log fills.

**C. Runbook: the Rebuild button is hidden (docs).** Step 4.2 should say Settings → General with `&support=1` in the
address, or the button should be shown without it.

**D. LiteSpeed UCSS (live site, risk at the cutover; not caused by Affibloom).** Live serves pages with QUIC.cloud's
UCSS only, whose rules keep just 38 of Lasso's box rules: on live today the boxes look partly unstyled (badge cut, a
large image above the title, at 375 px the title breaks mid-word, "Moment um 3"). Staging's UCSS is still "in queue"
after the purge, so it shows the full CSS and Affibloom's boxes fully styled. The runbook's Purge All on production
makes QUIC.cloud build UCSS again for every page with the new markup; what it keeps of Affibloom's rules cannot be
seen on staging. Suggest adding `affibloom-` to LiteSpeed's UCSS selector allowlist, or checking the boxes on live
once UCSS is rebuilt.

**E. Low, for the record:** the 9 Lasso records with no link answer 404 instead of the home page (nothing links to
them); 12 Amazon cloaked addresses redirect to the long URL form of the same product and tag.

## Fixed the same day (the user: "Yes, fix a and b")

- **A**, migrator `eb1343f` with Affibloom `623a3fd`: a published Lasso record whose link a product already has, one
  no record has, takes that product over with Lasso's values and dates (`Api::product_with_link()`), instead of a
  second product; the Products card counts these as **To update**. Then the slugs family's first run swaps the
  addresses into place as it does for any two products holding each other's slugs.
- **B**, Affibloom `5ca3115`: `/proc/cpuinfo` is only looked at where `open_basedir` allows it.
- **C, D** in [`production-runbook.md`](production-runbook.md): `&support=1` for Rebuild Database; the UCSS check
  and allowlist after Purge All.
- Builds: **Affibloom 1.0.5** (`a55bb7a`) and **the migrator 1.0.1** (`68e2204`, needs Affibloom 1.0.5), in
  `D:\wpplugins` and `.local/`. Checks: Affibloom lint, analyse and 1,263 unit tests; the migrator lint, analyse and
  158 unit tests. On Local both run from their folders (Affibloom 1.0.5 active; the migrator 1.0.1 inactive, as
  Local's migration was finished on 2026-11-24).
- **The race reproduced and fixed on Local** (the main site, at the user's word; its Affibloom and migrator data erased
  with their own uninstall code, the Amazon credentials kept aside and put back byte-identical, Auto Amazon off again):
  Affibloom 1.0.5 activated beside Lasso 370, the link index and Auto-Detect driven by WP-CLI (WP-Cron is off on
  Local): **41 products made before any migration**, 8 of them with a Lasso record's link, the same 8 as on staging.
  Local blocks outside requests, so they were named `sjv`, `sjv-2`…; they were given the slugs they had on staging
  (the Stealth Neo 2 one holding the other record's address). The migrator 1.0.1: dry run "246 to create, 8 to take
  over"; the run **0 errors**, 246 created, 8 taken over, 287 products (254 Lasso records' + 33 of links no record has,
  no duplicate); slugs 242 updated, 0 errors, and a second dry run 255 unchanged. Both Stealth Neo 2 addresses go to
  their own Impact links (`…-shoe/` → `jR4ZQP`, `…-shoe-2/` → `3k03Oy`), Rogue, Cyclone and every other Mizuno address
  as Lasso; of the 254 published addresses, 241 as Lasso's stored target and 13 the known Amazon long form or
  `amzn.to` (E). Found on the way: the command's products summary left the take-overs out (fixed, `68e2204`).
- Local as left: Affibloom 1.0.5, the migrator 1.0.1 and Lasso active; the new migration's products; the 471 posts
  converted earlier still name the erased products' IDs, so their boxes no longer show on Local (the user: no restore
  needed).
- Done the same afternoon: the migration again on a fresh staging copy of live with these builds (Second run, above); the first staging had the
  old builds' result (8 extra products, the swapped Mizuno addresses).

## Data kept for the comparison (not in git)

Snapshots, comparisons, the export CSVs and screenshots are in this session's scratchpad (`snaps/`, `inbox/`,
`shots/`): `live-before.json`, `staging-before.json`, `staging-installed.json`, `live-after.json`,
`staging-converted.json`, `cmp-*.json`, `redirects-staging-*.json`, `ownlinks-staging.json`,
`affibloom-products-after-migrate.csv`, `migrator-report-after-migrate.csv`.
