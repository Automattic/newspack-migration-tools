<?php

namespace Newspack\MigrationTools\Tests\Logic;

use Newspack\MigrationTools\Logic\GutenbergBlockManipulator;
use WP_UnitTestCase;

class GutenbergBlockManipulatorTest extends WP_UnitTestCase {

	private const NESTED_CONTENT = '<!-- wp:group -->
<div class="wp-block-group"><!-- wp:paragraph -->
<p>Before</p>
<!-- /wp:paragraph -->

<!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:test/target {"n":1} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:paragraph -->
<p>After</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->';

	private function get_paragraph( string $text ): array {
		$html = '<p>' . $text . '</p>';

		return [
			'blockName'    => 'core/paragraph',
			'attrs'        => [],
			'innerBlocks'  => [],
			'innerHTML'    => $html,
			'innerContent' => [ $html ],
		];
	}

	public function test_replace_top_level_block(): void {
		$content  = "<!-- wp:test/target /-->\n\n<!-- wp:paragraph -->\n<p>Kept</p>\n<!-- /wp:paragraph -->";
		$replaced = 0;
		$blocks   = GutenbergBlockManipulator::replace_blocks_recursive(
			parse_blocks( $content ),
			'test/target',
			fn() => [ $this->get_paragraph( 'New' ) ],
			$replaced
		);

		$output = serialize_blocks( $blocks );
		$this->assertSame( 1, $replaced );
		$this->assertStringNotContainsString( 'test/target', $output );
		$this->assertStringContainsString( '<p>New</p>', $output );
		$this->assertStringContainsString( '<p>Kept</p>', $output );
	}

	public function test_replace_nested_block_one_to_one(): void {
		$ancestors = null;
		$blocks    = GutenbergBlockManipulator::replace_blocks_recursive(
			parse_blocks( self::NESTED_CONTENT ),
			'test/target',
			function ( array $block, array $ancestor_names ) use ( &$ancestors ) {
				$ancestors = $ancestor_names;

				return [ $this->get_paragraph( 'New' ) ];
			}
		);

		$this->assertSame( [ 'core/group', 'core/columns', 'core/column' ], $ancestors );
		$reparsed = parse_blocks( serialize_blocks( $blocks ) );
		$column   = $reparsed[0]['innerBlocks'][1]['innerBlocks'][0];
		$this->assertCount( 1, $column['innerBlocks'] );
		$this->assertSame( 'core/paragraph', $column['innerBlocks'][0]['blockName'] );
		$this->assertCount( 3, $reparsed[0]['innerBlocks'] );
	}

	public function test_replace_nested_block_one_to_zero(): void {
		$replaced = 0;
		$blocks   = GutenbergBlockManipulator::replace_blocks_recursive( parse_blocks( self::NESTED_CONTENT ), 'test/target', fn() => [], $replaced );

		$output   = serialize_blocks( $blocks );
		$reparsed = parse_blocks( $output );
		$this->assertSame( 1, $replaced );
		$this->assertStringNotContainsString( 'test/target', $output );
		$this->assertSame( [], $reparsed[0]['innerBlocks'][1]['innerBlocks'][0]['innerBlocks'] );
		$this->assertStringContainsString( '<p>After</p>', $output );
	}

	public function test_replace_nested_block_one_to_two(): void {
		$blocks = GutenbergBlockManipulator::replace_blocks_recursive(
			parse_blocks( self::NESTED_CONTENT ),
			'test/target',
			fn() => [ $this->get_paragraph( 'First' ), $this->get_paragraph( 'Second' ) ]
		);

		$reparsed = parse_blocks( serialize_blocks( $blocks ) );
		$column   = $reparsed[0]['innerBlocks'][1]['innerBlocks'][0];
		$this->assertCount( 2, $column['innerBlocks'] );
		$this->assertSame( '<p>First</p>', $column['innerBlocks'][0]['innerHTML'] );
		$this->assertSame( '<p>Second</p>', $column['innerBlocks'][1]['innerHTML'] );
		$this->assertCount( 2, array_filter( $column['innerContent'], 'is_null' ) );
	}

	public function test_keeping_blocks_round_trips_byte_identical(): void {
		$replaced = 0;
		$blocks   = GutenbergBlockManipulator::replace_blocks_recursive( parse_blocks( self::NESTED_CONTENT ), 'core/paragraph', fn( array $block ) => [ $block ], $replaced );

		$this->assertSame( 0, $replaced );
		$this->assertSame( self::NESTED_CONTENT, serialize_blocks( $blocks ) );
	}

	public function test_namespace_matches_every_block_in_it(): void {
		$content = '<!-- wp:test/one /--><!-- wp:group --><div class="wp-block-group"><!-- wp:test/two /--></div><!-- /wp:group --><!-- wp:testing/other /-->';

		$found = GutenbergBlockManipulator::find_blocks_recursive( parse_blocks( $content ), 'test/' );

		$this->assertSame( [ 'test/one', 'test/two' ], array_map( fn( array $item ) => $item['block']['blockName'], $found ) );
		$this->assertSame( [ [], [ 'core/group' ] ], array_column( $found, 'ancestors' ) );
	}

	public function test_find_includes_blocks_nested_in_a_match(): void {
		$content = '<!-- wp:group --><div class="wp-block-group"><!-- wp:group --><div class="wp-block-group"></div><!-- /wp:group --></div><!-- /wp:group -->';

		$found = GutenbergBlockManipulator::find_blocks_recursive( parse_blocks( $content ), 'core/group' );

		$this->assertCount( 2, $found );
		$this->assertSame( [ 'core/group' ], $found[1]['ancestors'] );
	}
}
