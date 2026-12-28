<?php
/**
 * Uninstall cleanup for XML Feeds for WooCommerce.
 *
 * Removes the plugin's options, scheduled actions and run staging files.
 * Published feed XML files and the JPEG cache are KEPT by default: deleting and re-uploading the plugin
 * (a common way to update a GitHub-distributed plugin) must not break the feed URLs that Google, Meta and
 * Árukereső fetch. To remove them as well, add this to wp-config.php before deleting the plugin:
 *
 *     define( 'XFW_UNINSTALL_DELETE_FILES', true );
 *
 * @package XMLFeedsWooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'xfw_settings', 'xfw_category_map', 'xfw_run_state', 'xfw_run_lock', 'xfw_local_published', 'xfw_local_mutex' ) as $xfw_opt ) {
	delete_option( $xfw_opt );
}

$xfw_hooks = array( 'xfw_nightly_start', 'xfw_second_start', 'xfw_run_batch' );
foreach ( $xfw_hooks as $xfw_hook ) {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( $xfw_hook );
	}
	wp_unschedule_hook( $xfw_hook );
}

// If Action Scheduler is not loaded (e.g. WooCommerce already deactivated), drop pending actions directly.
global $wpdb;
$xfw_as_table = $wpdb->prefix . 'actionscheduler_actions';
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $xfw_as_table ) ) ) === $xfw_as_table ) {
	$xfw_placeholders = implode( ',', array_fill( 0, count( $xfw_hooks ), '%s' ) );
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$xfw_as_table} WHERE status = 'pending' AND hook IN ({$xfw_placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$xfw_hooks
		)
	);
}

if ( ! function_exists( 'xfw_uninstall_rmdir' ) ) {
	/**
	 * Recursively delete a directory without ever following symlinks.
	 */
	function xfw_uninstall_rmdir( string $dir ): void {
		if ( is_link( $dir ) ) {
			@unlink( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				xfw_uninstall_rmdir( $path );
			} else {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
}

$xfw_uploads = wp_upload_dir( null, false );
if ( empty( $xfw_uploads['error'] ) && ! empty( $xfw_uploads['basedir'] ) ) {
	$xfw_base = trailingslashit( $xfw_uploads['basedir'] ) . 'xml-feeds';
	xfw_uninstall_rmdir( $xfw_base . '/runs' );
	if ( defined( 'XFW_UNINSTALL_DELETE_FILES' ) && XFW_UNINSTALL_DELETE_FILES ) {
		xfw_uninstall_rmdir( $xfw_base );
	}
}
