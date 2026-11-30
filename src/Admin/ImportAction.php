<?php
/**
 * "Import from the legacy plugin" AJAX handler.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Admin;

use FGSyncOblio\Extensibility\HookInspector;
use FGSyncOblio\Legacy\Importer;
use FGSyncOblio\Support\Logger;
final class ImportAction {

	private Importer $importer;

	private HookInspector $hooks;

	private Logger $logger;

	public function __construct( Importer $importer, HookInspector $hooks, Logger $logger ) {
		$this->importer = $importer;
		$this->hooks    = $hooks;
		$this->logger   = $logger;
	}

	public function register(): void {
		add_action( 'wp_ajax_oblio_fgwoo_import_legacy', array( $this, 'handle' ) );
	}

	public function handle(): void {
		if ( ! check_ajax_referer( ConnectionTest::NONCE_ACTION, 'nonce', false ) || ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Acțiune neautorizată.', 'fgsync-oblio' ) ), 403 );
		}

		$count = $this->importer->import();

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: number of settings */
					_n( '%d setare importată din pluginul vechi.', '%d setări importate din pluginul vechi.', $count, 'fgsync-oblio' ),
					$count
				),
				'warning' => $this->legacy_code_warning(),
			)
		);
	}

	/**
	 * Custom code on the old plugin's hooks is not imported and FGSync never runs it.
	 */
	private function legacy_code_warning(): string {
		$lines = array();
		foreach ( $this->hooks->legacy_overrides() as $hook => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$location = HookInspector::relative_path( $callback['file'] ) . ':' . $callback['line'];
				$lines[]  = sprintf( '%s (%s) → %s', $hook, $location, HookInspector::LEGACY_HOOKS[ $hook ] );
				$this->logger->warning( sprintf( 'Import from legacy plugin: custom code on %s (%s) is not run by FGSync', $hook, $location ) );
			}
		}
		if ( empty( $lines ) ) {
			return '';
		}

		return __( 'Atenție: codul de mai jos a fost scris pentru pluginul vechi și nu se aplică documentelor emise de FGSync. Mută-l pe hook-ul FGSync indicat (lista este și în tab-ul Stare):', 'fgsync-oblio' ) . "\n" . implode( "\n", $lines );
	}
}
