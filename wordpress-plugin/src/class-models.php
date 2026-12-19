<?php
/**
 * Text models offered by the site's connected AI providers.
 *
 * @package WPBench\Plugin
 */

declare(strict_types=1);

namespace WPBench\Plugin;

use WordPress\AiClient\AiClient;

class Models {

	private const SELECTED_META = 'wp_bench_selected_models';

	/**
	 * Models the current user last chose to benchmark. May include models
	 * that are not offered right now, such as while a provider is offline.
	 *
	 * @return list<array{provider: string, id: string}>
	 */
	public static function selected(): array {
		$selected = get_user_meta( get_current_user_id(), self::SELECTED_META, true );
		return is_array( $selected ) ? $selected : array();
	}

	/**
	 * @param list<array{provider: string, id: string}> $models Chosen models.
	 */
	public static function save_selected( array $models ): void {
		update_user_meta( get_current_user_id(), self::SELECTED_META, wp_slash( $models ) );
	}

	/**
	 * List providers with their text models. Never includes credentials.
	 *
	 * @return list<array{id: string, name: string, models: list<array{id: string, name: string}>, error: ?string}>
	 */
	public static function all(): array {
		if ( ! wp_supports_ai() ) {
			return array();
		}
		$registry  = AiClient::defaultRegistry();
		$providers = array();
		foreach ( $registry->getRegisteredProviderIds() as $id ) {
			$provider = array(
				'id'     => $id,
				'name'   => $id,
				'models' => array(),
				'error'  => null,
			);
			// One broken provider must not hide the others.
			try {
				$class            = $registry->getProviderClassName( $id );
				$provider['name'] = $class::metadata()->getName();
				if ( ! $registry->isProviderConfigured( $id ) ) {
					continue;
				}
				foreach ( $class::modelMetadataDirectory()->listModelMetadata() as $model ) {
					foreach ( $model->getSupportedCapabilities() as $capability ) {
						if ( $capability->isTextGeneration() ) {
							$provider['models'][] = array(
								'id'   => $model->getId(),
								'name' => $model->getName(),
							);
							break;
						}
					}
				}
			} catch ( \Throwable $error ) {
				$provider['error'] = $error->getMessage();
			}
			$providers[] = $provider;
		}
		return $providers;
	}
}
