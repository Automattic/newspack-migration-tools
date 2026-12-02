<?php

namespace Newspack\MigrationTools\Logic;

/**
 * Bylines logic.
 */
class Bylines {

	/**
	 * Newspack custom byline post meta: the byline text, with optional author tokens.
	 */
	public const META_KEY_BYLINE = '_newspack_byline';

	/**
	 * Newspack custom byline post meta: whether the custom byline is shown.
	 */
	public const META_KEY_ACTIVE = '_newspack_byline_active';

	/**
	 * Parses byline string into author names:
	 *   - can explode by multiple separators,
	 *   - trims each individual exploded part/author name,
	 *   - can optionally clean unsupported characters,
	 *   - can remove various prefixes and suffixes,
	 *   - can work with manually provided exceptions which override parsing.
	 *
	 * @param string $byline            Byline with one or multiple authors names.
	 * @param array  $separators        Separators by which to explode. Typical separators could be:
	 *                                  [ '&', ', and ', ',', ' and ', ' y ' ].
	 *                                  ⚠️ Important:
	 *                                  - the order of separators matters. If one separator is a substring of
	 *                                    another separator (e.g. ',' and ', and') make sure to provide and
	 *                                    explode by the longer separator first (first ', and', then ',').
	 *                                  - be mindful of spaces used to surround separators, e.g. use ' and '
	 *                                    not 'and'.
	 * @param array  $manual_exceptions If there are some bylines that require special handling, you can
	 *                                  specify the entire byline and resulting authors. These bylines will
	 *                                  be skipped from parsing and just returned as is. Keys are bylines and
	 *                                  values are subarrays with resulting author names. E.g. two exceptions:
	 *                                  [
	 *                                    'John Doe, Jr., Jane Doe' => [ 'John Doe Jr.', 'Jane Doe' ],
	 *                                    'John Doe Jane Doe' => [ 'John Doe', 'Jane Doe' ]
	 *                                  ].
	 * @param array  $remove_prefixes   Prefixes to remove from beginning of byline's author names,
	 *                                  case-insensitive. E.g. 'By ' or 'Byline: '.
	 * @param array  $remove_suffixes   Suffixes to remove from end of byline's author names,
	 *                                  case-insensitive. E.g. ', Daily News', or '| Daily News', etc.
	 * @param array  $remove_chars      Characters to remove. Unsupported polluting characters found in
	 *                                  byline metas.
	 * 
	 * @return string[]                 Exploded author names from byline.
	 */
	public function parse_byline(
		string $byline,
		array $separators,
		array $manual_exceptions = [],
		array $remove_prefixes = [],
		array $remove_suffixes = [],
		array $remove_chars = [],
	): array {
		if ( empty( $byline ) ) {
			return [];
		}
		
		// Remove unsupported characters.
		$byline = str_replace( $remove_chars, '', $byline );

		// Trim.
		$byline = trim( $byline );
		
		// Check for manual exceptions before processing.
		if ( isset( $manual_exceptions[ $byline ] ) ) {
			return $manual_exceptions[ $byline ];
		}

		// Remove prefixes and suffixes case-insensitively.
		foreach ( $remove_prefixes as $prefix ) {
			$byline = preg_replace( '/^' . preg_quote( $prefix, '/' ) . '/i', '', $byline );
		}
		foreach ( $remove_suffixes as $suffix ) {
			$byline = preg_replace( '/' . preg_quote( $suffix, '/' ) . '$/i', '', $byline );
		}
		
		// Trim again after removing prefixes and suffixes.
		$byline = trim( $byline );

		// Explode by multiple separators.
		foreach ( $separators as $separator ) {
			if ( false === stripos( $byline, $separator ) ) {
				continue;
			}

			// Explode and trim each exploded part. Split case-insensitively, like the stripos() check above,
			// or a separator in another case would never split and the recursion would not end.
			$byline_exploded_parts = array_map( 'trim', preg_split( '/' . preg_quote( $separator, '/' ) . '/i', $byline ) );
			
			// Recursively parse each exploded part to explode everything by all separators.
			$result = [];
			foreach ( $byline_exploded_parts as $part ) {
				$result = array_merge(
					$result,
					$this->parse_byline( $part, $separators, $manual_exceptions, $remove_prefixes, $remove_suffixes, $remove_chars )
				);
			}
			
			return $result;
		}
		
		// After recursion -- if no more separators are found, return the trimmed byline.
		$byline = trim( $byline );

		return [ $byline ];
	}

	/**
	 * Get a Newspack custom byline author token. On render, Newspack links it to the user's author archive
	 * and shows the user's current display name instead of the text.
	 *
	 * @param int    $user_id User ID.
	 * @param string $text    Text shown only when the user does not exist.
	 *
	 * @return string E.g. `[Author id=12]Jane Doe[/Author]`.
	 */
	public function get_author_token( int $user_id, string $text ): string {
		return sprintf( '[Author id=%d]%s[/Author]', $user_id, $text );
	}

	/**
	 * Get the active Newspack custom byline of a post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string The byline, or an empty string when the post has none or it is not active.
	 */
	public function get_custom_byline( int $post_id ): string {
		if ( ! get_post_meta( $post_id, self::META_KEY_ACTIVE, true ) ) {
			return '';
		}

		return (string) get_post_meta( $post_id, self::META_KEY_BYLINE, true );
	}

	/**
	 * Check whether a post's active Newspack custom byline is the given byline.
	 *
	 * The comparison applies the sanitization of the registered meta, so a byline saved through the
	 * meta API matches the value it was saved from.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $byline  Byline, with optional author tokens.
	 *
	 * @return bool
	 */
	public function is_custom_byline_set( int $post_id, string $byline ): bool {
		$expected = sanitize_meta( self::META_KEY_BYLINE, $byline, 'post', (string) get_post_type( $post_id ) );

		return '' !== $expected && $this->get_custom_byline( $post_id ) === $expected;
	}

	/**
	 * Set and activate a Newspack custom byline. Only post meta is written, so `post_modified` is unchanged.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $byline  Byline, with optional author tokens (see get_author_token()). Printed as is, so include any "By" prefix.
	 *
	 * @return bool True if the post now shows the byline.
	 */
	public function set_custom_byline( int $post_id, string $byline ): bool {
		if ( '' === trim( $byline ) || ! get_post( $post_id ) ) {
			return false;
		}

		update_post_meta( $post_id, self::META_KEY_BYLINE, wp_slash( $byline ) );
		update_post_meta( $post_id, self::META_KEY_ACTIVE, true );

		return $this->is_custom_byline_set( $post_id, $byline );
	}
}
