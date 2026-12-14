/* Settings page for Partner Rank Cache Warmer. */
( function () {
	var cfg = window.partnerRankCW || {};

	// Live count of the lines in the page list.
	var box = document.getElementById( 'partner_rank_cw_urls' );
	var out = document.querySelector( '.prcw-count' );
	if ( box && out ) {
		var max = parseInt( out.getAttribute( 'data-max' ), 10 );
		var count = function () {
			var n = box.value.split( /\r?\n/ ).filter( function ( l ) {
				return l.trim() !== '';
			} ).length;
			out.textContent = n + ' / ' + max;
			out.classList.toggle( 'is-over', n > max );
		};
		box.addEventListener( 'input', count );
		count();
	}

	// While a run is going, reload the page each time another page is done.
	// wp_localize_script turns every value into a string, so compare the text.
	if ( 'yes' !== cfg.active ) {
		return;
	}
	var last = -1;
	var poll = function () {
		var url = cfg.ajaxUrl + '?action=partner_rank_cw_status&_ajax_nonce=' + encodeURIComponent( cfg.nonce );
		fetch( url, { credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( d ) {
				if ( ! d || ! d.success ) {
					return;
				}
				if ( ! d.data.active || ( last !== -1 && d.data.done !== last ) ) {
					window.location.href = cfg.pageUrl;
					return;
				}
				last = d.data.done;
				setTimeout( poll, 3000 );
			} )
			.catch( function () {
				setTimeout( poll, 5000 );
			} );
	};
	setTimeout( poll, 3000 );
} )();
