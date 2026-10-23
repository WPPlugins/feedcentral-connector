<?php
/**
 * W14 — orchestrates one incremental sync run: fetch Central taxonomy + local category mapping
 * once, then page through GET /api/v1/feed via Central_Client::feed(), materializing each item
 * via Article_Materializer, advancing the local cursor ONLY after every required entry in a page
 * reaches a durable terminal state (§7 — the hard no-silent-loss rule this whole wave exists to
 * satisfy). Deliberately not hook-registered here — same "pure, directly testable controller"
 * discipline as Subscription_Controller; the cron callback and the manual admin-post handler
 * both just call run().
 */

namespace NewsCentralConnector\Sync;

use NewsCentralConnector\Api\Central_Client;
use NewsCentralConnector\Api\Central_Result;
use NewsCentralConnector\Api\Http_Transport;
use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Settings;
use NewsCentralConnector\Diagnostics\Logger;
use NewsCentralConnector\Mapping\Category_Mapping_Store;
use NewsCentralConnector\Media\Media_Materializer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sync_Controller {

	/** §23/§24 — the plugin-owned WP-Cron hook name. Registered unconditionally in Plugin::boot() (not gated by is_admin() — a cron request runs with is_admin()===false), scheduled on activation, unscheduled on deactivation. */
	const CRON_HOOK = 'news_central_connector_sync_cron';

	/** §21 — bounded pages per run; a run never fetches indefinitely. Continuation happens on a later run if HasMore remains true. */
	const MAX_PAGES_PER_RUN = 5;

	/** §21 — conservative default, not a locked production number. */
	const PAGE_SIZE = 50;

	/** §25 — bounded lock TTL; a crashed run can never permanently deadlock future syncs. */
	const LOCK_TTL_SECONDS = 300;

	const TRIGGER_MANUAL = 'manual';
	const TRIGGER_CRON   = 'cron';

	/** @var Settings */
	private $settings;

	/** @var Credential_Store */
	private $credential_store;

	/** @var Http_Transport */
	private $transport;

	/** @var Category_Mapping_Store */
	private $mapping_store;

	/** @var Sync_Cursor_Store */
	private $cursor_store;

	/** @var Sync_Lock */
	private $lock;

	/** @var Article_Materializer */
	private $materializer;

	/** @var Media_Materializer W15 — subordinate best-effort media stage (§18/§32: never affects $page_failed/cursor advance). */
	private $media_materializer;

	/** @var Tag_Materializer Complete WordPress Article wave — subordinate best-effort tag stage, same discipline as $media_materializer (never affects $page_failed/cursor advance). */
	private $tag_materializer;

	/** @var Sync_Settings Content Sync wave — the Site's configured max-new-articles-per-run budget. */
	private $sync_settings;

	public function __construct(
		Settings $settings,
		Credential_Store $credential_store,
		Http_Transport $transport,
		Category_Mapping_Store $mapping_store,
		?Sync_Cursor_Store $cursor_store = null,
		?Sync_Lock $lock = null,
		?Article_Materializer $materializer = null,
		?Media_Materializer $media_materializer = null,
		?Sync_Settings $sync_settings = null,
		?Tag_Materializer $tag_materializer = null
	) {
		$this->settings           = $settings;
		$this->credential_store   = $credential_store;
		$this->transport          = $transport;
		$this->mapping_store      = $mapping_store;
		$this->cursor_store       = $cursor_store ?: new Sync_Cursor_Store();
		$this->lock               = $lock ?: new Sync_Lock();
		$this->materializer       = $materializer ?: new Article_Materializer();
		$this->media_materializer = $media_materializer ?: new Media_Materializer();
		$this->sync_settings      = $sync_settings ?: new Sync_Settings();
		$this->tag_materializer   = $tag_materializer ?: new Tag_Materializer();
	}

	/**
	 * @param string $trigger One of the TRIGGER_* constants — recorded for diagnostics only,
	 *   behavior is identical regardless of who called it (§23/§24: the cron callback must work
	 *   exactly like the manual one, with no is_admin() dependency).
	 * @return array{outcome:string,summary:string|null,counts:array} counts always has
	 *   received/created/updated/unchanged/conflict/failed/pages keys, zero-filled if the run
	 *   stopped before processing anything.
	 */
	public function run( $trigger = self::TRIGGER_CRON ) {
		$now = time();

		$base_url   = $this->settings->effective_base_url();
		$credential = $this->credential_store->get();
		if ( '' === $credential ) {
			return $this->finish(
				Sync_Cursor_Store::OUTCOME_NOT_CONFIGURED,
				'FeedCentral credential is not configured.',
				$this->empty_counts(), $now
			);
		}

		// §25/§31 — concurrency guard: a manual click and a cron run (or two overlapping cron
		// runs) must never process the same page at once.
		$token = $this->lock->acquire( self::LOCK_TTL_SECONDS );
		if ( null === $token ) {
			// Deliberately NOT recorded into Sync_Cursor_Store — this must never overwrite the
			// real last outcome an admin needs to see with a transient "someone else was running."
			return array( 'outcome' => Sync_Cursor_Store::OUTCOME_LOCKED, 'summary' => 'Another sync run is already in progress.', 'counts' => $this->empty_counts() );
		}

		try {
			return $this->run_locked( $base_url, $credential, $now, $token );
		} finally {
			$this->lock->release( $token );
		}
	}

	private function run_locked( $base_url, $credential, $now, $token ) {
		// Connector 1.1.1 — $totals declared FIRST, before anything that could throw, so the
		// catch block below always has a defined (possibly still-empty) tally to persist rather
		// than needing an isset() guard.
		$totals = $this->empty_counts();

		try {
			return $this->run_locked_unsafe( $base_url, $credential, $now, $totals, $token );
		} catch ( \Throwable $e ) {
			// Connector 1.1.1 — the one gap the W35 Phase 12 audit found: every CLASSIFIED
			// failure already reaches Sync_Cursor_Store via finish() below, for both cron and
			// manual triggers (same run() -> run_locked() path). An unclassified \Throwable
			// (a bug, not a Central/network/config condition) previously unwound straight past
			// every finish() call site, leaving the cursor store silently stale instead of
			// reflecting the crash. Record it here — the ONE place both triggers already share —
			// then RETHROW: this must never silently swallow the error merely to update status.
			// WordPress's own error log (and any host-level error reporting) still sees this
			// exactly as before; the durable status record is additive, not a replacement.
			$this->cursor_store->record_failure(
				Sync_Cursor_Store::OUTCOME_RUNTIME_EXCEPTION,
				// Safe by construction: the exception's own message/trace is never persisted into
				// the always-admin-visible cursor store — only its class name, the same
				// "type name only, never the message" discipline WebhookProcessingService.cs
				// already uses on the .NET side for the same reason.
				sprintf( 'An unexpected internal error occurred (%s).', get_class( $e ) ),
				$totals,
				$now
			);

			Logger::error(
				'Unexpected exception during Connector sync run.',
				array(
					'exception_class' => get_class( $e ),
					'exception_message' => $e->getMessage(),
					'counts_so_far'    => $totals,
				)
			);

			throw $e;
		}
	}

	private function run_locked_unsafe( $base_url, $credential, $now, array &$totals, $token ) {
		$client = new Central_Client( $this->transport, $base_url, $credential );

		$taxonomy_result = $client->taxonomy();
		if ( Central_Result::TAXONOMY_LOADED !== $taxonomy_result->outcome() ) {
			return $this->finish(
				Sync_Cursor_Store::OUTCOME_CENTRAL_ERROR,
				$this->central_error_summary( $taxonomy_result ), $this->empty_counts(), $now
			);
		}

		$parent_by_key = array();
		foreach ( $taxonomy_result->taxonomy_items() as $row ) {
			$parent_by_key[ $row['key'] ] = $row['parentKey'];
		}
		$mappings = $this->mapping_store->get_all();

		$cursor = $this->cursor_store->cursor();
		// $totals is passed in by reference from run_locked() above (already zero-filled there)
		// — no longer (re)initialized here, so the catch block in run_locked() always sees this
		// method's real, current tally rather than a stale/overwritten copy.

		// Content Sync wave — this run's whole budget of NEW articles it may create, decremented as
		// each CREATED outcome comes back; never affects updates to already-materialized articles.
		$remaining_new_article_budget = $this->sync_settings->max_new_articles_per_run();

		for ( $page_index = 0; $page_index < self::MAX_PAGES_PER_RUN; $page_index++ ) {
			$feed_result = $client->feed( $cursor, self::PAGE_SIZE );

			// §26/§27/§28/§29 — every one of these (401/403 scope/403 entitlement/403 quota/
			// 429/network/5xx/malformed) stops the run here: no cursor advance past this page,
			// no aggressive retry, no Post deletion (this path never deletes anything at all).
			if ( Central_Result::FEED_LOADED !== $feed_result->outcome() ) {
				return $this->finish(
					Sync_Cursor_Store::OUTCOME_CENTRAL_ERROR,
					$this->central_error_summary( $feed_result ), $totals, $now
				);
			}

			$page   = $feed_result->feed_page();
			$items  = $page['items'];
			$totals['received'] += count( $items );
			$totals['pages']++;

			$page_failed = false;
			foreach ( $items as $item ) {
				// P1 fix (Sync_Lock TTL race) — heartbeat BEFORE each item, not just once per page:
				// a legitimate run retains ownership for its entire execution by renewing far more
				// often than LOCK_TTL_SECONDS, so no other execution can ever observe this lock as
				// expired while we are genuinely still alive (see Sync_Lock::renew()'s own doc
				// comment). If renew() ever reports we no longer hold it (lock already recovered by
				// someone else), STOP immediately — never process another item, never advance the
				// cursor past this partially-processed page.
				if ( ! $this->lock->renew( $token, self::LOCK_TTL_SECONDS ) ) {
					return $this->finish(
						Sync_Cursor_Store::OUTCOME_LOCK_LOST,
						'This run no longer holds exclusive ownership of the sync lock and stopped safely.',
						$totals, $now
					);
				}

				$result = $this->materializer->materialize( $item, $parent_by_key, $mappings, $now, $remaining_new_article_budget );
				if ( Article_Materializer::OUTCOME_FAILED === $result['outcome'] ) {
					$page_failed = true;
					$totals['failed']++;
					if ( Article_Materializer::REASON_RATE_LIMITED === $result['reason'] ) {
						$totals['rate_limited']++;
					}
					continue; // still process the rest of the page — one bad entry's cursor
							  // consequence is decided once, after the whole page is known.
				}
				if ( Article_Materializer::OUTCOME_CREATED === $result['outcome'] ) {
					--$remaining_new_article_budget;
				}
				$totals[ $this->count_bucket( $result['outcome'] ) ]++;

				// §18/§32 — media is subordinate to Article materialization: only ever attempted
				// once the Post has a durable id, and its own outcome (however it turns out) is
				// never folded into $page_failed or $totals['failed'] above.
				if ( null !== $result['post_id'] ) {
					$this->media_materializer->materialize( $result['post_id'], $item );
					// Complete WordPress Article wave — tags are the same subordinate, best-effort
					// stage as media above: only attempted once the Post has a durable id, never
					// folded into $page_failed/$totals['failed'].
					$this->tag_materializer->materialize( $result['post_id'], $item );
				}
			}

			if ( $page_failed ) {
				// §7 (the hard rule) — do NOT advance the cursor past a page with any failed
				// entry. A future run replays this exact page; idempotency (Article_Materializer)
				// makes already-succeeded entries in it safe to see again.
				return $this->finish(
					Sync_Cursor_Store::OUTCOME_PARTIAL_FAILURE,
					'One or more entries in this page could not be materialized — see counts.',
					$totals, $now
				);
			}

			// §22 — HasMore=true with no usable nextCursor is a Central contract error, never
			// inferred as "must be more pages" or silently looped on.
			if ( $page['hasMore'] && ( null === $page['nextCursor'] || '' === $page['nextCursor'] ) ) {
				return $this->finish(
					Sync_Cursor_Store::OUTCOME_CONTRACT_ERROR,
					'Central reported hasMore=true with no usable nextCursor.',
					$totals, $now
				);
			}

			// The ENTIRE page reached a durable terminal state for every entry — only now is it
			// safe to advance (§7/§30).
			$cursor = $page['nextCursor'];
			$this->cursor_store->record_success( $cursor, $totals, $now );

			if ( ! $page['hasMore'] ) {
				return array( 'outcome' => Sync_Cursor_Store::OUTCOME_SUCCESS, 'summary' => null, 'counts' => $totals );
			}
		}

		// §21 — page budget for this run exhausted; not a failure. Continuation happens on a
		// later run (manual or cron) starting from the cursor already persisted above.
		return array( 'outcome' => Sync_Cursor_Store::OUTCOME_SUCCESS, 'summary' => null, 'counts' => $totals );
	}

	private function count_bucket( $materializer_outcome ) {
		switch ( $materializer_outcome ) {
			case Article_Materializer::OUTCOME_CREATED:
				return 'created';
			case Article_Materializer::OUTCOME_UPDATED:
				return 'updated';
			case Article_Materializer::OUTCOME_CONFLICT:
				return 'conflict';
			default:
				return 'unchanged';
		}
	}

	private function central_error_summary( $result ) {
		switch ( $result->outcome() ) {
			case Central_Result::UNAUTHENTICATED:
				return 'FeedCentral rejected the configured credential (invalid or revoked). Reconnect FeedCentral from the plugin\'s Setup or Settings page to resume syncing.';
			case Central_Result::SCOPE_DENIED:
				return 'The configured credential is missing the feed.read scope.';
			case Central_Result::CAPABILITY_NOT_ENTITLED:
				return 'This Site is not entitled to read the article feed.';
			case Central_Result::QUOTA_EXHAUSTED:
				return 'The usage quota for the article feed has been reached for the current period.';
			case Central_Result::RATE_LIMITED:
				$retry = $result->retry_after_seconds();
				return 'FeedCentral rate limit exceeded.' . ( null !== $retry ? " Retry after {$retry}s." : '' );
			case Central_Result::UNAVAILABLE:
				return 'FeedCentral could not be reached (network/timeout).';
			default:
				return 'FeedCentral returned an unexpected response (' . $result->outcome() . ').';
		}
	}

	private function empty_counts() {
		return array( 'received' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflict' => 0, 'failed' => 0, 'rate_limited' => 0, 'pages' => 0 );
	}

	private function finish( $outcome, $summary, array $counts, $now ) {
		$this->cursor_store->record_failure( $outcome, (string) $summary, $counts, $now );
		return array( 'outcome' => $outcome, 'summary' => $summary, 'counts' => $counts );
	}
}
