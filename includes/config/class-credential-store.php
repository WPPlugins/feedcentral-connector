<?php
/**
 * Resolves the News Central credential. Two sources, constant wins (§11):
 *
 *   A. the wp-config.php constant NEWS_CENTRAL_CONNECTOR_CENTRAL_CREDENTIAL,
 *      for server-managed/advanced installs;
 *   B. the WordPress option news_central_connector_credential, stored with
 *      autoload disabled, for ordinary installs.
 *
 * Deliberately NOT homegrown-encrypted at rest: a reversible cipher whose
 * key lives in the same database/filesystem as the ciphertext (the only
 * place a WordPress plugin could put one without external key management)
 * provides no real protection against anyone who could already read the
 * database — it would only let this plugin claim "encrypted" without the
 * claim being true. Anyone with read access to wp_options already has
 * comparable access to wp-config.php and the database credentials that
 * protect both equally. The constant path is offered specifically for
 * installs that want the secret OUT of the database entirely.
 *
 * NEVER logged, NEVER echoed back into the settings field, NEVER exposed
 * via REST, NEVER autoloaded.
 */

namespace NewsCentralConnector\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Credential_Store {

	const CONSTANT_NAME = 'NEWS_CENTRAL_CONNECTOR_CENTRAL_CREDENTIAL';
	const OPTION_NAME    = 'news_central_connector_credential';

	const SOURCE_NONE     = 'none';
	const SOURCE_CONSTANT = 'constant';
	const SOURCE_OPTION   = 'option';

	/** @var callable Returns the constant's current string value, or null if undefined. */
	private $constant_reader;

	/**
	 * @param callable|null $constant_reader Injectable so tests can simulate "the wp-config.php
	 *   constant is/isn't defined" without relying on PHP's real define(), which — being a
	 *   process-global, one-shot operation — cannot be un-set or redefined between test cases
	 *   in the same process. Production code always uses the default (the real constant).
	 */
	public function __construct( ?callable $constant_reader = null ) {
		$this->constant_reader = $constant_reader ?: function () {
			return defined( self::CONSTANT_NAME ) ? (string) constant( self::CONSTANT_NAME ) : null;
		};
	}

	/** @return string Empty string if not configured anywhere. */
	public function get() {
		$constant_value = $this->constant_value();
		if ( null !== $constant_value ) {
			return $constant_value;
		}

		$value = get_option( self::OPTION_NAME, '' );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * @return string One of the SOURCE_* constants — safe to render in the admin UI (never the value itself).
	 */
	public function source() {
		if ( $this->is_constant_defined() ) {
			return self::SOURCE_CONSTANT;
		}
		if ( '' !== $this->option_value() ) {
			return self::SOURCE_OPTION;
		}
		return self::SOURCE_NONE;
	}

	public function is_configured() {
		return self::SOURCE_NONE !== $this->source();
	}

	/**
	 * Externally-managed credentials are read-only from the plugin's
	 * perspective — the admin UI must not offer to overwrite what
	 * wp-config.php already decided.
	 */
	public function is_externally_managed() {
		return $this->is_constant_defined();
	}

	/**
	 * @param string $new_value Empty string explicitly means "remove the stored credential" — a
	 *   caller must pass the CURRENT value back in if the intent was "leave unchanged" (§28: a
	 *   blank submitted field must not unintentionally erase a configured secret — that decision
	 *   belongs to the admin form controller, not here).
	 */
	public function set( $new_value ) {
		if ( $this->is_externally_managed() ) {
			return false;
		}

		if ( '' === $new_value ) {
			delete_option( self::OPTION_NAME );
			return true;
		}

		update_option( self::OPTION_NAME, (string) $new_value, false );
		return true;
	}

	private function constant_value() {
		$value = call_user_func( $this->constant_reader );
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}

	private function is_constant_defined() {
		return null !== $this->constant_value();
	}

	private function option_value() {
		$value = get_option( self::OPTION_NAME, '' );
		return is_string( $value ) ? $value : '';
	}
}
