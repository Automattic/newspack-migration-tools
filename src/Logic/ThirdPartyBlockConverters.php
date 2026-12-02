<?php
/**
 * Converters from third-party plugin blocks to core blocks.
 *
 * @package Newspack\MigrationTools
 */

namespace Newspack\MigrationTools\Logic;

use WP_HTML_Tag_Processor;

/**
 * Converts blocks of plugins that are not available on Newspack into core blocks.
 *
 * Every converter takes a parsed block and returns its replacement as a list of 0..n blocks, the callback contract of
 * GutenbergBlockManipulator::replace_blocks_recursive(). Returning [ $block ] keeps the block. When a block is kept or
 * removed for a reason the caller can't see from the result, $note says why. Converters never write to the database.
 */
class ThirdPartyBlockConverters {

	public const ICON_BLOCK_NAME       = 'outermost/icon-block';
	public const FLOURISH_BLOCK_NAME   = 'febb/flourish';
	public const META_FIELD_BLOCK_NAME = 'mfb/meta-field-block';
	public const ADROTATE_NAMESPACE    = 'adrotate/';

	private const FLOURISH_EMBED_SCRIPT = 'https://public.flourish.studio/resources/embed.js';

	/**
	 * ACF field types whose stored value is the text to show. Other types store IDs or serialized data.
	 */
	private const META_FIELD_TEXT_ACF_TYPES = [ 'text', 'textarea', 'wysiwyg', 'number', 'email', 'url', 'range', 'select', 'radio', 'button_group' ];

	/**
	 * ACF field types whose value is HTML.
	 */
	private const META_FIELD_HTML_ACF_TYPES = [ 'textarea', 'wysiwyg' ];

	/**
	 * Icon Block's `itemsJustification` values to CSS `justify-content`.
	 */
	private const ICON_JUSTIFICATION = [
		'left'          => 'flex-start',
		'center'        => 'center',
		'right'         => 'flex-end',
		'space-between' => 'space-between',
	];

	/**
	 * The transform Icon Block saves when the icon is neither rotated nor flipped.
	 */
	private const ICON_NO_OP_TRANSFORM = 'transform:rotate(0deg) scaleX(1) scaleY(1)';

	/**
	 * Block generator.
	 *
	 * @var GutenbergBlockGenerator
	 */
	private GutenbergBlockGenerator $block_generator;

	/**
	 * Constructor.
	 *
	 * @param GutenbergBlockGenerator $block_generator Block generator.
	 */
	public function __construct( GutenbergBlockGenerator $block_generator ) {
		$this->block_generator = $block_generator;
	}

	/**
	 * Converts an Icon Block (`outermost/icon-block`) to a core HTML block holding the same SVG markup.
	 *
	 * The plugin saves the SVG inline, so the saved markup is kept. The plugin's stylesheet is gone after the
	 * conversion, so the styles it applied are added inline.
	 *
	 * @param array       $block Parsed block.
	 * @param string|null $note  Set when the block is kept.
	 *
	 * @return array Replacement blocks.
	 */
	public function convert_icon_block( array $block, ?string &$note = null ): array {
		$html = trim( $block['innerHTML'] );
		if ( '' === $html ) {
			$note = 'empty icon markup';

			return [ $block ];
		}

		$attrs     = $block['attrs'];
		$processor = new WP_HTML_Tag_Processor( $html );

		if ( ! $processor->next_tag( [ 'class_name' => 'wp-block-outermost-icon-block' ] ) ) {
			$note = 'no icon wrapper in the markup';

			return [ $block ];
		}
		$wrapper_has_color = (bool) $processor->has_class( 'has-icon-color' );
		$wrapper_no_fill   = (bool) $processor->has_class( 'has-no-icon-fill-color' );
		$processor->set_attribute(
			'style',
			self::merge_inline_style( $processor->get_attribute( 'style' ), self::get_icon_wrapper_declarations( $attrs ) )
		);

		if ( ! $processor->next_tag( [ 'class_name' => 'icon-container' ] ) ) {
			$note = 'no icon container in the markup';

			return [ $block ];
		}
		$has_fill = ( $wrapper_has_color || $processor->has_class( 'has-icon-color' ) )
			&& ! ( $wrapper_no_fill || $processor->has_class( 'has-no-icon-fill-color' ) );
		$processor->set_attribute(
			'style',
			self::merge_inline_style( $processor->get_attribute( 'style' ), [ 'box-sizing' => 'border-box' ], [ self::ICON_NO_OP_TRANSFORM ] )
		);

		if ( $processor->next_tag( 'svg' ) ) {
			$svg_declarations = [
				'width'  => '100%',
				'height' => '100%',
			];
			if ( $has_fill ) {
				$svg_declarations['fill'] = 'currentColor';
			}
			$processor->set_attribute( 'style', self::merge_inline_style( $processor->get_attribute( 'style' ), $svg_declarations ) );
		}

		return [ $this->block_generator->get_html( $processor->get_updated_html() ) ];
	}

	/**
	 * Converts a Flourish Embed Block (`febb/flourish`) to Flourish's standard embed code in a core HTML block.
	 *
	 * Wide and full alignment is kept by wrapping the HTML block in an aligned group.
	 *
	 * @param array       $block Parsed block.
	 * @param string|null $note  Set when the block is removed.
	 *
	 * @return array Replacement blocks.
	 */
	public function convert_flourish_block( array $block, ?string &$note = null ): array {
		$data_src = self::get_flourish_data_src( $block['attrs'] );
		if ( null === $data_src ) {
			// The plugin renders nothing without a valid source.
			$note = 'no valid Flourish source';

			return [];
		}

		$is_story   = str_starts_with( $data_src, 'story/' );
		$html       = sprintf(
			'<div class="%1$s" data-src="%2$s"><script src="%3$s"></script><noscript><img src="%4$s" width="100%%" alt="%5$s" /></noscript></div>',
			$is_story ? 'flourish-embed' : 'flourish-embed flourish-chart',
			esc_attr( $data_src ),
			esc_url( self::FLOURISH_EMBED_SCRIPT ),
			esc_url( 'https://public.flourish.studio/' . $data_src . '/thumbnail' ),
			$is_story ? 'story visualization' : 'chart visualization'
		);
		$html_block = $this->block_generator->get_html( $html );

		$align = $block['attrs']['align'] ?? '';
		if ( in_array( $align, [ 'wide', 'full' ], true ) ) {
			return [ self::get_aligned_group( $html_block, $align ) ];
		}

		return [ $html_block ];
	}

	/**
	 * Converts a Meta Field Block (`mfb/meta-field-block`) to a static paragraph or heading with the field's value.
	 *
	 * Inside a Query Loop the value differs per listed post and can't be frozen, so the block is kept there.
	 * Only fields holding text are converted; fields storing IDs or serialized data are kept.
	 *
	 * @param array       $block            Parsed block.
	 * @param string[]    $ancestor_names   Names of the blocks containing it, outermost first.
	 * @param int         $post_id          ID of the post whose content holds the block.
	 * @param string[]    $fields_to_remove Field names whose blocks are removed in any context.
	 * @param string|null $note             Set when the block is kept or removed.
	 *
	 * @return array Replacement blocks.
	 */
	public function convert_meta_field_block( array $block, array $ancestor_names, int $post_id, array $fields_to_remove = [], ?string &$note = null ): array {
		$attrs      = $block['attrs'];
		$field_name = (string) ( $attrs['fieldName'] ?? '' );

		if ( in_array( $field_name, $fields_to_remove, true ) ) {
			$note = sprintf( 'field "%s" removed by request', $field_name );

			return [];
		}
		if ( array_intersect( [ 'core/query', 'core/post-template' ], $ancestor_names ) ) {
			$note = sprintf( 'field "%s" inside a Query Loop', $field_name );

			return [ $block ];
		}
		if ( '' === $field_name ) {
			$note = 'no field name';

			return [ $block ];
		}

		$acf_type = $attrs['fieldSettings']['type'] ?? null;
		if ( 'acf' === ( $attrs['fieldType'] ?? 'meta' ) && null !== $acf_type && ! in_array( $acf_type, self::META_FIELD_TEXT_ACF_TYPES, true ) ) {
			$note = sprintf( 'field "%s" has the unsupported ACF type "%s"', $field_name, $acf_type );

			return [ $block ];
		}

		// ACF stores simple fields as plain post meta, so ACF doesn't need to be active.
		$value = get_post_meta( $post_id, $field_name, true );
		if ( ! is_scalar( $value ) ) {
			$note = sprintf( 'field "%s" holds a non-scalar value', $field_name );

			return [ $block ];
		}

		$value = trim( (string) $value );
		if ( '' === $value && empty( $attrs['hideEmpty'] ) ) {
			$value = trim( (string) ( $attrs['emptyMessage'] ?? '' ) );
		}
		if ( '' === $value ) {
			$note = sprintf( 'field "%s" is empty', $field_name );

			return [];
		}

		$value_html = in_array( $acf_type, self::META_FIELD_HTML_ACF_TYPES, true ) ? wp_kses_post( $value ) : esc_html( $value );
		$parts      = array_filter(
			[
				wp_kses_post( (string) ( $attrs['prefix'] ?? '' ) ),
				$value_html,
				wp_kses_post( (string) ( $attrs['suffix'] ?? '' ) ),
			],
			fn( string $part ) => '' !== trim( $part )
		);

		return [ self::get_text_block( implode( ' ', $parts ), (string) ( $attrs['tagName'] ?? 'div' ), $attrs ) ];
	}

	/**
	 * Gets the Flourish source (`visualisation/<id>` or `story/<id>`) the same way the plugin derives it.
	 *
	 * @param array $attrs Flourish block attributes.
	 *
	 * @return string|null The source, or null if none can be derived.
	 */
	private static function get_flourish_data_src( array $attrs ): ?string {
		$data_src = trim( (string) ( $attrs['dataSrc'] ?? '' ) );
		// The exact shapes the plugin renders: "visualisation/123" or "story/123".
		if ( preg_match( '#^(visualisation|story)/\d+$#', $data_src ) ) {
			return $data_src;
		}

		$raw_input = (string) ( $attrs['rawInput'] ?? '' );
		// A pasted URL or embed code containing "visualisation/123" or "story/123".
		if ( preg_match( '#(?<type>visualisation|story)/(?<id>\d+)#', $raw_input, $matches ) ) {
			return $matches['type'] . '/' . $matches['id'];
		}
		// A bare ID: a run of at least 4 digits.
		if ( preg_match( '#(?<id>\d{4,})#', $raw_input, $matches ) ) {
			return 'visualisation/' . $matches['id'];
		}

		return null;
	}

	/**
	 * Gets the CSS the Icon Block stylesheet and the block's layout support applied to the icon wrapper.
	 *
	 * @param array $attrs Icon block attributes.
	 *
	 * @return array<string, string> CSS property => value.
	 */
	private static function get_icon_wrapper_declarations( array $attrs ): array {
		$declarations = [
			'display'     => 'flex',
			'line-height' => '0',
		];

		$justification = $attrs['itemsJustification'] ?? '';
		if ( isset( self::ICON_JUSTIFICATION[ $justification ] ) ) {
			$declarations['justify-content'] = self::ICON_JUSTIFICATION[ $justification ];
		}

		// Same rules as the flex child layout in wp-includes/block-supports/layout.php.
		$self_stretch = $attrs['style']['layout']['selfStretch'] ?? '';
		$flex_size    = $attrs['style']['layout']['flexSize'] ?? '';
		if ( in_array( $self_stretch, [ 'fixed', 'fixedNoShrink' ], true ) && '' !== $flex_size ) {
			$declarations['flex-basis'] = $flex_size;
			if ( 'fixedNoShrink' === $self_stretch ) {
				$declarations['flex-shrink'] = '0';
			}
			$declarations['box-sizing'] = 'border-box';
		} elseif ( 'fill' === $self_stretch ) {
			$declarations['flex-grow'] = '1';
		}

		return $declarations;
	}

	/**
	 * Adds CSS declarations to an inline style, replacing existing ones for the same property.
	 *
	 * @param string|bool|null      $style  Current style attribute value (WP_HTML_Tag_Processor::get_attribute()).
	 * @param array<string, string> $add    CSS property => value to set.
	 * @param string[]              $remove Declarations to drop, as saved (e.g. 'transform:rotate(0deg)').
	 *
	 * @return string
	 */
	private static function merge_inline_style( string|null|bool $style, array $add, array $remove = [] ): string {
		$declarations = [];
		foreach ( explode( ';', is_string( $style ) ? $style : '' ) as $declaration ) {
			$declaration = trim( $declaration );
			if ( '' === $declaration || in_array( $declaration, $remove, true ) || ! str_contains( $declaration, ':' ) ) {
				continue;
			}
			[ $property, $value ] = explode( ':', $declaration, 2 );

			$declarations[ strtolower( trim( $property ) ) ] = trim( $value );
		}

		$declarations = array_merge( $declarations, $add );

		return implode(
			';',
			array_map(
				fn( string $property, string $value ) => $property . ':' . $value,
				array_keys( $declarations ),
				$declarations
			)
		);
	}

	/**
	 * Gets a constrained group with wide or full alignment around one block.
	 *
	 * @param array  $inner_block Block to wrap.
	 * @param string $align       'wide' or 'full'.
	 *
	 * @return array Group block.
	 */
	private static function get_aligned_group( array $inner_block, string $align ): array {
		$opening = '<div class="wp-block-group align' . $align . '">';

		return [
			'blockName'    => 'core/group',
			'attrs'        => [
				'align'  => $align,
				'layout' => [ 'type' => 'constrained' ],
			],
			'innerBlocks'  => [ $inner_block ],
			'innerHTML'    => $opening . '</div>',
			'innerContent' => [ $opening, null, '</div>' ],
		];
	}

	/**
	 * Gets a paragraph, or a heading for an h1-h6 tag, carrying the color, font size and typography attributes of the
	 * source block.
	 *
	 * @param string $content_html Inner HTML.
	 * @param string $tag_name     Source tag name.
	 * @param array  $source_attrs Source block attributes.
	 *
	 * @return array Paragraph or heading block.
	 */
	private static function get_text_block( string $content_html, string $tag_name, array $source_attrs ): array {
		$is_heading = in_array( $tag_name, [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ], true );
		$attrs      = $is_heading ? [ 'level' => (int) substr( $tag_name, 1 ) ] : [];
		$classes    = $is_heading ? [ 'wp-block-heading' ] : [];

		$style = $source_attrs['style'] ?? [];
		if ( ! empty( $source_attrs['textAlign'] ) ) {
			$style['typography']['textAlign'] = $source_attrs['textAlign'];
		}
		if ( $style ) {
			$attrs['style'] = $style;
		}

		if ( ! empty( $source_attrs['textColor'] ) ) {
			$attrs['textColor'] = $source_attrs['textColor'];
			$classes[]          = 'has-' . $source_attrs['textColor'] . '-color';
		}
		if ( ! empty( $source_attrs['backgroundColor'] ) ) {
			$attrs['backgroundColor'] = $source_attrs['backgroundColor'];
			$classes[]                = 'has-' . $source_attrs['backgroundColor'] . '-background-color';
		}
		if ( ! empty( $source_attrs['fontSize'] ) ) {
			$attrs['fontSize'] = $source_attrs['fontSize'];
		}

		$engine = wp_style_engine_get_styles( $style );
		if ( ! empty( $engine['classnames'] ) ) {
			$classes = array_merge( $classes, explode( ' ', $engine['classnames'] ) );
		}
		if ( ! empty( $source_attrs['textColor'] ) ) {
			$classes[] = 'has-text-color';
		}
		if ( ! empty( $source_attrs['backgroundColor'] ) ) {
			$classes[] = 'has-background';
		}
		if ( ! empty( $style['elements']['link'] ) ) {
			$classes[] = 'has-link-color';
		}
		if ( ! empty( $style['typography']['textAlign'] ) ) {
			$classes[] = 'has-text-align-' . $style['typography']['textAlign'];
		}
		if ( ! empty( $source_attrs['fontSize'] ) ) {
			$classes[] = 'has-' . $source_attrs['fontSize'] . '-font-size';
		}

		$tag        = $is_heading ? $tag_name : 'p';
		$class_attr = $classes ? ' class="' . esc_attr( implode( ' ', array_unique( $classes ) ) ) . '"' : '';
		$style_attr = ! empty( $engine['css'] ) ? ' style="' . esc_attr( rtrim( $engine['css'], ';' ) ) . '"' : '';
		$html       = '<' . $tag . $class_attr . $style_attr . '>' . $content_html . '</' . $tag . '>';

		return [
			'blockName'    => $is_heading ? 'core/heading' : 'core/paragraph',
			'attrs'        => $attrs,
			'innerBlocks'  => [],
			'innerHTML'    => $html,
			'innerContent' => [ $html ],
		];
	}
}
