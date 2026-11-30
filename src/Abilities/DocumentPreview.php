<?php
/**
 * The payload FGSync would send to Oblio for an order, built without
 * issuing anything or writing to the order.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Abilities;

use FGSyncOblio\Admin\NomenclatureCache;
use FGSyncOblio\Document\InvoiceBuilder;
use FGSyncOblio\Document\LifecyclePolicy;
use FGSyncOblio\Document\PriorRefunds;
use FGSyncOblio\Order\OrderMeta;
use FGSyncOblio\Support\Settings;
use InvalidArgumentException;
use RuntimeException;
use WC_Order;
final class DocumentPreview {

	public const TYPES = array( OrderMeta::TYPE_INVOICE, OrderMeta::TYPE_PROFORMA, OrderMeta::TYPE_NOTICE );

	private Settings $settings;

	private InvoiceBuilder $builder;

	private LifecyclePolicy $policy;

	public function __construct( Settings $settings, InvoiceBuilder $builder, LifecyclePolicy $policy ) {
		$this->settings = $settings;
		$this->builder  = $builder;
		$this->policy   = $policy;
	}

	/**
	 * @param int       $order_id  Order ID.
	 * @param string    $doc_type  invoice, proforma or notice.
	 * @param bool|null $use_stock Invoice stock discharge; null follows the automatic-invoice setting.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When the order or document type doesn't exist.
	 */
	public function build( int $order_id, string $doc_type, ?bool $use_stock = null ): array {
		if ( ! in_array( $doc_type, self::TYPES, true ) ) {
			throw new InvalidArgumentException( sprintf( 'Unknown document type "%s".', esc_html( $doc_type ) ) );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			throw new InvalidArgumentException( sprintf( 'Order %d not found.', (int) $order_id ) );
		}

		$use_stock = ( $use_stock ?? $this->settings->is_enabled( 'invoice_autogen_use_stock' ) ) && ! NomenclatureCache::has_no_warehouses();
		$issued    = OrderMeta::get( $order, $doc_type );
		$payload   = null;
		$error     = '';

		try {
			$this->policy->assert_can_issue( $order, $doc_type );
			$payload = $this->builder->build(
				$order,
				$doc_type,
				array(
					'use_stock'        => $use_stock,
					'preview'          => true,
					'without_proforma' => LifecyclePolicy::ON_INVOICE_DELETE === $this->policy->proforma_on_invoice(),
				),
				PriorRefunds::for_order( $order )
			);
		} catch ( RuntimeException $exception ) {
			$error = html_entity_decode( wp_strip_all_tags( $exception->getMessage() ), ENT_QUOTES, 'UTF-8' );
		}

		return array(
			'order_id'      => $order->get_id(),
			'document_type' => $doc_type,
			'issued'        => null === $issued ? null : array(
				'series' => (string) ( $issued['series'] ?? '' ),
				'number' => (string) ( $issued['number'] ?? '' ),
				'link'   => (string) ( $issued['link'] ?? '' ),
			),
			'payload'       => $payload,
			'error'         => $error,
		);
	}
}
