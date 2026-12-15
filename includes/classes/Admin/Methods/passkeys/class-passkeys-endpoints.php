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

use WP2FA\Passkeys\API_Signin;
use WP2FA\Passkeys\API_Register;

defined( 'ABSPATH' ) || exit; // Exit if accessed directly.

/**
 * Endpoints registering
 */
if ( ! class_exists( '\WP2FA\Passkeys\PassKeys_Endpoints' ) ) {

	/**
	 * Creates and registers all the API endpoints for the proxytron
	 *
	 * @since 3.0.0
	 */
	class PassKeys_Endpoints {

		/**
		 * All of the endpoints supported by the plugin.
		 *
		 * @var array
		 *
		 * @since 3.0.0
		 * @since 4.4.0 Require a browser session for passkey management.
		 */
		public static $endpoints = array(
			self::class => array(
				'register' => array(
					'class'     => API_Register::class,
					'namespace' => 'wp-2fa-passkeys/v1',

					'endpoints' => array(
						array(
							'request' => array(
								'methods'          => array(
									'method'   => \WP_REST_Server::CREATABLE,
									'callback' => 'register_request_action',
								),
								'checkPermissions' => array(
									self::class,
									'check_browser_session',
								),
								'showInIndex'      => false,
							),
						),
						array(
							'response' => array(
								'methods'          => array(
									'method'   => \WP_REST_Server::CREATABLE,
									'callback' => 'register_response_action',
								),
								'checkPermissions' => array(
									self::class,
									'check_browser_session',
								),
								'showInIndex'      => true,
							),
						),
						array(
							'revoke' => array(
								'methods'          => array(
									'method'   => \WP_REST_Server::CREATABLE,
									'callback' => 'register_revoke_action',
								),
								'checkPermissions' => array(
									self::class,
									'check_browser_session',
								),
								'showInIndex'      => false,
							),
						),
						array(
							'enable' => array(
								'methods'          => array(
									'method'   => \WP_REST_Server::CREATABLE,
									'callback' => 'register_enable_action',
								),
								'checkPermissions' => array(
									self::class,
									'check_browser_session',
								),
								'showInIndex'      => false,
							),
						),
					),
				),
				'singin'   => array(
					'class'     => API_Signin::class,
					'namespace' => 'wp-2fa-passkeys/v1',

					'endpoints' => array(
						array(
							'request' => array(
								'methods'          => array(
									'method'   => \WP_REST_Server::CREATABLE,
									'callback' => 'signin_request_action',
								),
								// "args", which is what Endpoints::init_endpoints() hands to register_rest_route(). This
								// used to be "parameters", which nothing read, so the schema below was never applied.
								'args'             => array(
									'user' => array(
										'description' => 'Username or email of the user trying to sign in.',
										'type'        => 'string',
										'required'    => true,
									),
								),
								'checkPermissions' => '__return_true',
								'showInIndex'      => false,
							),
						),
						array(
							'response' => array(
								'methods'          => array(
									'method'   => \WP_REST_Server::CREATABLE,
									'callback' => 'signin_response_action',
								),
								'args'             => array(
									'rememberme' => array(
										'description' => "Core's Remember Me, carried from the login form so the session keeps the lifetime the user asked for.",
										'type'        => 'boolean',
										'required'    => false,
										// Normalised the way the handler always read it, rather than refused: a
										// sign-in must not fail because a form spelled "no" as an empty string.
										'sanitize_callback' => 'rest_sanitize_boolean',
									),
								),
								'checkPermissions' => '__return_true',
								'showInIndex'      => false,
							),
						),
					),
				),
			),
		);

		/**
		 * Allow passkey management from the account's authenticated WordPress browser session.
		 *
		 * @param \WP_REST_Request $request Passkey management request.
		 * @return bool|\WP_Error Whether the account may use the management route.
		 *
		 * @since 4.4.0
		 */
		public static function check_browser_session( \WP_REST_Request $request ) {
			if ( ! \current_user_can( 'read' ) ) {
				return false;
			}

			$nonce = $request->get_header( 'X-WP-Nonce' ) ?? $request->get_param( '_wpnonce' );
			if (
				\rest_get_authenticated_app_password()
				|| ! is_string( $nonce )
				|| ! \wp_verify_nonce( $nonce, 'wp_rest' )
				|| \get_current_user_id() !== \wp_validate_auth_cookie( '', 'logged_in' )
			) {
				return new \WP_Error(
					'wp2fa_passkey_browser_session_required',
					\__( 'Sign in to WordPress in your browser to manage passkeys.', 'wp-2fa' ),
					array( 'status' => 403 )
				);
			}

			return true;
		}

		/**
		 * Inits all the endpoints from given structure
		 *
		 * @return void
		 *
		 * @since 3.0.0
		 */
		public static function init() {
			\add_filter(
				WP_2FA_PREFIX . 'api_endpoints',
				function ( $endpoints ) {
					return array_merge( $endpoints, self::$endpoints );
				}
			);
		}
	}
}
