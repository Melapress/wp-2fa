<?php
/**
 * Email settings class.
 *
 * @package    wp2fa
 * @subpackage settings-pages
 * @copyright  2026 Melapress
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 * @link       https://wordpress.org/plugins/wp-2fa/
 */

namespace WP2FA\Admin\SettingsPages;

use WP2FA\Email_Template;
use WP2FA\Utils\Debugging;
use WP2FA\Admin\Settings_Page;
use WP2FA\Utils\Settings_Utils;
use WP2FA\Admin\Helpers\WP_Helper;
use WP2FA\Admin\Controllers\Settings;
use WP2FA\Admin\Helpers\Email_Templates;

/**
 * Email settings tab
 */
if ( ! class_exists( '\WP2FA\Admin\SettingsPages\Settings_Page_Email' ) ) {
	/**
	 * Settings_Page_Email - Class for handling email settings
	 *
	 * @since 2.0.0
	 */
	class Settings_Page_Email {

		/**
		 * Settings notice code for a blank template field reverting to its default.
		 *
		 * @since 4.4.0
		 */
		private const DEFAULT_TEMPLATE_NOTICE = 'email_template_used_default';

		/**
		 * Render the settings
		 *
		 * @return void
		 *
		 * @since 2.0.0
		 */
		public static function render() {
			if ( ! \current_user_can( 'manage_options' ) ) {
				return;
			}

			\settings_fields( WP_2FA_EMAIL_SETTINGS_NAME );
			self::email_from_settings();
			self::email_settings();
			\submit_button( \esc_html__( 'Save email settings and templates', 'wp-2fa' ) );
		}

		/**
		 * Handle saving email options to the network main site options.
		 *
		 * @return void
		 *
		 * @since 2.0.0
		 * @since 4.4.0 Show when blank template fields use their default content.
		 */
		public static function update_wp2fa_network_options() {
			if ( ! \current_user_can( 'manage_options' ) ) {
				return;
			}

			if ( isset( $_POST['email_from_setting'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$options = self::validate_and_sanitize( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

				if ( isset( $_POST['email_from_setting'] ) && 'use-custom-email' === $_POST['email_from_setting'] && isset( $_POST['custom_from_display_name'] ) && empty( $_POST['custom_from_display_name'] ) || isset( $_POST['email_from_setting'] ) && 'use-custom-email' === $_POST['email_from_setting'] && isset( $_POST['custom_from_email_address'] ) && empty( $_POST['custom_from_email_address'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					Settings_Page::set_network_admin_notice( 'error' );
					// redirect back to our options page.
					\wp_safe_redirect(
						\add_query_arg(
							array(
								'page' => 'wp-2fa-settings',
								'tab'  => 'email-settings',
							),
							\network_admin_url( 'admin.php' )
						)
					);
					exit;
				}

				Settings_Utils::update_option( WP_2FA_EMAIL_SETTINGS_NAME, $options );
			}

			$messages = \array_column( \get_settings_errors( WP_2FA_EMAIL_SETTINGS_NAME ), 'message', 'code' );
			Settings_Page::set_network_admin_notice( 'success', $messages[ self::DEFAULT_TEMPLATE_NOTICE ] ?? '' );
			// redirect back to our options page.
			\wp_safe_redirect(
				\add_query_arg(
					array(
						'page' => 'wp-2fa-settings',
						'tab'  => 'email-settings',
					),
					\network_admin_url( 'admin.php' )
				)
			);
			exit;
		}

		/**
		 * Email settings
		 *
		 * @return void
		 *
		 * @since 2.0.0
		 */
		private static function email_from_settings() {
			?>
			<h3><?php \esc_html_e( 'Which email address should the plugin use as a from address?', 'wp-2fa' ); ?></h3>
			<p class="description">
				<?php \esc_html_e( 'Use these settings to customize the "from" name and email address for all correspondence sent from our plugin.', 'wp-2fa' ); ?>
			</p>
			<table class="form-table">
				<tbody>
					<tr>
						<th><label for="wp-2fa-method"><?php \esc_html_e( 'From email & name', 'wp-2fa' ); ?></label>
						</th>
						<td>
							<fieldset class="contains-hidden-inputs">
								<label for="use-defaults">
									<input type="radio" name="email_from_setting" id="use-defaults" value="use-defaults"
									<?php \checked( Email_Templates::get_wp2fa_email_templates( 'email_from_setting' ), 'use-defaults' ); ?>
									>
								<span><?php \esc_html_e( 'Use the email address', 'wp-2fa' ); ?> <?php echo Settings_Page::get_default_email_address(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
								</label>
								<br/>
								<label for="use-custom-email">
									<input type="radio" name="email_from_setting" id="use-custom-email" value="use-custom-email"
									<?php \checked( Email_Templates::get_wp2fa_email_templates( 'email_from_setting' ), 'use-custom-email' ); ?>
									data-unhide-when-checked=".custom-from-inputs">
									<span><?php \esc_html_e( 'Use another email address', 'wp-2fa' ); ?></span>
								</label>
								<fieldset class="hidden custom-from-inputs">
									<p class="description">
										<?php \esc_html_e( 'A \'From email\' address with a domain different than that of your website domain name, or with a domain that the hosting does not relay might cause the notification emails to be blocked, marked as spam, or not delivered at all. If you are not 100% sure about this change, consult with your web host.', 'wp-2fa' ); ?>
									</p>
									<br/>
									<span><?php \esc_html_e( 'Email Address:', 'wp-2fa' ); ?></span> <input type="text" id="custom_from_email_address" name="custom_from_email_address" value="<?php echo \esc_attr( Email_Templates::get_wp2fa_email_templates( 'custom_from_email_address' ) ); ?>"><br><br>
									<span><?php \esc_html_e( 'Display Name:', 'wp-2fa' ); ?></span> <input type="text" id="custom_from_display_name" name="custom_from_display_name" value="<?php echo \esc_attr( Email_Templates::get_wp2fa_email_templates( 'custom_from_display_name' ) ); ?>">
								</fieldset>

							</fieldset>
						</td>
					</tr>
				</tbody>
			</table>
			<div class="description"><i><?php
				printf(
					/* translators: %s: link to the contact page, already wrapped in an anchor. */
					\esc_html__( 'Tip: The \'From email\' address should match your website domain. If the "from address" does not match your website domain, the emails may be blocked or marked as spam. If you are not sure about this please consult with your website administrator / developer or %s for more information.', 'wp-2fa' ),
					'<a href="' . \esc_url( 'https://melapress.com/contact/?utm_source=plugin&utm_medium=wp2fa&utm_campaign=from_email_address' ) . '" target="_blank">'
						. \esc_html__( 'contact us', 'wp-2fa' )
						. '</a>'
				);
				?></i></div>
			<br>
			<hr>

			<h3><?php \esc_html_e( 'Email delivery test', 'wp-2fa' ); ?></h3>
			<p class="description">
				<?php
				echo \wp_sprintf(
					/* translators: %1$s: the link to the email delivery guide, already wrapped in an anchor. */
					\esc_html__( 'Send a test email to confirm your site can deliver 2FA codes by email. Delivery issues are usually caused by SMTP or hosting configuration. %1$s.', 'wp-2fa' ),
					\wp_sprintf( '<a href="%s" target="_blank">%s</a>', 'https://melapress.com/support/kb/troubleshoot-2fa-email-delivery/?utm_source=plugin&utm_medium=wp2fa&utm_campaign=guide_troubleshoot_2fa_email_delivery&utm_content=test_email_help_text', \esc_html__( 'Learn more about email deliverability', 'wp-2fa' ) )
				);
				?>
			</p>
			<p>
				<button type="button" name="test_email_config_test"
						class="button js-button-test-email-trigger"
						data-email-id="config_test"
						<?php echo WP_Helper::create_data_nonce( 'wp-2fa-email-test-config_test' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<?php \esc_html_e( 'Test email delivery', 'wp-2fa' ); ?>
				</button>
			</p>

			<br>
			<hr>

			<?php
		}

		/**
		 * Creates the email notification definitions.
		 *
		 * @return Email_Template[]
		 *
		 * @since 2.0.0
		 */
		public static function get_email_notification_definitions() {

			$backup_codes = new Email_Template(
				'user_backup_codes',
				\esc_html__( 'User backup codes email', 'wp-2fa' ),
				\esc_html__( 'This email can be sent to a user once backup codes are generated.', 'wp-2fa' )
			);
			$backup_codes->set_can_be_toggled( false );

			$result = array(
				new Email_Template(
					'login_code_setup',
					\esc_html__( '2FA setup code email', 'wp-2fa' ),
					\esc_html__( 'This is the email sent to a user when setting up 2FA via email.', 'wp-2fa' )
				),
				new Email_Template(
					'login_code',
					\esc_html__( 'Login code email', 'wp-2fa' ),
					\esc_html__( 'This is the email sent to a user when a login code is required.', 'wp-2fa' )
				),
				new Email_Template(
					'account_locked',
					\esc_html__( 'User account locked email', 'wp-2fa' ),
					\esc_html__( 'This is the email sent to a user when their account has been locked.', 'wp-2fa' )
				),
				new Email_Template(
					'account_unlocked',
					\esc_html__( 'User account unlocked email', 'wp-2fa' ),
					\esc_html__( 'This is the email sent to a user when the user\'s account has been unlocked.', 'wp-2fa' )
				),
				$backup_codes,
			);

			/**
			 * Add an option for external providers to implement their own email template settings for the settings tab.
			 *
			 * @param array $result - The array with all the email templates.
			 *
			 * @since 2.0.0
			 */
			$result = \apply_filters( WP_2FA_PREFIX . 'email_notification_definitions', $result );

			if ( count( $result ) > 6 ) {
				$result[0]->set_can_be_toggled( false );
				$result[1]->set_can_be_toggled( false );
				$result[2]->set_can_be_toggled( false );
				$result[3]->set_email_content_id( 'user_account_locked' );
				$result[4]->set_email_content_id( 'user_account_unlocked' );
				$result[5]->set_can_be_toggled( false );
			} else {
				$result[0]->set_can_be_toggled( false );
				$result[1]->set_can_be_toggled( false );
				$result[2]->set_email_content_id( 'user_account_locked' );
				$result[3]->set_email_content_id( 'user_account_unlocked' );
				$result[4]->set_can_be_toggled( false );
			}
			return $result;
		}

		/**
		 * Validate email templates before saving
		 *
		 * @since 2.0.0
		 * @since 4.4.0 Unset blank submitted template fields so they use defaults.
		 */
		public static function validate_and_sanitize() {

			// Bail if user doesn't have permissions to be here.
			if ( ! Settings_Page::can_manage_settings() ) {
				return Settings_Utils::get_option( WP_2FA_EMAIL_SETTINGS_NAME, array() );
			}

			Debugging::log( 'Validating WP 2FA E-mail settings.' );

			if ( empty( $_POST ) || ! isset( $_POST['_wpnonce'] ) || empty( $_POST['_wpnonce'] ) || ! \wp_verify_nonce( $_POST['_wpnonce'], WP_2FA_PREFIX . 'email_settings-options' ) && ! \wp_verify_nonce( $_POST['_wpnonce'], WP_2FA_PREFIX . 'settings-options' ) || ! \wp_verify_nonce( $_POST['_wpnonce'], WP_2FA_PREFIX . 'email_settings-options' ) && ! \wp_verify_nonce( $_POST['_wpnonce'], WP_2FA_PREFIX . 'settings-options' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				die( \esc_html__( 'Nonce verification failed.', 'wp-2fa' ) );
			}

			$output = array();

			if ( isset( $_POST['email_from_setting'] ) && 'use-defaults' === $_POST['email_from_setting'] || isset( $_POST['email_from_setting'] ) && 'use-custom-email' === $_POST['email_from_setting'] ) {
				$output['email_from_setting'] = \sanitize_text_field( \wp_unslash( $_POST['email_from_setting'] ) );
			}

			$output = self::sanitize_from_fields( $output );

			if ( isset( $_POST['login_code_email_subject'] ) ) {
				$output['login_code_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['login_code_email_subject'] ) );
			}

			if ( isset( $_POST['login_code_email_body'] ) ) {
				$output['login_code_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['login_code_email_body'] ) ) );
			}

			if ( isset( $_POST['login_code_setup_email_subject'] ) ) {
				$output['login_code_setup_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['login_code_setup_email_subject'] ) );
			}

			if ( isset( $_POST['login_code_setup_email_body'] ) ) {
				$output['login_code_setup_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['login_code_setup_email_body'] ) ) );
			}

			if ( isset( $_POST['user_account_locked_email_subject'] ) ) {
				$output['user_account_locked_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['user_account_locked_email_subject'] ) );
			}

			if ( isset( $_POST['user_account_locked_email_body'] ) ) {
				$output['user_account_locked_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['user_account_locked_email_body'] ) ) );
			}

			if ( isset( $_POST['user_account_unlocked_email_subject'] ) ) {
				$output['user_account_unlocked_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['user_account_unlocked_email_subject'] ) );
			}

			if ( isset( $_POST['user_account_unlocked_email_body'] ) ) {
				$output['user_account_unlocked_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['user_account_unlocked_email_body'] ) ) );
			}


			if ( isset( $_POST['send_account_locked_email'] ) ) {
				$output['send_account_locked_email'] = 'enable_account_locked_email' === $_POST['send_account_locked_email'] ? 'enable_account_locked_email' : '';
			}

			if ( isset( $_POST['send_account_unlocked_email'] ) ) {
				$output['send_account_unlocked_email'] = 'enable_account_unlocked_email' === $_POST['send_account_unlocked_email'] ? 'enable_account_unlocked_email' : '';
			}

			if ( isset( $_POST['send_login_code_email'] ) ) {
				$output['send_login_code_email'] = 'enable_send_login_code_email' === $_POST['send_login_code_email'] ? 'enable_send_login_code_email' : '';
			}

			if ( isset( $_POST['user_backup_codes_email_subject'] ) ) {
				$output['user_backup_codes_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['user_backup_codes_email_subject'] ) );
			}

			if ( isset( $_POST['user_backup_codes_email_body'] ) ) {
				$output['user_backup_codes_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['user_backup_codes_email_body'] ) ) );
			}

			/**
			 * Filter the values we are about to store in the plugin settings.
			 *
			 * @param array $output - The output array with all the data we will store in the settings.
			 *
			 * @since 2.0.0
			 */
			$existing = Settings_Utils::get_option( WP_2FA_EMAIL_SETTINGS_NAME, array() );
			$output   = \array_merge( \is_array( $existing ) ? $existing : array(), $output );
			$output   = \apply_filters( WP_2FA_PREFIX . 'filter_output_email_template_content', $output );
			if ( \is_array( $output ) ) {
				$output = self::remove_blank_template_fields( $output );
			}

			Debugging::log( 'Prepared WP 2FA E-mail settings.' );

			// Remove duplicates from settings errors. We do this as this sanitization callback is actually fired twice, so we end up with duplicates when saving the settings for the FIRST TIME only. The issue is not present once the settings are in the DB as the sanitization wont fire again. For details on this core issue - https://core.trac.wordpress.org/ticket/21989.
			global $wp_settings_errors;
			if ( isset( $wp_settings_errors ) ) {
				$errors             = array_map( 'unserialize', array_unique( array_map( 'serialize', $wp_settings_errors ) ) );
				$wp_settings_errors = $errors; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}

			if ( isset( $output ) ) {
				return $output;
			} else {
				return;
			}
		}

		/**
		 * The sender fields, checked - shared by both settings screens.
		 *
		 * An invalid address used to be reported as "not updated" and then
		 * stored anyway, through sanitize_email(), which turns it into an empty
		 * string. The mode stayed on the custom sender, so every WP 2FA email went
		 * out as "From: Name <>" - which PHPMailer refuses, and with it the login
		 * codes of every email 2FA user. An empty display name blanked the
		 * address as well.
		 *
		 * Now a field is only written when its new value is valid; otherwise it
		 * is left out, and the save keeps what was stored. The custom sender
		 * cannot be left on without a usable address: it falls back to the
		 * default sender, and says so.
		 *
		 * @param array $output - The settings collected so far.
		 *
		 * @return array
		 *
		 * @since 4.2.0
		 */
		private static function sanitize_from_fields( array $output ): array {
			$custom = 'use-custom-email' === ( $output['email_from_setting'] ?? '' );
			$stored = Settings_Utils::get_option( WP_2FA_EMAIL_SETTINGS_NAME, array() );

			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by the callers.
			if ( isset( $_POST['custom_from_email_address'] ) ) {
				$address = \trim( (string) \wp_unslash( $_POST['custom_from_email_address'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

				if ( '' === $address ) {
					if ( $custom ) {
						\add_settings_error( WP_2FA_SETTINGS_NAME, 'email_from_settings_error', \esc_html__( 'Please provide an email address', 'wp-2fa' ), 'error' );
					}
				} elseif ( ! \is_email( $address ) || ! \filter_var( $address, FILTER_VALIDATE_EMAIL ) ) {
					\add_settings_error( WP_2FA_SETTINGS_NAME, 'email_invalid_settings_error', \esc_html__( 'Please provide a valid email address. Your email address has not been updated.', 'wp-2fa' ), 'error' );
				} else {
					$output['custom_from_email_address'] = \sanitize_email( $address );
					Settings_Utils::delete_option( 'dismiss_notice_mail_domain' );
				}
			}

			if ( ! isset( $_POST['email_from_setting'] ) ) {
				Settings_Utils::delete_option( 'dismiss_notice_mail_domain' );
			}

			if ( isset( $_POST['custom_from_display_name'] ) ) {
				$name = \sanitize_text_field( \wp_unslash( $_POST['custom_from_display_name'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

				if ( '' === $name ) {
					if ( $custom ) {
						\add_settings_error( WP_2FA_SETTINGS_NAME, 'display_name_settings_error', \esc_html__( 'Please provide a display name.', 'wp-2fa' ), 'error' );
					}
				} elseif ( \preg_match( "/<\/?\w+((\s+\w+(\s*=\s*(?:\".*?\"|'.*?'|[^'\">\s]+))?)+\s*|\s*)\/?>/", $name ) ) {
					\add_settings_error( WP_2FA_SETTINGS_NAME, 'display_name_invalid_settings_error', \esc_html__( 'Please only use alphanumeric text. Your display name has not been updated.', 'wp-2fa' ), 'error' );
				} else {
					$output['custom_from_display_name'] = $name;
				}
			}
			// phpcs:enable

			// The custom sender needs an address: the one saved now, or the one already stored.
			if ( $custom ) {
				$address = $output['custom_from_email_address'] ?? ( \is_array( $stored ) ? (string) ( $stored['custom_from_email_address'] ?? '' ) : '' );

				if ( ! \is_email( $address ) ) {
					$output['email_from_setting'] = 'use-defaults';
					\add_settings_error( WP_2FA_SETTINGS_NAME, 'email_from_reverted', \esc_html__( 'There is no valid custom sender address, so emails are sent from the default address.', 'wp-2fa' ), 'error' );
				}
			}

			return $output;
		}

		/**
		 * Validate email templates before saving from the new settings screen.
		 *
		 * @param bool $merge_existing Whether to include stored options in the returned settings.
		 *
		 * @return array|null Sanitized settings.
		 *
		 * @since 3.1.1.2
		 * @since 4.4.0 Support merging stored settings before unsetting blank submitted template fields.
		 */
		public static function validate_and_sanitize_new( bool $merge_existing = false ) {

			// Bail if user doesn't have permissions to be here.
			if ( ! Settings_Page::can_manage_settings() ) {
				return Settings_Utils::get_option( WP_2FA_EMAIL_SETTINGS_NAME, array() );
			}

			$output = array();

			if ( isset( $_POST['email_from_setting'] ) && 'use-defaults' === $_POST['email_from_setting'] || isset( $_POST['email_from_setting'] ) && 'use-custom-email' === $_POST['email_from_setting'] ) {
				$output['email_from_setting'] = \sanitize_text_field( \wp_unslash( $_POST['email_from_setting'] ) );
			}

			$output = self::sanitize_from_fields( $output );

			if ( isset( $_POST['login_code_email_subject'] ) ) {
				$output['login_code_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['login_code_email_subject'] ) );
			}

			if ( isset( $_POST['login_code_email_body'] ) ) {
				$output['login_code_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['login_code_email_body'] ) ) );
			}

			if ( isset( $_POST['login_code_setup_email_subject'] ) ) {
				$output['login_code_setup_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['login_code_setup_email_subject'] ) );
			}

			if ( isset( $_POST['login_code_setup_email_body'] ) ) {
				$output['login_code_setup_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['login_code_setup_email_body'] ) ) );
			}

			if ( isset( $_POST['user_account_locked_email_subject'] ) ) {
				$output['user_account_locked_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['user_account_locked_email_subject'] ) );
			}

			if ( isset( $_POST['user_account_locked_email_body'] ) ) {
				$output['user_account_locked_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['user_account_locked_email_body'] ) ) );
			}

			if ( isset( $_POST['user_account_unlocked_email_subject'] ) ) {
				$output['user_account_unlocked_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['user_account_unlocked_email_subject'] ) );
			}

			if ( isset( $_POST['user_account_unlocked_email_body'] ) ) {
				$output['user_account_unlocked_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['user_account_unlocked_email_body'] ) ) );
			}


			if ( isset( $_POST['send_account_locked_email'] ) ) {
				$output['send_account_locked_email'] = 'enable_account_locked_email' === $_POST['send_account_locked_email'] ? 'enable_account_locked_email' : '';
			}

			if ( isset( $_POST['send_account_unlocked_email'] ) ) {
				$output['send_account_unlocked_email'] = 'enable_account_unlocked_email' === $_POST['send_account_unlocked_email'] ? 'enable_account_unlocked_email' : '';
			}

			if ( isset( $_POST['send_login_code_email'] ) ) {
				$output['send_login_code_email'] = 'enable_send_login_code_email' === $_POST['send_login_code_email'] ? 'enable_send_login_code_email' : '';
			}

			if ( isset( $_POST['user_backup_codes_email_subject'] ) ) {
				$output['user_backup_codes_email_subject'] = \wp_kses_post( \wp_unslash( $_POST['user_backup_codes_email_subject'] ) );
			}

			if ( isset( $_POST['user_backup_codes_email_body'] ) ) {
				$output['user_backup_codes_email_body'] = \wpautop( \wp_kses_post( \wp_unslash( $_POST['user_backup_codes_email_body'] ) ) );
			}

			/**
			 * Filter the values we are about to store in the plugin settings.
			 *
			 * @param array $output - The output array with all the data we will store in the settings.
			 *
			 * @since 2.0.0
			 */
			$output = \apply_filters( WP_2FA_PREFIX . 'filter_output_email_template_content', $output );
			if ( \is_array( $output ) ) {
				if ( $merge_existing ) {
					// The settings script sends an explicit empty value for a rendered, unchecked toggle.
					foreach ( array( 'send_account_locked_email', 'send_account_unlocked_email', 'send_login_code_email', 'send_not_setup_2fa_email' ) as $toggle ) {
						if ( ! \array_key_exists( $toggle, $_POST ) ) {
							unset( $output[ $toggle ] );
						}
					}

					$existing = Settings_Utils::get_option( WP_2FA_EMAIL_SETTINGS_NAME );
					if ( \is_array( $existing ) ) {
						$output = \array_merge( $existing, $output );
					}
				}
				$output = self::remove_blank_template_fields( $output );
			}

			// Remove duplicates from settings errors. We do this as this sanitization callback is actually fired twice, so we end up with duplicates when saving the settings for the FIRST TIME only. The issue is not present once the settings are in the DB as the sanitization wont fire again. For details on this core issue - https://core.trac.wordpress.org/ticket/21989.
			global $wp_settings_errors;
			if ( isset( $wp_settings_errors ) ) {
				$errors             = array_map( 'unserialize', array_unique( array_map( 'serialize', $wp_settings_errors ) ) );
				$wp_settings_errors = $errors; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}

			if ( isset( $output ) ) {
				return $output;
			} else {
				return;
			}
		}

		/**
		 * Remove blank submitted email template overrides, including those added by providers.
		 *
		 * @param array $output The sanitized email settings.
		 *
		 * @return array Email settings with blank submitted template fields cleared.
		 *
		 * @since 4.4.0
		 */
		private static function remove_blank_template_fields( array $output ): array {
			$used_default = false;
			foreach ( $output as $name => $value ) {
				if ( isset( $_POST[ $name ] ) && \is_string( $name ) && \is_string( $value )
					&& 1 === \preg_match( '/_email_(?:subject|body)\z/', $name ) && Email_Templates::is_blank( $value ) ) {
					unset( $output[ $name ] );
					$used_default = true;
				}
			}

			if ( $used_default ) {
				\add_settings_error(
					WP_2FA_EMAIL_SETTINGS_NAME,
					self::DEFAULT_TEMPLATE_NOTICE,
					\esc_html__( 'Blank email template fields will use their default content.', 'wp-2fa' ),
					'warning'
				);
			}

			return $output;
		}

		/**
		 * Email settings
		 *
		 * @return void
		 *
		 * @since 2.0.0
		 */
		private static function email_settings() {
			$custom_user_page_id = Settings::check_setting_in_all_roles( 'custom-user-page-id' );
			if ( empty( $custom_user_page_id ) ) {
				$custom_user_page_id = Settings::check_setting_in_all_roles( 'custom-user-page-url' );
			}
			$email_template_definitions = self::get_email_notification_definitions();
			?>
			<h1><?php \esc_html_e( 'Email Templates', 'wp-2fa' ); ?></h1>
				<?php foreach ( $email_template_definitions as $email_template ) { ?>
					<?php $template_id = $email_template->get_id(); ?>
					<h3><?php echo \esc_html( $email_template->get_title() ); ?></h3>
					<p class="description"><?php echo $email_template->get_description();  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					<table class="form-table">
						<tbody>
							<?php if ( $email_template->can_be_toggled() ) { ?>
							<tr>
								<th><label for="send_<?php echo \esc_attr( $template_id ); ?>_email"><?php \esc_html_e( 'Send this email', 'wp-2fa' ); ?></label></th>
								<td>
									<fieldset>
										<input type="hidden" name="send_<?php echo \esc_attr( $template_id ); ?>_email" value="">
										<input type="checkbox" id="send_<?php echo \esc_attr( $template_id ); ?>_email" name="send_<?php echo \esc_attr( $template_id ); ?>_email" value="enable_<?php echo \esc_attr( $template_id ); ?>_email"
										<?php \checked( 'enable_' . $template_id . '_email', Email_Templates::get_wp2fa_email_templates( 'send_' . $template_id . '_email' ) ); ?>
										>
										<label for="send_<?php echo \esc_attr( $template_id ); ?>_email"><?php \esc_html_e( 'Uncheck to disable this message.', 'wp-2fa' ); ?></label>
									</fieldset>
								</td>
							</tr>
						<?php } ?>
							<?php $template_id = $email_template->get_email_content_id(); ?>
							<tr>
								<th><label for="<?php echo \esc_attr( $template_id ); ?>_email_subject"><?php \esc_html_e( 'Email subject', 'wp-2fa' ); ?></label></th>
								<td>
									<fieldset>
										<input type="text" id="<?php echo \esc_attr( $template_id ); ?>_email_subject" name="<?php echo \esc_attr( $template_id ); ?>_email_subject" class="large-text" value="<?php echo \esc_attr( Email_Templates::get_wp2fa_email_templates( $template_id . '_email_subject' ) ); ?>">
									</fieldset>
								</td>
							</tr>
							<tr>
								<th>
									<label for="<?php echo \esc_attr( $template_id ); ?>_email_body"><?php \esc_html_e( 'Email body', 'wp-2fa' ); ?></label>
									</br>
									<label for="<?php echo \esc_attr( $template_id ); ?>_email_tags" style="font-weight: 400;"><?php \esc_html_e( 'Available template tags:', 'wp-2fa' ); ?></label>
									</br>
									</br>
									<span style="font-weight: 400;">
										{site_url}</br>
										{site_name}</br>
										{grace_period}</br>
										{user_login_name}</br>
										{user_first_name}</br>
										{user_last_name}</br>
										{user_display_name}</br>
										{login_code}</br>
										{user_ip_address}</br>
										{backup_codes}
										{admin_email}
										{wp_admin_email}
										<?php
										if ( ! empty( $custom_user_page_id ) ) {
											echo '</br>{2fa_settings_page_url}';
										}
										?>
									</span>
								</th>
								<td>
									<fieldset>
										<?php
										$message   = Email_Templates::get_wp2fa_email_templates( $template_id . '_email_body' );
										$content   = $message;
										$editor_id = $template_id . '_email_body';
										$settings  = array(
											'media_buttons' => false,
											'editor_height' => 200,
										);
										\wp_editor( $content, $editor_id, $settings );
										?>
									</fieldset>
									<p>
										<button type="button" name="test_email_<?php echo \esc_attr( $template_id ); ?>"
												class="button js-button-test-email-trigger"
												data-email-id="<?php echo \esc_attr( $template_id ); ?>"
												<?php echo WP_Helper::create_data_nonce( 'wp-2fa-email-test-' . $template_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
											<?php \esc_html_e( 'Send test email', 'wp-2fa' ); ?>
										</button>
									</p>
								</td>
							</tr>
						</tbody>
					</table>
					<br>
					<hr>
				<?php } ?>
			<?php
			$additional_content = \apply_filters( WP_2FA_PREFIX . 'append_to_email_and_sms_template_settings', '' );
			echo \wp_kses_post( $additional_content );
		}
	}
}
