<?php
/**
 * W14 §25/§31 — a local mutual-exclusion guard so a manual "Sync now" click and a WP-Cron run
 * (or two overlapping cron runs) never process the same page concurrently.
 *
 * Atomicity discipline, CORRECTED during this codebase's own remediation-pass adversarial
 * re-verification — the original claim here ("add_option() can only ever have ONE concurrent
 * caller succeed") was FALSE: real WordPress core's add_option() issues `INSERT ... ON DUPLICATE
 * KEY UPDATE`, a genuine upsert that returns true to every concurrent caller, not just the
 * winner (verified directly against wp-includes/option.php). Acquiring a genuinely NEW lock now
 * goes through Atomic_Option_Claim::insert_new_row() instead — a real, plain INSERT (never an
 * upsert) against wp_options, whose own real UNIQUE KEY on option_name genuinely rejects a
 * concurrent collision as a distinct SQL error; see that class's own doc comment for the full
 * story. RECOVERING a stale (expired) lock remains best-effort, not hard-atomic — two callers
 * racing to recover the exact same already-expired lock in the exact same instant could
 * theoretically both believe they won; this narrower, already-disclosed risk is unchanged by this
 * correction. This is deliberately NOT the plugin's sole duplicate-prevention mechanism:
 * Article_Materializer's own Identity_Claim_Store (built on the SAME corrected primitive) is the
 * real defense-in-depth, this lock only makes the NORMAL (non-crashed) case race-free and cheap.
 *
 * No custom database table (§25: "no custom DB table unless necessary" — a single small option
 * with a bounded TTL is not that case; Atomic_Option_Claim still only ever writes to the existing
 * wp_options table).
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sync_Lock {

	const OPTION_NAME         = 'news_central_connector_sync_lock';
	const DEFAULT_TTL_SECONDS = 300;

	/** @var callable */
	private $time_source;

	/** @var callable */
	private $token_source;

	/**
	 * @param callable|null $time_source  Returns the current unix timestamp. Injectable so
	 *   staleness/recovery is deterministically testable without sleep()-based tests.
	 * @param callable|null $token_source Returns a fresh random owner-token string. Injectable
	 *   for deterministic race tests.
	 */
	public function __construct( ?callable $time_source = null, ?callable $token_source = null ) {
		$this->time_source  = $time_source ?: function () {
			return time();
		};
		$this->token_source = $token_source ?: function () {
			return bin2hex( random_bytes( 16 ) );
		};
	}

	/**
	 * @param int $ttl_seconds How long this lock is honoured before a later caller may treat it
	 *   as abandoned and recover it (§25: bounded TTL/recovery — a crashed run can never
	 *   permanently deadlock future syncs).
	 * @return string|null The owner token to pass to release(), or null if another still-valid
	 *   lock is currently held (caller should skip this run, not wait/retry in a loop).
	 */
	public function acquire( $ttl_seconds = self::DEFAULT_TTL_SECONDS ) {
		$now   = call_user_func( $this->time_source );
		$token = call_user_func( $this->token_source );
		$value = array( 'owner' => $token, 'expires_at' => $now + (int) $ttl_seconds );

		// The genuinely-uncontended-or-first-ever-lock path — real DB-level atomicity via a real
		// plain INSERT, see Atomic_Option_Claim's own doc comment for why this replaced add_option().
		if ( Atomic_Option_Claim::insert_new_row( self::OPTION_NAME, $value ) ) {
			return $token;
		}

		$current    = get_option( self::OPTION_NAME, null );
		$expires_at = ( is_array( $current ) && isset( $current['expires_at'] ) ) ? (int) $current['expires_at'] : 0;

		if ( ! is_array( $current ) || $expires_at <= $now ) {
			// Stale or malformed — recover it (best-effort, see class doc comment).
			update_option( self::OPTION_NAME, $value, false );
			return $token;
		}

		return null;
	}

	/**
	 * P1 fix (Sync_Lock TTL race) — a renewable lease/heartbeat: the ONLY way a legitimately
	 * still-running (not crashed) sync retains ownership for its ENTIRE execution without simply
	 * raising DEFAULT_TTL_SECONDS to an ever-larger magic number. The caller (Sync_Controller) calls
	 * this periodically WHILE still executing (once per materialized item — cheap, a single-row
	 * option write); as long as it renews meaningfully more often than the TTL, no other process
	 * can ever observe this lock as expired, so it can never be "recovered" out from under a run
	 * that is genuinely still alive. The moment a caller stops renewing (crash, PHP fatal, killed
	 * process), the lock's last-renewed expires_at is a real, bounded deadline — acquire()'s
	 * existing stale-recovery path takes over exactly as before, so crash recovery is unaffected.
	 *
	 * Same ownership check as release(): only extends if $token is STILL the current owner. If
	 * another caller already recovered this lock as stale (meaning OUR renewal came too late —
	 * should not happen in practice since renewal cadence is far shorter than the TTL, but must be
	 * handled correctly regardless), this returns false and the caller MUST stop processing
	 * immediately rather than continue believing it still holds exclusive ownership.
	 *
	 * @return bool True if renewed (we are still, provably, the sole owner). False if the lock was
	 *   already taken over by someone else — the caller no longer has exclusive ownership and must
	 *   stop.
	 */
	public function renew( $token, $ttl_seconds = self::DEFAULT_TTL_SECONDS ) {
		$current = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $current ) || ! isset( $current['owner'] ) || $current['owner'] !== $token ) {
			return false;
		}
		$now = call_user_func( $this->time_source );
		update_option( self::OPTION_NAME, array( 'owner' => $token, 'expires_at' => $now + (int) $ttl_seconds ), false );
		return true;
	}

	/**
	 * Only releases the lock if $token is still its current owner — a caller whose lock already
	 * expired and was taken over by someone else must never release the NEW owner's lock out
	 * from under them.
	 */
	/**
	 * W16 §4/§10 — read-only visibility for the Overview/Sync admin pages: is a run currently
	 * (genuinely, not-yet-expired) holding the lock? Never acquires, never mutates, never expires
	 * anything — a pure read of the same option acquire()/release() already use.
	 */
	public function is_locked() {
		$current = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $current ) || ! isset( $current['expires_at'] ) ) {
			return false;
		}
		return (int) $current['expires_at'] > call_user_func( $this->time_source );
	}

	public function release( $token ) {
		$current = get_option( self::OPTION_NAME, null );
		if ( is_array( $current ) && isset( $current['owner'] ) && $current['owner'] === $token ) {
			delete_option( self::OPTION_NAME );
			return true;
		}
		return false;
	}
}
