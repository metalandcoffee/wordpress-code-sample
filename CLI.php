<?php
/**
 * CLI script to insert posts with Gutenberg blocks.
 * 
 * Though I've written many CLI scripts on the job, those are NDA so
 * I wrote this one for practice. This pulls in a JSON file of cities and
 * inserts them as posts with Gutenberg blocks. This code snippet showcases
 * sanitization, validation, translations,memory management, and error handling.
 */

namespace CountryCard\Modules;

use CountryCard\Interfaces\Module;
use const CountryCard\MAIN_DIR;

/**
 * CLI module
 */
final class CLI implements Module {

	/**
	 * Batch size.
	 *
	 * @var int
	 */
	const BATCH_SIZE = 50;

	/**
	 * Category slug.
	 *
	 * @var string
	 */
	const CAT_SLUG = 'cities';

	/**
	 * Register hooks
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'country-card insert-posts', [ get_class(), 'handle_cli_request' ] );
		}
	}

	/**
	 * Insert posts with Gutenberg blocks
	 *
	 * ## EXAMPLES
	 *
	 *     # Insert posts.
	 *     $ wp country-card insert-posts
	 *
	 * @throws \Exception Exception thrown if getting cities data fails.
	 *
	 * @return void
	 */
	public static function handle_cli_request(): void {
		/** @var null|array<array{countryCode?: string, countryName?: string, cities?: array<array{name?: string, population?: int}>}> $data */
		$data = wp_json_file_decode( MAIN_DIR . '/assets/cities.json', [ 'associative' => true ] );

		if ( null === $data ) {
			\WP_CLI::error( 'Couldn\'t parse cities.json file.' );
			return;
		}

		$category_id = get_cat_ID( self::CAT_SLUG );
		if ( 0 === $category_id ) {
			$category_id = wp_insert_category(
				[
					'cat_name'          => __( 'Cities', 'country-card' ),
					'category_nicename' => self::CAT_SLUG,
				],
				true
			);

			if ( is_wp_error( $category_id ) ) {
				\WP_CLI::error(
					sprintf(
						'Couldn\'t insert "cities" category, reason: %s',
						$category_id->get_error_message()
					)
				);

				return;
			}
		}

		/** @var array{countryCode?: string, countryName?: string, cities?: array<array{name?: string, population?: int}>} $country */
		foreach ( $data as $country ) {
			if ( ! self::is_valid_country_data( $country ) ) {
				continue;
			}
			list( $cities, $country_code, $country_name, $country_slug ) = self::sanitize_country_data( $country );

			\WP_CLI::log(
				sprintf( 'Inserting %d cities from %s', count( $cities ), $country_name )
			);

			$current_batch = [];

			// Process cities in batches.
			foreach ( $cities as $city ) {
				$current_batch[] = [
					$city,
					$country_code,
					$country_name,
					$country_slug,
				];

				if ( count( $current_batch ) >= self::BATCH_SIZE || end( $cities ) === $city ) {
					self::create_city_posts( $current_batch, $category_id );
					$current_batch = [];
				}
			}
		}
	}

	/**
	 * Check if the given country data is a valid.
	 *
	 * @param array $country The data to check.
	 * @return bool True if the data is a valid country, false otherwise.
	 */
	private static function is_valid_country_data( array $country ): bool {
		return is_array( $country )
			&& ! empty( $country['countryCode'] )
			&& ! empty( $country['countryName'] )
			&& isset( $country['cities'] )
			&& is_array( $country['cities'] );
	}

	/**
	 * Sanitize the given country data.
	 *
	 * @param array $country The data to sanitize.
	 * @return array The sanitized data.
	 */
	private static function sanitize_country_data( array $country ): array {
		return [
			$country['cities'],
			sanitize_text_field( $country['countryCode'] ),
			sanitize_text_field( $country['countryName'] ),
			sanitize_title( $country['countryName'] ),
		];
	}

	/**
	 * Create city posts.
	 *
	 * @param array $cities      The cities to create posts for.
	 * @param int   $category_id The ID of the category to assign to the posts.
	 * @return void
	 */
	private static function create_city_posts( array $cities, int $category_id ): void {
		foreach ( $cities as $city_data ) {
			list( $city, $country_code, $country_name, $country_slug ) = $city_data;
			$population       = isset( $city['population'] ) ? absint( $city['population'] ) : 0;
			$population_range = $population >= 1000000 ? '1m+' : '100k+';
			$city_name        = isset( $city['name'] ) ? sanitize_text_field( $city['name'] ) : '';
			$meta_tags        = [
				'country_name'                               => $country_name,
				'country_code'                               => $country_code,
				'population_range'                           => $population_range,
				'combined_country_code_and_population_range' => sprintf( '%s_%s', $country_code, $population_range ),
			];

			$content = [
				'population'   => sprintf(
					// Translators: %1$s city name, %2$s city population.
					__( 'Population of %1$s: %2$s', 'country-card' ),
					$city_name,
					$population > 0 ? (string) $population : __( 'unknown', 'country-card' ),
				),
				'other_cities' => sprintf(
					// Translators: %s country name.
					__( 'See <a href="/tag/%s">other cities in this country</a>.', 'country-card' ),
					$country_slug,
				),
			];

			$post_id = wp_insert_post(
				[
					'post_title'    => $city_name,
					'post_status'   => 'publish',
					'post_excerpt'  => $content['population'],
					'post_content'  => sprintf(
						'<!-- wp:paragraph --><p>%1$s</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>%2$s</p><!-- /wp:paragraph -->',
						$content['population'],
						$content['other_cities'],
					),
					'post_category' => [ $category_id ],
					'meta_input'    => $meta_tags,
					'tags_input'    => [
						$country_name,
					],
				]
			);

			if ( is_wp_error( $post_id ) ) {
				\WP_CLI::error(
					sprintf(
						'Couldn\'t create %s post, reason: %s',
						$city_name,
						$post_id->get_error_message()
					)
				);
			}
		}
	}
}
