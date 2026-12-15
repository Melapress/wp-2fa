<?php
/**
 * Shared WordPress ability validation and audit handling.
 *
 * @package WP2FA\Abilities
 */

namespace WP2FA\Abilities;

defined( 'ABSPATH' ) && class_exists( '\WP_Ability' ) || exit;

/**
 * Standard WordPress ability with WP 2FA target validation.
 *
 * @since 4.4.0
 */
final class User_Ability extends \WP_Ability {
	/**
	 * Resolve discovery visibility for the current caller.
	 *
	 * The registry may be initialized before the request authenticates.
	 *
	 * @return array<string, mixed> Metadata with caller-specific exposure flags.
	 * @since 4.4.0
	 */
	public function get_meta(): array {
		$meta = parent::get_meta();
		if ( ( ! empty( $meta['show_in_rest'] ) || ! empty( $meta['public'] ) || ! empty( $meta['mcp']['public'] ) )
			&& ! Abilities::permitted( $this->get_name() ) ) {
			$meta['show_in_rest'] = false;
			$meta['public']       = false;
			$meta['mcp']['public'] = false;
		}
		return $meta;
	}

	/**
	 * Apply the same visibility to clients that read a single metadata item.
	 *
	 * @param string $key           Metadata key.
	 * @param mixed  $default_value Value to return when the key is absent.
	 * @return mixed
	 * @since 4.4.0
	 */
	public function get_meta_item( string $key, $default_value = null ) {
		if ( in_array( $key, array( 'show_in_rest', 'public', 'mcp' ), true ) ) {
			$meta = $this->get_meta();
			return array_key_exists( $key, $meta ) ? $meta[ $key ] : $default_value;
		}

		return parent::get_meta_item( $key, $default_value );
	}

	/**
	 * Validate the target after core validates its types.
	 *
	 * @param mixed $input Raw ability input received by WordPress.
	 *
	 * @return true|\WP_Error True when the input is valid, or the validation error.
	 *
	 * @since 4.4.0
	 */
	public function validate_input( $input = null ) {
		$valid = parent::validate_input( $input );
		if ( true === $valid && ! Policy_Abilities::is_policy( substr( $this->get_name(), strlen( 'wp-2fa/' ) ) ) ) {
			$input = \rest_sanitize_value_from_schema( $input, $this->get_input_schema() );
			$valid = \is_wp_error( $input ) ? $input : Abilities::validate_target( $input, $this->get_name() );
		}

		if ( \is_wp_error( $valid ) ) {
			Ability_Store::audit_rejection( $this->get_name(), $valid->get_error_code() );
		}

		return $valid;
	}

	/**
	 * Audit failures returned by the operation.
	 *
	 * @param mixed $input Validated input passed to the operation callback.
	 *
	 * @return mixed|\WP_Error The callback result or its error.
	 *
	 * @since 4.4.0
	 */
	protected function do_execute( $input = null ) {
		$result = parent::do_execute( $input );
		if ( \is_wp_error( $result ) ) {
			Ability_Store::audit_rejection( $this->get_name(), $result->get_error_code() );
		}
		return $result;
	}
}
