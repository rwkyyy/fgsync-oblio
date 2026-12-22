<?php
/**
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Tests\Unit;

use FGSyncOblio\Abilities\Abilities;
use FGSyncOblio\Abilities\DocumentPreview;
use FGSyncOblio\Abilities\StatusReport;
use FGSyncOblio\Abilities\VatSetupReport;
use FGSyncOblio\Admin\NomenclatureCache;
use FGSyncOblio\Admin\QueueStatus;
use FGSyncOblio\Admin\ShippingTaxCheck;
use FGSyncOblio\Api\ClientFactory;
use FGSyncOblio\Document\DocumentResult;
use FGSyncOblio\Document\InvoiceBuilder;
use FGSyncOblio\Document\LifecyclePolicy;
use FGSyncOblio\Document\Mapper\ClientMapper;
use FGSyncOblio\Document\Mapper\CollectMapper;
use FGSyncOblio\Document\Mapper\LineItemMapper;
use FGSyncOblio\Document\Mapper\ShippingFeeMapper;
use FGSyncOblio\Document\VatCategories;
use FGSyncOblio\Document\ZeroValueDocuments;
use FGSyncOblio\Extensibility\HookInspector;
use FGSyncOblio\Extensibility\HookRegistry;
use FGSyncOblio\Legacy\Importer;
use FGSyncOblio\Order\OrderMeta;
use FGSyncOblio\Queue\Scheduler;
use FGSyncOblio\Support\ConnectionHealth;
use FGSyncOblio\Support\Encryption;
use FGSyncOblio\Support\Logger;
use FGSyncOblio\Support\RateLimiter;
use FGSyncOblio\Support\Settings;
use FGSyncOblio\Tax\EuVatRateImporter;
use FGSyncOblio\Tax\EuVatRates;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WP_Error;

#[CoversClass( Abilities::class )]
#[CoversClass( StatusReport::class )]
#[CoversClass( DocumentPreview::class )]
#[CoversClass( VatSetupReport::class )]
final class AbilitiesTest extends TestCase {

	private Settings $settings;

	private InMemoryTaxRateStore $store;

	protected function setUp(): void {
		oblio_test_reset();
		oblio_test_seed_vat_categories();
		$GLOBALS['oblio_test_options']['woocommerce_calc_taxes'] = 'yes';
		$this->settings = new Settings();
		$this->settings->set( 'cif', 'RO123' );
		$this->settings->set( 'series_invoice', 'ADM' );
		$this->store = new InMemoryTaxRateStore();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_filter'] );
	}

	private function factory(): ClientFactory {
		return new ClientFactory( $this->settings, new Encryption(), new Logger(), new ConnectionHealth(), new RateLimiter( new InMemorySlotStore() ) );
	}

	private function status_report(): StatusReport {
		return new StatusReport( $this->settings, new ConnectionHealth(), new QueueStatus(), new HookInspector( new HookRegistry() ), new Importer( $this->settings, $this->factory(), new Logger() ) );
	}

	private function preview(): DocumentPreview {
		$builder = new InvoiceBuilder(
			$this->settings,
			new ClientMapper(),
			new LineItemMapper( $this->settings ),
			new ShippingFeeMapper(),
			new CollectMapper( $this->settings ),
			new VatCategories( $this->factory(), $this->settings, new Logger() ),
			new ZeroValueDocuments( $this->settings )
		);
		return new DocumentPreview( $this->settings, $builder, new LifecyclePolicy( $this->settings ) );
	}

	private function vat_setup_report(): VatSetupReport {
		$nomenclature = new NomenclatureCache( $this->factory(), $this->settings, new Logger(), new Scheduler() );
		return new VatSetupReport( $this->settings, $this->store, $nomenclature, new ShippingTaxCheck( $this->settings ), new EuVatRateImporter( $this->store ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function vat_setup(): array {
		return $this->vat_setup_report()->build();
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	private function definitions(): array {
		return ( new Abilities( $this->status_report(), $this->preview(), $this->vat_setup_report() ) )->definitions();
	}

	/**
	 * A book sold at 44 lei with the VAT WooCommerce recorded, plus untaxed shipping.
	 */
	private function book_order( float $line_tax ): WC_Order {
		$order = new WC_Order( 204128 );
		$order->set_items(
			array(
				new WC_Order_Item_Product(
					array( 'subtotal' => 44.0 - $line_tax, 'subtotal_tax' => $line_tax, 'total' => 44.0 - $line_tax, 'total_tax' => $line_tax ),
					new WC_Product( array( 'regular_price' => '44', 'price' => '44' ) )
				),
			)
		);
		$order->set_shipping_total( 15.0 );
		$order->set_total( 59.0 );
		$GLOBALS['oblio_test_orders'][204128] = $order;
		return $order;
	}

	private function base_rate( string $tax_class, float $rate, bool $shipping ): void {
		$this->store->base[ $tax_class ][] = array(
			'id'       => count( $this->store->base, COUNT_RECURSIVE ) + 1,
			'rate'     => $rate,
			'label'    => 'TVA',
			'shipping' => $shipping,
		);
	}

	public function test_three_read_only_abilities_that_accept_an_empty_object(): void {
		$definitions = $this->definitions();

		$this->assertSame( array( 'fgsync-oblio/get-status', 'fgsync-oblio/preview-document', 'fgsync-oblio/check-vat-setup' ), array_keys( $definitions ) );
		foreach ( $definitions as $name => $definition ) {
			$this->assertSame( Abilities::CATEGORY, $definition['category'], $name );
			$this->assertSame(
				array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				$definition['meta']['annotations'],
				$name
			);
			$this->assertTrue( $definition['meta']['show_in_rest'], $name );
			$this->assertSame( array( Abilities::class, 'can_manage' ), $definition['permission_callback'], $name );
			$this->assertFalse( $definition['input_schema']['additionalProperties'], $name );
		}
		$this->assertSame( array(), $definitions['fgsync-oblio/get-status']['input_schema']['default'] );
		$this->assertSame( array(), $definitions['fgsync-oblio/check-vat-setup']['input_schema']['default'] );
		$this->assertSame( array( 'order_id' ), $definitions['fgsync-oblio/preview-document']['input_schema']['required'] );
		$status = ( $definitions['fgsync-oblio/get-status']['execute_callback'] )( array() );
		$this->assertArrayHasKey( 'connection', $status );
		$this->assertSame( 'https://github.com/rwkyyy/fgsync-oblio/security/advisories/new', $status['support']['security'] );
		$this->assertSame( array_keys( $status['support'] ), array_keys( $definitions['fgsync-oblio/get-status']['output_schema']['properties']['support']['properties'] ) );
		$this->assertArrayHasKey( 'warnings', ( $definitions['fgsync-oblio/check-vat-setup']['execute_callback'] )( array() ) );
	}

	public function test_a_preview_of_a_missing_order_or_unknown_document_type_is_an_error(): void {
		$this->book_order( 4.36 );
		$preview = $this->definitions()['fgsync-oblio/preview-document']['execute_callback'];

		$this->assertSame( 'Order 404 not found.', $preview( array( 'order_id' => 404 ) )->get_error_message() );
		$this->assertInstanceOf( WP_Error::class, $preview( array( 'order_id' => 204128, 'document_type' => 'storno' ) ) );
	}

	public function test_a_preview_reads_use_stock_sent_as_text(): void {
		$this->book_order( 4.36 );
		$preview = $this->definitions()['fgsync-oblio/preview-document']['execute_callback'];

		$this->assertSame( 0, $preview( array( 'order_id' => '204128', 'use_stock' => 'false' ) )['payload']['useStock'] );
		$this->assertSame( 1, $preview( array( 'order_id' => '204128', 'use_stock' => 'true' ) )['payload']['useStock'] );
	}

	public function test_a_preview_runs_the_issue_checks_and_drops_a_proforma_issuing_would_delete(): void {
		$order = $this->book_order( 4.36 );
		$order->set_payment_method( 'stripe' );
		$order->date_paid = new \DateTime();
		$this->settings->set( 'series_proforma', 'PRF' );

		$this->assertStringStartsWith( 'Comanda a fost deja plătită online', $this->preview()->build( 204128, OrderMeta::TYPE_PROFORMA )['error'] );

		OrderMeta::save( $order, new DocumentResult( OrderMeta::TYPE_PROFORMA, 'PRF', '7', 'https://example.test/prf-7' ) );
		$this->assertSame( 'Proforma', $this->preview()->build( 204128, OrderMeta::TYPE_INVOICE )['payload']['referenceDocument']['type'] );

		$this->settings->set( 'proforma_on_invoice', LifecyclePolicy::ON_INVOICE_DELETE );
		$payload = $this->preview()->build( 204128, OrderMeta::TYPE_INVOICE )['payload'];
		$this->assertArrayNotHasKey( 'referenceDocument', $payload );
		$this->assertCount( 2, $payload['products'] );
	}

	public function test_status_leaves_out_credentials_and_company_identifiers(): void {
		$this->settings->set( 'email', 'owner@example.test' );
		$this->settings->set( 'invoice_issuer_name', 'Ion Popescu' );
		update_option( 'oblio_fgwoo_secret', 'top-secret' );

		$report = $this->status_report()->build();
		$json   = (string) wp_json_encode( $report );

		foreach ( array( 'email', 'secret', 'cif', 'invoice_issuer_name' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $report['settings'] );
		}
		foreach ( array( 'top-secret', 'owner@example.test', 'RO123', 'Ion Popescu' ) as $value ) {
			$this->assertStringNotContainsString( $value, $json );
		}
		$this->assertSame( 'SDD', $report['settings']['vat_untaxed_category'] );
		$this->assertSame( array( 'completed' ), $report['invoice_statuses'] );
		$this->assertNull( $report['legacy']['imported_at'] );
	}

	public function test_status_reports_old_plugin_data_and_code_left_on_its_hooks(): void {
		update_option( 'oblio_email', 'shop@example.test' );
		update_option( 'oblio_fgwoo_imported_at', 1793280480 );
		$GLOBALS['wp_filter']['woocommerce_oblio_invoice_data'] = (object) array( 'callbacks' => array( 10 => array( 'strtoupper' => array( 'function' => 'strtoupper' ) ) ) );

		$legacy = $this->status_report()->build()['legacy'];

		$this->assertTrue( $legacy['data_present'] );
		$this->assertSame( '2026-10-29T13:28:00+00:00', $legacy['imported_at'] );
		$this->assertSame( 'woocommerce_oblio_invoice_data', $legacy['old_hook_callbacks'][0]['hook'] );
		$this->assertSame( 'oblio_fgwoo_document_data', $legacy['old_hook_callbacks'][0]['replacement'] );
	}

	public function test_a_preview_shows_each_lines_vat_without_writing_to_the_order(): void {
		$order = $this->book_order( 7.64 );

		$preview = $this->preview()->build( 204128, OrderMeta::TYPE_INVOICE );

		$this->assertSame( '', $preview['error'] );
		$this->assertNull( $preview['issued'] );
		$this->assertSame( array( 'Normala', 'SDD' ), array_column( $preview['payload']['products'], 'vatName' ) );
		$this->assertSame( '', (string) $order->get_meta( OrderMeta::key( OrderMeta::TYPE_INVOICE, 'idempotency' ) ) );
	}

	public function test_a_preview_returns_why_the_document_cannot_be_built_and_what_is_already_issued(): void {
		$order = $this->book_order( 4.36 );
		OrderMeta::save( $order, new DocumentResult( OrderMeta::TYPE_INVOICE, 'ADM', '3113', 'https://example.test/adm-3113' ) );
		$this->settings->set( 'series_invoice', '' );

		$preview = $this->preview()->build( 204128, OrderMeta::TYPE_INVOICE );

		$this->assertNull( $preview['payload'] );
		$this->assertSame( 'Configurare incompletă: verifică Oblio → Setări.', $preview['error'] );
		$this->assertSame(
			array(
				'series' => 'ADM',
				'number' => '3113',
				'link'   => 'https://example.test/adm-3113',
			),
			$preview['issued']
		);
	}

	public function test_vat_setup_shows_each_class_rate_and_oblio_category_at_the_store_address(): void {
		$this->store->extra_classes = array( 'cota-redusa', 'zero' );
		$this->base_rate( '', 21.0, true );
		$this->base_rate( 'cota-redusa', 11.0, false );

		$report = $this->vat_setup();

		$this->assertSame(
			array(
				array( 'standard', 21.0, 'Normala' ),
				array( 'cota-redusa', 11.0, 'Redusa' ),
				array( 'zero', 0.0, 'SDD' ),
			),
			array_map( static fn ( array $row ): array => array( $row['class'], $row['rate'], $row['oblio_category'] ), $report['classes'] )
		);
		$this->assertTrue( $report['shipping']['taxed_at_base'] );
		$this->assertSame( array(), $report['warnings'] );
	}

	public function test_vat_setup_warns_about_a_rate_oblio_has_no_category_for(): void {
		$this->base_rate( '', 7.0, true );
		$this->store->add_row( 'RO', 7.0 );

		$report = $this->vat_setup();

		$this->assertSame( array( 'missing_oblio_category' ), array_column( $report['warnings'], 'code' ) );
		$this->assertSame( array( array( 'rate' => 7.0, 'countries' => array( 'RO' ) ) ), $report['missing_oblio_categories'] );

		$GLOBALS['oblio_test_transients'] = array();
		$this->assertSame( array( 'oblio_categories_unknown' ), array_column( $this->vat_setup()['warnings'], 'code' ) );
	}

	public function test_vat_setup_warns_about_untaxed_shipping_from_the_rows_and_recent_orders(): void {
		$this->store->extra_classes = array( 'cota-redusa' );
		$this->base_rate( '', 11.0, false );
		$this->base_rate( 'cota-redusa', 5.0, true );
		$GLOBALS['oblio_test_wc_orders_result'] = array( $this->book_order( 4.36 ) );

		$report = $this->vat_setup();

		$this->assertFalse( $report['shipping']['taxed_at_base'] );
		$this->assertSame( array( 'shipping_not_taxed_at_base', 'shipping_untaxed_orders' ), array_column( $report['warnings'], 'code' ) );
	}

	public function test_vat_setup_warns_when_the_eu_import_overrides_the_catch_all_row(): void {
		$this->base_rate( '', 21.0, true );
		$this->store->add_row( '', 11.0 );
		( new EuVatRateImporter( $this->store ) )->import( EuVatRates::bundled(), 'RO', 'TVA' );
		$state               = get_option( EuVatRateImporter::OPTION );
		$state['rows']['RO'] = $this->store->insert( 'RO', 21.0, 'TVA' );
		update_option( EuVatRateImporter::OPTION, $state );

		$warning = $this->vat_setup()['warnings'][0];

		$this->assertSame( 'eu_import_overrides_catch_all', $warning['code'] );
		$this->assertStringContainsString( 'added a RO row at 21%, which WooCommerce prefers over the shop\'s catch-all row at 11%', $warning['message'] );
	}

	public function test_vat_setup_has_nothing_to_check_while_taxes_are_off(): void {
		$GLOBALS['oblio_test_options']['woocommerce_calc_taxes'] = 'no';
		$this->base_rate( '', 21.0, false );

		$report = $this->vat_setup();

		$this->assertSame( array(), $report['classes'] );
		$this->assertSame( array(), $report['warnings'] );
		$this->assertSame( array(), $GLOBALS['oblio_test_wc_orders_calls'] );
	}
}
