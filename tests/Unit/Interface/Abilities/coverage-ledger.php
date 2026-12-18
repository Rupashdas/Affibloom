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
		'rest:POST /amazon/validate'                      => 'affibloom/validate-amazon-credentials',
		'rest:POST /products/(?P<id>\d+)/amazon/refresh'  => 'affibloom/refresh-product-amazon',
		'rest:POST /amazon/bulk-sync'                     => 'affibloom/start-amazon-bulk-sync',
		'rest:POST /notices/sitestripe/dismiss'           => 'affibloom/dismiss-notice',
		'rest:GET /amazon/search'                         => 'affibloom/search-amazon',
		'rest:POST /amazon/bulk-sync/dismiss'             => 'affibloom/dismiss-notice',
		'rest:POST /settings/link-defaults/apply'         => 'affibloom/apply-link-default-to-all',
		'rest:POST /settings/tabs/(?P<tab>[a-z_]+)'       => 'affibloom/update-settings',
		'rest:POST /settings/display'                     => 'affibloom/update-display-settings',
		'rest:POST /settings/display/reset'               => 'affibloom/reset-display-settings',
		'rest:POST /settings/tracking-id'                 => 'affibloom/set-default-tracking-id',
		'rest:POST /opportunities/locations/(?P<row>\d+)/dismiss' => 'affibloom/set-opportunity-dismissed',
		'rest:DELETE /opportunities/locations/(?P<row>\d+)/dismiss' => 'affibloom/set-opportunity-dismissed',
		'rest:POST /opportunities/locations/(?P<row>\d+)/assignment' => 'affibloom/assign-opportunity-product',
		'rest:PUT /opportunities/locations/(?P<row>\d+)/assignment' => 'affibloom/assign-opportunity-product',
		'rest:PATCH /opportunities/locations/(?P<row>\d+)/assignment' => 'affibloom/assign-opportunity-product',
		'rest:DELETE /opportunities/locations/(?P<row>\d+)/assignment' => 'affibloom/assign-opportunity-product',
		'rest:POST /opportunities/intros/(?P<box>[a-z]+)' => 'affibloom/dismiss-notice',
		'rest:POST /amazon-import/dismiss'                => 'affibloom/dismiss-notice',
		'rest:POST /tables/(?P<id>\d+)/clone'             => 'affibloom/clone-table',
		'rest:PUT /tables/(?P<id>\d+)/order'              => 'affibloom/reorder-table',
		'rest:POST /tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields/(?P<field>\d+)/move' => 'affibloom/move-table-field',
		'rest:POST /tables/(?P<id>\d+)/groups'            => 'affibloom/add-table-row',
		'rest:DELETE /tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)' => 'affibloom/remove-table-row',
		'rest:POST /tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields' => 'affibloom/add-table-row-field',
		'rest:DELETE /tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields/(?P<field>\d+)' => 'affibloom/remove-table-row-field',
		'rest:PUT /tables/(?P<id>\d+)/values/(?P<product>\d+)/(?P<field>\d+)' => 'affibloom/set-table-cell',
		'rest:POST /tables/(?P<id>\d+)/products'          => 'affibloom/add-table-products',
		'rest:PATCH /tables/(?P<id>\d+)/products/(?P<product>\d+)' => 'affibloom/set-table-product-badge',
		'rest:DELETE /tables/(?P<id>\d+)/products/(?P<product>\d+)' => 'affibloom/remove-table-product',
		'rest:PATCH /tables/(?P<id>\d+)'                  => 'affibloom/update-table',
		'rest:DELETE /tables/(?P<id>\d+)'                 => 'affibloom/delete-table',
		'rest:POST /tables'                               => 'affibloom/create-table',
		'rest:POST /dashboard/views'                      => 'affibloom/save-view',
		'rest:DELETE /dashboard/views/(?P<id>[A-Za-z0-9_-]{1,64})' => 'affibloom/delete-view',
		'rest:POST /setup/done'                           => 'affibloom/dismiss-notice',
		'rest:POST /tour/done'                            => 'affibloom/dismiss-notice',
		'rest:POST /icons'                                => 'affibloom/add-icon',
		'rest:DELETE /icons/(?P<class>[a-z0-9_-]+)'       => 'affibloom/remove-icon',
		'rest:POST /fields/(?P<id>\d+)'                   => 'affibloom/update-field',
		'rest:PUT /fields/(?P<id>\d+)'                    => 'affibloom/update-field',
		'rest:PATCH /fields/(?P<id>\d+)'                  => 'affibloom/update-field',
		'rest:DELETE /fields/(?P<id>\d+)'                 => 'affibloom/delete-field',
		'rest:POST /fields'                               => 'affibloom/create-field',
		'rest:POST /groups'                               => 'affibloom/create-group',
		'rest:POST /groups/(?P<id>\d+)'                   => 'affibloom/update-group',
		'rest:PUT /groups/(?P<id>\d+)'                    => 'affibloom/update-group',
		'rest:PATCH /groups/(?P<id>\d+)'                  => 'affibloom/update-group',
		'rest:DELETE /groups/(?P<id>\d+)'                 => 'affibloom/delete-group',
		'rest:POST /groups/(?P<id>\d+)/products'          => 'affibloom/add-group-products',
		'rest:DELETE /groups/(?P<id>\d+)/products'        => 'affibloom/remove-group-products',
		'rest:POST /groups/(?P<id>\d+)/order'             => 'affibloom/set-group-products',
		'rest:PUT /groups/(?P<id>\d+)/order'              => 'affibloom/set-group-products',
		'rest:PATCH /groups/(?P<id>\d+)/order'            => 'affibloom/set-group-products',
		'rest:POST /products/groups'                      => 'affibloom/add-products-to-groups',
		'rest:POST /link-index/rebuild'                   => 'affibloom/rebuild-link-index',
		'rest:POST /jobs/run-due'                         => 'affibloom/run-due-jobs',

		// Design 6.3: WP-CLI. A command with subcommands is one key; the others cover the rest of it.
		// `check-links --all` → run-background-task (link_check_pass).
		'cli:wp affibloom check-links'                    => 'affibloom/check-product-link',
		// `links status` → get-link-index-status; `links detect` → detect-affiliate-network.
		'cli:wp affibloom links'                          => 'affibloom/rebuild-link-index',
		'cli:wp affibloom amazon get'                     => 'affibloom/lookup-amazon-item',
		'cli:wp affibloom upgrade'                        => 'affibloom/run-upgrade',

		// Design 6.4: cron.
		// Daily: the link check pass (run-background-task) and the click-retention and log cleanups (run-cleanup-task).
		'cron:affibloom_daily'                            => 'affibloom/run-background-task',
		'cron:affibloom_link_check_batch'                 => 'affibloom/run-background-task',
		'cron:affibloom_link_check_product'               => 'affibloom/check-product-link',
		'cron:affibloom_amazon_refresh'                   => 'affibloom/run-background-task',
		'cron:affibloom_amazon_refresh_pass'              => 'affibloom/run-background-task',
		'cron:affibloom_amazon_bulk_sync'                 => 'affibloom/start-amazon-bulk-sync',
		'cron:affibloom_amazon_import'                    => 'affibloom/run-background-task',
		'cron:affibloom_genius_cleanup'                   => 'affibloom/run-background-task',
		'cron:affibloom_link_index_start'                 => 'affibloom/rebuild-link-index',
		'cron:affibloom_link_index_batch'                 => 'affibloom/rebuild-link-index',
		'cron:affibloom_link_index_daily'                 => 'affibloom/run-background-task',
		'cron:affibloom_auto_detect'                      => 'affibloom/create-products-from-detected-links',
		'cron:affibloom_auto_detect_daily'                => 'affibloom/create-products-from-detected-links',

		// Design 6.5: Extension API.
		'ext:Api::save_settings'                          => 'affibloom/update-settings',
		'ext:Api::save_display'                           => 'affibloom/update-display-settings',
		'ext:Api::create_field'                           => 'affibloom/create-field',
		'ext:Api::rename_field'                           => 'affibloom/update-field',
		'ext:Api::create_group'                           => 'affibloom/create-group',
		'ext:Api::update_group'                           => 'affibloom/update-group',
		'ext:Api::set_group_members'                      => 'affibloom/set-group-products',
		'ext:Api::amazon_product'                         => 'affibloom/lookup-amazon-item',
		'ext:Api::import_amazon_product'                  => 'affibloom/import-amazon-data',
		'ext:Api::save_view'                              => 'affibloom/save-view',
		'ext:Api::finish_tour'                            => 'affibloom/dismiss-notice',
		'ext:Api::dismiss_bulk_sync'                      => 'affibloom/dismiss-notice',
		// Phase 3g adds the SiteStripe notice state to get-system-status: this key then moves into its covers, not dismiss-notice's.
		'ext:Api::sitestripe_notice_dismissed'            => 'affibloom/dismiss-notice',
		'ext:Api::dismiss_sitestripe_notice'              => 'affibloom/dismiss-notice',
		'ext:Api::import_product'                         => 'affibloom/import-product',
		'ext:Api::set_product_domain'                     => 'affibloom/migrate-product-meta',
		'ext:Api::retire_product'                         => 'affibloom/migrate-product-meta',
		'ext:Api::date_product'                           => 'affibloom/migrate-product-meta',
		'ext:Api::set_product_address'                    => 'affibloom/migrate-product-meta',
		'ext:Api::import_clicks'                          => 'affibloom/import-clicks',
		'ext:Api::import_link_issue'                      => 'affibloom/import-link-issue',
		'ext:Api::put_table'                              => 'affibloom/put-table',
		'ext:Api::dismiss_opportunity'                    => 'affibloom/set-opportunity-dismissed',
		'ext:Api::ai_text'                                => 'affibloom/manage-ai-text',
		'ext:Api::store_ai_text'                          => 'affibloom/manage-ai-text',
		'ext:Api::set_original_link'                      => 'affibloom/set-original-link',
		'ext:Api::tie_link'                               => 'affibloom/assign-opportunity-product',
		'ext:Api::untie_link'                             => 'affibloom/assign-opportunity-product',
	),
);
