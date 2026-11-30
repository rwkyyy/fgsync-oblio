<?php
/**
 * Inspects the WordPress hook system for third-party overrides.
 *
 * @package FGSyncOblio
 */

declare( strict_types=1 );

namespace FGSyncOblio\Extensibility;

final class HookInspector {

	/**
	 * Hooks the old Oblio plugin fired, with the FGSync hook that replaces each.
	 */
	public const LEGACY_HOOKS = array(
		'woocommerce_oblio_invoice_data'   => 'oblio_fgwoo_document_data',
		'woocommerce_oblio_invoice_result' => 'oblio_fgwoo_document_issued',
	);

	private HookRegistry $registry;

	public function __construct( HookRegistry $registry ) {
		$this->registry = $registry;
	}

	public function overrides_for( string $hook ): array {
		global $wp_filter;

		if ( empty( $wp_filter[ $hook ] ) || ! isset( $wp_filter[ $hook ]->callbacks ) ) {
			return array();
		}

		$plugin_dir = defined( 'FGSYNC_OBLIO_DIR' ) ? FGSYNC_OBLIO_DIR : '';
		$overrides  = array();

		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $registered ) {
				$described = $this->describe( $registered['function'] ?? null );
				if ( null === $described ) {
					continue;
				}

				if ( '' !== $plugin_dir && 0 === strpos( $described['file'], $plugin_dir ) ) {
					continue;
				}
				$overrides[] = array( 'priority' => (int) $priority ) + $described;
			}
		}

		return $overrides;
	}

	public function all_overrides(): array {
		return $this->overrides_on( array_keys( $this->registry->all() ) );
	}

	/**
	 * Callbacks on the old plugin's hooks, which FGSync never fires.
	 *
	 * @return array<string,array<int,array{priority:int,callback:string,file:string,line:int}>>
	 */
	public function legacy_overrides(): array {
		return $this->overrides_on( array_keys( self::LEGACY_HOOKS ) );
	}

	public static function relative_path( string $file ): string {
		if ( defined( 'WP_CONTENT_DIR' ) && 0 === strpos( $file, WP_CONTENT_DIR ) ) {
			return ltrim( substr( $file, strlen( WP_CONTENT_DIR ) ), '/' );
		}
		return basename( $file );
	}

	/**
	 * @param array<int,string> $hooks Hook names.
	 * @return array<string,array<int,array{priority:int,callback:string,file:string,line:int}>>
	 */
	private function overrides_on( array $hooks ): array {
		$result = array();
		foreach ( $hooks as $hook ) {
			$overrides = $this->overrides_for( $hook );
			if ( ! empty( $overrides ) ) {
				$result[ $hook ] = $overrides;
			}
		}
		return $result;
	}

	public function has_any_override(): bool {
		foreach ( array_keys( $this->registry->all() ) as $hook ) {
			if ( ! empty( $this->overrides_for( $hook ) ) ) {
				return true;
			}
		}
		return false;
	}

	private function describe( $callback ): ?array {
		try {
			if ( $callback instanceof \Closure ) {
				$reflection = new \ReflectionFunction( $callback );
				return $this->from_reflection( 'closure', $reflection );
			}
			if ( is_string( $callback ) ) {
				if ( strpos( $callback, '::' ) !== false ) {
					list( $class, $method ) = explode( '::', $callback, 2 );
					$reflection             = new \ReflectionMethod( $class, $method );
					return $this->from_reflection( $callback, $reflection );
				}
				$reflection = new \ReflectionFunction( $callback );
				return $this->from_reflection( $callback, $reflection );
			}
			if ( is_array( $callback ) && count( $callback ) === 2 ) {
				$class      = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
				$reflection = new \ReflectionMethod( $class, (string) $callback[1] );
				return $this->from_reflection( $class . '::' . $callback[1], $reflection );
			}
		} catch ( \Throwable $exception ) {
			return null;
		}

		return null;
	}

	private function from_reflection( string $name, $reflection ): array {
		return array(
			'callback' => $name,
			'file'     => (string) $reflection->getFileName(),
			'line'     => (int) $reflection->getStartLine(),
		);
	}
}
