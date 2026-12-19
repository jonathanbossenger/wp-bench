<?php
/**
 * Plugin Name: WP-Bench
 * Plugin URI: https://github.com/WordPress/wp-bench
 * Description: Benchmark how well your connected AI models write WordPress code.
 * Version: 0.1.0
 * Requires at least: 7.0
 * Requires PHP: 8.1
 * Author: WordPress Community
 * License: GPL-2.0-or-later
 * Text Domain: wp-bench
 *
 * @package WPBench\Plugin
 */

declare(strict_types=1);

namespace WPBench\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '0.1.0';

foreach ( array( 'dataset', 'prompt', 'artifact', 'scorer', 'models', 'generator', 'runs', 'rest-controller', 'admin-page' ) as $wpbench_file ) {
	require_once __DIR__ . "/src/class-{$wpbench_file}.php";
}

add_action( 'init', array( Runs::class, 'register_post_type' ) );
add_action( 'rest_api_init', static fn() => ( new Rest_Controller() )->register_routes() );
add_action( 'admin_menu', array( Admin_Page::class, 'register' ) );
