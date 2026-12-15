<?php
/**
 * Expiring claims and audit records for WP 2FA abilities.
 *
 * @package WP2FA\Abilities
 */

namespace WP2FA\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Database-backed records shared by concurrent requests.
 *
 * @since 4.4.0
 */
final class Ability_Store {
	public const PREFIX        = 'wp_2fa_ability_record_';
	public const CLEANUP       = 'wp_2fa_ability_cleanup';
	public const REVIEW_ACTION = 'wp2fa_review_ability';

	/**
	 * Save a preview for browser review and return its confirmation details.
	 *
	 * @param string $hash Expected fingerprint of the eventual apply request.
	 * @param string $label Localized operation name.
	 * @param array  $plan Details the administrator will review.
	 * @return array|\WP_Error
	 */
	public static function preview( string $hash, string $label, array $plan ) {
		$token   = \wp_generate_password( 32, false );
		$created = time();
		$expiry  = $created + 15 * MINUTE_IN_SECONDS;
		$id      = hash( 'sha256', $token );
		$review  = \wp_json_encode(
			array(
				'actor'   => \get_current_user_id(),
				'created' => $created,
				'label'   => $label,
				'plan'    => $plan,
			)
		);
		if ( false === $review || ! self::insert( 'confirm_' . $id, $expiry . ':' . $hash . ':' . $review ) ) {
			return Policy_Abilities::error( 'internal_error', \__( 'Could not save this preview.', 'wp-2fa' ), 500 );
		}

		return array(
			'confirmation_token' => $token,
			'token_expires_at'   => gmdate( 'c', $expiry ),
			'approval_url'       => self::review_url( $id ),
		);
	}

	/** @return string Local approval page for the preview. */
	private static function review_url( string $id ): string {
		return \add_query_arg(
			array(
				'action' => self::REVIEW_ACTION,
				'review' => $id,
			),
			\admin_url( 'admin-post.php' )
		);
	}

	/** @return bool Whether the exact preview was approved in wp-admin. */
	public static function approved( string $id, string $record ): bool {
		$expiry = explode( ':', $record, 2 )[0];
		return self::get( 'approved_' . $id ) === $expiry . ':' . hash( 'sha256', $record );
	}

	/**
	 * Check the logged-in browser and resolve a preview owned by this administrator.
	 *
	 * @param string $id Review identifier, the one-way digest of the apply token.
	 * @return array|\WP_Error
	 */
	private static function review( string $id ) {
		$actor = \get_current_user_id();
		if ( ! $actor || $actor !== \wp_validate_auth_cookie( '', 'logged_in' ) || ! Abilities::permitted() || Abilities::application_password_id() ) {
			return Policy_Abilities::error( 'browser_required', \__( 'Sign in to wp-admin as the administrator who requested this preview.', 'wp-2fa' ), 403 );
		}

		$record = (string) self::get( 'confirm_' . $id );
		$parts  = explode( ':', $record, 3 );
		$review = json_decode( $parts[2] ?? '', true );
		if ( (int) $parts[0] <= time() || ( $review['actor'] ?? 0 ) !== $actor || empty( $review['created'] ) ) {
			return Policy_Abilities::error( 'confirmation_invalid', \__( 'This preview is unavailable. Request a new preview from your tool.', 'wp-2fa' ), 409 );
		}

		return $review + array(
			'record' => $record,
			'expiry' => $parts[0],
		);
	}

	/**
	 * Resolve a fresh browser session's single-preview claim.
	 *
	 * @param array  $review Stored preview.
	 * @param string $id     Review identifier.
	 * @return array Empty if a new sign-in is required.
	 */
	private static function approval_session( array $review, string $id ): array {
		$token   = \wp_get_session_token();
		$session = \WP_Session_Tokens::get_instance( $review['actor'] )->get( $token );
		$login   = (int) ( $session['login'] ?? 0 );
		if ( $login <= $review['created'] ) {
			return array();
		}

		$key   = 'approval_session_' . hash( 'sha256', $token );
		$value = ( $login + 15 * MINUTE_IN_SECONDS ) . ':' . $id;
		$claim = self::get( $key );
		return null === $claim || $claim === $value ? array( $key, $value ) : array();
	}

	/**
	 * Record approval for a preview after validating the browser's form nonce.
	 *
	 * @param string $id    Review identifier.
	 * @param string $nonce Browser form nonce.
	 * @return true|\WP_Error
	 */
	public static function approve( string $id, string $nonce ) {
		$review = self::review( $id );
		if ( \is_wp_error( $review ) ) {
			return $review;
		}
		if ( ! \wp_verify_nonce( $nonce, self::REVIEW_ACTION . ':' . $id ) ) {
			return Policy_Abilities::error( 'invalid_approval_nonce', \__( 'Reload the review page and try again.', 'wp-2fa' ), 403 );
		}
		$session = self::approval_session( $review, $id );
		if ( ! $session || ( ! self::insert( $session[0], $session[1] ) && self::get( $session[0] ) !== $session[1] ) ) {
			return Policy_Abilities::error( 'fresh_sign_in_required', \__( 'Sign in again before approving this preview.', 'wp-2fa' ), 403 );
		}

		$key   = 'approved_' . $id;
		$value = $review['expiry'] . ':' . hash( 'sha256', $review['record'] );
		if ( ! self::insert( $key, $value ) && self::get( $key ) !== $value ) {
			return Policy_Abilities::error( 'internal_error', \__( 'Could not save your approval. Try again.', 'wp-2fa' ), 500 );
		}

		return true;
	}

	/** Render the preview on GET and record a deliberate approval on POST. */
	public static function render_review(): void {
		\nocache_headers();
		\header( 'Referrer-Policy: no-referrer' );
		\header( "Content-Security-Policy: frame-ancestors 'none'" );
		$posted = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' );
		$input  = $posted ? $_POST : $_GET; // phpcs:ignore WordPress.Security.NonceVerification
		$id     = $input['review'] ?? '';
		$nonce  = $input['_wpnonce'] ?? '';
		$id     = is_string( $id ) && preg_match( '/\A[a-f0-9]{64}\z/', $id ) ? $id : '';
		$result = $posted ? self::approve( $id, is_string( $nonce ) ? \sanitize_text_field( \wp_unslash( $nonce ) ) : '' ) : self::review( $id );
		if ( \is_wp_error( $result ) ) {
			$args = array( 'response' => $result->get_error_data()['status'] );
			if ( in_array( $result->get_error_code(), array( 'wp_2fa_browser_required', 'wp_2fa_fresh_sign_in_required' ), true ) && '' !== $id ) {
				$args['link_url']  = \wp_login_url( self::review_url( $id ), true );
				$args['link_text'] = \esc_html__( 'Sign in to review the change', 'wp-2fa' );
			}
			\wp_die( \esc_html( $result->get_error_message() ), '', $args );
		}
		if ( $posted || self::approved( $id, $result['record'] ) ) {
			\wp_die( \esc_html__( 'Preview approved. Return to your tool to apply the change.', 'wp-2fa' ), '', array( 'response' => 200 ) );
		}

		\ob_start();
		?>
		<h1><?php echo \esc_html( $result['label'] ); ?></h1>
		<p><?php \esc_html_e( 'Review the exact change below. Approve only if you requested it and the listed changes match your intent.', 'wp-2fa' ); ?></p>
		<pre style="white-space: pre-wrap; overflow-wrap: anywhere"><?php echo \esc_html( \wp_json_encode( $result['plan'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) ); ?></pre>
		<?php if ( ! self::approval_session( $result, $id ) ) : ?>
			<p><a href="<?php echo \esc_url( \wp_login_url( self::review_url( $id ), true ) ); ?>"><?php \esc_html_e( 'Sign in again to approve this change', 'wp-2fa' ); ?></a></p>
		<?php else : ?>
		<form method="post" action="<?php echo \esc_url( \admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo \esc_attr( self::REVIEW_ACTION ); ?>">
			<input type="hidden" name="review" value="<?php echo \esc_attr( $id ); ?>">
			<?php \wp_nonce_field( self::REVIEW_ACTION . ':' . $id, '_wpnonce', false ); ?>
			<button class="button button-primary" type="submit"><?php \esc_html_e( 'Approve this change', 'wp-2fa' ); ?></button>
		</form>
		<?php endif; ?>
		<?php
		\wp_die( \ob_get_clean(), '', array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Use a shared table for grants against network-wide 2FA enrollments.
	 *
	 * @param string $key Unprefixed record key.
	 *
	 * @return string Options table for the current site or network.
	 *
	 * @since 4.4.0
	 */
	private static function table( string $key ): string {
		global $wpdb;
		return \is_multisite() && ( 0 === strpos( $key, 'bypass_' ) || 0 === strpos( $key, 'approval_session_' ) )
			? $wpdb->get_blog_prefix( \get_main_site_id() ) . 'options'
			: $wpdb->options;
	}

	/**
	 * Insert a record without replacing an existing claim.
	 *
	 * @param string $key Unprefixed record key.
	 * @param string $value Serialized record beginning with a Unix expiry timestamp.
	 *
	 * @return bool Whether a new record was inserted.
	 *
	 * @since 4.4.0
	 */
	public static function insert( string $key, string $value ): bool {
		global $wpdb;
		$table = self::table( $key );

		// The unique option_name index arbitrates concurrent claims. These records are never cached.
		return 1 === $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::PREFIX . $key,
				$value
			)
		);
	}

	/**
	 * Read a record without the options cache.
	 *
	 * @param string $key Unprefixed record key.
	 *
	 * @return string|null Stored value, or null when no record was found.
	 *
	 * @since 4.4.0
	 */
	public static function get( string $key ): ?string {
		global $wpdb;
		$table = self::table( $key );
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s", self::PREFIX . $key ) );
	}

	/**
	 * Consume the exact record that was checked.
	 *
	 * @param string $key Unprefixed record key.
	 * @param string $value Exact value obtained when the record was validated.
	 *
	 * @return bool Whether the matching record was deleted.
	 *
	 * @since 4.4.0
	 */
	public static function consume( string $key, string $value ): bool {
		global $wpdb;
		return 1 === $wpdb->delete(
			self::table( $key ),
			array(
				'option_name'  => self::PREFIX . $key,
				'option_value' => $value,
			)
		);
	}

	/**
	 * Serialize confirmed changes to this site's policy.
	 *
	 * @param callable $apply Operation to run while the policy is locked.
	 *
	 * @return array|\WP_Error Applied policy result or a save error.
	 * @since 4.4.0
	 */
	public static function with_policy_lock( callable $apply ) {
		global $wpdb;
		$name = hash( 'sha256', DB_NAME . ':' . $wpdb->options . ':wp2fa_policy' );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $name ) ) ) {
			return new \WP_Error( 'wp_2fa_policy_busy', \__( 'Another policy update is in progress. Try again shortly.', 'wp-2fa' ), array( 'status' => 409 ) );
		}
		try {
			// A waiting request may have loaded these entries before the preceding save.
			\wp_cache_delete( WP_2FA_POLICY_SETTINGS_NAME, 'options' );
			\wp_cache_delete( 'alloptions', 'options' );
			\wp_cache_delete( 'notoptions', 'options' );
			return $apply();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Delete expired records on this site.
	 *
	 * @return void
	 *
	 * @since 4.4.0
	 */
	public static function cleanup(): void {
		global $wpdb;
		foreach ( array_unique( array( $wpdb->options, self::table( 'bypass_' ) ) ) as $table ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d",
					$wpdb->esc_like( self::PREFIX ) . '%',
					time()
				)
			);
		}
	}

	/**
	 * Remove stored records and cleanup events on an opted-in uninstall.
	 *
	 * @return void
	 *
	 * @since 4.4.0
	 */
	public static function uninstall(): void {
		global $wpdb;
		$sites = \is_multisite()
			? \get_sites(
				array(
					'network_id' => \get_current_network_id(),
					'fields'     => 'ids',
					'number'     => 0,
				)
			)
			: array( \get_current_blog_id() );

		foreach ( $sites as $site_id ) {
			$switched = (int) $site_id !== \get_current_blog_id();
			if ( $switched ) {
				\switch_to_blog( (int) $site_id );
			}
			try {
				\wp_clear_scheduled_hook( self::CLEANUP );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) );
			} finally {
				if ( $switched ) {
					\restore_current_blog();
				}
			}
		}
	}

	/**
	 * Record at most one rejected request per actor and hour on this site.
	 *
	 * @param string $ability Namespaced ability name.
	 * @param string $outcome Rejection or validation error code.
	 *
	 * @return void
	 *
	 * @since 4.4.0
	 */
	public static function audit_rejection( string $ability, string $outcome ): void {
		self::audit( $ability, $outcome, array(), true );
	}

	/**
	 * Record an outcome with a reference and a bounded retention period.
	 *
	 * @param string $ability            Namespaced ability name.
	 * @param string $outcome            Stage, outcome, or error code to record.
	 * @param array  $context            Additional audit fields with sensitive inputs omitted.
	 * @param bool   $coalesce_rejection  Whether to suppress repeated rejected requests by the same actor.
	 *
	 * @return string Audit reference, or an empty string if no record was stored.
	 *
	 * @since 4.4.0
	 */
	public static function audit( string $ability, string $outcome, array $context = array(), bool $coalesce_rejection = false ): string {
		$actor = \get_current_user_id();
		$now   = time();
		if ( $coalesce_rejection && ! $actor ) {
			return '';
		}

		// The same unique key coalesces denials from concurrent requests and all abilities.
		$reference = $coalesce_rejection ? 'rejection_' . $actor . '_' . intdiv( $now, HOUR_IN_SECONDS ) : \wp_generate_uuid4();
		$entry     = array(
			'ability'   => $ability,
			'outcome'   => $outcome,
			'actor'     => $actor,
			'timestamp' => gmdate( 'c', $now ),
			'channel'   => defined( 'REST_REQUEST' ) && REST_REQUEST ? 'rest' : 'php',
			'auth'      => function_exists( 'rest_get_authenticated_app_password' ) && \rest_get_authenticated_app_password() ? 'application_password' : ( \wp_get_session_token() ? 'cookie' : 'other' ),
			'context'   => $context,
		);
		if ( ! $actor || ! self::insert( 'audit_' . $reference, ( $now + 30 * DAY_IN_SECONDS ) . ':' . \wp_json_encode( $entry ) ) ) {
			if ( $coalesce_rejection ) {
				return '';
			}
			$reference = '';
		} elseif ( ! \wp_next_scheduled( self::CLEANUP ) ) {
			\wp_schedule_event( $now + HOUR_IN_SECONDS, 'daily', self::CLEANUP );
		}
		\do_action( 'wp_2fa_ability_audit', $entry, $reference );
		return $reference;
	}
}
