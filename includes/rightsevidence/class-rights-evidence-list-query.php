<?php
/**
 * W31 — the Rights Evidence admin page's list data source. Deliberately scoped to THIS Site's
 * own synced Posts only — pages LOCALLY over `wp_postmeta` (the exact same get_posts() shape
 * Media\Media_List_Query already uses), never a platform-wide Central catalog read. For each
 * bounded page of Posts, batches exactly their Article ids into ONE Central_Client::rights_evidence()
 * call — never N per-row requests.
 *
 * KNOWN SCALING/FILTER NOTE (documented, not silently accepted — same discipline
 * EfArticleImageDiscoveryStore's own "KNOWN SCALING NOTE" doc comment already establishes on the
 * Central side): the optional license-strength filter can only be applied to the CURRENT page's
 * evidence (evidence lives on Central, pagination lives on local Post ids — there is no single
 * query that can push the filter server-side across both). A filtered page may therefore show
 * fewer than DEFAULT_PER_PAGE rows, or none, even when a later page has matches — this is called
 * out explicitly in the admin page's own copy, never silently presented as "no matches exist."
 */

namespace NewsCentralConnector\RightsEvidence;

use NewsCentralConnector\Api\Central_Client;
use NewsCentralConnector\Api\Central_Result;
use NewsCentralConnector\Sync\Post_Meta_Keys;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Rights_Evidence_List_Query {

	const DEFAULT_PER_PAGE = 20;

	/** @var Central_Client */
	private $client;

	public function __construct( Central_Client $client ) {
		$this->client = $client;
	}

	/**
	 * @param int         $page            1-based page number.
	 * @param int         $per_page        Bounded page size — never "all."
	 * @param string|null $license_filter  An exact licenseEvidenceStrength value ('Strong'/
	 *   'Partial'/'None') or 'NoEvidence' (no row on Central at all) or 'CentralUnreachable' to
	 *   filter the CURRENT page to (see class doc comment's scaling note) — null means no filter.
	 * @return array{items:array[],page:int,per_page:int,has_more:bool,evidence_reachable:bool}
	 */
	public function page( $page = 1, $per_page = self::DEFAULT_PER_PAGE, $license_filter = null ) {
		$page     = max( 1, (int) $page );
		$per_page = max( 1, (int) $per_page );

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin-only, paginated (per_page+1) list of this plugin's own posts keyed by its indexed-by-WordPress postmeta key; no custom table is used by design.
		$query = array(
			'post_type'      => 'post',
			'post_status'    => 'any',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin-only Rights Evidence screen, paged; the key is the plugin's own article id meta present on every synced Post (it selects Connector Posts), and a custom table would be a disproportionate schema change.
			'meta_key'       => Post_Meta_Keys::ARTICLE_ID,
			'posts_per_page' => $per_page + 1,
			'offset'         => ( $page - 1 ) * $per_page,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		);
		$ids = get_posts( $query );

		$has_more = count( $ids ) > $per_page;
		$ids      = array_slice( $ids, 0, $per_page );

		if ( empty( $ids ) ) {
			return array( 'items' => array(), 'page' => $page, 'per_page' => $per_page, 'has_more' => false, 'evidence_reachable' => true );
		}

		$article_id_by_post = array();
		foreach ( $ids as $post_id ) {
			$article_id_by_post[ $post_id ] = (string) get_post_meta( $post_id, Post_Meta_Keys::ARTICLE_ID, true );
		}

		$result             = $this->client->rights_evidence( array_values( $article_id_by_post ) );
		$evidence_reachable = Central_Result::RIGHTS_EVIDENCE_LOADED === $result->outcome();
		$evidence_by_article = array();
		if ( $evidence_reachable ) {
			foreach ( $result->rights_evidence_items() as $row ) {
				$evidence_by_article[ $row['articleId'] ] = $row;
			}
		}

		$items = array();
		foreach ( $ids as $post_id ) {
			$article_id = $article_id_by_post[ $post_id ];
			$evidence   = isset( $evidence_by_article[ $article_id ] ) ? $evidence_by_article[ $article_id ] : null;

			$bucket = ! $evidence_reachable ? 'CentralUnreachable' : ( null === $evidence ? 'NoEvidence' : $evidence['licenseEvidenceStrength'] );
			if ( null !== $license_filter && $license_filter !== $bucket ) {
				continue;
			}

			$post = get_post( $post_id );
			$items[] = array(
				'post_id'    => $post_id,
				'post_title' => $post ? (string) $post->post_title : '',
				'article_id' => $article_id,
				'evidence'   => $evidence,
				'bucket'     => $bucket,
				'reviewed'   => (bool) get_post_meta( $post_id, Rights_Evidence_Meta_Keys::POST_REVIEWED, true ),
			);
		}

		return array(
			'items'              => $items,
			'page'               => $page,
			'per_page'           => $per_page,
			'has_more'           => $has_more,
			'evidence_reachable' => $evidence_reachable,
		);
	}
}
