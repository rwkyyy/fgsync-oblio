<?php
/**
 * Warns on the TVA tab when recent orders charged VAT on products but not
 * on shipping, which reaches Oblio under the untaxed category.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Admin;

use FGSyncOblio\Support\Settings;
use WC_Order;
final class ShippingTaxCheck {

	public const FIELD_TYPE = 'oblio_fgwoo_shipping_tax_check';

	private const RECENT_ORDERS = 20;

	private const EXAMPLES = 3;

	private Settings $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	public function register(): void {
		add_action( 'woocommerce_admin_field_' . self::FIELD_TYPE, array( $this, 'render_field' ) );
	}

	/**
	 * @return array{checked:int,untaxed:array<int,string>} Recent orders with shipping, and the numbers of those whose shipping carried no VAT while their products did.
	 */
	public function findings(): array {
		$orders = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'status'  => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
				'limit'   => self::RECENT_ORDERS,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		$checked = 0;
		$untaxed = array();
		foreach ( (array) $orders as $order ) {
			if ( ! $order instanceof WC_Order || (float) $order->get_shipping_total() <= 0 ) {
				continue;
			}
			++$checked;
			if ( abs( (float) $order->get_shipping_tax() ) < 0.005 && (float) $order->get_total_tax() > 0 ) {
				$untaxed[] = (string) $order->get_order_number();
			}
		}

		return array(
			'checked' => $checked,
			'untaxed' => $untaxed,
		);
	}

	/**
	 * @param array<string,mixed> $field WooCommerce settings field.
	 */
	public function render_field( array $field ): void {
		unset( $field );
		$findings = $this->findings();
		if ( empty( $findings['untaxed'] ) ) {
			return;
		}

		$examples = implode( ', ', array_map( static fn ( string $number ): string => '#' . $number, array_slice( $findings['untaxed'], 0, self::EXAMPLES ) ) );

		echo '<tr valign="top" id="' . esc_attr( self::FIELD_TYPE ) . '"><th scope="row" class="titledesc">' . esc_html__( 'Transport fără TVA', 'fgsync-oblio' ) . '</th><td class="forminp">';
		echo '<p class="description oblio-fgwoo-warning">' . esc_html(
			sprintf(
				/* translators: 1: orders with untaxed shipping, 2: recent orders with shipping, 3: example order numbers, 4: untaxed VAT category name */
				__( 'În %1$d din ultimele %2$d comenzi cu transport, produsele au TVA, dar transportul nu (de exemplu %3$s). Liniile de transport ajung în Oblio cu %4$s 0%%.', 'fgsync-oblio' ),
				count( $findings['untaxed'] ),
				$findings['checked'],
				$examples,
				(string) $this->settings->get( 'vat_untaxed_category' )
			)
		) . '</p>';
		echo '<p class="description">' . wp_kses_post(
			sprintf(
				/* translators: %s: link to the WooCommerce tax rates */
				__( 'Dacă transportul trebuie taxat, verifică în %s că rândul cotei are bifat „Transport” și că metoda de livrare sau pluginul de curierat marchează transportul ca taxabil.', 'fgsync-oblio' ),
				EuVatImportAction::tax_settings_link()
			)
		) . '</p></td></tr>';
	}
}
