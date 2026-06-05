<?php
/**
 * Performance monitoring engine.
 *
 * Ingests GSC (page + query/page) and GA4 (page sessions/engagement) into local
 * tables, carrying the previous snapshot forward so week-over-week decay can be
 * measured, and derives the signals the optimiser and strategy modules act on:
 * striking-distance keywords, CTR gaps, page decay, and cannibalisation.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_Performance {

	/** @var CalcaTools_GSC */
	private $gsc;
	/** @var CalcaTools_GA4 */
	private $ga4;

	public function __construct( $gsc = null, $ga4 = null ) {
		$this->gsc = $gsc instanceof CalcaTools_GSC ? $gsc : new CalcaTools_GSC();
		$this->ga4 = $ga4 instanceof CalcaTools_GA4 ? $ga4 : new CalcaTools_GA4();
	}

	private function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'calcatools_' . $name;
	}

	/** Approximate organic CTR by position (for CTR-gap detection). */
	private function expected_ctr( $position ) {
		$curve = [ 1 => 0.30, 2 => 0.15, 3 => 0.10, 4 => 0.07, 5 => 0.05, 6 => 0.04, 7 => 0.03, 8 => 0.025, 9 => 0.02, 10 => 0.016 ];
		$p = (int) round( $position );
		if ( $p < 1 ) { $p = 1; }
		if ( $p > 10 ) { return 0.012; }
		return $curve[ $p ];
	}

	/**
	 * Full ingestion pass. Bounded + chunked. Returns a short summary array.
	 */
	public function ingest( $days = 28 ) {
		global $wpdb;
		if ( ! $this->gsc->is_ready() ) {
			calcatools_ai_seo_log( 'Performance: ingest skipped — no Google credential.' );
			return [ 'ok' => false, 'reason' => 'no_credential' ];
		}

		$perf_t  = $this->t( 'perf' );
		$query_t = $this->t( 'queries' );

		// 1. Page-level GSC.
		$pages = $this->gsc->pages( $days, 2000 );
		if ( null === $pages ) {
			return [ 'ok' => false, 'reason' => 'gsc_error' ];
		}

		// Carry previous snapshot forward (position/clicks) for decay deltas.
		$prev = [];
		$existing = $wpdb->get_results( "SELECT url, clicks, position FROM $perf_t LIMIT 5000" );
		foreach ( (array) $existing as $r ) {
			$prev[ $r->url ] = [ 'clicks' => (int) $r->clicks, 'position' => (float) $r->position ];
		}

		// 2. GA4 page metrics (optional).
		$ga = $this->ga4->is_ready() ? $this->ga4->page_metrics( $days ) : [];

		$count = 0;
		foreach ( $pages as $row ) {
			$url         = trailingslashit( $row['keys'][0] ?? '' );
			if ( '' === $url ) { continue; }
			$clicks      = (int) ( $row['clicks'] ?? 0 );
			$impressions = (int) ( $row['impressions'] ?? 0 );
			$ctr         = (float) ( $row['ctr'] ?? 0 );
			$position    = (float) ( $row['position'] ?? 0 );
			$pid         = CalcaTools_AI_SEO_Helpers::url_to_post_id( $url );
			$ptype       = $pid ? get_post_type( $pid ) : '';
			$pc          = isset( $prev[ $url ] ) ? $prev[ $url ]['clicks'] : 0;
			$pp          = isset( $prev[ $url ] ) ? $prev[ $url ]['position'] : 0;
			$g           = $ga[ $url ] ?? ( $ga[ untrailingslashit( $url ) . '/' ] ?? [ 'sessions' => 0, 'engaged' => 0 ] );

			$wpdb->query( $wpdb->prepare(
				"INSERT INTO $perf_t (url, post_id, post_type, clicks, impressions, ctr, position, prev_clicks, prev_position, ga_sessions, ga_engaged, updated_at)
				 VALUES (%s,%d,%s,%d,%d,%f,%f,%d,%f,%d,%d,%s)
				 ON DUPLICATE KEY UPDATE post_id=VALUES(post_id), post_type=VALUES(post_type), clicks=VALUES(clicks),
				 impressions=VALUES(impressions), ctr=VALUES(ctr), position=VALUES(position),
				 prev_clicks=%d, prev_position=%f, ga_sessions=VALUES(ga_sessions), ga_engaged=VALUES(ga_engaged), updated_at=VALUES(updated_at)",
				$url, $pid, $ptype, $clicks, $impressions, $ctr, $position, $pc, $pp,
				(int) $g['sessions'], (int) $g['engaged'], current_time( 'mysql' ), $pc, $pp
			) );
			$count++;
		}

		// 3. Query+page rows (striking distance + cannibalisation source).
		$qrows = $this->gsc->query_page_rows( $days, 8000 );
		if ( is_array( $qrows ) ) {
			$wpdb->query( "TRUNCATE TABLE $query_t" );
			$min_imp = (int) CalcaTools_AI_SEO_Helpers::get_setting( 'min_impressions', 20 );
			foreach ( $qrows as $row ) {
				$impressions = (int) ( $row['impressions'] ?? 0 );
				if ( $impressions < 1 ) { continue; }
				$query = $row['keys'][0] ?? '';
				$url   = trailingslashit( $row['keys'][1] ?? '' );
				if ( '' === $query || '' === $url ) { continue; }
				$wpdb->query( $wpdb->prepare(
					"INSERT INTO $query_t (query, url, clicks, impressions, ctr, position, updated_at) VALUES (%s,%s,%d,%d,%f,%f,%s)",
					$query, $url, (int) ( $row['clicks'] ?? 0 ), $impressions,
					(float) ( $row['ctr'] ?? 0 ), (float) ( $row['position'] ?? 0 ), current_time( 'mysql' )
				) );
			}
		}

		update_option( 'calcatools_ai_seo_last_ingest', current_time( 'mysql' ), false );
		calcatools_ai_seo_log( "Performance: ingested {$count} pages, " . ( is_array( $qrows ) ? count( $qrows ) : 0 ) . ' query rows.' );
		return [ 'ok' => true, 'pages' => $count, 'queries' => is_array( $qrows ) ? count( $qrows ) : 0 ];
	}

	/**
	 * Striking-distance keywords: ranking just off page one with real impressions.
	 * These are the cheapest wins — a small on-page nudge can move them up.
	 */
	public function striking_distance( $limit = 100 ) {
		global $wpdb;
		$min = (float) CalcaTools_AI_SEO_Helpers::get_setting( 'striking_min_pos', 5.0 );
		$max = (float) CalcaTools_AI_SEO_Helpers::get_setting( 'striking_max_pos', 20.0 );
		$imp = (int) CalcaTools_AI_SEO_Helpers::get_setting( 'min_impressions', 20 );
		$query_t = $this->t( 'queries' );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT query, url, clicks, impressions, ctr, position FROM $query_t
			 WHERE position >= %f AND position <= %f AND impressions >= %d
			 ORDER BY impressions DESC LIMIT %d",
			$min, $max, $imp, (int) $limit
		), ARRAY_A );
	}

	/** Pages with strong impressions but CTR well below the expected curve. */
	public function ctr_gaps( $limit = 100 ) {
		global $wpdb;
		$perf_t = $this->t( 'perf' );
		$rows   = $wpdb->get_results( $wpdb->prepare(
			"SELECT url, post_id, clicks, impressions, ctr, position FROM $perf_t
			 WHERE impressions >= %d AND position <= 12 ORDER BY impressions DESC LIMIT 400",
			(int) CalcaTools_AI_SEO_Helpers::get_setting( 'min_impressions', 20 )
		), ARRAY_A );
		$gaps = [];
		foreach ( (array) $rows as $r ) {
			$expected = $this->expected_ctr( $r['position'] );
			if ( (float) $r['ctr'] < 0.5 * $expected && (int) $r['impressions'] >= 30 ) {
				$r['expected_ctr'] = round( $expected, 4 );
				$gaps[] = $r;
				if ( count( $gaps ) >= $limit ) { break; }
			}
		}
		return $gaps;
	}

	/** Pages whose position has slipped materially vs the previous snapshot. */
	public function decaying_pages( $limit = 100 ) {
		global $wpdb;
		$perf_t = $this->t( 'perf' );
		$rows   = $wpdb->get_results( $wpdb->prepare(
			"SELECT url, post_id, post_type, clicks, impressions, ctr, position, prev_clicks, prev_position
			 FROM $perf_t WHERE impressions >= %d AND prev_position > 0
			 ORDER BY (position - prev_position) DESC LIMIT %d",
			(int) CalcaTools_AI_SEO_Helpers::get_setting( 'min_impressions', 20 ), (int) $limit
		), ARRAY_A );
		$out = [];
		foreach ( (array) $rows as $r ) {
			$slip = (float) $r['position'] - (float) $r['prev_position'];
			$click_drop = (int) $r['prev_clicks'] - (int) $r['clicks'];
			if ( $slip >= 2.0 || ( $click_drop > 0 && (int) $r['prev_clicks'] >= 5 && $click_drop >= 0.4 * (int) $r['prev_clicks'] ) ) {
				$r['slip'] = round( $slip, 1 );
				$out[]     = $r;
			}
		}
		return $out;
	}

	/** Queries where 2+ of our own URLs compete (cannibalisation). */
	public function cannibalization( $min_impressions = 30 ) {
		global $wpdb;
		$query_t = $this->t( 'queries' );
		$rows = $wpdb->get_results(
			"SELECT query, url, clicks, impressions, position FROM $query_t ORDER BY query ASC, impressions DESC LIMIT 8000",
			ARRAY_A
		);
		$map = [];
		foreach ( (array) $rows as $r ) {
			$map[ $r['query'] ][] = $r;
		}
		$out = [];
		foreach ( $map as $q => $pages ) {
			if ( count( $pages ) < 2 ) { continue; }
			$sum = 0;
			foreach ( $pages as $p ) { $sum += (int) $p['impressions']; }
			if ( $sum >= $min_impressions ) {
				$out[] = [ 'query' => $q, 'impressions' => $sum, 'pages' => $pages ];
			}
		}
		usort( $out, function ( $a, $b ) { return $b['impressions'] <=> $a['impressions']; } );
		return $out;
	}

	/** Headline counters for the dashboard. */
	public function summary( $days = 28 ) {
		global $wpdb;
		$perf_t = $this->t( 'perf' );
		$tot = $wpdb->get_row( "SELECT SUM(clicks) c, SUM(impressions) i, AVG(NULLIF(position,0)) p, SUM(ga_sessions) s FROM $perf_t", ARRAY_A );
		return [
			'clicks'      => (int) ( $tot['c'] ?? 0 ),
			'impressions' => (int) ( $tot['i'] ?? 0 ),
			'avg_position'=> round( (float) ( $tot['p'] ?? 0 ), 1 ),
			'ga_sessions' => (int) ( $tot['s'] ?? 0 ),
			'last_ingest' => get_option( 'calcatools_ai_seo_last_ingest', '' ),
		];
	}

	/** Striking-distance keywords for one specific URL (used by the optimiser). */
	public function striking_for_url( $url, $limit = 5 ) {
		global $wpdb;
		$query_t = $this->t( 'queries' );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT query, clicks, impressions, ctr, position FROM $query_t
			 WHERE url = %s AND position >= 4 AND position <= 25 ORDER BY impressions DESC LIMIT %d",
			trailingslashit( $url ), (int) $limit
		), ARRAY_A );
	}
}
