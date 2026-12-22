<?php
/**
 * Plugin state for the get-status ability. Never includes credentials or
 * the settings left out of the diagnostics dump.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Abilities;

use FGSyncOblio\Admin\NomenclatureCache;
use FGSyncOblio\Admin\QueueStatus;
use FGSyncOblio\Admin\StatusPanel;
use FGSyncOblio\Extensibility\HookInspector;
use FGSyncOblio\Legacy\Importer;
use FGSyncOblio\Support\ConnectionHealth;
use FGSyncOblio\Support\Settings;
final class StatusReport {

	public const SUPPORT = array(
		'issues'   => 'https://github.com/rwkyyy/fgsync-oblio/issues',
		'forum'    => 'https://wordpress.org/support/plugin/fgsync-oblio/',
		'security' => 'https://github.com/rwkyyy/fgsync-oblio/security/advisories/new',
		'policy'   => 'Report bugs and performance problems at "issues" or "forum", with the diagnostics report from the Stare tab. Report security issues only privately at "security", never in public; if there is no answer within 14 days, email plugins@wordpress.org.',
	);

	private Settings $settings;

	private ConnectionHealth $health;

	private QueueStatus $queue;

	private HookInspector $hooks;

	private Importer $importer;

	public function __construct( Settings $settings, ConnectionHealth $health, QueueStatus $queue, HookInspector $hooks, Importer $importer ) {
		$this->settings = $settings;
		$this->health   = $health;
		$this->queue    = $queue;
		$this->hooks    = $hooks;
		$this->importer = $importer;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$settings = array();
		foreach ( $this->settings->all_keys() as $key ) {
			if ( ! in_array( $key, StatusPanel::OMIT_FROM_DUMP, true ) ) {
				$settings[ $key ] = $this->settings->get( $key );
			}
		}

		$imported_at = (int) get_option( 'oblio_fgwoo_imported_at', 0 );

		return array(
			'version'             => defined( 'FGSYNC_OBLIO_VERSION' ) ? FGSYNC_OBLIO_VERSION : '',
			'woocommerce_version' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'connection'          => array(
				'credentials_set' => $this->settings->has_credentials(),
				'healthy'         => $this->health->is_healthy(),
				'last_error'      => $this->health->last_error(),
				'last_checked'    => $this->date( $this->health->last_checked() ),
				'uses_stock'      => NomenclatureCache::uses_stock(),
				'warehouses'      => NomenclatureCache::warehouse_count(),
			),
			'invoice_statuses'    => $this->settings->invoice_statuses(),
			'settings'            => $settings,
			'legacy'              => array(
				'data_present'       => $this->importer->has_legacy_data(),
				'imported_at'        => $this->date( $imported_at ),
				'old_plugin_active'  => defined( 'WP_OBLIO_FILE' ),
				'old_hook_callbacks' => $this->callbacks( $this->hooks->legacy_overrides() ),
			),
			'hook_overrides'      => $this->callbacks( $this->hooks->all_overrides() ),
			'queue'               => $this->queue->available() ? $this->queue->totals() : null,
			'support'             => self::SUPPORT,
		);
	}

	/**
	 * @param array<string,array<int,array{priority:int,callback:string,file:string,line:int}>> $overrides Callbacks per hook.
	 * @return array<int,array<string,mixed>>
	 */
	private function callbacks( array $overrides ): array {
		$list = array();
		foreach ( $overrides as $hook => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$list[] = array(
					'hook'        => $hook,
					'callback'    => $callback['callback'],
					'file'        => HookInspector::relative_path( $callback['file'] ),
					'line'        => $callback['line'],
					'priority'    => $callback['priority'],
					'replacement' => HookInspector::LEGACY_HOOKS[ $hook ] ?? null,
				);
			}
		}
		return $list;
	}

	private function date( int $timestamp ): ?string {
		return $timestamp > 0 ? gmdate( 'c', $timestamp ) : null;
	}
}
