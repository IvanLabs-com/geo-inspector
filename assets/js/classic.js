/**
 * Classic editor meta box: mounts the shared panel.
 */
( function () {
	'use strict';

	function isDirty() {
		var ed = window.tinymce && window.tinymce.get ? window.tinymce.get( 'content' ) : null;
		if ( ed && ! ed.isHidden() && ed.isDirty() ) {
			return true;
		}
		return !! window.geoInspectorClassicDirty;
	}

	function init() {
		var mountEl = document.querySelector( '.geo-inspector-mount' );
		if ( ! mountEl || ! window.GeoInspectorPanel ) {
			return;
		}
		var api = window.GeoInspectorPanel.mount( mountEl, {
			postId: parseInt( mountEl.getAttribute( 'data-post-id' ), 10 ),
			onSelectBlock: null, // classic content has no blocks to select
		} );
		var text = document.getElementById( 'content' );
		var title = document.getElementById( 'title' );
		[ text, title ].forEach( function ( node ) {
			if ( node ) {
				node.addEventListener( 'input', function () {
					window.geoInspectorClassicDirty = true;
					api.setDirty( true );
				} );
			}
		} );
		window.setInterval( function () {
			api.setDirty( isDirty() );
		}, 3000 );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
