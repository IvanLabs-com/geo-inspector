/**
 * Settings screen: connection test, model catalogue with prices, and
 * Lite / Balanced / Pro presets. Keys are never sent from the browser; the
 * server uses the key already saved. All catalogue strings are inserted with
 * textContent.
 */
( function ( wp ) {
	'use strict';

	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;

	/* ---------- connection test ---------- */

	document.querySelectorAll( '.geo-test' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var out = btn.parentNode.querySelector( '.geo-test-result' );
			var provider = btn.getAttribute( 'data-provider' );
			var field = document.getElementById( 'geo-key-' + provider );
			var typed = field && field.value.trim() ? field.value.trim() : '';
			var data = { provider: provider };
			if ( typed ) {
				data.key = typed; // tested once on your server, not stored until you save
			}
			out.textContent = __( 'Testing…', 'geo-inspector' );
			out.className = 'geo-test-result';
			wp.apiFetch( { path: '/geo-inspector/v1/providers/test', method: 'POST', data: data } )
				.then( function ( res ) {
					var which = res.tested === 'entered'
						? sprintf( /* translators: %s: masked API key, e.g. sk-or-…1234 */ __( 'Tested the key you entered (%s).', 'geo-inspector' ), res.hint )
						: ( res.hint ? sprintf( /* translators: %s: masked API key, e.g. sk-or-…1234 */ __( 'Tested the saved key (%s).', 'geo-inspector' ), res.hint ) : '' );
					var msg = which + ' ' + res.message;
					if ( res.tested === 'entered' && res.ok ) {
						msg += ' ' + __( 'Not saved yet — click “Save Changes” to keep it.', 'geo-inspector' );
					}
					var d = res.details || {};
					if ( d.limit_remaining !== undefined && d.limit_remaining !== null ) {
						msg += ' ' + sprintf( /* translators: %s: remaining credit in USD */ __( 'Credit limit remaining: $%s.', 'geo-inspector' ), Number( d.limit_remaining ).toFixed( 2 ) );
					} else if ( d.usage !== undefined && d.usage !== null ) {
						msg += ' ' + sprintf( /* translators: %s: amount spent in USD */ __( 'Usage so far: $%s.', 'geo-inspector' ), Number( d.usage ).toFixed( 4 ) );
					}
					out.textContent = msg;
					out.className = 'geo-test-result ' + ( res.ok ? 'is-ok' : 'is-error' );
				} )
				.catch( function ( e ) {
					out.textContent = e.message || __( 'Request failed.', 'geo-inspector' );
					out.className = 'geo-test-result is-error';
				} );
		} );
	} );

	document.querySelectorAll( 'input[name^="geo_inspector_key["]' ).forEach( function ( field ) {
		var note = document.createElement( 'span' );
		note.className = 'geo-unsaved';
		note.setAttribute( 'aria-live', 'polite' );
		field.parentNode.insertBefore( note, field.nextSibling );
		field.addEventListener( 'input', function () {
			note.textContent = field.value.trim() ? ' ' + __( 'Not saved yet — “Test connection” will test this key; click “Save Changes” to keep it.', 'geo-inspector' ) : '';
		} );
	} );

	/* ---------- model picker ---------- */

	var picker = document.getElementById( 'geo-model-picker' );
	if ( ! picker ) {
		return;
	}
	var modelInput = document.getElementById( 'geo-model' );
	var tierInput = document.getElementById( 'geo-model-tier' );
	var info = document.getElementById( 'geo-model-info' );
	var rowsEl = document.getElementById( 'geo-model-rows' );
	var countEl = document.getElementById( 'geo-model-count' );
	var search = document.getElementById( 'geo-model-search' );
	var onlyEligible = document.getElementById( 'geo-model-eligible' );
	var priceNote = document.getElementById( 'geo-price-note' );
	var state = { models: [], byId: {}, tiers: {}, provider: null };

	function h( tag, attrs ) {
		var el = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( v === null || v === undefined || v === false ) {
				return;
			}
			if ( k === 'className' ) {
				el.className = v;
			} else if ( k.indexOf( 'on' ) === 0 ) {
				el.addEventListener( k.slice( 2 ), v );
			} else {
				el.setAttribute( k, v === true ? '' : v );
			}
		} );
		for ( var i = 2; i < arguments.length; i++ ) {
			var c = arguments[ i ];
			if ( c === null || c === undefined || c === false ) {
				continue;
			}
			el.appendChild( typeof c === 'object' ? c : document.createTextNode( String( c ) ) );
		}
		return el;
	}

	function usd( v, digits ) {
		if ( v === null || v === undefined ) {
			return __( 'unknown', 'geo-inspector' );
		}
		if ( v === 0 ) {
			return '$0';
		}
		if ( digits !== undefined ) {
			return '$' + v.toFixed( digits );
		}
		return '$' + ( v < 0.01 ? v.toPrecision( 2 ) : v.toFixed( 3 ) );
	}

	function ctx( n ) {
		if ( ! n ) {
			return '–';
		}
		return n >= 1e6 ? ( n / 1e6 ).toFixed( n % 1e6 ? 1 : 0 ) + 'M' : Math.round( n / 1000 ) + 'k';
	}

	function selectedProvider() {
		var r = document.querySelector( 'input[name="geo_inspector[provider]"]:checked' );
		return r ? r.value : 'openrouter';
	}

	function choose( id, tier ) {
		modelInput.value = id;
		tierInput.value = tier || tierFor( id );
		describe();
		renderTiers();
	}

	function tierFor( id ) {
		var found = 'custom';
		Object.keys( state.tiers ).forEach( function ( k ) {
			var m = state.tiers[ k ].model;
			if ( m && m.id === id ) {
				found = k;
			}
		} );
		return id ? found : '';
	}

	function describe() {
		var m = state.byId[ modelInput.value ];
		if ( ! modelInput.value ) {
			info.textContent = __( 'No model selected yet.', 'geo-inspector' );
			return;
		}
		if ( ! m ) {
			info.textContent = state.models.length ? __( 'Not in the provider\'s current list — check the ID.', 'geo-inspector' ) : '';
			return;
		}
		var parts = [];
		if ( m.audit_cost !== null ) {
			parts.push( sprintf( /* translators: %1$s: cost per audit, %2$s: cost per 100 audits */ __( '≈ %1$s per audit, ≈ %2$s per 100', 'geo-inspector' ), usd( m.audit_cost ), usd( m.audit_cost * 100, 2 ) ) );
		} else {
			parts.push( __( 'price unknown', 'geo-inspector' ) );
		}
		if ( m.structured_output === false ) {
			parts.push( __( 'no JSON-schema support: more failed audits likely', 'geo-inspector' ) );
		}
		if ( m.reasoning ) {
			parts.push( __( 'reasoning model (run at low effort)', 'geo-inspector' ) );
		}
		info.textContent = parts.join( ' · ' );
	}

	function renderTiers() {
		while ( picker.firstChild ) {
			picker.removeChild( picker.firstChild );
		}
		picker.setAttribute( 'aria-busy', 'false' );
		var keys = Object.keys( state.tiers );
		if ( ! keys.length ) {
			picker.appendChild( h( 'p', { className: 'geo-muted' }, __( 'Presets are not available for custom endpoints; enter the model ID below.', 'geo-inspector' ) ) );
			return;
		}
		keys.forEach( function ( k ) {
			var t = state.tiers[ k ];
			var m = t.model;
			var selected = tierInput.value === k && m && m.id === modelInput.value;
			var card = h(
				'button',
				{
					type: 'button',
					role: 'radio',
					'aria-checked': selected ? 'true' : 'false',
					className: 'geo-tier-card is-' + k + ( selected ? ' is-selected' : '' ),
					disabled: ! m,
					onclick: function () {
						if ( m ) {
							choose( m.id, k );
						}
					},
				},
				h( 'span', { className: 'geo-tier-name' }, t.label ),
				m
					? h( 'span', { className: 'geo-tier-price' },
						m.audit_cost !== null ? sprintf( /* translators: %s: cost per audit */ __( '≈ %s / audit', 'geo-inspector' ), usd( m.audit_cost ) ) : __( 'price unknown', 'geo-inspector' ) )
					: null,
				m && m.audit_cost !== null ? h( 'span', { className: 'geo-tier-sub' }, sprintf( /* translators: %s: cost per 100 audits */ __( '≈ %s per 100 audits', 'geo-inspector' ), usd( m.audit_cost * 100, 2 ) ) ) : null,
				h( 'span', { className: 'geo-tier-model' }, m ? m.name : __( 'No suitable model in this provider\'s list', 'geo-inspector' ) ),
				m ? h( 'code', { className: 'geo-tier-id' }, m.id ) : null,
				m && m.price_in !== null ? h( 'span', { className: 'geo-tier-sub' }, sprintf( /* translators: %1$s: input price, %2$s: output price */ __( '%1$s in / %2$s out per 1M tokens', 'geo-inspector' ), usd( m.price_in, 2 ), usd( m.price_out, 2 ) ) ) : null,
				h( 'span', { className: 'geo-tier-blurb' }, t.blurb )
			);
			picker.appendChild( card );
		} );
	}

	function renderRows() {
		var q = ( search.value || '' ).toLowerCase().trim();
		var shown = 0;
		while ( rowsEl.firstChild ) {
			rowsEl.removeChild( rowsEl.firstChild );
		}
		state.models.forEach( function ( m ) {
			if ( onlyEligible.checked && ! m.eligible ) {
				return;
			}
			if ( q && ( m.id + ' ' + m.name ).toLowerCase().indexOf( q ) === -1 ) {
				return;
			}
			if ( shown >= 300 ) {
				return;
			}
			shown++;
			var current = m.id === modelInput.value;
			rowsEl.appendChild(
				h( 'tr', { className: current ? 'is-current' : '' },
					h( 'td', null,
						h( 'strong', null, m.name ), h( 'br' ), h( 'code', null, m.id ),
						m.open_weight ? h( 'span', { className: 'geo-chip' }, __( 'open', 'geo-inspector' ) ) : null,
						m.reasoning ? h( 'span', { className: 'geo-chip' }, __( 'reasoning', 'geo-inspector' ) ) : null,
						m.structured_output === false ? h( 'span', { className: 'geo-chip is-warn' }, __( 'no JSON schema', 'geo-inspector' ) ) : null
					),
					h( 'td', null, m.price_in === null ? '–' : usd( m.price_in, 2 ) ),
					h( 'td', null, m.price_out === null ? '–' : usd( m.price_out, 2 ) ),
					h( 'td', null, usd( m.audit_cost ) ),
					h( 'td', null, ctx( m.context_length ) ),
					h( 'td', null, h( 'button', {
						type: 'button',
						className: 'button button-small',
						'aria-pressed': current ? 'true' : 'false',
						onclick: function () {
							choose( m.id );
							renderRows();
						},
					}, current ? __( 'Selected', 'geo-inspector' ) : __( 'Use', 'geo-inspector' ) ) )
				)
			);
		} );
		countEl.textContent = '(' + sprintf( /* translators: %1$d: number of models shown, %2$d: total number of models */ __( '%1$d shown of %2$d', 'geo-inspector' ), shown, state.models.length ) + ')';
	}

	function load( refresh ) {
		var provider = selectedProvider();
		state.provider = provider;
		picker.setAttribute( 'aria-busy', 'true' );
		info.textContent = __( 'Loading models…', 'geo-inspector' );
		return wp.apiFetch( { path: '/geo-inspector/v1/providers/models?provider=' + encodeURIComponent( provider ) + ( refresh ? '&refresh=1' : '' ) } )
			.then( function ( res ) {
				if ( provider !== selectedProvider() ) {
					return; // user switched provider meanwhile
				}
				state.models = res.models || [];
				state.byId = {};
				state.models.forEach( function ( m ) {
					state.byId[ m.id ] = m;
				} );
				state.tiers = res.tiers || {};
				if ( ! tierInput.value && modelInput.value ) {
					tierInput.value = tierFor( modelInput.value );
				}
				var typ = res.typical || {};
				var src = provider === 'openai'
					? __( 'Prices are OpenRouter\'s public list prices for the same OpenAI models, shown as a reference; OpenAI bills you directly.', 'geo-inspector' )
					: __( 'Prices are OpenRouter\'s public list prices.', 'geo-inspector' );
				priceNote.textContent = state.models.length
					? src + ' ' + sprintf( /* translators: %1$s: input tokens, %2$s: output tokens */ __( '“Per audit” is a rough estimate for a ~1,500-word article: %1$s input + %2$s output tokens (plus ~1,500 for reasoning models). The editor shows an estimate for the actual article before you send, and the real cost afterwards when the provider reports it.', 'geo-inspector' ), ( typ.input_tokens || 4000 ).toLocaleString(), ( typ.output_tokens || 1500 ).toLocaleString() )
					: ( provider === 'openrouter' ? '' : __( 'No models listed. Save a valid API key (and endpoint URL) first, then reload.', 'geo-inspector' ) );
				renderTiers();
				renderRows();
				describe();
			} )
			.catch( function ( e ) {
				picker.setAttribute( 'aria-busy', 'false' );
				info.textContent = e.message || __( 'Could not load models.', 'geo-inspector' );
			} );
	}

	modelInput.addEventListener( 'input', function () {
		tierInput.value = tierFor( modelInput.value );
		describe();
		renderTiers();
	} );
	search.addEventListener( 'input', renderRows );
	onlyEligible.addEventListener( 'change', renderRows );
	document.getElementById( 'geo-refresh-models' ).addEventListener( 'click', function () {
		load( true );
	} );
	document.querySelectorAll( 'input[name="geo_inspector[provider]"]' ).forEach( function ( r ) {
		r.addEventListener( 'change', function () {
			load( false );
		} );
	} );

	load( false );
} )( window.wp );
