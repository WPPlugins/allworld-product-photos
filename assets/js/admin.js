/* global socialshotAi */
( function () {
	'use strict';

	if ( typeof socialshotAi === 'undefined' ) {
		return;
	}

	function post( fields ) {
		var data = new FormData();
		Object.keys( fields ).forEach( function ( name ) {
			[].concat( fields[ name ] ).forEach( function ( value ) {
				data.append( name, value );
			} );
		} );
		return fetch( socialshotAi.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } ).then( function ( response ) {
			return response.json();
		} );
	}

	// Product edit screen: the meta box "Generate photos" button.
	var box = document.getElementById( 'socialshot-ai-box' );
	if ( box ) {
		var button = document.getElementById( 'socialshot-ai-generate' );
		var status = document.getElementById( 'socialshot-ai-status' );

		button.addEventListener( 'click', function () {
			button.disabled = true;
			status.textContent = socialshotAi.working;

			post( {
				action: socialshotAi.action,
				nonce: socialshotAi.nonce,
				product_id: box.getAttribute( 'data-product-id' ),
				tier: document.getElementById( 'socialshot-ai-mb-tier' ).value,
				backdrop: document.getElementById( 'socialshot-ai-mb-backdrop' ).value,
				aspect_ratio: document.getElementById( 'socialshot-ai-mb-ratio' ).value
			} )
				.then( function ( json ) {
					status.textContent = json && json.data && json.data.message ? json.data.message : socialshotAi.failed;
					if ( ! json || ! json.success ) {
						button.disabled = false;
					}
				} )
				.catch( function () {
					status.textContent = socialshotAi.failed;
					button.disabled = false;
				} );
		} );
	}

	// Products list: before the bulk action submits, warn when the selection exceeds the
	// credit balance or the remaining daily API cap, and let the user cancel.
	var form = document.getElementById( 'posts-filter' );
	if ( ! form ) {
		return;
	}
	var checked = false;
	var pending = false;

	form.addEventListener( 'submit', function ( event ) {
		if ( checked ) {
			return;
		}
		// Only the Apply buttons. Filter, search and Enter keep WordPress's native submit: a
		// programmatic submit drops the clicked button's name (e.g. `filter_action`), which would
		// turn a Filter click into a bulk run. No submitter (old browser) also means native.
		var submitter = event.submitter;
		if ( ! submitter || ( submitter.id !== 'doaction' && submitter.id !== 'doaction2' ) ) {
			return;
		}
		// Same precedence as WP_List_Table::current_action(): the top selector wins unless unset.
		var top = form.querySelector( 'select[name="action"]' );
		var bottom = form.querySelector( 'select[name="action2"]' );
		var chosen = top && top.value !== '-1' ? top.value : ( bottom ? bottom.value : '' );
		if ( chosen !== socialshotAi.bulkAction ) {
			return;
		}
		var ids = [].map.call( form.querySelectorAll( 'input[name="post[]"]:checked' ), function ( input ) {
			return input.value;
		} );
		if ( ! ids.length ) {
			return;
		}

		event.preventDefault();
		if ( pending ) {
			return;
		}
		pending = true;

		function proceed( ok ) {
			pending = false;
			if ( ok ) {
				checked = true;
				// Prototype call: a control named "submit" would shadow form.submit().
				HTMLFormElement.prototype.submit.call( form );
			}
		}

		post( { action: socialshotAi.estimateAction, nonce: socialshotAi.estimateNonce, 'ids[]': ids } )
			.then( function ( json ) {
				var data = ( json && json.data ) || {};
				if ( json && json.success ) {
					proceed( ! data.warn || window.confirm( data.message ) );
				} else if ( data.blocking ) {
					window.alert( data.message );
					proceed( false );
				} else {
					proceed( window.confirm( socialshotAi.checkFailed.replace( '%s', data.message || socialshotAi.failed ) ) );
				}
			} )
			.catch( function () {
				proceed( window.confirm( socialshotAi.checkFailed.replace( '%s', socialshotAi.failed ) ) );
			} );
	} );
}() );
