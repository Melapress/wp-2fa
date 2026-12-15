<?php
/**
 * Responsible for the signin API endpoints
 *
 * @package    wp-2fa
 * @since 3.0.0
 * @copyright  2026 Melapress
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 * @link       https://wordpress.org/plugins/wp-2fa/
 */

declare(strict_types=1);

namespace WP2FA\Passkeys;

use WP2FA\Methods\Passkeys;
use WP2FA\Admin\Helpers\User_Helper;
use WP2FA\Methods\Passkeys\Web_Authn;
use WP2FA\Passkeys\Source_Repository;
use WP2FA\Passkeys\Pending_2FA_Helper;
use WP2FA\Authenticator\Login;

defined( 'ABSPATH' ) || exit; // Exit if accessed directly.

/**
 * Endpoints registering
 */
if ( ! class_exists( '\WP2FA\Passkeys\API_Signin' ) ) {

	/**
	 * Register API controller
	 *
	 * @since 3.0.0
	 */
	class API_Signin {

		/**
		 * Return public passkey sign-in options.
		 *
		 * @param \WP_REST_Request $request The request object.
		 *
		 * @return \WP_REST_Response|\WP_Error
		 *
		 * @since 3.0.0
		 * @since 3.1.0 - Added request parameter.
		 * @since 4.4.0 Return decoy options for identifiers without a passkey.
		 */
		public static function signin_request_action( \WP_REST_Request $request ) {
			// Public endpoint: throttle by IP and bound the body size before any parsing.
			if ( ! class_exists( '\WP2FA\Passkeys\Passkeys_Rate_Limiter', false ) ) {
				require_once __DIR__ . '/class-passkeys-rate-limiter.php';
			}
			$rate_limited = Passkeys_Rate_Limiter::guard_rest( 'signin_request' );
			if ( null !== $rate_limited ) {
				return \rest_ensure_response( $rate_limited );
			}
			if ( Passkeys_Rate_Limiter::body_too_large( $request ) ) {
				return \rest_ensure_response( new \WP_Error( 'request_too_large', __( 'Invalid credentials.', 'wp-2fa' ), array( 'status' => 413 ) ) );
			}

			$data       = $request->get_json_params();
			$identifier = isset( $data['user'] ) && is_string( $data['user'] ) ? trim( $data['user'] ) : '';
			if ( '' === $identifier || strlen( $identifier ) > Passkeys_Rate_Limiter::MAX_USER_LEN ) {
				return new \WP_Error( 'invalid_credentials', __( 'Invalid credentials.', 'wp-2fa' ), array( 'status' => 400 ) );
			}

			$user = Ajax_Passkeys::resolve_signin_user( $identifier, false );
			if ( $user && Passkeys_Rate_Limiter::account_exceeded( 'signin_request', (int) $user->ID ) ) {
				// Use the same response as a request that cannot offer a credential.
				$user = null;
			}

			return \rest_ensure_response( Ajax_Passkeys::create_signin_options( $identifier, $user ) );
		}

		/**
		 * Whether this sign-in asked to be remembered.
		 *
		 * Put through the same filter every other sign-in path uses, so a site overriding
		 * the choice gets the same answer whichever way its people sign in.
		 *
		 * @param \WP_REST_Request $request - The sign-in request.
		 *
		 * @return bool
		 *
		 * @since 4.2.0
		 */
		private static function remember_requested( \WP_REST_Request $request ): bool {
			return (bool) \apply_filters(
				WP_2FA_PREFIX . 'rememberme',
				\rest_sanitize_boolean( $request->get_param( 'rememberme' ) )
			);
		}

		/**
		 * Return a public sign-in error without identifying the failed check.
		 *
		 * @return \WP_Error
		 *
		 * @since 4.4.0
		 */
		private static function signin_failure(): \WP_Error {
			return new \WP_Error( 'invalid_credentials', __( 'Invalid credentials.', 'wp-2fa' ), array( 'status' => 400 ) );
		}

		/**
		 * Verify the passkey assertion for the account bound to the challenge.
		 *
		 * @param \WP_REST_Request $request The request object.
		 *
		 * @return \WP_REST_Response|\WP_Error
		 *
		 * @since 3.0.0
		 * @since 4.4.0 Require the original account, return a generic pre-verification error and persist only the credential that was verified.
		 */
		public static function signin_response_action( \WP_REST_Request $request ) {
			// Public endpoint: throttle by IP and bound the body size before any parsing/crypto.
			if ( ! class_exists( '\WP2FA\Passkeys\Passkeys_Rate_Limiter', false ) ) {
				require_once __DIR__ . '/class-passkeys-rate-limiter.php';
			}
			$rate_limited = Passkeys_Rate_Limiter::guard_rest( 'signin_response' );
			if ( null !== $rate_limited ) {
				return \rest_ensure_response( $rate_limited );
			}
			if ( Passkeys_Rate_Limiter::body_too_large( $request ) ) {
				return \rest_ensure_response( new \WP_Error( 'request_too_large', __( 'Invalid credentials.', 'wp-2fa' ), array( 'status' => 413 ) ) );
			}

			$data       = $request->get_json_params();
			$request_id = is_array( $data ) ? ( $data['request_id'] ?? null ) : null;
			if ( ! is_string( $request_id ) || ! \wp_is_uuid( $request_id, 4 ) ) {
				return self::signin_failure();
			}

			$asse_rep      = $data['asseResp'] ?? null;
			$credential_id = Authentication_Server::signin_assertion_credential_id( $asse_rep );
			if ( null === $credential_id ) {
				return self::signin_failure();
			}

			$stored = \get_transient( Source_Repository::PASSKEYS_META . $request_id );
			if ( ! is_array( $stored ) || ! is_string( $stored['challenge'] ?? null ) || '' === $stored['challenge'] ) {
				return self::signin_failure();
			}

			$user = Ajax_Passkeys::resolve_signin_user( $data['user'] ?? null, false );
			if ( ! $user || (string) ( $stored['uid'] ?? '' ) !== (string) $user->ID || Passkeys_Rate_Limiter::account_exceeded( 'signin_response', (int) $user->ID ) ) {
				return self::signin_failure();
			}
			$uid = (int) $user->ID;

			// Atomically claim the challenge. A replay racing this request must lose.
			if ( ! \delete_transient( Source_Repository::PASSKEYS_META . $request_id ) ) {
				return self::signin_failure();
			}

			$webauthn = new Web_Authn(
				Web_Authn::get_relying_party_id(),
				Web_Authn::get_relying_party_id()
			);

			$record = Source_Repository::read_signin_credential( $uid, $credential_id );
			if ( null === $record ) {
				return self::signin_failure();
			}
			$user_data = $record['data'];

			try {
				$previous_signature_counter = isset( $user_data['extra']['signature_counter'] ) ? (int) $user_data['extra']['signature_counter'] : null;
				$webauthn->process_get(
					Web_Authn::base64url_decode( $asse_rep['response']['clientDataJSON'] ),
					Web_Authn::base64url_decode( $asse_rep['response']['authenticatorData'] ),
					Web_Authn::base64url_decode( $asse_rep['response']['signature'] ),
					$user_data['extra']['public_key'],
					Web_Authn::base64url_decode( $stored['challenge'] ),
					$previous_signature_counter,
					true
				);
			} catch ( \Throwable $e ) {
				// Log details server-side only when WP_DEBUG is enabled, return generic error to client.
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logging verification details server-side for diagnostics.
					\error_log( 'Passkey verification failed: ' . $e->getMessage() );
				}
				return self::signin_failure();
			}

			try {
				if ( Passkeys::is_enabled( User_Helper::get_user_role( $user ) ) ) {
					if ( ! Source_Repository::is_active_credential( $user_data['extra'] ) ) {
						return \rest_ensure_response(
							array(
								'status'  => 'unverified',
								'message' => __( 'Invalid credentials.', 'wp-2fa' ),
							)
						);
					}
					if ( ! Pending_2FA_Helper::can_complete_signin( $user ) ) {
						return new \WP_Error( 'invalid_credentials', __( 'Invalid credentials.', 'wp-2fa' ), array( 'status' => 403 ) );
					}

					/*
					 * A verified passkey is not always a completed sign-in.
					 *
					 * Where an administrator has asked for a second factor as well,
					 * no session is issued here at all: the caller is handed a login
					 * nonce and sent to the 2FA challenge, and WordPress only learns
					 * about the user once that is answered. Issuing the cookie first
					 * and enforcing afterwards, as this used to, meant a usable
					 * session existed for a factor that had not been given.
					 */
					$outcome = Pending_2FA_Helper::outcome_for( $user );

					$new_signature_counter = $webauthn->get_signature_counter();
					if ( null !== $new_signature_counter ) {
						$user_data['extra']['signature_counter'] = $new_signature_counter;
					}

					// Persist every verified assertion, even when this login outcome is refused.
					$user_data['extra']['last_used'] = time();
					if ( ! Source_Repository::update_credential( $record, $user_data ) ) {
						return self::signin_failure();
					}

					if ( Pending_2FA_Helper::OUTCOME_REFUSE === $outcome ) {
						return \rest_ensure_response(
							array(
								'status'  => 'second_factor_required',
								'message' => __( 'This account needs a second authentication factor as well as a passkey. Sign in with your password to set one up.', 'wp-2fa' ),
							)
						);
					}

					if ( Pending_2FA_Helper::OUTCOME_ADMIT === $outcome ) {
						// Passkey alone completes the sign-in.
						\wp_set_current_user( $uid, User_Helper::get_user( $uid )->user_login );

						/*
						 * Honour the user's choice rather than always granting the longer
						 * session. This used to pass true unconditionally, so a passkey
						 * sign-in ran for a fortnight even where the person had deliberately
						 * left "Remember Me" alone on a shared machine — failing quietly, and
						 * in the direction that costs them rather than inconveniences them.
						 */
						\wp_set_auth_cookie( $uid, self::remember_requested( $request ), is_ssl() );

						// After the cookie, not before: the record is bound to the
						// session token WordPress issues here, and that token does not
						// exist until wp_set_auth_cookie() has run.
						Pending_2FA_Helper::mark_pending( (int) $uid, array( 'source' => 'passkey' ) );
						\do_action( WP_2FA_PREFIX . 'passkey_login', $user );
					}

				} else {
					return \rest_ensure_response(
						array(
							'status'  => 'unverified',
							'message' => __( 'Invalid credentials.', 'wp-2fa' ),
						)
					);
				}
			} catch ( \Throwable $error ) {
				// Log detailed error server-side only when WP_DEBUG is enabled.
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logging validation details server-side for diagnostics.
					\error_log( 'Public key validation failed: ' . $error->getMessage() );
				}
				return new \WP_Error( 'public_key_validation_failed', __( 'Invalid credentials.', 'wp-2fa' ), array( 'status' => 400 ) );
			}

			$redirect_to = isset( $data['redirect_to'] ) && is_string( $data['redirect_to'] ) ? $data['redirect_to'] : '';

			/**
			 * Filters the login redirect URL.
			 *
			 * @since 3.0.0
			 *
			 * @param string           $redirect_to           The redirect destination URL.
			 * @param string           $requested_redirect_to The requested redirect destination URL passed as a parameter.
			 * @param WP_User|WP_Error $user                  WP_User object if login was successful, WP_Error object otherwise.
			 */
			$redirect_to = apply_filters( 'login_redirect', $redirect_to, '', $user );

			// Validate the redirect URL to prevent open redirects and ensure same-origin.
			$redirect_to = \wp_validate_redirect( $redirect_to, \admin_url() );

			if ( ( empty( $redirect_to ) || 'wp-admin/' === $redirect_to || \admin_url() === $redirect_to ) ) {
				// If the user doesn't belong to a blog, send them to user admin. If the user can't edit posts, send them to their profile.
				if ( \is_multisite() && ! \get_active_blog_for_user( $user->ID ) && ! \is_super_admin( $user->ID ) ) {
					$redirect_to = \user_admin_url();
				} elseif ( \is_multisite() && ! $user->has_cap( 'read' ) ) {
					$redirect_to = \get_dashboard_url( $user->ID );
				} elseif ( ! $user->has_cap( 'edit_posts' ) ) {
					$redirect_to = $user->has_cap( 'read' ) ? \admin_url( 'profile.php' ) : \home_url();
				}
			}

			// Return only the path component to avoid host mismatches in proxied environments.
			$redirect_path = ! empty( $redirect_to ) ? \wp_parse_url( $redirect_to, PHP_URL_PATH ) : '/wp-admin/';
			$redirect_query = \wp_parse_url( $redirect_to, PHP_URL_QUERY );
			$redirect_to = $redirect_path . ( $redirect_query ? '?' . $redirect_query : '' );

			if ( Pending_2FA_Helper::OUTCOME_CHALLENGE === $outcome ) {
				// No session exists yet. The nonce is what carries the user across to
				// the challenge, exactly as the password flow does it.
				$login_nonce = Login::create_login_nonce( $user->ID );

				if ( ! $login_nonce ) {
					return new \WP_Error( 'login_nonce_failed', __( 'Could not start the second authentication step.', 'wp-2fa' ), array( 'status' => 500 ) );
				}

				return \rest_ensure_response(
					array(
						'status'      => 'pending_2fa',
						'message'     => __( 'Passkey verified. A second authentication factor is required.', 'wp-2fa' ),
						'user_id'     => (int) $user->ID,
						'login_nonce' => $login_nonce['key'],
						'provider'    => User_Helper::get_enabled_method_for_user( $user ),
						'redirect_to' => $redirect_to,
						'login_url'   => \wp_login_url(),
					)
				);
			}

			return \rest_ensure_response(
				array(
					'status'      => 'verified',
					'message'     => __( 'Successfully signin with Passkey.', 'wp-2fa' ),
					'redirect_to' => $redirect_to,
				)
			);
		}
	}
}
