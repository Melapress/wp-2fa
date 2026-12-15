<?php
/**
 * Site-wide policy reporting and validation for the Abilities API.
 *
 * @package WP2FA\Abilities
 */

namespace WP2FA\Abilities;

use WP2FA\Admin\Helpers\User_Helper;
use WP2FA\Admin\SettingsPages\Settings_Page_Policies;
use WP2FA\Extensions\Clickatell\Clickatell;
use WP2FA\Extensions\RoleSettings\Role_Settings_Controller;
use WP2FA\Extensions\Twilio\Twilio;
use WP2FA\Methods\Backup_Codes;
use WP2FA\Utils\Settings_Utils;
use WP2FA\WP2FA;

defined( 'ABSPATH' ) || exit;

/**
 * Translates policy settings into the public ability contract and plans changes.
 *
 * @since 4.4.0
 */
final class Policy_Configuration {
	public const ENFORCEMENT = array(
		'all'      => 'all-users',
		'specific' => 'certain-roles-only',
		'none'     => 'do-not-enforce',
	);
	public const GRACE       = array(
		'immediate'    => 'no-grace-period',
		'grace_period' => 'use-grace-period',
	);
	public const EXPIRY      = array(
		'require_setup' => 'configure-right-away',
		'block_account' => 'manual-block',
	);

	/**
	 * Read the stored site-wide policy without applying role overrides.
	 *
	 * @return array
	 * @since 4.4.0
	 */
	public static function stored(): array {
		return (array) Settings_Utils::get_option( WP_2FA_POLICY_SETTINGS_NAME, array() );
	}

	/**
	 * List method policy keys and stored enrollment identifiers for this edition.
	 *
	 * @return array<string,array{string,string,bool}>
	 * @since 4.4.0
	 */
	public static function methods(): array {
		$methods = array(
			'totp'         => array( 'enable_totp', 'totp', true ),
			'email'        => array( 'enable_email', 'email', true ),
			'backup_codes' => array( Backup_Codes::POLICY_SETTINGS_NAME, Backup_Codes::METHOD_NAME, false ),
		);
		return $methods;
	}

	/**
	 * Return the site-wide policy with provider readiness and role overrides.
	 *
	 * @param array $settings Stored global policy.
	 * @return array
	 * @since 4.4.0
	 */
	public static function report( array $settings ): array {
		$settings  = $settings ? $settings : WP2FA::get_default_settings();
		$methods   = self::methods();
		$providers = self::missing_providers();
		$roles     = self::role_policies();
		$warnings  = array();
		if ( $roles ) {
			$warnings[] = \__( 'Some roles have their own policy and can override the site-wide settings.', 'wp-2fa' );
		}
		if ( $providers ) {
			$warnings[] = \__( 'Configure the listed SMS providers before enabling their methods.', 'wp-2fa' );
		}
		return array(
			'enforcement'   => array(
				'mode'  => self::mode( $settings ),
				'users' => self::policy_list( $settings, 'enforced_users' ),
				'roles' => self::policy_list( $settings, 'enforced_roles' ),
			),
			'exclusions'    => array(
				'users' => self::policy_list( $settings, 'excluded_users' ),
				'roles' => self::policy_list( $settings, 'excluded_roles' ),
			),
			'grace_period'  => array(
				'policy'       => self::public_value( self::GRACE, $settings['grace-policy'] ?? 'use-grace-period' ),
				'duration'     => (int) ( $settings['grace-period'] ?? 3 ),
				'unit'         => (string) ( $settings['grace-period-denominator'] ?? 'days' ),
				'after_expiry' => self::public_value( self::EXPIRY, $settings['grace-policy-after-expire-action'] ?? 'configure-right-away' ),
			),
			'methods'       => array(
				'enabled'        => self::enabled_methods( $settings, $methods ),
				'available'      => array_keys( $methods ),
				'needs_provider' => $providers,
			),
			'role_policies' => array_keys( $roles ),
			'warnings'      => $warnings,
		);
	}

	/**
	 * Validate one policy change and compute the public preview and affected accounts.
	 *
	 * @param string $slug     Policy write ability slug.
	 * @param array  $settings Stored global policy.
	 * @param array  $input    Requested changes after schema validation.
	 * @return array|\WP_Error
	 * @since 4.4.0
	 */
	public static function plan( string $slug, array $settings, array $input ) {
		$plan = array( 'warnings' => array() );
		switch ( $slug ) {
			case Policy_Abilities::ENFORCEMENT:
				$patch = self::enforcement_patch( $settings, $input );
				break;
			case Policy_Abilities::GRACE:
				$patch              = self::grace_patch( $settings, $input );
				$plan['warnings'][] = \__( 'User deadlines follow the existing grace-period rules when each user’s policy is refreshed.', 'wp-2fa' );
				break;
			case Policy_Abilities::EXCLUSIONS:
				$patch = self::list_patch( $settings, $input, 'excluded' );
				break;
			case Policy_Abilities::METHODS:
				$patch = self::methods_patch( $settings, $input );
				break;
			default:
				return Policy_Abilities::error( 'invalid_policy_ability', \__( 'Unknown policy ability.', 'wp-2fa' ) );
		}
		if ( \is_wp_error( $patch ) ) {
			return $patch;
		}

		$current         = $settings ? $settings : WP2FA::get_default_settings();
		$next            = array_replace( $current, $patch );
		$before          = self::report( $current );
		$after           = self::report( $next );
		$plan['changes'] = self::changes( $slug, $before, $after );
		$roles           = self::role_policies();
		if ( $roles ) {
			$plan['warnings'][] = \__( 'Role-specific policies can override this site-wide change.', 'wp-2fa' );
		}

		if ( Policy_Abilities::EXCLUSIONS === $slug ) {
			$affected = self::exclusion_targets( $current, $next );
			if ( \is_wp_error( $affected ) ) {
				return $affected;
			}
			$plan['affected_users'] = $affected;
			if ( $affected ) {
				$plan['warnings'][] = \__( 'Applying this change removes the listed users’ 2FA setup. Passkeys remain in place.', 'wp-2fa' );
			}
		}
		if ( Policy_Abilities::METHODS === $slug ) {
			$disabled             = array_diff( $before['methods']['enabled'], $after['methods']['enabled'] );
			$plan['method_usage'] = self::method_usage( $disabled, $roles );
			if ( $disabled ) {
				$plan['warnings'][] = \__( 'Enforced users whose primary method is removed from their policy will be prompted to set up 2FA again at sign-in.', 'wp-2fa' );
			}
		}

		$plan['settings'] = $next;
		return $plan;
	}

	/**
	 * Validate and map enforcement settings.
	 *
	 * @param array $settings Stored global policy.
	 * @param array $input    Requested mode and list changes.
	 * @return array|\WP_Error
	 * @since 4.4.0
	 */
	private static function enforcement_patch( array $settings, array $input ) {
		$mode = $input['mode'] ?? self::mode( $settings );
		if ( 'specific' !== $mode ) {
			if ( array_diff_key( $input, array( 'mode' => true ) ) ) {
				/* translators: %s: The requested enforcement mode. */
				return self::bad_value( 'invalid_enforcement_scope', \__( 'User and role changes require specific enforcement. Received mode "%s".', 'wp-2fa' ), $mode );
			}
			if ( ! isset( self::ENFORCEMENT[ $mode ] ) ) {
				/* translators: %s: The stored enforcement mode. */
				return self::bad_value( 'invalid_enforcement_scope', \__( 'Unsupported enforcement mode "%s".', 'wp-2fa' ), $mode );
			}
			return array(
				'enforcement-policy'   => self::ENFORCEMENT[ $mode ],
				'enforced_users'       => array(),
				'enforced_roles'       => array(),
				'superadmins-role-add' => 'no',
			);
		}

		$patch = self::list_patch( $settings, $input, 'enforced' );
		if ( \is_wp_error( $patch ) ) {
			return $patch;
		}
		$next = array_replace( $settings, $patch );
		if ( ! self::policy_list( $next, 'enforced_users' ) && ! self::policy_list( $next, 'enforced_roles' ) ) {
			return Policy_Abilities::error( 'empty_enforcement_scope', \__( 'Specific enforcement requires at least one user or role.', 'wp-2fa' ) );
		}
		return $patch + array( 'enforcement-policy' => self::ENFORCEMENT['specific'] );
	}

	/**
	 * Validate and map grace-period changes without resetting any user deadlines.
	 *
	 * @param array $settings Stored global policy.
	 * @param array $input    Requested grace-period fields.
	 * @return array|\WP_Error
	 * @since 4.4.0
	 */
	private static function grace_patch( array $settings, array $input ) {
		$patch = array();
		foreach ( array(
			'policy'       => 'grace-policy',
			'duration'     => 'grace-period',
			'unit'         => 'grace-period-denominator',
			'after_expiry' => 'grace-policy-after-expire-action',
		) as $field => $setting ) {
			if ( isset( $input[ $field ] ) ) {
				$patch[ $setting ] = $input[ $field ];
			}
		}
		if ( isset( $input['policy'] ) ) {
			$patch['grace-policy'] = self::GRACE[ $input['policy'] ];
		}
		if ( isset( $input['after_expiry'] ) ) {
			$patch['grace-policy-after-expire-action'] = self::EXPIRY[ $input['after_expiry'] ];
		}
		if ( isset( $input['duration'] ) || isset( $input['unit'] ) || 'grace_period' === ( $input['policy'] ?? '' ) ) {
			$next     = array_replace( $settings, $patch );
			$duration = (int) ( $next['grace-period'] ?? 3 );
			$unit     = $next['grace-period-denominator'] ?? 'days';
			if ( $duration < 1 || $duration > 90 ) {
				/* translators: %s: The grace period duration. */
				return self::bad_value( 'invalid_grace_duration', \__( 'Grace period duration "%s" must be between 1 and 90.', 'wp-2fa' ), (string) $duration );
			}
			if ( ! in_array( $unit, array( 'hours', 'days' ), true ) ) {
				/* translators: %s: The grace period unit. */
				return self::bad_value( 'invalid_grace_unit', \__( 'Unsupported grace period unit "%s". Specify hours or days.', 'wp-2fa' ), (string) $unit );
			}
		}
		return $patch;
	}

	/**
	 * Validate users and roles in an add/remove patch and apply it to the stored lists.
	 *
	 * @param array  $settings Stored global policy.
	 * @param array  $input    Requested user and role list changes.
	 * @param string $prefix   Policy list prefix, enforced or excluded.
	 * @return array|\WP_Error
	 * @since 4.4.0
	 */
	private static function list_patch( array $settings, array $input, string $prefix ) {
		$patch = array();
		foreach ( array( 'users', 'roles' ) as $kind ) {
			if ( ! isset( $input[ 'add_' . $kind ] ) && ! isset( $input[ 'remove_' . $kind ] ) ) {
				continue;
			}
			$changes = array();
			foreach ( array( 'add', 'remove' ) as $action ) {
				$resolved = array();
				foreach ( $input[ $action . '_' . $kind ] ?? array() as $reference ) {
					if ( 'roles' === $kind ) {
						if ( ! \wp_roles()->is_role( $reference ) ) {
							/* translators: %s: The requested role slug. */
							return self::bad_value( 'role_not_found', \__( 'Unknown role "%s".', 'wp-2fa' ), $reference );
						}
						$resolved[] = $reference;
						continue;
					}
					$value = reset( $reference );
					$user  = \get_user_by( key( $reference ), $value );
					if ( ! $user ) {
						/* translators: %s: The requested user ID, login or email address. */
						return self::bad_value( 'user_not_found', \__( 'No user matches "%s".', 'wp-2fa' ), (string) $value );
					}
					$resolved[] = $user->user_login;
				}
				$changes[ $action ] = $resolved;
			}

			$both = array_intersect( $changes['add'], $changes['remove'] );
			if ( $both ) {
				/* translators: %s: A user login or role slug. */
				return self::bad_value( 'conflicting_policy_list', \__( '"%s" appears in both the add and remove lists.', 'wp-2fa' ), reset( $both ) );
			}

			$key           = $prefix . '_' . $kind;
			$previous      = self::policy_list( $settings, $key );
			$patch[ $key ] = array_values( array_unique( array_merge( array_diff( $previous, $changes['remove'] ), $changes['add'] ) ) );
		}
		return $patch;
	}

	/**
	 * Validate changes to primary and backup methods and their SMS prerequisites.
	 *
	 * @param array $settings Stored global policy.
	 * @param array $input    Methods to enable and disable.
	 * @return array|\WP_Error
	 * @since 4.4.0
	 */
	private static function methods_patch( array $settings, array $input ) {
		$methods = self::methods();
		$enable  = $input['enable'] ?? array();
		$disable = $input['disable'] ?? array();
		$both    = array_intersect( $enable, $disable );
		if ( $both ) {
			/* translators: %s: The method identifier. */
			return self::bad_value( 'conflicting_policy_methods', \__( 'Method "%s" appears in both the enable and disable lists.', 'wp-2fa' ), reset( $both ) );
		}

		$missing = self::missing_providers();
		foreach ( array_intersect( $missing, $enable ) as $method ) {
			/* translators: %s: The SMS method identifier. */
			return self::bad_value( 'provider_not_configured', \__( 'Configure the provider for "%s" before enabling it.', 'wp-2fa' ), $method );
		}

		$patch = array();
		foreach ( $enable as $method ) {
			$key           = $methods[ $method ][0];
			$patch[ $key ] = 'backup_codes' === $method ? 'yes' : $key;
		}
		foreach ( $disable as $method ) {
			$patch[ $methods[ $method ][0] ] = false;
		}

		$next    = array_replace( $settings ? $settings : WP2FA::get_default_settings(), $patch );
		$primary = array_values(
			array_filter(
				array_diff( self::enabled_methods( $next, $methods ), $missing ),
				static function ( string $method ) use ( $methods ): bool {
					return $methods[ $method ][2];
				}
			)
		);
		if ( ! $primary ) {
			return Policy_Abilities::error( 'no_primary_method', \__( 'At least one usable primary 2FA method must stay enabled.', 'wp-2fa' ) );
		}
		if ( in_array( 'zero_setup_email', $primary, true ) && count( $primary ) > 1 ) {
			/* translators: %s: Comma-separated methods incompatible with zero_setup_email. */
			return self::bad_value( 'incompatible_policy_methods', \__( '"zero_setup_email" cannot be enabled alongside another primary method. The conflicting methods are "%s".', 'wp-2fa' ), implode( ', ', array_diff( $primary, array( 'zero_setup_email' ) ) ) );
		}

		return $patch;
	}

	/**
	 * Validate newly added exclusions and collect the accounts whose setup would be removed.
	 *
	 * @param array $before Prior policy settings.
	 * @param array $after  Planned policy settings.
	 * @return array|\WP_Error
	 * @since 4.4.0
	 */
	public static function exclusion_targets( array $before, array $after ) {
		$prior_logins = self::policy_list( $before, 'excluded_users' );
		$prior_roles  = self::policy_list( $before, 'excluded_roles' );
		$logins       = array_values( array_diff( self::policy_list( $after, 'excluded_users' ), $prior_logins ) );
		$roles        = array_values( array_diff( self::policy_list( $after, 'excluded_roles' ), $prior_roles ) );
		foreach ( $roles as $slug ) {
			$role = \get_role( $slug );
			if ( in_array( $slug, \wp_get_current_user()->roles, true ) || 'administrator' === $slug || ( $role && $role->has_cap( 'manage_options' ) ) ) {
				return self::protected_exclusion();
			}
		}

		$users = $logins ? \get_users( array( 'login__in' => $logins ) ) : array();
		if ( $roles ) {
			$users = array_merge( $users, \get_users( array( 'role__in' => $roles ) ) );
		}

		$result = array();
		foreach ( $users as $user ) {
			if ( self::exclusion_account_protected( $user ) ) {
				return self::protected_exclusion();
			}
			if ( in_array( $user->user_login, $prior_logins, true ) || array_intersect( $user->roles, $prior_roles ) ) {
				continue;
			}
			if ( ! User_Helper::current_user_can_manage_2fa_for( $user->ID ) ) {
				return Policy_Abilities::error( 'not_permitted', \__( 'The requested exclusions include an account whose 2FA you cannot manage.', 'wp-2fa' ), 403 );
			}
			$result[ $user->ID ] = array(
				'user_id'    => (int) $user->ID,
				'user_login' => $user->user_login,
			);
		}
		ksort( $result );
		return array_values( $result );
	}

	/**
	 * Protect the requester and accounts with administrative privileges.
	 *
	 * @param \WP_User $user Target account.
	 * @return bool Whether the account is protected from exclusion.
	 */
	public static function exclusion_account_protected( \WP_User $user ): bool {
		return \get_current_user_id() === $user->ID || in_array( 'administrator', $user->roles, true ) || \user_can( $user, 'manage_options' );
	}

	/** @return \WP_Error Refusal to add a protected exclusion. */
	private static function protected_exclusion(): \WP_Error {
		return Policy_Abilities::error( 'protected_exclusion', \__( 'This ability cannot exclude your account, any of your roles, or accounts and roles with administrative privileges.', 'wp-2fa' ), 403 );
	}

	/**
	 * Check an account against an explicitly supplied site-wide exclusion policy.
	 *
	 * @param \WP_User $user     Account being checked.
	 * @param array    $settings Saved global policy.
	 * @return bool
	 * @since 4.4.0
	 */
	public static function matches_exclusions( \WP_User $user, array $settings ): bool {
		return in_array( $user->user_login, self::policy_list( $settings, 'excluded_users' ), true ) || (bool) array_intersect( $user->roles, self::policy_list( $settings, 'excluded_roles' ) );
	}

	/**
	 * Count configured users who will lose a method under the new global policy.
	 *
	 * @param string[] $disabled Public method names being disabled.
	 * @param array    $roles    Stored per-role policies.
	 * @return array
	 * @since 4.4.0
	 */
	private static function method_usage( array $disabled, array $roles ): array {
		$methods = self::methods();
		$usage   = array();
		foreach ( $disabled as $method ) {
			list( $key, $slug, $primary ) = $methods[ $method ];
			$meta_key                     = User_Helper::ENABLED_METHODS_META_KEY;
			if ( ! $primary ) {
				$meta_key = 'backup_codes' === $method ? Backup_Codes::BACKUP_CODES_META_KEY : User_Helper::USER_BACKUP_EMAIL;
			}
			$query = $primary
				? array(
					'meta_key'   => $meta_key,
					'meta_value' => $slug,
				)
				: array( 'meta_key' => $meta_key );
			$count = 0;
			foreach ( \get_users( $query ) as $user ) {
				$overridden = $roles && User_Helper::without_policy_refresh(
					static function () use ( $user, $roles, $key ): bool {
						return ! empty( $roles[ User_Helper::get_user_role( $user ) ][ $key ] );
					},
					$user
				);
				if ( $overridden || ! \get_user_meta( $user->ID, $meta_key, true ) ) {
					continue;
				}
				++$count;
			}
			$usage[] = array(
				'method' => $method,
				'users'  => $count,
			);
		}
		return $usage;
	}

	/**
	 * Return the portion of the public policy report changed by the operation.
	 *
	 * @param string $slug   Policy write ability slug.
	 * @param array  $before Prior policy report.
	 * @param array  $after  Planned policy report.
	 * @return array
	 * @since 4.4.0
	 */
	private static function changes( string $slug, array $before, array $after ): array {
		$sections = array(
			Policy_Abilities::ENFORCEMENT => 'enforcement',
			Policy_Abilities::GRACE       => 'grace_period',
			Policy_Abilities::EXCLUSIONS  => 'exclusions',
			Policy_Abilities::METHODS     => 'methods',
		);
		$section  = $sections[ $slug ];
		$changes  = array();
		foreach ( $after[ $section ] as $field => $value ) {
			if ( $before[ $section ][ $field ] !== $value ) {
				$changes[] = array(
					'field'  => $section . '.' . $field,
					'before' => $before[ $section ][ $field ],
					'after'  => $value,
				);
			}
		}
		return $changes;
	}

	/**
	 * List enabled method names from stored policy flags.
	 *
	 * @param array $settings Stored global policy.
	 * @param array $methods  Public method names and settings keys.
	 * @return string[]
	 * @since 4.4.0
	 */
	private static function enabled_methods( array $settings, array $methods ): array {
		$enabled = array();
		foreach ( $methods as $method => list( $key ) ) {
			$value = $settings[ $key ] ?? false;
			if ( $key === $value || Settings_Utils::string_to_bool( $value ) ) {
				$enabled[] = $method;
			}
		}
		return $enabled;
	}

	/**
	 * List SMS methods that require local provider configuration.
	 *
	 * @return string[]
	 * @since 4.4.0
	 */
	private static function missing_providers(): array {
		$missing = array();
		return $missing;
	}

	/**
	 * Return configured role policies for roles that still exist.
	 *
	 * @return array
	 * @since 4.4.0
	 */
	public static function role_policies(): array {
		$roles = array();
		return $roles;
	}

	/**
	 * Read the enforcement mode, including the legacy named-user mode.
	 *
	 * @param array $settings Stored global policy.
	 * @return string
	 * @since 4.4.0
	 */
	private static function mode( array $settings ): string {
		$mode = $settings['enforcement-policy'] ?? self::ENFORCEMENT['none'];
		return 'certain-users-only' === $mode ? 'specific' : self::public_value( self::ENFORCEMENT, $mode );
	}

	/**
	 * Translate a storage value while preserving unrecognized legacy values in reports.
	 *
	 * @param array $map   Public values indexed to their storage representation.
	 * @param mixed $value Stored value.
	 * @return string
	 * @since 4.4.0
	 */
	private static function public_value( array $map, $value ): string {
		$key = array_search( $value, $map, true );
		return false === $key ? (string) $value : $key;
	}

	/**
	 * Read a policy list in either supported storage format.
	 *
	 * @param array  $settings Stored global policy.
	 * @param string $key      User or role list key.
	 * @return string[]
	 * @since 4.4.0
	 */
	private static function policy_list( array $settings, string $key ): array {
		return Settings_Page_Policies::normalize_policy_list( $settings[ $key ] ?? array() );
	}

	/**
	 * Create a validation error that identifies the offending input value.
	 *
	 * @param string $code    Error code without the WP 2FA prefix.
	 * @param string $message Localized message containing one %s placeholder.
	 * @param string $value   Value rejected by validation.
	 * @return \WP_Error
	 * @since 4.4.0
	 */
	private static function bad_value( string $code, string $message, string $value ): \WP_Error {
		return Policy_Abilities::error( $code, sprintf( $message, $value ) );
	}
}
