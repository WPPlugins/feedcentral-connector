<?php
/**
 * Connector 1.2.0 (FC-F-079 / FC-I-276 O2) — one place that turns a FeedCentral refusal into a
 * next step the site owner can act on: what happened, what to do, and where (the Portal's Plans &
 * Billing page, the Portal usage page, the public WordPress guide / troubleshooting docs, or this
 * plugin's own Connect step).
 *
 * Pure: no HTTP call, no option read, no telemetry. Every link is a fixed, public FeedCentral URL
 * or a local admin URL; nothing about this site is appended to any of them.
 */

namespace NewsCentralConnector\Admin;

use NewsCentralConnector\Api\Central_Result;
use NewsCentralConnector\Setup\Setup_Page;
use NewsCentralConnector\Setup\Setup_State;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Refusal_Guidance {

	/** Portal "Plans & Billing" (src/News.Portal/Pages/Dashboard/Billing/Index.cshtml). */
	const PLANS_URL = 'https://portal.feedcentral.io/dashboard/billing';

	/** Portal usage page (src/News.Portal/Pages/Dashboard/Usage). */
	const USAGE_URL = 'https://portal.feedcentral.io/dashboard/usage';

	/** Portal sign-up (src/News.Portal/Pages/Dashboard/Account/SignUp.cshtml). */
	const SIGNUP_URL = 'https://portal.feedcentral.io/dashboard/account/signup';

	/** Public pricing page (src/News.Web/Pages/Marketing/Pricing.cshtml). */
	const PRICING_URL = 'https://feedcentral.io/pricing';

	/** Public WordPress plugin guide, including its Troubleshooting table (src/News.Web/DocsContent/wordpress.md). */
	const WORDPRESS_GUIDE_URL = 'https://feedcentral.io/docs/wordpress';

	/** Public troubleshooting page (src/News.Web/DocsContent/troubleshooting.md). */
	const TROUBLESHOOTING_URL = 'https://feedcentral.io/docs/troubleshooting';

	/** Public contact page (src/News.Web/Pages/Marketing/Contact.cshtml). */
	const CONTACT_URL = 'https://feedcentral.io/contact';

	private function __construct() {
	}

	/**
	 * @param string|null $outcome A Central_Result outcome constant.
	 * @return array{text:string,actions:array<int,array{label:string,url:string,external:bool}>}|null Null when there is nothing to act on.
	 */
	public static function for_central_outcome( $outcome ) {
		switch ( $outcome ) {
			case Central_Result::CAPABILITY_NOT_ENTITLED:
				return array(
					'text'    => __( 'This site has no active FeedCentral plan or Evaluation Trial that includes news delivery. A trial is granted once per site, account and organization; when it has been used or has ended, choose a plan for this site in the FeedCentral Portal. Syncing resumes automatically once a plan is active.', 'feedcentral-connector' ),
					'actions' => array(
						self::external( __( 'Choose a plan', 'feedcentral-connector' ), self::PLANS_URL ),
						self::external( __( 'Compare plans', 'feedcentral-connector' ), self::PRICING_URL ),
						self::external( __( 'Troubleshooting', 'feedcentral-connector' ), self::WORDPRESS_GUIDE_URL ),
					),
				);
			case Central_Result::QUOTA_EXHAUSTED:
				return array(
					'text'    => __( 'This site has used its article allowance for the current period. Nothing is lost: syncing resumes automatically when the allowance resets. For more articles, upgrade the plan in the FeedCentral Portal.', 'feedcentral-connector' ),
					'actions' => array(
						self::external( __( 'View usage', 'feedcentral-connector' ), self::USAGE_URL ),
						self::external( __( 'Upgrade plan', 'feedcentral-connector' ), self::PLANS_URL ),
					),
				);
			case Central_Result::UNAUTHENTICATED:
				return array(
					'text'    => __( 'FeedCentral no longer accepts this site\'s key: it was revoked, replaced or removed (for example when the site was disconnected in the Portal). Click Connect FeedCentral to issue a new key; your settings, mappings and articles are kept.', 'feedcentral-connector' ),
					'actions' => array(
						self::internal( __( 'Reconnect FeedCentral', 'feedcentral-connector' ), Setup_Page::page_url( Setup_State::STEP_CONNECT ) ),
						self::external( __( 'Troubleshooting', 'feedcentral-connector' ), self::WORDPRESS_GUIDE_URL ),
					),
				);
			case Central_Result::WRONG_AUDIENCE:
			case Central_Result::SCOPE_DENIED:
				return array(
					'text'    => __( 'The configured key is not a WordPress Connector key (or lacks a permission the plugin needs). Use Connect FeedCentral, which issues the correct key automatically.', 'feedcentral-connector' ),
					'actions' => array(
						self::internal( __( 'Reconnect FeedCentral', 'feedcentral-connector' ), Setup_Page::page_url( Setup_State::STEP_CONNECT ) ),
						self::external( __( 'Troubleshooting', 'feedcentral-connector' ), self::WORDPRESS_GUIDE_URL ),
					),
				);
			case Central_Result::UNAVAILABLE:
				return array(
					'text'    => __( 'The connection to FeedCentral was lost (network error or timeout). Nothing was changed and the next sync retries automatically. If this persists, check that your host allows outbound HTTPS requests to api.feedcentral.io.', 'feedcentral-connector' ),
					'actions' => array(
						self::external( __( 'Troubleshooting', 'feedcentral-connector' ), self::WORDPRESS_GUIDE_URL ),
					),
				);
			case Central_Result::RATE_LIMITED:
				return array(
					'text'    => __( 'Too many requests in a short time. Nothing was changed; the next scheduled sync retries automatically.', 'feedcentral-connector' ),
					'actions' => array(),
				);
			case Central_Result::UNEXPECTED_STATUS:
			case Central_Result::MALFORMED_RESPONSE:
			case Central_Result::FORBIDDEN:
				return array(
					'text'    => __( 'FeedCentral could not complete the request. Nothing was changed; the next sync retries automatically. If this keeps happening, contact FeedCentral support.', 'feedcentral-connector' ),
					'actions' => array(
						self::external( __( 'Troubleshooting', 'feedcentral-connector' ), self::TROUBLESHOOTING_URL ),
						self::external( __( 'Contact support', 'feedcentral-connector' ), self::CONTACT_URL ),
					),
				);
			default:
				return null;
		}
	}

	/**
	 * Why no Evaluation Trial was granted, from POST /api/v1/trial's own outcome word (see Central's
	 * StartEvaluationTrialOutcome). Covers the site/identity verification refusals the server makes.
	 *
	 * @param string|null $registration_outcome
	 * @return array{title:string,text:string,actions:array<int,array{label:string,url:string,external:bool}>}|null
	 */
	public static function for_trial_registration( $registration_outcome ) {
		$plans = array(
			self::external( __( 'Choose a plan', 'feedcentral-connector' ), self::PLANS_URL ),
			self::external( __( 'Compare plans', 'feedcentral-connector' ), self::PRICING_URL ),
		);
		switch ( $registration_outcome ) {
			case 'siteAlreadyClaimed':
				return array(
					'title'   => __( 'This WordPress installation already used its Evaluation Trial', 'feedcentral-connector' ),
					'text'    => __( 'A different FeedCentral account already started a Trial on this exact WordPress installation. This does not affect your ability to connect — choose a paid plan for this site to receive articles.', 'feedcentral-connector' ),
					'actions' => $plans,
				);
			case 'alreadyUsed':
				return array(
					'title'   => __( 'This Site already used its Evaluation Trial', 'feedcentral-connector' ),
					'text'    => __( 'A Trial is never granted twice for the same Site. Article delivery for this Site is now governed by its FeedCentral plan — choose one in the Portal to continue receiving articles.', 'feedcentral-connector' ),
					'actions' => $plans,
				);
			case 'customerAlreadyUsed':
			case 'userAlreadyUsed':
				return array(
					'title'   => __( 'Your FeedCentral account already used its Evaluation Trial', 'feedcentral-connector' ),
					'text'    => __( 'Each account and organization receives one Evaluation Trial. This additional site needs a plan to receive articles.', 'feedcentral-connector' ),
					'actions' => $plans,
				);
			case 'userIdentityRequired':
				return array(
					'title'   => __( 'Connect with your verified FeedCentral account to start the Trial', 'feedcentral-connector' ),
					'text'    => __( 'The Evaluation Trial is tied to a verified FeedCentral account. Click Connect FeedCentral and sign in (verify your e-mail address first if you have just registered); the Trial starts when the connection completes.', 'feedcentral-connector' ),
					'actions' => array(
						self::internal( __( 'Connect FeedCentral', 'feedcentral-connector' ), Setup_Page::page_url( Setup_State::STEP_CONNECT ) ),
						self::external( __( 'Troubleshooting', 'feedcentral-connector' ), self::WORDPRESS_GUIDE_URL ),
					),
				);
			default:
				return null;
		}
	}

	/** Echoes the guidance text and its action links. Every value is escaped here. */
	public static function render( array $guidance ) {
		echo '<p class="ncc-guidance">' . esc_html( $guidance['text'] ) . '</p>';
		self::render_actions( $guidance['actions'] );
	}

	/** @param array<int,array{label:string,url:string,external:bool}> $actions */
	public static function render_actions( array $actions ) {
		if ( empty( $actions ) ) {
			return;
		}
		echo '<p class="ncc-actions">';
		$first = true;
		foreach ( $actions as $action ) {
			$class = $first ? 'button button-primary' : 'button';
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $action['url'] ) . '"';
			if ( $action['external'] ) {
				echo ' target="_blank" rel="noopener noreferrer"';
			}
			echo '>' . esc_html( $action['label'] ) . '</a> ';
			$first = false;
		}
		echo '</p>';
	}

	private static function external( $label, $url ) {
		return array( 'label' => $label, 'url' => $url, 'external' => true );
	}

	private static function internal( $label, $url ) {
		return array( 'label' => $label, 'url' => $url, 'external' => false );
	}
}
