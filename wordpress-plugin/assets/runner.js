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

const TABS = { benchmark: 'Benchmark', models: 'Models' };

const state = {
	tab: currentTab(),
	providers: null,
	/** Chosen models by key. Can hold models that are not offered right now. */
	selected: new Map(),
	runs: [],
	current: null,
	error: null,
};
const sandboxes = el( 'div', { className: 'wp-bench-sandboxes' } );
const view = el( 'div' );

function currentTab() {
	const tab = new URLSearchParams( window.location.search ).get( 'tab' );
	return tab === 'models' ? tab : 'benchmark';
}

function tabUrl( tab ) {
	const url = new URL( window.location.href );
	url.searchParams.set( 'tab', tab );
	return url.href;
}

/** A real link to a tab that switches in place, keeping loaded data. */
function tabLink( tab, label, className = '' ) {
	return el(
		'a',
		{
			href: tabUrl( tab ),
			className,
			onclick: ( event ) => {
				if ( event.metaKey || event.ctrlKey || event.shiftKey ) {
					return;
				}
				event.preventDefault();
				window.history.pushState( null, '', tabUrl( tab ) );
				showTab();
			},
		},
		label
	);
}

function showTab() {
	state.tab = currentTab();
	state.error = null;
	render();
	view.querySelector( '.nav-tab-active' )?.focus();
}

function tabs() {
	return el(
		'nav',
		{ className: 'nav-tab-wrapper', 'aria-label': 'WP-Bench' },
		Object.entries( TABS ).map( ( [ tab, label ] ) => {
			const link = tabLink( tab, label, 'nav-tab' );
			if ( tab === state.tab ) {
				link.classList.add( 'nav-tab-active' );
				link.setAttribute( 'aria-current', 'page' );
			}
			return link;
		} )
	);
}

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

/* Model selection -------------------------------------------------------- */

const modelKey = ( { provider, id } ) => `${ provider }/${ id }`;

/** Every offered model as one flat list, ordered by name. */
function offeredModels() {
	return state.providers
		.flatMap( ( provider ) =>
			provider.models.map( ( model ) => ( { provider: provider.id, providerName: provider.name, id: model.id, name: model.name } ) )
		)
		.sort( ( a, b ) => a.name.localeCompare( b.name ) || modelKey( a ).localeCompare( modelKey( b ) ) );
}

let saving = Promise.resolve();

/** Save in order, so that quick changes cannot overwrite a newer selection. */
function saveSelection() {
	const models = [ ...state.selected.values() ];
	saving = saving
		.then( () => api( '/models/selected', { method: 'POST', body: { models } } ) )
		.catch( ( error ) => {
			state.error = `Your model selection could not be saved: ${ error.message }`;
			render();
		} );
}

function providerNotices() {
	return state.providers
		.filter( ( provider ) => provider.error )
		.map( ( provider ) => notice( 'warning', `${ provider.name }: ${ provider.error }` ) );
}

function noProviderNotice() {
	return notice( 'info', 'No AI provider is connected. ', el( 'a', { href: connectorsUrl }, 'Add one under Settings → Connectors' ), ', then return here.' );
}

function modelsTab() {
	const models = offeredModels();
	if ( ! models.length ) {
		return el( 'section', {}, providerNotices(), noProviderNotice() );
	}

	const search = el( 'input', { type: 'search', id: 'wp-bench-search', placeholder: 'Name or ID', autocomplete: 'off' } );
	const providers = state.providers.filter( ( provider ) => provider.models.length );
	const providerFilter = el(
		'select',
		{ id: 'wp-bench-provider' },
		el( 'option', { value: '' }, 'All providers' ),
		providers.map( ( provider ) => el( 'option', { value: provider.id }, provider.name ) )
	);
	const selectedOnly = el( 'input', { type: 'checkbox' } );
	const clear = el( 'button', { className: 'button', type: 'button' }, 'Clear selection' );
	const count = el( 'span', { role: 'status' } );
	const empty = el( 'p', {}, 'No models match.' );

	const rows = models.map( ( model ) => {
		const key = modelKey( model );
		const inputId = `wp-bench-model-${ key }`;
		const checkbox = el( 'input', { type: 'checkbox', id: inputId, checked: state.selected.has( key ) } );
		checkbox.addEventListener( 'change', () => {
			if ( checkbox.checked ) {
				state.selected.set( key, { provider: model.provider, id: model.id } );
			} else {
				state.selected.delete( key );
			}
			saveSelection();
			update();
		} );
		const row = el(
			'tr',
			{},
			el( 'th', { scope: 'row', className: 'check-column' }, checkbox ),
			el( 'td', {}, el( 'label', { htmlFor: inputId }, model.name ) ),
			el( 'td', {}, el( 'code', {}, model.id ) ),
			el( 'td', {}, model.providerName )
		);
		return { row, key, checkbox, provider: model.provider, text: `${ model.name } ${ model.id }`.toLowerCase() };
	} );

	function update() {
		const words = search.value.toLowerCase().split( /\s+/ ).filter( Boolean );
		let shown = 0;
		for ( const item of rows ) {
			const visible =
				words.every( ( word ) => item.text.includes( word ) ) &&
				( ! providerFilter.value || item.provider === providerFilter.value ) &&
				( ! selectedOnly.checked || item.checkbox.checked );
			item.row.hidden = ! visible;
			item.row.classList.toggle( 'is-selected', item.checkbox.checked );
			shown += visible ? 1 : 0;
		}
		const chosen = rows.filter( ( item ) => item.checkbox.checked ).length;
		count.textContent = `${ chosen } selected, showing ${ shown } of ${ rows.length } models`;
		clear.disabled = ! chosen;
		empty.hidden = shown > 0;
	}
	for ( const control of [ search, providerFilter, selectedOnly ] ) {
		control.addEventListener( 'input', update );
	}
	clear.addEventListener( 'click', () => {
		for ( const item of rows ) {
			item.checkbox.checked = false;
		}
		state.selected.clear();
		saveSelection();
		update();
	} );
	update();

	return el(
		'section',
		{},
		el( 'p', {}, 'Choose the models to compare. Your selection is saved as you make it.' ),
		providerNotices(),
		el(
			'div',
			{ className: 'wp-bench-filters' },
			el( 'label', { htmlFor: 'wp-bench-search' }, 'Search' ),
			search,
			providers.length > 1 ? [ el( 'label', { htmlFor: 'wp-bench-provider', className: 'screen-reader-text' }, 'Provider' ), providerFilter ] : null,
			el( 'label', {}, selectedOnly, 'Selected only' ),
			count,
			clear
		),
		el(
			'div',
			{ className: 'wp-bench-model-list', tabIndex: 0, role: 'region', 'aria-label': 'Models' },
			el(
				'table',
				{ className: 'widefat' },
				el(
					'thead',
					{},
					el(
						'tr',
						{},
						el( 'td', { className: 'check-column' }, el( 'span', { className: 'screen-reader-text' }, 'Select' ) ),
						[ 'Model', 'ID', 'Provider' ].map( ( heading ) => el( 'th', { scope: 'col' }, heading ) )
					)
				),
				el( 'tbody', {}, rows.map( ( item ) => item.row ) )
			),
			empty
		),
		el( 'p', {}, tabLink( 'benchmark', 'Continue to benchmark', 'button button-primary' ) )
	);
}

/* Benchmark -------------------------------------------------------------- */

function newRunForm() {
	const offered = offeredModels();
	const chosen = offered.filter( ( model ) => state.selected.has( modelKey( model ) ) );
	const missing = state.selected.size - chosen.length;
	const selection = el(
		'select',
		{ id: 'wp-bench-selection' },
		Object.entries( selections ).map( ( [ key, count ] ) =>
			el( 'option', { value: key, selected: key === '25' }, key === 'all' ? `All ${ count } tests` : `${ count } tests` )
		)
	);
	const cost = el( 'p', { className: 'description', 'aria-live': 'polite' } );
	const submit = el( 'button', { className: 'button button-primary', type: 'submit', disabled: ! chosen.length }, 'Run benchmark' );
	const selfCheck = el( 'button', { className: 'button', type: 'button' }, 'Run self-check' );

	let models;
	if ( chosen.length ) {
		models = [
			el( 'ul', { className: 'wp-bench-chosen' }, chosen.map( ( model ) => el( 'li', {}, model.name, ' ', el( 'code', {}, modelKey( model ) ) ) ) ),
			el( 'p', {}, tabLink( 'models', 'Change models' ) ),
		];
	} else if ( offered.length ) {
		models = el( 'p', {}, 'No models selected. ', tabLink( 'models', 'Choose models' ) );
	} else {
		models = noProviderNotice();
	}

	const form = el(
		'form',
		{},
		el( 'h2', {}, 'New benchmark' ),
		providerNotices(),
		el( 'h3', {}, 'Models' ),
		models,
		missing && offered.length
			? notice( 'warning', `${ missing } selected ${ missing === 1 ? 'model is' : 'models are' } not available from your providers right now and will not be run.` )
			: null,
		el( 'p', {}, el( 'label', { htmlFor: 'wp-bench-selection' }, 'Number of tests ' ), selection ),
		cost,
		el( 'p', { className: 'wp-bench-actions' }, submit, selfCheck ),
		el( 'p', { className: 'description' }, 'The self-check grades known-good answers to confirm that the sandbox works. It makes no AI calls.' )
	);

	const update = () => {
		const calls = chosen.length * selections[ selection.value ];
		cost.textContent = calls ? `This makes ${ calls.toLocaleString() } AI requests, billed to your provider account. Failed requests may be retried.` : '';
	};
	selection.addEventListener( 'change', update );
	update();
	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		submit.disabled = true;
		const body = { models: chosen.map( ( { provider, id } ) => ( { provider, id } ) ), selection: selection.value };
		attempt( () => createRun( body ) );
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
	// A run in progress must not reset the search or scroll position here.
	if ( state.tab === 'models' && view.querySelector( '.wp-bench-model-list' ) && ! state.error ) {
		return;
	}
	// Leave opened test details alone while a run updates the page.
	if ( state.tab === 'benchmark' && state.current?.active && view.querySelector( 'details[open]' ) ) {
		view.querySelector( '[role=status]' ).textContent = `${ state.current.status } Keep this tab open.`;
		return;
	}
	let content;
	if ( state.tab === 'models' ) {
		content = [ modelsTab() ];
	} else {
		content = state.current ? [ currentRun( state.current ) ] : [ newRunForm(), previousRuns() ];
	}
	view.replaceChildren(
		...[
			tabs(),
			state.error ? notice( 'error', state.error ) : null,
			...content,
		].filter( Boolean )
	);
}

app.replaceChildren( view, sandboxes );
if ( window.isSecureContext ) {
	try {
		const [ models, runs ] = await Promise.all( [ api( '/models' ), api( '/runs' ) ] );
		state.providers = models.providers;
		state.selected = new Map( models.selected.map( ( model ) => [ modelKey( model ), model ] ) );
		state.runs = runs;
		render();
		window.addEventListener( 'popstate', showTab );
	} catch ( error ) {
		view.replaceChildren( notice( 'error', error.message ) );
	}
} else {
	view.replaceChildren(
		notice( 'error', 'WP-Bench runs tests in WordPress Playground, which browsers only allow on secure pages. In Studio, turn on HTTPS for this site’s custom domain, or remove the domain and use the localhost address.' )
	);
}
