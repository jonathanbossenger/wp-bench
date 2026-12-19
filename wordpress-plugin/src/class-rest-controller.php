<?php
/**
 * REST routes used by the benchmark screen.
 *
 * The browser drives a run: it asks for a generation, grades the returned
 * payload in a sandbox, and posts the raw output back for scoring. Candidate
 * code is stored and displayed as text here and is never executed.
 *
 * @package WPBench\Plugin
 */

declare(strict_types=1);

namespace WPBench\Plugin;

class Rest_Controller {

	public const REST_NAMESPACE = 'wp-bench/v1';

	private const STRING_ARG = array(
		'type'     => 'string',
		'required' => true,
	);

	public function register_routes(): void {
		$target = array(
			'test_id' => self::STRING_ARG,
			'model'   => self::STRING_ARG,
		);
		$models = array(
			'type'    => 'array',
			'default' => array(),
			'items'   => array(
				'type'                 => 'object',
				'properties'           => array(
					'provider' => self::STRING_ARG,
					'id'       => self::STRING_ARG,
				),
				'additionalProperties' => false,
			),
		);
		$run    = '/runs/(?P<id>\d+)';

		$this->route(
			'/models',
			'GET',
			static fn() => array(
				'providers' => Models::all(),
				'selected'  => Models::selected(),
			)
		);
		$this->route(
			'/models/selected',
			'POST',
			static function ( \WP_REST_Request $request ): array {
				Models::save_selected( $request['models'] );
				return array( 'selected' => Models::selected() );
			},
			array( 'models' => array( 'required' => true ) + $models )
		);
		$this->route( '/runs', 'GET', fn() => array_map( array( $this, 'describe' ), Runs::recent() ) );
		$this->route(
			'/runs',
			'POST',
			array( $this, 'create_run' ),
			array(
				'models'     => $models,
				'selection'  => self::STRING_ARG,
				'self_check' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		$this->route( $run, 'GET', fn( $request ) => $this->describe( $request['id'], true ) );
		$this->route( $run, 'DELETE', static fn( $request ) => array( 'deleted' => (bool) wp_delete_post( $request['id'], true ) ) );
		$this->route( "$run/export", 'GET', static fn( $request ) => Runs::export( $request['id'] ) );
		$this->route( "$run/record", 'GET', array( $this, 'get_record' ), $target );
		$this->route( "$run/generate", 'POST', array( $this, 'generate' ), $target + array( 'attempt' => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0 ) ) );
		$this->route(
			"$run/result",
			'POST',
			array( $this, 'save_result' ),
			$target + array(
				'raw'       => array( 'type' => array( 'object', 'null' ) ),
				'stdout'    => array( 'type' => 'string', 'default' => '' ),
				'stderr'    => array( 'type' => 'string', 'default' => '' ),
				'timed_out' => array( 'type' => 'boolean', 'default' => false ),
				'sandbox'   => array(
					'type'                 => 'object',
					'default'              => array(),
					'additionalProperties' => array( 'type' => 'string' ),
				),
			)
		);
		$this->route( "$run/error", 'POST', array( $this, 'save_error' ), $target + array( 'message' => self::STRING_ARG ) );
	}

	private function route( string $path, string $method, callable $callback, array $args = array() ): void {
		register_rest_route(
			self::REST_NAMESPACE,
			$path,
			array(
				'methods'             => $method,
				'callback'            => static function ( \WP_REST_Request $request ) use ( $callback ) {
					if ( isset( $request['id'] ) ) {
						$request['id'] = (int) $request['id'];
						$config        = Runs::config( $request['id'] );
						if ( ! $config ) {
							return new \WP_Error( 'wp_bench_run_not_found', __( 'This run does not exist.', 'wp-bench' ), array( 'status' => 404 ) );
						}
						if ( isset( $request['test_id'] ) && ( ! in_array( $request['test_id'], $config['test_ids'], true ) || ! array_key_exists( $request['model'], $config['models'] ) || ! Dataset::test( $request['test_id'] ) ) ) {
							return new \WP_Error( 'wp_bench_not_in_run', __( 'This test or model is not part of the run.', 'wp-bench' ), array( 'status' => 400 ) );
						}
					}
					return $callback( $request );
				},
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'args'                => $args,
			)
		);
	}

	public function create_run( \WP_REST_Request $request ): array|\WP_Error {
		$test_ids = Dataset::selections()[ $request['selection'] ] ?? null;
		if ( ! $test_ids ) {
			return new \WP_Error( 'wp_bench_bad_selection', __( 'Unknown test selection.', 'wp-bench' ), array( 'status' => 400 ) );
		}
		if ( ! $request['models'] && ! $request['self_check'] ) {
			return new \WP_Error( 'wp_bench_no_models', __( 'Choose at least one model.', 'wp-bench' ), array( 'status' => 400 ) );
		}
		$id = Runs::create( $request['self_check'] ? array() : $request['models'], $test_ids );
		return is_wp_error( $id ) ? $id : $this->describe( $id, true );
	}

	public function get_record( \WP_REST_Request $request ): array|\WP_Error {
		return Runs::record( $request['id'], $request['model'], $request['test_id'] )
			?? new \WP_Error( 'wp_bench_not_graded', __( 'This test has not been graded.', 'wp-bench' ), array( 'status' => 404 ) );
	}

	/**
	 * Produce the verifier payload for one test.
	 *
	 * Returns `row` instead of `payload` when there is nothing to execute.
	 */
	public function generate( \WP_REST_Request $request ): array|\WP_Error {
		list( $id, $model, $test ) = $this->target( $request );
		if ( Runs::REFERENCE === $model ) {
			return array( 'payload' => $this->payload( $test, self::reference_artifact( $test ) ) );
		}

		$generation = Runs::pending( $id, $model, $test['id'] );
		if ( ! $generation ) {
			$prompt     = Prompt::render( $test );
			$chosen     = Runs::config( $id )['models'][ $model ];
			$generation = Generator::generate( $chosen['provider'], $chosen['id'], $prompt );
			if ( is_wp_error( $generation ) ) {
				$data              = (array) $generation->get_error_data();
				$data['retryable'] = Generator::is_transient( $generation );
				// A provider's 401 or 403 is not a failed login to this site.
				$data['status'] = 502;
				$generation->add_data( $data );
				return $generation;
			}
			$generation['prompt_hash']               = hash( 'sha256', $prompt );
			$generation['model_call']['retry_count'] = $request['attempt'];
			Runs::save_pending( $id, $model, $test['id'], $generation );
		}

		try {
			$artifact = Artifact::parse( $generation['completion'], $test['artifact_kind'] );
		} catch ( \InvalidArgumentException $error ) {
			$grader = array(
				'raw'       => array(
					'success'        => false,
					'artifact_error' => $error->getMessage(),
				),
				'stdout'    => '',
				'stderr'    => $error->getMessage(),
				'timed_out' => false,
			);
			return array( 'row' => self::row( Runs::save_graded( $id, $model, $test, $generation, '', $grader, Scorer::artifact_failure_scores() ) ) );
		}
		return array( 'payload' => $this->payload( $test, $artifact ) );
	}

	/** Score and store raw verifier output from the sandbox. */
	public function save_result( \WP_REST_Request $request ): array|\WP_Error {
		list( $id, $model, $test ) = $this->target( $request );

		$generation = null;
		$artifact   = self::reference_artifact( $test );
		if ( Runs::REFERENCE !== $model ) {
			$generation = Runs::pending( $id, $model, $test['id'] );
			if ( ! $generation ) {
				return new \WP_Error( 'wp_bench_no_generation', __( 'There is no answer waiting to be graded.', 'wp-bench' ), array( 'status' => 409 ) );
			}
			$artifact = Artifact::parse( $generation['completion'], $test['artifact_kind'] );
		}
		Runs::save_sandbox( $id, $request['sandbox'] );
		$grader = array(
			'raw'       => $request['raw'] ?? array(),
			'stdout'    => $request['stdout'],
			'stderr'    => $request['stderr'],
			'timed_out' => $request['timed_out'],
		);
		return array( 'row' => self::row( Runs::save_graded( $id, $model, $test, $generation, $artifact['code'], $grader, Scorer::score( $grader['raw'], $test ) ) ) );
	}

	public function save_error( \WP_REST_Request $request ): array {
		list( $id, $model, $test ) = $this->target( $request );
		return array( 'row' => self::row( Runs::save_error( $id, $model, $test, 'ModelError', sanitize_textarea_field( $request['message'] ) ) ) );
	}

	/** Public description of a run; rows are included for a single run. */
	public function describe( int $id, bool $with_rows = false ): array {
		$config = Runs::config( $id );
		$run    = array(
			'id'       => $id,
			'date'     => get_post_time( 'c', true, $id ),
			'mode'     => $config['mode'],
			'test_ids' => $config['test_ids'],
			'models'   => array(),
		);
		foreach ( array_keys( $config['models'] ) as $model ) {
			$summary = Runs::summary( $id, $model );
			if ( $with_rows ) {
				$summary['rows'] = array_map( array( self::class, 'row' ), Runs::records( $id, $model ) );
			}
			$run['models'][] = $summary;
		}
		return $run;
	}

	private static function row( array $record ): array {
		return array(
			'test_id'  => $record['test_id'],
			'category' => $record['category'],
			'passed'   => $record['scores']['execution_pass'],
			'error'    => $record['error']['message'] ?? null,
		);
	}

	private static function reference_artifact( array $test ): array {
		return array(
			'artifact_kind' => $test['artifact_kind'],
			'code'          => $test['reference_solution'] ?? '',
		) + ( $test['reference_files'] ? array( 'files' => $test['reference_files'] ) : array() );
	}

	private function payload( array $test, array $artifact ): array {
		return array( 'payload_version' => '1.0' ) + $artifact + Scorer::verification_spec( $test );
	}

	private function target( \WP_REST_Request $request ): array {
		return array( $request['id'], $request['model'], Dataset::test( $request['test_id'] ) );
	}
}
