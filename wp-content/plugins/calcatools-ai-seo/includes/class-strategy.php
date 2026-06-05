<?php
/**
 * SEO strategy surface.
 *
 * Turns the raw performance + indexing data into an opinionated, ranked plan:
 * what to optimise next, which not-indexed pages need internal links from the
 * hubs, where the cannibalisation is, and which striking-distance queries are
 * content gaps worth a dedicated page. This is the "strategy inside the plugin"
 * the brief asked for.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_Strategy {

	/** @var CalcaTools_Performance */
	private $perf;
	/** @var CalcaTools_Indexing */
	private $indexing;

	public function __construct( $perf = null, $indexing = null ) {
		$this->perf     = $perf instanceof CalcaTools_Performance ? $perf : new CalcaTools_Performance();
		$this->indexing = $indexing instanceof CalcaTools_Indexing ? $indexing : new CalcaTools_Indexing();
	}

	/**
	 * Ranked, human-readable action list with a machine "type" so the dashboard
	 * (and future automation) can act on each item.
	 */
	public function priority_actions( $limit = 25 ) {
		$actions = [];

		// 1. CTR gaps — cheapest clicks: already ranking, just under-clicked.
		foreach ( $this->perf->ctr_gaps( 30 ) as $r ) {
			$actions[] = [
				'type'     => 'ctr_gap',
				'priority' => 90 + min( 9, (int) ( $r['impressions'] / 100 ) ),
				'url'      => $r['url'],
				'detail'   => sprintf( 'Pos %.1f, %d impr, CTR %.1f%% (expected ~%.1f%%) — rewrite title/description.',
					$r['position'], $r['impressions'], $r['ctr'] * 100, $r['expected_ctr'] * 100 ),
			];
		}

		// 2. Striking distance — one nudge to page one.
		foreach ( $this->perf->striking_distance( 40 ) as $r ) {
			$actions[] = [
				'type'     => 'striking',
				'priority' => 80 + min( 9, (int) ( $r['impressions'] / 100 ) ),
				'url'      => $r['url'],
				'detail'   => sprintf( '"%s" at pos %.1f (%d impr) — reinforce on-page for page-one.', $r['query'], $r['position'], $r['impressions'] ),
			];
		}

		// 3. Not-indexed recoverable pages.
		$cov = $this->indexing->coverage_summary();
		foreach ( (array) $cov['by_state'] as $row ) {
			if ( false !== stripos( $row['coverage_state'], 'not indexed' ) || false !== stripos( $row['coverage_state'], 'discovered' ) ) {
				$actions[] = [
					'type'     => 'indexing',
					'priority' => 70,
					'url'      => '',
					'detail'   => sprintf( '%d pages "%s" — resubmit + add hub internal links.', (int) $row['c'], $row['coverage_state'] ),
				];
			}
		}

		// 4. Decay.
		foreach ( $this->perf->decaying_pages( 20 ) as $r ) {
			$actions[] = [
				'type'     => 'decay',
				'priority' => 60,
				'url'      => $r['url'],
				'detail'   => sprintf( 'Slipped +%.1f positions (now %.1f) — refresh content.', $r['slip'], $r['position'] ),
			];
		}

		// 5. Cannibalisation.
		foreach ( array_slice( $this->perf->cannibalization( 40 ), 0, 10 ) as $c ) {
			$actions[] = [
				'type'     => 'cannibalization',
				'priority' => 55,
				'url'      => $c['pages'][0]['url'] ?? '',
				'detail'   => sprintf( '"%s" split across %d pages (%d impr) — consolidate / differentiate.', $c['query'], count( $c['pages'] ), $c['impressions'] ),
			];
		}

		// 6. Genuine blockers.
		foreach ( $this->indexing->blocked_urls( 10 ) as $b ) {
			$actions[] = [
				'type'     => 'blocker',
				'priority' => 95,
				'url'      => $b['url'],
				'detail'   => 'Indexing blocker: ' . $b['blocker'] . ' (' . $b['coverage_state'] . ')',
			];
		}

		usort( $actions, function ( $a, $b ) { return $b['priority'] <=> $a['priority']; } );
		return array_slice( $actions, 0, (int) $limit );
	}

	/**
	 * Pages with impressions but stuck not-indexed / low position and few internal
	 * links — these benefit most from a link off a high-authority hub.
	 */
	public function internal_link_opportunities( $limit = 25 ) {
		global $wpdb;
		$perf_t = $wpdb->prefix . 'calcatools_perf';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT url, post_id, impressions, position FROM $perf_t
			 WHERE post_type = 'tool' AND impressions >= %d AND position > 10
			 ORDER BY impressions DESC LIMIT %d",
			(int) CalcaTools_AI_SEO_Helpers::get_setting( 'min_impressions', 20 ), (int) $limit
		), ARRAY_A );
		$out = [];
		foreach ( (array) $rows as $r ) {
			$pid = (int) $r['post_id'];
			$out[] = [
				'url'    => $r['url'],
				'title'  => $pid ? get_the_title( $pid ) : $r['url'],
				'anchor' => $pid ? strtolower( get_the_title( $pid ) ) : '',
				'detail' => sprintf( '%d impr, pos %.1f', $r['impressions'], $r['position'] ),
			];
		}
		return $out;
	}

	/**
	 * Striking-distance queries whose ranking URL is NOT a dedicated page for that
	 * query — candidate new content / supporting pages.
	 */
	public function content_gaps( $limit = 25 ) {
		$gaps = [];
		foreach ( $this->perf->striking_distance( 200 ) as $r ) {
			$q    = strtolower( trim( $r['query'] ) );
			$slug = sanitize_title( $q );
			$pid  = CalcaTools_AI_SEO_Helpers::url_to_post_id( $r['url'] );
			$page_slug = $pid ? get_post_field( 'post_name', $pid ) : '';
			// If the query doesn't closely match the ranking page slug, it's a gap.
			similar_text( $slug, (string) $page_slug, $pct );
			if ( $pct < 45 && (int) $r['impressions'] >= (int) CalcaTools_AI_SEO_Helpers::get_setting( 'min_impressions', 20 ) ) {
				$gaps[ $q ] = [
					'query'       => $r['query'],
					'impressions' => (int) $r['impressions'],
					'position'    => round( (float) $r['position'], 1 ),
					'ranking_url' => $r['url'],
				];
			}
			if ( count( $gaps ) >= $limit ) { break; }
		}
		return array_values( $gaps );
	}

	public function overview() {
		$summary = $this->perf->summary();
		$cov     = $this->indexing->coverage_summary();
		return [
			'clicks'        => $summary['clicks'],
			'impressions'   => $summary['impressions'],
			'avg_position'  => $summary['avg_position'],
			'ga_sessions'   => $summary['ga_sessions'],
			'last_ingest'   => $summary['last_ingest'],
			'submitted'     => $cov['submitted'],
			'blocked'       => $cov['blocked'],
			'striking'      => count( $this->perf->striking_distance( 500 ) ),
			'ctr_gaps'      => count( $this->perf->ctr_gaps( 500 ) ),
		];
	}
}
