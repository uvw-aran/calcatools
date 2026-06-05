<?php
/**
 * Google Search Console client (Search Analytics + URL Inspection + Sitemaps)
 * built on the unified CalcaTools_Google_Auth credential.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_GSC {

	/** @var CalcaTools_Google_Auth */
	private $auth;
	private $site;

	public function __construct( $auth = null ) {
		$this->auth = $auth instanceof CalcaTools_Google_Auth ? $auth : new CalcaTools_Google_Auth();
		$this->site = defined( 'CALCATOOLS_AI_SEO_SITE' ) ? CALCATOOLS_AI_SEO_SITE : home_url( '/' );
	}

	public function is_ready() {
		return 'none' !== $this->auth->mode();
	}

	private function analytics_url() {
		return 'https://searchconsole.googleapis.com/webmasters/v3/sites/' . rawurlencode( $this->site ) . '/searchAnalytics/query';
	}

	/** Default reporting window ends 2 days back (GSC data latency). */
	private function window( $days ) {
		return [
			'start' => gmdate( 'Y-m-d', strtotime( "-{$days} days" ) ),
			'end'   => gmdate( 'Y-m-d', strtotime( '-2 days' ) ),
		];
	}

	/**
	 * Generic search-analytics query.
	 *
	 * @param array $dimensions e.g. ['page'], ['query'], ['query','page'], ['date']
	 */
	public function query( array $dimensions, $days = 28, $row_limit = 1000, $start_row = 0, $extra = [] ) {
		if ( ! $this->is_ready() ) {
			return null;
		}
		$w    = $this->window( $days );
		$body = array_merge( [
			'startDate'  => $w['start'],
			'endDate'    => $w['end'],
			'dimensions' => $dimensions,
			'rowLimit'   => min( 25000, max( 1, (int) $row_limit ) ),
			'startRow'   => max( 0, (int) $start_row ),
		], $extra );

		$res = $this->auth->request( 'POST', $this->analytics_url(), $body, [ CalcaTools_Google_Auth::SCOPE_WEBMASTERS ], 40 );
		if ( isset( $res['error'] ) ) {
			calcatools_ai_seo_log( 'GSC query error (' . implode( '+', $dimensions ) . '): ' . $res['error'] );
			return null;
		}
		return isset( $res['rows'] ) && is_array( $res['rows'] ) ? $res['rows'] : [];
	}

	public function site_by_date( $days = 28 ) {
		return $this->query( [ 'date' ], $days, 1000 );
	}

	public function top_queries( $days = 28, $limit = 25 ) {
		return $this->query( [ 'query' ], $days, $limit );
	}

	public function pages( $days = 28, $limit = 1000 ) {
		return $this->query( [ 'page' ], $days, $limit );
	}

	public function query_page_rows( $days = 28, $limit = 5000 ) {
		return $this->query( [ 'query', 'page' ], $days, $limit );
	}

	/** Single-page performance (for decay checks). */
	public function page_performance( $url, $days = 28 ) {
		$rows = $this->query( [ 'page' ], $days, 1, 0, [
			'dimensionFilterGroups' => [
				[ 'filters' => [ [ 'dimension' => 'page', 'operator' => 'equals', 'expression' => $url ] ] ],
			],
		] );
		return ( is_array( $rows ) && isset( $rows[0] ) ) ? $rows[0] : null;
	}

	/**
	 * URL Inspection API — returns coverage/index state for a single URL.
	 * Requires the authenticating credential to OWN the property.
	 *
	 * @return array|null { verdict, coverageState, robotsTxtState, indexingState,
	 *                      pageFetchState, lastCrawlTime, canonical }
	 */
	public function inspect_url( $url ) {
		if ( ! $this->is_ready() ) {
			return null;
		}
		$res = $this->auth->request(
			'POST',
			'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
			[ 'inspectionUrl' => $url, 'siteUrl' => $this->site ],
			[ CalcaTools_Google_Auth::SCOPE_WEBMASTERS ],
			40
		);
		if ( isset( $res['error'] ) ) {
			return [ '_error' => $res['error'], '_status' => $res['status'] ?? 0 ];
		}
		$idx = $res['inspectionResult']['indexStatusResult'] ?? [];
		return [
			'verdict'        => $idx['verdict'] ?? '',
			'coverageState'  => $idx['coverageState'] ?? '',
			'robotsTxtState' => $idx['robotsTxtState'] ?? '',
			'indexingState'  => $idx['indexingState'] ?? '',
			'pageFetchState' => $idx['pageFetchState'] ?? '',
			'lastCrawlTime'  => $idx['lastCrawlTime'] ?? '',
			'canonical'      => $idx['googleCanonical'] ?? '',
			'userCanonical'  => $idx['userCanonical'] ?? '',
		];
	}

	/** Submit the XML sitemap to GSC. */
	public function submit_sitemap( $sitemap_url = null ) {
		if ( ! $this->is_ready() ) {
			return false;
		}
		$sitemap_url = $sitemap_url ?: home_url( '/wp-sitemap.xml' );
		$endpoint    = 'https://searchconsole.googleapis.com/webmasters/v3/sites/'
			. rawurlencode( $this->site ) . '/sitemaps/' . rawurlencode( $sitemap_url );
		$res = $this->auth->request( 'PUT', $endpoint, null, [ CalcaTools_Google_Auth::SCOPE_WEBMASTERS ] );
		return ! isset( $res['error'] );
	}
}
