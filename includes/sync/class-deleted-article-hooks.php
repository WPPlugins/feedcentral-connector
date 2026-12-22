<?php
/**
 * Records, for every FeedCentral-created post, that the site owner trashed or permanently deleted it (and forgets that when it is restored), so the
 * sync never silently recreates a post somebody removed on purpose. See Deleted_Article_Store. Registered in every runtime context (a post can be
 * deleted from wp-admin, WP-CLI or another plugin).
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Deleted_Article_Hooks {

	/** @var Deleted_Article_Store */
	private $store;

	public function __construct( ?Deleted_Article_Store $store = null ) {
		$this->store = $store ?: new Deleted_Article_Store();
	}

	public function register_hooks() {
		add_action( 'wp_trash_post', array( $this, 'on_removed' ) );
		add_action( 'before_delete_post', array( $this, 'on_removed' ) );
		add_action( 'untrash_post', array( $this, 'on_restored' ) );
	}

	public function on_removed( $post_id ) {
		$article_id = $this->article_id( $post_id );
		if ( '' !== $article_id ) {
			$this->store->remember( $article_id, time() );
		}
	}

	public function on_restored( $post_id ) {
		$article_id = $this->article_id( $post_id );
		if ( '' !== $article_id ) {
			$this->store->forget( $article_id );
		}
	}

	private function article_id( $post_id ) {
		$value = get_post_meta( (int) $post_id, Post_Meta_Keys::ARTICLE_ID, true );
		return is_string( $value ) ? $value : '';
	}
}
