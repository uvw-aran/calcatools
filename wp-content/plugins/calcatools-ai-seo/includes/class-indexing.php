<?php
/**
 * Indexing engine: whole-catalogue bulk submission + auto-fix-indexing.
 *
 *  - Bulk index: submits tool/post URLs via the Google Indexing API (quota-aware,
 *    ~200/day) AND IndexNow (Bing/Yandex/Seznam), chunked + throttled so the host
 *    WAF never sees a burst. Tracks every URL in the {prefix}calcatools_index table.
 *  - Auto-fix: runs the URL Inspection API over the catalogue, and for any URL in
 *    "Discovered/Crawled – currently not indexed" or an error state, re-submits it;
 *    genuine on-page blockers (noindex, canonical mismatch, fetch error) are flagged
 *    instead of being pointlessly resubmitted.
 *  - Self-hosts its IndexNow key at /{key}.txt via a lightweight init handler.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_Indexing {

	/** @var CalcaTools_Google_Auth */
	private $auth;
	/** @var CalcaTools_GSC */
	private $gsc;

	const INDEXING_DAILY_CAP   = 200;  // Google Indexing API publish quota
	const INSPECT_DAILY_CAP    = 1500; // URL Inspection quota headroom

	public function __construct( $auth = null, $gsc = null ) {
		$this->auth = $auth instanceof CalcaTools_Google_Auth ? $auth : new CalcaTools_Google_Auth();
		$this->gsc  = $gsc instanceof CalcaTools_GSC ? $gsc : new CalcaTools_GSC( $this->auth );
	}

	private function t() {
		global $wpdb;
		return $wpdb->prefix . 'calcatools_index';
	}

	// ---------------------------------------------------------------- IndexNow key

	public static function register_indexnow_route() {
		add_action( 'init', [ __CLASS__, 'maybe_serve_indexnow_key' ] );
	}

	public static function maybe_serve_indexnow_key() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
		$key = CalcaTools_AI_SEO_Helpers::indexnow_key();
		if ( $uri && trim( $uri, '/' ) === $key . '.txt' ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html( $key );
			exit;
		}
	}

	private function indexnow_key_location() {
		return home_url( '/' . CalcaTools_AI_SEO_Helpers::indexnow_key() . '.txt' );
	}

	// ---------------------------------------------------------------- Quota

	private function quota_option() {
		return 'calcatools_ai_seo_indexapi_' . gmdate( 'Ymd' );
	}

	public function indexing_quota_used() {
		return (int) get_option( $this->quota_option(), 0 );
	}

	public function indexing_quota_remaining() {
		return max( 0, self::INDEXING_DAILY_CAP - $this->indexing_quota_used() );
	}

	private function bump_indexing_quota( $n = 1 ) {
		update_option( $this->quota_option(), $this->indexing_quota_used() + (int) $n, false );
	}

	// ---------------------------------------------------------------- Submission

	/** Single Google Indexing API publish (URL_UPDATED / URL_DELETED). */
	public function submit_indexing_api( $url, $type = 'URL_UPDATED' ) {
		if ( $this->indexing_quota_remaining() < 1 ) {
			return [ 'ok' => false, 'reason' => 'quota' ];
		}
		$res = $this->auth->request(
			'POST',
			'https://indexing.googleapis.com/v3/urlNotifications:publish',
			[ 'url' => $url, 'type' => $type ],
			[ CalcaTools_Google_Auth::SCOPE_INDEXING ],
			30
		);
		if ( isset( $res['error'] ) ) {
			return [ 'ok' => false, 'reason' => $res['error'], 'status' => $res['status'] ?? 0 ];
		}
		$this->bump_indexing_quota( 1 );
		return [ 'ok' => true ];
	}

	/** IndexNow batch submit (up to 10000 URLs per call; we chunk to 1000). */
	public function submit_indexnow( array $urls ) {
		$urls = array_values( array_unique( array_filter( $urls ) ) );
		if ( empty( $urls ) ) {
			return false;
		}
		$ok   = true;
		$host = CalcaTools_AI_SEO_Helpers::home_host();
		foreach ( array_chunk( $urls, 1000 ) as $chunk ) {
			$resp = wp_remote_post( 'https://api.indexnow.org/indexnow', [
				'timeout' => 30,
				'headers' => [ 'Content-Type' => 'application/json; charset=utf-8' ],
				'body'    => wp_json_encode( [
					'host'        => $host,
					'key'         => CalcaTools_AI_SEO_Helpers::indexnow_key(),
					'keyLocation' => $this->indexnow_key_location(),
					'urlList'     => $chunk,
				] ),
			] );
			if ( is_wp_error( $resp ) ) {
				$ok = false;
			} else {
				$code = (int) wp_remote_retrieve_response_code( $resp );
				if ( $code >= 400 && 429 !== $code ) {
					$ok = false;
				}
			}
			CalcaTools_AI_SEO_Helpers::throttle( 300 );
		}
		return $ok;
	}

	/** Convenience: push a single URL to both engines (used after an optimisation). */
	public function ping( $url ) {
		$this->submit_indexnow( [ $url ] );
		$r = $this->submit_indexing_api( $url );
		$this->record( $url, [ 'indexnow_at' => current_time( 'mysql' ) ] );
		if ( ! empty( $r['ok'] ) ) {
			$this->record( $url, [ 'indexapi_at' => current_time( 'mysql' ) ] );
		}
		return $r;
	}

	// ---------------------------------------------------------------- Ledger

	private function record( $url, array $fields ) {
		global $wpdb;
		$url = trailingslashit( $url );
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->t()} WHERE url = %s", $url ) );
		$fields['updated_at'] = current_time( 'mysql' );
		if ( $existing ) {
			$wpdb->update( $this->t(), $fields, [ 'id' => (int) $existing ] );
		} else {
			$fields['url']     = $url;
			$fields['post_id'] = CalcaTools_AI_SEO_Helpers::url_to_post_id( $url );
			$wpdb->insert( $this->t(), $fields );
		}
	}

	private function ledger_map() {
		global $wpdb;
		$map  = [];
		$rows = $wpdb->get_results( "SELECT url, indexapi_at, inspected_at, coverage_state FROM {$this->t()} LIMIT 5000" );
		foreach ( (array) $rows as $r ) {
			$map[ $r->url ] = $r;
		}
		return $map;
	}

	// ---------------------------------------------------------------- Bulk batch

	/**
	 * Submit the next daily batch of catalogue URLs. Prioritises never-submitted
	 * URLs, then those not pushed to the Indexing API in 14+ days.
	 */
	public function bulk_index_batch( $limit = null ) {
		$limit = null === $limit ? (int) CalcaTools_AI_SEO_Helpers::get_setting( 'index_batch', 180 ) : (int) $limit;
		$limit = min( $limit, $this->indexing_quota_remaining() );
		if ( $limit < 1 ) {
			return [ 'submitted' => 0, 'reason' => 'quota_exhausted' ];
		}

		$urls   = CalcaTools_AI_SEO_Helpers::get_all_tool_urls();
		$ledger = $this->ledger_map();
		$cutoff = strtotime( '-14 days' );

		$never = [];
		$stale = [];
		foreach ( $urls as $u ) {
			$u   = trailingslashit( $u );
			$row = $ledger[ $u ] ?? null;
			if ( ! $row || empty( $row->indexapi_at ) ) {
				$never[] = $u;
			} elseif ( strtotime( $row->indexapi_at ) < $cutoff ) {
				$stale[] = $u;
			}
		}
		$batch = array_slice( array_merge( $never, $stale ), 0, $limit );

		// IndexNow has no meaningful quota — push the whole batch there once.
		if ( $batch ) {
			$this->submit_indexnow( $batch );
		}

		$submitted = 0;
		foreach ( $batch as $u ) {
			$r = $this->submit_indexing_api( $u );
			$fields = [ 'indexnow_at' => current_time( 'mysql' ) ];
			if ( ! empty( $r['ok'] ) ) {
				$fields['indexapi_at'] = current_time( 'mysql' );
				$submitted++;
			}
			$this->record( $u, $fields );
			if ( ! empty( $r['reason'] ) && 'quota' === $r['reason'] ) {
				break;
			}
			CalcaTools_AI_SEO_Helpers::throttle( 250 );
		}

		calcatools_ai_seo_log( "Indexing: bulk batch submitted {$submitted} URLs to the Indexing API (" . count( $batch ) . ' pushed to IndexNow).' );
		return [ 'submitted' => $submitted, 'batch' => count( $batch ), 'never' => count( $never ), 'stale' => count( $stale ) ];
	}

	// ---------------------------------------------------------------- Auto-fix

	private function inspect_quota_option() {
		return 'calcatools_ai_seo_inspect_' . gmdate( 'Ymd' );
	}

	private function inspect_quota_used() {
		return (int) get_option( $this->inspect_quota_option(), 0 );
	}

	private function bump_inspect_quota( $n = 1 ) {
		update_option( $this->inspect_quota_option(), $this->inspect_quota_used() + (int) $n, false );
	}

	/**
	 * Inspect the next batch of URLs, classify coverage, and re-submit anything
	 * that is crawlable-but-not-indexed. Flags true blockers without resubmitting.
	 */
	public function auto_fix_batch( $limit = 50 ) {
		if ( ! $this->gsc->is_ready() ) {
			return [ 'inspected' => 0, 'reason' => 'no_credential' ];
		}
		$remaining = self::INSPECT_DAILY_CAP - $this->inspect_quota_used();
		$limit     = min( (int) $limit, max( 0, $remaining ) );
		if ( $limit < 1 ) {
			return [ 'inspected' => 0, 'reason' => 'inspect_quota' ];
		}

		global $wpdb;
		// Prefer URLs never inspected, then oldest inspected.
		$urls   = CalcaTools_AI_SEO_Helpers::get_all_tool_urls();
		$ledger = $this->ledger_map();
		$never  = [];
		$old    = [];
		$cutoff = strtotime( '-7 days' );
		foreach ( $urls as $u ) {
			$u   = trailingslashit( $u );
			$row = $ledger[ $u ] ?? null;
			if ( ! $row || empty( $row->inspected_at ) ) {
				$never[] = $u;
			} elseif ( strtotime( $row->inspected_at ) < $cutoff ) {
				$old[] = $u;
			}
		}
		$batch = array_slice( array_merge( $never, $old ), 0, $limit );

		$inspected = 0;
		$resubmitted = 0;
		$blocked   = 0;
		$indexed   = 0;
		foreach ( $batch as $u ) {
			$ins = $this->gsc->inspect_url( $u );
			$this->bump_inspect_quota( 1 );
			$inspected++;
			if ( ! is_array( $ins ) || isset( $ins['_error'] ) ) {
				CalcaTools_AI_SEO_Helpers::throttle( 250 );
				continue;
			}
			$coverage = $ins['coverageState'] ?? '';
			$verdict  = $ins['verdict'] ?? '';
			$blocker  = $this->detect_blocker( $ins );

			$fields = [
				'coverage_state' => $coverage,
				'verdict'        => $verdict,
				'blocker'        => $blocker,
				'inspected_at'   => current_time( 'mysql' ),
			];

			$is_indexed = ( false !== stripos( $coverage, 'Submitted and indexed' ) )
				|| ( false !== stripos( $coverage, 'indexed' ) && false === stripos( $coverage, 'not indexed' ) );

			if ( $is_indexed ) {
				$indexed++;
			} elseif ( $blocker ) {
				$blocked++;
			} elseif ( $this->is_recoverable( $coverage ) ) {
				// Crawlable but not indexed → nudge it.
				$this->submit_indexnow( [ $u ] );
				$r = $this->submit_indexing_api( $u );
				$fields['indexnow_at'] = current_time( 'mysql' );
				if ( ! empty( $r['ok'] ) ) {
					$fields['indexapi_at'] = current_time( 'mysql' );
				}
				$resubmitted++;
			}
			$this->record( $u, $fields );
			CalcaTools_AI_SEO_Helpers::throttle( 300 );
		}

		calcatools_ai_seo_log( "Indexing: auto-fix inspected {$inspected} URLs — {$resubmitted} resubmitted, {$blocked} blocked, {$indexed} already indexed." );
		return compact( 'inspected', 'resubmitted', 'blocked', 'indexed' ) + [ 'batch' => count( $batch ) ];
	}

	private function is_recoverable( $coverage ) {
		$coverage = strtolower( $coverage );
		foreach ( [ 'discovered', 'crawled', 'not indexed', 'duplicate', 'crawl anomaly' ] as $needle ) {
			if ( false !== strpos( $coverage, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/** Identify a genuine on-page blocker from an inspection result, else ''. */
	private function detect_blocker( $ins ) {
		if ( ! empty( $ins['robotsTxtState'] ) && 'DISALLOWED' === $ins['robotsTxtState'] ) {
			return 'Blocked by robots.txt';
		}
		if ( ! empty( $ins['indexingState'] ) && in_array( $ins['indexingState'], [ 'BLOCKED_BY_META_TAG', 'BLOCKED_BY_HTTP_HEADER' ], true ) ) {
			return 'noindex directive';
		}
		if ( ! empty( $ins['pageFetchState'] ) && ! in_array( $ins['pageFetchState'], [ 'SUCCESSFUL', '' ], true ) ) {
			return 'Fetch error: ' . $ins['pageFetchState'];
		}
		if ( ! empty( $ins['canonical'] ) && ! empty( $ins['userCanonical'] )
			&& untrailingslashit( $ins['canonical'] ) !== untrailingslashit( $ins['userCanonical'] ) ) {
			return 'Google chose a different canonical';
		}
		return '';
	}

	// ---------------------------------------------------------------- Dashboard

	public function coverage_summary() {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT coverage_state, COUNT(*) c FROM {$this->t()} WHERE coverage_state <> '' GROUP BY coverage_state ORDER BY c DESC", ARRAY_A );
		$blocked = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->t()} WHERE blocker <> ''" );
		$submitted = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->t()} WHERE indexapi_at IS NOT NULL" );
		return [
			'by_state'       => $rows ?: [],
			'blocked'        => $blocked,
			'submitted'      => $submitted,
			'indexing_used'  => $this->indexing_quota_used(),
			'indexing_left'  => $this->indexing_quota_remaining(),
		];
	}

	public function blocked_urls( $limit = 100 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT url, coverage_state, blocker, inspected_at FROM {$this->t()} WHERE blocker <> '' ORDER BY inspected_at DESC LIMIT %d",
			(int) $limit
		), ARRAY_A );
	}
}

CalcaTools_Indexing::register_indexnow_route();
