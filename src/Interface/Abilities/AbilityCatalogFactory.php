<?php
/**
 * Assembles the catalog of abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Interface\Abilities\Definitions\AmazonAbilities;
use Affibloom\Interface\Abilities\Definitions\AmazonWriteAbilities;
use Affibloom\Interface\Abilities\Definitions\ContentAbilities;
use Affibloom\Interface\Abilities\Definitions\ContentWriteAbilities;
use Affibloom\Interface\Abilities\Definitions\DisplayAbilities;
use Affibloom\Interface\Abilities\Definitions\FieldAbilities;
use Affibloom\Interface\Abilities\Definitions\GroupAbilities;
use Affibloom\Interface\Abilities\Definitions\GuideAbilities;
use Affibloom\Interface\Abilities\Definitions\IconAbilities;
use Affibloom\Interface\Abilities\Definitions\LinkAbilities;
use Affibloom\Interface\Abilities\Definitions\LinkHealthAbilities;
use Affibloom\Interface\Abilities\Definitions\MigrationAbilities;
use Affibloom\Interface\Abilities\Definitions\NoticeAbilities;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\Definitions\ProductDataAbilities;
use Affibloom\Interface\Abilities\Definitions\ReportAbilities;
use Affibloom\Interface\Abilities\Definitions\SettingsAbilities;
use Affibloom\Interface\Abilities\Definitions\SettingsWriteAbilities;
use Affibloom\Interface\Abilities\Definitions\SystemAbilities;
use Affibloom\Interface\Abilities\Definitions\SystemWriteAbilities;
use Affibloom\Interface\Abilities\Definitions\TableAbilities;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Puts every `Definitions/*Abilities` class into the one `Catalog`, in the order the abilities are listed. The plugin
 * hands it the closures that build the services it owns, so assembling the catalog builds no service; each definition
 * class calls only the closures it needs, when an ability runs. Kept out of `Plugin` so that file does not grow with
 * every area's definitions.
 */
final class AbilityCatalogFactory {

	/**
	 * Takes the closures that build each service.
	 *
	 * @param Closure $system_status      Closure(): SystemStatus.
	 * @param Closure $groups             Closure(): GroupService.
	 * @param Closure $fields             Closure(): FieldService.
	 * @param Closure $product_lookup     Closure(): ProductLookup.
	 * @param Closure $product_view       Closure(): ProductView.
	 * @param Closure $locations          Closure(): LocationService.
	 * @param Closure $bulk_add           Closure(): BulkAddService.
	 * @param Closure $product_preview    Closure(): ProductPreviewBuilder.
	 * @param Closure $dashboard          Closure(): DashboardQuery.
	 * @param Closure $hidden_hosts       Closure(): HiddenHosts.
	 * @param Closure $click_report       Closure(): ClickReport.
	 * @param Closure $imported_clicks    Closure(): ImportedClicks.
	 * @param Closure $saved_views        Closure(): SavedViewService.
	 * @param Closure $job_board          Closure(): JobBoard.
	 * @param Closure $issue_links_export Closure(): IssueLinksExport.
	 * @param Closure $content_export     Closure(): ContentExport.
	 * @param Closure $csv_builder        Closure(): CsvBuilder.
	 * @param Closure $table_data         Closure(): TableData.
	 * @param Closure $table_preview      Closure(): TablePreview.
	 * @param Closure $table_service      Closure(): TableService.
	 * @param Closure $location_preview   Closure(): LocationPreviewBuilder.
	 * @param Closure $opportunities      Closure(): OpportunityQueryBuilder.
	 * @param Closure $posts_using        Closure(): PostsUsingAffibloom.
	 * @param Closure $network_detection  Closure(): NetworkDetection.
	 * @param Closure $cloak_preview      Closure(): CloakTargetPreview.
	 * @param Closure $post_link_inspector Closure(): PostLinkInspector.
	 * @param Closure $shortcode_codec    Closure(): ShortcodeCodec.
	 * @param Closure $display_renderer   Closure(): DisplayRenderer.
	 * @param Closure $editor_schema      Closure(): EditorSchema.
	 * @param Closure $settings           Closure(): SettingsService.
	 * @param Closure $display            Closure(): DisplaySettingsService.
	 * @param Closure $display_preview    Closure(): DisplayPreviewBuilder.
	 * @param Closure $icons              Closure(): IconChoices.
	 * @param Closure $link_index_status  Closure(): LinkIndexStatus.
	 * @param Closure $log_reader         Closure(): LogReader.
	 * @param Closure $amazon_status      Closure(): AmazonStatus.
	 * @param Closure $product_save       Closure(): ProductSave.
	 * @param Closure $amazon_quota       Closure(): GuardedCatalog.
	 * @param Closure $product_add        Closure(): ProductAdd.
	 * @param Closure $product_service    Closure(): ProductService.
	 * @param Closure $product_restore    Closure(): ProductRestore.
	 * @param Closure $variant_service    Closure(): VariantService.
	 * @param Closure $alert_dismissal    Closure(): AlertDismissal.
	 * @param Closure $opportunity_service Closure(): OpportunityService.
	 * @param Closure $auto_detect_run    Closure(): AutoDetectRun.
	 * @param Closure $link_checks        Closure(): LinkCheckService.
	 * @param Closure $due_jobs_run       Closure(): DueJobsRun.
	 * @param Closure $amazon_search      Closure(): AmazonSearchService.
	 * @param Closure $amazon_lookup      Closure(): AmazonLookup.
	 * @param Closure $amazon_data        Closure(): AmazonDataService.
	 * @param Closure $bulk_sync          Closure(): BulkSyncService.
	 * @param Closure $amazon_credentials Closure(): CredentialsService.
	 * @param Closure $settings_save      Closure(): SettingsSave.
	 * @param Closure $link_defaults      Closure(): LinkDefaultsService.
	 * @param Closure $link_index_rebuild Closure(): LinkIndexRebuild.
	 * @param Closure $icon_service      Closure(): IconService.
	 * @param Closure $run_now           Closure(): RunNow.
	 * @param Closure $table_setup       Closure(): TableSetup.
	 * @param Closure $upgrader          Closure(): Upgrader.
	 * @param Closure $amazon_import      Closure(): AmazonImportStatusService.
	 * @param Closure $sitestripe_notice  Closure(): Application\Shell\SiteStripeNotice, the SiteStripe notice's state.
	 * @param Closure $intro_boxes        Closure(): IntroBoxes.
	 * @param Closure $tour_state         Closure(): TourState.
	 * @param Closure $setup_state        Closure(): SetupState.
	 * @param Closure $guide_path        Closure(): string, the path of the guide file.
	 * @param Closure $product_access     Closure(): ProductAccess, the Extension adapter for products.
	 * @param Closure $product_repository Closure(): ProductRepository.
	 * @param Closure $amazon_access      Closure(): AmazonAccess, the Extension adapter for the Amazon product data.
	 * @param Closure $issue_access       Closure(): IssueAccess, the Extension adapter for link issues.
	 * @param Closure $click_access       Closure(): ClickAccess, the Extension adapter for imported clicks.
	 * @param Closure $opportunity_access Closure(): OpportunityAccess, the Extension adapter for the link index's original links.
	 * @param Closure $table_access       Closure(): TableAccess, the Extension adapter for comparison tables.
	 * @param Closure $ai_texts           Closure(): AiTextService, the stored AI texts.
	 */
	public function __construct(
		private readonly Closure $system_status,
		private readonly Closure $groups,
		private readonly Closure $fields,
		private readonly Closure $product_lookup,
		private readonly Closure $product_view,
		private readonly Closure $locations,
		private readonly Closure $bulk_add,
		private readonly Closure $product_preview,
		private readonly Closure $dashboard,
		private readonly Closure $hidden_hosts,
		private readonly Closure $click_report,
		private readonly Closure $imported_clicks,
		private readonly Closure $saved_views,
		private readonly Closure $job_board,
		private readonly Closure $issue_links_export,
		private readonly Closure $content_export,
		private readonly Closure $csv_builder,
		private readonly Closure $table_data,
		private readonly Closure $table_preview,
		private readonly Closure $table_service,
		private readonly Closure $location_preview,
		private readonly Closure $opportunities,
		private readonly Closure $posts_using,
		private readonly Closure $network_detection,
		private readonly Closure $cloak_preview,
		private readonly Closure $post_link_inspector,
		private readonly Closure $shortcode_codec,
		private readonly Closure $display_renderer,
		private readonly Closure $editor_schema,
		private readonly Closure $settings,
		private readonly Closure $display,
		private readonly Closure $display_preview,
		private readonly Closure $icons,
		private readonly Closure $link_index_status,
		private readonly Closure $log_reader,
		private readonly Closure $amazon_status,
		private readonly Closure $product_save,
		private readonly Closure $amazon_quota,
		private readonly Closure $product_add,
		private readonly Closure $product_service,
		private readonly Closure $product_restore,
		private readonly Closure $variant_service,
		private readonly Closure $alert_dismissal,
		private readonly Closure $opportunity_service,
		private readonly Closure $auto_detect_run,
		private readonly Closure $link_checks,
		private readonly Closure $due_jobs_run,
		private readonly Closure $amazon_search,
		private readonly Closure $amazon_lookup,
		private readonly Closure $amazon_data,
		private readonly Closure $bulk_sync,
		private readonly Closure $amazon_credentials,
		private readonly Closure $settings_save,
		private readonly Closure $link_defaults,
		private readonly Closure $link_index_rebuild,
		private readonly Closure $icon_service,
		private readonly Closure $run_now,
		private readonly Closure $table_setup,
		private readonly Closure $upgrader,
		private readonly Closure $amazon_import,
		private readonly Closure $sitestripe_notice,
		private readonly Closure $intro_boxes,
		private readonly Closure $tour_state,
		private readonly Closure $setup_state,
		private readonly Closure $guide_path,
		private readonly Closure $product_access,
		private readonly Closure $product_repository,
		private readonly Closure $amazon_access,
		private readonly Closure $issue_access,
		private readonly Closure $click_access,
		private readonly Closure $opportunity_access,
		private readonly Closure $table_access,
		private readonly Closure $ai_texts,
	) {}

	/**
	 * The catalog: every area's definitions, in order.
	 */
	public function create(): Catalog {
		$now   = static fn(): int => time();
		$clock = static fn(): DateTimeImmutable => new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		return new Catalog(
			array(
				new SystemAbilities( $this->system_status ),
				new GroupAbilities( $this->groups ),
				new FieldAbilities( $this->fields, $this->table_data ),
				new ProductAbilities( $this->product_lookup, $this->product_view, $now, $this->locations, $this->bulk_add, $this->product_preview, $this->dashboard, $this->hidden_hosts, $this->product_save, $this->amazon_quota, $this->product_add, $this->product_service, $this->product_restore ),
				new ProductDataAbilities( $this->product_service, $this->variant_service, $this->fields, $this->alert_dismissal ),
				new ReportAbilities( $this->dashboard, $now, $this->click_report, $this->imported_clicks, $this->saved_views, $this->job_board, $this->issue_links_export, $this->content_export, $this->csv_builder, $this->hidden_hosts ),
				new TableAbilities( $this->table_data, $this->table_preview, $this->table_service ),
				new ContentAbilities( $this->location_preview, $this->opportunities, $now, $this->posts_using, $this->hidden_hosts ),
				new ContentWriteAbilities( $this->opportunity_service, $this->auto_detect_run, $this->amazon_quota ),
				new LinkHealthAbilities( $this->link_checks, $this->product_service, $this->due_jobs_run, $this->amazon_quota, $now ),
				new LinkAbilities( $this->network_detection, $this->cloak_preview, $this->post_link_inspector ),
				new DisplayAbilities( $this->shortcode_codec, $this->display_renderer, $this->editor_schema, $clock ),
				new SettingsAbilities( $this->settings, $this->display, $this->display_preview, $this->icons, $this->link_index_status, $this->log_reader, $now ),
				new AmazonAbilities( $this->amazon_status ),
				new AmazonWriteAbilities( $this->amazon_search, $this->amazon_lookup, $this->amazon_quota, $this->amazon_data, $this->bulk_sync, $this->product_service, $this->amazon_credentials, $this->settings ),
				new SettingsWriteAbilities( $this->settings_save, $this->settings, $this->link_defaults, $this->link_index_rebuild ),
				new IconAbilities( $this->icon_service ),
				new SystemWriteAbilities( $this->run_now, $this->amazon_quota, $this->link_checks, $this->table_setup, $this->upgrader ),
				new NoticeAbilities( $this->bulk_sync, $this->amazon_import, $this->sitestripe_notice, $this->intro_boxes, $this->tour_state, $this->setup_state ),
				new MigrationAbilities( $this->product_access, $this->product_repository, $this->amazon_access, $this->issue_access, $this->click_access, $this->opportunity_access, $this->table_access, $this->ai_texts ),
				new GuideAbilities( $this->guide_path ),
			)
		);
	}
}
