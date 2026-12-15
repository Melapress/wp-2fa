<?php
/**
 * Responsible for the User's operations.
 *
 * @package    wp2fa
 * @subpackage helpers
 *
 * @since      2.2.0
 *
 * @copyright  2026 Melapress
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 *
 * @see       https://wordpress.org/plugins/wp-2fa/
 */

declare(strict_types=1);

namespace WP2FA\Admin\Helpers;

defined( 'ABSPATH' ) || exit; // Exit if accessed directly.

use WP2FA\WP2FA;
use WP2FA\Utils\Debugging;
use WP2FA\Utils\User_Utils;
use WP2FA\Extensions_Loader;
use WP2FA\Admin\Settings_Page;
use WP2FA\Utils\Settings_Utils;
use WP2FA\Freemius\User_Licensing;
use WP2FA\Admin\Controllers\Methods;
use WP2FA\Admin\Controllers\Settings;
use WP2FA\Licensing\Licensing_Factory;
use WP2FA\Authenticator\Authentication;
use WP2FA\Abilities\Ability_Store;
use WP2FA\Authenticator\Login;
use WP2FA\Admin\Helpers\Email_Templates;
use WP2FA\Extensions\Zero_Setup_Email\Zero_Setup_Email;

/*
 * User's settings class
 */
if ( ! class_exists( '\WP2FA\Admin\Helpers\User_Helper' ) ) {
	/**
	 * All the user related settings must go trough this class.
	 *
	 * @since 2.2.0
	 */
	class User_Helper {
		/**
		 * Enabled 2fa method for user meta name.
		 *
		 * @since 4.3.0
		 */
		public const ENABLED_METHODS_META_KEY = WP_2FA_PREFIX . 'enabled_methods';
		/**
		 * Email token for user meta name.
		 *
		 * @since 4.3.0
		 */
		public const TOKEN_META_KEY = WP_2FA_PREFIX . 'email_token';
		/**
		 * Global settings hash for user meta name
		 * That is used to check if user needs to be re-checked / re-configured, if the settings of the plugin are changed, probably the user settings also need to be changed - that meta holds the key to check against.
		 *
		 * @since 4.3.0
		 */
		public const USER_SETTINGS_HASH = WP_2FA_PREFIX . 'global_settings_hash';
		/**
		 * The meta name for the user 2FA status in the plugin.
		 *
		 * @since 4.3.0
		 */
		public const USER_2FA_STATUS = WP_2FA_PREFIX . '2fa_status';
		/**
		 * The user grace period expired meta key.
		 *
		 * @since 4.3.0
		 */
		public const USER_GRACE_KEY = WP_2FA_PREFIX . 'user_grace_period_expired';
		/**
		 * The user grace period expiry date meta key.
		 *
		 * @since 4.3.0
		 */
		public const USER_GRACE_EXPIRY_KEY = WP_2FA_PREFIX . 'grace_period_expiry';
		/**
		 * The grace settings the user's current deadline was worked out from.
		 *
		 * @since 4.3.0
		 */
		public const USER_GRACE_BASIS_KEY = WP_2FA_PREFIX . 'grace_period_basis';
		/**
		 * Each role's grace basis as it stood when the per-user basis was introduced.
		 *
		 * @since 4.3.0
		 */
		public const LEGACY_GRACE_BASES = WP_2FA_PREFIX . 'legacy_grace_bases';
		/**
		 * The user locked status.
		 *
		 * @since 4.3.0
		 */
		public const USER_LOCKED_STATUS = WP_2FA_PREFIX . 'is_locked';
		/**
		 * The user enforcement status.
		 *
		 * @since 4.3.0
		 */
		public const USER_ENFORCED_INSTANTLY = WP_2FA_PREFIX . 'user_enforced_instantly';
		/**
		 * The user reconfigure 2fa status.
		 *
		 * @since 4.3.0
		 */
		public const USER_NEEDS_TO_RECONFIGURE_2FA = WP_2FA_PREFIX . 'user_needs_to_reconfigure_2fa';
		/**
		 * The user enforcement state.
		 *
		 * @since 4.3.0
		 */
		public const USER_ENFORCEMENT_STATE = WP_2FA_PREFIX . 'enforcement_state';
		/**
		 * The user nag dismissed flag.
		 *
		 * @since 4.3.0
		 */
		public const USER_NAG_DISMISSED = WP_2FA_PREFIX . 'update_nag_dismissed';
		/**
		 * The default status of the user which has no status set yet.
		 *
		 * @since 4.3.0
		 */
		public const USER_UNDETERMINED_STATUS = 'no_determined_yet';
		/**
		 * The last login date for the user.
		 *
		 * @since 4.3.0
		 */
		public const USER_LOGIN_DATE = 'login_date';
		/**
		 * The reset password for the user is valid.
		 *
		 * @since 4.3.0
		 */
		public const USER_RESET_PASSWORD_VALID = 'reset_password_valid';
		/**
		 * The nominated global email address for the user.
		 *
		 * @since 4.3.0
		 */
		public const USER_NOMINATED_EMAIL = WP_2FA_PREFIX . 'nominated_email_address';
		/**
		 * The backup email address for the user - for backup methods when app is in use.
		 *
		 * @since 4.3.0
		 */
		public const USER_BACKUP_EMAIL = WP_2FA_PREFIX . 'backup_email_address';
		/**
		 * The default user statuses.
		 *
		 * @since 3.0.0 - New status is added - undermined, for cases when there is no role for give user set.
		 */
		public const USER_STATE_STATUSES = array(
			'optional'     => 'optional',
			'excluded'     => 'excluded',
			'enforced'     => 'enforced',
			'undetermined' => 'undetermined',
		);

		/**
		 * The class user variable.
		 *
		 * @var \WP_User
		 *
		 * @since 2.2.0
		 */
		private static $user = null;

		/**
		 * All global excluded roles
		 *
		 * @var array
		 *
		 * @since 2.5.0
		 */
		private static $excluded_roles = null;

		/**
		 * All global excluded sites
		 *
		 * @var array
		 *
		 * @since 2.5.0
		 */
		private static $excluded_sites = null;

		/**
		 * All global excluded users
		 *
		 * @var array
		 *
		 * @since 2.5.0
		 */
		private static $excluded_users = null;

		/**
		 * All global included sites
		 *
		 * @var array
		 *
		 * @since 2.5.0
		 */
		private static $included_sites = null;

		/**
		 * All global enforced users
		 *
		 * @var array
		 *
		 * @since 2.5.0
		 */
		private static $enforced_users = null;

		/**
		 * All global enforced roles
		 *
		 * @var array
		 *
		 * @since 2.5.0
		 */
		private static $enforced_roles = null;

		/**
		 * Marks the status of the updating process
		 *
		 * @var boolean
		 *
		 * @since 2.4.1
		 */
		private static $update_started = false;

		/**
		 * Users whose policy refresh has already run for this request.
		 *
		 * @var array<int,bool>
		 *
		 * @since 4.4.0
		 */
		private static $refreshed_policy_users = array();

		/**
		 * Whether the current user may remove, reset or unlock another user's 2FA.
		 *
		 * On a single site that is core's edit_user. On a network it cannot be:
		 * core denies edit_user to every site administrator without
		 * manage_network_users, which would take this away from site admins
		 * altogether. But 2FA state is held per user, network-wide, while
		 * manage_options is held per site, so a site administrator may only act
		 * on a user whose every site they administer. A member of this site who
		 * administers another one is out of reach: removing their 2FA would
		 * lower the security of a site this administrator has no say over.
		 *
		 * Network-level authority - manage_network_users - covers every user
		 * but a super admin, who only another super admin may act on.
		 *
		 * @param int $user_id The user whose 2FA is being acted on.
		 *
		 * @return bool
		 *
		 * @since 4.2.0
		 */
		public static function current_user_can_manage_2fa_for( int $user_id ): bool {
			if ( $user_id <= 0 || ! \get_userdata( $user_id ) ) {
				return false;
			}

			if ( ! \is_multisite() ) {
				return \current_user_can( 'edit_user', $user_id );
			}

			if ( \is_super_admin() ) {
				return true;
			}

			if ( \is_super_admin( $user_id ) ) {
				return false;
			}

			if ( \current_user_can( 'manage_network_users' ) ) {
				return true;
			}

			if ( ! \is_user_member_of_blog( $user_id, \get_current_blog_id() ) ) {
				return false;
			}

			// Archived, spammed and deleted sites count too: they can come back.
			foreach ( \array_keys( (array) \get_blogs_of_user( $user_id, true ) ) as $site_id ) {
				$can = \function_exists( 'current_user_can_for_site' )
					? \current_user_can_for_site( (int) $site_id, 'manage_options' )
					: \current_user_can_for_blog( (int) $site_id, 'manage_options' );
				if ( ! $can ) {
					return false;
				}
			}

			return \current_user_can( 'manage_options' );
		}

		/**
		 * Returns the enable 2fa backup methods for the given user
		 *
		 * @param int|\WP_User|null $user - The user which has to be checked.
		 *
		 * @return mixed
		 *
		 * @since 2.6.0
		 */
		public static function get_enabled_backup_methods_for_user( $user = null ) {
			self::set_proper_user( $user );

			/*
			 * Checks the enabled methods for the user.
			 *
			 * @param mixed - Value of the method.
			 * @param array - Array of enabled methods for the user.
			 * @param \WP_User - The user which must be checked.
			 *
			 * @since 2.6.0
			 */
			return apply_filters( WP_2FA_PREFIX . 'user_enabled_backup_methods', array(), $user );
		}

		/**
		 * Returns the enabled 2FA method for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function get_enabled_method_for_user( $user = null ) {
			self::set_proper_user( $user );

			/*
			 * Checks the enabled methods for the user.
			 *
			 * @param mixed - Value of the method.
			 * @param string|null $user - Currently enabled method.
			 * @param \WP_User - The user which must be checked.
			 *
			 * @since 2.0.0
			 */
			return \apply_filters( WP_2FA_PREFIX . 'user_enabled_methods', self::get_meta( self::ENABLED_METHODS_META_KEY ), $user );
		}

		/**
		 * Sets the enabled 2FA method for the user.
		 *
		 * @param string            $method - The name of the method to set.
		 * @param int|\WP_User|null $user   - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function set_enabled_method_for_user( string $method, $user = null ) {
			self::set_proper_user( $user );

			// Sanitize the method to ensure it's a valid string.
			$method          = \sanitize_text_field( $method );
			$previous_method = self::get_enabled_method_for_user( self::get_user() );

			/*
			 * Fires before the user method is set.
			 *
			 * @param string - Current user method.
			 * @param \WP_User $user - The user for which the method has been set.
			 *
			 * @since 2.6.0
			 */
			\do_action( WP_2FA_PREFIX . 'before_method_been_set', self::get_enabled_method_for_user( self::get_user() ), self::get_user() );

			$set_method = self::set_meta( self::ENABLED_METHODS_META_KEY, $method );
			if ( false !== $set_method && ! empty( $previous_method ) && $previous_method !== $method ) {
				// A login started with the replaced factor must start again.
				Login::delete_login_nonce( self::$user->ID );
			}

			/*
			 * Fires when the user method is set.
			 *
			 * @param string - The method set for the user.
			 * @param \WP_User $user - The user for which the method has been set.
			 *
			 * @since 2.2.2
			 */
			\do_action( WP_2FA_PREFIX . 'method_has_been_set', $method, self::get_user() );

			return $set_method;
		}

		/**
		 * Removes the 2FA method for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function remove_enabled_method_for_user( $user = null ) {
			self::set_proper_user( $user );

			/*
			 * Fires before the user method is removed.
			 *
			 * @param string - Current user method.
			 * @param \WP_User $user - The user for which the method has been set.
			 *
			 * @since 2.6.0
			 */
			\do_action( WP_2FA_PREFIX . 'before_method_is_removed', self::get_enabled_method_for_user( self::get_user() ), self::get_user() );

			self::remove_meta( self::ENABLED_METHODS_META_KEY, self::$user );
			Login::delete_login_nonce( self::$user->ID );

			/*
			 * Fires after the user method is removed.
			 *
			 * @param \WP_User $user - The user for which the method has been set.
			 *
			 * @since 2.6.0
			 */
			\do_action( WP_2FA_PREFIX . 'after_method_is_removed', self::get_user() );

			if ( class_exists( '\WP2FA\Freemius\User_Licensing' ) ) {
				if ( Extensions_Loader::use_proxytron() ) {
					$user_blog_id = 1;
					if ( WP_Helper::is_multisite() ) {
						$user_blog = \get_active_blog_for_user( self::$user->ID );
						if ( ! $user_blog ) {
							// A network user without a site has no site licence to update.
							return;
						}
						$user_blog_id = $user_blog->blog_id;
					}
					$current_blog = \get_current_blog_id();
					if ( $current_blog !== $user_blog_id ) {
						$switched = WP_Helper::is_multisite() && $current_blog !== (int) $user_blog_id;
						if ( $switched ) {
							\switch_to_blog( $user_blog_id );
						}
						try {
							User_Licensing::method_has_been_set();
						} finally {
							if ( $switched ) {
								\restore_current_blog();
							}
						}
					}
				}
			}
		}

		/**
		 * Returns the email token for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function get_email_token_for_user( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::TOKEN_META_KEY );
		}

		/**
		 * Sets the email token for the user.
		 *
		 * @param string            $token - The token to set for the user.
		 * @param int|\WP_User|null $user  - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function set_email_token_for_user( string $token, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::TOKEN_META_KEY, $token );
		}

		/**
		 * Removes the email token for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function remove_email_token_for_user( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::TOKEN_META_KEY, self::$user );
		}

		/**
		 * Returns the last login date for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.5.0
		 */
		public static function get_login_date_for_user( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::USER_LOGIN_DATE );
		}

		/**
		 * Sets  last login date for the user.
		 *
		 * @param bool              $valid - The reset password is valid user.
		 * @param int|\WP_User|null $user  - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.5.0
		 */
		public static function set_reset_password_valid_for_user( bool $valid, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::USER_RESET_PASSWORD_VALID, $valid );
		}

		/**
		 * Removes  last login date  for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.5.0
		 */
		public static function remove_reset_password_valid_for_user( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_RESET_PASSWORD_VALID, self::$user );
		}

		/**
		 * Returns the last login date for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.5.0
		 */
		public static function get_reset_password_valid_for_user( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::USER_RESET_PASSWORD_VALID );
		}

		/**
		 * Sets last login date for the user.
		 *
		 * @param int               $login_date - The login date to set for the user.
		 * @param int|\WP_User|null $user  - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.5.0
		 */
		public static function set_login_date_for_user( int $login_date, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::USER_LOGIN_DATE, $login_date );
		}

		/**
		 * Removes  last login date  for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.5.0
		 */
		public static function remove_login_date_for_user( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_LOGIN_DATE, self::$user );
		}

		/**
		 * Returns the global settings hash for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function get_global_settings_hash_for_user( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::USER_SETTINGS_HASH );
		}

		/**
		 * Sets the global settings hash for the user.
		 *
		 * @param string            $hash - The global settings hash to set for the user.
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function set_global_settings_hash_for_user( string $hash, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::USER_SETTINGS_HASH, $hash );
		}

		/**
		 * Removes the global settings hash for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function remove_global_settings_hash_for_user( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_SETTINGS_HASH, self::$user );
		}

		/**
		 * Returns the current 2FA status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function get_2fa_status( $user = null ) {
			self::set_proper_user( $user );

			$status = (string) self::get_meta( self::USER_2FA_STATUS );

			if ( '' === trim( $status ) ) {
				$status = self::USER_UNDETERMINED_STATUS;
				self::set_2fa_status( self::USER_UNDETERMINED_STATUS );
			}

			return $status;
		}

		/**
		 * Sets the 2FA status for the user.
		 *
		 * @param string            $status - The name of the status to set.
		 * @param int|\WP_User|null $user   - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function set_2fa_status( string $status, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::USER_2FA_STATUS, $status );
		}

		/**
		 * Removes the 2FA status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function remove_2fa_status( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_2FA_STATUS, self::$user );
		}

		/**
		 * Returns the current nag status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.3
		 */
		public static function get_nag_status( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::USER_NAG_DISMISSED );
		}

		/**
		 * Sets the nag status for the user.
		 *
		 * @param bool              $status - The name of the status to set.
		 * @param int|\WP_User|null $user   - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.3
		 */
		public static function set_nag_status( bool $status, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::USER_NAG_DISMISSED, $status );
		}

		/**
		 * Removes the nag status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.3
		 */
		public static function remove_nag_status( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_NAG_DISMISSED, self::$user );
		}

		/**
		 * Returns the current 2FA status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function get_user_expiry_date( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::USER_GRACE_EXPIRY_KEY );
		}

		/**
		 * Sets the 2FA status for the user.
		 *
		 * @param string            $date - The period to set.
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function set_user_expiry_date( string $date, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::USER_GRACE_EXPIRY_KEY, $date );
		}

		/**
		 * Removes the 2FA status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function remove_user_expiry_date( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_GRACE_EXPIRY_KEY, self::$user );
		}

		/**
		 * Returns the current 2FA enforcement status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function get_user_enforced_instantly( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::USER_ENFORCED_INSTANTLY );
		}

		/**
		 * Sets the 2FA enforcement status for the user.
		 *
		 * @param bool              $status - The status for user enforcement.
		 * @param int|\WP_User|null $user   - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function set_user_enforced_instantly( bool $status, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::USER_ENFORCED_INSTANTLY, $status );
		}

		/**
		 * Removes the 2FA enforcement status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function remove_user_enforced_instantly( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_ENFORCED_INSTANTLY, self::$user );
		}

		/**
		 * Returns the current 2FA needs to reconfigure status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function get_user_needs_to_reconfigure_2fa( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::USER_NEEDS_TO_RECONFIGURE_2FA );
		}

		/**
		 * Sets the 2FA needs to reconfigure status for the user.
		 *
		 * @param bool              $status - The status for user enforcement.
		 * @param int|\WP_User|null $user   - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function set_user_needs_to_reconfigure_2fa( bool $status, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::USER_NEEDS_TO_RECONFIGURE_2FA, $status );
		}

		/**
		 * Removes the 2FA needs to reconfigure status for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function remove_user_needs_to_reconfigure_2fa( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_NEEDS_TO_RECONFIGURE_2FA, self::$user );
		}

		/**
		 * Every meta call for the user must go through this method, so we can unify the code.
		 *
		 * @param string            $meta - The meta name that we should check.
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 * @param mixed             $default_value - The default value to be returned if meta is not presented.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function get_meta( string $meta, $user = null, $default_value = true ) {
			self::set_proper_user( $user );

			return \get_user_meta( self::$user->ID, $meta, $default_value );
		}

		/**
		 * Every meta storing call for the user must go through this method.
		 *
		 * @param string            $meta  - The meta name that we should check.
		 * @param mixed             $value - The value which should be stored.
		 * @param int|\WP_User|null $user  - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function set_meta( string $meta, $value, $user = null ) {
			self::set_proper_user( $user );

			return \update_user_meta( self::$user->ID, $meta, $value );
		}

		/**
		 * Removes meta for the given user.
		 *
		 * @param string            $meta - The name of the meta.
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function remove_meta( string $meta, $user = null ) {
			self::set_proper_user( $user );

			return \delete_user_meta( self::$user->ID, $meta );
		}

		/**
		 * Returns a requested user, or the currently set user when omitted.
		 *
		 * Explicit lookups do not change the legacy ambient user. Login API
		 * validators pass a user ID here and must validate that user's factor,
		 * regardless of which profile another hook last selected.
		 *
		 * @param int|\WP_User|string|null $user Requested user or null.
		 * @return \WP_User|false
		 *
		 * @since 2.2.0
		 */
		public static function get_user( $user = null ) {
			if ( $user instanceof \WP_User ) {
				return $user;
			}
			if ( ( is_int( $user ) || ( is_string( $user ) && ctype_digit( $user ) ) ) && (int) $user > 0 ) {
				return \get_userdata( (int) $user );
			}
			if ( is_string( $user ) && '' !== trim( $user ) ) {
				return \get_user_by( 'login', $user );
			}
			if ( null === self::$user ) {
				self::set_user();
			}

			return self::$user;
		}

		/**
		 * Returns WP User object.
		 *
		 * @param int|\WP_User|null $user - The WP user that must be used.
		 *
		 * @return \WP_User
		 *
		 * @since 2.2.0
		 */
		public static function get_user_object( $user = null ) {
			if ( null === $user && null !== self::$user ) {
				return self::$user;
			}

			self::set_user( $user );

			return self::$user;
		}

		/**
		 * Sets the user.
		 *
		 * @param int|\WP_User|null $user - The WP user that must be used.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function set_user( $user = null ) {
			if ( $user instanceof \WP_User ) {
				if ( isset( self::$user ) && $user->ID === self::$user->ID ) {
					return;
				}
				self::$user = $user;
			} elseif ( is_int( $user ) && $user > 0 ) {
				if ( isset( self::$user ) && $user === self::$user->ID ) {
					return;
				}
				if ( ! function_exists( 'get_user_by' ) ) {
					require_once ABSPATH . WPINC . '/pluggable.php';
				}
				self::$user = \get_user_by( 'id', $user );
				if ( ! self::$user ) {
					/*
					 * An ID that names nobody stays nobody. This fell back to the
					 * logged-in user, so a stale or deleted ID turned whatever came
					 * next - a 2FA removal, say - onto the person doing it. An empty
					 * user (ID 0) makes the meta calls that follow no-ops instead.
					 */
					self::$user = new \WP_User( 0 );
				}
			} elseif ( is_string( $user ) && ! empty( trim( $user ) ) ) {
				if ( isset( self::$user ) && $user === self::$user->user_login ) {
					return;
				}
				if ( ! function_exists( 'get_user_by' ) ) {
					require_once ABSPATH . WPINC . '/pluggable.php';
				}
				self::$user = \get_user_by( 'login', $user );
			} else {
				if ( ! function_exists( 'wp_get_current_user' ) ) {
					require_once ABSPATH . WPINC . '/pluggable.php';
				}
				self::$user = \wp_get_current_user();
			}
		}

		/**
		 * Returns the default role for the given user.
		 *
		 * @param int|\WP_User|null $user - The WP user.
		 *
		 * @since 2.2.0
		 */
		public static function get_user_role( $user = null ): string {
			self::set_proper_user( $user );

			if ( \is_bool( self::$user ) || 0 === self::$user->ID ) {
				return '';
			}

			if ( \is_multisite() ) {
				$blog_id = \get_current_blog_id();

				if ( ! \is_user_member_of_blog( self::$user->ID, $blog_id ) ) {
					$user_blog_id = \get_active_blog_for_user( self::$user->ID );

					if ( null !== $user_blog_id ) {
						self::$user = new \WP_User(
							// $user_id
							self::$user->ID,
							// $name | login, ignored if $user_id is set
							'',
							// $blog_id
							$user_blog_id->blog_id
						);
					}
				}
			}

			/*
			 * The settings API accepts one role, while WordPress users may have several.
			 * WordPress preserves role assignment order, so reset() made the selected policy
			 * depend on which role happened to be added first. Canonicalising the role slugs
			 * gives the same account the same policy regardless of assignment history.
			 * Exclusion checks deliberately remain separate and inspect every assigned role.
			 */
			$user_roles = array_values( (array) self::$user->roles );
			sort( $user_roles, SORT_STRING );
			$role = reset( $user_roles );

			/*
			 * The code looks like this for clearness only
			 */
			if ( \is_multisite() ) {
				/*
				 * On multi site we can have user which has no assigned role, but it is superadmin.
				 * If the check confirms that - assign the role of the administrator to the user in order not to break our code.
				 *
				 * Unfortunately we could never be sure what is the name of the administrator role (someone could change this default value),
				 * in order to continue working we will use the presumption that if given role has 'manage_options' capability, then it is
				 * most probably administrator - so we will assign that role to the user.
				 */
				if ( false === $role && is_super_admin( self::$user->ID ) ) {
					$role = self::get_multisite_administrator_role();
				}
			}

			return (string) $role;
		}

		/**
		 * Find the administrator role on the current site or network main site.
		 *
		 * @since 4.3.0
		 */
		private static function get_multisite_administrator_role(): string {
			$role = self::get_current_site_administrator_role();
			if ( '' !== $role || ! \is_multisite() ) {
				return $role;
			}

			$current_blog_id = \get_current_blog_id();
			$main_site_id    = \get_main_site_id();
			if ( $current_blog_id === $main_site_id ) {
				return '';
			}

			\switch_to_blog( $main_site_id );
			try {
				return self::get_current_site_administrator_role();
			} finally {
				\restore_current_blog();
			}
		}

		/**
		 * Find the role that grants site administration in the live role registry.
		 *
		 * @since 4.3.0
		 */
		private static function get_current_site_administrator_role(): string {
			foreach ( \wp_roles()->roles as $role_name => $role ) {
				if ( ! empty( $role['capabilities']['manage_options'] ) ) {
					return (string) $role_name;
				}
			}

			return '';
		}

		/**
		 * Returns the default blog_id for the given user.
		 *
		 * @param int|\WP_User|null $user - The WP user.
		 *
		 * @since 2.5.0
		 */
		public static function get_user_default_blog( $user = null ): int {
			self::set_proper_user( $user );

			if ( 0 === self::$user->ID ) {
				return 0;
			}

			if ( \is_multisite() ) {
				$blog_id = \get_current_blog_id();

				if ( ! is_user_member_of_blog( self::$user->ID, $blog_id ) ) {
					$blog_id = \get_active_blog_for_user( self::$user->ID );

					if ( $blog_id instanceof \WP_Site ) {
						return (int) $blog_id->blog_id;
					} else {
						return 1;
					}
				}
			} else {
				return 1;
			}

			return (int) $blog_id;
		}

		/**
		 * Checks if the user method is within the selected methods for the given role.
		 *
		 * @param int|\WP_User|null $user - The WP user.
		 *
		 * @since 2.2.0
		 */
		public static function is_user_method_in_role_enabled_methods( $user = null ): bool {
			self::set_proper_user( $user );

			$enabled_method = self::get_enabled_method_for_user( $user );
			if ( empty( $enabled_method ) ) {
				return false;
			}

			$is_method_available = Settings::is_provider_enabled_for_role( self::get_user_role( $user ), $enabled_method );

			return $is_method_available;
		}

		/**
		 * Whether a user meta key is one of core's per-site keys.
		 *
		 * Core stores each user's roles as {$table_prefix}capabilities and
		 * {$table_prefix}user_level, among others. On a site whose table prefix
		 * starts wp_2fa_ those keys carry this plugin's prefix too, and deleting
		 * "everything that starts wp_2fa_" would strip the user of their role on
		 * every 2FA removal. No key of this plugin ends the way these do.
		 *
		 * @param string $key The meta key.
		 *
		 * @return bool
		 *
		 * @since 4.2.0
		 */
		public static function is_core_per_site_meta_key( string $key ): bool {
			foreach ( array( 'capabilities', 'user_level', 'user-settings', 'user-settings-time', 'dashboard_quick_press_last_post_id', 'persisted_preferences' ) as $suffix ) {
				if ( substr( $key, -strlen( $suffix ) ) === $suffix ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Removes all the meta keys associated with the given user.
		 *
		 * @param int|\WP_User|null $user                         Account whose 2FA metadata is removed.
		 * @param bool              $preserve_second_factor_limit Whether to keep legacy second-factor attempt data.
		 * @param bool              $remove_passkeys              Whether to remove passkey metadata. Defaults to false.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 * @since 4.2.0 Added the $preserve_second_factor_limit parameter for automatic policy reconfiguration.
		 * @since 4.4.0 Added the $remove_passkeys parameter for full 2FA configuration resets.
		 */
		public static function remove_all_2fa_meta_for_user( $user = null, bool $preserve_second_factor_limit = false, bool $remove_passkeys = false ) {
			self::set_proper_user( $user );

			// Nobody to act on - an unknown user resolves to ID 0.
			if ( ! self::$user instanceof \WP_User || 0 === (int) self::$user->ID ) {
				return;
			}

			$user_meta_values = array_filter(
				\get_user_meta( self::$user->ID ),
				function ( $key ) {
					return 0 === strpos( (string) $key, WP_2FA_PREFIX ) && ! self::is_core_per_site_meta_key( (string) $key );
				},
				ARRAY_FILTER_USE_KEY
			);

			foreach ( array_keys( $user_meta_values ) as $meta_name ) {
				if ( $preserve_second_factor_limit && WP_2FA_PREFIX . 'second_factor_limit' === $meta_name ) {
					continue;
				}
				if ( $remove_passkeys || strpos( $meta_name, 'passkey' ) === false ) {
					self::remove_meta( $meta_name, $user );
				}
			}

			if ( class_exists( '\WP2FA\Freemius\User_Licensing' ) ) {
				if ( Extensions_Loader::use_proxytron() ) {
					$user_blog_id = 1;
					if ( WP_Helper::is_multisite() ) {
						$user_blog_id = \get_active_blog_for_user( self::$user->ID )->blog_id;
					}
					if ( ( $current_blog = \get_current_blog_id() ) !== $user_blog_id ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
						if ( WP_Helper::is_multisite() ) {
							Licensing_Factory::provider_call( 'switch_to_blog', $user_blog_id );
							// wp2fa_freemius()->switch_to_blog( $user_blog_id );
						}
						User_Licensing::method_has_been_set();
						if ( WP_Helper::is_multisite() ) {
							Licensing_Factory::provider_call( 'switch_to_blog', $user_blog_id );
							// wp2fa_freemius()->switch_to_blog( $current_blog );
						}
					}
				}
			}

			/*
			 * Fires when the user method is removed.
			 *
			 * @param \WP_User $user - The user for which the method has been removed.
			 *
			 * @since 2.2.2
			 */
			\do_action( WP_2FA_PREFIX . 'method_has_been_removed', self::get_user() );
		}

		/**
		 * Quick boolean check for whether a given user is using two-step.
		 *
		 * @since 2.2.0
		 *
		 * @param int|\WP_User|null $user - The WP user that must be used.
		 *
		 * @return bool
		 */
		public static function is_user_using_two_factor( $user = null ) {
			self::set_proper_user( $user );

			return ! empty( self::get_enabled_method_for_user() );
		}

		/**
		 * Whether the current policy restricts the user to 2FA enrollment.
		 *
		 * @param \WP_User $user The account making the request.
		 *
		 * @return bool
		 *
		 * @since 4.4.0
		 */
		public static function requires_immediate_setup( \WP_User $user ): bool {
			// The policy check can enroll users automatically when zero-setup email is enabled.
			return $user->exists() && self::setup_is_due( $user )
				&& self::user_must_configure_2fa( $user ) && ! self::is_user_using_two_factor( $user );
		}

		/**
		 * Whether the current enrollment policy is due now.
		 *
		 * @param \WP_User $user Account to inspect.
		 * @param bool     $read_only Resolve the expiry action if policy was not refreshed.
		 * @return bool
		 * @since 4.4.0
		 */
		private static function setup_is_due( \WP_User $user, bool $read_only = false ): bool {
			$role         = self::get_user_role( $user );
			$grace_policy = Settings_Utils::get_setting_role( $role, 'grace-policy' );
			if ( 'no-grace-period' === $grace_policy ) {
				return true;
			}

			// The grace-period handler can also require enrollment when a deadline expires.
			$expiry = (int) self::get_user_expiry_date( $user );
			return $expiry > 0 && $expiry <= time() && (
				self::get_user_enforced_instantly( $user )
				|| ( $read_only && 'configure-right-away' === Settings_Utils::get_setting_role( $role, 'grace-policy-after-expire-action' ) )
			);
		}

		/**
		 * Inspect immediate enrollment for previews and read-only requests.
		 *
		 * @param \WP_User $user Account to inspect.
		 * @return bool
		 * @since 4.4.0
		 */
		public static function has_pending_immediate_setup( \WP_User $user ): bool {
			return self::without_policy_refresh(
				static function () use ( $user ) {
					return $user->exists()
						&& ! self::is_user_using_two_factor( $user )
						&& self::setup_is_due( $user, true )
						&& ! self::run_user_exclusion_check( $user )
						&& self::policy_requires_2fa_for_user( $user );
				},
				$user
			);
		}

		/**
		 * Error for an authenticated account that still needs to enroll.
		 *
		 * @return \WP_Error
		 *
		 * @since 4.4.0
		 */
		public static function get_setup_required_error(): \WP_Error {
			return new \WP_Error(
				'wp2fa_setup_required',
				\__( 'Set up two-factor authentication to continue.', 'wp-2fa' ),
				array( 'status' => 403 )
			);
		}

		/**
		 * Refresh the policy for the account being authenticated or authorized.
		 *
		 * @param \WP_User $user Account whose request is being checked.
		 * @return void
		 *
		 * @since 4.4.0
		 */
		public static function refresh_request_user_policy( \WP_User $user ): void {
			// Earlier lookups can have refreshed another account.
			if ( $user->exists() && ( ! self::$update_started || ! isset( self::$refreshed_policy_users[ $user->ID ] ) ) ) {
				self::$user = $user;
				self::refresh_user_policy();
			}
		}

		/**
		 * Check account access before dispatching an authenticated request.
		 *
		 * @param \WP_User $user WordPress user already resolved for this request.
		 * @return \WP_Error|null The lock or setup requirement, if either applies.
		 *
		 * @since 4.4.0
		 */
		public static function get_request_access_error( \WP_User $user ): ?\WP_Error {
			if ( ! $user->exists() ) {
				return null;
			}

			self::refresh_request_user_policy( $user );

			// Policy refresh can revoke stored sessions without clearing the current request's user.
			$checked = Login::run_authentication_check( $user, '' );
			if ( \is_wp_error( $checked ) ) {
				$checked->add_data( array( 'status' => 403 ) );
				return $checked;
			}

			return self::requires_immediate_setup( $user ) ? self::get_setup_required_error() : null;
		}

		/**
		 * Gets the user grace period from meta.
		 *
		 * @param int|\WP_User|null $user - The WP user that must be used.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function get_grace_period( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::USER_GRACE_KEY, self::$user );
		}

		/**
		 * Gets the user locked status from meta.
		 *
		 * @param int|\WP_User|null $user - The WP user that must be used.
		 *
		 * @return mixed
		 *
		 * @since 3.0.0
		 */
		public static function get_locked_status( $user = null ) {
			self::set_proper_user( $user );

			return self::get_meta( self::USER_LOCKED_STATUS, self::$user );
		}

		/**
		 * Sets the user grace period from meta.
		 *
		 * @param string            $value - The value of the meta key.
		 * @param int|\WP_User|null $user  - The WP user that must be used.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function set_grace_period( $value, $user = null ) {
			self::set_proper_user( $user );

			return self::set_meta( self::USER_GRACE_KEY, $value, self::$user );
		}

		/**
		 * Sets the user grace period from meta.
		 *
		 * @param int|\WP_User|null $user - The WP user that must be used.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function remove_grace_period( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_GRACE_KEY, $user );
		}

		/**
		 * Checks if the user is locked. It only checks a single user meta field to keep this as fast as possible. The
		 * value of the field is updated elsewhere.
		 *
		 * @param int|\WP_User|null $user - The WP user that must be used.
		 *
		 * @return bool True if the user account is locked. False otherwise.
		 *
		 * @since 2.2.0
		 */
		public static function is_user_locked( $user = null ): bool {
			return (bool) self::get_locked_status( $user );
		}

		/**
		 * Checks if the given user has administrator or super administrator privileges.
		 *
		 * @param int|\WP_User|null $user - The WP user that must be used.
		 *
		 * @since 2.2.0
		 */
		public static function is_admin( $user = null ): bool {
			self::set_proper_user( $user );

			$is_admin = in_array( 'administrator', self::$user->roles, true ) || ( function_exists( 'is_super_admin' ) && is_super_admin( self::$user->ID ) );

			if ( ! $is_admin ) {
				return false;
			}

			return true;
		}

		/**
		 * Checks if user is excluded.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.2.0
		 */
		public static function is_excluded( $user = null ) {
			$state = self::get_user_state( $user );

			if ( self::USER_STATE_STATUSES['excluded'] !== $state ) {
				$user_role = self::get_user_role( $user );

				if ( Settings_Utils::string_to_bool( WP2FA::get_wp2fa_setting( 'superadmins-role-exclude' ) ) && is_super_admin( self::$user->ID ) ) {
					$state = self::USER_STATE_STATUSES['excluded'];
					self::set_user_state( $state, $user );
					self::remove_enabled_method_for_user( $user );
				}

				// An unresolved role must not destroy network-wide authentication data.
				if ( WP_Helper::is_multisite() && '' === $user_role ) {
					$state = self::USER_STATE_STATUSES['undetermined'];
					self::set_user_state( $state, $user );

					$has_enabled_method = ! empty( self::get_enabled_method_for_user( $user ) );
					Debugging::log(
						'Could not resolve a multisite role for user ' . self::$user->ID
						. ( $has_enabled_method ? '; preserving the configured 2FA method and requiring authentication.' : '; treating the unenrolled user as excluded.' )
					);

					return ! $has_enabled_method;
				} elseif ( ! WP_Helper::is_multisite() && '' === $user_role ) {
					return true;
				}
			}

			return self::USER_STATE_STATUSES['excluded'] === $state;
		}

		/**
		 * Updates the user state based on the current plugin settings.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return string
		 *
		 * @since 2.3
		 */
		public static function update_user_state( $user = null ) {
			self::set_proper_user( $user );

			$enforcement_state = self::USER_STATE_STATUSES['optional'];
			if ( self::run_user_exclusion_check( self::get_user() ) ) {
				$enforcement_state = self::USER_STATE_STATUSES['excluded'];
			} elseif ( self::user_must_configure_2fa( self::get_user() ) ) {
				$enforcement_state = self::USER_STATE_STATUSES['enforced'];
			}

			self::set_user_state( $enforcement_state );

			// Clear enabled methods if excluded.
			if ( self::USER_STATE_STATUSES['excluded'] === $enforcement_state ) {
				self::remove_enabled_method_for_user();
			}

			return $enforcement_state;
		}

		/**
		 * Checks if user is enforced.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 * @param bool              $login_check - If that is a call form the login form - re-check the status when user is marked as undermined.
		 *
		 * @return bool
		 *
		 * @since 2.2.0
		 * @since 3.0.0 - changed the return type to boolean. Added second parameter to force check when login.
		 */
		public static function is_enforced( $user = null, bool $login_check = false ): bool {
			self::set_proper_user( $user );

			$state = self::get_user_state( $user );

			if ( $login_check && self::USER_STATE_STATUSES['undetermined'] === $state ) {
				if ( self::user_must_configure_2fa( self::get_user() ) ) {
					self::set_user_state( self::USER_STATE_STATUSES['enforced'], self::get_user() );

					return true;
				}
			}

			// For super admin-based policies, always verify live since super admin status can
			// change independently of the plugin settings (no settings hash change occurs).
			if ( self::USER_STATE_STATUSES['enforced'] === $state && WP_Helper::is_multisite() ) {
				$current_policy = Settings_Utils::get_setting_role( self::get_user_role( self::get_user()->ID ), 'enforcement-policy' );
				if ( 'superadmins-only' === $current_policy || 'superadmins-siteadmins-only' === $current_policy ) {
					if ( ! self::user_must_configure_2fa( self::get_user() ) ) {
						self::set_user_state( self::USER_STATE_STATUSES['optional'], self::get_user() );

						return false;
					}
				}
			}

			return (bool) ( self::USER_STATE_STATUSES['enforced'] === $state );
		}

		/**
		 * Returns the current user state stored.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return string
		 *
		 * @since 2.2.0
		 */
		public static function get_user_state( $user = null ) {
			self::set_proper_user( $user );

			$state = self::get_meta( self::USER_ENFORCEMENT_STATE );

			if ( empty( $state ) ) {
				$state = self::update_user_state();
			}

			return $state;
		}

		/**
		 * Returns the current user state stored.
		 *
		 * @param string            $state - The 2FA user state.
		 * @param int|\WP_User|null $user  - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function set_user_state( $state, $user = null ) {
			self::set_proper_user( $user );

			if ( ! in_array( $state, self::USER_STATE_STATUSES, true ) ) {
				$state = self::USER_STATE_STATUSES[0];
			}

			self::set_meta( self::USER_ENFORCEMENT_STATE, $state );
		}

		/**
		 * Removes 2FA meta for the given user.
		 *
		 * @param int|\WP_User|null $user            Account whose 2FA configuration is reset.
		 * @param bool              $remove_passkeys Whether to remove passkey metadata. Defaults to false.
		 *
		 * @return void
		 *
		 * @since 2.2.2
		 * @since 4.4.0 Added the $remove_passkeys parameter and made resets clear outstanding temporary login bypasses in Premium.
		 */
		public static function remove_2fa_for_user( $user = null, bool $remove_passkeys = false ) {
			self::set_proper_user( $user );

			self::remove_all_2fa_meta_for_user( $user, false, $remove_passkeys );
			if ( self::get_user() instanceof \WP_User ) {
				Authentication::clear_second_factor_failures( self::get_user() );
			}
		}

		/**
		 * Starts the user's 2FA over: their setup is cleared and their policy applied afresh.
		 *
		 * For an enforced user whose method is no longer offered. Everything the
		 * old setup left behind - the method, its keys, when it was set up, the
		 * grace deadline - is removed, as the administrator's "reset 2FA" does,
		 * and the policy is then worked out as for a new user: a fresh grace
		 * period from now if the policy has one, setup due at once if not.
		 *
		 * @param \WP_User $user - The user.
		 *
		 * @return void
		 *
		 * @since 4.2.0
		 */
		public static function restart_2fa_setup( \WP_User $user ): void {
			self::remove_2fa_for_user( $user );
			\wp_cache_delete( $user->ID, 'user_meta' );

			// Nothing stored any more - not even the settings hash - so this works the user out from scratch.
			self::set_user( $user );
			self::update_meta_if_necessary();

			if ( self::is_enforced( $user->ID ) ) {
				// Lets the setup wizard say why they are setting 2FA up again.
				self::set_user_needs_to_reconfigure_2fa( true, $user );
			}
		}


		/**
		 * Figures out the correct 2FA status of a user and stores it against the user in DB. The method is static
		 * because it is temporarily used in user listing to update user accounts created prior to version 1.7.0.
		 *
		 * @param \WP_User $user - The user which status should be set.
		 *
		 * @return string
		 *
		 * @see \WP2FA\Admin\User_Listing
		 * @since 1.7.0
		 */
		public static function set_user_status( \WP_User $user ) {
			$status      = User_Utils::determine_user_2fa_status( $user );
			$status_data = User_Utils::extract_statuses( $status );
			if ( ! empty( $status_data ) ) {
				self::set_2fa_status( $status_data['id'], $user );

				return $status_data['label'];
			}

			return '';
		}

		/**
		 * Every role the user holds on any site of the current network.
		 *
		 * Each site keeps a user's roles under its own meta key, which only
		 * get_blog_prefix() names reliably. These lookups used to build the key
		 * from $wpdb->prefix - the prefix of whichever site the request was on -
		 * so from a child site they read wp_2_2_capabilities instead of
		 * wp_2_capabilities and wp_2_capabilities instead of the main site's
		 * wp_capabilities, and the role that mattered was never seen. They also
		 * kept only the last comparison, so a match on any other role was lost.
		 *
		 * @param int $user_id - The user.
		 *
		 * @return string[] Role slugs, each once.
		 *
		 * @since 4.2.0
		 */
		public static function get_network_roles( int $user_id ): array {
			global $wpdb;

			$roles = array();
			foreach ( WP_Helper::get_multi_sites() as $site ) {
				$capabilities = \get_user_meta( $user_id, $wpdb->get_blog_prefix( (int) $site->blog_id ) . 'capabilities', true );
				if ( \is_array( $capabilities ) ) {
					foreach ( $capabilities as $role => $granted ) {
						if ( $granted ) {
							$roles[] = (string) $role;
						}
					}
				}
			}

			return \array_values( \array_unique( $roles ) );
		}

		/**
		 * Validates the user ID.
		 *
		 * @param mixed $user_id - The user ID to validate.
		 * @return int|false - Returns a valid user ID or false if invalid.
		 *
		 * @since 4.3.0
		 */
		public static function validate_user_id( $user_id ) {
			$user_id = intval( $user_id );
			if ( $user_id > 0 && get_userdata( $user_id ) ) {
				return $user_id;
			}
			return false;
		}

		/**
		 * Send email to setup authentication.
		 *
		 * @param int $user_id - The ID of the user.
		 *
		 * @return bool
		 *
		 * @since 3.1.0
		 */
		public static function send_expired_grace_email( $user_id ) {
			// Bail if the user has not enabled this email.
			if ( 'enable_account_locked_email' !== Email_Templates::get_wp2fa_email_templates( 'send_account_locked_email' ) ) {
				return false;
			}

			// Validate user id and user data.
			$user_id = self::validate_user_id( $user_id );
			if ( false === $user_id ) {
				return false;
			}

			// Grab user data and ensure email exists.
			$user = \get_userdata( $user_id );
			if ( ! $user || empty( $user->user_email ) ) {
				return false;
			}

			// Sanitize email address before sending.
			$email = \sanitize_email( $user->user_email );
			if ( empty( $email ) || ! \is_email( $email ) ) {
				return false;
			}

			$subject_raw = Email_Templates::replace_email_strings( Email_Templates::get_wp2fa_email_templates( 'user_account_locked_email_subject' ), $user_id );
			$subject     = wp_strip_all_tags( $subject_raw );
			$subject     = sanitize_text_field( $subject );
			$message     = wpautop( Email_Templates::replace_email_strings( Email_Templates::get_wp2fa_email_templates( 'user_account_locked_email_body' ), $user_id ) );
			// Sanitize HTML for email: allow a reasonable set of tags.
			$message = \wp_kses_post( $message );

			// @free:start
			$message .= '<p>' . \esc_html__( 'Email sent by', 'wp-2fa' );
			$message .= ' <a href="https://melapress.com/wordpress-2fa/?&utm_source=plugin&utm_medium=wp2fa&utm_campaign=melapress_wp_2fa_plugin_link" target="_blank">' . \esc_html__( 'WP 2FA plugin.', 'wp-2fa' ) . '</a>';
			$message .= '</p>';
			// @free:end

			return Settings_Page::send_email( $email, $subject, $message );
		}

		/**
		 * Checks if user needs to reconfigure the method
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return boolean
		 *
		 * @since 4.3.0
		 */
		public static function needs_to_reconfigure_method( $user = null ): bool {

			self::set_proper_user( $user );

			return ( ! empty( self::get_user_needs_to_reconfigure_2fa( self::get_user() ) ) && ! self::get_nag_status() && empty( self::get_enabled_method_for_user( self::get_user() ) ) );
		}

		/**
		 * Locks the user account if the grace period setting is configured and the user is currently out of their grace
		 * period. It also takes care of sending the "account locked" email to the user if not already sent before.
		 *
		 * @return bool True if the user account is locked. False otherwise.
		 *
		 * @since 3.0.0
		 */
		private static function lock_user_account_if_needed() {
			$settings = Settings_Utils::get_option( WP_2FA_POLICY_SETTINGS_NAME );
			if ( ! is_array( $settings ) || ( isset( $settings['enforcement-policy'] ) && 'do-not-enforce' === $settings['enforcement-policy'] ) ) {
				// 2FA is not enforced, make sure to clear any related user meta previously created
				self::remove_meta( self::USER_LOCKED_STATUS );
				self::remove_user_expiry_date();
				self::remove_meta( WP_2FA_PREFIX . 'locked_account_notification' );

				return false;
			}

			if ( self::is_excluded() ) {
				return false;
			}

			$is_user_instantly_enforced = self::get_user_enforced_instantly();
			if ( $is_user_instantly_enforced ) {
				// Immediate enforcement restricts requests and keeps the enrollment session open.
				return false;
			}

			// Do not lock if user has 2FA configured.
			$has_enabled_method = self::get_2fa_status();
			if ( 'has_enabled_methods' === $has_enabled_method || ! empty( self::get_enabled_method_for_user( self::get_user() ) ) ) {
				return false;
			}

			$grace_period_expiry_time = self::get_user_expiry_date();
			$grace_period_expired     = ( ! empty( $grace_period_expiry_time ) && $grace_period_expiry_time < time() );
			if ( $grace_period_expired ) {

				/**
				 * Filter can be used to prevent locking of the user account when the grace period expires.
				 *
				 * @param boolean $should_be_locked Should account be locked? True by default.
				 * @param \WP_User $user WP_User object.
				 *
				 * @return boolean True if the user account should be locked.
				 * @since 2.0.0
				 */
				$should_be_locked = apply_filters( WP_2FA_PREFIX . 'should_account_be_locked_on_grace_period_expiration', true, self::get_user() );
				if ( ! $should_be_locked ) {
					return false;
				}

				if ( true === $should_be_locked ) {
					// Set the user account as locked.
					self::set_meta( self::USER_LOCKED_STATUS, true );
					// Update the 2FA status to reflect the locked state.
					self::set_2fa_status( 'user_is_locked' );
				} else {
					// Remove the user account lock.
					self::remove_meta( self::USER_LOCKED_STATUS );
				}

				// set "grace period expired" flag.
				self::set_grace_period( true );

				/**
				 * Allow 3rd party developers to execute additional code when grace period expires (account is locked)
				 *
				 * @param \WP_User $user WP_User object.
				 *
				 * @since 2.0.0
				 */
				do_action( WP_2FA_PREFIX . 'after_grace_period_expired', self::get_user() );

				/**
				 * Filter can be used to disable the email notification about locked user account.
				 *
				 * @param boolean $can_send Can the email notification be sent? True by default.
				 * @param \WP_User $user WP_User object.
				 *
				 * @return boolean True if the email notification can be sent.
				 * @since 2.0.0
				 */
				$notify_user = apply_filters( WP_2FA_PREFIX . 'send_account_locked_notification', true, self::get_user() );
				if ( $notify_user ) {
					// Send the email to alert the user, only if we have not done so before.
					$account_notification = get_user_meta( self::get_user()->ID, WP_2FA_PREFIX . 'locked_account_notification', true );
					if ( ! $account_notification ) {
						$email_sent = self::send_expired_grace_email( self::get_user()->ID );
						if ( $email_sent ) {
							self::set_meta( WP_2FA_PREFIX . 'locked_account_notification', true );
						}
					}
				}

				// Grab user session and kill it, preferably with fire.
				$manager = \WP_Session_Tokens::get_instance( self::get_user()->ID );
				$manager->destroy_all();

				return true;
			}

			return false;
		}

		/**
		 * Caches and returns the globally set excluded roles
		 *
		 * @return array
		 *
		 * @since 2.5.0
		 */
		/**
		 * Coerce a stored policy list into an actual list.
		 *
		 * These settings are documented as arrays and every caller treats them as one —
		 * in_array(), array_intersect(), array_map(). A string reaching them is not a quiet
		 * mismatch on PHP 8, it is a TypeError: "in_array(): Argument #2 ($haystack) must be
		 * of type array, string given", which white-screens every admin page because the
		 * exclusion check runs on bootstrap.
		 *
		 * A string is how these get stored when a form posts one field instead of an array —
		 * the old interface's excluded_sites control was declared without its [] for a long
		 * time, so existing installs can hold one. Splitting on commas matches how the
		 * multi-select posts them and how the sanitiser stores them.
		 *
		 * @param mixed $value - Whatever came back from the settings.
		 *
		 * @return array
		 *
		 * @since 4.2.1
		 */
		private static function as_list( $value ): array {
			if ( is_array( $value ) ) {
				return $value;
			}

			if ( null === $value || '' === $value || false === $value ) {
				return array();
			}

			if ( is_string( $value ) ) {
				return array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
			}

			return (array) $value;
		}

		private static function get_excluded_roles() {
			if ( null === self::$excluded_roles ) {
				self::$excluded_roles = self::as_list( WP2FA::get_wp2fa_setting( 'excluded_roles' ) );
			}

			return self::$excluded_roles;
		}

		/**
		 * Caches and returns the globally set enforced users
		 *
		 * @return array
		 *
		 * @since 2.5.0
		 */
		private static function get_enforced_users() {
			if ( null === self::$enforced_users ) {
				self::$enforced_users = self::as_list( WP2FA::get_wp2fa_setting( 'enforced_users' ) );
			}

			return self::$enforced_users;
		}

		/**
		 * Caches and returns the globally set excluded sites
		 *
		 * @return array
		 *
		 * @since 2.5.0
		 */
		private static function get_excluded_sites() {
			if ( null === self::$excluded_sites ) {
				self::$excluded_sites = array_map( 'intval', self::as_list( WP2FA::get_wp2fa_setting( 'excluded_sites' ) ) );
			}

			return self::$excluded_sites;
		}

		/**
		 * Site exclusions apply to the account only when all its active sites are excluded.
		 *
		 * @param int $user_id Account to check.
		 * @return bool
		 */
		private static function is_excluded_by_site( int $user_id ): bool {
			if ( ! WP_Helper::is_multisite() || $user_id <= 0 ) {
				return false;
			}

			$excluded_sites = self::get_excluded_sites();
			if ( empty( $excluded_sites ) ) {
				return false;
			}

			$member_sites = array_keys( \get_blogs_of_user( $user_id ) );

			return ! empty( $member_sites ) && empty( array_diff( $member_sites, $excluded_sites ) );
		}

		/**
		 * Caches and returns the globally set excluded users
		 *
		 * @return array
		 *
		 * @since 2.5.0
		 */
		private static function get_excluded_users() {
			if ( null === self::$excluded_users ) {
				self::$excluded_users = self::as_list( WP2FA::get_wp2fa_setting( 'excluded_users' ) );
			}

			return self::$excluded_users;
		}

		/**
		 * Returns the selected sites that can require 2FA enrollment.
		 *
		 * @return array
		 *
		 * @since 2.5.0
		 */
		private static function get_included_sites() {
			if ( null === self::$included_sites ) {
				$selected_sites       = array_map( 'intval', self::as_list( WP2FA::get_wp2fa_setting( 'included_sites' ) ) );
				self::$included_sites = array_diff( $selected_sites, self::get_excluded_sites() );
			}

			return self::$included_sites;
		}

		/**
		 * Caches and returns the globally set enforced roles
		 *
		 * @return array
		 *
		 * @since 2.5.0
		 */
		private static function get_enforced_roles() {
			if ( null === self::$enforced_roles ) {
				self::$enforced_roles = self::as_list( WP2FA::get_wp2fa_setting( 'enforced_roles' ) );
			}

			return self::$enforced_roles;
		}

		/**
		 * Runs the necessary checks to figure out if the user is excluded based on current plugin settings.
		 *
		 * @param \WP_User $user User to evaluate.
		 * @param array    $roles - Array with user roles.
		 * @param string   $user_login - User login name.
		 * @param int      $user_id - The id of the user.
		 *
		 * @return bool True if the user is excluded based on current plugin settings.
		 *
		 * @since 2.0.0
		 * @since 2.5.0 added params $roles, $user_login, $user_id . $user is with highest priority
		 */
		public static function run_user_exclusion_check( $user = null, $roles = null, $user_login = null, $user_id = null ) {
			if ( null !== $user ) {
				$user_roles = $user->roles;
				$user_login = $user->user_login;
				$user_id    = $user->ID;
			} else {
				/**
				 * Setting that inner class flag because if we are here that means reports are generated, and we dont need to update users meta but just to check what is currently there.
				 */
				self::$update_started = true;
				$user_roles           = $roles;
			}
			$excluded_users = self::get_excluded_users();
			if ( ! empty( $excluded_users ) ) {

				// Compare our roles with the users and see if we get a match.
				$result = in_array( $user_login, $excluded_users, true );
				if ( $result ) {
					return true;
				}
			}

			$excluded_roles = self::get_excluded_roles();
			if ( ! empty( $excluded_roles ) ) {
				$excluded_roles = array_map( 'strtolower', $excluded_roles );
				// Compare our roles with the users and see if we get a match.
				$result = array_intersect( $excluded_roles, $user_roles );
				if ( ! empty( $result ) ) {
					return true;
				}
			}

			return self::is_excluded_by_site( (int) $user_id );
		}

		/**
		 * Whether the user still has to go and set two-factor authentication up.
		 *
		 * Not the same question as policy_requires_2fa_for_user(), and the two
		 * deliberately give different answers. This one is "is there anything
		 * outstanding for this user", so it is false once they have a method
		 * configured, even though the policy still covers them. The other is "does
		 * the policy cover this user at all", which stays true afterwards.
		 *
		 * Pick this one to decide whether to nag, redirect or block someone into
		 * the setup flow. Pick the other to describe or count who the policy
		 * applies to. Choosing wrongly is not loud: it produces a screen that
		 * quietly disagrees with another screen about the same account.
		 *
		 * @param \WP_User $user User to evaluate.
		 * @param array    $roles - Array with user roles.
		 * @param string   $user_login - User login name.
		 * @param int      $user_id - The id of the user.
		 *
		 * @return bool True when the user is covered by the policy and has not configured a method yet.
		 *
		 * @since 2.0.0
		 * @since 2.5.0 added params $roles, $user_login, $user_id . $user is with highest priority
		 * @since 4.2.0 renamed from run_user_enforcement_check(), which read as the authoritative enforcement test.
		 */
		public static function user_must_configure_2fa( $user = null, $roles = null, $user_login = null, $user_id = null ) {
			if ( null !== $user ) {
				$user_roles = $user->roles;
				$user_login = $user->user_login;
				$user_id    = $user->ID;
			} else {
				/**
				 * Setting that inner class flag because if we are here that means reports are generated, and we dont need to update users meta but just to check what is currently there.
				 */
				self::$update_started = true;
				$user_roles           = $roles;
			}

			if ( empty( $user_id ) || empty( $user_login ) ) {
				return false;
			}

			$current_policy = Settings_Utils::get_setting_role( self::get_user_role( $user_id ), 'enforcement-policy' );
			$enabled_method = self::get_enabled_method_for_user( $user_id );
			$user_eligible  = false;

			if ( Settings_Utils::string_to_bool( WP2FA::get_wp2fa_setting( 'superadmins-role-exclude' ) ) && \is_super_admin( $user_id ) ) {
				return false;
			}

			/*
			 * Exclusion decides first, for every policy below.
			 *
			 * update_user_state() already gives exclusion priority over this function, but the
			 * zero-setup branch underneath used to run before any exclusion logic and assign a
			 * method as a side effect. A user in an excluded role was therefore given
			 * 0_setup_email and challenged at every login, while the same plugin's Users list
			 * and profile screen reported them as excluded — the two disagreed because they
			 * asked different questions in a different order.
			 *
			 * Checking here rather than only in the callers keeps the answer in one place, so
			 * the profile screen, the users list and the reports cannot drift apart again.
			 */
			if ( self::run_user_exclusion_check( $user, $user_roles, $user_login, $user_id ) ) {
				return false;
			}


			// Let's check the policy settings and if the user has setup totp/email by checking for the usermeta.
			if ( empty( $enabled_method ) && WP_Helper::is_multisite() && 'superadmins-only' === $current_policy ) {
				return \is_super_admin( $user_id );
			} elseif ( empty( $enabled_method ) && WP_Helper::is_multisite() && 'superadmins-siteadmins-only' === $current_policy ) {
				return self::is_admin( $user_id );
			} elseif ( 'all-users' === $current_policy && empty( $enabled_method ) ) {

				$excluded_users = self::get_excluded_users();
				if ( ! empty( $excluded_users ) ) {
					// Compare our roles with the users and see if we get a match.
					$result = in_array( $user_login, $excluded_users, true );
					if ( $result ) {
						return false;
					}

					$user_eligible = true;
				}

				$excluded_roles = self::get_excluded_roles();
				if ( ! empty( $excluded_roles ) ) {

					if ( ! WP_Helper::is_multisite() ) {
						// Compare our roles with the users and see if we get a match.
						$result = array_intersect( $excluded_roles, $user_roles );

						if ( ! empty( $result ) ) {
							return false;
						}
					} else {
						// Excluded if any of their roles on any site of the network is.
						if ( ! empty( array_intersect( $excluded_roles, self::get_network_roles( (int) $user_id ) ) ) ) {
							return false;
						}
					}
				}

				if ( true === $user_eligible || empty( $enabled_method ) ) {
					return true;
				}
			} elseif ( ( 'certain-roles-only' === $current_policy || 'certain-users-only' === $current_policy ) && empty( $enabled_method ) ) {
				$enforced_users = self::get_enforced_users();
				if ( ! empty( $enforced_users ) ) {

					// Compare our roles with the users and see if we get a match.
					$result = in_array( $user_login, $enforced_users, true );
					// The user is one of the chosen roles we are forcing 2FA onto, so lets show the nag.
					if ( ! empty( $result ) ) {
						return true;
					}
				}

				$enforced_roles = self::get_enforced_roles();
				if ( ! empty( $enforced_roles ) ) {
					// Turn it into an array.
					$enforced_roles_array = Settings_Page::extract_roles_from_input( $enforced_roles );

					if ( ! WP_Helper::is_multisite() ) {
						// Compare our roles with the users and see if we get a match.
						$result = array_intersect( $enforced_roles_array, $user_roles );

						// The user is one of the chosen roles we are forcing 2FA onto, so lets show the nag.
						if ( ! empty( $result ) ) {
							return true;
						}
					} else {
						// Enforced if any of their roles on any site of the network is.
						return ! empty( array_intersect( $enforced_roles_array, self::get_network_roles( (int) $user_id ) ) );
					}
				}

				if ( Settings_Utils::string_to_bool( WP2FA::get_wp2fa_setting( 'superadmins-role-add' ) ) ) {
					return is_super_admin( $user_id );
				}
			} elseif ( 'enforce-on-multisite' === $current_policy ) {
				$included_sites = self::get_included_sites();

				foreach ( $included_sites as $site_id ) {
					if ( is_user_member_of_blog( $user_id, $site_id ) ) {
						return true;
					}
				}
			} elseif ( 'all-users' === $current_policy && ! empty( $enabled_method ) ) {
				return true;
			}

			return false;
		}

		/**
		 * Resolve policy coverage without updating the target account.
		 *
		 * @param \WP_User $user Account to inspect.
		 * @return bool
		 * @since 4.4.0
		 */
		public static function policy_requires_2fa_without_refresh( \WP_User $user ): bool {
			return self::without_policy_refresh(
				static function () use ( $user ) {
					return self::policy_requires_2fa_for_user( $user );
				},
				$user
			);
		}

		/**
		 * Preserve the caller's user context during a read-only policy check.
		 *
		 * @param callable      $reader Policy check.
		 * @param \WP_User|null $user   Optional freshly resolved user for the policy check.
		 * @return bool Result of the read-only policy check.
		 * @since 4.4.0
		 */
		public static function without_policy_refresh( callable $reader, ?\WP_User $user = null ): bool {
			$previous_user        = self::$user;
			$previous_refresh     = self::$update_started;
			self::$user           = $user ?? $previous_user;
			self::$update_started = true;
			try {
				return $reader();
			} finally {
				self::$user           = $previous_user;
				self::$update_started = $previous_refresh;
			}
		}

		/**
		 * Runs the necessary checks to figure out if the user is enforced based on current plugin settings.
		 *
		 * @param \WP_User $user User to evaluate.
		 * @param array    $roles - Array with user roles.
		 * @param string   $user_login - User login name.
		 * @param int      $user_id - The id of the user.
		 *
		 * @return bool True if the user is enforced based on current plugin settings.
		 *
		 * @since 2.0.0
		 * @since 2.5.0 added params $roles, $user_login, $user_id . $user is with highest priority
		 */
		public static function policy_requires_2fa_for_user( $user = null, $roles = null, $user_login = null, $user_id = null ) {
			if ( null !== $user ) {
				$user_roles = $user->roles;
				$user_login = $user->user_login;
				$user_id    = $user->ID;
			} else {
				/**
				 * Setting that inner class flag because if we are here that means reports are generated, and we dont need to update users meta but just to check what is currently there.
				 */
				self::$update_started = true;
				$user_roles           = $roles;
			}

			$current_policy = Settings_Utils::get_setting_role( self::get_user_role( $user_id ), 'enforcement-policy' );

			if (
				self::is_excluded_by_site( (int) $user_id )
				|| ( Settings_Utils::string_to_bool( WP2FA::get_wp2fa_setting( 'superadmins-role-exclude' ) ) && is_super_admin( $user_id ) )
			) {
				return false;
			}

			// Let's check the policy settings and if the user has setup totp/email by checking for the usermeta.
			if ( WP_Helper::is_multisite() && 'superadmins-only' === $current_policy ) {
				return is_super_admin( $user_id );
			} elseif ( WP_Helper::is_multisite() && 'superadmins-siteadmins-only' === $current_policy ) {
				return self::is_admin( $user_id );
			} elseif ( 'all-users' === $current_policy ) {

				$excluded_users = self::get_excluded_users();
				if ( ! empty( $excluded_users ) ) {
					// Compare our roles with the users and see if we get a match.
					$result = in_array( $user_login, $excluded_users, true );
					if ( $result ) {
						return false;
					}
				}

				$excluded_roles = self::get_excluded_roles();
				if ( ! empty( $excluded_roles ) ) {

					if ( ! WP_Helper::is_multisite() ) {
						// Compare our roles with the users and see if we get a match.
						$result = array_intersect( $excluded_roles, $user_roles );

						if ( ! empty( $result ) ) {
							return false;
						}
					} else {
						// Excluded if any of their roles on any site of the network is.
						if ( ! empty( array_intersect( $excluded_roles, self::get_network_roles( (int) $user_id ) ) ) ) {
							return false;
						}
					}
				}

				/*
				 * Reaching here means the user matched no exclusion: every exclusion
				 * path above returns false directly. Under all-users that makes them
				 * enforced, so say so.
				 *
				 * This used to be gated on a $user_eligible flag that was only ever
				 * set inside "the excluded-users list is not empty" — so on a site
				 * with no excluded users the branch fell through to the closing
				 * return false and every user came back not-enforced. Adding any
				 * entry to the list, even a username that does not exist, hid it.
				 *
				 * user_must_configure_2fa() answers the same question correctly
				 * because it splits all-users across two branches on whether the user
				 * has a method configured, which keeps both reachable. Dropping those
				 * conditions here left the first branch matching every all-users case
				 * and the second one dead.
				 */
				return true;
			} elseif ( ( 'certain-roles-only' === $current_policy || 'certain-users-only' === $current_policy ) ) {
				$enforced_users = self::get_enforced_users();
				if ( ! empty( $enforced_users ) ) {

					// Compare our roles with the users and see if we get a match.
					$result = in_array( $user_login, $enforced_users, true );
					// The user is one of the chosen roles we are forcing 2FA onto, so lets show the nag.
					if ( ! empty( $result ) ) {
						return true;
					}
				}

				$enforced_roles = self::get_enforced_roles();
				if ( ! empty( $enforced_roles ) ) {
					// Turn it into an array.
					$enforced_roles_array = Settings_Page::extract_roles_from_input( $enforced_roles );

					if ( ! WP_Helper::is_multisite() ) {
						// Compare our roles with the users and see if we get a match.
						$result = array_intersect( $enforced_roles_array, $user_roles );

						// The user is one of the chosen roles we are forcing 2FA onto, so lets show the nag.
						if ( ! empty( $result ) ) {
							return true;
						}
					} else {
						// Enforced if any of their roles on any site of the network is.
						if ( ! empty( array_intersect( $enforced_roles_array, self::get_network_roles( (int) $user_id ) ) ) ) {
							return true;
						}
					}
				}

				if ( Settings_Utils::string_to_bool( WP2FA::get_wp2fa_setting( 'superadmins-role-add' ) ) ) {
					return is_super_admin( $user_id );
				}
			} elseif ( 'enforce-on-multisite' === $current_policy ) {
				$included_sites = self::get_included_sites();

				foreach ( $included_sites as $site_id ) {
					if ( is_user_member_of_blog( $user_id, $site_id ) ) {
						return true;
					}
				}
			}

			return false;
		}

		/**
		 * Returns the nominated email for user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.6.0
		 */
		/**
		 * Deprecated name for policy_requires_2fa_for_user().
		 *
		 * Kept because both of these are public statics that integrations may call.
		 * The name did not say which of the two enforcement questions it answered,
		 * which is how the reporting screens ended up disagreeing about the same
		 * account.
		 *
		 * @param \WP_User $user User to evaluate.
		 * @param array    $roles - Array with user roles.
		 * @param string   $user_login - User login name.
		 * @param int      $user_id - The id of the user.
		 *
		 * @return bool
		 *
		 * @deprecated 4.2.0 Use policy_requires_2fa_for_user().
		 *
		 * @since 2.0.0
		 */
		public static function is_user_enforced( $user = null, $roles = null, $user_login = null, $user_id = null ) {
			return self::policy_requires_2fa_for_user( $user, $roles, $user_login, $user_id );
		}

		/**
		 * Deprecated name for user_must_configure_2fa().
		 *
		 * @param \WP_User $user User to evaluate.
		 * @param array    $roles - Array with user roles.
		 * @param string   $user_login - User login name.
		 * @param int      $user_id - The id of the user.
		 *
		 * @return bool
		 *
		 * @deprecated 4.2.0 Use user_must_configure_2fa().
		 *
		 * @since 2.0.0
		 */
		public static function run_user_enforcement_check( $user = null, $roles = null, $user_login = null, $user_id = null ) {
			return self::user_must_configure_2fa( $user, $roles, $user_login, $user_id );
		}

		public static function get_nominated_email_for_user( $user = null ) {
			self::set_proper_user( $user );

			$email = self::get_meta( self::USER_NOMINATED_EMAIL );

			if ( empty( $email ) || ! isset( $email ) ) {
				$email = self::get_user()->user_email;
			}

			return $email;
		}

		/**
		 * Sets the nominated email for the user. If the email is the same as the current user email from the WP - the meta is not populated.
		 *
		 * @param string|null       $email - The nominated email address, if supplied.
		 * @param int|\WP_User|null $user  - The user whose nominated email will be updated.
		 *
		 * @return mixed
		 *
		 * @since 2.6.0
		 */
		public static function set_nominated_email_for_user( ?string $email, $user = null ) {
			self::set_proper_user( $user );

			$email = \sanitize_email( \wp_unslash( $email ?? '' ) );

			if ( ! empty( $email ) ) {
				if ( self::get_user()->user_email !== $email ) {
					return self::set_meta( self::USER_NOMINATED_EMAIL, $email );
				} else {
					self::remove_nominated_email_for_user( $user );
				}
			}

			return false;
		}

		/**
		 * Removes the nominated email for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.6.0
		 */
		public static function remove_nominated_email_for_user( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_NOMINATED_EMAIL, self::$user );
		}

		/**
		 * Returns the backup email for user. If the data stored in meta is = 'wp_mail' that means that the user email should be extracted from the WP BE.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.6.0
		 */
		public static function get_backup_email_for_user( $user = null ) {
			self::set_proper_user( $user );

			$email = self::get_meta( self::USER_BACKUP_EMAIL );

			if ( empty( $email ) || ! isset( $email ) ) {
				$email = self::get_user()->user_email;
			}

			if ( isset( $email ) && 'wp_mail' === $email ) {
				$email = self::get_user()->user_email;
			}

			return $email;
		}

		/**
		 * Sets the backup email for the user. If the email is the same as the current user email from the WP - the meta is not populated.
		 *
		 * @param string            $email - The token to set for the user.
		 * @param int|\WP_User|null $user  - The WP user we should extract the meta data for.
		 *
		 * @return mixed
		 *
		 * @since 2.6.0
		 */
		public static function set_backup_email_for_user( string $email, $user = null ) {
			self::set_proper_user( $user );

			$email = \sanitize_email( \wp_unslash( $email ) );

			if ( ! empty( $email ) ) {
				if ( self::get_user()->user_email !== $email ) {
					return self::set_meta( self::USER_BACKUP_EMAIL, $email );
				} elseif ( self::get_user()->user_email === $email ) {
					return self::set_meta( self::USER_BACKUP_EMAIL, 'wp_mail' );
				} else {
					self::remove_backup_email_for_user( $user );
				}
			}

			return false;
		}

		/**
		 * Removes the backup email for the user.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.6.0
		 */
		public static function remove_backup_email_for_user( $user = null ) {
			self::set_proper_user( $user );

			self::remove_meta( self::USER_BACKUP_EMAIL, self::$user );
		}

		/**
		 * Detects cached exclusions left by earlier multisite membership checks.
		 *
		 * @param \WP_User $user Account whose policy is being refreshed.
		 * @return bool
		 */
		private static function has_stale_site_exclusion( \WP_User $user ): bool {
			return WP_Helper::is_multisite()
				&& ! empty( self::get_excluded_sites() )
				&& self::USER_STATE_STATUSES['excluded'] === self::get_meta( self::USER_ENFORCEMENT_STATE, $user )
				&& ! self::run_user_exclusion_check( $user )
				&& ! ( Settings_Utils::string_to_bool( WP2FA::get_wp2fa_setting( 'superadmins-role-exclude' ) ) && is_super_admin( $user->ID ) );
		}

		/**
		 * Updates the user's policy when it is stale.
		 *
		 * @return void
		 *
		 * @since 2.4.1
		 */
		private static function update_meta_if_necessary() {
			$global_settings_hash = Settings_Utils::get_option( WP_2FA_PREFIX . 'settings_hash' );
			if ( ! empty( $global_settings_hash ) ) {
				$user        = self::get_user();
				$stored_hash = self::get_global_settings_hash_for_user( $user );
				if ( $global_settings_hash !== $stored_hash || self::has_stale_site_exclusion( $user ) ) {
					/*
					 * update necessary user attributes (user meta) based on changed settings; the enforcement check
					 * needs to run first as function "set_user_policies_and_grace" relies on having the correct values.
					 */
					try {
						self::check_methods_and_set_user();
						self::update_user_state( self::get_user() );
						self::set_user_policies_and_grace();
						self::remove_backup_methods( self::get_user() );
					} catch ( \Throwable $refresh_failure ) {
						/*
						 * Leave the stored hash alone so the next request retries.
						 * The exception still propagates; this only records why a
						 * user stayed on the old policy version, which was
						 * previously invisible.
						 */
						Debugging::log(
							'2FA policy refresh failed for user ' . ( self::get_user() instanceof \WP_User ? self::get_user()->ID : 0 )
							. '; the user stays on the previous policy version and will be retried. Reason: '
							. $refresh_failure->getMessage()
						);

						throw $refresh_failure;
					}

					/*
					 * Written last, and only once the four updates above have
					 * actually completed.
					 *
					 * This hash records whether the user has received the current
					 * settings. Committing it first meant any
					 * failure among those updates — a fatal in a hooked callback, a
					 * request that died mid-way, an unresolvable role — left the
					 * user marked current while carrying state computed under the
					 * previous policy, with no way back short of re-saving the
					 * policy or deleting the meta by hand. Recording completion
					 * after the work makes a failed refresh retry instead.
					 */
					self::set_global_settings_hash_for_user( $global_settings_hash, self::get_user() );
				}
				self::lock_user_account_if_needed();
			}
		}

		/**
		 * Sets the proper user policies and grace.
		 *
		 * @return void
		 *
		 * @since 2.4.1
		 */
		private static function set_user_policies_and_grace() {
			$enabled_methods_for_the_user = self::get_enabled_method_for_user( self::get_user() );
			if ( ! empty( $enabled_methods_for_the_user ) ) {
				self::remove_user_enforced_instantly( self::get_user() );
				self::remove_user_expiry_date( self::get_user() );
				self::remove_meta( self::USER_GRACE_BASIS_KEY, self::get_user() );
				self::remove_meta( self::USER_LOCKED_STATUS, self::get_user() );
				self::remove_user_needs_to_reconfigure_2fa( self::get_user() );
				self::set_user_status( self::get_user() );

				return;
			}

			if ( self::is_enforced( self::get_user()->ID ) ) {
				$grace_policy = Settings_Utils::get_setting_role( self::get_user_role(), 'grace-policy' );

				/*
				 * A deadline already running stays as it is - and a lock with it -
				 * unless the grace settings that produced it have changed.
				 *
				 * This runs whenever the policy changes in any way, and used to
				 * start every pending user's grace period again and unlock everyone
				 * locked for missing theirs: saving the policies page for any reason
				 * undid enforcement for every user who had not set up 2FA. Only a
				 * change to the grace period itself - its policy, length or unit -
				 * now earns a new deadline.
				 *
				 * A deadline recorded before this basis existed has none of its
				 * own. It is judged against the grace settings in force when the
				 * plugin was upgraded, not assumed current: taking a missing basis
				 * for "unchanged" let a switch to immediate enforcement, made
				 * before such a user was next worked out, keep their old deadline
				 * for good.
				 */
				$basis        = self::grace_basis_for_role( self::get_user_role() );
				$stored_basis = (string) self::get_meta( self::USER_GRACE_BASIS_KEY, self::get_user() );
				if ( '' === $stored_basis ) {
					$stored_basis = self::legacy_grace_basis( self::get_user_role(), $basis );
				}
				if ( ! empty( self::get_user_expiry_date( self::get_user() ) ) && $basis === $stored_basis ) {
					self::set_meta( self::USER_GRACE_BASIS_KEY, $basis, self::get_user() );
					self::set_user_status( self::get_user() );

					return;
				}
				self::set_meta( self::USER_GRACE_BASIS_KEY, $basis, self::get_user() );

				// Check if want to apply the custom period, or instant expiry.
				if ( 'use-grace-period' === $grace_policy ) {
					$custom_grace_period_duration =
					Settings_Utils::get_setting_role( self::get_user_role(), 'grace-period' ) . ' ' . Settings_Utils::get_setting_role( self::get_user_role(), 'grace-period-denominator' );
					$grace_expiry                 = strtotime( $custom_grace_period_duration );
					self::remove_user_enforced_instantly( self::get_user() );
					self::remove_meta( self::USER_LOCKED_STATUS, self::get_user() );
				} else {
					$grace_expiry = time();
				}

				self::set_user_expiry_date( (string) $grace_expiry, self::get_user() );
				if ( 'no-grace-period' === $grace_policy ) {
					self::set_user_enforced_instantly( true, self::get_user() );
					self::remove_meta( self::USER_LOCKED_STATUS, self::get_user() );
				}
			} else {
				self::remove_user_enforced_instantly( self::get_user() );
				self::remove_user_expiry_date( self::get_user() );
				self::remove_meta( self::USER_GRACE_BASIS_KEY, self::get_user() );
				self::remove_meta( self::USER_LOCKED_STATUS, self::get_user() );
				self::remove_user_needs_to_reconfigure_2fa( self::get_user() );
			}

			// update the 2FA status meta field.
			self::set_user_status( self::get_user() );
		}

		/**
		 * The grace settings that decide a role's deadlines, as one comparable value.
		 *
		 * @param string $role - The role, '' for the global policy.
		 *
		 * @return string
		 *
		 * @since 4.2.0
		 */
		private static function grace_basis_for_role( string $role ): string {
			return md5(
				(string) \wp_json_encode(
					array(
						(string) Settings_Utils::get_setting_role( $role, 'grace-policy' ),
						(string) Settings_Utils::get_setting_role( $role, 'grace-period' ),
						(string) Settings_Utils::get_setting_role( $role, 'grace-period-denominator' ),
					)
				)
			);
		}

		/**
		 * Records every role's grace basis, once, before the policy can next change.
		 *
		 * Deadlines set by earlier versions carry no basis. Telling whether the
		 * grace settings changed since one was set needs the settings it was set
		 * under - which are the ones in force now, at the first admin request
		 * after the upgrade, and gone after the first save. Runs on init, after
		 * the role settings have loaded and before any admin screen, AJAX call or
		 * CLI command can save a policy.
		 *
		 * @return void
		 *
		 * @since 4.2.0
		 */
		public static function remember_legacy_grace_bases() {
			if ( \is_array( Settings_Utils::get_option( self::LEGACY_GRACE_BASES, false ) ) ) {
				return;
			}

			$bases = array( '' => self::grace_basis_for_role( '' ) );
			foreach ( \array_keys( \wp_roles()->get_names() ) as $role ) {
				$bases[ (string) $role ] = self::grace_basis_for_role( (string) $role );
			}

			Settings_Utils::update_option( self::LEGACY_GRACE_BASES, $bases );
		}

		/**
		 * The basis a deadline without one was set under.
		 *
		 * @param string $role    - The user's role.
		 * @param string $current - The role's basis now.
		 *
		 * @return string
		 *
		 * @since 4.2.0
		 */
		private static function legacy_grace_basis( string $role, string $current ): string {
			$bases = Settings_Utils::get_option( self::LEGACY_GRACE_BASES, false );

			if ( ! \is_array( $bases ) ) {
				// Not recorded yet: no admin request has run since the upgrade, so nothing has changed.
				return $current;
			}

			// A role created since has no entry, and fell back to the global policy then.
			return (string) ( $bases[ $role ] ?? $bases[''] ?? '' );
		}

		/**
		 * Checks the user methods and sets the user status.
		 *
		 * @return void
		 *
		 * @since 2.4.1
		 */
		private static function check_methods_and_set_user() {
			if ( ! self::get_user_needs_to_reconfigure_2fa( self::get_user() ) ) {
				$enabled_methods_for_the_user = self::get_enabled_method_for_user( self::get_user() );

				if ( empty( $enabled_methods_for_the_user ) ) {
					return;
				}

				$global_methods = Methods::get_available_2fa_methods( self::get_user_role() );

				/*
				 * A role left with no method at all gets the default ones before
				 * anybody is judged against it - otherwise a policy emptied by
				 * mistake would wipe every user whose method then comes back.
				 */
				if ( empty( $global_methods ) && self::is_enforced( self::get_user()->ID ) ) {
					Methods::ensure_default_methods_available( (string) self::get_user_role() );
					$global_methods = Methods::get_available_2fa_methods( self::get_user_role() );
				}

				if ( empty( \array_intersect( array( $enabled_methods_for_the_user ), $global_methods ) ) ) {
					if ( self::is_enforced( self::get_user()->ID ) ) {
						/*
						 * Their method is gone and 2FA is required: start them over.
						 * Not only the method name - its keys, when it was set up and
						 * the old grace deadline go too, so the policy applied next is
						 * applied afresh (a new grace period from now, if there is
						 * one), and nothing of the old setup is picked up again.
						 */
						self::remove_all_2fa_meta_for_user( self::get_user(), true );
						\wp_cache_delete( self::get_user()->ID, 'user_meta' );
						// A lock for wrong codes is kept: it runs out, or an administrator lifts it.
						self::set_user_needs_to_reconfigure_2fa( true, self::get_user() );
					} else {
						self::remove_enabled_method_for_user( self::get_user() );
					}
				}
			}
		}

		/**
		 * Calls all the backup methods and gives them and option to remove their stored values.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.5.0
		 */
		private static function remove_backup_methods( $user = null ) {
			self::set_proper_user( $user );
			\do_action( WP_2FA_PREFIX . 'remove_backup_methods_for_user', self::get_user() );
		}

		/**
		 * Sets the local variable class based on the given parameter.
		 *
		 * @param int|\WP_User|null $user - The WP user we should extract the meta data for.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		private static function set_proper_user( $user = null ) {
			if ( null !== $user ) {
				self::set_user( $user );
			} else {
				self::get_user();
			}

			if ( false !== self::$user && 0 !== self::$user->ID && false === self::$update_started ) {
				self::refresh_user_policy();
			}
		}

		/**
		 * Run the existing policy refresh for the selected user.
		 *
		 * @return void
		 *
		 * @since 4.4.0
		 */
		private static function refresh_user_policy(): void {
			$user_id                                  = self::$user->ID;
			self::$update_started                     = true;
			self::$refreshed_policy_users[ $user_id ] = true;
			try {
				self::update_meta_if_necessary();
			} catch ( \Throwable $error ) {
				unset( self::$refreshed_policy_users[ $user_id ] );
				throw $error;
			}
		}
	}
}
