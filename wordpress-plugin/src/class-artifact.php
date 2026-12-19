<?php
/**
 * Turns a model completion into a validated artifact.
 *
 * Mirrors wp_bench/artifacts.py and strip_code_fences() in wp_bench/utils.py.
 *
 * @package WPBench\Plugin
 */

declare(strict_types=1);

namespace WPBench\Plugin;

class Artifact {

	private const MAX_FILES       = 20;
	private const MAX_FILE_BYTES  = 256 * 1024;
	private const MAX_TOTAL_BYTES = 1024 * 1024;
	private const WHITESPACE      = " \n\r\t\v\f";

	/**
	 * Parse a completion into verifier payload fields.
	 *
	 * @return array{artifact_kind: string, code: string, files?: array<string, string>}
	 * @throws \InvalidArgumentException When the completion is not a valid artifact.
	 */
	public static function parse( string $completion, string $kind ): array {
		if ( 'php_snippet' === $kind ) {
			return array(
				'artifact_kind' => $kind,
				'code'          => self::strip_code_fences( $completion ),
			);
		}
		if ( 'wp_plugin_files' === $kind ) {
			return array(
				'artifact_kind' => $kind,
				'code'          => '',
				'files'         => self::parse_plugin_files( $completion ),
			);
		}
		throw new \InvalidArgumentException( "Unsupported artifact kind: {$kind}" );
	}

	private static function strip_code_fences( string $output ): string {
		$stripped = trim( $output, self::WHITESPACE );
		if ( str_starts_with( $stripped, '```' ) ) {
			$newline  = strpos( $stripped, "\n" );
			$stripped = false === $newline ? $stripped : substr( $stripped, $newline + 1 );
		}
		if ( str_ends_with( $stripped, '```' ) ) {
			$stripped = substr( $stripped, 0, -3 );
		}
		return trim( $stripped, self::WHITESPACE );
	}

	/**
	 * @return array<string, string>
	 */
	private static function parse_plugin_files( string $completion ): array {
		$data = json_decode( self::strip_code_fences( $completion ) );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			throw new \InvalidArgumentException( "Plugin artifact must be a JSON object with a 'files' map: " . json_last_error_msg() );
		}
		if ( ! $data instanceof \stdClass || ! ( $data->files ?? null ) instanceof \stdClass ) {
			throw new \InvalidArgumentException( "Plugin artifact JSON must contain a 'files' object." );
		}

		$files = array();
		$total = 0;
		foreach ( get_object_vars( $data->files ) as $raw_path => $content ) {
			if ( ! is_string( $content ) ) {
				throw new \InvalidArgumentException( 'Plugin artifact file paths and contents must be strings.' );
			}
			$path = self::validate_path( (string) $raw_path );
			$size = strlen( $content );
			if ( $size > self::MAX_FILE_BYTES ) {
				throw new \InvalidArgumentException( "Artifact file too large: {$path} ({$size} bytes)" );
			}
			$total         += $size;
			$files[ $path ] = $content;
		}

		if ( ! $files ) {
			throw new \InvalidArgumentException( 'Plugin artifact contains no files.' );
		}
		if ( count( $files ) > self::MAX_FILES ) {
			throw new \InvalidArgumentException( 'Plugin artifact has too many files (' . count( $files ) . ').' );
		}
		if ( $total > self::MAX_TOTAL_BYTES ) {
			throw new \InvalidArgumentException( "Plugin artifact too large ({$total} bytes)." );
		}
		foreach ( $files as $path => $content ) {
			$path = (string) $path;
			if ( ! str_contains( $path, '/' ) && str_ends_with( $path, '.php' ) && preg_match( '/Plugin\s+Name\s*:/i', $content ) ) {
				return $files;
			}
		}
		throw new \InvalidArgumentException( "Plugin artifact needs a top-level .php file with a 'Plugin Name:' header." );
	}

	private static function validate_path( string $raw_path ): string {
		$path = str_replace( '\\', '/', trim( $raw_path, self::WHITESPACE ) );
		if ( '' === $path ) {
			throw new \InvalidArgumentException( 'Artifact file path is empty.' );
		}
		if ( str_starts_with( $path, '/' ) || preg_match( '/^[A-Za-z]:/', $path ) ) {
			throw new \InvalidArgumentException( "Artifact file path must be relative: {$raw_path}" );
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( in_array( $segment, array( '', '.', '..' ), true ) ) {
				throw new \InvalidArgumentException( "Artifact file path contains traversal: {$raw_path}" );
			}
			if ( ! preg_match( '/^[A-Za-z0-9._-]+$/', $segment ) ) {
				throw new \InvalidArgumentException( "Artifact file path contains invalid characters: {$raw_path}" );
			}
		}
		return $path;
	}
}
