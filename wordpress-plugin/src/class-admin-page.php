<?php
/**
 * The Tools > WP-Bench screen.
 *
 * @package WPBench\Plugin
 */

declare(strict_types=1);

namespace WPBench\Plugin;

class Admin_Page {

	private const MODULE = '@wp-bench/runner';

	public static function register(): void {
		$hook = add_management_page( 'WP-Bench', 'WP-Bench', 'manage_options', 'wp-bench', array( self::class, 'render' ) );
		add_action( "load-{$hook}", array( self::class, 'enqueue' ) );
	}

	public static function enqueue(): void {
		if ( ! Dataset::is_built() ) {
			return;
		}
		$url = plugins_url( 'assets/', __DIR__ );
		wp_register_script_module( '@wp-bench/sandbox', $url . 'sandbox.js', array(), VERSION );
		wp_enqueue_script_module( self::MODULE, $url . 'runner.js', array( '@wp-bench/sandbox' ), VERSION );
		add_filter( 'script_module_data_' . self::MODULE, array( self::class, 'module_data' ) );
		add_action( 'admin_enqueue_scripts', static fn() => wp_enqueue_style( 'wp-bench', $url . 'style.css', array(), VERSION ) );
	}

	public static function module_data(): array {
		return array(
			'root'          => esc_url_raw( rest_url( Rest_Controller::REST_NAMESPACE ) ),
			'nonce'         => wp_create_nonce( 'wp_rest' ),
			'connectorsUrl' => admin_url( 'options-connectors.php' ),
			'selections'    => array_map( 'count', Dataset::selections() ),
			'runtimeFiles'  => Dataset::runtime_files(),
		);
	}

	public static function render(): void {
		echo '<div class="wrap"><h1>WP-Bench</h1>';
		if ( Dataset::is_built() ) {
			echo '<div id="wp-bench-app"><p>' . esc_html__( 'Loading…', 'wp-bench' ) . '</p></div>';
			echo '<noscript>' . esc_html__( 'WP-Bench needs JavaScript.', 'wp-bench' ) . '</noscript>';
		} else {
			wp_admin_notice(
				esc_html__( 'The benchmark data is missing. Run "python wordpress-plugin/build.py" in the wp-bench repository, or install the packaged plugin.', 'wp-bench' ),
				array( 'type' => 'error' )
			);
		}
		echo '</div>';
	}
}
