/**
 * gVectors News Module — admin notices JS.
 * Handles: per-item news notice dismissal + the first-activation opt-in notice.
 *
 * The module is a shared singleton across all gVectors plugins, so this file
 * loads once and reads one shared config object: window.gvectorsNews.
 */
( function( $ ) {
	'use strict';

	function getConfig() {
		return window.gvectorsNews && window.gvectorsNews.ajaxUrl ? window.gvectorsNews : null;
	}

	// ── News notice dismiss: only the clicked item, only for the current admin ──
	$( document ).on( 'click', '.gvectors-news-notice .gvectors-news-dismiss', function() {
		var $notice = $( this ).closest( '.gvectors-news-notice' );
		var config  = getConfig();
		var newsId  = $notice.data( 'news-id' );

		if ( config && newsId ) {
			$.post( config.ajaxUrl, {
				action:  config.ajaxPrefix + 'dismiss_news',
				nonce:   config.nonce,
				news_id: newsId
			} );
		}

		$notice.slideUp( 150, function() { $notice.remove(); } );
	} );

	// ── Opt-in notice: [Enable] / [Not now] ──
	function optin( $btn, enable ) {
		var $notice = $btn.closest( '.gvectors-news-optin' );
		var config  = getConfig();
		if ( ! config ) {
			$notice.slideUp( 150, function() { $notice.remove(); } );
			return;
		}

		$btn.prop( 'disabled', true );
		$.post( config.ajaxUrl, {
			action: config.ajaxPrefix + 'news_optin',
			nonce:  config.nonce,
			enable: enable ? 1 : 0
		} ).always( function() {
			$notice.slideUp( 150, function() { $notice.remove(); } );
		} );
	}

	$( document ).on( 'click', '.gvectors-news-optin-enable', function() {
		optin( $( this ), true );
	} );

	$( document ).on( 'click', '.gvectors-news-optin-later', function() {
		optin( $( this ), false );
	} );

	// ── News & Emails page: the admin came by the menu link with the dot ──
	// That link, and only that one, carries the anchor of the box around the news switch
	// (AdminPage::enqueue_menu_anchor()). With it in the address, bring the box to the middle of
	// the screen and let it beat a few times (the beat itself is in notices.css). An arrival
	// without the anchor (an email, a notice, a save) leaves the page at its top.
	var switchAnchor = 'gvectors-news-service';

	function beat() {
		var box = document.getElementById( switchAnchor );
		if ( ! box || ! box.getAttribute( 'data-gv-attention' ) || window.location.hash !== '#' + switchAnchor ) {
			return;
		}

		var calm = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

		window.setTimeout( function() {
			if ( box.scrollIntoView ) {
				try {
					box.scrollIntoView( { behavior: calm ? 'auto' : 'smooth', block: 'center' } );
				} catch ( e ) {
					box.scrollIntoView();
				}
			}
			// taken off and put back, so the beat starts again when the link is clicked on the page itself
			box.classList.remove( 'gvectors-news-pulse' );
			void box.offsetWidth;
			box.classList.add( 'gvectors-news-pulse' );
		}, 300 );
	}

	$( beat );
	$( window ).on( 'hashchange', beat );

} )( jQuery );
