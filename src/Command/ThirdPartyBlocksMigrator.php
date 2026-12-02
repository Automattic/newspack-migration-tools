<?php
/**
 * WP-CLI command converting third-party plugin blocks to core blocks.
 *
 * @package Newspack\MigrationTools
 */

namespace Newspack\MigrationTools\Command;

use Newspack\MigrationTools\Hooks\MemoryCleanupHook;
use Newspack\MigrationTools\Logic\GutenbergBlockGenerator;
use Newspack\MigrationTools\Logic\GutenbergBlockManipulator;
use Newspack\MigrationTools\Logic\Posts;
use Newspack\MigrationTools\Logic\ThirdPartyBlockConverters;
use Newspack\MigrationTools\Util\BatchLogic;
use Newspack\MigrationTools\Util\CsvWriter;
use Newspack\MigrationTools\Util\Log\MultiLog;
use WP_CLI;

/**
 * Converts the blocks of plugins that are not available on Newspack, in place, in every post type.
 *
 * Work is found from the content itself, so a re-run (or a run after posts are reimported) converts only what is left.
 */
class ThirdPartyBlocksMigrator implements WpCliCommandInterface {

	private const COMMAND = 'convert-third-party-blocks';

	/**
	 * Plugin keys accepted by --blocks, to the block name (or namespace ending with '/') they convert.
	 */
	private const PLUGIN_BLOCKS = [
		'icon-block'       => ThirdPartyBlockConverters::ICON_BLOCK_NAME,
		'flourish'         => ThirdPartyBlockConverters::FLOURISH_BLOCK_NAME,
		'meta-field-block' => ThirdPartyBlockConverters::META_FIELD_BLOCK_NAME,
		'adrotate'         => ThirdPartyBlockConverters::ADROTATE_NAMESPACE,
	];

	/**
	 * {@inheritDoc}
	 */
	public static function get_cli_commands(): array {
		return [
			[
				'newspack-migration-tools ' . self::COMMAND,
				[ __CLASS__, 'cmd_convert_third_party_blocks' ],
				[
					'shortdesc' => 'Convert third-party plugin blocks to core blocks, at any depth, in all post types (synced patterns included). Writes post_content only, without kses and without changing post_modified.',
					'longdesc'  => implode(
						"\n",
						[
							'Conversions:',
							'- icon-block (outermost/icon-block): HTML block with the saved SVG and the plugin styles inlined.',
							'- flourish (febb/flourish): HTML block with the standard Flourish embed code; wide/full alignment kept with a group.',
							'- meta-field-block (mfb/meta-field-block): paragraph (or heading) with the meta value. Kept inside Query Loops and for non-text fields.',
							'- adrotate (adrotate/*): removed.',
						]
					),
					'synopsis'  => [
						[
							'type'        => 'assoc',
							'name'        => 'blocks',
							'description' => 'Comma separated plugins to convert: ' . implode( ', ', array_keys( self::PLUGIN_BLOCKS ) ) . '.',
							'optional'    => false,
							'repeating'   => false,
						],
						[
							'type'        => 'assoc',
							'name'        => 'meta-fields-remove',
							'description' => 'Comma separated meta field names whose Meta Field Blocks are removed instead of converted, in any context.',
							'optional'    => true,
							'repeating'   => false,
						],
						[
							'type'        => 'assoc',
							'name'        => 'post-ids',
							'description' => 'Comma separated post IDs to process.',
							'optional'    => true,
							'repeating'   => false,
						],
						[
							'type'        => 'flag',
							'name'        => 'dry-run',
							'description' => 'Report what would change without writing to the database.',
							'optional'    => true,
							'repeating'   => false,
						],
						...BatchLogic::get_batch_args(),
					],
				],
			],
		];
	}

	/**
	 * Convert the blocks.
	 *
	 * @param array $pos_args   Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public static function cmd_convert_third_party_blocks( array $pos_args, array $assoc_args ): void {
		$dry_run = isset( $assoc_args['dry-run'] );
		$logger  = MultiLog::get_cli_and_file_logger( self::COMMAND );

		$plugins = array_filter( array_map( 'trim', explode( ',', $assoc_args['blocks'] ) ) );
		$unknown = array_diff( $plugins, array_keys( self::PLUGIN_BLOCKS ) );
		if ( $unknown || ! $plugins ) {
			WP_CLI::error( sprintf( 'Unknown --blocks value(s): %s. Use: %s.', implode( ', ', $unknown ), implode( ', ', array_keys( self::PLUGIN_BLOCKS ) ) ) );
		}
		$block_names      = array_values( array_intersect_key( self::PLUGIN_BLOCKS, array_flip( $plugins ) ) );
		$fields_to_remove = array_filter( array_map( 'trim', explode( ',', $assoc_args['meta-fields-remove'] ?? '' ) ) );

		$post_ids = self::get_post_ids( $block_names );
		if ( isset( $assoc_args['post-ids'] ) ) {
			$post_ids = array_values( array_intersect( $post_ids, wp_parse_id_list( $assoc_args['post-ids'] ) ) );
		}
		$batch    = BatchLogic::validate_and_get_batch_args( $assoc_args );
		$post_ids = array_slice( $post_ids, (int) $batch['start'] - 1, (int) $batch['total'] );
		$total    = count( $post_ids );

		$csv_path = sprintf( '%s-%s%s.csv', self::COMMAND, gmdate( 'Ymd-His' ), $dry_run ? '-dry-run' : '' );
		$csv      = new CsvWriter( $csv_path );
		$csv->set_header( [ 'post_id', 'post_type', 'block', 'action', 'detail' ] );

		$logger->info( sprintf( 'Processing %d posts%s.', $total, $dry_run ? ' (dry run)' : '' ) );

		$converters    = new ThirdPartyBlockConverters( new GutenbergBlockGenerator() );
		$action_counts = [];
		$posts_changed = 0;
		foreach ( $post_ids as $index => $post_id ) {
			$post   = get_post( $post_id );
			$blocks = parse_blocks( $post->post_content );
			$rows   = [];

			foreach ( $block_names as $block_name ) {
				$blocks = GutenbergBlockManipulator::replace_blocks_recursive(
					$blocks,
					$block_name,
					function ( array $block, array $ancestor_names ) use ( $converters, $post, $fields_to_remove, &$rows ): array {
						$note        = null;
						$replacement = match ( true ) {
							ThirdPartyBlockConverters::ICON_BLOCK_NAME === $block['blockName'] => $converters->convert_icon_block( $block, $note ),
							ThirdPartyBlockConverters::FLOURISH_BLOCK_NAME === $block['blockName'] => $converters->convert_flourish_block( $block, $note ),
							ThirdPartyBlockConverters::META_FIELD_BLOCK_NAME === $block['blockName'] => $converters->convert_meta_field_block( $block, $ancestor_names, $post->ID, $fields_to_remove, $note ),
							default => [],
						};
						$rows[] = [ $block['blockName'], self::get_action( $block, $replacement ), (string) $note ];

						return $replacement;
					}
				);
			}

			$new_content = serialize_blocks( $blocks );
			$changed     = $new_content !== $post->post_content;
			if ( $changed && ! $dry_run && ! Posts::update_post_content_unfiltered( $post->ID, $new_content ) ) {
				$rows = array_map( fn( array $row ) => [ $row[0], 'error', 'database write failed' ], $rows );
			} elseif ( $changed ) {
				++$posts_changed;
			}

			foreach ( $rows as [ $block_name, $action, $detail ] ) {
				$action_counts[ $action ] = ( $action_counts[ $action ] ?? 0 ) + 1;
				$csv->put( [ $post->ID, $post->post_type, $block_name, $action, $detail ] );
			}

			$logger->info(
				sprintf(
					'[Memory: %s] %d/%d post %d: %s',
					size_format( memory_get_usage( true ) ),
					$index + 1,
					$total,
					$post->ID,
					implode( ', ', array_map( fn( array $row ) => $row[0] . ' ' . $row[1], $rows ) )
				)
			);

			MemoryCleanupHook::cleanup( 1, $index + 1, 50 );
		}

		$csv->close();
		wp_cache_flush();

		foreach ( $action_counts as $action => $count ) {
			$logger->info( sprintf( 'Blocks %s: %d', $action, $count ) );
		}
		$logger->info( sprintf( 'Posts %s: %d', $dry_run ? 'to change' : 'changed', $posts_changed ) );
		WP_CLI::success( sprintf( 'Done. Audit log: %s', $csv_path ) );
	}

	/**
	 * Gets the posts whose content holds any of the blocks, in all post types except revisions.
	 *
	 * @param string[] $block_names Full block names, or namespaces ending with '/'.
	 *
	 * @return int[] Post IDs in ascending order.
	 */
	private static function get_post_ids( array $block_names ): array {
		global $wpdb;

		$likes = array_map( fn( string $name ) => '%' . $wpdb->esc_like( '<!-- wp:' . $name ) . '%', $block_names );
		$where = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_ids = $wpdb->get_col(
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where contains only generated placeholders; all values are prepared below.
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type <> 'revision'
				AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )
				AND ( $where )
				ORDER BY ID",
				$likes
			)
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		);

		return array_map( 'intval', $post_ids );
	}

	/**
	 * Names what a converter did with a block.
	 *
	 * @param array $block       Source block.
	 * @param array $replacement Replacement blocks.
	 *
	 * @return string converted, removed or kept.
	 */
	private static function get_action( array $block, array $replacement ): string {
		if ( [] === $replacement ) {
			return 'removed';
		}

		return [ $block ] === $replacement ? 'kept' : 'converted';
	}
}
