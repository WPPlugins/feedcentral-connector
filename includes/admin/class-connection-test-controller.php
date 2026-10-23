<?php
/**
 * The explicit, user-triggered connection test (§14). Never runs
 * automatically on admin page load, never retries automatically (§15) —
 * one click, one GET /api/v1/me call, one recorded result.
 */

namespace NewsCentralConnector\Admin;

use NewsCentralConnector\Api\Central_Client;
use NewsCentralConnector\Api\Central_Result;
use NewsCentralConnector\Api\Http_Transport;
use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Installation_Identity;
use NewsCentralConnector\Config\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Connection_Test_Controller {

	const NONCE_ACTION = 'news_central_connector_connection_test';
	const NONCE_FIELD  = 'news_central_connector_connection_test_nonce';

	/** @var Http_Transport */
	private $transport;

	/** @var Settings */
	private $settings;

	/** @var Credential_Store */
	private $credential_store;

	/** @var Installation_Identity */
	private $installation_identity;

	public function __construct( Http_Transport $transport, Settings $settings, Credential_Store $credential_store, Installation_Identity $installation_identity ) {
		$this->transport = $transport;
		$this->settings = $settings;
		$this->credential_store = $credential_store;
		$this->installation_identity = $installation_identity;
	}

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post() (for the nonce only).
	 * @return Central_Result|null Null means the request itself was rejected (auth/nonce) before any Central call was attempted.
	 */
	public function run( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return null;
		}

		$base_url   = $this->settings->effective_base_url();
		$credential = $this->credential_store->get();

		if ( '' === $credential ) {
			$result = Central_Result::unavailable();
			$this->record( $result );
			return $result;
		}

		$client = new Central_Client( $this->transport, $base_url, $credential );
		$result = $client->me();

		// Product Boundary wave — /me itself is audience-neutral (both Public API and Connector
		// credentials may authenticate), so a successful /me alone never proves this credential is
		// actually valid FOR THE CONNECTOR PRODUCT.
		//
		// Site Identity Hardening wave — calling register_installation() (POST /api/v1/trial)
		// here, rather than the read-only GET, is what makes this Connection Test double as the
		// manual/Advanced onboarding's REAL ownership-proof moment: it reports THIS installation's
		// own actual home_url() and Installation UUID, which Central evaluates through the same
		// canonical Trial boundary the one-click flow uses. A Public API (or any non-Connector)
		// credential is caught here via WRONG_AUDIENCE, reported honestly, never silently treated
		// as "Connected." Safe to call on every Connection Test click — a Site that already has a
		// Trial record simply reports 'alreadyUsed' again, never a second grant.
		if ( $result->is_connected() ) {
			$registration_result = $client->register_installation( home_url( '/' ), $this->installation_identity->get() );
			if ( Central_Result::WRONG_AUDIENCE === $registration_result->outcome() ) {
				$result = $registration_result;
			} elseif ( Central_Result::TRIAL_LOADED === $registration_result->outcome() ) {
				$registration_payload = $registration_result->trial();
				if ( is_array( $registration_payload ) && isset( $registration_payload['outcome'] ) ) {
					$this->settings->record_trial_registration( $registration_payload['outcome'], time() );
				}
			}
		}

		$this->record( $result );

		return $result;
	}

	private function record( Central_Result $result ) {
		$this->settings->record_connection_test(
			$result->outcome(),
			self::safe_message( $result ),
			time()
		);
	}

	/**
	 * The only place outcome -> admin-facing text is decided, so the WordPress-aware admin page
	 * and any future surface (e.g. a REST diagnostics endpoint) render the identical message.
	 */
	public static function safe_message( Central_Result $result ) {
		switch ( $result->outcome() ) {
			case Central_Result::CONNECTED:
				return __( 'Connected.', 'feedcentral-connector' );
			case Central_Result::UNAUTHENTICATED:
				return __( 'Authentication failed. Check the configured credential.', 'feedcentral-connector' );
			case Central_Result::SCOPE_DENIED:
				return __( 'This credential does not have account.read access. Contact your FeedCentral administrator.', 'feedcentral-connector' );
			case Central_Result::WRONG_AUDIENCE:
				return __( 'This is a Public API credential, not a WordPress Connector credential. Issue a WordPress Connector credential in the Portal and paste that one here instead.', 'feedcentral-connector' );
			case Central_Result::FORBIDDEN:
				return __( 'Access denied by FeedCentral.', 'feedcentral-connector' );
			case Central_Result::RATE_LIMITED:
				$retry_after = $result->retry_after_seconds();
				if ( null !== $retry_after ) {
					/* translators: %d: seconds to wait before retrying */
					return sprintf( __( 'Rate limited by FeedCentral. Try again in %d second(s).', 'feedcentral-connector' ), $retry_after );
				}
				return __( 'Rate limited by FeedCentral. Try again shortly.', 'feedcentral-connector' );
			case Central_Result::UNAVAILABLE:
				return __( 'FeedCentral is unreachable. Check the base URL and network connectivity.', 'feedcentral-connector' );
			case Central_Result::MALFORMED_RESPONSE:
				return __( 'FeedCentral returned an unexpected response.', 'feedcentral-connector' );
			case Central_Result::UNEXPECTED_STATUS:
				return __( 'FeedCentral returned an unexpected status.', 'feedcentral-connector' );
			default:
				return __( 'Unknown connection test outcome.', 'feedcentral-connector' );
		}
	}
}
