<?php
/**
 * Plugin Name:       Nera All In One
 * Plugin URI:        https://github.com/Nera-Marketing/nera-all-in-one
 * Description:        Unified manager for Nera internal plugins + licensing. Loads feature modules gated by license tier.
 * Version: 1.0.8
 * Author:            Nera
 * Text Domain:       nera-all-in-one
 * Requires at least: 6.0
 * Requires PHP:      7.4
 *
 * @package Nera\AllInOne
 */

defined( 'ABSPATH' ) || exit;

// --- Constants ---------------------------------------------------------------
define( 'NERA_AIO_VERSION', '1.0.8' );
define( 'NERA_AIO_FILE', __FILE__ );
define( 'NERA_AIO_DIR', plugin_dir_path( __FILE__ ) );
define( 'NERA_AIO_URL', plugin_dir_url( __FILE__ ) );

// Default tier when no license / no last-known-good is available. Defaults to
// the full tier: all sites are Nera-built, and mutating anything in AIO is
// gated by manager identity (Support\Managers / Support\Guard), not by tier.
// The signed-key system stays intact (dormant) for future external licensing.
if ( ! defined( 'NERA_AIO_DEFAULT_TIER' ) ) {
	define( 'NERA_AIO_DEFAULT_TIER', 'agency' );
}

// MVP demo key. Entering this key unlocks PRO — but ONLY in demo mode.
if ( ! defined( 'NERA_AIO_DEMO_KEY' ) ) {
	define( 'NERA_AIO_DEMO_KEY', 'NERA-DEMO-PRO-2026' );
}

// Demo mode is a hard safety rail: the demo key is rejected on production.
if ( ! defined( 'NERA_AIO_DEMO_MODE' ) ) {
	define(
		'NERA_AIO_DEMO_MODE',
		function_exists( 'wp_get_environment_type' ) ? ( 'production' !== wp_get_environment_type() ) : true
	);
}

// Central plugin manifest (catalog source of truth). Empty = use the bundled
// data/plugins.json fallback. Override in wp-config.php once hosted, e.g. a raw
// GitHub URL to nera-plugins.json.
if ( ! defined( 'NERA_AIO_MANIFEST_URL' ) ) {
	define( 'NERA_AIO_MANIFEST_URL', '' );
}

// Ed25519 public key (base64) used to verify signed license keys offline. Nera
// signs keys with the matching private key kept off-site. Empty = signed-key
// verification disabled (only the demo key grants a paid tier).
if ( ! defined( 'NERA_AIO_LICENSE_PUBKEY' ) ) {
	define( 'NERA_AIO_LICENSE_PUBKEY', '2wskav2ZBvMZk4bm7JF7dnHSBO9GuwXfms3OF6idmxY=' );
}

require_once NERA_AIO_DIR . 'inc/upgrade-temp-backup-helper.php';

// --- Updates disabled ---------------------------------------------------------
// This install never checks for or offers a newer version: no update checker,
// no WordPress update entry, no auto-update.
add_filter(
	'auto_update_plugin',
	static function ( $update, $item ) {
		if ( is_object( $item ) && isset( $item->plugin ) && plugin_basename( NERA_AIO_FILE ) === $item->plugin ) {
			return false;
		}
		return $update;
	},
	10,
	2
);
add_filter(
	'site_transient_update_plugins',
	static function ( $value ) {
		$file = plugin_basename( NERA_AIO_FILE );
		if ( is_object( $value ) && isset( $value->response ) && is_array( $value->response ) ) {
			unset( $value->response[ $file ] );
		}
		return $value;
	}
);

/**
 * Core-style update notice on admin screens other than Plugins (there, WordPress prints the yellow inline row).
 *
 * @return void
 */
function nera_aio_admin_notice_plugin_update() {
	if ( ! is_admin() || ! current_user_can( 'update_plugins' ) ) {
		return;
	}

	global $pagenow;
	if ( isset( $pagenow ) && 'plugins.php' === $pagenow ) {
		return;
	}

	$file    = plugin_basename( NERA_AIO_FILE );
	$current = get_site_transient( 'update_plugins' );
	if ( ! is_object( $current ) || empty( $current->response[ $file ] ) ) {
		return;
	}

	$response = $current->response[ $file ];
	if ( empty( $response->new_version ) ) {
		return;
	}

	if ( ! function_exists( 'get_plugin_data' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$plugin_data = get_plugin_data( NERA_AIO_FILE, false, false );
	$plugin_name = wp_strip_all_tags( $plugin_data['Name'] );

	$plugin_slug = isset( $response->slug ) ? $response->slug : '';
	if ( $plugin_slug ) {
		$details_url = self_admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . rawurlencode( $plugin_slug ) . '&section=changelog' );
	} elseif ( ! empty( $response->url ) ) {
		$details_url = $response->url;
	} else {
		$details_url = ! empty( $plugin_data['PluginURI'] ) ? $plugin_data['PluginURI'] : '';
	}

	if ( $details_url ) {
		$details_url = add_query_arg(
			array(
				'TB_iframe' => 'true',
				'width'     => 600,
				'height'    => 800,
			),
			$details_url
		);
	}

	$new_version = $response->new_version;
	$update_url  = wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $file ) ), 'upgrade-plugin_' . $file );

	if ( ! empty( $response->package ) ) {
		$message = sprintf(
			/* translators: 1: Plugin name, 2: details URL, 3: link attributes, 4: new version, 5: update URL, 6: link attributes */
			__( 'There is a new version of %1$s available. <a href="%2$s" %3$s>View version %4$s details</a> or <a href="%5$s" %6$s>update now</a>.', 'nera-all-in-one' ),
			'<strong>' . esc_html( $plugin_name ) . '</strong>',
			esc_url( $details_url ),
			'class="thickbox open-plugin-details-modal"',
			esc_html( $new_version ),
			esc_url( $update_url ),
			'class="update-link"'
		);
	} else {
		$message = sprintf(
			/* translators: 1: Plugin name, 2: details URL, 3: link attributes, 4: new version */
			__( 'There is a new version of %1$s available. <a href="%2$s" %3$s>View version %4$s details</a>. <em>Automatic update is unavailable for this plugin.</em>', 'nera-all-in-one' ),
			'<strong>' . esc_html( $plugin_name ) . '</strong>',
			esc_url( $details_url ),
			'class="thickbox open-plugin-details-modal"',
			esc_html( $new_version )
		);
	}

	wp_admin_notice(
		wp_kses(
			$message,
			array(
				'strong' => array(),
				'em'     => array(),
				'a'      => array(
					'href'  => array(),
					'class' => array(),
				),
			)
		),
		array(
			'type'               => 'warning',
			'additional_classes' => array( 'update-nag', 'inline' ),
			'paragraph_wrap'     => true,
		)
	);
}
add_action( 'admin_notices', 'nera_aio_admin_notice_plugin_update', 12 );

// --- Autoloading -------------------------------------------------------------
// Composer is optional; a lightweight PSR-4 fallback keeps the plugin runnable
// without a build step (locked decision: no build step for MVP).
$nera_aio_composer = NERA_AIO_DIR . 'vendor/autoload.php';
if ( is_readable( $nera_aio_composer ) ) {
	require $nera_aio_composer;
}
unset( $nera_aio_composer );

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'Nera\\AllInOne\\';
		$len    = strlen( $prefix );
		if ( 0 !== strncmp( $class, $prefix, $len ) ) {
			return;
		}
		$relative = substr( $class, $len );
		$path     = NERA_AIO_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

// --- Boot --------------------------------------------------------------------
if ( class_exists( \Nera\AllInOne\Plugin::class ) ) {
	\Nera\AllInOne\Plugin::instance()->boot();
}
