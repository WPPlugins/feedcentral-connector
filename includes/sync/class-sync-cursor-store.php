<?php
/**
 * W14 §6/§7/§47 — the plugin's local incremental-sync position and last-run status. One
 * namespaced, autoload-disabled option (same shape/justification as Settings/Category_Mapping_Store
 * — a single small value has no need for a custom table, and W14 §6 requires justification+STOP
 * before adding one).
 *
 * Explicit states this class distinguishes (§6):
 *   - no cursor yet            -> cursor() returns null, has_ever_succeeded() is false
 *   - cursor successfully advanced -> record_success() moved cursor() forward
 *   - cursor NOT advanced because one/more entries failed -> record_failure() leaves cursor()
 *     exactly where it was; a "last attempted but not successful" outcome is visible separately
 *     from the cursor itself (§7: never persist a failed attempt AS IF it were a successful one).
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sync_Cursor_Store {

	const OPTION_NAME = 'news_central_connector_sync_status';

	const OUTCOME_SUCCESS           = 'success';
	const OUTCOME_PARTIAL_FAILURE   = 'partial_failure';
	const OUTCOME_LOCKED            = 'locked';
	const OUTCOME_NOT_CONFIGURED    = 'not_configured';
	const OUTCOME_CENTRAL_ERROR     = 'central_error';
	const OUTCOME_CONTRACT_ERROR    = 'contract_error';

	/** Connector 1.1.1 — an unexpected, unclassified \Throwable escaped the sync execution path (a
	 * bug, not a Central/network/config condition any other OUTCOME_* already names). Recorded so
	 * this run's failure is durably visible even though nothing anticipated this specific case. */
	const OUTCOME_RUNTIME_EXCEPTION = 'runtime_exception';

	/** P1 fix (Sync_Lock TTL race) — this run's renewable lease heartbeat (Sync_Lock::renew())
	 * reported it no longer holds exclusive ownership (another execution already recovered the
	 * lock as stale, an extremely narrow race — see Sync_Lock::renew()'s own doc comment). Stops
	 * immediately, never advances the cursor past whatever was in flight, exactly like any other
	 * mid-page stop — safely retried on a later run. */
	const OUTCOME_LOCK_LOST = 'lock_lost';

	/** @return string|null The opaque cursor to resume from, or null for "start of feed" (never yet successfully synced a page). Never parsed/decoded here — see Central_Client::feed()'s own doc comment. */
	public function cursor() {
		$state = $this->state();
		return isset( $state['cursor'] ) && is_string( $state['cursor'] ) ? $state['cursor'] : null;
	}

	/** @return array{cursor:string|null,last_attempt_at:int|null,last_success_at:int|null,last_outcome:string|null,last_error_summary:string|null,last_counts:array|null,last_error_reason:string|null} Full status, safe to render in the admin UI (no secret, no raw response body). */
	public function state() {
		$value = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $value ) ) {
			return $this->empty_state();
		}
		return array_merge( $this->empty_state(), $value );
	}

	/**
	 * The page just processed reached a durable terminal state for every required entry —
	 * advance the cursor to the page's own nextCursor (§7: only after full-page success).
	 *
	 * @param string|null          $next_cursor Central's own opaque nextCursor for this page —
	 *   stored verbatim, never synthesized (§5).
	 * @param array<string,int>    $counts      This page's received/created/updated/unchanged/failed/... tally.
	 * @param int                  $timestamp   Caller-supplied so this stays deterministically testable — never calls time() itself.
	 */
	public function record_success( $next_cursor, array $counts, $timestamp ) {
		$this->save(
			array(
				'cursor'             => $next_cursor,
				'last_attempt_at'    => (int) $timestamp,
				'last_success_at'    => (int) $timestamp,
				'last_outcome'       => self::OUTCOME_SUCCESS,
				'last_error_summary' => null,
				'last_error_reason'  => null,
				'last_counts'        => $counts,
			)
		);
	}

	/**
	 * The run stopped before completing a page — cursor is deliberately left untouched (§7: a
	 * failed/partial attempt must never be persisted as if it succeeded).
	 *
	 * @param string             $outcome   One of the OUTCOME_* constants above.
	 * @param string             $summary   A short, safe (no secret/raw body) description.
	 * @param array<string,int>  $counts    Whatever this run tallied before stopping.
	 * @param int                $timestamp Caller-supplied, see record_success().
	 */
	public function record_failure( $outcome, $summary, array $counts, $timestamp, $reason = null ) {
		$state                      = $this->state();
		$state['last_attempt_at']    = (int) $timestamp;
		$state['last_outcome']       = (string) $outcome;
		$state['last_error_summary'] = (string) $summary;
		// 1.2.0 — the Central_Result outcome behind an OUTCOME_CENTRAL_ERROR (e.g. 'capability_not_entitled'), so the admin UI can offer the
		// matching next step (Refusal_Guidance). Null for every other failure. Absent in a state written by 1.1.2: empty_state() supplies null.
		$state['last_error_reason']  = null !== $reason ? (string) $reason : null;
		$state['last_counts']        = $counts;
		// 'cursor' and 'last_success_at' are deliberately NOT touched here.
		$this->save( $state );
	}

	private function save( array $state ) {
		update_option( self::OPTION_NAME, array_merge( $this->empty_state(), $state ), false );
	}

	private function empty_state() {
		return array(
			'cursor'             => null,
			'last_attempt_at'    => null,
			'last_success_at'    => null,
			'last_outcome'       => null,
			'last_error_summary' => null,
			'last_counts'        => null,
			'last_error_reason'  => null,
		);
	}
}
