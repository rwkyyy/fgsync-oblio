<?php
/**
 * Read/write access to WooCommerce's tax rate rows.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Tax;

interface TaxRateStore {

	/**
	 * Standard-class rows; country is '' for a catch-all row.
	 *
	 * @return array<int,array{id:int,country:string,state:string,rate:float,priority:int}>
	 */
	public function standard_rates(): array;

	/**
	 * Rows of every tax class.
	 *
	 * @return array<int,array{id:int,country:string,state:string,rate:float,priority:int}>
	 */
	public function all_rates(): array;

	public function base_country(): string;

	/**
	 * Tax class slugs, '' (standard) first.
	 *
	 * @return array<int,string>
	 */
	public function tax_classes(): array;

	/**
	 * The rows WooCommerce applies to a customer at the store's own address.
	 *
	 * @param string $tax_class Tax class slug, '' for standard.
	 * @return array<int,array{id:int,rate:float,label:string,shipping:bool}>
	 */
	public function base_rates( string $tax_class ): array;

	public function insert( string $country, float $rate, string $name ): int;

	public function update_rate( int $id, float $rate ): void;
}
