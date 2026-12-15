/**
 * Prepares the 2FA challenge form and method switches.
 *
 * Its own script, loaded whether the code is checked over REST or by the native form post:
 * user-login.js only loads with REST.
 */
(function () {
	function focusCode() {
		const codeInput = Array.from(document.querySelectorAll(
			'form[name="validate_2fa_form"] input[name="authcode"], form[name="validate_2fa_form"] input[name="wp-2fa-backup-code"]'
		)).find(input => !input.disabled && !input.readOnly && input.getClientRects().length > 0);
		if (codeInput) {
			codeInput.focus();
		}
	}

	function enhanceMethodSwitches() {
		document.querySelectorAll('form.wp-2fa-method-switch button.wp-2fa-switch-method').forEach(button => {
			const form = button.form;
			if (typeof form.requestSubmit !== 'function') {
				return;
			}

			// Use the original link markup for site styles and keep the POST form.
			const link = document.createElement('a');
			link.href = '#loginform';
			link.className = 'wp-2fa-switch-method';
			link.setAttribute('role', 'button');
			link.textContent = button.textContent;
			link.addEventListener('click', event => {
				event.preventDefault();
				form.requestSubmit();
			});
			link.addEventListener('keydown', event => {
				if (' ' === event.key) {
					event.preventDefault();
					link.click();
				}
			});
			button.replaceWith(link);
		});
	}

	function prepareChallenge() {
		enhanceMethodSwitches();
		focusCode();
	}

	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', prepareChallenge);
	} else {
		prepareChallenge();
	}
})();
