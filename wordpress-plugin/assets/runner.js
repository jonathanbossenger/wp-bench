/**
 * The WP-Bench screen: choose models, run tests one at a time, show scores.
 */

import { Sandbox } from '@wp-bench/sandbox';

const REFERENCE = 'reference';
const MAX_RETRIES = 3;
/** Stop a model after this many errors in a row: the cause is not the test. */
const MAX_CONSECUTIVE_ERRORS = 3;

const { root, nonce, connectorsUrl, selections, runtimeFiles } = JSON.parse(
	document.getElementById( 'wp-script-module-data-@wp-bench/runner' ).textContent
);
const app = document.getElementById( 'wp-bench-app' );

const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );
const percent = ( value ) => ( value === null ? '–' : `${ ( value * 100 ).toFixed( 1 ) }%` );
const modelLabel = ( name ) => ( name === REFERENCE ? 'Reference solutions' : name );

/** Build an element. Children are always inserted as text, never as HTML. */
function el( tag, props = {}, ...children ) {
	const node = document.createElement( tag );
	for ( const [ key, value ] of Object.entries( props ) ) {
		if ( key in node ) {
			node[ key ] = value;
		} else {
			node.setAttribute( key, value );
		}
	}
	node.append( ...children.flat().filter( ( child ) => child !== null && child !== undefined ) );
	return node;
}

class ApiError extends Error {}

async function api( path, { method = 'GET', body } = {} ) {
	// Sites with plain permalinks put the route in a query argument.
	const url = new URL( root );
	const [ route, query ] = path.split( '?' );
	if ( url.searchParams.has( 'rest_route' ) ) {
		url.searchParams.set( 'rest_route', url.searchParams.get( 'rest_route' ) + route );
	} else {
		url.pathname += route;
	}
	new URLSearchParams( query ).forEach( ( value, key ) => url.searchParams.set( key, value ) );

	const response = await fetch( url, {
		method,
		headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
		body: body && JSON.stringify( body ),
	} );
	const data = await response.json().catch( () => null );
	if ( ! response.ok || data === null ) {
		const error = new ApiError( data?.message || `The site returned an error (${ response.status }).` );
		error.code = data?.code;
		error.retryable = data?.data?.retryable;
		throw error;
	}
	return data;
}

/* Running ---------------------------------------------------------------- */

/** Executes the unfinished tests of a run. */
class Run {
	constructor( run, container, onChange ) {
		this.run = run;
		this.container = container;
		this.onChange = onChange;
		this.stopped = false;
		this.notices = [];
	}

	get active() {
		return this.status !== undefined;
	}

	stop() {
		this.stopped = true;
		this.setStatus( 'Stopping after the current test…' );
	}

	setStatus( status ) {
		this.status = status;
		this.onChange();
	}

	/** Keep one sandbox booting ahead, so that boot overlaps the model call. */
	takeSandbox() {
		const sandbox = this.spare ?? new Sandbox( this.container, runtimeFiles );
		this.spare = undefined;
		return sandbox;
	}

	warmUp() {
		this.spare ??= new Sandbox( this.container, runtimeFiles );
	}

	async start() {
		const warn = ( event ) => event.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		this.notices = [];
		try {
			for ( const model of this.run.models ) {
				await this.runModel( model );
			}
		} catch ( error ) {
			this.notices.push( `${ error.message } Finished tests are saved. Select Resume to continue.` );
		} finally {
			window.removeEventListener( 'beforeunload', warn );
			this.spare?.dispose();
			this.spare = undefined;
			this.run = await api( `/runs/${ this.run.id }` ).catch( () => this.run );
			this.setStatus( undefined );
		}
	}

	async runModel( model ) {
		const finished = new Set( model.rows.filter( ( row ) => ! row.error ).map( ( row ) => row.test_id ) );
		let consecutiveErrors = 0;
		for ( const [ index, testId ] of this.run.test_ids.entries() ) {
			if ( this.stopped ) {
				return;
			}
			if ( finished.has( testId ) ) {
				continue;
			}
			this.setStatus( `${ modelLabel( model.model ) }: test ${ index + 1 } of ${ this.run.test_ids.length } (${ testId })` );
			const row = await this.runTest( model.model, testId );
			model.rows = [ ...model.rows.filter( ( other ) => other.test_id !== testId ), row ];
			consecutiveErrors = row.error ? consecutiveErrors + 1 : 0;
			if ( consecutiveErrors >= MAX_CONSECUTIVE_ERRORS ) {
				this.notices.push( `${ model.model } was skipped after ${ consecutiveErrors } errors in a row. Last error: ${ row.error }` );
				return;
			}
		}
	}

	async runTest( model, testId ) {
		const target = { model, test_id: testId };
		const path = `/runs/${ this.run.id }`;
		this.warmUp();

		let generated;
		try {
			generated = await this.generate( path, target );
		} catch ( error ) {
			// Only the site can tell a provider fault from a lost connection.
			if ( ! ( error instanceof ApiError ) ) {
				throw new Error( 'The connection to the site was lost.' );
			}
			return ( await api( `${ path }/error`, { method: 'POST', body: { ...target, message: error.message } } ) ).row;
		}
		if ( generated.row ) {
			return generated.row;
		}
		const result = await this.grade( generated.payload );
		return ( await api( `${ path }/result`, { method: 'POST', body: { ...target, ...result } } ) ).row;
	}

	async generate( path, target ) {
		for ( let attempt = 0; ; attempt++ ) {
			try {
				return await api( `${ path }/generate`, { method: 'POST', body: { ...target, attempt } } );
			} catch ( error ) {
				if ( ! error.retryable || attempt >= MAX_RETRIES || this.stopped ) {
					throw error;
				}
				await sleep( Math.random() * Math.min( 30_000, 1000 * 2 ** ( attempt + 1 ) ) );
			}
		}
	}

	async grade( payload ) {
		for ( let attempt = 0; ; attempt++ ) {
			const sandbox = this.takeSandbox();
			try {
				const result = await sandbox.grade( payload );
				return { ...result, sandbox: sandbox.versions };
			} catch ( error ) {
				if ( attempt > 0 ) {
					throw new Error( `The WordPress Playground sandbox could not start (${ error.message }).` );
				}
			} finally {
				sandbox.dispose();
			}
		}
	}
}

/* Screen ----------------------------------------------------------------- */

const state = { providers: null, runs: [], current: null, error: null };
const sandboxes = el( 'div', { className: 'wp-bench-sandboxes' } );
const view = el( 'div' );

function notice( type, ...content ) {
	return el( 'div', { className: `notice notice-${ type } inline` }, el( 'p', {}, ...content ) );
}

async function attempt( action ) {
	state.error = null;
	try {
		await action();
	} catch ( error ) {
		state.error = error.message;
	}
	render();
}

function open( run ) {
	state.current = new Run( run, sandboxes, render );
}

async function createRun( body ) {
	open( await api( '/runs', { method: 'POST', body } ) );
	state.current.start().then( refreshRuns );
}

async function refreshRuns() {
	state.runs = await api( '/runs' );
	render();
}

function newRunForm() {
	const usable = state.providers.filter( ( provider ) => provider.models.length );
	const selection = el(
		'select',
		{ id: 'wp-bench-selection' },
		Object.entries( selections ).map( ( [ key, count ] ) =>
			el( 'option', { value: key, selected: key === '25' }, key === 'all' ? `All ${ count } tests` : `${ count } tests` )
		)
	);
	const cost = el( 'p', { className: 'description', 'aria-live': 'polite' } );
	const submit = el( 'button', { className: 'button button-primary', type: 'submit' }, 'Run benchmark' );
	const selfCheck = el( 'button', { className: 'button', type: 'button' }, 'Run self-check' );

	const form = el(
		'form',
		{},
		el( 'h2', {}, 'New benchmark' ),
		state.providers
			.filter( ( provider ) => provider.error )
			.map( ( provider ) => notice( 'warning', `${ provider.name }: ${ provider.error }` ) ),
		usable.length
			? usable.map( ( provider ) =>
					el(
						'fieldset',
						{ className: 'wp-bench-models' },
						el( 'legend', {}, provider.name ),
						provider.models.map( ( model ) =>
							el(
								'label',
								{},
								el( 'input', { type: 'checkbox', name: 'model', value: JSON.stringify( { provider: provider.id, id: model.id } ) } ),
								` ${ model.name }`
							)
						)
					)
			  )
			: notice( 'info', 'No AI provider is connected. ', el( 'a', { href: connectorsUrl }, 'Add one under Settings → Connectors' ), ', then return here.' ),
		el( 'p', {}, el( 'label', { htmlFor: 'wp-bench-selection' }, 'Number of tests ' ), selection ),
		cost,
		el( 'p', { className: 'wp-bench-actions' }, submit, selfCheck ),
		el( 'p', { className: 'description' }, 'The self-check grades known-good answers to confirm that the sandbox works. It makes no AI calls.' )
	);

	const chosen = () => [ ...form.querySelectorAll( '[name=model]:checked' ) ].map( ( input ) => JSON.parse( input.value ) );
	const update = () => {
		const calls = chosen().length * selections[ selection.value ];
		submit.disabled = ! calls;
		cost.textContent = calls
			? `This makes ${ calls } AI requests, billed to your provider account. Failed requests may be retried.`
			: 'Choose one or more models to compare.';
	};
	form.addEventListener( 'change', update );
	update();
	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		submit.disabled = true;
		attempt( () => createRun( { models: chosen(), selection: selection.value } ) );
	} );
	selfCheck.addEventListener( 'click', () => {
		selfCheck.disabled = true;
		attempt( () => createRun( { self_check: true, selection: selection.value } ) );
	} );
	return form;
}

function table( headings, rows ) {
	return el(
		'table',
		{ className: 'widefat striped' },
		el( 'thead', {}, el( 'tr', {}, headings.map( ( heading ) => el( 'th', { scope: 'col' }, heading ) ) ) ),
		el( 'tbody', {}, rows.map( ( cells ) => el( 'tr', {}, cells.map( ( cell ) => el( 'td', {}, cell ) ) ) ) )
	);
}

function testDetails( run, model, row ) {
	const body = el( 'div', {}, 'Loading…' );
	const outcome = row.error ? 'Error' : row.passed ? 'Pass' : 'Fail';
	const details = el( 'details', {}, el( 'summary', {}, el( 'strong', {}, outcome ), ` ${ row.test_id } (${ row.category })` ), body );
	details.addEventListener(
		'toggle',
		async () => {
			const query = new URLSearchParams( { model, test_id: row.test_id } );
			try {
				const record = await api( `/runs/${ run.id }/record?${ query }` );
				const assertions = record.grader?.raw?.assertions ?? [];
				body.replaceChildren(
					record.error ? el( 'p', {}, record.error.message ) : '',
					record.grader?.timeout ? el( 'p', {}, 'The code did not finish in time.' ) : '',
					record.model_call?.finish_reason === 'length' ? el( 'p', {}, 'The answer was cut off at the provider’s length limit.' ) : '',
					record.grader && ! assertions.length && ! record.grader.timeout ? el( 'p', {}, record.grader.stderr || 'The code stopped before it could be checked.' ) : '',
					el( 'ul', {}, assertions.map( ( item ) => el( 'li', {}, `${ item.passed ? '✓' : '✗' } ${ item.description }${ item.error ? `: ${ item.error }` : '' }` ) ) ),
					el( 'pre', {}, record.output.raw_completion ?? record.output.code ?? '' )
				);
			} catch ( error ) {
				body.textContent = error.message;
			}
		},
		{ once: true }
	);
	return details;
}

async function download( run ) {
	const blob = new Blob( [ JSON.stringify( await api( `/runs/${ run.id }/export` ), null, 2 ) ], { type: 'application/json' } );
	const link = el( 'a', { href: URL.createObjectURL( blob ), download: `results_wp-bench-${ run.id }.json` } );
	link.click();
	URL.revokeObjectURL( link.href );
}

function currentRun( session ) {
	const { run, status, active, notices, stopped } = session;
	const complete = run.models.every( ( model ) => model.rows.filter( ( row ) => ! row.error ).length >= run.test_ids.length );
	const done = run.models.reduce( ( total, model ) => total + model.rows.length, 0 );
	const button = ( label, onclick, extra = {} ) => el( 'button', { className: 'button', type: 'button', onclick, ...extra }, label );

	return el(
		'section',
		{},
		el( 'h2', {}, run.mode === 'model' ? 'Benchmark' : 'Self-check' ),
		notices.map( ( message ) => notice( 'error', message ) ),
		active ? el( 'p', { role: 'status' }, status, ' Keep this tab open.' ) : null,
		el( 'progress', { max: run.models.length * run.test_ids.length, value: done, 'aria-label': 'Tests finished' } ),
		active
			? null
			: table(
					[ 'Model', 'Passed', 'Pass rate', 'Partial credit', 'Errors', 'Tokens', 'Median response' ],
					run.models.map( ( model ) => [
						modelLabel( model.model ),
						`${ model.passed } of ${ model.graded }`,
						percent( model.scores.execution_pass_rate ),
						percent( model.scores.runtime ),
						String( model.errored ),
						model.total_tokens ? model.total_tokens.toLocaleString() : '–',
						model.median_latency_ms ? `${ ( model.median_latency_ms / 1000 ).toFixed( 1 ) } s` : '–',
					] )
			  ),
		! active && ! complete ? el( 'p', {}, 'This run is incomplete, so its scores are provisional.' ) : null,
		el( 'p', { className: 'description' }, 'Personal benchmark: not comparable with official WP-Bench scores.' ),
		el(
			'p',
			{ className: 'wp-bench-actions' },
			active ? button( 'Stop', () => session.stop(), { disabled: stopped } ) : null,
			! active && ! complete
				? button( 'Resume', () => {
						open( run );
						state.current.start().then( refreshRuns );
				  } )
				: null,
			active ? null : button( 'Export results', () => attempt( () => download( run ) ) ),
			active
				? null
				: button( 'Back', () => {
						state.current = null;
						render();
				  } )
		),
		run.models.map( ( model ) =>
			el(
				'div',
				{ className: 'wp-bench-tests' },
				el( 'h3', {}, modelLabel( model.model ) ),
				[ ...model.rows ]
					.sort( ( a, b ) => a.test_id.localeCompare( b.test_id ) )
					.map( ( row ) => testDetails( run, model.model, row ) )
			)
		)
	);
}

function previousRuns() {
	if ( ! state.runs.length ) {
		return null;
	}
	return el(
		'section',
		{},
		el( 'h2', {}, 'Previous runs' ),
		table(
			[ 'Date', 'Models and pass rate', 'Tests', '' ],
			state.runs.map( ( run ) => [
				new Date( run.date ).toLocaleString(),
				run.models.map( ( model ) => `${ modelLabel( model.model ) }: ${ percent( model.scores.execution_pass_rate ) }` ).join( ', ' ),
				String( run.test_ids.length ),
				el(
					'button',
					{
						className: 'button-link',
						type: 'button',
						onclick: () => attempt( async () => open( await api( `/runs/${ run.id }` ) ) ),
					},
					'View'
				),
			] )
		)
	);
}

function render() {
	// Leave opened test details alone while a run updates the page.
	if ( state.current?.active && view.querySelector( 'details[open]' ) ) {
		view.querySelector( '[role=status]' ).textContent = `${ state.current.status } Keep this tab open.`;
		return;
	}
	view.replaceChildren(
		...[
			state.error ? notice( 'error', state.error ) : null,
			...( state.current ? [ currentRun( state.current ) ] : [ newRunForm(), previousRuns() ] ),
		].filter( Boolean )
	);
}

app.replaceChildren( view, sandboxes );
if ( window.isSecureContext ) {
	try {
		[ state.providers, state.runs ] = await Promise.all( [ api( '/models' ), api( '/runs' ) ] );
		render();
	} catch ( error ) {
		view.replaceChildren( notice( 'error', error.message ) );
	}
} else {
	view.replaceChildren(
		notice( 'error', 'WP-Bench runs tests in WordPress Playground, which browsers only allow on secure pages. In Studio, turn on HTTPS for this site’s custom domain, or remove the domain and use the localhost address.' )
	);
}
