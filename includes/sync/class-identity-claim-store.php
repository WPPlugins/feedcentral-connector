<?php
/**
 * P1 fix (concurrent duplicate-post race) — a durable, DB-atomic reservation that at most ONE
 * concurrent sync execution may ever begin materializing a brand-new WordPress Post for a given
 * Central Article Id, even if Sync_Lock's own exclusion is ever bypassed by a genuine race (the
 * lock makes the NORMAL case race-free; this is the real defense-in-depth Article_Materializer's
 * own doc comment already promises, now actually enforced rather than merely a non-atomic
 * find-then-insert lookup).
 *
 * CORRECTED during this remediation's own adversarial re-verification pass — the original design
 * here (like Sync_Lock's own original design) assumed add_option() "can only ever have ONE
 * concurrent caller succeed." Verified FALSE against real WordPress core (wp-includes/option.php):
 * add_option() issues `INSERT ... ON DUPLICATE KEY UPDATE`, a genuine upsert that returns true to
 * every concurrent caller, not just the winner. Now uses Atomic_Option_Claim::insert_new_row() — a
 * real, plain INSERT (never an upsert) against the existing wp_options table, whose own real
 * UNIQUE KEY on option_name genuinely rejects a concurrent collision as a distinct SQL error; see
 * that class's own doc comment for the full story. Still no custom table, still the smallest
 * WordPress-compatible correct mechanism available on this platform — just the real one this time.
 * A claim is scoped to one Central Article Id, keyed by its md5 (an arbitrary-length GUID/string
 * is not itself a safe WordPress option-name character set).
 *
 * Bounded TTL (same reasoning as Sync_Lock's own DEFAULT_TTL_SECONDS): if the process that won a
 * claim crashes before ever releasing it (create() never returns), the claim must not permanently
 * block that one article from ever being retried. release() is called on both success (the claim
 * is no longer needed once the real Post exists — find_existing_post_id() supersedes it) and
 * on a failed create() (so a legitimate retry is never blocked by a lingering claim).
 *
 * Disclosed limitation, deliberate — NOT covered by Uninstaller::option_names() (a fixed list of
 * single named options; this class's option names are dynamic, one per article id, so a wildcard
 * would need new $wpdb-prefix-delete infrastructure this plugin does not otherwise have). In the
 * normal path (every claim is released within the same request, success or failure) zero rows
 * ever linger. Only a genuine hard crash between try_claim() and release() leaves one row behind,
 * self-bounded by DEFAULT_TTL_SECONDS (the very next sync attempt for that one article reclaims
 * and then releases it normally) — a narrow, self-healing edge case judged disproportionate to
 * building new uninstall infrastructure for.
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Identity_Claim_Store {

	const OPTION_PREFIX      = 'news_central_connector_claim_';
	const DEFAULT_TTL_SECONDS = 60;

	/** @var callable */
	private $time_source;

	public function __construct( ?callable $time_source = null ) {
		$this->time_source = $time_source ?: function () {
			return time();
		};
	}

	/**
	 * @param string $article_id The Central Article Id (the same identity Article_Materializer
	 *   already uses — see Post_Meta_Keys::ARTICLE_ID).
	 * @return bool True if this call won the claim (safe to proceed to the real Post-insert step in
	 *   Article_Materializer::create()). False if
	 *   another still-live execution already holds it — the caller must NOT create a Post for this
	 *   article right now; a later run will see the real Post via the normal identity lookup once
	 *   the winner finishes, or may safely re-claim once this claim's TTL passes if the winner
	 *   crashed before finishing.
	 */
	public function try_claim( $article_id, $ttl_seconds = self::DEFAULT_TTL_SECONDS ) {
		$option_name = self::option_name_for( $article_id );
		$now         = call_user_func( $this->time_source );
		$value       = array( 'claimed_at' => $now, 'expires_at' => $now + (int) $ttl_seconds );

		// The genuinely-uncontended-or-first-ever-claim path — real DB-level atomicity via a real
		// plain INSERT, see Atomic_Option_Claim's own doc comment for why this replaced add_option().
		if ( Atomic_Option_Claim::insert_new_row( $option_name, $value ) ) {
			return true;
		}

		$current    = get_option( $option_name, null );
		$expires_at = ( is_array( $current ) && isset( $current['expires_at'] ) ) ? (int) $current['expires_at'] : 0;

		if ( ! is_array( $current ) || $expires_at <= $now ) {
			// Stale or malformed — the prior claimant never finished (crashed) and its window has
			// passed; recover it (best-effort, same class of guarantee as Sync_Lock's own recovery).
			update_option( $option_name, $value, false );
			return true;
		}

		return false;
	}

	public function release( $article_id ) {
		delete_option( self::option_name_for( $article_id ) );
	}

	private static function option_name_for( $article_id ) {
		return self::OPTION_PREFIX . md5( (string) $article_id );
	}
}
