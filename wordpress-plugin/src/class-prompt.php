<?php
/**
 * Prompt rendering.
 *
 * Must stay byte-identical to BenchmarkRunner._render_execution_prompt() and
 * render_artifact_instructions() in the Python harness. The parity test in
 * python/tests/test_studio_plugin_parity.py enforces this.
 *
 * @package WPBench\Plugin
 */

declare(strict_types=1);

namespace WPBench\Plugin;

class Prompt {

	private const SNIPPET_CONTEXT = 'Execution context: this code is loaded into a WordPress site that has already '
		. 'finished booting (the init action has already fired, as have plugins_loaded, '
		. 'after_setup_theme and wp_loaded), so perform any registrations or hook '
		. 'attachments directly when the code runs instead of deferring them to those '
		. 'boot-time actions.';

	private const PLUGIN_CONTEXT = 'Execution context: the plugin is installed and its main file is included into a '
		. 'WordPress site that has already finished booting (plugins_loaded and init have '
		. 'already fired). Write it as a normal plugin anyway: attach behavior to hooks with '
		. 'add_action and add_filter exactly as you would in production, because the grader '
		. 'fires the relevant actions itself. Do not skip hook registration behind '
		. 'did_action() checks.';

	private const SNIPPET_FORMAT = 'Return only valid PHP code without explanations. Wrap the response in ```php fences.';

	private const PLUGIN_FORMAT = 'Return a JSON object with a `files` object. Keys are relative file '
		. 'paths inside the plugin directory and values are complete file '
		. 'contents. Include a top-level PHP file with a valid `Plugin Name:` '
		. 'header. Do not include explanations or markdown fences.';

	/**
	 * Format a test into a code generation prompt.
	 *
	 * @param array<string, mixed> $test Test definition.
	 */
	public static function render( array $test ): string {
		$lines = array( $test['prompt'], '', 'Requirements:' );
		foreach ( $test['requirements'] as $requirement ) {
			$lines[] = "- {$requirement}";
		}
		if ( ! empty( $test['test_function'] ) ) {
			$lines[] = '';
			$lines[] = "Define this function: {$test['test_function']}";
		}
		$is_plugin = 'wp_plugin_files' === $test['artifact_kind'];
		$lines[]   = '';
		$lines[]   = $is_plugin ? self::PLUGIN_CONTEXT : self::SNIPPET_CONTEXT;
		$lines[]   = $is_plugin ? self::PLUGIN_FORMAT : self::SNIPPET_FORMAT;
		return implode( "\n", $lines );
	}
}
