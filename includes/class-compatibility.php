<?php
/**
 * Environment compatibility guard. Runs BEFORE any other plugin code loads
 * (see news-connector.php) so an unsupported environment never reaches a
 * line of code that assumes PHP 7.4+/WP 6.0+ syntax or functions — the
 * check itself must therefore only use PHP syntax valid on every PHP
 * version this plugin could plausibly be installed under.
 */

namespace NewsCentralConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Compatibility {

	/**
	 * @return string[] Human-readable reasons the environment fails the baseline. Empty = compatible.
	 */
	public static function failures() {
		$failures = array();

		if ( version_compare( PHP_VERSION, Version::MIN_PHP_VERSION, '<' ) ) {
			$failures[] = sprintf(
				'PHP %1$s or higher is required (running %2$s).',
				Version::MIN_PHP_VERSION,
				PHP_VERSION
			);
		}

		// $wp_version, not the WP_VERSION constant — reliably set this early in the load order.
		global $wp_version;
		if ( isset( $wp_version ) && version_compare( $wp_version, Version::MIN_WP_VERSION, '<' ) ) {
			$failures[] = sprintf(
				'WordPress %1$s or higher is required (running %2$s).',
				Version::MIN_WP_VERSION,
				$wp_version
			);
		}

		return $failures;
	}

	public static function is_compatible() {
		return empty( self::failures() );
	}

	/**
	 * Safe failure path: an admin notice, never a fatal error or white screen.
	 * Registered instead of the plugin's real bootstrap when incompatible.
	 */
	public static function register_incompatibility_notice() {
		add_action(
			'admin_notices',
			function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				foreach ( self::failures() as $failure ) {
					printf(
						'<div class="notice notice-error"><p>%1$s %2$s</p></div>',
						esc_html__( 'FeedCentral Connector cannot run:', 'feedcentral-connector' ),
						esc_html( $failure )
					);
				}
			}
		);
	}
}
