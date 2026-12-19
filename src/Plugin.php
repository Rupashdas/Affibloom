<?php
/**
 * Composition root: builds the plugin's objects and hands them to WordPress.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom;

use Affibloom\Application\Amazon\TrackingIdLearning;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Clicks\ClickRetention;
use Affibloom\Application\Clicks\ClickTracker;
use Affibloom\Application\Monetize\AffiliateDetector;
use Affibloom\Application\Monetize\AmazonImport;
use Affibloom\Application\Monetize\AmazonImportStatusService;
use Affibloom\Application\Monetize\AmazonShortLinks;
use Affibloom\Application\Monetize\AutoDetectRun;
use Affibloom\Application\Monetize\FailedLinks;
use Affibloom\Application\Monetize\NetworkDetection;
use Affibloom\Application\Exports\CsvBuilder;
use Affibloom\Application\Opportunities\ContentExport;
use Affibloom\Application\Opportunities\IntroBoxes;
use Affibloom\Application\Opportunities\OpportunityQueryBuilder;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Application\Tables\TableData;
use Affibloom\Application\Tables\TableService;
use Affibloom\Application\Tables\TableValues;
use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Extension\AmazonAccess;
use Affibloom\Extension\Api;
use Affibloom\Extension\DisplayAccess;
use Affibloom\Extension\FieldAccess;
use Affibloom\Extension\GroupAccess;
use Affibloom\Extension\ProductAccess;
use Affibloom\Extension\SettingsAccess;
use Affibloom\Extension\IssueAccess;
use Affibloom\Extension\AiTextAccess;
use Affibloom\Extension\BlockAccess;
use Affibloom\Extension\ClickAccess;
use Affibloom\Extension\OpportunityAccess;
use Affibloom\Extension\TableAccess;
use Affibloom\Extension\VariantAccess;
use Affibloom\Extension\ViewAccess;
use Affibloom\Extension\ReadyAction;
use Affibloom\Infrastructure\WordPress\AmazonImportSchedule;
use Affibloom\Infrastructure\WordPress\WpPostDates;
use Affibloom\Infrastructure\WordPress\Builders\BuilderSource;
use Affibloom\Infrastructure\WordPress\Builders\MvCreateSource;
use Affibloom\Infrastructure\WordPress\Builders\TablePressSource;
use Affibloom\Infrastructure\WordPress\Builders\ThriveSource;
use Affibloom\Infrastructure\WordPress\Builders\WprmSource;
use Affibloom\Infrastructure\WordPress\IndexPostsUsingAffibloom;
use Affibloom\Infrastructure\WordPress\IndexTableLocations;
use Affibloom\Infrastructure\WordPress\NonPublicHosts;
use Affibloom\Infrastructure\WordPress\OptionRequestLedger;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Logs\LoggedCatalog;
use Affibloom\Application\Logs\LogReader;
use Affibloom\Application\Schema\EditorSchema;
use Affibloom\Application\Schema\TableRepair;
use Affibloom\Application\Shell\TableSetup;
use Affibloom\Infrastructure\Schema\AffibloomTables;
use Affibloom\Infrastructure\WordPress\OptionRepairState;
use Affibloom\Domain\Lifecycle\DataInventory;
use Affibloom\Infrastructure\WordPress\PostTypeTableRepository;
use Affibloom\Infrastructure\WordPress\TableAmazonShortLinkRepository;
use Affibloom\Infrastructure\WordPress\TableClickStore;
use Affibloom\Infrastructure\WordPress\ProductDomainBackfill;
use Affibloom\Infrastructure\WordPress\TableDetectedLinkRepository;
use Affibloom\Infrastructure\WordPress\TableOpportunityRepository;
use Affibloom\Infrastructure\WordPress\TablePostType;
use Affibloom\Infrastructure\WordPress\TransientRepeatGuard;
use Affibloom\Infrastructure\WordPress\WpPostDirectory;
use Affibloom\Interface\Admin\AmazonImportNotice;
use Affibloom\Interface\Admin\OpportunitiesScreen;
use Affibloom\Interface\Admin\TableScreen;
use Affibloom\Interface\Admin\TablesScreen;
use Affibloom\Interface\Cron\AmazonImportCron;
use Affibloom\Interface\Cron\AmazonRefreshCron;
use Affibloom\Infrastructure\WordPress\PostMetaDueAmazonData;
use Affibloom\Infrastructure\WordPress\OptionRefreshRunRepository;
use Affibloom\Application\Amazon\AmazonStatus;
use Affibloom\Application\Amazon\PriceRefreshService;
use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonLookup;
use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Shortcode\DisplayPreload;
use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Application\Shortcode\ShortcodeRenderer;
use Affibloom\Application\Box\RepointResolver;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Dashboard\DashboardQuery;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Display\AiTextService;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\IconUpload;
use Affibloom\Application\Cloak\CloakResolver;
use Affibloom\Application\Cloak\CloakTargetPreview;
use Affibloom\Application\Lifecycle;
use Affibloom\Application\LinkIndex\RenderedLinks;
use Affibloom\Application\LinkIndex\DisplayResolver;
use Affibloom\Application\LinkIndex\LinkIndexer;
use Affibloom\Application\LinkIndex\LinkIndexBuildingNotice;
use Affibloom\Application\LinkIndex\LinkIndexJobStatus;
use Affibloom\Application\LinkIndex\LinkIndexRebuild;
use Affibloom\Application\Products\BulkAddJobStatus;
use Affibloom\Application\Shell\JobBoard;
use Affibloom\Application\LinkIndex\LinkIndexStatus;
use Affibloom\Application\LinkIndex\ProductResolver;
use Affibloom\Domain\LinkIndex\LinkClassifier;
use Affibloom\Application\Products\BulkAddService;
use Affibloom\Application\Products\GeniusCleanupService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\OfflinePages;
use Affibloom\Application\Products\PageFetcher;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductAdd;
use Affibloom\Application\Products\ProductRestore;
use Affibloom\Application\Products\ProductSave;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Settings\LinkDefaultsService;
use Affibloom\Application\Settings\SettingsSave;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Application\Variants\VariantService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Application\Shell\UpdateAvailableNotice;
use Affibloom\Application\Uninstall\PostsUsingAffibloom;
use Affibloom\Application\Upgrade\Upgrader;
use Affibloom\Infrastructure\Http\CreatorsApiCatalog;
use Affibloom\Infrastructure\Http\WpPageFetcher;
use Affibloom\Infrastructure\Logs\FileLog;
use Affibloom\Infrastructure\Data\FileNetworkSubIds;
use Affibloom\Infrastructure\Html\WpLinkScanner;
use Affibloom\Infrastructure\Schema\Migrator;
use Affibloom\Infrastructure\Schema\Table;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Infrastructure\WordPress\CronRegistry;
use Affibloom\Infrastructure\WordPress\GroupTaxonomy;
use Affibloom\Infrastructure\WordPress\OptionBulkRunRepository;
use Affibloom\Infrastructure\WordPress\OptionBulkSyncRunRepository;
use Affibloom\Infrastructure\WordPress\OptionCredentialsRepository;
use Affibloom\Infrastructure\WordPress\OptionDisplaySettingsRepository;
use Affibloom\Infrastructure\WordPress\OptionAiTextRepository;
use Affibloom\Infrastructure\WordPress\OptionFieldRepository;
use Affibloom\Infrastructure\WordPress\PostMetaFieldUsage;
use Affibloom\Infrastructure\WordPress\OptionIconRepository;
use Affibloom\Infrastructure\WordPress\OptionFailureStore;
use Affibloom\Infrastructure\WordPress\OptionLock;
use Affibloom\Infrastructure\WordPress\OptionPluginState;
use Affibloom\Infrastructure\WordPress\OptionRunCursor;
use Affibloom\Infrastructure\WordPress\OptionSettingsRepository;
use Affibloom\Infrastructure\WordPress\PluginUpdates;
use Affibloom\Infrastructure\WordPress\PostMetaPendingAmazonSync;
use Affibloom\Infrastructure\WordPress\PostTypeProductRepository;
use Affibloom\Infrastructure\WordPress\ProductPostType;
use Affibloom\Infrastructure\WordPress\SiteCssIcons;
use Affibloom\Infrastructure\WordPress\HostQuery;
use Affibloom\Infrastructure\WordPress\RevisionLimit;
use Affibloom\Infrastructure\WordPress\PostContentSource;
use Affibloom\Infrastructure\WordPress\TableAmazonProductRepository;
use Affibloom\Infrastructure\WordPress\TableLinkLocationRepository;
use Affibloom\Infrastructure\WordPress\TableVariantRepository;
use Affibloom\Infrastructure\WordPress\WpSlugTaken;
use Affibloom\Infrastructure\WordPress\TransientSearchResults;
use Affibloom\Infrastructure\WordPress\TermGroupRepository;
use Affibloom\Infrastructure\WordPress\UserMetaBannerDismissals;
use Affibloom\Infrastructure\WordPress\UserMetaSavedViewRepository;
use Affibloom\Infrastructure\WordPress\WpDetectionChoices;
use Affibloom\Infrastructure\WordPress\WpCronBackgroundJob;
use Affibloom\Infrastructure\WordPress\WpCronGeniusCleanupSchedule;
use Affibloom\Interface\Cli\AmazonCommand;
use Affibloom\Interface\Cli\LinksCommand;
use Affibloom\Interface\Cli\CheckLinksCommand;
use Affibloom\Application\Jobs\CpuGuard;
use Affibloom\Application\Jobs\DueJobs;
use Affibloom\Application\Jobs\DueJobsRun;
use Affibloom\Infrastructure\WordPress\WpScheduledEvents;
use Affibloom\Infrastructure\WordPress\WpCronHealth;
use Affibloom\Application\Jobs\BackgroundTaskStatus;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Jobs\RunNow;
use Affibloom\Infrastructure\WordPress\OptionAmazonImportState;
use Affibloom\Infrastructure\WordPress\WpQueuedEvents;
use Affibloom\Interface\Admin\BrokenLinksNotice;
use Affibloom\Interface\Cron\AutoDetectCron;
use Affibloom\Interface\Front\ClickScript;
use Affibloom\Interface\Front\GaTag;
use Affibloom\Interface\Front\KadenceFaqSchema;
use Affibloom\Interface\Cron\ClickRetentionCron;
use Affibloom\Interface\Hooks\TableProductHooks;
use Affibloom\Interface\Hooks\AutoDetectHooks;
use Affibloom\Interface\Hooks\LogHooks;
use Affibloom\Interface\Hooks\SqlErrorWatch;
use Affibloom\Interface\Hooks\TrackingIdHooks;
use Affibloom\Interface\PublicLinks;
use Affibloom\Infrastructure\WordPress\WpSlugConflicts;
use Affibloom\Interface\Front\CloakedLinkRedirect;
use Affibloom\Interface\Front\DisplayPreloadFilter;
use Affibloom\Interface\Front\DisplayRenderFilter;
use Affibloom\Interface\Front\LinkAttributesFilter;
use Affibloom\Infrastructure\WordPress\WpPostSlugGuard;
use Affibloom\Interface\Rest\AmazonImportController;
use Affibloom\Interface\Rest\ClicksController;
use Affibloom\Interface\Rest\ContentExportController;
use Affibloom\Interface\Rest\JobsController;
use Affibloom\Interface\Rest\LinkIndexController;
use Affibloom\Interface\Cron\LinkIndexCron;
use Affibloom\Interface\Cron\LinkCheckCron;
use Affibloom\Application\LinkHealth\CatalogProductCheck;
use Affibloom\Application\LinkHealth\LinkCheckService;
use Affibloom\Application\LinkHealth\LinkCheckJobStatus;
use Affibloom\Application\LinkHealth\AmazonLinkHealth;
use Affibloom\Application\LinkHealth\AlertDismissal;
use Affibloom\Application\LinkHealth\LinkIssueQuery;
use Affibloom\Application\Locations\LocationCounts;
use Affibloom\Application\Locations\LocationPreview;
use Affibloom\Application\Locations\LocationService;
use Affibloom\Application\LinkHealth\IssueLinksExport;
use Affibloom\Interface\Rest\DashboardExportController;
use Affibloom\Infrastructure\Http\HttpLinkStatusChecker;
use Affibloom\Infrastructure\WordPress\OptionCheckPass;
use Affibloom\Infrastructure\WordPress\TableLinkIssueRepository;
use Affibloom\Infrastructure\WordPress\PostMetaAlertDismissals;
use Affibloom\Interface\Rest\OpportunitiesController;
use Affibloom\Interface\Rest\ProductAlertsController;
use Affibloom\Infrastructure\WordPress\WpCronProductLinkChecks;
use Affibloom\Infrastructure\System\CpuLoad;
use Affibloom\Infrastructure\WordPress\OptionLinkIndexState;
use Affibloom\Interface\Hooks\LinkIndexHooks;
use Affibloom\Interface\Cli\UpgradeCommand;
use Affibloom\Interface\Cron\AmazonBulkSyncCron;
use Affibloom\Interface\Cron\BulkAddCron;
use Affibloom\Interface\Cron\GeniusCleanupCron;
use Affibloom\Interface\Admin\AdminAssets;
use Affibloom\Interface\Admin\CommandPalette;
use Affibloom\Interface\Admin\AdminMenu;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Admin\AmazonNotices;
use Affibloom\Interface\Admin\SiteStripeNotice;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Admin\ClassicLinkSearch;
use Affibloom\Interface\Admin\DashboardScreen;
use Affibloom\Interface\Admin\FieldScreen;
use Affibloom\Interface\Admin\FieldsScreen;
use Affibloom\Interface\Admin\ForeignNotices;
use Affibloom\Interface\Admin\GroupScreen;
use Affibloom\Interface\Admin\GroupsScreen;
use Affibloom\Interface\Admin\PerPage;
use Affibloom\Interface\Admin\ProductScreen;
use Affibloom\Interface\Admin\DisplayScreen;
use Affibloom\Interface\Admin\HelpTips;
use Affibloom\Interface\Admin\IconChoices;
use Affibloom\Interface\Admin\NavItem;
use Affibloom\Interface\Admin\Notice;
use Affibloom\Interface\Admin\DbStatusScreen;
use Affibloom\Interface\Admin\ExtensionScreen;
use Affibloom\Interface\Admin\LogsScreen;
use Affibloom\Interface\Admin\PermissionCaps;
use Affibloom\Interface\Admin\SetupRedirect;
use Affibloom\Interface\Admin\SetupScreen;
use Affibloom\Interface\Rest\SetupController;
use Affibloom\Interface\Rest\TourController;
use Affibloom\Infrastructure\WordPress\OptionTourState;
use Affibloom\Application\Shell\SetupState;
use Affibloom\Application\Shell\SiteStripeNotice as SiteStripeState;
use Affibloom\Application\Shell\TourState;
use Affibloom\Application\Shell\SystemStatus;
use Affibloom\Interface\Abilities\AbilitiesModule;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\AbilityCatalogFactory;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner as AbilityRunner;
use Affibloom\Infrastructure\WordPress\OptionSetupFlag;
use Affibloom\Interface\Admin\SettingsScreen;
use Affibloom\Interface\Block\ProductBoxBlock;
use Affibloom\Interface\Editor\ClassicButton;
use Affibloom\Interface\Editor\EditorAssets;
use Affibloom\Interface\Editor\LocationSelector;
use Affibloom\Interface\Editor\ElementorWidget;
use Affibloom\Interface\Front\AffibloomShortcode;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\Front\SchemaMarkup;
use Affibloom\Interface\Front\WidgetShortcodes;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Interface\Front\DisplayHtml;
use Affibloom\Interface\Rest\AmazonController;
use Affibloom\Interface\Rest\BulkAddController;
use Affibloom\Interface\Rest\DashboardController;
use Affibloom\Interface\Rest\FieldsController;
use Affibloom\Interface\Rest\GroupsController;
use Affibloom\Interface\Rest\ProductFieldsController;
use Affibloom\Interface\Products\ProductView;
use Affibloom\Interface\Rest\ProductResource;
use Affibloom\Interface\Rest\ProductLinkSearch;
use Affibloom\Interface\Rest\ProductsController;
use Affibloom\Interface\Rest\ProductsExportController;
use Affibloom\Interface\Rest\LocationPreviewController;
use Affibloom\Interface\Rest\LocationsController;
use Affibloom\Interface\Preview\DisplayRenderer;
use Affibloom\Interface\Preview\PostLinkInspector;
use Affibloom\Interface\Preview\TablePreview;
use Affibloom\Interface\Rest\TablesController;
use Affibloom\Interface\Rest\VariantsController;
use Affibloom\Interface\Rest\DisplayPreviewController;
use Affibloom\Interface\Rest\EditorController;
use Affibloom\Interface\HostAccess;
use Affibloom\Interface\Preview\LocationPreviewBuilder;
use Affibloom\Interface\Preview\PreviewFrame;
use Affibloom\Interface\Preview\DisplayPreviewBuilder;
use Affibloom\Interface\Preview\ProductPreviewBuilder;
use Affibloom\Interface\Rest\ProductPreviewController;
use Affibloom\Interface\Rest\IconsController;
use Affibloom\Interface\Rest\SettingsRestController;
use Affibloom\Interface\IconStyles;
use Affibloom\Interface\Template;
use Affibloom\Interface\UpgradeHooks;
use Affibloom\Module;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Block_Type_Registry;

/**
 * Starts the plugin once WordPress has loaded it.
 */
final class Plugin {

	/**
	 * Absolute path of affibloom.php.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Shared template renderer, built on first use.
	 *
	 * @var Template|null
	 */
	private ?Template $template = null;

	/**
	 * The screens in Lasso's order, shared by the menu and the header; built on first use.
	 *
	 * @var AdminNavigation|null
	 */
	private ?AdminNavigation $navigation = null;

	/**
	 * The notices for the region under the header, shared by every screen; built on first use.
	 *
	 * @var NoticeBoard|null
	 */
	private ?NoticeBoard $notice_board = null;

	/**
	 * The broken-links notice, built once.
	 *
	 * @var BrokenLinksNotice|null
	 */
	private ?BrokenLinksNotice $broken_links_notice = null;

	/**
	 * The upgrade's hooks: a module, and a notice provider when a step failed; built on first use.
	 *
	 * @var UpgradeHooks|null
	 */
	private ?UpgradeHooks $upgrade_hooks = null;

	/**
	 * Bulk Amazon sync: a module's and the notice board's (its banner); built on first use.
	 *
	 * @var BulkSyncService|null
	 */
	private ?BulkSyncService $bulk_sync = null;

	/**
	 * The scheduled Amazon refresh, shared by its cron module and the status reader; built on first use.
	 *
	 * @var PriceRefreshService|null
	 */
	private ?PriceRefreshService $price_refresh = null;

	/**
	 * The guarded bodies of the background jobs and the clean-ups, shared by their cron handlers and the abilities that run
	 * one now (Phase A, Task AG50); built on first use.
	 *
	 * @var RunNow|null
	 */
	private ?RunNow $run_now = null;

	/**
	 * The Amazon status reader (Task AG25); built on first use.
	 *
	 * @var AmazonStatus|null
	 */
	private ?AmazonStatus $amazon_status = null;

	/**
	 * Amazon's data on products, shared by the add flow, the product page and bulk sync; built on first use.
	 *
	 * @var AmazonDataService|null
	 */
	private ?AmazonDataService $amazon_data = null;

	/**
	 * The Creators API inside Amazon's limits (C1Q6a), shared by every Amazon caller; built on first use.
	 *
	 * @var GuardedCatalog|null
	 */
	private ?GuardedCatalog $catalog = null;

	/**
	 * The services the screens, routes and abilities share (Phase A, Task AG7); each built on first use.
	 *
	 * @var ProductService|null
	 */
	private ?ProductService $product_service = null;

	/**
	 * The public links of products; built on first use.
	 *
	 * @var PublicLinks|null
	 */
	private ?PublicLinks $public_links = null;

	/**
	 * Groups; built on first use.
	 *
	 * @var GroupService|null
	 */
	private ?GroupService $group_service = null;

	/**
	 * Custom fields; built on first use.
	 *
	 * @var FieldsService|null
	 */
	private ?FieldsService $fields_service = null;

	/**
	 * Link health as the screens read it; built on first use.
	 *
	 * @var LinkIssueQuery|null
	 */
	private ?LinkIssueQuery $link_issue_query = null;

	/**
	 * The Locations tab's pages, shared by the screen, the route and the ability; built on first use.
	 *
	 * @var LocationService|null
	 */
	private ?LocationService $location_service = null;

	/**
	 * The clicks, as the screens, routes and abilities read them; built on first use.
	 *
	 * @var ClickReport|null
	 */
	private ?ClickReport $click_report = null;

	/**
	 * The Locations column's counts; built on first use.
	 *
	 * @var LocationCounts|null
	 */
	private ?LocationCounts $location_counts = null;

	/**
	 * The Opportunities lists; built on first use.
	 *
	 * @var OpportunityService|null
	 */
	private ?OpportunityService $opportunity_service = null;

	/**
	 * The broken and out-of-stock lists as rows, shared by the download and the abilities; built on first use.
	 *
	 * @var IssueLinksExport|null
	 */
	private ?IssueLinksExport $issue_links_export = null;

	/**
	 * Content Opportunities' export, shared by the download and the abilities; built on first use.
	 *
	 * @var ContentExport|null
	 */
	private ?ContentExport $content_export = null;

	/**
	 * The products export, for the export-data ability; built on first use.
	 *
	 * @var CsvBuilder|null
	 */
	private ?CsvBuilder $csv_builder = null;

	/**
	 * This editor's saved views; built on first use.
	 *
	 * @var SavedViewService|null
	 */
	private ?SavedViewService $saved_views = null;

	/**
	 * The Dashboard's page size choice; built on first use.
	 *
	 * @var PerPage|null
	 */
	private ?PerPage $per_page = null;

	/**
	 * The running background jobs; built on first use.
	 *
	 * @var JobBoard|null
	 */
	private ?JobBoard $job_board = null;

	/**
	 * The comparison tables; built on first use, shared by their screens, routes and abilities.
	 *
	 * @var TableService|null
	 */
	private ?TableService $table_service = null;

	/**
	 * The tables as plain data; built on first use.
	 *
	 * @var TableData|null
	 */
	private ?TableData $table_data = null;

	/**
	 * Reads and writes `[affibloom]` text (Task AG14); shared by the editor route, the extension API and the abilities.
	 *
	 * @var ShortcodeCodec|null
	 */
	private ?ShortcodeCodec $shortcode_codec = null;

	/**
	 * The redirect for cloaked links, shared by the front end and the product service; built on first use.
	 *
	 * @var CloakedLinkRedirect|null
	 */
	private ?CloakedLinkRedirect $cloaked_redirect = null;

	/**
	 * Where a cloaked address goes (Phase A, Task AG20): the redirect and the resolve-cloaked-link ability share one.
	 *
	 * @var CloakTargetPreview|null
	 */
	private ?CloakTargetPreview $cloak_target_preview = null;

	/**
	 * The logs (Task TL3), one for the request.
	 *
	 * @var FileLog|null
	 */
	private ?FileLog $file_log = null;

	/**
	 * The affiliate-network registry, once read (Task C2A).
	 *
	 * @var NetworkRegistry|null
	 */
	private ?NetworkRegistry $networks = null;

	/**
	 * The affiliate-network detection, once built (Phase A, Task AG19).
	 *
	 * @var NetworkDetection|null
	 */
	private ?NetworkDetection $network_detection = null;

	/**
	 * The link indexer, shared by the rebuild and the save hooks (F21); built on first use.
	 *
	 * @var LinkIndexer|null
	 */
	private ?LinkIndexer $link_indexer = null;

	/**
	 * Settings storage, shared by every reader in a request.
	 *
	 * @var OptionSettingsRepository|null
	 */
	private ?OptionSettingsRepository $settings_repository = null;

	/**
	 * Use Plugin::boot().
	 *
	 * @param string $file Absolute path of affibloom.php.
	 */
	private function __construct( string $file ) {
		$this->file = $file;
	}

	/**
	 * Entry point, called once from affibloom.php.
	 *
	 * @param string $file Absolute path of affibloom.php.
	 */
	public static function boot( string $file ): void {
		( new self( $file ) )->register();
	}

	/**
	 * Activation hook (register_activation_hook in affibloom.php).
	 */
	public static function activate(): void {
		// F38 N1, D13 (Task ON6): on a site with no Affibloom settings yet, the first Affibloom page opens the wizard.
		( new SetupState( new OptionSetupFlag() ) )->on_activation( false !== get_option( 'affibloom_settings' ) );
		self::lifecycle( self::upgrader() )->activate();
	}

	/**
	 * Deactivation hook (register_deactivation_hook in affibloom.php).
	 */
	public static function deactivate(): void {
		self::lifecycle( self::upgrader() )->deactivate();
	}

	/**
	 * What activation, deactivation and a version change do. It needs none of the request's other modules, so the
	 * activation hooks build it on its own.
	 *
	 * @param Upgrader $upgrader The pending steps.
	 */
	private static function lifecycle( Upgrader $upgrader ): Lifecycle {
		return new Lifecycle(
			self::cron_registry(),
			new OptionPluginState(),
			$upgrader,
			AFFIBLOOM_VERSION,
			// Task 35F: the link index's first rebuild, as Lasso's activation queues its full scan (R15). An event, since
			// the modules may not be registered in the activation request.
			static function (): void {
				if ( false === wp_next_scheduled( LinkIndexCron::START ) ) {
					wp_schedule_single_event( time(), LinkIndexCron::START );
				}
			}
		);
	}

	/**
	 * The upgrade routine: Lasso's five-minute lock, and the numbered steps.
	 */
	private static function upgrader(): Upgrader {
		return new Upgrader( new OptionLock( 'affibloom_upgrade_lock', 5 * 60 ), self::migrations() );
	}

	/**
	 * The numbered steps, with the record of which a site has finished.
	 */
	private static function migrations(): Migrator {
		return new Migrator( self::schema_steps() );
	}

	/**
	 * What get-system-status reads, with the real ports (Phase A, Task AG2).
	 */
	private function system_status(): SystemStatus {
		return new SystemStatus(
			array(
				'version' => AFFIBLOOM_VERSION,
				'php'     => PHP_VERSION,
				'wp'      => get_bloginfo( 'version' ),
			),
			new AffibloomTables(),
			self::migrations(),
			new PluginUpdates( plugin_basename( $this->file ) ),
			new SetupState( new OptionSetupFlag() ),
			new OptionTourState(),
			( new WpCronHealth() )->works( ... ),
			$this->background_task_status(),
			fn(): int => $this->catalog()->left_today(),
			function (): array {
				$dismissed = SiteStripeNotice::dismissed();

				return array(
					'dismissed' => $dismissed,
					'showing'   => ! $dismissed && ! $this->settings_repository()->get()->bool( 'auto_monetize_amazon' ),
				);
			}
		);
	}

	/**
	 * Where every background queue stands, for get-system-status (Phase A, Task AG50): each read only (nothing is woken).
	 */
	private function background_task_status(): BackgroundTaskStatus {
		return new BackgroundTaskStatus(
			new WpQueuedEvents(),
			GeniusCleanupCron::HOOK,
			AutoDetectHooks::EVENT,
			new OptionLock( 'affibloom_auto_detect_lock', 5 * 60 ),
			array(
				'amazon_import'    => static function (): array {
					$state   = (array) get_option( AmazonImportCron::STATE, array() );
					$running = ! empty( $state['running'] );

					return $running ? array(
						'running' => true,
						'pending' => max( 0, (int) ( $state['total'] ?? 0 ) - (int) ( $state['completed'] ?? 0 ) ),
					) : array( 'running' => false );
				},
				'price_refresh'    => function (): array {
					$status = $this->price_refresh()->status();

					return array(
						'running' => $status['running'],
						'pending' => $status['remaining'],
					);
				},
				'link_check'       => static function (): array {
					$left = count( ( new OptionCheckPass() )->get()->queue );

					return array(
						'running' => $left > 0,
						'pending' => $left,
					);
				},
				'link_index'       => static function (): array {
					$state = ( new OptionLinkIndexState() )->get();

					return array(
						'running' => $state->running(),
						'pending' => $state->running() ? max( 0, $state->total - $state->done ) : 0,
					);
				},
				'bulk_add'         => function (): array {
					$status = ( new BulkAddService( $this->product_service(), new OptionBulkRunRepository(), new WpCronBackgroundJob( BulkAddCron::HOOK ) ) )->status();

					return array(
						'running' => $status['running'],
						'pending' => $status['running'] ? max( 0, $status['total'] - $status['done'] ) : 0,
					);
				},
				'amazon_bulk_sync' => function (): array {
					$status = $this->bulk_sync()->peek();

					return array(
						'running' => $status['running'],
						'pending' => $status['running'] ? $status['pending'] : 0,
					);
				},
			)
		);
	}

	/**
	 * The schema and data steps by number. Append a step with the next number; never renumber or remove one, because
	 * affibloom_db_version records the last number a site finished.
	 *
	 * @return array<int, callable(): void>
	 */
	private static function schema_steps(): array {
		return array(
			// Task 13G: the Dashboard's search reads added buttons' links from their own rows; products stored before
			// then get them once.
			1  => static function (): void {
				( new PostTypeProductRepository() )->index_all_button_urls();
			},
			// Task C1C: Amazon's data per ASIN and store (C1 D5).
			2  => static function (): void {
				( new Table( TableAmazonProductRepository::TABLE, TableAmazonProductRepository::COLUMNS ) )->create();
			},
			// Task C1Q3: the price and the list price as numbers. dbDelta adds the columns to step 2's table (a new
			// install already has them from step 2, and this changes nothing there).
			3  => static function (): void {
				( new Table( TableAmazonProductRepository::TABLE, TableAmazonProductRepository::COLUMNS ) )->create();
			},
			// Task 35A: the content link index (F21 D1).
			4  => static function (): void {
				( new Table( TableLinkLocationRepository::TABLE, TableLinkLocationRepository::COLUMNS ) )->create();
			},
			// Task V1: the products' URL variants (F27 D1).
			5  => static function (): void {
				( new Table( TableVariantRepository::TABLE, TableVariantRepository::COLUMNS ) )->create();
			},
			// Task 30A: the products' link-health rows (F11 D1).
			6  => static function (): void {
				( new Table( TableLinkIssueRepository::TABLE, TableLinkIssueRepository::COLUMNS ) )->create();
			},
			// Task 33A: the click counts (F12 D2, ADR-005 with location_id).
			7  => static function (): void {
				( new Table( TableClickStore::TABLE, TableClickStore::COLUMNS ) )->create();
			},
			// Task O1: every stored product's base domain, which later saves write (F22 D5).
			8  => static function (): void {
				ProductDomainBackfill::run();
			},
			// Task C2B: the detected affiliate links (F35 D4).
			9  => static function (): void {
				( new Table( TableDetectedLinkRepository::TABLE, TableDetectedLinkRepository::COLUMNS ) )->create();
			},
			// Task AM2: the Amazon short links' map (F35 D14).
			10 => static function (): void {
				( new Table( TableAmazonShortLinkRepository::TABLE, TableAmazonShortLinkRepository::COLUMNS ) )->create();
			},
			// F22 R71: a product on an Amazon short link is Amazon's, not a suggestion for every short link.
			11 => static function (): void {
				ProductDomainBackfill::run();
			},
			// Task GF6 (F22 N3, E17): the link index's `use_original`, a link turned back to its original URL.
			12 => static function (): void {
				( new Table( TableLinkLocationRepository::TABLE, TableLinkLocationRepository::COLUMNS ) )->create();
			},
			// Decision B4 reversed (2026-11-25): the three switches that worked only through Lasso's cloud are gone, and
			// so are their stored values.
			13 => static function (): void {
				OptionSettingsRepository::remove_retired();
			},
			// Deviation 168 (2026-11-25): the settings that were read by nothing, Performance Mode, the list disclosure and
			// Force changes from link details are gone; their stored values too.
			14 => static function (): void {
				OptionSettingsRepository::remove_retired();
			},
			// 1.1.1: Affibloom holds no CSS of its own; a stored Custom CSS moves to the site's Additional CSS.
			15 => static function (): void {
				OptionSettingsRepository::move_custom_css();
			},
		);
	}

	/**
	 * The builders and recipe plugins whose places the link index reads while they are active (F21 R23, R32; Task 35E).
	 * Elementor and Beaver Builder need none: both keep a rendered copy in `post_content`.
	 *
	 * @return list<BuilderSource>
	 */
	private static function builders(): array {
		return array( new ThriveSource(), new TablePressSource(), new WprmSource(), new MvCreateSource() );
	}

	/**
	 * Every scheduled hook: each cron module's HOOKS. A new cron module adds its list here.
	 */
	private static function cron_registry(): CronRegistry {
		return new CronRegistry( BulkAddCron::HOOKS, AmazonBulkSyncCron::HOOKS, AmazonRefreshCron::HOOKS, GeniusCleanupCron::HOOKS, LinkIndexCron::HOOKS, LinkCheckCron::HOOKS, AutoDetectCron::HOOKS, AmazonImportCron::HOOKS );
	}

	/**
	 * Affibloom's logs, in uploads (F37 D3; Task TL3).
	 */
	private function file_log(): FileLog {
		$this->file_log ??= new FileLog(
			static fn(): string => trailingslashit( (string) wp_upload_dir( null, false )['basedir'] ) . DataInventory::LOG_FOLDER,
			fn(): bool => $this->settings_repository()->get()->bool( 'enable_logs' ),
			static fn(): int => time()
		);

		return $this->file_log;
	}

	/**
	 * The Creators API inside Amazon's limits (C1Q6a): one guard and one record for every caller.
	 */
	private function catalog(): GuardedCatalog {
		// Amazon's answers are logged (Task TL3) inside the quota guard, so its own stops are not logged as Amazon's errors.
		$this->catalog ??= new GuardedCatalog( new LoggedCatalog( new CreatorsApiCatalog(), $this->file_log() ), new OptionRequestLedger() );
		return $this->catalog;
	}

	/**
	 * Amazon's data on products (C1C, C1D, C1I).
	 */
	private function amazon_data(): AmazonDataService {
		$this->amazon_data ??= new AmazonDataService( new OptionCredentialsRepository(), $this->catalog(), new TableAmazonProductRepository(), new PostTypeProductRepository(), new AmazonLinkHealth( $this->link_checks(), new TableLinkIssueRepository(), new PostTypeProductRepository() ) );
		return $this->amazon_data;
	}

	/**
	 * Bulk Amazon sync (C1I): its job runs as the cron module's event; its links are followed as the add flow follows them.
	 */
	private function bulk_sync(): BulkSyncService {
		$this->bulk_sync ??= new BulkSyncService(
			new PostMetaPendingAmazonSync(),
			new OptionBulkSyncRunRepository(),
			new UserMetaBannerDismissals(),
			new WpCronBackgroundJob( AmazonBulkSyncCron::HOOK ),
			$this->amazon_data(),
			new PostTypeProductRepository(),
			new LinkNormaliser( new LinkResolver( new WpPageFetcher() ), $this->settings_repository(), new TableVariantRepository() ),
			$this->settings_repository()
		);
		return $this->bulk_sync;
	}

	/**
	 * The scheduled Amazon refresh (C1Q4b): its cron module and the get-amazon-status ability read one service.
	 */
	private function price_refresh(): PriceRefreshService {
		$this->price_refresh ??= new PriceRefreshService(
			new PostMetaDueAmazonData(),
			new OptionRefreshRunRepository(),
			new WpCronBackgroundJob( AmazonRefreshCron::PASS ),
			$this->amazon_data(),
			$this->settings_repository(),
			$this->catalog()
		);
		return $this->price_refresh;
	}

	/**
	 * Where Amazon stands, read for agents (Phase A, Task AG25): the screens' own services, only read.
	 */
	private function amazon_status(): AmazonStatus {
		$this->amazon_status ??= new AmazonStatus(
			new CredentialsService( new OptionCredentialsRepository(), $this->catalog(), $this->settings_repository() ),
			$this->catalog(),
			$this->bulk_sync(),
			$this->price_refresh(),
			$this->amazon_import_status()
		);
		return $this->amazon_status;
	}

	/**
	 * Hooks the plugin into WordPress.
	 */
	private function register(): void {

		foreach ( $this->modules() as $module ) {
			$module->register();
		}
	}

	/**
	 * The redirect for cloaked links.
	 */
	private function cloaked_redirect(): CloakedLinkRedirect {
		$this->cloaked_redirect ??= new CloakedLinkRedirect( $this->cloak_target_preview() );
		return $this->cloaked_redirect;
	}

	/**
	 * Where a cloaked address goes, without sending anyone there.
	 */
	private function cloak_target_preview(): CloakTargetPreview {
		$this->cloak_target_preview ??= new CloakTargetPreview( new CloakResolver( new PostTypeProductRepository(), new TableVariantRepository() ), $this->settings_repository(), new WpPostSlugGuard(), new FileNetworkSubIds( plugin_dir_path( $this->file ) . 'data/network-subids.php' ) );
		return $this->cloak_target_preview;
	}

	/**
	 * The product use cases: the add flow, the product page, the REST routes and the abilities share one.
	 */
	private function product_service(): ProductService {
		$this->product_service ??= $this->build_product_service( new WpPageFetcher() );
		return $this->product_service;
	}

	/**
	 * The use cases for the preview-product ability: the same, over a resolver that never fetches, so a read keeps a
	 * geni.us button as typed and no request goes out (the REST preview keeps resolving).
	 */
	private function offline_product_service(): ProductService {
		return $this->build_product_service( new OfflinePages() );
	}

	/**
	 * The product use cases over a page fetcher.
	 *
	 * @param PageFetcher $pages What reads a link's page.
	 */
	private function build_product_service( PageFetcher $pages ): ProductService {
		$resolver = new LinkResolver( $pages );
		$links    = new LinkNormaliser( $resolver, $this->settings_repository(), new TableVariantRepository() );

		return new ProductService( new PostTypeProductRepository(), $resolver, $this->settings_repository(), new ProductInput( $links ), $links, $this->amazon_data(), new TableLinkLocationRepository(), $this->cloaked_redirect()->product_at( ... ), new WpCronProductLinkChecks( LinkCheckCron::PRODUCT ) );
	}

	/**
	 * Finding a product by id, link, slug or ASIN (Task AG7).
	 */
	private function product_lookup(): ProductLookup {
		return new ProductLookup( $this->product_service(), new PostTypeProductRepository(), fn(): string => $this->settings_repository()->get()->string( 'default_country' ) );
	}

	/**
	 * A product as an agent reads it (Task AG7).
	 */
	private function product_view(): ProductView {
		return new ProductView(
			$this->public_links(),
			$this->fields_service(),
			$this->group_service(),
			new VariantService( new TableVariantRepository(), new WpSlugTaken( new PostTypeProductRepository() ) ),
			$this->link_issue_query(),
			$this->amazon_data(),
			$this->click_report(),
			$this->location_counts(),
			$this->settings_repository(),
			new TableLinkIssueRepository(),
			new PostTypeProductRepository()
		);
	}

	/**
	 * Products' public links.
	 */
	private function public_links(): PublicLinks {
		$this->public_links ??= new PublicLinks( $this->settings_repository() );
		return $this->public_links;
	}

	/**
	 * The shortcode codec, over the groups.
	 */
	private function shortcode_codec(): ShortcodeCodec {
		$this->shortcode_codec ??= new ShortcodeCodec( $this->group_service() );

		return $this->shortcode_codec;
	}

	/**
	 * Groups.
	 */
	private function group_service(): GroupService {
		$this->group_service ??= new GroupService( new TermGroupRepository(), new PostTypeProductRepository() );
		return $this->group_service;
	}

	/**
	 * Custom fields.
	 */
	private function fields_service(): FieldsService {
		$this->fields_service ??= new FieldsService( new OptionFieldRepository(), new PostTypeProductRepository(), new PostMetaFieldUsage(), fn(): int => $this->table_service()->highest_field_id(), fn( int $id ): array => $this->table_data()->using_field( $id ) );
		return $this->fields_service;
	}

	/**
	 * Everything that hooks into WordPress, with its collaborators.
	 *
	 * @return list<Module>
	 */
	private function modules(): array {
		$detection = new WpDetectionChoices();
		$settings  = new SettingsService(
			$this->settings_repository(),
			$detection,
			// Task 35D: a change of what is scanned starts a background rebuild (Task 35F).
			fn() => $this->link_index_rebuild()->start()
		);
		$display   = new DisplaySettingsService(
			new OptionDisplaySettingsRepository(),
			$this->settings_repository(),
			// F5 R53: Lasso's lasso_display_v2_frontend_enabled under Affibloom's name decides the engine last.
			static fn( bool $customised ): bool => (bool) apply_filters( 'affibloom_display_advanced_enabled', $customised )
		);
		$notice  = new Notice();
		$catalog = $this->catalog();
		$data    = $this->amazon_data();
		// A post's tied links, read once per request for both render-time filters (Tasks 35H, 35J).
		$rendered = new RenderedLinks( new TableLinkLocationRepository(), new PostTypeProductRepository() );
		$cloaked  = $this->cloaked_redirect();
		// The same two steps run on the page and in the inspect-post-links ability (Task AG21).
		$link_filter    = new LinkAttributesFilter( $rendered, $this->public_links() );
		$sitestripe_fil = new DisplayRenderFilter( $rendered, $this->settings_repository() );
		$products       = $this->product_service();
		$variants       = new VariantService( new TableVariantRepository(), new WpSlugTaken( new PostTypeProductRepository() ) );
		$bulk           = new BulkAddService( $products, new OptionBulkRunRepository(), new WpCronBackgroundJob( BulkAddCron::HOOK ) );
		$genius         = new GeniusCleanupService( new PostTypeProductRepository(), $products, new WpCronGeniusCleanupSchedule( GeniusCleanupCron::HOOK ) );
		$per_page       = $this->per_page();
		$views          = $this->saved_views();
		$icons          = new IconService( new OptionIconRepository(), new SiteCssIcons() );
		$choices        = new IconChoices( $icons );
		$icon_css       = new IconStyles( $icons );
		$fields         = $this->fields_service();
		$groups         = $this->group_service();
		$amazon         = new CredentialsService( new OptionCredentialsRepository(), $catalog, $this->settings_repository() );
		$search         = new AmazonSearchService( $data, $catalog, $this->settings_repository(), new TransientSearchResults() );
		$lookup         = new AmazonLookup( $amazon, $catalog, new TableAmazonProductRepository() );
		$upgrader       = self::upgrader();
		$click_js       = new ClickScript( plugin_dir_url( $this->file ), AFFIBLOOM_VERSION, $this->settings_repository() );
		$box_assets     = new BoxAssets( plugin_dir_path( $this->file ), plugin_dir_url( $this->file ), AFFIBLOOM_VERSION, $display, $this->settings_repository(), new BoxDetector(), $click_js );
		// The display modal's assets: the block editor's, the Classic editor's and Elementor's (ED2) share them.
		$editor_assets = new EditorAssets( plugin_dir_url( $this->file ), AFFIBLOOM_VERSION, $this->template(), $box_assets, $choices->listing( ... ) );

		// The pages helper plugins add (Task LM1), shared by the menu and the extension API.
		$extensions = new ExtensionScreen( $this->template() );

		$public_links    = $this->public_links();
		$box_builder     = new BoxBuilder( plugin_dir_url( $this->file ) . 'assets/front/images/no-thumbnail.webp', static fn( string $url ): int => url_to_postid( $url ), null, $public_links->for( ... ), new TableVariantRepository() );
		$box_html        = new BoxHtml( plugin_dir_path( $this->file ) . 'templates/front/', $box_assets );
		$product_preview = new ProductPreviewBuilder( $products, new PostTypeProductRepository(), new OptionFieldRepository(), new TableAmazonProductRepository(), $display, $this->settings_repository(), $box_builder, $box_html, $box_assets, $icon_css );
		// The ability only reads: its preview never asks a page (a geni.us button stays as typed).
		$ability_preview = new ProductPreviewBuilder( $this->offline_product_service(), new PostTypeProductRepository(), new OptionFieldRepository(), new TableAmazonProductRepository(), $display, $this->settings_repository(), $box_builder, $box_html, $box_assets, $icon_css );
		// The agent lists leave out the posts the acting user may not read (Phase A): the candidates are asked about only when an ability runs.
		$hidden_hosts     = static fn(): HiddenHosts => new HiddenHosts( static fn( int $limit, bool $published ): array => ( new NonPublicHosts() )->ids( $limit, $published ), static fn( bool $published ): array => ( new NonPublicHosts() )->types( $published ) );
		$posts_using      = new IndexPostsUsingAffibloom();
		$location_preview = new LocationPreviewBuilder( new LocationPreview( new TableLinkLocationRepository(), new PostContentSource( $this->host_query(), $this->settings_repository(), self::builders() ) ), $display, $box_assets, $icon_css, HostAccess::can_read( ... ) );
		$display_html     = new DisplayHtml( plugin_dir_path( $this->file ) . 'templates/front/', $box_html, $box_assets );
		// The block draws its Button and Image displays through the shortcode (Task 23C).
		$renderer        = new ShortcodeRenderer( new PostTypeProductRepository(), new RepointResolver( new PostTypeProductRepository() ), new OptionFieldRepository(), new TableAmazonProductRepository(), $display, $this->settings_repository(), $box_builder, $groups, $this->table_service() );
		$display_preview = new DisplayPreviewBuilder( $display, $this->settings_repository(), $box_builder, $box_html, $box_assets, plugin_dir_url( $this->file ) . 'assets/admin/images/', $icon_css, $display_html );
		$table_preview   = new TablePreview( $renderer, $display_html, $box_assets, $icon_css, $display );
		$shortcode       = new AffibloomShortcode(
			$renderer,
			$box_html,
			$display_html,
			new AiTextService( new OptionAiTextRepository() )
		);
		// The render-display ability draws through its own shortcode and block, built anew for each draw: the page's
		// `[affibloom]` count (the default anchors' numbers) is neither read nor moved by an agent's render (Task AG15).
		$fresh_shortcode = static fn(): AffibloomShortcode => new AffibloomShortcode( $renderer, $box_html, $display_html, new AiTextService( new OptionAiTextRepository() ) );
		// The schema panel, the head's JSON-LD and the get-schema-preview ability read one service (Task AG16).
		$editor_schema    = new EditorSchema( new PostTypeProductRepository(), new TableAmazonProductRepository(), new RepointResolver( new PostTypeProductRepository() ), fn( Product $product ): string => $box_builder->picture( $product, $this->settings_repository()->get() ) );
		$display_renderer = new DisplayRenderer(
			$this->shortcode_codec(),
			function ( array $attributes ) use ( $fresh_shortcode, $display, $box_builder, $box_html, $groups ): string {
				$block = new ProductBoxBlock( plugin_dir_path( $this->file ) . 'build/product-box', new RepointResolver( new PostTypeProductRepository() ), $display, $this->settings_repository(), $box_builder, $box_html, new PostTypeProductRepository(), new OptionFieldRepository(), new TableAmazonProductRepository(), $fresh_shortcode(), $groups );
				$type  = WP_Block_Type_Registry::get_instance()->get_registered( ProductBoxBlock::NAME );

				return $block->render( null === $type ? $attributes : $type->prepare_attributes_for_render( $attributes ) );
			},
			static fn( array|string $attributes ): string => $fresh_shortcode()->render( $attributes ),
			static fn( bool $table ): array => PreviewFrame::of( $box_assets, $icon_css, $display->current()->advanced(), $table )
		);
		// The Extension adapter for products: the helper plugins' API and the migration abilities (Task AG53) use this one.
		$product_access = new ProductAccess( $products, new PostTypeProductRepository(), ( new WpPostDates() )->set( ... ), ( new WpPostDates() )->get( ... ) );
		// The same for the Amazon data, the link issues, the clicks and the link index's original links (Task AG54).
		$amazon_access      = new AmazonAccess( new TableAmazonProductRepository() );
		$issue_access       = new IssueAccess( new TableLinkIssueRepository(), new PostMetaAlertDismissals(), new PostTypeProductRepository() );
		$click_access       = new ClickAccess( new TableClickStore(), new PostTypeProductRepository() );
		$opportunity_access = new OpportunityAccess( new TableLinkLocationRepository() );
		// The same for comparison tables and the stored AI texts (Task AG55).
		$table_access = new TableAccess( new PostTypeTableRepository(), fn ( int $field ): bool => null !== $this->table_service()->field( $field ), new PostTypeProductRepository(), fn ( int $highest ) => $this->fields_service()->raise_floor( $highest ) );
		$ai_texts     = new AiTextService( new OptionAiTextRepository() );

		return array(
			new ProductPostType( Capabilities::PRODUCTS ),
			new GroupTaxonomy(),
			new ProductBoxBlock(
				// Built by `npm run build` (wp-scripts, Task 23A): block.json with the editor script and style.
				plugin_dir_path( $this->file ) . 'build/product-box',
				new RepointResolver( new PostTypeProductRepository() ),
				$display,
				$this->settings_repository(),
				$box_builder,
				$box_html,
				new PostTypeProductRepository(),
				new OptionFieldRepository(),
				new TableAmazonProductRepository(),
				$shortcode,
				$groups
			),
			$box_assets,
			new ProductPreviewController( $product_preview ),
			$click_js,
			new GaTag( plugin_dir_url( $this->file ), AFFIBLOOM_VERSION, plugin_basename( $this->file ), $this->settings_repository() ),
			new ClickRetentionCron( $this->run_now() ),
			new ClicksController( new ClickTracker( new PostTypeProductRepository(), new WpPostDirectory(), new TableClickStore(), new TransientRepeatGuard(), $this->settings_repository() ) ),
			new LocationPreviewController( $location_preview ),
			new DisplayPreviewController( $display_preview ),
			$shortcode,
			new DisplayPreloadFilter( new DisplayPreload( new PostTypeProductRepository(), new TableAmazonProductRepository() ) ),
			new WidgetShortcodes(),
			new RevisionLimit( $this->settings_repository() ),
			new KadenceFaqSchema(),
			$cloaked,
			$link_filter,
			$sitestripe_fil,
			new SchemaMarkup( new RepointResolver( new PostTypeProductRepository() ), new PostTypeProductRepository(), new TableAmazonProductRepository(), $this->settings_repository(), $box_builder, $editor_schema ),
			// F37 R31-R35 (Task TL6): Affibloom's capabilities for the roles the Permissions setting allows.
			new PermissionCaps( $this->settings_repository() ),
			new AdminMenu(
				$this->navigation(),
				new DashboardScreen( $this->template(), $products, $per_page, $views, $notice, $groups, $this->public_links(), $this->link_issue_query(), $this->location_counts(), $this->click_report(), $this->opportunity_service(), new OptionTourState() ),
				new ProductScreen( $this->template(), $products, $display, $choices, $settings, $fields, $notice, $groups, $data, $this->public_links(), $variants, $this->link_issue_query(), $this->location_service(), $this->location_counts(), $this->opportunity_service() ),
				new SettingsScreen(
					$this->template(),
					$settings,
					new DisplayScreen( $this->template(), $display, $settings, $notice, $choices ),
					$notice,
					$detection,
					$amazon,
					$this->link_index_status(),
					$this->amazon_import_status(),
					new IndexPostsUsingAffibloom()
				),
				new GroupsScreen( $this->template(), $groups, $notice ),
				new GroupScreen( $this->template(), $groups, $notice ),
				new FieldsScreen( $this->template(), $fields, $notice ),
				new FieldScreen( $this->template(), $fields, $notice ),
				new OpportunitiesScreen( $this->template(), $this->opportunity_service(), $this->intro_boxes(), $products, $this->content_export() ),
				new TablesScreen( $this->template(), $this->table_service(), $notice ),
				new TableScreen( $this->template(), $this->table_service(), $choices ),
				new LogsScreen( $this->template(), $settings, $this->file_log(), $notice ),
				new DbStatusScreen( $this->template(), $settings, new TableSetup( new AffibloomTables() ) ),
				new SetupScreen( $this->template(), $settings, $display, $choices, $amazon ),
				$extensions
			),
			// Phase A (Task AG2): Affibloom's abilities for AI agents.
			new AbilitiesModule(
				( new AbilityCatalogFactory(
					system_status: fn() => $this->system_status(),
					groups: static fn() => $groups,
					fields: static fn() => $fields,
					product_lookup: fn(): ProductLookup => $this->product_lookup(),
					product_view: fn(): ProductView => $this->product_view(),
					locations: fn(): LocationService => $this->location_service(),
					bulk_add: static fn(): BulkAddService => $bulk,
					product_preview: static fn(): ProductPreviewBuilder => $ability_preview,
					dashboard: fn(): DashboardQuery => $this->dashboard_query(),
					hidden_hosts: static fn(): HiddenHosts => $hidden_hosts(),
					click_report: fn(): ClickReport => $this->click_report(),
					imported_clicks: static fn(): ImportedClicks => new TableClickStore(),
					saved_views: fn(): SavedViewService => $this->saved_views(),
					job_board: fn(): JobBoard => $this->job_board(),
					issue_links_export: fn(): IssueLinksExport => $this->issue_links_export(),
					content_export: fn(): ContentExport => $this->content_export(),
					csv_builder: fn(): CsvBuilder => $this->csv_builder(),
					table_data: fn(): TableData => $this->table_data(),
					table_preview: static fn(): TablePreview => $table_preview,
					table_service: fn(): TableService => $this->table_service(),
					location_preview: static fn(): LocationPreviewBuilder => $location_preview,
					opportunities: fn(): OpportunityQueryBuilder => new OpportunityQueryBuilder( $this->opportunity_service() ),
					posts_using: static fn(): PostsUsingAffibloom => $posts_using,
					network_detection: fn(): NetworkDetection => $this->network_detection(),
					cloak_preview: fn(): CloakTargetPreview => $this->cloak_target_preview(),
					post_link_inspector: fn(): PostLinkInspector => new PostLinkInspector( $link_filter, $sitestripe_fil, $click_js, new BoxDetector(), $public_links, $this->settings_repository() ),
					shortcode_codec: fn(): ShortcodeCodec => $this->shortcode_codec(),
					display_renderer: static fn(): DisplayRenderer => $display_renderer,
					editor_schema: static fn(): EditorSchema => $editor_schema,
					settings: static fn(): SettingsService => $settings,
					display: static fn(): DisplaySettingsService => $display,
					display_preview: static fn(): DisplayPreviewBuilder => $display_preview,
					icons: static fn(): IconChoices => $choices,
					link_index_status: fn(): LinkIndexStatus => $this->link_index_status(),
					log_reader: fn(): LogReader => new LogReader( $this->file_log() ),
					amazon_status: fn(): AmazonStatus => $this->amazon_status(),
					product_save: fn(): ProductSave => new ProductSave( $products, $groups, static fn( string $slug ): ?array => ( new WpSlugConflicts() )->used_by( $slug ), $this->offline_product_service() ),
					amazon_quota: fn(): GuardedCatalog => $this->catalog(),
					product_add: fn(): ProductAdd => new ProductAdd( $products, $search, $this->file_log() ),
					product_service: static fn(): ProductService => $products,
					product_restore: static fn(): ProductRestore => new ProductRestore( new PostTypeProductRepository() ),
					variant_service: static fn(): VariantService => $variants,
					alert_dismissal: fn(): AlertDismissal => $this->alert_dismissal(),
					opportunity_service: fn(): OpportunityService => $this->opportunity_service(),
					auto_detect_run: fn(): AutoDetectRun => $this->auto_detect_run( $products ),
					link_checks: fn(): LinkCheckService => $this->link_checks(),
					due_jobs_run: fn(): DueJobsRun => $this->due_jobs_run(),
					amazon_search: static fn(): AmazonSearchService => $search,
					amazon_lookup: static fn(): AmazonLookup => $lookup,
					amazon_data: static fn(): AmazonDataService => $data,
					bulk_sync: fn(): BulkSyncService => $this->bulk_sync(),
					amazon_credentials: static fn(): CredentialsService => $amazon,
					settings_save: static fn(): SettingsSave => new SettingsSave( $settings, $display, $amazon, $genius ),
					link_defaults: static fn(): LinkDefaultsService => new LinkDefaultsService( new PostTypeProductRepository() ),
					link_index_rebuild: fn(): LinkIndexRebuild => $this->link_index_rebuild(),
					icon_service: static fn(): IconService => $icons,
					run_now: fn(): RunNow => $this->run_now(),
					table_setup: static fn(): TableSetup => new TableSetup( new AffibloomTables() ),
					upgrader: static fn(): Upgrader => $upgrader,
					amazon_import: fn(): AmazonImportStatusService => $this->amazon_import_status(),
					sitestripe_notice: static fn(): SiteStripeState => new SiteStripeState(),
					intro_boxes: fn(): IntroBoxes => $this->intro_boxes(),
					tour_state: static fn(): TourState => new OptionTourState(),
					setup_state: static fn(): SetupState => new SetupState( new OptionSetupFlag() ),
					guide_path: fn(): string => plugin_dir_path( $this->file ) . 'src/Interface/Abilities/guide.md',
					product_access: static fn(): ProductAccess => $product_access,
					product_repository: static fn(): ProductRepository => new PostTypeProductRepository(),
					amazon_access: static fn(): AmazonAccess => $amazon_access,
					issue_access: static fn(): IssueAccess => $issue_access,
					click_access: static fn(): ClickAccess => $click_access,
					opportunity_access: static fn(): OpportunityAccess => $opportunity_access,
					table_access: static fn(): TableAccess => $table_access,
					ai_texts: static fn(): AiTextService => $ai_texts,
				) )->create(),
				new AbilityRunner(
					new AgentLog(
						$this->file_log(),
						static function (): string {
							$login = (string) wp_get_current_user()->user_login; // False when nobody is logged in.
							return '' === $login ? 'unknown' : $login;
						},
						static fn(): bool => is_user_logged_in()
					),
					fn(): RateGuard => new RateGuard( $this->catalog(), $this->job_slots() )
				)
			),
			// Task LM1: helper plugins get the extension API on plugins_loaded.
			new ReadyAction( new Api( AFFIBLOOM_VERSION, $this->navigation(), $extensions, $product_access, new SettingsAccess( $settings ), new DisplayAccess( $display ), new FieldAccess( $fields ), new GroupAccess( $groups ), $amazon_access, new ViewAccess( $views, new OptionTourState(), $this->bulk_sync(), SiteStripeNotice::dismissed( ... ), SiteStripeNotice::dismiss( ... ) ), new VariantAccess( $variants, new PostTypeProductRepository() ), $issue_access, $table_access, $opportunity_access, new BlockAccess( $groups, $this->shortcode_codec() ), new AiTextAccess( $ai_texts ), $click_access ) ),
			// F38 N1, D13 (Tasks ON6, ON7): the wizard opens by itself once on a new site, and Go to Dashboard ends it.
			new SetupRedirect( new SetupState( new OptionSetupFlag() ) ),
			new SetupController( new SetupState( new OptionSetupFlag() ) ),
			// F38 R62 (Task ON8): Done or Skip ends the Dashboard tour for every user.
			new TourController( new OptionTourState() ),
			// F37 R5, R12 (Task TL4): SQL errors on Affibloom's tables logged, and the tables repaired when one is out of date.
			new SqlErrorWatch( new TableRepair( new AffibloomTables(), new OptionRepairState(), $this->file_log(), static fn(): int => time() ) ),
			// F37 R3-R6 (Task TL3): the events of the index, the link check and the product save written to the logs.
			new LogHooks( $this->file_log(), $this->run_now() ),
			new AdminAssets( plugin_dir_url( $this->file ), AFFIBLOOM_VERSION ),
			// F38 R65-R72 (Task ON9): Ctrl+Shift+L opens "Search links" on Affibloom's screens and the posts' editors.
			new CommandPalette( $this->template(), plugin_dir_url( $this->file ), AFFIBLOOM_VERSION ),
			$editor_assets,
			new ClassicButton( plugin_dir_url( $this->file ), AFFIBLOOM_VERSION ),
			// F22 N1-B (Task O10): "Edit in post" opens the editor with the link selected.
			new LocationSelector( new TableLinkLocationRepository(), plugin_dir_url( $this->file ), AFFIBLOOM_VERSION ),
			// F35 R12, D3 (Task C2B): network links recorded when a post is indexed.
			new AutoDetectHooks( $this->affiliate_detector( $products ), $this->settings_repository() ),
			// F35 R27, D16 (Task AM6): partner tags found in posts join the whitelist.
			new TrackingIdHooks( new TrackingIdLearning( $this->settings_repository() ) ),
			// F35 R13, D5 (Task C2C): products for detected links, in the background.
			new AutoDetectCron( $this->auto_detect_run( $products ), $this->settings_repository() ),
			// F35 R24, R25, D11 (Task AM1): products for the Amazon links in posts, every five minutes while on.
			new AmazonImportCron( new AmazonImportSchedule(), $this->run_now(), $this->settings_repository() ),
			new ElementorWidget( plugin_dir_path( $this->file ), plugin_dir_url( $this->file ), AFFIBLOOM_VERSION, $editor_assets, $box_assets ),
			new EditorController( new PostTypeProductRepository(), new TableAmazonProductRepository(), $fields, $groups, $this->shortcode_codec(), $editor_schema ),
			new AmazonController( $amazon, $data, $this->bulk_sync(), $search ),
			new SettingsRestController( new LinkDefaultsService( new PostTypeProductRepository() ), $settings, $display, $amazon, $genius, $this->template() ),
			new HelpTips( $settings ),
			new ProductsController( $products, new ProductResource( $this->public_links() ), $groups, $search, new WpSlugConflicts() ),
			new BulkAddController( $bulk ),
			new VariantsController( $products, $variants, $this->template() ),
			new OpportunitiesController( $this->opportunity_service(), $this->intro_boxes(), $this->template(), $this->content_export() ),
			new AmazonImportController( $this->amazon_import_status(), $this->template() ),
			// F25 (Task T1): comparison tables, stored as posts; the list's route.
			new TablePostType( Capabilities::PRODUCTS ),
			// F25 R60, D15 (Task T17): a product deleted for good leaves its tables.
			new TableProductHooks( $this->table_service() ),
			new TablesController( $this->table_service(), $this->template(), $table_preview, $choices, $this->table_data() ),
			new ContentExportController( $this->content_export() ),
			new LocationsController( $products, $this->location_service(), $this->template() ),
			new ProductLinkSearch( $this->public_links(), new PostTypeProductRepository() ),
			new ClassicLinkSearch( new PostTypeProductRepository(), $this->public_links() ),
			new DashboardController( $products, $per_page, $views, $this->template(), $groups, $this->public_links(), $this->link_issue_query(), $this->location_counts(), $this->click_report(), $this->opportunity_service() ),
			new ProductsExportController( $products, $groups, new ProductResource( $this->public_links() ) ),
			new DashboardExportController( $this->issue_links_export(), $this->link_issue_query(), $groups ),
			new BulkAddCron( $bulk ),
			new AmazonBulkSyncCron( $this->bulk_sync() ),
			new GeniusCleanupCron( $this->run_now() ),
			new AmazonRefreshCron( $this->price_refresh() ),
			new IconsController( $icons, $choices, $this->template(), new IconUpload() ),
			new FieldsController( $fields, $this->template() ),
			new GroupsController( $groups, $this->template() ),
			new LinkIndexController( $this->link_index_status(), $this->link_index_rebuild() ),
			new JobsController(
				$this->job_board(),
				$this->due_jobs(),
				new WpCronHealth()
			),
			new ProductFieldsController( $fields, $this->template() ),
			$icon_css,
			$this->upgrade_hooks(),
			new UpgradeCommand( $upgrader ),
			new AmazonCommand( $lookup ),
			new LinksCommand( $this->link_index_rebuild(), new TableLinkLocationRepository(), new OptionLinkIndexState(), $this->networks() ),
			new LinkIndexHooks( $this->link_indexer(), new TableLinkLocationRepository(), $this->host_query() ),
			new LinkIndexCron( $this->link_index_rebuild(), new OptionLinkIndexState(), new WpCronBackgroundJob( LinkIndexCron::BATCH ), $this->settings_repository(), $this->run_now() ),
			new LinkCheckCron( $this->link_checks(), new WpCronBackgroundJob( LinkCheckCron::BATCH ), $this->run_now() ),
			new CheckLinksCommand( $this->link_checks(), new PostTypeProductRepository() ),
			$this->broken_links_notice(),
			new ProductAlertsController( $this->alert_dismissal(), new PostTypeProductRepository() ),
			new ForeignNotices( $this->navigation() ),
		);
	}

	/**
	 * "N product links look broken." (F11 D20, Task 32B): one instance, a notice provider and a module.
	 */
	private function broken_links_notice(): BrokenLinksNotice {
		$this->broken_links_notice ??= new BrokenLinksNotice( $this->link_issue_query() );

		return $this->broken_links_notice;
	}

	/**
	 * The guarded bodies of the background jobs (the Amazon import, the link check and link index batches, the link index's
	 * daily pass, the geni.us clean-up) and the two clean-ups: one instance, for the cron handlers and the abilities that run
	 * one now (Phase A, Task AG50). Its locks are the handlers' own options, so a pass by hand and a cron run exclude each other.
	 */
	private function run_now(): RunNow {
		$this->run_now ??= new RunNow(
			$this->settings_repository(),
			$this->cpu_guard(),
			$this->job_slots(),
			new WpQueuedEvents(),
			new AmazonImport( new TableLinkLocationRepository(), $this->product_service(), new PostTypeProductRepository(), new AmazonShortLinks( new TableAmazonShortLinkRepository(), new LinkResolver( new WpPageFetcher() ) ), new TrackingIdLearning( $this->settings_repository() ) ),
			new OptionLock( 'affibloom_amazon_import_lock', 5 * 60 ),
			new OptionAmazonImportState( AmazonImportCron::STATE ),
			$this->price_refresh(),
			$this->link_checks(),
			new OptionLock( 'affibloom_link_check_lock', 60 ),
			new OptionCheckPass(),
			$this->link_index_rebuild(),
			new OptionLinkIndexState(),
			new OptionLock( 'affibloom_link_index_lock', 60 ),
			new WpCronBackgroundJob( LinkIndexCron::BATCH ),
			new GeniusCleanupService( new PostTypeProductRepository(), $this->product_service(), new WpCronGeniusCleanupSchedule( GeniusCleanupCron::HOOK ) ),
			new WpCronGeniusCleanupSchedule( GeniusCleanupCron::HOOK ),
			new OptionLock( 'affibloom_genius_cleanup_lock', 5 * 60 ),
			static function ( int $before ): void {
				wp_schedule_single_event( time() + CpuGuard::BUSY_WAIT, GeniusCleanupCron::HOOK, array( $before ) );
			},
			new ClickRetention( new TableClickStore() ),
			new TableClickStore(),
			$this->file_log(),
			LinkIndexCron::BATCH,
			GeniusCleanupCron::HOOK,
			static fn(): string => (string) wp_date( 'Y-m-d' ),
			static fn(): int => time()
		);

		return $this->run_now;
	}

	/**
	 * Whether a background batch waits for a busy server (Task 32C; F21 D12).
	 */
	private function cpu_guard(): CpuGuard {
		$cpu = new CpuLoad();

		return new CpuGuard( static fn(): ?float => $cpu->percent(), $this->settings_repository() );
	}

	/**
	 * Processes Execute Limit's two slots (Task 32C).
	 */
	private function job_slots(): JobSlots {
		return new JobSlots( array( new OptionLock( 'affibloom_job_slot_1', 5 * 60 ), new OptionLock( 'affibloom_job_slot_2', 5 * 60 ) ), $this->settings_repository() );
	}

	/**
	 * The Locations column's counts and clock (F12 L1-L3; Task 36A).
	 */
	private function location_counts(): LocationCounts {
		$this->location_counts ??= new LocationCounts( new TableLinkLocationRepository(), new OptionLinkIndexState() );

		return $this->location_counts;
	}

	/**
	 * The clicks of the last 30 days, as the Dashboard, the product page and the abilities read them.
	 */
	private function click_report(): ClickReport {
		$this->click_report ??= new ClickReport( new TableClickStore() );

		return $this->click_report;
	}

	/**
	 * This editor's saved views.
	 */
	private function saved_views(): SavedViewService {
		$this->saved_views ??= new SavedViewService( new UserMetaSavedViewRepository() );

		return $this->saved_views;
	}

	/**
	 * How many products the Dashboard shows at a time, for this editor (it writes user meta; abilities never use it).
	 */
	private function per_page(): PerPage {
		$this->per_page ??= new PerPage();

		return $this->per_page;
	}

	/**
	 * The running background jobs, read from their stored state.
	 */
	private function job_board(): JobBoard {
		$this->job_board ??= new JobBoard(
			array(
				new BulkAddJobStatus( new OptionBulkRunRepository(), static fn(): int => time() ),
				new LinkIndexJobStatus( new OptionLinkIndexState() ),
				new LinkCheckJobStatus( new OptionCheckPass() ),
			)
		);

		return $this->job_board;
	}

	/**
	 * The Dashboard's list and summary, for the abilities (the screen and its route build the same from their services).
	 */
	private function dashboard_query(): DashboardQuery {
		return new DashboardQuery( $this->product_service(), $this->group_service(), $this->public_links()->of( ... ), $this->link_issue_query(), $this->location_counts(), $this->click_report(), $this->opportunity_service(), $this->job_board() );
	}

	/**
	 * The comparison tables (F25; Task T1).
	 */
	private function table_service(): TableService {
		$this->table_service ??= new TableService(
			new PostTypeTableRepository(),
			new IndexTableLocations(),
			new PostTypeProductRepository(),
			new TableValues( ( $this->public_links() )->for( ... ) ),
			$this->fields_service()->all( ... ),
			$this->group_service()
		);

		return $this->table_service;
	}

	/**
	 * The tables as plain data, for the Table Locations route and the agents; a post the user may not read has no title there.
	 */
	private function table_data(): TableData {
		$this->table_data ??= new TableData( $this->table_service(), HostAccess::can_read( ... ), static fn( int $post ): bool => current_user_can( 'edit_post', $post ) );

		return $this->table_data;
	}


	/**
	 * The Amazon import's status and its notice (F35 R29-R35, D19; Task AM4).
	 */
	private function amazon_import_status(): AmazonImportStatusService {
		return new AmazonImportStatusService(
			new TableLinkLocationRepository(),
			new PostTypeProductRepository(),
			$this->settings_repository(),
			new UserMetaBannerDismissals( 'affibloom_amazon_import_dismissed' ),
			static fn(): array => (array) get_option( AmazonImportCron::STATE, array() ),
			static fn(): int => (int) get_option( OptionPluginState::ACTIVATED_AT, 0 )
		);
	}

	/**
	 * Detection and its products (F35; Tasks C2B, C2C).
	 *
	 * @param ProductService $products The add path.
	 */
	private function affiliate_detector( ProductService $products ): AffiliateDetector {
		return new AffiliateDetector( $this->networks(), new TableDetectedLinkRepository(), $products, new FailedLinks( new OptionFailureStore() ), new OptionRunCursor() );
	}

	/**
	 * One run of Auto-Detect (Task AG41): the cron's and the ability's, behind the same five-minute lock option.
	 *
	 * @param ProductService $products The add path.
	 */
	private function auto_detect_run( ProductService $products ): AutoDetectRun {
		return new AutoDetectRun( $this->affiliate_detector( $products ), new OptionLock( 'affibloom_auto_detect_lock', 5 * 60 ), $this->settings_repository() );
	}

	/**
	 * Which network a link belongs to (Phase A, Task AG19), over the registry below.
	 */
	private function network_detection(): NetworkDetection {
		$this->network_detection ??= new NetworkDetection( $this->networks() );

		return $this->network_detection;
	}

	/**
	 * Lasso's affiliate-network registry (F35 R2-R9, D2; Task C2A), read once from resources/networks.php.
	 */
	private function networks(): NetworkRegistry {
		if ( null === $this->networks ) {
			$this->networks = NetworkRegistry::from_array( require plugin_dir_path( $this->file ) . 'resources/networks.php' );
		}

		return $this->networks;
	}

	/**
	 * Content Opportunities' Export CSV (F22 R57-R61; Task O9).
	 */
	private function content_export(): ContentExport {
		$this->content_export ??= new ContentExport(
			new TableOpportunityRepository(),
			new PostContentSource( $this->host_query(), $this->settings_repository(), self::builders() ),
			static fn( int $id ): string => ProductScreen::url( $id )
		);

		return $this->content_export;
	}

	/**
	 * The broken and out-of-stock lists as rows (F11 R28; Task 31D; Phase A, Task AG18).
	 */
	private function issue_links_export(): IssueLinksExport {
		$groups                     = $this->group_service();
		$this->issue_links_export ??= new IssueLinksExport(
			new PostTypeProductRepository(),
			new TableLinkIssueRepository(),
			$this->fields_service(),
			static fn( array $ids ): array => array_map( static fn( array $named ): array => array_map( static fn( $group ): string => wp_specialchars_decode( $group->name, ENT_QUOTES ), $named ), $groups->for_products( $ids ) ),
			static fn( array $ids ): array => ( new TableLinkLocationRepository() )->counts_for( $ids ),
			$this->link_issue_query()
		);

		return $this->issue_links_export;
	}

	/**
	 * The products export's rows, for the export-data ability (the download builds the same from its own services).
	 */
	private function csv_builder(): CsvBuilder {
		$this->csv_builder ??= new CsvBuilder( $this->product_service(), $this->group_service(), ( new ProductResource( $this->public_links() ) )->full( ... ) );

		return $this->csv_builder;
	}

	/**
	 * The Opportunities lists (F22; Task O1).
	 */
	private function opportunity_service(): OpportunityService {
		$this->opportunity_service ??= new OpportunityService( new TableOpportunityRepository(), new TableLinkLocationRepository(), new PostTypeProductRepository(), fn( int $host ): ?array => $this->link_indexer()->index( $host ) );

		return $this->opportunity_service;
	}

	/**
	 * The Opportunities screens' intro boxes (F22 D8; Task O1).
	 */
	private function intro_boxes(): IntroBoxes {
		return new IntroBoxes( $this->settings_repository() );
	}

	/**
	 * The product page's Locations tab and its route (F12; Task 36B).
	 */
	private function location_service(): LocationService {
		$this->location_service ??= new LocationService( new TableLinkLocationRepository(), $this->click_report(), HostAccess::can_read( ... ) );

		return $this->location_service;
	}

	/**
	 * Link health as the screens read it (F11, Task 31A).
	 */
	private function link_issue_query(): LinkIssueQuery {
		$this->link_issue_query ??= new LinkIssueQuery(
			new TableLinkIssueRepository(),
			$this->settings_repository(),
			static fn(): DateTimeImmutable => new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ),
			new PostTypeProductRepository(),
			new CatalogProductCheck( new OptionCredentialsRepository(), $this->catalog() ),
			static fn(): int => (int) get_option( OptionPluginState::ACTIVATED_AT, 0 ),
			new PostMetaAlertDismissals()
		);
		return $this->link_issue_query;
	}

	/**
	 * Closing a product page's issue bar (Task AG33).
	 */
	private function alert_dismissal(): AlertDismissal {
		return new AlertDismissal( new PostMetaAlertDismissals(), new PostTypeProductRepository(), static fn(): int => time() );
	}

	/**
	 * Affibloom's due jobs, run inline where WP-Cron cannot (Task 32D).
	 */
	private function due_jobs(): DueJobs {
		return new DueJobs( new WpScheduledEvents(), self::cron_registry()->hooks(), $this->settings_repository() );
	}

	/**
	 * The answer of the run-due poll, for the run-due-jobs ability (Phase A, Task AG42); the REST route builds its own from the same parts.
	 */
	private function due_jobs_run(): DueJobsRun {
		return new DueJobsRun( $this->due_jobs(), ( new WpCronHealth() )->works( ... ) );
	}

	/**
	 * The daily link check (F11, Task 30A).
	 */
	private function link_checks(): LinkCheckService {
		return new LinkCheckService(
			new TableLinkIssueRepository(),
			new OptionCheckPass(),
			new HttpLinkStatusChecker(),
			new CatalogProductCheck( new OptionCredentialsRepository(), $this->catalog() ),
			new WpCronBackgroundJob( LinkCheckCron::BATCH ),
			$this->settings_repository(),
			static fn(): DateTimeImmutable => new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ),
			static function ( int $product_id, string $url, string $issue_type ): void {
				do_action( 'affibloom_link_issue_detected', $product_id, $url, $issue_type );
			}
		);
	}

	/**
	 * The link index's rebuild (F21, Task 35A): every indexed post through the indexer.
	 */
	private function link_index_rebuild(): LinkIndexRebuild {
		return new LinkIndexRebuild( $this->host_query(), $this->link_indexer(), new OptionLinkIndexState(), new WpCronBackgroundJob( LinkIndexCron::BATCH ), new TableLinkLocationRepository() );
	}

	/**
	 * The link indexer (F21, Tasks 35A-35C): a post's content, the scanner, the product and group lookups, and the
	 * event after each host is written.
	 */
	private function link_indexer(): LinkIndexer {
		if ( null !== $this->link_indexer ) {
			return $this->link_indexer;
		}
		$links = new ProductResolver( new PostTypeProductRepository(), new TableDetectedLinkRepository(), new TableAmazonShortLinkRepository() );

		$this->link_indexer = new LinkIndexer(
			new PostContentSource( $this->host_query(), $this->settings_repository(), self::builders() ),
			new WpLinkScanner( $this->settings_repository() ),
			$links,
			new DisplayResolver( new PostTypeProductRepository(), new TermGroupRepository(), $links, static fn( int $table ): bool => null !== ( new PostTypeTableRepository() )->get( $table ) ),
			new LinkClassifier( site_url() ),
			new TableLinkLocationRepository(),
			static function ( int $host, array $rows ): void {
				do_action( 'affibloom_link_index_indexed', $host, $rows );
			}
		);

		return $this->link_indexer;
	}

	/**
	 * The Link Index card's figures (F21 R51; Tasks 35G, 9J).
	 */
	private function link_index_status(): LinkIndexStatus {
		return new LinkIndexStatus( new OptionLinkIndexState(), new TableLinkLocationRepository() );
	}

	/**
	 * The posts the link index covers (F21 D6, D7; Task 35D's chosen types).
	 */
	private function host_query(): HostQuery {
		return new HostQuery( $this->settings_repository(), self::builders() );
	}

	/**
	 * The settings repository.
	 */
	private function settings_repository(): OptionSettingsRepository {
		$this->settings_repository ??= new OptionSettingsRepository();
		return $this->settings_repository;
	}

	/**
	 * The template renderer for templates/.
	 */
	private function template(): Template {
		$this->template ??= new Template( plugin_dir_path( $this->file ) . 'templates', $this->navigation(), $this->notice_board() );
		return $this->template;
	}

	/**
	 * The notices for the region under the header (F38 D8, D10), in this order: the update notice, a failed upgrade,
	 * then C1's (the bulk Amazon sync banner, the SiteStripe notice), then F21's while the link index builds (ON4). F11
	 * adds its provider here. A provider that fails is
	 * reported to the debug log.
	 */
	private function notice_board(): NoticeBoard {
		$this->notice_board ??= new NoticeBoard(
			array(
				new UpdateAvailableNotice( new PluginUpdates( plugin_basename( $this->file ) ) ),
				$this->upgrade_hooks(),
				new AmazonNotices( $this->bulk_sync() ),
				// F35 R30 (Task AM4): the Amazon import's progress.
				new AmazonImportNotice( $this->amazon_import_status() ),
				new SiteStripeNotice( $this->settings_repository() ),
				new LinkIndexBuildingNotice( new OptionLinkIndexState(), admin_url( 'admin.php?page=affibloom-settings&tab=general#affibloom-card-link-index' ) ),
				$this->broken_links_notice(),
			),
			static function ( Throwable $error ): void {
				wp_trigger_error( '', 'Affibloom skipped a notice: ' . $error->getMessage(), E_USER_WARNING );
			}
		);
		return $this->notice_board;
	}

	/**
	 * The upgrade's hooks, one instance: WordPress runs them, and the notice board reads their failure.
	 */
	private function upgrade_hooks(): UpgradeHooks {
		if ( null === $this->upgrade_hooks ) {
			$upgrader            = self::upgrader();
			$this->upgrade_hooks = new UpgradeHooks( $upgrader, self::lifecycle( $upgrader ) );
		}

		return $this->upgrade_hooks;
	}

	/**
	 * The screens in Lasso's order (F38 D1, D4). A screen's task adds its item here; Opportunities, Tables, Import and
	 * History join when their screens are built (F22, F25, F33, F34).
	 */
	private function navigation(): AdminNavigation {
		if ( null === $this->navigation ) {
			$this->navigation = new AdminNavigation();
			$this->navigation->register( new NavItem( 'dashboard', AdminMenu::SLUG, static fn (): string => __( 'Dashboard', 'affibloom' ), 'home', Capabilities::PRODUCTS, array( ProductScreen::SLUG ) ) );
			$this->navigation->register( new NavItem( 'opportunities', OpportunitiesScreen::SLUG, static fn (): string => __( 'Opportunities', 'affibloom' ), 'bulb', Capabilities::PRODUCTS ) );
			$this->navigation->register( new NavItem( 'tables', TablesScreen::SLUG, static fn (): string => __( 'Tables', 'affibloom' ), 'table', Capabilities::PRODUCTS, array( TablesScreen::TABLE_SLUG ) ) );
			$this->navigation->register( new NavItem( 'groups', GroupsScreen::SLUG, static fn (): string => __( 'Groups', 'affibloom' ), 'layers', Capabilities::PRODUCTS, array( GroupScreen::SLUG ) ) );
			// A menu item only: Lasso's header has no Fields tab (F26 D13).
			$this->navigation->register( new NavItem( 'fields', FieldsScreen::SLUG, static fn (): string => __( 'Fields', 'affibloom' ), 'list', Capabilities::PRODUCTS, array( FieldScreen::SLUG ) ) );
			$this->navigation->register( new NavItem( 'settings', SettingsScreen::SLUG, static fn (): string => __( 'Settings', 'affibloom' ), 'settings', Capabilities::SETTINGS, array( LogsScreen::SLUG, DbStatusScreen::SLUG, SetupScreen::SLUG ) ) );
		}

		return $this->navigation;
	}
}
