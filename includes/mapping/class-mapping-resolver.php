<?php
/**
 * W13 §30 — resolves a Central taxonomy category to the WordPress category term id(s) it
 * should map to, for W14's post-creation path to consume. Not wired into anything in W13 —
 * W13 is configuration/mapping only (§0: no Post creation this wave).
 *
 * Pure logic, no WordPress function calls, no I/O — every input it needs (the taxonomy's
 * parent-key chain, the stored mapping) is passed in by the caller, so this is unit-testable
 * with plain arrays and safe to call from any future runtime context (admin, WP-Cron, CLI)
 * without touching the database or an HTTP client itself.
 */

namespace NewsCentralConnector\Mapping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mapping_Resolver {

	private function __construct() {
	}

	/**
	 * Rule: the most-specific explicit mapping for $category_key wins; if none exists, walk up
	 * the parent chain and use the nearest ANCESTOR that has an explicit mapping; if nothing in
	 * the chain is mapped, resolve to no WordPress category at all (an empty array) rather than
	 * guessing.
	 *
	 * @param string                    $category_key  The Central category to resolve (e.g. "sports.football").
	 * @param array<string,string|null> $parent_by_key  Every known Central category key => its
	 *   parent key (or null for a top-level category) — the same key/parentKey shape
	 *   GET /api/v1/taxonomy returns, never a WordPress concept.
	 * @param array<string,int[]>       $mappings       Category_Mapping_Store::get_all()'s shape:
	 *   Central category key => one-or-more WordPress category term ids.
	 * @return int[] The resolved WordPress category term ids, or an empty array if nothing in
	 *   $category_key's own chain (itself or any ancestor) has a mapping.
	 */
	public static function resolve( $category_key, array $parent_by_key, array $mappings ) {
		$current = $category_key;
		$visited = array();

		// The cycle guard defends against malformed/cyclic input to THIS pure function — the
		// real seeded taxonomy is separately proven cycle-free against real data (see
		// SiteSubscriptionStoreDatabaseTests), but nothing stops a caller here from passing a
		// bad $parent_by_key, and this must never hang regardless.
		while ( null !== $current && ! in_array( $current, $visited, true ) ) {
			if ( ! empty( $mappings[ $current ] ) ) {
				return $mappings[ $current ];
			}
			$visited[] = $current;
			$current = isset( $parent_by_key[ $current ] ) ? $parent_by_key[ $current ] : null;
		}

		return array();
	}
}
