<?php
/**
 * Stored benchmark runs.
 *
 * A run is a private post. Each graded test is its own meta row, saved as soon
 * as it is graded, so an interrupted run can resume without repeating it.
 * Records use the canonical shape from wp_bench/records.py.
 *
 * @package WPBench\Plugin
 */

declare(strict_types=1);

namespace WPBench\Plugin;

class Runs {

	public const POST_TYPE             = 'wpbench_run';
	public const RESULT_SCHEMA_VERSION = '2.2';

	/** Model key of a self-check run, which grades the reference solutions. */
	public const REFERENCE = 'reference';

	private const CONFIG  = '_wpbench_config';
	private const RECORD  = '_wpbench_record_';
	private const PENDING = '_wpbench_pending_';

	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'      => __( 'WP-Bench runs', 'wp-bench' ),
				'public'     => false,
				'can_export' => false,
				'supports'   => array( 'title' ),
			)
		);
	}

	/**
	 * @param list<array{provider: string, id: string}> $models   Models; empty for a self-check.
	 * @param list<string>                              $test_ids Tests to grade.
	 */
	public static function create( array $models, array $test_ids ): int|\WP_Error {
		$config = array(
			'mode'     => $models ? 'model' : 'reference_solution',
			'models'   => array(),
			'test_ids' => $test_ids,
		);
		foreach ( $models as $model ) {
			$config['models'][ "{$model['provider']}/{$model['id']}" ] = $model;
		}
		if ( ! $models ) {
			$config['models'][ self::REFERENCE ] = null;
		}
		$id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'private',
				'post_title'  => implode( ', ', array_keys( $config['models'] ) ),
			),
			true
		);
		if ( ! is_wp_error( $id ) ) {
			self::write( $id, self::CONFIG, $config );
		}
		return $id;
	}

	/** Run configuration, or null when the ID is not a run. */
	public static function config( int $id ): ?array {
		return self::POST_TYPE === get_post_type( $id ) ? self::read( $id, self::CONFIG ) : null;
	}

	/** @return list<int> Run IDs, newest first. */
	public static function recent(): array {
		return get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'private',
				'numberposts' => 20,
				'fields'      => 'ids',
			)
		);
	}

	/**
	 * Records of one model, ordered by test ID.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function records( int $id, string $model ): array {
		$records = array();
		foreach ( self::config( $id )['test_ids'] ?? array() as $test_id ) {
			$record = self::record( $id, $model, $test_id );
			if ( null !== $record ) {
				$records[] = $record;
			}
		}
		usort( $records, static fn( $a, $b ) => strcmp( $a['test_id'], $b['test_id'] ) );
		return $records;
	}

	public static function record( int $id, string $model, string $test_id ): ?array {
		return self::read( $id, self::RECORD . self::key( $model, $test_id ) );
	}

	/** A paid completion that has not been graded yet, so a resume reuses it. */
	public static function pending( int $id, string $model, string $test_id ): ?array {
		return self::read( $id, self::PENDING . self::key( $model, $test_id ) );
	}

	public static function save_pending( int $id, string $model, string $test_id, array $generation ): void {
		self::write( $id, self::PENDING . self::key( $model, $test_id ), $generation );
	}

	/**
	 * Save a graded record.
	 *
	 * @param array<string, mixed>      $test       Test definition.
	 * @param array<string, mixed>|null $generation Model call; null for a self-check.
	 * @param string                    $code       Parsed candidate code.
	 * @param array<string, mixed>      $grader     Grader result with raw, stdout, stderr and timed_out.
	 * @param array<string, mixed>      $scores     Scores.
	 */
	public static function save_graded( int $id, string $model, array $test, ?array $generation, string $code, array $grader, array $scores ): array {
		$raw    = $grader['raw'] ?? array();
		$record = array_merge(
			self::base_record( $id, $model, $test ),
			array(
				'output' => array(
					'raw_completion' => $generation['completion'] ?? null,
					'code'           => $code,
				),
				'scores' => $scores,
				'grader' => array(
					'success' => ! empty( $raw['success'] ),
					'raw'     => $raw ? $raw : new \stdClass(),
					'stdout'  => $grader['stdout'],
					'stderr'  => $grader['stderr'],
					'timeout' => $grader['timed_out'],
				),
			)
		);
		if ( $generation ) {
			$record['prompt_hash'] = $generation['prompt_hash'];
			$record['usage']       = $generation['usage'];
			$record['model_call']  = $generation['model_call'];
		}
		return self::save( $id, $model, $test['id'], $record );
	}

	/** Save a test that could not be graded. It is excluded from every score. */
	public static function save_error( int $id, string $model, array $test, string $type, string $message ): array {
		$record          = self::base_record( $id, $model, $test );
		$record['error'] = array(
			'type'    => $type,
			'message' => $message,
		);
		return self::save( $id, $model, $test['id'], $record );
	}

	/**
	 * Scores, usage and progress of one model.
	 */
	public static function summary( int $id, string $model ): array {
		$records = self::records( $id, $model );
		$usage   = array_column( $records, 'usage' );
		$latency = array_values( array_filter( array_column( $usage, 'latency_ms' ), 'is_numeric' ) );
		sort( $latency );
		$graded = array_filter( $records, static fn( $record ) => null === $record['error'] );
		return array(
			'model'             => $model,
			'graded'            => count( $graded ),
			'passed'            => count( array_filter( $graded, static fn( $record ) => $record['scores']['execution_pass'] ) ),
			'errored'           => count( $records ) - count( $graded ),
			'scores'            => Scorer::aggregate( $records ),
			'total_tokens'      => array_sum( array_column( $usage, 'total_tokens' ) ),
			'median_latency_ms' => $latency ? $latency[ (int) round( ( count( $latency ) - 1 ) / 2, 0, PHP_ROUND_HALF_EVEN ) ] : null,
		);
	}

	/**
	 * Results document with the structure MultiModelRunner writes.
	 *
	 * @param array<string, mixed> $environment Sandbox versions used.
	 */
	public static function export( int $id ): array {
		$config   = self::config( $id );
		$models   = array();
		$unscored = array();
		foreach ( $config['models'] as $name => $model ) {
			$records = self::records( $id, $name );
			$scores  = Scorer::aggregate( $records );
			// Consumers expect numeric scores, so a model without any is only named.
			if ( null === $scores['execution_pass_rate'] ) {
				$unscored[] = $name;
				continue;
			}
			$models[ $name ] = array(
				'config'     => self::model_info( $name, $model ),
				'base_model' => $name,
				'variant'    => self::variant(),
				'scores'     => $scores,
				'results'    => $records,
			);
		}
		return array(
			'metadata' => array(
				'suite'                      => Dataset::SUITE,
				'mode'                       => $config['mode'],
				'official'                   => false,
				'result_schema_version'      => self::RESULT_SCHEMA_VERSION,
				'scoring_version'            => Scorer::SCORING_VERSION,
				'grader'                     => array(
					'kind'     => 'playground',
					'database' => 'sqlite',
					...( $config['sandbox'] ?? array() ),
				),
				'dataset'                    => Dataset::info(),
				'runtime_isolation'          => 'reset_per_test',
				'runtime_isolation_boundary' => 'playground_per_test',
				'execution_concurrency'      => 1,
				'plugin_version'             => VERSION,
				'host_wp_version'            => wp_get_wp_version(),
				'selected_test_ids'          => $config['test_ids'],
				'unscored_models'            => $unscored,
				'variants'                   => array( 'baseline' ),
			),
			'models'   => $models,
		);
	}

	/** Remember the versions the sandbox reported. */
	public static function save_sandbox( int $id, array $versions ): void {
		$config = self::config( $id );
		if ( $versions && ( $config['sandbox'] ?? null ) !== $versions ) {
			$config['sandbox'] = $versions;
			self::write( $id, self::CONFIG, $config );
		}
	}

	private static function base_record( int $id, string $model, array $test ): array {
		$config = self::config( $id );
		return array(
			'test_id'     => $test['id'],
			'suite'       => Dataset::SUITE,
			'type'        => 'execution',
			'category'    => $test['category'],
			'metadata'    => (object) $test['metadata'],
			'mode'        => $config['mode'],
			'prompt_hash' => null,
			'model'       => self::model_info( $model, $config['models'][ $model ] ),
			'variant'     => array(
				'key'                => 'baseline',
				'kind'               => 'none',
				'system_prompt_hash' => null,
			),
			'output'      => array(
				'raw_completion' => null,
				'code'           => null,
			),
			'scores'      => array(
				'correctness'        => null,
				'execution_pass'     => null,
				'runtime'            => null,
				'static'             => null,
				'static_policy_pass' => null,
			),
			'grader'      => null,
			'usage'       => array(
				'prompt_tokens'     => null,
				'completion_tokens' => null,
				'total_tokens'      => null,
				'cost_usd'          => null,
				'latency_ms'        => null,
			),
			'model_call'  => null,
			'error'       => null,
		);
	}

	private static function variant(): array {
		return array(
			'key'                  => 'baseline',
			'kind'                 => 'none',
			'skills'               => array(),
			'system_prompt_sha256' => null,
		);
	}

	private static function model_info( string $name, ?array $model ): ?array {
		return $model ? array(
			'name'        => $name,
			'kind'        => $model['provider'],
			'temperature' => 0.0,
			'top_p'       => null,
			'max_tokens'  => null,
		) : null;
	}

	private static function save( int $id, string $model, string $test_id, array $record ): array {
		self::write( $id, self::RECORD . self::key( $model, $test_id ), $record );
		if ( null === $record['error'] ) {
			delete_post_meta( $id, self::PENDING . self::key( $model, $test_id ) );
		}
		return $record;
	}

	private static function key( string $model, string $test_id ): string {
		return md5( "{$model}|{$test_id}" );
	}

	private static function write( int $id, string $key, array $value ): void {
		// Model output can hold invalid UTF-8, which would otherwise encode to false.
		update_post_meta( $id, $key, wp_slash( wp_json_encode( $value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR ) ) );
	}

	private static function read( int $id, string $key ): ?array {
		$value = get_post_meta( $id, $key, true );
		return is_string( $value ) && '' !== $value ? json_decode( $value, true ) : null;
	}
}
