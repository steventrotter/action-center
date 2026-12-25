<?php
/**
 * Uninstall cleanup for Action Center.
 *
 * Deletes everything the plugin created: all CTA posts (and their post
 * meta), all cta_org / cta_type taxonomy terms, and all plugin options.
 * Runs only when the plugin is deleted from the Plugins screen, never on
 * deactivation.
 *
 * @package Action_Center
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Delete all CTA posts (any status) and their meta.
$cta_ids = get_posts(
	[
		'post_type'      => 'cta',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	]
);
foreach ( $cta_ids as $cta_id ) {
	wp_delete_post( $cta_id, true );
}

// Delete all terms in the plugin's taxonomies. The taxonomies are not
// registered during uninstall, so register minimal stubs first so the
// term API can see them.
register_taxonomy( 'cta_org', 'cta' );
register_taxonomy( 'cta_type', 'cta' );
foreach ( [ 'cta_org', 'cta_type' ] as $cta_taxonomy ) {
	$terms = get_terms(
		[
			'taxonomy'   => $cta_taxonomy,
			'hide_empty' => false,
		]
	);
	if ( ! is_wp_error( $terms ) ) {
		foreach ( $terms as $term ) {
			wp_delete_term( $term->term_id, $cta_taxonomy );
		}
	}
}

// Delete plugin options.
delete_option( 'cta_manager_trim_length' );
delete_option( 'cta_manager_legislator_federal_url' );
delete_option( 'cta_manager_legislator_state_url' );
delete_option( 'cta_manager_action_center_page' );
delete_option( 'cta_manager_default_char_limit' );
delete_option( 'cta_manager_collect_identity' );
delete_option( 'cta_manager_engage_button' );
delete_option( 'cta_manager_engage_show_count' );
delete_option( 'cta_manager_engage_label' );
foreach ( [ 'enabled', 'interval', 'cards', 'bg', 'text', 'accent', 'highlight' ] as $cta_bar_option ) {
	delete_option( 'cta_manager_bar_' . $cta_bar_option );
}
delete_option( 'cta_manager_engage_position' );
delete_option( 'cta_manager_engagement_db_version' );
delete_option( 'cta_manager_engagement_started' );

// Forget the usage-report choice and site ID, and stop the weekly report. Deletion requests the
// server never confirmed (see includes/class-fernwood-usage.php) get one last try first, since the
// list goes with the option.
$cta_usage = get_option( 'fernwood_action_center_usage' );
if ( is_array( $cta_usage ) && ! empty( $cta_usage['forget'] ) && is_array( $cta_usage['forget'] ) ) {
	foreach ( array_filter( $cta_usage['forget'], 'is_string' ) as $cta_usage_site ) {
		wp_remote_post(
			'https://steventrotter.com/fernwood/usage/',
			[
				'timeout'    => 5,
				'user-agent' => 'Fernwood-Usage/1',
				'headers'    => [ 'Content-Type' => 'application/json' ],
				'body'       => wp_json_encode( [ 'v' => 1, 'site' => $cta_usage_site, 'plugin' => 'fernwood-action-center', 'version' => 'uninstall', 'event' => 'opt_out' ] ),
			]
		);
	}
}
delete_option( 'fernwood_action_center_usage' );
wp_clear_scheduled_hook( 'fernwood_action_center_usage_weekly' );
wp_unschedule_hook( 'fernwood_action_center_usage_forget' );

// Drop the engagement table (daily totals) and clear the short-lived rate-limit
// transients, which expire on their own but need not wait.
global $wpdb;
$cta_engagement_table = $wpdb->prefix . 'cta_engagement';
$wpdb->query( "DROP TABLE IF EXISTS {$cta_engagement_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall cleanup of the plugin's own table.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_fac\\_%' OR option_name LIKE '\\_transient\\_timeout\\_fac\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup of the plugin's own transients.

flush_rewrite_rules();
