( function () {
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-copy]' );
		if ( ! button ) {
			return;
		}
		var source = document.getElementById( button.getAttribute( 'data-copy' ) );
		if ( ! source || ! navigator.clipboard ) {
			return;
		}
		var label = button.textContent;
		navigator.clipboard.writeText( source.textContent.trim() ).then( function () {
			button.textContent = ( window.calmoraCalAdmin && window.calmoraCalAdmin.copied ) || 'Copied';
			setTimeout( function () {
				button.textContent = label;
			}, 1500 );
		} );
	} );
} )();

// Colour pickers with the theme palette as swatches; an empty value means "from the theme".
( function ( $ ) {
	if ( ! $ || ! $.fn || ! $.fn.wpColorPicker ) {
		return;
	}
	$( function () {
		var palette = ( window.calmoraCalAdmin && window.calmoraCalAdmin.palette ) || [];
		$( '.calmora-cal-color' ).wpColorPicker( { palettes: palette.length ? palette : true } );
	} );
} )( window.jQuery );

// "Add a calendar link" / "Set up Google connection": open the target section and focus it.
( function () {
	document.addEventListener( 'click', function ( event ) {
		var link = event.target.closest( '[data-open],[data-focus]' );
		if ( ! link ) {
			return;
		}
		var open = link.getAttribute( 'data-open' );
		if ( open ) {
			var section = document.getElementById( open );
			var details = section && section.querySelector( 'details' );
			if ( details ) {
				details.open = true;
			}
		}
		var focus = link.getAttribute( 'data-focus' );
		if ( focus && document.getElementById( focus ) ) {
			setTimeout( function () {
				document.getElementById( focus ).focus();
			}, 50 );
		}
	} );
} )();
