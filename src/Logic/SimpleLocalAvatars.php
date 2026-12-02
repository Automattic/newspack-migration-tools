<?php
/**
 * Logic for working with the Simple Local Avatars
 */

namespace Newspack\MigrationTools\Logic;

use Newspack\MigrationTools\NMT;
use Simple_Local_Avatars;

/**
 * SimpleLocalAvatars implements common migration logic that are used to work with the Simple Local Avatars plugin
 */
class SimpleLocalAvatars {

	/**
	 * Avatar meta key
	 *
	 * @var string
	 */
	const AVATAR_META_KEY = 'simple_local_avatar';

	/**
	 * Rating meta key
	 *
	 * @var string
	 */
	const AVATAR_RATING_META_KEY = 'simple_local_avatar_rating';

	/**
	 * Instance of Simple_Local_Avatars
	 *
	 * @var null|Simple_Local_Avatars
	 */
	public $simple_local_avatars;

	/**
	 * Constructor.
	 */
	public function __construct() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! is_plugin_active( 'simple-local-avatars/simple-local-avatars.php' ) ) {
			NMT::exit_with_message( 'The simple-local-avatars plugin is a dependency, and will have to be installed and activated before this helper class can be used.' );
		}

		if ( ! class_exists( 'Simple_Local_Avatars' ) ) {
			$plugin_path = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : ABSPATH . 'wp-content/plugins';
			require_once $plugin_path . '/simple-local-avatars/simple-local-avatars.php';
		}

		// A second instance would register all of the plugin's hooks again.
		global $simple_local_avatars;
		$this->simple_local_avatars = $simple_local_avatars instanceof Simple_Local_Avatars ? $simple_local_avatars : new Simple_Local_Avatars();
	}

	/**
	 * Attach an avatar to a user through Simple Local Avatars.
	 *
	 * Does not rewrite an avatar which is already the given attachment, because Simple Local Avatars
	 * deletes the resized avatar files on every assignment.
	 *
	 * @param int    $user_id       The user ID.
	 * @param int    $attachment_id The ID of an image attachment.
	 * @param string $rating        The avatar rating (G, PG, R, X).
	 *
	 * @return bool True if the user's avatar is the attachment, false for an invalid user or attachment, or a failed write.
	 */
	public function assign_avatar( int $user_id, int $attachment_id, string $rating = '' ): bool {
		if ( ! get_userdata( $user_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return false;
		}

		if ( (int) $this->get_local_avatar_attachment_id( $user_id ) !== $attachment_id ) {
			$this->simple_local_avatars->assign_new_user_avatar( $attachment_id, $user_id );
		}

		if ( '' !== $rating ) {
			update_user_meta( $user_id, self::AVATAR_RATING_META_KEY, $rating );
		}

		return (int) $this->get_local_avatar_attachment_id( $user_id ) === $attachment_id;
	}

	/**
	 * Check whether the Simple Local Avatars plugin is active or not
	 *
	 * @return boolean True if SLA is active, false otherwise
	 */
	public function is_sla_plugin_active() {
		return null !== $this->simple_local_avatars;
	}

	/**
	 * If user has local attachment ID avatar, returns the attachment ID.
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return int|null Returns attachment ID if local attachment is used, or null otherwise.
	 */
	public function get_local_avatar_attachment_id( $user_id ) {
		$usermeta = get_user_meta( $user_id, self::AVATAR_META_KEY, true );
		if ( isset( $usermeta['media_id'] ) && ! empty( $usermeta['media_id'] ) ) {
			return $usermeta['media_id'];
		}

		return false;
	}

	/**
	 * Check whether a user has a local avatar.
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return boolean True if the user has a local attachment ID as avatar, false otherwise.
	 */
	public function user_has_local_avatar( $user_id ) {
		return (bool) $this->get_local_avatar_attachment_id( $user_id );
	}
}
