<?php
/**
 * W14 — one place for every plugin-owned postmeta key name this sync path writes, so nothing
 * scatters a magic string across Article_Materializer/Sync_Controller. All values are already
 * namespaced (Settings/Credential_Store/Category_Mapping_Store use the same option-name prefix
 * convention) and start with an underscore — WordPress convention for "protected," never shown
 * in the default custom-fields UI.
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Post_Meta_Keys {

	private function __construct() {
	}

	/** The Central Article's stable identity (a GUID string) — the sole basis for create-vs-update lookup (§8/§9). Never title/slug/URL/timestamp. */
	const ARTICLE_ID = '_news_central_connector_article_id';

	/** The source publisher's original article URL, for attribution — never used for identity. */
	const SOURCE_URL = '_news_central_connector_source_url';

	/** The source publisher's display name, if Central supplied one. */
	const SOURCE_NAME = '_news_central_connector_source_name';

	/** Central's own `publishedAt` (UTC, ISO-8601 as delivered), independent of `post_date`/`post_date_gmt`'s WordPress-native storage. */
	const PUBLISHED_AT = '_news_central_connector_published_at';

	/**
	 * Ordinal-sorted hash of the plugin-owned fields (title/content/category keys) as LAST
	 * WRITTEN by this plugin — §17/§43's basis for "did the admin edit this since our last
	 * sync" and "did nothing material change, skip the update."
	 */
	const CONTENT_HASH = '_news_central_connector_content_hash';

	/** Bumped only if a future wave changes what this plugin considers "plugin-owned" — lets a future migration recognize old rows. */
	const SYNC_VERSION = '_news_central_connector_sync_version';

	/** SEO-A bumped this to 2 — post_excerpt became a second plugin-owned, independently-tracked field (see EXCERPT_HASH). */
	const CURRENT_SYNC_VERSION = 2;

	/**
	 * SEO-A — ordinal-sorted hash of `post_excerpt` as LAST WRITTEN by this plugin. Deliberately a
	 * SEPARATE hash from CONTENT_HASH (title/content), not a wider combined one: widening
	 * CONTENT_HASH to also cover excerpt would have changed its hash algorithm's input shape,
	 * which would make every Post already synced before this feature's own stored CONTENT_HASH
	 * permanently un-matchable against the new formula — silently and permanently converting every
	 * pre-existing Post's next legitimate content update into a false CONFLICT. Excerpt gets its
	 * own, independent, orthogonal ownership check instead (mirrors CONTENT_HASH's own "did the
	 * live value still match what we last wrote" logic, applied to exactly one field) — see
	 * Article_Materializer::refresh_excerpt_if_unowned(). An ABSENT value here (a Post materialized
	 * before this feature existed, or whose excerpt was already manually set before it existed) is
	 * deliberately treated as "not FeedCentral's to touch," never as "safe to initialize now" — see
	 * that method's own doc comment for the full reasoning.
	 */
	const EXCERPT_HASH = '_news_central_connector_excerpt_hash';

	/** W17 §31/§39 — Central's `contentMode` for the currently-materialized content: 'ai' or 'source'. Provenance only — this plugin never branches sync behavior on it (§39: WordPress still sanitizes/escapes identically either way). */
	const CONTENT_MODE = '_news_central_connector_content_mode';

	/** W17 — Central's `generatedVersion` when CONTENT_MODE is 'ai'; empty string when the content is source/canonical. */
	const GENERATED_VERSION = '_news_central_connector_generated_version';

	/** FC-F-043 — ISO 8601 time this plugin moved the post to the Trash because Central withdrew the licensed content it was derived from (Content_Withdrawal_Processor). Audit only. */
	const RIGHTS_WITHDRAWN_AT = '_news_central_connector_rights_withdrawn_at';

	/**
	 * Complete WordPress Article wave — a JSON array of `post_tag` term IDs this plugin itself
	 * last assigned to this Post (mirrors Media_Meta_Keys::POST_THUMBNAIL_OWNER's own "ownership"
	 * pattern, applied to a whole SET instead of a single value). On resync, only a term ID
	 * present in THIS list from the PREVIOUS sync may ever be removed by Tag_Materializer — a
	 * term an admin added manually (never recorded here) is never touched. Absent entirely for a
	 * Post materialized before this feature existed, or one Central never sent any tags for.
	 */
	const TAG_TERM_IDS = '_news_central_connector_tag_term_ids';

	/**
	 * Automatic SEO Pipeline wave — FeedCentral's own persisted SEO title suggestion, ALWAYS
	 * refreshed to Central's latest `effectiveSeoTitle` (falling back to the same canonical
	 * algorithm `post_title` itself uses) on every sync — independent of, and never written to,
	 * `post_title`. This is what every SEO plugin adapter (Yoast/Rank Math/AIOSEO/SEOPress) now
	 * reads for its OWN suggestion, instead of reusing `post_title` — see each adapter's own
	 * updated doc comment for why: `post_title` is the visible editorial Article title/H1
	 * (GeneratedTitle) and must never be silently replaced by SEO-optimized text merely because one
	 * exists (owner decision, LOCKED — see DECISIONS.md). No ownership tracking needed here (unlike
	 * CONTENT_HASH/EXCERPT_HASH) — this key is never a WordPress-native editable field a human could
	 * edit through the normal editor UI; "has a human taken ownership" is answered per-plugin by
	 * that plugin's OWN real meta key (e.g. `_yoast_wpseo_title`), already checked first by every
	 * adapter before it ever falls back to this suggestion.
	 */
	const SEO_TITLE_SUGGESTION = '_news_central_connector_seo_title_suggestion';

	/** Automatic SEO Pipeline wave — the description sibling of SEO_TITLE_SUGGESTION; see its own doc comment for the full reasoning. */
	const SEO_DESCRIPTION_SUGGESTION = '_news_central_connector_seo_description_suggestion';

	/**
	 * FC-F-080 (1.2.0) — the licence-required credit Central sent with this item (`attribution`), as sanitized JSON
	 * (text, sourceName, sourceUrl, licenceName, licenceUrl, modified). Present only for items whose source licence requires
	 * a credit; refreshed on every sync and deleted when Central no longer sends one. The same credit is rendered as the
	 * last paragraph of post_content (class "feedcentral-attribution").
	 */
	const ATTRIBUTION = '_news_central_connector_attribution';
}
