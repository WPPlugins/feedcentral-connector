<?php
/**
 * W16 — the plugin's admin information architecture: one top-level "FeedCentral" menu with six
 * focused subpages (Overview/Settings/News Selection/Sync/Media/Diagnostics), replacing W12–W15's
 * single settings-submenu page. Each render_* method is independently callable/testable (same
 * "render only, capture via output buffering" discipline the W12–W15 tests already use) and
 * shares one status-notice/vocabulary system so no two pages invent their own message language.
 */

namespace NewsCentralConnector\Admin;

use NewsCentralConnector\Api\Central_Client;
use NewsCentralConnector\Api\Central_Result;
use NewsCentralConnector\Api\Http_Transport;
use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Settings;
use NewsCentralConnector\Mapping\Category_Mapping_Store;
use NewsCentralConnector\Mapping\Subscription_Snapshot;
use NewsCentralConnector\Media\Media_List_Query;
use NewsCentralConnector\Media\Media_Materializer;
use NewsCentralConnector\Media\Media_Mode;
use NewsCentralConnector\Media\Media_Retry_Controller;
use NewsCentralConnector\Media\Media_Settings;
use NewsCentralConnector\Media\Media_Settings_Controller;
use NewsCentralConnector\Publishing\Post_Author_Settings;
use NewsCentralConnector\Publishing\Post_Author_Settings_Controller;
use NewsCentralConnector\Publishing\Publishing_Mode;
use NewsCentralConnector\Publishing\Publishing_Settings;
use NewsCentralConnector\Publishing\Publishing_Settings_Controller;
use NewsCentralConnector\RightsEvidence\Rights_Evidence_List_Query;
use NewsCentralConnector\RightsEvidence\Rights_Evidence_Review_Controller;
use NewsCentralConnector\Setup\Setup_Page;
use NewsCentralConnector\Setup\Setup_State;
use NewsCentralConnector\Sync\Cron_Controller;
use NewsCentralConnector\Sync\Sync_Controller;
use NewsCentralConnector\Sync\Sync_Cursor_Store;
use NewsCentralConnector\Sync\Sync_Lock;
use NewsCentralConnector\Sync\Sync_Settings;
use NewsCentralConnector\Sync\Sync_Settings_Controller;
use NewsCentralConnector\Version;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin_Page {

	const MENU_SLUG           = 'feedcentral-connector';
	const SETTINGS_SLUG       = 'feedcentral-connector-settings';
	const SUBSCRIPTIONS_SLUG  = 'feedcentral-connector-subscriptions';
	const SYNC_SLUG           = 'feedcentral-connector-sync';
	const MEDIA_SLUG          = 'feedcentral-connector-media';
	const AI_USAGE_SLUG       = 'feedcentral-connector-ai-usage';
	const AI_IMAGES_SLUG      = 'feedcentral-connector-ai-images';
	const RIGHTS_EVIDENCE_SLUG = 'feedcentral-connector-rights-evidence';
	const DIAGNOSTICS_SLUG    = 'feedcentral-connector-diagnostics';
	const TRIAL_SLUG          = 'feedcentral-connector-trial';

	/** §5 — a small, explicit vocabulary; never collapsed to plain green/red. */
	const STATUS_OK             = 'ok';
	const STATUS_ATTENTION      = 'attention';
	const STATUS_ERROR          = 'error';
	const STATUS_NOT_CONFIGURED = 'not_configured';
	const STATUS_UNKNOWN        = 'unknown';
	const STATUS_RUNNING        = 'running';
	const STATUS_RATE_LIMITED   = 'rate_limited';
	const STATUS_QUOTA_EXHAUSTED = 'quota_exhausted';

	/** Field-test closure — the "Maps to WordPress Categories" compact multi-select shows a
	 * search box only once a Site has more than this many real WordPress categories; a
	 * conservative UX default, not a locked production number (same "not locked" framing as
	 * Sync_Controller::PAGE_SIZE). */
	const MAPPING_SEARCH_THRESHOLD = 8;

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

	/** @var Media_Settings */
	private $media_settings;

	/** @var Publishing_Settings */
	private $publishing_settings;

	/** @var Sync_Lock */
	private $sync_lock;

	/** @var Cron_Controller */
	private $cron_controller;

	/** @var Media_List_Query */
	private $media_list_query;

	/** @var Subscription_Snapshot */
	private $subscription_snapshot;

	/** @var Rights_Evidence_List_Query */
	private $rights_evidence_list_query;

	/** @var Sync_Settings */
	private $sync_settings;

	/** @var Post_Author_Settings */
	private $post_author_settings;

	/** @var Setup_State */
	private $setup_state;

	public function __construct(
		Settings $settings,
		Credential_Store $credential_store,
		Http_Transport $transport,
		Category_Mapping_Store $mapping_store,
		?Sync_Cursor_Store $cursor_store = null,
		?Media_Settings $media_settings = null,
		?Sync_Lock $sync_lock = null,
		?Cron_Controller $cron_controller = null,
		?Media_List_Query $media_list_query = null,
		?Subscription_Snapshot $subscription_snapshot = null,
		?Rights_Evidence_List_Query $rights_evidence_list_query = null,
		?Publishing_Settings $publishing_settings = null,
		?Sync_Settings $sync_settings = null,
		?Post_Author_Settings $post_author_settings = null,
		?Setup_State $setup_state = null
	) {
		$this->settings              = $settings;
		$this->credential_store      = $credential_store;
		$this->transport             = $transport;
		$this->mapping_store         = $mapping_store;
		$this->cursor_store          = $cursor_store ?: new Sync_Cursor_Store();
		$this->media_settings        = $media_settings ?: new Media_Settings();
		$this->publishing_settings   = $publishing_settings ?: new Publishing_Settings();
		$this->sync_settings         = $sync_settings ?: new Sync_Settings();
		$this->sync_lock             = $sync_lock ?: new Sync_Lock();
		$this->cron_controller       = $cron_controller ?: new Cron_Controller( $this->sync_settings );
		$this->media_list_query      = $media_list_query ?: new Media_List_Query();
		$this->subscription_snapshot = $subscription_snapshot ?: new Subscription_Snapshot();
		$this->post_author_settings  = $post_author_settings ?: new Post_Author_Settings();
		$this->setup_state           = $setup_state ?: new Setup_State();
		// W31 — lazily constructed at render time (needs the configured credential, which may not
		// exist yet at Admin_Page construction time) unless explicitly injected for tests.
		$this->rights_evidence_list_query = $rights_evidence_list_query;
	}

	// ================================================================== menu registration

	public function register_menu() {
		add_menu_page(
			__( 'FeedCentral', 'feedcentral-connector' ),
			__( 'FeedCentral', 'feedcentral-connector' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_overview' ),
			'dashicons-admin-site-alt3',
			80
		);
		add_submenu_page( self::MENU_SLUG, __( 'Overview', 'feedcentral-connector' ), __( 'Overview', 'feedcentral-connector' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_overview' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Settings', 'feedcentral-connector' ), __( 'Settings', 'feedcentral-connector' ), 'manage_options', self::SETTINGS_SLUG, array( $this, 'render_settings' ) );
		add_submenu_page( self::MENU_SLUG, __( 'News Selection', 'feedcentral-connector' ), __( 'News Selection', 'feedcentral-connector' ), 'manage_options', self::SUBSCRIPTIONS_SLUG, array( $this, 'render_subscriptions' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Sync', 'feedcentral-connector' ), __( 'Sync', 'feedcentral-connector' ), 'manage_options', self::SYNC_SLUG, array( $this, 'render_sync' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Media', 'feedcentral-connector' ), __( 'Media', 'feedcentral-connector' ), 'manage_options', self::MEDIA_SLUG, array( $this, 'render_media' ) );
		add_submenu_page( self::MENU_SLUG, __( 'AI Usage', 'feedcentral-connector' ), __( 'AI Usage', 'feedcentral-connector' ), 'manage_options', self::AI_USAGE_SLUG, array( $this, 'render_ai_usage' ) );
		add_submenu_page( self::MENU_SLUG, __( 'AI Images', 'feedcentral-connector' ), __( 'AI Images', 'feedcentral-connector' ), 'manage_options', self::AI_IMAGES_SLUG, array( $this, 'render_ai_images' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Rights Evidence', 'feedcentral-connector' ), __( 'Rights Evidence', 'feedcentral-connector' ), 'manage_options', self::RIGHTS_EVIDENCE_SLUG, array( $this, 'render_rights_evidence' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Diagnostics', 'feedcentral-connector' ), __( 'Diagnostics', 'feedcentral-connector' ), 'manage_options', self::DIAGNOSTICS_SLUG, array( $this, 'render_diagnostics' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Trial', 'feedcentral-connector' ), __( 'Trial', 'feedcentral-connector' ), 'manage_options', self::TRIAL_SLUG, array( $this, 'render_trial' ) );
	}

	public static function page_url( $slug ) {
		return admin_url( 'admin.php?page=' . $slug );
	}

	// ================================================================== Overview

	/**
	 * Field-Test Issue #5 — Overview redesign. Every value still comes from ALREADY-PERSISTED
	 * state (Settings/Credential_Store/Sync_Cursor_Store/Media_Settings/Category_Mapping_Store/
	 * Subscription_Snapshot/Sync_Lock's own read-only is_locked()/Media_List_Query's already-
	 * bounded local query) — zero remote calls, LOCKED, test-enforced (see OverviewPageTest.php).
	 * Trial/quota state is genuinely live/time-sensitive and cannot honor that rule, so it stays
	 * on its own page (render_trial()); this page instead gives it a real, visible entry point
	 * (the status strip's "Plan & Trial" link) rather than a small standalone sentence.
	 *
	 * DELIBERATE CHANGE from the prior design: when the Site is not yet connected, Overview shows
	 * ONLY the connect hero — not four largely-empty "Not configured" summary cards underneath
	 * it. A brand-new, disconnected install has no real connection/news/sync/media state to
	 * summarize yet; showing four cards of "Not configured"/"Unknown" badges is exactly the
	 * "engineering console" feel this wave exists to remove, and contradicts the intended flow
	 * (fresh/unconnected → main page → connect experience, nothing else competing for attention).
	 * OverviewPageTest.php's own assertions were updated in the same commit to match.
	 */
	public function render_overview() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'Overview', 'feedcentral-connector' ) );

		if ( ! $this->is_connected() ) {
			$this->render_connect_hero(
				__( 'FeedCentral delivers real news articles into this site automatically — connect your FeedCentral account to choose topics, map them to your categories, and start publishing.', 'feedcentral-connector' ),
				true
			);
			$this->page_footer();
			return;
		}

		$this->render_overview_status_strip();

		if ( ! $this->setup_state->is_setup_complete() ) {
			$this->render_overview_setup_progress();
		}

		$attention_items = $this->overview_attention_items();
		if ( ! empty( $attention_items ) ) {
			echo '<div class="ncc-section-title">' . esc_html__( 'Needs attention', 'feedcentral-connector' ) . '</div>';
			echo '<ul class="ncc-attention-list">';
			foreach ( $attention_items as $item ) {
				$class = 'ncc-attention-item' . ( $item['high'] ? ' ncc-attention-high' : '' );
				echo '<li class="' . esc_attr( $class ) . '"><span class="ncc-attention-text"><strong>' . esc_html( $item['title'] ) . '</strong>' . esc_html( $item['detail'] ) . '</span>';
				if ( null !== $item['url'] ) {
					echo ' <a class="button button-small" href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['action'] ) . '</a>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		echo '<div class="ncc-section-title">' . esc_html__( 'Content activity', 'feedcentral-connector' ) . '</div>';
		echo '<div class="ncc-summary-grid">';
		$this->render_overview_sync_summary();
		echo '</div>';

		echo '<div class="ncc-section-title">' . esc_html__( 'Configuration', 'feedcentral-connector' ) . '</div>';
		echo '<div class="ncc-summary-grid">';
		$this->render_overview_news_summary();
		$this->render_overview_publishing_summary();
		$this->render_overview_media_summary();
		$this->render_overview_ai_summary();
		echo '</div>';

		$this->page_footer();
	}

	/** ONE overall connection state (never repeated per-property badges), plus a real, visible entry point to Plan/Trial status instead of a small standalone sentence. */
	private function render_overview_status_strip() {
		$last_test = $this->settings->last_connection_test();

		echo '<div class="ncc-status-strip">';
		echo '<span class="ncc-pill ncc-pill-connected">' . esc_html__( 'Connected', 'feedcentral-connector' ) . '</span>';

		if ( null !== $last_test && Central_Result::CONNECTED !== $last_test['outcome'] ) {
			$status = self::overview_status_for_central_outcome( $last_test['outcome'] );
			echo '<span class="ncc-strip-sep">&middot;</span>';
			echo '<span class="ncc-strip-detail">' . esc_html( $last_test['message'] ) . '</span>';
			unset( $status ); // classified into the attention list below; not duplicated here.
		}

		echo '<a class="ncc-strip-link ncc-summary-link" href="' . esc_url( self::page_url( self::TRIAL_SLUG ) ) . '">' . esc_html__( 'View Plan & Trial status', 'feedcentral-connector' ) . ' &rarr;</a>';
		echo '</div>';
	}

	/** Real, non-fabricated setup progress — derived entirely from Setup_State's own persisted step completion, never an invented percentage. */
	private function render_overview_setup_progress() {
		$total     = count( Setup_State::STEP_ORDER );
		$done      = count( $this->setup_state->completed_steps() );
		$next_step = $this->setup_state->next_incomplete_step();
		$percent   = $total > 0 ? round( ( $done / $total ) * 100 ) : 0;

		echo '<div class="ncc-progress-card">';
		echo '<div class="ncc-progress-heading"><h2>' . esc_html__( 'Setup in progress', 'feedcentral-connector' ) . '</h2>';
		echo '<span class="ncc-progress-count">' . esc_html(
			sprintf(
				/* translators: 1: completed setup steps, 2: total setup steps */
				__( '%1$d of %2$d steps complete', 'feedcentral-connector' ),
				$done,
				$total
			)
		) . '</span></div>';
		echo '<div class="ncc-progress-bar"><span style="width:' . esc_attr( (string) $percent ) . '%"></span></div>';
		echo '<p class="ncc-progress-next">' . esc_html(
			sprintf(
				/* translators: %s: the name of the next setup step, e.g. "Choose News" */
				__( 'Next: %s', 'feedcentral-connector' ),
				\NewsCentralConnector\Setup\Setup_Page::step_label( $next_step )
			)
		) . '</p>';
		echo '<a class="button button-primary" href="' . esc_url( \NewsCentralConnector\Setup\Setup_Page::page_url( $next_step ) ) . '">' . esc_html__( 'Continue Setup', 'feedcentral-connector' ) . '</a>';
		echo '</div>';
	}

	/**
	 * Aggregates the SAME underlying status derivations the old per-card badges already used
	 * (overview_status_for_central_outcome/overview_sync_status/is_configured_author_valid/
	 * mapping counts/media issue count) into ONE prioritized list, instead of scattering an OK or
	 * Attention badge next to every individual property. No new severity logic is invented —
	 * every entry here reuses a check that already existed; this method only decides which of
	 * those ALREADY-ATTENTION-classified conditions are worth surfacing at dashboard level
	 * (Part 16: a safely-handled rate-limited page, for example, is deliberately NOT included
	 * here — it remains visible in Diagnostics/Publishing, not promoted to a dashboard alert).
	 *
	 * @return array<int,array{title:string,detail:string,url:string|null,action:string,high:bool}>
	 */
	private function overview_attention_items() {
		$items = array();

		$last_test = $this->settings->last_connection_test();
		if ( null !== $last_test && Central_Result::CONNECTED !== $last_test['outcome'] ) {
			$items[] = array(
				'title'  => __( 'Connection needs attention', 'feedcentral-connector' ),
				'detail' => ' — ' . $last_test['message'],
				'url'    => self::page_url( self::SETTINGS_SLUG ),
				'action' => __( 'Open Settings', 'feedcentral-connector' ),
				'high'   => true,
			);
		}

		if ( ! $this->post_author_settings->is_configured_author_valid() ) {
			$items[] = array(
				'title'  => __( 'Post Author needs review', 'feedcentral-connector' ),
				'detail' => ' — ' . __( 'the previously-selected user is no longer available.', 'feedcentral-connector' ),
				'url'    => self::page_url( self::SYNC_SLUG ),
				'action' => __( 'Review', 'feedcentral-connector' ),
				'high'   => false,
			);
		}

		$state    = $this->cursor_store->state();
		$guidance = self::last_sync_guidance( $state );
		if ( null !== $guidance && ! empty( $guidance['actions'] ) ) {
			// 1.2.0 — a classified refusal (not entitled, quota, revoked key, connection lost...) says what to do, not only "see Publishing".
			$items[] = array(
				'title'  => __( 'The last sync could not complete', 'feedcentral-connector' ),
				'detail' => ' — ' . $guidance['text'],
				'url'    => $guidance['actions'][0]['url'],
				'action' => $guidance['actions'][0]['label'],
				'high'   => true,
			);
		} elseif ( in_array( $state['last_outcome'], array( Sync_Cursor_Store::OUTCOME_PARTIAL_FAILURE, Sync_Cursor_Store::OUTCOME_CONTRACT_ERROR, Sync_Cursor_Store::OUTCOME_CENTRAL_ERROR ), true ) ) {
			$items[] = array(
				'title'  => __( 'The last sync had a problem', 'feedcentral-connector' ),
				'detail' => ' — ' . __( 'see Publishing for details.', 'feedcentral-connector' ),
				'url'    => self::page_url( self::SYNC_SLUG ),
				'action' => __( 'Open Publishing', 'feedcentral-connector' ),
				'high'   => false,
			);
		} elseif ( null !== $state['last_counts'] && (int) $state['last_counts']['failed'] > 0 ) {
			$items[] = array(
				'title'  => sprintf(
					/* translators: %d: number of articles that failed on the last sync */
					_n( '%d article needs attention', '%d articles need attention', (int) $state['last_counts']['failed'], 'feedcentral-connector' ),
					(int) $state['last_counts']['failed']
				),
				'detail' => ' — ' . __( 'from the last sync run.', 'feedcentral-connector' ),
				'url'    => self::page_url( self::SYNC_SLUG ),
				'action' => __( 'Open Publishing', 'feedcentral-connector' ),
				'high'   => false,
			);
		}

		$held = $this->held_articles_summary();
		if ( $held['articles'] > 0 ) {
			$items[] = array(
				'title'  => sprintf(
					/* translators: %d: number of articles waiting for a category mapping */
					_n( '%d article is waiting for a WordPress category', '%d articles are waiting for a WordPress category', $held['articles'], 'feedcentral-connector' ),
					$held['articles']
				),
				'detail' => ' — ' . sprintf(
					/* translators: %s: comma-separated topic names that still need a category */
					__( 'map %s under News Selection and they publish automatically on the next sync.', 'feedcentral-connector' ),
					implode( ', ', $held['topics'] )
				),
				'url'    => self::page_url( self::SUBSCRIPTIONS_SLUG ),
				'action' => __( 'Map categories', 'feedcentral-connector' ),
				'high'   => true,
			);
		}

		list( $unmapped_subscribed, $broken_mappings ) = $this->overview_mapping_issue_counts();
		if ( $unmapped_subscribed > 0 || $broken_mappings > 0 ) {
			$items[] = array(
				'title'  => __( 'News category mapping is incomplete', 'feedcentral-connector' ),
				'detail' => ' — ' . __( 'some selected topics have no matching WordPress category.', 'feedcentral-connector' ),
				'url'    => self::page_url( self::SUBSCRIPTIONS_SLUG ),
				'action' => __( 'Open News', 'feedcentral-connector' ),
				'high'   => false,
			);
		}

		$media_issues = $this->overview_media_issue_count();
		if ( $media_issues > 0 ) {
			$items[] = array(
				'title'  => sprintf(
					/* translators: %d: number of articles whose image could not be processed */
					_n( '%d article image could not be processed', '%d article images could not be processed', $media_issues, 'feedcentral-connector' ),
					$media_issues
				),
				'detail' => '',
				'url'    => self::page_url( self::MEDIA_SLUG ),
				'action' => __( 'Open Media', 'feedcentral-connector' ),
				'high'   => false,
			);
		}

		return $items;
	}

	/**
	 * Articles FeedCentral delivered that are parked only because their topic has no usable WordPress category yet (see Held_Article_Store).
	 *
	 * @return array{articles:int,topics:string[]} topic labels, each with its article count, e.g. "Technology (3)".
	 */
	private function held_articles_summary() {
		$store  = new \NewsCentralConnector\Sync\Held_Article_Store();
		$total  = $store->count();
		$topics = array();
		foreach ( $store->counts_by_key() as $key => $count ) {
			$topics[] = sprintf( '%s (%d)', ucwords( str_replace( array( '-', '_' ), ' ', (string) $key ) ), (int) $count );
		}
		return array( 'articles' => $total, 'topics' => $topics );
	}

	/** Actionable warning shown on the Publishing page (and echoed by the Overview attention list). Escaped output only. */
	private function render_held_articles_notice() {
		$held = $this->held_articles_summary();
		if ( $held['articles'] <= 0 ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html(
			sprintf(
				/* translators: %d: number of articles waiting for a category mapping */
				_n( '%d article is waiting for a WordPress category.', '%d articles are waiting for a WordPress category.', $held['articles'], 'feedcentral-connector' ),
				$held['articles']
			)
		) . '</strong> ' . esc_html(
			sprintf(
				/* translators: %s: comma-separated topic names that still need a category */
				__( 'These topics have no WordPress category mapped yet: %s. Other articles are not delayed. Map them and the waiting articles publish automatically on the next sync.', 'feedcentral-connector' ),
				implode( ', ', $held['topics'] )
			)
		) . ' <a href="' . esc_url( self::page_url( self::SUBSCRIPTIONS_SLUG ) ) . '">' . esc_html__( 'Map categories', 'feedcentral-connector' ) . '</a></p></div>';
	}

	/** @return array{0:int,1:int} [unmapped-subscribed count, broken-mapping count] — same derivation the old Subscriptions card used, now shared by both the attention list and the News summary. */
	private function overview_mapping_issue_counts() {
		$snapshot = $this->subscription_snapshot->get();
		$mappings = $this->mapping_store->get_all();

		$broken_mappings     = 0;
		$unmapped_subscribed = 0;
		foreach ( $mappings as $term_ids ) {
			foreach ( $term_ids as $term_id ) {
				if ( null === get_category( $term_id ) ) {
					$broken_mappings++;
					break;
				}
			}
		}
		if ( null !== $snapshot ) {
			foreach ( $snapshot['category_keys'] as $key ) {
				if ( empty( $mappings[ $key ] ) ) {
					$unmapped_subscribed++;
				}
			}
		}

		return array( $unmapped_subscribed, $broken_mappings );
	}

	/** Same derivation the old Media card used for "Recent issues" — shared by the attention list and the Media summary. */
	private function overview_media_issue_count() {
		$recent = $this->media_list_query->page( 1, Media_List_Query::DEFAULT_PER_PAGE );
		$issues = 0;
		foreach ( $recent['items'] as $item ) {
			if ( in_array( $item['status'], array( Media_Materializer::STATUS_UNAVAILABLE, Media_Materializer::STATUS_REJECTED ), true ) ) {
				$issues++;
			}
		}
		return $issues;
	}

	/**
	 * Content Activity — replaces the old raw `received=11 created=5 ...` counter blob with a
	 * human summary; full counts remain available on Diagnostics (Part 12/28). Rate-limiting that
	 * was safely handled is deliberately never surfaced here as if it were an error (Part 12).
	 */
	private function render_overview_sync_summary() {
		$state   = $this->cursor_store->state();
		$running = $this->sync_lock->is_locked();
		$status  = self::overview_sync_status( $state, $running );

		echo '<div class="ncc-summary-card"><h3>' . esc_html__( 'Sync', 'feedcentral-connector' ) . '</h3>';

		if ( $running ) {
			echo '<p class="ncc-summary-main"><span class="ncc-status ncc-status-running">' . esc_html__( 'Running now', 'feedcentral-connector' ) . '</span></p>';
		} elseif ( null === $state['last_attempt_at'] ) {
			echo '<p class="ncc-summary-main">' . esc_html__( 'No sync has run yet.', 'feedcentral-connector' ) . '</p>';
		} elseif ( self::STATUS_OK === $status ) {
			echo '<p class="ncc-summary-main">' . esc_html(
				sprintf(
					/* translators: %s: when the last successful sync happened */
					__( 'Last sync: %s', 'feedcentral-connector' ),
					self::format_timestamp( $state['last_success_at'] )
				)
			) . '</p>';
		} elseif ( in_array( $state['last_outcome'], array( Sync_Cursor_Store::OUTCOME_PARTIAL_FAILURE, Sync_Cursor_Store::OUTCOME_CONTRACT_ERROR, Sync_Cursor_Store::OUTCOME_CENTRAL_ERROR ), true ) ) {
			// Field-Test Follow-up — this exact condition already has its own actionable entry in
			// the "Needs attention" list above (overview_attention_items() checks the identical
			// outcome set), with the same "see Publishing" call to action. Repeating the same
			// warning sentence here made one underlying problem read as two separate alerts. This
			// card stays factual instead — when the last attempt happened and when sync last
			// genuinely succeeded — so the admin can judge staleness without a second alarm; the
			// existing "N article(s) need attention" detail line below is unchanged.
			echo '<p class="ncc-summary-main">' . esc_html(
				sprintf(
					/* translators: %s: when the last sync attempt happened */
					__( 'Last attempt: %s', 'feedcentral-connector' ),
					self::format_timestamp( $state['last_attempt_at'] )
				)
			) . '</p>';
			if ( null !== $state['last_success_at'] ) {
				echo '<p class="ncc-summary-detail">' . esc_html(
					sprintf(
						/* translators: %s: when sync last completed successfully */
						__( 'Last success: %s', 'feedcentral-connector' ),
						self::format_timestamp( $state['last_success_at'] )
					)
				) . '</p>';
			}
		} else {
			echo '<p class="ncc-summary-main"><span class="ncc-status ncc-status-attention">' . esc_html__( 'Attention', 'feedcentral-connector' ) . '</span> ' . esc_html__( 'The last sync had a problem — see Publishing.', 'feedcentral-connector' ) . '</p>';
		}

		if ( null !== $state['last_counts'] ) {
			$created = (int) $state['last_counts']['created'];
			$failed  = (int) $state['last_counts']['failed'];
			if ( $created > 0 ) {
				echo '<p class="ncc-summary-detail">' . esc_html(
					sprintf(
						/* translators: %d: number of new articles added on the last sync */
						_n( '%d new article added', '%d new articles added', $created, 'feedcentral-connector' ),
						$created
					)
				) . '</p>';
			}
			if ( $failed > 0 ) {
				echo '<p class="ncc-summary-detail">' . esc_html(
					sprintf(
						/* translators: %d: number of articles that failed on the last sync */
						_n( '%d article needs attention', '%d articles need attention', $failed, 'feedcentral-connector' ),
						$failed
					)
				) . '</p>';
			}
		}

		echo '<a class="ncc-summary-link" href="' . esc_url( self::page_url( self::SYNC_SLUG ) ) . '">' . esc_html__( 'Open Publishing', 'feedcentral-connector' ) . ' &rarr;</a>';
		echo '</div>';
	}

	/** Configuration summary — "what news is configured, is mapping ready" in plain language (Part 11/29), never raw Central terminology. */
	private function render_overview_news_summary() {
		$snapshot = $this->subscription_snapshot->get();
		list( $unmapped_subscribed, $broken_mappings ) = $this->overview_mapping_issue_counts();

		echo '<div class="ncc-summary-card"><h3>' . esc_html__( 'News Selection', 'feedcentral-connector' ) . '</h3>';

		if ( null === $snapshot ) {
			echo '<p class="ncc-summary-main">' . esc_html__( 'No topics selected yet.', 'feedcentral-connector' ) . '</p>';
		} else {
			$count = count( $snapshot['category_keys'] );
			echo '<p class="ncc-summary-main">' . esc_html(
				sprintf(
					/* translators: %d: number of news topics selected */
					_n( '%d topic selected', '%d topics selected', $count, 'feedcentral-connector' ),
					$count
				)
			) . '</p>';
			if ( $unmapped_subscribed > 0 || $broken_mappings > 0 ) {
				echo '<p class="ncc-summary-detail">' . esc_html__( 'Category mapping needs attention.', 'feedcentral-connector' ) . '</p>';
			} else {
				echo '<p class="ncc-summary-detail">' . esc_html__( 'Mapped to WordPress categories.', 'feedcentral-connector' ) . '</p>';
			}
		}

		echo '<a class="ncc-summary-link" href="' . esc_url( self::page_url( self::SUBSCRIPTIONS_SLUG ) ) . '">' . esc_html__( 'Manage News', 'feedcentral-connector' ) . ' &rarr;</a>';
		echo '</div>';
	}

	/** Publishing summary — plain-language policy/author/schedule (Part 14), never a full settings dump. */
	private function render_overview_publishing_summary() {
		$mode_labels = array(
			Publishing_Mode::AUTO_PUBLISH   => __( 'Published automatically', 'feedcentral-connector' ),
			Publishing_Mode::PENDING_REVIEW => __( 'Pending review', 'feedcentral-connector' ),
			Publishing_Mode::DRAFT          => __( 'Saved as drafts', 'feedcentral-connector' ),
		);
		$mode = $this->publishing_settings->mode();

		echo '<div class="ncc-summary-card"><h3>' . esc_html__( 'Publishing', 'feedcentral-connector' ) . '</h3>';
		echo '<p class="ncc-summary-main">' . esc_html( isset( $mode_labels[ $mode ] ) ? $mode_labels[ $mode ] : $mode ) . '</p>';

		$author_id = $this->post_author_settings->is_configured_author_valid() ? $this->post_author_settings->configured_user_id() : null;
		$author    = null !== $author_id ? get_userdata( $author_id ) : false;
		echo '<p class="ncc-summary-detail">' . esc_html(
			sprintf(
				/* translators: %s: the WordPress user new articles are authored as */
				__( 'Author: %s', 'feedcentral-connector' ),
				$author ? $author->display_name : __( 'Site default', 'feedcentral-connector' )
			)
		) . '</p>';

		echo '<a class="ncc-summary-link" href="' . esc_url( self::page_url( self::SYNC_SLUG ) ) . '">' . esc_html__( 'Manage Publishing', 'feedcentral-connector' ) . ' &rarr;</a>';
		echo '</div>';
	}

	/**
	 * Media summary — Part 13: never labels External as a recommendation (that changed with the
	 * Provider Image Policy wave), never implies AI generation, always calm/neutral for either
	 * mode since both are legitimate, intentional configurations.
	 */
	private function render_overview_media_summary() {
		$mode = $this->media_settings->mode();

		echo '<div class="ncc-summary-card"><h3>' . esc_html__( 'Article Images', 'feedcentral-connector' ) . '</h3>';
		if ( Media_Mode::LOCALIZED === $mode ) {
			echo '<p class="ncc-summary-main">' . esc_html__( 'Featured Images enabled', 'feedcentral-connector' ) . '</p>';
			echo '<p class="ncc-summary-detail">' . esc_html__( 'Provider images are added to the Media Library automatically.', 'feedcentral-connector' ) . '</p>';
		} else {
			echo '<p class="ncc-summary-main">' . esc_html__( 'External references only', 'feedcentral-connector' ) . '</p>';
			echo '<p class="ncc-summary-detail">' . esc_html__( 'No images are downloaded or stored on this site.', 'feedcentral-connector' ) . '</p>';
		}
		echo '<a class="ncc-summary-link" href="' . esc_url( self::page_url( self::MEDIA_SLUG ) ) . '">' . esc_html__( 'Manage Media', 'feedcentral-connector' ) . ' &rarr;</a>';
		echo '</div>';
	}

	/**
	 * AI summary — Part 15: whether a Site is entitled to AI rewriting is genuinely live/remote
	 * data (Central_Client::ai_usage()'s own `aiEnabled` field, the same data AI Usage's own page
	 * makes a real network call for) — Overview's zero-remote-call invariant means this state
	 * cannot be shown here without either breaking that invariant or caching a value that could
	 * go stale and misrepresent an entitlement change. Rather than fabricate a state or add new
	 * local caching as a side effect of a UX wave, this is an honest, neutral entry point only —
	 * see DECISIONS.md's Connector Admin Design System entry for why this was a deliberate choice,
	 * not an oversight.
	 */
	private function render_overview_ai_summary() {
		echo '<div class="ncc-summary-card"><h3>' . esc_html__( 'AI Rewrite', 'feedcentral-connector' ) . '</h3>';
		echo '<p class="ncc-summary-detail">' . esc_html__( 'Availability depends on your FeedCentral Plan.', 'feedcentral-connector' ) . '</p>';
		echo '<a class="ncc-summary-link" href="' . esc_url( self::page_url( self::AI_USAGE_SLUG ) ) . '">' . esc_html__( 'View AI status', 'feedcentral-connector' ) . ' &rarr;</a>';
		echo '</div>';
	}

	// ================================================================== Trial

	/**
	 * Wave 3 — read-only Trial/article-delivery-quota state, live from GET /api/v1/trial. Its
	 * own dedicated page (not an Overview card) specifically BECAUSE Overview's own zero-remote-
	 * call invariant is locked/test-enforced (see render_overview()'s doc comment) — same "a
	 * remote GET on every render" precedent already established by render_ai_usage()/
	 * render_ai_images().
	 */
	public function render_trial() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'Trial', 'feedcentral-connector' ) );

		if ( ! $this->is_connected() ) {
			self::render_empty_state(
				__( 'Connect FeedCentral to view Trial status', 'feedcentral-connector' ),
				__( 'Once connected, this page shows whether this Site is on a FeedCentral Evaluation Trial, how many days remain, and today\'s article delivery quota.', 'feedcentral-connector' ),
				__( 'Connect FeedCentral', 'feedcentral-connector' ),
				Setup_Page::page_url()
			);
			$this->page_footer();
			return;
		}

		$client = new Central_Client( $this->transport, $this->settings->effective_base_url(), $this->credential_store->get() );
		$result = $client->trial();

		if ( Central_Result::TRIAL_LOADED !== $result->outcome() ) {
			self::render_central_error_notice( self::trial_error_text( $result->outcome() ), $result->outcome() );
			$this->page_footer();
			return;
		}

		$data = $result->trial();

		if ( empty( $data['isInTrial'] ) && null === $data['startedAt'] ) {
			// Site Identity Hardening wave — distinguish WHY there's no active Trial, using the
			// most recent registration attempt's own outcome, rather than always showing the same
			// generic message regardless of cause. Never presented as an error — a Trial-ineligible
			// Site can always connect and use a paid plan (see the description text below).
			$registration = $this->settings->last_trial_registration();
			$registration_outcome = is_array( $registration ) ? $registration['outcome'] : null;

			// 1.2.0 — every refusal word Central can return (Refusal_Guidance::for_trial_registration()) now has its own explanation and links
			// straight to the Portal's Plans & Billing page and the public pricing page, instead of the Portal home page.
			$guidance = Refusal_Guidance::for_trial_registration( $registration_outcome );
			if ( null !== $guidance ) {
				echo '<div class="ncc-empty">';
				echo '<h3>' . esc_html( $guidance['title'] ) . '</h3>';
				echo '<p>' . esc_html( $guidance['text'] ) . '</p>';
				Refusal_Guidance::render_actions( $guidance['actions'] );
				echo '</div>';
			} else {
				self::render_empty_state(
					__( 'This Site is not on an Evaluation Trial', 'feedcentral-connector' ),
					__( 'Article delivery for this Site is governed by its assigned FeedCentral Plan, not a time-limited Trial. If no plan is assigned yet, choose one in the Portal.', 'feedcentral-connector' ),
					__( 'Manage plan in Portal', 'feedcentral-connector' ),
					Refusal_Guidance::PLANS_URL
				);
			}
			$this->page_footer();
			return;
		}

		echo '<table class="form-table"><tbody>';

		if ( ! empty( $data['isInTrial'] ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Status', 'feedcentral-connector' ) . '</th><td>';
			self::render_status_badge( self::STATUS_OK );
			echo ' ' . esc_html(
				sprintf(
					/* translators: %d: number of days remaining in the evaluation Trial */
					_n( '%d day remaining', '%d days remaining', (int) $data['daysRemaining'], 'feedcentral-connector' ),
					(int) $data['daysRemaining']
				)
			);
			echo '</td></tr>';

			echo '<tr><th scope="row">' . esc_html__( 'Started', 'feedcentral-connector' ) . '</th><td>' . esc_html( (string) $data['startedAt'] ) . '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Ends', 'feedcentral-connector' ) . '</th><td>' . esc_html( (string) $data['expiresAt'] ) . '</td></tr>';

			self::render_trial_quota_rows( $data, /* trial_limit_wording */ true );
		} else {
			echo '<tr><th scope="row">' . esc_html__( 'Status', 'feedcentral-connector' ) . '</th><td>';
			self::render_status_badge( self::STATUS_ATTENTION );
			echo ' ' . esc_html__( 'Your Evaluation Trial has ended.', 'feedcentral-connector' );
			echo '</td></tr>';

			// G2 Remediation, UX Gap E (2026-09-22) — this used to stop here even though the very
			// same GET /api/v1/trial response already carries this Site's CURRENT (post-Trial)
			// article-delivery quota state unconditionally (dailyLimit/deliveredToday/
			// remainingToday/quotaSource/customerPool are computed once in Program.cs before the
			// isInTrial branch, not only inside it — confirmed by reading that endpoint directly).
			// A Customer who moved from Trial onto a real paid Plan — Site-level OR a shared
			// Customer-level pool — saw nothing here about their now-active quota, only "ended".
			// Reuses the EXACT SAME rendering this page already uses for an in-Trial Site — no new
			// endpoint, no new payment/purchase flow, and Central (not this page) remains the sole
			// source of truth for the numbers themselves; WordPress only chooses whether to render
			// what Central already returned.
			self::render_trial_quota_rows( $data, /* trial_limit_wording */ false );
		}

		echo '</tbody></table>';

		echo '<p class="ncc-actions"><a class="button button-primary" href="' . esc_url( Refusal_Guidance::PLANS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Manage plan in Portal', 'feedcentral-connector' ) . '</a> <a class="button" href="' . esc_url( Refusal_Guidance::PRICING_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Compare plans', 'feedcentral-connector' ) . '</a></p>';

		$this->page_footer();
	}

	/**
	 * G2 Remediation, UX Gap E (2026-09-22) — renders the "Today's article delivery" +
	 * "Capacity source" rows, factored out of render_trial() so the SAME rendering applies whether
	 * the Site is currently in an active Trial or on a real paid Plan (Site-level or a shared
	 * Customer-level pool) after the Trial has ended. $data is the raw GET /api/v1/trial response
	 * array — dailyLimit/deliveredToday/remainingToday/quotaSource/customerPool are all computed
	 * unconditionally server-side (Program.cs), never only while isInTrial is true, so this method
	 * itself makes no Trial-vs-Plan branching decision beyond the wording of the limit-reached
	 * message. Central remains the sole source of truth for every number shown; this method never
	 * computes, infers, or caches a quota value of its own.
	 *
	 * @param array $data                Raw GET /api/v1/trial response.
	 * @param bool  $trial_limit_wording True while an Evaluation Trial is actively running (uses
	 *                                   "Trial limit" wording); false once Trial has ended and a
	 *                                   real Plan governs delivery (uses "Plan limit" wording).
	 */
	private static function render_trial_quota_rows( array $data, $trial_limit_wording ) {
		if ( null === $data['dailyLimit'] ) {
			return;
		}

		echo '<tr><th scope="row">' . esc_html__( 'Today\'s article delivery', 'feedcentral-connector' ) . '</th><td>';
		if ( 0 === (int) $data['remainingToday'] ) {
			self::render_status_badge( self::STATUS_QUOTA_EXHAUSTED );
			echo ' ' . esc_html(
				$trial_limit_wording
					? sprintf(
						/* translators: %d: the Trial's daily article delivery limit */
						__( 'Today\'s Trial limit of %d article(s) has been reached — delivery resumes tomorrow (UTC).', 'feedcentral-connector' ),
						(int) $data['dailyLimit']
					)
					: sprintf(
						/* translators: %d: the assigned Plan's daily article delivery limit */
						__( 'Today\'s Plan limit of %d article(s) has been reached — delivery resumes tomorrow (UTC).', 'feedcentral-connector' ),
						(int) $data['dailyLimit']
					)
			);
		} else {
			self::render_status_badge( self::STATUS_OK );
			echo ' ' . esc_html(
				sprintf(
					/* translators: 1: articles delivered today, 2: daily limit, 3: articles remaining today */
					__( '%1$d of %2$d article(s) delivered today — %3$d remaining.', 'feedcentral-connector' ),
					(int) $data['deliveredToday'],
					(int) $data['dailyLimit'],
					(int) $data['remainingToday']
				)
			);
		}
		echo '</td></tr>';

		// Commercial Acceptance Readiness wave (2026-09-21), Section 3 — additive fields
		// (quotaSource/customerPool), absent from an older/not-yet-upgraded Central. Never
		// assumed present -- isset() throughout, degrades to showing nothing extra rather
		// than a notice/warning if missing. Never presents this Site's own numbers as though
		// they were the whole Customer pool, and never presents the Customer pool's shared
		// numbers as though they belonged to this Site alone.
		if ( isset( $data['quotaSource'] ) && 'customerPool' === $data['quotaSource'] && is_array( $data['customerPool'] ?? null ) ) {
			$pool = $data['customerPool'];
			echo '<tr><th scope="row">' . esc_html__( 'Capacity source', 'feedcentral-connector' ) . '</th><td>';
			echo esc_html__( 'This quota is shared across every Site on your FeedCentral account, not exclusive to this Site.', 'feedcentral-connector' );
			if ( isset( $pool['included'] ) && isset( $pool['addOn'] ) && $pool['addOn'] > 0 ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: 1: Plan-included daily quota, 2: purchased add-on daily quota */
						__( '(%1$d included by your Plan + %2$d from purchased add-ons.)', 'feedcentral-connector' ),
						(int) $pool['included'],
						(int) $pool['addOn']
					)
				);
			}
			echo '</td></tr>';
		}
	}

	private static function trial_error_text( $outcome ) {
		switch ( $outcome ) {
			case Central_Result::UNAUTHENTICATED:
				return __( 'Authentication failed. Check the configured credential.', 'feedcentral-connector' );
			case Central_Result::SCOPE_DENIED:
				return __( 'This credential does not have account.read access. Contact your FeedCentral administrator.', 'feedcentral-connector' );
			case Central_Result::WRONG_AUDIENCE:
				return __( 'This is a Public API credential, not a WordPress Connector credential — Trial status is a Connector-only feature. Issue a WordPress Connector credential in the Portal instead.', 'feedcentral-connector' );
			case Central_Result::FORBIDDEN:
				return __( 'Access denied by FeedCentral.', 'feedcentral-connector' );
			case Central_Result::RATE_LIMITED:
				return __( 'Rate limited by FeedCentral. Try again shortly.', 'feedcentral-connector' );
			case Central_Result::UNAVAILABLE:
				return __( 'FeedCentral is unreachable. Trial status cannot be loaded right now.', 'feedcentral-connector' );
			default:
				return __( 'FeedCentral returned an unexpected response. Trial status cannot be loaded right now.', 'feedcentral-connector' );
		}
	}

	private static function overview_status_for_central_outcome( $outcome ) {
		switch ( $outcome ) {
			case Central_Result::CONNECTED:
				return self::STATUS_OK;
			case Central_Result::RATE_LIMITED:
				return self::STATUS_RATE_LIMITED;
			case Central_Result::QUOTA_EXHAUSTED:
				return self::STATUS_QUOTA_EXHAUSTED;
			case Central_Result::UNAUTHENTICATED:
			case Central_Result::SCOPE_DENIED:
			case Central_Result::WRONG_AUDIENCE:
			case Central_Result::FORBIDDEN:
			case Central_Result::CAPABILITY_NOT_ENTITLED:
				return self::STATUS_ERROR;
			default:
				return self::STATUS_ATTENTION;
		}
	}

	/**
	 * 1.2.0 — the Refusal_Guidance for the last sync, only when it stopped on a classified Central refusal. A state written by 1.1.2 has no
	 * reason recorded (null), so it shows no guidance until the next sync records one.
	 *
	 * @return array|null
	 */
	private static function last_sync_guidance( array $state ) {
		if ( Sync_Cursor_Store::OUTCOME_CENTRAL_ERROR !== $state['last_outcome'] || empty( $state['last_error_reason'] ) ) {
			return null;
		}
		return Refusal_Guidance::for_central_outcome( $state['last_error_reason'] );
	}

	private static function overview_sync_status( array $state, $running ) {
		if ( $running ) {
			return self::STATUS_RUNNING;
		}
		if ( null === $state['last_attempt_at'] ) {
			return self::STATUS_UNKNOWN;
		}
		switch ( $state['last_outcome'] ) {
			case Sync_Cursor_Store::OUTCOME_SUCCESS:
				return self::STATUS_OK;
			case Sync_Cursor_Store::OUTCOME_PARTIAL_FAILURE:
			case Sync_Cursor_Store::OUTCOME_CONTRACT_ERROR:
				return self::STATUS_ATTENTION;
			case Sync_Cursor_Store::OUTCOME_NOT_CONFIGURED:
				return self::STATUS_NOT_CONFIGURED;
			case Sync_Cursor_Store::OUTCOME_CENTRAL_ERROR:
				return self::STATUS_ATTENTION;
			default:
				return self::STATUS_UNKNOWN;
		}
	}

	// ================================================================== Settings

	/** W16 §6 — Central connection settings + connection test + Media mode, kept separate from operational/status content. */
	public function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'Settings', 'feedcentral-connector' ) );

		$base_url          = $this->settings->base_url();
		$credential_source = $this->credential_store->source();
		$last_test         = $this->settings->last_connection_test();

		// 1.2.0 — onboarding checklist (local state only, no HTTP call).
		( new Onboarding_Checklist( $this->settings, $this->credential_store, $this->cursor_store, $this->subscription_snapshot, $this->mapping_store ) )->render();

		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'FeedCentral Connection', 'feedcentral-connector' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Settings_Controller::NONCE_ACTION, Settings_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_save_settings" />';
		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row"><label for="ncc_credential">' . esc_html__( 'FeedCentral Credential', 'feedcentral-connector' ) . '</label></th><td>';
		$this->render_credential_field( $credential_source );
		echo '</td></tr>';

		echo '</tbody></table>';

		// The Base URL field stays inside THIS SAME form (submitted together, one button, one
		// controller call — never split into a second form). Field-test closure: a blank value
		// here now means "use the canonical FeedCentral endpoint" (Settings::DEFAULT_BASE_URL),
		// never an error — see Settings_Controller::handle_save(). This is what makes "paste
		// credential, Save, done" actually work with Base URL hidden behind this disclosure (§4/§8
		// of the governing brief: production sites should not need to know/type the API hostname;
		// TEST/local support is untouched — an explicit custom value here always wins).
		echo '<details class="ncc-advanced"><summary>' . esc_html__( 'Advanced: custom FeedCentral API address', 'feedcentral-connector' ) . '</summary>';
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row"><label for="ncc_base_url">' . esc_html__( 'FeedCentral Base URL', 'feedcentral-connector' ) . '</label></th>';
		echo '<td><input type="url" id="ncc_base_url" name="base_url" class="regular-text" value="' . esc_attr( $base_url ) . '" placeholder="' . esc_attr( Settings::DEFAULT_BASE_URL ) . '" />';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: the canonical FeedCentral API URL. */
				__( 'Leave blank to use the default FeedCentral endpoint (%s). Only set this to point at a different environment — a TEST endpoint, or localhost/127.0.0.1 during local development. HTTPS required (plain HTTP is only accepted for localhost/127.0.0.1).', 'feedcentral-connector' ),
				Settings::DEFAULT_BASE_URL
			)
		) . '</p></td></tr>';
		echo '</tbody></table></details>';

		submit_button( __( 'Save Settings', 'feedcentral-connector' ) );
		echo '</form>';
		echo '</div>';

		if ( Credential_Store::SOURCE_OPTION === $credential_source ) {
			echo '<div class="ncc-card ncc-card--wide ncc-danger-zone">';
			echo '<h2>' . esc_html__( 'Remove Credential', 'feedcentral-connector' ) . '</h2>';
			echo '<p class="description">' . esc_html__( 'Disconnects this site from FeedCentral. Sync stops until a new credential is configured; existing articles and settings are unaffected.', 'feedcentral-connector' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Remove the stored FeedCentral credential?', 'feedcentral-connector' ) ) . '\');">';
			wp_nonce_field( Settings_Controller::NONCE_ACTION, Settings_Controller::NONCE_FIELD );
			echo '<input type="hidden" name="action" value="news_central_connector_remove_credential" />';
			submit_button( __( 'Remove Stored Credential', 'feedcentral-connector' ), 'delete ncc-btn-destructive' );
			echo '</form>';
			echo '</div>';
		}

		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'Connection Test', 'feedcentral-connector' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Connection_Test_Controller::NONCE_ACTION, Connection_Test_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_test_connection" />';
		submit_button( __( 'Test Connection', 'feedcentral-connector' ), 'secondary' );
		echo '</form>';

		$this->render_last_test( $last_test );
		echo '</div>';

		$this->page_footer();
	}

	/**
	 * Publishing Policy wave — controls ONLY how a NEW FeedCentral article is first materialized;
	 * it never changes an already-created WordPress Post's editorial status (§ DECISIONS.md's
	 * Publishing Policy entry — WordPress/the editor owns that from the moment a Post exists).
	 */
	private function render_publishing_settings_section() {
		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'Publishing Policy', 'feedcentral-connector' ) . '</h2>';

		$mode = $this->publishing_settings->mode();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Publishing_Settings_Controller::NONCE_ACTION, Publishing_Settings_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_save_publishing_settings" />';
		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'New articles', 'feedcentral-connector' ) . '</th><td>';
		echo '<p><label><input type="radio" name="publishing_mode" value="' . esc_attr( Publishing_Mode::AUTO_PUBLISH ) . '"' . checked( Publishing_Mode::AUTO_PUBLISH, $mode, false ) . ' /> '
			. esc_html__( 'Auto Publish — publish new FeedCentral articles immediately.', 'feedcentral-connector' ) . '</label></p>';
		echo '<p><label><input type="radio" name="publishing_mode" value="' . esc_attr( Publishing_Mode::PENDING_REVIEW ) . '"' . checked( Publishing_Mode::PENDING_REVIEW, $mode, false ) . ' /> '
			. esc_html__( 'Pending Review — create new FeedCentral articles as Pending Review so an editor can review them before publishing.', 'feedcentral-connector' ) . '</label></p>';
		echo '<p><label><input type="radio" name="publishing_mode" value="' . esc_attr( Publishing_Mode::DRAFT ) . '"' . checked( Publishing_Mode::DRAFT, $mode, false ) . ' /> '
			. esc_html__( 'Draft — save new FeedCentral articles as Drafts.', 'feedcentral-connector' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'This setting only affects NEW articles created from this point forward. It never changes the status of an article already created by this plugin — once an article exists in WordPress, its Published/Pending/Draft state belongs to your site\'s editors, and FeedCentral will not change it during sync, retry, or any later update.', 'feedcentral-connector' ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Save Publishing Policy', 'feedcentral-connector' ) );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Onboarding wave — the WordPress user new FeedCentral articles are created under. Only ever
	 * applied when a Post is FIRST created (see Article_Materializer::create()); changing this
	 * setting never alters an article already imported. Eligible users are those with the
	 * `publish_posts` capability (the least-privileged capability that can actually own a
	 * published Post) — see Post_Author_Settings::ELIGIBLE_CAPABILITY.
	 */
	private function render_post_author_settings_section() {
		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'Post Author', 'feedcentral-connector' ) . '</h2>';

		if ( ! $this->post_author_settings->is_configured_author_valid() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The previously-selected Post Author is no longer available (deleted, or no longer able to publish). Please choose a new one below — existing articles are unaffected.', 'feedcentral-connector' ) . '</p></div>';
		}

		$eligible      = Post_Author_Settings::eligible_users();
		$configured_id = $this->post_author_settings->configured_user_id();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Post_Author_Settings_Controller::NONCE_ACTION, Post_Author_Settings_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_save_post_author" />';
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Author', 'feedcentral-connector' ) . '</th><td>';
		if ( empty( $eligible ) ) {
			echo '<p>' . esc_html__( 'No eligible WordPress user was found on this site (a user must be able to publish posts). A safe WordPress default will be used until one exists.', 'feedcentral-connector' ) . '</p>';
		} else {
			echo '<select name="post_author_id">';
			foreach ( $eligible as $user ) {
				echo '<option value="' . esc_attr( $user->ID ) . '"' . selected( (int) $user->ID, (int) $configured_id, false ) . '>' . esc_html( $user->display_name ) . '</option>';
			}
			echo '</select>';
		}
		echo '<p class="description">' . esc_html__( 'New FeedCentral articles are created under this WordPress user, for both scheduled and manual sync. Changing this never changes the author of an article already imported.', 'feedcentral-connector' ) . '</p>';
		echo '</td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save Post Author', 'feedcentral-connector' ) );
		echo '</form>';
		echo '</div>';
	}

	/** W15 §27, kept as-is, now living under Settings rather than the single legacy page. */
	private function render_media_settings_section() {
		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'Article Images', 'feedcentral-connector' ) . '</h2>';

		$mode = $this->media_settings->mode();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Media_Settings_Controller::NONCE_ACTION, Media_Settings_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_save_media_settings" />';
		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Image handling', 'feedcentral-connector' ) . '</th><td>';
		echo '<p><label><input type="radio" name="media_mode" value="' . esc_attr( Media_Mode::LOCALIZED ) . '"' . checked( Media_Mode::LOCALIZED, $mode, false ) . ' /> '
			. esc_html__( 'Localized — use the provider\'s article image as this Post\'s Featured Image. The image is downloaded once and hosted in your WordPress Media Library. (Default for new installations.)', 'feedcentral-connector' ) . '</label></p>';
		echo '<p><label><input type="radio" name="media_mode" value="' . esc_attr( Media_Mode::EXTERNAL ) . '"' . checked( Media_Mode::EXTERNAL, $mode, false ) . ' /> '
			. esc_html__( 'External — keep a reference to the source image URL only. No Featured Image is set, and no image is downloaded or stored on this site.', 'feedcentral-connector' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'Localized causes this site to download and permanently host copies of source images. You are responsible for ensuring that use is appropriate for your site and content rights. This setting does not constitute legal advice, and the presence of a source URL is not confirmation of a license to reuse the image. Neither option generates or alters images with AI.', 'feedcentral-connector' ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Save Image Settings', 'feedcentral-connector' ) );
		echo '</form>';
		echo '</div>';
	}

	// ================================================================== News Selection (Subscriptions)

	/**
	 * W13, enhanced W16 §8/§9 — explicit SUBSCRIBED vs MAPPED distinction and actionable mapping
	 * warnings. Still fetches taxonomy/subscriptions live (no local cache exists for the LIVE
	 * form — only Subscription_Snapshot's last-saved count is cached, used on Overview only), and
	 * still shows a safe message with NO form if Central cannot be reached (§22 of W13's own
	 * brief, unchanged).
	 */
	public function render_subscriptions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'News', 'feedcentral-connector' ) );

		$base_url = $this->settings->effective_base_url();
		if ( '' === $this->credential_store->get() ) {
			$this->render_connect_hero( __( 'Choose which FeedCentral topics reach this site, and map them to your WordPress categories — connect first to see the available topics.', 'feedcentral-connector' ) );
			self::render_empty_state(
				__( 'Choose what news reaches this site', 'feedcentral-connector' ),
				__( 'Once connected, every FeedCentral topic you subscribe to can be mapped to one or more of your existing WordPress categories.', 'feedcentral-connector' )
			);
			$this->page_footer();
			return;
		}

		$client   = new Central_Client( $this->transport, $base_url, $this->credential_store->get() );
		$taxonomy = $client->taxonomy();

		if ( Central_Result::TAXONOMY_LOADED !== $taxonomy->outcome() ) {
			self::render_central_error_notice( self::central_error_text( $taxonomy->outcome() ), $taxonomy->outcome() );
			$this->page_footer();
			return;
		}

		$items = $taxonomy->taxonomy_items();
		if ( empty( $items ) ) {
			self::render_empty_state(
				__( 'No news topics are available yet', 'feedcentral-connector' ),
				__( 'FeedCentral has not configured any topics for this account yet. Check back once your FeedCentral account has topics available.', 'feedcentral-connector' )
			);
			$this->page_footer();
			return;
		}

		$subscriptions_result = $client->subscriptions();
		$subscribed_keys      = ( Central_Result::SUBSCRIPTIONS_LOADED === $subscriptions_result->outcome() )
			? $subscriptions_result->category_keys()
			: array();

		$wp_categories = get_categories( array( 'hide_empty' => false ) );
		$live_term_ids = array();
		foreach ( $wp_categories as $wp_category ) {
			$live_term_ids[] = (int) $wp_category->term_id;
		}

		// Field-Test Issue #5 closure wave — this page's single goal, stated in plain language up
		// front, so the workflow (available topics → what you select → where it publishes) is
		// understandable before the admin reaches the table itself (§2/§3 of the governing brief).
		echo '<p class="ncc-page-intro">' . esc_html__( 'Choose which FeedCentral topics you want, then tell FeedCentral which WordPress category new articles for each topic should go into.', 'feedcentral-connector' ) . '</p>';

		if ( empty( $wp_categories ) ) {
			echo '<div class="notice notice-warning inline"><p>'
				. esc_html__( 'This site has no WordPress categories yet, so a subscribed topic has nowhere to publish.', 'feedcentral-connector' )
				. ' <a href="' . esc_url( admin_url( 'edit-tags.php?taxonomy=category&post_type=post' ) ) . '">' . esc_html__( 'Create a category', 'feedcentral-connector' ) . '</a>'
				. ', ' . esc_html__( 'then return here to map it.', 'feedcentral-connector' )
				. '</p></div>';
		}

		self::render_topic_mapping_assets();

		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'News Topics', 'feedcentral-connector' ) . '</h2>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Subscription_Controller::NONCE_ACTION, Subscription_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_save_subscriptions" />';
		// P0 fix — this page renders a mapping control for every offered topic below, so it must
		// tell Subscription_Controller::handle_save() to actually apply mapping changes (see
		// Subscription_Controller::MAPPING_FIELD_PRESENT's own doc comment).
		echo '<input type="hidden" name="' . esc_attr( Subscription_Controller::MAPPING_FIELD_PRESENT ) . '" value="1" />';

		echo '<table class="widefat"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Subscribe', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'News Topic', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Maps to WordPress Categories', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Status', 'feedcentral-connector' ) . '</th>'
			. '</tr></thead><tbody>';

		$offered_keys = array();

		foreach ( $items as $item ) {
			$key            = $item['key'];
			$offered_keys[] = $key;
			$is_subscribed  = in_array( $key, $subscribed_keys, true );
			$mapped_ids     = $this->mapping_store->get_for_key( $key );
			$field_id       = 'ncc_topic_' . sanitize_html_class( $key );

			$broken_ids = array_diff( $mapped_ids, $live_term_ids );

			echo '<tr>';
			echo '<td><input type="checkbox" id="' . esc_attr( $field_id ) . '" name="category_keys[]" value="' . esc_attr( $key ) . '"' . checked( $is_subscribed, true, false ) . ' /></td>';
			echo '<td><label for="' . esc_attr( $field_id ) . '">' . esc_html( $item['displayName'] ) . '</label></td>';
			echo '<td>';
			if ( empty( $wp_categories ) ) {
				echo esc_html__( 'No WordPress categories exist yet.', 'feedcentral-connector' );
			} else {
				self::render_topic_mapping_control( $key, $wp_categories, $mapped_ids, $is_subscribed );
			}
			echo '</td>';
			echo '<td>';
			self::render_subscription_status_cell( $is_subscribed, $mapped_ids, $broken_ids );
			echo '</td>';
			echo '</tr>';
		}

		// Central-taxonomy-compatibility fix — an already-subscribed Topic's category can be
		// disabled by Central after the fact (disabling has no dependency check and never touches
		// a Site's subscription row), so it stops appearing in $items entirely. Without this row,
		// the checkbox for it simply never rendered, and the very next unrelated Save silently
		// dropped it from Central's subscription set — a real "existing subscriptions are not
		// silently destroyed by taxonomy changes" violation, invisible to the admin until their
		// content stopped syncing. Rendered as its own explicit, pre-checked row (still named
		// category_keys[], so unchecking + saving genuinely unsubscribes it) rather than a hidden
		// field, so the admin makes a conscious choice instead of the row just vanishing.
		foreach ( $subscribed_keys as $key ) {
			if ( in_array( $key, $offered_keys, true ) ) {
				continue;
			}

			$mapped_ids = $this->mapping_store->get_for_key( $key );
			$field_id   = 'ncc_topic_' . sanitize_html_class( $key );
			$broken_ids = array_diff( $mapped_ids, $live_term_ids );

			echo '<tr>';
			echo '<td><input type="checkbox" id="' . esc_attr( $field_id ) . '" name="category_keys[]" value="' . esc_attr( $key ) . '" checked="checked" /></td>';
			echo '<td><label for="' . esc_attr( $field_id ) . '">' . esc_html( $key ) . '</label></td>';
			echo '<td>';
			if ( empty( $wp_categories ) ) {
				echo esc_html__( 'No WordPress categories exist yet.', 'feedcentral-connector' );
			} else {
				self::render_topic_mapping_control( $key, $wp_categories, $mapped_ids, true );
			}
			echo '</td>';
			echo '<td>';
			self::render_status_badge( self::STATUS_ATTENTION );
			echo ' ' . esc_html__( 'No longer offered by FeedCentral — uncheck and save to unsubscribe.', 'feedcentral-connector' );
			if ( ! empty( $broken_ids ) ) {
				echo '<br />';
				self::render_status_badge( self::STATUS_ATTENTION );
				echo ' ' . esc_html__( 'Mapping references a deleted WordPress category — choose a different category and save.', 'feedcentral-connector' );
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		submit_button( __( 'Save Topics &amp; Mapping', 'feedcentral-connector' ) );
		echo '</form>';
		echo '</div>';

		$this->page_footer();
	}

	/**
	 * Field-test closure — the "Maps to WordPress Categories" compact multi-select combobox.
	 * The real <select multiple> (identical name/value/selected shape to before this closure —
	 * every existing Subscription_Controller/backend test keeps passing unchanged) stays in the
	 * DOM and fully functional at ALL times, including with JavaScript disabled — it is never
	 * hidden or given the disabled attribute, so a no-JS admin always has a working, if visually
	 * plain, multi-select. The button/panel markup around it is a JS-enhanced compact
	 * presentation layer: closed by default, shows a short summary, and syncs its selections
	 * onto the real <select> so form submission is byte-identical to before.
	 *
	 * Not disabling the underlying control when a Topic is unsubscribed is deliberate, not an
	 * oversight — Subscription_Controller::handle_save() only ever writes a mapping for a
	 * category_key present in THIS submission's checked Subscribe boxes (§9 RETAIN, DON'T
	 * DESTROY already enforces this one level up), so whatever this control submits for an
	 * unsubscribed Topic is provably never read. This is what makes it safe to keep it fully
	 * interactive (so an admin can map a Topic in the same Save as first subscribing to it, with
	 * or without JavaScript) while still visually de-emphasizing it via CSS alone.
	 *
	 * Real field-test follow-up — widened to public (same "widen for a sibling page to share"
	 * precedent as render_admin_css()/render_status_badge()/Setup_Page::step_label()) so
	 * Setup_Page's own Map Categories step can reuse this exact component instead of a raw
	 * <select multiple size="4">. Mapping is genuinely one-to-many by design (Category_Mapping_
	 * Store's own doc comment: "Central category key => list of WordPress category term ids";
	 * Article_Materializer::wp_set_post_categories() assigns every resolved id) — a plain native
	 * multi-select requiring Ctrl/Cmd-click is real, pre-existing UX debt this component already
	 * solved once for the News/Subscriptions page; Setup's wizard reused the wrong markup.
	 */
	public static function render_topic_mapping_control( $key, array $wp_categories, array $mapped_ids, $is_subscribed ) {
		$selected_names = array();
		foreach ( $wp_categories as $wp_category ) {
			if ( in_array( (int) $wp_category->term_id, $mapped_ids, true ) ) {
				$selected_names[] = $wp_category->name;
			}
		}

		$wrapper_class = 'ncc-ms' . ( $is_subscribed ? '' : ' ncc-ms-dim' );
		$show_search   = count( $wp_categories ) > self::MAPPING_SEARCH_THRESHOLD;

		echo '<div class="' . esc_attr( $wrapper_class ) . '" data-ncc-ms data-ncc-ms-subscribed="' . ( $is_subscribed ? '1' : '0' ) . '">';

		echo '<button type="button" class="ncc-ms-button" aria-haspopup="listbox" aria-expanded="false">'
			. '<span class="ncc-ms-summary">' . esc_html( self::mapping_summary_label( $selected_names ) ) . '</span>'
			. '<span class="ncc-ms-caret" aria-hidden="true">&#9662;</span></button>';

		echo '<div class="ncc-ms-panel" hidden>';
		if ( $show_search ) {
			echo '<input type="text" class="ncc-ms-search" placeholder="' . esc_attr__( 'Search categories…', 'feedcentral-connector' ) . '" aria-label="' . esc_attr__( 'Search WordPress categories', 'feedcentral-connector' ) . '" />';
		}
		echo '<ul class="ncc-ms-options" role="listbox" aria-multiselectable="true">';
		foreach ( $wp_categories as $wp_category ) {
			$term_id     = (int) $wp_category->term_id;
			$is_selected = in_array( $term_id, $mapped_ids, true );
			echo '<li role="option" aria-selected="' . ( $is_selected ? 'true' : 'false' ) . '" data-value="' . esc_attr( $term_id ) . '" tabindex="-1" class="ncc-ms-option' . ( $is_selected ? ' is-selected' : '' ) . '">'
				. '<span class="ncc-ms-check" aria-hidden="true"></span>'
				. '<span class="ncc-ms-option-label">' . esc_html( $wp_category->name ) . '</span></li>';
		}
		echo '</ul></div>';

		echo '<select name="wp_categories[' . esc_attr( $key ) . '][]" multiple="multiple" class="ncc-ms-native">';
		foreach ( $wp_categories as $wp_category ) {
			$selected = in_array( (int) $wp_category->term_id, $mapped_ids, true );
			echo '<option value="' . esc_attr( $wp_category->term_id ) . '"' . selected( $selected, true, false ) . '>'
				. esc_html( $wp_category->name ) . '</option>';
		}
		echo '</select>';

		echo '</div>';
	}

	/**
	 * Field-Test Issue #5 closure wave — the News table's Status cell, extracted so the same
	 * SUBSCRIBED/MAPPED-are-independent-facts logic (§8/§9, unchanged) is applied identically to
	 * both the normally-offered rows and the "no longer offered" legacy rows below them, and so a
	 * topic that is simply NOT selected always shows a calm, explicit "Not selected" instead of a
	 * blank cell — a real state (§4 of the closure brief), not a rendering gap. A topic that is not
	 * currently subscribed never shows a stale "Mapped" claim for a leftover mapping — the mapping
	 * has no effect while unsubscribed, so implying otherwise would mislead, not just look odd.
	 */
	private static function render_subscription_status_cell( $is_subscribed, array $mapped_ids, array $broken_ids ) {
		if ( ! $is_subscribed ) {
			echo '<span class="ncc-status-muted">' . esc_html__( 'Not selected', 'feedcentral-connector' ) . '</span>';
			return;
		}

		self::render_status_badge( self::STATUS_OK );
		echo ' ' . esc_html__( 'Subscribed', 'feedcentral-connector' );

		echo '<br />';
		if ( empty( $mapped_ids ) ) {
			self::render_status_badge( self::STATUS_ATTENTION );
			echo ' ' . esc_html__( 'Needs mapping — new articles in this topic cannot publish.', 'feedcentral-connector' );
		} elseif ( ! empty( $broken_ids ) ) {
			self::render_status_badge( self::STATUS_ATTENTION );
			echo ' ' . esc_html__( 'Mapping references a deleted WordPress category — choose a different category and save.', 'feedcentral-connector' );
		} else {
			self::render_status_badge( self::STATUS_OK );
			echo ' ' . esc_html__( 'Mapped', 'feedcentral-connector' );
		}
	}

	/** @param string[] $selected_names Already in display order (the WordPress category list's own order). */
	private static function mapping_summary_label( array $selected_names ) {
		$count = count( $selected_names );
		if ( 0 === $count ) {
			return __( 'Select WordPress categories…', 'feedcentral-connector' );
		}
		if ( 1 === $count ) {
			return $selected_names[0];
		}
		return sprintf(
			/* translators: 1: the first selected category's name, 2: how many additional categories are also selected */
			__( '%1$s +%2$d', 'feedcentral-connector' ),
			$selected_names[0],
			$count - 1
		);
	}

	/**
	 * CSS + vanilla JS (no third-party library — matches this plugin's existing no-build-step,
	 * inline-asset convention, e.g. render_admin_css()) for the compact multi-select combobox.
	 * Printed once, only on the page that actually uses it (News/Subscriptions), guarded the same
	 * way render_admin_css() guards the shared, every-page stylesheet.
	 */
	public static function render_topic_mapping_assets() {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;

		self::enqueue_asset( 'style', 'feedcentral-connector-topic-mapping', 'assets/css/topic-mapping.css' );

		// Progressive enhancement only: the real <select multiple> above already works with zero
		// JavaScript. This script turns it into a closed-by-default, searchable combobox and
		// keeps the two in sync — it never becomes the only way to set a mapping.
		self::enqueue_asset( 'script', 'feedcentral-connector-topic-mapping', 'assets/js/topic-mapping.js' );
		wp_add_inline_script(
			'feedcentral-connector-topic-mapping',
			'window.nccTopicMapping = ' . wp_json_encode( array( 'placeholder' => __( 'Select WordPress categories…', 'feedcentral-connector' ) ) ) . ';',
			'before'
		);
	}

	// ================================================================== Sync

	/** W14, enhanced W16 §10/§11/§12 — sync status/manual trigger plus cron visibility+repair. */
	public function render_sync() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'Publishing', 'feedcentral-connector' ) );
		$this->render_held_articles_notice();

		$state   = $this->cursor_store->state();
		$running = $this->sync_lock->is_locked();

		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'Sync Status', 'feedcentral-connector' ) . '</h2>';
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'feedcentral-connector' ) . '</th><td>';
		self::render_status_badge( self::overview_sync_status( $state, $running ) );
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Cursor', 'feedcentral-connector' ) . '</th><td>' . esc_html(
			null !== $state['cursor']
				? __( 'Configured — incremental sync has succeeded at least once.', 'feedcentral-connector' )
				: __( 'Not configured yet — no successful sync has run.', 'feedcentral-connector' )
		) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Last attempt', 'feedcentral-connector' ) . '</th><td>'
			. esc_html( self::format_timestamp( $state['last_attempt_at'] ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Last success', 'feedcentral-connector' ) . '</th><td>'
			. esc_html( self::format_timestamp( $state['last_success_at'] ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Last outcome', 'feedcentral-connector' ) . '</th><td>'
			. esc_html( null !== $state['last_outcome'] ? $state['last_outcome'] : __( 'None yet', 'feedcentral-connector' ) ) . '</td></tr>';

		if ( ! empty( $state['last_error_summary'] ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Last error', 'feedcentral-connector' ) . '</th><td>'
				. esc_html( $state['last_error_summary'] );
			// 1.2.0 — what to do about it, with the matching link (plans, usage, reconnect, troubleshooting).
			$guidance = self::last_sync_guidance( $state );
			if ( null !== $guidance ) {
				Refusal_Guidance::render_actions( $guidance['actions'] );
			}
			echo '</td></tr>';
		}

		if ( null !== $state['last_counts'] ) {
			// Field-Test Issue #5 — a human summary replaces the raw `received=N created=N ...`
			// counter blob here; the full raw counts remain available on Diagnostics for support
			// use (Part 12/28 — detailed counts belong there, not on a page a normal site owner
			// reads regularly).
			$created = (int) $state['last_counts']['created'];
			$failed  = (int) $state['last_counts']['failed'];
			echo '<tr><th scope="row">' . esc_html__( 'Last run result', 'feedcentral-connector' ) . '</th><td>' . esc_html(
				$created > 0
					? sprintf(
						/* translators: %d: number of new articles added on the last sync run */
						_n( '%d new article added.', '%d new articles added.', $created, 'feedcentral-connector' ),
						$created
					)
					: __( 'No new articles on the last run.', 'feedcentral-connector' )
			);
			if ( $failed > 0 ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %d: number of articles that failed on the last sync run */
						_n( '%d article needs attention.', '%d articles need attention.', $failed, 'feedcentral-connector' ),
						$failed
					)
				);
			}
			echo ' <span class="description">(<a href="' . esc_url( self::page_url( self::DIAGNOSTICS_SLUG ) ) . '">' . esc_html__( 'full counts in Diagnostics', 'feedcentral-connector' ) . '</a>)</span>';
			echo '</td></tr>';
			if ( (int) $state['last_counts']['pages'] === Sync_Controller::MAX_PAGES_PER_RUN ) {
				// A run that walks its whole page budget without adding anything is ALSO what an Evaluation Trial whose daily
				// allowance is used up looks like. Say so (one bounded, silent-on-failure Trial lookup, only in this case) rather
				// than implying content is merely still being worked through.
				$trial_note = $this->trial_allowance_used_note();
				if ( null !== $trial_note ) {
					echo '<tr><th scope="row">' . esc_html__( 'Trial allowance', 'feedcentral-connector' ) . '</th><td>' . esc_html( $trial_note ) . '</td></tr>';
				} else {
					echo '<tr><th scope="row">' . esc_html__( 'Backlog', 'feedcentral-connector' ) . '</th><td>'
						. esc_html__( 'The last run used its full page budget — more content may remain; the next run (manual or scheduled) continues automatically.', 'feedcentral-connector' ) . '</td></tr>';
				}
			}
			if ( ! empty( $state['last_counts']['rate_limited'] ) ) {
				echo '<tr><th scope="row">' . esc_html__( 'Import limit reached', 'feedcentral-connector' ) . '</th><td>';
				self::render_status_badge( self::STATUS_ATTENTION );
				echo ' ' . esc_html(
					sprintf(
						/* translators: %d: number of articles held back this run */
						__( '%d article(s) were held back by your "Maximum new articles" setting below — they were not lost, and will be created on a future sync.', 'feedcentral-connector' ),
						(int) $state['last_counts']['rate_limited']
					)
				) . '</td></tr>';
			}
		}

		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Sync_Now_Controller::NONCE_ACTION, Sync_Now_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_sync_now" />';
		submit_button( __( 'Sync Now', 'feedcentral-connector' ), 'primary' );
		echo '</form>';
		echo '</div>';

		echo '<div class="ncc-section-title">' . esc_html__( 'Configuration', 'feedcentral-connector' ) . '</div>';
		$this->render_sync_settings_section();
		$this->render_publishing_settings_section();
		$this->render_post_author_settings_section();
		$this->render_cron_section();

		$this->page_footer();
	}

	/**
	 * Content Sync wave — "Check for news" (sync interval) and "Maximum new articles" (per-run
	 * import volume). Two separate knobs, deliberately: interval bounds the number of
	 * `consumer.feed.read` requests this Site spends (each poll costs exactly 1, regardless of
	 * how much content it returns); max-new-articles bounds how many NEW WordPress Posts a single
	 * run may create, independent of request cost — and, as a natural consequence, also bounds the
	 * effective PUBLISH rate for a Site using Auto Publish (a Post's status is decided once, at
	 * creation). No separate "publication pace" control exists — see this class's own settings
	 * page copy below for why.
	 */
	/**
	 * Explanation for the Sync page when an Evaluation Trial's daily article allowance is already used up: the sync then legitimately adds nothing
	 * until the next day. Returns null — meaning "show the generic backlog text instead" — unless the Site is connected, in a Trial, and Central
	 * reports no allowance left today. A single bounded GET /api/v1/trial; any failure is silent (null).
	 *
	 * @return string|null
	 */
	private function trial_allowance_used_note() {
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

		$limit = isset( $data['dailyLimit'] ) ? max( 1, (int) $data['dailyLimit'] ) : 1;
		return sprintf(
			/* translators: %d: the Evaluation Trial's daily article limit */
			_n(
				'Your Evaluation Trial delivers %d article per day and today\'s article has already been delivered, so no more are added until tomorrow. This is expected — nothing is wrong and nothing is lost; the next run continues automatically.',
				'Your Evaluation Trial delivers %d articles per day and today\'s articles have already been delivered, so no more are added until tomorrow. This is expected — nothing is wrong and nothing is lost; the next run continues automatically.',
				$limit,
				'feedcentral-connector'
			),
			$limit
		);
	}

	private function render_sync_settings_section() {
		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'Content Sync Settings', 'feedcentral-connector' ) . '</h2>';

		$interval = $this->sync_settings->interval();
		$max_new  = $this->sync_settings->max_new_articles_per_run();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Sync_Settings_Controller::NONCE_ACTION, Sync_Settings_Controller::NONCE_FIELD );
		echo '<input type="hidden" name="action" value="news_central_connector_save_sync_settings" />';
		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row"><label for="ncc_sync_interval">' . esc_html__( 'Check for news', 'feedcentral-connector' ) . '</label></th><td>';
		echo '<select id="ncc_sync_interval" name="sync_interval">';
		foreach ( self::sync_interval_labels() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $interval, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'How often this site asks FeedCentral for new content. WordPress schedules this via WP-Cron, which only runs on real site visits — on a low-traffic site, an actual run may land later than the exact interval. "Manual only" never schedules automatic checks; use the Sync Now button above whenever you want.', 'feedcentral-connector' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="ncc_max_new_articles">' . esc_html__( 'Maximum new articles', 'feedcentral-connector' ) . '</label></th><td>';
		echo '<input type="number" id="ncc_max_new_articles" name="max_new_articles_per_run" min="1" max="' . esc_attr( Sync_Settings::MAX_NEW_ARTICLES_CEILING ) . '" value="' . esc_attr( $max_new ) . '" class="small-text" />';
		echo '<p class="description">' . esc_html__( 'The most new FeedCentral articles this site will create per check. Any remaining available articles are never lost — they are created on a later check, a few at a time. If your Publishing Policy above is set to Auto Publish, this is also the effective limit on how many articles can go live per check.', 'feedcentral-connector' ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Save Content Sync Settings', 'feedcentral-connector' ) );
		echo '</form>';
		echo '</div>';
	}

	/** @return array<string,string> Interval key => human label, in the same order Sync_Settings::valid_intervals() defines. */
	private static function sync_interval_labels() {
		return array(
			Sync_Settings::INTERVAL_MANUAL           => __( 'Manual only', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_15_MINUTES => __( 'Every 15 minutes', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_30_MINUTES => __( 'Every 30 minutes', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_HOURLY           => __( 'Hourly (default)', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_2_HOURS    => __( 'Every 2 hours', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_6_HOURS    => __( 'Every 6 hours', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_EVERY_12_HOURS   => __( 'Every 12 hours', 'feedcentral-connector' ),
			Sync_Settings::INTERVAL_DAILY            => __( 'Daily', 'feedcentral-connector' ),
		);
	}

	/** W16 §12 — visibility only; a repair action is offered ONLY when the hook is genuinely missing AND the Site hasn't deliberately chosen manual-only sync. */
	private function render_cron_section() {
		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'Automatic Sync (WP-Cron)', 'feedcentral-connector' ) . '</h2>';

		$status = $this->cron_controller->status();

		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Scheduled', 'feedcentral-connector' ) . '</th><td>';
		if ( $status['manual'] ) {
			self::render_status_badge( self::STATUS_OK );
			echo ' ' . esc_html__( 'Not scheduled — this site is configured for manual sync only (see Content Sync Settings below).', 'feedcentral-connector' );
		} elseif ( $status['scheduled'] ) {
			self::render_status_badge( self::STATUS_OK );
			echo ' ' . esc_html__( 'Yes', 'feedcentral-connector' );
		} else {
			self::render_status_badge( self::STATUS_ATTENTION );
			echo ' ' . esc_html__( 'No — automatic sync is not currently scheduled.', 'feedcentral-connector' );
		}
		echo '</td></tr>';

		if ( $status['scheduled'] ) {
			echo '<tr><th scope="row">' . esc_html__( 'Next run', 'feedcentral-connector' ) . '</th><td>' . esc_html( self::format_timestamp( $status['next_run_at'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		if ( ! $status['scheduled'] && ! $status['manual'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( Cron_Controller::NONCE_ACTION, Cron_Controller::NONCE_FIELD );
			echo '<input type="hidden" name="action" value="news_central_connector_repair_schedule" />';
			submit_button( __( 'Re-schedule Automatic Sync', 'feedcentral-connector' ), 'secondary' );
			echo '</form>';
		}
		echo '</div>';
	}

	// ================================================================== Media

	/** W16 §13/§14/§15 — current media state + a paginated, bounded list, with a safe single-Post retry action. */
	public function render_media() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'Media', 'feedcentral-connector' ) );
		self::render_ai_media_subnav( self::MEDIA_SLUG );

		// Content Sync UX wave — image handling settings now live directly on this page (moved
		// from Settings, §8/§14 of the governing brief: "Publishing-related settings in their
		// appropriate area" — Article Images belongs under AI & Media, not the connection screen).
		$this->render_media_settings_section();

		$page = max( 1, Request_Input::query_int( 'paged' ) ); // Read-only pagination.
		$page = max( 1, $page );

		// W16 §2 follow-up — a practical filter over CURRENT (W15) data only; read-only GET, no
		// nonce needed (mirrors the existing 'paged' handling), never a search over a
		// backend capability that doesn't exist yet.
		$valid_statuses = array(
			Media_Materializer::STATUS_EXTERNAL,
			Media_Materializer::STATUS_LOCALIZED,
			Media_Materializer::STATUS_UNCHANGED,
			Media_Materializer::STATUS_NO_IMAGE,
			Media_Materializer::STATUS_UNAVAILABLE,
			Media_Materializer::STATUS_REJECTED,
			Media_Materializer::STATUS_PRESERVED,
			// ROLLOUT READINESS WAVE follow-up — a valid, deliberate terminal state (explicit
			// Site opt-out), never an issue; deliberately NOT added to the $is_issue array below.
			Media_Materializer::STATUS_SUPPRESSED,
		);
		$status_filter = Request_Input::query_text( 'media_status' ); // Read-only value, validated against an allowlist before use.
		if ( ! in_array( $status_filter, $valid_statuses, true ) ) {
			$status_filter = '';
		}

		$list = $this->media_list_query->page( $page, Media_List_Query::DEFAULT_PER_PAGE, '' !== $status_filter ? $status_filter : null );

		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'Materialized Articles', 'feedcentral-connector' ) . '</h2>';

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="ncc-table-toolbar">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::MEDIA_SLUG ) . '" />';
		echo '<label for="ncc_media_status">' . esc_html__( 'Filter by status', 'feedcentral-connector' ) . '</label>';
		echo '<select id="ncc_media_status" name="media_status" onchange="this.form.submit()">';
		echo '<option value="">' . esc_html__( 'All', 'feedcentral-connector' ) . '</option>';
		foreach ( $valid_statuses as $status_option ) {
			echo '<option value="' . esc_attr( $status_option ) . '"' . selected( $status_filter, $status_option, false ) . '>' . esc_html( self::media_status_label( $status_option ) ) . '</option>';
		}
		echo '</select> <noscript><button type="submit" class="button">' . esc_html__( 'Filter', 'feedcentral-connector' ) . '</button></noscript>';
		echo '</form>';

		if ( empty( $list['items'] ) ) {
			if ( '' !== $status_filter ) {
				echo '<p>' . esc_html__( 'No articles match this filter.', 'feedcentral-connector' ) . '</p>';
			} else {
				self::render_empty_state(
					__( 'No media has been processed yet', 'feedcentral-connector' ),
					__( 'Once FeedCentral articles sync in, any article images will appear here — either as external references, or downloaded into your Media Library if you enable Localized mode in Settings.', 'feedcentral-connector' )
				);
			}
			echo '</div>';
			$this->page_footer();
			return;
		}

		echo '<table class="widefat"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Post', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Source Image', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Status', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Featured Image', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Provenance', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Action', 'feedcentral-connector' ) . '</th>'
			. '</tr></thead><tbody>';

		foreach ( $list['items'] as $row ) {
			echo '<tr>';
			echo '<td><a href="' . esc_url( admin_url( 'post.php?post=' . $row['post_id'] . '&action=edit' ) ) . '">' . esc_html( $row['post_title'] ) . '</a></td>';
			echo '<td>' . ( null !== $row['image_url'] ? '<a href="' . esc_url( $row['image_url'] ) . '">' . esc_html__( 'Source', 'feedcentral-connector' ) . '</a>' : esc_html__( 'None', 'feedcentral-connector' ) ) . '</td>';
			echo '<td>';
			$is_issue = in_array( $row['status'], array( Media_Materializer::STATUS_UNAVAILABLE, Media_Materializer::STATUS_REJECTED ), true );
			self::render_status_badge( null === $row['status'] ? self::STATUS_UNKNOWN : ( $is_issue ? self::STATUS_ATTENTION : self::STATUS_OK ) );
			echo ' ' . esc_html( null !== $row['status'] ? self::media_status_label( $row['status'] ) : '—' );
			echo '</td>';
			echo '<td>';
			if ( $row['attachment_id'] > 0 ) {
				echo esc_html( '#' . $row['attachment_id'] );
				if ( $row['manual_override'] ) {
					echo '<br />';
					self::render_status_badge( self::STATUS_OK );
					echo ' ' . esc_html__( 'Manually set — preserved by design.', 'feedcentral-connector' );
				}
			} else {
				echo esc_html__( 'None', 'feedcentral-connector' );
			}
			echo '</td>';
			echo '<td>' . ( null !== $row['source_name'] ? esc_html( $row['source_name'] ) : esc_html__( 'Unknown source', 'feedcentral-connector' ) ) . '</td>';
			echo '<td>';
			if ( $is_issue ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( Media_Retry_Controller::NONCE_ACTION, Media_Retry_Controller::NONCE_FIELD );
				echo '<input type="hidden" name="action" value="news_central_connector_media_retry" />';
				echo '<input type="hidden" name="post_id" value="' . esc_attr( $row['post_id'] ) . '" />';
				submit_button( __( 'Retry', 'feedcentral-connector' ), 'secondary', 'submit', false );
				echo '</form>';
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		$media_base_url = '' !== $status_filter ? add_query_arg( 'media_status', $status_filter, self::page_url( self::MEDIA_SLUG ) ) : self::page_url( self::MEDIA_SLUG );

		echo '<p class="ncc-pagination">';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page - 1, $media_base_url ) ) . '">' . esc_html__( '&laquo; Previous', 'feedcentral-connector' ) . '</a> ';
		}
		if ( $list['has_more'] ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page + 1, $media_base_url ) ) . '">' . esc_html__( 'Next &raquo;', 'feedcentral-connector' ) . '</a>';
		}
		echo '</p>';
		echo '</div>';

		$this->page_footer();
	}

	// ================================================================== AI Usage

	/**
	 * W18 — read-only AI generation status/usage/cost for this Site, over the
	 * AiUsageRequest/AiBudgetDay/SiteArticleContent ledger W17 already writes on Central. A
	 * remote GET on every render, the same documented exception News Selection already
	 * establishes (this page manages nothing locally to show without it) — never writes
	 * anything, never calls an AI provider itself (this plugin holds no AI key — LOCKED).
	 */
	public function render_ai_usage() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'AI Usage', 'feedcentral-connector' ) );
		self::render_ai_media_subnav( self::AI_USAGE_SLUG );

		$base_url = $this->settings->effective_base_url();
		if ( '' === $this->credential_store->get() ) {
			self::render_empty_state(
				__( 'Connect FeedCentral to view AI usage', 'feedcentral-connector' ),
				__( 'Once connected, this page shows whether AI text rewriting is enabled for this Site and how much of the shared daily AI budget has been used.', 'feedcentral-connector' ),
				__( 'Connect FeedCentral', 'feedcentral-connector' ),
				Setup_Page::page_url()
			);
			$this->page_footer();
			return;
		}

		$client = new Central_Client( $this->transport, $base_url, $this->credential_store->get() );
		$result = $client->ai_usage();

		if ( Central_Result::AI_USAGE_LOADED !== $result->outcome() ) {
			self::render_central_error_notice( self::ai_usage_error_text( $result->outcome() ) );
			$this->page_footer();
			return;
		}

		$data = $result->ai_usage();

		if ( empty( $data['aiEnabled'] ) ) {
			self::render_empty_state(
				__( 'AI rewriting is not enabled for this Site', 'feedcentral-connector' ),
				__( 'Content is delivered exactly as published by the source — never rewritten. AI rewriting availability depends on this Site\'s FeedCentral plan.', 'feedcentral-connector' ),
				__( 'Manage plan in Portal', 'feedcentral-connector' ),
				'https://portal.feedcentral.io/'
			);
			$this->page_footer();
			return;
		}

		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'AI rewriting', 'feedcentral-connector' ) . '</th><td>';
		self::render_status_badge( self::STATUS_OK );
		echo ' ' . esc_html__( 'Enabled for this Site', 'feedcentral-connector' );
		echo '</td></tr>';
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Generation status', 'feedcentral-connector' ) . '</h2>';
		$counts = $data['generationCounts'];
		echo '<table class="widefat"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Pending', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Running', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Completed', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Failed', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Rejected', 'feedcentral-connector' ) . '</th>'
			. '</tr></thead><tbody><tr>'
			. '<td>' . esc_html( (string) (int) $counts['pending'] ) . '</td>'
			. '<td>' . esc_html( (string) (int) $counts['running'] ) . '</td>'
			. '<td>' . esc_html( (string) (int) $counts['completed'] ) . '</td>'
			. '<td>' . esc_html( (string) (int) $counts['failed'] ) . '</td>'
			. '<td>' . esc_html( (string) (int) $counts['rejected'] ) . '</td>'
			. '</tr></tbody></table>';

		echo '<h2>' . esc_html__( 'Usage today (UTC)', 'feedcentral-connector' ) . '</h2>';
		$today = $data['today'];
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Date', 'feedcentral-connector' ) . '</th><td>' . esc_html( (string) $today['quotaDate'] ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Requests', 'feedcentral-connector' ) . '</th><td>' . esc_html( (string) (int) $today['requestCount'] ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Tokens (input / output / total)', 'feedcentral-connector' ) . '</th><td>'
			. esc_html( sprintf( '%d / %d / %d', (int) $today['inputTokens'], (int) $today['outputTokens'], (int) $today['totalTokens'] ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Estimated cost', 'feedcentral-connector' ) . '</th><td>';
		if ( null !== $today['estimatedCostUsd'] ) {
			echo esc_html( '$' . number_format( (float) $today['estimatedCostUsd'], 4 ) );
			if ( ! empty( $today['isEstimatedCost'] ) ) {
				echo ' <em>(' . esc_html__( 'estimated, not a provider-billed actual', 'feedcentral-connector' ) . ')</em>';
			}
		} else {
			echo esc_html__( 'No usage today.', 'feedcentral-connector' );
		}
		echo '</td></tr>';
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'AI request budget', 'feedcentral-connector' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'This is a PLATFORM-WIDE daily ceiling shared by every FeedCentral Site, not an allocation specific to this Site.', 'feedcentral-connector' ) . '</p>';
		$budget = $data['budget'];
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'feedcentral-connector' ) . '</th><td>';
		if ( ! empty( $budget['exhausted'] ) ) {
			self::render_status_badge( self::STATUS_QUOTA_EXHAUSTED );
			echo ' ' . esc_html__( 'Exhausted for today — generation is paused platform-wide until the next UTC day.', 'feedcentral-connector' );
		} else {
			self::render_status_badge( self::STATUS_OK );
			echo ' ' . esc_html__( 'Available', 'feedcentral-connector' );
		}
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Ceiling / used / remaining', 'feedcentral-connector' ) . '</th><td>'
			. esc_html( sprintf( '%d / %d / %d', (int) $budget['ceiling'], (int) $budget['used'], (int) $budget['remaining'] ) ) . '</td></tr>';
		echo '</tbody></table>';

		if ( ! empty( $data['latestSuccess'] ) || ! empty( $data['latestFailure'] ) ) {
			echo '<h2>' . esc_html__( 'Latest activity', 'feedcentral-connector' ) . '</h2>';
			echo '<table class="form-table"><tbody>';
			if ( ! empty( $data['latestSuccess'] ) ) {
				echo '<tr><th scope="row">' . esc_html__( 'Latest successful generation', 'feedcentral-connector' ) . '</th><td>'
					. esc_html( ( $data['latestSuccess']['title'] ?? '' ) . ' — ' . ( $data['latestSuccess']['occurredAt'] ?? '' ) ) . '</td></tr>';
			}
			if ( ! empty( $data['latestFailure'] ) ) {
				echo '<tr><th scope="row">' . esc_html__( 'Latest failure category', 'feedcentral-connector' ) . '</th><td>'
					. esc_html( ( $data['latestFailure']['reason'] ?? '' ) . ' — ' . ( $data['latestFailure']['occurredAt'] ?? '' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Recent generations', 'feedcentral-connector' ) . '</h2>';
		if ( empty( $data['recentGenerations'] ) ) {
			echo '<p>' . esc_html__( 'No AI generation activity for this Site yet.', 'feedcentral-connector' ) . '</p>';
			$this->page_footer();
			return;
		}

		echo '<table class="widefat"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Title', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Status', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Generated by', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Tokens', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Updated', 'feedcentral-connector' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $data['recentGenerations'] as $row ) {
			$status   = isset( $row['status'] ) ? (string) $row['status'] : '';
			$is_issue = in_array( $status, array( 'Failed', 'Rejected' ), true );
			echo '<tr>';
			echo '<td>' . esc_html( ! empty( $row['title'] ) ? $row['title'] : '—' ) . '</td>';
			echo '<td>';
			self::render_status_badge( $is_issue ? self::STATUS_ATTENTION : self::STATUS_OK );
			echo ' ' . esc_html( $status );
			if ( $is_issue && ! empty( $row['failureReason'] ) ) {
				echo '<br /><em>' . esc_html( $row['failureReason'] ) . '</em>';
			}
			echo '</td>';
			echo '<td>' . esc_html__( 'FeedCentral AI', 'feedcentral-connector' ) . '</td>';
			echo '<td>' . esc_html( null !== ( $row['totalTokens'] ?? null ) ? (string) (int) $row['totalTokens'] : '—' ) . '</td>';
			echo '<td>' . esc_html( $row['updatedAt'] ?? '' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$this->page_footer();
	}

	private static function ai_usage_error_text( $outcome ) {
		switch ( $outcome ) {
			case Central_Result::UNAUTHENTICATED:
				return __( 'Authentication failed. Check the configured credential.', 'feedcentral-connector' );
			case Central_Result::SCOPE_DENIED:
				return __( 'This credential does not have ai.usage.read access. Contact your FeedCentral administrator.', 'feedcentral-connector' );
			case Central_Result::FORBIDDEN:
				return __( 'Access denied by FeedCentral.', 'feedcentral-connector' );
			case Central_Result::RATE_LIMITED:
				return __( 'Rate limited by FeedCentral. Try again shortly.', 'feedcentral-connector' );
			case Central_Result::UNAVAILABLE:
				return __( 'FeedCentral is unreachable. AI usage cannot be loaded right now.', 'feedcentral-connector' );
			default:
				return __( 'FeedCentral returned an unexpected response. AI usage cannot be loaded right now.', 'feedcentral-connector' );
		}
	}

	/**
	 * W21 — read-only image-generation/enhancement status/usage, over the
	 * ArticleGeneratedImage/AiImageBudgetDay ledger W21 writes on Central. PLATFORM-WIDE, not
	 * Site-scoped (see Central's own IAiImagesReader doc comment) — unlike render_ai_usage()
	 * there is no per-Site "AI rewriting" status card, since the underlying data has no per-Site
	 * concept at all. A remote GET on every render, the same documented exception every other
	 * read-only admin page already establishes — never writes anything, never calls an AI
	 * provider itself (this plugin holds no AI key — LOCKED).
	 */
	public function render_ai_images() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'AI Images', 'feedcentral-connector' ) );
		self::render_ai_media_subnav( self::AI_IMAGES_SLUG );

		$base_url = $this->settings->effective_base_url();
		if ( '' === $this->credential_store->get() ) {
			self::render_empty_state(
				__( 'Connect FeedCentral to view AI image status', 'feedcentral-connector' ),
				__( 'Once connected, this page shows platform-wide AI image generation activity relevant to your synced articles.', 'feedcentral-connector' ),
				__( 'Connect FeedCentral', 'feedcentral-connector' ),
				Setup_Page::page_url()
			);
			$this->page_footer();
			return;
		}

		$client = new Central_Client( $this->transport, $base_url, $this->credential_store->get() );
		$result = $client->ai_images();

		if ( Central_Result::AI_IMAGES_LOADED !== $result->outcome() ) {
			self::render_central_error_notice( self::ai_images_error_text( $result->outcome() ) );
			$this->page_footer();
			return;
		}

		$data = $result->ai_images();

		echo '<h2>' . esc_html__( 'Generation status', 'feedcentral-connector' ) . '</h2>';
		$counts = $data['generationCounts'];
		echo '<table class="widefat"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Pending', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Running', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Completed', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Failed', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Rejected', 'feedcentral-connector' ) . '</th>'
			. '</tr></thead><tbody><tr>'
			. '<td>' . esc_html( (string) (int) $counts['pending'] ) . '</td>'
			. '<td>' . esc_html( (string) (int) $counts['running'] ) . '</td>'
			. '<td>' . esc_html( (string) (int) $counts['completed'] ) . '</td>'
			. '<td>' . esc_html( (string) (int) $counts['failed'] ) . '</td>'
			. '<td>' . esc_html( (string) (int) $counts['rejected'] ) . '</td>'
			. '</tr></tbody></table>';

		echo '<h2>' . esc_html__( 'AI image request budget', 'feedcentral-connector' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'This is a PLATFORM-WIDE daily ceiling shared by every FeedCentral Site, not an allocation specific to this Site.', 'feedcentral-connector' ) . '</p>';
		$budget = $data['budget'];
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'feedcentral-connector' ) . '</th><td>';
		if ( ! empty( $budget['exhausted'] ) ) {
			self::render_status_badge( self::STATUS_QUOTA_EXHAUSTED );
			echo ' ' . esc_html__( 'Exhausted for today — generation is paused platform-wide until the next UTC day.', 'feedcentral-connector' );
		} else {
			self::render_status_badge( self::STATUS_OK );
			echo ' ' . esc_html__( 'Available', 'feedcentral-connector' );
		}
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Ceiling / used / remaining', 'feedcentral-connector' ) . '</th><td>'
			. esc_html( sprintf( '%d / %d / %d', (int) $budget['ceiling'], (int) $budget['used'], (int) $budget['remaining'] ) ) . '</td></tr>';
		echo '</tbody></table>';

		if ( ! empty( $data['latestSuccess'] ) || ! empty( $data['latestFailure'] ) ) {
			echo '<h2>' . esc_html__( 'Latest activity', 'feedcentral-connector' ) . '</h2>';
			echo '<table class="form-table"><tbody>';
			if ( ! empty( $data['latestSuccess'] ) ) {
				echo '<tr><th scope="row">' . esc_html__( 'Latest successful generation', 'feedcentral-connector' ) . '</th><td>'
					. esc_html( ( $data['latestSuccess']['purpose'] ?? '' ) . ' — ' . ( $data['latestSuccess']['occurredAt'] ?? '' ) ) . '</td></tr>';
			}
			if ( ! empty( $data['latestFailure'] ) ) {
				echo '<tr><th scope="row">' . esc_html__( 'Latest failure category', 'feedcentral-connector' ) . '</th><td>'
					. esc_html( ( $data['latestFailure']['reason'] ?? '' ) . ' — ' . ( $data['latestFailure']['occurredAt'] ?? '' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Recent generations', 'feedcentral-connector' ) . '</h2>';
		if ( empty( $data['recentGenerations'] ) ) {
			echo '<p>' . esc_html__( 'No AI image generation activity yet.', 'feedcentral-connector' ) . '</p>';
			$this->page_footer();
			return;
		}

		echo '<table class="widefat"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Purpose', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Status', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Generated by', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Rights basis', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Updated', 'feedcentral-connector' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $data['recentGenerations'] as $row ) {
			$status   = isset( $row['status'] ) ? (string) $row['status'] : '';
			$is_issue = in_array( $status, array( 'Failed', 'Rejected' ), true );
			echo '<tr>';
			echo '<td>' . esc_html( $row['purpose'] ?? '—' ) . '</td>';
			echo '<td>';
			self::render_status_badge( $is_issue ? self::STATUS_ATTENTION : self::STATUS_OK );
			echo ' ' . esc_html( $status );
			if ( $is_issue && ! empty( $row['failureReason'] ) ) {
				echo '<br /><em>' . esc_html( $row['failureReason'] ) . '</em>';
			}
			echo '</td>';
			echo '<td>' . esc_html__( 'FeedCentral AI', 'feedcentral-connector' ) . '</td>';
			echo '<td>' . esc_html( ! empty( $row['rightsBasis'] ) ? $row['rightsBasis'] : '—' ) . '</td>';
			echo '<td>' . esc_html( $row['updatedAt'] ?? '' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$this->page_footer();
	}

	private static function ai_images_error_text( $outcome ) {
		switch ( $outcome ) {
			case Central_Result::UNAUTHENTICATED:
				return __( 'Authentication failed. Check the configured credential.', 'feedcentral-connector' );
			case Central_Result::SCOPE_DENIED:
				return __( 'This credential does not have ai.images.read access. Contact your FeedCentral administrator.', 'feedcentral-connector' );
			case Central_Result::FORBIDDEN:
				return __( 'Access denied by FeedCentral.', 'feedcentral-connector' );
			case Central_Result::RATE_LIMITED:
				return __( 'Rate limited by FeedCentral. Try again shortly.', 'feedcentral-connector' );
			case Central_Result::UNAVAILABLE:
				return __( 'FeedCentral is unreachable. AI image status cannot be loaded right now.', 'feedcentral-connector' );
			default:
				return __( 'FeedCentral returned an unexpected response. AI image status cannot be loaded right now.', 'feedcentral-connector' );
		}
	}

	// ================================================================== Rights Evidence

	/**
	 * W31 — technical rights-evidence review, scoped to THIS Site's own synced Posts only (see
	 * Rights_Evidence_List_Query's own doc comment). Central remains the source of truth for the
	 * evidence itself; only the "reviewed" marker is written locally. Every value shown here is a
	 * TECHNICAL classification, never a legal conclusion — the page copy is deliberately careful
	 * never to say "safe," "cleared," or "licensed for use."
	 */
	public function render_rights_evidence() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'Rights Evidence', 'feedcentral-connector' ) );
		self::render_ai_media_subnav( self::RIGHTS_EVIDENCE_SLUG );

		// Field-Test Issue #5 — same disclaimer text (unchanged, unweakened), promoted from a plain
		// <p class="description"> to a real callout so it reads as a governing notice for the
		// whole page, not a small trailing caption easy to skim past.
		echo '<div class="ncc-callout"><p>' . esc_html__( 'This page shows TECHNICAL evidence signals FeedCentral found on each publisher page (attribution text, license references, etc.). It is not a legal determination — nothing here means an image is "cleared," "approved," or "safe to use."', 'feedcentral-connector' ) . '</p></div>';

		$base_url = $this->settings->effective_base_url();
		if ( '' === $this->credential_store->get() ) {
			self::render_empty_state(
				__( 'Connect FeedCentral to view rights evidence', 'feedcentral-connector' ),
				__( 'Once connected and articles have synced, this page shows the technical attribution/licensing signals FeedCentral found for each one.', 'feedcentral-connector' ),
				__( 'Connect FeedCentral', 'feedcentral-connector' ),
				Setup_Page::page_url()
			);
			$this->page_footer();
			return;
		}

		$list_query = $this->rights_evidence_list_query
			?: new Rights_Evidence_List_Query( new Central_Client( $this->transport, $base_url, $this->credential_store->get() ) );

		$page = max( 1, Request_Input::query_int( 'paged' ) ); // Read-only pagination.
		$page = max( 1, $page );

		$valid_buckets = array( 'Strong', 'Partial', 'None', 'NoEvidence', 'CentralUnreachable' );
		$bucket_filter = Request_Input::query_text( 'rights_evidence_bucket' ); // Read-only value, validated against an allowlist before use.
		if ( ! in_array( $bucket_filter, $valid_buckets, true ) ) {
			$bucket_filter = '';
		}

		$list = $list_query->page( $page, Rights_Evidence_List_Query::DEFAULT_PER_PAGE, '' !== $bucket_filter ? $bucket_filter : null );

		if ( ! $list['evidence_reachable'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'FeedCentral is unreachable right now — evidence for this page could not be loaded. Posts are listed below without evidence.', 'feedcentral-connector' ) . '</p></div>';
		}

		echo '<div class="ncc-card ncc-card--wide">';
		echo '<h2>' . esc_html__( 'Synced Articles', 'feedcentral-connector' ) . '</h2>';

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="ncc-table-toolbar">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::RIGHTS_EVIDENCE_SLUG ) . '" />';
		echo '<label for="ncc_rights_evidence_bucket">' . esc_html__( 'Filter by evidence (this page only)', 'feedcentral-connector' ) . '</label>';
		echo '<select id="ncc_rights_evidence_bucket" name="rights_evidence_bucket" onchange="this.form.submit()">';
		echo '<option value="">' . esc_html__( 'All', 'feedcentral-connector' ) . '</option>';
		$bucket_labels = array(
			'Strong'             => __( 'Strong license evidence', 'feedcentral-connector' ),
			'Partial'            => __( 'Partial evidence', 'feedcentral-connector' ),
			'None'               => __( 'No qualifying evidence', 'feedcentral-connector' ),
			'NoEvidence'         => __( 'Never checked', 'feedcentral-connector' ),
			'CentralUnreachable' => __( 'Fetch failed', 'feedcentral-connector' ),
		);
		foreach ( $bucket_labels as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $bucket_filter, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <noscript><button type="submit" class="button">' . esc_html__( 'Filter', 'feedcentral-connector' ) . '</button></noscript>';
		echo '</form>';

		if ( empty( $list['items'] ) ) {
			if ( '' !== $bucket_filter ) {
				echo '<p>' . esc_html__( 'No posts on this page match this filter. Filtering only applies within the current page — try Next.', 'feedcentral-connector' ) . '</p>';
			} else {
				self::render_empty_state(
					__( 'No synced articles yet', 'feedcentral-connector' ),
					__( 'Rights evidence appears here for each article once it has synced from FeedCentral — run a sync from the Publishing page to get started.', 'feedcentral-connector' ),
					__( 'Go to Publishing', 'feedcentral-connector' ),
					self::page_url( self::SYNC_SLUG )
				);
			}
			echo '</div>';
			$this->page_footer();
			return;
		}


		echo '<table class="widefat"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Post', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Attribution', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'License evidence', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Source relationship', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Last checked', 'feedcentral-connector' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Review', 'feedcentral-connector' ) . '</th>'
			. '</tr></thead><tbody>';

		foreach ( $list['items'] as $row ) {
			$evidence = $row['evidence'];
			echo '<tr>';
			echo '<td><a href="' . esc_url( admin_url( 'post.php?post=' . $row['post_id'] . '&action=edit' ) ) . '">' . esc_html( $row['post_title'] ) . '</a></td>';

			if ( null === $evidence ) {
				echo '<td>—</td><td>' . esc_html__( 'Never checked', 'feedcentral-connector' ) . '</td><td>—</td><td>—</td>';
			} else {
				echo '<td>' . ( ! empty( $evidence['attributionText'] ) ? esc_html( $evidence['attributionText'] ) : '<em>' . esc_html__( 'None found', 'feedcentral-connector' ) . '</em>' ) . '</td>';
				echo '<td>';
				self::render_status_badge( self::rights_evidence_badge_status( $evidence['licenseEvidenceStrength'] ) );
				echo ' ' . esc_html( $evidence['licenseEvidenceStrength'] );
				if ( ! empty( $evidence['licenseUrl'] ) ) {
					echo ' — <a href="' . esc_url( $evidence['licenseUrl'] ) . '">' . esc_html__( 'link', 'feedcentral-connector' ) . '</a>';
				} elseif ( ! empty( $evidence['licenseText'] ) ) {
					echo ' — ' . esc_html( $evidence['licenseText'] );
				}
				echo '</td>';
				echo '<td>' . esc_html( $evidence['sourceRelationship'] ) . '</td>';
				echo '<td>' . esc_html( $evidence['lastCheckedAt'] ) . '</td>';
			}

			echo '<td>';
			if ( $row['reviewed'] ) {
				self::render_status_badge( self::STATUS_OK );
				echo ' ' . esc_html__( 'Reviewed', 'feedcentral-connector' );
				$next_value = '0';
				$button_label = __( 'Mark needs review', 'feedcentral-connector' );
			} else {
				self::render_status_badge( self::STATUS_ATTENTION );
				echo ' ' . esc_html__( 'Needs review', 'feedcentral-connector' );
				$next_value = '1';
				$button_label = __( 'Mark reviewed', 'feedcentral-connector' );
			}
			echo '<br /><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( Rights_Evidence_Review_Controller::NONCE_ACTION, Rights_Evidence_Review_Controller::NONCE_FIELD );
			echo '<input type="hidden" name="action" value="news_central_connector_rights_evidence_review" />';
			echo '<input type="hidden" name="post_id" value="' . esc_attr( $row['post_id'] ) . '" />';
			echo '<input type="hidden" name="reviewed" value="' . esc_attr( $next_value ) . '" />';
			submit_button( $button_label, 'secondary', 'submit', false );
			echo '</form>';
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		$base = '' !== $bucket_filter ? add_query_arg( 'rights_evidence_bucket', $bucket_filter, self::page_url( self::RIGHTS_EVIDENCE_SLUG ) ) : self::page_url( self::RIGHTS_EVIDENCE_SLUG );

		echo '<p class="ncc-pagination">';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page - 1, $base ) ) . '">' . esc_html__( '&laquo; Previous', 'feedcentral-connector' ) . '</a> ';
		}
		if ( $list['has_more'] ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page + 1, $base ) ) . '">' . esc_html__( 'Next &raquo;', 'feedcentral-connector' ) . '</a>';
		}
		echo '</p>';
		echo '</div>';

		$this->page_footer();
	}

	private static function rights_evidence_badge_status( $license_strength ) {
		switch ( $license_strength ) {
			case 'Strong':
				return self::STATUS_OK;
			case 'Partial':
				return self::STATUS_ATTENTION;
			default:
				return self::STATUS_UNKNOWN;
		}
	}

	// ================================================================== Diagnostics

	/** W16 §19/§20 — safe environment/version/status summary only; never raw internals. */
	public function render_diagnostics() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->page_header( __( 'Diagnostics', 'feedcentral-connector' ) );

		$lines = $this->diagnostic_lines();

		echo '<table class="form-table"><tbody>';
		foreach ( $lines as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Copyable Summary', 'feedcentral-connector' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Safe to share when requesting support — contains no secrets, credentials, or article content.', 'feedcentral-connector' ) . '</p>';
		echo '<textarea readonly="readonly" rows="12" class="large-text code" onclick="this.select();">' . esc_textarea( self::diagnostic_text( $lines ) ) . '</textarea>';

		$this->page_footer();
	}

	private function diagnostic_lines() {
		global $wp_version;

		$last_test   = $this->settings->last_connection_test();
		$sync_state  = $this->cursor_store->state();
		$cron_status = $this->cron_controller->status();

		return array(
			__( 'Plugin version', 'feedcentral-connector' )      => Version::PLUGIN_VERSION,
			__( 'WordPress version', 'feedcentral-connector' )   => isset( $wp_version ) ? (string) $wp_version : __( 'Unknown', 'feedcentral-connector' ),
			__( 'PHP version', 'feedcentral-connector' )         => PHP_VERSION,
			__( 'Central host', 'feedcentral-connector' )          => $this->settings->effective_base_url(),
			__( 'Credential state', 'feedcentral-connector' )    => $this->credential_store->source(),
			__( 'Last connection test', 'feedcentral-connector' ) => null !== $last_test ? $last_test['outcome'] : __( 'Never run', 'feedcentral-connector' ),
			__( 'Cron registered', 'feedcentral-connector' )     => $cron_status['scheduled'] ? __( 'Yes', 'feedcentral-connector' ) : __( 'No', 'feedcentral-connector' ),
			__( 'Media mode', 'feedcentral-connector' )          => $this->media_settings->mode(),
			__( 'Publishing policy', 'feedcentral-connector' )   => $this->publishing_settings->mode(),
			__( 'Last sync outcome', 'feedcentral-connector' )   => null !== $sync_state['last_outcome'] ? $sync_state['last_outcome'] : __( 'Never run', 'feedcentral-connector' ),
			// Field-Test Issue #5 — the raw per-run counters, moved here from the Publishing page
			// (which now shows a human summary instead — see render_sync()). This is deliberately
			// the ONLY place these exact counts are shown; support/troubleshooting is what this
			// page exists for (Part 12/28).
			__( 'Last sync counts', 'feedcentral-connector' )    => null !== $sync_state['last_counts'] ? self::format_counts( $sync_state['last_counts'] ) : __( 'Never run', 'feedcentral-connector' ),
		);
	}

	private static function diagnostic_text( array $lines ) {
		$parts = array();
		foreach ( $lines as $label => $value ) {
			$parts[] = $label . ': ' . $value;
		}
		return implode( "\n", $parts );
	}

	// ================================================================== shared chrome

	private function page_header( $title ) {
		self::render_admin_css();
		echo '<div class="wrap ncc-wrap">';
		echo '<h1 class="ncc-title"><span class="ncc-brand-dot"></span> ' . esc_html( $title ) . '</h1>';
		echo '<p class="ncc-subtitle">' . esc_html(
			sprintf(
				/* translators: %s: plugin version */
				__( 'FeedCentral Connector — version %s', 'feedcentral-connector' ),
				Version::PLUGIN_VERSION
			)
		) . '</p>';
		$this->render_status_notice();
		self::render_nav_tabs();
	}

	private function page_footer() {
		echo '</div>';
	}

	/**
	 * Content Sync UX wave — the 9 underlying WordPress submenu pages/slugs are UNCHANGED (every
	 * existing bookmark, test, and direct link keeps working) — only the VISIBLE top navigation
	 * groups them into 6, matching the governing brief's own suggested structure. "AI & Media"
	 * is a single grouped entry (Media/AI Usage/AI Images/Rights Evidence) — the four pages it
	 * covers render their own secondary sub-nav (see render_ai_media_subnav()) once inside it.
	 */
	private static function ai_media_group_slugs() {
		return array( self::MEDIA_SLUG, self::AI_USAGE_SLUG, self::AI_IMAGES_SLUG, self::RIGHTS_EVIDENCE_SLUG );
	}

	private static function render_nav_tabs() {
		$current = Request_Input::query_text( 'page' ); // Read-only nav highlight.
		$ai_media_slugs = self::ai_media_group_slugs();

		$groups = array(
			self::MENU_SLUG          => __( 'Overview', 'feedcentral-connector' ),
			self::SUBSCRIPTIONS_SLUG => __( 'News', 'feedcentral-connector' ),
			self::SYNC_SLUG          => __( 'Publishing', 'feedcentral-connector' ),
			self::MEDIA_SLUG         => __( 'AI & Media', 'feedcentral-connector' ), // landing page for the whole group.
			self::SETTINGS_SLUG      => __( 'Settings', 'feedcentral-connector' ),
			self::DIAGNOSTICS_SLUG   => __( 'Diagnostics', 'feedcentral-connector' ),
		);

		echo '<ul class="ncc-nav">';
		foreach ( $groups as $slug => $label ) {
			$is_active = ( $slug === self::MEDIA_SLUG )
				? in_array( $current, $ai_media_slugs, true )
				: ( $slug === $current );
			$class = 'ncc-nav-active';
			echo '<li><a href="' . esc_url( self::page_url( $slug ) ) . '" class="' . ( $is_active ? esc_attr( $class ) : '' ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul>';
	}

	/** The secondary tab strip shown ONLY on the four pages grouped under the "AI & Media" top-level entry. */
	private static function render_ai_media_subnav( $current_slug ) {
		$items = array(
			self::MEDIA_SLUG          => __( 'Media', 'feedcentral-connector' ),
			self::AI_USAGE_SLUG       => __( 'AI Text', 'feedcentral-connector' ),
			self::AI_IMAGES_SLUG      => __( 'AI Images', 'feedcentral-connector' ),
			self::RIGHTS_EVIDENCE_SLUG => __( 'Rights Evidence', 'feedcentral-connector' ),
		);
		echo '<div class="ncc-subnav">';
		foreach ( $items as $slug => $label ) {
			$class = $slug === $current_slug ? 'ncc-subnav-active' : '';
			echo '<a href="' . esc_url( self::page_url( $slug ) ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Content Sync UX wave — a small, coherent, plugin-owned design layer (still no build
	 * pipeline, no external CDN — §25's own constraint, unchanged). Gives FeedCentral a
	 * consistent product identity inside `wp-admin` rather than bare default tables: a bounded
	 * content width, a real spacing/type scale, a proper card system, a hero/empty-state
	 * component, and grouped navigation — all additive CSS, no markup this class already emits
	 * had to change shape for existing tests to keep passing (class names like `.ncc-status-ok`
	 * are unchanged on purpose).
	 */
	/**
	 * Enqueue (and, because these render mid-page, immediately print) one of this plugin's own
	 * static assets from /assets, so no <style>/<script> block is ever echoed inline.
	 *
	 * @param string $kind   'style' or 'script'.
	 * @param string $handle Unique asset handle.
	 * @param string $rel    Path relative to the plugin directory.
	 */
	private static function enqueue_asset( $kind, $handle, $rel ) {
		$url = plugins_url( $rel, NEWS_CENTRAL_CONNECTOR_FILE );
		$ver = Version::PLUGIN_VERSION;
		if ( 'style' === $kind ) {
			wp_enqueue_style( $handle, $url, array(), $ver );
			wp_print_styles( $handle );
			return;
		}
		wp_enqueue_script( $handle, $url, array(), $ver, array( 'in_footer' => true ) );
	}

	/** Onboarding wave — widened from private to public so Setup\Setup_Page can share the exact same inline CSS instead of duplicating it (pure presentation, no business logic — same "do not rebuild business logic merely to change navigation" discipline applied to the one shared visual asset a second page legitimately needs). */
	public static function render_admin_css() {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		self::enqueue_asset( 'style', 'feedcentral-connector-admin', 'assets/css/admin.css' );
	}

	/**
	 * A consistent "what is this / why is it empty / what next" component (§7 of the governing
	 * brief) — replaces every bare "Configure and save the connection in Settings first." line
	 * (and other single-sentence dead ends) across News Selection/AI Usage/AI Images/Rights
	 * Evidence/Media with the same shape, so the product feels like one coherent thing rather
	 * than nine independently-finished screens.
	 *
	 * @param string      $title       What this page is / why it's empty right now.
	 * @param string      $description One or two sentences of plain-language context.
	 * @param string|null $cta_label   Primary action label, or null for no button.
	 * @param string|null $cta_url     Primary action target.
	 */
	/**
	 * Field-Test Issue #5 — a Central-call failure (auth/scope/rate-limit/unreachable/etc.) used
	 * to print as a single bare, unstyled paragraph on News/Trial/AI Usage/AI Images — visually
	 * indistinguishable from ordinary body text, unlike the WordPress-native error treatment
	 * Rights Evidence already used. Standardized on the same `.notice.notice-error` component
	 * every other WordPress admin screen uses, so a Central failure reads as an error everywhere
	 * in this plugin, not just on the one page that happened to get it right first.
	 */
	private static function render_central_error_notice( $text, $outcome = null ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $text ) . '</p>';
		// 1.2.0 — the next step for this refusal (plans page, usage, reconnect, troubleshooting), when one exists.
		$guidance = null !== $outcome ? Refusal_Guidance::for_central_outcome( $outcome ) : null;
		if ( null !== $guidance ) {
			Refusal_Guidance::render( $guidance );
		}
		echo '</div>';
	}

	private static function render_empty_state( $title, $description, $cta_label = null, $cta_url = null ) {
		echo '<div class="ncc-empty">';
		echo '<h3>' . esc_html( $title ) . '</h3>';
		echo '<p>' . esc_html( $description ) . '</p>';
		if ( null !== $cta_label && null !== $cta_url ) {
			echo '<p><a href="' . esc_url( $cta_url ) . '" class="button button-primary">' . esc_html( $cta_label ) . '</a></p>';
		}
		echo '</div>';
	}

	/** True once the plugin has enough real, durable configuration to do anything at all — the ONLY gate the Setup Guide/Overview onboarding hero uses (§3: "determine setup-complete from durable actual configuration/state rather than a fragile cosmetic flag"). Deliberately narrow: connected is the minimum bar, not "every wizard step visited" — an existing, already-connected install must never be pushed back into onboarding. Base URL is deliberately NOT part of this gate — effective_base_url() always resolves to a real endpoint (the canonical default, or an explicit override), so a configured credential alone is sufficient. */
	private function is_connected() {
		return $this->credential_store->is_configured();
	}

	/**
	 * A safe, reusable "Connect FeedCentral" hero for every disconnected empty state — never
	 * fabricates connected state, never makes an HTTP call. $show_steps prints the short guided
	 * order (Connect → Choose News → Map Categories → Publishing & Schedule → AI & Media) once,
	 * on Overview only — every other page's empty state stays a single focused CTA back here.
	 *
	 * Real-dynamic-audit finding (2026-09-20) — this used to link to self::page_url(
	 * self::SETTINGS_SLUG ), the manual credential-paste page, making the plugin's entire
	 * one-click OAuth flow (Setup_Page's own "Connect FeedCentral" button, the ONLY code path
	 * that redirects to Portal's connection authorization flow) unreachable from every real
	 * admin UI entry point for a genuinely disconnected site — exactly the state of every new
	 * customer. This is also what the activation-redirect's own doc comment
	 * (Admin_Controller::maybe_redirect_to_setup()) already documented as the INTENDED behavior
	 * ("land on the MAIN page and let its existing state machine decide") — Overview's hero was
	 * simply never wired to actually do that. Fixed by linking here instead; the manual-entry
	 * path remains fully reachable both as Setup_Page's own collapsed "Advanced" fallback and via
	 * the persistent Settings nav item — never removed, just no longer the primary route.
	 */
	private function render_connect_hero( $body_text, $show_steps = false ) {
		echo '<div class="ncc-hero"><h2>' . esc_html__( 'Connect this site to FeedCentral', 'feedcentral-connector' ) . '</h2>';
		echo '<p>' . esc_html( $body_text ) . '</p>';
		if ( $show_steps ) {
			echo '<ol class="ncc-setup-steps ncc-setup-steps-plain">';
			$steps = array(
				__( 'Connect your FeedCentral account and credential.', 'feedcentral-connector' ),
				__( 'Choose which news topics you want (News).', 'feedcentral-connector' ),
				__( 'Map each topic to a WordPress category (News).', 'feedcentral-connector' ),
				__( 'Choose how articles publish and how often to check for news (Publishing).', 'feedcentral-connector' ),
				__( 'Review AI and image handling, if included in your plan (AI & Media).', 'feedcentral-connector' ),
			);
			foreach ( $steps as $step ) {
				echo '<li>' . esc_html( $step ) . '</li>';
			}
			echo '</ol>';
		}
		echo '<div class="ncc-actions">';
		echo '<a href="' . esc_url( Setup_Page::page_url() ) . '" class="button button-primary">' . esc_html__( 'Connect FeedCentral', 'feedcentral-connector' ) . '</a>';
		echo '</div>';
		// 1.2.0 (FC-I-276 D1) — the owner who registered, waited for the verification e-mail and came back has no other screen telling them this.
		if ( $show_steps ) {
			echo '<p class="description">' . esc_html__( 'Already created your FeedCentral account and verified your e-mail? Click Connect FeedCentral again and sign in — the connection request from before has expired, which is normal.', 'feedcentral-connector' ) . ' <a href="' . esc_url( self::page_url( self::SETTINGS_SLUG ) ) . '">' . esc_html__( 'See the setup checklist', 'feedcentral-connector' ) . '</a></p>';
		}
		echo '</div>';
	}

	private function render_credential_field( $source ) {
		if ( Credential_Store::SOURCE_CONSTANT === $source ) {
			echo '<p>' . esc_html__( 'Externally managed via wp-config.php.', 'feedcentral-connector' ) . '</p>';
			return;
		}

		$status = ( Credential_Store::SOURCE_OPTION === $source )
			? __( 'A credential is currently configured.', 'feedcentral-connector' )
			: __( 'No credential is currently configured.', 'feedcentral-connector' );

		// Deliberately never pre-filled with the actual secret — always blank (§11).
		echo '<input type="password" id="ncc_credential" name="credential" class="regular-text" value="" autocomplete="off" placeholder="' . esc_attr__( 'Leave blank to keep the current value', 'feedcentral-connector' ) . '" />';
		echo '<p class="description">' . esc_html( $status ) . '</p>';
	}

	private static function format_timestamp( $timestamp ) {
		return null !== $timestamp ? gmdate( 'Y-m-d H:i:s', (int) $timestamp ) . ' UTC' : __( 'Never', 'feedcentral-connector' );
	}

	private static function format_counts( array $counts ) {
		$parts = array();
		foreach ( array( 'received', 'created', 'updated', 'unchanged', 'conflict', 'failed', 'rate_limited', 'pages' ) as $key ) {
			$parts[] = $key . '=' . ( isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0 );
		}
		return implode( ' ', $parts );
	}

	private static function central_error_text( $outcome ) {
		switch ( $outcome ) {
			case Central_Result::UNAUTHENTICATED:
				return __( 'Authentication failed. Check the configured credential.', 'feedcentral-connector' );
			case Central_Result::SCOPE_DENIED:
				return __( 'This credential does not have subscription.manage access. Contact your FeedCentral administrator.', 'feedcentral-connector' );
			case Central_Result::FORBIDDEN:
				return __( 'Access denied by FeedCentral.', 'feedcentral-connector' );
			case Central_Result::RATE_LIMITED:
				return __( 'Rate limited by FeedCentral. Try again shortly.', 'feedcentral-connector' );
			case Central_Result::UNAVAILABLE:
				return __( 'FeedCentral is unreachable. Topics cannot be loaded right now.', 'feedcentral-connector' );
			default:
				return __( 'FeedCentral returned an unexpected response. Topics cannot be loaded right now.', 'feedcentral-connector' );
		}
	}

	private static function status_label( $status ) {
		$map = array(
			self::STATUS_OK              => __( 'OK', 'feedcentral-connector' ),
			self::STATUS_ATTENTION       => __( 'Attention', 'feedcentral-connector' ),
			self::STATUS_ERROR           => __( 'Error', 'feedcentral-connector' ),
			self::STATUS_NOT_CONFIGURED  => __( 'Not configured', 'feedcentral-connector' ),
			self::STATUS_UNKNOWN         => __( 'Unknown', 'feedcentral-connector' ),
			self::STATUS_RUNNING         => __( 'Running', 'feedcentral-connector' ),
			self::STATUS_RATE_LIMITED    => __( 'Rate limited', 'feedcentral-connector' ),
			self::STATUS_QUOTA_EXHAUSTED => __( 'Quota exhausted', 'feedcentral-connector' ),
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : $status;
	}

	/**
	 * P2 fix — humanizes Media_Materializer::STATUS_* durable tokens for display on the Media page
	 * (filter dropdown and per-row Status cell), which previously echoed the raw internal
	 * snake_case constant value (e.g. "no_image") directly, inconsistent with every other status
	 * vocabulary on this same page. Presentation only — never changes the stored/API token values
	 * themselves (those remain exactly Media_Materializer's own STATUS_* strings everywhere else).
	 */
	private static function media_status_label( $status ) {
		$map = array(
			Media_Materializer::STATUS_EXTERNAL   => __( 'External reference', 'feedcentral-connector' ),
			Media_Materializer::STATUS_LOCALIZED  => __( 'Localized', 'feedcentral-connector' ),
			Media_Materializer::STATUS_UNCHANGED  => __( 'Unchanged', 'feedcentral-connector' ),
			Media_Materializer::STATUS_NO_IMAGE   => __( 'No image', 'feedcentral-connector' ),
			Media_Materializer::STATUS_UNAVAILABLE => __( 'Unavailable', 'feedcentral-connector' ),
			Media_Materializer::STATUS_REJECTED   => __( 'Rejected', 'feedcentral-connector' ),
			Media_Materializer::STATUS_PRESERVED  => __( 'Manually set — preserved', 'feedcentral-connector' ),
			Media_Materializer::STATUS_SUPPRESSED => __( 'Suppressed by Site preference', 'feedcentral-connector' ),
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : $status;
	}

	/** Onboarding wave — widened from private to public so Setup\Setup_Page can render the exact same status vocabulary (see class doc comment on render_admin_css() above for the same reasoning). */
	public static function render_status_badge( $status ) {
		echo '<span class="ncc-status ncc-status-' . esc_attr( sanitize_html_class( $status ) ) . '">' . esc_html( self::status_label( $status ) ) . '</span>';
	}

	/** Notice values that render as a success (green). */
	const SUCCESS_NOTICES = array( 'saved', 'subscriptions_saved', 'subscriptions_saved_degraded', 'sync_success', 'media_saved', 'media_retry_done', 'cron_repaired', 'cron_already_scheduled', 'rights_evidence_review_done', 'publishing_saved', 'post_author_saved', 'sync_settings_saved' );

	/** Notice values that render as informational (blue) — neither a success nor a failure. */
	const INFO_NOTICES = array( 'media_retry_no_image', 'sync_cooldown', 'cron_manual_mode' );

	private function render_status_notice() {
		$notice = Request_Input::query_text( 'ncc_notice' ); // Read-only display flag; only allowlisted slugs get a message.
		if ( '' !== $notice ) {
			if ( in_array( $notice, self::SUCCESS_NOTICES, true ) ) {
				$class = 'notice-success';
			} elseif ( in_array( $notice, self::INFO_NOTICES, true ) ) {
				$class = 'notice-info';
			} else {
				$class = 'notice-error';
			}
			echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( self::admin_notice_text( $notice ) ) . '</p></div>';
		}
	}

	private static function admin_notice_text( $notice ) {
		$map = array(
			'saved'                         => __( 'Settings saved.', 'feedcentral-connector' ),
			'unauthorized'                  => __( 'You do not have permission to change these settings.', 'feedcentral-connector' ),
			'invalid_nonce'                 => __( 'Security check failed. Please try again.', 'feedcentral-connector' ),
			'invalid_url'                   => __( 'The Central base URL is not valid. It must use HTTPS (or HTTP for localhost).', 'feedcentral-connector' ),
			'credential_externally_managed' => __( 'The credential is externally managed via wp-config.php and cannot be changed here.', 'feedcentral-connector' ),
			'subscriptions_saved'           => __( 'Topics and category mapping saved.', 'feedcentral-connector' ),
			'subscriptions_saved_degraded'  => __( 'Topics saved, but one or more category mappings could not be stored — please review them below.', 'feedcentral-connector' ),
			'subscriptions_unauthorized'    => __( 'You do not have permission to change these settings.', 'feedcentral-connector' ),
			'subscriptions_invalid_nonce'   => __( 'Security check failed. Please try again.', 'feedcentral-connector' ),
			'subscriptions_not_configured'  => __( 'Configure and save the connection in Settings first.', 'feedcentral-connector' ),
			'subscriptions_central_error'   => __( 'FeedCentral rejected the request. Your topic selection was NOT changed.', 'feedcentral-connector' ),
			'sync_success'                  => __( 'Sync completed.', 'feedcentral-connector' ),
			'sync_unauthorized'             => __( 'You do not have permission to run a sync.', 'feedcentral-connector' ),
			'sync_locked'                   => __( 'Another sync run is already in progress. Try again shortly.', 'feedcentral-connector' ),
			'sync_cooldown'                 => __( 'Please wait a bit before running another manual sync.', 'feedcentral-connector' ),
			'sync_not_configured'           => __( 'Configure and save the connection in Settings first.', 'feedcentral-connector' ),
			'sync_central_error'            => __( 'FeedCentral returned an error during sync — see the status below.', 'feedcentral-connector' ),
			'sync_partial_failure'          => __( 'Sync stopped: one or more articles could not be published (see the status below) — nothing was skipped silently.', 'feedcentral-connector' ),
			'sync_contract_error'           => __( 'FeedCentral returned an unexpected feed response — sync stopped safely.', 'feedcentral-connector' ),
			// P2 fix — two real outcomes that previously fell through to the generic "Unknown
			// result." error: an unclassified \Throwable during manual Sync Now (now caught and
			// converted by Sync_Now_Controller rather than crashing the request), and this run
			// losing sync-lock ownership mid-execution (a P1 fix — see Sync_Lock::renew()'s own doc
			// comment). Both are real, safe-to-show, non-destructive stops — nothing was lost, a
			// retry is always safe.
			'sync_runtime_exception'        => __( 'Sync stopped due to an unexpected internal error — see the status below. You can safely try again.', 'feedcentral-connector' ),
			'sync_lock_lost'                => __( 'Sync stopped safely after losing exclusive ownership of the sync lock — see the status below. You can safely try again.', 'feedcentral-connector' ),
			'media_saved'                   => __( 'Image settings saved.', 'feedcentral-connector' ),
			'media_unauthorized'            => __( 'You do not have permission to change these settings.', 'feedcentral-connector' ),
			'media_invalid_nonce'           => __( 'Security check failed. Please try again.', 'feedcentral-connector' ),
			'media_invalid_mode'            => __( 'The selected image handling mode is not recognized.', 'feedcentral-connector' ),
			'cron_unauthorized'             => __( 'You do not have permission to change the schedule.', 'feedcentral-connector' ),
			'cron_invalid_nonce'            => __( 'Security check failed. Please try again.', 'feedcentral-connector' ),
			'cron_already_scheduled'        => __( 'Automatic sync is already scheduled.', 'feedcentral-connector' ),
			'cron_repaired'                 => __( 'Automatic sync has been re-scheduled.', 'feedcentral-connector' ),
			// P2 fix — "not scheduled" is the CORRECT state for a Site on manual-only sync (see
			// Cron_Controller::RESULT_MANUAL_MODE's own doc comment); this previously fell through
			// to the generic "Unknown result." error notice, reading as a real problem when nothing
			// was actually wrong.
			'cron_manual_mode'              => __( 'Automatic sync is not scheduled because this site is set to manual-only sync — that is expected, not an error.', 'feedcentral-connector' ),
			'media_retry_unauthorized'      => __( 'You do not have permission to retry media.', 'feedcentral-connector' ),
			'media_retry_invalid_nonce'     => __( 'Security check failed. Please try again.', 'feedcentral-connector' ),
			'media_retry_invalid_post'      => __( 'That Post is not one this plugin manages.', 'feedcentral-connector' ),
			'media_retry_no_image'          => __( 'No known image URL to retry for this Post.', 'feedcentral-connector' ),
			'media_retry_done'              => __( 'Media retry attempted — see the table below for the current state.', 'feedcentral-connector' ),
			'rights_evidence_review_unauthorized' => __( 'You do not have permission to change this.', 'feedcentral-connector' ),
			'rights_evidence_review_invalid_nonce' => __( 'Security check failed. Please try again.', 'feedcentral-connector' ),
			'rights_evidence_review_invalid_post' => __( 'That Post is not one this plugin manages.', 'feedcentral-connector' ),
			'rights_evidence_review_done'   => __( 'Review status updated.', 'feedcentral-connector' ),
			'publishing_saved'              => __( 'Publishing Policy saved. This only affects new articles from now on.', 'feedcentral-connector' ),
			'publishing_unauthorized'       => __( 'You do not have permission to change these settings.', 'feedcentral-connector' ),
			'publishing_invalid_nonce'      => __( 'Security check failed. Please try again.', 'feedcentral-connector' ),
			'publishing_invalid_mode'       => __( 'The selected publishing policy is not recognized.', 'feedcentral-connector' ),
			'post_author_saved'             => __( 'Post Author saved. This only affects new articles from now on.', 'feedcentral-connector' ),
			'post_author_unauthorized'      => __( 'You do not have permission to change these settings.', 'feedcentral-connector' ),
			'post_author_invalid_nonce'     => __( 'Security check failed. Please try again.', 'feedcentral-connector' ),
			'post_author_invalid_user'      => __( 'The selected user is not eligible to be the Post Author (must be able to publish posts).', 'feedcentral-connector' ),
			// P2 fix — found during this remediation pass's own adversarial re-review: Sync
			// Settings (the "Check for news" interval / "Maximum new articles per sync run" form
			// on the Sync page) had no notice-map entries at all, despite a genuine live form/
			// admin-post handler posting to it — a completely successful settings save rendered
			// as a red "Unknown result." error, the exact class of defect this same pass already
			// fixed for sync_*/cron_manual_mode.
			'sync_settings_saved'           => __( 'Sync settings saved.', 'feedcentral-connector' ),
			'sync_settings_unauthorized'    => __( 'You do not have permission to change these settings.', 'feedcentral-connector' ),
			'sync_settings_invalid_nonce'   => __( 'Security check failed. Please try again.', 'feedcentral-connector' ),
			'sync_settings_invalid_interval' => __( 'The selected sync schedule is not recognized.', 'feedcentral-connector' ),
		);
		return isset( $map[ $notice ] ) ? $map[ $notice ] : __( 'Unknown result.', 'feedcentral-connector' );
	}

	private function render_last_test( $last_test ) {
		echo '<h2>' . esc_html__( 'Last Connection Test', 'feedcentral-connector' ) . '</h2>';

		if ( null === $last_test ) {
			echo '<p>' . esc_html__( 'No connection test has been run yet.', 'feedcentral-connector' ) . '</p>';
			return;
		}

		$when = gmdate( 'Y-m-d H:i:s', (int) $last_test['timestamp'] ) . ' UTC';

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: date/time, 2: safe result message */
				__( '%1$s — %2$s', 'feedcentral-connector' ),
				$when,
				$last_test['message']
			)
		) . '</p>';

		if ( Central_Result::CONNECTED === $last_test['outcome'] ) {
			echo '<p>' . esc_html__( 'The configured credential is valid and account.read is available.', 'feedcentral-connector' ) . '</p>';
			return;
		}

		$guidance = Refusal_Guidance::for_central_outcome( $last_test['outcome'] );
		if ( null !== $guidance ) {
			Refusal_Guidance::render( $guidance );
		}
	}
}
