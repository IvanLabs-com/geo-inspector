/**
 * GEO Inspector panel renderer, shared by the block-editor sidebar and the
 * classic-editor meta box. Plain DOM, no build step.
 *
 * Security: every string that came from the server or the model is inserted
 * with textContent (via h()), never innerHTML.
 */
( function () {
	'use strict';

	var apiFetch = window.wp.apiFetch;
	var __ = window.wp.i18n.__;
	var sprintf = window.wp.i18n.sprintf;
	var cfg = window.geoInspectorConfig || { rubric: { categories: [] } };
	var NS = '/geo-inspector/v1';

	var CATEGORY_LABELS = {};
	( cfg.rubric.categories || [] ).forEach( function ( c ) {
		CATEGORY_LABELS[ c.key ] = c.label;
	} );

	/** Tiny hyperscript: h('div', {className:'x', onclick: fn}, 'text', child) */
	function h( tag, attrs ) {
		var el = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( v === null || v === undefined || v === false ) {
				return;
			}
			if ( k.indexOf( 'on' ) === 0 && typeof v === 'function' ) {
				el.addEventListener( k.slice( 2 ), v );
			} else if ( k === 'className' ) {
				el.className = v;
			} else if ( k === 'href' ) {
				// Only http(s) links are ever rendered.
				if ( /^https?:\/\//i.test( String( v ) ) ) {
					el.setAttribute( 'href', v );
				}
			} else {
				el.setAttribute( k, v === true ? '' : String( v ) );
			}
		} );
		for ( var i = 2; i < arguments.length; i++ ) {
			append( el, arguments[ i ] );
		}
		return el;
	}

	function append( el, child ) {
		if ( child === null || child === undefined || child === false ) {
			return;
		}
		if ( Array.isArray( child ) ) {
			child.forEach( function ( c ) {
				append( el, c );
			} );
			return;
		}
		el.appendChild( typeof child === 'object' ? child : document.createTextNode( String( child ) ) );
	}

	function errMessage( e ) {
		return ( e && e.message ) || __( 'Request failed.', 'geo-inspector' );
	}

	function fmtDate( iso ) {
		try {
			return new Date( iso ).toLocaleString();
		} catch ( e ) {
			return iso;
		}
	}

	function fmtCost( v, currency ) {
		if ( v === null || v === undefined ) {
			return null;
		}
		return ( currency === 'USD' || ! currency ? '$' : currency + ' ' ) + Number( v ).toFixed( v < 0.01 ? 5 : 4 );
	}

	function scoreClass( s ) {
		if ( s === null || s === undefined ) {
			return 'is-na';
		}
		return s >= 75 ? 'is-good' : s >= 50 ? 'is-mid' : 'is-low';
	}

	function mount( root, opts ) {
		var postId = opts.postId;
		var state = {
			dirty: false,
			local: null,
			localError: null,
			preview: null,
			history: [],
			currentHash: null,
			audit: null,
			consentOpen: false,
			consentChecked: false,
			force: false,
			busy: false,
			status: '',
			error: null,
		};
		var pollTimer = null;
		var pollDelay = 2000;

		root.classList.add( 'geo-inspector' );

		function set( patch ) {
			Object.keys( patch ).forEach( function ( k ) {
				state[ k ] = patch[ k ];
			} );
			render();
		}

		/* ---------- data ---------- */

		function loadHistory() {
			return apiFetch( { path: NS + '/posts/' + postId + '/audits' } ).then( function ( res ) {
				set( { history: res.audits || [], currentHash: res.current_hash } );
				return res;
			} );
		}

		function loadPreview() {
			return apiFetch( { path: NS + '/posts/' + postId + '/preview' } ).then( function ( p ) {
				set( { preview: p } );
			} );
		}

		function runLocal() {
			set( { busy: true, status: __( 'Running structural checks…', 'geo-inspector' ), localError: null } );
			apiFetch( { path: NS + '/posts/' + postId + '/audits', method: 'POST', data: { mode: 'local' } } )
				.then( function ( res ) {
					set( { local: res, busy: false, status: __( 'Structural checks complete.', 'geo-inspector' ) } );
				} )
				.catch( function ( e ) {
					set( { busy: false, localError: errMessage( e ), status: '' } );
				} );
		}

		function openAudit( id ) {
			stopPolling();
			return apiFetch( { path: NS + '/audits/' + id } ).then( function ( a ) {
				set( { audit: a, error: null } );
				if ( a.state === 'queued' || a.state === 'running' ) {
					schedulePoll( id );
				}
				return a;
			} );
		}

		function startFull() {
			set( { busy: true, error: null, status: __( 'Queuing AI audit…', 'geo-inspector' ) } );
			apiFetch( {
				path: NS + '/posts/' + postId + '/audits',
				method: 'POST',
				data: { mode: 'full', consent: true, force: state.force },
			} )
				.then( function ( res ) {
					set( {
						busy: false,
						consentOpen: false,
						consentChecked: false,
						force: false,
						status: res.deduplicated && res.state === 'completed'
							? __( 'This exact content was already audited with the same model. Showing that result (no new charge).', 'geo-inspector' )
							: __( 'AI audit queued.', 'geo-inspector' ),
					} );
					pollDelay = 2000;
					return Promise.all( [ openAudit( res.audit_id ), loadHistory(), loadPreview() ] );
				} )
				.catch( function ( e ) {
					set( { busy: false, error: errMessage( e ), status: '' } );
				} );
		}

		function cancelAudit( id ) {
			apiFetch( { path: NS + '/audits/' + id + '/cancel', method: 'POST' } )
				.then( function ( res ) {
					set( { status: res.message } );
					return openAudit( id ).then( loadHistory );
				} )
				.catch( function ( e ) {
					set( { error: errMessage( e ) } );
				} );
		}

		function deleteAudit( id ) {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Delete this stored audit? This cannot be undone.', 'geo-inspector' ) ) ) {
				return;
			}
			apiFetch( { path: NS + '/audits/' + id, method: 'DELETE' } )
				.then( function () {
					if ( state.audit && state.audit.id === id ) {
						state.audit = null;
					}
					set( { status: __( 'Audit deleted.', 'geo-inspector' ) } );
					return loadHistory();
				} )
				.catch( function ( e ) {
					set( { error: errMessage( e ) } );
				} );
		}

		function schedulePoll( id ) {
			stopPolling();
			pollTimer = window.setTimeout( function () {
				openAudit( id ).then( function ( a ) {
					if ( a.state !== 'queued' && a.state !== 'running' ) {
						loadHistory();
						set( { status: a.state === 'completed' ? __( 'AI audit complete.', 'geo-inspector' ) : sprintf( /* translators: %s: audit state, e.g. queued or running */ __( 'AI audit %s.', 'geo-inspector' ), a.state ) } );
					}
				} ).catch( function ( e ) {
					set( { error: errMessage( e ) } );
				} );
			}, pollDelay );
			pollDelay = Math.min( pollDelay * 1.5, 10000 );
		}

		function stopPolling() {
			if ( pollTimer ) {
				window.clearTimeout( pollTimer );
				pollTimer = null;
			}
		}

		/* ---------- views ---------- */

		function viewLocal() {
			var body = [];
			if ( state.localError ) {
				body.push( h( 'p', { className: 'geo-error', role: 'alert' }, state.localError ) );
			}
			if ( state.local ) {
				var m = state.local.local.metrics;
				var localStale = state.currentHash && state.local.content_hash !== state.currentHash;
				if ( localStale ) {
					body.push( h( 'p', { className: 'geo-stale' }, __( 'Content changed since these checks ran.', 'geo-inspector' ) ) );
				}
				body.push(
					h(
						'dl',
						{ className: 'geo-metrics' },
						metric( __( 'Words', 'geo-inspector' ), m.words ),
						metric( __( 'Headings', 'geo-inspector' ), m.question_headings ? sprintf( /* translators: %1$d: number of headings, %2$d: how many of them are phrased as questions */ __( '%1$d (%2$d as questions)', 'geo-inspector' ), m.headings, m.question_headings ) : m.headings ),
						metric( __( 'Lists / tables', 'geo-inspector' ), m.lists + ' / ' + m.tables ),
						metric( __( 'Links int / ext', 'geo-inspector' ), m.internal_links + ' / ' + m.external_links ),
						metric( __( 'Omitted blocks', 'geo-inspector' ), m.omitted_blocks )
					)
				);
				var checks = state.local.local.checks;
				if ( ! checks.length ) {
					body.push( h( 'p', null, __( 'No structural issues found.', 'geo-inspector' ) ) );
				} else {
					body.push(
						h(
							'ul',
							{ className: 'geo-checks' },
							checks.map( function ( c ) {
								return h(
									'li',
									{ className: 'geo-check is-' + c.severity },
									h( 'span', { className: 'geo-badge is-' + c.severity }, c.severity ),
									' ',
									c.message,
									c.detail ? h( 'code', { className: 'geo-detail' }, c.detail ) : null,
									c.block_id ? blockButton( c.block_id, state.local.records, ! localStale ) : null
								);
							} )
						)
					);
				}
			}
			return h(
				'section',
				{ className: 'geo-section' },
				h( 'h3', null, __( 'Structural checks', 'geo-inspector' ) ),
				h( 'p', { className: 'geo-muted' }, __( 'Free. Runs on your server; nothing is sent anywhere.', 'geo-inspector' ) ),
				h( 'button', { type: 'button', className: 'components-button is-secondary', onclick: runLocal, disabled: state.busy }, __( 'Run structural checks', 'geo-inspector' ) ),
				body
			);
		}

		function metric( label, value ) {
			return [ h( 'dt', null, label ), h( 'dd', null, String( value ) ) ];
		}

		function findRecord( id, records ) {
			for ( var i = 0; i < ( records || [] ).length; i++ ) {
				if ( records[ i ].id === id ) {
					return records[ i ];
				}
			}
			return null;
		}

		function blockButton( blockId, records, enabled ) {
			var rec = findRecord( blockId, records );
			if ( ! rec || ! opts.onSelectBlock || ! rec.block_path || ! rec.block_path.length ) {
				return h( 'span', { className: 'geo-blockref' }, blockId );
			}
			return h(
				'button',
				{
					type: 'button',
					className: 'components-button is-link geo-blockref',
					disabled: ! enabled,
					title: enabled ? __( 'Select this block in the editor', 'geo-inspector' ) : __( 'Content changed; block positions may no longer match', 'geo-inspector' ),
					onclick: function () {
						opts.onSelectBlock( rec.block_path );
					},
				},
				sprintf( /* translators: %s: block reference in the audit, e.g. b0003 */ __( 'Show %s', 'geo-inspector' ), blockId )
			);
		}

		function viewAiControls() {
			var p = state.preview;
			var out = [ h( 'h3', null, __( 'AI audit', 'geo-inspector' ) ) ];
			if ( ! p ) {
				out.push( h( 'p', { className: 'geo-muted' }, __( 'Loading…', 'geo-inspector' ) ) );
				return h( 'section', { className: 'geo-section' }, out );
			}
			if ( ! p.configured ) {
				out.push( h( 'p', null, __( 'No AI provider configured. Structural checks still work.', 'geo-inspector' ) ) );
				if ( cfg.settingsUrl ) {
					out.push( h( 'a', { href: cfg.settingsUrl }, __( 'Configure a provider', 'geo-inspector' ) ) );
				}
				return h( 'section', { className: 'geo-section' }, out );
			}
			out.push( h( 'p', { className: 'geo-muted' }, sprintf( /* translators: %1$s: provider name, %2$s: model ID */ __( '%1$s · %2$s', 'geo-inspector' ), p.provider_label, p.model ) ) );
			if ( ! p.can_run ) {
				out.push( h( 'p', null, __( 'Your role cannot run paid AI audits on this site.', 'geo-inspector' ) ) );
				return h( 'section', { className: 'geo-section' }, out );
			}
			if ( p.too_large ) {
				out.push( h( 'p', { className: 'geo-error' }, sprintf( /* translators: %1$d: article length in characters, %2$d: configured limit */ __( 'Article too long (%1$d characters, limit %2$d). It will not be truncated silently.', 'geo-inspector' ), p.characters, p.max_input_chars ) ) );
				return h( 'section', { className: 'geo-section' }, out );
			}
			var active = state.audit && ( state.audit.state === 'queued' || state.audit.state === 'running' );
			if ( ! state.consentOpen ) {
				out.push(
					h( 'button', {
						type: 'button',
						className: 'components-button is-primary',
						disabled: state.busy || active,
						'aria-expanded': 'false',
						onclick: function () {
							loadPreview();
							set( { consentOpen: true, consentChecked: false } );
						},
					}, __( 'Analyze saved content…', 'geo-inspector' ) )
				);
				if ( p.remaining_today !== null && p.remaining_today !== undefined ) {
					out.push( h( 'p', { className: 'geo-muted' }, sprintf( /* translators: %d: number of AI audits the user can still run */ __( '%d AI audits left (24-hour limit).', 'geo-inspector' ), p.remaining_today ) ) );
				}
				return h( 'section', { className: 'geo-section' }, out );
			}

			// Consent / transparency panel.
			var srcLabel = {
				admin_prices: __( 'prices set by your admin', 'geo-inspector' ),
				openrouter_list: __( 'OpenRouter list price', 'geo-inspector' ),
				openrouter_reference: __( 'OpenRouter reference price', 'geo-inspector' ),
			};
			var est = p.cost_estimate
				? ( p.cost_estimate.typical_usd !== undefined && p.cost_estimate.typical_usd !== null
					? sprintf( /* translators: %1$s: typical cost in USD, %2$s: maximum cost in USD, %3$s: where the prices come from */ __( 'usually ~$%1$s, at most ~$%2$s (%3$s)', 'geo-inspector' ), Number( p.cost_estimate.typical_usd ).toPrecision( 2 ), p.cost_estimate.max_usd, srcLabel[ p.cost_estimate.source ] || p.cost_estimate.source )
					: sprintf( /* translators: %1$s: maximum cost in USD, %2$s: where the prices come from */ __( 'up to about $%1$s (%2$s)', 'geo-inspector' ), p.cost_estimate.max_usd, srcLabel[ p.cost_estimate.source ] || p.cost_estimate.source ) )
				: __( 'unknown — this provider/model has no price configured', 'geo-inspector' );
			var checkboxId = 'geo-consent-' + postId;
			out.push(
				h(
					'div',
					{ className: 'geo-consent', role: 'group', 'aria-label': __( 'Confirm data transfer', 'geo-inspector' ) },
					state.dirty ? h( 'p', { className: 'geo-warn' }, __( 'You have unsaved changes. Only the last SAVED version will be analyzed.', 'geo-inspector' ) ) : null,
					! p.is_public ? h( 'p', { className: 'geo-warn' }, sprintf( /* translators: %s: post status, e.g. draft or private */ __( 'This post is not public (status: %s). Its content will leave this site.', 'geo-inspector' ), p.post_status ) ) : null,
					h( 'p', null, h( 'strong', null, __( 'Sent to: ', 'geo-inspector' ) ), p.destination_host + ' (' + p.provider_label + ', ' + p.model + ')' ),
					h( 'ul', { className: 'geo-list' }, p.data_sent.map( function ( d ) {
						return h( 'li', null, d );
					} ) ),
					h( 'p', null, h( 'strong', null, __( 'Not sent: ', 'geo-inspector' ) ) ),
					h( 'ul', { className: 'geo-list' }, p.data_not_sent.map( function ( d ) {
						return h( 'li', null, d );
					} ) ),
					h( 'p', null, sprintf( /* translators: %1$d: estimated input tokens, %2$d: output token limit, %3$s: cost estimate text */ __( 'Size: ~%1$d input tokens, max %2$d output tokens. Estimated cost: %3$s. Billed by the provider to your account.', 'geo-inspector' ), p.estimated_input_tokens, p.max_output_tokens, est ) ),
					p.repair_enabled ? h( 'p', { className: 'geo-muted' }, __( 'If the output is malformed, one extra (billed) repair request may be made.', 'geo-inspector' ) ) : null,
					h(
						'p',
						null,
						h( 'input', {
							type: 'checkbox',
							id: checkboxId,
							checked: state.consentChecked,
							onchange: function ( e ) {
								set( { consentChecked: e.target.checked } );
							},
						} ),
						' ',
						h( 'label', { for: checkboxId }, __( 'I understand and want to send this article to the provider.', 'geo-inspector' ) )
					),
					hasCompletedCurrent()
						? h(
							'p',
							null,
							h( 'input', {
								type: 'checkbox',
								id: checkboxId + '-force',
								checked: state.force,
								onchange: function ( e ) {
									set( { force: e.target.checked } );
								},
							} ),
							' ',
							h( 'label', { for: checkboxId + '-force' }, __( 'Re-run even though this content was already audited (new charge)', 'geo-inspector' ) )
						)
						: null,
					h( 'button', { type: 'button', className: 'components-button is-primary', disabled: ! state.consentChecked || state.busy, onclick: startFull }, __( 'Send and analyze', 'geo-inspector' ) ),
					' ',
					h( 'button', {
						type: 'button',
						className: 'components-button is-tertiary',
						onclick: function () {
							set( { consentOpen: false } );
						},
					}, __( 'Cancel', 'geo-inspector' ) )
				)
			);
			return h( 'section', { className: 'geo-section' }, out );
		}

		// Mirrors the server's de-duplication: same content AND same provider/model.
		// A different model is a new audit, so it must not be offered as a "re-run".
		function hasCompletedCurrent() {
			var p = state.preview;
			return state.history.some( function ( a ) {
				return a.state === 'completed' && ! a.stale && a.mode === 'full' &&
					( ! p || ( a.provider === p.provider && a.model === p.model ) );
			} );
		}

		function viewAudit() {
			var a = state.audit;
			if ( ! a ) {
				return null;
			}
			var out = [];
			var head = h( 'div', { className: 'geo-audit-head' },
				h( 'strong', null, sprintf( /* translators: %d: audit ID */ __( 'Audit #%d', 'geo-inspector' ), a.id ) ),
				' · ',
				fmtDate( a.created_at ),
				' · ',
				a.model
			);
			out.push( head );

			if ( a.state === 'queued' || a.state === 'running' ) {
				out.push(
					h( 'p', { className: 'geo-progress' }, h( 'span', { className: 'geo-spinner', 'aria-hidden': 'true' } ), ' ',
						a.state === 'queued' ? __( 'Queued — waiting for a background worker…', 'geo-inspector' ) : __( 'Running — waiting for the model…', 'geo-inspector' ) ),
					h( 'button', { type: 'button', className: 'components-button is-secondary', onclick: function () {
						cancelAudit( a.id );
					} }, __( 'Cancel audit', 'geo-inspector' ) ),
					a.state === 'running' ? h( 'p', { className: 'geo-muted' }, __( 'A request already sent cannot be recalled and may still be billed.', 'geo-inspector' ) ) : null
				);
				return h( 'section', { className: 'geo-section geo-audit' }, out );
			}

			if ( a.state === 'failed' || a.state === 'cancelled' ) {
				out.push( h( 'p', { className: a.state === 'failed' ? 'geo-error' : 'geo-muted', role: 'alert' }, ( a.state === 'failed' ? __( 'Failed: ', 'geo-inspector' ) : __( 'Cancelled: ', 'geo-inspector' ) ) + ( a.error_message || a.error_code || '' ) ) );
				if ( a.result && a.result.usage ) {
					out.push( viewUsage( a.result.usage ) );
				}
				return h( 'section', { className: 'geo-section geo-audit' }, out );
			}

			var r = a.result;
			if ( a.stale ) {
				out.push( h( 'p', { className: 'geo-stale', role: 'note' }, __( 'Outdated: the saved content changed after this audit. Scores below describe the earlier version.', 'geo-inspector' ) ) );
			}
			var sc = r.score;
			if ( sc.status === 'scored' ) {
				out.push(
					h( 'div', { className: 'geo-overall ' + scoreClass( sc.overall ) + ( a.stale ? ' is-stale' : '' ) },
						h( 'span', { className: 'geo-overall-num' }, String( sc.overall ) ),
						h( 'span', { className: 'geo-overall-label' }, __( 'Estimated citation readiness', 'geo-inspector' ) )
					)
				);
			} else {
				out.push( h( 'div', { className: 'geo-overall is-na' },
					h( 'span', { className: 'geo-overall-label' }, __( 'Insufficient evidence for an overall score', 'geo-inspector' ) ) ) );
			}
			out.push( h( 'p', { className: 'geo-muted' }, sprintf( /* translators: %1$d: weighted coverage percent, %2$d: minimum coverage percent, %3$s: rubric version */ __( 'Coverage %1$d%% (threshold %2$d%%) · rubric v%3$s · computed by the plugin, not the model', 'geo-inspector' ), sc.coverage, sc.threshold, ( a.rubric && a.rubric.version ) || '?' ) ) );

			// Categories.
			out.push( h( 'h4', null, __( 'Categories', 'geo-inspector' ) ) );
			out.push(
				h( 'ul', { className: 'geo-cats' }, sc.categories.map( function ( c ) {
					var detail = r.categories[ c.key ] || {};
					return h( 'li', null,
						h( 'details', null,
							h( 'summary', null,
								h( 'span', { className: 'geo-cat-label' }, c.label ),
								h( 'span', { className: 'geo-cat-score ' + scoreClass( c.score ) }, c.score === null ? __( 'n/a', 'geo-inspector' ) : String( c.score ) ),
								h( 'span', { className: 'geo-bar', 'aria-hidden': 'true' }, h( 'span', { className: 'geo-bar-fill ' + scoreClass( c.score ), style: 'width:' + ( c.score || 0 ) + '%' } ) )
							),
							h( 'p', null, detail.rationale || '' ),
							h( 'p', { className: 'geo-muted' }, sprintf( /* translators: %d: category weight */ __( 'Weight %d', 'geo-inspector' ), c.weight ) ),
							( detail.block_ids || [] ).length ? h( 'p', null, detail.block_ids.map( function ( id ) {
								return blockButton( id, a.records, ! a.stale );
							} ) ) : null
						)
					);
				} ) )
			);

			// Findings.
			out.push( h( 'h4', null, sprintf( /* translators: %d: number of findings */ __( 'Findings (%d)', 'geo-inspector' ), r.findings.length ) ) );
			out.push(
				h( 'ol', { className: 'geo-findings' }, r.findings.map( function ( f ) {
					return h( 'li', { className: 'geo-finding is-' + f.severity },
						h( 'div', null,
							h( 'span', { className: 'geo-badge is-' + f.severity }, f.severity ),
							' ',
							h( 'span', { className: 'geo-muted' }, CATEGORY_LABELS[ f.category ] || f.category )
						),
						h( 'p', null, h( 'strong', null, f.problem ) ),
						f.evidence ? h( 'blockquote', { className: 'geo-evidence' }, f.evidence ) : null,
						evidenceNote( f ),
						h( 'p', null, h( 'span', { className: 'geo-fix-label' }, __( 'Suggestion: ', 'geo-inspector' ) ), f.recommendation ),
						f.block_id ? blockButton( f.block_id, a.records, ! a.stale ) : null
					);
				} ) )
			);

			if ( r.missing_questions && r.missing_questions.length ) {
				out.push( h( 'h4', null, __( 'Questions readers may ask that the article does not answer', 'geo-inspector' ) ) );
				out.push( h( 'ul', { className: 'geo-list' }, r.missing_questions.map( function ( q ) {
					return h( 'li', null, q );
				} ) ) );
			}
			out.push( h( 'h4', null, __( 'Limitations', 'geo-inspector' ) ) );
			out.push( h( 'ul', { className: 'geo-list' },
				( r.limitations || [] ).map( function ( q ) {
					return h( 'li', null, q );
				} ),
				h( 'li', null, __( 'This is an estimate of extractability and attribution signals, not a prediction of real AI citations. Source credibility and originality cannot be verified from the text alone.', 'geo-inspector' ) )
			) );
			if ( r.dropped_block_ids ) {
				out.push( h( 'p', { className: 'geo-muted' }, sprintf( /* translators: %d: number of removed block references */ __( '%d block reference(s) from the model did not exist and were removed.', 'geo-inspector' ), r.dropped_block_ids ) ) );
			}
			out.push( viewUsage( r.usage || {} ) );
			return h( 'section', { className: 'geo-section geo-audit' }, out );
		}

		function evidenceNote( f ) {
			var map = {
				verified: [ 'is-ok', __( 'Excerpt found verbatim in the article.', 'geo-inspector' ) ],
				unverified: [ 'is-warn', __( 'Excerpt NOT found in the article text — the model may have paraphrased or invented it. Treat with caution.', 'geo-inspector' ) ],
				invalid_block: [ 'is-warn', __( 'The model cited a block that does not exist.', 'geo-inspector' ) ],
			};
			var m = map[ f.evidence_status ];
			return m ? h( 'p', { className: 'geo-evidence-status ' + m[ 0 ] }, m[ 1 ] ) : null;
		}

		function viewUsage( u ) {
			var cost = fmtCost( u.cost, u.cost_currency );
			return h( 'p', { className: 'geo-usage geo-muted' },
				sprintf( /* translators: %1$s: input tokens, %2$s: output tokens */ __( 'Tokens: %1$s in / %2$s out', 'geo-inspector' ), u.input_tokens === null || u.input_tokens === undefined ? '?' : u.input_tokens, u.output_tokens === null || u.output_tokens === undefined ? '?' : u.output_tokens ),
				' · ',
				cost ? sprintf( /* translators: %s: cost with currency */ __( 'Cost %s (reported by provider)', 'geo-inspector' ), cost ) : __( 'Cost not reported by provider', 'geo-inspector' ),
				u.requests > 1 ? ' · ' + sprintf( /* translators: %d: number of provider requests */ __( '%d requests', 'geo-inspector' ), u.requests ) : '',
				u.request_id ? h( 'br' ) : null,
				u.request_id ? sprintf( /* translators: %s: provider request ID */ __( 'Request ID: %s', 'geo-inspector' ), u.request_id ) : null
			);
		}

		function viewHistory() {
			var items = state.history.filter( function ( a ) {
				return a.mode === 'full';
			} );
			if ( ! items.length ) {
				return null;
			}
			return h( 'section', { className: 'geo-section' },
				h( 'h3', null, __( 'History', 'geo-inspector' ) ),
				h( 'ul', { className: 'geo-history' }, items.map( function ( a ) {
					var current = state.audit && state.audit.id === a.id;
					return h( 'li', { className: current ? 'is-current' : '' },
						h( 'button', { type: 'button', className: 'components-button is-link', 'aria-current': current ? 'true' : null, onclick: function () {
							openAudit( a.id );
						} }, '#' + a.id + ' · ' + fmtDate( a.created_at ) ),
						' ',
						h( 'span', { className: 'geo-badge is-' + a.state }, a.state ),
						a.stale ? h( 'span', { className: 'geo-badge is-stale' }, __( 'outdated', 'geo-inspector' ) ) : null,
						a.cost !== null ? h( 'span', { className: 'geo-muted' }, ' ' + fmtCost( a.cost, a.cost_currency ) ) : null,
						a.state !== 'queued' && a.state !== 'running'
							? h( 'button', { type: 'button', className: 'components-button is-link is-destructive', 'aria-label': sprintf( /* translators: %d: audit ID */ __( 'Delete audit %d', 'geo-inspector' ), a.id ), onclick: function () {
								deleteAudit( a.id );
							} }, '×' )
							: null
					);
				} ) )
			);
		}

		function scrollParent( el ) {
			for ( var n = el.parentElement; n; n = n.parentElement ) {
				var oy = window.getComputedStyle( n ).overflowY;
				if ( ( oy === 'auto' || oy === 'scroll' ) && n.scrollHeight > n.clientHeight ) {
					return n;
				}
			}
			return document.scrollingElement;
		}

		function render() {
			var focused = document.activeElement && root.contains( document.activeElement ) ? document.activeElement.id : null;
			// Full re-render: keep the sidebar's scroll position, or the panel
			// jumps under the user's pointer on every state change.
			var scroller = scrollParent( root );
			var scrollTop = scroller ? scroller.scrollTop : 0;
			root.style.minHeight = root.offsetHeight + 'px';
			while ( root.firstChild ) {
				root.removeChild( root.firstChild );
			}
			append(
				root,
				[
					h( 'div', { className: 'screen-reader-text geo-live', role: 'status', 'aria-live': 'polite' }, state.status ),
					state.status ? h( 'p', { className: 'geo-status', 'aria-hidden': 'true' }, state.status ) : null,
					state.error ? h( 'p', { className: 'geo-error', role: 'alert' }, state.error ) : null,
					state.dirty ? h( 'p', { className: 'geo-warn' }, __( 'Unsaved changes are not analyzed. Save first to audit the current text.', 'geo-inspector' ) ) : null,
					viewLocal(),
					viewAiControls(),
					viewAudit(),
					viewHistory(),
				]
			);
			root.style.minHeight = '';
			if ( scroller ) {
				scroller.scrollTop = scrollTop;
			}
			if ( focused ) {
				var el = document.getElementById( focused );
				if ( el ) {
					el.focus( { preventScroll: true } );
				}
			}
		}

		function refresh() {
			return Promise.all( [ loadHistory(), loadPreview() ] )
				.then( function ( res ) {
					var hist = res[ 0 ].audits || [];
					var latest = hist.filter( function ( a ) {
						return a.mode === 'full';
					} )[ 0 ];
					if ( latest && ( ! state.audit || state.audit.id === latest.id ) ) {
						return openAudit( latest.id );
					}
					if ( state.audit ) {
						return openAudit( state.audit.id );
					}
				} )
				.catch( function ( e ) {
					set( { error: errMessage( e ) } );
				} );
		}

		render();
		refresh();

		return {
			refresh: refresh,
			setDirty: function ( d ) {
				if ( d !== state.dirty ) {
					set( { dirty: d } );
				}
			},
			destroy: function () {
				stopPolling();
			},
		};
	}

	window.GeoInspectorPanel = { mount: mount };
} )();
