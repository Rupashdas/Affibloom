# Production cutover runbook (Task 41)

For the person moving volleyballvault.com from Lasso to Affibloom by hand (the user, 2026-11-24; deviation 166). Every
step was run twice on staging ([`staging-log.md`](staging-log.md)) and once on a copy of the live site
([`rehearsal-log.md`](rehearsal-log.md)); the figures to expect are staging's. Everything happens in wp-admin; no SSH
or WP-CLI is needed. Write each step's time and result in the table at the end. Two people: one runs the steps, one
watches the site.

**Stop and go back** ([Rollback](#rollback)) when a check in steps 6-7 fails and cannot be fixed within 30 minutes.

## What you need

- **The releases:** Affibloom **1.0.12** (`D:\wpplugins\affibloom-1.0.12.zip`, also
  `wp-content/plugins/affibloom/.local/affibloom-1.0.12.zip`) and the migrator **1.0.10**
  (`D:\wpplugins\affibloom-lasso-migrator-1.0.10.zip`, also in `.local/`; it needs Affibloom 1.0.12). They carry the
  second full staging run's fixes ([`full-audit-2026-12-02.md`](full-audit-2026-12-02.md), deviation 175): a link index
  whose background batch was lost picks up again on the next admin page load (1.0.11); Run migration and Convert try a
  dropped step again by themselves (migrator 1.0.9); Lasso's dismissed SiteStripe notice and bulk sync banner stay
  dismissed (1.0.12, migrator 1.0.10). 1.0.10 and the
  migrator 1.0.8 match Link Opportunities to the domain a redirect link ends at, copied from Lasso, and stop calling an
  Amazon item the API will not give (ItemNotAccessible) a broken link (deviation 174). 1.0.9 lets the hourly Amazon
  refresh run on the host's MariaDB, where it found nothing to do before. Affibloom 1.0.8 adds the product page's
  Lasso proportions (the preview in the wider column) and a cloaked redirect that keeps its destination's query as
  written (deviation 173); the migrator 1.0.6 brings Lasso's cloaking switch at import (audit D6), and 1.0.7 says
  "press Convert again" in words when the server answers a step with an error page. 1.0.6 and 1.0.2 carry the migration audit's
  fixes ([`migration-audit-2026-11-30.md`](migration-audit-2026-11-30.md), deviation 171): every one of Lasso's links
  (the 9 with no link are made from their ASIN), Lasso's 30-day clicks, comparison tables counted in Locations, and
  Lasso's order kept. Affibloom 1.0.7 and the migrator 1.0.3-1.0.5 carry the second staging run's (deviation 172): the
  9 ASIN-made products tagged `vbvault-20` and with Lasso's switches (off); no old address a product got moments before
  (238 products had answered at an address Lasso never had); the setup wizard stays shut after the migrator is
  deactivated; LiteSpeed no longer caches a cloaked link's redirect. The migrator needs Affibloom 1.0.7. Before them, 1.0.5 and 1.0.1 carried the two fixes of the staging migration of 2026-11-30 ([`staging-migration-2026-11-30.md`](staging-migration-2026-11-30.md)):
  the migrator takes over a product Auto-Detect made from a record's link before the migration (issue A: without it,
  8 extra products took Lasso's addresses and two Mizuno addresses were swapped), and the CPU check stops logging
  open_basedir warnings (B). Do not use an older migrator. The boxes are
  2026-11-26's, rehearsed on a copy of the live site that day ([`rehearsal-log.md`](rehearsal-log.md), third run); 1.0.2
  adds the editor fixes of 2026-11-27 and 2026-11-28 (the block named Affibloom, the Quick Detail's layout, its live title and image,
  + Add where WordPress isolates the editor's page, deviation 169, and the read-only fields' look). They
  carry staging's two fixes (S1 the link index on this host, S2 the posts' "Updated on" dates) and the dead settings
  removed on 2026-11-25 (deviations 167, 168). Do not use an older zip: staging's rc.1 builds lack the last of these.
- **A low-traffic window** of about two hours (the analytics' quietest hours).
- **Nothing from staging:** staging's snippet "Staging only: no mail, no Lasso cloud" must not be copied to the live
  site, and "Discourage search engines" stays off there.

## The day before

1. **Freeze product edits in Lasso** and tell the editors: no product, group or table changes until step 8.
2. **Backup:** a full production backup from the cutover day, and a restore of it tested by the host. Note its name.
3. **Fresh baselines** (Claude, on your word; about 35 minutes, nothing on the live site): put that day's backup on
   the Local site `volleyballvault-testing` (All-in-One WP Migration → Import), start the site in Local, and tell
   Claude. Claude keeps the copy's safety lines in `wp-config.php`, switches Mediavine and LiteSpeed off there, and
   captures what Lasso shows on the copy:
   - the inventory (`tools/inventory.php`): records, boxes, tied links, `.lasso-*` CSS rules;
   - every box's values (`tools/baselines.config.ts` → `boxes.json`);
   - every article link and cloaked address's redirect (the parity suite, `PARITY_CAPTURE=links`).
   They stay in `.local/` (the committed fixtures are Local's) and are what step 6 compares with. Lasso refreshes its
   Amazon data daily, so they are taken as close to the cutover as possible.

## On the day

### 1. Check before you start

- Plugins: Lasso 370, LiteSpeed Cache and Mediavine active; no Affibloom.
- The backup of "The day before" is there.

### 2. Install beside Lasso

1. Plugins → Add Plugin → Upload Plugin: the Affibloom zip → Install Now → **Activate**. Then the migrator's zip →
   Install Now → **Activate**.
2. Go straight to **Affibloom → Migrate from Lasso** (`wp-admin/admin.php?page=affibloom-lasso-migrator`). The setup
   wizard does not open (the migrator declines it, and from 1.0.7 that holds after the migrator is deactivated too); if
   it ever shows, **leave it** without finishing: its steps would overwrite the settings the migration brings.
3. Activation starts the link index in the background at once (Settings → General → Link Index shows "N completed of
   ~200"). Let it run; it is rebuilt in step 4.
4. Open three guides signed out (a private window): `best-colorful-volleyball-shoes`,
   `best-volleyball-training-equipment`, `best-basketball-shoes-for-volleyball`. **Expect:** Lasso's boxes (17, 13, 11),
   nothing changed to the eye. (Invisible and expected: a body class `affibloom-v1.0.12`, a second Font Awesome
   line, `noreferrer` dropped from links opening in a new tab.)

### 3. Migrate

1. The migration page opens with a **dry run** (it can take a minute on this host). **Expect** about: 268 records,
   256 to create (with the 9 that have no link: "made from the ASIN … in its slug"), 0 skipped, 1 to retire, 3 to trash; settings 13 to import, display 11, fields 1, groups 2,
   tables 3, Amazon 226. The Content card: about 253 boxes in about 174 places, 0 blocked. Compare the records with the
   inventory of "The day before" step 3: a product added since shows as one more. Products Auto-Detect made from the
   posts' links since activation show as **To update** (staging 2026-11-30: 8, with "made by Affibloom from the same link
   before the migration" in the report CSV): the migration takes them over; that is expected.
2. Tick **I have a backup of this site's database** → **Run migration**. It runs family by family ("Display done: 2 of
   14" …) and reloads at the end (about a minute).
3. **Expect after the reload:** Products "Already migrated" 268 (264 published, as Lasso's Dashboard counts them), "To
   create" and "To update" 0, Skipped 0; every family "To import" 0, Clicks (last 30 days) about 155 figures;
   no error line in any card. A notice "N product links look broken" may appear: the first link checks ran.
4. **Not today:** the `/recommends/adidas-dame-8-all-volleyball/` redirect (E13) waits for the client's approval.

### 4. Link index

1. Settings → General with `&support=1` added to the address
   (`wp-admin/admin.php?page=affibloom-settings&tab=general&support=1`): the **Rebuild Database** button shows only
   there. **Link Index**: if it still says "We're indexing your links in the background", wait until it
   shows the finished figures (a rebuild started now answers "A rebuild is already running."). If it stays at
   "0 completed" for a few minutes, reload the page: the load queues a batch that was lost (staging, 2026-12-02: the
   first batch's request died while the migration's link checks ran; one reload, then 200 of 200 in 20 seconds).
2. Then **Rebuild Database** → Confirm. The run that started at activation found no products yet; this one ties the links to
   them. **Expect** after a few minutes: about 200 completed of 200; on the Dashboard the Locations column filled
   (staging: 693 tied links in 49 posts, to 176 products).
3. There is no "check links now" button: the link check ran on each product the migration saved, and runs every day at
   03:00. Broken links (staging: 3) are content work for later, not a stop.

### 5. Convert, then switch

1. Plugins → **deactivate Lasso** first (Lasso active would write its stamps back while the content changes).
2. Affibloom → Migrate from Lasso → **Content** card. Tick **I have a database backup from today** → **Convert**.
   It goes one place per request: "Converted N of 181 places" (staging: 4 minutes the first time, 12 the second with
   the server busy). If it stops ("The conversion stopped. Press Convert again…"; staging's third run: twice at 171 of 181,
   the server busy), press Convert again: it continues where it stopped. From the migrator 1.0.9 the page first tries
   again by itself ("The server did not answer. Trying again in N seconds…", after 5, 15 and 30 seconds); staging,
   2026-12-02: 181 places in about 8 minutes.
3. **Expect:** every figure on the card 0, "181 converted places" with a Revert button each, and the **Check** card
   "Nothing left: Nothing of Lasso is left in your content."
4. Plugins → **deactivate Affibloom Lasso Migrator** (keep it installed: it is the way back).
5. LiteSpeed Cache → Toolbox → **Purge All**, then **WPX dashboard → WPX XDN → volleyballvault.com → Empty Cache**
   (the cutover of 2026-12-02: after LiteSpeed's purge alone, WPX's CDN still served 32 pages with Lasso's boxes to
   some requests; after Empty Cache, 0). The CDN (QUIC.cloud) too if it is used. The live site serves its pages
   with QUIC.cloud's UCSS only (seen 2026-11-30), which keeps few of the box's rules: the purge makes it build UCSS again
   for each page. Look at three guides' boxes once their UCSS is back (the page's last line says "UCSS loaded"); if a
   box looks unstyled, add `affibloom-` to LiteSpeed → Page Optimization → Tuning CSS → UCSS Selector Allowlist and
   purge again.
6. Not needed: a LiteSpeed JS-delay exclusion (Affibloom's click script bypasses it itself, Task 37D). The two broken
   button icons in Additional CSS (Full review, YouTube; deviation 71a) are broken on the live site today too and no box
   uses them: fix them later if wanted.

### 6. Check

1. **Claude, on your word** (read only: no click is counted, GA and Mediavine are blocked): the parity suite against
   the live site, `PARITY_MODE=finished`, boxes and links, with "The day before" baselines. **Expect:** 250 boxes and
   every link as Lasso showed them, and no request to Lasso's servers; a retired product's address
   (`/mizuno-neo-jump-unisex-volleyball-shoe-for-sale/`) now goes to its Amazon product (deviation 165).
2. Open two converted guides in the editor (Posts → Edit): no "This block contains unexpected or invalid content".
3. Five high-traffic guides on a phone, signed out: boxes, buttons and images as before; "Updated on" dates unchanged.
4. A cloaked address answers: e.g. open `https://volleyballvault.com/mizuno-neo-jump-unisex-volleyball-shoe-for-sale/`
   → it lands on Amazon with `tag=vbvault-20`.

### 7. Clicks and events

1. Click a box's button on a guide (it opens Amazon).
2. Affibloom → Dashboard: **Clicks (30 days)** goes up by one (counting starts at zero today, decision E1).
3. GA: the event is `affibloom_primary_click` (decision C6); if the client has GA4 DebugView, it shows there. No event
   named "Lasso …" is sent. The site's tags stay as they were (its own `G-K7T3M99G7Q`, and Lasso's GA setting
   `371244810`, now Affibloom's). Staging, 2026-12-02: GA4 Realtime received `affibloom_primary_click` on
   `G-K7T3M99G7Q`; `371244810` is no measurement ID and receives nothing (audit D20).

### 8. Tell the editors

They can edit again, now in Affibloom; send them the admin guide (`docs/admin-guide.md`). Amazon products are not
checked or refreshed until the client enters Creators API credentials (Settings → Amazon; the live Lasso has none).
Then, in the same tab, turn on **Update Amazon pricing daily** and Save: it comes from Lasso switched off, and while it
is off nothing asks Amazon, so the migrated prices stay hidden (decision E6 shows only Amazon data younger than 24
hours). Its first run is an hour after it is switched on, then hourly, the products with Locations only (about one a
second). A price then shows on the product page; in a box only where Show Price is on (off in the settings and on every
product, as in Lasso). A migrated product is due once Lasso's own data for it is 24 hours old, so every used product
has its price within about a day. Staging, 2026-11-30: credentials validated and prices still hidden until this switch
was on, and with it on until Affibloom 1.0.9 (the refresh found nothing due on MariaDB); with 1.0.9, the first run
refreshed 30 products.

## Rollback

In this order (staging, 2026-11-24: the 181 places went back in about 5 minutes; [`rollback.md`](rollback.md)):

1. Plugins → **activate Affibloom Lasso Migrator**.
2. Affibloom → Migrate from Lasso → Content → **Revert All** → OK. Places go back one per request; if it stops, press
   it again. A place someone edited after the conversion stays and is named: put it back by hand.
3. Plugins → deactivate the migrator, then Affibloom; **activate Lasso**.
4. LiteSpeed → Purge All (and the CDN).
5. Open the three guides of step 2: Lasso's boxes and links are back.

Lasso's own data was never changed, so Lasso works as before. Affibloom's products stay in the database for the next
attempt. Only if the content itself is wrong: restore the backup of "The day before".

## Log

| Step | Time | Result |
|---|---|---|
| The day before: freeze, backup, baselines | 2026-12-02, before 07:00 | WPX personal full backup 2 Dec 2026 5:58 (1.43 GB, kept 24 hours); live's 148 pages snapshotted: equal to the morning's |
| 1. Check | 2026-12-02 | Lasso 370, LiteSpeed Cache, Mediavine active; no Affibloom |
| 2. Install | ~07:00 | Affibloom 1.0.12 and the migrator 1.0.10 active beside Lasso; all 148 pages: body class and `noreferrer` only, 250 Lasso boxes |
| 3. Migrate | ~07:00 | Dry run as staging's (268 records: 264 to create, 1 to retire, 3 to trash); run: 268 migrated, 0 skipped, every family 0 to import, 0 error lines; the SiteStripe notice and users 2 and 12's banner "dismissed in both" |
| 4. Link index | 07:02-07:05 | Finished by itself (2,790 links); Rebuild Database: 2,790 at 07:05 |
| 5. Convert, switch | 07:06-07:15 | Lasso deactivated; Convert 181 of 181 in ~6 minutes, one dropped request taken by the automatic retry at 156; Check "Nothing left"; migrator deactivated; LiteSpeed Purge All; WPX XDN Empty Cache |
| 6. Check | to 07:40 | 148 pages: 0 Lasso boxes, 250 Affibloom boxes, 3,596 links, every difference from Lasso the one staging showed; 273 cloaked addresses equal to staging's; editor: 253 Affibloom blocks, 0 invalid, 0 Lasso left; Dashboard 264 products, 1 broken, 89 out of stock, 9 opportunities; three guides "UCSS in queue" (full CSS) |
| 7. Clicks and events | ~07:25 | One reader click: beacon sent, Clicks (30 days) 2,310 → 2,311; GA `page_view` and `affibloom_primary_click` to `G-K7T3M99G7Q`, 204 |
| 8. Editors told | | |

After the cutover: start [`monitoring.md`](monitoring.md) (Task 42).
