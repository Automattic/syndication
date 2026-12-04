/**
 * Select all and Clear all buttons of the Syndicate meta box.
 */
( function () {
	var box = document.getElementById( 'syndicatediv' );
	var bulk = box && box.querySelector( '.syn-sitegroup-bulk' );
	var __ = wp.i18n.__;

	if ( ! bulk ) {
		return;
	}

	bulk.hidden = false;

	bulk.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( 'button[data-syn-check]' );
		var checked;

		if ( ! button ) {
			return;
		}

		checked = '1' === button.getAttribute( 'data-syn-check' );
		// Show folded site groups before ticking them, so none is pushed to unseen.
		if ( checked && box.querySelector( 'details' ) ) {
			box.querySelector( 'details' ).open = true;
		}
		box.querySelectorAll( 'input[name="selected_sitegroups[]"]' ).forEach( function ( input ) {
			input.checked = checked;
		} );

		wp.a11y.speak( checked ? __( 'All site groups selected.', 'push-syndication' ) : __( 'All site groups cleared.', 'push-syndication' ) );
	} );
}() );
