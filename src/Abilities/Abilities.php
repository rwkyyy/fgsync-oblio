<?php
/**
 * Read-only WordPress abilities (Abilities API, WordPress 6.9+) for
 * auditing FGSync without running PHP on the site.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Abilities;

use InvalidArgumentException;
use WP_Error;
final class Abilities {

	public const CATEGORY = 'fgsync-oblio';

	private const CAPABILITY = 'manage_woocommerce';

	private StatusReport $status;

	private DocumentPreview $preview;

	private VatSetupReport $vat_setup;

	public function __construct( StatusReport $status, DocumentPreview $preview, VatSetupReport $vat_setup ) {
		$this->status    = $status;
		$this->preview   = $preview;
		$this->vat_setup = $vat_setup;
	}

	public static function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => 'FGSync for Oblio',
				'description' => sprintf(
					'Read-only checks of the FGSync for Oblio connector: plugin state, VAT setup, and the document payload an order would produce. Report bugs and performance problems at %1$s or %2$s, and security issues only privately at %3$s.',
					StatusReport::SUPPORT['issues'],
					StatusReport::SUPPORT['forum'],
					StatusReport::SUPPORT['security']
				),
			)
		);
	}

	public function register(): void {
		foreach ( $this->definitions() as $name => $definition ) {
			wp_register_ability( $name, $definition );
		}
	}

	public static function can_manage(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public function definitions(): array {
		$permission = array( self::class, 'can_manage' );
		$no_input   = array(
			'type'                 => 'object',
			'properties'           => array(),
			'additionalProperties' => false,
			'default'              => array(),
		);

		return array(
			'fgsync-oblio/get-status'       => array(
				'label'               => 'Get FGSync status',
				'description'         => 'Returns the FGSync and WooCommerce versions, the Oblio connection state, the invoice statuses and settings (no credentials or company identifiers), whether old Oblio plugin data exists and when it was imported, custom code still hooked to the old plugin, third-party callbacks on FGSync hooks, queue totals, and where to report bugs, performance problems and security issues.',
				'category'            => self::CATEGORY,
				'input_schema'        => $no_input,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'version'             => array( 'type' => 'string' ),
						'woocommerce_version' => array( 'type' => 'string' ),
						'connection'          => array( 'type' => 'object' ),
						'invoice_statuses'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'settings'            => array( 'type' => 'object' ),
						'legacy'              => array( 'type' => 'object' ),
						'hook_overrides'      => array( 'type' => 'array' ),
						'queue'               => array( 'type' => array( 'object', 'null' ) ),
						'support'             => array(
							'type'       => 'object',
							'properties' => array(
								'issues'   => array( 'type' => 'string' ),
								'forum'    => array( 'type' => 'string' ),
								'security' => array( 'type' => 'string' ),
								'policy'   => array( 'type' => 'string' ),
							),
						),
					),
				),
				'execute_callback'    => fn (): array => $this->status->build(),
				'permission_callback' => $permission,
				'meta'                => self::read_only(),
			),
			'fgsync-oblio/preview-document' => array(
				'label'               => 'Preview an Oblio document',
				'description'         => 'Builds the payload FGSync would send to Oblio for an order (client, lines with VAT category and percentage, collect), after the issue checks, VAT categories and the oblio_fgwoo_document_data filter have run. Issues nothing and saves nothing on the order; it may refresh FGSync\'s cached Oblio VAT categories. "error" holds the reason when the document could not be built; "issued" is the document already on the order, if any.',
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'order_id'      => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'WooCommerce order ID.',
						),
						'document_type' => array(
							'type'        => 'string',
							'enum'        => DocumentPreview::TYPES,
							'description' => 'invoice (default), proforma or notice (aviz).',
						),
						'use_stock'     => array(
							'type'        => 'boolean',
							'description' => 'Invoice only: discharge stock in Oblio. Defaults to the automatic-invoice setting.',
						),
					),
					'required'             => array( 'order_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'order_id'      => array( 'type' => 'integer' ),
						'document_type' => array( 'type' => 'string' ),
						'issued'        => array( 'type' => array( 'object', 'null' ) ),
						'payload'       => array( 'type' => array( 'object', 'null' ) ),
						'error'         => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => fn ( array $input ) => $this->preview_document( $input ),
				'permission_callback' => $permission,
				'meta'                => self::read_only(),
			),
			'fgsync-oblio/check-vat-setup'  => array(
				'label'               => 'Check the VAT setup',
				'description'         => 'For a customer at the store address, lists the WooCommerce rate each tax class resolves to and the Oblio VAT category it maps to, whether shipping is taxed (by the tax rows and in recent orders), rates the Oblio account has no category for, and rows from the EU VAT import that override the shop\'s catch-all rate. "warnings" lists the problems found.',
				'category'            => self::CATEGORY,
				'input_schema'        => $no_input,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'taxes_enabled'            => array( 'type' => 'boolean' ),
						'tax_based_on'             => array( 'type' => 'string' ),
						'prices_include_tax'       => array( 'type' => 'boolean' ),
						'base_country'             => array( 'type' => 'string' ),
						'untaxed_category'         => array( 'type' => 'string' ),
						'classes'                  => array( 'type' => 'array' ),
						'shipping'                 => array( 'type' => 'object' ),
						'missing_oblio_categories' => array( 'type' => 'array' ),
						'warnings'                 => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'code'    => array( 'type' => 'string' ),
									'message' => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'execute_callback'    => fn (): array => $this->vat_setup->build(),
				'permission_callback' => $permission,
				'meta'                => self::read_only(),
			),
		);
	}

	/**
	 * @param array<string,mixed> $input Validated ability input.
	 * @return array<string,mixed>|WP_Error
	 */
	private function preview_document( array $input ) {
		try {
			return $this->preview->build(
				(int) $input['order_id'],
				(string) ( $input['document_type'] ?? DocumentPreview::TYPES[0] ),
				isset( $input['use_stock'] ) ? filter_var( $input['use_stock'], FILTER_VALIDATE_BOOLEAN ) : null
			);
		} catch ( InvalidArgumentException $exception ) {
			return new WP_Error( 'fgsync_oblio_invalid_input', $exception->getMessage() );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function read_only(): array {
		return array(
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'show_in_rest' => true,
		);
	}
}
