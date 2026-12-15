<?php
/**
 * Site-wide policy management through the WordPress Abilities API.
 *
 * @package WP2FA\Abilities
 */

namespace WP2FA\Abilities;

use WP2FA\Admin\SettingsPages\Settings_Page_Policies;
use WP2FA\Admin\Helpers\User_Helper;
use WP2FA\Methods\Passkeys;
use WP2FA\WP2FA;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the policy contract and manages preview confirmations.
 *
 * @since 4.4.0
 */
final class Policy_Abilities {
	public const READ        = 'get-2fa-policy';
	public const ENFORCEMENT = 'set-2fa-enforcement';
	public const GRACE       = 'set-2fa-grace-period';
	public const EXCLUSIONS  = 'set-2fa-exclusions';
	public const METHODS     = 'set-2fa-methods';
	public const WRITES      = array( self::ENFORCEMENT, self::GRACE, self::EXCLUSIONS, self::METHODS );

	/**
	 * Check whether a slug belongs to the site-wide policy abilities.
	 *
	 * @param string $slug Ability slug without its namespace.
	 * @return bool
	 * @since 4.4.0
	 */
	public static function is_policy( string $slug ): bool {
		return self::READ === $slug || in_array( $slug, self::WRITES, true );
	}

	/**
	 * List the site-wide policy abilities available in this edition.
	 *
	 * @return array<string,string> Labels by slug.
	 * @since 4.4.0
	 */
	public static function labels(): array {
		if ( \is_multisite() ) {
			return array();
		}
		$labels = array( self::READ => \__( 'Get the site-wide 2FA policy', 'wp-2fa' ) );
		return $labels;
	}

	/**
	 * Describe the operation and its confirmation requirements to clients.
	 *
	 * @param string $slug Ability slug without its namespace.
	 * @return string
	 * @since 4.4.0
	 */
	public static function description( string $slug ): string {
		if ( self::READ === $slug ) {
			return \__( 'Read the site-wide enforcement, exclusions, grace period and 2FA methods. The response lists roles with their own policies.', 'wp-2fa' );
		}
		$details = array(
			self::ENFORCEMENT => \__( 'Set enforcement to all, specific users or roles, or none.', 'wp-2fa' ),
			self::GRACE       => \__( 'Set immediate enrollment or a grace period and its expiry action. The existing policy refresh process handles user deadlines.', 'wp-2fa' ),
			self::EXCLUSIONS  => \__( 'Add or remove users and roles excluded from 2FA. Newly excluded accounts lose their existing 2FA setup.', 'wp-2fa' ),
			self::METHODS     => \__( 'Enable or disable site-wide 2FA methods. SMS methods require a configured provider.', 'wp-2fa' ),
		);
		return $details[ $slug ] . ' ' . \__( 'Ask the administrator to review and approve the preview at approval_url in wp-admin. After approval, send the same inputs with dry_run false and the confirmation token.', 'wp-2fa' );
	}

	/**
	 * Describe the fields accepted by WordPress and MCP clients.
	 *
	 * @param string $slug Ability slug without its namespace.
	 * @return array JSON schema, empty for an ability with no input.
	 * @since 4.4.0
	 */
	public static function input_schema( string $slug ): array {
		if ( self::READ === $slug ) {
			return array();
		}

		$text   = array(
			'type'      => 'string',
			'minLength' => 1,
		);
		$list   = array(
			'type'     => 'array',
			'minItems' => 1,
		);
		$fields = array(
			'dry_run'            => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'confirmation_token' => array(
				'type'      => 'string',
				'minLength' => 32,
				'maxLength' => 32,
			),
		);
		if ( self::ENFORCEMENT === $slug || self::EXCLUSIONS === $slug ) {
			$user    = self::object(
				array(
					'id'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'login' => $text + array( 'maxLength' => 60 ),
					'email' => $text + array(
						'format'    => 'email',
						'maxLength' => 100,
					),
				)
			) + array(
				'minProperties' => 1,
				'maxProperties' => 1,
			);
			$lists   = array(
				'add_users'    => $list + array( 'items' => $user ),
				'remove_users' => $list + array( 'items' => $user ),
				'add_roles'    => $list + array( 'items' => $text + array( 'maxLength' => 100 ) ),
				'remove_roles' => $list + array( 'items' => $text + array( 'maxLength' => 100 ) ),
			);
			$fields += $lists;
			if ( self::ENFORCEMENT === $slug ) {
				$fields['mode'] = $text + array( 'enum' => array_keys( Policy_Configuration::ENFORCEMENT ) );
			}
		} elseif ( self::GRACE === $slug ) {
			$fields += array(
				'policy'       => $text + array( 'enum' => array_keys( Policy_Configuration::GRACE ) ),
				'duration'     => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 90,
				),
				'unit'         => $text + array( 'enum' => array( 'hours', 'days' ) ),
				'after_expiry' => $text + array( 'enum' => array_keys( Policy_Configuration::EXPIRY ) ),
			);
		} else {
			$methods = $list + array( 'items' => $text + array( 'enum' => array_keys( Policy_Configuration::methods() ) ) );
			$fields += array(
				'enable'  => $methods,
				'disable' => $methods,
			);
		}
		return self::object( $fields );
	}

	/**
	 * Describe the policy report or a planned and applied change.
	 *
	 * @param string $slug Ability slug without its namespace.
	 * @return array WordPress output schema.
	 * @since 4.4.0
	 */
	public static function output_schema( string $slug ): array {
		$text = array( 'type' => 'string' );
		$int  = array( 'type' => 'integer' );
		$list = array(
			'type'  => 'array',
			'items' => $text,
		);
		if ( self::READ === $slug ) {
			$fields = array(
				'enforcement'   => self::object(
					array(
						'mode'  => $text,
						'users' => $list,
						'roles' => $list,
					),
					array( 'mode', 'users', 'roles' )
				),
				'exclusions'    => self::object(
					array(
						'users' => $list,
						'roles' => $list,
					),
					array( 'users', 'roles' )
				),
				'grace_period'  => self::object(
					array(
						'policy'       => $text,
						'duration'     => $int,
						'unit'         => $text,
						'after_expiry' => $text,
					),
					array( 'policy', 'duration', 'unit', 'after_expiry' )
				),
				'methods'       => self::object(
					array(
						'enabled'        => $list,
						'available'      => $list,
						'needs_provider' => $list,
					),
					array( 'enabled', 'available', 'needs_provider' )
				),
				'role_policies' => $list,
				'warnings'      => $list,
			);
			return self::object( $fields, array_keys( $fields ) );
		}

		$fields = array(
			'dry_run'            => array( 'type' => 'boolean' ),
			'changes'            => array(
				'type'  => 'array',
				'items' => self::object(
					array(
						'field'  => $text,
						'before' => array(
							'type'  => array( 'string', 'integer', 'boolean', 'array' ),
							'items' => $text,
						),
						'after'  => array(
							'type'  => array( 'string', 'integer', 'boolean', 'array' ),
							'items' => $text,
						),
					),
					array( 'field', 'before', 'after' )
				),
			),
			'warnings'           => $list,
			'affected_users'     => array(
				'type'  => 'array',
				'items' => self::object(
					array(
						'user_id'    => $int,
						'user_login' => $text,
					),
					array( 'user_id', 'user_login' )
				),
			),
			'method_usage'       => array(
				'type'  => 'array',
				'items' => self::object(
					array(
						'method' => $text,
						'users'  => $int,
					),
					array( 'method', 'users' )
				),
			),
			'confirmation_token' => $text,
			'approval_url'       => $text,
			'token_expires_at'   => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
			'log_reference'      => $text,
		);
		return self::object( $fields, array( 'dry_run', 'changes', 'warnings', 'log_reference' ) );
	}

	/**
	 * Run a registered policy ability after WordPress checks its input.
	 *
	 * @param string $slug  Ability slug without its namespace.
	 * @param array  $input Schema-validated input.
	 * @return array|\WP_Error Report, preview, result or error.
	 * @since 4.4.0
	 */
	public static function run( string $slug, array $input ) {
		$control = self::READ === $slug ? 'read' : 'write';
		$name    = 'wp-2fa/' . $slug;
		if ( ! isset( self::labels()[ $slug ] ) || ! Abilities::settings_controls()[ $control ] || ! Abilities::permitted( $name ) ) {
			return self::error( 'not_permitted', \__( 'You cannot run this ability.', 'wp-2fa' ), 403 );
		}
		if ( self::READ === $slug ) {
			$result = Policy_Configuration::report( Policy_Configuration::stored() );
			Ability_Store::audit( $name, 'read' );
			return $result;
		}

		$dry_run = $input['dry_run'] ?? true;
		$token   = $input['confirmation_token'] ?? '';
		unset( $input['dry_run'], $input['confirmation_token'] );
		if ( ! $input ) {
			return self::error( 'missing_policy_changes', \__( 'Provide at least one policy field to change.', 'wp-2fa' ) );
		}
		ksort( $input );

		if ( $dry_run ) {
			return self::change( $slug, $input, true, '' );
		}
		if ( '' === $token ) {
			return self::error( 'confirmation_required', \__( 'Preview the policy change before applying it.', 'wp-2fa' ), 428 );
		}
		return Ability_Store::with_policy_lock(
			static function () use ( $slug, $input, $token ) {
				return self::change( $slug, $input, false, $token );
			}
		);
	}

	/**
	 * Preview or apply a requested change against the currently stored settings.
	 *
	 * @param string $slug    Ability slug without its namespace.
	 * @param array  $input   Requested policy fields.
	 * @param bool   $dry_run Whether this call only previews the change.
	 * @param string $token   Confirmation token for an apply request.
	 * @return array|\WP_Error
	 * @since 4.4.0
	 */
	private static function change( string $slug, array $input, bool $dry_run, string $token ) {
		$name     = 'wp-2fa/' . $slug;
		$original = Policy_Configuration::stored();
		$plan     = Policy_Configuration::plan( $slug, $original, $input );
		if ( \is_wp_error( $plan ) ) {
			return $plan;
		}
		$settings = $plan['settings'];
		unset( $plan['settings'] );
		$fields = array_column( $plan['changes'], 'field' );
		if ( $fields && WP2FA::ensure_primary_method_in_settings( $settings ) !== $settings ) {
			return self::error( 'no_primary_method', \__( 'At least one usable primary 2FA method must stay enabled.', 'wp-2fa' ) );
		}
		$hash   = hash( 'sha256', serialize( array( \get_current_user_id(), Abilities::application_password_id(), \get_current_blog_id(), $name, $input, $original, $settings, $plan, Policy_Configuration::role_policies() ) ) );
		$result = array( 'dry_run' => $dry_run ) + $plan;
		if ( $dry_run ) {
			if ( $fields ) {
				$approval = Ability_Store::preview( $hash, self::labels()[ $slug ], $plan );
				if ( \is_wp_error( $approval ) ) {
					return $approval;
				}
				$result += $approval;
			}
			$result['log_reference'] = Ability_Store::audit( $name, 'preview', array( 'fields' => $fields ) );
			return $result;
		}

		$review_id                 = hash( 'sha256', $token );
		$key                       = 'confirm_' . $review_id;
		$record                    = (string) Ability_Store::get( $key );
		list( $expiry, $expected ) = array_pad( explode( ':', $record, 3 ), 2, '' );
		if ( ! $fields || (int) $expiry <= time() || ! hash_equals( $expected, $hash ) ) {
			return self::invalid_confirmation();
		}
		if ( ! Ability_Store::approved( $review_id, $record ) ) {
			return self::error( 'approval_required', \__( 'An administrator must approve this preview in wp-admin before applying it.', 'wp-2fa' ), 428 );
		}

		$saved = Settings_Page_Policies::save_policy(
			$settings,
			false,
			static function ( array $filtered ) use ( $settings, $original, $key, $record, $expiry, $name, $fields, $slug, $plan ) {
				$passkeys = Passkeys::POLICY_SETTINGS_NAME;
				if ( empty( $filtered[ $passkeys ] ) === empty( $settings[ $passkeys ] ) ) {
					// The Passkeys save hook normalizes its flag even for unrelated changes.
					if ( array_key_exists( $passkeys, $settings ) ) {
						$filtered[ $passkeys ] = $settings[ $passkeys ];
					} else {
						unset( $filtered[ $passkeys ] );
					}
				}
				if ( $filtered !== $settings ) {
					return self::error( 'policy_filter_changed', \__( 'A policy save filter would change settings outside the confirmed plan.', 'wp-2fa' ), 409 );
				}
				if ( self::EXCLUSIONS === $slug ) {
					$affected = Policy_Configuration::exclusion_targets( $original, $filtered );
					if ( \is_wp_error( $affected ) ) {
						return $affected;
					}
					if ( $affected !== $plan['affected_users'] ) {
						return self::invalid_confirmation();
					}
				}
				if ( Policy_Configuration::stored() !== $original || (int) $expiry <= time() || ! Ability_Store::consume( $key, $record ) ) {
					return self::invalid_confirmation();
				}
				if ( '' === Ability_Store::audit( $name, 'confirmed', array( 'fields' => $fields ) ) ) {
					return self::error( 'internal_error', \__( 'Could not record the confirmation. Preview the change again.', 'wp-2fa' ), 500 );
				}
				return $filtered;
			}
		);
		if ( \is_wp_error( $saved ) ) {
			return $saved;
		}
		foreach ( $plan['affected_users'] ?? array() as $user ) {
			$account = \get_userdata( $user['user_id'] );
			if ( $account && ! Policy_Configuration::exclusion_account_protected( $account ) && User_Helper::current_user_can_manage_2fa_for( $account->ID ) && Policy_Configuration::matches_exclusions( $account, $saved ) ) {
				User_Helper::remove_2fa_for_user( $account );
			}
		}
		$result['log_reference'] = Ability_Store::audit( $name, 'apply', array( 'fields' => $fields ) );
		return $result;
	}

	/**
	 * Return the error for a stale, expired or reused preview.
	 *
	 * @return \WP_Error
	 * @since 4.4.0
	 */
	private static function invalid_confirmation(): \WP_Error {
		return self::error( 'confirmation_invalid', \__( 'This preview expired, was already applied or no longer matches. Preview the change again.', 'wp-2fa' ), 409 );
	}

	/**
	 * Define an object with only the declared fields.
	 *
	 * @param array    $properties Property schemas.
	 * @param string[] $required   Required fields.
	 * @return array
	 * @since 4.4.0
	 */
	private static function object( array $properties, array $required = array() ): array {
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		);
	}

	/**
	 * Build a namespaced error suitable for REST and MCP.
	 *
	 * @param string $code    Error code without the WP 2FA prefix.
	 * @param string $message Error describing the rejected request.
	 * @param int    $status  HTTP status for REST.
	 * @return \WP_Error
	 * @since 4.4.0
	 */
	public static function error( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( 'wp_2fa_' . $code, $message, array( 'status' => $status ) );
	}
}
