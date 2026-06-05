<?php
/**
 * Shared helpers for CalcaTools AI SEO Studio.
 *
 * Everything here is host-WAF-safe: catalog reads are bounded + chunked +
 * cached (never an unbounded posts_per_page => -1 over the 543-tool CPT, which
 * the shared host's WAF 502-throttles).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_AI_SEO_Helpers {

	const OPT_SETTINGS = 'calcatools_ai_seo_settings';

	/** Default autopilot settings. */
	public static function default_settings() {
		return [
			'autopilot_enabled'   => 1,   // master switch for cron automation
			'auto_index'          => 1,   // bulk index new/updated URLs
			'auto_fix_index'      => 1,   // re-submit discovered/not-indexed
			'auto_optimize'       => 1,   // GSC-driven tool-page optimisation
			'auto_content'        => 1,   // drip-publish from topic queue
			'auto_decay'          => 1,   // refresh decaying blog posts
			'use_gemini'          => 1,   // use Gemini for rewrites (else deterministic)
			'optimize_batch'      => 8,   // tool pages optimised per daily run
			'index_batch'         => 180, // Indexing-API submissions per daily run (quota ~200)
			'decay_batch'         => 5,   // decaying posts refreshed per daily run
			'content_per_run'     => 1,   // articles drip-published per run
			'striking_min_pos'    => 5.0, // striking-distance window (position)
			'striking_max_pos'    => 20.0,
			'min_impressions'     => 20,  // ignore noise below this
			'ga4_property_id'     => '',  // resolved GA4 property (numeric)
		];
	}

	public static function settings() {
		$saved = get_option( self::OPT_SETTINGS, [] );
		if ( ! is_array( $saved ) ) {
			$saved = [];
		}
		return array_merge( self::default_settings(), $saved );
	}

	public static function get_setting( $key, $fallback = null ) {
		$s = self::settings();
		return array_key_exists( $key, $s ) ? $s[ $key ] : $fallback;
	}

	public static function update_settings( array $patch ) {
		$current = self::settings();
		$merged  = array_merge( $current, $patch );
		update_option( self::OPT_SETTINGS, $merged, false );
		return $merged;
	}

	/**
	 * Bounded, cached fetch of the published tool catalogue. Returns a lightweight
	 * array [ ['id','title','slug','url'], ... ] — NOT full WP_Post objects, and
	 * NEVER an unbounded query. Cached 6h; bust via clear_catalog_cache().
	 */
	public static function get_tool_catalog( $force = false ) {
		$cache_key = 'calcatools_ai_seo_catalog';
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		global $wpdb;
		// Direct, indexed, bounded SQL read instead of get_posts(-1).
		$rows = $wpdb->get_results(
			"SELECT ID, post_title, post_name FROM {$wpdb->posts}
			 WHERE post_type = 'tool' AND post_status = 'publish'
			 ORDER BY ID ASC LIMIT 2000"
		);

		$catalog = [];
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$catalog[] = [
					'id'    => (int) $r->ID,
					'title' => (string) $r->post_title,
					'slug'  => (string) $r->post_name,
					'url'   => get_permalink( (int) $r->ID ),
				];
			}
		}

		set_transient( $cache_key, $catalog, 6 * HOUR_IN_SECONDS );
		return $catalog;
	}

	public static function clear_catalog_cache() {
		delete_transient( 'calcatools_ai_seo_catalog' );
	}

	/** All published tool URLs (bounded). */
	public static function get_all_tool_urls() {
		$urls = [];
		foreach ( self::get_tool_catalog() as $t ) {
			if ( ! empty( $t['url'] ) ) {
				$urls[] = $t['url'];
			}
		}
		return $urls;
	}

	/** Resolve a front-end URL to a local post ID (tool or post), or 0. */
	public static function url_to_post_id( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return 0;
		}
		$pid = url_to_postid( $url );
		if ( $pid ) {
			return (int) $pid;
		}
		// Fallback: match by slug for the tool CPT (rewrite can confuse url_to_postid).
		$path = trim( wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$slug = $path ? basename( $path ) : '';
		if ( $slug ) {
			$post = get_page_by_path( $slug, OBJECT, [ 'tool', 'post', 'page' ] );
			if ( $post ) {
				return (int) $post->ID;
			}
		}
		return 0;
	}

	/**
	 * Sanitise a tool slug. Strips the literal backticks the v1 topic queue
	 * wrapped every slug in (`favicon-generator`) which broke every link.
	 */
	public static function clean_slug( $slug ) {
		$slug = trim( (string) $slug );
		$slug = trim( $slug, "`'\" \t\n" );
		return sanitize_title( $slug );
	}

	/** IndexNow key — reuse the one already configured on the site, else generate+persist. */
	public static function indexnow_key() {
		$key = get_option( 'calcatools_ai_seo_indexnow_key', '' );
		if ( $key ) {
			return $key;
		}
		// Try to reuse the Mihdan/IndexNow plugin key if present.
		foreach ( [ 'mihdan_index_now_api_key', 'index_now_api_key', 'indexnow_api_key' ] as $opt ) {
			$v = get_option( $opt );
			if ( is_string( $v ) && strlen( $v ) >= 8 ) {
				update_option( 'calcatools_ai_seo_indexnow_key', $v, false );
				return $v;
			}
		}
		$key = str_replace( '-', '', wp_generate_uuid4() );
		update_option( 'calcatools_ai_seo_indexnow_key', $key, false );
		return $key;
	}

	public static function home_host() {
		return wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/** Small throttle helper to keep request bursts under the host WAF threshold. */
	public static function throttle( $ms = 350 ) {
		usleep( max( 0, (int) $ms ) * 1000 );
	}
}
