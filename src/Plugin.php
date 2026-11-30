<?php
/**
 * Plugin bootstrap and service wiring.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio;

use FGSyncOblio\Abilities\Abilities;
use FGSyncOblio\Abilities\DocumentPreview;
use FGSyncOblio\Abilities\StatusReport;
use FGSyncOblio\Abilities\VatSetupReport;
use FGSyncOblio\Admin\AdminBarStatus;
use FGSyncOblio\Admin\AdminBarToggle;
use FGSyncOblio\Admin\BulkActions;
use FGSyncOblio\Admin\ConnectionTest;
use FGSyncOblio\Admin\EuVatImportAction;
use FGSyncOblio\Admin\ImportAction;
use FGSyncOblio\Admin\LegacyNotice;
use FGSyncOblio\Admin\LogReader;
use FGSyncOblio\Admin\LogTailAction;
use FGSyncOblio\Admin\NomenclatureCache;
use FGSyncOblio\Admin\OrderActions;
use FGSyncOblio\Admin\OrderListColumn;
use FGSyncOblio\Admin\OrderListFilter;
use FGSyncOblio\Admin\OrderMetaBox;
use FGSyncOblio\Admin\Privacy;
use FGSyncOblio\Admin\ProductFields;
use FGSyncOblio\Admin\QueueStatus;
use FGSyncOblio\Admin\SettingsPage;
use FGSyncOblio\Admin\SettingsShortcut;
use FGSyncOblio\Admin\ShippingTaxCheck;
use FGSyncOblio\Admin\StatusPanel;
use FGSyncOblio\Admin\StockSyncAction;
use FGSyncOblio\Admin\UpdateChecker;
use FGSyncOblio\Admin\VatCategoryCheck;
use FGSyncOblio\Api\ClientFactory;
use FGSyncOblio\Compat\OrderStore;
use FGSyncOblio\Frontend\AccountInvoices;
use FGSyncOblio\Legacy\Importer;
use FGSyncOblio\Extensibility\HookInspector;
use FGSyncOblio\Extensibility\HookRegistry;
use FGSyncOblio\Customer\BuyerResolver;
use FGSyncOblio\Document\DocumentService;
use FGSyncOblio\Document\EmailButton;
use FGSyncOblio\Document\InvoiceBuilder;
use FGSyncOblio\Document\InvoiceEmailer;
use FGSyncOblio\Document\LifecyclePolicy;
use FGSyncOblio\Document\Mapper\ClientMapper;
use FGSyncOblio\Document\Mapper\CollectMapper;
use FGSyncOblio\Document\Mapper\LineItemMapper;
use FGSyncOblio\Document\Mapper\ShippingFeeMapper;
use FGSyncOblio\Document\VatCategories;
use FGSyncOblio\Document\ZeroValueDocuments;
use FGSyncOblio\Queue\AutoIssue;
use FGSyncOblio\Queue\Jobs\GenerateDocument;
use FGSyncOblio\Queue\Jobs\GenerateRefund;
use FGSyncOblio\Queue\Reconciler;
use FGSyncOblio\Queue\ScheduleGuard;
use FGSyncOblio\Queue\Scheduler;
use FGSyncOblio\Queue\Jobs\StockSyncBatch;
use FGSyncOblio\Refund\RefundAutoIssue;
use FGSyncOblio\Order\RegularPriceSnapshot;
use FGSyncOblio\Refund\RefundService;
use FGSyncOblio\Returns\ReturnsIntegration;
use FGSyncOblio\Stock\LocationAggregator;
use FGSyncOblio\Stock\ProductUpdater;
use FGSyncOblio\Stock\StockReservations;
use FGSyncOblio\Stock\StockSyncCoordinator;
use FGSyncOblio\Support\Container;
use FGSyncOblio\Support\Encryption;
use FGSyncOblio\Support\ConnectionHealth;
use FGSyncOblio\Support\Logger;
use FGSyncOblio\Support\RateLimiter;
use FGSyncOblio\Support\Settings;
use FGSyncOblio\Tax\EuVatRateImporter;
use FGSyncOblio\Tax\WooTaxRateStore;
final class Plugin {

	private static ?Plugin $instance = null;

	private Container $container;

	private bool $booted = false;

	private function __construct() {
		$this->container = new Container();
		$this->register_services();
	}

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function container(): Container {
		return $this->container;
	}

	public function get( string $id ): object {
		return $this->container->get( $id );
	}

	private function register_services(): void {
		$container = $this->container;

		$container->set(
			Settings::class,
			static fn (): Settings => new Settings()
		);

		$container->set(
			Logger::class,
			static fn (): Logger => new Logger()
		);

		$container->set(
			Encryption::class,
			static fn (): Encryption => new Encryption()
		);

		$container->set(
			RateLimiter::class,
			static fn (): RateLimiter => new RateLimiter()
		);

		$container->set(
			OrderStore::class,
			static fn (): OrderStore => new OrderStore()
		);

		$container->set( ConnectionHealth::class, static fn (): ConnectionHealth => new ConnectionHealth() );

		$container->set(
			ClientFactory::class,
			static fn ( Container $container ): ClientFactory => new ClientFactory(
				$container->get( Settings::class ),
				$container->get( Encryption::class ),
				$container->get( Logger::class ),
				$container->get( ConnectionHealth::class ),
				$container->get( RateLimiter::class )
			)
		);

		$container->set( BuyerResolver::class, static fn (): BuyerResolver => new BuyerResolver() );
		$container->set( ClientMapper::class, static fn ( Container $container ): ClientMapper => new ClientMapper( $container->get( BuyerResolver::class ) ) );
		$container->set( LineItemMapper::class, static fn ( Container $container ): LineItemMapper => new LineItemMapper( $container->get( Settings::class ) ) );
		$container->set( ShippingFeeMapper::class, static fn (): ShippingFeeMapper => new ShippingFeeMapper() );
		$container->set(
			VatCategories::class,
			static fn ( Container $container ): VatCategories => new VatCategories(
				$container->get( ClientFactory::class ),
				$container->get( Settings::class ),
				$container->get( Logger::class )
			)
		);
		$container->set( CollectMapper::class, static fn ( Container $container ): CollectMapper => new CollectMapper( $container->get( Settings::class ) ) );
		$container->set( LifecyclePolicy::class, static fn ( Container $container ): LifecyclePolicy => new LifecyclePolicy( $container->get( Settings::class ) ) );
		$container->set( ZeroValueDocuments::class, static fn ( Container $container ): ZeroValueDocuments => new ZeroValueDocuments( $container->get( Settings::class ) ) );
		$container->set(
			InvoiceEmailer::class,
			static fn ( Container $container ): InvoiceEmailer => new InvoiceEmailer(
				$container->get( Settings::class ),
				$container->get( Logger::class )
			)
		);
		$container->set(
			EmailButton::class,
			static fn ( Container $container ): EmailButton => new EmailButton(
				$container->get( Settings::class ),
				$container->get( DocumentService::class ),
				$container->get( Logger::class ),
				$container->get( RateLimiter::class ),
				$container->get( Scheduler::class )
			)
		);

		$container->set(
			InvoiceBuilder::class,
			static fn ( Container $container ): InvoiceBuilder => new InvoiceBuilder(
				$container->get( Settings::class ),
				$container->get( ClientMapper::class ),
				$container->get( LineItemMapper::class ),
				$container->get( ShippingFeeMapper::class ),
				$container->get( CollectMapper::class ),
				$container->get( VatCategories::class ),
				$container->get( ZeroValueDocuments::class )
			)
		);

		$container->set(
			DocumentService::class,
			static fn ( Container $container ): DocumentService => new DocumentService(
				$container->get( Settings::class ),
				$container->get( ClientFactory::class ),
				$container->get( InvoiceBuilder::class ),
				$container->get( LifecyclePolicy::class ),
				$container->get( InvoiceEmailer::class ),
				$container->get( Logger::class ),
				$container->get( OrderStore::class )
			)
		);

		$container->set( Scheduler::class, static fn (): Scheduler => new Scheduler() );

		$container->set(
			GenerateDocument::class,
			static fn ( Container $container ): GenerateDocument => new GenerateDocument(
				$container->get( DocumentService::class ),
				$container->get( OrderStore::class ),
				$container->get( Scheduler::class ),
				$container->get( Logger::class ),
				$container->get( RateLimiter::class )
			)
		);

		$container->set(
			AutoIssue::class,
			static fn ( Container $container ): AutoIssue => new AutoIssue(
				$container->get( Settings::class ),
				$container->get( Scheduler::class ),
				$container->get( OrderStore::class ),
				$container->get( DocumentService::class ),
				$container->get( RateLimiter::class ),
				$container->get( Logger::class )
			)
		);

		$container->set(
			Reconciler::class,
			static fn ( Container $container ): Reconciler => new Reconciler(
				$container->get( Settings::class ),
				$container->get( Scheduler::class ),
				$container->get( OrderStore::class ),
				$container->get( Logger::class )
			)
		);

		$container->set(
			ScheduleGuard::class,
			static fn ( Container $container ): ScheduleGuard => new ScheduleGuard(
				$container->get( Settings::class ),
				$container->get( Scheduler::class ),
				$container->get( Logger::class )
			)
		);

		$container->set(
			RefundService::class,
			static fn ( Container $container ): RefundService => new RefundService(
				$container->get( Settings::class ),
				$container->get( ClientFactory::class ),
				$container->get( OrderStore::class ),
				$container->get( Logger::class ),
				$container->get( LineItemMapper::class ),
				$container->get( ShippingFeeMapper::class ),
				$container->get( VatCategories::class )
			)
		);

		$container->set(
			GenerateRefund::class,
			static fn ( Container $container ): GenerateRefund => new GenerateRefund(
				$container->get( RefundService::class ),
				$container->get( OrderStore::class ),
				$container->get( Scheduler::class ),
				$container->get( Logger::class ),
				$container->get( RateLimiter::class )
			)
		);

		$container->set(
			RefundAutoIssue::class,
			static fn ( Container $container ): RefundAutoIssue => new RefundAutoIssue(
				$container->get( Settings::class ),
				$container->get( Scheduler::class ),
				$container->get( OrderStore::class ),
				$container->get( Logger::class )
			)
		);

		$container->set( LocationAggregator::class, static fn (): LocationAggregator => new LocationAggregator() );
		$container->set( ProductUpdater::class, static fn ( Container $container ): ProductUpdater => new ProductUpdater( $container->get( Logger::class ), $container->get( Settings::class ) ) );
		$container->set(
			StockReservations::class,
			static fn ( Container $container ): StockReservations => new StockReservations(
				$container->get( OrderStore::class ),
				$container->get( Logger::class )
			)
		);

		$container->set(
			StockSyncBatch::class,
			static fn ( Container $container ): StockSyncBatch => new StockSyncBatch(
				$container->get( Settings::class ),
				$container->get( ClientFactory::class ),
				$container->get( Scheduler::class ),
				$container->get( LocationAggregator::class ),
				$container->get( ProductUpdater::class ),
				$container->get( StockReservations::class ),
				$container->get( Logger::class )
			)
		);

		$container->set(
			StockSyncCoordinator::class,
			static fn ( Container $container ): StockSyncCoordinator => new StockSyncCoordinator(
				$container->get( Settings::class ),
				$container->get( Scheduler::class ),
				$container->get( StockReservations::class ),
				$container->get( Logger::class )
			)
		);

		$container->set( EuVatRateImporter::class, static fn (): EuVatRateImporter => new EuVatRateImporter( new WooTaxRateStore() ) );

		$container->set(
			EuVatImportAction::class,
			static fn ( Container $container ): EuVatImportAction => new EuVatImportAction(
				$container->get( EuVatRateImporter::class ),
				$container->get( Logger::class )
			)
		);

		$container->set( ShippingTaxCheck::class, static fn ( Container $container ): ShippingTaxCheck => new ShippingTaxCheck( $container->get( Settings::class ) ) );

		$container->set(
			VatCategoryCheck::class,
			static fn ( Container $container ): VatCategoryCheck => new VatCategoryCheck(
				$container->get( NomenclatureCache::class ),
				new WooTaxRateStore()
			)
		);

		$container->set(
			StockSyncAction::class,
			static fn ( Container $container ): StockSyncAction => new StockSyncAction(
				$container->get( StockSyncCoordinator::class ),
				$container->get( Settings::class )
			)
		);

		$container->set( SettingsShortcut::class, static fn (): SettingsShortcut => new SettingsShortcut() );
		$container->set( Privacy::class, static fn (): Privacy => new Privacy() );
		$container->set( LegacyNotice::class, static fn (): LegacyNotice => new LegacyNotice() );

		$container->set( HookRegistry::class, static fn (): HookRegistry => new HookRegistry() );
		$container->set( HookInspector::class, static fn ( Container $container ): HookInspector => new HookInspector( $container->get( HookRegistry::class ) ) );
		$container->set( LogReader::class, static fn (): LogReader => new LogReader() );
		$container->set( LogTailAction::class, static fn ( Container $container ): LogTailAction => new LogTailAction( $container->get( LogReader::class ) ) );
		$container->set( QueueStatus::class, static fn (): QueueStatus => new QueueStatus() );
		$container->set( UpdateChecker::class, static fn (): UpdateChecker => new UpdateChecker() );

		$container->set(
			NomenclatureCache::class,
			static fn ( Container $container ): NomenclatureCache => new NomenclatureCache(
				$container->get( ClientFactory::class ),
				$container->get( Settings::class ),
				$container->get( Logger::class ),
				$container->get( Scheduler::class )
			)
		);

		$container->set(
			StatusPanel::class,
			static fn ( Container $container ): StatusPanel => new StatusPanel(
				$container->get( Settings::class ),
				$container->get( LogReader::class ),
				$container->get( QueueStatus::class ),
				$container->get( UpdateChecker::class ),
				$container->get( HookInspector::class ),
				$container->get( ConnectionHealth::class ),
				$container->get( OrderStore::class )
			)
		);

		$container->set(
			AdminBarStatus::class,
			static fn ( Container $container ): AdminBarStatus => new AdminBarStatus(
				$container->get( Settings::class ),
				$container->get( ConnectionHealth::class ),
				$container->get( QueueStatus::class )
			)
		);

		$container->set(
			AdminBarToggle::class,
			static fn ( Container $container ): AdminBarToggle => new AdminBarToggle( $container->get( Settings::class ) )
		);

		$container->set(
			SettingsPage::class,
			static fn ( Container $container ): SettingsPage => new SettingsPage(
				$container->get( Settings::class ),
				$container->get( ClientFactory::class ),
				$container->get( NomenclatureCache::class ),
				$container->get( StatusPanel::class ),
				$container->get( HookRegistry::class ),
				$container->get( HookInspector::class ),
				$container->get( Logger::class ),
				$container->get( ConnectionTest::class )
			)
		);

		$container->set(
			OrderActions::class,
			static fn ( Container $container ): OrderActions => new OrderActions(
				$container->get( DocumentService::class ),
				$container->get( RefundService::class ),
				$container->get( OrderStore::class ),
				$container->get( Logger::class )
			)
		);
		$container->set( OrderMetaBox::class, static fn ( Container $container ): OrderMetaBox => new OrderMetaBox( $container->get( Settings::class ), $container->get( NomenclatureCache::class ), $container->get( ZeroValueDocuments::class ) ) );
		$container->set( ProductFields::class, static fn (): ProductFields => new ProductFields() );
		$container->set( RegularPriceSnapshot::class, static fn (): RegularPriceSnapshot => new RegularPriceSnapshot() );
		$container->set( OrderListColumn::class, static fn ( Container $container ): OrderListColumn => new OrderListColumn( $container->get( OrderStore::class ) ) );
		$container->set( OrderListFilter::class, static fn (): OrderListFilter => new OrderListFilter() );
		$container->set(
			BulkActions::class,
			static fn ( Container $container ): BulkActions => new BulkActions(
				$container->get( Settings::class ),
				$container->get( Scheduler::class ),
				$container->get( OrderStore::class ),
				$container->get( Logger::class )
			)
		);
		$container->set( AccountInvoices::class, static fn (): AccountInvoices => new AccountInvoices() );

		$container->set(
			Importer::class,
			static fn ( Container $container ): Importer => new Importer(
				$container->get( Settings::class ),
				$container->get( ClientFactory::class ),
				$container->get( Logger::class )
			)
		);
		$container->set( ImportAction::class, static fn ( Container $container ): ImportAction => new ImportAction( $container->get( Importer::class ), $container->get( HookInspector::class ), $container->get( Logger::class ) ) );

		$container->set(
			ReturnsIntegration::class,
			static fn ( Container $container ): ReturnsIntegration => new ReturnsIntegration(
				$container->get( Settings::class ),
				$container->get( RefundService::class ),
				$container->get( OrderStore::class ),
				$container->get( Logger::class )
			)
		);

		$container->set(
			Abilities::class,
			static fn ( Container $container ): Abilities => new Abilities(
				new StatusReport(
					$container->get( Settings::class ),
					$container->get( ConnectionHealth::class ),
					$container->get( QueueStatus::class ),
					$container->get( HookInspector::class ),
					$container->get( Importer::class )
				),
				new DocumentPreview( $container->get( Settings::class ), $container->get( InvoiceBuilder::class ), $container->get( LifecyclePolicy::class ) ),
				new VatSetupReport(
					$container->get( Settings::class ),
					new WooTaxRateStore(),
					$container->get( NomenclatureCache::class ),
					$container->get( ShippingTaxCheck::class ),
					$container->get( EuVatRateImporter::class )
				)
			)
		);

		$container->set(
			ConnectionTest::class,
			static fn ( Container $container ): ConnectionTest => new ConnectionTest(
				$container->get( ClientFactory::class ),
				$container->get( NomenclatureCache::class ),
				$container->get( Logger::class ),
				$container->get( Settings::class )
			)
		);
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$this->get( GenerateDocument::class )->register();
		$this->get( GenerateRefund::class )->register();
		$this->get( StockSyncBatch::class )->register();
		$this->get( AutoIssue::class )->register();
		$this->get( RefundAutoIssue::class )->register();
		$this->get( Reconciler::class )->register();
		$this->get( StockSyncCoordinator::class )->register();
		$this->get( StockReservations::class )->register();
		$this->get( AccountInvoices::class )->register();
		$this->get( ReturnsIntegration::class )->register();
		$this->get( EmailButton::class )->register();
		$this->get( RegularPriceSnapshot::class )->register();
		$this->get( ClientFactory::class )->register();
		$this->get( AdminBarStatus::class )->register();
		$this->get( ScheduleGuard::class )->register();

		$this->get( NomenclatureCache::class )->register();
		$this->register_abilities();

		if ( is_admin() ) {
			$this->get( SettingsPage::class )->register();
			$this->get( SettingsShortcut::class )->register();
			$this->get( Privacy::class )->register();
			$this->get( LegacyNotice::class )->register();
			$this->get( ConnectionTest::class )->register();
			$this->get( StockSyncAction::class )->register();
			$this->get( EuVatImportAction::class )->register();
			$this->get( VatCategoryCheck::class )->register();
			$this->get( ShippingTaxCheck::class )->register();
			$this->get( AdminBarToggle::class )->register();
			$this->get( LogTailAction::class )->register();
			$this->get( OrderActions::class )->register();
			$this->get( OrderMetaBox::class )->register();
			$this->get( ProductFields::class )->register();
			$this->get( OrderListColumn::class )->register();
			$this->get( OrderListFilter::class )->register();
			$this->get( BulkActions::class )->register();
			$this->get( ImportAction::class )->register();
		}

		do_action( 'oblio_fgwoo_booted', $this );
	}

	private function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( Abilities::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', fn () => $this->get( Abilities::class )->register() );
	}

	public function activate(): void {
		update_option( 'oblio_fgwoo_version', FGSYNC_OBLIO_VERSION );
		update_option( 'oblio_fgwoo_activated_at', time(), false );

		update_option( 'oblio_fgwoo_flush_rewrite', 1, false );
	}

	/**
	 * Action Scheduler's tables are per-site - a network-wide deactivation
	 * only runs this callback once, in whichever site's context WordPress
	 * happened to trigger it from, so a network-wide unschedule has to loop
	 * over every site itself instead of assuming WordPress already did.
	 *
	 * @param bool $network_wide Whether this is a network-wide deactivation.
	 */
	public function deactivate( bool $network_wide = false ): void {
		$this->unschedule_current_site();

		if ( ! $network_wide || ! is_multisite() ) {
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$blog_ids = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
		foreach ( (array) $blog_ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			$this->unschedule_current_site();
			restore_current_blog();
		}
	}

	private function unschedule_current_site(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Scheduler::GROUP );
			as_unschedule_all_actions( '', array(), 'oblio' );
		}
	}
}
