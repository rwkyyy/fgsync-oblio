<?php
/**
 * Whether a document may be issued for an order worth 0.00.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Document;

use FGSyncOblio\Support\Settings;
use WC_Order;
final class ZeroValueDocuments {

	public const REFUSE = 'no';
	public const ASK    = 'ask';
	public const ISSUE  = 'all';

	private Settings $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	public static function is_zero( WC_Order $order ): bool {
		return '0.00' === number_format( (float) $order->get_total(), 2, '.', '' );
	}

	public static function message(): string {
		return __( 'Comanda are valoare 0.00.', 'fgsync-oblio' );
	}

	/**
	 * @param WC_Order            $order   Order.
	 * @param array<string,mixed> $options Issue options; `confirm_zero` comes only from the order screen.
	 */
	public function allows( WC_Order $order, array $options ): bool {
		if ( ! self::is_zero( $order ) ) {
			return true;
		}
		$mode = $this->mode();
		return self::ISSUE === $mode || ( self::ASK === $mode && ! empty( $options['confirm_zero'] ) );
	}

	public function asks( WC_Order $order ): bool {
		return self::ASK === $this->mode() && self::is_zero( $order );
	}

	private function mode(): string {
		return (string) $this->settings->get( 'zero_value_documents' );
	}
}
