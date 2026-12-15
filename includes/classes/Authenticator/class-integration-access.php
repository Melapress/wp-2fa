<?php
/**
 * Identify verified integration credentials on the REST request they authenticated.
 *
 * @package wp2fa
 */

declare(strict_types=1);

namespace WP2FA\Authenticator;

defined( 'ABSPATH' ) || exit;

final class Integration_Access {

	private static $application_password_user = 0;
	private static $application_password_uuid = '';
	private static $woocommerce_request       = null;
	private static $woocommerce_user          = 0;

	public static function init(): void {
		\add_action( 'application_password_did_authenticate', array( self::class, 'record_application_password' ), 10, 2 );
		\add_filter( 'rest_pre_dispatch', array( self::class, 'start_rest_dispatch' ), 9, 3 );
		\add_filter( 'woocommerce_disable_rest_api_access_log', array( self::class, 'record_woocommerce_key' ), 10, 3 );
	}

	/**
	 * Record the Application Password that resolved the REST request's account.
	 *
	 * @param \WP_User $user WordPress account whose Application Password matched.
	 * @param array    $item Application Password verified by WordPress.
	 */
	public static function record_application_password( \WP_User $user, array $item ): void {
		if ( '' !== self::http_rest_route() && \doing_filter( 'determine_current_user' ) && ! \doing_filter( 'authenticate' ) && ! empty( $item['uuid'] ) ) {
			self::$application_password_user = (int) $user->ID;
			self::$application_password_uuid = $item['uuid'];
		}
	}

	public static function start_rest_dispatch( $result, $server, \WP_REST_Request $request ) {
		self::$woocommerce_request = $request;
		self::$woocommerce_user    = 0;
		return $result;
	}

	public static function record_woocommerce_key( $disable_log, $key_id, $user_id ) {
		// WooCommerce reaches this filter after verifying its key and its request method permissions.
		if ( \doing_filter( 'rest_pre_dispatch' ) && $key_id > 0 ) {
			self::$woocommerce_user = (int) $user_id;
		}
		return $disable_log;
	}

	public static function allows_rest_request( \WP_User $user, \WP_REST_Request $request ): bool {
		$route = self::http_rest_route();
		if ( '' === $route || $route !== trim( $request->get_route(), '/' ) ) {
			return false;
		}

		if ( self::$application_password_user === (int) $user->ID && self::$application_password_uuid === \rest_get_authenticated_app_password() ) {
			return true;
		}

		return self::$woocommerce_request === $request
			&& self::$woocommerce_user === (int) $user->ID
			&& ( 0 === strpos( $route, 'wc/' ) || 0 === strpos( $route, 'wc-' ) );
	}

	private static function http_rest_route(): string {
		global $wp;

		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST || \is_admin() ) {
			return '';
		}

		$route = $wp->query_vars['rest_route'] ?? '';
		return is_string( $route ) ? trim( $route, '/' ) : '';
	}
}
