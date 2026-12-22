<?php
/**
 * W14 — turns one Central feed item into a real WordPress Post, idempotently. This is the ONLY
 * class in the plugin that calls wp_insert_post()/wp_update_post() (§10/§16).
 *
 * Identity (§8/§9): the Central Article's stable `articleId` (a GUID, already exposed by
 * GET /api/v1/feed — no Central contract extension was needed for identity itself) is the sole
 * lookup key, stored in Post_Meta_Keys::ARTICLE_ID. Never title/slug/source URL/timestamp.
 *
 * Create/update policy (§16/§17/§43): a NEW article with no resolved WordPress category is
 * REJECTED (never published Uncategorized, §20) rather than created. An EXISTING post's
 * title/content is only overwritten if this plugin's own last-synced content_hash still matches
 * what is currently live on the post — if an admin has edited it since, the edit is preserved
 * (outcome 'conflict') and only categories/safe metadata are refreshed. An unchanged article is
 * a genuine no-op — no wp_update_post call at all (§43/§44: avoid unnecessary revisions/hooks).
 *
 * W17 §31/§39: title/content are built from Central's `effectiveTitle`/`effectiveDescription`
 * (falling back to `title`/`description` only if a field is unexpectedly absent), never
 * `title`/`description` directly. Central already resolves which pair to send per Site
 * entitlement/generation state — this plugin has no AI-awareness of its own, makes no AI
 * provider call, and holds no AI key (LOCKED — see DECISIONS.md).
 *
 * Publishing Policy wave — editorial-ownership rule (LOCKED, see DECISIONS.md's Publishing
 * Policy entry): the Site's configured Publishing_Mode decides `post_status` ONLY inside
 * create() below, at the single moment a Post is first materialized. update() below MUST NEVER
 * set `post_status` under any outcome — once a Post exists, WordPress/the editor owns its
 * editorial status, and sync/retry/Historical Replay/metadata-refresh must never move it back
 * toward (or away from) whatever the current Publishing Policy happens to say. This is enforced
 * by construction (the `wp_update_post()` call in update() simply never includes the key) and by
 * a named regression test (ArticleMaterializerTest.php) — do not add `post_status` to that call.
 *
 * SEO-A — `post_excerpt` follows the SAME philosophy, applied per-field via its own independent
 * mechanism (see refresh_excerpt_if_unowned() below and Post_Meta_Keys::EXCERPT_HASH): FeedCentral
 * initializes it once, at create(); after that, an editor's own value is preserved forever, even
 * an intentionally-cleared empty one, across every future sync/retry/Historical Replay pass.
 */

namespace NewsCentralConnector\Sync;

use NewsCentralConnector\Mapping\Mapping_Resolver;
use NewsCentralConnector\Publishing\Post_Author_Settings;
use NewsCentralConnector\Publishing\Publishing_Mode;
use NewsCentralConnector\Publishing\Publishing_Settings;
use NewsCentralConnector\Seo\Seo_Suggestion;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Article_Materializer {

	const OUTCOME_CREATED  = 'created';
	const OUTCOME_UPDATED  = 'updated';
	const OUTCOME_UNCHANGED = 'unchanged';
	const OUTCOME_CONFLICT = 'conflict';
	const OUTCOME_FAILED   = 'failed';

	/** Content Sync wave — a NEW article (not an update to an already-materialized one) was withheld this run because Sync_Settings::max_new_articles_per_run() was already reached — same FAILED/page-not-fully-processed treatment as 'no_mapping', so the cursor does not advance past it and a future run (manual or scheduled) retries it, idempotently, without ever losing it. */
	const REASON_RATE_LIMITED = 'rate_limited';

	/** Content Quality wave — a NEW article whose effective description is too short to stand alone as a Post body is REJECTED for now, same FAILED/cursor-holds/idempotent-retry treatment as 'no_mapping': if Central's own record for this article later gains a richer description (a corrected/re-ingested observation), the very next sync attempt re-measures it and creates the Post then. Never silently published as a one-sentence stub. */
	const REASON_THIN_CONTENT = 'thin_content';

	/**
	 * Content Quality wave — grounded in the REAL description-length distribution observed across
	 * this plugin's own GNews/NewsData test fixtures (median ~162 chars; the shortest genuinely
	 * usable one-sentence descriptions sit around 90-100 chars) and the real field-test failure
	 * this constant exists to prevent (a 77-character description, "The GTA VI extended-look
	 * trailer is full of clues, if you know where to look.", published as an entire Post body).
	 * 100 sits just above the observed cluster of bare sentence-fragment descriptions (47-90 chars
	 * in real fixtures — e.g. a lead-in ending mid-thought) without rejecting the large majority
	 * of real, complete-sentence-but-short descriptions. A single named constant, not a magic
	 * number, specifically so it can be revisited later against more field data without hunting
	 * for where the check lives.
	 */
	const MIN_DESCRIPTION_LENGTH = 100;

	/**
	 * WordPress Article Quality Contract wave (owner decision, LOCKED) — the SAME 500-word floor
	 * News.Application.AiContent.ArticleWordCountPolicy.MinimumArticleWordCount enforces
	 * server-side. A named mirror of that ONE authoritative number, never an independently-chosen
	 * one — see MIN_DESCRIPTION_LENGTH's own doc comment for why a magic number here would be the
	 * wrong shape; this one is doubly so, since letting it drift from Central's own constant would
	 * silently reintroduce two conflicting definitions of "Article-quality."
	 */
	const MIN_ARTICLE_WORD_COUNT = 500;

	/** Defense-in-depth companion to REASON_THIN_CONTENT — see MIN_ARTICLE_WORD_COUNT's own doc comment for why this branch is not expected to fire under the current deployed Central contract. */
	const REASON_BELOW_ARTICLE_WORD_COUNT = 'below_article_word_count';

	/** P1 fix — another concurrent execution won the real, DB-atomic Identity_Claim_Store race for this exact article id. Same FAILED/cursor-holds/idempotent-retry treatment as every other transient hold: by the time this page is retried, the winner has either finished (this run's own find_existing_post_id() will then see the real Post and take the ordinary update() path) or itself crashed and released the claim (retryable). Never two Posts for one article. */
	const REASON_CONCURRENT_CREATION = 'concurrent_creation';

	/** The post for this article was trashed/deleted by the site owner; it is deliberately not recreated. */
	const REASON_DELETED_BY_OWNER = 'deleted_by_owner';

	/** @var Publishing_Settings */
	private $publishing_settings;

	/** @var Post_Author_Settings Onboarding wave — resolved ONLY inside create(), never update() (see class doc comment: editorial ownership, now extended to authorship, stays WordPress/editor-owned from the moment a Post first exists). */
	private $post_author_settings;

	/** @var Identity_Claim_Store P1 fix — the real atomicity gate before create(); see that class's own doc comment. */
	private $identity_claims;

	/** @var Deleted_Article_Store Posts the site owner removed on purpose are never silently recreated. */
	private $deleted_articles;

	public function __construct( ?Publishing_Settings $publishing_settings = null, ?Post_Author_Settings $post_author_settings = null, ?Identity_Claim_Store $identity_claims = null, ?Deleted_Article_Store $deleted_articles = null ) {
		$this->deleted_articles     = $deleted_articles ?: new Deleted_Article_Store();
		$this->publishing_settings  = $publishing_settings ?: new Publishing_Settings();
		$this->post_author_settings = $post_author_settings ?: new Post_Author_Settings();
		$this->identity_claims      = $identity_claims ?: new Identity_Claim_Store();
	}

	/**
	 * @param array<string,mixed>       $item          One decoded Central_Client::feed() item row.
	 * @param array<string,string|null> $parent_by_key Central taxonomy key -> parent key (or null) — Mapping_Resolver's own shape, from Central_Client::taxonomy().
	 * @param array<string,int[]>       $mappings      Category_Mapping_Store::get_all()'s shape.
	 * @param int                       $now_timestamp Caller-supplied, kept out of this class's own control for deterministic tests.
	 * @param int|null                  $remaining_new_article_budget Content Sync wave — null means
	 *   unlimited (every pre-existing call site's own, unchanged behavior). A non-null value <= 0
	 *   means "this run has already created its configured maximum of NEW articles" — an item that
	 *   would otherwise CREATE a new Post is withheld (REASON_RATE_LIMITED) rather than created; an
	 *   item that would UPDATE an already-existing FeedCentral Post is never affected by this budget
	 *   at all (freshness of already-imported content is never rate-limited, only new-content volume).
	 * @return array{outcome:string,post_id:int|null,reason:string|null} outcome is one of the
	 *   OUTCOME_* constants above. Every outcome except FAILED is a durable terminal state for
	 *   §7's cursor-advance rule — 'conflict' is a deliberate, final policy decision, not a
	 *   transient error, so it does not block cursor advance either.
	 */
	public function materialize( array $item, array $parent_by_key, array $mappings, $now_timestamp, $remaining_new_article_budget = null ) {
		$article_id = isset( $item['articleId'] ) ? (string) $item['articleId'] : '';
		if ( '' === $article_id ) {
			return $this->result( self::OUTCOME_FAILED, null, 'missing_article_id' );
		}

		$category_keys     = isset( $item['categoryKeys'] ) && is_array( $item['categoryKeys'] ) ? $item['categoryKeys'] : array();
		$resolved_term_ids = $this->resolve_categories( $category_keys, $parent_by_key, $mappings );

		$existing_post_id = $this->find_existing_post_id( $article_id );

		if ( null === $existing_post_id ) {
			// The site owner trashed or deleted this article's post on purpose: leave it removed. A terminal, successful outcome (the cursor may advance).
			if ( $this->deleted_articles->has( $article_id ) ) {
				return $this->result( self::OUTCOME_UNCHANGED, null, self::REASON_DELETED_BY_OWNER );
			}
			// Content Sync wave — checked BEFORE the mapping check below, deliberately: an article
			// that would also have failed on no_mapping still correctly reports as rate_limited when
			// both are true, since either reason produces the exact same safe "withheld, cursor does
			// not advance past it, retried idempotently later" outcome — the distinction is purely
			// diagnostic (what the admin sees in Sync status), not behavioral.
			if ( null !== $remaining_new_article_budget && $remaining_new_article_budget <= 0 ) {
				return $this->result( self::OUTCOME_FAILED, null, self::REASON_RATE_LIMITED );
			}
			// Content Quality wave — checked before the mapping check below, same reasoning as
			// the rate-limit check above: an item failing both reports thin_content (diagnostic
			// only, not behavioral — either reason produces the identical safe "withheld, cursor
			// holds, retried idempotently" outcome). A normal WordPress article must contain
			// meaningful publishable content — a headline plus a one-sentence snippet is not that.
			// Never fabricated, never scraped from the source page — simply held.
			//
			// Full Article AI Rewrite wave — a genuine Full Article Rewrite's `effectiveDescription`
			// is now DELIBERATELY a short teaser (see built_content()'s own doc comment), so length
			// alone would wrongly hold a rich article here; a real `effectiveBody` independently
			// satisfies this check regardless of teaser length.
			if ( mb_strlen( $this->effective_description( $item ) ) < self::MIN_DESCRIPTION_LENGTH
				&& ! ( isset( $item['effectiveBody'] ) && is_string( $item['effectiveBody'] ) && '' !== trim( $item['effectiveBody'] ) ) ) {
				return $this->result( self::OUTCOME_FAILED, null, self::REASON_THIN_CONTENT );
			}
			// WordPress Article Quality Contract wave (owner decision: a normal WordPress Article
			// requires a final body of at least MIN_ARTICLE_WORD_COUNT words) — DEFENSE IN DEPTH
			// ONLY, mirroring the authoritative contract Central itself now enforces server-side
			// (News.Application.AiContent.ArticleWordCountPolicy) rather than inventing a second,
			// independent quality bar: under the current deployed feed contract, Central never
			// hands the Connector an `effectiveBody` that fails this check at all, so this branch
			// is not expected to fire in normal operation — it exists only as a safety net against
			// an older/misbehaving Central build or an unexpected regression, exactly the same
			// posture as this file's own thin-content check already established. Never applied to
			// the effectiveDescription-only path above — Central already gates that path entirely
			// via ContentMode/IsArticleEligible; a Connector-side word-count check on a body that
			// doesn't exist would be meaningless.
			if ( isset( $item['effectiveBody'] ) && is_string( $item['effectiveBody'] ) && '' !== trim( $item['effectiveBody'] )
				&& $this->count_words( $item['effectiveBody'] ) < self::MIN_ARTICLE_WORD_COUNT ) {
				return $this->result( self::OUTCOME_FAILED, null, self::REASON_BELOW_ARTICLE_WORD_COUNT );
			}
			// §20 — an eligible new Article with no valid WordPress category mapping is REJECTED
			// for now, never silently published Uncategorized. The page this entry belongs to
			// will not advance past it (Sync_Controller); once the admin fixes the mapping
			// (W13 UI), the same page retries idempotently and this exact check re-runs.
			if ( empty( $resolved_term_ids ) ) {
				return $this->result( self::OUTCOME_FAILED, null, 'no_mapping' );
			}

			// P1 fix — the real atomicity gate: a plain find-then-insert (find_existing_post_id()
			// above, then wp_insert_post() below) is a genuine race under overlapping executions.
			// Identity_Claim_Store::try_claim() is DB-atomic (see its own doc comment) — only the
			// winner may proceed to create(). The loser never inserts a second Post for this
			// article; a fresh find_existing_post_id() check here catches the common case where the
			// winner has ALREADY finished by the time we lost the race (this call then becomes an
			// ordinary, correct update() instead of a wasted retry).
			if ( ! $this->identity_claims->try_claim( $article_id ) ) {
				$winner_post_id = $this->find_existing_post_id( $article_id );
				if ( null !== $winner_post_id ) {
					return $this->update( $winner_post_id, $item, $resolved_term_ids );
				}
				return $this->result( self::OUTCOME_FAILED, null, self::REASON_CONCURRENT_CREATION );
			}

			$result = $this->create( $item, $article_id, $resolved_term_ids );
			// The claim is only ever needed for the narrow window between winning it and the real
			// Post existing (find_existing_post_id() supersedes it from then on) — release
			// immediately in both outcomes so a failed create() can be retried without waiting out
			// the TTL, and so the option table never accumulates rows in the normal path.
			$this->identity_claims->release( $article_id );
			return $result;
		}

		return $this->update( $existing_post_id, $item, $resolved_term_ids );
	}

	/**
	 * @return int[] Deduped WordPress category term ids resolved from every one of the article's
	 *   classified Central category keys — union across keys, per §19.
	 *
	 * P1 fix — a stored mapping's term id is a durable integer that can silently outlive the real
	 * WordPress category it once pointed at (deleted via the Categories admin screen, or simply
	 * never valid to begin with if storage were ever corrupted). This method is the single choke
	 * point both create() and update() consume, so validating here closes the gap for both: a new
	 * article whose only resolved category is stale correctly falls through to the existing
	 * `empty( $resolved_term_ids )` -> 'no_mapping' rejection (never published Uncategorized), and
	 * resync_categories_if_needed()'s existing "an empty resolution never touches existing
	 * categories" guard means an already-published post's valid, currently-assigned categories are
	 * never stripped merely because its stored mapping went stale — the resync is skipped entirely,
	 * not replaced with an empty set. get_category() is the SAME existence+taxonomy check
	 * Subscription_Controller::handle_save() already applies to a submitted id at save time — reused
	 * here, not reinvented, so "valid" means the identical thing in both places.
	 */
	private function resolve_categories( array $category_keys, array $parent_by_key, array $mappings ) {
		$ids = array();
		foreach ( $category_keys as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			foreach ( Mapping_Resolver::resolve( $key, $parent_by_key, $mappings ) as $term_id ) {
				$term_id = (int) $term_id;
				if ( null !== get_category( $term_id ) ) {
					$ids[] = $term_id;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/** @return int|null The lowest-ID matching Post (deterministic pick — §31 defense-in-depth if a duplicate ever exists), or null if none. */
	private function find_existing_post_id( $article_id ) {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Idempotency lookup: exactly one row (posts_per_page 1) by FeedCentral's article id, the plugin's duplicate-prevention key; the plugin deliberately has no custom table.
		$ids = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'meta_key'       => Post_Meta_Keys::ARTICLE_ID,
				'meta_value'     => $article_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		return ! empty( $ids ) ? (int) $ids[0] : null;
	}

	/**
	 * Publishing Policy wave — post_status is read from the Site's CURRENT Publishing_Settings
	 * value at the moment of this call, not snapshotted anywhere earlier. This applies only to a
	 * genuinely new Post (the create() branch materialize() dispatches to when no existing Post
	 * is found for this articleId) — a retry of a previously-FAILED create (page didn't advance
	 * past it) re-evaluates whatever the setting's value is at retry time, a deliberate, disclosed
	 * simplification: freezing the mode at the original failed attempt would add real complexity
	 * for a genuinely rare window (an admin changing the setting in the exact gap between a failed
	 * attempt and its retry) with no real product value.
	 */
	private function create( array $item, $article_id, array $term_ids ) {
		$title   = $this->sanitized_title( $item );
		$content = $this->built_content( $item );
		$excerpt = Seo_Suggestion::description_suggestion( $item );
		$dates   = $this->dates_from_published_at( isset( $item['publishedAt'] ) ? $item['publishedAt'] : '' );
		$status  = Publishing_Mode::post_status_for( $this->publishing_settings->mode() );

		$post_array = array(
			'post_type'     => 'post',
			'post_status'   => $status,
			'post_title'    => $title,
			'post_content'  => $content,
			'post_excerpt'  => $excerpt,
			'post_date'     => $dates['post_date'],
			'post_date_gmt' => $dates['post_date_gmt'],
		);

		// Onboarding wave — deterministic for BOTH WP-Cron and manual "Sync Now" (this method has
		// no knowledge of which trigger called it, which is exactly what makes them identical).
		// resolve_author_id() returning null means no eligible WordPress user exists on this
		// install at all — 'post_author' is then omitted entirely, letting WordPress core's own
		// built-in default apply, rather than fabricating a value Core itself would refuse.
		$author_id = $this->post_author_settings->resolve_author_id();
		if ( null !== $author_id ) {
			$post_array['post_author'] = $author_id;
		}

		$post_id = wp_insert_post( $post_array, true );

		if ( is_wp_error( $post_id ) ) {
			return $this->result( self::OUTCOME_FAILED, null, 'insert_failed' );
		}

		wp_set_post_categories( $post_id, $term_ids );
		$this->write_meta( $post_id, $item, $article_id );
		update_post_meta( $post_id, Post_Meta_Keys::CONTENT_HASH, $this->content_hash( $title, $content ) );
		update_post_meta( $post_id, Post_Meta_Keys::EXCERPT_HASH, $this->excerpt_hash( $excerpt ) );

		return $this->result( self::OUTCOME_CREATED, $post_id, null );
	}

	private function update( $post_id, array $item, array $resolved_term_ids ) {
		$title       = $this->sanitized_title( $item );
		$content     = $this->built_content( $item );
		$new_hash    = $this->content_hash( $title, $content );
		$stored_hash = get_post_meta( $post_id, Post_Meta_Keys::CONTENT_HASH, true );
		// SEO-A needs the live Post regardless of whether title/content changed (excerpt ownership
		// is checked independently, every sync — see refresh_excerpt_if_unowned() below), so this is
		// now fetched unconditionally rather than only inside the "did title/content change" branch.
		$post = get_post( $post_id );

		$outcome = self::OUTCOME_UNCHANGED;

		if ( $new_hash !== $stored_hash ) {
			$live_hash = $post ? $this->content_hash( (string) $post->post_title, (string) $post->post_content ) : $stored_hash;

			if ( $live_hash === $stored_hash ) {
				// Live post still matches what we last wrote — no manual edit since, safe to overwrite.
				// Publishing Policy wave: deliberately no 'post_status' key here, ever — see this
				// class's own doc comment and DECISIONS.md. Editorial status is WordPress/editor-owned
				// from the moment a Post first exists; this call refreshes content only.
				$result = wp_update_post(
					array(
						'ID'           => $post_id,
						'post_title'   => $title,
						'post_content' => $content,
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					return $this->result( self::OUTCOME_FAILED, $post_id, 'update_failed' );
				}
				update_post_meta( $post_id, Post_Meta_Keys::CONTENT_HASH, $new_hash );
				$outcome = self::OUTCOME_UPDATED;
			} else {
				// §17 — the admin edited this Post since our last sync. Content is preserved,
				// never silently overwritten; content_hash is deliberately left AS-IS so a
				// future sync keeps correctly detecting the divergence rather than treating this
				// run as if it had freshly re-synced content it did not actually write.
				$outcome = self::OUTCOME_CONFLICT;
			}
		}

		$this->resync_categories_if_needed( $post_id, $resolved_term_ids );
		$this->refresh_excerpt_if_unowned( $post_id, $post, $item );
		$this->write_meta( $post_id, $item, (string) $item['articleId'] );

		return $this->result( $outcome, $post_id, null );
	}

	/**
	 * SEO-A — post_excerpt ownership, independent of title/content's own conflict detection above:
	 * checked and refreshed on EVERY update() call regardless of the title/content outcome, the
	 * same "always safe to re-check, orthogonal to conflict" precedent resync_categories_if_needed()
	 * already established. An ABSENT EXCERPT_HASH — a Post materialized before this feature
	 * existed, or one whose excerpt was already manually set before it existed — is deliberately
	 * treated as "not FeedCentral's to touch," never as "safe to initialize now": the alternative
	 * would risk silently overwriting a genuinely pre-existing manual excerpt, and would also amount
	 * to an undisclosed, automatic mass-mutation of every pre-existing Post the first time this
	 * code runs — explicitly out of scope (a historical backfill, if ever wanted, must be an
	 * explicit, separate, bounded operator action, never implicit in a routine sync).
	 */
	private function refresh_excerpt_if_unowned( $post_id, $post, array $item ) {
		if ( ! $post ) {
			return;
		}

		$stored_hash = get_post_meta( $post_id, Post_Meta_Keys::EXCERPT_HASH, true );
		$live_hash   = $this->excerpt_hash( (string) $post->post_excerpt );

		if ( $live_hash !== $stored_hash ) {
			return; // manually edited (or never FeedCentral-initialized) — never touch it.
		}

		$suggested_excerpt = Seo_Suggestion::description_suggestion( $item );
		if ( $suggested_excerpt === (string) $post->post_excerpt ) {
			return; // no-op — avoid an unnecessary write when nothing would actually change.
		}

		wp_update_post( array( 'ID' => $post_id, 'post_excerpt' => $suggested_excerpt ) );
		update_post_meta( $post_id, Post_Meta_Keys::EXCERPT_HASH, $this->excerpt_hash( $suggested_excerpt ) );
	}

	/** Categories are always safe to refresh (§17: "update only safe metadata/categories" even on a content conflict) — but only when the newly resolved set is non-empty and actually differs; an empty resolution never clears existing categories (§20's spirit — never silently strip a Post down to Uncategorized). */
	private function resync_categories_if_needed( $post_id, array $resolved_term_ids ) {
		if ( empty( $resolved_term_ids ) ) {
			return;
		}

		$current = array_map( 'intval', wp_get_post_categories( $post_id ) );
		sort( $current );
		$target = $resolved_term_ids;
		sort( $target );

		if ( $current !== $target ) {
			wp_set_post_categories( $post_id, $resolved_term_ids );
		}
	}

	private function write_meta( $post_id, array $item, $article_id ) {
		update_post_meta( $post_id, Post_Meta_Keys::ARTICLE_ID, $article_id );
		update_post_meta( $post_id, Post_Meta_Keys::SOURCE_URL, esc_url_raw( (string) $item['url'] ) );
		update_post_meta(
			$post_id,
			Post_Meta_Keys::SOURCE_NAME,
			! empty( $item['sourceName'] ) ? sanitize_text_field( (string) $item['sourceName'] ) : ''
		);
		update_post_meta( $post_id, Post_Meta_Keys::PUBLISHED_AT, isset( $item['publishedAt'] ) ? (string) $item['publishedAt'] : '' );
		update_post_meta( $post_id, Post_Meta_Keys::SYNC_VERSION, Post_Meta_Keys::CURRENT_SYNC_VERSION );
		update_post_meta( $post_id, Post_Meta_Keys::CONTENT_MODE, isset( $item['contentMode'] ) ? (string) $item['contentMode'] : '' );
		update_post_meta(
			$post_id,
			Post_Meta_Keys::GENERATED_VERSION,
			! empty( $item['generatedVersion'] ) ? sanitize_text_field( (string) $item['generatedVersion'] ) : ''
		);

		// Automatic SEO Pipeline wave — FeedCentral's OWN persisted SEO suggestion, independent of
		// (never written to) post_title/post_excerpt, ALWAYS refreshed to Central's latest on every
		// sync (no ownership-preservation needed — this is never a WordPress-native editable field;
		// each SEO plugin's own manual meta key, checked first by that plugin's adapter, is what
		// "a human took ownership" actually means here). See Post_Meta_Keys::SEO_TITLE_SUGGESTION's
		// own doc comment for the full reasoning.
		update_post_meta( $post_id, Post_Meta_Keys::SEO_TITLE_SUGGESTION, Seo_Suggestion::seo_title_suggestion( $item ) );
		update_post_meta( $post_id, Post_Meta_Keys::SEO_DESCRIPTION_SUGGESTION, Seo_Suggestion::seo_description_suggestion( $item ) );

		// FC-F-080 — the licence-required credit, refreshed every sync; removed when Central no longer sends one.
		$attribution = $this->attribution( $item );
		if ( null === $attribution ) {
			delete_post_meta( $post_id, Post_Meta_Keys::ATTRIBUTION );
		} else {
			update_post_meta( $post_id, Post_Meta_Keys::ATTRIBUTION, wp_json_encode( $attribution ) );
		}
	}

	/**
	 * FC-F-080 — the item's `attribution` object, sanitized, or null when absent/empty. Central sends it ONLY when the
	 * article's source licence requires a credit line (owner directive 2026-12-02: visible attribution exclusively where
	 * the applicable licence requires it); every other item has none and keeps the "Visible Attribution Removal" presentation.
	 */
	private function attribution( array $item ) {
		if ( ! isset( $item['attribution'] ) || ! is_array( $item['attribution'] ) ) {
			return null;
		}

		$raw  = $item['attribution'];
		$text = isset( $raw['text'] ) && is_string( $raw['text'] ) ? sanitize_text_field( $raw['text'] ) : '';
		if ( '' === $text ) {
			return null;
		}

		return array(
			'text'        => $text,
			'sourceName'  => isset( $raw['sourceName'] ) && is_string( $raw['sourceName'] ) ? sanitize_text_field( $raw['sourceName'] ) : '',
			'sourceUrl'   => isset( $raw['sourceUrl'] ) && is_string( $raw['sourceUrl'] ) ? esc_url_raw( $raw['sourceUrl'] ) : '',
			'licenceName' => isset( $raw['licenceName'] ) && is_string( $raw['licenceName'] ) ? sanitize_text_field( $raw['licenceName'] ) : '',
			'licenceUrl'  => isset( $raw['licenceUrl'] ) && is_string( $raw['licenceUrl'] ) ? esc_url_raw( $raw['licenceUrl'] ) : '',
			'modified'    => isset( $raw['modified'] ) && true === $raw['modified'],
		);
	}

	/**
	 * FC-F-080 — one escaped paragraph: the credit text, a link to the original article, the licence (linked when a URL is
	 * given) and "Changes were made." when Central marks the delivered text as a modification the licence must disclose.
	 * Empty string when the item carries no credit, so every other item's post_content stays byte-for-byte unchanged.
	 * Only http(s) URLs are linked.
	 */
	private function attribution_html( array $item ) {
		$a = $this->attribution( $item );
		if ( null === $a ) {
			return '';
		}

		$html = esc_html( $a['text'] );

		if ( $this->is_http_url( $a['sourceUrl'] ) ) {
			$label = '' !== $a['sourceName'] ? $a['sourceName'] : __( 'original article', 'feedcentral-connector' );
			$html .= ' ' . esc_html__( 'Original:', 'feedcentral-connector' )
				. ' <a href="' . esc_url( $a['sourceUrl'] ) . '" rel="nofollow noopener">' . esc_html( $label ) . '</a>.';
		}

		if ( '' !== $a['licenceName'] ) {
			$licence = esc_html( $a['licenceName'] );
			if ( $this->is_http_url( $a['licenceUrl'] ) ) {
				$licence = '<a href="' . esc_url( $a['licenceUrl'] ) . '" rel="license noopener">' . $licence . '</a>';
			}
			$html .= ' ' . esc_html__( 'Licence:', 'feedcentral-connector' ) . ' ' . $licence . '.';
		}

		if ( $a['modified'] ) {
			$html .= ' ' . esc_html__( 'Changes were made.', 'feedcentral-connector' );
		}

		return '<p class="feedcentral-attribution">' . $html . '</p>';
	}

	private function is_http_url( $url ) {
		return is_string( $url ) && 1 === preg_match( '#^https?://#i', $url );
	}

	/**
	 * W17 §31/§39 (LOCKED) — renders `effectiveTitle`, never the canonical `title` directly.
	 * `effectiveTitle` already equals `title` whenever no AI content applies (Central's own
	 * fallback rule — see FeedResponses.cs), so this is never a behavior change for a Site with
	 * no AI entitlement; it only starts rendering AI content once Central actually supplies it.
	 * Falls back to `title` only for defense against an older/non-compliant Central response
	 * that somehow omitted the field despite Central_Client's required-field check.
	 *
	 * Automatic SEO Pipeline wave — TITLE OWNERSHIP CORRECTION (owner decision, LOCKED, see
	 * DECISIONS.md): this method NEVER prefers `effectiveSeoTitle` — a prior wave ("SEO
	 * Intelligence Phase 5") had added that precedence here, making `post_title` itself become the
	 * SEO-optimized text; that conflated the visible editorial Article title/H1 (`GeneratedTitle`)
	 * with search-engine title metadata (`SeoTitle`). `post_title` is now ALWAYS the editorial
	 * title (`effectiveTitle`, falling back to `title`) — the real SEO suggestion is computed once
	 * at materialize time via `Seo_Suggestion::seo_title_suggestion()` and persisted independently
	 * (`write_meta()` → `Post_Meta_Keys::SEO_TITLE_SUGGESTION`), which is what every SEO plugin
	 * adapter now reads instead of `post_title` — see each adapter's own updated doc comment.
	 */
	private function sanitized_title( array $item ) {
		$title = isset( $item['effectiveTitle'] ) && is_string( $item['effectiveTitle'] ) && '' !== $item['effectiveTitle']
			? $item['effectiveTitle']
			: ( isset( $item['title'] ) ? (string) $item['title'] : '' );
		return sanitize_text_field( $title );
	}

	/**
	 * §31/§39 — same effective-first, canonical-fallback rule <c>sanitized_title()</c> and
	 * <c>built_content()</c> both apply: prefer Central's AI-resolved <c>effectiveDescription</c>,
	 * fall back to the raw <c>description</c> only if that field is unexpectedly absent. Shared by
	 * both so the eligibility check below and the actually-published body can never disagree about
	 * which text is "the" description for a given item.
	 */
	private function effective_description( array $item ) {
		return isset( $item['effectiveDescription'] ) && is_string( $item['effectiveDescription'] ) && '' !== $item['effectiveDescription']
			? $item['effectiveDescription']
			: ( isset( $item['description'] ) && is_string( $item['description'] ) ? $item['description'] : '' );
	}

	/**
	 * WordPress Article Quality Contract wave — defense-in-depth word counter for
	 * MIN_ARTICLE_WORD_COUNT (see that constant's own doc comment). A Unicode letter/digit-run
	 * count via `preg_match_all`, the closest plain-PHP equivalent of the authoritative .NET-side
	 * tokenizer (GeneratedContentValidator.CountWords) without reimplementing its
	 * scriptio-continua handling — an acceptable divergence for a defense-in-depth check that is
	 * not expected to fire under the current deployed contract (see this method's own caller).
	 */
	private function count_words( $text ) {
		$matches = array();
		preg_match_all( '/[\p{L}\p{N}]+/u', (string) $text, $matches );
		return count( $matches[0] );
	}

	/**
	 * §12/§39 — the smallest legitimate Post body the current Central contract actually
	 * supports: the article's excerpt/description (safe plain text) alone.
	 *
	 * Full Article AI Rewrite wave — when Central's feed item carries a real `effectiveBody`
	 * (present ONLY for a genuine Full Article Rewrite — see the .NET-side
	 * ArticleFeedEntry.EffectiveBody doc comment), that plain-text, blank-line-separated body is
	 * used instead of the single-paragraph description, each paragraph independently escaped and
	 * wrapped exactly the way the description paragraph already was. Absent (every install/item
	 * this plugin has ever seen before this wave, and every Case B/C item after it), behavior is
	 * byte-for-byte the same as before: the description paragraph only. Central still never sends
	 * raw provider OriginalContent through this contract (rights, see DECISIONS.md ->
	 * "Rights / content") — `effectiveBody`, when present, is always AI-generated prose.
	 *
	 * Visible Attribution Removal wave (owner decision, LOCKED, see DECISIONS.md) — this method
	 * used to append a visible `<p>Source: <a href="...">Label</a></p>` paragraph after the body.
	 * That is a presentation decision, not a provenance one: the returned HTML is `post_content`
	 * verbatim (§16, this is the ONLY class calling `wp_insert_post()`/`wp_update_post()`), so the
	 * footer was physically stored in every Post, not rendered by a hook. It is gone from here
	 * for good — publisher/source identity is preserved exactly as before via `write_meta()`
	 * (`Post_Meta_Keys::SOURCE_URL`/`SOURCE_NAME`, already written on every create/update,
	 * untouched by this wave) and via Central's own Article/Rights Evidence records, neither of
	 * which this method ever touched. `post_content` is now `GeneratedBody` (or the description
	 * fallback) and nothing else.
	 *
	 * FC-F-080 (1.2.0, owner directive 2026-12-02, a narrow exception to the decision above) — when, and only when,
	 * Central's item carries an `attribution` object (its source licence REQUIRES a credit line), one escaped
	 * `<p class="feedcentral-attribution">` paragraph is appended (attribution_html()). Items without it are unchanged.
	 */
	private function built_content( array $item ) {
		if ( isset( $item['effectiveBody'] ) && is_string( $item['effectiveBody'] ) && '' !== trim( $item['effectiveBody'] ) ) {
			$html = $this->paragraphs_html( $item['effectiveBody'] );
		} else {
			$description = $this->effective_description( $item );
			$html         = '<p>' . esc_html( $description ) . '</p>';
		}

		$html .= $this->attribution_html( $item );

		return wp_kses_post( $html );
	}

	/**
	 * Full Article AI Rewrite wave — Central sends the rewritten body as plain text with
	 * paragraphs separated by a blank line (never HTML/Markdown — see RewritePromptBuilder's own
	 * rule 7 on the .NET side); this is the one place that turns it into actual post structure.
	 * Each paragraph is escaped independently (never the whole body at once), matching the same
	 * per-fragment `esc_html()` discipline the single-paragraph description path already used —
	 * `wp_kses_post()` still runs as the final pass in `built_content()` either way.
	 */
	private function paragraphs_html( $body ) {
		$normalized = str_replace( array( "\r\n", "\r" ), "\n", trim( $body ) );
		$paragraphs = preg_split( '/\n\s*\n+/', $normalized );
		$html       = '';

		foreach ( $paragraphs as $paragraph ) {
			$paragraph = trim( $paragraph );
			if ( '' === $paragraph ) {
				continue;
			}
			$html .= '<p>' . esc_html( $paragraph ) . '</p>';
		}

		return $html;
	}

	private function content_hash( $title, $content ) {
		return hash( 'sha256', $title . "\x1f" . $content );
	}

	/** SEO-A — deliberately a SEPARATE hash from content_hash(), not folded into it — see Post_Meta_Keys::EXCERPT_HASH's own doc comment for exactly why. */
	private function excerpt_hash( $excerpt ) {
		return hash( 'sha256', $excerpt );
	}

	/**
	 * §34 — uses Central's original publication time (trusted: it is Central's own canonical
	 * `SortPublishedAt`, not raw unvalidated provider input) rather than sync time, converted
	 * through WordPress's own GMT<->site-timezone machinery, never server-local assumptions.
	 */
	private function dates_from_published_at( $published_at ) {
		$timestamp = strtotime( (string) $published_at );
		if ( false === $timestamp ) {
			$timestamp = time();
		}
		$gmt = gmdate( 'Y-m-d H:i:s', $timestamp );

		return array(
			'post_date_gmt' => $gmt,
			'post_date'     => get_date_from_gmt( $gmt, 'Y-m-d H:i:s' ),
		);
	}

	private function result( $outcome, $post_id, $reason ) {
		return array(
			'outcome' => $outcome,
			'post_id' => $post_id,
			'reason'  => $reason,
		);
	}
}
