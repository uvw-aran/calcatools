<?php
/**
 * AI content engine — generates and refreshes blog articles with Gemini.
 *
 * Carried over from v1 (the drafting prompts were good) with the one real bug
 * fixed: auto_link_content() no longer runs an unbounded `numberposts => -1`
 * over the 543-tool CPT on every publish (the pattern that 502-throttled the
 * host WAF). It now uses the bounded, cached catalogue helper + a small capped
 * recent-posts query.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalcaTools_Content_Engine {

	private $api;

	public function __construct() {
		$this->api = new CalcaTools_Gemini_API();
	}

	public function generate_article( $topic, $category, $tool_slug ) {
		$tool_slug = CalcaTools_AI_SEO_Helpers::clean_slug( $tool_slug );
		calcatools_ai_seo_log( "Content Engine: generating '{$topic}' (Category: {$category}, Slug: {$tool_slug})" );

		$sys_outline = "You are an SEO content strategist. Produce a tight, well-scoped outline for an article titled '{$topic}'. Include only sections a reader searching this exact title needs: directly answer the query, cover its key sub-questions, add at most one or two genuinely related angles. No padding. Return ONLY the outline as plain text lines, no markdown.";
		$prompt_outline = "Topic: {$topic}\nCategory: {$category}\nRelated Tool: " . home_url( '/' ) . "{$tool_slug}/";
		$outline = $this->api->generate_content( $sys_outline, $prompt_outline );
		if ( ! $outline ) {
			calcatools_ai_seo_log( "Content Engine: outline failed for '{$topic}'" );
			return false;
		}

		$sys_draft = "You are a subject-matter expert writing for {$category} readers. Using the outline, write a genuinely helpful, original article that answers the title directly.
Rules:
1. ANSWER FIRST. Open with 1-2 sentences that directly answer the title (snippet-ready). Then a brief hook and expand.
2. STAY ON TOPIC. Only what a reader who searched this exact title needs. Depth via specificity, not padding.
3. RIGHT-SIZE LENGTH: focused how-to/yes-no = ~700-1200 words; broad explainer = ~1200-1800. Never pad.
4. BE ACCURATE ABOUT THE TOOL. If it is browser-based/client-side, say so plainly.
5. Plain, conversational voice. No filler cliches.
6. Semantic HTML: <h2>, <h3>, <p>, <ul>, <li>; <code> for code/filenames, never raw backticks. Do not repeat the title as an <h2>.
7. <table> only when it genuinely helps.
8. Weave exactly ONE contextual link to the related tool URL naturally into a paragraph.
9. At the very start output an HTML comment with 3-5 SEO tags: <!-- tags: tag1, tag2, tag3 -->
10. Return raw HTML, no ```html fences.";
		$prompt_draft = "Topic: {$topic}\nOutline:\n{$outline}\nRelated Tool URL: " . home_url( '/' ) . "{$tool_slug}/\nWrite the full HTML article now.";

		$html_content = $this->api->generate_content( $sys_draft, $prompt_draft );
		if ( ! $html_content ) {
			calcatools_ai_seo_log( "Content Engine: draft failed for '{$topic}'" );
			return false;
		}
		$html_content = trim( preg_replace( '/^```html\s*|```$/im', '', $html_content ) );

		$tags = [];
		if ( preg_match( '/<!--\s*tags:\s*(.*?)\s*-->/i', $html_content, $m ) ) {
			$tags = array_map( 'trim', explode( ',', $m[1] ) );
			$html_content = trim( str_replace( $m[0], '', $html_content ) );
		}
		$html_content = $this->tidy_html( $html_content );

		return [ 'content' => $html_content, 'tags' => $tags ];
	}

	private function tidy_html( $html ) {
		if ( empty( $html ) ) { return $html; }
		$html = preg_replace( '/`([^`\n]{1,80})`/', '<code>$1</code>', $html );
		return str_replace( '`', '', $html );
	}

	public function update_decaying_article( $post_id, $current_content ) {
		$title = get_the_title( $post_id );
		$sys = "You are a master SEO Editor. This article is dropping in rankings. Refresh it for accuracy and clarity WITHOUT padding. Keep good parts and overall length; tighten weak sections; ensure it answers its title up top; add a 3-5 question FAQ in <h3> only if missing. Return raw HTML, no ```html.";
		$prompt = "Title: {$title}\nCurrent HTML:\n{$current_content}\n\nOutput the refreshed HTML.";
		$new = $this->api->generate_content( $sys, $prompt );
		if ( ! $new ) {
			return false;
		}
		$new = trim( preg_replace( '/^```html\s*|```$/im', '', $new ) );
		return $this->tidy_html( $new );
	}

	/**
	 * Weave contextual internal links into freshly generated content.
	 * BOUNDED: uses the cached tool catalogue (no -1 query) + a small recent-posts
	 * cap, so it can never trip the host WAF.
	 */
	public function auto_link_content( $content, $current_post_id = 0 ) {
		if ( empty( $content ) ) {
			return $content;
		}

		$keywords = [];

		// Tools from the bounded, cached catalogue.
		foreach ( CalcaTools_AI_SEO_Helpers::get_tool_catalog() as $t ) {
			$title = trim( $t['title'] );
			if ( strlen( $title ) > 3 ) {
				$keywords[ strtolower( $title ) ] = [ 'url' => $t['url'], 'type' => 'tool' ];
			}
			$slug_kw = str_replace( '-', ' ', $t['slug'] );
			if ( strlen( $slug_kw ) > 3 && ! isset( $keywords[ strtolower( $slug_kw ) ] ) ) {
				$keywords[ strtolower( $slug_kw ) ] = [ 'url' => $t['url'], 'type' => 'tool' ];
			}
		}

		// A capped set of recent blog posts (NOT -1).
		$posts = get_posts( [
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'post__not_in'   => $current_post_id ? [ $current_post_id ] : [],
			'no_found_rows'  => true,
			'fields'         => 'ids',
		] );
		foreach ( (array) $posts as $pid ) {
			$clean = preg_replace( '/[?.:!,]/', '', get_the_title( $pid ) );
			if ( strlen( $clean ) > 5 ) {
				$keywords[ strtolower( $clean ) ] = [ 'url' => get_permalink( $pid ), 'type' => 'post' ];
			}
		}

		uksort( $keywords, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );

		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<div>' . mb_convert_encoding( $content, 'HTML-ENTITIES', 'UTF-8' ) . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();

		$xpath = new DOMXPath( $dom );
		$text_nodes = $xpath->query( '//text()[not(ancestor::a) and not(ancestor::h1) and not(ancestor::h2) and not(ancestor::h3) and not(ancestor::h4) and not(ancestor::code) and not(ancestor::pre) and not(ancestor::table) and not(ancestor::script) and not(ancestor::style)]' );
		if ( $text_nodes && $text_nodes->length > 0 ) {
			$linked = 0;
			$max    = 6;
			$used   = [];
			$nodes  = [];
			foreach ( $text_nodes as $n ) { $nodes[] = $n; }
			foreach ( $nodes as $node ) {
				if ( $linked >= $max || ! $node->parentNode ) { continue; }
				$text = $node->nodeValue;
				foreach ( $keywords as $kw => $info ) {
					if ( $linked >= $max ) { break; }
					if ( in_array( $info['url'], $used, true ) ) { continue; }
					$pattern = '/\b(' . preg_quote( $kw, '/' ) . ')\b/i';
					if ( preg_match( $pattern, $text ) ) {
						$parts = preg_split( $pattern, $text, 2, PREG_SPLIT_DELIM_CAPTURE );
						if ( count( $parts ) === 3 ) {
							$before = $dom->createTextNode( $parts[0] );
							$link   = $dom->createElement( 'a', htmlspecialchars( $parts[1] ) );
							$link->setAttribute( 'href', $info['url'] );
							$link->setAttribute( 'class', 'font-semibold text-primary hover:underline' );
							$after = $dom->createTextNode( $parts[2] );
							$parent = $node->parentNode;
							$parent->insertBefore( $before, $node );
							$parent->insertBefore( $link, $node );
							$parent->insertBefore( $after, $node );
							$parent->removeChild( $node );
							$used[] = $info['url'];
							$linked++;
							break;
						}
					}
				}
			}
		}

		$root = $dom->getElementsByTagName( 'div' )->item( 0 );
		$new = '';
		if ( $root ) {
			foreach ( $root->childNodes as $child ) {
				$new .= $dom->saveHTML( $child );
			}
		}
		return ! empty( $new ) ? $new : $content;
	}
}
