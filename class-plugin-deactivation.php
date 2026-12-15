<?php
/**
 * Plugin deactivation class.
 *
 * Adds a form to request the reason for deactivation.
 *
 * Based on the Melapress deactivation feedback client 1.7.0
 * (Melapress/deactivation-feedback-client-server-plugin, develop @ 1a8c51e),
 * with these WP 2FA changes. Keep them when updating from upstream - the
 * upstream installer would overwrite them:
 *
 * - The deactivate link is found by the plugin's row (data-plugin), not by
 *   the slug: the Premium slug is not its folder name.
 * - The edition, the version and the logo come from this plugin itself, not
 *   from hard-coded plugin file paths.
 * - Requests time out, the feedback is sent only with a real nonce, a second
 *   click sends nothing, and the page deactivates once whatever the server
 *   does (EXT-01).
 * - Values printed into the script are JSON-encoded.
 * - WP 2FA branding.
 *
 * @package WP2FA
 *
 * @since 4.3.0
 */

declare(strict_types=1);

namespace WP2FA_Deactivation_Feedback_Server;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\WP2FA_Deactivation_Feedback_Server\Plugin_Deactivation' ) ) {

	/**
	 * Plugin deactivation class.
	 *
	 * @since 4.3.0
	 */
	class Plugin_Deactivation {

		/**
		 * The free plugin slug, sent in the feedback payload.
		 *
		 * ! The server accepts only the slugs in its `Request_Schema::PLUGIN_SLUGS`
		 * ! allowlist and silently discards feedback with any other.
		 *
		 * @var string
		 *
		 * @since 4.3.0
		 */
		const PLUGIN_SLUG = 'wp-2fa';

		/**
		 * The Premium plugin slug, sent in the feedback payload.
		 *
		 * This is the slug WordPress gives the Premium plugin (its name,
		 * sanitized), and the one on the server's allowlist. It is not the
		 * Premium plugin's folder name.
		 *
		 * @var string
		 *
		 * @since 4.4.0
		 */
		const PREMIUM_PLUGIN_SLUG = 'wp-2fa-two-factor-authentication-for-wordpress-premium';

		/**
		 * The remote API URL to send the deactivation reason to.
		 *
		 * @var string
		 *
		 * @since 4.3.0
		 */
		const REMOTE_URL = 'https://proxytron.melapress.com';

		/**
		 * Whether init() has already registered its hook.
		 *
		 * @var bool
		 *
		 * @since 4.4.0
		 */
		private static $initialised = false;

		/**
		 * Whether this copy is the Premium plugin.
		 *
		 * The Free build removes the marked line.
		 *
		 * @return bool
		 *
		 * @since 4.4.0
		 */
		private static function is_premium(): bool {
			$premium = false;
			return $premium;
		}

		/**
		 * Get the plugin slug sent in the feedback payload.
		 *
		 * @return string
		 *
		 * @since 4.3.0
		 */
		public static function plugin_slug() {
			return self::is_premium() ? self::PREMIUM_PLUGIN_SLUG : self::PLUGIN_SLUG;
		}

		/**
		 * Get the version of the plugin being deactivated.
		 *
		 * @return string
		 *
		 * @since 4.4.0
		 */
		public static function plugin_version() {
			return defined( 'WP_2FA_VERSION' ) ? (string) WP_2FA_VERSION : '';
		}

		/**
		 * The base URL of the deactivation-feedback server.
		 *
		 * Returns `MELAPRESS_DEACTIVATION_FEEDBACK_SERVER_URL` when a
		 * `wp-config.php` constant of that name is defined, non-empty and a
		 * valid `http(s)` URL; otherwise falls back to `self::REMOTE_URL`.
		 * The constant lets a staging or test client be pointed at a
		 * different server without editing this file.
		 *
		 * Every rejection below falls back to `REMOTE_URL` silently, so a
		 * malformed override can never break the Plugins screen.
		 *
		 * @return string The server base URL, with no trailing slash.
		 *
		 * @since 4.4.0
		 */
		public static function remote_url(): string {
			if ( ! defined( 'MELAPRESS_DEACTIVATION_FEEDBACK_SERVER_URL' ) ) {
				return self::REMOTE_URL;
			}

			$override = \MELAPRESS_DEACTIVATION_FEEDBACK_SERVER_URL;

			if ( ! is_string( $override ) ) {
				return self::REMOTE_URL;
			}

			$override = trim( $override );

			if ( '' === $override ) {
				return self::REMOTE_URL;
			}

			$scheme = \wp_parse_url( $override, PHP_URL_SCHEME );
			$host   = \wp_parse_url( $override, PHP_URL_HOST );

			if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
				return self::REMOTE_URL;
			}

			if ( ! is_string( $host ) || '' === $host ) {
				return self::REMOTE_URL;
			}

			return \untrailingslashit( $override );
		}

		/**
		 * Hooks the deactivation popover into the admin footer.
		 *
		 * Safe to call more than once: only the first call registers the hook.
		 *
		 * @return void
		 *
		 * @since 4.4.0
		 */
		public static function init() {
			if ( self::$initialised ) {
				return;
			}

			self::$initialised = true;

			\add_action( 'admin_footer', array( __CLASS__, 'maybe_add_script' ) );
		}

		/**
		 * Maybe add the script to the admin footer.
		 *
		 * @return void
		 *
		 * @since 4.3.0
		 */
		public static function maybe_add_script() {
			// Check if we're in the plugins page.
			if ( ! \function_exists( 'get_current_screen' ) || ! \get_current_screen() || ( 'plugins' !== \get_current_screen()->id && 'plugins-network' !== \get_current_screen()->id ) ) {
				return;
			}
			self::the_popover();
			self::the_inline_script();
			self::the_inline_style();
		}

		/**
		 * The popover.
		 *
		 * @return void
		 *
		 * @since 4.3.0
		 */
		protected static function the_popover() {
			// One string feeds both the placeholder and the accessible name.
			$alternative_plugin_hint = \__( 'What is the name of the other plugin?', 'wp-2fa' );
			// One string feeds both the placeholder and the accessible name.
			$other_details_hint = \__( 'What could we have done better?', 'wp-2fa' );

			$reasons = array(
				array(
					'id'    => 'unexpected-behavior',
					'label' => \__( 'The plugin isn\'t working, caused issues, or has a bug', 'wp-2fa' ),
				),
				array(
					'id'    => 'found-better-plugin',
					'label' => \__( 'I found a better alternative', 'wp-2fa' ),
				),
				array(
					'id'    => 'missing-feature',
					'label' => \__( 'The plugin is missing a specific feature', 'wp-2fa' ),
				),
				array(
					'id'    => 'hard-to-understand',
					'label' => \__( 'The plugin is too hard to set up or understand', 'wp-2fa' ),
				),
				array(
					'id'    => 'temporary-deactivation',
					'label' => \__( 'This is a temporary deactivation', 'wp-2fa' ),
				),
			);

			// Randomize the order of the reasons.
			\shuffle( $reasons );

			// Add the "other" reason at the end.
			$reasons[] = array(
				'id'    => 'other',
				'label' => \__( 'Other', 'wp-2fa' ),
			);

			$slug = self::plugin_slug();
			?>
		<div id="<?php echo \esc_attr( $slug ); ?>-popover" popover>
			<div class="mdfs-logo-wrapper">
				<img src="<?php echo \esc_url( WP_2FA_URL . 'dist/images/wizard-logo.png' ); ?>" alt="<?php \esc_attr_e( 'Plugin Logo', 'wp-2fa' ); ?>">
			</div>
			<h1><?php \esc_html_e( "We're sorry to see you go", 'wp-2fa' ); ?></h1>
			<p><?php \esc_html_e( 'If you have a moment, please let us know why you are deactivating this plugin:', 'wp-2fa' ); ?></p>
			<form>
				<?php foreach ( $reasons as $reason ) : ?>
					<div class="mdfs-reason-wrapper" data-reason="<?php echo \esc_attr( $reason['id'] ); ?>">
						<span class="mdfs-radio-wrapper">
							<input
								id="deactivate-<?php echo \esc_attr( $slug ); ?>-reason-<?php echo \esc_attr( $reason['id'] ); ?>"
								type="radio"
								name="reason"
								value="<?php echo \esc_attr( $reason['id'] ); ?>"
							>
							<label for="deactivate-<?php echo \esc_attr( $slug ); ?>-reason-<?php echo \esc_attr( $reason['id'] ); ?>">
								<?php echo \esc_html( $reason['label'] ); ?>
							</label>
						</span>
						<?php if ( 'found-better-plugin' === $reason['id'] ) : ?>
							<div class="mdfs-alternative-plugin" hidden>
								<input
									id="deactivate-<?php echo \esc_attr( $slug ); ?>-alternative-plugin"
									class="mdfs-alternative-plugin-input"
									type="text"
									maxlength="100"
									autocomplete="off"
									aria-required="true"
									aria-label="<?php echo \esc_attr( $alternative_plugin_hint ); ?>"
									placeholder="<?php echo \esc_attr( $alternative_plugin_hint ); ?>"
								>
								<p id="deactivate-<?php echo \esc_attr( $slug ); ?>-alternative-plugin-empty" class="mdfs-validation mdfs-alternative-plugin-empty" hidden role="alert" aria-atomic="true">
									<?php \esc_html_e( 'Please enter the name of the other plugin.', 'wp-2fa' ); ?>
								</p>
								<p id="deactivate-<?php echo \esc_attr( $slug ); ?>-alternative-plugin-invalid" class="mdfs-validation mdfs-alternative-plugin-invalid" hidden role="alert" aria-atomic="true">
									<?php \esc_html_e( 'Name not allowed. Please only use letters, numbers, spaces and hyphen "-".', 'wp-2fa' ); ?>
								</p>
							</div>
						<?php endif; ?>
						<?php if ( 'other' === $reason['id'] ) : ?>
							<div class="mdfs-other-details" hidden>
								<?php // No whitespace between the textarea tags: it would become the default value and hide the placeholder. ?>
								<textarea
									id="deactivate-<?php echo \esc_attr( $slug ); ?>-other-details"
									class="mdfs-other-details-input"
									rows="3"
									maxlength="280"
									autocomplete="off"
									aria-required="true"
									aria-label="<?php echo \esc_attr( $other_details_hint ); ?>"
									placeholder="<?php echo \esc_attr( $other_details_hint ); ?>"
								></textarea>
								<p id="deactivate-<?php echo \esc_attr( $slug ); ?>-other-details-empty" class="mdfs-validation mdfs-other-details-empty" hidden role="alert" aria-atomic="true">
									<?php \esc_html_e( 'Please tell us a little more.', 'wp-2fa' ); ?>
								</p>
							</div>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>

				<p class="mdfs-validation mdfs-reason-validation" hidden role="alert" aria-atomic="true">
					<?php
					echo \wp_kses(
						sprintf(
							/* translators: 1: Bolded "Submit & Deactivate" label. 2: Bolded "Skip & Deactivate" label. */
							\esc_html__( 'Please select one of the reasons and click %1$s. If you would like to deactivate the plugin without sharing feedback, click %2$s.', 'wp-2fa' ),
							'<strong>' . \esc_html__( 'Submit & Deactivate', 'wp-2fa' ) . '</strong>',
							'<strong>' . \esc_html__( 'Skip & Deactivate', 'wp-2fa' ) . '</strong>'
						),
						array( 'strong' => array() )
					);
					?>
				</p>
				<div class="mdfs-actions">
					<button type="button" class="mdfs-submit"><?php \esc_html_e( 'Submit & Deactivate', 'wp-2fa' ); ?></button>
					<button type="button" class="mdfs-dismiss"><?php \esc_html_e( 'Skip & Deactivate', 'wp-2fa' ); ?></button>
					<button type="button" class="mdfs-cancel"><?php \esc_html_e( 'Keep Plugin Active', 'wp-2fa' ); ?></button>
				</div>
			</form>
		</div>
			<?php
		}

		/**
		 * The inline script.
		 *
		 * @return void
		 *
		 * @since 4.3.0
		 */
		protected static function the_inline_script() {
			$config = array(
				'popoverId'  => self::plugin_slug() . '-popover',
				'pluginFile' => defined( 'WP_2FA_BASE' ) ? (string) WP_2FA_BASE : '',
				'nonceUrl'   => self::remote_url() . '/?rest_route=/deactivation-feedback-server/v1/get-nonce',
				'submitUrl'  => self::remote_url() . '/?rest_route=/deactivation-feedback-server/v1/submit-feedback',
				'pending'    => \__( 'Deactivating…', 'wp-2fa' ),
				'request'    => array(
					'action'         => 'plugin_deactivation',
					'plugin'         => self::plugin_slug(),
					'site'           => \get_site_url(),
					'plugin_version' => self::plugin_version(),
				),
			);
			?>
			<script>
				(function() {
					const config = <?php echo \wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ); ?>;

					/*
					 * One request, one answer: the parsed JSON of a completed 2xx response, or
					 * null for anything else - an HTTP error, unreadable JSON, a network error,
					 * an abort or a timeout. A server that does not answer must never keep the
					 * plugin from being deactivated.
					 */
					const deactivatePluginFeedbackAjaxRequest = ( { url, data, timeout } ) => new Promise( ( resolve ) => {
						let settled = false;
						const settle = ( value ) => {
							if ( ! settled ) {
								settled = true;
								resolve( value );
							}
						};
						const http = new XMLHttpRequest();
						http.open( 'POST', url, true );
						http.timeout = timeout || 8000;
						http.onload = () => {
							if ( http.status < 200 || http.status >= 300 ) {
								settle( null );
								return;
							}
							try {
								settle( JSON.parse( http.responseText ) );
							} catch ( e ) {
								settle( null );
							}
						};
						http.onerror = http.ontimeout = http.onabort = () => settle( null );
						const dataForm = new FormData();
						for ( const [ key, value ] of Object.entries( data ) ) {
							dataForm.append( key, value );
						}
						http.send( dataForm );
					} );

					/*
					 * Found by the plugin's row, which WordPress marks with the plugin file.
					 * The Premium slug is not its folder name, so a link looked up by slug
					 * is never found and the feedback form never opens.
					 */
					const deactivateButton = config.pluginFile ? document.querySelector( 'tr[data-plugin="' + CSS.escape( config.pluginFile ) + '"] span.deactivate a' ) : null;

					const deactivationPopover = document.getElementById( config.popoverId );

					/*
					 * Without the Popover API (Chrome before 114, Safari before 17, Firefox
					 * before 125) the click handler would cancel the link and then fail to open
					 * the form: the plugin could not be deactivated at all. Leave the link alone
					 * there, and remove the form, which such a browser would show on the page.
					 */
					if ( deactivationPopover && 'function' !== typeof deactivationPopover.showPopover ) {
						deactivationPopover.parentNode.removeChild( deactivationPopover );
						return;
					}

					if ( deactivateButton && deactivationPopover ) {
						// The default button: keeps the plugin active. Queried once so it can be focused on every open.
						const cancelButton = deactivationPopover.querySelector( 'button.mdfs-cancel' );
						const deactivationStatus = document.createElement( 'span' );
						deactivationStatus.setAttribute( 'role', 'status' );
						deactivateButton.after( deactivationStatus );
						let submitted = false;
						let leaving = false;

						deactivateButton.addEventListener( 'click', ( clickEvent ) => {
							clickEvent.preventDefault();
							if ( submitted || leaving ) {
								return;
							}
							deactivationPopover.showPopover();
							// A browser may restore a checked reason without firing `change`, so make the fields match it on every open.
							syncAlternativePlugin();
							syncOtherDetails();
							// Focus explicitly rather than via the autofocus attribute, which would make this hidden popover a page-load autofocus candidate.
							if ( cancelButton ) {
								cancelButton.focus();
							}
						} );

						const validationMessage = deactivationPopover.querySelector( '.mdfs-reason-validation' );

						// The "name of the other plugin" field, shown only for the found-better-plugin reason.
						const betterPluginReason = 'found-better-plugin';
						const alternativePluginPattern = /^[A-Za-z0-9 -]{1,100}$/;
						const alternativeWrapper = deactivationPopover.querySelector( '.mdfs-alternative-plugin' );
						const alternativeInput = deactivationPopover.querySelector( '.mdfs-alternative-plugin-input' );
						const alternativeEmpty = deactivationPopover.querySelector( '.mdfs-alternative-plugin-empty' );
						const alternativeInvalid = deactivationPopover.querySelector( '.mdfs-alternative-plugin-invalid' );

						// The required free-text box, shown only for the other reason. Checked on submit only, never live.
						const otherReason = 'other';
						const otherWrapper = deactivationPopover.querySelector( '.mdfs-other-details' );
						const otherDetailsInput = deactivationPopover.querySelector( '.mdfs-other-details-input' );
						const otherDetailsEmpty = deactivationPopover.querySelector( '.mdfs-other-details-empty' );

						// Hide both name errors and clear the matching accessibility attributes.
						const hideAlternativeErrors = () => {
							if ( alternativeEmpty ) {
								alternativeEmpty.hidden = true;
							}
							if ( alternativeInvalid ) {
								alternativeInvalid.hidden = true;
							}
							if ( alternativeInput ) {
								alternativeInput.removeAttribute( 'aria-invalid' );
								alternativeInput.removeAttribute( 'aria-describedby' );
							}
						};

						// Show one name error, tie it to the input and move focus there.
						const showAlternativeError = ( message ) => {
							hideAlternativeErrors();
							if ( ! message ) {
								return;
							}
							message.hidden = false;
							if ( alternativeInput ) {
								alternativeInput.setAttribute( 'aria-invalid', 'true' );
								alternativeInput.setAttribute( 'aria-describedby', message.id );
								alternativeInput.focus();
							}
						};

						// Hide the empty-text error and clear the matching accessibility attributes.
						const hideOtherDetailsError = () => {
							if ( otherDetailsEmpty ) {
								otherDetailsEmpty.hidden = true;
							}
							if ( otherDetailsInput ) {
								otherDetailsInput.removeAttribute( 'aria-invalid' );
								otherDetailsInput.removeAttribute( 'aria-describedby' );
							}
						};

						// Show the empty-text error, tie it to the box and move focus there.
						const showOtherDetailsError = () => {
							if ( ! otherDetailsEmpty ) {
								return;
							}
							otherDetailsEmpty.hidden = false;
							if ( otherDetailsInput ) {
								otherDetailsInput.setAttribute( 'aria-invalid', 'true' );
								otherDetailsInput.setAttribute( 'aria-describedby', otherDetailsEmpty.id );
								otherDetailsInput.focus();
							}
						};

						// Show the field only while found-better-plugin is selected. Any other reason empties it and clears its error.
						const syncAlternativePlugin = () => {
							if ( ! alternativeWrapper ) {
								return;
							}
							const checkedReason = deactivationPopover.querySelector( 'input[name="reason"]:checked' );
							const isBetterPlugin = !! checkedReason && betterPluginReason === checkedReason.value;
							alternativeWrapper.hidden = ! isBetterPlugin;
							if ( ! isBetterPlugin ) {
								if ( alternativeInput ) {
									alternativeInput.value = '';
								}
								hideAlternativeErrors();
							}
						};

						// Show the box only while the other reason is selected. Any other reason empties it and clears its error.
						const syncOtherDetails = () => {
							if ( ! otherWrapper ) {
								return;
							}
							const checkedReason = deactivationPopover.querySelector( 'input[name="reason"]:checked' );
							const isOther = !! checkedReason && otherReason === checkedReason.value;
							otherWrapper.hidden = ! isOther;
							if ( ! isOther ) {
								if ( otherDetailsInput ) {
									otherDetailsInput.value = '';
								}
								hideOtherDetailsError();
							}
						};

						// Selecting a reason wrapper checks its radio and clears any validation message.
						deactivationPopover.querySelectorAll( '.mdfs-reason-wrapper' ).forEach( ( reasonWrapper ) => {
							reasonWrapper.addEventListener( 'click', () => {
								const radio = reasonWrapper.querySelector( 'input[type="radio"]' );
								if ( radio ) {
									radio.checked = true;
								}
								if ( validationMessage ) {
									validationMessage.hidden = true;
								}
								// Setting `checked` in code fires no `change` event, so sync here too.
								syncAlternativePlugin();
								syncOtherDetails();
							} );
						} );

						// Arrow-key selection in the radio group fires `change`, not `click` on the wrapper.
						deactivationPopover.querySelectorAll( 'input[name="reason"]' ).forEach( ( radio ) => {
							radio.addEventListener( 'change', syncAlternativePlugin );
							radio.addEventListener( 'change', syncOtherDetails );
						} );

						// Stop the Enter key in the text field from natively submitting the form.
						const popoverForm = deactivationPopover.querySelector( 'form' );
						if ( popoverForm ) {
							popoverForm.addEventListener( 'submit', ( formEvent ) => {
								formEvent.preventDefault();
							} );
						}

						/*
						 * Deactivation is what the user asked for; feedback is optional. Whatever
						 * the feedback server does - answers, fails, never answers - the page goes
						 * on to deactivate, once.
						 */
						const deactivate = () => {
							if ( leaving ) {
								return;
							}
							leaving = true;
							window.location.href = deactivateButton.href;
						};

						// Handle clicking on the keep-active button: close the popover, send nothing, leave the plugin active.
						if ( cancelButton ) {
							cancelButton.addEventListener( 'click', ( cancelEvent ) => {
								cancelEvent.preventDefault();
								if ( validationMessage ) {
									validationMessage.hidden = true;
								}
								hideAlternativeErrors();
								// The reason does not change here, so the typed text is kept.
								hideOtherDetailsError();
								deactivationPopover.hidePopover();
							} );
						}

						// Handle clicking on the dismiss button.
						deactivationPopover.querySelector( 'button.mdfs-dismiss' ).addEventListener( 'click', ( dismissEvent ) => {
							dismissEvent.preventDefault();
							deactivate();
						} );

						// Handle clicking on the submit button.
						deactivationPopover.querySelector( 'button.mdfs-submit' ).addEventListener( 'click', async ( submitEvent ) => {
							submitEvent.preventDefault();
							if ( submitted || leaving ) {
								return;
							}

							const selectedReason = deactivationPopover.querySelector( 'input[name="reason"]:checked' );

							// If no reason is selected, show the validation message and return early.
							if ( ! selectedReason ) {
								if ( validationMessage ) {
									validationMessage.hidden = false;
								}
								return;
							}

							// The name is required for found-better-plugin and is checked only here, never live.
							const submittedReason = selectedReason.value;
							let alternativePlugin = '';
							if ( betterPluginReason === submittedReason ) {
								alternativePlugin = alternativeInput ? alternativeInput.value.trim() : '';
								if ( '' === alternativePlugin ) {
									showAlternativeError( alternativeEmpty );
									return;
								}
								if ( ! alternativePluginPattern.test( alternativePlugin ) ) {
									showAlternativeError( alternativeInvalid );
									return;
								}
								hideAlternativeErrors();
							}

							// The text is required for other and is checked only here, never live. Trimming is the only test: the server cleans the rest.
							let otherDetails = '';
							if ( otherReason === submittedReason ) {
								otherDetails = otherDetailsInput ? otherDetailsInput.value.trim() : '';
								if ( '' === otherDetails ) {
									showOtherDetailsError();
									return;
								}
								hideOtherDetailsError();
							}

							// Valid from here on: one submission only.
							submitted = true;
							deactivationPopover.hidePopover();
							deactivateButton.setAttribute( 'aria-disabled', 'true' );
							deactivationStatus.textContent = ' ' + config.pending;

							// A last resort, in case a request outlives its own timeout.
							const deactivationTimer = setTimeout( deactivate, 20000 );

							// The get-nonce request carries only the common fields.
							const requestData = Object.assign( {}, config.request );
							const nonceResponse = await deactivatePluginFeedbackAjaxRequest( {
								url: config.nonceUrl,
								data: requestData,
							} );

							// Send the feedback only with a real nonce.
							if ( nonceResponse && 'string' === typeof nonceResponse.nonce && '' !== nonceResponse.nonce ) {
								requestData.nonce = nonceResponse.nonce;
								requestData.reason = submittedReason;
								if ( betterPluginReason === submittedReason ) {
									requestData.alternative_plugin = alternativePlugin;
								}
								if ( otherReason === submittedReason ) {
									requestData.other_details = otherDetails;
								}
								await deactivatePluginFeedbackAjaxRequest( {
									url: config.submitUrl,
									data: requestData,
								} );
							}

							clearTimeout( deactivationTimer );
							deactivate();
						} );
					}
				})();
			</script>
			<?php
		}

		/**
		 * The inline style, in the WP 2FA colours.
		 *
		 * @return void
		 *
		 * @since 4.3.0
		 */
		protected static function the_inline_style() {
			$popover_id = self::plugin_slug() . '-popover';
			?>
			<style>
				#<?php echo \esc_attr( $popover_id ); ?> {
					border: 1px solid #ccc;
					padding: 2rem;
					border-radius: 8px;
					width: max-content;
					max-width: calc(100% - 2rem);
					box-sizing: border-box;
				}

				#<?php echo \esc_attr( $popover_id ); ?>::backdrop {
					background-color: rgba(0, 0, 0, 0.5);
				}

				/* A browser without the Popover API would show the form on the page; the script removes it there too. */
				@supports not selector(:popover-open) {
					#<?php echo \esc_attr( $popover_id ); ?> {
						display: none !important;
					}
				}

				#<?php echo \esc_attr( $popover_id ); ?> form {
					display: flex;
					flex-direction: column;
					gap: 1rem;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-logo-wrapper {
					text-align: center;
					margin-bottom: 1.5rem;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-logo-wrapper img {
					width: 52px;
					height: auto;
					margin-bottom: 1rem;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-reason-wrapper {
					display: flex;
					gap: 1rem;
					flex-direction: column;
				}

				#<?php echo \esc_attr( $popover_id ); ?> input[type="radio"] {
					accent-color: #3e6bff;
				}

				#<?php echo \esc_attr( $popover_id ); ?> input[type="radio"]:checked::before {
					background-color: #3e6bff;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-validation {
					color: #cc1818;
					margin: 0;
					max-width: 400px;
				}

				/* No `display` here: an author `display` would override the [hidden] rule and the wrapper would never hide. */
				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-alternative-plugin,
				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-other-details {
					margin-left: 1.75rem;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-alternative-plugin input,
				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-other-details textarea {
					width: 100%;
					max-width: 400px;
					box-sizing: border-box;
					border: 1px solid #ccc;
					border-radius: 4px;
					padding: 0.5rem;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-other-details textarea {
					resize: vertical;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-alternative-plugin input:focus,
				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-other-details textarea:focus {
					border-color: #3e6bff;
					box-shadow: 0 0 0 1px #3e6bff;
					outline: none;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-alternative-plugin .mdfs-validation,
				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-other-details .mdfs-validation {
					margin-top: 0.5rem;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-actions {
					display: flex;
					flex-wrap: wrap;
					gap: 1rem;
				}

				/* The WP 2FA buttons: primary in the plugin's blue, secondary in grey. */
				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-actions button {
					margin: 0;
					padding: 10px 18px;
					border: 3px solid #555;
					border-radius: 30px;
					background-color: #fff;
					color: #555;
					font-size: 13px;
					font-weight: 800;
					line-height: 14px;
					letter-spacing: 0.3px;
					text-transform: uppercase;
					cursor: pointer;
					transition: all 0.2s ease-in-out;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-actions button:hover {
					background-color: #555;
					color: #fff;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-actions button.mdfs-submit {
					border-color: #3e6bff;
					background-color: #3e6bff;
					color: #fff;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-actions button.mdfs-submit:hover {
					border-color: #2a56e8;
					background-color: #2a56e8;
				}

				#<?php echo \esc_attr( $popover_id ); ?> .mdfs-actions button:focus-visible {
					outline: 2px solid #3e6bff;
					outline-offset: 2px;
				}
			</style>
			<?php
		}
	}
}
