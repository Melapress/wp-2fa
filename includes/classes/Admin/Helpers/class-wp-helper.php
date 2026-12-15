<?php
/**
 * Responsible for the WP core functionalities.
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

namespace WP2FA\Admin\Helpers;

use WP2FA\Utils\Settings_Utils;
use WP2FA\Utils\Abstract_Migration;

defined( 'ABSPATH' ) || exit; // Exit if accessed directly.

/*
 * WP helper class
 */
if ( ! class_exists( '\WP2FA\Admin\Helpers\WP_Helper' ) ) {
	/**
	 * All the WP functionality must go trough this class.
	 *
	 * @since 2.2.0
	 */
	class WP_Helper {

		public const PLUGIN_PAGES = array(
			'wp-2fa_page_wp-2fa-settings',
			'wp-2fa_page_wp-2fa-settings-network',
			'wp-2fa_page_wp-2fa-settings-new',
			'wp-2fa_page_wp-2fa-settings-new-network',
			'toplevel_page_wp-2fa-policies',
			'toplevel_page_wp-2fa-policies-network',
			'wp-2fa_page_wp-2fa-reports',
			'wp-2fa_page_wp-2fa-reports-network',
			'wp-2fa_page_wp-2fa-reports-locked',
			'wp-2fa_page_wp-2fa-reports-locked-network',
			'wp-2fa_page_wp-2fa-help-contact-us',
			'wp-2fa_page_wp-2fa-help-contact-us-network',
			'wp-2fa_page_wp-2fa-premium-features',
			'wp-2fa_page_wp-2fa-premium-features-network',
			'wp-2fa_page_wp-2fa-policies-account',
			'wp-2fa_page_wp-2fa-policies-account-network',
			'wp-2fa_page_wp-2fa-passkeys',
			'wp-2fa_page_wp-2fa-passkeys-network',
			'wp-2fa_page_wp-2fa-white-labeling',
			'wp-2fa_page_wp-2fa-white-labeling-network',
			'wp-2fa_page_wp-2fa-about-us',
			'wp-2fa_page_wp-2fa-about-us-network',
		);

		/**
		 * Hold the user roles as array - Human readable is used for key of the array, and the internal role name is the value.
		 *
		 * @var array
		 *
		 * @since 2.2.0
		 */
		private static $user_roles = array();

		/**
		 * Hold the user roles as array - Internal role name is used for key of the array, and the human readable format is the value.
		 *
		 * @var array
		 *
		 * @since 2.2.0
		 */
		private static $user_roles_wp = array();

		/**
		 * Site or network owning the cached role catalog.
		 *
		 * @var string
		 *
		 * @since 4.3.0
		 */
		private static $roles_context = '';

		/**
		 * WordPress role names from each site included in the catalog.
		 *
		 * @var array<int,array<string,string>>
		 * @since 4.4.0
		 */
		private static $site_role_names = array();

		/**
		 * Keeps the value of the multisite install of the WP.
		 *
		 * @var bool
		 *
		 * @since 2.2.0
		 */
		private static $is_multisite = null;

		/**
		 * The sites of each network asked about so far, by network ID.
		 *
		 * @var array<int,array>
		 *
		 * @since 4.3.0
		 */
		private static $sites = array();

		/**
		 * Inits the class, and fires all the necessarily methods.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function init() {
			// @free:start
			$install_date = \get_site_option( WP_2FA_PREFIX . '_install_date', false );
			if ( ! $install_date ) {
				\update_site_option( WP_2FA_PREFIX . '_install_date', time() );
			}
			// @free:end

			if ( self::is_multisite() ) {
				\add_action( 'network_admin_notices', array( __CLASS__, 'show_critical_admin_notice' ) );
				// @free:start
				\add_action( 'network_admin_notices', array( __CLASS__, 'show_2025_security_survey_admin_notice' ), 20 );
				// \add_action( 'network_admin_notices', array( __CLASS__, 'show_survey_banner' ), 20 );
				// @free:end
			} else {
				\add_action( 'admin_notices', array( __CLASS__, 'show_critical_admin_notice' ) );
				// @free:start
				\add_action( 'admin_notices', array( __CLASS__, 'show_2025_security_survey_admin_notice' ), 20 );
				// \add_action( 'admin_notices', array( __CLASS__, 'show_survey_banner' ), 20 );
				// @free:end
			}
		}

		/**
		 * Sets the ajax hooks for the plugin.
		 *
		 * @return void
		 *
		 * @since 4.0.0
		 */
		public static function set_ajax_hooks() {
			// @free:start
			\add_action( 'wp_ajax_wp_2fa_dismiss_extra_event_banner', array( __CLASS__, 'dismiss_extra_event_banner' ) );
			\add_action( 'wp_ajax_wp_2fa_dismiss_survey_banner', array( __CLASS__, 'dismiss_survey_banner' ) );
			\add_action( 'wp_ajax_wp_2fa_take_survey', array( __CLASS__, 'survey_taken' ) );
			// @free:end

			\add_action( 'wp_ajax_dismiss_survey_notice', array( __CLASS__, 'dismiss_survey_notice' ) );
		}

		/**
		 * Checks if specific role exists.
		 *
		 * @param string $role - The name of the role to check.
		 *
		 * @since 2.2.0
		 */
		public static function is_role_exists( string $role ): bool {
			return isset( self::get_roles_wp()[ $role ] );
		}

		/**
		 * Returns the currently available WP roles - the Human readable format is the key.
		 *
		 * @return array
		 *
		 * @since 2.2.0
		 */
		public static function get_roles() {
			self::set_roles();

			return self::$user_roles;
		}

		/**
		 * Returns the currently available WP roles.
		 *
		 * @return array
		 *
		 * @since 2.2.0
		 */
		public static function get_roles_wp() {
			self::set_roles();

			return self::$user_roles_wp;
		}

		/**
		 * Shows critical notices to the admin.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function show_critical_admin_notice() {
			if ( User_Helper::is_admin() ) {
				/*
				 * Gives the ability to show notices to the admins
				 */
				\do_action( WP_2FA_PREFIX . 'critical_notice' );
			}
		}

		/**
		 * Shows the free-edition Black Friday banner on plugin pages.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 */
		public static function show_2025_security_survey_admin_notice() {
			$screen = \get_current_screen();
			if ( ! $screen || ! \current_user_can( 'manage_options' ) || ! \in_array( $screen->base, self::PLUGIN_PAGES, true ) ) {
				return;
			}

			$phase = self::get_extra_event_banner_phase();
			if ( '' !== $phase && $phase !== \get_site_option( WP_2FA_PREFIX . '_extra_event_banner_dismissed', false ) ) {
				?>
				<!-- Copy START -->
				<div class="black-friday wp-2fa-extra-event-banner" style="margin-top: 20px; margin-right: 20px;">
					<!-- SVG Icon on the Left -->
					<img class="black-friday-svg" src="<?php echo esc_url( WP_2FA_URL . 'dist/images/upgrade-plugin-icon.svg' ); ?>" alt="Premium Plugin" width="113" height="101">
					
					<!-- Text Content -->
					<div class="black-friday-content">
					<h2 class="black-friday-title"><?php \esc_html_e( 'Upgrade to Premium', 'wp-2fa' ); ?><br>
						<span class="bf-title-line-2">
						<?php
						printf(
							/* translators: %s: the words "Black Friday", shown underlined. */
							\esc_html__( '%s Sale Now Live!', 'wp-2fa' ),
							'<span class="bf-underline">' . \esc_html__( 'Black Friday', 'wp-2fa' ) . '</span>'
						);
						?>
					</span>
					</h2>
					<a href="https://melapress.com/black-friday-cyber-monday/?utm_source=plugin&utm_medium=wp2fa&utm_campaign=BFCM2026" target="_blank" rel="noopener noreferrer" class="bf-cta-link"><?php \esc_html_e( 'Get Offer Now', 'wp-2fa' ); ?></a>
					<p class="wp-2fa-extra-event-banner-error" role="alert" style="display:none;"><?php \esc_html_e( 'An error occurred. Please try again.', 'wp-2fa' ); ?></p>
					</div>
					
					<!-- Close Button -->
					<button aria-label="Close button" class="wp-2fa-extra-event-banner-close black-friday-close" data-dismiss-nonce="<?php echo \esc_attr( \wp_create_nonce( 'wp_2fa_dismiss_extra_event_banner_nonce' ) ); ?>"></button>
				</div>
				<!-- Copy END -->
				
				<script type="text/javascript">
				jQuery(document).ready(function( $ ) {
					jQuery( 'body' ).on( 'click', '.wp-2fa-extra-event-banner-close', function ( e ) {
						var banner = jQuery( this ).closest( '.wp-2fa-extra-event-banner' );
						var nonce  = jQuery( this ).attr( 'data-dismiss-nonce' );
						var error  = banner.find( '.wp-2fa-extra-event-banner-error' );
						error.hide();
						
						jQuery.ajax({
							type: 'POST',
							url: '<?php echo \esc_url( \admin_url( 'admin-ajax.php' ) ); ?>',
							async: true,
							data: {
								action: 'wp_2fa_dismiss_extra_event_banner',
								nonce : nonce,
							},
							success: function ( result ) {
								if ( result && result.success ) {
									banner.slideUp( 300 );
								} else {
									error.show();
								}
							},
							error: function () {
								error.show();
							}
						});
					});
				});
				</script>
				<style>
					@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;900&family=Quicksand:wght@600;700&display=swap');

					:root {
					--color-coral: #FF8977;
					--color-deep: #020E26;
					--color-pale-blue: #D9E4FD;
					--color-light-blue: #8AAAF1;
					--color-wp-2fa-maroon: #7A262A;
					--color-wp-2fa-red: #DD2B10;
					--ease-out-expo: cubic-bezier(0.32, 1, 0.3, 1);
					--ease-out-back: cubic-bezier(0.64, 0.69, 0.1, 1);
					}

					/* ==================== Black Friday Banner ==================== */
					.black-friday {
					background-color: var(--color-deep);
					font-family: -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif;
					-webkit-font-smoothing: subpixel-antialiased;
					color: #fff;
					display: flex;
					align-items: center;
					padding: 1.66rem;
					position: relative;
					overflow: hidden;
					transition: all 0.2s ease-in-out;
					border: none;
					border-left: 4px solid var(--color-coral);
					gap: 1.5rem; /* Space between SVG and text */
					}

					.black-friday-svg {
					flex-shrink: 0;
					width: 134px;
					height: 101px;
					z-index: 1;
					margin-right: 32px;
					}

					.black-friday-content {
					max-width: 45%;
					z-index: 1;
					}

					.black-friday-title {
					font-family: Inter, sans-serif;
					font-size: 2.2em;
					letter-spacing: .5px;
					text-transform: uppercase;
					color: var(--color-coral);
					line-height: .7em;
					font-weight: 900;
					margin-bottom: 4px;
					}

					.bf-title-line-2 {
					color: #fff;
					font-size: .725em;
					}

					.bf-underline {
					text-decoration: underline;
					}

					.black-friday-text {
					margin: .25rem 0 0;
					font-size: 13px;
					line-height: 1.3125rem;
					}

					.bf-link {
					color: #fff;
					font-weight: 400;
					text-decoration: underline;
					font-size: 0.875rem;
					padding: 0.675rem 1.3rem .7rem 0;
					transition: all 0.2s ease-in-out;
					display: inline-block;
					margin: .5rem 0 0;
					}

					.bf-link:hover {
					color: #D9E4FD;
					}

					.bf-cta-link {
					border-radius: 0.25rem;
					background: #D9E4FD;
					color: #454BF7;
					font-weight: bold;
					text-decoration: none;
					font-size: 0.875rem;
					padding: 0.675rem 1.3rem .7rem 1.3rem;
					transition: all 0.2s ease-in-out;
					display: inline-block;
					margin: .5rem 0 0;
					}

					.bf-cta-link:hover {
					background: #454BF7;
					color: #D9E4FD;
					}

					.black-friday-close {
					background-image: url('<?php echo esc_url( WP_2FA_URL . 'dist/images/close-icon-reverse.svg' ); ?>');
					background-size: cover;
					width: 12px;
					height: 12px;
					border: none;
					cursor: pointer;
					position: absolute;
					top: 20px;
					right: 20px;
					background-color: transparent;
					z-index: 1;
					}

					.black-friday {
					background-image: url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 182 127"><path d="M181.413 -165.636L134.391 234.514L0 234.514L2.19345e-05 -165.636L181.413 -165.636Z" fill="%23B6C3F2"/></svg>');
					background-repeat: no-repeat;
					background-position: -20px 0;
					}

					/* Z-index for layered elements */
					.plugin-update-content,
					.wp-2fa-svg,
					.plugin-update-close,
					.black-friday-content,
					.black-friday-svg,
					.black-friday-close {
					z-index: 1;
					}

					/* ==================== Responsive Design ==================== */
					@media (max-width: 1200px) {
					.plugin-update,
					.black-friday {
						background-image: none;
						flex-direction: column;
						text-align: center;
						gap: 1rem;
					}

					.wp-2fa-svg,
					.black-friday-svg {
						width: 90px;
						height: 80px;
						margin: 0;
					}

					.plugin-update-content,
					.black-friday-content {
						max-width: 100%;
					}
					}
				</style>

				<?php
			}
		}

		/**
		 * Dismiss the current campaign phase for the installation or network.
		 *
		 * @return void
		 *
		 * @since 3.1.0
		 */
		public static function dismiss_extra_event_banner() {
			// Grab POSTed data.
			$nonce = isset( $_POST['nonce'] ) ? \sanitize_text_field( \wp_unslash( $_POST['nonce'] ) ) : false;

			// Check nonce.
			if ( ! \current_user_can( 'manage_options' ) || empty( $nonce ) || ! $nonce || ! \wp_verify_nonce( $nonce, 'wp_2fa_dismiss_extra_event_banner_nonce' ) ) {
				\wp_send_json_error( \esc_html__( 'Nonce Verification Failed.', 'wp-2fa' ) );
			}

			$phase = self::get_extra_event_banner_phase();
			if ( '' !== $phase ) {
				$option = WP_2FA_PREFIX . '_extra_event_banner_dismissed';
				if ( ! \update_site_option( $option, $phase ) && $phase !== \get_site_option( $option, false ) ) {
					\wp_send_json_error( \esc_html__( 'An error occurred. Please try again.', 'wp-2fa' ) );
				}
			}

			\wp_send_json_success( \esc_html__( 'Complete.', 'wp-2fa' ) );
		}

		/**
		 * Corner artwork for both upgrade cards, independent of banner dismissal.
		 *
		 * @return string Inline CSS, or an empty string outside the campaign.
		 *
		 * @since 4.3.0
		 */
		public static function get_black_friday_ribbon_style(): string {
			if ( '' === self::get_extra_event_banner_phase() ) {
				return '';
			}

			return 'background-image: url("' . \esc_url( WP_2FA_URL . 'dist/images/bf-corner-notice.svg' ) . '"); background-position: top right; background-repeat: no-repeat;';
		}

		/**
		 * Campaign phase in UTC, matching the previous promotion's timezone.
		 *
		 * Each phase can be dismissed once. The second starts on 26 November even
		 * if an administrator first returns later, and 1 December is included in full.
		 *
		 * @return string Phase start date, or an empty string outside the campaign.
		 *
		 * @since 4.3.0
		 */
		private static function get_extra_event_banner_phase(): string {
			$today = \wp_date( 'Y-m-d', null, new \DateTimeZone( 'UTC' ) );
			if ( $today < '2026-11-17' || $today >= '2026-12-02' ) {
				return '';
			}

			return $today < '2026-11-26' ? '2026-11-17' : '2026-11-26';
		}

		/**
		 * Shows survey banner to the admin.
		 *
		 * @return void
		 *
		 * @since 3.1.0
		 */
		public static function show_survey_banner() {
			$screen = \get_current_screen();

			// Permanently hidden once the user has actually taken the survey.
			if ( \get_site_option( WP_2FA_PREFIX . '_survey_taken', false ) ) {
				return;
			}

			$survey_banner_dismissed = \get_site_option( WP_2FA_PREFIX . '_survey_banner_dismissed', false );
			if ( $survey_banner_dismissed ) {
				return;
			}

			$is_upgrade = false;
			if ( in_array( $screen->base, self::PLUGIN_PAGES, true ) && Settings_Utils::get_option( Abstract_Migration::UPGRADE_NOTICE, false ) ) {
				$is_upgrade = true;
			}

			$install_date  = \get_site_option( WP_2FA_PREFIX . '_install_date', time() );
			$two_weeks_ago = time() - ( 14 * 24 * 60 * 60 );

			if ( ! $is_upgrade && $install_date > $two_weeks_ago ) {
				return;
			}

			if ( in_array( $screen->base, self::PLUGIN_PAGES, true ) ) {
				?>
				<!-- Survey Banner START -->
				<div class="survey-banner wp-2fa-survey-banner" style="margin-top: 20px; margin-right: 20px;">
					<!-- Text Content -->
					<div class="survey-banner-content">
						<div class="survey-banner-title"><?php \esc_html_e( 'Got 2 minutes? Help us shape the future of WP 2FA', 'wp-2fa' ); ?></div>
						<a href="https://getformly.app/ThUFdP" target="_blank" class="survey-cta-link wp-2fa-survey-cta-link" data-take-nonce="<?php echo \esc_attr( \wp_create_nonce( 'wp_2fa_take_survey_nonce' ) ); ?>"><?php \esc_html_e( 'Take the survey', 'wp-2fa' ); ?></a>
					</div>
					
					<!-- Close Button -->
					<button aria-label="Close button" class="wp-2fa-survey-banner-close survey-banner-close" data-dismiss-nonce="<?php echo \esc_attr( \wp_create_nonce( 'wp_2fa_dismiss_survey_banner_nonce' ) ); ?>"></button>
				</div>
				<!-- Survey Banner END -->
				
				<script type="text/javascript">
				jQuery(document).ready(function( $ ) {
					jQuery( 'body' ).on( 'click', '.wp-2fa-survey-banner-close', function ( e ) {
						var nonce  = jQuery( '.wp-2fa-survey-banner [data-dismiss-nonce]' ).attr( 'data-dismiss-nonce' );
						
						jQuery.ajax({
							type: 'POST',
							url: '<?php echo \esc_url( \admin_url( 'admin-ajax.php' ) ); ?>',
							async: true,
							data: {
								action: 'wp_2fa_dismiss_survey_banner',
								nonce : nonce,
							},
							success: function ( result ) {		
								jQuery( '.wp-2fa-survey-banner' ).slideUp( 300 );
							}
						});
					});

					// When the user actually takes the survey, permanently hide it.
					jQuery( 'body' ).on( 'click', '.wp-2fa-survey-cta-link', function () {
						var nonce = jQuery( this ).attr( 'data-take-nonce' );

						jQuery.ajax({
							type: 'POST',
							url: '<?php echo \esc_url( \admin_url( 'admin-ajax.php' ) ); ?>',
							async: true,
							data: {
								action: 'wp_2fa_take_survey',
								nonce : nonce,
							},
							success: function () {
								jQuery( '.wp-2fa-survey-banner' ).slideUp( 300 );
							}
						});
					});
				});
				</script>
				<style>
					@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;900&family=Quicksand:wght@600;700&display=swap');

					:root {
					--color-coral: #FF8977;
					--color-deep: #020E26;
					--color-pale-blue: #D9E4FD;
					--color-light-blue: #8AAAF1;
					--color-wp-2fa-maroon: #7A262A;
					--color-wp-2fa-red: #DD2B10;
					--ease-out-expo: cubic-bezier(0.32, 1, 0.3, 1);
					--ease-out-back: cubic-bezier(0.64, 0.69, 0.1, 1);
					}

					/* ==================== Survey Banner ==================== */
					.survey-banner {
					/* background-color: var(--color-deep);
					font-family: -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif;
					-webkit-font-smoothing: subpixel-antialiased;
					color: #fff; */
					display: flex;
					/* align-items: center; */
					padding: 1rem;
					position: relative;
					/*overflow: hidden; */
					transition: all 0.2s ease-in-out;
					border: none;
					border-left: 4px solid var(--color-coral);
					border-bottom: 1px solid #ccc;
					border-right: 1px solid #ccc;
					border-top: 1px solid #ccc;
					background: white;
					/* gap: 1.5rem;
					justify-content: center; */
					}

					.survey-banner-content {
					/* max-width: 100%;
					z-index: 1;
					text-align: center; */
					}

					.survey-banner-title {
					/* font-family: Inter, sans-serif;
					font-size: 1.5em;
					letter-spacing: .5px;
					color: #fff; */
					line-height: 1.2em;
					font-weight: 700;
					margin-bottom: 1rem;
					}

					.survey-cta-link {
					border-radius: 0.25rem;
					background: #D9E4FD;
					color: #454BF7;
					font-weight: bold;
					text-decoration: none;
					font-size: 0.875rem;
					padding: 0.3rem 1rem .3rem 1rem;
					transition: all 0.2s ease-in-out;
					display: inline-block;
					}

					/* .survey-cta-link:hover {
					background: #454BF7;
					color: #D9E4FD;
					} */

					.survey-banner-close {
					/* background-image: url('<?php echo esc_url( WP_2FA_URL . 'dist/images/close-icon.svg' ); ?>'); */
					/* background-size: 12px; */
					/* background-repeat: no-repeat; */
					/* background-position: center; */
					/* width: 20px; */
					/* height: 20px; */
					border: none;
					/* border-radius: 50%; */
					/* background-color: #ccc; */
					cursor: pointer;
					position: absolute;
					top: 5px;
					right: 5px;
					z-index: 1;
					background-color: transparent;
					}
					.survey-banner-close:before {
						content: "\f153"/'';
						font: normal 16px/20px dashicons;
					}

					/* ==================== Responsive Design ==================== */
					@media (max-width: 1200px) {
					.survey-banner {
						flex-direction: column;
						text-align: center;
						gap: 1rem;
					}
					}
				</style>

				<?php
			}
		}

		/**
		 * Handles the case where the user actually takes the survey.
		 * Sets a permanent option so the banner never appears again, regardless of plugin updates.
		 *
		 * @return void
		 *
		 * @since 3.1.0
		 */
		public static function survey_taken() {
			// Grab POSTed data.
			$nonce = isset( $_POST['nonce'] ) ? \sanitize_text_field( \wp_unslash( $_POST['nonce'] ) ) : false;

			// Check nonce.
			if ( ! \current_user_can( 'manage_options' ) || empty( $nonce ) || ! $nonce || ! \wp_verify_nonce( $nonce, 'wp_2fa_take_survey_nonce' ) ) {
				\wp_send_json_error( \esc_html__( 'Nonce Verification Failed.', 'wp-2fa' ) );
			}

			\update_site_option( WP_2FA_PREFIX . '_survey_taken', 'yes' );
			// Also set the regular dismissed flag so no edge-case shows the banner before next load.
			\update_site_option( WP_2FA_PREFIX . '_survey_banner_dismissed', 'yes' );

			\wp_send_json_success( \esc_html__( 'Complete.', 'wp-2fa' ) );
		}

		/**
		 * Handle survey banner dismissal.
		 *
		 * @return void
		 *
		 * @since 3.1.0
		 */
		public static function dismiss_survey_banner() {
			// Grab POSTed data.
			$nonce = isset( $_POST['nonce'] ) ? \sanitize_text_field( \wp_unslash( $_POST['nonce'] ) ) : false;

			// Check nonce.
			if ( ! \current_user_can( 'manage_options' ) || empty( $nonce ) || ! $nonce || ! \wp_verify_nonce( $nonce, 'wp_2fa_dismiss_survey_banner_nonce' ) ) {
				\wp_send_json_error( \esc_html__( 'Nonce Verification Failed.', 'wp-2fa' ) );
			}

			\update_site_option( WP_2FA_PREFIX . '_survey_banner_dismissed', 'yes' );

			\wp_send_json_success( \esc_html__( 'Complete.', 'wp-2fa' ) );
		}

		/**
		 * Handle notice dismissal.
		 *
		 * @since 3.0.0
		 *
		 * @return void
		 */
		public static function dismiss_survey_notice() {
			// Grab POSTed data.
			$nonce_check = \check_ajax_referer( 'wp_2fa_dismiss_survey_notice_nonce', 'nonce' );

			if ( ! $nonce_check ) {
				\wp_send_json_error( esc_html__( 'Nonce Verification Failed.', 'wp-2fa' ) );
			}
			// Check nonce.
			if ( ! \current_user_can( 'manage_options' ) ) {
				\wp_send_json_error( esc_html__( 'Not enough privileges.', 'wp-2fa' ) );
			}

			Settings_Utils::update_option( 'wp_2fa_survey_notice_needed', 0 );

			\wp_send_json_success( \esc_html__( 'Complete.', 'wp-2fa' ) );
		}

		/**
		 * Check is this is a multisite setup.
		 *
		 * @return bool
		 *
		 * @since 2.2.0
		 */
		public static function is_multisite() {
			if ( null === self::$is_multisite ) {
				self::$is_multisite = function_exists( 'is_multisite' ) && is_multisite();
			}

			return self::$is_multisite;
		}

		/**
		 * Collects the sites of the current network.
		 *
		 * Cached per network: a request can switch networks, and a list built for
		 * one must not be handed out for another.
		 *
		 * @since 2.5.0
		 */
		public static function get_multi_sites(): array {
			if ( self::is_multisite() ) {
				$network_id = (int) \get_current_network_id();

				if ( ! \is_array( self::$sites ) || ! isset( self::$sites[ $network_id ] ) ) {
					if ( ! \is_array( self::$sites ) ) {
						self::$sites = array();
					}
					self::$sites[ $network_id ] = self::get_sites();
				}

				return self::$sites[ $network_id ];
			}

			return array();
		}

		/**
		 * Query the current network's sites from WPDB.
		 *
		 * Only this network's. The blogs table holds every network of the
		 * installation, and the list used to come from all of it - so saving the
		 * "page per site" setting in one network published setup pages on the
		 * sites of the others.
		 *
		 * @since 3.0.0
		 *
		 * @param int|null $limit — Maximum number of sites to return (null = no limit).
		 *
		 * @return object — Object with keys: blog_id, blogname, domain
		 */
		public static function get_sites( $limit = null ) {
			if ( self::is_multisite() ) {
				global $wpdb;
				$network_id = (int) \get_current_network_id();
				// Build query.
				if ( ! is_null( $limit ) ) {
					$sql = $wpdb->prepare( 'SELECT blog_id, domain FROM ' . $wpdb->blogs . ' WHERE site_id = %d LIMIT %d', $network_id, (int) $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
				} else {
					$sql = $wpdb->prepare( 'SELECT blog_id, domain FROM ' . $wpdb->blogs . ' WHERE site_id = %d', $network_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
				}

				// Execute query.
				$res = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				// Modify result.
				foreach ( $res as $row ) {
					$row->blogname = \esc_html( \get_blog_option( $row->blog_id, 'blogname' ) );
				}
			} else {
				$res           = new \stdClass();
				$res->blog_id  = \get_current_blog_id();
				$res->blogname = \esc_html( \get_bloginfo( 'name' ) );
				$res           = array( $res );
			}

			// Return result.
			return $res;
		}

		/**
		 * Calculating the signature.
		 *
		 * @param array $data - Array with data to create a signature for.
		 *
		 * @since 2.2.2
		 */
		public static function calculate_api_signature( array $data ): string {
			$now   = new \DateTime( 'now', new \DateTimeZone( 'UTC' ) );
			$nonce = $now->getTimestamp();

			$pk_hash               = hash( 'sha512', $data['license_key'] . '|' . $nonce );
			$authentication_string = base64_encode( $pk_hash . '|' . $nonce ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

			return $authentication_string;
		}

		/**
		 * Checks if that is the WP login page or not.
		 *
		 * @return bool
		 *
		 * @since 2.4.1
		 */
		public static function is_wp_login() {
			$abs_path = str_replace( array( '\\', '/' ), DIRECTORY_SEPARATOR, ABSPATH );

			if ( function_exists( 'is_account_page' ) && \is_account_page() ) {
				// The user is on the WooCommerce login page.

				return true;
			}

			// Legacy check using server globals; input is only used for detection
			// not for state changes. Ignore strict-equals and input-validation
			// PHPCS warnings for this read-only check.
			return ( in_array( $abs_path . 'wp-login.php', get_included_files() ) || in_array( $abs_path . 'wp-register.php', get_included_files() ) ) || ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) || '/wp-login.php' == $_SERVER['PHP_SELF']; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.PHP.StrictInArray.MissingTrueStrict
		}

		/**
		 * Check whether we are on an admin and plugin page.
		 *
		 * @since 2.4.1
		 *
		 * @param array|string $slug ID(s) of a plugin page. Possible values: 'general', 'logs', 'about' or array of them.
		 *
		 * @return bool
		 */
		public static function is_admin_page( $slug = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found

			// We're reading the `page` GET var for routing only; nonce
			// verification is not required here. Ignore the PHPCS nonce
			// recommendation for this read-only usage.
			$cur_page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$check    = WP_2FA_PREFIX_PAGE;

			return \is_admin() && ( false !== strpos( $cur_page, $check ) );
		}

		/**
		 * Remove unrelated plugin notices from our plugin pages.
		 *
		 * The work moved to Hide_Admin_Notices, which keeps notices from our other
		 * plugins instead of silencing everything that is not this one. Kept here
		 * because it is a public static that integrations may already call.
		 *
		 * @return void
		 *
		 * @deprecated 4.2.0 Use Hide_Admin_Notices::hide_unrelated_notices().
		 *
		 * @since 2.4.1
		 */
		public static function hide_unrelated_notices() {
			Hide_Admin_Notices::hide_unrelated_notices();
		}

		/**
		 * Creates a nonce for HTML field by given name.
		 *
		 * @param string $nonce_name -The name of the nonce to create.
		 *
		 * @return string
		 *
		 * @since 2.6.0
		 */
		public static function create_data_nonce( string $nonce_name ): string {
			return ' data-nonce="' . \esc_attr( \wp_create_nonce( $nonce_name ) ) . '"';
		}

		/**
		 * Extracts the domain part of the given string.
		 *
		 * @param string $url_to_check - The URL string to be checked.
		 *
		 * @return string
		 *
		 * @since 2.6.0
		 */
		public static function extract_domain( string $url_to_check ): string {
			// get the full domain.
			// $urlparts = parse_url( \site_url() );.

			if ( false !== strpos( $url_to_check, '@' ) ) {
				$domain = \explode( '@', $url_to_check )[1];

				return $domain;
			}
			$urlparts = parse_url( $url_to_check ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			$domain   = $urlparts ['host'];

			// get the TLD and domain.
			$domainparts = explode( '.', $domain );
			$domain      = $domainparts[ count( $domainparts ) - 2 ] . '.' . $domainparts[ count( $domainparts ) - 1 ];

			return $domain;
		}

		/**
		 * Sets the role catalog for the current site, or current network on multisite.
		 *
		 * @return void
		 *
		 * @since 2.2.0
		 * @since 4.4.0 Refreshes the catalog when the current site's roles change during the request.
		 */
		private static function set_roles() {
			$blog_id = \get_current_blog_id();
			$context = self::is_multisite() ? 'network:' . \get_current_network_id() : 'site:' . $blog_id;
			$names   = \wp_roles()->get_names();
			if ( empty( self::$user_roles_wp ) || self::$roles_context !== $context || $names !== ( self::$site_role_names[ $blog_id ] ?? null ) ) {
				$site_role_names = array( $blog_id => $names );
				if ( self::is_multisite() ) {
					// Network policies also apply to roles registered only on a subsite.
					$names    = array();
					$site_ids = \get_sites(
						array(
							'network_id' => \get_current_network_id(),
							'fields'     => 'ids',
							'number'     => 0,
						)
					);
					foreach ( $site_ids as $site_id ) {
						if ( ! isset( $site_role_names[ $site_id ] ) ) {
							$site_role_names[ $site_id ] = ( new \WP_Roles( (int) $site_id ) )->get_names();
						}
						$names += $site_role_names[ $site_id ];
					}
				}

				/*
				 * Built from the slugs, which WordPress keeps unique - not by flipping
				 * the display names, which it does not. Two roles both called
				 * "Editor" used to collapse into one: the other slug vanished from
				 * every selector, failed is_role_exists(), and the provider lookups
				 * for its users threw.
				 *
				 * A name two roles share is told apart by its slug, so the
				 * name-keyed map keeps every role too, and a selector shows two
				 * entries a person can tell apart.
				 */
				$counts = \array_count_values( \array_map( 'strval', $names ) );
				$labels = array();

				foreach ( $names as $slug => $name ) {
					$labels[ (string) $slug ] = 1 < $counts[ (string) $name ] ? \sprintf( '%s (%s)', $name, $slug ) : (string) $name;
				}

				self::$user_roles_wp   = $labels;
				self::$user_roles      = \array_flip( $labels );
				self::$roles_context   = $context;
				self::$site_role_names = $site_role_names;
			}
		}

		/**
		 * Get the high level domain from a given URL using the Public Suffix List.
		 *
		 * @param string $url - The URL to extract the high level domain from.
		 *
		 * @return string|false - The high level domain or false on failure.
		 *
		 * @since 3.0.0
		 */
		public static function wp_get_high_level_domain( $url ) {

			// === CONFIGURATION ===
			$psl_url        = 'https://publicsuffix.org/list/public_suffix_list.dat';
			$cache_filename = 'public_suffix_list.dat';
			$cache_ttl      = DAY_IN_SECONDS; // refresh every 24 hours.

			// === Get uploads directory path ===
			$upload_dir = \wp_upload_dir();
			$cache_dir  = \trailingslashit( $upload_dir['basedir'] );
			$cache_path = $cache_dir . $cache_filename;

			// === Ensure uploads dir exists ===
			if ( ! file_exists( $cache_dir ) ) {
				\wp_mkdir_p( $cache_dir );
			}

			// === Load or refresh Public Suffix List ===
			$psl_data = '';
			if ( file_exists( $cache_path ) && ( time() - filemtime( $cache_path ) ) < $cache_ttl ) {
				// use cached version.
				$psl_data = file_get_contents( $cache_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			} else {
				$response = \wp_remote_get( $psl_url, array( 'timeout' => 10 ) );
				if ( \is_wp_error( $response ) ) {
					// fallback to cached version if available.
					if ( file_exists( $cache_path ) ) {
						$psl_data = file_get_contents( $cache_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					} else {
						return false; // cannot proceed.
					}
				} else {
					$psl_data = \wp_remote_retrieve_body( $response );
					if ( $psl_data ) {
						file_put_contents( $cache_path, $psl_data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					}
				}
			}

			// === Parse PSL into array ===
			$psl = array();
			foreach ( explode( "\n", $psl_data ) as $line ) {
				$line = trim( $line );
				if ( '' === $line || str_starts_with( $line, '//' ) ) {
					continue;
				}
				$psl[] = $line;
			}

			// === Parse input URL ===
			$host = parse_url( $url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			if ( ! $host ) {
				return false;
			}

			$host = strtolower( rtrim( $host, '.' ) );
			if ( strpos( $host, 'www.' ) === 0 ) {
				$host = substr( $host, 4 );
			}

			$parts     = explode( '.', $host );
			$num_parts = count( $parts );
			if ( $num_parts < 2 ) {
				return $host;
			}

			// === Find longest matching PSL rule ===
			$matches = array();
			for ( $i = 0; $i < $num_parts; $i++ ) {
				$slice     = implode( '.', array_slice( $parts, $i ) );
				$wildcard  = '*.' . implode( '.', array_slice( $parts, $i + 1 ) );
				$exception = '!' . $slice;

				if ( in_array( $exception, $psl, true ) ) {
					// Exception rule: one level above suffix.
					return implode( '.', array_slice( $parts, $i - 1 ) );
				}

				if ( in_array( $slice, $psl, true ) || in_array( $wildcard, $psl, true ) ) {
					$matches[] = $slice;
				}
			}

			$public_suffix = $matches ? end( $matches ) : implode( '.', array_slice( $parts, -1 ) );

			// === Build the registrable domain ===
			$public_suffix_parts = explode( '.', $public_suffix );
			$suffix_count        = count( $public_suffix_parts );

			if ( $num_parts <= $suffix_count ) {
				return $host; // e.g., just "co.uk".
			}

			$domain = $parts[ $num_parts - $suffix_count - 1 ] . '.' . $public_suffix;

			return $domain;
		}
	}
}
