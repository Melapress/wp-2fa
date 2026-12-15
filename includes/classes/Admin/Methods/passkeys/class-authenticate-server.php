<?php
/**
 * Responsible for the API endpoints
 *
 * @package    wp-2fa
 * @since 3.0.0
 * @copyright  2026 Melapress
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 * @link       https://wordpress.org/plugins/wp-2fa/
 */

declare(strict_types=1);

namespace WP2FA\Passkeys;

use WP2FA\Methods\Passkeys\Web_Authn;

/**
 * Authentication Server.
 */
if ( ! class_exists( '\WP2FA\Passkeys\Authentication_Server' ) ) {

	/**
	 * Web Authentication Server
	 *
	 * @since 3.0.0
	 */
	class Authentication_Server {

		/**
		 * Read the credential ID from a well-formed public sign-in assertion.
		 *
		 * @param mixed $assertion Assertion submitted by the browser.
		 * @return string|null The normalised credential ID, or null for malformed input.
		 *
		 * @since 4.4.0
		 */
		public static function signin_assertion_credential_id( $assertion ): ?string {
			if ( ! is_array( $assertion ) || ! is_array( $assertion['response'] ?? null ) ) {
				return null;
			}

			$fields = array(
				$assertion['rawId'] ?? null,
				$assertion['response']['clientDataJSON'] ?? null,
				$assertion['response']['authenticatorData'] ?? null,
				$assertion['response']['signature'] ?? null,
			);
			foreach ( $fields as $field ) {
				if ( ! is_string( $field ) || ! preg_match( '/^[A-Za-z0-9_-]+={0,2}$/D', $field ) ) {
					return null;
				}
			}

			try {
				$credential_id = Web_Authn::get_raw_credential_id( $assertion['rawId'] );
				return null === Source_Repository::credential_fingerprint( $credential_id ) ? null : $credential_id;
			} catch ( \Throwable $error ) {
				return null;
			}
		}

		/**
		 * Create Attestation Request for registration.
		 *
		 * @param \WP_User    $user - Current User.
		 * @param string|null $challenge - Challenge string.
		 * @param bool        $is_usb - Is USB authenticator.
		 *
		 * @return PublicKeyCredentialCreationOptions
		 *
		 * @since 3.0.0
		 * @since 4.4.0 Store a registration challenge that either transport can consume atomically.
		 */
		public static function create_attestation_request( \WP_User $user, ?string $challenge = null, bool $is_usb = false ) {

			// $fingerprint = base64_encode( self::generate_fingerprint() );

			// $minutes = intval( 5 );

			// $date        = ( new \DateTime() )->add( new \DateInterval( 'PT' . $minutes . 'M' ) );
			// $expire_date = $date->format( 'Y-m-d H:i:s' );

			$challenge = base64_encode( random_bytes( 32 ) );

			if ( ! self::store_registration_challenge( (int) $user->ID, $challenge ) ) {
				throw new \RuntimeException( 'Unable to store passkey registration challenge.' );
			}
			\delete_user_meta( $user->ID, WP_2FA_PREFIX . 'passkey_challenge' );

			$user_id = (string) \get_current_user_id();

			$first_name = get_user_meta( $user_id, 'first_name', true );
			$last_name  = get_user_meta( $user_id, 'last_name', true );

			$full_name = trim( $first_name . ' ' . $last_name );

			if ( empty( $full_name ) ) {
				$full_name = get_the_author_meta( 'user_email', $user_id );
			}

			$username = trim( $full_name );

			$options = array(
				'challenge'        => $challenge,
				'rp'               => array(
					'id'   => Web_Authn::get_relying_party_id(),
					'name' => Web_Authn::get_relying_party_id(),
				),
				'user'             => array(
					'id'          => base64_encode( $user_id ),
					'name'        => $username,
					'displayName' => $username,
				),
				'pubKeyCredParams' => array(
					array(
						'type' => 'public-key',
						'alg'  => -7,
					),
					array(
						'type' => 'public-key',
						'alg'  => -257,
					),
				),
				'attestation'      => 'none',
				'extensions'       => array(
					'credProps' => true,
				),
				'timeout'          => intval( 5 ) * 60 * 1000,

			// 'authenticatorSelection' => array(
			// 'residentKey'      => 'discouraged',
			// 'requiredResidentKey' => false,
			// 'userVerification' => 'required',
			// 'authenticatorAttachment' => 'cross-platform',

			// ),
			);

			if ( $is_usb ) {
				$options['authenticatorSelection'] = array(
					'authenticatorAttachment' => 'cross-platform',
					'residentKey'             => 'discouraged',
					'userVerification'        => 'required',
				);
			} else {
				$options['authenticatorSelection'] = array(
					'authenticatorAttachment' => 'platform',
					'residentKey'             => 'required',
					'userVerification'        => 'required',
				);
			}
			// $options['authenticatorSelection'] = array(

			// 'residentKey'      => 'required',
			// 'residentKey'      => 'discouraged',
			// 'userVerification' => 'required',
			// 'authenticatorAttachment' => 'cross-platform',
			// );

			$exclude_credentials = array();
			foreach ( Source_Repository::find_all_for_user( $user ) as $public_key_credential ) {
				$id = $public_key_credential['credential_id'];
				if ( is_string( $id ) && Source_Repository::matches_credential_fingerprint( $id, $public_key_credential['fingerprint'] ) ) {
					$exclude_credentials[] = array(
						'type' => 'public-key',
						'id'   => $id,
					);
				}
			}
			if ( $exclude_credentials ) {
				$options['excludeCredentials'] = $exclude_credentials;
			}

			return $options;
		}

		/**
		 * Name the database-backed transient and its expiration.
		 *
		 * @param int $user_id Credential owner.
		 * @return string[]
		 *
		 * @since 4.4.0
		 */
		private static function registration_option_names( int $user_id ): array {
			$key = Source_Repository::REGISTRATION_CHALLENGE_PREFIX . $user_id;
			return array( '_transient_' . $key, '_transient_timeout_' . $key );
		}

		/**
		 * Replace the user's registration challenge and expiration in one write.
		 *
		 * Store the transient in the database even when a persistent cache is active.
		 * WordPress can expire these rows and both transports use a conditional SQL claim.
		 *
		 * @param int    $user_id   Credential owner.
		 * @param string $challenge Issued challenge.
		 * @return bool Whether both rows were stored.
		 *
		 * @since 4.4.0
		 */
		private static function store_registration_challenge( int $user_id, string $challenge ): bool {
			global $wpdb;

			list( $key, $expiry ) = self::registration_option_names( $user_id );
			$now = time();
			// WordPress skips database transient cleanup when an external cache is active.
			if ( \wp_using_ext_object_cache() ) {
				$prefix = $wpdb->esc_like( '_transient_timeout_' . Source_Repository::REGISTRATION_CHALLENGE_PREFIX ) . '%';
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Expire database-backed registration transients.
					$wpdb->prepare(
						"DELETE challenge, expiry FROM {$wpdb->options} AS expiry
						INNER JOIN {$wpdb->options} AS challenge ON challenge.option_name = REPLACE(expiry.option_name, '_transient_timeout_', '_transient_')
						WHERE expiry.option_name LIKE %s AND CAST(expiry.option_value AS UNSIGNED) <= %d",
						$prefix,
						$now
					)
				);
			}

			$written = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write both transient rows together.
				$wpdb->prepare(
					"REPLACE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no'), (%s, %d, 'no')",
					$key,
					$challenge,
					$expiry,
					$now + 5 * MINUTE_IN_SECONDS
				)
			);
			return false !== $written;
		}

		/**
		 * Read an unexpired registration challenge on the site's writer.
		 *
		 * @param int $user_id Credential owner.
		 * @return string|null Current challenge, or null if unavailable.
		 *
		 * @since 4.4.0
		 */
		public static function get_registration_challenge( int $user_id ): ?string {
			global $wpdb;

			Source_Repository::send_registration_reads_to_writer();
			list( $key, $expiry ) = self::registration_option_names( $user_id );
			$challenge = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the record used by the conditional claim.
				$wpdb->prepare(
					"SELECT challenge.option_value FROM {$wpdb->options} AS challenge
					INNER JOIN {$wpdb->options} AS expiry ON expiry.option_name = %s
				WHERE challenge.option_name = %s AND CAST(expiry.option_value AS UNSIGNED) > %d FOR UPDATE",
					$expiry,
					$key,
					time()
				)
			);
			return is_string( $challenge ) && '' !== $challenge ? $challenge : null;
		}

		/**
		 * Claim the same challenge that was verified, once and before registration.
		 *
		 * @param int    $user_id   Credential owner.
		 * @param string $challenge Verified challenge.
		 * @return bool Whether this request consumed the active challenge.
		 *
		 * @since 4.4.0
		 */
		public static function consume_registration_challenge( int $user_id, string $challenge ): bool {
			global $wpdb;

			list( $key, $expiry ) = self::registration_option_names( $user_id );
			$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete only the validated challenge, including its expiration.
				$wpdb->prepare(
					"DELETE challenge, expiry FROM {$wpdb->options} AS challenge
					INNER JOIN {$wpdb->options} AS expiry ON expiry.option_name = %s
					WHERE challenge.option_name = %s AND BINARY challenge.option_value = %s AND CAST(expiry.option_value AS UNSIGNED) > %d",
					$expiry,
					$key,
					$challenge,
					time()
				)
			);
			return 2 === $deleted;
		}

		/**
		 * Generates the finger print for authentication
		 *
		 * @return string
		 *
		 * @since 3.0.0
		 */
		private static function generate_fingerprint() {

			$user_agent      = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? 'unknown' ) );
			$ip_address      = self::get_ip_address() ?? 'unknown';
			$accept_language = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'unknown' ) );
			$accept_encoding = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? 'unknown' ) );

			$fingerprint_data = $user_agent . '|' . $ip_address . '|' . $accept_language . '|' . $accept_encoding;

			$fingerprint_hash = hash( 'sha256', $fingerprint_data );

			return $fingerprint_hash;
		}

		/**
		 * Collects the ip address of the user
		 *
		 * @return string
		 *
		 * @since 3.0.0
		 */
		public static function get_ip_address() {
			if ( ! empty( $_SERVER['HTTP_CLIENT_IP'] ) ) {
				$ip = \sanitize_text_field( \wp_unslash( $_SERVER['HTTP_CLIENT_IP'] ) );
			} elseif ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$ip = \rest_is_ip_address( trim( current( preg_split( '/,/', \sanitize_text_field( \wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) ) ) );
			} else {
				$ip = \sanitize_text_field( \wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
			}

			return (string) $ip;
		}
	}
}
