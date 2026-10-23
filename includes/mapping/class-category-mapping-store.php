<?php
/**
 * W13 §6/§21 — persists this site's Central-taxonomy-key -> WordPress-category-term-id
 * mapping. A single namespaced option, autoload disabled (mirrors Settings/Credential_Store —
 * §6 requires justification+STOP before a custom DB table, and a small per-site key/value map
 * has no need for one).
 *
 * W13 §9 — RETAIN, DON'T DESTROY: nothing in this class is ever called automatically as a
 * side effect of a Central subscription change. A mapping entered here for a Central category
 * key survives even if that Site later unsubscribes from the category, or if Central becomes
 * unavailable — only an explicit admin action (set_for_key()/remove_for_key(), both only ever
 * called from a deliberate admin form submission) changes what is stored.
 *
 * WordPress term IDs are read and written here freely — this is the ONE place they are allowed
 * to exist in this plugin's persistent state. They must never be sent to Central (§5) and never
 * appear in any Central_Client request/response handling.
 */

namespace NewsCentralConnector\Mapping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Category_Mapping_Store {

	const OPTION_NAME = 'news_central_connector_category_mappings';

	/** @return array<string,int[]> Central category key => list of WordPress category term ids. */
	public function get_all() {
		$value = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $value ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $value as $category_key => $term_ids ) {
			if ( ! is_string( $category_key ) || '' === $category_key || ! is_array( $term_ids ) ) {
				continue;
			}
			$normalized[ $category_key ] = array_values( array_unique( array_map( 'intval', $term_ids ) ) );
		}
		return $normalized;
	}

	/** @return int[] Empty if this Central category key has no mapping yet. */
	public function get_for_key( $category_key ) {
		$all = $this->get_all();
		return isset( $all[ $category_key ] ) ? $all[ $category_key ] : array();
	}

	/**
	 * @param string $category_key A Central taxonomy key (e.g. "sports").
	 * @param int[]  $wp_category_term_ids One or more real WordPress category term ids. An
	 *   empty array is equivalent to remove_for_key() — no mapping is the same state as an
	 *   explicitly-cleared one.
	 */
	public function set_for_key( $category_key, array $wp_category_term_ids ) {
		$all = $this->get_all();

		$term_ids = array_values( array_unique( array_map( 'intval', $wp_category_term_ids ) ) );
		if ( empty( $term_ids ) ) {
			unset( $all[ $category_key ] );
		} else {
			$all[ $category_key ] = $term_ids;
		}

		update_option( self::OPTION_NAME, $all, false );
	}

	public function remove_for_key( $category_key ) {
		$all = $this->get_all();
		if ( ! isset( $all[ $category_key ] ) ) {
			return false;
		}
		unset( $all[ $category_key ] );
		update_option( self::OPTION_NAME, $all, false );
		return true;
	}
}
