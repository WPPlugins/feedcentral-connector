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
use NewsCentralConnector\Mapping\Mapping_Resolver;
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

	/** @var Held_Article_Store Articles delivered but parked because their topic has no WordPress category mapping yet. */
	private $held;

	/** @var Content_Withdrawal_Processor FC-F-043 — removes posts whose licensed source content Central withdrew (see that class). */
	private $withdrawals;

	/** How many distinct feed pages one run may re-read to recover parked articles (bounds the extra, metered feed reads). */
	const MAX_RECOVERY_READS = 3;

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
		?Tag_Materializer $tag_materializer = null,
		?Held_Article_Store $held = null,
		?Content_Withdrawal_Processor $withdrawals = null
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
		$this->held               = $held ?: new Held_Article_Store();
		$this->withdrawals        = $withdrawals ?: new Content_Withdrawal_Processor();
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

		// FC-F-043 — FIRST, before any new content: remove posts whose licensed source content Central has withdrawn (rights ended). Independent of
		// the feed (its own cursor; never charged); an older Central without the list, or any error, changes nothing and the feed sync below runs
		// exactly as before.
		$lock      = $this->lock;
		$withdrawn = $this->withdrawals->process(
			$client,
			$now,
			function () use ( $lock, $token ) {
				return $lock->renew( $token, self::LOCK_TTL_SECONDS );
			}
		);
		if ( $withdrawn['trashed'] > 0 ) {
			$totals['withdrawn'] = $withdrawn['trashed'];
		}
		if ( $withdrawn['failed'] > 0 ) {
			$totals['withdrawal_failed'] = $withdrawn['failed'];
		}

		$taxonomy_result = $client->taxonomy();
		if ( Central_Result::TAXONOMY_LOADED !== $taxonomy_result->outcome() ) {
			return $this->finish(
				Sync_Cursor_Store::OUTCOME_CENTRAL_ERROR,
				$this->central_error_summary( $taxonomy_result ), $totals, $now, $taxonomy_result->outcome()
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

		// Articles parked earlier because their topic had no category mapping: now that the mappings are known, publish the ones that have become mappable.
		if ( ! $this->recover_held( $client, $parent_by_key, $mappings, $now, $totals, $remaining_new_article_budget, $token ) ) {
			return $this->finish(
				Sync_Cursor_Store::OUTCOME_LOCK_LOST,
				'This run no longer holds exclusive ownership of the sync lock and stopped safely.',
				$totals, $now
			);
		}

		for ( $page_index = 0; $page_index < self::MAX_PAGES_PER_RUN; $page_index++ ) {
			$page_cursor = $cursor; // the cursor this page is requested with: the replay point for any article parked from it.
			$feed_result = $client->feed( $cursor, self::PAGE_SIZE );

			// §26/§27/§28/§29 — every one of these (401/403 scope/403 entitlement/403 quota/
			// 429/network/5xx/malformed) stops the run here: no cursor advance past this page,
			// no aggressive retry, no Post deletion (this path never deletes anything at all).
			if ( Central_Result::FEED_LOADED !== $feed_result->outcome() ) {
				return $this->finish(
					Sync_Cursor_Store::OUTCOME_CENTRAL_ERROR,
					$this->central_error_summary( $feed_result ), $totals, $now, $feed_result->outcome()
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
				// An article whose topic has no usable category mapping must not stall every article behind it: park it (recoverable once mapped) and move on.
				// If the parking lot is full, fall through to the old safe behaviour (the page fails and the cursor holds) - nothing is ever dropped.
				if ( Article_Materializer::OUTCOME_FAILED === $result['outcome'] && 'no_mapping' === $result['reason']
					&& $this->held->add( (string) $item['articleId'], $item['categoryKeys'], $page_cursor, $now ) ) {
					$totals['held_unmapped']++;
					continue;
				}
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
			$previous_cursor = $cursor;
			$cursor          = $page['nextCursor'];
			$this->cursor_store->record_success( $cursor, $totals, $now );

			if ( ! $page['hasMore'] ) {
				return array( 'outcome' => Sync_Cursor_Store::OUTCOME_SUCCESS, 'summary' => null, 'counts' => $totals );
			}

			// The delivery allowance is used up: Central trimmed this page and re-reading cannot return more until it renews. Stop instead of spending the
			// rest of the page budget on identical, metered reads. (Older servers do not send the flag; the no-progress check below covers them.)
			if ( ! empty( $page['deliveryPaused'] ) ) {
				$totals['allowance_paused'] = 1;
				return array( 'outcome' => Sync_Cursor_Store::OUTCOME_SUCCESS, 'summary' => null, 'counts' => $totals );
			}
			if ( empty( $items ) && $cursor === $previous_cursor ) {
				return array( 'outcome' => Sync_Cursor_Store::OUTCOME_SUCCESS, 'summary' => null, 'counts' => $totals );
			}
		}

		// §21 — page budget for this run exhausted; not a failure. Continuation happens on a
		// later run (manual or cron) starting from the cursor already persisted above.
		return array( 'outcome' => Sync_Cursor_Store::OUTCOME_SUCCESS, 'summary' => null, 'counts' => $totals );
	}

	/**
	 * Re-reads the feed page each parked article arrived on and publishes the ones whose topic is now mapped. Touches ONLY the parked article ids (never the
	 * neighbours on the page), never moves the main cursor, and removes an article from the parking lot only after it reached a durable outcome - so it is safe
	 * across retries, restarts and concurrent syncs (the sync lock covers the whole run, and publishing is idempotent). Quota: Central charged the article when
	 * it first delivered it; a re-read returns it as already covered, so recovery never charges twice. An article that is no longer in its page (aged out of the
	 * delivery window, no longer entitled) is dropped from the parking lot: the normal age/entitlement rules win.
	 *
	 * @return bool false only if this run lost the sync lock.
	 */
	private function recover_held( Central_Client $client, array $parent_by_key, array $mappings, $now, array &$totals, &$remaining_new_article_budget, $token ) {
		$held = $this->held->all();
		if ( empty( $held ) ) {
			return true;
		}

		$groups = array();
		foreach ( $held as $article_id => $row ) {
			if ( $this->is_mapped( $row['keys'], $parent_by_key, $mappings ) ) {
				$groups[ null === $row['cursor'] ? '' : $row['cursor'] ][] = (string) $article_id;
			}
		}

		$reads = 0;
		foreach ( $groups as $cursor_key => $ids ) {
			if ( $reads >= self::MAX_RECOVERY_READS ) {
				break; // the rest are recovered by the next run.
			}
			if ( ! $this->lock->renew( $token, self::LOCK_TTL_SECONDS ) ) {
				return false;
			}
			++$reads;
			$result = $client->feed( '' === $cursor_key ? null : (string) $cursor_key, self::PAGE_SIZE );
			if ( Central_Result::FEED_LOADED !== $result->outcome() ) {
				return true; // the main loop below meets the same condition and reports it.
			}

			$by_id = array();
			foreach ( $result->feed_page()['items'] as $item ) {
				$by_id[ (string) $item['articleId'] ] = $item;
			}

			$finished = array();
			foreach ( $ids as $article_id ) {
				if ( ! isset( $by_id[ $article_id ] ) ) {
					$finished[] = $article_id;
					$totals['held_dropped'] = ( $totals['held_dropped'] ?? 0 ) + 1;
					continue;
				}
				if ( ! $this->lock->renew( $token, self::LOCK_TTL_SECONDS ) ) {
					$this->held->remove( $finished );
					return false;
				}
				$item   = $by_id[ $article_id ];
				$result_item = $this->materializer->materialize( $item, $parent_by_key, $mappings, $now, $remaining_new_article_budget );
				if ( Article_Materializer::OUTCOME_FAILED === $result_item['outcome'] ) {
					continue; // still not publishable (e.g. per-run cap reached): stays parked for the next run.
				}
				if ( Article_Materializer::OUTCOME_CREATED === $result_item['outcome'] && null !== $remaining_new_article_budget ) {
					--$remaining_new_article_budget;
				}
				$totals[ $this->count_bucket( $result_item['outcome'] ) ]++;
				$totals['held_released'] = ( $totals['held_released'] ?? 0 ) + 1;
				if ( null !== $result_item['post_id'] ) {
					$this->media_materializer->materialize( $result_item['post_id'], $item );
					$this->tag_materializer->materialize( $result_item['post_id'], $item );
				}
				$finished[] = $article_id;
			}
			$this->held->remove( $finished );
		}

		return true;
	}

	/** @param string[] $keys */
	private function is_mapped( array $keys, array $parent_by_key, array $mappings ) {
		foreach ( $keys as $key ) {
			foreach ( Mapping_Resolver::resolve( $key, $parent_by_key, $mappings ) as $term_id ) {
				if ( null !== get_category( (int) $term_id ) ) {
					return true;
				}
			}
		}
		return false;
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
				return 'The configured credential is missing the feed.read scope. Reconnect FeedCentral from the plugin\'s Setup page to get a WordPress Connector key.';
			case Central_Result::WRONG_AUDIENCE:
				return 'The configured credential is not a WordPress Connector key. Reconnect FeedCentral from the plugin\'s Setup page to get the correct key.';
			case Central_Result::CAPABILITY_NOT_ENTITLED:
				return 'No articles were delivered: this Site has no active FeedCentral plan or Evaluation Trial that includes news delivery. Choose a plan for this Site in the FeedCentral Portal (Plans & Billing); syncing resumes automatically.';
			case Central_Result::QUOTA_EXHAUSTED:
				return 'This Site has used its article allowance for the current period. Nothing was lost: syncing resumes automatically when the allowance resets, or upgrade the plan in the FeedCentral Portal.';
			case Central_Result::RATE_LIMITED:
				$retry = $result->retry_after_seconds();
				return 'FeedCentral rate limit exceeded.' . ( null !== $retry ? " Retry after {$retry}s." : '' );
			case Central_Result::UNAVAILABLE:
				return 'The connection to FeedCentral was lost (network error or timeout). Nothing was changed; the next sync retries automatically. If this persists, check that your host allows outbound HTTPS requests to the FeedCentral API.';
			case Central_Result::UNEXPECTED_STATUS:
				$status = (int) $result->http_status();
				if ( $status >= 500 ) {
					return sprintf( 'FeedCentral is temporarily unavailable (HTTP %d). Nothing was changed and no articles were lost; the next sync retries automatically. If this keeps happening, check status.feedcentral.io or contact FeedCentral support.', $status );
				}
				return sprintf( 'FeedCentral returned an unexpected response (HTTP %d). Nothing was changed; if this repeats, contact FeedCentral support.', $status );
			default:
				return 'FeedCentral returned an unexpected response (' . $result->outcome() . ').';
		}
	}

	private function empty_counts() {
		return array( 'received' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflict' => 0, 'failed' => 0, 'rate_limited' => 0, 'pages' => 0, 'held_unmapped' => 0 );
	}

	private function finish( $outcome, $summary, array $counts, $now, $reason = null ) {
		$this->cursor_store->record_failure( $outcome, (string) $summary, $counts, $now, $reason );
		return array( 'outcome' => $outcome, 'summary' => $summary, 'counts' => $counts );
	}
}
