<?php

namespace Newspack\MigrationTools\Logic;

use Newspack\MigrationTools\Hooks\PostUpdateHook;
use Newspack\MigrationTools\Util\Log\CliLog;
use Newspack\MigrationTools\Util\Log\FileLog;
use WP_Post;
use WP_Error;

/**
 * Posts logic class.
 */
class Posts {
	/**
	 * Meta key for the unique identifier for posts.
	 */
	public const UNIQUE_POST_IDENTIFIER_META_KEY = '_nmt_post_uniqid';

	/**
	 * Create or get a post.
	 *
	 * @param array  $data              The data to create the post with. The array is the same as wp_insert_post accepts. https://developer.wordpress.org/reference/functions/wp_insert_post.
	 * @param string $unique_identifier The unique identifier for the post.
	 *
	 * @return int|WP_Error The post ID if created or found, or a WP_Error if the post cannot be created.
	 */
	public static function create_or_get_post( array $data, string $unique_identifier ): int|WP_Error {
		// Validate that the unique identifier is not empty.
		if ( empty( $unique_identifier ) ) {
			return new WP_Error( 'empty_unique_identifier', __( 'The unique identifier cannot be empty.', 'newspack-migration-tools' ) );
		}
		// First try with the uniqid for the post.
		$wp_post_id = self::get_post_by_unique_identifier( $unique_identifier );
		if ( $wp_post_id ) { // Great – we already have the post!
			return $wp_post_id;
		}

		// If it doesn't exist, then create it.
		$wp_post_id = wp_insert_post( $data );
		if ( is_wp_error( $wp_post_id ) ) {
			return $wp_post_id;
		}

		// Set the unique identifier for the post.
		update_post_meta( $wp_post_id, self::UNIQUE_POST_IDENTIFIER_META_KEY, $unique_identifier );

		return $wp_post_id;
	}

	/**
	 * @param string|array $post_type   Post type(s).
	 * @param array        $post_status Post statuses.
	 *
	 * @return array
	 */
	public function get_all_posts_ids( $post_type = 'post', $post_status = [ 'publish', 'future', 'draft', 'pending', 'private', 'inherit' ] ) {
		global $wpdb;

		// Create $post_type statement placeholders.
		if ( ! is_array( $post_type ) ) {
			$post_type = [ $post_type ];
		}
		$post_type_placeholders = implode( ',', array_fill( 0, count( $post_type ), '%s' ) );

		// Create $post_status statement placeholders.
		$post_status_placeholders = implode( ',', array_fill( 0, count( $post_status ), '%s' ) );

		// phpcs:disable -- used wpdb's prepare() and placeholders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"select ID
			from {$wpdb->posts}
			where post_type IN ( $post_type_placeholders )
			and post_status IN ( $post_status_placeholders ) ;",
				array_merge( $post_type, $post_status )
			)
		);

		// phpcs:enable

		return $ids;
	}

	/**
	 * This function conveniently returns all post IDs in a given range.
	 *
	 * @param int          $from_id     From Post ID.
	 * @param int          $to_id       To Post ID.
	 * @param array        $post_types  Target Post Types.
	 * @param string|array $post_status Target Post Statuses.
	 *
	 * @return array
	 */
	public function get_post_ids_in_range( int $from_id, int $to_id, array $post_types, $post_status = '' ): array {
		if ( empty( $post_status ) ) {
			$post_status = [ 'publish', 'future', 'draft', 'pending', 'private', 'inherit' ];
		}
		global $wpdb;

		$post_type_placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

		// Create $post_status statement placeholders.
		$post_status_placeholders = implode( ',', array_fill( 0, count( $post_status ), '%s' ) );

		// phpcs:disable -- used wpdb's prepare() and placeholders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID
			FROM {$wpdb->posts}
			WHERE ID BETWEEN %d AND %d
			AND post_type IN ( $post_type_placeholders )
			AND post_status IN ( $post_status_placeholders )",
				$from_id,
				$to_id,
				...$post_types,
				...$post_status
			)
		);

		// phpcs:enable

		return $ids;
	}

	/**
	 * Returns all Post IDs in a given category.
	 *
	 * @param int          $category_term_id Category ID.
	 * @param string|array $post_type        Post type(s).
	 * @param array        $post_status      Post statuses.
	 *
	 * @throws \UnexpectedValueException If term_taxonomy_id not found.
	 *
	 * @return array
	 */
	public function get_all_posts_ids_in_category( $category_term_id, $post_type = 'post', $post_status = [ 'publish', 'future', 'draft', 'pending', 'private', 'inherit' ] ) {
		global $wpdb;

		// Create $post_type statement placeholders.
		if ( ! is_array( $post_type ) ) {
			$post_type = [ $post_type ];
		}

		// Placeholders.
		$post_type_placeholders   = implode( ',', array_fill( 0, count( $post_type ), '%s' ) );
		$post_status_placeholders = implode( ',', array_fill( 0, count( $post_status ), '%s' ) );

		// Get term_taxonomy_id.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$term_taxonomy_id = $wpdb->get_var(
			$wpdb->prepare(
				"select term_taxonomy_id from {$wpdb->term_taxonomy} where term_id = %d;",
				$category_term_id
			)
		);
		if ( ! $term_taxonomy_id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new \UnexpectedValueException( sprintf( 'Term taxonomy ID not found for term_id %s.', $category_term_id ) );
		}

		// phpcs:disable -- used wpdb's prepare() and placeholders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"select wp.ID
				from {$wpdb->posts} wp
				join {$wpdb->term_relationships} wtr on wtr.object_id = wp.ID
				where wtr.term_taxonomy_id = %d
			    and wp.post_type IN ( $post_type_placeholders )
				and wp.post_status IN ( $post_status_placeholders ) ;",
				array_merge( [ $term_taxonomy_id ], $post_type, $post_status )
			)
		);

		// phpcs:enable

		return $ids;
	}

	/**
	 * Gets IDs of all the Posts.
	 * Uses WP_Query::get_posts. If $nopaging=true is used, might break on larger DBs on Atomic. Deprecation notice below.
	 *
	 * @deprecated May break on large DBs on Atomic due to Atomic resource restrictions, replaced by self::get_all_posts_ids().
	 *
	 * @param string|array $post_type   $post_type argument for \WP_Query::get_posts.
	 * @param array        $post_status $post_status argument for \WP_Query::get_posts.
	 * @param boolean      $nopaging    $nopaging argument for \WP_Query::get_posts.
	 *
	 * @return array Post IDs.
	 */
	public function get_all_posts_ids_old( $post_type = 'post', $post_status = [ 'publish', 'future', 'draft', 'pending', 'private', 'inherit' ], $nopaging = true ) {
		$ids = array();

		// Arguments in \WP_Query::parse_query .
		$args  = array(
			'nopaging'    => $nopaging,
			'post_type'   => $post_type,
			'post_status' => $post_status,
		);
		$query = new \WP_Query( $args );
		$posts = $query->get_posts();
		if ( ! empty( $posts ) ) {
			foreach ( $posts as $post ) {
				$ids[] = $post->ID;
			}
		}

		return $ids;
	}

	/**
	 * Gets posts which have tags with taxonomy.
	 *
	 * @param string $tag_taxonomy Tag taxonomy.
	 *
	 * @return array Array of post IDs found.
	 */
	public function get_posts_with_tag_with_taxonomy( $tag_taxonomy ) {
		global $wpdb;
		$post_ids = [];

		// TODO: switch to WP_Query instead of raw SQL ( e.g. if ( ! taxonomy_exists( $tag ) ) register_taxonomy( $tag, $object_type ) ).
		$sql_get_post_ids_with_taxonomy = <<<SQL
			SELECT DISTINCT wp.ID
			FROM {$wpdb->prefix}posts wp
			JOIN {$wpdb->prefix}term_relationships wtr ON wtr.object_id = wp.ID
			JOIN {$wpdb->prefix}term_taxonomy wtt ON wtt.term_taxonomy_id = wtr.term_taxonomy_id AND wtt.taxonomy = %s
			JOIN {$wpdb->prefix}terms wt ON wt.term_id = wtt.term_id
			WHERE wp.post_type = 'post'
			AND wp.post_status = 'publish'
			ORDER BY wp.ID;
SQL;
		// phpcs:ignore -- false positive, all params are fully sanitized.
		$results_post_ids = $wpdb->get_results( $wpdb->prepare( $sql_get_post_ids_with_taxonomy, $tag_taxonomy ), ARRAY_A );

		if ( ! empty( $results_post_ids ) ) {
			foreach ( $results_post_ids as $result_post_id ) {
				$post_ids[] = $result_post_id['ID'];
			}
		}

		return $post_ids;
	}

	/**
	 * For a post ID, gets tags which have the given taxonomy.
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $tag_taxonomy Tag tagxonomy.
	 *
	 * @return array Tag names with given taxonomy which this post has.
	 */
	public function get_post_tags_with_taxonomy( $post_id, $tag_taxonomy ) {
		global $wpdb;
		$names = [];

		// TODO: switch to WP_Query instead of raw SQL ( e.g. if ( ! taxonomy_exists( $tag ) ) register_taxonomy( $tag, $object_type ) ).
		$sql_get_post_ids_with_taxonomy = <<<SQL
			SELECT DISTINCT wt.name
			FROM {$wpdb->prefix}terms wt
			JOIN {$wpdb->prefix}term_taxonomy wtt ON wtt.taxonomy = %s AND wtt.term_id = wt.term_id
			JOIN {$wpdb->prefix}term_relationships wtr ON wtt.term_taxonomy_id = wtr.term_taxonomy_id
			JOIN {$wpdb->prefix}posts wp ON wp.ID = wtr.object_id AND wp.ID = %d
			WHERE wp.post_type = 'post'
			AND wp.post_status = 'publish'
SQL;
		// phpcs:ignore -- false positive, all params are fully sanitized.
		$results_names = $wpdb->get_results( $wpdb->prepare( $sql_get_post_ids_with_taxonomy, $tag_taxonomy, $post_id ), ARRAY_A );
		if ( ! empty( $results_names ) ) {
			foreach ( $results_names as $results_name ) {
				$names[] = $results_name['name'];
			}
		}

		return $names;
	}

	/**
	 * Returns a list of all `post_type`s defined in the posts DB table.
	 *
	 * @return array Post types.
	 */
	public function get_all_post_types() {
		global $wpdb;

		$post_types = [];
		// phpcs:ignore
		$results = $wpdb->get_results( "SELECT DISTINCT post_type FROM {$wpdb->posts}" );
		foreach ( $results as $result ) {
			$post_types[] = $result->post_type;
		}

		return $post_types;
	}

	/**
	 * Gets all post objects with taxonomy and term.
	 * In order for this function to work, the Taxonomy must be registered on all post types, e.g. like this:
	 * ```
	 *      if ( ! taxonomy_exists( $taxonomy ) ) {
	 *          register_taxonomy( $taxonomy, 'any' );
	 *      }
	 * ```
	 *
	 * @param string $taxonomy   Taxonomy.
	 * @param int    $term_id    term_id.
	 * @param array  $post_types Post types.
	 *
	 * @return \WP_Post[]
	 */
	public function get_post_objects_with_taxonomy_and_term( $taxonomy, $term_id, $post_types = array( 'post', 'page' ) ) {
		//phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		return get_posts(
			[
				'posts_per_page' => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging.posts_per_page_posts_per_page -- This helper returns all matching posts.
				// Target all post_types.
				'post_type'      => $post_types,
				//phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'tax_query'      => [
					[
						'taxonomy' => $taxonomy,
						'field'    => 'term_id',
						'terms'    => $term_id,
					],
				],
			]
		);
	}

	/**
	 * Gets taxonomy with custom meta.
	 *
	 * @param string $meta_key   Meta key.
	 * @param string $meta_value Meta value.
	 * @param string $taxonomy   Taxonomy.
	 *
	 * @return int|\WP_Error|\WP_Term[]
	 */
	public function get_terms_with_meta( $meta_key, $meta_value, $taxonomy = 'category' ) {
		//phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		return get_terms(
			[
				'hide_empty' => false,
				//phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query' => [
					[
						'key'     => $meta_key,
						'value'   => $meta_value,
						'compare' => 'LIKE',
					],
				],
				'taxonomy'   => $taxonomy,
			]
		);
	}

	/**
	 * Gets all Posts which has the meta key and value.
	 *
	 * @param string $meta_key   Meta key.
	 * @param string $meta_value Meta value.
	 * @param array  $post_types Post types.
	 *
	 * @return array|null
	 */
	public function get_posts_with_meta_key_and_value( $meta_key, $meta_value, $post_types = [ 'post', 'page' ] ) {
		if ( empty( $meta_key ) || empty( $meta_value ) || empty( $post_types ) ) {
			return null;
		}

		global $wpdb;

		$post_types_placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

		$args_prepare = [];
		array_push( $args_prepare, $meta_key, $meta_value );
		foreach ( $post_types as $post_type ) {
			array_push( $args_prepare, $post_type );
		}

		// phpcs:disable -- Used wpdb's prepare() and safely sanitized placeholders.
		$results_meta_post_ids = $wpdb->get_results(
			$wpdb->prepare(
				"select post_id from {$wpdb->prefix}postmeta pm
				join {$wpdb->prefix}posts p on p.id = pm.post_id
				where pm.meta_key = %s and pm.meta_value = %s
			    and p.post_type in ( $post_types_placeholders ); ",
				$args_prepare
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( empty( $results_meta_post_ids ) ) {
			return [];
		}

		$post_ids = [];
		foreach ( $results_meta_post_ids as $result_meta_post_id ) {
			$post_ids[] = (int) $result_meta_post_id['post_id'];
		}

		return $post_ids;
	}

	/**
	 * Returns IDs of all existing categories, both parents and children.
	 *
	 * @return array
	 */
	public function get_all_existing_categories() {
		$cats_ids_all = [];
		$cats_parents = get_categories( [ 'hide_empty' => false ] );
		foreach ( $cats_parents as $cat_parent ) {
			$cats_ids_all[] = $cat_parent->term_id;
			$cats_children  = get_categories(
				[
					'parent'     => $cat_parent->term_id,
					'hide_empty' => false,
				]
			);
			if ( empty( $cats_children ) ) {
				continue;
			}

			foreach ( $cats_children as $cat_child ) {
				$cats_ids_all[] = $cat_child->term_id;
			}
		}
		$cats_ids_all = array_unique( $cats_ids_all );

		return $cats_ids_all;
	}

	/**
	 * Returns all posts' IDs.
	 * Warning -- might break on Atomic with larger DBs due to resource restrictions. Try using self::get_all_posts_ids() instead.
	 *
	 * @param string|array $post_type   Post type.
	 * @param array        $post_status Post status.
	 *
	 * @return int[]|\WP_Post[]
	 */
	public function get_all_posts( $post_type = 'post', $post_status = array( 'publish', 'pending', 'draft', 'auto-draft', 'future', 'private', 'inherit', 'trash' ) ) {
		return get_posts(
			array(
				'posts_per_page' => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging.posts_per_page_posts_per_page -- This helper returns all matching posts.
				'post_type'      => $post_type,
				// `'post_status' => 'any'` doesn't work as expected.
				'post_status'    => $post_status,
			)
		);
	}

	/**
	 * Batch posts and execute a callback action on each one, with a wait time between the batches.
	 *
	 * @param array    $query_args      Arguments to retrieve posts, the same as the ones for get_posts function.
	 * @param callable $callback        The callback function to execute on each post, get the post as parameter.
	 * @param integer  $wait            The waiting time between batches in seconds.
	 * @param integer  $posts_per_batch Total of posts tohandle per batch.
	 * @param integer  $batch           Current batch in the loop.
	 *
	 * @return void
	 */
	public function throttled_posts_loop( $query_args, $callback, $wait = 3, $posts_per_batch = 1000, $batch = 1 ) {
		CliLog::get_logger( 'Posts' )->info( sprintf( 'Batch #%d', $batch ) );

		$args = array_merge(
			array(
				'posts_per_page' => $posts_per_batch,
				'paged'          => $batch,
				'no_found_rows'  => true,
			),
			$query_args
		);

		$posts = get_posts( $args );

		if ( empty( $posts ) ) {
			return;
		}

		foreach ( $posts as $post ) {
			$callback( $post );
		}

		unset( $posts );

		sleep( $wait );

		self::throttled_posts_loop( $query_args, $callback, $wait, $posts_per_batch, $batch + 1 );
	}

	/**
	 * Generate Newspack Iframe Block code from HTML
	 * By Creating an HTML file and uploading it to be set as the iframe source.
	 *
	 * @param string $html_to_embed HTML code to embed.
	 * @param int    $post_id       Post ID where to embed the HTML, used to generate unique Iframe source filename.
	 *
	 * @return string Iframe block code to be add to the post content.
	 */
	public function embed_iframe_block_from_html( $html_to_embed, $post_id ) {
		$iframe_folder      = "iframe-$post_id-" . wp_generate_password( 8, false );
		$wp_upload_dir      = wp_upload_dir();
		$iframe_upload_dir  = '/newspack_iframes/';
		$iframe_upload_path = $wp_upload_dir['path'] . $iframe_upload_dir;
		$iframe_path        = $iframe_upload_path . $iframe_folder;

		// create iframe directory if not existing.
		if ( ! file_exists( $iframe_path ) ) {
			wp_mkdir_p( $iframe_path );
		}

		// Save iframe content in html file.
		file_put_contents( "$iframe_path/index.html", $html_to_embed );
		$iframe_src       = $wp_upload_dir['url'] . $iframe_upload_dir . $iframe_folder . DIRECTORY_SEPARATOR;
		$iframe_directory = path_join( $wp_upload_dir['subdir'] . $iframe_upload_dir, $iframe_folder );

		return '<!-- wp:newspack-blocks/iframe {"src":"' . $iframe_src . '","archiveFolder":"' . $iframe_directory . '"} /-->';
	}

	/**
	 * Generate Newspack Iframe Block code from URL.
	 *
	 * @param string $src Iframe source URL.
	 *
	 * @return string Iframe block code to be add to the post content.
	 */
	public function embed_iframe_block_from_src( $src ) {
		return '<!-- wp:newspack-blocks/iframe {"src":"' . $src . '"} /-->';
	}

	/**
	 * Generate Jetpack Slideshow Block code from Media Posts.
	 *
	 * @param int[] $post_ids Media Posts IDs.
	 *
	 * @return string Jetpack Slideshow block code to be add to the post content.
	 */
	public function generate_jetpack_slideshow_block_from_media_posts( $post_ids ) {
		$posts = [];
		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$posts[] = get_post( $post_id );
			}
		}

		if ( empty( $posts ) ) {
			return '';
		}

		$content  = '<!-- wp:jetpack/slideshow {"ids":[' . join( ',', $post_ids ) . '],"sizeSlug":"large"} -->';
		$content .= '<div class="wp-block-jetpack-slideshow aligncenter" data-effect="slide"><div class="wp-block-jetpack-slideshow_container swiper-container"><ul class="wp-block-jetpack-slideshow_swiper-wrapper swiper-wrapper">';
		foreach ( $posts as $post ) {
			$caption  = ! empty( $post->post_excerpt ) ? $post->post_excerpt : $post->post_title;
			$content .= '<li class="wp-block-jetpack-slideshow_slide swiper-slide"><figure><img alt="' . $post->post_title . '" class="wp-block-jetpack-slideshow_image wp-image-' . $post->ID . '" data-id="' . $post->ID . '" src="' . wp_get_attachment_url( $post->ID ) . '"/><figcaption class="wp-block-jetpack-slideshow_caption gallery-caption">' . $caption . '</figcaption></figure></li>';
		}
		$content .= '</ul><a class="wp-block-jetpack-slideshow_button-prev swiper-button-prev swiper-button-white" role="button"></a><a class="wp-block-jetpack-slideshow_button-next swiper-button-next swiper-button-white" role="button"></a><a aria-label="Pause Slideshow" class="wp-block-jetpack-slideshow_button-pause" role="button"></a><div class="wp-block-jetpack-slideshow_pagination swiper-pagination swiper-pagination-white"></div></div></div><!-- /wp:jetpack/slideshow -->';

		return $content;
	}

	/**
	 * Gets a list of post IDs and the number of revisions each one has. It will return only posts that have more than $num_of_revisions revisions
	 *
	 * @param integer $num_of_revisions The minimum number of revisions you want to search for.
	 *
	 * @return array An array of objects, each object having two keys: post_ID and num_of_revisions.
	 */
	public function get_posts_by_number_of_revisions( $num_of_revisions = 500 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_parent as post_ID, COUNT(ID) as num_of_revisions
					FROM $wpdb->posts WHERE post_type = 'revision'
					GROUP BY post_parent
					HAVING COUNT(ID) > %d",
				$num_of_revisions
			)
		);

		return $results;
	}

	/**
	 * Gets the number of revisions a post has
	 *
	 * @param integer $post_id The post ID.
	 *
	 * @return integer
	 */
	public function get_post_number_of_revisions( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(ID) FROM $wpdb->posts WHERE post_type = 'revision' AND post_parent = %d",
				$post_id
			)
		);

		return (int) $result;
	}

	/**
	 * Deletes revisions from a post, from the oldest to the newest
	 *
	 * @param integer $post_id    The post ID.
	 * @param integer $chunk_size The number of revisions to be deleted.
	 *
	 * @return integer|false The number of revisions deleted or false on failure.
	 */
	public function delete_post_revisions( $post_id, $chunk_size ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ids          = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM $wpdb->posts WHERE post_type = 'revision' AND post_parent = %d ORDER BY post_date ASC LIMIT %d",
				$post_id,
				$chunk_size
			)
		);
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $wpdb->posts WHERE ID IN ($placeholders)", // phpcs:ignore
				$ids
			)
		);

		return $deleted;
	}

	/**
	 * Fixes duplicate post_name entries for given post types.
	 *
	 * @param array $post_types Post types.
	 *
	 * @return array $updated {
	 *     Resulting updated records.
	 *
	 * @type int ID                   Live Post ID.
	 * @type string post_name_old     Previous post_name.
	 * @type string post_name_updated New post_name.
	 *                          }
	 */
	public function fix_duplicate_slugs( array $post_types ): array {
		global $wpdb;

		$updated = [];

		// Query which post_names have dupes.
		$post_types_placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		// phpcs:disable -- Placeholders used and query sanitized
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_name, COUNT(*) counter
				FROM $wpdb->posts
				WHERE post_type IN ( $post_types_placeholders )
					AND post_status = 'publish'
				GROUP BY post_name HAVING counter > 1 ;",
				$post_types
			),
			ARRAY_A
		);
		// phpcs:enable

		// Get the post_names.
		$post_names = [];
		foreach ( $results as $result ) {
			$post_names[] = $result['post_name'];
		}

		$cli_log = CliLog::get_logger( 'Posts: fix_duplicate_slugs()' );

		foreach ( $post_names as $key_post_name => $post_name ) {
			$cli_log->info( sprintf( '(%d)/(%d) fixing %s ...', $key_post_name + 1, count( $post_names ), $post_name ) );

			// Get IDs with this post_name. Order by post_modified and ID descending.
			// phpcs:disable -- Placeholders used and query sanitized
			$post_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID
					FROM $wpdb->posts
					WHERE post_name = %s
			        AND post_type IN ( $post_types_placeholders )
					ORDER BY post_modified, ID DESC;",
					array_merge( [ $post_name ], $post_types )
				)
			);
			// phpcs:enable

			// Fix dupe post_names.
			foreach ( $post_ids as $key_post_id => $post_id ) {
				// Leave first/last one.
				if ( 0 === $key_post_id ) {
					continue;
				}

				// Rename slugs of previous one(s) by appending "-1" to them.
				$post_name_updated = $post_name . '-' . ( $key_post_id + 1 );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
				$updated_res = $wpdb->update(
					$wpdb->posts,
					[ 'post_name' => $post_name_updated ],
					[ 'ID' => $post_id ],
				);
				if ( 1 === $updated_res ) {
					$updated[] = [
						'ID'                => $post_id,
						'post_name_old'     => $post_name,
						'post_name_updated' => $post_name_updated,
					];

					$cli_log->info( sprintf( 'Updated ID %d post_name to %s', $post_id, $post_name_updated ) );
				}
			}
		}

		// Needed for $wpdb->update.
		wp_cache_flush();

		return $updated;
	}

	/**
	 * Get a post by its unique identifier.
	 *
	 * The identifier was set when the post was created (if it was created by this class), so you probably know what it is.
	 * Make sure you read the docs linked to at the top of the class.
	 *
	 * @param string $unique_identifier The unique identifier to search for.
	 *
	 * @return int|false The post ID if found, false otherwise.
	 */
	public static function get_post_by_unique_identifier( string $unique_identifier ): int|false {
		if ( empty( $unique_identifier ) ) {
			FileLog::get_logger( __CLASS__ )->error(
				'Value is empty. Refusing to find a post with empty values.',
				[
					'unique_identifier' => $unique_identifier,
				]
			);

			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM $wpdb->postmeta WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				self::UNIQUE_POST_IDENTIFIER_META_KEY,
				$unique_identifier
			)
		);

		return empty( $post_id ) ? false : (int) $post_id;
	}

	/**
	 * Shorthand for updating a post without touching the post_modified and post_modified_gmt fields.
	 *
	 * Parameters are the same as for wp_update_post.
	 *
	 * @static
	 * @access public
	 *
	 * @uses \Newspack\MigrationTools\Hooks\PostUpdateHook
	 * @see https://developer.wordpress.org/reference/functions/wp_update_post/
	 *
	 * @param array|object $postarr          Optional. Post data. Arrays are expected to be escaped,
	 *                                       objects are not. See wp_insert_post() for accepted arguments.
	 *                                       Default array.
	 * @param bool         $wp_error         Optional. Whether to return a WP_Error on failure. Default false.
	 * @param bool         $fire_after_hooks Optional. Whether to fire the after insert hooks. Default true.
	 * @return int|WP_Error The post ID on success. The value 0 or WP_Error on failure.
	 */
	public static function update_post_without_modified_date( $postarr = array(), $wp_error = false, $fire_after_hooks = true ) {
		PostUpdateHook::attach_hook_to_prevent_modified_date_update();

		$result = wp_update_post( $postarr, $wp_error, $fire_after_hooks );

		PostUpdateHook::detach_hook_to_prevent_modified_date_update();

		return $result;
	}

	/**
	 * Shorthand for updating a post without touching the post_modified and post_modified_gmt fields,
	 * but instead of wp_update_post only doing a revison after the update, this functions saves a
	 * revision before the update too.
	 *
	 * Parameters are the same as for wp_update_post. Even though wp_update_post allows $postarr to be
	 * optional, it's required here so that we have a post ID for saving the revision.
	 *
	 * @static
	 * @access public
	 *
	 * @uses \Newspack\MigrationTools\Hooks\PostUpdateHook
	 * @see https://developer.wordpress.org/reference/functions/wp_update_post/
	 *
	 * @param array|object $postarr          Post data. Arrays are expected to be escaped, objects are not. ID key or property is required. @see wp_update_post().
	 * @param bool         $wp_error         @see wp_update_post(). Optional. Whether to return a WP_Error on failure. Default false.
	 * @param bool         $fire_after_hooks @see wp_update_post(). Optional. Whether to fire the after insert hooks. Default true.
	 * @return int|WP_Error The post ID on success. The value 0 or WP_Error on failure.
	 */
	public static function update_post_without_modified_date_with_pre_revision( array|object $postarr, bool $wp_error = false, bool $fire_after_hooks = true ) {
		// Validate if $postarr ID key/property is set.
		if ( is_array( $postarr ) ) {
			$post_id = $postarr['ID'] ?? null;
		} else {
			$post_id = $postarr->ID ?? null;
		}
		
		if ( ! $post_id ) {
			return new WP_Error( 'missing_post_id', 'Post ID is required.' );
		}

		// Save revision before update.
		wp_save_post_revision( $post_id );

		return self::update_post_without_modified_date( $postarr, $wp_error, $fire_after_hooks );
	}

	/**
	 * Writes post_content directly to the posts table, leaving every other column, post_modified included, unchanged.
	 *
	 * Under WP-CLI there is no user with `unfiltered_html`, so wp_update_post() runs kses, which strips `<script>`,
	 * `<svg>`, `<style>` and `data-*` attributes from content. This write skips kses and all save hooks.
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $post_content New post content, unslashed.
	 *
	 * @return bool True if the row was updated, false if the write failed or the content was already the same.
	 */
	public static function update_post_content_unfiltered( int $post_id, string $post_content ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update( $wpdb->posts, [ 'post_content' => $post_content ], [ 'ID' => $post_id ] );
		clean_post_cache( $post_id );

		return (bool) $updated;
	}
}
