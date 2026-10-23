<?php
/**
 * Handles the topic-selection/category-mapping form submission. W13 §23's locked save order:
 * validate the submission -> replace the Site's subscriptions on Central (the authoritative
 * write) -> store the local WordPress category mapping for each selected topic -> if Central
 * fails, NOTHING local changes (§22: Central-unavailable must never destroy local state); if
 * Central succeeds but a local mapping write fails, the save is still reported a (degraded)
 * success, since the authoritative subscription change already took effect.
 *
 * Deliberately not hook-registered here — same "pure, directly unit-testable controller"
 * discipline as Settings_Controller/Connection_Test_Controller; Admin_Controller wires the
 * admin-post.php action.
 */

namespace NewsCentralConnector\Admin;

use NewsCentralConnector\Api\Central_Client;
use NewsCentralConnector\Api\Central_Result;
use NewsCentralConnector\Api\Http_Transport;
use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Settings;
use NewsCentralConnector\Mapping\Category_Mapping_Store;
use NewsCentralConnector\Mapping\Subscription_Snapshot;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Subscription_Controller {

	const NONCE_ACTION = 'news_central_connector_subscriptions';
	const NONCE_FIELD  = 'news_central_connector_subscriptions_nonce';

	/**
	 * P0 fix — a real submitted `wp_categories` value cannot be distinguished from "this form
	 * never renders mapping controls at all" (Choose News) purely by array presence: WordPress
	 * never submits ANY entry for an unchecked checkbox group or an empty <select multiple>, so a
	 * form that legitimately clears every mapped category for a topic produces the exact same
	 * $post_data shape (no `wp_categories[key]` at all) as a form that never intended to touch
	 * mapping in the first place. Only a form that actually renders mapping controls (Map
	 * Categories, the Advanced News Selection page) sends this marker; Choose News does not.
	 * Absent, this method must NEVER write to Category_Mapping_Store for ANY key — the mapping
	 * loop below is skipped entirely, leaving every existing mapping exactly as it was.
	 */
	const MAPPING_FIELD_PRESENT = 'wp_categories_submitted';

	/** @var Settings */
	private $settings;

	/** @var Credential_Store */
	private $credential_store;

	/** @var Http_Transport */
	private $transport;

	/** @var Category_Mapping_Store */
	private $mapping_store;

	/** @var Subscription_Snapshot W16 §4 — local, zero-extra-call cache for Overview's subscription count. */
	private $snapshot;

	public function __construct( Settings $settings, Credential_Store $credential_store, Http_Transport $transport, Category_Mapping_Store $mapping_store, ?Subscription_Snapshot $snapshot = null ) {
		$this->settings         = $settings;
		$this->credential_store = $credential_store;
		$this->transport        = $transport;
		$this->mapping_store    = $mapping_store;
		$this->snapshot         = $snapshot ?: new Subscription_Snapshot();
	}

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post():
	 *   - the nonce field
	 *   - 'category_keys' => string[] the selected Central taxonomy keys (the Site's complete
	 *     new subscription set — a full replace, not an incremental change, §17)
	 *   - 'wp_categories' => array<string,string[]> category_key => submitted WordPress
	 *     category term ids for that key (e.g. wp_categories[sports][]=12)
	 * @return Subscription_Save_Result
	 */
	public function handle_save( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return Subscription_Save_Result::unauthorized();
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return Subscription_Save_Result::invalid_nonce();
		}

		$base_url   = $this->settings->effective_base_url();
		$credential = $this->credential_store->get();
		if ( '' === $credential ) {
			return Subscription_Save_Result::not_configured();
		}

		$category_keys = $this->sanitize_category_keys( $post_data );

		$client = new Central_Client( $this->transport, $base_url, $credential );
		$result = $client->replace_subscriptions( $category_keys );

		if ( Central_Result::SUBSCRIPTIONS_LOADED !== $result->outcome() ) {
			// §22 — Central rejected or could not be reached: no local mapping is touched, so
			// local state is never left inconsistent with a subscription change that never
			// actually took effect on Central.
			return Subscription_Save_Result::central_error( $result->outcome() );
		}

		// W16 §4 — cache what Central just confirmed, so Overview can show a subscription count
		// without ever calling Central itself. Zero new remote calls: this is the reply to the
		// call this method was already making.
		$this->snapshot->record( $category_keys, time() );

		$degraded = false;

		// P0 fix (see MAPPING_FIELD_PRESENT doc comment) — a submission from a form that never
		// renders any mapping control (Choose News) must leave EVERY existing mapping untouched,
		// for every key, including keys that remain selected in this same submission. Only a form
		// that actually intends to manage mapping sends the marker.
		if ( ! empty( $post_data[ self::MAPPING_FIELD_PRESENT ] ) ) {
			$raw_wp_categories = isset( $post_data['wp_categories'] ) && is_array( $post_data['wp_categories'] )
				? $post_data['wp_categories']
				: array();

			// §9 — RETAIN, DON'T DESTROY: only the SELECTED keys' mappings are touched here. A
			// category the admin did not select in this submission keeps whatever mapping it
			// already had, even though it is no longer part of the active subscription set.
			foreach ( $category_keys as $category_key ) {
				$submitted = isset( $raw_wp_categories[ $category_key ] ) && is_array( $raw_wp_categories[ $category_key ] )
					? $raw_wp_categories[ $category_key ]
					: array();

				$term_ids = array();
				foreach ( $submitted as $raw_id ) {
					$term_id = is_scalar( $raw_id ) ? absint( $raw_id ) : 0;
					if ( $term_id <= 0 ) {
						continue;
					}
					// §11/§12/§29 — only a real WordPress category is accepted; a stale/invalid id
					// (a deleted category, a typo'd value) is dropped rather than trusted blindly.
					if ( null !== get_category( $term_id ) ) {
						$term_ids[] = $term_id;
					} else {
						$degraded = true;
					}
				}

				try {
					$this->mapping_store->set_for_key( $category_key, $term_ids );
				} catch ( \Throwable $e ) {
					$degraded = true;
				}
			}
		}

		return $degraded ? Subscription_Save_Result::saved_degraded() : Subscription_Save_Result::saved();
	}

	/** @return string[] Deduplicated, sanitized category keys — empty means "unsubscribe from everything." */
	private function sanitize_category_keys( array $post_data ) {
		if ( ! isset( $post_data['category_keys'] ) || ! is_array( $post_data['category_keys'] ) ) {
			return array();
		}

		$keys = array();
		foreach ( $post_data['category_keys'] as $raw_key ) {
			if ( ! is_string( $raw_key ) ) {
				continue;
			}
			$key = sanitize_text_field( $raw_key );
			if ( '' !== $key ) {
				$keys[] = $key;
			}
		}
		return array_values( array_unique( $keys ) );
	}
}
