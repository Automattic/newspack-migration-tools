<?php

namespace Newspack\MigrationTools\Tests\Logic;

use Newspack\MigrationTools\Logic\GutenbergBlockGenerator;
use WP_UnitTestCase;

class GutenbergBlockGeneratorSlideshowTest extends WP_UnitTestCase {

	private function create_image( string $title, string $excerpt, string $alt ): int {
		$attachment_id = self::factory()->attachment->create_object(
			[
				'file'           => 'slide.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => $title,
				'post_excerpt'   => $excerpt,
			]
		);
		if ( '' !== $alt ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
		}

		return $attachment_id;
	}

	public function test_alt_comes_from_alt_text_and_title_is_never_a_caption(): void {
		$attachment_id = $this->create_image( 'FFP.slides.1.1-jpg', '', 'A farmer in a field' );

		$block = ( new GutenbergBlockGenerator() )->get_jetpack_slideshow( [ $attachment_id ] );

		$this->assertStringContainsString( 'alt="A farmer in a field"', $block['innerHTML'] );
		$this->assertStringNotContainsString( 'FFP.slides.1.1-jpg', $block['innerHTML'] );
		$this->assertStringNotContainsString( '<figcaption', $block['innerHTML'] );
	}

	public function test_caption_priority_is_custom_then_excerpt(): void {
		$with_excerpt = $this->create_image( 'title-a', 'Excerpt caption', '' );
		$with_custom  = $this->create_image( 'title-b', 'Ignored excerpt', '' );

		$block = ( new GutenbergBlockGenerator() )->get_jetpack_slideshow( [ $with_excerpt, $with_custom ], 'slide', false, 'large', [ $with_custom => 'Custom caption' ] );

		$this->assertStringContainsString( 'Excerpt caption</figcaption>', $block['innerHTML'] );
		$this->assertStringContainsString( 'Custom caption</figcaption>', $block['innerHTML'] );
		$this->assertStringNotContainsString( 'Ignored excerpt', $block['innerHTML'] );
		$this->assertStringContainsString( 'alt=""', $block['innerHTML'] );
	}
}
