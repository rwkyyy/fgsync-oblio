<?php
/**
 * Typed settings accessor over wp_options.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Support;

final class Settings {

	private const PREFIX = 'oblio_fgwoo_';

	/**
	 * The old plugin saved its "none selected" dropdown entry under this value.
	 */
	public const LEGACY_PLACEHOLDER = 'Selecteaza';

	public const LEGACY_PLACEHOLDER_KEYS = array( 'series_invoice', 'series_proforma', 'workstation', 'management' );

	private const DEFAULTS = array(

		'email'                        => '',
		'secret'                       => '',
		'cif'                          => '',

		'invoice_autogen'              => 'no',
		'invoice_generation'           => 'event',
		'invoice_batch_interval'       => 'hourly',
		'invoice_autogen_status'       => 'completed',
		'invoice_autogen_statuses'     => array( 'completed' ),
		'invoice_on_payment'           => 'no',
		'invoice_autogen_use_stock'    => 'no',
		'proforma_autogen'             => 'no',
		'proforma_on_received'         => 'yes',
		'proforma_autogen_statuses'    => array(),
		'notice_enabled'               => 'no',
		'series_invoice'               => '',
		'series_proforma'              => '',
		'series_notice'                => '',
		'proforma_on_invoice'          => 'transform',
		'storno_autogen'               => 'no',
		'returns_storno'               => 'no',
		'issue_date_basis'             => 'issue',
		'zero_value_documents'         => 'no',
		'language'                     => 'RO',
		'measuring_unit'               => 'buc',
		'measuring_unit_translation'   => '',
		'product_type'                 => 'Marfa',
		'product_type_virtual'         => '',
		'vat_untaxed_category'         => 'SDD',
		'workstation'                  => '',
		'management'                   => '',
		'invoice_due'                  => 0,
		'invoice_discount_in_product'  => 'no',
		'hide_description'             => 'no',
		'notsave_price'                => 'no',
		'oss_eur_currency'             => 'no',
		'bundle_line_mode'             => 'auto',
		'autocomplete_company'         => 0,
		'invoice_mentions_enabled'     => 'no',
		'invoice_mentions'             => '',
		'invoice_issuer_name'          => '',
		'invoice_issuer_id'            => '',
		'invoice_deputy_name'          => '',
		'invoice_deputy_identity_card' => '',
		'invoice_deputy_auto'          => '',
		'invoice_seles_agent'          => '',

		'collect_mode'                 => 'card',
		'collect_gateways'             => array(),
		'collect_exceptions'           => array(),

		'stock_sync'                   => 'no',
		'stock_interval'               => 'hourly',
		'stock_locations'              => array(),
		'stock_update_price'           => 'no',
		'stock_match_product_type'     => 'yes',
		'stock_reserve_orders'         => 'no',
		'stock_reserve_statuses'       => array( 'on-hold', 'processing', 'pending' ),
		'stock_reserve_days'           => 30,

		'email_mode'                   => 'off',
		'email_on_issue'               => 'no',
		'email_from'                   => '',
		'email_cc'                     => '',
		'email_subject'                => 'S-a emis [type] [serie] [numar]',
		'email_message'                => "Buna ziua,\n\nVa informam ca am emis [type] [serie] [numar].\n\nPentru mai multe detalii legate de [type], accesati linkul de mai jos:\n[link]\n\nDaca sunt intrebari sau neclaritati, nu ezitati sa ne contactati.\n\nVa multumim.",

		'email_button_statuses'        => array( 'completed' ),
		'email_button_label'           => 'Vezi factura',
		'email_button_custom_color'    => 'no',
		'email_button_color'           => '#f36e21',

		'debug_logging'                => 'no',
		'admin_bar_status'             => 'yes',
	);

	public function get( string $key, $default = null ) {
		$fallback = array_key_exists( $key, self::DEFAULTS ) ? self::DEFAULTS[ $key ] : $default;
		$value    = get_option( self::PREFIX . $key, $fallback );
		if ( self::LEGACY_PLACEHOLDER === $value && in_array( $key, self::LEGACY_PLACEHOLDER_KEYS, true ) ) {
			return '';
		}
		return $value;
	}

	public function set( string $key, $value ): void {
		update_option( self::PREFIX . $key, $value );
	}

	public function is_enabled( string $key ): bool {
		return 'yes' === $this->get( $key );
	}

	public function default( string $key ) {
		return self::DEFAULTS[ $key ] ?? null;
	}

	public function option_name( string $key ): string {
		return self::PREFIX . $key;
	}

	/**
	 * @return array<int,string>
	 */
	public function all_keys(): array {
		return array_keys( self::DEFAULTS );
	}

	/**
	 * The reconciliation watchdog covers both invoices and stornos in one
	 * recurring run (see Queue\Reconciler) - it must stay scheduled whenever
	 * either autogen feature is on, not just invoice_autogen, or a store with
	 * only storno_autogen enabled would never recover an exhausted storno job.
	 */
	public function reconcile_watchdog_enabled(): bool {
		return $this->is_enabled( 'invoice_autogen' ) || $this->is_enabled( 'storno_autogen' );
	}

	public function invoice_statuses(): array {

		$raw      = get_option( self::PREFIX . 'invoice_autogen_statuses', null );
		$statuses = is_array( $raw ) ? array_values( array_filter( array_map( 'strval', $raw ) ) ) : array();
		if ( empty( $statuses ) ) {
			$single   = (string) $this->get( 'invoice_autogen_status', 'completed' );
			$statuses = '' !== $single ? array( $single ) : array( 'completed' );
		}
		return $statuses;
	}

	/**
	 * Shops that saved mentions before the checkbox existed keep sending them.
	 */
	public function mentions_enabled(): bool {
		$stored = (string) get_option( self::PREFIX . 'invoice_mentions_enabled', '' );
		if ( '' === $stored ) {
			return '' !== trim( (string) get_option( self::PREFIX . 'invoice_mentions', '' ) );
		}
		return 'yes' === $stored;
	}

	public function mentions_template(): string {
		$template = (string) get_option( self::PREFIX . 'invoice_mentions', '' );
		if ( '' !== trim( $template ) ) {
			return $template;
		}
		return __( "Pentru comanda [order_id], din [date], plătit prin [payment], livrat prin [shipping].\nComandă efectuată pe [site]", 'fgsync-oblio' );
	}

	public function email_mode(): string {

		$mode = (string) get_option( self::PREFIX . 'email_mode', '' );
		if ( '' === $mode ) {
			return 'yes' === $this->get( 'email_on_issue' ) ? 'standalone' : 'off';
		}
		return $mode;
	}

	public function stock_sync_trigger(): string {
		$stored = (string) get_option( self::PREFIX . 'stock_sync_trigger', '' );

		if ( 'both' === $stored ) {
			return 'schedule';
		}
		if ( 'webhook' === $stored ) {
			return 'off';
		}
		if ( in_array( $stored, array( 'off', 'schedule' ), true ) ) {
			return $stored;
		}

		$scheduled = 'yes' === get_option( self::PREFIX . 'stock_sync', 'no' );
		return $scheduled ? 'schedule' : 'off';
	}

	public function stock_schedule_enabled(): bool {
		return 'schedule' === $this->stock_sync_trigger();
	}

	public function stock_sync_configured(): bool {
		return 'off' !== $this->stock_sync_trigger();
	}

	public function has_credentials(): bool {
		return '' !== (string) $this->get( 'email' ) && '' !== (string) $this->get( 'secret' );
	}
}
