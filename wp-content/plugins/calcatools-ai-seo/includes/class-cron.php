<?php
/**
 * Autopilot scheduler.
 *
 * Replaces the v1 two-job cron (drip + 1-post/day decay) with a full daily
 * pipeline, each step gated by the settings toggles and by credential
 * availability, and each bounded so a run never bursts the host WAF:
 *
 *   calcatools_ingest        twicedaily  GSC + GA4 → local performance tables
 *   calcatools_bulk_index    daily       whole-catalogue Indexing API + IndexNow batch
 *   calcatools_autofix       daily       URL-inspection → resubmit not-indexed, flag blockers
 *   calcatools_optimize      daily       GSC-driven tool-page optimisation batch
 *   calcatools_drip_publish  twicedaily  AI blog drip from the topic queue
 *   calcatools_decay_check   daily       refresh a BATCH of decaying posts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_AI_SEO_Cron {

	const EVENTS = [
		'calcatools_ingest'       => 'twicedaily',
		'calcatools_bulk_index'   => 'daily',
		'calcatools_autofix'      => 'daily',
		'calcatools_optimize'     => 'daily',
		'calcatools_drip_publish' => 'twicedaily',
		'calcatools_decay_check'  => 'daily',
		// Legacy v1 hooks are unscheduled in unschedule_all().
	];

	public function __construct() {
		add_action( 'calcatools_ingest', [ $this, 'run_ingest' ] );
		add_action( 'calcatools_bulk_index', [ $this, 'run_bulk_index' ] );
		add_action( 'calcatools_autofix', [ $this, 'run_autofix' ] );
		add_action( 'calcatools_optimize', [ $this, 'run_optimize' ] );
		add_action( 'calcatools_drip_publish', [ $this, 'run_drip_publish' ] );
		add_action( 'calcatools_decay_check', [ $this, 'run_decay_check' ] );
		// Back-compat: if the old hooks are still scheduled, map them.
		add_action( 'calcatools_daily_drip_publish', [ $this, 'run_drip_publish' ] );
		add_action( 'calcatools_daily_decay_check', [ $this, 'run_decay_check' ] );
	}

	public static function schedule_all() {
		$base = time();
		$i    = 0;
		foreach ( self::EVENTS as $hook => $recurrence ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				// Stagger start times so the jobs never fire in the same minute.
				wp_schedule_event( $base + ( ++$i * 600 ), $recurrence, $hook );
			}
		}
	}

	public static function unschedule_all() {
		$hooks = array_merge( array_keys( self::EVENTS ), [ 'calcatools_daily_drip_publish', 'calcatools_daily_decay_check' ] );
		foreach ( $hooks as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	private function enabled( $flag ) {
		return (int) CalcaTools_AI_SEO_Helpers::get_setting( 'autopilot_enabled', 1 )
			&& (int) CalcaTools_AI_SEO_Helpers::get_setting( $flag, 1 );
	}

	// ------------------------------------------------------------------ Jobs

	public function run_ingest() {
		if ( ! (int) CalcaTools_AI_SEO_Helpers::get_setting( 'autopilot_enabled', 1 ) ) { return; }
		( new CalcaTools_Performance() )->ingest( 28 );
	}

	public function run_bulk_index() {
		if ( ! $this->enabled( 'auto_index' ) ) { return; }
		( new CalcaTools_Indexing() )->bulk_index_batch();
	}

	public function run_autofix() {
		if ( ! $this->enabled( 'auto_fix_index' ) ) { return; }
		( new CalcaTools_Indexing() )->auto_fix_batch( 50 );
	}

	public function run_optimize() {
		if ( ! $this->enabled( 'auto_optimize' ) ) { return; }
		( new CalcaTools_Optimizer() )->optimize_batch();
	}

	// ------------------------------------------------------------------ Content

	private function get_or_create_category( $name ) {
		$term = get_term_by( 'name', $name, 'category' );
		if ( $term ) {
			return $term->term_id;
		}
		$new = wp_insert_term( $name, 'category', [ 'slug' => sanitize_title( $name ) ] );
		return is_wp_error( $new ) ? 1 : $new['term_id'];
	}

	public function run_drip_publish() {
		if ( ! $this->enabled( 'auto_content' ) ) { return; }
		global $wpdb;
		$table = $wpdb->prefix . 'calcatools_topics_queue';
		$runs  = max( 1, (int) CalcaTools_AI_SEO_Helpers::get_setting( 'content_per_run', 1 ) );
		for ( $i = 0; $i < $runs; $i++ ) {
			$row = $wpdb->get_row( "SELECT * FROM $table WHERE status = 'pending' ORDER BY id ASC LIMIT 1" );
			if ( ! $row ) {
				calcatools_ai_seo_log( 'Cron: drip queue empty.' );
				return;
			}
			$this->publish_topic( $row );
			CalcaTools_AI_SEO_Helpers::throttle( 500 );
		}
	}

	public function publish_topic( $row ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'calcatools_topics_queue';
		$engine  = new CalcaTools_Content_Engine();
		$slug    = CalcaTools_AI_SEO_Helpers::clean_slug( $row->tool_slug );
		$result  = $engine->generate_article( $row->topic_name, $row->tool_category, $slug );
		if ( ! $result || empty( $result['content'] ) ) {
			calcatools_ai_seo_log( "Cron: content generation failed for '{$row->topic_name}'." );
			return false;
		}
		$html = $engine->auto_link_content( $result['content'] );
		$cat  = $this->get_or_create_category( $row->tool_category );
		$post_id = wp_insert_post( [
			'post_title'    => $row->topic_name,
			'post_content'  => $html,
			'post_status'   => 'publish',
			'post_author'   => 1,
			'post_category' => [ $cat ],
		] );
		if ( is_wp_error( $post_id ) ) {
			calcatools_ai_seo_log( "Cron: post insert error for '{$row->topic_name}': " . $post_id->get_error_message() );
			return false;
		}
		if ( ! empty( $result['tags'] ) ) {
			wp_set_post_tags( $post_id, $result['tags'], false );
		}
		$wpdb->update( $table, [ 'status' => 'published', 'published_post_id' => $post_id ], [ 'id' => $row->id ] );

		// Immediately submit the new post for indexing.
		if ( $this->enabled( 'auto_index' ) ) {
			( new CalcaTools_Indexing() )->ping( get_permalink( $post_id ) );
		}
		calcatools_ai_seo_log( "Cron: published '{$row->topic_name}' (Post ID {$post_id})." );
		return $post_id;
	}

	// ------------------------------------------------------------------ Decay (batched)

	public function run_decay_check() {
		if ( ! $this->enabled( 'auto_decay' ) ) { return; }
		global $wpdb;
		$table = $wpdb->prefix . 'calcatools_topics_queue';
		$gsc   = new CalcaTools_GSC();
		if ( ! $gsc->is_ready() ) {
			calcatools_ai_seo_log( 'Cron: decay check skipped — no Google credential.' );
			return;
		}
		$batch = max( 1, (int) CalcaTools_AI_SEO_Helpers::get_setting( 'decay_batch', 5 ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM $table WHERE status = 'published' AND published_post_id > 0 ORDER BY updated_at ASC LIMIT %d",
			$batch
		) );
		if ( empty( $rows ) ) {
			calcatools_ai_seo_log( 'Cron: decay check — no published posts.' );
			return;
		}
		$engine    = new CalcaTools_Content_Engine();
		$refreshed = 0;
		foreach ( $rows as $row ) {
			$url  = get_permalink( $row->published_post_id );
			$perf = $gsc->page_performance( $url );
			// Touch updated_at so we round-robin through the catalogue.
			$wpdb->update( $table, [ 'status' => 'published' ], [ 'id' => $row->id ] );
			if ( ! $perf ) { continue; }
			$impr = (int) ( $perf['impressions'] ?? 0 );
			$ctr  = (float) ( $perf['ctr'] ?? 0 );
			$pos  = (float) ( $perf['position'] ?? 0 );
			if ( $impr > 100 && ( $ctr < 0.02 || $pos > 15 ) ) {
				$post = get_post( $row->published_post_id );
				$new  = $engine->update_decaying_article( $row->published_post_id, $post->post_content );
				if ( $new ) {
					wp_update_post( [ 'ID' => $row->published_post_id, 'post_content' => $new ] );
					( new CalcaTools_Indexing() )->ping( $url );
					$refreshed++;
				}
			}
			CalcaTools_AI_SEO_Helpers::throttle( 500 );
		}
		calcatools_ai_seo_log( "Cron: decay check processed " . count( $rows ) . " post(s), refreshed {$refreshed}." );
	}
}
