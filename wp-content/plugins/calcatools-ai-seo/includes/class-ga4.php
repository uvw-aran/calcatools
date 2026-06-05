<?php
/**
 * Google Analytics 4 client — traffic + engagement per page, on the unified auth.
 * Property ID can be set manually or auto-discovered via the Admin API.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_GA4 {

	/** @var CalcaTools_Google_Auth */
	private $auth;

	public function __construct( $auth = null ) {
		$this->auth = $auth instanceof CalcaTools_Google_Auth ? $auth : new CalcaTools_Google_Auth();
	}

	public function property_id() {
		return trim( (string) CalcaTools_AI_SEO_Helpers::get_setting( 'ga4_property_id', '' ) );
	}

	public function is_ready() {
		return 'none' !== $this->auth->mode() && '' !== $this->property_id();
	}

	/**
	 * Auto-discover the GA4 property whose displayName/website matches this host.
	 * Returns the numeric property id (without the "properties/" prefix) or ''.
	 */
	public function discover_property() {
		$res = $this->auth->request(
			'GET',
			'https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200',
			null,
			[ CalcaTools_Google_Auth::SCOPE_ANALYTICS ],
			30
		);
		if ( isset( $res['error'] ) ) {
			calcatools_ai_seo_log( 'GA4 discover error: ' . $res['error'] );
			return '';
		}
		$host       = (string) CalcaTools_AI_SEO_Helpers::home_host();
		$host_token = preg_replace( '/^www\./', '', $host );
		$first      = '';
		foreach ( ( $res['accountSummaries'] ?? [] ) as $acct ) {
			foreach ( ( $acct['propertySummaries'] ?? [] ) as $prop ) {
				$pid  = str_replace( 'properties/', '', (string) ( $prop['property'] ?? '' ) );
				$name = strtolower( (string) ( $prop['displayName'] ?? '' ) );
				if ( '' === $first && $pid ) {
					$first = $pid;
				}
				if ( $host_token && false !== strpos( $name, $host_token ) ) {
					return $pid;
				}
			}
		}
		return $first; // fall back to the first property if no name match
	}

	/**
	 * Per-page sessions + engaged sessions for the window.
	 * @return array<string,array{sessions:int,engaged:int}> keyed by full URL
	 */
	public function page_metrics( $days = 28 ) {
		if ( ! $this->is_ready() ) {
			return [];
		}
		$pid  = $this->property_id();
		$body = [
			'dateRanges' => [ [ 'startDate' => $days . 'daysAgo', 'endDate' => 'today' ] ],
			'dimensions' => [ [ 'name' => 'pagePath' ] ],
			'metrics'    => [ [ 'name' => 'sessions' ], [ 'name' => 'engagedSessions' ] ],
			'limit'      => 5000,
		];
		$res = $this->auth->request(
			'POST',
			'https://analyticsdata.googleapis.com/v1beta/properties/' . rawurlencode( $pid ) . ':runReport',
			$body,
			[ CalcaTools_Google_Auth::SCOPE_ANALYTICS ],
			40
		);
		if ( isset( $res['error'] ) ) {
			calcatools_ai_seo_log( 'GA4 runReport error: ' . $res['error'] );
			return [];
		}
		$out  = [];
		$base = untrailingslashit( home_url() );
		foreach ( ( $res['rows'] ?? [] ) as $row ) {
			$path     = $row['dimensionValues'][0]['value'] ?? '';
			$sessions = (int) ( $row['metricValues'][0]['value'] ?? 0 );
			$engaged  = (int) ( $row['metricValues'][1]['value'] ?? 0 );
			if ( '' === $path ) {
				continue;
			}
			$url         = trailingslashit( $base . '/' . ltrim( $path, '/' ) );
			$out[ $url ] = [ 'sessions' => $sessions, 'engaged' => $engaged ];
		}
		return $out;
	}

	/** Site-wide totals for the dashboard headline. */
	public function totals( $days = 28 ) {
		if ( ! $this->is_ready() ) {
			return null;
		}
		$pid  = $this->property_id();
		$body = [
			'dateRanges' => [ [ 'startDate' => $days . 'daysAgo', 'endDate' => 'today' ] ],
			'metrics'    => [
				[ 'name' => 'sessions' ],
				[ 'name' => 'totalUsers' ],
				[ 'name' => 'engagedSessions' ],
				[ 'name' => 'averageSessionDuration' ],
			],
		];
		$res = $this->auth->request(
			'POST',
			'https://analyticsdata.googleapis.com/v1beta/properties/' . rawurlencode( $pid ) . ':runReport',
			$body,
			[ CalcaTools_Google_Auth::SCOPE_ANALYTICS ],
			30
		);
		if ( isset( $res['error'] ) || empty( $res['rows'][0]['metricValues'] ) ) {
			return null;
		}
		$m = $res['rows'][0]['metricValues'];
		return [
			'sessions'    => (int) ( $m[0]['value'] ?? 0 ),
			'users'       => (int) ( $m[1]['value'] ?? 0 ),
			'engaged'     => (int) ( $m[2]['value'] ?? 0 ),
			'avg_seconds' => (float) ( $m[3]['value'] ?? 0 ),
		];
	}
}
