<?php
/**
 * Plugin Uninstall Handler
 *
 * Fired when the plugin is uninstalled.
 *
 * @package Specflux_Marketing_Analytics
 */

// If uninstall not called from WordPress, exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete all plugin data for the current site
 *
 * This includes:
 * - Plugin options
 * - Encryption key (irreversibly destroys encrypted credentials)
 * - All transient caches
 * - API rate limit counters
 */
function specflux_mac_uninstall_site() {
	global $wpdb;

	// Delete main plugin options.
	delete_option( 'specflux_mac_settings' );
	delete_option( 'specflux_mac_encryption_key' );
	delete_option( 'specflux_mac_site_version' );

	// Delete encrypted credentials.
	delete_option( 'specflux_mac_credentials_clarity' );
	delete_option( 'specflux_mac_credentials_ga4' );
	delete_option( 'specflux_mac_credentials_gsc' );
	delete_option( 'specflux_mac_credentials_gbp' );

	// Left over from pre-release builds that stored AI provider keys directly.
	// The plugin no longer writes these; removing them keeps uninstall complete.
	delete_option( 'specflux_mac_credentials_claude' );
	delete_option( 'specflux_mac_credentials_openai' );
	delete_option( 'specflux_mac_credentials_gemini' );

	// Delete standalone debug-mode flag.
	delete_option( 'specflux_mac_debug_mode' );

	// Delete OAuth tokens.
	delete_option( 'specflux_mac_oauth_tokens' );

	// Delete Google OAuth credentials.
	delete_option( 'specflux_mac_google_client_id' );
	delete_option( 'specflux_mac_google_client_secret' );
	delete_option( 'specflux_mac_oauth_state' );

	// Delete onboarding and prompt options.
	delete_option( 'specflux_mac_onboarding_complete' );
	delete_option( 'specflux_mac_custom_prompts' );

	// Delete connection and access control options.
	delete_option( 'specflux_mac_ga4_property_id' );
	delete_option( 'specflux_mac_gsc_site_url' );
	delete_option( 'specflux_mac_gbp_locations' );
	delete_option( 'specflux_mac_allowed_roles' );

	// Delete anomaly data.
	delete_option( 'specflux_mac_recent_anomalies' );

	// Delete rate limit counters.
	delete_option( 'specflux_mac_rate_limits' );

	// Delete review prompt state.
	delete_option( 'specflux_mac_review_fetch_count' );
	delete_option( 'specflux_mac_review_first_fetch' );
	delete_option( 'specflux_mac_review_dismissed' );
	delete_option( 'specflux_mac_review_snooze_until' );

	// Agency links (hashes only; the transients that count requests go with the others below).
	delete_option( 'specflux_mac_site_links' );

	// Delete weekly summary email settings.
	delete_option( 'specflux_mac_weekly_summary_enabled' );
	delete_option( 'specflux_mac_weekly_summary_recipients' );

	// Delete all transients (properly escape LIKE patterns).
	$transient_pattern = $wpdb->esc_like( '_transient_specflux_mac_' ) . '%';
	$timeout_pattern   = $wpdb->esc_like( '_transient_timeout_specflux_mac_' ) . '%';

	// Fetch matching transients and delete via API to clear caches.
	$cache_group       = 'specflux_mac_uninstall';
	$cache_key         = 'transient_options';
	$transient_options = wp_cache_get( $cache_key, $cache_group );

	if ( false === $transient_options ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Needed to locate all matching transients for cleanup with transient cache.
		$transient_options = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$transient_pattern,
				$timeout_pattern
			)
		);
		wp_cache_set( $cache_key, $transient_options, $cache_group, MINUTE_IN_SECONDS );
	}

	if ( ! empty( $transient_options ) ) {
		foreach ( $transient_options as $option_name ) {
			delete_option( $option_name );
		}
	}

	// Clear any scheduled cron jobs.
	$scheduled_hooks = array(
		'specflux_mac_daily_cleanup',
		'specflux_mac_refresh_tokens',
	);

	foreach ( $scheduled_hooks as $hook ) {
		$timestamp = wp_next_scheduled( $hook );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, $hook );
		}
	}

	// Weekly summary email.
	wp_clear_scheduled_hook( 'specflux_mac_weekly_summary' );

	// Hourly dashboard warm-up.
	wp_clear_scheduled_hook( 'specflux_mac_warm_dashboards' );

	// Saved dashboards (a private post type; deleting a post deletes its layout meta) and the per-user active dashboard.
	$dashboards = get_posts(
		array(
			'post_type'      => 'specflux_mac_dash',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		)
	);
	foreach ( $dashboards as $dashboard_id ) {
		wp_delete_post( $dashboard_id, true );
	}
	delete_metadata( 'user', 0, 'specflux_mac_active_dashboard', '', true );
	delete_option( 'specflux_mac_dashboards_started' );
	delete_option( 'specflux_mac_default_dashboard' );

	// Drop chat tables.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}specflux_mac_messages" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}specflux_mac_conversations" );
}

/**
 * Delete all plugin data, for every site when uninstalled network-wide.
 */
function specflux_mac_uninstall() {
	if ( ! is_multisite() ) {
		specflux_mac_uninstall_site();
		return;
	}

	// Walk the network in pages so memory stays flat on large networks.
	$offset   = 0;
	$batch    = 100;
	$has_more = true;

	while ( $has_more ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => $batch,
				'offset' => $offset,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			specflux_mac_uninstall_site();
			restore_current_blog();
		}

		$has_more = count( $site_ids ) === $batch;
		$offset  += $batch;
	}
}

specflux_mac_uninstall();
