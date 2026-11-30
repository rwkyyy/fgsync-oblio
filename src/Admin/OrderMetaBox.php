<?php
/**
 * "Facturare Oblio" meta box on the order screen.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use FGSyncOblio\Document\LifecyclePolicy;
use FGSyncOblio\Document\ZeroValueDocuments;
use FGSyncOblio\Order\OrderMeta;
use FGSyncOblio\Support\Settings;
use WC_Order;
use WP_Post;
final class OrderMetaBox {

	private const PREVIEW_URL = 'https://www.oblio.eu/docs/preview/';

	private Settings $settings;

	private NomenclatureCache $nomenclature;

	private ZeroValueDocuments $zero_value;

	public function __construct( Settings $settings, NomenclatureCache $nomenclature, ZeroValueDocuments $zero_value ) {
		$this->settings     = $settings;
		$this->nomenclature = $nomenclature;
		$this->zero_value   = $zero_value;
	}

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function add(): void {
		$screen = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';

		add_meta_box(
			'oblio_fgwoo_order',
			__( 'Facturare Oblio', 'fgsync-oblio' ),
			array( $this, 'render' ),
			$screen,
			'side',
			'high'
		);
	}

	public function enqueue( string $hook_suffix ): void {
		$screen          = get_current_screen();
		$is_order_screen = $screen && in_array( $screen->id, array( 'shop_order', wc_get_page_screen_id( 'shop-order' ) ), true );
		if ( ! $is_order_screen ) {
			return;
		}

		wp_enqueue_style( 'fgsync-oblio-admin', FGSYNC_OBLIO_URL . 'assets/css/admin.css', array(), FGSYNC_OBLIO_VERSION );
		wp_enqueue_script( 'fgsync-oblio-order', FGSYNC_OBLIO_URL . 'assets/js/order-actions.js', array( 'jquery' ), FGSYNC_OBLIO_VERSION, true );
		wp_localize_script(
			'fgsync-oblio-order',
			'fgsyncOblioOrder',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( OrderActions::NONCE_ACTION ),
				'i18n'    => array(
					'working'       => __( 'Se procesează…', 'fgsync-oblio' ),
					'confirm'       => __( 'Sigur?', 'fgsync-oblio' ),
					'error'         => __( 'Eroare', 'fgsync-oblio' ),
					'requestFailed' => __( 'Cererea a eșuat', 'fgsync-oblio' ),
				),
			)
		);
	}

	public function render( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$order_id = $order->get_id();
		$this->nomenclature->ensure_fresh();

		echo '<div class="oblio-fgwoo-orderbox" data-order="' . esc_attr( (string) $order_id ) . '">';

		$errors   = array();
		$invoiced = null !== OrderMeta::get( $order, OrderMeta::TYPE_INVOICE );

		$errors[] = $this->document_row( $order, OrderMeta::TYPE_INVOICE, __( 'Factură', 'fgsync-oblio' ), ! NomenclatureCache::has_no_warehouses() );
		$proforma = OrderMeta::get( $order, OrderMeta::TYPE_PROFORMA );
		if ( null !== $proforma || ( ! $invoiced && ! LifecyclePolicy::paid_online( $order ) ) ) {
			$errors[] = $this->document_row( $order, OrderMeta::TYPE_PROFORMA, __( 'Proformă', 'fgsync-oblio' ), false );
		}
		if ( $this->settings->is_enabled( 'notice_enabled' ) ) {
			$errors[] = $this->document_row( $order, OrderMeta::TYPE_NOTICE, __( 'Aviz', 'fgsync-oblio' ), false );
		}
		$errors = array_merge( $errors, $this->storno_row( $order ) );

		foreach ( array_filter( $errors ) as $reason ) {
			printf(
				'<p class="oblio-fgwoo-orderbox-row"><span class="oblio-fgwoo-orderbox-error">%s</span></p>',
				esc_html( ErrorMessage::plain_text( $reason ) )
			);
		}

		echo '<div class="oblio-fgwoo-orderbox-result"></div>';
		echo '</div>';
	}

	private function document_row( WC_Order $order, string $doc_type, string $label, bool $with_stock ): string {
		$document = OrderMeta::get( $order, $doc_type );
		$reason   = '';
		echo '<p class="oblio-fgwoo-orderbox-row">';

		if ( null !== $document ) {
			printf(
				'<a class="button" href="%s" target="_blank">%s %s %s</a> ',
				esc_url( $document['link'] ),
				esc_html( sprintf( /* translators: %s: doc label */ __( 'Vezi %s', 'fgsync-oblio' ), $label ) ),
				esc_html( $document['series'] ),
				esc_html( $document['number'] )
			);
			if ( in_array( $doc_type, array( OrderMeta::TYPE_INVOICE, OrderMeta::TYPE_PROFORMA ), true ) ) {
				$this->preview_button( $document['link'], $doc_type );
			}

			if ( OrderMeta::is_last_document( $order, $doc_type ) ) {
				printf(
					'<button type="button" class="button oblio-fgwoo-danger oblio-fgwoo-order-action" data-task="delete" data-doc-type="%1$s" data-confirm="1" data-confirm-msg="%2$s">%3$s</button>',
					esc_attr( $doc_type ),
					esc_attr__( 'Ștergi definitiv acest document din Oblio? Acțiunea este ireversibilă.', 'fgsync-oblio' ),
					esc_html__( 'Șterge', 'fgsync-oblio' )
				);
			}
		} else {
			printf(
				'<button type="button" class="button oblio-fgwoo-order-action" data-task="issue" data-doc-type="%1$s"%2$s>%3$s</button>',
				esc_attr( $doc_type ),
				$with_stock ? ' data-use-stock="1"' : '',
				esc_html( sprintf( /* translators: %s: doc label */ __( 'Emite %s', 'fgsync-oblio' ), $label ) )
			);
			if ( $with_stock ) {
				printf(
					' <button type="button" class="button oblio-fgwoo-order-action" data-task="issue" data-doc-type="%1$s">%2$s</button>',
					esc_attr( $doc_type ),
					esc_html__( 'Emite fără descărcare', 'fgsync-oblio' )
				);
			}

			$reason = (string) $order->get_meta( OrderMeta::key( $doc_type, 'failed' ) );
			if ( $this->zero_value->asks( $order ) ) {
				printf(
					'<span class="oblio-fgwoo-orderbox-error">%s</span><label class="oblio-fgwoo-confirm-zero"><input type="checkbox" class="oblio-fgwoo-confirm-zero-input"> %s</label>',
					esc_html( ZeroValueDocuments::message() ),
					esc_html__( 'Emite oricum', 'fgsync-oblio' )
				);
				if ( ZeroValueDocuments::message() === $reason ) {
					$reason = '';
				}
			}
		}
		echo '</p>';

		return $reason;
	}

	/**
	 * @param WC_Order $order Order to render the storno row for.
	 * @return array<int,string> Non-empty failure reasons for any refund
	 *                           whose storno is still outstanding, so
	 *                           render() can surface them the same way it
	 *                           does for invoice/proforma/notice failures.
	 */
	private function storno_row( WC_Order $order ): array {
		if ( ! OrderMeta::has( $order, OrderMeta::TYPE_INVOICE ) ) {
			return array();
		}
		$storni = OrderMeta::storno_list( $order );
		echo '<p class="oblio-fgwoo-orderbox-row">';
		if ( ! empty( $storni ) ) {
			foreach ( $storni as $storno ) {
				$link = (string) ( $storno['link'] ?? '' );
				if ( '' === $link ) {
					continue;
				}
				$label = empty( $storno['full'] )
					? __( 'Vezi storno parțial', 'fgsync-oblio' )
					: __( 'Vezi storno total', 'fgsync-oblio' );
				printf(
					'<a class="button" href="%s" target="_blank">%s %s %s</a>',
					esc_url( $link ),
					esc_html( $label ),
					esc_html( (string) ( $storno['series'] ?? '' ) ),
					esc_html( (string) ( $storno['number'] ?? '' ) )
				);
				$this->preview_button( $link, OrderMeta::TYPE_INVOICE );
			}
		} else {
			printf(
				'<button type="button" class="button oblio-fgwoo-order-action oblio-fgwoo-danger" data-task="storno" data-doc-type="invoice" data-confirm="1" data-confirm-msg="%s">%s</button>',
				esc_attr__( 'Emiți factura storno pentru această comandă? Acțiunea este ireversibilă.', 'fgsync-oblio' ),
				esc_html__( 'Stornează factura', 'fgsync-oblio' )
			);
		}
		echo '</p>';

		$reasons = array();
		foreach ( $this->storno_refund_ids( $order ) as $refund_id ) {
			$reason = (string) $order->get_meta( 'oblio_fgwoo_storno_failed_' . $refund_id );
			if ( '' !== $reason ) {
				$reasons[] = $reason;
			}
		}
		return $reasons;
	}

	/**
	 * Oblio's document id is the `id` query parameter of the PDF link it
	 * returns on issue. Stornos are invoices in Oblio and use the invoice path.
	 *
	 * @param string $link     PDF link Oblio returned for the document.
	 * @param string $doc_type Oblio preview path segment: invoice or proforma.
	 */
	private function preview_button( string $link, string $doc_type ): void {
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $params );
		$document_id = $params['id'] ?? '';
		if ( ! is_string( $document_id ) || ! ctype_digit( $document_id ) ) {
			return;
		}
		printf(
			'<a class="button" href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::PREVIEW_URL . $doc_type . '/' . $document_id ),
			esc_html__( 'Vezi în Oblio', 'fgsync-oblio' )
		);
	}

	/**
	 * @param WC_Order $order Order to list refund IDs for.
	 * @return array<int,int> 0 (full storno) plus every refund ID on the order.
	 */
	private function storno_refund_ids( WC_Order $order ): array {
		$ids = array( 0 );
		foreach ( $order->get_refunds() as $refund ) {
			$ids[] = $refund->get_id();
		}
		return $ids;
	}
}
