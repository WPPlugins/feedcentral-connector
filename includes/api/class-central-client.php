<?php
/**
 * The News Central API client. Understands ONLY the Central consumer
 * contract (GET /api/v1/me, W13's GET /api/v1/taxonomy and GET/PUT
 * /api/v1/subscriptions, W14's GET /api/v1/feed, W18's read-only
 * GET /api/v1/ai-usage, W31's read-only GET /api/v1/rights-evidence, and
 * Wave 3's read-only GET /api/v1/trial) — no provider-specific logic, no
 * knowledge of GNews/NewsData/OpenAI, ever
 * (§9, §24). W18 never calls an AI provider itself — it only reads
 * Central's already-computed usage summary. W31 never crawls/scrapes
 * anything itself either — it only reads Central's already-computed
 * technical evidence.
 */

namespace NewsCentralConnector\Api;

use NewsCentralConnector\Version;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Central_Client {

	const DEFAULT_TIMEOUT_SECONDS = 10;

	/** @var Http_Transport */
	private $transport;

	/** @var string Already-normalized (Central_Url::normalize) base URL. */
	private $base_url;

	/** @var string */
	private $credential;

	/** @var int */
	private $timeout_seconds;

	public function __construct( Http_Transport $transport, $base_url, $credential, $timeout_seconds = self::DEFAULT_TIMEOUT_SECONDS ) {
		$this->transport       = $transport;
		$this->base_url        = $base_url;
		$this->credential      = $credential;
		$this->timeout_seconds = (int) $timeout_seconds;
	}

	/**
	 * Calls GET /api/v1/me — identity-only, never commercially metered
	 * (Central's own locked W10 rule), the correct call for a connection
	 * test. Never throws on a Central-side rejection — every reachable
	 * outcome is a Central_Result; only a genuine transport failure
	 * (timeout/DNS) is caught here and turned into UNAVAILABLE rather than
	 * propagated, so a caller never needs its own try/catch.
	 */
	public function me() {
		$url = Central_Url::build_route( $this->base_url, '/api/v1/me' );

		try {
			$response = $this->transport->request( 'GET', $url, $this->auth_headers(), $this->timeout_seconds );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) ) {
			return Central_Result::malformed_response();
		}

		$required = array( 'customerId', 'siteId', 'credentialId', 'authenticatedAt' );
		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $decoded ) ) {
				return Central_Result::malformed_response();
			}
		}

		return Central_Result::connected( $decoded );
	}

	/**
	 * W13 — GET /api/v1/taxonomy. Requires the subscription.manage scope on the configured
	 * credential (never account.read/feed.read) — a SCOPE_DENIED result here means the
	 * credential needs re-issuing with that scope, not a bug in this call.
	 */
	public function taxonomy() {
		$url = Central_Url::build_route( $this->base_url, '/api/v1/taxonomy' );

		try {
			$response = $this->transport->request( 'GET', $url, $this->auth_headers(), $this->timeout_seconds );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['items'] ) || ! is_array( $decoded['items'] ) ) {
			return Central_Result::malformed_response();
		}
		foreach ( $decoded['items'] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['key'] ) || ! isset( $item['displayName'] ) || ! array_key_exists( 'parentKey', $item ) ) {
				return Central_Result::malformed_response();
			}
		}

		return Central_Result::taxonomy_loaded( $decoded['items'] );
	}

	/** W13 — GET /api/v1/subscriptions: the calling Site's current subscription set, as taxonomy keys. */
	public function subscriptions() {
		$url = Central_Url::build_route( $this->base_url, '/api/v1/subscriptions' );

		try {
			$response = $this->transport->request( 'GET', $url, $this->auth_headers(), $this->timeout_seconds );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		return $this->map_subscriptions_response( $response );
	}

	/**
	 * W13 §17 — PUT /api/v1/subscriptions: a FULL replace of the Site's subscription set, never
	 * an incremental add/remove. An unknown category key is rejected by Central as
	 * INVALID_REQUEST (400) before anything is written server-side.
	 *
	 * @param string[] $category_keys The Site's complete desired subscription set.
	 */
	public function replace_subscriptions( array $category_keys ) {
		$url  = Central_Url::build_route( $this->base_url, '/api/v1/subscriptions' );
		$body = wp_json_encode( array( 'categoryKeys' => array_values( $category_keys ) ) );

		$headers                   = $this->auth_headers();
		$headers['Content-Type'] = 'application/json';

		try {
			$response = $this->transport->request( 'PUT', $url, $headers, $this->timeout_seconds, $body );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		return $this->map_subscriptions_response( $response );
	}

	/**
	 * W14 — GET /api/v1/feed: one page of the Site's subscription-filtered article change feed.
	 * Requires the feed.read scope on the configured credential — never subscription.manage
	 * (§4: a different scope, never reused/interchangeable).
	 *
	 * SEO Intelligence Phase 5 — an item MAY also carry `effectiveSeoTitle`/
	 * `effectiveSeoDescription` (Central-side AI-generated, Site-personalized SEO metadata).
	 * Deliberately NOT added to `$required` below — treated as optional throughout
	 * (`Seo_Suggestion` checks `isset()`), so an older Central that predates this feature, or a
	 * Site whose AI SEO generation was skipped/rejected, degrades transparently rather than
	 * making every feed item fail this client's own malformed-response check.
	 *
	 * @param string|null $cursor The opaque cursor from a prior page's nextCursor/an item's own
	 *   cursor — never parsed, synthesized, or incremented by this plugin (§5: treated as
	 *   opaque throughout). Null/empty means "start of feed."
	 * @param int|null    $limit  Page size, or null to let Central use its own default.
	 */
	public function feed( $cursor = null, $limit = null ) {
		$query = array();
		if ( null !== $cursor && '' !== $cursor ) {
			$query['cursor'] = $cursor;
		}
		if ( null !== $limit ) {
			$query['limit'] = (string) $limit;
		}

		$route = '/api/v1/feed' . ( ! empty( $query ) ? '?' . http_build_query( $query ) : '' );
		$url   = Central_Url::build_route( $this->base_url, $route );

		try {
			$response = $this->transport->request( 'GET', $url, $this->auth_headers(), $this->timeout_seconds );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['items'], $decoded['hasMore'] )
			|| ! is_array( $decoded['items'] ) || ! array_key_exists( 'nextCursor', $decoded ) ) {
			return Central_Result::malformed_response();
		}

		$required = array(
			'cursor', 'changeType', 'articleId', 'url', 'title', 'description',
			'sourceName', 'sourceDomain', 'language', 'country', 'imageUrl',
			'publishedAt', 'updatedAt', 'categoryKeys',
			// W17 §31 — the delivery-ready pair this plugin should actually render; see
			// Article_Materializer's use of effectiveTitle/effectiveDescription below.
			'effectiveTitle', 'effectiveDescription', 'contentMode', 'generatedVersion',
			// W21 — the delivery-ready fallback-ordered image; see Media_Materializer's use of
			// effectiveImageUrl below.
			'effectiveImageUrl', 'imageMode',
		);
		foreach ( $decoded['items'] as $item ) {
			if ( ! is_array( $item ) ) {
				return Central_Result::malformed_response();
			}
			foreach ( $required as $field ) {
				if ( ! array_key_exists( $field, $item ) ) {
					return Central_Result::malformed_response();
				}
			}
			if ( ! is_array( $item['categoryKeys'] ) ) {
				return Central_Result::malformed_response();
			}
		}

		return Central_Result::feed_loaded(
			array(
				'items'      => $decoded['items'],
				'nextCursor' => $decoded['nextCursor'],
				'hasMore'    => (bool) $decoded['hasMore'],
				// Additive (absent on older servers => false): Central trimmed this page because the delivery allowance is used up (or delivery is momentarily paused): re-reading cannot yield more until it renews.
				'deliveryPaused' => ! empty( $decoded['deliveryPaused'] ),
			)
		);
	}

	/**
	 * FC-F-043 published-content withdrawal — GET /api/v1/content-withdrawals: the articles whose derived full body Central withdrew for this Site
	 * (the rights behind it ended), oldest first. Same feed.read scope, never charged. A Central that predates the endpoint answers 404, which maps to
	 * UNEXPECTED_STATUS like any other unknown route (the caller treats that as "nothing to do yet").
	 *
	 * @param string|null $cursor Opaque, from a prior page's nextCursor; null/empty = from the beginning.
	 * @param int|null    $limit  Page size, or null for Central's default.
	 */
	public function content_withdrawals( $cursor = null, $limit = null ) {
		$query = array();
		if ( null !== $cursor && '' !== $cursor ) {
			$query['cursor'] = $cursor;
		}
		if ( null !== $limit ) {
			$query['limit'] = (string) $limit;
		}

		$route = '/api/v1/content-withdrawals' . ( ! empty( $query ) ? '?' . http_build_query( $query ) : '' );
		$url   = Central_Url::build_route( $this->base_url, $route );

		try {
			$response = $this->transport->request( 'GET', $url, $this->auth_headers(), $this->timeout_seconds );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['items'], $decoded['hasMore'] )
			|| ! is_array( $decoded['items'] ) || ! array_key_exists( 'nextCursor', $decoded ) ) {
			return Central_Result::malformed_response();
		}

		foreach ( $decoded['items'] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['articleId'] ) || ! is_string( $item['articleId'] ) || '' === $item['articleId'] ) {
				return Central_Result::malformed_response();
			}
		}

		return Central_Result::withdrawals_loaded(
			array(
				'items'      => $decoded['items'],
				'nextCursor' => is_string( $decoded['nextCursor'] ) ? $decoded['nextCursor'] : null,
				'hasMore'    => (bool) $decoded['hasMore'],
			)
		);
	}

	/**
	 * W18 — GET /api/v1/ai-usage: this Site's own AI generation status/usage/cost, read-only.
	 * Requires the ai.usage.read scope on the configured credential — never feed.read/
	 * subscription.manage (§4: a distinct, never-reused scope, same discipline as feed()/
	 * taxonomy() above). Never triggers a provider call on Central's side (§17) — this is a
	 * single bounded GET, same shape as every other read-only call in this client.
	 */
	public function ai_usage() {
		$url = Central_Url::build_route( $this->base_url, '/api/v1/ai-usage' );

		try {
			$response = $this->transport->request( 'GET', $url, $this->auth_headers(), $this->timeout_seconds );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) ) {
			return Central_Result::malformed_response();
		}

		if ( ! array_key_exists( 'aiEnabled', $decoded )
			|| ! isset( $decoded['generationCounts'] ) || ! is_array( $decoded['generationCounts'] )
			|| ! isset( $decoded['today'] ) || ! is_array( $decoded['today'] )
			|| ! isset( $decoded['budget'] ) || ! is_array( $decoded['budget'] )
			|| ! array_key_exists( 'latestSuccess', $decoded )
			|| ! array_key_exists( 'latestFailure', $decoded )
			|| ! isset( $decoded['recentGenerations'] ) || ! is_array( $decoded['recentGenerations'] ) ) {
			return Central_Result::malformed_response();
		}

		foreach ( array( 'pending', 'running', 'completed', 'failed', 'rejected' ) as $field ) {
			if ( ! array_key_exists( $field, $decoded['generationCounts'] ) ) {
				return Central_Result::malformed_response();
			}
		}
		foreach ( array( 'quotaDate', 'requestCount', 'inputTokens', 'outputTokens', 'totalTokens', 'estimatedCostUsd', 'isEstimatedCost' ) as $field ) {
			if ( ! array_key_exists( $field, $decoded['today'] ) ) {
				return Central_Result::malformed_response();
			}
		}
		foreach ( array( 'scope', 'ceiling', 'used', 'remaining', 'exhausted' ) as $field ) {
			if ( ! array_key_exists( $field, $decoded['budget'] ) ) {
				return Central_Result::malformed_response();
			}
		}
		foreach ( $decoded['recentGenerations'] as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['articleId'] ) || ! isset( $row['status'] ) ) {
				return Central_Result::malformed_response();
			}
		}

		return Central_Result::ai_usage_loaded( $decoded );
	}

	/**
	 * W21 — GET /api/v1/ai-images: platform-wide image-generation/enhancement status/usage,
	 * read-only. Requires the ai.images.read scope on the configured credential — never
	 * feed.read/ai.usage.read (§4: a distinct, never-reused scope, same discipline as ai_usage()
	 * above). Unlike ai_usage(), there is no `aiEnabled` field — the underlying data has no
	 * per-Site concept at all (see Central's own IAiImagesReader doc comment). Never triggers a
	 * provider call on Central's side — a single bounded GET, same shape as every other read-only
	 * call in this client.
	 */
	public function ai_images() {
		$url = Central_Url::build_route( $this->base_url, '/api/v1/ai-images' );

		try {
			$response = $this->transport->request( 'GET', $url, $this->auth_headers(), $this->timeout_seconds );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) ) {
			return Central_Result::malformed_response();
		}

		if ( ! isset( $decoded['generationCounts'] ) || ! is_array( $decoded['generationCounts'] )
			|| ! isset( $decoded['budget'] ) || ! is_array( $decoded['budget'] )
			|| ! array_key_exists( 'latestSuccess', $decoded )
			|| ! array_key_exists( 'latestFailure', $decoded )
			|| ! isset( $decoded['recentGenerations'] ) || ! is_array( $decoded['recentGenerations'] ) ) {
			return Central_Result::malformed_response();
		}

		foreach ( array( 'pending', 'running', 'completed', 'failed', 'rejected' ) as $field ) {
			if ( ! array_key_exists( $field, $decoded['generationCounts'] ) ) {
				return Central_Result::malformed_response();
			}
		}
		foreach ( array( 'scope', 'ceiling', 'used', 'remaining', 'exhausted' ) as $field ) {
			if ( ! array_key_exists( $field, $decoded['budget'] ) ) {
				return Central_Result::malformed_response();
			}
		}
		foreach ( $decoded['recentGenerations'] as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['articleId'] ) || ! isset( $row['status'] ) ) {
				return Central_Result::malformed_response();
			}
		}

		return Central_Result::ai_images_loaded( $decoded );
	}

	/**
	 * W31 — GET /api/v1/rights-evidence: bounded, Site-scoped technical rights evidence for a
	 * batch of Article ids this Site has actually synced. Requires the feed.read scope on the
	 * configured credential (deliberately reused — see Central's own Program.cs doc comment on
	 * this endpoint: a credential authorized to read an Article's feed entry is authorized to
	 * read that same Article's rights evidence, no separate scope). An id this Site cannot see is
	 * simply absent from the response — never surfaced as an error this plugin could react to
	 * differently, so it is NEVER used to distinguish "not mine" from "no evidence yet."
	 *
	 * @param string[] $article_ids Bounded batch (the caller is responsible for staying within
	 *   Central's own per-request ceiling — see Rights_Evidence_List_Query's own page size).
	 */
	public function rights_evidence( array $article_ids ) {
		if ( empty( $article_ids ) ) {
			return Central_Result::rights_evidence_loaded( array() );
		}

		$route = '/api/v1/rights-evidence?' . http_build_query( array( 'articleIds' => implode( ',', $article_ids ) ) );
		$url   = Central_Url::build_route( $this->base_url, $route );

		try {
			$response = $this->transport->request( 'GET', $url, $this->auth_headers(), $this->timeout_seconds );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['items'] ) || ! is_array( $decoded['items'] ) ) {
			return Central_Result::malformed_response();
		}

		$required = array(
			'articleId', 'attributionEvidence', 'attributionText', 'licenseEvidenceStrength',
			'licenseText', 'licenseUrl', 'sourceRelationship', 'lastCheckedAt',
		);
		foreach ( $decoded['items'] as $item ) {
			if ( ! is_array( $item ) ) {
				return Central_Result::malformed_response();
			}
			foreach ( $required as $field ) {
				if ( ! array_key_exists( $field, $item ) ) {
					return Central_Result::malformed_response();
				}
			}
		}

		return Central_Result::rights_evidence_loaded( $decoded['items'] );
	}

	/**
	 * Wave 3 — GET /api/v1/trial: read-only Trial/article-delivery-quota state for this Site's
	 * Customer. Requires the account.read scope on the configured credential — same
	 * diagnostic-identity-adjacent scope me() uses, never a new one (Central's own doc comment on
	 * this endpoint). Never a decision, never a charge — purely for rendering Trial/quota
	 * state in the admin UI.
	 */
	public function trial() {
		$url = Central_Url::build_route( $this->base_url, '/api/v1/trial' );

		try {
			$response = $this->transport->request( 'GET', $url, $this->auth_headers(), $this->timeout_seconds );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) ) {
			return Central_Result::malformed_response();
		}

		$required = array(
			'isInTrial', 'startedAt', 'expiresAt', 'daysRemaining',
			'articleDeliveryAllowed', 'dailyLimit', 'deliveredToday', 'remainingToday',
		);
		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $decoded ) ) {
				return Central_Result::malformed_response();
			}
		}

		return Central_Result::trial_loaded( $decoded );
	}

	/**
	 * Site Identity Hardening wave — POST /api/v1/trial: the Connector installation-registration /
	 * Trial-onboarding call. THIS is what actually starts a manual/Advanced onboarding's Trial —
	 * creating the credential in Portal never does (see the Portal Create Credential page's own
	 * doc comment). Reports this installation's own real, authoritative home_url() plus its
	 * non-secret Installation UUID; Central authenticates the credential itself (which already
	 * identifies the Customer/Site — this call can never forge those) and evaluates/starts
	 * eligibility through the same canonical boundary the one-click flow uses. Safe to call
	 * repeatedly (e.g. on every Connection Test) — a credential whose Site already has a Trial
	 * record simply gets 'alreadyUsed' again, never a second grant.
	 *
	 * @param string $install_url This installation's own home_url('/') — never a Portal-entered value.
	 * @param string $installation_id This installation's own non-secret Installation UUID.
	 */
	public function register_installation( $install_url, $installation_id ) {
		$url  = Central_Url::build_route( $this->base_url, '/api/v1/trial' );
		$body = wp_json_encode(
			array(
				'installUrl'     => $install_url,
				'installationId' => $installation_id,
			)
		);

		try {
			$response = $this->transport->request( 'POST', $url, array_merge( $this->auth_headers(), array( 'Content-Type' => 'application/json' ) ), $this->timeout_seconds, $body );
		} catch ( Http_Transport_Exception $exception ) {
			return Central_Result::unavailable();
		}

		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) ) {
			return Central_Result::malformed_response();
		}

		$required = array(
			'outcome', 'isInTrial', 'startedAt', 'expiresAt', 'daysRemaining',
			'articleDeliveryAllowed', 'dailyLimit', 'deliveredToday', 'remainingToday',
		);
		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $decoded ) ) {
				return Central_Result::malformed_response();
			}
		}

		return Central_Result::trial_loaded( $decoded );
	}

	private function map_subscriptions_response( Http_Response $response ) {
		$common = $this->map_common_outcome( $response );
		if ( null !== $common ) {
			return $common;
		}

		$decoded = json_decode( $response->body(), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['categoryKeys'] ) || ! is_array( $decoded['categoryKeys'] ) ) {
			return Central_Result::malformed_response();
		}

		return Central_Result::subscriptions_loaded( $decoded['categoryKeys'] );
	}

	/**
	 * CONNECTOR RELEASE READINESS WAVE — `FeedCentral-Connector-Version` identifies this
	 * installation's own plugin version on every authenticated request, the same way any client
	 * reports its version to a server it talks to (see readme.txt's "Privacy"/"External services"
	 * sections for the public disclosure). Central treats this purely as an optional courtesy
	 * signal — never a prerequisite for authentication (an older 1.0.0 Connector that never sends
	 * this header, or a caller that strips it, authenticates and syncs exactly as before).
	 */
	private function auth_headers() {
		return array(
			'Authorization' => 'Bearer ' . $this->credential,
			'FeedCentral-Connector-Version' => Version::PLUGIN_VERSION,
		);
	}

	/**
	 * Every non-200 outcome shared across every Central call this client makes. Returns null
	 * for a 200 — the caller must then decode and validate ITS OWN expected success shape,
	 * which differs per endpoint (identity fields for /me, a category list for /taxonomy, a key
	 * list for /subscriptions).
	 */
	private function map_common_outcome( Http_Response $response ) {
		$status = $response->status_code();

		if ( 200 === $status ) {
			return null;
		}

		if ( 400 === $status ) {
			return Central_Result::invalid_request();
		}

		if ( 401 === $status ) {
			return Central_Result::unauthenticated();
		}

		if ( 403 === $status ) {
			$code = $this->error_code( $response );
			if ( 'SCOPE_DENIED' === $code ) {
				return Central_Result::scope_denied();
			}
			// Product Boundary wave — this credential's Audience does not match the product this
			// endpoint belongs to (e.g. a Public API credential pasted into this Connector plugin).
			if ( 'WRONG_AUDIENCE' === $code ) {
				return Central_Result::wrong_audience();
			}
			// W14 §27 — Central's W10 entitlement gate, distinct from a W11 scope denial: a
			// scope denial means "this credential cannot do this kind of thing at all"; these
			// mean "this Site's product entitlement/usage doesn't allow it right now" — the
			// admin-facing message differs (one is a configuration problem, the other a
			// plan/quota one), so Sync_Controller needs to tell them apart.
			if ( 'CAPABILITY_NOT_ENTITLED' === $code ) {
				return Central_Result::capability_not_entitled();
			}
			if ( 'QUOTA_EXHAUSTED' === $code ) {
				return Central_Result::quota_exhausted();
			}
			return Central_Result::forbidden();
		}

		if ( 429 === $status ) {
			$retry_after = $response->header( 'Retry-After' );
			return Central_Result::rate_limited( null !== $retry_after ? (int) $retry_after : null );
		}

		return Central_Result::unexpected_status( $status );
	}

	/**
	 * @return string|null The stable machine-readable code from the error envelope, e.g. "SCOPE_DENIED" — never the message text (never surfaced verbatim to the admin UI).
	 */
	private function error_code( Http_Response $response ) {
		$decoded = json_decode( $response->body(), true );
		if ( is_array( $decoded ) && isset( $decoded['error']['code'] ) && is_string( $decoded['error']['code'] ) ) {
			return $decoded['error']['code'];
		}
		return null;
	}
}
