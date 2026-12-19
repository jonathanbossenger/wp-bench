<?php
/**
 * WP-Bench verifier entrypoint for WordPress Playground.
 *
 * Counterpart of verify-runtime.php for runtimes without WP-CLI. The caller
 * writes the JSON payload to a file and reads the result from another file, so
 * anything the candidate prints cannot corrupt the result. A missing result
 * file means the candidate ended the process: a crash.
 */

use WPBench\Runtime\Verifier;

$wpbp_payload_path = getenv( 'WP_BENCH_PAYLOAD' ) ?: '/tmp/wp-bench-payload.json';
$wpbp_result_path  = getenv( 'WP_BENCH_RESULT' ) ?: '/tmp/wp-bench-result.json';

$payload = json_decode( (string) file_get_contents( $wpbp_payload_path ), true );
// The candidate must not be able to read its own assertions, or reuse a result.
foreach ( array( $wpbp_payload_path, $wpbp_result_path ) as $wpbp_path ) {
	if ( file_exists( $wpbp_path ) ) {
		unlink( $wpbp_path );
	}
}
if ( ! is_array( $payload ) ) {
	fwrite( fopen( 'php://stderr', 'w' ), "Payload is not valid JSON.\n" );
	exit( 1 );
}

require_once getenv( 'WP_BENCH_WP_LOAD' ) ?: '/wordpress/wp-load.php';
// WP-CLI loads the admin API for every command, so tests rely on it.
require_once ABSPATH . 'wp-admin/includes/admin.php';

// Playground sets the site URL with constants. Drop their overrides so that
// candidates can change these options, as they can in the Docker grader.
remove_filter( 'option_home', '_config_wp_home' );
remove_filter( 'option_siteurl', '_config_wp_siteurl' );
// Playground treats every host as external, which disables WordPress's own
// protection against requests to private addresses.
remove_filter( 'http_request_host_is_external', '__return_true' );

require_once __DIR__ . '/src/class-sandbox.php';
require_once __DIR__ . '/src/class-static-analysis.php';
require_once __DIR__ . '/src/class-artifact-installer.php';
require_once __DIR__ . '/src/class-verifier.php';
require_once __DIR__ . '/src/class-preservation.php';
require __DIR__ . '/disable-update-checks.php';

$verifier = new Verifier();
file_put_contents( $wpbp_result_path, wp_json_encode( $verifier->verify_payload( $payload ) ) );
