<?php
/**
 * Who can use WordPress application passwords.
 *
 * @package    wp2fa
 * @subpackage authenticator
 * @copyright  2026 Melapress
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 * @link       https://wordpress.org/plugins/wp-2fa/
 */

declare(strict_types=1);

namespace WP2FA\Authenticator;

use WP2FA\WP2FA;
use WP2FA\Admin\Helpers\User_Helper;
use WP2FA\Methods\Passkeys;
use WP2FA\Passkeys\Source_Repository;
use WP2FA\Licensing\Licensing_Factory;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP2FA\Authenticator\Application_Passwords' ) ) {

	/**
	 * Applies the "Allow application passwords" setting.
	 *
	 * An application password signs an app in without a 2FA code. By default,
	 * all users can use application passwords on new and upgraded sites.
	 * Premium administrators can choose who can use them.
	 *
	 * Blocking goes through wp_is_application_passwords_available_for_user, so
	 * WordPress itself both refuses the password, on every path that checks one
	 * (REST API, XML-RPC and direct wp_authenticate_application_password() calls),
	 * and hides the Application Passwords section of the user's profile.
	 * Existing passwords are kept, and work again if the setting allows them.
	 *
	 * @since 4.4.0
	 */
	class Application_Passwords {

		/**
		 * The general setting.
		 *
		 * @since 4.4.0
		 */
		public const SETTING = 'application_passwords';

		/**
		 * Obsolete 4.4 pre-release option kept for upgrade and import cleanup.
		 *
		 * @since 4.4.0
		 */
		public const LEGACY_RESTRICTION_OPTION = WP_2FA_PREFIX . 'application_passwords_legacy_restriction';

		/**
		 * Any user can create and use application passwords (the WordPress default).
		 *
		 * @since 4.4.0
		 */
		public const ALLOW_ALL = 'allow-all';

		/**
		 * Users who have 2FA set up cannot use them (the 4.3.0 behaviour).
		 *
		 * @since 4.4.0
		 */
		public const BLOCK_WITH_2FA = 'block-with-2fa';

		/**
		 * Only users who have 2FA set up can use them.
		 *
		 * @since 4.4.0
		 */
		public const BLOCK_WITHOUT_2FA = 'block-without-2fa';

		/**
		 * Nobody can use them.
		 *
		 * @since 4.4.0
		 */
		public const BLOCK_ALL = 'block-all';

		/**
		 * The account ID and verified application password hash for each active authenticate call.
		 *
		 * @var array<int,array{user_id:int,hash:string}>
		 *
		 * @since 4.4.0
		 */
		private static $authenticated_credentials = array();

		/**
		 * Hooks the policy in.
		 *
		 * @return void
		 *
		 * @since 4.4.0
		 */
		public static function init(): void {
			\add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'filter_available_for_user' ), 10, 2 );
			\add_action( 'wp_authenticate_application_password_errors', array( __CLASS__, 'check_application_password' ), 10, 2 );
			\add_filter( 'authenticate', array( __CLASS__, 'reset_authentication_attempt' ), PHP_INT_MIN );
			\add_action( 'application_password_did_authenticate', array( __CLASS__, 'remember_authenticated_user' ), 10, 2 );
			\add_action( 'load-authorize-application.php', array( __CLASS__, 'check_application_authorization' ) );
		}

		/**
		 * Whether this site can choose who uses application passwords.
		 *
		 * An active licence is required to edit the policy in the paid edition.
		 *
		 * @return bool
		 *
		 * @since 4.4.0
		 */
		public static function is_configurable(): bool {
			$configurable = false;

			return $configurable;
		}

		/**
		 * The options, in the order they are offered.
		 *
		 * @return array<string, array{label: string, description: string}>
		 *
		 * @since 4.4.0
		 */
		public static function get_options(): array {
			return array(
				self::ALLOW_ALL         => array(
					'label'       => \__( 'Allow for all users', 'wp-2fa' ),
					'description' => \__( 'Any user can create and use application passwords. This is the WordPress default.', 'wp-2fa' ),
				),
				self::BLOCK_WITH_2FA    => array(
					'label'       => \__( 'Block for users who have 2FA set up', 'wp-2fa' ),
					'description' => \__( 'Users who have 2FA set up cannot sign in with application passwords, so the second factor cannot be bypassed. Users without 2FA are not affected.', 'wp-2fa' ),
				),
				self::BLOCK_WITHOUT_2FA => array(
					'label'       => \__( "Block for users who don't have 2FA set up", 'wp-2fa' ),
					'description' => \__( 'Only users who have 2FA set up can use application passwords. Use this to require 2FA before a user can connect apps.', 'wp-2fa' ),
				),
				self::BLOCK_ALL         => array(
					'label'       => \__( 'Block for all users', 'wp-2fa' ),
					'description' => \__( 'Application passwords are turned off for every user on this website.', 'wp-2fa' ),
				),
			);
		}

		/**
		 * The explicit Premium policy, including one retained after a license lapse.
		 *
		 * @return string|null
		 * @since 4.4.0
		 */
		public static function get_stored_policy(): ?string {
			$policy = null;
			return $policy;
		}

		/**
		 * Resolve the saved Premium policy or the WordPress default.
		 *
		 * @return string
		 * @since 4.4.0
		 */
		public static function get_policy(): string {
			return self::get_stored_policy() ?? self::ALLOW_ALL;
		}

		/**
		 * Whether the user has a primary 2FA method or an active passkey or security key.
		 *
		 * A user still in a grace period who has not set 2FA up has not.
		 *
		 * @param \WP_User $user The user.
		 *
		 * @return bool
		 *
		 * @since 4.4.0
		 */
		public static function user_has_2fa( \WP_User $user ): bool {
			User_Helper::set_user( $user );
			$method = User_Helper::get_enabled_method_for_user();
			// A legacy passkey method still needs an active credential.
			if ( ! empty( $method ) && Passkeys::METHOD_NAME !== $method ) {
				return true;
			}

			return \class_exists( Source_Repository::class ) && Source_Repository::has_active_credential( $user );
		}

		/**
		 * Whether the user can create and use application passwords.
		 *
		 * @param \WP_User $user The user.
		 *
		 * @return bool
		 *
		 * @since 4.4.0
		 */
		public static function is_allowed( \WP_User $user ): bool {
			switch ( self::get_policy() ) {
				case self::BLOCK_ALL:
					return false;
				case self::BLOCK_WITH_2FA:
					return ! self::user_has_2fa( $user );
				case self::BLOCK_WITHOUT_2FA:
					return self::user_has_2fa( $user );
				default:
					return true;
			}
		}

		/**
		 * Hides application passwords from a user the setting blocks.
		 *
		 * WordPress then refuses that user's application passwords, keeps the
		 * profile from showing the section, and refuses to create new ones.
		 *
		 *
		 * @param bool           $available Whether WordPress would make them available.
		 * @param \WP_User|mixed $user      The user.
		 *
		 * @return bool
		 *
		 * @since 4.4.0
		 */
		public static function filter_available_for_user( $available, $user ) {
			if ( ! $available || ! ( $user instanceof \WP_User ) || ! $user->exists() ) {
				return $available;
			}

			return self::is_allowed( $user );
		}

		/**
		 * Check policy before the authorization screen handles its no-JavaScript form.
		 *
		 * @return void
		 * @since 4.4.0
		 */
		public static function check_application_authorization(): void {
			$user = \wp_get_current_user();
			if ( $user->exists() && ! self::is_allowed( $user ) ) {
				\wp_die( \esc_html__( 'Application passwords are blocked for this account by WP 2FA.', 'wp-2fa' ), '', array( 'response' => 403 ) );
			}
		}

		/**
		 * Refreshes the matched account's policy and enforces it.
		 *
		 * WordPress fires this once a password has matched, on every path:
		 * REST API, XML-RPC and direct wp_authenticate_application_password()
		 * calls. An account WP 2FA has locked stays locked.
		 *
		 * @param \WP_Error $errors Authentication errors, added to by reference.
		 * @param \WP_User  $user   The user whose password matched.
		 *
		 * @return void
		 *
		 * @since 4.4.0
		 */
		public static function check_application_password( $errors, $user ): void {
			if ( ! ( $errors instanceof \WP_Error ) || $errors->has_errors() || ! ( $user instanceof \WP_User ) ) {
				return;
			}

			User_Helper::refresh_request_user_policy( $user );
			$checked = Login::run_authentication_check( $user, '' );
			if ( \is_wp_error( $checked ) ) {
				$errors->merge_from( $checked );

				return;
			}

			if ( ! self::is_allowed( $user ) ) {
				$errors->add(
					'wp2fa_application_password_blocked',
					\esc_html__( 'Application passwords are blocked for this account by WP 2FA. Please contact the site administrator.', 'wp-2fa' ),
					array( 'status' => 401 )
				);
			}
		}

		/**
		 * Clears any credential left by an earlier authenticate call at this hook depth.
		 *
		 * @param \WP_User|\WP_Error|null $user Authentication result so far.
		 *
		 * @return \WP_User|\WP_Error|null
		 *
		 * @since 4.4.0
		 */
		public static function reset_authentication_attempt( $user ) {
			global $wp_current_filter;

			unset( self::$authenticated_credentials[ \count( $wp_current_filter ) ] );

			return $user;
		}

		/**
		 * Records the credential WordPress verified inside the current authenticate call.
		 *
		 * @param \WP_User $user The authenticated account.
		 * @param array    $item The application password record.
		 *
		 * @return void
		 * @since 4.4.0
		 * @since 4.4.0 Accepts the application password record and tracks the credential by hook depth.
		 */
		public static function remember_authenticated_user( $user, $item = array() ): void {
			global $wp_current_filter;

			$depth = \count( $wp_current_filter ) - 1;
			if ( $user instanceof \WP_User && 'authenticate' === ( $wp_current_filter[ $depth - 1 ] ?? '' ) && ! empty( $item['password'] ) ) {
				self::$authenticated_credentials[ $depth ] = array(
					'user_id' => (int) $user->ID,
					'hash'    => $item['password'],
				);
			}
		}

		/**
		 * Whether WordPress verified this account and credential as an application password.
		 *
		 * A later authentication filter may return a fresh WP_User for the same account.
		 *
		 * @param \WP_User $user     Authentication result.
		 * @param string   $password Credential supplied to authenticate.
		 *
		 * @return bool
		 *
		 * @since 4.4.0
		 * @since 4.4.0 Accepts the supplied credential and matches users by account ID.
		 */
		public static function signed_in_with_application_password( \WP_User $user, string $password = '' ): bool {
			global $wp_current_filter;

			$depth      = \count( $wp_current_filter );
			$credential = self::$authenticated_credentials[ $depth ] ?? null;
			unset( self::$authenticated_credentials[ $depth ] );

			if ( null === $credential || $credential['user_id'] !== (int) $user->ID ) {
				return false;
			}

			// Match WordPress' normalization of formatted application passwords.
			$password = \preg_replace( '/[^a-z\d]/i', '', $password );
			if ( \method_exists( \WP_Application_Passwords::class, 'check_password' ) ) {
				return \WP_Application_Passwords::check_password( $password, $credential['hash'] );
			}

			return \wp_check_password( $password, $credential['hash'], $user->ID );
		}
	}
}
