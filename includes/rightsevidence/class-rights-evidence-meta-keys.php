<?php
/**
 * W31 — the one Post-level meta key this module writes: a Site-LOCAL human review marker,
 * deliberately never sent to or read from Central (see Rights_Evidence_List_Query's own doc
 * comment for why "reviewed" must stay per-Site rather than a shared Central field). Same
 * "one place, no scattered magic strings" discipline as Sync\Post_Meta_Keys/Media\Media_Meta_Keys.
 */

namespace NewsCentralConnector\RightsEvidence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Rights_Evidence_Meta_Keys {

	private function __construct() {
	}

	/**
	 * A factual operator-tracking flag only — "has a human on THIS site looked at the evidence
	 * for this Post's image yet." NEVER a legal-approval flag; storing '1' here must never be
	 * read anywhere as "cleared," "licensed," or "safe to use" (see Rights_Evidence_Review_Controller's
	 * own doc comment for the full boundary).
	 */
	const POST_REVIEWED = '_news_central_connector_rights_evidence_reviewed';
}
