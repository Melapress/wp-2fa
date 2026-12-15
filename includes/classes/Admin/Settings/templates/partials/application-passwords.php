<?php
/**
 * Application password policy for both General Settings screens.
 *
 * @package wp-2fa
 * @since   4.4.0
 */

use WP2FA\Admin\Settings_Builder;
use WP2FA\Authenticator\Application_Passwords;

defined( 'ABSPATH' ) || exit;

$configurable  = Application_Passwords::is_configurable();
$options       = Application_Passwords::get_options();
$policy        = Application_Passwords::get_policy();
$stored_policy = Application_Passwords::get_stored_policy();
$descriptions  = array_map(
	static function ( $option ) {
		return $option['description'];
	},
	$options
);
?>

<div class="settings-card" id="application_passwords_wrap">
	<h3 class="section-title">
		<?php esc_html_e( 'Application passwords', 'wp-2fa' ); ?>
		<?php if ( ! $configurable ) : ?>
			<?php echo Settings_Builder::get_premium_badge_html( 'application-passwords' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php endif; ?>
	</h3>

	<?php if ( ! $configurable && null !== $stored_policy && Application_Passwords::ALLOW_ALL !== $stored_policy ) : ?>
		<p class="description">
			<?php
			printf(
				/* translators: %s: the current application password policy. */
				esc_html__( 'The saved policy is still enforced: %s. An active Premium license is required to change it.', 'wp-2fa' ),
				esc_html( $options[ $stored_policy ]['label'] )
			);
			?>
		</p>
	<?php endif; ?>

	<?php Settings_Builder::premium_gate_open( $configurable ); ?>
	<p class="description description-settings-card">
		<?php esc_html_e( "Application passwords allow apps and services to connect to your website on a user's behalf, even when that user has 2FA configured. When using an application password, these apps and services can access your website through the WordPress API without being asked for a 2FA code. They have the same permissions as the user's account. Use this setting to choose which users can use application passwords.", 'wp-2fa' ); ?>
		<a class="wp2fa-app-passwords-learn-more" href="https://melapress.com/support/kb/control-application-password-authentication/?utm_source=plugin&amp;utm_medium=wp2fa&amp;utm_campaign=application_passwords_setting" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'wp-2fa' ); ?></a>
	</p>

	<div class="form-group settings-row">
		<label class="settings-label" for="application_passwords"><?php esc_html_e( 'Allow application passwords', 'wp-2fa' ); ?></label>
		<div class="settings-control wp2fa-app-passwords-control">
			<select id="application_passwords" aria-describedby="application_passwords_description"
				<?php if ( $configurable ) : ?>
					name="<?php echo esc_attr( WP_2FA_SETTINGS_NAME . '[' . Application_Passwords::SETTING . ']' ); ?>"
				<?php else : ?>
					disabled
				<?php endif; ?>
			>
				<?php foreach ( $options as $value => $option ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $policy, $value ); ?>><?php echo esc_html( $option['label'] ); ?></option>
				<?php endforeach; ?>
			</select>
			<p class="description" id="application_passwords_description" aria-live="polite">
				<?php echo esc_html( $descriptions[ $policy ] ); ?>
			</p>

			<?php
			Settings_Builder::build_option(
				array(
					'type'      => 'tip',
					'label'     => __( 'Good practice', 'wp-2fa' ),
					'tip_class' => 'wp2fa-app-passwords-tip',
					'text'      => esc_html__( 'When connecting an app or integration, create a dedicated user with only the role it needs and generate the application password for that user.', 'wp-2fa' )
						. '<br>'
						. esc_html__( "2FA includes every 2FA method, passkeys and security keys. Blocked users can't create application passwords, and existing ones stop working until the setting allows them again.", 'wp-2fa' ),
				)
			);

			?>
		</div>
	</div>
	<?php Settings_Builder::premium_gate_close(); ?>
</div>

<?php if ( $configurable ) : ?>
	<script>
	(function () {
		var select = document.getElementById( 'application_passwords' );
		var hint = document.getElementById( 'application_passwords_description' );
		var descriptions = <?php echo wp_json_encode( $descriptions, JSON_HEX_TAG ); ?>;
		select.addEventListener( 'change', function () {
			hint.textContent = descriptions[ select.value ];
		} );
	}());
	</script>
<?php endif; ?>

<style>
	#application_passwords_wrap .wp2fa-app-passwords-learn-more {
		pointer-events: auto;
	}
	#application_passwords_wrap .wp2fa-app-passwords-control {
		max-width: 860px;
	}
	#application_passwords_wrap #application_passwords {
		width: 100%;
		max-width: 420px;
	}
	#application_passwords_wrap #application_passwords_description {
		max-width: 640px;
		line-height: 1.5;
	}
	#application_passwords_wrap .wp2fa-app-passwords-tip {
		background: #f6f7f7;
		border: 0;
		border-left: 4px solid #72aee6;
		border-radius: 0;
		margin: 12px 0;
		padding: 8px 12px;
	}
	#application_passwords_wrap .wp2fa-app-passwords-tip ul {
		margin: 6px 0 0;
	}
</style>
