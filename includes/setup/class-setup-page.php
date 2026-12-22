<?php
/**
 * Onboarding wave — renders the FeedCentral Setup wizard (Connect -> Choose News -> Map
 * Categories -> Publishing/Schedule -> AI & Media -> Review/Ready -> Start First Sync). A
 * DELIBERATELY separate, simpler chrome from Admin_Page's tabbed pages (a focused linear flow,
 * not a nav-tab destination) — reuses Admin_Page's shared CSS/status-badge rendering (widened to
 * public for exactly this reuse) rather than duplicating it, but never touches Admin_Page's own
 * business logic. Every step's form posts straight to the SAME controller the corresponding
 * Advanced/manual page already uses (via Setup_Controller, a thin wrapper) — this class only ever
 * reads already-loaded data and renders; Setup_Controller is the only writer of Setup_State.
 *
 * Resumability (§ the wave's own requirement): a GET with no ?step= (or an unrecognized one)
 * always lands on Setup_State::next_incomplete_step() — the CURRENT true progress, derived fresh
 * every render, never a stale cached pointer. Visiting an EARLIER, already-complete step directly
 * (back button, bookmark) is always safe: every step's form re-renders from current real data and
 * a resubmission is a harmless idempotent re-save, never a destructive reset.
 */

namespace NewsCentralConnector\Setup;

use NewsCentralConnector\Admin\Admin_Controller;
use NewsCentralConnector\Admin\Admin_Page;
use NewsCentralConnector\Admin\Request_Input;
use NewsCentralConnector\Admin\Settings_Controller;
use NewsCentralConnector\Admin\Subscription_Controller;
use NewsCentralConnector\Api\Central_Client;
use NewsCentralConnector\Api\Central_Result;
use NewsCentralConnector\Api\Http_Transport;
use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Settings;
use NewsCentralConnector\Mapping\Category_Mapping_Store;
use NewsCentralConnector\Media\Media_Mode;
use NewsCentralConnector\Media\Media_Settings;
use NewsCentralConnector\Admin\Sync_Now_Controller;
use NewsCentralConnector\Publishing\Post_Author_Settings;
use NewsCentralConnector\Publishing\Publishing_Mode;
use NewsCentralConnector\Publishing\Publishing_Settings;
use NewsCentralConnector\Sync\Sync_Controller;
use NewsCentralConnector\Sync\Sync_Cursor_Store;
use NewsCentralConnector\Sync\Sync_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Setup_Page {

	const SLUG = 'feedcentral-connector-setup';

	/** @var Settings */
	private $settings;

	/** @var Credential_Store */
	private $credential_store;

	/** @var Http_Transport */
	private $transport;

	/** @var Category_Mapping_Store */
	private $mapping_store;

	/** @var Sync_Settings */
	private $sync_settings;

	/** @var Publishing_Settings */
	private $publishing_settings;

	/** @var Post_Author_Settings */
	private $post_author_settings;

	/** @var Media_Settings */
	private $media_settings;

	/** @var Setup_State */
	private $setup_state;

	public function __construct(
		Settings $settings,
		Credential_Store $credential_store,
		Http_Transport $transport,
		Category_Mapping_Store $mapping_store,
		?Sync_Settings $sync_settings = null,
		?Publishing_Settings $publishing_settings = null,
		?Post_Author_Settings $post_author_settings = null,
		?Media_Settings $media_settings = null,
		?Setup_State $setup_state = null
	) {
		$this->settings             = $settings;
		$this->credential_store     = $credential_store;
		$this->transport            = $transport;
		$this->mapping_store        = $mapping_store;
		$this->sync_settings        = $sync_settings ?: new Sync_Settings();
		$this->publishing_settings  = $publishing_settings ?: new Publishing_Settings();
		$this->post_author_settings = $post_author_settings ?: new Post_Author_Settings();
		$this->media_settings       = $media_settings ?: new Media_Settings();
		$this->setup_state          = $setup_state ?: new Setup_State();
	}

	public static function page_url( $step = null ) {
		$url = admin_url( 'admin.php?page=' . self::SLUG );
		return null !== $step ? add_query_arg( 'step', $step, $url ) : $url;
	}

	public function is_connected() {
		return '' !== $this->credential_store->get();
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Real field-test regression — Connect's OWN completion bookkeeping is a plain explicit-
		// submission flag, exactly like every other step (Setup_State's own doc comment: never
		// derived from ambient state). That is the right rule for Choose News/Map Categories/etc.,
		// each of which represents a genuine decision only a wizard visit can make — but Connect has
		// no such decision beyond "is a credential configured," and that fact already has ONE
		// authoritative source (Credential_Store, via is_connected()) used everywhere else in this
		// plugin (Overview, the pre-connection gate three lines below, the post-activation redirect).
		// A Site can become connected through paths that never touch this wizard's own Connect step
		// at all (pasting a credential directly on the Settings page is the real one — Overview's
		// disconnected hero's own "Connect FeedCentral" button links there, not here) — when that
		// happens, STEP_CONNECT is left permanently unmarked even though the Site genuinely is
		// connected, so next_incomplete_step() keeps reporting 'connect' forever: every later step
		// still saves and marks correctly (as the real field test observed — Choose News's own
		// checkmark was accurate), but the wizard can never resolve past Connect to reach them,
		// because Connect itself never became true in Setup_State's stored bookkeeping. Reconciling
		// it here, the one place this bookkeeping is actually consulted for navigation, brings
		// Setup_State's stored truth in line with the same ground truth every other consumer already
		// trusts — a one-time, idempotent catch-up, not a new completion criterion.
		if ( $this->is_connected() && ! $this->setup_state->is_complete( Setup_State::STEP_CONNECT ) ) {
			$this->setup_state->mark_complete( Setup_State::STEP_CONNECT );
		}

		$requested = Request_Input::query_text( 'step' ); // Read-only value, validated before use.
		$next_step = $this->setup_state->next_incomplete_step();
		// A requested step is only honored if it is reachable — already complete (safe, idempotent
		// back-navigation, exactly like the progress list's own "done or current" reachability rule
		// below) or genuinely the next one due. Anything further ahead (a locked, future step
		// reached by directly editing the URL rather than by legitimately finishing what comes
		// before it) falls back to the real next incomplete step instead of honoring the request —
		// prerequisites this wizard already requires must not be bypassable this way.
		$step = ( null !== $requested && in_array( $requested, Setup_State::STEP_ORDER, true )
			&& ( $this->setup_state->is_complete( $requested ) || $requested === $next_step ) )
			? $requested
			: $next_step;

		// A step other than Connect is meaningless without a credential — gate it back rather than
		// rendering a form that cannot possibly work (§ pre-connection gating).
		if ( Setup_State::STEP_CONNECT !== $step && ! $this->is_connected() ) {
			$step = Setup_State::STEP_CONNECT;
		}

		Admin_Page::render_admin_css();
		echo '<div class="wrap ncc-wrap ncc-setup">';
		echo '<h1 class="ncc-title"><span class="ncc-brand-dot"></span> ' . esc_html__( 'FeedCentral Setup', 'feedcentral-connector' ) . '</h1>';

		$this->render_progress( $step );
		$this->render_notice();
		$this->render_setup_complete_banner();

		switch ( $step ) {
			case Setup_State::STEP_CHOOSE_NEWS:
				$this->render_choose_news();
				break;
			case Setup_State::STEP_MAP_CATEGORIES:
				$this->render_map_categories();
				break;
			case Setup_State::STEP_PUBLISHING:
				$this->render_publishing();
				break;
			case Setup_State::STEP_AI_MEDIA:
				$this->render_ai_media();
				break;
			case Setup_State::STEP_REVIEW:
				$this->render_review();
				break;
			case Setup_State::STEP_FIRST_SYNC:
				$this->render_first_sync();
				break;
			case Setup_State::STEP_CONNECT:
			default:
				$this->render_connect();
				break;
		}

		echo '</div>';
	}

	/**
	 * Field-Test Issue #5 — widened from a private inline array to a public static method so
	 * Admin_Page::render_overview() can show the real "Next: {label}" step name without
	 * duplicating this map (same "widen for a sibling page to share" precedent already used for
	 * render_admin_css()/render_status_badge()).
	 */
	public static function step_label( $step ) {
		$labels = self::step_labels();
		return isset( $labels[ $step ] ) ? $labels[ $step ] : $step;
	}

	private static function step_labels() {
		return array(
			Setup_State::STEP_CONNECT        => __( 'Connect', 'feedcentral-connector' ),
			Setup_State::STEP_CHOOSE_NEWS    => __( 'Choose News', 'feedcentral-connector' ),
			Setup_State::STEP_MAP_CATEGORIES => __( 'Map Categories', 'feedcentral-connector' ),
			Setup_State::STEP_PUBLISHING     => __( 'Publishing', 'feedcentral-connector' ),
			Setup_State::STEP_AI_MEDIA       => __( 'AI & Media', 'feedcentral-connector' ),
			Setup_State::STEP_REVIEW         => __( 'Review', 'feedcentral-connector' ),
			Setup_State::STEP_FIRST_SYNC     => __( 'First Sync', 'feedcentral-connector' ),
		);
	}

	private function render_progress( $current_step ) {
		$labels = self::step_labels();

		echo '<ol class="ncc-setup-progress">';
		foreach ( Setup_State::STEP_ORDER as $step ) {
			$is_done    = $this->setup_state->is_complete( $step );
			$is_current = ( $step === $current_step );
			// A step is only clickable if it is already complete, or it is the current one — never
			// jump ahead into a step that isn't reachable yet.
			$reachable = $is_done || $is_current;
			$class     = 'ncc-setup-step' . ( $is_current ? ' ncc-setup-step-current' : '' ) . ( $is_done ? ' ncc-setup-step-done' : '' );
			echo '<li class="' . esc_attr( $class ) . '">';
			if ( $reachable ) {
				echo '<a href="' . esc_url( self::page_url( $step ) ) . '">' . ( $is_done ? '&#10003; ' : '' ) . esc_html( $labels[ $step ] ) . '</a>';
			} else {
				echo '<span>' . esc_html( $labels[ $step ] ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ol>';
	}

	private function render_notice() {
		$notice = Request_Input::query_text( 'ncc_setup_notice' ); // Read-only display flag, mapped through notice_for().
		if ( '' === $notice ) {
			return;
		}
		$info   = self::notice_for( $notice );
		echo '<div class="notice notice-' . esc_attr( $info['type'] ) . '"><p>' . esc_html( $info['message'] ) . '</p></div>';
	}

	/**
	 * Maps a wizard notice slug to a user-facing type and message. Pure and slug-only: it never
	 * receives (or echoes) a credential, a connection code or the Connect state value. "success"
	 * is returned ONLY for outcomes that really succeeded — a cooldown, lock or failed sync is
	 * never presented as saved/done.
	 *
	 * @param string $slug
	 * @return array{type:string,message:string} type is success|warning|error.
	 */
	public static function notice_for( $slug ) {
		$messages = array(
			'connected'                     => array( 'success', __( 'Connected to FeedCentral. Continue with the next step.', 'feedcentral-connector' ) ),
			'confirmed'                     => array( 'success', __( 'Saved.', 'feedcentral-connector' ) ),
			Setup_Controller::FIRST_SYNC_SUCCESS  => array( 'success', __( 'First sync finished.', 'feedcentral-connector' ) ),
			Setup_Controller::FIRST_SYNC_PARTIAL  => array( 'warning', __( 'First sync finished, but some articles could not be imported. The rest were imported; the next sync will retry the others. Details are on the Sync page.', 'feedcentral-connector' ) ),
			Setup_Controller::FIRST_SYNC_COOLDOWN => array( 'warning', __( 'A sync was started a moment ago. Nothing new was run — wait about 30 seconds, then press the button again.', 'feedcentral-connector' ) ),
			Setup_Controller::FIRST_SYNC_LOCKED   => array( 'warning', __( 'Another sync is already running. Wait a minute, then press the button again — articles are never imported twice.', 'feedcentral-connector' ) ),
			Setup_Controller::FIRST_SYNC_FAILED   => array( 'error', __( 'The first sync did not complete. No setup progress was lost. Check the connection (Settings > Test Connection), then press the button again; the Sync page shows the reason. Articles are never imported twice.', 'feedcentral-connector' ) ),
			'connect_state_invalid'         => array( 'error', __( 'The connection request could not be verified — it may have expired or been started in another browser session. Click "Connect FeedCentral" to start again.', 'feedcentral-connector' ) ),
			'connect_not_found'             => array( 'error', __( 'FeedCentral did not recognise that connection request. Click "Connect FeedCentral" to start again.', 'feedcentral-connector' ) ),
			'connect_already_used'          => array( 'error', __( 'That connection request was already used. Click "Connect FeedCentral" to start a new one.', 'feedcentral-connector' ) ),
			'connect_expired'               => array( 'error', __( 'The connection request expired. Click "Connect FeedCentral" to start a new one.', 'feedcentral-connector' ) ),
			'connect_unavailable'           => array( 'error', __( 'Could not reach FeedCentral to finish connecting, so nothing was saved. Check that this site can make outbound HTTPS requests, then click "Connect FeedCentral" again.', 'feedcentral-connector' ) ),
			'connect_not_authorized_yet'    => array( 'warning', __( 'FeedCentral has not approved this connection yet. Finish signing in and click Authorize in the FeedCentral window, then press "Finish connecting" again.', 'feedcentral-connector' ) ),
			'connect_no_pending_attempt'    => array( 'error', __( 'There is no connection attempt to finish (it may have expired after 10 minutes). Click "Connect FeedCentral" to start again.', 'feedcentral-connector' ) ),
			'connect_malformed_response'    => array( 'error', __( 'FeedCentral returned an unexpected answer, so nothing was saved. Click "Connect FeedCentral" to try again; if it keeps happening, contact FeedCentral support.', 'feedcentral-connector' ) ),
			'invalid_url'                   => array( 'error', __( 'The FeedCentral address is not valid. Enter a full https:// address and try again.', 'feedcentral-connector' ) ),
			'credential_externally_managed' => array( 'error', __( 'The credential for this site is managed in wp-config.php, so it cannot be changed here.', 'feedcentral-connector' ) ),
			'unauthorized'                  => array( 'error', __( 'You do not have permission to do that.', 'feedcentral-connector' ) ),
			'invalid_nonce'                 => array( 'error', __( 'This page expired. Reload it and try again.', 'feedcentral-connector' ) ),
		);

		if ( isset( $messages[ $slug ] ) ) {
			return array( 'type' => $messages[ $slug ][0], 'message' => $messages[ $slug ][1] );
		}
		if ( false !== strpos( $slug, 'saved' ) ) {
			return array( 'type' => 'success', 'message' => __( 'Saved.', 'feedcentral-connector' ) );
		}
		return array( 'type' => 'error', 'message' => __( 'That did not work — please try again.', 'feedcentral-connector' ) );
	}

	/**
	 * Real field-test follow-up — once every step is complete there is no "next setup step," so a
	 * generic Continue must never keep pointing somewhere (Connect's own Continue hard-coded
	 * STEP_CHOOSE_NEWS, which is exactly the dead/wrong-looking button the field test hit).
	 * Rendered once, right after the progress list, on EVERY step — not only Connect — so
	 * revisiting any already-completed step while the wizard is fully done always offers the same
	 * clear, restrained way out, without replacing that step's own content (§ "the existing
	 * seven-step navigation may remain available for reviewing completed configuration").
	 */
	private function render_setup_complete_banner() {
		if ( ! $this->setup_state->is_setup_complete() ) {
			return;
		}
		echo '<div class="notice notice-success inline"><p><strong>' . esc_html__( 'Setup complete', 'feedcentral-connector' ) . '</strong> — ' . esc_html__( 'FeedCentral is configured and ready.', 'feedcentral-connector' ) . '</p>'
			. '<p><a class="button button-primary" href="' . esc_url( Admin_Page::page_url( Admin_Page::MENU_SLUG ) ) . '">' . esc_html__( 'Back to FeedCentral Overview', 'feedcentral-connector' ) . '</a></p></div>';
	}

	/**
	 * Real field-test regression — Connect's own "Continue" link (the only step whose progression
	 * is a plain <a href>, not a POST-driven redirect) used to hard-code STEP_CHOOSE_NEWS as its
	 * target regardless of actual progress — "current step + 1" by another name. Resolves the real
	 * next incomplete step from Setup_State every time instead, and renders nothing at all once
	 * setup is fully complete (the shared completion banner above already covers that case) rather
	 * than pointing at a step that no longer exists.
	 */
	private function render_continue_to_next_step_button() {
		if ( $this->setup_state->is_setup_complete() ) {
			return;
		}
		$next = $this->setup_state->next_incomplete_step();
		echo '<p><a class="button button-primary" href="' . esc_url( self::page_url( $next ) ) . '">' . esc_html__( 'Continue', 'feedcentral-connector' ) . '</a></p>';
	}

	// ---------------------------------------------------------------- Connect

	private function render_connect() {
		echo '<h2>' . esc_html__( 'Connect FeedCentral', 'feedcentral-connector' ) . '</h2>';

		if ( $this->credential_store->is_externally_managed() ) {
			echo '<p>' . esc_html__( 'Your FeedCentral credential is managed via wp-config.php on this server and is already connected. Continue to the next step.', 'feedcentral-connector' ) . '</p>';
			$this->render_continue_to_next_step_button();
			return;
		}

		if ( $this->is_connected() ) {
			// Real field-test regression — this branch used to fall through into the "connect now"
			// scaffolding below (OAuth button + manual-credential form) even though a credential is
			// already configured, showing both messages at once and making "Connect FeedCentral"
			// look like a required next action it is not. Matches the externally-managed branch's
			// own `return` immediately above. Reconnecting/switching credentials remains available
			// from Settings (Advanced) exactly as before — this only stops it from ALSO rendering
			// here, unrequested, the moment Connect is already satisfied.
			echo '<p>' . esc_html__( 'A FeedCentral credential is already configured.', 'feedcentral-connector' ) . '</p>';
			$this->render_continue_to_next_step_button();
			return;
		}

		echo '<p class="description">' . esc_html__( 'Connect your FeedCentral Portal account — you\'ll sign in (or create an account), choose a Site, and come straight back here, connected.', 'feedcentral-connector' ) . '</p>';

		$oauth_start_url = add_query_arg(
			'_wpnonce',
			wp_create_nonce( 'news_central_connector_setup_oauth_start' ),
			admin_url( 'admin-post.php?action=news_central_connector_setup_oauth_start' )
		);
		echo '<p><a class="button button-primary button-hero" href="' . esc_url( $oauth_start_url ) . '">' . esc_html__( 'Connect FeedCentral', 'feedcentral-connector' ) . '</a></p>';

		$this->render_finish_connecting();

		echo '<details class="ncc-setup-advanced"><summary>' . esc_html__( 'Advanced: enter a credential manually', 'feedcentral-connector' ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'Paste an API Credential from your FeedCentral Portal directly — useful if one-click connection is unavailable from this server.', 'feedcentral-connector' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Settings_Controller::NONCE_ACTION, Settings_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_setup_connect" />';
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row"><label for="ncc_setup_credential">' . esc_html__( 'FeedCentral Credential', 'feedcentral-connector' ) . '</label></th><td>';
		echo '<input type="password" id="ncc_setup_credential" name="credential" class="regular-text" autocomplete="off" value="" placeholder="' . ( '' !== $this->credential_store->get() ? esc_attr__( '(unchanged — leave blank to keep the current credential)', 'feedcentral-connector' ) : '' ) . '" />';
		echo '</td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Connect', 'feedcentral-connector' ) );
		echo '</form>';
		echo '</details>';
	}

	/**
	 * FC-I-279 — while a one-click attempt is in flight, offer to finish it from here (the Portal tells the customer to do this when it
	 * cannot send the browser back, e.g. a WordPress Address on another domain). The form carries only a nonce; the verifier stays on
	 * this server and is redeemed over the plugin's own HTTPS call.
	 */
	private function render_finish_connecting() {
		if ( ! ( new Connect_State() )->has_pending_attempt() ) {
			return;
		}

		echo '<div class="ncc-setup-finish">';
		echo '<p class="description">' . esc_html__( 'Already approved the connection in FeedCentral but were not brought back here? Finish connecting now (within 10 minutes of clicking "Connect FeedCentral").', 'feedcentral-connector' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Admin_Controller::OAUTH_FINISH_NONCE_ACTION, Admin_Controller::OAUTH_FINISH_NONCE_FIELD );
		echo '<input type="hidden" name="action" value="' . esc_attr( Admin_Controller::OAUTH_FINISH_ACTION ) . '" />';
		submit_button( __( 'Finish connecting', 'feedcentral-connector' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '</div>';
	}

	// ---------------------------------------------------------------- Choose News

	private function render_choose_news() {
		echo '<h2>' . esc_html__( 'Choose News', 'feedcentral-connector' ) . '</h2>';

		$client   = new Central_Client( $this->transport, $this->settings->effective_base_url(), $this->credential_store->get() );
		$taxonomy = $client->taxonomy();
		if ( Central_Result::TAXONOMY_LOADED !== $taxonomy->outcome() ) {
			echo '<p>' . esc_html__( 'FeedCentral could not be reached right now — please try again shortly.', 'feedcentral-connector' ) . '</p>';
			return;
		}

		$subscriptions_result = $client->subscriptions();
		$subscribed_keys      = ( Central_Result::SUBSCRIPTIONS_LOADED === $subscriptions_result->outcome() ) ? $subscriptions_result->category_keys() : array();

		$items = $taxonomy->taxonomy_items();
		if ( empty( $items ) ) {
			echo '<p>' . esc_html__( 'FeedCentral has no topics configured yet.', 'feedcentral-connector' ) . '</p>';
			return;
		}

		echo '<p class="description">' . esc_html__( 'Choose which FeedCentral topics you want delivered to this site. You can change this any time from News Selection.', 'feedcentral-connector' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Subscription_Controller::NONCE_ACTION, Subscription_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_setup_choose_news" />';
		// P0 fix — deliberately NEVER sends Subscription_Controller::MAPPING_FIELD_PRESENT: this
		// step only ever selects topics, never renders a mapping control, so resubmitting it
		// (browser back, revisiting an already-complete step, changing the topic selection) must
		// never touch any topic's existing category mapping — see that constant's own doc comment.
		foreach ( $items as $item ) {
			$key   = $item['key'];
			$field = 'ncc_setup_topic_' . sanitize_html_class( $key );
			echo '<p><label><input type="checkbox" id="' . esc_attr( $field ) . '" name="category_keys[]" value="' . esc_attr( $key ) . '"' . checked( in_array( $key, $subscribed_keys, true ), true, false ) . ' /> ' . esc_html( $item['displayName'] ) . '</label></p>';
		}
		submit_button( __( 'Continue', 'feedcentral-connector' ) );
		echo '</form>';
	}

	// ---------------------------------------------------------------- Map Categories

	private function render_map_categories() {
		echo '<h2>' . esc_html__( 'Map Categories', 'feedcentral-connector' ) . '</h2>';

		$client               = new Central_Client( $this->transport, $this->settings->effective_base_url(), $this->credential_store->get() );
		$subscriptions_result = $client->subscriptions();
		$subscribed_keys      = ( Central_Result::SUBSCRIPTIONS_LOADED === $subscriptions_result->outcome() ) ? $subscriptions_result->category_keys() : array();

		if ( empty( $subscribed_keys ) ) {
			echo '<p>' . esc_html__( 'No topics are selected yet.', 'feedcentral-connector' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( self::page_url( Setup_State::STEP_CHOOSE_NEWS ) ) . '">' . esc_html__( 'Choose News', 'feedcentral-connector' ) . '</a></p>';
			return;
		}

		$taxonomy   = $client->taxonomy();
		$labels     = array();
		if ( Central_Result::TAXONOMY_LOADED === $taxonomy->outcome() ) {
			foreach ( $taxonomy->taxonomy_items() as $item ) {
				$labels[ $item['key'] ] = $item['displayName'];
			}
		}

		$wp_categories = get_categories( array( 'hide_empty' => false ) );

		echo '<p class="description">' . esc_html__( 'Map each chosen topic to one or more WordPress categories. You can leave a topic unmapped for now and configure it later from News Selection — new articles for an unmapped topic simply will not publish until it is mapped.', 'feedcentral-connector' ) . '</p>';

		if ( ! empty( $wp_categories ) ) {
			// Real field-test follow-up — mapping is genuinely one-topic-to-many-categories by
			// design (Category_Mapping_Store's own doc comment; Article_Materializer assigns every
			// resolved id via wp_set_post_categories()), so the fix is not to force one dropdown per
			// topic — it is to replace the raw <select multiple> (Ctrl/Cmd-click, no visual summary)
			// with the SAME compact, accessible multi-select combobox the News/Subscriptions page
			// already uses for this identical relationship, rather than inventing a second control.
			Admin_Page::render_topic_mapping_assets();
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Subscription_Controller::NONCE_ACTION, Subscription_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_setup_map_categories" />';
		// P0 fix — this form DOES render a mapping control for every subscribed topic below, so it
		// is the one that must tell Subscription_Controller::handle_save() to actually apply
		// mapping changes (see Subscription_Controller::MAPPING_FIELD_PRESENT's own doc comment).
		echo '<input type="hidden" name="' . esc_attr( Subscription_Controller::MAPPING_FIELD_PRESENT ) . '" value="1" />';
		// Carry the already-chosen subscription set forward — Subscription_Controller::handle_save()
		// is a full replace; omitting these would silently unsubscribe everything.
		foreach ( $subscribed_keys as $key ) {
			echo '<input type="hidden" name="category_keys[]" value="' . esc_attr( $key ) . '" />';
		}

		foreach ( $subscribed_keys as $key ) {
			$label      = isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
			$mapped_ids = $this->mapping_store->get_for_key( $key );
			echo '<p><strong>' . esc_html( $label ) . '</strong><br />';
			if ( empty( $wp_categories ) ) {
				echo esc_html__( 'No WordPress categories exist yet.', 'feedcentral-connector' );
			} else {
				Admin_Page::render_topic_mapping_control( $key, $wp_categories, $mapped_ids, true );
			}
			echo '</p>';
		}

		submit_button( __( 'Continue', 'feedcentral-connector' ) );
		echo '</form>';
	}

	// ---------------------------------------------------------------- Publishing / Schedule

	private function render_publishing() {
		echo '<h2>' . esc_html__( 'Publishing & Schedule', 'feedcentral-connector' ) . '</h2>';

		$mode          = $this->publishing_settings->mode();
		$interval      = $this->sync_settings->interval();
		$max_new       = $this->sync_settings->max_new_articles_per_run();
		$eligible      = Post_Author_Settings::eligible_users();
		$configured_id = $this->post_author_settings->configured_user_id();
		// Fresh-install preferred behavior: if nothing is configured yet, preselect the current
		// interactive Setup user IF they are an eligible author — never relies on this ambient
		// value at materialization time, only as this form's own initial selection; whatever the
		// admin submits becomes the new explicit stored choice.
		$preselect_id  = null !== $configured_id ? $configured_id : ( Post_Author_Settings::is_eligible( get_current_user_id() ) ? get_current_user_id() : null );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( \NewsCentralConnector\Sync\Sync_Settings_Controller::NONCE_ACTION, \NewsCentralConnector\Sync\Sync_Settings_Controller::NONCE_FIELD );
		wp_nonce_field( \NewsCentralConnector\Publishing\Publishing_Settings_Controller::NONCE_ACTION, \NewsCentralConnector\Publishing\Publishing_Settings_Controller::NONCE_FIELD );
		wp_nonce_field( \NewsCentralConnector\Publishing\Post_Author_Settings_Controller::NONCE_ACTION, \NewsCentralConnector\Publishing\Post_Author_Settings_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_setup_publishing" />';

		echo '<h3>' . esc_html__( 'New articles', 'feedcentral-connector' ) . '</h3>';
		echo '<p><label><input type="radio" name="publishing_mode" value="' . esc_attr( Publishing_Mode::AUTO_PUBLISH ) . '"' . checked( Publishing_Mode::AUTO_PUBLISH, $mode, false ) . ' /> ' . esc_html__( 'Auto Publish', 'feedcentral-connector' ) . '</label></p>';
		echo '<p><label><input type="radio" name="publishing_mode" value="' . esc_attr( Publishing_Mode::PENDING_REVIEW ) . '"' . checked( Publishing_Mode::PENDING_REVIEW, $mode, false ) . ' /> ' . esc_html__( 'Pending Review', 'feedcentral-connector' ) . '</label></p>';
		echo '<p><label><input type="radio" name="publishing_mode" value="' . esc_attr( Publishing_Mode::DRAFT ) . '"' . checked( Publishing_Mode::DRAFT, $mode, false ) . ' /> ' . esc_html__( 'Draft', 'feedcentral-connector' ) . '</label></p>';

		echo '<h3>' . esc_html__( 'Post author', 'feedcentral-connector' ) . '</h3>';
		if ( empty( $eligible ) ) {
			echo '<p>' . esc_html__( 'No eligible WordPress user was found — FeedCentral will use a safe WordPress default until one exists.', 'feedcentral-connector' ) . '</p>';
		} else {
			echo '<p><select name="post_author_id">';
			foreach ( $eligible as $user ) {
				echo '<option value="' . esc_attr( $user->ID ) . '"' . selected( (int) $user->ID, (int) $preselect_id, false ) . '>' . esc_html( $user->display_name ) . '</option>';
			}
			echo '</select></p>';
		}
		echo '<p class="description">' . esc_html__( 'FeedCentral articles will be created under this WordPress user, for both scheduled and manual sync. Changing this later never changes the author of articles already imported.', 'feedcentral-connector' ) . '</p>';

		echo '<h3>' . esc_html__( 'Sync schedule', 'feedcentral-connector' ) . '</h3>';
		echo '<p><select name="sync_interval">';
		$labels = array(
			Sync_Settings::INTERVAL_MANUAL           => __( 'Manual only', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_15_MINUTES => __( 'Every 15 minutes', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_30_MINUTES => __( 'Every 30 minutes', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_HOURLY           => __( 'Hourly', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_2_HOURS    => __( 'Every 2 hours', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_6_HOURS    => __( 'Every 6 hours', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_12_HOURS   => __( 'Every 12 hours', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_DAILY            => __( 'Daily', 'feedcentral-connector' ),
		);
		foreach ( $labels as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $value, $interval, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label>' . esc_html__( 'Maximum new articles per sync run:', 'feedcentral-connector' ) . ' <input type="number" name="max_new_articles_per_run" min="1" max="' . esc_attr( Sync_Settings::MAX_NEW_ARTICLES_CEILING ) . '" value="' . esc_attr( $max_new ) . '" class="small-text" /></label></p>';

		submit_button( __( 'Continue', 'feedcentral-connector' ) );
		echo '</form>';
	}

	// ---------------------------------------------------------------- AI & Media

	private function render_ai_media() {
		echo '<h2>' . esc_html__( 'AI & Media', 'feedcentral-connector' ) . '</h2>';

		$mode = $this->media_settings->mode();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( \NewsCentralConnector\Media\Media_Settings_Controller::NONCE_ACTION, \NewsCentralConnector\Media\Media_Settings_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_setup_media" />';

		echo '<h3>' . esc_html__( 'Article images', 'feedcentral-connector' ) . '</h3>';
		echo '<p><label><input type="radio" name="media_mode" value="' . esc_attr( Media_Mode::EXTERNAL ) . '"' . checked( Media_Mode::EXTERNAL, $mode, false ) . ' /> ' . esc_html__( 'External — reference the source image URL only; no image is downloaded.', 'feedcentral-connector' ) . '</label></p>';
		echo '<p><label><input type="radio" name="media_mode" value="' . esc_attr( Media_Mode::LOCALIZED ) . '"' . checked( Media_Mode::LOCALIZED, $mode, false ) . ' /> ' . esc_html__( 'Localized — download and host images in your Media Library (the default for new installations).', 'feedcentral-connector' ) . '</label></p>';

		echo '<h3>' . esc_html__( 'AI content', 'feedcentral-connector' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'AI-rewritten article text and AI-generated images, when available, are controlled by your FeedCentral Plan — see AI Usage / AI Images after setup for current status. There is nothing to configure here.', 'feedcentral-connector' ) . '</p>';

		submit_button( __( 'Continue', 'feedcentral-connector' ) );
		echo '</form>';
	}

	// ---------------------------------------------------------------- Review / Ready

	private function render_review() {
		echo '<h2>' . esc_html__( 'Review', 'feedcentral-connector' ) . '</h2>';

		$this->render_review_trial_notice();

		$mode          = Publishing_Mode::AUTO_PUBLISH === $this->publishing_settings->mode() ? __( 'Auto Publish', 'feedcentral-connector' )
			: ( Publishing_Mode::PENDING_REVIEW === $this->publishing_settings->mode() ? __( 'Pending Review', 'feedcentral-connector' ) : __( 'Draft', 'feedcentral-connector' ) );
		$author_id     = $this->post_author_settings->configured_user_id();
		$author_name   = null !== $author_id ? get_userdata( $author_id ) : false;
		$media_mode    = Media_Mode::LOCALIZED === $this->media_settings->mode() ? __( 'Localized', 'feedcentral-connector' ) : __( 'External', 'feedcentral-connector' );

		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Connection', 'feedcentral-connector' ) . '</th><td>' . ( $this->is_connected() ? esc_html__( 'Connected', 'feedcentral-connector' ) : esc_html__( 'Not connected', 'feedcentral-connector' ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Publishing Policy', 'feedcentral-connector' ) . '</th><td>' . esc_html( $mode ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Post Author', 'feedcentral-connector' ) . '</th><td>' . esc_html( $author_name ? $author_name->display_name : __( 'Not yet selected', 'feedcentral-connector' ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Media mode', 'feedcentral-connector' ) . '</th><td>' . esc_html( $media_mode ) . '</td></tr>';
		echo '</tbody></table>';

		echo '<p><a class="button" href="' . esc_url( self::page_url( Setup_State::STEP_CHOOSE_NEWS ) ) . '">' . esc_html__( 'Review News Selection', 'feedcentral-connector' ) . '</a></p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Setup_Controller::NONCE_ACTION_REVIEW, Setup_Controller::NONCE_FIELD_REVIEW );
		echo '<input type="hidden" name="action" value="news_central_connector_setup_review" />';
		submit_button( __( 'Looks good — continue', 'feedcentral-connector' ) );
		echo '</form>';
	}

	/**
	 * Wave 3 — a single bounded live GET /api/v1/trial, same "read-only, fails silently on any
	 * non-success outcome" discipline as Admin_Page::render_overview_trial_card(). A brand new
	 * connection redeemed via the one-click flow (SiteConnectionAuthorizationService::RedeemAsync)
	 * starts a Trial as a side effect of THAT redemption, before Setup ever reaches this step — so
	 * by the time an admin sees Review, the Trial (if any) already exists; this only surfaces it.
	 */
	private function render_review_trial_notice() {
		if ( ! $this->is_connected() ) {
			return;
		}

		$client = new Central_Client( $this->transport, $this->settings->effective_base_url(), $this->credential_store->get() );
		$result = $client->trial();
		if ( Central_Result::TRIAL_LOADED !== $result->outcome() ) {
			return;
		}

		$data = $result->trial();
		if ( empty( $data['isInTrial'] ) ) {
			return;
		}

		echo '<div class="notice notice-info inline"><p>' . esc_html(
			sprintf(
				/* translators: %d: number of days remaining in the evaluation Trial */
				_n( 'This site is on a FeedCentral Evaluation Trial — %d day remaining.', 'This site is on a FeedCentral Evaluation Trial — %d days remaining.', (int) $data['daysRemaining'], 'feedcentral-connector' ),
				(int) $data['daysRemaining']
			)
		) . '</p></div>';
	}

	// ---------------------------------------------------------------- First Sync

	private function render_first_sync() {
		echo '<h2>' . esc_html__( 'Start First Sync', 'feedcentral-connector' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'FeedCentral only ever delivers recent articles (not your provider\'s entire history) — the first run may take a few sync cycles to reach today\'s articles if there is a backlog to walk through; that is expected, not a failure.', 'feedcentral-connector' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Sync_Now_Controller::NONCE_ACTION, Sync_Now_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_setup_first_sync" />';
		$retry = ! $this->setup_state->is_complete( Setup_State::STEP_FIRST_SYNC ) && 0 === strpos( Request_Input::query_text( 'ncc_setup_notice' ), 'first_sync_' ); // Read-only display flag.
		submit_button( $retry ? __( 'Try First Sync Again', 'feedcentral-connector' ) : __( 'Start First Sync', 'feedcentral-connector' ), 'primary' );
		echo '</form>';

		if ( $this->setup_state->is_complete( Setup_State::STEP_FIRST_SYNC ) ) {
			// Real field-test follow-up — the "Setup is complete... Go to Overview" line that used
			// to live here is now the shared completion banner rendered once, above, for every step
			// (not just this one) once the whole wizard is done — keeping it here too would just be
			// the same message twice on this one page.
			$this->render_first_sync_result();
		}
	}

	/**
	 * First Sync UX — a genuinely zero-article run (still walking through a stale backlog, cursor
	 * budget exhausted before reaching current articles) is a normal, expected "Catching up" state,
	 * never presented as a failure. Reads the exact same already-persisted Sync_Cursor_Store state
	 * the Sync page itself renders — no second sync-status source invented for this wizard.
	 */
	private function render_first_sync_result() {
		$state = ( new Sync_Cursor_Store() )->state();

		if ( null === $state['last_outcome'] ) {
			return;
		}

		if ( in_array( $state['last_outcome'], array( Sync_Cursor_Store::OUTCOME_SUCCESS, Sync_Cursor_Store::OUTCOME_PARTIAL_FAILURE ), true )
			&& null !== $state['last_counts'] ) {
			$created = (int) $state['last_counts']['created'];
			$pages   = (int) $state['last_counts']['pages'];
			$trial_exhausted = $this->trial_allowance_used_up();
			if ( 0 === $created && $trial_exhausted ) {
				echo '<div class="notice notice-success inline"><p>' . esc_html__( 'First sync finished — no new article was added because today\'s Evaluation Trial allowance was already used.', 'feedcentral-connector' ) . '</p></div>';
				$this->render_trial_daily_limit_note();
				return;
			}
			if ( 0 === $created && $pages >= Sync_Controller::MAX_PAGES_PER_RUN ) {
				echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Catching up — FeedCentral is still working through recent articles and has not reached today\'s content yet. This is expected on a first sync with a larger backlog; the next sync run (manual or scheduled) will continue automatically.', 'feedcentral-connector' ) . '</p></div>';
				return;
			}
			$partial = Sync_Cursor_Store::OUTCOME_PARTIAL_FAILURE === $state['last_outcome'];
			echo '<div class="notice ' . ( $partial ? 'notice-warning' : 'notice-success' ) . ' inline"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of articles created */
					$partial ? __( 'First sync partly complete — %d article(s) created; some others could not be imported yet (see the Sync page).', 'feedcentral-connector' ) : __( 'First sync complete — %d article(s) created.', 'feedcentral-connector' ),
					$created
				)
			) . '</p></div>';
			$this->render_trial_daily_limit_note();
			return;
		}

		if ( Sync_Cursor_Store::OUTCOME_NOT_CONFIGURED === $state['last_outcome'] ) {
			return; // Connect step already gates this — nothing new to say here.
		}

		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The first sync did not complete cleanly — see the Sync page for details. You can retry from there at any time.', 'feedcentral-connector' ) . '</p></div>';
	}

	/**
	 * Evaluation Trial daily-limit explanation after a first sync: when today's Trial allowance is
	 * already used up, say so — otherwise "1 article created" reads like a malfunction. Same bounded,
	 * silent-on-failure GET /api/v1/trial as the Review step; renders nothing unless the Site is in
	 * a Trial and the response reports no allowance left today.
	 */
	/** @var array|null|false Per-request memo of trial_data_with_no_allowance_left() (false = not looked up yet). */
	private $no_allowance_memo = false;

	private function trial_data_with_no_allowance_left() {
		if ( false === $this->no_allowance_memo ) {
			$this->no_allowance_memo = $this->lookup_trial_with_no_allowance_left();
		}
		return $this->no_allowance_memo;
	}

	private function lookup_trial_with_no_allowance_left() {
		if ( ! $this->is_connected() ) {
			return null;
		}
		$client = new Central_Client( $this->transport, $this->settings->effective_base_url(), $this->credential_store->get() );
		$result = $client->trial();
		if ( Central_Result::TRIAL_LOADED !== $result->outcome() ) {
			return null;
		}
		$data = $result->trial();
		if ( empty( $data['isInTrial'] ) || ! isset( $data['remainingToday'] ) || (int) $data['remainingToday'] > 0 ) {
			return null;
		}
		return $data;
	}

	private function trial_allowance_used_up() {
		return null !== $this->trial_data_with_no_allowance_left();
	}

	private function render_trial_daily_limit_note() {
		$data = $this->trial_data_with_no_allowance_left();
		if ( null === $data ) {
			return;
		}
		$limit = isset( $data['dailyLimit'] ) ? (int) $data['dailyLimit'] : 0;
		echo '<div class="notice notice-info inline"><p>' . esc_html(
			sprintf(
				/* translators: %d: the Evaluation Trial's daily article limit */
				_n( 'Your Evaluation Trial delivers %d article per day and today\'s article has been delivered. More articles arrive automatically on the following days of the Trial.', 'Your Evaluation Trial delivers %d articles per day and today\'s articles have been delivered. More articles arrive automatically on the following days of the Trial.', max( 1, $limit ), 'feedcentral-connector' ),
				max( 1, $limit )
			)
		) . '</p></div>';
	}

}
