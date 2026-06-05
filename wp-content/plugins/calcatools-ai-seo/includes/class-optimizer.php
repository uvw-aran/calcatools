<?php
/**
 * Tool-page optimiser — the piece v1 never had.
 *
 * Acts directly on the 543 calculator/tool pages (not blog posts) using real
 * GSC signals, writing to the exact meta keys the live theme reads:
 *
 *   _calca_seo_title       <title> override (document_title_parts filter)
 *   tool_seo_description    meta description
 *   tool_primary_keyword    primary keyword
 *   tool_lsi_keywords       comma-separated LSI keywords
 *   tool_paa_questions      People-Also-Ask list (array)
 *   tool_faqs               canonical FAQ [ ['q'=>,'a'=>], … ] (overrides schema)
 *
 * Improvements are driven by striking-distance keywords, CTR gaps, decay, and
 * empty/generic fields. Copy is generated with Gemini when available and falls
 * back to a deterministic builder so it still works with the free quota exhausted.
 * Everything is bounded + throttled; each run touches a small batch.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_Optimizer {

	const META_DONE = '_calcatools_ai_optimized';

	/** @var CalcaTools_Performance */
	private $perf;
	/** @var CalcaTools_Gemini_API */
	private $gemini;
	/** @var CalcaTools_Indexing */
	private $indexing;

	public function __construct( $perf = null, $gemini = null, $indexing = null ) {
		$this->perf     = $perf instanceof CalcaTools_Performance ? $perf : new CalcaTools_Performance();
		$this->gemini   = $gemini instanceof CalcaTools_Gemini_API ? $gemini : new CalcaTools_Gemini_API();
		$this->indexing = $indexing instanceof CalcaTools_Indexing ? $indexing : new CalcaTools_Indexing();
	}

	private function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'calcatools_' . $name;
	}

	/**
	 * Build a prioritised list of tool post IDs that have a live optimisation
	 * signal and have not been optimised in the last 14 days.
	 */
	public function candidates( $limit = 8 ) {
		$signals = [];

		foreach ( $this->perf->ctr_gaps( 150 ) as $r ) {
			$pid = (int) ( $r['post_id'] ?: CalcaTools_AI_SEO_Helpers::url_to_post_id( $r['url'] ) );
			if ( $pid ) { $signals[ $pid ]['ctr_gap'] = $r; }
		}
		foreach ( $this->perf->decaying_pages( 150 ) as $r ) {
			$pid = (int) ( $r['post_id'] ?: CalcaTools_AI_SEO_Helpers::url_to_post_id( $r['url'] ) );
			if ( $pid ) { $signals[ $pid ]['decay'] = $r; }
		}
		foreach ( $this->perf->striking_distance( 250 ) as $r ) {
			$pid = (int) CalcaTools_AI_SEO_Helpers::url_to_post_id( $r['url'] );
			if ( $pid ) { $signals[ $pid ]['striking'][] = $r; }
		}

		// Filter to published tools not recently optimised.
		$out    = [];
		$cutoff = strtotime( '-14 days' );
		foreach ( $signals as $pid => $sig ) {
			if ( 'tool' !== get_post_type( $pid ) || 'publish' !== get_post_status( $pid ) ) {
				continue;
			}
			$done = (int) get_post_meta( $pid, self::META_DONE, true );
			if ( $done && $done > $cutoff ) {
				continue;
			}
			$score = 0;
			$score += isset( $sig['ctr_gap'] ) ? (int) $sig['ctr_gap']['impressions'] : 0;
			$score += isset( $sig['decay'] ) ? 500 : 0;
			$score += isset( $sig['striking'] ) ? 200 * count( $sig['striking'] ) : 0;
			$out[ $pid ] = [ 'post_id' => $pid, 'signals' => $sig, 'score' => $score ];
		}

		uasort( $out, function ( $a, $b ) { return $b['score'] <=> $a['score']; } );
		return array_slice( $out, 0, (int) $limit, true );
	}

	/** Daily batch entry point. */
	public function optimize_batch( $limit = null ) {
		$limit = null === $limit ? (int) CalcaTools_AI_SEO_Helpers::get_setting( 'optimize_batch', 8 ) : (int) $limit;
		$cands = $this->candidates( $limit );
		if ( empty( $cands ) ) {
			calcatools_ai_seo_log( 'Optimizer: no tool pages with an actionable signal this run.' );
			return [ 'optimized' => 0 ];
		}
		$n = 0;
		foreach ( $cands as $c ) {
			if ( $this->optimize_post( $c['post_id'], $c['signals'] ) ) {
				$n++;
			}
			CalcaTools_AI_SEO_Helpers::throttle( 400 );
		}
		calcatools_ai_seo_log( "Optimizer: optimised {$n} tool page(s) from GSC signals." );
		return [ 'optimized' => $n ];
	}

	/**
	 * Optimise one tool page. Returns true if any field changed.
	 */
	public function optimize_post( $post_id, $signals = [] ) {
		$post = get_post( $post_id );
		if ( ! $post || 'tool' !== $post->post_type ) {
			return false;
		}
		$title_text = get_the_title( $post_id );
		$url        = get_permalink( $post_id );

		$striking = $signals['striking'] ?? $this->perf->striking_for_url( $url, 6 );
		$has_ctr_gap = isset( $signals['ctr_gap'] );
		$is_decaying = isset( $signals['decay'] );

		// Current field values.
		$cur_title = (string) get_post_meta( $post_id, '_calca_seo_title', true );
		$cur_desc  = (string) get_post_meta( $post_id, 'tool_seo_description', true );
		$cur_pkw   = (string) get_post_meta( $post_id, 'tool_primary_keyword', true );
		$cur_lsi   = (string) get_post_meta( $post_id, 'tool_lsi_keywords', true );
		$cur_faqs  = get_post_meta( $post_id, 'tool_faqs', true );
		$cur_paa   = get_post_meta( $post_id, 'tool_paa_questions', true );

		// Derive a primary keyword: best striking query, else existing, else title.
		$primary = $cur_pkw;
		if ( ! empty( $striking ) ) {
			$primary = $striking[0]['query'];
		} elseif ( '' === $primary ) {
			$primary = strtolower( $title_text );
		}

		$plan = null;
		if ( CalcaTools_AI_SEO_Helpers::get_setting( 'use_gemini', 1 ) ) {
			$plan = $this->gemini_plan( $title_text, $url, $primary, $striking, $cur_desc );
		}
		if ( ! is_array( $plan ) ) {
			$plan = $this->deterministic_plan( $title_text, $primary, $striking, $cur_lsi );
		}

		$changed = [];

		// --- SEO title: set if empty, or if there's a CTR/decay signal & primary kw missing from title.
		$new_title = $this->clamp_title( $plan['title'] ?? '' );
		if ( $new_title && $new_title !== $cur_title ) {
			$kw_missing = $primary && false === stripos( $cur_title ?: $title_text, $primary );
			if ( '' === $cur_title || ( ( $has_ctr_gap || $is_decaying ) && $kw_missing ) ) {
				update_post_meta( $post_id, '_calca_seo_title', $new_title );
				$this->log_change( $post_id, $url, 'title', $cur_title, $new_title, $this->reason( $has_ctr_gap, $is_decaying ), $plan['_source'] );
				$changed[] = 'title';
			}
		}

		// --- Meta description: set if empty/short, or on a CTR/decay signal.
		$new_desc = $this->clamp_desc( $plan['description'] ?? '' );
		if ( $new_desc && $new_desc !== $cur_desc ) {
			if ( '' === $cur_desc || mb_strlen( $cur_desc ) < 70 || $has_ctr_gap || $is_decaying ) {
				update_post_meta( $post_id, 'tool_seo_description', $new_desc );
				$this->log_change( $post_id, $url, 'description', $cur_desc, $new_desc, $this->reason( $has_ctr_gap, $is_decaying ), $plan['_source'] );
				$changed[] = 'description';
			}
		}

		// --- Primary keyword.
		if ( $primary && $primary !== $cur_pkw ) {
			update_post_meta( $post_id, 'tool_primary_keyword', $primary );
			$changed[] = 'primary_keyword';
		}

		// --- LSI keywords: merge striking queries into existing LSI set.
		$lsi_new = $this->merge_lsi( $cur_lsi, $plan['lsi_keywords'] ?? [], $striking, $primary );
		if ( $lsi_new && $lsi_new !== $cur_lsi ) {
			update_post_meta( $post_id, 'tool_lsi_keywords', $lsi_new );
			$changed[] = 'lsi';
		}

		// --- PAA questions: fill if empty.
		if ( ! is_array( $cur_paa ) || count( array_filter( (array) $cur_paa ) ) < 3 ) {
			$paa = $this->build_paa( $plan['paa'] ?? [], $striking, $title_text );
			if ( ! empty( $paa ) ) {
				update_post_meta( $post_id, 'tool_paa_questions', $paa );
				$changed[] = 'paa';
			}
		}

		// --- FAQ: write canonical tool_faqs when missing/thin (theme reads this first).
		$faq_count = is_array( $cur_faqs ) ? count( array_filter( $cur_faqs, function ( $f ) {
			return is_array( $f ) && ! empty( $f['q'] ) && ! empty( $f['a'] );
		} ) ) : 0;
		if ( $faq_count < 3 ) {
			$faqs = $this->build_faqs( $plan['faqs'] ?? [], $striking, $title_text, $primary );
			if ( count( $faqs ) >= 3 ) {
				update_post_meta( $post_id, 'tool_faqs', $faqs );
				$this->log_change( $post_id, $url, 'faqs', $faq_count . ' faqs', count( $faqs ) . ' faqs', 'thin/missing FAQ', $plan['_source'] );
				$changed[] = 'faqs';
			}
		}

		update_post_meta( $post_id, self::META_DONE, time() );

		if ( ! empty( $changed ) ) {
			// Nudge re-crawl of the freshly optimised page.
			$this->indexing->ping( $url );
			calcatools_ai_seo_log( "Optimizer: '{$title_text}' updated [" . implode( ', ', $changed ) . '] via ' . $plan['_source'] . '.' );
			return true;
		}
		return false;
	}

	private function reason( $ctr, $decay ) {
		if ( $decay ) { return 'position decay'; }
		if ( $ctr ) { return 'low CTR vs position'; }
		return 'field empty';
	}

	// ---------------------------------------------------------------- Copy plans

	/** Ask Gemini for a structured optimisation plan; returns array|null. */
	private function gemini_plan( $title, $url, $primary, $striking, $cur_desc ) {
		$kws = [];
		foreach ( (array) $striking as $s ) {
			$kws[] = $s['query'] . ' (pos ' . round( $s['position'], 1 ) . ', ' . (int) $s['impressions'] . ' impr)';
		}
		$sys = "You are a technical SEO + AEO specialist optimising a single calculator/utility tool page. Return ONLY minified JSON, no markdown, with keys: title (<=60 chars, keyword-led, no clickbait), description (<=155 chars, includes the primary keyword and one supporting term, ends with a benefit), primary_keyword, lsi_keywords (array of 4-6), paa (array of 4 'People Also Ask' style questions), faqs (array of 3-4 objects {q, a} where a is 1-2 factual sentences, answer-first). Be accurate to what the tool does; never invent features.";
		$prompt = "Tool title: {$title}\nURL: {$url}\nPrimary keyword: {$primary}\nStriking-distance queries this page already ranks for:\n- " . ( $kws ? implode( "\n- ", $kws ) : '(none yet)' ) . "\nCurrent meta description: {$cur_desc}\nProduce the JSON now.";

		$raw = $this->gemini->generate_content( $sys, $prompt );
		if ( ! $raw ) {
			return null;
		}
		$raw = trim( preg_replace( '/^```(json)?|```$/im', '', $raw ) );
		if ( preg_match( '/\{.*\}/s', $raw, $m ) ) {
			$raw = $m[0];
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || empty( $data['title'] ) ) {
			return null;
		}
		$data['_source'] = 'gemini';
		return $data;
	}

	/** Deterministic plan — always works, no API needed. */
	private function deterministic_plan( $title, $primary, $striking, $cur_lsi ) {
		$base   = $this->base_name( $title );
		$pk_tc  = $this->title_case( $primary ?: $base );
		// Title: "<Primary Title> — Free Online Tool" within budget.
		$title_out = $this->clamp_title( $pk_tc . ' — Free Online Tool' );
		if ( false === stripos( $title_out, 'calculat' ) && false === stripos( $title_out, 'convert' ) && false === stripos( $title_out, 'generat' ) ) {
			$title_out = $this->clamp_title( $pk_tc );
		}

		$lsi = [];
		foreach ( (array) $striking as $s ) {
			$lsi[] = $s['query'];
		}
		$lsi = array_slice( array_values( array_unique( array_filter( $lsi ) ) ), 0, 5 );

		$support = $lsi[0] ?? strtolower( $base );
		$desc = sprintf(
			'Free %s — %s instantly in your browser. No sign-up, accurate results, works on mobile.',
			strtolower( $primary ?: $base ),
			$support
		);

		$paa = [];
		foreach ( (array) $striking as $s ) {
			$q = $this->to_question( $s['query'], $base );
			if ( $q ) { $paa[] = $q; }
		}

		return [
			'title'         => $title_out,
			'description'   => $desc,
			'primary_keyword' => $primary,
			'lsi_keywords'  => $lsi,
			'paa'           => $paa,
			'faqs'          => [],
			'_source'       => 'deterministic',
		];
	}

	// ---------------------------------------------------------------- Builders

	private function build_paa( $from_plan, $striking, $title ) {
		$base = $this->base_name( $title );
		$out  = [];
		foreach ( (array) $from_plan as $q ) {
			$q = trim( wp_strip_all_tags( (string) $q ) );
			if ( $q ) { $out[] = $this->ensure_question( $q ); }
		}
		foreach ( (array) $striking as $s ) {
			$q = $this->to_question( $s['query'], $base );
			if ( $q ) { $out[] = $q; }
		}
		$out = array_values( array_unique( array_filter( $out ) ) );
		if ( count( $out ) < 4 ) {
			foreach ( [
				"How does the {$base} work?",
				"Is the {$base} free to use?",
				"How accurate is the {$base}?",
				"Does the {$base} work on mobile?",
			] as $d ) {
				$out[] = $d;
				if ( count( $out ) >= 4 ) { break; }
			}
		}
		return array_slice( $out, 0, 5 );
	}

	private function build_faqs( $from_plan, $striking, $title, $primary ) {
		$out = [];
		foreach ( (array) $from_plan as $f ) {
			if ( is_array( $f ) && ! empty( $f['q'] ) && ! empty( $f['a'] ) ) {
				$out[] = [ 'q' => trim( wp_strip_all_tags( $f['q'] ) ), 'a' => trim( wp_strip_all_tags( $f['a'] ) ) ];
			}
		}
		if ( count( $out ) >= 3 ) {
			return array_slice( $out, 0, 4 );
		}
		// Deterministic fallback answers built from striking queries + tool name.
		$base = $this->base_name( $title );
		$src  = [];
		foreach ( (array) $striking as $s ) {
			$src[] = $s['query'];
		}
		$qa = [];
		foreach ( $src as $q ) {
			$qq = $this->to_question( $q, $base );
			if ( ! $qq ) { continue; }
			$qa[] = [
				'q' => $qq,
				'a' => sprintf( 'The %s handles %s for you: enter your values and the result updates instantly, with the calculation shown so you can verify it.', $base, strtolower( $q ) ),
			];
		}
		$defaults = [
			[ 'q' => "Is the {$base} free?", 'a' => "Yes. The {$base} is completely free, needs no sign-up, and runs entirely in your browser." ],
			[ 'q' => "How accurate is the {$base}?", 'a' => "It uses the standard formula for {$primary} and returns precise results; always double-check critical figures against an authoritative source." ],
			[ 'q' => "Does it work on mobile?", 'a' => "Yes, the {$base} is fully responsive and works on phones, tablets, and desktops." ],
		];
		$out = array_merge( $out, $qa, $defaults );
		// De-dup by question.
		$seen = []; $final = [];
		foreach ( $out as $row ) {
			$k = strtolower( $row['q'] );
			if ( isset( $seen[ $k ] ) ) { continue; }
			$seen[ $k ] = 1;
			$final[] = $row;
			if ( count( $final ) >= 4 ) { break; }
		}
		return $final;
	}

	private function merge_lsi( $cur_lsi, $plan_lsi, $striking, $primary ) {
		$set = [];
		foreach ( explode( ',', (string) $cur_lsi ) as $t ) {
			$t = trim( $t );
			if ( $t ) { $set[ strtolower( $t ) ] = $t; }
		}
		foreach ( (array) $plan_lsi as $t ) {
			$t = trim( wp_strip_all_tags( (string) $t ) );
			if ( $t ) { $set[ strtolower( $t ) ] = $t; }
		}
		foreach ( (array) $striking as $s ) {
			$t = trim( $s['query'] );
			if ( $t && strtolower( $t ) !== strtolower( $primary ) ) {
				$set[ strtolower( $t ) ] = $t;
			}
		}
		$set = array_slice( array_values( $set ), 0, 8 );
		return implode( ', ', $set );
	}

	// ---------------------------------------------------------------- Text utils

	private function clamp_title( $t ) {
		$t = trim( wp_strip_all_tags( (string) $t ) );
		if ( '' === $t ) { return ''; }
		if ( mb_strlen( $t ) > 60 ) {
			$t = rtrim( mb_substr( $t, 0, 59 ), ' ,:;-—–' ) . '…';
		}
		return $t;
	}

	private function clamp_desc( $d ) {
		$d = trim( wp_strip_all_tags( (string) $d ) );
		if ( '' === $d ) { return ''; }
		if ( mb_strlen( $d ) > 158 ) {
			$d = rtrim( mb_substr( $d, 0, 157 ), ' ,:;-—–' ) . '…';
		}
		return $d;
	}

	private function base_name( $title ) {
		$t = preg_replace( '/\s*[—–\-|:].*$/u', '', (string) $title );
		$t = trim( $t );
		return $t ?: trim( (string) $title );
	}

	private function title_case( $s ) {
		$s = trim( (string) $s );
		if ( '' === $s ) { return ''; }
		$small = [ 'a','an','and','as','at','but','by','for','in','of','on','or','the','to','vs','with' ];
		$words = preg_split( '/\s+/', $s );
		$out = [];
		foreach ( $words as $i => $w ) {
			$lw = strtolower( $w );
			if ( $i > 0 && in_array( $lw, $small, true ) ) {
				$out[] = $lw;
			} elseif ( preg_match( '/^[A-Z]{2,}$/', $w ) ) {
				$out[] = $w; // keep acronyms (APR, BMI…)
			} else {
				$out[] = ucfirst( $lw );
			}
		}
		return implode( ' ', $out );
	}

	private function to_question( $kw, $base ) {
		$kw = trim( (string) $kw );
		if ( '' === $kw ) { return ''; }
		if ( preg_match( '/\?$/', $kw ) ) {
			return ucfirst( $kw );
		}
		if ( preg_match( '/^(how|what|why|when|where|which|who|is|are|can|do|does)\b/i', $kw ) ) {
			return ucfirst( $kw ) . '?';
		}
		return 'What is ' . $kw . '?';
	}

	private function ensure_question( $q ) {
		$q = trim( $q );
		return preg_match( '/\?$/', $q ) ? ucfirst( $q ) : ucfirst( $q ) . '?';
	}

	// ---------------------------------------------------------------- Logging

	private function log_change( $post_id, $url, $field, $old, $new, $reason, $source ) {
		global $wpdb;
		$wpdb->insert( $this->t( 'optimize' ), [
			'post_id'    => (int) $post_id,
			'url'        => trailingslashit( $url ),
			'field'      => $field,
			'old_val'    => is_scalar( $old ) ? (string) $old : wp_json_encode( $old ),
			'new_val'    => is_scalar( $new ) ? (string) $new : wp_json_encode( $new ),
			'reason'     => $reason,
			'source'     => $source,
			'created_at' => current_time( 'mysql' ),
		] );
	}

	public function recent_changes( $limit = 50 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, url, field, old_val, new_val, reason, source, created_at FROM {$this->t( 'optimize' )} ORDER BY id DESC LIMIT %d",
			(int) $limit
		), ARRAY_A );
	}

	public function total_changes() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->t( 'optimize' )}" );
	}
}
