/**
 * AI Newsletter: classic checkout email capture for abandoned-cart recovery.
 *
 * Sends the billing email (and first name, when present) to admin-ajax after
 * the shopper stops typing, and shows a short notice under the email field.
 * The Checkout block is captured server-side through the Store API instead.
 */
( function () {
	'use strict';

	var config = window.sdAiCartCapture;
	if ( ! config ) {
		return;
	}

	var emailField = document.getElementById( 'billing_email' );
	if ( ! emailField ) {
		return;
	}

	var firstNameField = document.getElementById( 'billing_first_name' );
	var pattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
	var timer = null;
	var lastSent = '';

	function addNotice() {
		var notice = document.createElement( 'span' );
		notice.className = 'sd-ai-cart-notice description';
		notice.style.display = 'block';
		notice.style.fontSize = '0.85em';
		notice.textContent = config.notice;

		if ( config.privacyUrl ) {
			var link = document.createElement( 'a' );
			link.href = config.privacyUrl;
			link.textContent = config.privacyLabel;
			notice.appendChild( document.createTextNode( ' ' ) );
			notice.appendChild( link );
		}

		var wrapper = emailField.closest( '.woocommerce-input-wrapper' ) || emailField;
		wrapper.insertAdjacentElement( 'afterend', notice );
	}

	function send() {
		var email = emailField.value.trim();
		if ( ! pattern.test( email ) ) {
			return;
		}
		var firstName = firstNameField ? firstNameField.value.trim() : '';
		var signature = email + '|' + firstName;
		if ( signature === lastSent ) {
			return;
		}
		lastSent = signature;

		var body = new URLSearchParams();
		body.set( 'action', config.action );
		body.set( 'nonce', config.nonce );
		body.set( 'email', email );
		body.set( 'first_name', firstName );

		fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).catch( function () {
			lastSent = '';
		} );
	}

	function schedule() {
		window.clearTimeout( timer );
		timer = window.setTimeout( send, 800 );
	}

	addNotice();
	[ emailField, firstNameField ].forEach( function ( field ) {
		if ( field ) {
			field.addEventListener( 'blur', schedule );
			field.addEventListener( 'change', schedule );
		}
	} );
}() );
