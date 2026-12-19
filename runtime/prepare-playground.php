<?php
/**
 * Match a fresh WordPress Playground site to the Docker grader's clean install.
 *
 * Playground installs WordPress with its own URL, title, admin email and pretty
 * permalinks. Tests assume the state `wp core install` leaves behind.
 * Keep the values in step with _install_command() in wp_bench/environment.py.
 */

require_once getenv( 'WP_BENCH_WP_LOAD' ) ?: '/wordpress/wp-load.php';

foreach ( array(
	'home'                => 'http://localhost:8888',
	'siteurl'             => 'http://localhost:8888',
	'blogname'            => 'WP-Bench',
	'admin_email'         => 'admin@wp-bench.test',
	'permalink_structure' => '',
) as $option => $value ) {
	update_option( $option, $value );
}
delete_option( 'rewrite_rules' );

wp_update_user(
	array(
		'ID'         => 1,
		'user_email' => 'admin@wp-bench.test',
	)
);

// Recorded with the results.
echo wp_json_encode(
	array(
		'wp_version'     => wp_get_wp_version(),
		'php_version'    => PHP_VERSION,
		'sqlite_version' => \PDO::getAvailableDrivers() ? ( new \PDO( 'sqlite::memory:' ) )->query( 'SELECT sqlite_version()' )->fetchColumn() : '',
	)
);
