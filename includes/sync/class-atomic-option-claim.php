<?php
/**
 * P1 fix, corrected — a genuinely real DB-atomic "insert this option row, or fail if it already
 * exists" primitive, used by both Sync_Lock::acquire() and Identity_Claim_Store::try_claim() for
 * their fresh (uncontended) claim path.
 *
 * CRITICAL CORRECTION discovered during this remediation's own adversarial re-verification pass:
 * both classes originally relied on add_option(), documented (by both their own prior doc
 * comments, and by long-standing WordPress developer folklore) as "fails if the option already
 * exists." Independently verified against the real vendored WordPress core in this repository
 * (wp-includes/option.php, add_option()) that this is FALSE for modern WordPress — the real query
 * is `INSERT INTO wp_options (...) VALUES (...) ON DUPLICATE KEY UPDATE ...`, a genuine UPSERT.
 * MySQL/MariaDB report a nonzero affected-rows count for BOTH the fresh-insert branch (1 row) and
 * the duplicate-key-triggered UPDATE branch (2 rows, since the conflicting values always differ
 * here), so add_option() returns `true` to EVERY concurrent caller, not just the genuine winner —
 * the exact opposite of the atomicity guarantee both classes were built on. Two truly concurrent
 * callers could both believe they won a lock/claim they were actually racing for.
 *
 * Fixed the correct WordPress-compatible way, without a custom table: issue a REAL plain INSERT
 * (never ON DUPLICATE KEY UPDATE) directly via $wpdb against the existing wp_options table, and
 * let its own real UNIQUE KEY on option_name reject a genuine collision as a real, distinct SQL
 * error — the same insert-and-let-the-unique-constraint-decide idiom this project's own .NET side
 * already uses (EfWebhookEventStore/EfArticleImageDiscoveryStore's "insert; a duplicate-key
 * exception IS the correctness signal" pattern), applied here via WordPress's own $wpdb instead of
 * EF Core. $wpdb->query() returns false on ANY failure (a genuine duplicate-key collision, or any
 * other unexpected DB error) — both are safely treated identically as "did not win," never
 * assumed to be a collision specifically. No custom database table is created; this still writes
 * to the existing wp_options table WordPress itself already manages.
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Atomic_Option_Claim {

	/**
	 * @param string             $option_name A wp_options option_name — must not already exist.
	 * @param array<string,mixed> $value       Serialized via maybe_serialize(), exactly like the
	 *   real add_option() does, so get_option()/update_option() continue to read it back correctly.
	 * @return bool True only if this call genuinely, atomically created the row for the first
	 *   time. False on any failure, including the expected case where another caller already won.
	 */
	public static function insert_new_row( $option_name, array $value ) {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			// Defensive only — $wpdb is always available in any real WordPress request context;
			// this can only be reached in a malformed test/bootstrap environment.
			return false;
		}

		$serialized = maybe_serialize( $value );

		// suppress_errors() — a genuine duplicate-key collision is an EXPECTED, routine outcome
		// here (it is how the losing side of a real race is detected), not a real application
		// error; avoid WordPress's default behavior of printing DB errors to output/logs for this
		// specific, anticipated case. Restored immediately after, regardless of outcome.
		$previous_suppress = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deliberate: an atomic INSERT is the only race-free claim primitive; add_option()/update_option() cannot report which concurrent caller won. Writes are never cacheable, and the table name is core's own $wpdb->options.
		$result             = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')",
				$option_name,
				$serialized
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->suppress_errors( $previous_suppress );

		return false !== $result && 0 !== $result;
	}
}
