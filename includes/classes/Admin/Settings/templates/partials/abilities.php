<?php
/**
 * AI MCP & API Access settings.
 *
 * @package WP2FA\Admin
 */

use WP2FA\Abilities\Abilities;
use WP2FA\Abilities\Policy_Abilities;
use WP2FA\Admin\Settings_Builder;

if ( ! defined( 'ABSPATH' ) || ! Abilities::is_supported() ) {
	return;
}

$abilities_controls = Abilities::settings_controls();
$abilities_groups   = array(
	'enabled' => array(
		'label'   => __( 'Allowed abilities', 'wp-2fa' ),
		'toggles' => array(
			'read'  => array(
				'label' => __( 'Enable read-only abilities', 'wp-2fa' ),
				'help'  => __( "Lets connected tools read 2FA information, such as users' 2FA status and the 2FA policy.", 'wp-2fa' ),
			),
			'write' => array(
				'label' => __( 'Enable write abilities', 'wp-2fa' ),
				'help'  => sprintf(
					/* translators: %s: WordPress filter name. */
					__( "Lets connected tools ask to make changes, such as resetting a user's 2FA. When a connected tool asks to make a change, WP 2FA prepares a preview. Nothing changes until the administrator the tool connects as signs in to the WordPress dashboard again, reviews the preview, and approves it. By default, tools that connect with an application password can only use read-only abilities, even when write abilities are on. Developers can allow specific write abilities for an application password with the %s filter.", 'wp-2fa' ),
					'wp_2fa_ability_application_password_scope'
				),
			),
		),
	),
	'sharing' => array(
		'label'   => __( 'Connections', 'wp-2fa' ),
		'toggles' => array(
			'mcp'  => array(
				'label' => __( 'Make abilities available to MCP clients', 'wp-2fa' ),
				'help'  => __( 'Lets AI assistants and other tools use abilities through MCP.', 'wp-2fa' ),
			),
			'rest' => array(
				'label' => __( 'Make abilities available through the REST API', 'wp-2fa' ),
				'help'  => __( 'Lets custom code, scripts, and apps use abilities through the WordPress REST API.', 'wp-2fa' ),
			),
		),
	),
);
$premium            = Abilities::premium();
$available          = array(
	'get-2fa-status'              => array(
		'label' => __( "Get users' 2FA status", 'wp-2fa' ),
		'read'  => true,
	),
	Policy_Abilities::READ        => array(
		'label' => __( 'Get the site-wide 2FA policy', 'wp-2fa' ),
		'read'  => true,
	),
	'reset-2fa-configuration'     => array( 'label' => __( "Reset users' 2FA configuration", 'wp-2fa' ) ),
	'grant-one-time-bypass'       => array(
		'label'   => __( 'Grant a one-time 2FA bypass', 'wp-2fa' ),
		'premium' => true,
	),
	'reset-trusted-devices'       => array(
		'label'   => __( "Reset users' trusted devices", 'wp-2fa' ),
		'premium' => true,
	),
	Policy_Abilities::ENFORCEMENT => array(
		'label'   => __( 'Set who must use 2FA', 'wp-2fa' ),
		'premium' => true,
	),
	Policy_Abilities::GRACE       => array(
		'label'   => __( 'Set the 2FA grace period', 'wp-2fa' ),
		'premium' => true,
	),
	Policy_Abilities::METHODS     => array(
		'label'   => __( 'Enable or disable 2FA methods', 'wp-2fa' ),
		'premium' => true,
	),
	Policy_Abilities::EXCLUSIONS  => array(
		'label'   => __( 'Change 2FA exclusions', 'wp-2fa' ),
		'premium' => true,
	),
);
if ( is_multisite() ) {
	$available = array_diff_key( $available, array_flip( array_merge( array( Policy_Abilities::READ ), Policy_Abilities::WRITES ) ) );
}
?>
<div class="settings-card" id="wp2fa-abilities-settings">
	<p class="section-desc">
		<?php esc_html_e( "Let AI assistants and other tools work with WP 2FA. For example, they can check which users have set up 2FA, or ask to reset a user's 2FA. Tools connect through MCP or the WordPress REST API. They can only do what the WordPress user they connect with is allowed to do.", 'wp-2fa' ); ?>
		<a href="https://melapress.com/support/kb/connect-wp-2fa-to-ai-assistant/?utm_source=plugin&amp;utm_medium=wp2fa&amp;utm_campaign=abilities_1settings_1" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'wp-2fa' ); ?></a>
	</p>
	<h3 class="section-title"><?php esc_html_e( 'Abilities settings', 'wp-2fa' ); ?></h3>
	<p class="section-desc"><?php esc_html_e( "Abilities are the actions connected tools can use. Read-only abilities show information, such as whether a user has set up 2FA, and change nothing. Write abilities make changes, such as resetting a user's 2FA. Write abilities are off by default. Turn them on only if you trust every tool connected to this site.", 'wp-2fa' ); ?></p>
	<input type="hidden" name="<?php echo esc_attr( WP_2FA_SETTINGS_NAME . '[abilities][present]' ); ?>" value="grouped">
	<?php foreach ( $abilities_groups as $group_key => $group ) : ?>
		<?php $group_id = 'wp2fa-abilities-group-' . $group_key; ?>
		<div class="form-group settings-row" role="group" aria-labelledby="<?php echo esc_attr( $group_id ); ?>">
			<div class="settings-label" id="<?php echo esc_attr( $group_id ); ?>"><?php echo esc_html( $group['label'] ); ?></div>
			<div class="settings-control">
				<?php foreach ( $group['toggles'] as $ability_key => $toggle ) : ?>
					<?php $help_id = 'wp2fa-ability-' . $ability_key . '-help'; ?>
					<div>
						<?php
						Settings_Builder::build_option(
							array(
								'id'               => 'wp2fa-ability-' . $ability_key,
								'type'             => 'checkbox',
								'option_name'      => WP_2FA_SETTINGS_NAME . '[abilities][' . $ability_key . ']',
								'default'          => $abilities_controls[ $ability_key ] ? '1' : '',
								'text'             => esc_html( $toggle['label'] ),
								'aria_describedby' => $help_id,
								'not_bool'         => true,
								'not_id'           => true,
								'value'            => '1',
							)
						);
						?>
						<p class="section-desc wp2fa-ability-help" id="<?php echo esc_attr( $help_id ); ?>"><?php echo esc_html( $toggle['help'] ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
	<?php endforeach; ?>

	<section class="wp2fa-abilities-catalogue <?php echo $premium ? 'notice-tip' : ''; ?>" aria-labelledby="wp2fa-available-abilities">
		<?php if ( $premium ) : ?>
			<span class="notice-tip-icon" aria-hidden="true">i</span>
		<?php endif; ?>
		<div class="notice-tip-body">
			<h4 class="section-sub-title" id="wp2fa-available-abilities"><?php esc_html_e( 'Available Abilities', 'wp-2fa' ); ?></h4>
			<p class="section-desc">
				<?php esc_html_e( 'Connected tools can use an ability only when its type, read-only or write, is turned on above.', 'wp-2fa' ); ?>
				<?php
				printf(
					/* translators: %s: link to the WP 2FA Abilities documentation. */
					esc_html__( 'Refer to the %s for more information about these abilities.', 'wp-2fa' ),
					'<a href="https://melapress.com/support/kb/wp-2fa-abilities-api/?utm_source=plugin&amp;utm_medium=wp2fa&amp;utm_campaign=abilities_settings_2" target="_blank" rel="noopener noreferrer">' . esc_html__( 'WP 2FA Abilities documentation', 'wp-2fa' ) . '</a>'
				);
				?>
			</p>
			<?php if ( $premium ) : ?>
				<ul>
					<?php foreach ( $available as $ability ) : ?>
						<li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php echo esc_html( $ability['label'] ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<table class="widefat" aria-labelledby="wp2fa-available-abilities">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Ability', 'wp-2fa' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Type', 'wp-2fa' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Plan', 'wp-2fa' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $available as $ability ) : ?>
							<tr>
								<th scope="row">
									<span class="wp2fa-ability-name">
										<span class="dashicons <?php echo empty( $ability['premium'] ) ? 'dashicons-yes' : 'dashicons-lock'; ?>" aria-hidden="true"></span>
										<?php echo esc_html( $ability['label'] ); ?>
									</span>
								</th>
								<td><?php echo empty( $ability['read'] ) ? esc_html__( 'Write', 'wp-2fa' ) : esc_html__( 'Read', 'wp-2fa' ); ?></td>
								<td>
									<?php
									if ( ! empty( $ability['premium'] ) ) {
										echo Settings_Builder::get_premium_badge_html( 'wordpress-abilities' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
									} else {
										esc_html_e( 'Free', 'wp-2fa' );
									}
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
	</section>
</div>
