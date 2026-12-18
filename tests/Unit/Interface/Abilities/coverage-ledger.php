<?php
/**
 * Phase A coverage ledger (CoverageManifestTest): each entry point no ability covers yet is either excluded, with the
 * reason from design section 5.10, or pending, with the ability from design section 6 that will cover it. When an
 * ability is built, its entry points move from `pending` into its `covers`; when `pending` is empty, every operation
 * Affibloom has is an ability.
 *
 * Keys: `rest:<METHOD> <route as in docs/reviews/entry-points.md>`, `cli:wp affibloom <command>`, `cron:<hook>`,
 * `ext:Api::<method>`.
 *
 * @return array{excluded: array<string, string>, pending: array<string, string>}
 */

return array(
	'excluded' => array(
		// Design 5.10.
		'rest:POST /clicks'   => 'The reader click beacon: an agent calling it would fake reader clicks. Click data is read with get-click-report.',
		'ext:Api::add_page'   => 'A PHP integration point for helper plugins (their own admin pages), not an operation.',
		'ext:Api::capability' => 'A PHP integration point for helper plugins (the capability their pages need), not an operation.',
	),
	'pending'  => array(
		// Design 6.1: REST.
		'rest:POST /notices/sitestripe/dismiss'           => 'affibloom/dismiss-notice',
		'rest:POST /amazon/bulk-sync/dismiss'             => 'affibloom/dismiss-notice',
		'rest:POST /opportunities/intros/(?P<box>[a-z]+)' => 'affibloom/dismiss-notice',
		'rest:POST /amazon-import/dismiss'                => 'affibloom/dismiss-notice',
		'rest:POST /setup/done'                           => 'affibloom/dismiss-notice',
		'rest:POST /tour/done'                            => 'affibloom/dismiss-notice',

		// Design 6.3: WP-CLI. A command with subcommands is one key; the others cover the rest of it.
		// `check-links` is one key, covered by check-product-link (AG42, `--product`) and run-background-task (AG50, `--all` is its link_check_pass).
		// `links` is one key, covered by rebuild-link-index (AG49); `links status` → get-link-index-status; `links detect` → detect-affiliate-network.
		// `upgrade` is covered by run-upgrade (AG51). The DB Status screen, `screen:db-status`, is repair-database's covers (CoverageManifestTest adds the screens to its inventory).

		// Design 6.4: cron. All covered (AG50): run-background-task covers the seven hooks it runs a pass of, and `affibloom_daily` also
		// carries the click_retention and log_prune clean-ups (run-cleanup-task covers it too; a covers key must be a key of the
		// inventory, so the plan's `cron:affibloom_daily#click_retention` and `#log_prune` notes are this comment).

		// Design 6.5: Extension API.
		'ext:Api::import_amazon_product'                  => 'affibloom/import-amazon-data',
		'ext:Api::finish_tour'                            => 'affibloom/dismiss-notice',
		'ext:Api::dismiss_bulk_sync'                      => 'affibloom/dismiss-notice',
		// `sitestripe_notice_dismissed` (the state) is get-system-status's since AG50; dismiss_sitestripe_notice is dismiss-notice's.
		'ext:Api::dismiss_sitestripe_notice'              => 'affibloom/dismiss-notice',
		'ext:Api::import_product'                         => 'affibloom/import-product',
		'ext:Api::set_product_domain'                     => 'affibloom/migrate-product-meta',
		'ext:Api::retire_product'                         => 'affibloom/migrate-product-meta',
		'ext:Api::date_product'                           => 'affibloom/migrate-product-meta',
		'ext:Api::set_product_address'                    => 'affibloom/migrate-product-meta',
		'ext:Api::import_clicks'                          => 'affibloom/import-clicks',
		'ext:Api::import_link_issue'                      => 'affibloom/import-link-issue',
		'ext:Api::put_table'                              => 'affibloom/put-table',
		'ext:Api::ai_text'                                => 'affibloom/manage-ai-text',
		'ext:Api::store_ai_text'                          => 'affibloom/manage-ai-text',
		'ext:Api::set_original_link'                      => 'affibloom/set-original-link',
	),
);
