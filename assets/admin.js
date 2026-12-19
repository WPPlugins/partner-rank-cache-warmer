/* Settings page for Partner Rank Cache Warmer. */
( function () {
	var cfg = window.partnerRankCW || {};
	var $ = function ( sel ) {
		return document.querySelector( sel );
	};

	// Live count of the lines in the page list, against the limit in the box above it.
	var box = $( '#partner_rank_cw_urls' );
	var out = $( '.prcw-count' );
	var limit = $( '#partner_rank_cw_list_limit' );
	var warn = $( '.prcw-list-warn' );
	var count = function () {
		if ( ! box || ! out ) {
			return;
		}
		var max = limit ? parseInt( limit.value, 10 ) || 1 : parseInt( out.getAttribute( 'data-max' ), 10 );
		var n = box.value.split( /\r?\n/ ).filter( function ( l ) {
			return l.trim() !== '';
		} ).length;
		out.textContent = n + ' / ' + max;
		out.classList.toggle( 'is-over', n > max );
		if ( warn ) {
			warn.hidden = max <= 100;
		}
	};
	if ( box ) {
		box.addEventListener( 'input', count );
	}
	if ( limit ) {
		limit.addEventListener( 'input', count );
	}
	count();

	// Sitemap options: dim them when switched off, and show how long a full pass takes.
	var smOn = document.querySelector( 'input[name="partner_rank_cw_sitemap"]' );
	var smFields = $( '.prcw-sitemap-fields' );
	var smLimit = $( '#partner_rank_cw_sitemap_limit' );
	var smPause = $( '#partner_rank_cw_sitemap_pause' );
	var estimate = $( '.prcw-estimate' );
	var updateSitemap = function () {
		if ( smFields && smOn ) {
			smFields.classList.toggle( 'is-off', ! smOn.checked );
		}
		if ( ! estimate || ! smLimit || ! smPause ) {
			return;
		}
		// Each page takes the pause plus roughly one second to build.
		var mins = Math.max( 1, Math.round( ( parseInt( smLimit.value, 10 ) || 0 ) * ( ( parseInt( smPause.value, 10 ) || 1 ) + 1 ) / 60 ) );
		estimate.textContent = ( cfg.minutes || '' ).replace( '%d', mins ) + ( mins > 120 ? ' ' + ( cfg.busy || '' ) : '' );
	};
	[ smOn, smLimit, smPause ].forEach( function ( el ) {
		if ( el ) {
			el.addEventListener( 'input', updateSitemap );
			el.addEventListener( 'change', updateSitemap );
		}
	} );
	updateSitemap();

	// While a run is going, update the progress in place and reload once it finishes.
	// wp_localize_script turns every value into a string, so compare the text.
	if ( 'yes' !== cfg.active ) {
		return;
	}
	var setBar = function ( name, done, total ) {
		var bar = document.querySelector( '[data-prcw="' + name + '"]' );
		if ( bar && total ) {
			bar.style.width = Math.round( ( done / total ) * 100 ) + '%';
		}
	};
	var setText = function ( name, done, total ) {
		var el = document.querySelector( '[data-prcw="' + name + '"]' );
		if ( el && total ) {
			el.textContent = el.textContent.replace( /\d+ (\D+) \d+/, done + ' $1 ' + total );
		}
	};
	var phase = null;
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
				var p = d.data;
				// Reload when the run ends, or when it moves on to the sitemap so the second bar appears.
				if ( ! p.active || ( phase !== null && p.phase !== phase ) || ( p.phase === 'sitemap' && ! document.querySelector( '[data-prcw="sm-bar"]' ) ) ) {
					window.location.href = cfg.pageUrl;
					return;
				}
				phase = p.phase;
				setText( 'list-text', p.done, p.total );
				setBar( 'list-bar', p.done, p.total );
				if ( p.sm_state === 'warming' ) {
					// Written in full, because the label had no numbers while the sitemap was being read.
					var smEl = document.querySelector( '[data-prcw="sm-text"]' );
					if ( smEl && cfg.smText ) {
						smEl.textContent = cfg.smText.replace( '%1$d', p.sm_done ).replace( '%2$d', p.sm_total );
					}
					setBar( 'sm-bar', p.sm_done, p.sm_total );
				}
				setTimeout( poll, 4000 );
			} )
			.catch( function () {
				setTimeout( poll, 6000 );
			} );
	};
	setTimeout( poll, 3000 );
} )();
