<?php
/**
 * Helper functions for manipulating Gutenberg block content.
 */

namespace Newspack\MigrationTools\Logic;

class GutenbergBlockManipulator {

	/**
	 * Removes ALL blocks with the given class from the content string.
	 *
	 * @param string $class_name class on block to remove.
	 * @param string $content content string.
	 *
	 * @return array blocks.
	 */
	public static function remove_blocks_with_class( string $class_name, string $content ): array {
		return self::find_blocks_without_class( $class_name, parse_blocks( $content ) );
	}

	/**
	 * Replaces ALL blocks with the given class with the block provided.
	 *
	 * @param string $class_name class on block to replace.
	 * @param string $content content string.
	 * @param array  $new_block block to replace with.
	 *
	 * @return array blocks.
	 */
	public static function replace_blocks_with_class( string $class_name, string $content, array $new_block ): array {
		return array_map(
			fn( $block ) => self::block_has_class( $block, $class_name ) ? $new_block : $block,
			parse_blocks( $content )
		);
	}

	/**
	 * Appends the given block to ALL blocks with the given class.
	 *
	 * @param string $class_name class on block to append to.
	 * @param string $content content string.
	 * @param array  $new_block block to append.
	 *
	 * @return array blocks.
	 */
	public static function prepend_block_to_blocks_with_class( string $class_name, string $content, array $new_block ): array {
		$blocks            = parse_blocks( $content );
		$blocks_with_class = self::find_blocks_with_class( $class_name, $blocks );
		if ( empty( $blocks_with_class ) ) {
			return $blocks;
		}

		foreach ( $blocks_with_class as $idx => $block ) {
			array_splice( $blocks, $idx, 0, [ $new_block ] );
		}

		return $blocks;
	}

	/**
	 * Find all blocks with the given class in the given array of blocks.
	 *
	 * @param string $class_name class on blocks to find.
	 * @param array  $blocks blocks to search through.
	 *
	 * @return array blocks.
	 */
	public static function find_blocks_with_class( string $class_name, array $blocks ): array {
		return array_filter(
			$blocks,
			fn( $block ) => self::block_has_class( $block, $class_name )
		);
	}

	/**
	 * Find all blocks without the given class in an array of blocks.
	 *
	 * @param string $class_name class on blocks to leave behind.
	 * @param array  $blocks blocks to search through.
	 *
	 * @return array blocks.
	 */
	public static function find_blocks_without_class( string $class_name, array $blocks ): array {
		return array_filter(
			$blocks,
			fn( $block ) => ! self::block_has_class( $block, $class_name )
		);
	}

	/**
	 * Replaces every block matching $block_name, at any depth, with the blocks returned by $callback.
	 *
	 * The callback's replacement blocks are not searched again, so a callback can keep the matched block.
	 *
	 * @param array    $blocks     Parsed blocks (parse_blocks() output).
	 * @param string   $block_name Full block name (e.g. 'core/image'), or a namespace ending with '/' (e.g. 'adrotate/') to match all its blocks.
	 * @param callable $callback   fn( array $block, string[] $ancestor_names ): array, returning 0..n replacement blocks. Return [ $block ] to keep the block.
	 * @param int      $replaced   Incremented for every matched block the callback did not keep unchanged.
	 *
	 * @return array Blocks, ready for serialize_blocks().
	 */
	public static function replace_blocks_recursive( array $blocks, string $block_name, callable $callback, int &$replaced = 0 ): array {
		return self::replace_blocks_in_list( $blocks, $block_name, $callback, $replaced, [] );
	}

	/**
	 * Finds every block matching $block_name, at any depth, including blocks nested in a match.
	 *
	 * @param array  $blocks     Parsed blocks (parse_blocks() output).
	 * @param string $block_name Full block name (e.g. 'core/image'), or a namespace ending with '/' (e.g. 'adrotate/') to match all its blocks.
	 *
	 * @return array[] In document order, each item: [ 'block' => array, 'ancestors' => string[] ] (outermost ancestor first).
	 */
	public static function find_blocks_recursive( array $blocks, string $block_name ): array {
		return self::find_blocks_in_list( $blocks, $block_name, [] );
	}

	/**
	 * Checks if a block has the given class.
	 *
	 * @param array  $block block to check.
	 * @param string $class_name class to check for.
	 *
	 * @return bool true if block has class, false otherwise.
	 */
	public static function block_has_class( array $block, string $class_name ): bool {
		return ! empty( $block['attrs']['className'] ) && preg_match( "/\b$class_name\b/", $block['attrs']['className'] );
	}

	/**
	 * Checks if a block matches a full block name or a namespace ending with '/'.
	 *
	 * @param array  $block      Parsed block.
	 * @param string $block_name Full block name, or a namespace ending with '/'.
	 *
	 * @return bool
	 */
	private static function block_name_matches( array $block, string $block_name ): bool {
		$name = (string) $block['blockName'];
		if ( str_ends_with( $block_name, '/' ) ) {
			return str_starts_with( $name, $block_name );
		}

		return $name === $block_name;
	}

	/**
	 * Replaces the matching blocks in a list of sibling blocks.
	 *
	 * @param array    $blocks         Sibling blocks.
	 * @param string   $block_name     See replace_blocks_recursive().
	 * @param callable $callback       See replace_blocks_recursive().
	 * @param int      $replaced       See replace_blocks_recursive().
	 * @param string[] $ancestor_names Names of the blocks containing the list, outermost first.
	 *
	 * @return array
	 */
	private static function replace_blocks_in_list( array $blocks, string $block_name, callable $callback, int &$replaced, array $ancestor_names ): array {
		$result = [];
		foreach ( $blocks as $block ) {
			array_push( $result, ...self::replace_blocks_in_block( $block, $block_name, $callback, $replaced, $ancestor_names ) );
		}

		return $result;
	}

	/**
	 * Replaces one block if it matches, otherwise the matching blocks inside it.
	 *
	 * The i-th null in a parent's innerContent is where its i-th inner block is serialized, so a child replaced by
	 * N blocks gets N null placeholders.
	 *
	 * @param array    $block          Parsed block.
	 * @param string   $block_name     See replace_blocks_recursive().
	 * @param callable $callback       See replace_blocks_recursive().
	 * @param int      $replaced       See replace_blocks_recursive().
	 * @param string[] $ancestor_names Names of the blocks containing this block, outermost first.
	 *
	 * @return array List of 0..n blocks.
	 */
	private static function replace_blocks_in_block( array $block, string $block_name, callable $callback, int &$replaced, array $ancestor_names ): array {
		if ( self::block_name_matches( $block, $block_name ) ) {
			$replacement = $callback( $block, $ancestor_names );
			if ( [ $block ] !== $replacement ) {
				++$replaced;
			}

			return $replacement;
		}

		if ( empty( $block['innerBlocks'] ) ) {
			return [ $block ];
		}

		$child_ancestor_names = [ ...$ancestor_names, (string) $block['blockName'] ];
		$inner_blocks         = [];
		$inner_content        = [];
		$child_index          = 0;
		foreach ( $block['innerContent'] as $chunk ) {
			if ( null !== $chunk ) {
				$inner_content[] = $chunk;
				continue;
			}

			$children = self::replace_blocks_in_block( $block['innerBlocks'][ $child_index ], $block_name, $callback, $replaced, $child_ancestor_names );
			++$child_index;
			foreach ( $children as $child ) {
				$inner_blocks[]  = $child;
				$inner_content[] = null;
			}
		}

		$block['innerBlocks']  = $inner_blocks;
		$block['innerContent'] = $inner_content;

		return [ $block ];
	}

	/**
	 * Finds the matching blocks in a list of sibling blocks and their descendants.
	 *
	 * @param array    $blocks         Sibling blocks.
	 * @param string   $block_name     See find_blocks_recursive().
	 * @param string[] $ancestor_names Names of the blocks containing the list, outermost first.
	 *
	 * @return array[] See find_blocks_recursive().
	 */
	private static function find_blocks_in_list( array $blocks, string $block_name, array $ancestor_names ): array {
		$found = [];
		foreach ( $blocks as $block ) {
			if ( self::block_name_matches( $block, $block_name ) ) {
				$found[] = [
					'block'     => $block,
					'ancestors' => $ancestor_names,
				];
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				array_push( $found, ...self::find_blocks_in_list( $block['innerBlocks'], $block_name, [ ...$ancestor_names, (string) $block['blockName'] ] ) );
			}
		}

		return $found;
	}
}
