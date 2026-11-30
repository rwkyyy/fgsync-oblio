<?php
/**
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Tests\Unit;

use FGSyncOblio\Admin\NomenclatureCache;
use FGSyncOblio\Admin\ShippingTaxCheck;
use FGSyncOblio\Admin\VatCategoryCheck;
use FGSyncOblio\Api\ClientFactory;
use FGSyncOblio\Queue\Scheduler;
use FGSyncOblio\Support\ConnectionHealth;
use FGSyncOblio\Support\Encryption;
use FGSyncOblio\Support\Logger;
use FGSyncOblio\Support\RateLimiter;
use FGSyncOblio\Support\Settings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Product;

#[CoversClass( VatCategoryCheck::class )]
#[CoversClass( ShippingTaxCheck::class )]
final class VatCategoryCheckTest extends TestCase {

	private InMemoryTaxRateStore $store;

	protected function setUp(): void {
		oblio_test_reset();
		$this->store = new InMemoryTaxRateStore();
	}

	private function render(): string {
		$settings     = new Settings();
		$logger       = new Logger();
		$factory      = new ClientFactory( $settings, new Encryption(), $logger, new ConnectionHealth(), new RateLimiter( new InMemorySlotStore() ) );
		$nomenclature = new NomenclatureCache( $factory, $settings, $logger, new Scheduler() );

		ob_start();
		( new VatCategoryCheck( $nomenclature, $this->store ) )->render_field( array() );
		return (string) ob_get_clean();
	}

	public function test_lists_missing_rates_with_the_recommended_name_and_countries(): void {
		oblio_test_seed_vat_categories();
		$this->store->add_row( 'RO', 21.0 );
		$this->store->add_row( 'FR', 20.0 );
		$this->store->add_row( 'AT', 20.0 );
		$this->store->add_row( '', 27.0 );
		$this->store->other_classes[] = array( 'id' => 900, 'country' => 'BE', 'state' => '', 'rate' => 6.0 );

		$html = $this->render();

		$this->assertStringContainsString( 'Cote lipsă în Oblio', $html );
		$this->assertStringContainsString( '<a href="https://www.oblio.eu/account/cote_tva" target="_blank" rel="noopener">Oblio → Setări → Cote TVA</a>', $html );
		$this->assertStringContainsString( '<span class="rate">20%</span> <code>20</code> <span>FR, AT</span>', $html );
		$this->assertStringContainsString( '<code>27</code> <span>restul lumii</span>', $html );
		$this->assertStringContainsString( '<code>6</code> <span>BE</span>', $html );
		$this->assertStringNotContainsString( '<code>21</code>', $html );
	}

	public function test_links_to_the_button_that_reloads_the_categories(): void {
		oblio_test_seed_vat_categories();
		$this->store->add_row( 'FR', 20.0 );

		$html = $this->render();

		$this->assertStringContainsString( '<tr valign="top" id="' . VatCategoryCheck::FIELD_TYPE . '">', $html );
		$this->assertStringContainsString( 'page=fgsync-oblio#oblio_fgwoo_test_connection" class="oblio-fgwoo-tab-link" data-section="connection">Conectare → „Preia ultimele date”</a>', $html );
	}

	public function test_renders_nothing_when_every_rate_has_a_category(): void {
		oblio_test_seed_vat_categories();
		$this->store->add_row( 'RO', 21.0 );
		$this->store->add_row( 'FI', 25.5 );

		$this->assertSame( '', $this->render() );
	}

	public function test_renders_nothing_before_the_categories_are_fetched(): void {
		$this->store->add_row( 'FR', 20.0 );

		$this->assertSame( '', $this->render() );
	}

	private function order( int $id, float $product_tax, float $shipping, float $shipping_tax ): WC_Order {
		$order = new WC_Order( $id );
		$order->set_items( array( new WC_Order_Item_Product( array( 'total' => 100.0, 'total_tax' => $product_tax ) ) ) );
		$order->set_shipping_total( $shipping );
		$order->set_shipping_tax( $shipping_tax );
		return $order;
	}

	private function render_shipping_check(): string {
		ob_start();
		( new ShippingTaxCheck( new Settings() ) )->render_field( array() );
		return (string) ob_get_clean();
	}

	public function test_recent_orders_with_taxed_products_and_untaxed_shipping_are_found(): void {
		$GLOBALS['oblio_test_wc_orders_result'] = array(
			$this->order( 204128, 4.36, 15.0, 0.0 ),
			$this->order( 204132, 4.36, 15.0, 3.15 ),
			$this->order( 204140, 4.36, 0.0, 0.0 ),
			$this->order( 204141, 0.0, 15.0, 0.0 ),
		);

		$this->assertSame(
			array(
				'checked' => 3,
				'untaxed' => array( '204128' ),
			),
			( new ShippingTaxCheck( new Settings() ) )->findings()
		);
		$this->assertSame( 20, $GLOBALS['oblio_test_wc_orders_calls'][0]['limit'] );
	}

	public function test_untaxed_shipping_is_a_tva_tab_warning_with_up_to_three_example_orders(): void {
		$this->assertSame( '', $this->render_shipping_check() );

		$GLOBALS['oblio_test_wc_orders_result'] = array(
			$this->order( 1, 21.0, 15.0, 0.0 ),
			$this->order( 2, 21.0, 15.0, 0.0 ),
			$this->order( 3, 21.0, 15.0, 0.0 ),
			$this->order( 4, 21.0, 15.0, 0.0 ),
			$this->order( 5, 21.0, 15.0, 3.15 ),
		);

		$this->assertStringContainsString( 'În 4 din ultimele 5 comenzi cu transport, produsele au TVA, dar transportul nu (de exemplu #1, #2, #3). Liniile de transport ajung în Oblio cu SDD 0%.', $this->render_shipping_check() );
	}
}
