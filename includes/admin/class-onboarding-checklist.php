<?php
/**
 * Connector 1.2.0 (FC-F-079 / FC-I-276) — the "Getting started" checklist on the Settings page:
 * register → verify e-mail → connect → Trial or plan active → topics and categories → first
 * article. It exists because a new owner who registers, waits for the verification e-mail and
 * returns later finds no screen telling them what to do next (FC-I-276 D1/O2).
 *
 * Every state is derived from data this plugin already stores locally (credential presence, the
 * last sync outcome and reason, the last Trial registration word, the subscription snapshot and
 * category mappings, and whether any FeedCentral post exists). Rendering makes NO HTTP request and
 * sends nothing anywhere (no telemetry). Account registration and e-mail verification happen on the
 * FeedCentral Portal and are invisible to WordPress; they count as done once the site is connected,
 * because the Portal connects only a signed-in, verified account.
 */

namespace NewsCentralConnector\Admin;

use NewsCentralConnector\Api\Central_Result;
use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Settings;
use NewsCentralConnector\Mapping\Category_Mapping_Store;
use NewsCentralConnector\Mapping\Subscription_Snapshot;
use NewsCentralConnector\Setup\Setup_Page;
use NewsCentralConnector\Setup\Setup_State;
use NewsCentralConnector\Sync\Post_Meta_Keys;
use NewsCentralConnector\Sync\Sync_Cursor_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Onboarding_Checklist {

	const STATE_DONE    = 'done';
	const STATE_TODO    = 'todo';
	const STATE_BLOCKED = 'blocked';

	/** Trial registration words that mean "no Trial for this site" (see Refusal_Guidance::for_trial_registration()). */
	const TRIAL_REFUSALS = array( 'siteAlreadyClaimed', 'alreadyUsed', 'customerAlreadyUsed', 'userAlreadyUsed', 'userIdentityRequired' );

	/** @var Settings */
	private $settings;
	/** @var Credential_Store */
	private $credential_store;
	/** @var Sync_Cursor_Store */
	private $cursor_store;
	/** @var Subscription_Snapshot */
	private $subscription_snapshot;
	/** @var Category_Mapping_Store */
	private $mapping_store;

	public function __construct( Settings $settings, Credential_Store $credential_store, Sync_Cursor_Store $cursor_store, Subscription_Snapshot $subscription_snapshot, Category_Mapping_Store $mapping_store ) {
		$this->settings              = $settings;
		$this->credential_store      = $credential_store;
		$this->cursor_store          = $cursor_store;
		$this->subscription_snapshot = $subscription_snapshot;
		$this->mapping_store         = $mapping_store;
	}

	/**
	 * @return array<int,array{key:string,label:string,state:string,hint:string,action_label:string|null,action_url:string|null,external:bool}>
	 */
	public function items() {
		$connected = $this->credential_store->is_configured();
		$state     = $this->cursor_store->state();
		$connect   = Setup_Page::page_url( Setup_State::STEP_CONNECT );

		$items = array();

		$items[] = $this->item(
			'register',
			__( 'Create a FeedCentral account', 'feedcentral-connector' ),
			$connected ? self::STATE_DONE : self::STATE_TODO,
			__( 'Connect FeedCentral offers "Create an account" on the sign-in page, so you can register as part of connecting.', 'feedcentral-connector' ),
			$connected ? null : __( 'Connect FeedCentral', 'feedcentral-connector' ),
			$connected ? null : $connect,
			false
		);

		$items[] = $this->item(
			'verify_email',
			__( 'Verify your e-mail address', 'feedcentral-connector' ),
			$connected ? self::STATE_DONE : self::STATE_TODO,
			__( 'Open the link in the verification e-mail (check your spam folder). Then come back to this page and click Connect FeedCentral again: a connection request expires after 10 minutes, so starting it again is normal.', 'feedcentral-connector' ),
			null,
			null,
			false
		);

		$items[] = $this->item(
			'connect',
			__( 'Connect this site', 'feedcentral-connector' ),
			$connected ? self::STATE_DONE : self::STATE_TODO,
			__( 'Sign in, approve this site, and you return here connected.', 'feedcentral-connector' ),
			$connected ? null : __( 'Connect FeedCentral', 'feedcentral-connector' ),
			$connected ? null : $connect,
			false
		);

		list( $entitlement_state, $entitlement_hint, $entitlement_label, $entitlement_url, $entitlement_external ) = $this->entitlement( $connected, $state );
		$items[] = $this->item( 'entitlement', __( 'Free Evaluation Trial or plan active', 'feedcentral-connector' ), $entitlement_state, $entitlement_hint, $entitlement_label, $entitlement_url, $entitlement_external );

		$snapshot   = $this->subscription_snapshot->get();
		$has_topics = null !== $snapshot && ! empty( $snapshot['category_keys'] );
		$has_map    = ! empty( $this->mapping_store->get_all() );
		$items[]    = $this->item(
			'categories',
			__( 'Choose topics and map them to categories', 'feedcentral-connector' ),
			( $has_topics && $has_map ) ? self::STATE_DONE : self::STATE_TODO,
			__( 'Pick the news topics you want and the WordPress category each one publishes into.', 'feedcentral-connector' ),
			( $connected && ! ( $has_topics && $has_map ) ) ? __( 'Choose news', 'feedcentral-connector' ) : null,
			( $connected && ! ( $has_topics && $has_map ) ) ? Admin_Page::page_url( Admin_Page::SUBSCRIPTIONS_SLUG ) : null,
			false
		);

		$has_article = $this->has_feedcentral_post();
		$items[]     = $this->item(
			'first_article',
			__( 'Receive your first article', 'feedcentral-connector' ),
			$has_article ? self::STATE_DONE : self::STATE_TODO,
			__( 'Run Sync Now on the Publishing page, or wait for the next scheduled sync.', 'feedcentral-connector' ),
			( $connected && ! $has_article ) ? __( 'Open Publishing', 'feedcentral-connector' ) : null,
			( $connected && ! $has_article ) ? Admin_Page::page_url( Admin_Page::SYNC_SLUG ) : null,
			false
		);

		return $items;
	}

	/** @return bool True once every item is done. */
	public function is_complete() {
		foreach ( $this->items() as $item ) {
			if ( self::STATE_DONE !== $item['state'] ) {
				return false;
			}
		}
		return true;
	}

	public function render() {
		$items = $this->items();
		$done  = 0;
		foreach ( $items as $item ) {
			if ( self::STATE_DONE === $item['state'] ) {
				$done++;
			}
		}

		echo '<div class="ncc-card ncc-card--wide ncc-checklist-card">';
		echo '<h2>' . esc_html__( 'Getting started', 'feedcentral-connector' ) . '</h2>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: completed checklist steps, 2: total checklist steps */
				__( '%1$d of %2$d steps complete.', 'feedcentral-connector' ),
				$done,
				count( $items )
			)
		) . '</p>';
		echo '<ol class="ncc-checklist">';
		foreach ( $items as $item ) {
			echo '<li class="' . esc_attr( 'ncc-checklist-item ncc-checklist-' . $item['state'] ) . '">';
			echo '<span class="' . esc_attr( 'ncc-status ncc-status-' . self::badge_status( $item['state'] ) ) . '">' . esc_html( self::state_label( $item['state'] ) ) . '</span> ';
			echo '<strong>' . esc_html( $item['label'] ) . '</strong>';
			if ( self::STATE_DONE !== $item['state'] ) {
				echo '<br /><span class="ncc-checklist-hint">' . esc_html( $item['hint'] ) . '</span>';
				if ( null !== $item['action_url'] ) {
					echo ' <a class="button button-small" href="' . esc_url( $item['action_url'] ) . '"';
					if ( $item['external'] ) {
						echo ' target="_blank" rel="noopener noreferrer"';
					}
					echo '>' . esc_html( $item['action_label'] ) . '</a>';
				}
			}
			echo '</li>';
		}
		echo '</ol>';
		echo '<p class="description"><a href="' . esc_url( Refusal_Guidance::WORDPRESS_GUIDE_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Setup guide and troubleshooting', 'feedcentral-connector' ) . '</a> &middot; <a href="' . esc_url( Refusal_Guidance::PRICING_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Plans and pricing', 'feedcentral-connector' ) . '</a></p>';
		echo '</div>';
	}

	/** @return array{0:string,1:string,2:string|null,3:string|null,4:bool} state, hint, action label, action url, external */
	private function entitlement( $connected, array $state ) {
		$default_hint = __( 'Every new site gets one free Evaluation Trial when it connects. It is confirmed by the first successful sync.', 'feedcentral-connector' );
		if ( ! $connected ) {
			return array( self::STATE_TODO, $default_hint, null, null, false );
		}

		if ( Sync_Cursor_Store::OUTCOME_CENTRAL_ERROR === $state['last_outcome'] && Central_Result::CAPABILITY_NOT_ENTITLED === $state['last_error_reason'] ) {
			return array(
				self::STATE_BLOCKED,
				__( 'The last sync was refused: this site has no active Trial or plan. Choose a plan for this site in the FeedCentral Portal.', 'feedcentral-connector' ),
				__( 'Choose a plan', 'feedcentral-connector' ),
				Refusal_Guidance::PLANS_URL,
				true,
			);
		}

		if ( null !== $state['last_success_at'] || null !== $state['cursor'] ) {
			return array( self::STATE_DONE, $default_hint, null, null, false );
		}

		$registration = $this->settings->last_trial_registration();
		$word         = is_array( $registration ) ? $registration['outcome'] : null;
		if ( 'started' === $word ) {
			return array( self::STATE_DONE, $default_hint, null, null, false );
		}
		if ( in_array( $word, self::TRIAL_REFUSALS, true ) ) {
			$guidance = Refusal_Guidance::for_trial_registration( $word );
			return array( self::STATE_BLOCKED, $guidance['text'], __( 'View Plan & Trial status', 'feedcentral-connector' ), Admin_Page::page_url( Admin_Page::TRIAL_SLUG ), false );
		}

		return array( self::STATE_TODO, $default_hint, __( 'View Plan & Trial status', 'feedcentral-connector' ), Admin_Page::page_url( Admin_Page::TRIAL_SLUG ), false );
	}

	/** One bounded local query (LIMIT 1, ids only): does any post carry a FeedCentral article id? */
	private function has_feedcentral_post() {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one row, ids only, rendered on the Settings page only.
		$ids = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'meta_key'       => Post_Meta_Keys::ARTICLE_ID,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		return ! empty( $ids );
	}

	private function item( $key, $label, $state, $hint, $action_label, $action_url, $external ) {
		return array(
			'key'          => $key,
			'label'        => $label,
			'state'        => $state,
			'hint'         => $hint,
			'action_label' => $action_label,
			'action_url'   => $action_url,
			'external'     => (bool) $external,
		);
	}

	private static function badge_status( $state ) {
		switch ( $state ) {
			case self::STATE_DONE:
				return Admin_Page::STATUS_OK;
			case self::STATE_BLOCKED:
				return Admin_Page::STATUS_ERROR;
			default:
				return Admin_Page::STATUS_NOT_CONFIGURED;
		}
	}

	private static function state_label( $state ) {
		switch ( $state ) {
			case self::STATE_DONE:
				return __( 'Done', 'feedcentral-connector' );
			case self::STATE_BLOCKED:
				return __( 'Action needed', 'feedcentral-connector' );
			default:
				return __( 'To do', 'feedcentral-connector' );
		}
	}
}
