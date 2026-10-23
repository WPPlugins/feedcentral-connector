<?php
namespace NewsCentralConnector\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEO-E — AIOSEO (All in One SEO) compatibility. A dedicated, self-contained adapter, deliberately
 * NOT merged with Yoast_Seo_Adapter or Rank_Math_Seo_Adapter — AIOSEO's own storage model is
 * architecturally different from both (see below), so its detection/manual-ownership reasoning is
 * independently re-derived from AIOSEO's own facts, not copied from either sibling adapter.
 *
 * CORRECTION to a prior project-memory claim (flagged per this wave's own Phase-0 instruction):
 * earlier memory ("FeedCentral SEO/H1 Design Lock" artifact and its CURRENT-STATE.md echo)
 * described AIOSEO's mechanism as an "`aioseo_get_post` filter." No such filter exists in AIOSEO's
 * current official documentation OR its current downloaded WordPress.org source (verified this
 * wave by downloading and grepping the real `all-in-one-seo-pack` plugin source directly, not
 * relying on search-engine summaries alone). The real, current, officially documented output
 * filters are `aioseo_title` and `aioseo_description` (aioseo.com/docs/aioseo_title/,
 * aioseo.com/docs/aioseo_description/ — both re-verified this wave), each a single-argument
 * `apply_filters( $name, $value )` call, confirmed at the exact call site in AIOSEO's own source:
 * `Common\Meta\Helpers::sanitize()` (`app/Common/Meta/Helpers.php`), invoked from
 * `Common\Meta\Title::getPostTitle()` / `Common\Meta\Description::getPostDescription()`. This
 * class-doc correction has also been made in `DECISIONS.md`'s SEO-E entry.
 *
 * STORAGE MODEL (FACT, re-verified this wave against AIOSEO's real, current source — the single
 * most important architectural fact of this adapter, per the governing instruction's own "prove
 * the actual supported mechanism before coding" requirement): AIOSEO's real, authoritative,
 * per-post title/description storage is a CUSTOM DATABASE TABLE (`wp_aioseo_posts`), never
 * postmeta. `Common\Meta\Title::getPostTitle()` reads the manual value via
 * `aioseo()->meta->metaData->getMetaData( $post )->title` — a live read from that custom table,
 * not from `get_post_meta()`. Direct manipulation of that table (raw SQL, or coupling to AIOSEO's
 * own internal `Models\Post`/`MetaData` classes) is exactly the "private table writes / internal
 * class dependency" this wave's governing instruction says to STOP and redesign around — so this
 * adapter never touches it, in either direction.
 *
 * MANUAL-OVERRIDE DETECTION (RECOMMENDATION, independently re-derived and confirmed against real
 * source — not a guess): `_aioseo_title` / `_aioseo_description` postmeta ARE written by AIOSEO
 * itself, but AIOSEO's own documentation describes them as compatibility-only "duplicates ...
 * created for compatibility with plugins like WPML" and explicitly NOT what AIOSEO reads back for
 * its own output. Taken alone this would make them an unreliable signal. Tracing the real source
 * resolves the uncertainty: `Common\Models\Post::savePost( $postId, $data )` is the SINGLE
 * canonical save path for every AIOSEO post write, regardless of caller (classic metabox, REST,
 * Gutenberg sidebar) — immediately after persisting `$data` to the custom table, it unconditionally
 * calls `self::updatePostMeta( $postId, $data )`, which does
 * `update_post_meta( $postId, '_aioseo_title', $data['title'] )` (and the same for `description`)
 * whenever that key is present in the save payload — "so that it can be used for localization" per
 * its own doc comment. `savePost()` also runs `checkForDefaultFormat()` first, which AIOSEO's own
 * comment describes as clearing the title/description back to empty when the saved value is
 * identical to the auto-generated default — i.e. AIOSEO itself already distinguishes "a real,
 * intentional override" from "coincidentally matches the template" before this postmeta is ever
 * written. Net result: `_aioseo_title`/`_aioseo_description` postmeta reliably mirrors "has a
 * human (or any other caller) ever explicitly saved a per-post value," entirely independent of
 * AIOSEO's own runtime-computed template default (which is never persisted anywhere) — the same
 * usable signal Yoast's/Rank Math's own manual-value postmeta provide, just reached by tracing the
 * real save path rather than trusting either plugin's own storage-model framing at face value.
 * `get_post_meta()` (WordPress's own core API) is used to read it — never any AIOSEO class.
 *
 * DISCLOSED LIMITATION, elevated versus the Yoast/Rank Math adapters (documented, not resolved
 * this wave): AIOSEO's own documentation explicitly frames this postmeta as a compatibility
 * side-effect, not a committed public contract — unlike Yoast's/Rank Math's own manual-value
 * postmeta keys, which carry no such disclaimer. A future AIOSEO release could stop this sync
 * without it counting as a documented breaking change. Failure direction if that ever happens:
 * `_aioseo_title`/`_aioseo_description` would read empty even when a real manual value exists in
 * the custom table, and this adapter would then supply FeedCentral's own suggestion where it
 * should have deferred — the same systemic weak point already accepted for the Yoast/Rank Math
 * adapters (their own postmeta keys are also outside each plugin's official "Developer Hooks" doc
 * pages), but here backed by an explicit secondary-storage disclaimer, so called out with extra
 * emphasis. See VALIDATION.md's SEO-E entry for what the real runtime gate could and could not
 * confirm about this behavior.
 *
 * Template variables (RECOMMENDATION): AIOSEO's title/description Content-Type templates resolve
 * smart tags (`#post_title`, `#separator_sa`, `#site_title`, etc.) before either filter fires —
 * this adapter supplies a flat, already-resolved string and never attempts to reproduce that
 * resolution, identical in kind to the disclosed Yoast/Rank Math Title-Template limitations.
 *
 * Detection (LOCKED): `defined('AIOSEO_VERSION')` — confirmed via AIOSEO's own current source
 * (`app/AIOSEO.php`'s `constants()` method defines it from the plugin's own header data, called
 * synchronously from `aioseo()`, which the plugin's own main file invokes at file-scope on load —
 * so the constant is defined before any later-loading plugin's `plugins_loaded` callback runs, the
 * same timing guarantee `WPSEO_VERSION`/`RANK_MATH_VERSION` provide). Injectable via the
 * constructor, mirroring both sibling adapters' pattern. No stored "AIOSEO active" flag — pure
 * runtime detection, works whether AIOSEO (Free) or AIOSEO Pro is the active product, since both
 * go through the same `aioseo()`/`constants()` bootstrap.
 *
 * Failure isolation (LOCKED): every filter callback wrapped in try/catch — a failure degrades to
 * "AIOSEO's own already-resolved value passes through unchanged," never a broken page.
 *
 * Coexistence with Yoast_Seo_Adapter / Rank_Math_Seo_Adapter (evaluated, no STOP condition — same
 * reasoning shape as SEO-D's own Yoast coexistence audit, see DECISIONS.md's SEO-E entry): all
 * three adapters hook entirely separate, non-overlapping filter chains on three separate plugins'
 * own independent rendering pipelines — no shared state or call path between any of them. If more
 * than one is simultaneously active (not a supported configuration, not FeedCentral's
 * responsibility to arbitrate), each adapter independently and correctly supplies the SAME
 * underlying suggestion (`post_title`/`post_excerpt`) to its own target plugin only.
 *
 * Explicitly, permanently OUT OF SCOPE for this class (see DECISIONS.md's SEO-E entry): canonical
 * URL, robots/indexability, Open Graph, Twitter, schema/JSON-LD — no filter for any of them is
 * registered here, enforced permanently by tests/Architecture/NoFrontendSeoOutputTest.php's static
 * scan.
 */

use NewsCentralConnector\Sync\Post_Meta_Keys;

final class Aioseo_Seo_Adapter {

	const TITLE_META    = '_aioseo_title';
	const METADESC_META = '_aioseo_description';

	/** @var callable */
	private $is_active_check;

	/** @param callable|null $is_active_check Injectable so tests can simulate "AIOSEO is active" without a real, un-resettable define(). Production always defaults to the real check. */
	public function __construct( ?callable $is_active_check = null ) {
		$this->is_active_check = $is_active_check ?: function () {
			return defined( 'AIOSEO_VERSION' );
		};
	}

	public function is_active() {
		return (bool) call_user_func( $this->is_active_check );
	}

	/**
	 * Safe to call unconditionally, every runtime context, every request — a genuine no-op when
	 * AIOSEO is inactive (pure runtime detection, no stored flag). Idempotent in the sense that
	 * matters: WordPress's own add_filter() de-duplicates an identical (hook, callback, priority)
	 * registration, so calling this more than once in the same request never accumulates duplicate
	 * hook firings.
	 */
	public function register_hooks() {
		if ( ! $this->is_active() ) {
			return;
		}
		add_filter( 'aioseo_title', array( $this, 'filter_title' ) );
		add_filter( 'aioseo_description', array( $this, 'filter_metadesc' ) );
	}

	/** @param string $title AIOSEO's own already-resolved title for the current request. */
	public function filter_title( $title ) {
		return $this->maybe_suggest( $title, self::TITLE_META, Post_Meta_Keys::SEO_TITLE_SUGGESTION );
	}

	/** @param string $description AIOSEO's own already-resolved meta description for the current request. */
	public function filter_metadesc( $description ) {
		return $this->maybe_suggest( $description, self::METADESC_META, Post_Meta_Keys::SEO_DESCRIPTION_SUGGESTION );
	}

	private function maybe_suggest( $current_value, $aioseo_meta_key, $suggestion_meta_key ) {
		try {
			$post_id = $this->resolve_feedcentral_post_id();
			if ( null === $post_id ) {
				return $current_value;
			}

			$manual_value = get_post_meta( $post_id, $aioseo_meta_key, true );
			if ( '' !== (string) $manual_value ) {
				return $current_value; // an explicit editor value (or AIOSEO's own prior resolution) always wins.
			}

			$suggestion = (string) get_post_meta( $post_id, $suggestion_meta_key, true );

			return '' !== $suggestion ? $suggestion : $current_value;
		} catch ( \Throwable $e ) {
			// Failure isolation (LOCKED) — never let an SEO suggestion failure affect frontend
			// output at all; AIOSEO's own already-resolved value simply passes through.
			return $current_value;
		}
	}

	/**
	 * @return int|null The current singular Post's id, ONLY if it is one this plugin actually
	 *   materialized (carries Post_Meta_Keys::ARTICLE_ID) — null for every other page (archives,
	 *   pages, non-FeedCentral posts, anything not a single 'post').
	 */
	private function resolve_feedcentral_post_id() {
		if ( ! is_singular( 'post' ) ) {
			return null;
		}
		$post_id = get_queried_object_id();
		if ( ! $post_id ) {
			return null;
		}
		$article_id = get_post_meta( $post_id, Post_Meta_Keys::ARTICLE_ID, true );
		return '' !== (string) $article_id ? (int) $post_id : null;
	}
}
