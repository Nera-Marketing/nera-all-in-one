<?php
/**
 * Locks the catalog plugins for everyone except managers: no activate,
 * deactivate or delete on the Plugins screen, REST or bulk actions, and no
 * auto-update. The Nera All In One dashboard switches still turn them on and off.
 * WP-CLI is always a manager context, so it stays the recovery path.
 *
 * @package Nera\AllInOne\Support
 */

namespace Nera\AllInOne\Support;

use Nera\AllInOne\Admin\Plugin_Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin_Lock — capability filters for catalog plugin files.
 */
final class Plugin_Lock {

	/**
	 * Register the filters. Called once from Plugin::boot().
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'map_meta_cap', array( __CLASS__, 'filter_map_meta_cap' ), 10, 4 );
		add_action( 'pre_uninstall_plugin', array( __CLASS__, 'block_delete' ) );
		add_action( 'delete_plugin', array( __CLASS__, 'block_delete' ) );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'filter_auto_update' ), 10, 2 );
		add_filter( 'plugin_action_links', array( __CLASS__, 'filter_action_links' ), 10, 2 );
	}

	/**
	 * Deny Plugins-screen and REST state changes on locked plugin files to
	 * non-managers.
	 *
	 * @param string[] $caps    Primitive caps required.
	 * @param string   $cap     Meta cap being mapped.
	 * @param int      $user_id User the check is for.
	 * @param array    $args    Context args (plugin file in $args[0]).
	 * @return string[]
	 */
	public static function filter_map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( ! in_array( $cap, array( 'activate_plugin', 'deactivate_plugin' ), true ) ) {
			return $caps;
		}
		$file = isset( $args[0] ) ? (string) $args[0] : '';
		if ( '' !== $file && self::is_locked( $file ) && ! self::user_is_manager( $user_id ) ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/**
	 * Stop the uninstall and file removal of a locked plugin. Core has no
	 * per-plugin delete capability, so this is the only point that covers the
	 * bulk, AJAX and REST delete paths.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return void
	 */
	public static function block_delete( $plugin_file ) {
		if ( self::is_locked( (string) $plugin_file ) && ! self::user_is_manager( get_current_user_id() ) ) {
			wp_die( esc_html__( 'This plugin is managed by Nera and cannot be deleted.', 'nera-all-in-one' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Drop the Delete row link for locked plugins (the list table shows it on the
	 * general delete_plugins cap; block_delete() refuses the action itself).
	 *
	 * @param string[] $actions     Row action links.
	 * @param string   $plugin_file Plugin basename.
	 * @return string[]
	 */
	public static function filter_action_links( $actions, $plugin_file ) {
		if ( is_array( $actions ) && self::is_locked( (string) $plugin_file ) && ! self::user_is_manager( get_current_user_id() ) ) {
			unset( $actions['delete'] );
		}
		return $actions;
	}

	/**
	 * Never auto-update a locked plugin.
	 *
	 * @param bool|null $update Whether to update.
	 * @param object    $item   Update offer (has ->plugin).
	 * @return bool|null
	 */
	public static function filter_auto_update( $update, $item ) {
		if ( is_object( $item ) && isset( $item->plugin ) && self::is_locked( (string) $item->plugin ) ) {
			return false;
		}
		return $update;
	}

	/**
	 * Whether a plugin file is a catalog plugin (Nera All In One itself is not).
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return bool
	 */
	private static function is_locked( $plugin_file ) {
		static $files = null;
		if ( defined( 'NERA_AIO_FILE' ) && plugin_basename( NERA_AIO_FILE ) === $plugin_file ) {
			return false;
		}
		if ( null === $files ) {
			$files = array();
			foreach ( Plugin_Catalog::items() as $entry ) {
				$file = Plugin_Catalog::resolve_plugin_file( $entry );
				if ( is_string( $file ) && '' !== $file ) {
					$files[] = $file;
				}
			}
		}
		return in_array( $plugin_file, $files, true );
	}

	/**
	 * @param int $user_id
	 * @return bool
	 */
	private static function user_is_manager( $user_id ) {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		return Managers::is_manager_id( (int) $user_id );
	}
}
