<?php
/**
 * Admin dashboard for CalcaTools AI SEO Studio v2.
 *
 * Real connection status (actually calls sites.list — no more "file exists =>
 * green"), plus tabs for Strategy, Performance (GSC + GA4), Indexing, Optimisation,
 * Content, and Settings (credential setup + autopilot toggles).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_AI_SEO_Admin {

	const NONCE = 'calcatools_ai_seo_nonce';

	public function __construct() {
		add_action( 'admin_menu', [ $this, 'add_admin_menu' ] );

		$ajax = [
			'get_logs', 'test_connection', 'run_ingest', 'run_index', 'run_autofix',
			'run_optimize', 'run_all', 'force_publish', 'save_settings', 'save_oauth',
			'discover_ga4', 'delete_queue_item',
		];
		foreach ( $ajax as $a ) {
			add_action( 'wp_ajax_calcatools_' . $a, [ $this, 'ajax_' . $a ] );
		}
	}

	public function add_admin_menu() {
		add_menu_page(
			'AI SEO Studio',
			'AI SEO Studio',
			'manage_options',
			'calcatools-ai-seo',
			[ $this, 'render_admin_page' ],
			'dashicons-chart-area',
			3
		);
	}

	private function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized', 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
	}

	// ----------------------------------------------------------------- AJAX

	public function ajax_get_logs() {
		$this->guard();
		wp_send_json_success( array_slice( (array) get_option( 'calcatools_ai_seo_logs', [] ), 0, 60 ) );
	}

	public function ajax_test_connection() {
		$this->guard();
		delete_transient( 'calcatools_gauth_oauth_tok' );
		$res = ( new CalcaTools_Google_Auth() )->connection_test( true );
		wp_send_json_success( $res );
	}

	public function ajax_run_ingest() {
		$this->guard();
		wp_send_json_success( ( new CalcaTools_Performance() )->ingest( 28 ) );
	}

	public function ajax_run_index() {
		$this->guard();
		wp_send_json_success( ( new CalcaTools_Indexing() )->bulk_index_batch() );
	}

	public function ajax_run_autofix() {
		$this->guard();
		wp_send_json_success( ( new CalcaTools_Indexing() )->auto_fix_batch( 30 ) );
	}

	public function ajax_run_optimize() {
		$this->guard();
		wp_send_json_success( ( new CalcaTools_Optimizer() )->optimize_batch() );
	}

	public function ajax_run_all() {
		$this->guard();
		$out = [];
		$out['ingest']   = ( new CalcaTools_Performance() )->ingest( 28 );
		$out['index']    = ( new CalcaTools_Indexing() )->bulk_index_batch();
		$out['autofix']  = ( new CalcaTools_Indexing() )->auto_fix_batch( 20 );
		$out['optimize'] = ( new CalcaTools_Optimizer() )->optimize_batch();
		wp_send_json_success( $out );
	}

	public function ajax_force_publish() {
		$this->guard();
		global $wpdb;
		$id    = (int) ( $_POST['queue_id'] ?? 0 );
		$table = $wpdb->prefix . 'calcatools_topics_queue';
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ) );
		if ( ! $row ) {
			wp_send_json_error( 'Queue item not found' );
		}
		$pid = ( new CalcaTools_AI_SEO_Cron() )->publish_topic( $row );
		$pid ? wp_send_json_success( [ 'post_id' => $pid ] ) : wp_send_json_error( 'Generation failed (check logs / Gemini quota)' );
	}

	public function ajax_save_settings() {
		$this->guard();
		$bool = [ 'autopilot_enabled', 'auto_index', 'auto_fix_index', 'auto_optimize', 'auto_content', 'auto_decay', 'use_gemini' ];
		$int  = [ 'optimize_batch', 'index_batch', 'decay_batch', 'content_per_run', 'min_impressions' ];
		$flt  = [ 'striking_min_pos', 'striking_max_pos' ];
		$patch = [];
		foreach ( $bool as $k ) { $patch[ $k ] = empty( $_POST[ $k ] ) ? 0 : 1; }
		foreach ( $int as $k ) { if ( isset( $_POST[ $k ] ) ) { $patch[ $k ] = max( 0, (int) $_POST[ $k ] ); } }
		foreach ( $flt as $k ) { if ( isset( $_POST[ $k ] ) ) { $patch[ $k ] = (float) $_POST[ $k ]; } }
		if ( isset( $_POST['ga4_property_id'] ) ) {
			$patch['ga4_property_id'] = preg_replace( '/[^0-9]/', '', (string) $_POST['ga4_property_id'] );
		}
		wp_send_json_success( CalcaTools_AI_SEO_Helpers::update_settings( $patch ) );
	}

	public function ajax_save_oauth() {
		$this->guard();
		$cid = sanitize_text_field( $_POST['client_id'] ?? '' );
		$cs  = sanitize_text_field( $_POST['client_secret'] ?? '' );
		$rt  = sanitize_text_field( $_POST['refresh_token'] ?? '' );
		$em  = sanitize_email( $_POST['email'] ?? '' );
		if ( ! $cid || ! $cs || ! $rt ) {
			wp_send_json_error( 'client_id, client_secret and refresh_token are all required.' );
		}
		CalcaTools_Google_Auth::save_oauth( $cid, $cs, $rt, $em );
		wp_send_json_success( ( new CalcaTools_Google_Auth() )->connection_test( true ) );
	}

	public function ajax_discover_ga4() {
		$this->guard();
		$pid = ( new CalcaTools_GA4() )->discover_property();
		if ( $pid ) {
			CalcaTools_AI_SEO_Helpers::update_settings( [ 'ga4_property_id' => $pid ] );
			wp_send_json_success( [ 'property_id' => $pid ] );
		}
		wp_send_json_error( 'No GA4 property found for this account/credential.' );
	}

	public function ajax_delete_queue_item() {
		$this->guard();
		global $wpdb;
		$id = (int) ( $_POST['queue_id'] ?? 0 );
		$wpdb->delete( $wpdb->prefix . 'calcatools_topics_queue', [ 'id' => $id ], [ '%d' ] );
		wp_send_json_success();
	}

	// ----------------------------------------------------------------- Render

	public function render_admin_page() {
		$auth     = new CalcaTools_Google_Auth();
		$conn     = $auth->connection_test();
		$perf     = new CalcaTools_Performance();
		$strategy = new CalcaTools_Strategy( $perf );
		$indexing = new CalcaTools_Indexing();
		$optimizer = new CalcaTools_Optimizer( $perf );
		$settings = CalcaTools_AI_SEO_Helpers::settings();

		$overview = $strategy->overview();
		$actions  = $strategy->priority_actions( 20 );
		$coverage = $indexing->coverage_summary();
		$nonce    = wp_create_nonce( self::NONCE );

		global $wpdb;
		$qtable    = $wpdb->prefix . 'calcatools_topics_queue';
		$q_total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $qtable" );
		$q_pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $qtable WHERE status='pending'" );
		$queue     = $wpdb->get_results( "SELECT * FROM $qtable ORDER BY id ASC LIMIT 25" );
		$opt_changes = $optimizer->recent_changes( 30 );
		$opt_total   = $optimizer->total_changes();
		$catalog_n   = count( CalcaTools_AI_SEO_Helpers::get_tool_catalog() );

		$badge = $conn['connected'] && $conn['has_property']
			? '<span class="cz-badge cz-green">● Connected</span>'
			: ( $conn['connected'] ? '<span class="cz-badge cz-amber">● Auth, no property</span>' : '<span class="cz-badge cz-red">● Disconnected</span>' );
		?>
		<div class="wrap cz">
			<style>
				.cz{--b:#2563eb;--g:#16a34a;--r:#dc2626;--a:#d97706;--bd:#e2e8f0;--mut:#64748b;font-family:-apple-system,Segoe UI,Roboto,sans-serif;max-width:1180px;}
				.cz h1{font-size:22px;margin:14px 0 4px;}
				.cz .cz-sub{color:var(--mut);margin:0 0 16px;font-size:13px;}
				.cz-badge{display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;}
				.cz-green{background:#dcfce7;color:#166534;}.cz-red{background:#fee2e2;color:#991b1b;}.cz-amber{background:#fef3c7;color:#92400e;}
				.cz-tabs{display:flex;gap:4px;border-bottom:2px solid var(--bd);margin:18px 0 0;flex-wrap:wrap;}
				.cz-tab{padding:9px 16px;cursor:pointer;border:0;background:none;font-size:14px;color:var(--mut);border-bottom:2px solid transparent;margin-bottom:-2px;font-weight:600;}
				.cz-tab.on{color:var(--b);border-bottom-color:var(--b);}
				.cz-panel{display:none;padding:18px 0;}.cz-panel.on{display:block;}
				.cz-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin:6px 0 14px;}
				.cz-card{background:#fff;border:1px solid var(--bd);border-radius:10px;padding:14px;}
				.cz-card .k{font-size:12px;color:var(--mut);}.cz-card .v{font-size:22px;font-weight:700;margin-top:3px;}
				.cz-tbl{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--bd);border-radius:10px;overflow:hidden;font-size:13px;}
				.cz-tbl th,.cz-tbl td{text-align:left;padding:9px 12px;border-bottom:1px solid var(--bd);vertical-align:top;}
				.cz-tbl th{background:#f8fafc;font-size:12px;color:var(--mut);}
				.cz-tbl tr:last-child td{border-bottom:0;}
				.cz-btn{background:var(--b);color:#fff;border:0;padding:8px 14px;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;}
				.cz-btn.sec{background:#fff;color:var(--b);border:1px solid var(--b);}
				.cz-btn:disabled{opacity:.5;cursor:not-allowed;}
				.cz-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:8px 0 14px;}
				.cz-pill{font-size:11px;padding:2px 8px;border-radius:6px;background:#f1f5f9;color:#475569;font-weight:600;}
				.cz-form label{display:block;font-size:13px;font-weight:600;margin:10px 0 4px;}
				.cz-form input[type=text],.cz-form input[type=number],.cz-form textarea{width:100%;max-width:560px;padding:8px;border:1px solid var(--bd);border-radius:7px;font-family:monospace;font-size:12px;}
				.cz-toggle{display:flex;gap:8px;align-items:center;margin:7px 0;font-size:13px;}
				.cz-term{background:#0f172a;color:#cbd5e1;border-radius:10px;padding:12px;font-family:monospace;font-size:12px;max-height:260px;overflow:auto;}
				.cz-hint{background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:10px 12px;font-size:12.5px;color:#1e3a8a;margin:8px 0;}
				.cz-mut{color:var(--mut);font-size:12px;}
			</style>

			<h1>CalcaTools AI SEO Studio <span class="cz-pill">v<?php echo esc_html( CALCATOOLS_AI_SEO_VERSION ); ?></span> <?php echo $badge; // phpcs:ignore ?></h1>
			<p class="cz-sub"><?php echo esc_html( $conn['message'] ); ?> · Credential: <code><?php echo esc_html( $conn['account'] ); ?></code> (<?php echo esc_html( $conn['mode'] ); ?>) · Catalogue: <?php echo (int) $catalog_n; ?> tools</p>

			<div class="cz-row">
				<button class="cz-btn" data-run="run_all">▶ Run full pipeline now</button>
				<button class="cz-btn sec" data-run="test_connection">Test connection</button>
				<button class="cz-btn sec" data-run="run_ingest">Sync GSC + GA4</button>
				<button class="cz-btn sec" data-run="run_index">Bulk index batch</button>
				<button class="cz-btn sec" data-run="run_autofix">Auto-fix indexing</button>
				<button class="cz-btn sec" data-run="run_optimize">Optimise tool pages</button>
				<span id="cz-status" class="cz-mut"></span>
			</div>

			<div class="cz-tabs">
				<button class="cz-tab on" data-tab="strategy">Strategy</button>
				<button class="cz-tab" data-tab="perf">Performance</button>
				<button class="cz-tab" data-tab="indexing">Indexing</button>
				<button class="cz-tab" data-tab="optimize">Optimisation <span class="cz-pill"><?php echo (int) $opt_total; ?></span></button>
				<button class="cz-tab" data-tab="content">Content <span class="cz-pill"><?php echo (int) $q_pending; ?></span></button>
				<button class="cz-tab" data-tab="settings">Settings</button>
			</div>

			<!-- STRATEGY -->
			<div class="cz-panel on" data-panel="strategy">
				<div class="cz-cards">
					<div class="cz-card"><div class="k">Clicks (28d)</div><div class="v"><?php echo number_format( $overview['clicks'] ); ?></div></div>
					<div class="cz-card"><div class="k">Impressions</div><div class="v"><?php echo number_format( $overview['impressions'] ); ?></div></div>
					<div class="cz-card"><div class="k">Avg position</div><div class="v"><?php echo esc_html( $overview['avg_position'] ); ?></div></div>
					<div class="cz-card"><div class="k">GA4 sessions</div><div class="v"><?php echo number_format( $overview['ga_sessions'] ); ?></div></div>
					<div class="cz-card"><div class="k">Striking-distance</div><div class="v"><?php echo (int) $overview['striking']; ?></div></div>
					<div class="cz-card"><div class="k">CTR gaps</div><div class="v"><?php echo (int) $overview['ctr_gaps']; ?></div></div>
				</div>
				<h3>Priority actions</h3>
				<?php if ( empty( $actions ) ) : ?>
					<div class="cz-hint">No actions yet. Connect a Google credential (Settings) and run <strong>Sync GSC + GA4</strong> to populate strategy from live data.</div>
				<?php else : ?>
					<table class="cz-tbl"><thead><tr><th>Priority</th><th>Type</th><th>Detail</th><th>URL</th></tr></thead><tbody>
					<?php foreach ( $actions as $a ) : ?>
						<tr>
							<td><?php echo (int) $a['priority']; ?></td>
							<td><span class="cz-pill"><?php echo esc_html( $a['type'] ); ?></span></td>
							<td><?php echo esc_html( $a['detail'] ); ?></td>
							<td><?php echo $a['url'] ? '<a href="' . esc_url( $a['url'] ) . '" target="_blank">open</a>' : '—'; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php endif; ?>
			</div>

			<!-- PERFORMANCE -->
			<div class="cz-panel" data-panel="perf">
				<h3>Striking-distance keywords <span class="cz-mut">(positions <?php echo esc_html( $settings['striking_min_pos'] ); ?>–<?php echo esc_html( $settings['striking_max_pos'] ); ?>)</span></h3>
				<?php $sd = $perf->striking_distance( 40 ); ?>
				<table class="cz-tbl"><thead><tr><th>Query</th><th>Pos</th><th>Impr</th><th>CTR</th><th>Page</th></tr></thead><tbody>
				<?php if ( empty( $sd ) ) : ?><tr><td colspan="5" class="cz-mut">No data yet — run a sync.</td></tr><?php endif; ?>
				<?php foreach ( $sd as $r ) : ?>
					<tr><td><?php echo esc_html( $r['query'] ); ?></td><td><?php echo esc_html( round( $r['position'], 1 ) ); ?></td><td><?php echo (int) $r['impressions']; ?></td><td><?php echo esc_html( round( $r['ctr'] * 100, 1 ) ); ?>%</td><td><a href="<?php echo esc_url( $r['url'] ); ?>" target="_blank">open</a></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<h3 style="margin-top:18px;">Cannibalisation</h3>
				<?php $can = array_slice( $perf->cannibalization( 30 ), 0, 12 ); ?>
				<table class="cz-tbl"><thead><tr><th>Query</th><th>Pages</th><th>Impr</th></tr></thead><tbody>
				<?php if ( empty( $can ) ) : ?><tr><td colspan="3" class="cz-mut">None detected.</td></tr><?php endif; ?>
				<?php foreach ( $can as $c ) : ?>
					<tr><td><?php echo esc_html( $c['query'] ); ?></td><td><?php echo count( $c['pages'] ); ?></td><td><?php echo (int) $c['impressions']; ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			</div>

			<!-- INDEXING -->
			<div class="cz-panel" data-panel="indexing">
				<div class="cz-cards">
					<div class="cz-card"><div class="k">Submitted (Indexing API)</div><div class="v"><?php echo (int) $coverage['submitted']; ?></div></div>
					<div class="cz-card"><div class="k">Quota today</div><div class="v"><?php echo (int) $coverage['indexing_used']; ?>/<?php echo (int) ( $coverage['indexing_used'] + $coverage['indexing_left'] ); ?></div></div>
					<div class="cz-card"><div class="k">Blockers flagged</div><div class="v"><?php echo (int) $coverage['blocked']; ?></div></div>
				</div>
				<h3>Coverage states (from URL Inspection)</h3>
				<table class="cz-tbl"><thead><tr><th>State</th><th>Count</th></tr></thead><tbody>
				<?php if ( empty( $coverage['by_state'] ) ) : ?><tr><td colspan="2" class="cz-mut">Run Auto-fix indexing to populate coverage.</td></tr><?php endif; ?>
				<?php foreach ( (array) $coverage['by_state'] as $s ) : ?>
					<tr><td><?php echo esc_html( $s['coverage_state'] ); ?></td><td><?php echo (int) $s['c']; ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<h3 style="margin-top:18px;">Flagged blockers</h3>
				<table class="cz-tbl"><thead><tr><th>URL</th><th>Blocker</th><th>State</th></tr></thead><tbody>
				<?php $bl = $indexing->blocked_urls( 40 ); if ( empty( $bl ) ) : ?><tr><td colspan="3" class="cz-mut">No blockers — clean.</td></tr><?php endif; ?>
				<?php foreach ( $bl as $b ) : ?>
					<tr><td><a href="<?php echo esc_url( $b['url'] ); ?>" target="_blank"><?php echo esc_html( $b['url'] ); ?></a></td><td><?php echo esc_html( $b['blocker'] ); ?></td><td><?php echo esc_html( $b['coverage_state'] ); ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			</div>

			<!-- OPTIMISATION -->
			<div class="cz-panel" data-panel="optimize">
				<p class="cz-mut">Recent changes the engine wrote to your tool pages (title / description / keywords / FAQ), driven by GSC signals. Total: <strong><?php echo (int) $opt_total; ?></strong>.</p>
				<table class="cz-tbl"><thead><tr><th>When</th><th>Field</th><th>Reason</th><th>New value</th><th>Src</th><th>Page</th></tr></thead><tbody>
				<?php if ( empty( $opt_changes ) ) : ?><tr><td colspan="6" class="cz-mut">No optimisations yet — run "Optimise tool pages".</td></tr><?php endif; ?>
				<?php foreach ( $opt_changes as $c ) : ?>
					<tr>
						<td class="cz-mut"><?php echo esc_html( $c['created_at'] ); ?></td>
						<td><span class="cz-pill"><?php echo esc_html( $c['field'] ); ?></span></td>
						<td><?php echo esc_html( $c['reason'] ); ?></td>
						<td><?php echo esc_html( mb_strimwidth( (string) $c['new_val'], 0, 80, '…' ) ); ?></td>
						<td><?php echo esc_html( $c['source'] ); ?></td>
						<td><a href="<?php echo esc_url( $c['url'] ); ?>" target="_blank">open</a></td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			</div>

			<!-- CONTENT -->
			<div class="cz-panel" data-panel="content">
				<p class="cz-mut"><?php echo (int) $q_pending; ?> pending / <?php echo (int) $q_total; ?> total topics. New posts auto-submit for indexing on publish.</p>
				<table class="cz-tbl"><thead><tr><th>Topic</th><th>Tool slug</th><th>Status</th><th></th></tr></thead><tbody>
				<?php foreach ( (array) $queue as $item ) :
					$clean = CalcaTools_AI_SEO_Helpers::clean_slug( $item->tool_slug ); ?>
					<tr>
						<td><?php echo esc_html( $item->topic_name ); ?></td>
						<td><code><?php echo esc_html( $clean ); ?></code><?php echo ( $clean !== trim( (string) $item->tool_slug ) ) ? ' <span class="cz-pill">fixed</span>' : ''; ?></td>
						<td><?php echo esc_html( $item->status ); ?></td>
						<td>
							<?php if ( 'pending' === $item->status ) : ?>
								<button class="cz-btn sec" data-publish="<?php echo (int) $item->id; ?>">Publish</button>
							<?php else : ?>—<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			</div>

			<!-- SETTINGS -->
			<div class="cz-panel" data-panel="settings">
				<h3>Google credential</h3>
				<div class="cz-hint">
					The autopilot needs a credential that actually <em>owns</em> the Search Console property. A service account with no granted access (the v1 default) returns an empty <code>sites.list</code> and silently no-ops. Preferred: an OAuth refresh token for the verified owner (calcatools@gmail.com) — it covers GSC + Indexing + GA4 in one credential.
				</div>
				<form class="cz-form" id="cz-oauth">
					<label>OAuth Client ID</label><input type="text" name="client_id" placeholder="…apps.googleusercontent.com">
					<label>OAuth Client Secret</label><input type="text" name="client_secret" placeholder="GOCSPX-…">
					<label>Refresh token</label><input type="text" name="refresh_token" placeholder="1//0g…">
					<label>Owner email (optional)</label><input type="text" name="email" placeholder="calcatools@gmail.com">
					<div style="margin-top:10px;"><button type="button" class="cz-btn" data-save-oauth>Save credential & test</button></div>
				</form>

				<h3 style="margin-top:18px;">Google Analytics 4</h3>
				<form class="cz-form" id="cz-ga4">
					<label>GA4 property ID (numeric)</label>
					<input type="text" name="ga4_property_id" value="<?php echo esc_attr( $settings['ga4_property_id'] ); ?>" placeholder="e.g. 480000000">
					<div style="margin-top:10px;"><button type="button" class="cz-btn sec" data-discover-ga4>Auto-discover property</button></div>
				</form>

				<h3 style="margin-top:18px;">Autopilot</h3>
				<form class="cz-form" id="cz-settings">
					<?php
					$toggles = [
						'autopilot_enabled' => 'Master autopilot switch',
						'auto_index'        => 'Bulk indexing (Indexing API + IndexNow)',
						'auto_fix_index'    => 'Auto-fix indexing (URL inspection → resubmit)',
						'auto_optimize'     => 'Optimise tool pages from GSC signals',
						'auto_content'      => 'AI blog drip-publish',
						'auto_decay'        => 'Decay refresh',
						'use_gemini'        => 'Use Gemini for rewrites (off = deterministic only)',
					];
					foreach ( $toggles as $k => $label ) : ?>
						<div class="cz-toggle"><input type="checkbox" name="<?php echo esc_attr( $k ); ?>" <?php checked( ! empty( $settings[ $k ] ) ); ?>> <span><?php echo esc_html( $label ); ?></span></div>
					<?php endforeach; ?>
					<label>Tool pages optimised / day</label><input type="number" name="optimize_batch" value="<?php echo (int) $settings['optimize_batch']; ?>" min="0" max="60">
					<label>Indexing-API submissions / day (quota ~200)</label><input type="number" name="index_batch" value="<?php echo (int) $settings['index_batch']; ?>" min="0" max="200">
					<label>Decaying posts refreshed / day</label><input type="number" name="decay_batch" value="<?php echo (int) $settings['decay_batch']; ?>" min="0" max="30">
					<label>Min impressions (noise floor)</label><input type="number" name="min_impressions" value="<?php echo (int) $settings['min_impressions']; ?>" min="0">
					<label>Striking-distance window (min / max position)</label>
					<div style="display:flex;gap:8px;max-width:200px;"><input type="number" step="0.5" name="striking_min_pos" value="<?php echo esc_attr( $settings['striking_min_pos'] ); ?>"><input type="number" step="0.5" name="striking_max_pos" value="<?php echo esc_attr( $settings['striking_max_pos'] ); ?>"></div>
					<div style="margin-top:12px;"><button type="button" class="cz-btn" data-save-settings>Save settings</button></div>
				</form>
			</div>

			<h3 style="margin-top:20px;">Activity log</h3>
			<div class="cz-term" id="cz-log">loading…</div>
		</div>

		<script>
		(function(){
			var ajaxurl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			var nonce   = <?php echo wp_json_encode( $nonce ); ?>;
			var root = document.querySelector('.cz');
			function post(action, data){
				data = data || {}; data.action='calcatools_'+action; data.nonce=nonce;
				return fetch(ajaxurl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data).toString()}).then(function(r){return r.json();});
			}
			// Tabs
			root.querySelectorAll('.cz-tab').forEach(function(t){t.addEventListener('click',function(){
				root.querySelectorAll('.cz-tab').forEach(function(x){x.classList.remove('on');});
				root.querySelectorAll('.cz-panel').forEach(function(p){p.classList.remove('on');});
				t.classList.add('on'); root.querySelector('.cz-panel[data-panel="'+t.dataset.tab+'"]').classList.add('on');
			});});
			var status = document.getElementById('cz-status');
			function busy(b,msg){root.querySelectorAll('.cz-btn').forEach(function(x){x.disabled=b;}); status.textContent=msg||'';}
			// Run buttons
			root.querySelectorAll('[data-run]').forEach(function(b){b.addEventListener('click',function(){
				busy(true,'Running '+b.dataset.run.replace('run_','').replace('_',' ')+'…');
				post(b.dataset.run).then(function(res){
					busy(false, res && res.success ? 'Done. Reloading…' : 'Error: '+JSON.stringify(res&&res.data));
					if(res&&res.success){setTimeout(function(){location.reload();},1000);}
				}).catch(function(e){busy(false,'Network error');});
			});});
			// Publish
			root.querySelectorAll('[data-publish]').forEach(function(b){b.addEventListener('click',function(){
				busy(true,'Generating & publishing…');
				post('force_publish',{queue_id:b.dataset.publish}).then(function(res){
					busy(false,res&&res.success?'Published.':'Failed: '+JSON.stringify(res&&res.data));
					if(res&&res.success){setTimeout(function(){location.reload();},1000);}
				});
			});});
			// Save OAuth
			var sb=root.querySelector('[data-save-oauth]'); if(sb) sb.addEventListener('click',function(){
				var f=document.getElementById('cz-oauth'); busy(true,'Saving & testing credential…');
				post('save_oauth',{client_id:f.client_id.value,client_secret:f.client_secret.value,refresh_token:f.refresh_token.value,email:f.email.value}).then(function(res){
					busy(false, res&&res.success ? (res.data.message||'Saved') : 'Error: '+JSON.stringify(res&&res.data));
					if(res&&res.success){setTimeout(function(){location.reload();},1200);}
				});
			});
			// Discover GA4
			var gb=root.querySelector('[data-discover-ga4]'); if(gb) gb.addEventListener('click',function(){
				busy(true,'Discovering GA4 property…');
				post('discover_ga4').then(function(res){busy(false,res&&res.success?('Found '+res.data.property_id):'Error: '+JSON.stringify(res&&res.data));if(res&&res.success){setTimeout(function(){location.reload();},1000);}});
			});
			// Save settings
			var ss=root.querySelector('[data-save-settings]'); if(ss) ss.addEventListener('click',function(){
				var f=document.getElementById('cz-settings'); var d={};
				f.querySelectorAll('input').forEach(function(i){ d[i.name]= i.type==='checkbox' ? (i.checked?1:''):i.value; });
				var ga=document.getElementById('cz-ga4'); d.ga4_property_id=ga.ga4_property_id.value;
				busy(true,'Saving settings…');
				post('save_settings',d).then(function(res){busy(false,res&&res.success?'Saved.':'Error');});
			});
			// Logs
			function logs(){post('get_logs').then(function(res){
				if(!res||!res.success)return; var el=document.getElementById('cz-log');
				el.innerHTML=(res.data||[]).map(function(e){return '<div>['+e.time+'] '+ (e.message||'').replace(/</g,'&lt;') +'</div>';}).join('')||'No activity yet.';
			});}
			logs(); setInterval(logs,8000);
		})();
		</script>
		<?php
	}
}
