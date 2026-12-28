<?php
/**
 * Removes plugin options, transients, job state and scheduled actions.
 * Generated images stay in the Media Library and product galleries.
 *
 * @package SocialShot_AI
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// If the old plugin is still installed, removing this renamed copy is a
// rollback rather than the end of the integration. It still needs this data.
if ( file_exists( WP_PLUGIN_DIR . '/socialshot-ai/socialshot-ai.php' ) ) {
	return;
}

delete_option( 'socialshot_ai_api_key' );
delete_option( 'socialshot_ai_settings' );
delete_option( 'socialshot_ai_block' );
delete_transient( 'socialshot_ai_tiers' );
delete_metadata( 'post', 0, '_socialshot_ai_job', '', true );
delete_metadata( 'post', 0, '_socialshot_ai_generation_id', '', true );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	// Empty hook + group cancels every pending action in the plugin's group.
	as_unschedule_all_actions( '', array(), 'socialshot-ai' );
}
