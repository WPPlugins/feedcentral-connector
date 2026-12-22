<?php
/**
 * The outcome of a Central API call, translated into categories the admin
 * UI can safely render — never the raw response body, never a header,
 * never a stack trace (§14/§21).
 */

namespace NewsCentralConnector\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Central_Result {

	const CONNECTED             = 'connected';
	const TAXONOMY_LOADED       = 'taxonomy_loaded';
	const SUBSCRIPTIONS_LOADED  = 'subscriptions_loaded';
	const FEED_LOADED           = 'feed_loaded';
	const AI_USAGE_LOADED       = 'ai_usage_loaded';
	const AI_IMAGES_LOADED      = 'ai_images_loaded';
	const RIGHTS_EVIDENCE_LOADED = 'rights_evidence_loaded';
	const TRIAL_LOADED          = 'trial_loaded';
	/** FC-F-043 — GET /api/v1/content-withdrawals decoded. */
	const WITHDRAWALS_LOADED    = 'withdrawals_loaded';
	const UNAUTHENTICATED       = 'unauthenticated';
	const SCOPE_DENIED          = 'scope_denied';
	const WRONG_AUDIENCE        = 'wrong_audience';
	const CAPABILITY_NOT_ENTITLED = 'capability_not_entitled';
	const QUOTA_EXHAUSTED       = 'quota_exhausted';
	const FORBIDDEN             = 'forbidden';
	const INVALID_REQUEST       = 'invalid_request';
	const RATE_LIMITED          = 'rate_limited';
	const UNAVAILABLE           = 'unavailable';
	const MALFORMED_RESPONSE    = 'malformed_response';
	const UNEXPECTED_STATUS     = 'unexpected_status';

	/** @var string One of the class constants above. */
	private $outcome;

	/**
	 * @var array|null Success payload, shape depends on $outcome: CONNECTED — the identity
	 *   fields (customerId/siteId/credentialId/authenticatedAt); TAXONOMY_LOADED — a list of
	 *   ['key'=>string,'displayName'=>string,'parentKey'=>string|null] rows; SUBSCRIPTIONS_LOADED
	 *   — a list of category key strings. Null for every non-success outcome.
	 */
	private $payload;

	/** @var int|null Only for RATE_LIMITED, when Central sent Retry-After. */
	private $retry_after_seconds;

	/** @var int|null Only for UNEXPECTED_STATUS. */
	private $http_status;

	private function __construct( $outcome, $payload, $retry_after_seconds, $http_status ) {
		$this->outcome             = $outcome;
		$this->payload              = $payload;
		$this->retry_after_seconds = $retry_after_seconds;
		$this->http_status         = $http_status;
	}

	public static function connected( array $identity ) {
		return new self( self::CONNECTED, $identity, null, null );
	}

	/** @param array $items W13 — GET /api/v1/taxonomy's decoded 'items' list, key/displayName/parentKey rows only, never a WP term id. */
	public static function taxonomy_loaded( array $items ) {
		return new self( self::TAXONOMY_LOADED, $items, null, null );
	}

	/** @param string[] $category_keys W13 — GET/PUT /api/v1/subscriptions's decoded 'categoryKeys' list. */
	public static function subscriptions_loaded( array $category_keys ) {
		return new self( self::SUBSCRIPTIONS_LOADED, $category_keys, null, null );
	}

	/**
	 * W14 — GET /api/v1/feed's decoded page.
	 *
	 * @param array $payload {items: array[], nextCursor: string|null, hasMore: bool} — items are
	 *   the raw decoded feed item rows (cursor/changeType/articleId/url/title/description/
	 *   sourceName/sourceDomain/language/country/imageUrl/publishedAt/updatedAt/categoryKeys),
	 *   never a WordPress concept.
	 */
	public static function feed_loaded( array $payload ) {
		return new self( self::FEED_LOADED, $payload, null, null );
	}

	/**
	 * W18 — GET /api/v1/ai-usage's decoded body: aiEnabled (bool), generationCounts,
	 * today, budget (all objects), latestSuccess/latestFailure (nullable objects),
	 * recentGenerations (array) — the raw decoded shape, never re-interpreted here.
	 */
	public static function ai_usage_loaded( array $payload ) {
		return new self( self::AI_USAGE_LOADED, $payload, null, null );
	}

	/**
	 * W21 — GET /api/v1/ai-images's decoded body: generationCounts, budget (objects),
	 * latestSuccess/latestFailure (nullable objects), recentGenerations (array) — the raw decoded
	 * shape, never re-interpreted here. Platform-wide, not Site-scoped (no aiEnabled field — see
	 * IAiImagesReader's own doc comment on the Central side).
	 */
	public static function ai_images_loaded( array $payload ) {
		return new self( self::AI_IMAGES_LOADED, $payload, null, null );
	}

	/**
	 * W31 — GET /api/v1/rights-evidence's decoded 'items' list: raw articleId/attributionEvidence/
	 * attributionText/licenseEvidenceStrength/licenseText/licenseUrl/sourceRelationship/
	 * lastCheckedAt rows, never re-interpreted here. An articleId the calling Site could not see
	 * is simply absent from the list — Central never distinguishes "not yours" from "no evidence"
	 * (see Central's own RightsEvidenceReadService doc comment).
	 */
	public static function rights_evidence_loaded( array $items ) {
		return new self( self::RIGHTS_EVIDENCE_LOADED, $items, null, null );
	}

	/**
	 * Wave 3 — GET /api/v1/trial's decoded body: isInTrial (bool), startedAt/expiresAt
	 * (nullable ISO 8601 strings), daysRemaining (nullable int), articleDeliveryAllowed (bool),
	 * dailyLimit/deliveredToday/remainingToday (nullable ints) — the raw decoded shape, never
	 * re-interpreted here.
	 */
	public static function trial_loaded( array $payload ) {
		return new self( self::TRIAL_LOADED, $payload, null, null );
	}

	/**
	 * FC-F-043 published-content withdrawal — GET /api/v1/content-withdrawals decoded page.
	 *
	 * @param array $payload {items: array{articleId:string,withdrawnAt:string,reason:string}[], nextCursor: string|null, hasMore: bool}
	 */
	public static function withdrawals_loaded( array $payload ) {
		return new self( self::WITHDRAWALS_LOADED, $payload, null, null );
	}

	public static function unauthenticated() {
		return new self( self::UNAUTHENTICATED, null, null, null );
	}

	public static function scope_denied() {
		return new self( self::SCOPE_DENIED, null, null, null );
	}

	/**
	 * Product Boundary wave — Central's credential-audience gate rejected this credential: it was
	 * issued for a different product (e.g. a Public API credential pasted into this plugin's
	 * Advanced/manual connection field, or a Bundle's Connector credential used somewhere only a
	 * Public API credential is valid). Distinct from SCOPE_DENIED (a technical-scope question) and
	 * CAPABILITY_NOT_ENTITLED (a Plan/commercial question) — this is a wrong-PRODUCT question, and
	 * the admin-facing message must say so plainly rather than reusing either of those.
	 */
	public static function wrong_audience() {
		return new self( self::WRONG_AUDIENCE, null, null, null );
	}

	/** W14 — Central's W10 entitlement gate rejected this Site for the feed.read capability (403 CAPABILITY_NOT_ENTITLED), distinct from a scope denial. */
	public static function capability_not_entitled() {
		return new self( self::CAPABILITY_NOT_ENTITLED, null, null, null );
	}

	/** W14 — Central's W10 usage quota is exhausted for the current period (403 QUOTA_EXHAUSTED). */
	public static function quota_exhausted() {
		return new self( self::QUOTA_EXHAUSTED, null, null, null );
	}

	public static function forbidden() {
		return new self( self::FORBIDDEN, null, null, null );
	}

	/** W13 — Central rejected the request body itself (e.g. an unknown category key in a PUT /subscriptions), 400. */
	public static function invalid_request() {
		return new self( self::INVALID_REQUEST, null, null, null );
	}

	public static function rate_limited( $retry_after_seconds ) {
		return new self( self::RATE_LIMITED, null, $retry_after_seconds, null );
	}

	public static function unavailable() {
		return new self( self::UNAVAILABLE, null, null, null );
	}

	public static function malformed_response() {
		return new self( self::MALFORMED_RESPONSE, null, null, null );
	}

	public static function unexpected_status( $http_status ) {
		return new self( self::UNEXPECTED_STATUS, null, null, (int) $http_status );
	}

	public function outcome() {
		return $this->outcome;
	}

	public function is_connected() {
		return self::CONNECTED === $this->outcome;
	}

	public function identity() {
		return self::CONNECTED === $this->outcome ? $this->payload : null;
	}

	/** @return array|null A list of ['key'=>string,'displayName'=>string,'parentKey'=>string|null] rows, only when outcome() === TAXONOMY_LOADED. */
	public function taxonomy_items() {
		return self::TAXONOMY_LOADED === $this->outcome ? $this->payload : null;
	}

	/** @return string[]|null Only when outcome() === SUBSCRIPTIONS_LOADED. */
	public function category_keys() {
		return self::SUBSCRIPTIONS_LOADED === $this->outcome ? $this->payload : null;
	}

	/** @return array{items:array[],nextCursor:string|null,hasMore:bool}|null Only when outcome() === FEED_LOADED. */
	public function feed_page() {
		return self::FEED_LOADED === $this->outcome ? $this->payload : null;
	}

	/** @return array|null The raw decoded ai-usage body, only when outcome() === AI_USAGE_LOADED. */
	public function ai_usage() {
		return self::AI_USAGE_LOADED === $this->outcome ? $this->payload : null;
	}

	/** @return array|null The raw decoded ai-images body, only when outcome() === AI_IMAGES_LOADED. */
	public function ai_images() {
		return self::AI_IMAGES_LOADED === $this->outcome ? $this->payload : null;
	}

	/** @return array[]|null The raw decoded rights-evidence items list, only when outcome() === RIGHTS_EVIDENCE_LOADED. */
	public function rights_evidence_items() {
		return self::RIGHTS_EVIDENCE_LOADED === $this->outcome ? $this->payload : null;
	}

	/** @return array|null The raw decoded trial body, only when outcome() === TRIAL_LOADED. */
	public function trial() {
		return self::TRIAL_LOADED === $this->outcome ? $this->payload : null;
	}

	/** @return array{items:array[],nextCursor:string|null,hasMore:bool}|null Only when outcome() === WITHDRAWALS_LOADED. */
	public function withdrawals_page() {
		return self::WITHDRAWALS_LOADED === $this->outcome ? $this->payload : null;
	}

	public function retry_after_seconds() {
		return $this->retry_after_seconds;
	}

	public function http_status() {
		return $this->http_status;
	}
}
