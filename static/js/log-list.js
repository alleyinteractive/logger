/**
 * Collapse logs that repeat a newer one on the page.
 */
document.addEventListener( 'DOMContentLoaded', () => {
	const groups = [ ...document.querySelectorAll( '[data-ai-log-repeats]' ) ].map( ( button ) => {
		const rows = [ ...document.querySelectorAll( `.ai-log-repeat-${ button.dataset.aiLogRepeats }` ) ];
		const checkboxes = rows.map( ( row ) => row.querySelector( 'input[type="checkbox"]' ) ).filter( Boolean );

		const toggle = ( show ) => {
			button.setAttribute( 'aria-expanded', String( show ) );

			rows.forEach( ( row ) => {
				row.hidden = ! show;
			} );

			// A bulk action must not include logs that aren't visible.
			checkboxes.forEach( ( checkbox ) => {
				checkbox.disabled = ! show;
				checkbox.checked = show && checkbox.checked;
			} );
		};

		button.hidden = false;
		toggle( false );
		button.addEventListener( 'click', () => toggle( 'true' !== button.getAttribute( 'aria-expanded' ) ) );

		// Selecting a log selects its repeats, and shows them first.
		button
			.closest( 'tr' )
			.querySelector( 'input[type="checkbox"]' )
			?.addEventListener( 'change', ( { target } ) => {
				if ( target.checked ) {
					toggle( true );
				}

				checkboxes.forEach( ( checkbox ) => {
					checkbox.checked = target.checked;
				} );
			} );

		return toggle;
	} );

	// WordPress only selects visible logs, so show the repeats before it does.
	document.querySelectorAll( '#cb-select-all-1, #cb-select-all-2' ).forEach( ( selectAll ) => {
		selectAll.addEventListener(
			'click',
			() => {
				if ( selectAll.checked ) {
					groups.forEach( ( toggle ) => toggle( true ) );
				}
			},
			{ capture: true }
		);
	} );
} );
