/* Trik in the WordPress admin: fills the day, the orders column and the order box after the page is there, and saves the switches. */
( function () {
	'use strict';
	const { url, nonce, down } = window.trikWc;

	async function ask( action, data ) {
		const body = new FormData();
		body.set( 'action', action );
		body.set( '_ajax_nonce', nonce );
		for ( const [ name, value ] of Object.entries( data || {} ) ) {
			body.set( name, value );
		}
		try {
			const response = await fetch( url, { method: 'POST', body, credentials: 'same-origin' } );
			const answer = await response.json();
			return answer && typeof answer === 'object' ? answer : { success: false };
		} catch ( e ) {
			return { success: false };
		}
	}

	// A part of the page the server draws (escaped there) and this script puts in its place.
	async function fill( box, action, data ) {
		box.setAttribute( 'aria-busy', 'true' );
		const answer = await ask( action, data );
		box.setAttribute( 'aria-busy', 'false' );
		if ( answer.success ) {
			box.innerHTML = answer.data.html;
		} else {
			box.textContent = down;
		}
	}
	const day = document.getElementById( 'trik-day' );
	const loadDay = () => fill( day, 'trik_wc_day' );
	const box = document.querySelector( '[data-trik-box]' );
	const loadBox = () => fill( box, 'trik_wc_box', { order: box.dataset.trikBox } );
	if ( day ) {
		loadDay();
	}
	if ( box ) {
		loadBox();
	}

	// The orders list: one request for the page (50 orders at a time where a page has more).
	async function loadCells() {
		const cells = [ ...document.querySelectorAll( '[data-trik-order]' ) ];
		for ( let i = 0; i < cells.length; i += 50 ) {
			const part = cells.slice( i, i + 50 );
			const answer = await ask( 'trik_wc_orders', { ids: part.map( ( c ) => c.dataset.trikOrder ).join( ',' ) } );
			for ( const cell of part ) {
				const html = answer.success ? answer.data.cells[ cell.dataset.trikOrder ] : undefined;
				if ( html ) {
					cell.innerHTML = html;
				} else {
					cell.textContent = '–';
					cell.title = down;
				}
			}
			if ( ! answer.success ) {
				cells.slice( i + 50 ).forEach( ( cell ) => {
					cell.textContent = '–';
					cell.title = down;
				} );
				return;
			}
		}
	}
	loadCells();

	async function flip( button ) {
		const on = button.getAttribute( 'aria-checked' ) !== 'true';
		button.setAttribute( 'aria-checked', String( on ) );
		button.disabled = true;
		const answer = await ask( 'trik_wc_switch', { name: button.dataset.trikSwitch, on: on ? '1' : '0', revision: button.dataset.revision } );
		button.disabled = false;
		button.focus();
		if ( answer.success ) {
			if ( answer.data && answer.data.revision ) {
				button.dataset.revision = answer.data.revision;
			}
			return;
		}
		button.setAttribute( 'aria-checked', String( ! on ) );
		say( button.closest( '.trik-card' ), answer );
	}

	function say( place, answer ) {
		let line = place.querySelector( '.trik-said' );
		if ( ! line ) {
			line = document.createElement( 'p' );
			line.className = 'trik-said';
			line.setAttribute( 'role', 'status' );
			place.append( line );
		}
		line.classList.toggle( 'trik-bad', ! answer.success );
		line.textContent = ( answer.data && answer.data.text ) || down;
	}

	async function again( button ) {
		button.disabled = true;
		// one id per press: a repeated request never sends twice
		const once = button.dataset.once || ( button.dataset.once = Array.from( crypto.getRandomValues( new Uint8Array( 16 ) ), ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' ) );
		const answer = await ask( 'trik_wc_again', { order: button.dataset.trikAgain, once } );
		if ( ! answer.success ) {
			button.disabled = false;
		}
		if ( answer.data && answer.data.text ) {
			delete button.dataset.once; // Trik answered: the next press is a new one.
		}
		say( button.closest( '[data-trik-box]' ), answer );
	}

	document.addEventListener( 'click', ( event ) => {
		const target = event.target.closest( '[data-trik-retry],[data-trik-switch],[data-trik-again],[data-trik-toggle]' );
		if ( ! target ) {
			return;
		}
		if ( 'trikSwitch' in target.dataset ) {
			flip( target );
		} else if ( 'trikAgain' in target.dataset ) {
			again( target );
		} else if ( 'trikToggle' in target.dataset ) {
			const form = document.getElementById( target.dataset.trikToggle );
			form.hidden = ! form.hidden;
			target.setAttribute( 'aria-expanded', String( ! form.hidden ) );
			if ( ! form.hidden ) {
				form.querySelector( 'input:not([type=hidden])' ).focus();
			}
		} else if ( target.closest( '[data-trik-box]' ) ) {
			loadBox();
		} else {
			loadDay();
		}
	} );
	document.addEventListener( 'submit', ( event ) => {
		const question = event.target.dataset.trikAsk;
		if ( question && ! window.confirm( question ) ) {
			event.preventDefault();
		}
	} );
}() );
