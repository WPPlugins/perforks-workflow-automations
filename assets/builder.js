/**
 * Perforks Workflow Automations — visual recipe builder.
 *
 * Written with the React components that ship with WordPress (wp.element / wp.components), no build step.
 * The builder edits the same JSON the server validates; it keeps the hidden #autoany-json field in sync.
 */
( function ( wp, data ) {
	'use strict';

	if ( ! wp || ! wp.element || ! wp.components || ! wp.i18n || ! data ) {
		return;
	}

	var el = wp.element;
	var h = el.createElement;
	var useState = el.useState;
	var useEffect = el.useEffect;
	var useRef = el.useRef;
	var Fragment = el.Fragment;
	var C = wp.components;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;

	var mount = document.getElementById( 'autoany-builder' );
	var jsonField = document.getElementById( 'autoany-json' );
	var form = document.getElementById( 'autoany-recipe-form' );
	if ( ! mount || ! jsonField || ! form ) {
		return;
	}

	// Enter in a one-line builder field must not submit (save) the recipe form. Text areas keep their new line,
	// buttons keep working and IME composition is left alone. A field with a suggestion list (the route) keeps Enter
	// for picking a suggestion, so the save that Enter would start from it is stopped in the submit handler instead.
	var enterInList = 0;
	mount.addEventListener( 'keydown', function ( e ) {
		var t = e.target;
		if ( e.key === 'Enter' && ! e.isComposing && e.keyCode !== 229 && t && t.tagName === 'INPUT' ) {
			if ( t.getAttribute( 'list' ) ) {
				enterInList = Date.now();
			} else {
				e.preventDefault();
			}
		}
	} );

	var lists = data.lists || {};
	var TRIG = index( data.triggers || [] );
	var ACT = index( data.actions || [] );
	var OPS = [
		{ value: 'eq', label: __( 'is', 'perforks-workflow-automations' ) },
		{ value: 'neq', label: __( 'is not', 'perforks-workflow-automations' ) },
		{ value: 'contains', label: __( 'contains', 'perforks-workflow-automations' ) },
		{ value: 'not_contains', label: __( 'does not contain', 'perforks-workflow-automations' ) },
		{ value: 'gt', label: __( 'is greater than', 'perforks-workflow-automations' ) },
		{ value: 'lt', label: __( 'is less than', 'perforks-workflow-automations' ) },
		{ value: 'empty', label: __( 'is empty', 'perforks-workflow-automations' ) },
		{ value: 'not_empty', label: __( 'is not empty', 'perforks-workflow-automations' ) },
	];

	/* ------------------------------------------------------------ helpers */

	function index( arr ) {
		var out = {};
		arr.forEach( function ( item ) {
			out[ item.id ] = item;
		} );
		return out;
	}

	function isObj( v ) {
		return v && typeof v === 'object' && ! Array.isArray( v );
	}

	function fieldsOf( def ) {
		return def && isObj( def.fields ) ? def.fields : {};
	}

	function defaults( fields ) {
		var args = {};
		Object.keys( fields ).forEach( function ( key ) {
			var f = fields[ key ];
			if ( f.default !== undefined && f.default !== null ) {
				args[ key ] = f.default;
			} else if ( f.type === 'list' ) {
				args[ key ] = [];
			} else if ( f.type === 'bool' ) {
				args[ key ] = false;
			} else {
				args[ key ] = '';
			}
		} );
		return args;
	}

	// Defaults plus the given args; "list" values that are not arrays (e.g. "1,3" typed in the JSON editor) become
	// arrays the way the server reads them, so the fields that list them never get a string.
	function mergeArgs( fields, args ) {
		var out = Object.assign( defaults( fields ), isObj( args ) ? args : {} );
		Object.keys( fields ).forEach( function ( key ) {
			var v = out[ key ];
			if ( fields[ key ].type === 'list' && ! Array.isArray( v ) ) {
				out[ key ] = typeof v === 'string' || typeof v === 'number' ? String( v ).split( /[\s,]+/ ).filter( Boolean ) : [];
			}
		} );
		return out;
	}

	function normalize( raw ) {
		raw = isObj( raw ) ? raw : {};
		var trig = isObj( raw.trigger ) ? raw.trigger : {};
		var cond = isObj( raw.conditions ) ? raw.conditions : {};
		var notify = isObj( raw.notify ) ? raw.notify : {};
		var tid = TRIG[ trig.id ] ? trig.id : 'core/manual';
		return {
			trigger: {
				id: tid,
				args: mergeArgs( fieldsOf( TRIG[ tid ] ), trig.args ),
			},
			conditions: {
				match: cond.match === 'any' ? 'any' : 'all',
				rules: Array.isArray( cond.rules ) ? cond.rules.filter( isObj ).map( function ( r ) {
					return { left: r.left || '', op: r.op || 'eq', right: r.right === undefined ? '' : String( r.right ) };
				} ) : [],
			},
			steps: Array.isArray( raw.steps ) ? raw.steps.filter( isObj ).map( function ( s ) {
				var def = ACT[ s.action ];
				return {
					action: s.action,
					args: mergeArgs( fieldsOf( def ), s.args ),
					continue_on_error: !! s.continue_on_error,
				};
			} ) : [],
			notify: {
				on: notify.on || 'inherit',
				emails: Array.isArray( notify.emails ) ? notify.emails.join( ', ' ) : ( notify.emails || '' ),
			},
		};
	}

	function grouped( defs ) {
		var groups = {};
		Object.keys( defs ).forEach( function ( id ) {
			var d = defs[ id ];
			( groups[ d.group ] = groups[ d.group ] || [] ).push( d );
		} );
		return groups;
	}

	function defOptions( defs, placeholder ) {
		var groups = grouped( defs );
		var children = [];
		if ( placeholder ) {
			children.push( h( 'option', { key: '_', value: '' }, placeholder ) );
		}
		Object.keys( groups ).forEach( function ( g ) {
			children.push( h( 'optgroup', { key: g, label: g }, groups[ g ].map( function ( d ) {
				var label = d.available ? d.label : /* translators: 1: trigger or action name, 2: plugin name. */ sprintf( __( '%1$s — needs %2$s', 'perforks-workflow-automations' ), d.label, d.requires_label );
				return h( 'option', { key: d.id, value: d.id, disabled: ! d.available }, label );
			} ) ) );
		} );
		return children;
	}

	// Append a token to existing text, with a space unless the text already ends with one.
	function joinToken( value, tok ) {
		var text = value === undefined || value === null ? '' : String( value );
		return text && ! /\s$/.test( text ) ? text + ' ' + tok : text + tok;
	}

	// A translated sentence with a link inside it: the <a>…</a> part of the text becomes the given link element.
	function withLink( text, link ) {
		if ( el.createInterpolateElement ) {
			try {
				return el.createInterpolateElement( text, { a: link } );
			} catch ( e ) {
				// A translation with broken tags: show the plain sentence below.
			}
		}
		return text.replace( /<\/?a>/g, '' );
	}

	function shown( field, args ) {
		if ( ! isObj( field.show_if ) ) {
			return true;
		}
		return Object.keys( field.show_if ).every( function ( key ) {
			return field.show_if[ key ].indexOf( args[ key ] ) !== -1;
		} );
	}

	// A REST route that still holds a pattern part from the suggestion list: "(?P<id>…)" or "{id}". {{tokens}} are fine.
	function routePlaceholder( route ) {
		return /[()]|\{[A-Za-z0-9_\-]*\}/.test( route.replace( /\{\{[^{}]*\}\}/g, '' ) );
	}

	// The {{trigger.…}} names a hook's arguments get at run time (AutoAny_Hooks::arg_names()): the documented name,
	// or argN when it is empty, already used, or one of the keys the run itself uses (args, hook, manual, by, _…).
	function hookTokenNames( params ) {
		var names = [];
		params.forEach( function ( p, i ) {
			var name = String( p || '' ).toLowerCase().replace( /[^a-z0-9_\-]/g, '' );
			if ( ! name || [ 'args', 'hook', 'manual', 'by' ].indexOf( name ) !== -1 || name.charAt( 0 ) === '_' || /^arg\d+$/.test( name ) || names.indexOf( name ) !== -1 ) {
				name = 'arg' + ( i + 1 );
			}
			names.push( name );
		} );
		return names;
	}

	function toLocalInput( v ) {
		return v ? String( v ).replace( ' ', 'T' ).slice( 0, 16 ) : '';
	}

	function fromLocalInput( v ) {
		return v ? String( v ).replace( 'T', ' ' ) : '';
	}

	function describeTrigger( state ) {
		var def = TRIG[ state.trigger.id ];
		if ( ! def ) {
			return '';
		}
		var a = state.trigger.args;
		if ( def.kind !== 'schedule' ) {
			return def.label;
		}
		switch ( a.mode ) {
			case 'once':
				return /* translators: %s: date and time. */ sprintf( __( 'Once on %s', 'perforks-workflow-automations' ), a.start || '…' );
			case 'weekly':
				var names = ( a.days || [] ).map( function ( d ) {
					var w = ( lists.weekdays || [] )[ parseInt( d, 10 ) ];
					return w ? w.label : d;
				} );
				return /* translators: 1: weekdays, 2: time. */ sprintf( __( 'Every %1$s at %2$s', 'perforks-workflow-automations' ), names.join( ', ' ) || '…', a.time || '03:00' );
			case 'monthly':
				return /* translators: 1: day of month, 2: time. */ sprintf( __( 'Monthly on day %1$d at %2$s', 'perforks-workflow-automations' ), parseInt( a.day_of_month, 10 ) || 1, a.time || '03:00' );
			default:
				var every = describeInterval( a );
				if ( a.start ) {
					return /* translators: 1: interval such as "Every 3 days", 2: date and time of the first run. */ sprintf( __( '%1$s, from %2$s', 'perforks-workflow-automations' ), every, a.start );
				}
				return every;
		}
	}

	// "Every 3 days": one plural string per unit (the same strings as AutoAny_Schedule::describe()).
	function describeInterval( a ) {
		var n = Math.max( 1, parseInt( a.every, 10 ) || 1 );
		switch ( a.unit ) {
			case 'minutes':
				n = Math.max( 5, n ); // The server runs minute schedules at most every 5 minutes.
				/* translators: %d: number of minutes. */
				return sprintf( _n( 'Every %d minute', 'Every %d minutes', n, 'perforks-workflow-automations' ), n );
			case 'hours':
				/* translators: %d: number of hours. */
				return sprintf( _n( 'Every %d hour', 'Every %d hours', n, 'perforks-workflow-automations' ), n );
			case 'weeks':
				/* translators: %d: number of weeks. */
				return sprintf( _n( 'Every %d week', 'Every %d weeks', n, 'perforks-workflow-automations' ), n );
			default:
				/* translators: %d: number of days. */
				return sprintf( _n( 'Every %d day', 'Every %d days', n, 'perforks-workflow-automations' ), n );
		}
	}

	// Why a recipe typed in the JSON editor cannot be applied (the server's own messages), or ''.
	function jsonProblem( parsed ) {
		var has = function ( map, id ) {
			return typeof id === 'string' && Object.prototype.hasOwnProperty.call( map, id );
		};
		var problem = '';
		if ( ! isObj( parsed ) ) {
			return __( 'The recipe must be a JSON object.', 'perforks-workflow-automations' );
		}
		if ( isObj( parsed.trigger ) && parsed.trigger.id !== undefined && ! has( TRIG, parsed.trigger.id ) ) {
			/* translators: %s: trigger id. */
			return sprintf( __( 'Unknown trigger "%s".', 'perforks-workflow-automations' ), String( parsed.trigger.id ) );
		}
		if ( Array.isArray( parsed.steps ) ) {
			parsed.steps.some( function ( s, i ) {
				if ( ! isObj( s ) || ! has( ACT, s.action ) ) {
					/* translators: 1: step number, 2: action id. */
					problem = sprintf( __( 'Step %1$d: unknown action "%2$s".', 'perforks-workflow-automations' ), i + 1, isObj( s ) && s.action !== undefined ? String( s.action ) : '' );
					return true;
				}
				return false;
			} );
		}
		return problem;
	}

	function missingRequired( state ) {
		var problems = [];
		var item = function ( where, what ) {
			/* translators: 1: part of the recipe (When, Step 2…), 2: field name. */
			return sprintf( __( '%1$s: %2$s', 'perforks-workflow-automations' ), where, what );
		};
		var check = function ( def, args, where ) {
			var fields = fieldsOf( def );
			Object.keys( fields ).forEach( function ( key ) {
				var f = fields[ key ];
				var v = args[ key ];
				if ( ! shown( f, args ) ) {
					return;
				}
				if ( f.required && ( v === '' || v === undefined || v === null || ( Array.isArray( v ) && ! v.length ) ) ) {
					problems.push( item( where, f.label ) );
				} else if ( f.suggest === 'rest_routes' && typeof v === 'string' && routePlaceholder( v ) ) {
					problems.push( /* translators: 1: part of the recipe (Step 2…), 2: field name. */ sprintf( __( '%1$s: %2$s — replace the {…} part with a real value or a token.', 'perforks-workflow-automations' ), where, f.label ) );
				}
			} );
		};
		check( TRIG[ state.trigger.id ], state.trigger.args, __( 'When', 'perforks-workflow-automations' ) );
		if ( state.trigger.id === 'core/schedule' && state.trigger.args.mode === 'once' && ! state.trigger.args.start ) {
			problems.push( item( __( 'When', 'perforks-workflow-automations' ), __( 'Start / first run (site time zone)', 'perforks-workflow-automations' ) ) );
		}
		if ( state.trigger.id === 'core/schedule' && state.trigger.args.mode === 'weekly' && ! ( state.trigger.args.days || [] ).length ) {
			problems.push( item( __( 'When', 'perforks-workflow-automations' ), __( 'Weekdays', 'perforks-workflow-automations' ) ) );
		}
		if ( ! state.steps.length ) {
			problems.push( __( 'Add at least one step.', 'perforks-workflow-automations' ) );
		}
		state.steps.forEach( function ( s, i ) {
			check( ACT[ s.action ], s.args, /* translators: %d: step number. */ sprintf( __( 'Step %d', 'perforks-workflow-automations' ), i + 1 ) );
		} );
		return problems;
	}

	/* ------------------------------------------------------------ small components */

	function TokenButton( props ) {
		if ( ! props.tokens || ! props.tokens.length ) {
			return null;
		}
		return h( C.Dropdown, {
			className: 'autoany-token-dd',
			popoverProps: { placement: 'bottom-end' },
			renderToggle: function ( t ) {
				return h( C.Button, {
					variant: 'secondary',
					size: 'small',
					className: 'autoany-token-btn',
					onClick: t.onToggle,
					'aria-expanded': t.isOpen,
					label: __( 'Insert data', 'perforks-workflow-automations' ),
					showTooltip: true,
				}, '{ }' );
			},
			renderContent: function ( t ) {
				return h( 'div', { className: 'autoany-token-menu' },
					h( 'p', { className: 'autoany-token-head' }, __( 'Insert data from the trigger or earlier steps', 'perforks-workflow-automations' ) ),
					props.tokens.map( function ( tok ) {
						return h( C.Button, {
							key: tok,
							className: 'autoany-token-item',
							onClick: function () {
								props.onInsert( '{{' + tok + '}}' );
								t.onClose();
							},
						}, '{{' + tok + '}}' );
					} )
				);
			},
		} );
	}

	function WithTokens( props ) {
		return h( 'div', { className: 'autoany-with-tokens' }, props.children, h( TokenButton, { tokens: props.tokens, onInsert: props.onInsert } ) );
	}

	function CheckList( props ) {
		var value = ( props.value || [] ).map( String );
		var options = props.options || [];
		if ( ! options.length ) {
			return h( 'p', { className: 'description' }, props.empty || __( 'Nothing to choose from on this site.', 'perforks-workflow-automations' ) );
		}
		return h( 'fieldset', { className: 'autoany-checklist' },
			h( 'legend', null, props.label ),
			h( 'div', { className: 'autoany-checklist-items' }, options.map( function ( o ) {
				var checked = value.indexOf( String( o.value ) ) !== -1;
				return h( C.CheckboxControl, {
					key: o.value,
					label: o.label,
					checked: checked,
					onChange: function ( on ) {
						var next = value.filter( function ( v ) {
							return v !== String( o.value );
						} );
						if ( on ) {
							next.push( String( o.value ) );
						}
						props.onChange( next );
					},
					__nextHasNoMarginBottom: true,
				} );
			} ) )
		);
	}

	function PickOne( props ) {
		var options = ( props.options || [] ).slice();
		var value = props.value === undefined || props.value === null ? '' : String( props.value );
		var known = options.some( function ( o ) {
			return String( o.value ) === value;
		} );
		var children = [ h( 'option', { key: '_', value: '' }, props.placeholder || __( '— Choose —', 'perforks-workflow-automations' ) ) ];
		if ( value && ! known ) {
			children.push( h( 'option', { key: '_cur', value: value }, /* translators: %s: the saved value. */ sprintf( __( '%s (not found on this site)', 'perforks-workflow-automations' ), value ) ) );
		}
		options.forEach( function ( o ) {
			children.push( h( 'option', { key: o.value, value: o.value }, o.label ) );
		} );
		return h( C.SelectControl, { label: props.label, help: props.help, value: value, onChange: props.onChange, __nextHasNoMarginBottom: true }, children );
	}

	function isJson( t ) {
		try {
			JSON.parse( t );
			return true;
		} catch ( e ) {
			return false;
		}
	}

	function JsonField( props ) {
		var v = props.value;
		var initial = '';
		if ( v !== undefined && v !== null && v !== '' ) {
			// A stored string that reads as JSON ("123", "true") is shown with its quotes, so it stays a string.
			initial = typeof v === 'string' && ! isJson( v ) ? v : JSON.stringify( v, null, 2 );
		}
		var st = useState( initial );
		var text = st[ 0 ];
		var setText = st[ 1 ];
		var errState = useState( false );
		var apply = function ( t ) {
			setText( t );
			if ( t.trim() === '' ) {
				errState[ 1 ]( false );
				props.onChange( '' );
				return;
			}
			try {
				props.onChange( JSON.parse( t ) );
				errState[ 1 ]( false );
			} catch ( e ) {
				errState[ 1 ]( true );
				props.onChange( t );
			}
		};
		return h( 'div', { className: 'autoany-json' },
			h( WithTokens, {
				tokens: props.tokens,
				onInsert: function ( tok ) {
					apply( joinToken( text, tok ) );
				},
			},
			h( C.TextareaControl, {
				label: props.label,
				help: errState[ 0 ] ? __( 'Not valid JSON — it will be saved as plain text.', 'perforks-workflow-automations' ) : props.help,
				value: text,
				rows: 4,
				className: 'autoany-code',
				onChange: apply,
				__nextHasNoMarginBottom: true,
			} ) )
		);
	}

	function AbilityInput( props ) {
		var ability = ( lists.abilities || [] ).filter( function ( a ) {
			return a.value === props.ability;
		} )[ 0 ];
		if ( ! ability ) {
			return h( JsonField, props );
		}
		var schema = ability.schema;
		var simple = isObj( schema ) && schema.type === 'object' && isObj( schema.properties ) && ! schema.oneOf && Object.keys( schema.properties ).every( function ( k ) {
			var p = schema.properties[ k ];
			return p.enum || [ 'string', 'integer', 'number', 'boolean' ].indexOf( p.type ) !== -1;
		} );
		var intro = h( 'p', { className: 'description autoany-ability-desc' }, ability.description );
		// No input schema at all (core's own test): nothing to fill in. A stale saved input stays visible so it can be removed.
		var stale = props.value !== undefined && props.value !== null && props.value !== '' && ! ( isObj( props.value ) && ! Object.keys( props.value ).length );
		if ( ( ! isObj( schema ) || ! Object.keys( schema ).length ) && ! stale ) {
			return h( Fragment, null, intro, h( 'p', { className: 'description' }, __( 'This ability needs no input.', 'perforks-workflow-automations' ) ) );
		}
		if ( ! simple ) {
			return h( Fragment, null, intro, h( JsonField, Object.assign( {}, props, { help: __( 'This ability takes a complex input; write it as JSON.', 'perforks-workflow-automations' ) } ) ) );
		}
		var value = isObj( props.value ) ? props.value : {};
		var required = schema.required || [];
		var set = function ( key, v ) {
			var next = Object.assign( {}, value );
			if ( v === '' || v === undefined ) {
				delete next[ key ];
			} else {
				next[ key ] = v;
			}
			props.onChange( next );
		};
		return h( 'div', { className: 'autoany-ability-input' }, intro, Object.keys( schema.properties ).map( function ( key ) {
			var p = schema.properties[ key ];
			var label = key + ( required.indexOf( key ) !== -1 ? ' *' : '' );
			var v = value[ key ];
			if ( p.enum ) {
				return h( PickOne, { key: key, label: label, help: p.description, value: v, options: p.enum.map( function ( e ) {
					return { value: e, label: String( e ) };
				} ), onChange: function ( x ) {
					set( key, x );
				} } );
			}
			if ( p.type === 'boolean' ) {
				return h( C.SelectControl, { key: key, label: label, help: p.description, value: v === true ? 'true' : ( v === false ? 'false' : '' ), options: [
					{ value: '', label: __( '— Not set —', 'perforks-workflow-automations' ) },
					{ value: 'true', label: __( 'Yes', 'perforks-workflow-automations' ) },
					{ value: 'false', label: __( 'No', 'perforks-workflow-automations' ) },
				], onChange: function ( x ) {
					set( key, x === '' ? '' : x === 'true' );
				}, __nextHasNoMarginBottom: true } );
			}
			var numeric = p.type === 'integer' || p.type === 'number';
			return h( WithTokens, { key: key, tokens: props.tokens, onInsert: function ( tok ) {
				set( key, joinToken( v, tok ) );
			} }, h( C.TextControl, { label: label, help: p.description, value: v === undefined ? '' : String( v ), onChange: function ( x ) {
				set( key, numeric && x !== '' && ! isNaN( Number( x ) ) ? Number( x ) : x );
			}, __nextHasNoMarginBottom: true } ) );
		} ) );
	}

	/* ------------------------------------------------------------ test run (nothing executes) */

	function TestPanel( props ) {
		var resSt = useState( null );
		var busySt = useState( false );
		var errSt = useState( '' );
		var testedSt = useState( '' );
		var res = resSt[ 0 ];
		// The result describes the recipe as it was when tested; say so when it has been edited since.
		var stale = res && testedSt[ 0 ] !== JSON.stringify( props.state );

		var run = function () {
			busySt[ 1 ]( true );
			errSt[ 1 ]( '' );
			var sent = JSON.stringify( props.state );
			var body = new window.FormData();
			body.append( 'action', 'autoany_test' );
			body.append( '_ajax_nonce', data.test.nonce );
			body.append( 'recipe', props.recipeId );
			body.append( 'json', sent );
			window.fetch( data.test.url, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( j ) {
					busySt[ 1 ]( false );
					if ( ! j || ! j.success ) {
						errSt[ 1 ]( ( j && j.data && j.data.message ) || __( 'The test could not run.', 'perforks-workflow-automations' ) );
						resSt[ 1 ]( null );
						return;
					}
					testedSt[ 1 ]( sent );
					resSt[ 1 ]( j.data );
				} )
				.catch( function () {
					busySt[ 1 ]( false );
					errSt[ 1 ]( __( 'The test could not run.', 'perforks-workflow-automations' ) );
					resSt[ 1 ]( null );
				} );
		};

		return h( 'div', { className: 'autoany-test' },
			h( 'div', { className: 'autoany-test-bar' },
				h( C.Button, { variant: 'secondary', isBusy: busySt[ 0 ], disabled: busySt[ 0 ], onClick: run }, __( 'Test: show what would happen', 'perforks-workflow-automations' ) ),
				h( 'span', { className: 'description' }, __( 'Nothing is run or sent; you see the data, the conditions and every step with its values filled in.', 'perforks-workflow-automations' ) ),
				res ? h( C.Button, { variant: 'link', onClick: function () {
					resSt[ 1 ]( null );
				} }, __( 'Close', 'perforks-workflow-automations' ) ) : null
			),
			errSt[ 0 ] ? h( C.Notice, { status: 'error', isDismissible: false }, errSt[ 0 ] ) : null,
			res ? h( 'div', { className: 'autoany-test-result' },
				stale ? h( C.Notice, { status: 'warning', isDismissible: false }, __( 'The recipe changed since this test — run it again.', 'perforks-workflow-automations' ) ) : null,
				h( 'p', { className: 'autoany-test-source' }, res.source ),
				Object.keys( res.trigger || {} ).length ? h( 'details', null,
					h( 'summary', null, __( 'Trigger data', 'perforks-workflow-automations' ) ),
					h( 'pre', { className: 'autoany-pre' }, JSON.stringify( res.trigger, null, 2 ) )
				) : null,
				res.rules.length ? h( 'div', { className: 'autoany-test-block' },
					h( 'strong', null, res.match === 'any' ? __( 'Conditions (any must match)', 'perforks-workflow-automations' ) : __( 'Conditions (all must match)', 'perforks-workflow-automations' ) ),
					h( 'ul', null, res.rules.map( function ( r, i ) {
						return h( 'li', { key: i, className: r.pass ? 'is-pass' : 'is-fail' }, ( r.pass ? '✓ ' : '✗ ' ), h( 'code', null, r.text ) );
					} ) )
				) : null,
				h( C.Notice, { status: res.would ? 'success' : 'warning', isDismissible: false },
					res.would ? __( 'With this data the recipe would run these steps:', 'perforks-workflow-automations' ) : __( 'With this data the conditions do not match, so nothing would run. The steps would be:', 'perforks-workflow-automations' )
				),
				res.steps.length ? h( 'ol', { className: 'autoany-test-steps' }, res.steps.map( function ( st, i ) {
					return h( 'li', { key: i, className: st.problems.length ? 'has-problems' : '' },
						h( 'strong', null, st.label ),
						st.dangerous ? h( 'span', { className: 'autoany-danger-note' }, ' — ' + __( 'changes the site', 'perforks-workflow-automations' ) ) : null,
						st.problems.length ? h( 'ul', { className: 'autoany-test-problems' }, st.problems.map( function ( p, j ) {
							return h( 'li', { key: j }, p );
						} ) ) : null,
						st.args.length ? h( 'table', { className: 'autoany-test-args' }, h( 'tbody', null, st.args.map( function ( a, j ) {
							return h( 'tr', { key: j }, h( 'th', null, a.label ), h( 'td', null, a.value === '' ? h( 'em', null, __( '(empty)', 'perforks-workflow-automations' ) ) : a.value ) );
						} ) ) ) : null
					);
				} ) ) : h( 'p', null, __( '(no steps yet)', 'perforks-workflow-automations' ) )
			) : null
		);
	}

	/* ------------------------------------------------------------ hook picker (searches the code of every plugin) */

	function hooksApi( params ) {
		var body = new window.FormData();
		body.append( 'action', 'autoany_hooks' );
		body.append( '_ajax_nonce', data.hooksApi.nonce );
		Object.keys( params ).forEach( function ( k ) {
			body.append( k, params[ k ] );
		} );
		return window.fetch( data.hooksApi.url, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} );
	}

	// Hooks recorded on this site (Discover) whose name or plugin contains every word of the query.
	function recordedMatches( q ) {
		var words = q.toLowerCase().split( /\s+/ ).filter( Boolean );
		return ( lists.hooks || [] ).filter( function ( o ) {
			var hay = ( o.value + ' ' + o.label ).toLowerCase();
			return words.every( function ( w ) {
				return hay.indexOf( w ) !== -1;
			} );
		} ).map( function ( o ) {
			return { name: o.value, type: 'action', owner: o.label, source: 'recorded', summary: '' };
		} );
	}

	function HookPicker( props ) {
		var onlyActions = props.actionId === 'core/fire_hook';
		var resSt = useState( null );
		var openSt = useState( false );
		// Details of the chosen hook, tied to the name they were asked for: { name, hook, error }.
		var infoSt = useState( null );
		var timer = useRef( null );
		var seq = useRef( 0 ); // Only the answer to the latest search may show.
		var value = props.value || '';

		// Details of the chosen hook.
		useEffect( function () {
			if ( ! value ) {
				infoSt[ 1 ]( null );
				return;
			}
			var live = true;
			var t = window.setTimeout( function () {
				hooksApi( { exact: value } ).then( function ( j ) {
					if ( live ) {
						infoSt[ 1 ]( j && j.success ? { name: value, hook: j.data.hook, error: false } : { name: value, hook: null, error: true } );
					}
				} ).catch( function () {
					if ( live ) {
						infoSt[ 1 ]( { name: value, hook: null, error: true } );
					}
				} );
			}, 250 );
			return function () {
				live = false;
				window.clearTimeout( t );
			};
		}, [ value ] );

		// Nothing may arrive after the picker is gone (trigger or step type changed).
		useEffect( function () {
			return function () {
				seq.current++;
				window.clearTimeout( timer.current );
			};
		}, [] );

		var cancel = function () {
			seq.current++;
			window.clearTimeout( timer.current );
		};

		var search = function ( q, now ) {
			var id = ++seq.current;
			window.clearTimeout( timer.current );
			if ( q.length < 2 ) {
				resSt[ 1 ]( null );
				return;
			}
			timer.current = window.setTimeout( function () {
				var show = function ( r ) {
					if ( id === seq.current ) {
						resSt[ 1 ]( r );
						openSt[ 1 ]( true );
					}
				};
				hooksApi( { q: q, type: onlyActions ? 'action' : '' } ).then( function ( j ) {
					if ( ! j || ! j.success ) {
						show( { error: true, items: [], total: 0 } );
						return;
					}
					var found = j.data.items.map( function ( it ) {
						return it.name;
					} );
					var recorded = recordedMatches( q ).filter( function ( it ) {
						return found.indexOf( it.name ) === -1;
					} );
					show( { items: recorded.concat( j.data.items ), total: j.data.total + recorded.length } );
				} ).catch( function () {
					show( { error: true, items: [], total: 0 } );
				} );
			}, now ? 0 : 300 );
		};

		var pick = function ( it ) {
			cancel();
			props.onChange( it.name, it );
			openSt[ 1 ]( false );
		};

		var st = infoSt[ 0 ] && infoSt[ 0 ].name === value ? infoSt[ 0 ] : null; // null while loading.
		var info = st ? st.hook : null;
		var recordedBy = ( lists.hooks || [] ).filter( function ( o ) {
			return o.value === value;
		} )[ 0 ];
		var res = resSt[ 0 ];
		var typeLabel = function ( t ) {
			return t === 'filter' ? __( 'filter', 'perforks-workflow-automations' ) : __( 'action', 'perforks-workflow-automations' );
		};
		var searchError = __( 'Could not search the hooks. Reload the page and try again.', 'perforks-workflow-automations' );

		// Only the arguments the recipe captures become tokens (same rule as the run time: missing = 3, 1 to 10).
		var captured = ! props.acceptedLabel ? 10 : props.acceptedArgs === undefined || props.acceptedArgs === null || props.acceptedArgs === '' ? 3 : Math.max( 1, Math.min( 10, parseInt( props.acceptedArgs, 10 ) || 1 ) );
		var params = info && ! onlyActions ? info.params : [];
		var names = hookTokenNames( params.map( function ( p ) {
			return p[ 1 ];
		} ) );

		var notFound = null;
		if ( value.length > 2 && ! openSt[ 0 ] && st ) {
			if ( st.error ) {
				notFound = h( 'p', { className: 'description' }, searchError );
			} else if ( recordedBy ) {
				notFound = h( 'p', { className: 'description' }, /* translators: %s: plugin name. */ sprintf( __( 'Recorded on this site, fired by %s.', 'perforks-workflow-automations' ), recordedBy.label ) );
			} else {
				notFound = h( 'p', { className: 'description' }, __( 'Not found in the code that was read (it may still exist if a plugin builds the name at run time).', 'perforks-workflow-automations' ) );
			}
		}

		return h( 'div', {
			className: 'autoany-hookpicker',
			onKeyDown: function ( e ) {
				if ( e.key === 'Escape' && openSt[ 0 ] ) {
					e.preventDefault();
					e.stopPropagation();
					cancel();
					openSt[ 1 ]( false );
					var input = e.currentTarget.querySelector( 'input' );
					if ( input ) {
						input.focus();
					}
				}
			},
		},
			h( C.TextControl, {
				label: props.label,
				value: value,
				autoComplete: 'off',
				placeholder: __( 'Search, e.g. order paid, form, backup…', 'perforks-workflow-automations' ),
				help: withLink(
					/* translators: <a> and </a> wrap the link to the Discover screen; keep both tags. */
					__( 'Search every hook in the code of WordPress, your plugins and theme, or type a hook name. Full list in <a>Discover</a>.', 'perforks-workflow-automations' ),
					h( 'a', { href: data.discover + '#autoany-code-hooks', target: '_blank', rel: 'noreferrer' } )
				),
				onChange: function ( v ) {
					props.onChange( v );
					search( v );
				},
				onKeyDown: function ( e ) {
					if ( e.key !== 'Enter' || e.nativeEvent.isComposing || e.keyCode === 229 ) {
						return;
					}
					e.preventDefault(); // Enter searches here; it never saves the recipe.
					if ( openSt[ 0 ] && res && res.items.length ) {
						pick( res.items[ 0 ] );
					} else {
						search( value, true );
					}
				},
				onFocus: function () {
					if ( res ) {
						openSt[ 1 ]( true );
					}
				},
				__nextHasNoMarginBottom: true,
			} ),
			openSt[ 0 ] && res ? h( 'div', { className: 'autoany-hookpicker-results' },
				res.error ? h( 'p', { className: 'description' }, searchError ) : ( res.items.length ? res.items.map( function ( it ) {
					return h( 'button', {
						key: it.source + it.name,
						type: 'button',
						className: 'autoany-hookpicker-item',
						onClick: function () {
							pick( it );
						},
					},
					h( 'code', null, it.name ),
					h( 'span', { className: 'autoany-badge autoany-badge-' + it.type }, typeLabel( it.type ) ),
					h( 'span', { className: 'autoany-hookpicker-owner' }, it.owner ),
					it.summary ? h( 'span', { className: 'autoany-hookpicker-sum' }, it.summary ) : null );
				} ) : h( 'p', { className: 'description' }, __( 'No hook matches. Try other words.', 'perforks-workflow-automations' ) ) ),
				res.total > res.items.length ? h( 'p', { className: 'description' }, sprintf( /* translators: 1: shown, 2: total. */ __( 'Showing %1$d of %2$d — add words to narrow it down.', 'perforks-workflow-automations' ), res.items.length, res.total ) ) : null,
				h( C.Button, { variant: 'link', onClick: function () {
					cancel();
					openSt[ 1 ]( false );
				} }, __( 'Close', 'perforks-workflow-automations' ) )
			) : null,
			info ? h( 'div', { className: 'autoany-hookinfo' },
				h( 'p', null,
					h( 'span', { className: 'autoany-badge autoany-badge-' + info.type }, typeLabel( info.type ) ), ' ',
					h( 'strong', null, info.owner ),
					info.file ? h( 'small', { className: 'description' }, ' · ' + info.file ) : null
				),
				info.summary ? h( 'p', null, info.summary ) : null,
				params.length ? h( 'div', null,
					h( 'p', { className: 'description' }, __( 'Data it passes (use these in the steps):', 'perforks-workflow-automations' ) ),
					h( 'ul', { className: 'autoany-params' }, params.slice( 0, captured ).map( function ( p, i ) {
						return h( 'li', { key: i }, h( 'code', null, '{{trigger.' + names[ i ] + '}}' ), ' ', [ p[ 0 ], p[ 2 ] ].filter( Boolean ).join( ' — ' ) );
					} ) ),
					params.length > captured ? h( 'p', { className: 'description' }, sprintf(
						/* translators: 1: number of values the hook passes, 2: name of the field "Number of arguments to capture". */
						_n( 'This hook passes %1$d value; raise "%2$s" to use the rest.', 'This hook passes %1$d values; raise "%2$s" to use the rest.', params.length, 'perforks-workflow-automations' ),
						params.length,
						props.acceptedLabel || ''
					) ) : null
				) : null,
				! onlyActions && info.type === 'filter' ? h( C.Notice, { status: 'info', isDismissible: false }, __( 'This is a filter: it runs while a page is being prepared, often many times. The recipe runs at most once per page load, and the value is never changed.', 'perforks-workflow-automations' ) ) : null,
				onlyActions && info.type === 'filter' ? h( C.Notice, { status: 'warning', isDismissible: false }, __( 'This is a filter, not an action: it only changes a value while a page loads, so running it as a step does nothing. Pick an action.', 'perforks-workflow-automations' ) ) : null,
				info.dynamic ? h( C.Notice, { status: 'warning', isDismissible: false }, __( 'The {…} part of this name changes at run time; replace it with a real value.', 'perforks-workflow-automations' ) ) : null
			) : notFound
		);
	}

	// A free list typed as text: the text keeps what is being typed ("a, "), the recipe gets the parsed list.
	// Fields re-key this component when the action changes, so the local text never belongs to another field.
	function ListField( props ) {
		var st = useState( Array.isArray( props.value ) ? props.value.join( ', ' ) : '' );
		var parse = function ( t ) {
			return t.split( ',' ).map( function ( s ) {
				return s.trim();
			} ).filter( Boolean );
		};
		var set = function ( t ) {
			st[ 1 ]( t );
			props.onChange( parse( t ) );
		};
		return h( WithTokens, { tokens: props.tokens, onInsert: function ( tok ) {
			var base = st[ 0 ].replace( /[\s,]+$/, '' );
			set( base ? base + ', ' + tok : tok );
		} }, h( C.TextControl, {
			label: props.label,
			help: props.help || __( 'Separate with commas.', 'perforks-workflow-automations' ),
			value: st[ 0 ],
			onChange: set,
			__nextHasNoMarginBottom: true,
		} ) );
	}

	/* ------------------------------------------------------------ one field */

	function Field( props ) {
		var f = props.field;
		var value = props.value;
		var onChange = props.onChange;
		var label = f.label + ( f.required ? ' *' : '' );
		var insert = function ( tok ) {
			onChange( joinToken( value, tok ) );
		};
		// Fields that choose what a step acts on are fixed values: no data from the trigger.
		if ( f.tokens === false ) {
			props = Object.assign( {}, props, { tokens: [] } );
		}

		switch ( f.suggest ) {
			case 'rest_routes':
				return h( WithTokens, { tokens: props.tokens, onInsert: insert }, h( C.TextControl, {
					label: label,
					value: value || '',
					list: 'autoany-dl-rest',
					help: __( 'Pick a route or type one; replace parts in {braces}, such as {id}, with a real value or a token.', 'perforks-workflow-automations' ),
					onChange: onChange,
					__nextHasNoMarginBottom: true,
				} ) );
			case 'plugins_or_themes':
				return h( CheckList, { label: label, value: value, options: props.actionId === 'updates/themes' ? lists.themes : lists.plugins, onChange: onChange } );
			case 'cron_events':
				return h( PickOne, { label: label, value: value, options: lists.cron_events, onChange: onChange, help: __( 'Scheduled tasks registered by WordPress and every installed plugin.', 'perforks-workflow-automations' ) } );
			case 'plugins':
				return h( PickOne, { label: label, value: value, options: lists.plugins, onChange: onChange } );
			case 'cf7_forms':
				return h( PickOne, { label: label, value: value ? String( value ) : '', options: lists.cf7_forms, placeholder: __( 'Any form', 'perforks-workflow-automations' ), onChange: function ( v ) {
					onChange( v ? parseInt( v, 10 ) : 0 );
				} } );
			case 'abilities':
				return h( PickOne, { label: label, value: value, options: ( lists.abilities || [] ).map( function ( a ) {
					return { value: a.value, label: a.label + ' (' + a.value + ')' };
				} ), onChange: onChange } );
			case 'ability_input':
				return h( AbilityInput, { label: label, ability: props.args.ability, value: value, onChange: onChange, tokens: props.tokens } );
			case 'hooks':
				return h( HookPicker, {
					label: label,
					value: value,
					actionId: props.actionId,
					acceptedArgs: props.args ? props.args.accepted_args : undefined,
					acceptedLabel: props.fields && props.fields.accepted_args ? props.fields.accepted_args.label : '',
					onChange: onChange,
				} );
		}

		// Any other list from the server: tick several for "list" fields, pick one otherwise.
		if ( f.suggest && Array.isArray( lists[ f.suggest ] ) ) {
			if ( f.type === 'list' ) {
				return h( CheckList, { label: label, value: value, options: lists[ f.suggest ], onChange: onChange } );
			}
			if ( f.type === 'int' ) {
				return h( PickOne, { label: label, value: value ? String( value ) : '', options: lists[ f.suggest ], placeholder: __( 'Any', 'perforks-workflow-automations' ), onChange: function ( v ) {
					onChange( v ? parseInt( v, 10 ) : 0 );
				} } );
			}
			return h( PickOne, { label: label, value: value, options: lists[ f.suggest ], onChange: onChange } );
		}

		switch ( f.type ) {
			case 'select':
				return h( C.SelectControl, { label: label, help: f.help, value: value, options: Object.keys( f.options || {} ).map( function ( k ) {
					return { value: k, label: f.options[ k ] };
				} ), onChange: onChange, __nextHasNoMarginBottom: true } );
			case 'bool':
				return h( C.ToggleControl, { label: f.label, help: f.help, checked: !! value, onChange: onChange, __nextHasNoMarginBottom: true } );
			case 'int':
				// No numeric keypad: the value may be a token ({{trigger.post.id}}) or -1. A token replaces the value.
				return h( WithTokens, { tokens: props.tokens, onInsert: function ( tok ) {
					onChange( tok );
				} }, h( C.TextControl, {
					label: label, help: f.help, value: value === undefined || value === null ? '' : String( value ),
					onChange: function ( v ) {
						onChange( v !== '' && ! isNaN( Number( v ) ) ? Number( v ) : v );
					},
					__nextHasNoMarginBottom: true,
				} ) );
			case 'datetime':
				return h( C.TextControl, { type: 'datetime-local', label: label, help: f.help || /* translators: %s: time zone name. */ sprintf( __( 'Time zone: %s', 'perforks-workflow-automations' ), data.timezone ), value: toLocalInput( value ), onChange: function ( v ) {
					onChange( fromLocalInput( v ) );
				}, __nextHasNoMarginBottom: true } );
			case 'time':
				return h( C.TextControl, { type: 'time', label: label, help: f.help, value: value || '', onChange: onChange, __nextHasNoMarginBottom: true } );
			case 'html':
			case 'textarea':
				return h( WithTokens, { tokens: props.tokens, onInsert: insert }, h( C.TextareaControl, { label: label, help: f.help, value: value || '', rows: 5, onChange: onChange, __nextHasNoMarginBottom: true } ) );
			case 'json':
				return h( JsonField, { label: label, help: f.help, value: value, onChange: onChange, tokens: props.tokens } );
			case 'list':
				return h( ListField, { label: label, help: f.help, value: value, onChange: onChange, tokens: props.tokens } );
			default:
				return h( WithTokens, { tokens: props.tokens, onInsert: insert }, h( C.TextControl, {
					label: label, help: f.help, value: value === undefined || value === null ? '' : String( value ),
					type: f.type === 'url' ? 'text' : 'text', onChange: onChange, __nextHasNoMarginBottom: true,
				} ) );
		}
	}

	function Fields( props ) {
		var fields = fieldsOf( props.def );
		var keys = Object.keys( fields ).filter( function ( k ) {
			return shown( fields[ k ], props.args );
		} );
		if ( ! keys.length ) {
			return null;
		}
		return h( 'div', { className: 'autoany-fields' }, keys.map( function ( key ) {
			// The key includes the definition (and chosen ability) so local field state resets when the action changes.
			var fkey = props.def.id + ':' + key + ( fields[ key ].suggest === 'ability_input' ? ':' + props.args.ability : '' );
			return h( 'div', { key: fkey, className: 'autoany-field autoany-field-' + ( fields[ key ].type || 'text' ) + ( fields[ key ].suggest ? ' autoany-suggest-' + fields[ key ].suggest : '' ) },
				h( Field, {
					field: fields[ key ],
					value: props.args[ key ],
					args: props.args,
					fields: fields,
					actionId: props.def.id,
					tokens: props.tokens,
					onChange: function ( v, meta ) {
						var next = Object.assign( {}, props.args );
						next[ key ] = v;
						// A hook picked from the list: capture as many arguments as it passes.
						if ( meta && typeof meta.args === 'number' && 'accepted_args' in fields ) {
							next.accepted_args = Math.max( 1, Math.min( 10, meta.args || 1 ) );
						}
						if ( fields[ key ].suggest === 'abilities' && v !== props.args[ key ] && 'input' in next ) {
							next.input = ''; // A different ability takes a different input.
						}
						props.onChange( next );
					},
				} )
			);
		} ) );
	}

	/* ------------------------------------------------------------ sections */

	function Section( props ) {
		return h( 'section', { className: 'autoany-section autoany-section-' + props.kind },
			h( 'div', { className: 'autoany-section-label' }, h( 'span', { className: 'autoany-section-badge' }, props.badge ), h( 'h2', null, props.title ) ),
			h( 'div', { className: 'autoany-section-body' }, props.children )
		);
	}

	function Builder() {
		var initial = null;
		try {
			initial = normalize( JSON.parse( jsonField.value || '{}' ) );
		} catch ( e ) {
			initial = normalize( {} );
		}
		var st = useState( initial );
		var state = st[ 0 ];
		var setState = st[ 1 ];
		var errSt = useState( [] );
		var advSt = useState( false );
		var advText = useState( '' );
		var advErr = useState( '' );
		var revSt = useState( 0 );
		// The JSON text was edited and not applied yet (read by the submit handler, which is registered once).
		var advDirty = useRef( false );
		// The args last used per step and action / per trigger, so switching back by mistake (arrow keys on a closed
		// select) restores them. Kept in memory only; never part of the recipe.
		var argsMemo = useRef( {} );
		// Where focus goes after a remove button disappears: { kind: 'step' | 'rule', index }.
		var focusAfter = useRef( null );
		// A client-side identity for every step, so each step keeps its own field state (typed JSON, open hook list)
		// when steps are moved or removed. It lives outside the recipe state and is never written into the saved JSON.
		var keySeq = useRef( 0 );
		var stepKeys = useRef( null );
		var newStepKey = function () {
			keySeq.current += 1;
			return 's' + keySeq.current;
		};
		if ( ! stepKeys.current || stepKeys.current.length !== state.steps.length ) {
			stepKeys.current = state.steps.map( newStepKey );
		}
		var stateRef = useRef( state );
		stateRef.current = state;

		var update = function ( patch ) {
			setState( Object.assign( {}, state, patch ) );
		};

		// Keep the real form field and the confirmation checkbox in sync.
		useEffect( function () {
			jsonField.value = JSON.stringify( state, null, 2 );
			var dangerous = state.steps.some( function ( s ) {
				return ACT[ s.action ] && ACT[ s.action ].dangerous;
			} );
			var confirm = document.getElementById( 'autoany-confirm' );
			if ( confirm ) {
				confirm.style.display = dangerous ? '' : 'none';
			}
		}, [ state ] );

		useEffect( function () {
			if ( advSt[ 0 ] && ! advDirty.current ) {
				advText[ 1 ]( JSON.stringify( state, null, 2 ) );
			}
		}, [ state ] );

		useEffect( function () {
			var onSubmit = function ( e ) {
				if ( Date.now() - enterInList < 500 ) {
					enterInList = 0;
					e.preventDefault(); // Enter in the route field, not the Save button.
					return;
				}
				if ( advDirty.current ) {
					e.preventDefault();
					errSt[ 1 ]( [] ); // Only the current reason is shown; the fields are checked again on the next save.
					advErr[ 1 ](__( 'You changed the JSON but did not apply it. Click "Apply JSON", or "Close JSON" to discard the change, then save again.', 'perforks-workflow-automations' ) );
					var panel = mount.querySelector( '.autoany-advanced-panel' );
					( panel || mount ).scrollIntoView( { behavior: 'smooth', block: 'center' } );
					return;
				}
				var problems = missingRequired( stateRef.current );
				errSt[ 1 ]( problems );
				if ( problems.length ) {
					e.preventDefault();
					mount.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				}
			};
			form.addEventListener( 'submit', onSubmit );
			return function () {
				form.removeEventListener( 'submit', onSubmit );
			};
		}, [] );

		// Focus a sensible control after "Remove step" / "Remove condition" took the focused button away.
		useEffect( function () {
			var f = focusAfter.current;
			focusAfter.current = null;
			if ( ! f ) {
				return;
			}
			var target = null;
			if ( f.kind === 'step' ) {
				var selects = mount.querySelectorAll( '.autoany-step-select select' );
				target = selects.length ? selects[ Math.min( f.index, selects.length - 1 ) ] : mount.querySelector( '.autoany-add-step select' );
			} else {
				var removes = mount.querySelectorAll( '.autoany-rule .autoany-remove' );
				target = removes.length ? removes[ Math.min( f.index, removes.length - 1 ) ] : mount.querySelector( '.autoany-add-rule' );
			}
			if ( target ) {
				target.focus();
			}
		}, [ state.steps.length, state.conditions.rules.length ] );

		var tdef = TRIG[ state.trigger.id ];
		var triggerTokens = ( tdef && tdef.tokens ) || [];
		// Placeholders such as "trigger.<argument name>" document a trigger but cannot be inserted.
		var insertableTriggerTokens = triggerTokens.filter( function ( tok ) {
			return tok.indexOf( '<' ) === -1;
		} );
		var tokensFor = function ( i ) {
			var t = data.tokens.concat( insertableTriggerTokens );
			for ( var j = 0; j < i; j++ ) {
				t.push( 'steps.' + j + '.message' );
			}
			return t;
		};

		var setStep = function ( i, step ) {
			var steps = state.steps.slice();
			steps[ i ] = step;
			update( { steps: steps } );
		};
		var moveStep = function ( i, d ) {
			var steps = state.steps.slice();
			var tmp = steps[ i ];
			steps[ i ] = steps[ i + d ];
			steps[ i + d ] = tmp;
			var keys = stepKeys.current.slice();
			var tmpKey = keys[ i ];
			keys[ i ] = keys[ i + d ];
			keys[ i + d ] = tmpKey;
			stepKeys.current = keys;
			update( { steps: steps } );
		};

		var summarySteps = state.steps.map( function ( s ) {
			return ACT[ s.action ] ? ACT[ s.action ].label : s.action;
		} );

		return h( 'div', { className: 'autoany-builder-inner' },
			h( 'datalist', { id: 'autoany-dl-rest' }, ( lists.rest_routes || [] ).map( function ( o ) {
				return h( 'option', { key: o.value, value: o.value } );
			} ) ),

			h( 'div', { className: 'autoany-summary' },
				h( 'strong', null, describeTrigger( state ) ),
				state.conditions.rules.length ? h( 'span', null, ' → ' + __( 'if conditions match', 'perforks-workflow-automations' ) ) : null,
				h( 'span', null, ' → ' + ( summarySteps.length ? summarySteps.join( ' → ' ) : __( '(no steps yet)', 'perforks-workflow-automations' ) ) )
			),

			errSt[ 0 ].length ? h( C.Notice, { status: 'error', isDismissible: true, onRemove: function () {
				errSt[ 1 ]( [] );
			} }, h( 'strong', null, __( 'Please complete:', 'perforks-workflow-automations' ) ), h( 'ul', null, errSt[ 0 ].map( function ( p ) {
				return h( 'li', { key: p }, p );
			} ) ) ) : null,

			// Re-keyed after "Apply JSON" so every field shows the applied values.
			h( 'div', { key: 'rev' + revSt[ 0 ], className: 'autoany-sections' },
			// WHEN.
			h( Section, { kind: 'when', badge: '1', title: __( 'When', 'perforks-workflow-automations' ) },
				h( C.SelectControl, {
					label: __( 'Trigger', 'perforks-workflow-automations' ),
					value: state.trigger.id,
					onChange: function ( id ) {
						argsMemo.current[ 't|' + state.trigger.id ] = state.trigger.args;
						update( { trigger: { id: id, args: argsMemo.current[ 't|' + id ] || defaults( fieldsOf( TRIG[ id ] ) ) } } );
					},
					__nextHasNoMarginBottom: true,
				}, defOptions( TRIG ) ),
				tdef && ! tdef.available ? h( C.Notice, { status: 'warning', isDismissible: false }, /* translators: %s: plugin name. */ sprintf( __( 'This trigger needs %s, which is not active.', 'perforks-workflow-automations' ), tdef.requires_label ) ) : null,
				h( Fields, { def: tdef, args: state.trigger.args, tokens: [], onChange: function ( args ) {
					update( { trigger: { id: state.trigger.id, args: args } } );
				} } ),
				triggerTokens.length ? h( 'p', { className: 'description autoany-tokens-hint' }, __( 'Data this trigger provides:', 'perforks-workflow-automations' ) + ' ', triggerTokens.map( function ( t ) {
					return h( 'code', { key: t }, '{{' + t + '}}' );
				} ) ) : null
			),

			// IF.
			h( Section, { kind: 'if', badge: '2', title: __( 'Only if (optional)', 'perforks-workflow-automations' ) },
				state.conditions.rules.length > 1 ? h( C.SelectControl, {
					label: __( 'Run when', 'perforks-workflow-automations' ),
					value: state.conditions.match,
					options: [ { value: 'all', label: __( 'all conditions match', 'perforks-workflow-automations' ) }, { value: 'any', label: __( 'any condition matches', 'perforks-workflow-automations' ) } ],
					onChange: function ( v ) {
						update( { conditions: { match: v, rules: state.conditions.rules } } );
					},
					__nextHasNoMarginBottom: true,
				} ) : null,
				state.conditions.rules.map( function ( rule, i ) {
					var setRule = function ( patch ) {
						var rules = state.conditions.rules.slice();
						rules[ i ] = Object.assign( {}, rule, patch );
						update( { conditions: { match: state.conditions.match, rules: rules } } );
					};
					return h( 'div', { key: i, className: 'autoany-rule' },
						h( WithTokens, { tokens: tokensFor( 0 ), onInsert: function ( tok ) {
							setRule( { left: joinToken( rule.left, tok ) } );
						} }, h( C.TextControl, { label: __( 'Value', 'perforks-workflow-automations' ), value: rule.left, placeholder: '{{trigger.post.type}}', onChange: function ( v ) {
							setRule( { left: v } );
						}, __nextHasNoMarginBottom: true } ) ),
						h( C.SelectControl, { label: __( 'Check', 'perforks-workflow-automations' ), value: rule.op, options: OPS, onChange: function ( v ) {
							setRule( { op: v } );
						}, __nextHasNoMarginBottom: true } ),
						rule.op === 'empty' || rule.op === 'not_empty' ? h( 'div', null ) : h( C.TextControl, { label: __( 'Compared to', 'perforks-workflow-automations' ), value: rule.right, onChange: function ( v ) {
							setRule( { right: v } );
						}, __nextHasNoMarginBottom: true } ),
						h( C.Button, { variant: 'tertiary', isDestructive: true, className: 'autoany-remove', label: __( 'Remove condition', 'perforks-workflow-automations' ), showTooltip: true, onClick: function () {
							focusAfter.current = { kind: 'rule', index: i };
							update( { conditions: { match: state.conditions.match, rules: state.conditions.rules.filter( function ( r, j ) {
								return j !== i;
							} ) } } );
						} }, '✕' )
					);
				} ),
				h( C.Button, { variant: 'secondary', className: 'autoany-add-rule', onClick: function () {
					update( { conditions: { match: state.conditions.match, rules: state.conditions.rules.concat( [ { left: '', op: 'eq', right: '' } ] ) } } );
				} }, __( '+ Add condition', 'perforks-workflow-automations' ) )
			),

			// DO.
			h( Section, { kind: 'do', badge: '3', title: __( 'Do', 'perforks-workflow-automations' ) },
				state.steps.map( function ( step, i ) {
					var def = ACT[ step.action ];
					return h( 'div', { key: stepKeys.current[ i ], className: 'autoany-step' + ( def && def.dangerous ? ' is-dangerous' : '' ) },
						h( 'div', { className: 'autoany-step-head' },
							h( 'span', { className: 'autoany-step-num' }, i + 1 ),
							h( 'div', { className: 'autoany-step-select' }, h( C.SelectControl, {
								label: /* translators: %d: step number. */ sprintf( __( 'Step %d', 'perforks-workflow-automations' ), i + 1 ),
								hideLabelFromVision: true,
								value: step.action,
								onChange: function ( id ) {
									var memoKey = stepKeys.current[ i ] + '|';
									argsMemo.current[ memoKey + step.action ] = step.args;
									setStep( i, { action: id, args: argsMemo.current[ memoKey + id ] || defaults( fieldsOf( ACT[ id ] ) ), continue_on_error: step.continue_on_error } );
								},
								__nextHasNoMarginBottom: true,
							}, defOptions( ACT ) ) ),
							h( 'div', { className: 'autoany-step-tools' },
								h( C.Button, { icon: 'arrow-up-alt2', label: __( 'Move up', 'perforks-workflow-automations' ), disabled: i === 0, onClick: function () {
									moveStep( i, -1 );
								} } ),
								h( C.Button, { icon: 'arrow-down-alt2', label: __( 'Move down', 'perforks-workflow-automations' ), disabled: i === state.steps.length - 1, onClick: function () {
									moveStep( i, 1 );
								} } ),
								h( C.Button, { icon: 'trash', isDestructive: true, label: __( 'Remove step', 'perforks-workflow-automations' ), onClick: function () {
									focusAfter.current = { kind: 'step', index: i };
									stepKeys.current = stepKeys.current.filter( function ( k, j ) {
										return j !== i;
									} );
									update( { steps: state.steps.filter( function ( s, j ) {
										return j !== i;
									} ) } );
								} } )
							)
						),
						def && ! def.available ? h( C.Notice, { status: 'warning', isDismissible: false }, /* translators: %s: plugin name. */ sprintf( __( 'This step needs %s, which is not active. The run will fail at this step.', 'perforks-workflow-automations' ), def.requires_label ) ) : null,
						def && def.dangerous ? h( 'p', { className: 'autoany-danger-note' }, __( 'Changes the site on its own — you will be asked to confirm when activating.', 'perforks-workflow-automations' ) ) : null,
						h( Fields, { def: def, args: step.args, tokens: tokensFor( i ), onChange: function ( args ) {
							setStep( i, Object.assign( {}, step, { args: args } ) );
						} } ),
						step.action !== 'core/delay' ? h( C.ToggleControl, {
							label: __( 'If this step fails, continue with the next one', 'perforks-workflow-automations' ),
							checked: step.continue_on_error,
							onChange: function ( v ) {
								setStep( i, Object.assign( {}, step, { continue_on_error: v } ) );
							},
							__nextHasNoMarginBottom: true,
						} ) : null
					);
				} ),
				h( 'div', { className: 'autoany-add-step' }, h( C.SelectControl, {
					label: __( 'Add a step', 'perforks-workflow-automations' ),
					value: '',
					onChange: function ( id ) {
						if ( id ) {
							stepKeys.current = stepKeys.current.concat( [ newStepKey() ] );
							update( { steps: state.steps.concat( [ { action: id, args: defaults( fieldsOf( ACT[ id ] ) ), continue_on_error: false } ] ) } );
						}
					},
					__nextHasNoMarginBottom: true,
				}, defOptions( ACT, __( '+ Choose an action…', 'perforks-workflow-automations' ) ) ) )
			),

			// NOTIFY.
			h( Section, { kind: 'notify', badge: '✉', title: __( 'Email notifications', 'perforks-workflow-automations' ) },
				h( 'div', { className: 'autoany-fields' },
					h( 'div', { className: 'autoany-field' }, h( C.SelectControl, {
						label: __( 'Send an email', 'perforks-workflow-automations' ),
						value: state.notify.on,
						options: [
							{ value: 'inherit', label: __( 'As in Settings (default: when it fails)', 'perforks-workflow-automations' ) },
							{ value: 'failure', label: __( 'Only when it fails', 'perforks-workflow-automations' ) },
							{ value: 'always', label: __( 'After every run', 'perforks-workflow-automations' ) },
							{ value: 'never', label: __( 'Never for this recipe', 'perforks-workflow-automations' ) },
						],
						onChange: function ( v ) {
							update( { notify: { on: v, emails: state.notify.emails } } );
						},
						__nextHasNoMarginBottom: true,
					} ) ),
					h( 'div', { className: 'autoany-field' }, h( C.TextControl, {
						label: __( 'Extra recipients for this recipe', 'perforks-workflow-automations' ),
						help: __( 'In addition to the addresses in Settings. Separate with commas.', 'perforks-workflow-automations' ),
						value: state.notify.emails,
						onChange: function ( v ) {
							update( { notify: { on: state.notify.on, emails: v } } );
						},
						__nextHasNoMarginBottom: true,
					} ) )
				)
			),

			),

			// TEST.
			h( TestPanel, { state: state, recipeId: ( form.querySelector( 'input[name="recipe"]' ) || {} ).value || '0' } ),

			// ADVANCED.
			h( 'div', { className: 'autoany-advanced' },
				h( C.Button, { variant: 'link', onClick: function () {
					advText[ 1 ]( JSON.stringify( state, null, 2 ) );
					advErr[ 1 ]( '' );
					advDirty.current = false; // Opening starts from the recipe; "Close JSON" discards the edit.
					advSt[ 1 ]( ! advSt[ 0 ] );
				} }, advSt[ 0 ] ? __( 'Close JSON', 'perforks-workflow-automations' ) : __( 'Edit as JSON (advanced)', 'perforks-workflow-automations' ) ),
				advSt[ 0 ] ? h( 'div', { className: 'autoany-advanced-panel' },
					h( C.TextareaControl, { label: __( 'Recipe JSON', 'perforks-workflow-automations' ), value: advText[ 0 ], rows: 16, className: 'autoany-code', onChange: function ( v ) {
						advDirty.current = true;
						advText[ 1 ]( v );
					}, __nextHasNoMarginBottom: true } ),
					advErr[ 0 ] ? h( C.Notice, { status: 'error', isDismissible: false }, advErr[ 0 ] ) : null,
					h( C.Button, { variant: 'secondary', onClick: function () {
						var parsed;
						try {
							parsed = JSON.parse( advText[ 0 ] );
						} catch ( e ) {
							/* translators: %s: JSON error. */
							advErr[ 1 ]( sprintf( __( 'The JSON is not valid: %s', 'perforks-workflow-automations' ), e.message ) );
							return;
						}
						// Say what the server would say instead of silently replacing the recipe.
						var problem = jsonProblem( parsed );
						if ( problem ) {
							advErr[ 1 ]( problem );
							return;
						}
						argsMemo.current = {};
						advDirty.current = false;
						setState( normalize( parsed ) );
						revSt[ 1 ]( revSt[ 0 ] + 1 );
						advSt[ 1 ]( false );
					} }, __( 'Apply JSON', 'perforks-workflow-automations' ) )
				) : null
			)
		);
	}

	var fallback = document.querySelector( '.autoany-json-fallback' );
	if ( fallback ) {
		fallback.style.display = 'none';
	}
	if ( el.createRoot ) {
		el.createRoot( mount ).render( h( Builder ) );
	} else {
		el.render( h( Builder ), mount );
	}
}( window.wp, window.autoanyBuilder ) );
