<?php
/**
 * Responsible for the register API endpoints
 *
 * @package    wp-2fa
 * @since 3.0.0
 * @copyright  2026 Melapress
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 * @link       https://wordpress.org/plugins/wp-2fa/
 */

declare(strict_types=1);

namespace WP2FA\Passkeys;

use WP2FA\Admin\Helpers\User_Helper;
use WP2FA\Methods\Passkeys;
use WP2FA\Methods\Passkeys\Web_Authn;
use WP2FA\WP2FA;

defined( 'ABSPATH' ) || exit; // Exit if accessed directly.

/**
 * Public Key Credential Source Repository.
 *
 * @since 4.3.0
 */
class Source_Repository {

	/**
	 * Meta key prefix.
	 *
	 * @since 4.3.0
	 */
	public const PASSKEYS_META = WP_2FA_PREFIX . 'passkey_';

	/**
	 * A short-lived registration challenge, stored outside credential meta.
	 *
	 * @since 4.3.0
	 */
	public const REGISTRATION_CHALLENGE_PREFIX = WP_2FA_PREFIX . 'passkey_registration_challenge_';

	/**
	 * Maximum raw credential ID size supported by WebAuthn.
	 *
	 * @since 4.4.0
	 */
	public const MAX_CREDENTIAL_ID_BYTES = 1023;

	/**
	 * Options used by earlier builds to reserve a credential ID.
	 *
	 * @since 4.4.0
	 */
	public const REGISTRATION_LOCK_PREFIX = WP_2FA_PREFIX . 'passkey_registration_lock_';

	/**
	 * Route registration reads to the primary when a database drop-in splits reads and writes.
	 *
	 * @return void
	 *
	 * @internal
	 * @since 4.4.0
	 */
	public static function send_registration_reads_to_writer(): void {
		global $wpdb;

		if ( method_exists( $wpdb, 'send_reads_to_primaries' ) ) {
			$wpdb->send_reads_to_primaries();
		} elseif ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}
	}

	/**
	 * Derive a fixed-length metadata suffix from a canonical base64 credential ID.
	 *
	 * @param string $credential_id Credential ID in standard base64.
	 * @return string|null Current fingerprint, or null for an invalid credential ID.
	 *
	 * @since 4.4.0
	 */
	public static function credential_fingerprint( string $credential_id ): ?string {
		if ( '' === $credential_id || strlen( $credential_id ) > 4 * (int) ceil( self::MAX_CREDENTIAL_ID_BYTES / 3 ) ) {
			return null;
		}

		$raw_id = \base64_decode( $credential_id, true );
		if ( false === $raw_id || '' === $raw_id || \base64_encode( $raw_id ) !== $credential_id ) {
			return null;
		}

		return 'sha256_' . hash( 'sha256', $raw_id );
	}

	/**
	 * Reproduce the metadata suffix used before credential IDs were hashed.
	 *
	 * @param string $credential_id Credential ID in standard base64.
	 * @return string
	 *
	 * @since 4.4.0
	 */
	private static function legacy_fingerprint( string $credential_id ): string {
		return rtrim( strtr( \base64_encode( $credential_id ), '+/', '-_' ), '=' );
	}

	/**
	 * Check that a credential ID belongs to its current or legacy metadata key.
	 *
	 * @param string $credential_id Credential ID in standard base64.
	 * @param string $fingerprint   Stored metadata key suffix.
	 * @return bool
	 *
	 * @since 4.4.0
	 */
	public static function matches_credential_fingerprint( string $credential_id, string $fingerprint ): bool {
		$current = self::credential_fingerprint( $credential_id );
		return null !== $current && ( $current === $fingerprint || self::legacy_fingerprint( $credential_id ) === $fingerprint );
	}

	/**
	 * Find a credential source by its credential ID.
	 *
	 * @param string $public_key_credential_id The credential ID to find.
	 *
	 * @return null|bool The credential source, if found.
	 *
	 * @since 3.0.0
	 */
	public static function find_one_by_credential_id( string $public_key_credential_id ) {
		global $wpdb;

		// Sanitize incoming id and build meta key.
		$public_key_credential_id = sanitize_text_field( $public_key_credential_id );
		$meta_key                = self::PASSKEYS_META . $public_key_credential_id;
		$row                     = $wpdb->get_row( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND BINARY meta_key = %s LIMIT 1", $meta_key, $meta_key ) );

		if ( ! $row || empty( $row->meta_value ) ) {
			return null;
		}

		try {
			$data = json_decode( (string) $row->meta_value, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			return null;
		}

		return $data;
	}

	/**
	 * Read the exact credential row that a verification or edit will use.
	 *
	 * @param int    $user_id     Credential owner.
	 * @param string $fingerprint Stored credential key suffix.
	 * @return array{id:int,user_id:int,raw:string,data:array}|null The stored credential and its row identity.
	 *
	 * @since 4.4.0
	 */
	public static function read_credential( int $user_id, string $fingerprint ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the uncached row for a conditional write.
			$wpdb->prepare(
				"SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND BINARY meta_key = %s ORDER BY umeta_id ASC LIMIT 1",
				$user_id,
				self::PASSKEYS_META . $fingerprint
			)
		);
		if ( ! $row ) {
			return null;
		}

		$raw  = (string) $row->meta_value;
		$data = json_decode( $raw, true );
		if ( ! is_array( $data['extra'] ?? null ) ) {
			return null;
		}

		return array(
			'id'      => (int) $row->umeta_id,
			'user_id' => $user_id,
			'raw'     => $raw,
			'data'    => $data,
		);
	}

	/**
	 * Read a credential by its canonical ID, preserving existing key storage.
	 *
	 * @param int    $user_id       Credential owner.
	 * @param string $credential_id Credential ID in standard base64.
	 * @return array{id:int,user_id:int,raw:string,data:array}|null The stored credential.
	 *
	 * @since 4.4.0
	 */
	public static function read_signin_credential( int $user_id, string $credential_id ): ?array {
		$fingerprint = self::credential_fingerprint( $credential_id );
		if ( null === $fingerprint ) {
			return null;
		}

		$record = self::read_credential( $user_id, $fingerprint );
		if ( null === $record ) {
			$record = self::read_credential( $user_id, self::legacy_fingerprint( $credential_id ) );
		}

		return $credential_id === ( $record['data']['extra']['credential_id'] ?? null ) ? $record : null;
	}

	/**
	 * Update only the unchanged credential row originally read by the caller.
	 *
	 * @param array $record      Credential snapshot from read_credential().
	 * @param array $replacement Updated credential data.
	 * @return bool Whether the exact row was still current and the update succeeded.
	 *
	 * @since 4.4.0
	 */
	public static function update_credential( array $record, array $replacement ): bool {
		global $wpdb;

		// Ensure even a counterless assertion in the same second is a write.
		$replacement['revision'] = (int) ( $record['data']['revision'] ?? 0 ) + 1;

		$json = \wp_json_encode( $replacement, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			return false;
		}

		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An update-only comparison preserves revocations and newer counters.
			$wpdb->prepare(
				"UPDATE {$wpdb->usermeta} SET meta_value = %s WHERE umeta_id = %d AND user_id = %d AND BINARY meta_value = %s",
				$json,
				$record['id'],
				$record['user_id'],
				$record['raw']
			)
		);
		if ( 1 !== $changed ) {
			return false;
		}

		\wp_cache_delete( $record['user_id'], 'user_meta' );
		return true;
	}

	/**
	 * Apply an explicit profile action.
	 *
	 * @param \WP_User  $user    Credential owner.
	 * @param array     $record  Credential snapshot from read_credential().
	 * @param bool|null $enabled Desired state; null indicates an outdated profile.
	 * @return \WP_Error|null Error on refusal or conflict, or null on success.
	 *
	 * @since 4.4.0
	 */
	public static function change_credential_enabled( \WP_User $user, array $record, ?bool $enabled ): ?\WP_Error {
		if ( null === $enabled ) {
			return new \WP_Error( 'credential_changed', __( 'The passkey changed. Reload the page and try again.', 'wp-2fa' ), array( 'status' => 409 ) );
		}

		$data    = $record['data'];
		$current = ! empty( $data['extra']['enabled'] );

		if ( $enabled && ( ! empty( $data['extra']['revoked'] ) || ! Passkeys::is_enabled( User_Helper::get_user_role( $user ) ) ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Passkeys cannot be enabled for this account or credential.', 'wp-2fa' ), array( 'status' => 403 ) );
		}

		if ( $enabled === $current ) {
			return null;
		}

		$data['extra']['enabled'] = $enabled;
		if ( ! self::update_credential( $record, $data ) ) {
			return new \WP_Error( 'credential_changed', __( 'The passkey changed. Reload the page and try again.', 'wp-2fa' ), array( 'status' => 409 ) );
		}

		return null;
	}

	/**
	 * Whether a stored credential is enabled, unrevoked, and has an ID.
	 *
	 * @param array $credential Credential metadata.
	 * @return bool
	 *
	 * @since 4.4.0
	 */
	public static function is_active_credential( array $credential ): bool {
		return ! empty( $credential['enabled'] ) && empty( $credential['revoked'] )
			&& is_string( $credential['credential_id'] ?? null ) && '' !== $credential['credential_id'];
	}

	/**
	 * Whether the user has an active passkey under their role's policy.
	 *
	 * @param \WP_User $user Credential owner.
	 * @return bool
	 *
	 * @since 4.4.0
	 */
	public static function has_active_credential( \WP_User $user ): bool {
		if ( ! User_Helper::without_policy_refresh(
			static function () use ( $user ): bool {
				return Passkeys::is_enabled( User_Helper::get_user_role( $user ) );
			},
			$user
		) ) {
			return false;
		}

		foreach ( self::read_user_credentials( $user ) as $fingerprint => $record ) {
			$credential = $record['extra'] ?? null;
			if ( is_array( $credential )
				&& self::is_active_credential( $credential )
				&& self::matches_credential_fingerprint( $credential['credential_id'], (string) $fingerprint )
				&& Web_Authn::has_verification_key( $credential['public_key'] ?? null )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find all credential sources for a given user entity.
	 *
	 * @param \WP_User $user - The user entity to find credential sources for.
	 *
	 * @return PublicKeyCredentialSource[] The credential sources, if found.
	 *
	 * @throws \Exception If the user is not found.
	 *
	 * @since 3.0.0
	 * @since 4.4.0 Include the stored fingerprint to manage current and legacy credentials.
	 */
	public static function find_all_for_user( \WP_User $user ): array {
		$credentials = array();
		foreach ( self::read_user_credentials( $user ) as $fingerprint => $record ) {
			$credentials[] = self::create_from_array( $record, (string) $fingerprint );
		}

		return $credentials;
	}

	/**
	 * Read stored credential data before applying the profile display fields.
	 *
	 * @param \WP_User $user Credential owner.
	 * @return array<string,array> Stored credential data indexed by fingerprint.
	 *
	 * @since 4.4.0
	 */
	private static function read_user_credentials( \WP_User $user ): array {
		global $wpdb;

		// @free:start
			$limit = 1;
		// @free:end


		/*
		 * The registration challenge is stored as wp_2fa_passkey_challenge, which
		 * the credential prefix matches too. With the free build's LIMIT 1 and no
		 * ORDER BY, that row could come back instead of the user's key and hide
		 * it; the challenge has no expiry and is only deleted on success, so it
		 * could stay that way. It is excluded, and the order made deterministic.
		 */
		$like_pattern = $wpdb->esc_like( self::PASSKEYS_META ) . '%';
		$query        = "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s AND BINARY meta_key LIKE %s AND meta_key <> %s AND user_id = %d ORDER BY umeta_id ASC";
		$query_args   = array( $like_pattern, $like_pattern, WP_2FA_PREFIX . 'passkey_challenge', $user->ID );

		if ( 0 < $limit ) {
			$query       .= ' LIMIT %d';
			$query_args[] = $limit;
		}

		$public_keys = $wpdb->get_results( $wpdb->prepare( $query, ...$query_args ) );
		$records     = array();
		foreach ( $public_keys ?: array() as $public_key ) {
			$data        = json_decode( $public_key->meta_value, true );
			$fingerprint = substr( $public_key->meta_key, strlen( self::PASSKEYS_META ) );
			if ( is_array( $data['extra'] ?? null ) && ! isset( $records[ $fingerprint ] ) ) {
				$records[ $fingerprint ] = $data;
			}
		}

		return $records;
	}

	/**
	 * Prepares the raw array from DB for displaying.
	 *
	 * @param array  $array       Credential data, including its extra fields.
	 * @param string $fingerprint Stored metadata key suffix.
	 *
	 * @return array
	 *
	 * @since 3.0.0
	 * @since 4.4.0 Added the $fingerprint parameter.
	 */
	private static function create_from_array( array $array, string $fingerprint ): array {
		$ret_arr = array();
		if ( is_array( $array['extra'] ?? null ) ) {

			$ret_arr['name']          = $array['extra']['name'] ?? '';
			$ret_arr['aaguid']        = $array['extra']['aaguid'] ?? '';
			$ret_arr['created']       = $array['extra']['created'] ?? '';
			$ret_arr['last_used']     = $array['extra']['last_used'] ?? '';
			$ret_arr['enabled']       = $array['extra']['enabled'] ?? '';
			$ret_arr['revoked']       = $array['extra']['revoked'] ?? false;
			$ret_arr['credential_id'] = $array['extra']['credential_id'] ?? '';
			$ret_arr['fingerprint']   = $fingerprint;

		}

		return $ret_arr;
	}

	/**
	 * Save a new credential source.
	 *
	 * @param \WP_User $user       Credential owner.
	 * @param array    $extra_data Validated registration data.
	 *
	 * @return void
	 *
	 * @throws \Exception If the data is invalid, the credential already exists, or storage fails.
	 *
	 * @since 3.0.0
	 * @since 4.4.0 Use fixed-length credential IDs and serialize registration on the user metadata writer.
	 */
	public static function save_credential_source( $user, array $extra_data = array() ): void {

		if ( ! $user instanceof \WP_User ) {
			throw new \Exception( 'User not found.', 400 );
		}

		$credential_id = $extra_data['credential_id'] ?? null;
		$fingerprint   = is_string( $credential_id ) ? self::credential_fingerprint( $credential_id ) : null;
		if ( null === $fingerprint || ! Web_Authn::has_verification_key( $extra_data['public_key'] ?? null ) ) {
			throw new \Exception( 'Invalid credential data.', 400 );
		}

		// Extra data to store. Sanitize known scalar values; allow binary/public_key fields untouched.
		$public_key = array( 'extra' => array() );
		foreach ( $extra_data as $key => $value ) {
			if ( in_array( $key, array( 'public_key', 'credential_id', 'transports', 'aaguid' ), true ) ) {
				$public_key['extra'][ $key ] = $value;
			} else {
				$public_key['extra'][ $key ] = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : $value;
			}
		}

		$json = \wp_json_encode( $public_key, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			throw new \Exception( 'Unable to encode credential.', 400 );
		}

		global $wpdb;
		$table      = $wpdb->usermeta;
		$owner      = bin2hex( random_bytes( 16 ) );
		$meta_key   = self::PASSKEYS_META . $fingerprint;
		$legacy_key = self::PASSKEYS_META . self::legacy_fingerprint( $credential_id );
		self::send_registration_reads_to_writer();

		// The outer join routes to usermeta and returns one row even if it is empty.
		// The writer-wide lock serializes both credential uniqueness and the Free account limit.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate credential storage on the database writer.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"SELECT IF(GET_LOCK(SHA2(CONCAT(DATABASE(), ':wp2fa_registration:', %s), 256), 2) = 1, %s, NULL)
				INTO @wp2fa_registration_owner FROM {$table} RIGHT JOIN (SELECT 1) AS registration ON 1 = 0 FOR UPDATE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress table name.
				$table,
				$owner
			)
		);
		if ( false === $claimed ) {
			throw new \Exception( 'Unable to reserve the credential for registration.', 409 );
		}

		try {
			// A reconnect or a lock timeout leaves the session token unset and inserts nothing.
			// Compare the current rows on the writer even inside an existing transaction.
			$query = "INSERT INTO {$table} (user_id, meta_key, meta_value)
				SELECT %d, %s, %s WHERE @wp2fa_registration_owner = %s AND NOT EXISTS (
					SELECT 1 FROM {$table} WHERE meta_key IN (%s, %s) AND BINARY meta_key IN (%s, %s) FOR UPDATE
				)";
			$args  = array( $user->ID, $meta_key, $json, $owner, $meta_key, $legacy_key, $meta_key, $legacy_key );
			if ( 'free' === WP2FA::get_plugin_version() ) {
				$pattern = $wpdb->esc_like( self::PASSKEYS_META ) . '%';
				$query  .= " AND NOT EXISTS (
					SELECT 1 FROM {$table} WHERE user_id = %d AND meta_key LIKE %s AND BINARY meta_key LIKE %s AND meta_key <> %s FOR UPDATE
				)";
				array_push( $args, $user->ID, $pattern, $pattern, WP_2FA_PREFIX . 'passkey_challenge' );
			}
			$inserted = $wpdb->query( $wpdb->prepare( $query, ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed queries with trusted WordPress table names.
		} finally {
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT IF(@wp2fa_registration_owner = %s, RELEASE_LOCK(SHA2(CONCAT(DATABASE(), ':wp2fa_registration:', %s), 256)), NULL)
					FROM {$table} RIGHT JOIN (SELECT 1) AS registration ON 1 = 0 FOR UPDATE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress table name.
					$owner,
					$table
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( 1 !== $inserted ) {
			throw new \Exception( 'Credential already exists or could not be saved.', 400 );
		}
		\wp_cache_delete( $user->ID, 'user_meta' );
	}

	/**
	 * Remove not safe characters from a given string.
	 *
	 * @param string $encoded_string - The string to sanitize.
	 *
	 * @return string
	 *
	 * @throws \InvalidArgumentException - Exception thrown if an argument is not of the expected type.
	 *
	 * @since 3.0.0
	 */
	private static function decode_no_padding( string $encoded_string ): string {
		$src_len = self::safe_str_len( $encoded_string );
		if ( 0 === $src_len ) {
			return '';
		}
		if ( ( $src_len & 3 ) === 0 ) {
			if ( '=' === $encoded_string[ $src_len - 1 ] ) {
				throw new \InvalidArgumentException(
					"decodeNoPadding() doesn't tolerate padding"
				);
			}
			if ( ( $src_len & 3 ) > 1 ) {
				if ( '=' === $encoded_string[ $src_len - 2 ] ) {
					throw new \InvalidArgumentException(
						"decodeNoPadding() doesn't tolerate padding"
					);
				}
			}
		}

		if ( ! class_exists( 'ParagonIE_Sodium_Core_Base64_UrlSafe', false ) ) {
			require_once ABSPATH . WPINC . '/sodium_compat/src/Core/Base64/UrlSafe.php';
			require_once ABSPATH . WPINC . '/sodium_compat/src/Core/Util.php';
		}

		return \ParagonIE_Sodium_Core_Base64_UrlSafe::decode(
			$encoded_string,
			true
		);
	}

	/**
	 * Decode from base64 into binary
	 *
	 * Base64 character set "./[A-Z][a-z][0-9]"
	 *
	 * @param string    $src            - The source string.
	 * @param bool|null $strict_padding - Whether to require strict padding. Null disables it.
	 *
	 * @return string
	 *
	 * @since 3.0.0
	 */
	public static function base64_url_safe( $src, ?bool $strict_padding = true ) {
		return \ParagonIE_Sodium_Core_Base64_UrlSafe::decode(
			$src,
			$strict_padding
		);
	}

	/**
	 * Safe string length
	 *
	 * @ref mbstring.func_overload
	 *
	 * @param string $str - String to be encoded and prepared.
	 *
	 * @return int
	 *
	 * @since 4.3.0
	 */
	private static function safe_str_len( string $str ): int {
		if ( \function_exists( 'mb_strlen' ) ) {
			// mb_strlen in PHP 7.x can return false.

			return (int) \mb_strlen( $str, '8bit' );
		} else {
			return \strlen( $str );
		}
	}

	/**
	 * Delete a credential source.
	 *
	 * @param string   $public_key_credential_source - The credential source to delete.
	 * @param \WP_user $user - The user which credential needs to be removed.
	 *
	 * @return void
	 *
	 * @throws \Exception If the user is not found.
	 *
	 * @since 3.0.0
	 */
	public static function delete_credential_source( $public_key_credential_source, $user ) {

		if ( ! $user instanceof \WP_User ) {
			throw new \Exception( 'User not found.', 404 );
		}

		// Only the passkey owner can revoke their own passkey.
		$current = \get_current_user_id();
		if ( $current !== $user->ID && ! current_user_can( 'edit_user', $user->ID ) ) {
			throw new \Exception( 'User not found or insufficient permissions.', 404 );
		}

		$meta_key   = self::PASSKEYS_META . $public_key_credential_source;
		$is_success = \delete_user_meta( $user->ID, $meta_key );

		if ( ! $is_success ) {
			throw new \Exception( 'Unable to delete credential source.', 500 );
		}
	}
}
