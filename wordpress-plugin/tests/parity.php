<?php
/**
 * Runs the plugin's pure grading logic over cases from stdin, as JSON.
 *
 * Driven by python/tests/test_studio_plugin_parity.py, which compares the
 * output with the Python harness. Does not load WordPress.
 */

declare(strict_types=1);

foreach ( array( 'prompt', 'artifact', 'scorer' ) as $name ) {
	require dirname( __DIR__ ) . "/src/class-{$name}.php";
}

use WPBench\Plugin\Artifact;
use WPBench\Plugin\Prompt;
use WPBench\Plugin\Scorer;

$input = json_decode( stream_get_contents( STDIN ), true, 512, JSON_THROW_ON_ERROR );

echo json_encode(
	array(
		'prompts'    => array_map( array( Prompt::class, 'render' ), $input['tests'] ),
		'specs'      => array_map( array( Scorer::class, 'verification_spec' ), $input['tests'] ),
		'artifacts'  => array_map(
			static function ( array $case ): ?array {
				try {
					return Artifact::parse( $case['completion'], $case['kind'] );
				} catch ( InvalidArgumentException ) {
					return null;
				}
			},
			$input['artifacts']
		),
		'scores'     => array_map( static fn( $case ) => Scorer::score( $case['raw'], $case['test'] ), $input['scores'] ),
		'aggregates' => array_map( array( Scorer::class, 'aggregate' ), $input['aggregates'] ),
	),
	JSON_THROW_ON_ERROR
);
