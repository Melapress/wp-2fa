<?php
/**
 * Responsible for the plugin login attempts
 *
 * @package    wp2fa
 * @subpackage traits
 * @copyright  2026 Melapress
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 * @link       https://wordpress.org/plugins/wp-2fa/
 */

namespace WP2FA\Admin\Methods\Traits;

use WP2FA\Utils\Debugging;
use WP2FA\Admin\Helpers\User_Helper;

defined( 'ABSPATH' ) || exit; // Exit if accessed directly.

/**
 * Responsible for the login attempts
 *
 * Two independent counters live here:
 *
 * - The second-factor attempt limit (since 4.2.0): five code submissions per
 *   user in a fifteen-minute window, shared by every login path and provider.
 *   It is kept in a row of the options table (the main site's on multisite),
 *   named `wp_2fa_second_factor_attempts_{user_id}` and holding
 *   "{expires}:{count}", so that competing requests are serialized by the
 *   database rather than by an object cache.
 * - The per-method login attempts (since 2.4.1): a user meta counter checked
 *   against {@see self::$number_of_allowed_attempts}.
 *
 * A class using this trait must declare the per-method meta key:
 *
 *     private static $logging_attempts_meta_key = WP_2FA_PREFIX . 'my-login-attempts';
 *
 * @since 2.4.1
 */
trait Login_Attempts {

	/**
	 * Holds the number of allowed attempts to login for the user.
	 *
	 * Applies to the per-method counter only; the second-factor attempt limit
	 * is fixed at five.
	 *
	 * @var integer
	 *
	 * @since 2.4.1
	 */
	private static $number_of_allowed_attempts = 3;

	/**
	 * Whether the user may not submit a second-factor code at the moment.
	 *
	 * Shared across all login providers and independent of a password login.
	 * A user is locked when the current window holds five attempts, or when a
	 * lock recorded by an earlier version (user meta) has not expired yet.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return bool True while the user is locked out.
	 *
	 * @since 4.2.0
	 */
	public static function second_factor_locked( \WP_User $user ): bool {
		$legacy = \get_user_meta( $user->ID, WP_2FA_PREFIX . 'second_factor_limit', true );
		if ( \is_array( $legacy ) && (int) ( $legacy['locked_until'] ?? 0 ) > \time() ) {
			return true;
		}
		$state = self::second_factor_attempt_state( $user );
		return null !== $state && $state['count'] >= 5 && $state['expires'] > \time();
	}

	/**
	 * Seconds until a locked second factor can be tried again.
	 *
	 * Takes the later of the current window's expiry and any lock recorded by
	 * an earlier version.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return int Seconds left, at least 1 while locked; 0 if not locked.
	 *
	 * @since 4.2.0
	 */
	public static function second_factor_lock_remaining( \WP_User $user ): int {
		if ( ! self::second_factor_locked( $user ) ) {
			return 0;
		}

		$until  = 0;
		$legacy = \get_user_meta( $user->ID, WP_2FA_PREFIX . 'second_factor_limit', true );
		if ( \is_array( $legacy ) ) {
			$until = (int) ( $legacy['locked_until'] ?? 0 );
		}
		$state = self::second_factor_attempt_state( $user );
		if ( null !== $state ) {
			$until = max( $until, $state['expires'] );
		}

		return max( 1, $until - \time() );
	}

	/**
	 * What a locked-out user is told: that they are locked out, and for how long.
	 *
	 * "Too many attempts" alone left them retrying, each time refused, with no
	 * idea whether to wait a minute or call someone.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return string Plain text; escape for the context it is printed in.
	 *
	 * @since 4.2.0
	 */
	public static function second_factor_lock_message( \WP_User $user ): string {
		$remaining = self::second_factor_lock_remaining( $user );

		if ( $remaining <= 0 ) {
			return __( 'Too many verification attempts. Please try again later.', 'wp-2fa' );
		}

		return sprintf(
			/* translators: %s: how long until the user can try again, e.g. "12 mins". */
			__( 'Too many verification attempts. Please try again in %s, or ask the site administrator to unlock your account.', 'wp-2fa' ),
			\human_time_diff( \time(), \time() + $remaining )
		);
	}

	/**
	 * Reserves one second-factor attempt before a code is validated.
	 *
	 * Called for every code submission, correct or not: the attempt is taken
	 * before the provider checks the code, so a burst of guesses can't run
	 * ahead of the counter. The counter row is created on first use (carrying
	 * over a window recorded by an earlier version in user meta), then a single
	 * UPDATE takes the next slot:
	 *
	 * - window expired: a new fifteen-minute window starts at attempt 1;
	 * - fifth attempt: allowed, and the user is locked for fifteen minutes;
	 * - otherwise: the count goes up by one.
	 *
	 * The unique option_name index serializes competing inserts and the row
	 * lock serializes the updates, so parallel requests across PHP workers
	 * never take more than five slots. Database errors fail closed.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return bool Whether this request may validate its code.
	 *
	 * @since 4.2.0
	 */
	public static function reserve_second_factor_attempt( \WP_User $user ): bool {
		global $wpdb;
		if ( self::second_factor_locked( $user ) ) {
			return false;
		}
		$table = self::second_factor_options_table();
		$key   = self::second_factor_option_key( $user );
		$now   = \time();
		$old   = \get_user_meta( $user->ID, WP_2FA_PREFIX . 'second_factor_limit', true );
		if ( \is_array( $old ) && (int) ( $old['window_start'] ?? 0 ) + 15 * MINUTE_IN_SECONDS > $now ) {
			$expires = max( (int) ( $old['locked_until'] ?? 0 ), (int) $old['window_start'] + 15 * MINUTE_IN_SECONDS );
			$count   = min( 5, max( 0, (int) ( $old['count'] ?? 0 ) ) );
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $expires . ':' . $count ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress table name.
		}

		$expires = $now + 15 * MINUTE_IN_SECONDS;
		$seeded  = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $expires . ':0' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress table name.
		if ( false === $seeded ) {
			return false;
		}

		$next_value = $wpdb->prepare(
			"CASE WHEN CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d THEN CONCAT(%d, ':1')
			WHEN CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) = 4 THEN CONCAT(%d, ':5')
			ELSE CONCAT(SUBSTRING_INDEX(option_value, ':', 1), ':', CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) + 1) END",
			$now,
			$expires,
			$expires
		);

		$reservation_id = null;
		if ( ! empty( $wpdb->hyper_callbacks['statement_after_query'] ) ) {
			// HyperDB runs teardown SQL before reading the affected-row count.
			// Mark this write with a fresh, nonzero ID only if the UPDATE matches.
			// A decimal string keeps the full ID even on 32-bit PHP.
			$reservation_id = \random_int( 100000000, 999999999 ) . \random_int( 100000000, 999999999 );
			$next_value     = $wpdb->prepare( "IF(LAST_INSERT_ID(CAST(%s AS UNSIGNED)), $next_value, option_value)", $reservation_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared SQL expression above.
		}

		// The row lock serializes competing submissions. A match always takes a slot.
		$written = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"UPDATE $table SET option_value = $next_value WHERE option_name = %s AND (CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d OR CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) < 5)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress table name and prepared SQL expression.
				$key,
				$now
			)
		);
		if ( false === $written ) {
			// Fail closed, but leave a trace: a broken counter refuses every code.
			Debugging::log( 'Could not reserve a second-factor attempt for user ' . $user->ID . ': ' . $wpdb->last_error );
			return false;
		}

		if ( null !== $reservation_id ) {
			// HyperDB routes reads of a table written in this request to its writer.
			// A table-less SELECT could instead read an unrelated replica session.
			$written_id = $wpdb->get_var( $wpdb->prepare( "SELECT LAST_INSERT_ID() FROM $table WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress table name.
			return $reservation_id === (string) $written_id;
		}

		return 1 === (int) $written;
	}

	/**
	 * Counts one second-factor attempt against the user.
	 *
	 * Kept for extensions and integrations that called it after a failed code.
	 * Attempts are now reserved before validation, by
	 * {@see self::reserve_second_factor_attempt()}, so this only takes one more
	 * slot; whether a slot was left is not reported.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return void
	 *
	 * @since 4.2.0
	 *
	 * @deprecated 4.2.0 Use reserve_second_factor_attempt() before validating a code.
	 */
	public static function record_second_factor_failure( \WP_User $user ): void {
		self::reserve_second_factor_attempt( $user );
	}

	/**
	 * Reads the user's second-factor attempt counter straight from the database.
	 *
	 * Uncached and network-wide, so every login path and every site of a
	 * network sees the same count.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return array{expires: int, count: int}|null The window's expiry (Unix
	 *                                              time) and attempts in it;
	 *                                              null when there is no
	 *                                              counter or it is malformed.
	 *
	 * @since 4.2.0
	 */
	private static function second_factor_attempt_state( \WP_User $user ): ?array {
		global $wpdb;
		$table = self::second_factor_options_table();
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $table WHERE option_name = %s", self::second_factor_option_key( $user ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress table name.
		if ( ! \is_string( $value ) || ! \preg_match( '/^[0-9]+:[0-9]+$/', $value ) ) {
			return null;
		}
		list( $expires, $count ) = \explode( ':', $value, 2 );
		return array(
			'expires' => (int) $expires,
			'count'   => (int) $count,
		);
	}

	/**
	 * The options table holding the attempt counters.
	 *
	 * On multisite this is always the main site's, so a user's attempts are
	 * counted once for the whole network rather than per site.
	 *
	 * @return string Table name, with its prefix.
	 *
	 * @since 4.2.0
	 */
	private static function second_factor_options_table(): string {
		global $wpdb;
		return \is_multisite() ? $wpdb->get_blog_prefix( \get_main_site_id() ) . 'options' : $wpdb->options;
	}

	/**
	 * The option name of the user's attempt counter.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return string `wp_2fa_second_factor_attempts_{user_id}`.
	 *
	 * @since 4.2.0
	 */
	private static function second_factor_option_key( \WP_User $user ): string {
		return WP_2FA_PREFIX . 'second_factor_attempts_' . $user->ID;
	}

	/**
	 * Clears the user's second-factor attempts and any lock.
	 *
	 * For when the attempts no longer count against the user: after the full
	 * second factor succeeds, when an administrator unlocks the account, and
	 * when the user's 2FA is removed. Also removes the counter recorded by
	 * earlier versions in user meta.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return void
	 *
	 * @since 4.2.0
	 */
	public static function clear_second_factor_failures( \WP_User $user ): void {
		\delete_user_meta( $user->ID, WP_2FA_PREFIX . 'second_factor_limit' );
		global $wpdb;
		$table = self::second_factor_options_table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE option_name = %s", self::second_factor_option_key( $user ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress table name.
	}

	/**
	 * Adds one failed attempt to the user's per-method login counter.
	 *
	 * Stored in the user meta named by the using class's
	 * `$logging_attempts_meta_key`.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return void
	 *
	 * @since 2.4.1
	 */
	public static function increase_login_attempts( \WP_User $user ) {
		$attempts = self::get_login_attempts( $user );
		if ( '' === $attempts ) {
			$attempts = 0;
		}
		User_Helper::set_meta( self::$logging_attempts_meta_key, ++$attempts, $user );
	}

	/**
	 * Returns the number of unsuccessful attempts for the user.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return integer Failed attempts on the per-method counter; 0 when none.
	 *
	 * @since 2.4.1
	 */
	public static function get_login_attempts( \WP_User $user ): int {
		return (int) User_Helper::get_meta( self::$logging_attempts_meta_key, $user );
	}

	/**
	 * Clears the user's per-method login counter.
	 *
	 * @param \WP_User $user - the WP User.
	 *
	 * @return void
	 *
	 * @since 2.4.1
	 */
	public static function clear_login_attempts( \WP_User $user ) {
		User_Helper::remove_meta( self::$logging_attempts_meta_key, $user );
	}

	/**
	 * Returns the number of allowed login attempts.
	 *
	 * @return integer How many failures the per-method counter allows.
	 *
	 * @since 2.4.1
	 */
	public static function get_allowed_login_attempts(): int {
		return self::$number_of_allowed_attempts;
	}

	/**
	 * Sets the number of allowed login attempts.
	 *
	 * @param integer $number - The number of the allowed attempts; negative
	 *                          values are made positive.
	 *
	 * @return integer The number now in effect.
	 *
	 * @since 2.4.1
	 */
	public static function set_number_of_login_attempts( int $number ): int {
		self::$number_of_allowed_attempts = absint( $number );

		return self::$number_of_allowed_attempts;
	}

	/**
	 * Returns the name of the user meta holding the per-method login attempts.
	 *
	 * @return string The sanitized meta key.
	 *
	 * @since 2.4.1
	 */
	public static function get_meta_key(): string {
		return sanitize_key( self::$logging_attempts_meta_key );
	}

	/**
	 * Sets the name of the user meta holding the per-method login attempts.
	 *
	 * @param string $logging_attempts_meta_key - The name of the meta.
	 *
	 * @return string The sanitized key now in effect.
	 *
	 * @since 2.4.1
	 */
	public static function set_meta_key( string $logging_attempts_meta_key ): string {
		self::$logging_attempts_meta_key = sanitize_key( $logging_attempts_meta_key );

		return self::$logging_attempts_meta_key;
	}

	/**
	 * Whether the user has per-method login attempts left.
	 *
	 * Callers record a failure first and then ask, so with three allowed the
	 * third failure is the last one.
	 *
	 * @param \WP_User $user - The user we have to check for.
	 *
	 * @return boolean True while attempts remain; false once the limit is reached.
	 *
	 * @since 2.4.1
	 */
	public static function check_number_of_attempts( \WP_User $user ): bool {
		// Callers increment on a failure and then ask, so with three allowed the
		// third failure has to be the last one. This compared with <, which let
		// a fourth through.
		if ( self::get_login_attempts( $user ) >= self::get_allowed_login_attempts() ) {
			return false;
		}

		return true;
	}
}
