<?php
/**
 * Plugin Name: CalcaTools AI SEO Studio
 * Plugin URI: https://calcatools.com/
 * Description: Autopilot SEO engine — unified Google auth (GSC + Indexing + GA4), keyword/page performance monitoring, whole-catalog bulk indexing, auto-fix indexing, GSC-driven tool-page optimization, AI content generation, and an SEO strategy dashboard.
 * Version: 2.0.0
 * Author: Aranimus Tech Solutions
 * Text Domain: calcatools-ai-seo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

define( 'CALCATOOLS_AI_SEO_VERSION', '2.0.0' );
define( 'CALCATOOLS_AI_SEO_PATH', plugin_dir_path( __FILE__ ) );
define( 'CALCATOOLS_AI_SEO_URL', plugin_dir_url( __FILE__ ) );
define( 'CALCATOOLS_AI_SEO_SITE', 'https://calcatools.com/' );

// ---------------------------------------------------------------------------
// Class includes
// ---------------------------------------------------------------------------
require_once CALCATOOLS_AI_SEO_PATH . 'includes/helpers.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-gemini-api.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-google-auth.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-gsc.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-ga4.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-performance.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-indexing.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-optimizer.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-strategy.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-content-engine.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-cron.php';
require_once CALCATOOLS_AI_SEO_PATH . 'includes/class-admin.php';

/**
 * Activation: create custom tables + schedule the autopilot cron events.
 */
function calcatools_ai_seo_activate() {
	global $wpdb;
	$charset_collate = $wpdb->get_charset_collate();
	require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

	$topics = $wpdb->prefix . 'calcatools_topics_queue';
	dbDelta( "CREATE TABLE $topics (
		id mediumint(9) NOT NULL AUTO_INCREMENT,
		topic_name text NOT NULL,
		tool_slug varchar(255) NOT NULL,
		tool_category varchar(255) NOT NULL,
		status varchar(50) DEFAULT 'pending' NOT NULL,
		published_post_id bigint(20) DEFAULT 0 NOT NULL,
		created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
		updated_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
		PRIMARY KEY  (id)
	) $charset_collate;" );

	// Page-level GSC + GA4 performance snapshot (current vs previous period).
	$perf = $wpdb->prefix . 'calcatools_perf';
	dbDelta( "CREATE TABLE $perf (
		id bigint(20) NOT NULL AUTO_INCREMENT,
		url varchar(255) NOT NULL,
		post_id bigint(20) DEFAULT 0 NOT NULL,
		post_type varchar(32) DEFAULT '' NOT NULL,
		clicks int(11) DEFAULT 0 NOT NULL,
		impressions int(11) DEFAULT 0 NOT NULL,
		ctr float DEFAULT 0 NOT NULL,
		position float DEFAULT 0 NOT NULL,
		prev_clicks int(11) DEFAULT 0 NOT NULL,
		prev_position float DEFAULT 0 NOT NULL,
		ga_sessions int(11) DEFAULT 0 NOT NULL,
		ga_engaged int(11) DEFAULT 0 NOT NULL,
		updated_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY url (url)
	) $charset_collate;" );

	// Query+page rows — striking distance, CTR gaps, cannibalization.
	$queries = $wpdb->prefix . 'calcatools_queries';
	dbDelta( "CREATE TABLE $queries (
		id bigint(20) NOT NULL AUTO_INCREMENT,
		query varchar(255) NOT NULL,
		url varchar(255) NOT NULL,
		clicks int(11) DEFAULT 0 NOT NULL,
		impressions int(11) DEFAULT 0 NOT NULL,
		ctr float DEFAULT 0 NOT NULL,
		position float DEFAULT 0 NOT NULL,
		updated_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
		PRIMARY KEY  (id),
		KEY query (query),
		KEY url (url)
	) $charset_collate;" );

	// Indexing / coverage ledger.
	$index = $wpdb->prefix . 'calcatools_index';
	dbDelta( "CREATE TABLE $index (
		id bigint(20) NOT NULL AUTO_INCREMENT,
		url varchar(255) NOT NULL,
		post_id bigint(20) DEFAULT 0 NOT NULL,
		coverage_state varchar(120) DEFAULT '' NOT NULL,
		verdict varchar(60) DEFAULT '' NOT NULL,
		blocker varchar(255) DEFAULT '' NOT NULL,
		indexnow_at datetime DEFAULT NULL,
		indexapi_at datetime DEFAULT NULL,
		inspected_at datetime DEFAULT NULL,
		updated_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY url (url)
	) $charset_collate;" );

	// Optimizer action log.
	$opt = $wpdb->prefix . 'calcatools_optimize';
	dbDelta( "CREATE TABLE $opt (
		id bigint(20) NOT NULL AUTO_INCREMENT,
		post_id bigint(20) DEFAULT 0 NOT NULL,
		url varchar(255) DEFAULT '' NOT NULL,
		field varchar(60) DEFAULT '' NOT NULL,
		old_val text NULL,
		new_val text NULL,
		reason varchar(255) DEFAULT '' NOT NULL,
		source varchar(32) DEFAULT '' NOT NULL,
		created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
		PRIMARY KEY  (id),
		KEY post_id (post_id)
	) $charset_collate;" );

	CalcaTools_AI_SEO_Cron::schedule_all();
	update_option( 'calcatools_ai_seo_db_version', CALCATOOLS_AI_SEO_VERSION, false );
}
register_activation_hook( __FILE__, 'calcatools_ai_seo_activate' );

/**
 * Deactivation: clear all scheduled events.
 */
function calcatools_ai_seo_deactivate() {
	CalcaTools_AI_SEO_Cron::unschedule_all();
}
register_deactivation_hook( __FILE__, 'calcatools_ai_seo_deactivate' );

/**
 * Run a lightweight DB/cron upgrade check on load so an FTP file-copy upgrade
 * (no re-activation) still creates the new tables and schedules new events.
 */
add_action( 'plugins_loaded', 'calcatools_ai_seo_maybe_upgrade', 5 );
function calcatools_ai_seo_maybe_upgrade() {
	if ( get_option( 'calcatools_ai_seo_db_version' ) !== CALCATOOLS_AI_SEO_VERSION ) {
		if ( function_exists( 'calcatools_ai_seo_activate' ) ) {
			calcatools_ai_seo_activate();
		}
	}
}

// Initialize components.
new CalcaTools_AI_SEO_Admin();
new CalcaTools_AI_SEO_Cron();

/**
 * Remove category/taxonomy feed links to prevent crawler 404s on rewritten URLs.
 */
add_action( 'init', 'calcatools_seo_clean_feeds' );
function calcatools_seo_clean_feeds() {
	remove_action( 'wp_head', 'feed_links_extra', 3 );
}

/**
 * Global logging utility (kept compatible with v1). Stores the most recent 200
 * lines in an option for the dashboard activity feed.
 */
function calcatools_ai_seo_log( $message ) {
	$logs = get_option( 'calcatools_ai_seo_logs', [] );
	if ( ! is_array( $logs ) ) {
		$logs = [];
	}
	array_unshift( $logs, [
		'time'    => current_time( 'mysql' ),
		'message' => is_scalar( $message ) ? (string) $message : wp_json_encode( $message ),
	] );
	if ( count( $logs ) > 200 ) {
		$logs = array_slice( $logs, 0, 200 );
	}
	update_option( 'calcatools_ai_seo_logs', $logs, false );
}
