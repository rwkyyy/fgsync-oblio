<?php
/**
 * How WooCommerce taxes a customer at the store's address, and whether
 * each rate reaches Oblio, for the check-vat-setup ability.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Abilities;

use FGSyncOblio\Admin\NomenclatureCache;
use FGSyncOblio\Admin\ShippingTaxCheck;
use FGSyncOblio\Document\VatCategories;
use FGSyncOblio\Support\Settings;
use FGSyncOblio\Tax\EuVatRateImporter;
use FGSyncOblio\Tax\TaxRateStore;
final class VatSetupReport {

	private Settings $settings;

	private TaxRateStore $store;

	private NomenclatureCache $nomenclature;

	private ShippingTaxCheck $shipping;

	private EuVatRateImporter $eu_import;

	public function __construct( Settings $settings, TaxRateStore $store, NomenclatureCache $nomenclature, ShippingTaxCheck $shipping, EuVatRateImporter $eu_import ) {
		$this->settings     = $settings;
		$this->store        = $store;
		$this->nomenclature = $nomenclature;
		$this->shipping     = $shipping;
		$this->eu_import    = $eu_import;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$taxes_enabled = 'yes' === get_option( 'woocommerce_calc_taxes' );
		$base_country  = $this->store->base_country();
		$categories    = VatCategories::normalize( $this->nomenclature->vat_categories() );
		$untaxed_name  = (string) $this->settings->get( 'vat_untaxed_category' );
		$shipping_tax  = (string) get_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$shipping_from = 'inherit' === $shipping_tax ? '' : $shipping_tax;
		$warnings      = array();

		$classes         = array();
		$shipping_taxed  = false;
		$missing_by_rate = array();
		if ( $taxes_enabled ) {
			foreach ( $this->store->tax_classes() as $tax_class ) {
				$rates   = $this->store->base_rates( $tax_class );
				$percent = round( array_sum( array_column( $rates, 'rate' ) ), 4 );
				$name    = $percent > 0 ? $this->category_for( $categories, $percent ) : $untaxed_name;

				$classes[] = array(
					'class'          => '' === $tax_class ? 'standard' : $tax_class,
					'rate'           => $percent,
					'rates'          => $rates,
					'oblio_category' => $name,
				);

				if ( $shipping_from === $tax_class && in_array( true, array_column( $rates, 'shipping' ), true ) ) {
					$shipping_taxed = true;
				}
				if ( null === $name && ! empty( $categories ) ) {
					$missing_by_rate[ VatCategories::rate_label( $percent ) ] = true;
				}
			}

			foreach ( array_keys( $missing_by_rate ) as $label ) {
				$warnings[] = $this->warning( 'missing_oblio_category', sprintf( 'The Oblio account has no VAT category at %s%%. Documents with lines at this rate will fail until one is added in Oblio.', $label ) );
			}
			if ( empty( $categories ) ) {
				$warnings[] = $this->warning( 'oblio_categories_unknown', 'The Oblio VAT categories are not cached yet, so rates could not be matched to them. Run "Preia ultimele date" on the FGSync connection tab.' );
			}
			if ( ! $shipping_taxed ) {
				$warnings[] = $this->warning( 'shipping_not_taxed_at_base', sprintf( 'No "%1$s" tax rate for the store address has "Shipping" ticked, so WooCommerce charges no VAT on shipping%2$s and FGSync sends shipping lines as %3$s 0%%.', '' === $shipping_from ? 'standard' : $shipping_from, 'inherit' === $shipping_tax ? ' whenever the cart holds a standard-rate product' : '', $untaxed_name ) );
			}
		}

		$recent = $taxes_enabled ? $this->shipping->findings() : array(
			'checked' => 0,
			'untaxed' => array(),
		);
		if ( ! empty( $recent['untaxed'] ) ) {
			$warnings[] = $this->warning( 'shipping_untaxed_orders', sprintf( 'In %d of the last %d orders with shipping, products carry VAT but shipping does not (for example #%s). Those shipping lines reach Oblio as %s 0%%.', count( $recent['untaxed'] ), $recent['checked'], $recent['untaxed'][0], $untaxed_name ) );
		}

		$shadow = $this->eu_import->shadowed_catch_all( $base_country );
		if ( null !== $shadow ) {
			$effect     = $shadow['stacked']
				? 'which sits at another priority than the shop\'s catch-all row at %3$s%%, so WooCommerce charges %1$s orders both rates'
				: 'which WooCommerce prefers over the shop\'s catch-all row at %3$s%%, so %1$s orders are taxed at %2$s%%';
			$warnings[] = $this->warning( 'eu_import_overrides_catch_all', sprintf( 'The EU VAT import added a %1$s row at %2$s%%, ' . $effect . '. Delete the %1$s row if that is not intended.', $shadow['country'], VatCategories::rate_label( $shadow['rate'] ), VatCategories::rate_label( $shadow['catch_all'] ) ) );
		}

		$missing = array();
		foreach ( VatCategories::missing( $categories, $this->store->all_rates() ) as $label => $countries ) {
			$missing[] = array(
				'rate'      => (float) $label,
				'countries' => array_map( static fn ( string $country ): string => '' === $country ? '*' : $country, $countries ),
			);
		}

		return array(
			'taxes_enabled'            => $taxes_enabled,
			'tax_based_on'             => (string) get_option( 'woocommerce_tax_based_on', 'shipping' ),
			'prices_include_tax'       => 'yes' === get_option( 'woocommerce_prices_include_tax' ),
			'base_country'             => $base_country,
			'untaxed_category'         => $untaxed_name,
			'classes'                  => $classes,
			'shipping'                 => array(
				'tax_class'     => $shipping_tax,
				'taxed_at_base' => $shipping_taxed,
				'recent_orders' => $recent,
			),
			'missing_oblio_categories' => $missing,
			'warnings'                 => $warnings,
		);
	}

	/**
	 * @param array<int,array{name:string,percent:float|int,default:bool}> $categories Oblio VAT categories.
	 * @param float                                                        $percent    Rate.
	 */
	private function category_for( array $categories, float $percent ): ?string {
		foreach ( $categories as $category ) {
			if ( abs( (float) $category['percent'] - $percent ) < 0.0001 ) {
				return $category['name'];
			}
		}
		return null;
	}

	/**
	 * @param string $code    Stable identifier.
	 * @param string $message English explanation.
	 * @return array{code:string,message:string}
	 */
	private function warning( string $code, string $message ): array {
		return array(
			'code'    => $code,
			'message' => $message,
		);
	}
}
