jQuery( $ => {
    const data = helpdocs_per_page;

    const buildField = position => {
        const id = 'helpdocs-per-page-' + position;
        const label = $( '<label>' ).attr( 'for', id ).addClass( 'screen-reader-text' ).text( data.text.label );
        const select = $( '<select>' ).attr( 'id', id ).addClass( 'helpdocs-per-page' );

        data.choices.forEach( choice => {
            select.append( $( '<option>' ).val( choice ).text( data.text.option.replace( '%d', choice ) ) );
        } );

        select.val( data.current );

        return $( '<div>' ).addClass( 'alignleft actions' ).append( label, select );
    };

    if ( data.inject ) {
        $( '.tablenav' ).each( function() {
            const position = $( this ).hasClass( 'top' ) ? 'top' : 'bottom';
            const anchor = $( this ).find( '.actions' ).last();
            const field = buildField( position );

            if ( anchor.length ) {
                anchor.after( field );
            } else {
                $( this ).prepend( field );
            }
        } );
    }

    $( document ).on( 'change', '.helpdocs-per-page', function() {
        const url = new URL( window.location.href );

        url.searchParams.set( data.key, $( this ).val() );
        url.searchParams.set( '_wpnonce', data.nonce );
        url.searchParams.delete( 'paged' );

        window.location.href = url.toString();
    } );
} );