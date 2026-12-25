/**
 * Copy and expand the values of a log.
 */
( function () {
	const { __ } = window.wp.i18n;

	// Don't collapse a value to hide only a line or two (in pixels).
	const MIN_HIDDEN = 60;

	/**
	 * Copy text, also on sites without HTTPS, where browsers have no clipboard API.
	 *
	 * @param {string} text Text to copy.
	 */
	async function copy( text ) {
		if ( window.navigator.clipboard ) {
			await window.navigator.clipboard.writeText( text );
			return;
		}

		const active = document.activeElement;
		const field = document.createElement( 'textarea' );

		field.value = text;
		field.style.position = 'fixed';
		field.style.opacity = '0';
		document.body.append( field );
		field.select();

		const copied = document.execCommand( 'copy' );

		field.remove();
		active?.focus();

		if ( ! copied ) {
			throw new Error( 'Copy failed' );
		}
	}

	function setUpCopy( button, status ) {
		const parent = button.parentElement.closest( '.ai-log-value, .ai-log-header__copy' );
		const label = button.classList.contains( 'ai-log-value__copy' ) ? null : button.querySelector( 'span' );
		const text = label?.textContent;
		let timer;

		button.addEventListener( 'click', async () => {
			// The displayed text can differ from the saved value, so copy the original.
			const raw = parent.querySelector( '[data-ai-log-raw]' );
			let message = __( 'Copied', 'ai-logger' );
			let copied = true;

			try {
				await copy( raw ? raw.value : parent.querySelector( '[data-ai-log-text]' ).textContent );
			} catch {
				message = __( 'Copy failed', 'ai-logger' );
				copied = false;
			}

			const show = ( done ) => {
				button.classList.toggle( 'is-copied', done && copied );
				button.classList.toggle( 'is-failed', done && ! copied );

				if ( label ) {
					label.textContent = done ? message : text;
				}

				status.textContent = done ? message : '';
			};

			show( true );
			clearTimeout( timer );
			timer = setTimeout( () => show( false ), 2000 );
		} );
	}

	function setUpExpand( value ) {
		const button = value.querySelector( '[data-ai-log-expand]' );
		const text = value.querySelector( '[data-ai-log-text]' );

		if ( ! button.hidden || text.scrollHeight <= Number( value.dataset.aiLogHeight ) + MIN_HIDDEN ) {
			return;
		}

		button.hidden = false;
		value.classList.add( 'is-collapsed' );

		button.addEventListener( 'click', () => {
			const collapsed = value.classList.toggle( 'is-collapsed' );

			button.setAttribute( 'aria-expanded', String( ! collapsed ) );
			button.firstElementChild.textContent = collapsed ? __( 'Expand', 'ai-logger' ) : __( 'Collapse', 'ai-logger' );

			// Don't leave the reader far below a long value they just closed.
			if ( collapsed ) {
				value.scrollIntoView( { block: 'nearest' } );
			}
		} );
	}

	function setUpExpandAll( button ) {
		const steps = [ ...button.parentElement.nextElementSibling.querySelectorAll( 'details' ) ];
		const isAllOpen = () => steps.every( ( step ) => step.open );
		const update = () => {
			button.textContent = isAllOpen() ? __( 'Collapse all', 'ai-logger' ) : __( 'Expand all', 'ai-logger' );
		};

		if ( ! steps.length ) {
			return;
		}

		button.addEventListener( 'click', () => {
			const open = ! isAllOpen();

			steps.forEach( ( step ) => {
				step.open = open;
			} );
			update();
		} );

		// Steps can also be opened one by one.
		steps.forEach( ( step ) => step.addEventListener( 'toggle', update ) );
		update();
		button.hidden = false;
	}

	document.addEventListener( 'DOMContentLoaded', () => {
		document.querySelectorAll( '.ai-log-display' ).forEach( ( display ) => {
			const status = display.querySelector( '[data-ai-log-status]' );
			const setUpValues = ( root ) => root.querySelectorAll( '.ai-log-value' ).forEach( setUpExpand );

			display.querySelectorAll( '[data-ai-log-copy]' ).forEach( ( button ) => setUpCopy( button, status ) );
			setUpValues( display );
			display.querySelectorAll( '[data-ai-log-expand-all]' ).forEach( setUpExpandAll );

			// Values have no height until their section is open.
			display.querySelectorAll( 'details' ).forEach( ( details ) => {
				details.addEventListener( 'toggle', () => setUpValues( details ) );
			} );
		} );
	} );
} )();
