/**
 * Block editor integration: a sidebar that hosts the shared panel renderer.
 * No JSX/build step – uses wp.element.createElement directly.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var useSelect = wp.data.useSelect;
	var __ = wp.i18n.__;
	// WP 6.6+ exports these from wp.editor; fall back to wp.editPost for older builds.
	var PluginSidebar = ( wp.editor && wp.editor.PluginSidebar ) || wp.editPost.PluginSidebar;
	var PluginSidebarMoreMenuItem = ( wp.editor && wp.editor.PluginSidebarMoreMenuItem ) || wp.editPost.PluginSidebarMoreMenuItem;

	/** Select a block by its index path in the parsed block tree and scroll to it. */
	function selectBlockByPath( path ) {
		var blocks = wp.data.select( 'core/block-editor' ).getBlocks();
		var block = null;
		for ( var i = 0; i < path.length; i++ ) {
			block = blocks[ path[ i ] ];
			if ( ! block ) {
				return;
			}
			blocks = block.innerBlocks || [];
		}
		if ( ! block ) {
			return;
		}
		wp.data.dispatch( 'core/block-editor' ).selectBlock( block.clientId );
		var iframe = document.querySelector( 'iframe[name="editor-canvas"]' );
		var doc = iframe && iframe.contentDocument ? iframe.contentDocument : document;
		var node = doc.querySelector( '[data-block="' + block.clientId + '"]' );
		if ( node ) {
			node.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}
	}

	function Panel() {
		var ref = useRef( null );
		var api = useRef( null );
		var info = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			return {
				postId: editor.getCurrentPostId(),
				status: editor.getEditedPostAttribute( 'status' ),
				dirty: editor.isEditedPostDirty(),
				saving: editor.isSavingPost() && ! editor.isAutosavingPost(),
			};
		}, [] );
		var wasSaving = useRef( false );

		useEffect( function () {
			if ( ! ref.current || ! info.postId || info.status === 'auto-draft' ) {
				return;
			}
			api.current = window.GeoInspectorPanel.mount( ref.current, {
				postId: info.postId,
				onSelectBlock: selectBlockByPath,
			} );
			return function () {
				if ( api.current ) {
					api.current.destroy();
				}
			};
		}, [ info.postId, info.status === 'auto-draft' ] );

		useEffect( function () {
			if ( api.current ) {
				api.current.setDirty( info.dirty );
			}
		}, [ info.dirty ] );

		// After a save finishes, refresh so stale markers reflect the new content.
		useEffect( function () {
			if ( wasSaving.current && ! info.saving && api.current ) {
				api.current.refresh();
			}
			wasSaving.current = info.saving;
		}, [ info.saving ] );

		if ( info.status === 'auto-draft' ) {
			return el( 'p', { className: 'geo-inspector' }, __( 'Save the post once to enable analysis.', 'geo-inspector' ) );
		}
		return el( 'div', { ref: ref } );
	}

	/** The GEO Inspector mark: a magnifier with a quotation mark in the lens (24px grid, currentColor). */
	var icon = el(
		'svg',
		{ xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', width: 24, height: 24, 'aria-hidden': true, focusable: false },
		el( 'circle', { cx: 10, cy: 10, r: 6.6, fill: 'none', stroke: 'currentColor', strokeWidth: 2.4 } ),
		el( 'path', { d: 'M14.9 14.9 20.6 20.6', fill: 'none', stroke: 'currentColor', strokeWidth: 3.2, strokeLinecap: 'round' } ),
		el( 'circle', { cx: 8.1, cy: 9, r: 1.35, fill: 'currentColor' } ),
		el( 'circle', { cx: 11.7, cy: 9, r: 1.35, fill: 'currentColor' } ),
		el( 'path', { d: 'M9.4 9.1c0 1.6-.7 2.6-2 3.1M13 9.1c0 1.6-.7 2.6-2 3.1', fill: 'none', stroke: 'currentColor', strokeWidth: 1.25, strokeLinecap: 'round' } )
	);

	wp.plugins.registerPlugin( 'geo-inspector', {
		icon: icon,
		render: function () {
			return el(
				wp.element.Fragment,
				null,
				el( PluginSidebarMoreMenuItem, { target: 'geo-inspector-sidebar', icon: icon }, __( 'GEO Inspector', 'geo-inspector' ) ),
				el(
					PluginSidebar,
					{ name: 'geo-inspector-sidebar', title: __( 'GEO Inspector', 'geo-inspector' ), icon: icon },
					el( 'div', { className: 'geo-inspector-sidebar' }, el( Panel ) )
				)
			);
		},
	} );
} )( window.wp );
