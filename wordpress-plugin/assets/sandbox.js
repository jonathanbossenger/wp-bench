/**
 * Disposable WordPress Playground runtimes for grading candidate code.
 *
 * Candidate code is unreviewed model output. It only ever runs inside a
 * cross-origin WebAssembly PHP runtime that is discarded after one test, so it
 * cannot reach the host site, its files, or its stored API keys.
 */

export const PLAYGROUND_ORIGIN = 'https://playground.wordpress.net';
export const WP_VERSION = '7.1';
export const PHP_VERSION = '8.2';
export const GRADE_TIMEOUT_MS = 90_000;
export const BOOT_TIMEOUT_MS = 120_000;

const SITE_URL = 'http://localhost:8888';
const RUNTIME_DIR = '/wordpress/wp-content/plugins/wp-bench-runtime';
const PAYLOAD_PATH = '/tmp/wp-bench-payload.json';
const RESULT_PATH = '/tmp/wp-bench-result.json';

let clientModule;

/** Load the client from the host that serves the runtime, so versions match. */
function loadClient() {
	clientModule ??= import( `${ PLAYGROUND_ORIGIN }/client/index.js` ).catch(
		( error ) => {
			clientModule = undefined;
			throw error;
		}
	);
	return clientModule;
}

class TimeoutError extends Error {}

function withTimeout( promise, ms, message ) {
	let timer;
	return Promise.race( [
		promise,
		new Promise( ( _, reject ) => {
			timer = setTimeout( () => reject( new TimeoutError( message ) ), ms );
		} ),
	] ).finally( () => clearTimeout( timer ) );
}

/** One private WordPress site. Use for a single grade() call, then dispose(). */
export class Sandbox {
	/**
	 * @param {HTMLElement}           container    Where to attach the iframe.
	 * @param {Object<string,string>} runtimeFiles Verifier sources by relative path.
	 */
	constructor( container, runtimeFiles ) {
		this.iframe = document.createElement( 'iframe' );
		this.iframe.title = 'WP-Bench sandbox';
		this.iframe.setAttribute( 'aria-hidden', 'true' );
		this.iframe.tabIndex = -1;
		container.append( this.iframe );
		this.ready = withTimeout(
			this.#boot( runtimeFiles ),
			BOOT_TIMEOUT_MS,
			'WordPress Playground did not start in time.'
		);
		// grade() reports boot failures; avoid an unhandled rejection meanwhile.
		this.ready.catch( () => {} );
	}

	async #boot( runtimeFiles ) {
		const { startPlaygroundWeb } = await loadClient();
		this.client = await startPlaygroundWeb( {
			iframe: this.iframe,
			remoteUrl: `${ PLAYGROUND_ORIGIN }/remote.html`,
			disableProgressBar: true,
			blueprint: {
				preferredVersions: { php: PHP_VERSION, wp: WP_VERSION },
				features: { networking: false },
			},
		} );
		await this.client.mkdirTree( `${ RUNTIME_DIR }/src` );
		for ( const [ path, contents ] of Object.entries( runtimeFiles ) ) {
			await this.client.writeFile( `${ RUNTIME_DIR }/${ path }`, contents );
		}
		// Applied to every later run, before WordPress loads.
		await this.client.defineConstant( 'WP_HOME', SITE_URL );
		await this.client.defineConstant( 'WP_SITEURL', SITE_URL );
		await this.client.defineConstant( 'WP_ENVIRONMENT_TYPE', 'local' );
		const prepared = await this.client.run( {
			code: `<?php require '${ RUNTIME_DIR }/prepare-playground.php';`,
		} );
		/** WordPress, PHP and SQLite versions, for the results. */
		this.versions = JSON.parse( prepared.text );
	}

	/**
	 * Run one verifier payload.
	 *
	 * Boot failures reject: they are environment faults, not test outcomes.
	 *
	 * @param {Object} payload Verifier payload.
	 * @param {number} timeout Limit in milliseconds.
	 * @return {Promise<Object>} Raw verifier output and process details.
	 */
	async grade( payload, timeout = GRADE_TIMEOUT_MS ) {
		await this.ready;
		await this.client.writeFile( PAYLOAD_PATH, JSON.stringify( payload ) );
		let response;
		try {
			response = await withTimeout(
				this.client.run( {
					code: `<?php require '${ RUNTIME_DIR }/verify-playground.php';`,
				} ),
				timeout,
				'Runtime execution timed out'
			);
		} catch ( error ) {
			if ( error instanceof TimeoutError ) {
				return { raw: null, stdout: '', stderr: error.message, timed_out: true };
			}
			// A nonzero PHP exit rejects. The result file decides the outcome.
			response = error.response ?? { text: '', errors: String( error.message ?? error ) };
		}
		let raw = null;
		if ( await this.client.fileExists( RESULT_PATH ) ) {
			raw = JSON.parse( await this.client.readFileAsText( RESULT_PATH ) );
		}
		return {
			raw,
			stdout: response.text ?? '',
			stderr: response.errors ?? '',
			timed_out: false,
		};
	}

	/** Destroy the runtime. Also ends a candidate that is still looping. */
	dispose() {
		this.iframe.remove();
	}
}
