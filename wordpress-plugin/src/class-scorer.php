<?php
/**
 * Verifier payloads, per-test scores and run aggregates.
 *
 * Mirrors _build_verification_spec() and _score_execution() in wp_bench/core.py,
 * and wp_bench/scoring.py. Bump SCORING_VERSION only together with Python.
 *
 * @package WPBench\Plugin
 */

declare(strict_types=1);

namespace WPBench\Plugin;

class Scorer {

	public const SCORING_VERSION = '3.0';

	/**
	 * Checks sent to the verifier, with the weight-0 gateway assertion that
	 * reports whether the requested function exists.
	 *
	 * @param array<string, mixed> $test Test definition.
	 */
	public static function verification_spec( array $test ): array {
		$runtime = $test['runtime_checks'];
		if ( ! empty( $test['test_function'] ) ) {
			if ( ! preg_match( '/[A-Za-z_][A-Za-z0-9_]*/A', trim( $test['test_function'] ), $match ) ) {
				throw new \UnexpectedValueException( "Cannot extract function name from {$test['test_function']}" );
			}
			$runtime['assertions'] = array(
				array(
					'type'        => 'function_exists',
					'target'      => $match[0],
					'description' => "Defines test function {$match[0]}()",
					'weight'      => 0,
				),
				...( $runtime['assertions'] ?? array() ),
			);
		}
		return array(
			'static_checks'  => $test['static_checks'],
			'runtime_checks' => $runtime,
		);
	}

	/**
	 * Score raw verifier output. Runtime behavior decides; static checks only
	 * act as hard policy failures.
	 *
	 * @param array<string, mixed> $raw  Raw verifier output; empty after a crash.
	 * @param array<string, mixed> $test Test definition.
	 */
	public static function score( array $raw, array $test ): array {
		$has_runtime = ! empty( $test['runtime_checks']['assertions'] );
		$has_static  = ! empty( $test['static_checks']['required_patterns'] ) || ! empty( $test['static_checks']['forbidden_patterns'] );

		$static        = is_array( $raw['static'] ?? null ) ? $raw['static'] : null;
		$static_score  = $has_static && null !== $static ? self::number( $static['score'] ?? null ) : null;
		$static_policy = ! ( $has_static && self::forbidden_found( $static ) );
		$crashed       = $has_runtime && self::crashed( $raw );
		$runtime_score = $has_runtime && ! $crashed ? self::number( $raw['runtime']['score'] ?? null ) : 0.0;

		if ( $has_runtime ) {
			$behaved = ! $crashed && $runtime_score >= 0.999;
		} else {
			$behaved = $has_static && ( $static_score ?? 0.0 ) >= 0.999;
		}
		$passed = $behaved && $static_policy;

		if ( $passed ) {
			$correctness = 1.0;
		} else {
			$correctness = $has_runtime ? round( $runtime_score, 4 ) : round( $static_score ?? 0.0, 4 );
		}

		return array(
			'correctness'        => $correctness,
			'execution_pass'     => $passed,
			'runtime'            => $has_runtime ? round( $runtime_score, 4 ) : null,
			'static'             => null === $static_score ? null : round( $static_score, 4 ),
			'static_policy_pass' => $has_static ? $static_policy : null,
		);
	}

	/** Scores for a completion that is not a valid artifact. */
	public static function artifact_failure_scores(): array {
		return array(
			'correctness'        => 0.0,
			'execution_pass'     => false,
			'runtime'            => 0.0,
			'static'             => null,
			'static_policy_pass' => null,
		);
	}

	/**
	 * Aggregate graded records. Errored records carry no score and are skipped.
	 *
	 * @param list<array<string, mixed>> $records Result records.
	 */
	public static function aggregate( array $records ): array {
		$graded = array_column( array_filter( $records, static fn( $record ) => null === $record['error'] ), 'scores' );
		$rate   = self::mean( array_map( 'floatval', array_column( $graded, 'execution_pass' ) ) );
		return array(
			'correctness'             => self::mean( array_column( $graded, 'correctness' ), null ),
			'execution_pass_rate'     => $rate,
			'runtime'                 => self::mean( self::present( $graded, 'runtime' ) ),
			'static_policy_pass_rate' => self::mean( array_map( 'floatval', self::present( $graded, 'static_policy_pass' ) ) ),
			'overall'                 => $rate ?? 0.0,
		);
	}

	private static function present( array $scores, string $key ): array {
		return array_values( array_filter( array_column( $scores, $key ), static fn( $value ) => null !== $value ) );
	}

	private static function mean( array $values, ?int $precision = 4 ): ?float {
		if ( ! $values ) {
			return null;
		}
		$mean = array_sum( $values ) / count( $values );
		return null === $precision ? $mean : round( $mean, $precision );
	}

	private static function number( mixed $value ): float {
		return is_int( $value ) || is_float( $value ) ? (float) $value : 0.0;
	}

	private static function forbidden_found( ?array $static ): bool {
		$details = $static['details'] ?? null;
		if ( ! is_array( $details ) ) {
			return false;
		}
		if ( ! empty( $details['failure_reason'] ) ) {
			return true;
		}
		foreach ( $details['forbidden'] ?? array() as $entry ) {
			if ( ! empty( $entry['found'] ) && 'error' === ( $entry['severity'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether the candidate failed to run, as opposed to failing assertions. */
	private static function crashed( array $raw ): bool {
		$details = $raw['runtime']['details'] ?? null;
		if ( ! is_array( $details ) || empty( $details['total_weight'] ) ) {
			return true;
		}
		foreach ( $details['assertions'] ?? array() as $assertion ) {
			if ( in_array( $assertion['type'] ?? null, array( 'execution_error', 'fatal_error' ), true ) ) {
				return true;
			}
		}
		return false;
	}
}
