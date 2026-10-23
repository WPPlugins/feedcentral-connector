<?php
/**
 * Onboarding wave — tracks which steps of the FeedCentral Setup wizard an admin has explicitly
 * completed. One namespaced, autoload-disabled option — same shape as every other small plugin
 * setting (Settings/Media_Settings/Publishing_Settings).
 *
 * Deliberately a plain list of completed step slugs, not a single "current step" pointer: a step
 * is either done or not, independent of visit order, so a user who jumps around (back button,
 * direct URL, browser refresh) can never corrupt progress — re-completing an already-complete step
 * is just a no-op re-add to the same set. `next_incomplete_step()` derives "where to resume" fresh
 * from this set every time, rather than trusting a separately-stored "last step" value that could
 * drift out of sync with what was actually saved.
 *
 * Deliberately NOT derived from ambient configuration state (e.g. "there's already a subscription,
 * so treat Choose News as done"): an admin who configures things via the Advanced/manual pages
 * without ever visiting Setup should NOT have Setup silently marked complete behind their back —
 * only an explicit Setup-step submission marks a step done. Setup_Controller is the only writer.
 */

namespace NewsCentralConnector\Setup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Setup_State {

	const OPTION_NAME = 'news_central_connector_setup_progress';

	const STEP_CONNECT           = 'connect';
	const STEP_CHOOSE_NEWS       = 'choose_news';
	const STEP_MAP_CATEGORIES    = 'map_categories';
	const STEP_PUBLISHING        = 'publishing';
	const STEP_AI_MEDIA          = 'ai_media';
	const STEP_REVIEW            = 'review';
	const STEP_FIRST_SYNC        = 'first_sync';

	/** Ordered — this order IS the intended onboarding journey. */
	const STEP_ORDER = array(
		self::STEP_CONNECT,
		self::STEP_CHOOSE_NEWS,
		self::STEP_MAP_CATEGORIES,
		self::STEP_PUBLISHING,
		self::STEP_AI_MEDIA,
		self::STEP_REVIEW,
		self::STEP_FIRST_SYNC,
	);

	/** @return string[] The step slugs explicitly marked complete, in no particular order. */
	public function completed_steps() {
		$value = get_option( self::OPTION_NAME, array() );
		return is_array( $value ) ? array_values( array_intersect( self::STEP_ORDER, $value ) ) : array();
	}

	/** @return bool */
	public function is_complete( $step ) {
		return in_array( $step, $this->completed_steps(), true );
	}

	/** Idempotent — marking an already-complete step complete again is a harmless no-op. */
	public function mark_complete( $step ) {
		if ( ! in_array( $step, self::STEP_ORDER, true ) ) {
			return;
		}
		$completed = $this->completed_steps();
		if ( ! in_array( $step, $completed, true ) ) {
			$completed[] = $step;
			update_option( self::OPTION_NAME, $completed, false );
		}
	}

	/** @return bool True once every step in STEP_ORDER has been explicitly completed. */
	public function is_setup_complete() {
		foreach ( self::STEP_ORDER as $step ) {
			if ( ! $this->is_complete( $step ) ) {
				return false;
			}
		}
		return true;
	}

	/** @return string The first step NOT yet complete, in journey order — or STEP_FIRST_SYNC (the last one) if everything else is somehow already done, so resuming always lands somewhere real. */
	public function next_incomplete_step() {
		foreach ( self::STEP_ORDER as $step ) {
			if ( ! $this->is_complete( $step ) ) {
				return $step;
			}
		}
		return self::STEP_FIRST_SYNC;
	}
}
