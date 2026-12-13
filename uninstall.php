<?php
/**
 * Uninstall handler.
 *
 * Removes plugin options, the abandoned-cart table and its scheduled actions
 * when the user clicks "Delete" in the WordPress admin.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Remove everything this plugin stored on the current site.
$sd_ai_newsletter_uninstall_site = static function (): void {
	global $wpdb;

	delete_option( 'sd_ai_newsletter_settings' );
	delete_option( 'sd_ai_newsletter_recovery_unsub' );
	delete_option( 'sd_ai_newsletter_cart_db_version' );

	// Pending recovery and cleanup actions (Action Scheduler is loaded only while WooCommerce is active).
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', [], 'sd-ai-newsletter-recovery' );
	}

	// Abandoned-cart table: emails, names and cart snapshots.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sd_ai_abandoned_carts" );
};

if ( is_multisite() ) {
	foreach ( get_sites( [ 'fields' => 'ids' ] ) as $sd_ai_newsletter_site_id ) {
		switch_to_blog( (int) $sd_ai_newsletter_site_id );
		$sd_ai_newsletter_uninstall_site();
		restore_current_blog();
	}
} else {
	$sd_ai_newsletter_uninstall_site();
}

// Cached personalization results live in the object cache and transients.
// Object-cache entries expire on flush; transients matching our group prefix
// will expire naturally within their 7-day TTL.
