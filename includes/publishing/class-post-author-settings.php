<?php
/**
 * Onboarding wave — the deterministic WordPress user selected to author every FeedCentral-created
 * Post, for both WP-Cron and manual "Sync Now" alike (owner-approved policy: FeedCentral must
 * never auto-create a WordPress user; an admin selects an EXISTING one). One namespaced,
 * autoload-disabled option — same shape as Publishing_Settings/Media_Settings.
 *
 * Eligibility (LOCKED for this wave): `publish_posts` — the least-privileged WordPress capability
 * that can actually own a Post materializing as Auto Publish (a Contributor, who can only
 * `edit_posts`, cannot). Used identically for the admin picker list and the deterministic
 * fallback, so the fallback can never resolve to a user who wouldn't have been offered as a
 * choice in the first place.
 *
 * Deliberately NOT this class's job: deciding WHAT happens when nothing is configured yet — see
 * resolve_author_id()'s own doc comment. This class only ever answers "what is currently stored"
 * and "is it still valid," never renders UI or reads $_POST.
 */

namespace NewsCentralConnector\Publishing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Post_Author_Settings {

	const OPTION_NAME = 'news_central_connector_post_author_id';

	/** The least-privileged capability that can own a published Post — see class doc comment. */
	const ELIGIBLE_CAPABILITY = 'publish_posts';

	/** @return int|null The explicitly stored author id, or null if nothing has ever been saved. */
	public function configured_user_id() {
		$stored = (int) get_option( self::OPTION_NAME, 0 );
		return $stored > 0 ? $stored : null;
	}

	/**
	 * @param int $user_id
	 * @return bool False (and no write) if $user_id does not resolve to an eligible WordPress user.
	 */
	public function set_user_id( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! self::is_eligible( $user_id ) ) {
			return false;
		}
		update_option( self::OPTION_NAME, $user_id, false );
		return true;
	}

	/** @return bool True if $user_id exists and currently holds ELIGIBLE_CAPABILITY. */
	public static function is_eligible( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return false;
		}
		return user_can( $user_id, self::ELIGIBLE_CAPABILITY );
	}

	/**
	 * @return bool True if nothing is configured yet (nothing to warn about — Setup hasn't run or
	 *   an admin hasn't chosen one), OR the configured user is still eligible. False ONLY when a
	 *   real, previously-valid choice has since become invalid (the user was deleted, or lost the
	 *   capability) — this is the exact signal an Overview "needs review" warning should key off.
	 */
	public function is_configured_author_valid() {
		$configured = $this->configured_user_id();
		return null === $configured || self::is_eligible( $configured );
	}

	/**
	 * The value Article_Materializer::create() should actually write as `post_author`.
	 *
	 * @return int|null The configured author if still eligible; otherwise the deterministic
	 *   fallback (the lowest-id currently-eligible WordPress user); null if NEITHER resolves (no
	 *   eligible user exists on this install at all) — the caller must then omit `post_author`
	 *   entirely from the Post-creation array it builds, letting WordPress core's own built-in
	 *   default apply, rather than fabricating a value Core itself would refuse.
	 */
	public function resolve_author_id() {
		$configured = $this->configured_user_id();
		if ( null !== $configured && self::is_eligible( $configured ) ) {
			return $configured;
		}
		return self::fallback_author_id();
	}

	/** @return int|null The lowest-id eligible WordPress user, or null if none exists. */
	public static function fallback_author_id() {
		$ids = get_users(
			array(
				'capability' => array( self::ELIGIBLE_CAPABILITY ),
				'orderby'    => 'ID',
				'order'      => 'ASC',
				'number'     => 1,
				'fields'     => 'ID',
			)
		);
		return ! empty( $ids ) ? (int) $ids[0] : null;
	}

	/** @return array Every currently-eligible WordPress user (WP_User objects), for the admin picker — same eligibility criterion as everywhere else in this class, so the picker never offers a choice the fallback logic wouldn't also accept. */
	public static function eligible_users() {
		return get_users(
			array(
				'capability' => array( self::ELIGIBLE_CAPABILITY ),
				'orderby'    => 'display_name',
				'order'      => 'ASC',
			)
		);
	}
}
