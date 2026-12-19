<?php
/**
 * Single model calls through the WordPress AI client.
 *
 * Retries are driven by the browser so that no request sleeps on the server.
 *
 * @package WPBench\Plugin
 */

declare(strict_types=1);

namespace WPBench\Plugin;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;

class Generator {

	/** Matches request_timeout in the Python harness. Core's default is 30. */
	private const TIMEOUT_SECONDS = 300;

	/**
	 * Generate a completion with one exact model.
	 *
	 * @return array<string, mixed>|\WP_Error Completion, usage and call details.
	 */
	public static function generate( string $provider, string $model, string $prompt ): array|\WP_Error {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( self::TIMEOUT_SECONDS + 30 );
		}
		$started  = microtime( true );
		$fallback = false;
		$result   = self::call( $provider, $model, $prompt, 0.0 );
		if ( is_wp_error( $result ) && self::rejects_temperature( $result ) ) {
			$fallback = true;
			$result   = self::call( $provider, $model, $prompt, null );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		try {
			$text = $result->toText();
		} catch ( \Throwable $error ) {
			// An empty answer is a model output, not a fault: grade it as one.
			$text = '';
		}
		$usage = $result->getTokenUsage();
		return array(
			'completion' => $text,
			'usage'      => array(
				'prompt_tokens'     => $usage->getPromptTokens(),
				'completion_tokens' => $usage->getCompletionTokens(),
				'total_tokens'      => $usage->getTotalTokens(),
				'cost_usd'          => null,
				'latency_ms'        => round( ( microtime( true ) - $started ) * 1000, 1 ),
			),
			'model_call' => array(
				'retry_count'          => 0,
				'provider_response_id' => $result->getId(),
				'temperature_fallback' => $fallback,
				'finish_reason'        => (string) $result->getCandidates()[0]->getFinishReason()->value,
			),
		);
	}

	/**
	 * Whether the same call may succeed later.
	 */
	public static function is_transient( \WP_Error $error ): bool {
		$status = (int) ( $error->get_error_data()['status'] ?? 0 );
		if ( str_ends_with( (string) $error->get_error_code(), '_prevented' ) ) {
			return false;
		}
		return in_array( $status, array( 408, 429 ), true )
			|| str_ends_with( (string) $error->get_error_code(), '_network_error' )
			|| str_ends_with( (string) $error->get_error_code(), '_upstream_server_error' );
	}

	private static function call( string $provider, string $model, string $prompt, ?float $temperature ): mixed {
		try {
			$instance = AiClient::defaultRegistry()->getProviderModel( $provider, $model );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'wp_bench_model_unavailable', $error->getMessage(), array( 'status' => 400 ) );
		}
		$options = new RequestOptions();
		$options->setTimeout( (float) self::TIMEOUT_SECONDS );

		$builder = wp_ai_client_prompt( $prompt )->using_model( $instance )->using_request_options( $options );
		if ( null !== $temperature ) {
			$builder = $builder->using_temperature( $temperature );
		}
		return $builder->generate_text_result();
	}

	/** Newer models reject the parameter. Dropping it is the documented fix. */
	private static function rejects_temperature( \WP_Error $error ): bool {
		return ! self::is_transient( $error ) && str_contains( strtolower( $error->get_error_message() ), 'temperature' );
	}
}
