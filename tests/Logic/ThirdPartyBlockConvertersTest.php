<?php

namespace Newspack\MigrationTools\Tests\Logic;

use Newspack\MigrationTools\Logic\GutenbergBlockGenerator;
use Newspack\MigrationTools\Logic\ThirdPartyBlockConverters;
use WP_UnitTestCase;

class ThirdPartyBlockConvertersTest extends WP_UnitTestCase {

	private ThirdPartyBlockConverters $converters;

	public function set_up() {
		parent::set_up();
		$this->converters = new ThirdPartyBlockConverters( new GutenbergBlockGenerator() );
	}

	private function parse_one( string $content ): array {
		return array_values( array_filter( parse_blocks( $content ), fn( array $block ) => null !== $block['blockName'] ) )[0];
	}

	public function test_icon_block_becomes_html_with_inlined_plugin_styles(): void {
		$block = $this->parse_one(
			'<!-- wp:outermost/icon-block {"iconName":"wordpress-check","itemsJustification":"left","iconColor":"yellow","iconColorValue":"#ffe222","width":"30px","style":{"layout":{"selfStretch":"fixed","flexSize":"30px"}}} -->
<div class="wp-block-outermost-icon-block items-justified-left"><div class="icon-container has-icon-color has-yellow-color" style="color:#ffe222;width:30px;transform:rotate(0deg) scaleX(1) scaleY(1)"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M16.7 7.1z"></path></svg></div></div>
<!-- /wp:outermost/icon-block -->'
		);

		$result = $this->converters->convert_icon_block( $block );

		$this->assertCount( 1, $result );
		$this->assertSame( 'core/html', $result[0]['blockName'] );
		$html = $result[0]['innerHTML'];
		$this->assertStringContainsString( 'style="display:flex;line-height:0;justify-content:flex-start;flex-basis:30px;box-sizing:border-box"', $html );
		$this->assertStringContainsString( 'style="color:#ffe222;width:30px;box-sizing:border-box"', $html );
		$this->assertStringContainsString( '<svg style="width:100%;height:100%;fill:currentColor"', $html );
		$this->assertStringContainsString( '<path d="M16.7 7.1z"></path>', $html );
	}

	public function test_icon_without_color_gets_no_fill(): void {
		$block = $this->parse_one(
			'<!-- wp:outermost/icon-block {"width":"30px"} -->
<div class="wp-block-outermost-icon-block"><div class="icon-container" style="width:30px;transform:rotate(90deg) scaleX(1) scaleY(1)"><svg viewBox="0 0 24 24"><path d="M1z"></path></svg></div></div>
<!-- /wp:outermost/icon-block -->'
		);

		$html = $this->converters->convert_icon_block( $block )[0]['innerHTML'];

		$this->assertStringContainsString( '<svg style="width:100%;height:100%"', $html );
		$this->assertStringContainsString( 'transform:rotate(90deg) scaleX(1) scaleY(1)', $html );
	}

	public function test_icon_block_without_markup_is_kept(): void {
		$block = $this->parse_one( '<!-- wp:outermost/icon-block /-->' );
		$note  = null;

		$this->assertSame( [ $block ], $this->converters->convert_icon_block( $block, $note ) );
		$this->assertSame( 'empty icon markup', $note );
	}

	public function test_flourish_block_becomes_embed_code(): void {
		$block = $this->parse_one( '<!-- wp:febb/flourish {"rawInput":"30000479","dataSrc":"visualisation/30000479"} /-->' );

		$result = $this->converters->convert_flourish_block( $block );

		$this->assertSame( 'core/html', $result[0]['blockName'] );
		$this->assertStringStartsWith( '<div class="flourish-embed flourish-chart" data-src="visualisation/30000479"><script src="https://public.flourish.studio/resources/embed.js"></script>', $result[0]['innerHTML'] );
	}

	public function test_flourish_source_falls_back_to_raw_input_and_keeps_full_alignment(): void {
		$block = $this->parse_one( '<!-- wp:febb/flourish {"rawInput":"https://public.flourish.studio/story/123456/","dataSrc":"","align":"full"} /-->' );

		$result = $this->converters->convert_flourish_block( $block );

		$this->assertSame( 'core/group', $result[0]['blockName'] );
		$this->assertSame( 'full', $result[0]['attrs']['align'] );
		$this->assertStringContainsString( '<div class="wp-block-group alignfull"><!-- wp:html --><div class="flourish-embed" data-src="story/123456">', serialize_blocks( $result ) );
	}

	public function test_flourish_without_source_is_removed(): void {
		$note = null;

		$this->assertSame( [], $this->converters->convert_flourish_block( $this->parse_one( '<!-- wp:febb/flourish {"rawInput":"abc"} /-->' ), $note ) );
		$this->assertNotNull( $note );
	}

	public function test_meta_field_block_becomes_paragraph_with_value(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'story_label', 'REFUGE AT RISK' );
		$block = $this->parse_one( '<!-- wp:mfb/meta-field-block {"fieldType":"acf","fieldName":"story_label","hideEmpty":true,"style":{"elements":{"link":{"color":{"text":"var:preset|color|light-blue"}}},"typography":{"fontSize":"20px","fontStyle":"normal","fontWeight":"800"}},"textColor":"light-blue"} /-->' );

		$result = $this->converters->convert_meta_field_block( $block, [ 'core/group' ], $post_id );

		$this->assertSame( 'core/paragraph', $result[0]['blockName'] );
		$this->assertSame( '<p class="has-light-blue-color has-text-color has-link-color" style="font-size:20px;font-style:normal;font-weight:800">REFUGE AT RISK</p>', $result[0]['innerHTML'] );
		$this->assertSame( 'light-blue', $result[0]['attrs']['textColor'] );
	}

	public function test_meta_field_block_in_query_loop_is_kept_unless_removed(): void {
		$block = $this->parse_one( '<!-- wp:mfb/meta-field-block {"fieldType":"acf","fieldName":"sponsor_name"} /-->' );
		$loop  = [ 'core/query', 'core/post-template', 'core/group' ];

		$this->assertSame( [ $block ], $this->converters->convert_meta_field_block( $block, $loop, 1 ) );
		$this->assertSame( [], $this->converters->convert_meta_field_block( $block, $loop, 1, [ 'sponsor_name' ] ) );
	}

	public function test_meta_field_block_with_empty_hidden_value_is_removed(): void {
		$post_id = self::factory()->post->create();
		$block   = $this->parse_one( '<!-- wp:mfb/meta-field-block {"fieldType":"meta","fieldName":"missing","hideEmpty":true} /-->' );

		$this->assertSame( [], $this->converters->convert_meta_field_block( $block, [], $post_id ) );
	}

	public function test_meta_field_block_for_image_field_is_kept(): void {
		$block = $this->parse_one( '<!-- wp:mfb/meta-field-block {"fieldType":"acf","fieldName":"photo","fieldSettings":{"type":"image"}} /-->' );

		$this->assertSame( [ $block ], $this->converters->convert_meta_field_block( $block, [], 1 ) );
	}
}
