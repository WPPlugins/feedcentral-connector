<?php
/**
 * Wires the admin-post.php actions to their controllers and redirects back to the RELEVANT page
 * (W16 — six focused pages now exist, not one; each action redirects to the page it actually
 * belongs to) with a safe result flag. This is the only class that touches WordPress's
 * action-hook registry for admin POST handling — every other controller stays hook-free and
 * directly unit-testable.
 */

namespace NewsCentralConnector\Admin;

use NewsCentralConnector\Api\Http_Transport;
use NewsCentralConnector\Api\Portal_Connect_Client;
use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Installation_Identity;
use NewsCentralConnector\Config\Settings;
use NewsCentralConnector\Lifecycle\Activation;
use NewsCentralConnector\Mapping\Category_Mapping_Store;
use NewsCentralConnector\Media\Media_Retry_Controller;
use NewsCentralConnector\Media\Media_Settings_Controller;
use NewsCentralConnector\Publishing\Post_Author_Settings_Controller;
use NewsCentralConnector\Publishing\Publishing_Settings_Controller;
use NewsCentralConnector\RightsEvidence\Rights_Evidence_Review_Controller;
use NewsCentralConnector\Setup\Connect_State;
use NewsCentralConnector\Setup\Setup_Controller;
use NewsCentralConnector\Setup\Setup_Page;
use NewsCentralConnector\Setup\Setup_State;
use NewsCentralConnector\Sync\Cron_Controller;
use NewsCentralConnector\Sync\Sync_Controller;
use NewsCentralConnector\Sync\Sync_Settings_Controller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin_Controller {

	/** FC-I-279 "Finish connecting" form (Setup > Connect). */
	const OAUTH_FINISH_ACTION       = 'news_central_connector_setup_oauth_finish';
	const OAUTH_FINISH_NONCE_ACTION = 'news_central_connector_setup_oauth_finish';
	const OAUTH_FINISH_NONCE_FIELD  = '_ncc_finish_nonce';

	/** @var Settings_Controller */
	private $settings_controller;

	/** @var Connection_Test_Controller */
	private $connection_test_controller;

	/** @var Subscription_Controller */
	private $subscription_controller;

	/** @var Sync_Now_Controller */
	private $sync_now_controller;

	/** @var Media_Settings_Controller */
	private $media_settings_controller;

	/** @var Publishing_Settings_Controller */
	private $publishing_settings_controller;

	/** @var Post_Author_Settings_Controller */
	private $post_author_settings_controller;

	/** @var Cron_Controller */
	private $cron_controller;

	/** @var Media_Retry_Controller */
	private $media_retry_controller;

	/** @var Rights_Evidence_Review_Controller */
	private $rights_evidence_review_controller;

	/** @var Sync_Settings_Controller */
	private $sync_settings_controller;

	/** @var Admin_Page */
	private $admin_page;

	/** @var Setup_Controller */
	private $setup_controller;

	/** @var Setup_Page */
	private $setup_page;

	/** @var Settings */
	private $settings;

	/** @var Http_Transport */
	private $transport;

	/** @var Connect_State */
	private $connect_state;

	public function __construct( Settings $settings, Credential_Store $credential_store, Http_Transport $transport, Category_Mapping_Store $mapping_store ) {
		$this->settings                   = $settings;
		$this->transport                  = $transport;
		$this->connect_state              = new Connect_State();
		$this->settings_controller        = new Settings_Controller( $settings, $credential_store );
		$this->connection_test_controller = new Connection_Test_Controller( $transport, $settings, $credential_store, new Installation_Identity() );
		$this->subscription_controller    = new Subscription_Controller( $settings, $credential_store, $transport, $mapping_store );
		$this->sync_now_controller        = new Sync_Now_Controller( new Sync_Controller( $settings, $credential_store, $transport, $mapping_store ) );
		$this->media_settings_controller  = new Media_Settings_Controller();
		$this->publishing_settings_controller = new Publishing_Settings_Controller();
		$this->post_author_settings_controller = new Post_Author_Settings_Controller();
		$this->sync_settings_controller    = new Sync_Settings_Controller();
		$this->cron_controller            = new Cron_Controller();
		$this->media_retry_controller     = new Media_Retry_Controller();
		$this->rights_evidence_review_controller = new Rights_Evidence_Review_Controller();
		$this->admin_page                 = new Admin_Page( $settings, $credential_store, $transport, $mapping_store );
		// Onboarding wave — every wizard step reuses these SAME controller instances, never a
		// second, parallel set — see class-setup-controller.php's own doc comment.
		$this->setup_controller           = new Setup_Controller(
			$this->settings_controller,
			$this->subscription_controller,
			$this->sync_settings_controller,
			$this->publishing_settings_controller,
			$this->post_author_settings_controller,
			$this->media_settings_controller,
			$this->sync_now_controller
		);
		$this->setup_page                 = new Setup_Page( $settings, $credential_store, $transport, $mapping_store );
	}

	public function register_hooks() {
		add_action( 'admin_menu', array( $this->admin_page, 'register_menu' ) );
		add_action( 'admin_menu', array( $this, 'register_setup_menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_to_setup' ) );
		add_action( 'admin_post_news_central_connector_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_news_central_connector_remove_credential', array( $this, 'handle_remove_credential' ) );
		add_action( 'admin_post_news_central_connector_test_connection', array( $this, 'handle_test_connection' ) );
		add_action( 'admin_post_news_central_connector_save_subscriptions', array( $this, 'handle_save_subscriptions' ) );
		add_action( 'admin_post_news_central_connector_sync_now', array( $this, 'handle_sync_now' ) );
		add_action( 'admin_post_news_central_connector_save_media_settings', array( $this, 'handle_save_media_settings' ) );
		add_action( 'admin_post_news_central_connector_save_publishing_settings', array( $this, 'handle_save_publishing_settings' ) );
		add_action( 'admin_post_news_central_connector_save_post_author', array( $this, 'handle_save_post_author' ) );
		add_action( 'admin_post_news_central_connector_save_sync_settings', array( $this, 'handle_save_sync_settings' ) );
		add_action( 'admin_post_news_central_connector_repair_schedule', array( $this, 'handle_repair_schedule' ) );
		add_action( 'admin_post_news_central_connector_media_retry', array( $this, 'handle_media_retry' ) );
		add_action( 'admin_post_news_central_connector_rights_evidence_review', array( $this, 'handle_rights_evidence_review' ) );
		add_action( 'admin_post_news_central_connector_setup_connect', array( $this, 'handle_setup_connect' ) );
		add_action( 'admin_post_news_central_connector_setup_choose_news', array( $this, 'handle_setup_choose_news' ) );
		add_action( 'admin_post_news_central_connector_setup_map_categories', array( $this, 'handle_setup_map_categories' ) );
		add_action( 'admin_post_news_central_connector_setup_publishing', array( $this, 'handle_setup_publishing' ) );
		add_action( 'admin_post_news_central_connector_setup_media', array( $this, 'handle_setup_media' ) );
		add_action( 'admin_post_news_central_connector_setup_review', array( $this, 'handle_setup_review' ) );
		add_action( 'admin_post_news_central_connector_setup_first_sync', array( $this, 'handle_setup_first_sync' ) );
		add_action( 'admin_post_news_central_connector_setup_oauth_start', array( $this, 'handle_setup_oauth_start' ) );
		add_action( 'admin_post_news_central_connector_setup_oauth_callback', array( $this, 'handle_setup_oauth_callback' ) );
		add_action( 'admin_post_' . self::OAUTH_FINISH_ACTION, array( $this, 'handle_setup_oauth_finish' ) );
	}

	/**
	 * Hidden — reachable only via its own URL (Setup_Page::page_url()), never a visible nav item; a completed install has no reason to see "Setup" in its sidebar.
	 * Parent 'options.php' (core's own hidden-page parent) rather than null: a null parent leaves the admin page title undefined and triggers a PHP 8.1+ deprecation in wp-admin/admin-header.php.
	 */
	public function register_setup_menu() {
		add_submenu_page( 'options.php', __( 'FeedCentral Setup', 'feedcentral-connector' ), __( 'FeedCentral Setup', 'feedcentral-connector' ), 'manage_options', Setup_Page::SLUG, array( $this->setup_page, 'render' ) );
	}

	/**
	 * Field-Test Issue #4 — the actual, verified-live root cause: this consumption side of the
	 * one-time post-activation redirect had ZERO test coverage of its own (only the ARM side, in
	 * Activation::activate(), was ever unit-tested — see ActivationTest.php's own pre-existing
	 * tests) precisely because it used to call wp_safe_redirect()+exit directly, which a PHP unit
	 * test cannot exercise without terminating the test process itself. Proven via a real,
	 * browser-equivalent HTTP activation flow (login → activate → follow WordPress's own
	 * activation redirect → observe this hook's OWN redirect) that the mechanism DID technically
	 * fire — but to the wrong destination: the hidden, wizard-only Setup_Page, bypassing the
	 * ALREADY-EXISTING state machine on the real canonical main page (Admin_Page::MENU_SLUG,
	 * "Overview") that render_overview() already implements (connect-hero for an unconnected
	 * install, a "Continue Setup" nudge for a connected-but-incomplete one, the real dashboard
	 * otherwise — see that method). Per the owner's own explicit product decision: land on the
	 * MAIN page and let its existing state machine decide what the administrator sees, never a
	 * second, competing "this is the true home" destination.
	 *
	 * Split into a pure decision method (resolve_post_activation_redirect_url(), directly
	 * unit-testable, no exit) and this thin hook wrapper (untestable by nature, kept as small as
	 * possible) — the same "hook methods stay hook-free elsewhere in this class" discipline this
	 * class's own doc comment already establishes, now applied to admin_init too.
	 */
	public function maybe_redirect_to_setup() {
		$url = $this->resolve_post_activation_redirect_url();
		if ( null === $url ) {
			return;
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Field-Test Issue #4 — pure(ish) redirect-target resolution: reads and unconditionally
	 * consumes Activation::OPTION_REDIRECT_FLAG (armed only for a genuinely fresh, single-site,
	 * interactive activation — see class-activation.php), then returns the destination URL only
	 * for a legitimate interactive wp-admin request where browser navigation is appropriate —
	 * null for every other context (AJAX, cron, WP-CLI, insufficient capability). The flag is
	 * deleted unconditionally on the very first call that sees it, whether or not a redirect
	 * actually happens, so it can never fire twice and never leaves a sticky flag behind.
	 *
	 * @return string|null The canonical main FeedCentral page URL to redirect to, or null.
	 */
	public function resolve_post_activation_redirect_url() {
		if ( ! get_option( Activation::OPTION_REDIRECT_FLAG, false ) ) {
			return null;
		}
		delete_option( Activation::OPTION_REDIRECT_FLAG );

		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ! current_user_can( 'manage_options' ) ) {
			return null;
		}

		return Admin_Page::page_url( Admin_Page::MENU_SLUG );
	}

	public function handle_save_settings() {
		$result = $this->settings_controller->handle_save( Request_Input::post( Settings_Controller::NONCE_FIELD, Settings_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( Admin_Page::SETTINGS_SLUG, $result->outcome() );
	}

	public function handle_remove_credential() {
		$result = $this->settings_controller->handle_remove_credential( Request_Input::post( Settings_Controller::NONCE_FIELD, Settings_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( Admin_Page::SETTINGS_SLUG, $result->outcome() );
	}

	public function handle_test_connection() {
		$this->connection_test_controller->run( Request_Input::post( Connection_Test_Controller::NONCE_FIELD, Connection_Test_Controller::NONCE_ACTION ) );
		$this->redirect_to( Admin_Page::SETTINGS_SLUG );
	}

	public function handle_save_subscriptions() {
		$result = $this->subscription_controller->handle_save( Request_Input::post( Subscription_Controller::NONCE_FIELD, Subscription_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( Admin_Page::SUBSCRIPTIONS_SLUG, 'subscriptions_' . $result->outcome() );
	}

	public function handle_sync_now() {
		$result = $this->sync_now_controller->run( Request_Input::post( Sync_Now_Controller::NONCE_FIELD, Sync_Now_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( Admin_Page::SYNC_SLUG, null === $result ? 'sync_unauthorized' : ( 'sync_' . $result['outcome'] ) );
	}

	/**
	 * Real-dynamic-audit finding — this and the two methods below used to hard-code
	 * Admin_Page::SETTINGS_SLUG regardless of which page the form actually lives on, so saving
	 * Media Settings/Publishing Policy/Post Author redirected the admin to the unrelated Settings
	 * page instead of back to the Media/Sync page the form is on (see this class's own doc comment:
	 * "redirects to the page it actually belongs to"). Extracted as a plain (slug, notice) pair —
	 * no wp_redirect()/exit() — so the target page is directly testable: this suite runs
	 * single-process (tests/run-tests.php), and exit() inside a test would kill the whole run,
	 * same reasoning as AdminControllerOauthPayloadTest's own precedent.
	 */
	public function intended_redirect_for_save_media_settings( array $post_data ) {
		$result = $this->media_settings_controller->handle_save( $post_data );
		return array( Admin_Page::MEDIA_SLUG, $result->outcome() );
	}

	public function intended_redirect_for_save_publishing_settings( array $post_data ) {
		$result = $this->publishing_settings_controller->handle_save( $post_data );
		return array( Admin_Page::SYNC_SLUG, $result->outcome() );
	}

	public function intended_redirect_for_save_post_author( array $post_data ) {
		$result = $this->post_author_settings_controller->handle_save( $post_data );
		return array( Admin_Page::SYNC_SLUG, $result->outcome() );
	}

	public function handle_save_media_settings() {
		list( $slug, $notice ) = $this->intended_redirect_for_save_media_settings( Request_Input::post( Media_Settings_Controller::NONCE_FIELD, Media_Settings_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( $slug, $notice );
	}

	public function handle_save_publishing_settings() {
		list( $slug, $notice ) = $this->intended_redirect_for_save_publishing_settings( Request_Input::post( Publishing_Settings_Controller::NONCE_FIELD, Publishing_Settings_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( $slug, $notice );
	}

	public function handle_save_post_author() {
		list( $slug, $notice ) = $this->intended_redirect_for_save_post_author( Request_Input::post( Post_Author_Settings_Controller::NONCE_FIELD, Post_Author_Settings_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( $slug, $notice );
	}

	public function handle_save_sync_settings() {
		$result = $this->sync_settings_controller->handle_save( Request_Input::post( Sync_Settings_Controller::NONCE_FIELD, Sync_Settings_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( Admin_Page::SYNC_SLUG, $result->outcome() );
	}

	public function handle_repair_schedule() {
		$result = $this->cron_controller->repair( Request_Input::post( Cron_Controller::NONCE_FIELD, Cron_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( Admin_Page::SYNC_SLUG, $result );
	}

	public function handle_media_retry() {
		$result = $this->media_retry_controller->retry( Request_Input::post( Media_Retry_Controller::NONCE_FIELD, Media_Retry_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( Admin_Page::MEDIA_SLUG, $result );
	}

	public function handle_rights_evidence_review() {
		$result = $this->rights_evidence_review_controller->set_reviewed( Request_Input::post( Rights_Evidence_Review_Controller::NONCE_FIELD, Rights_Evidence_Review_Controller::NONCE_ACTION ) );
		$this->redirect_with_notice( Admin_Page::RIGHTS_EVIDENCE_SLUG, $result );
	}

	// ---------------------------------------------------------------- Setup wizard

	public function handle_setup_connect() {
		$result = $this->setup_controller->handle_connect( Request_Input::post( Settings_Controller::NONCE_FIELD, Settings_Controller::NONCE_ACTION ) );
		$this->redirect_to_setup( $result->is_success(), Setup_State::STEP_CONNECT, $result->outcome() );
	}

	public function handle_setup_choose_news() {
		$result = $this->setup_controller->handle_choose_news( Request_Input::post( Subscription_Controller::NONCE_FIELD, Subscription_Controller::NONCE_ACTION ) );
		$this->redirect_to_setup( $result->is_success(), Setup_State::STEP_CHOOSE_NEWS, 'choose_news_' . $result->outcome() );
	}

	public function handle_setup_map_categories() {
		$result = $this->setup_controller->handle_map_categories( Request_Input::post( Subscription_Controller::NONCE_FIELD, Subscription_Controller::NONCE_ACTION ) );
		$this->redirect_to_setup( $result->is_success(), Setup_State::STEP_MAP_CATEGORIES, 'map_categories_' . $result->outcome() );
	}

	public function handle_setup_publishing() {
		$results = $this->setup_controller->handle_publishing( Request_Input::post( Sync_Settings_Controller::NONCE_FIELD, Sync_Settings_Controller::NONCE_ACTION ) );
		$success = $results['sync']->is_success() && $results['publishing']->is_success() && $results['author']->is_success();
		$this->redirect_to_setup( $success, Setup_State::STEP_PUBLISHING, $success ? 'saved' : 'publishing_step_error' );
	}

	public function handle_setup_media() {
		$result = $this->setup_controller->handle_media( Request_Input::post( Media_Settings_Controller::NONCE_FIELD, Media_Settings_Controller::NONCE_ACTION ) );
		$this->redirect_to_setup( $result->is_success(), Setup_State::STEP_AI_MEDIA, $result->outcome() );
	}

	public function handle_setup_review() {
		$confirmed = $this->setup_controller->handle_review_confirmed( Request_Input::post( Setup_Controller::NONCE_FIELD_REVIEW, Setup_Controller::NONCE_ACTION_REVIEW ) );
		$this->redirect_to_setup( $confirmed, Setup_State::STEP_REVIEW, $confirmed ? 'confirmed' : 'unauthorized' );
	}

	public function handle_setup_first_sync() {
		$result = $this->setup_controller->handle_first_sync( Request_Input::post( Sync_Now_Controller::NONCE_FIELD, Sync_Now_Controller::NONCE_ACTION ) );
		$slug   = Setup_Controller::classify_first_sync( $result );
		$this->redirect_to_setup( Setup_Controller::first_sync_completes( $slug ), Setup_State::STEP_FIRST_SYNC, $slug );
	}

	/**
	 * Wave 2 — the ONLY entry point that redirects the browser to the Portal's connection
	 * authorization flow. A GET, but state-changing (arms a fresh Connect_State nonce) — nonce
	 * + capability gated exactly like every mutating admin-post handler in this class. The destination
	 * is Portal_Connect_Client::PORTAL_CONNECT_URL, a fixed, hardcoded, trusted constant — never
	 * user input — so its host alone is allow-listed for this request and wp_safe_redirect() is used.
	 */
	public function handle_setup_oauth_start() {
		$nonce = Request_Input::query_text( '_wpnonce' ); // Verified on the next line.
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, 'news_central_connector_setup_oauth_start' ) ) {
			// Same "return a value/redirect, never wp_die(), for testability" discipline every
			// other controller in this plugin already follows (see e.g. Settings_Controller's own
			// doc comment) — there is no delegate controller to push this check into here, so it's
			// inline, but the OUTCOME shape (redirect with a safe notice) stays consistent.
			$this->redirect_to_setup( false, Setup_State::STEP_CONNECT, 'unauthorized' );
			return;
		}

		$state    = $this->connect_state->generate();
		$callback = admin_url( 'admin-post.php?action=news_central_connector_setup_oauth_callback' );
		$url      = Portal_Connect_Client::PORTAL_CONNECT_URL . '?' . http_build_query( self::oauth_start_query( home_url( '/' ), site_url( '/' ), $callback, $state, $this->connect_state->challenge() ) );

		// The destination is the fixed Portal constant above, never user input; allow exactly its host for this one request so wp_safe_redirect() can be used.
		$portal_host = wp_parse_url( Portal_Connect_Client::PORTAL_CONNECT_URL, PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $portal_host ) {
				$hosts[] = $portal_host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Wave 2 — the Portal redirects the browser back here with `code`/`state` after the customer
	 * authorizes. Verifies state locally (CSRF/replay protection — the Portal itself never
	 * validates this value, only echoes it back unchanged), then redeems the code server-to-server
	 * for a real credential and saves it via the SAME Settings_Controller::handle_save() the manual
	 * Advanced/Connect form already uses (a freshly self-generated nonce, valid only within this
	 * single request, stands in for the form's own nonce field — no second save path).
	 */
	public function handle_setup_oauth_callback() {
		// An older Portal puts the one-time connection code in this URL: never let a browser, proxy or CDN cache the response, and send no Referer onward.
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			$this->redirect_to_setup( false, Setup_State::STEP_CONNECT, 'unauthorized' );
			return;
		}

		// `state` (verified below) is this flow's CSRF protection. FC-I-279: the current Portal sends ONLY `state` back; the plugin then
		// redeems the verifier it generated itself. An older Portal still sends `code`, which is redeemed exactly as before.
		$code = self::callback_code( Request_Input::query_text( 'code' ), $this->connect_state->consume( Request_Input::query_text( 'state' ) ) );

		if ( '' === $code ) {
			$this->redirect_to_setup( false, Setup_State::STEP_CONNECT, 'connect_state_invalid' );
			return;
		}

		$this->redeem_and_save( $code );
	}

	/**
	 * FC-I-279 "Finish connecting" — for a customer whose browser could not come back to the callback (for example a WordPress Address on
	 * another domain, or a closed tab): redeems the verifier of the attempt still in flight over this plugin's own HTTPS call. POST, nonce
	 * and capability gated. Nothing secret is read from the request. When the Portal has not been authorized yet (not found) the attempt is
	 * kept so the customer can authorize and press the button again within its lifetime.
	 */
	public function handle_setup_oauth_finish() {
		// Request_Input::post() checks the capability and the nonce and returns an empty array when either fails.
		if ( array() === Request_Input::post( self::OAUTH_FINISH_NONCE_FIELD, self::OAUTH_FINISH_NONCE_ACTION ) ) {
			$this->redirect_to_setup( false, Setup_State::STEP_CONNECT, 'unauthorized' );
			return;
		}

		$verifier = $this->connect_state->pending_verifier();
		if ( '' === $verifier ) {
			$this->redirect_to_setup( false, Setup_State::STEP_CONNECT, 'connect_no_pending_attempt' );
			return;
		}

		$this->redeem_and_save( $verifier, true );
	}

	/** FC-I-279 — the value to redeem: the Portal's `code` when an older Portal sent one, otherwise this attempt's own verifier; '' when the state did not verify. */
	public static function callback_code( $presented_code, $consumed_verifier ) {
		if ( null === $consumed_verifier ) {
			return '';
		}
		return '' !== (string) $presented_code ? (string) $presented_code : (string) $consumed_verifier;
	}

	/** FC-I-279 — the Portal query: both WordPress URLs (Site Address and WordPress Address) and, when available, the S256 challenge. */
	public static function oauth_start_query( $home_url, $wordpress_url, $callback, $state, $challenge ) {
		$query = array(
			'site_url' => $home_url,
			'wp_url'   => $wordpress_url,
			'callback' => $callback,
			'state'    => $state,
		);
		if ( '' !== (string) $challenge ) {
			$query['code_challenge']        = $challenge;
			$query['code_challenge_method'] = 'S256';
		}
		return $query;
	}

	private function redeem_and_save( $code, $keep_attempt_when_not_found = false ) {
		$client = new Portal_Connect_Client( $this->transport, $this->settings->effective_base_url() );
		$result = $client->redeem( $code );

		if ( ! $result->is_success() ) {
			$not_yet_authorized = $keep_attempt_when_not_found && 'not_found' === $result->outcome();
			if ( $keep_attempt_when_not_found && ! $not_yet_authorized && 'unavailable' !== $result->outcome() ) {
				$this->connect_state->clear();
			}
			$this->redirect_to_setup( false, Setup_State::STEP_CONNECT, $not_yet_authorized ? 'connect_not_authorized_yet' : 'connect_' . $result->outcome() );
			return;
		}

		$this->connect_state->clear();
		$save_result = $this->setup_controller->handle_connect( $this->oauth_callback_save_payload( $result->credential() ) );

		$this->redirect_to_setup( $save_result->is_success(), Setup_State::STEP_CONNECT, $save_result->is_success() ? 'connected' : $save_result->outcome() );
	}

	/**
	 * Real-runtime-gate finding — Settings_Controller::handle_save() treats an ABSENT 'base_url'
	 * key identically to a blank one ("use the canonical default"), the correct behavior for a
	 * real form submission where the field is always present. handle_setup_oauth_callback() is
	 * NOT a form submission — building this array without a 'base_url' key silently reset any
	 * already-configured custom Base URL (the exact one redeem() just successfully authenticated
	 * against) back to the default. Resubmitting the CURRENT raw value reproduces the real form's
	 * "field always present" semantics. Extracted to its own pure method (no wp_redirect()/exit)
	 * specifically so this payload-construction logic is directly unit-testable — every other
	 * admin_post handler in this class is exit()-only and, by established convention, gate-tested
	 * rather than unit-tested; this one line of glue is the exception because it is exactly where
	 * this real bug lived.
	 */
	public function oauth_callback_save_payload( $credential ) {
		return array(
			Settings_Controller::NONCE_FIELD => wp_create_nonce( Settings_Controller::NONCE_ACTION ),
			'base_url'                        => $this->settings->base_url(),
			'credential'                      => $credential,
		);
	}

	/** On success, land on Setup_Page's own next-incomplete-step resolution (no ?step=); on failure, stay on the step that just failed so the admin can correct it. */
	private function redirect_to_setup( $success, $step_on_failure, $notice ) {
		$url = $success ? Setup_Page::page_url() : Setup_Page::page_url( $step_on_failure );
		wp_safe_redirect( add_query_arg( 'ncc_setup_notice', $notice, $url ) );
		exit;
	}

	private function redirect_with_notice( $slug, $notice ) {
		wp_safe_redirect( add_query_arg( 'ncc_notice', $notice, Admin_Page::page_url( $slug ) ) );
		exit;
	}

	private function redirect_to( $slug ) {
		wp_safe_redirect( Admin_Page::page_url( $slug ) );
		exit;
	}
}
