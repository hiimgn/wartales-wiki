<?php

namespace WPDeveloper\BetterDocs\Shortcodes;

use WPDeveloper\BetterDocs\Utils\Node;
use WPDeveloper\BetterDocs\Core\Shortcode;

class ToC extends Shortcode {
	protected $html_attributes = [];

	public function get_name() {
		return 'betterdocs_toc';
	}

	public function get_style_depends() {
		return [ 'betterdocs-toc' ];
	}

	/**
	 * Summary of default_attributes
	 * @return array
	 */
	public function default_attributes() {
		return [
			'post_type'             => 'docs',
			'post_id'               => get_the_ID(),
			'htags'                 => '1,2,3,4,5,6',
			'hierarchy'             => '',
			'list_number'           => '',
			'collapsible_on_mobile' => $this->settings->get( 'collapsible_toc_mobile', false ),
			'toc_title'             => ''
		];
	}

	public function render( $atts, $content = null ) {
		// Check if post is password protected and user hasn't provided correct password
		if ( post_password_required( $this->attributes['post_id'] ) ) {
			// Don't show ToC for password-protected posts until password is provided
			return '';
		}

		if ( '1' == $this->attributes['collapsible_on_mobile'] && false === has_action( 'wp_footer', [ __CLASS__, 'print_collapsible_toggle' ] ) ) {
			add_action( 'wp_footer', [ __CLASS__, 'print_collapsible_toggle' ], 5 );
		}

		$this->views( 'shortcodes/toc' );
	}

	/**
	 * "Collapsible on small devices" is toggled by betterdocs.js, which only
	 * docs pages load. On other pages (the shortcode, block or widget placed
	 * on a page) the title did nothing and the list stayed hidden on phones,
	 * so add the same toggle there. The CSS limits it to small screens.
	 */
	public static function print_collapsible_toggle() {
		if ( wp_script_is( 'betterdocs', 'enqueued' ) ) {
			return;
		}

		$js = <<<'JS'
document.addEventListener('click',function(e){var t=e.target.closest?e.target.closest('.betterdocs-toc.collapsible-sm .toc-title'):null;if(!t)return;e.preventDefault();
function s(el){el.style.display=getComputedStyle(el).display==='none'?'block':'none';}
t.querySelectorAll('.angle-icon').forEach(s);var l=t.nextElementSibling;if(l&&l.classList.contains('toc-list'))s(l);});
JS;
		wp_register_script( 'betterdocs-toc-collapsible', false, [], BETTERDOCS_VERSION, true );
		wp_add_inline_script( 'betterdocs-toc-collapsible', $js );
		wp_enqueue_script( 'betterdocs-toc-collapsible' );
	}

	public function view_params() {
		return [
			'post' => get_post( $this->attributes['post_id'] )
		];
	}

	/**
	 * Process content for TOC generation without triggering heavy content filters
	 * This handles special characters while avoiding memory issues from plugins like WPML
	 *
	 * @param string $content Raw post content
	 * @return string Processed content
	 */
	public function process_content_for_toc( $content ) {
		// Check if we should use the full content filter (for backward compatibility)
		$use_full_filter = apply_filters( 'betterdocs_toc_use_full_content_filter', false );

		if ( $use_full_filter ) {
			// Use the full content filter if explicitly enabled
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- intentional WP core filter integration to render content as the platform would.
			return apply_filters( 'the_content', $content );
		}

		// Apply only essential content processing filters that handle special characters
		// without triggering heavy processing from plugins like WPML, page builders, etc.

		// Headings get what the body gives them, so a ToC entry reads like its
		// heading (#151). Only the heading text is processed, never the document.
		$content = $this->render_heading_markup( $content );

		// Remove the remaining shortcodes rather than run them on the whole
		// document. Those inside headings were expanded above.
		$content = strip_shortcodes( $content );

		// Decode HTML entities to handle special characters properly, but keep
		// escaped angle brackets escaped. Decoding them turned markup shown as
		// text, such as "&lt;h2&gt;" in a code sample, into a real heading: the
		// ToC gained an entry the page has no anchor for, and every link after it
		// pointed one heading too far (#239).
		$content = preg_replace( '/&(lt|gt|#0*6[02]|#x0*3[ce]);/i', '&amp;$1;', $content );
		$content = html_entity_decode( $content, ENT_QUOTES, 'UTF-8' );

		// Convert line breaks to proper HTML if needed
		$content = wpautop( $content );

		// Apply specific filters that are safe and necessary for TOC generation
		// These are lightweight filters that handle character encoding and basic formatting
		$content = apply_filters( 'betterdocs_toc_content_processing', $content );

		// Additional safety: limit content size to prevent memory issues
		$max_content_length = apply_filters( 'betterdocs_toc_max_content_length', 500000 ); // 500KB default
		if ( strlen( $content ) > $max_content_length ) {
			$content = substr( $content, 0, $max_content_length );
		}

		return $content;
	}

	/**
	 * Whether {@see self::render_heading_markup()} is running `the_content`, so
	 * a ToC rendered from inside that pass cannot start another one.
	 *
	 * @var bool
	 */
	private static $filtering_headings = false;

	/**
	 * Render the text inside each heading the way the doc body does.
	 *
	 * The ToC reads raw `post_content` and skips `the_content`, so a heading
	 * that a plugin transforms in the body came out different in the ToC: a
	 * shortcode such as `[latex]K[/latex]` was deleted by strip_shortcodes(), and
	 * delimiter math such as `$latex K $` leaked as source. Shortcodes inside
	 * headings are expanded with do_shortcode(). When a heading carries a math
	 * delimiter, `the_content` runs once over just the headings (a few hundred
	 * bytes, not the document), and its result is used only if every heading
	 * comes back, so a filter that replaces or appends content is ignored.
	 *
	 * @since 4.9.8
	 *
	 * @param string $content Raw post content.
	 * @return string Content with rendered heading text.
	 */
	public function render_heading_markup( $content ) {
		$pattern = '#<(h[1-6])(\s[^>]*)?>(.*?)</\1>#si';

		if ( ! preg_match_all( $pattern, (string) $content, $found, PREG_SET_ORDER ) ) {
			return $content;
		}

		$inners = [];
		foreach ( $found as $heading ) {
			$inners[] = false !== strpos( $heading[3], '[' ) ? do_shortcode( $heading[3] ) : $heading[3];
		}

		// The body runs wptexturize over its headings ("---" becomes an em dash,
		// quotes curl). A ToC inside the content (the block) is texturized with
		// it, but one rendered outside the_content (the sidebar, the shortcode in
		// a widget or template) showed the raw text, so the two disagreed (#354).
		// Respect a site that took wptexturize off the_content.
		if ( false !== has_filter( 'the_content', 'wptexturize' ) ) {
			$inners = array_map( 'wptexturize', $inners );
		}

		$has_math = (bool) preg_grep( '/\$|\\\\\(|\\\\\[/', $inners );

		/**
		 * Filters whether the ToC runs `the_content` over the doc's headings
		 * (only the headings) so plugin-rendered text such as delimiter math
		 * matches the body.
		 *
		 * @since 4.9.8
		 *
		 * @param bool     $filter Default: true when a heading contains `$`, `\(` or `\[`.
		 * @param string[] $inners Heading inner HTML, shortcodes already expanded.
		 */
		if ( ! self::$filtering_headings && apply_filters( 'betterdocs_toc_filter_headings', $has_math, $inners ) ) {
			$fragment = '';
			foreach ( $found as $i => $heading ) {
				$fragment .= '<' . $heading[1] . '><!--bdtoc:' . $i . '-->' . $inners[ $i ] . '</' . $heading[1] . ">\n";
			}

			self::$filtering_headings = true;
			try {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, applied to the heading text only.
				$filtered = (string) apply_filters( 'the_content', $fragment );
			} finally {
				self::$filtering_headings = false;
			}

			if ( preg_match_all( '#<!--bdtoc:(\d+)-->(.*?)</h[1-6]>#si', $filtered, $out, PREG_SET_ORDER ) && count( $out ) === count( $inners ) ) {
				foreach ( $out as $match ) {
					// Drop the copy-link anchor BetterDocs appends to body headings.
					$inners[ (int) $match[1] ] = trim( preg_replace( '#<a\b[^>]*batterdocs-anchor[^>]*>.*?</a>#si', '', $match[2] ) );
				}
			}
		}

		$index = 0;

		return preg_replace_callback(
			$pattern,
			static function ( $heading ) use ( &$index, $inners ) {
				$inner = isset( $inners[ $index ] ) ? $inners[ $index ] : $heading[3];
				++$index;

				/**
				 * Filters the inner HTML of one heading before it becomes a ToC entry.
				 *
				 * @since 4.9.8
				 *
				 * @param string $inner Rendered heading inner HTML.
				 * @param string $raw   The heading's inner HTML as stored.
				 */
				$inner = apply_filters( 'betterdocs_toc_heading_title', $inner, $heading[3] );

				return '<' . $heading[1] . ( isset( $heading[2] ) ? $heading[2] : '' ) . '>' . $inner . '</' . $heading[1] . '>';
			},
			$content
		);
	}

	/**
	 * This method is responsible for re-arranging the TOC data based on hierarchy or non-hierarchy
	 *
	 * @param string $post_content
	 * @param string $htag_support
	 * @return Node|null
	 */
	public function format_toc_data( $post_content, $htag_support, $toc_hierarchy ) {
		$matches = [];

		if ( $htag_support != '' ) {
			preg_match_all( '/(<h([' . $htag_support . ']{1})[^>]*>).*<\/h\2>/msuU', $post_content, $matches, PREG_SET_ORDER );
		}

		if ( ! empty( $matches ) ) {
			/*
			|--------------------------------------------------------------------------
			| Backtracking Algorithm Using Iteration | Main Login For Hierarchy TOC
			|--------------------------------------------------------------------------
			|
			| Initially an object with key null and empty item of arrays are inserted into the stack of arrays.
			| When inside the loop condition for the first time, the last stack value is assigned in a variable $last_data.
			| And a new node object $new_data which is instantiated and the tag number is inserted for comparison as key, and empty items
			| as a array are inserted into items property of the new node object. On the 'if' condition it checks, if the current tag number
			| is smaller or equal to the last stack number. If the condition is true, the it enters into the while loop condition, which also
			| checks if the current last stack tag number is greater or equal to the current tag number. It pops values from the stack until and unless the
			| condition becomes false. The while loop condition becomes false only when the last stack value tag number becomes null and the last stack number is not
			| greater or equal to the current node tag number.
			|
			| Backtracking occurs when the current tag_number $number[2] is less than or equal to the stacks last tag_number which is assigned as $last_data
			|
			| And then the last value is inserted as the new last_data, and the new_data node is inserted into the last_data node items.
			| Additionally the $new_data is inserted into the stack to keep track of the used node. Somehow if the if condition becomes false
			| then the stack last data is taken, and the new_data is inserted into the last_data->items and the new_data is inserted into the stack.
			|
			 */

			$dynamic_toc_title_switch = $this->settings->get( 'toc_dynamic_title' );
			$stack                    = [];
			$root                     = new Node();
			$root->key                = null;
			$root->items              = [];
			$tag_counter              = 0;

			array_push( $stack, $root );

			foreach ( $matches as $number ) {
				$last_data          = $stack[ count( $stack ) - 1 ];
				$current_tag_number = isset( $number[2] ) ? $number[2] : '';
				$current_title      = isset( $number[0] ) ? $number[0] : '';
				$current_tag        = isset( $number[1] ) ? $number[1] : '';

				$heading_name = preg_replace( '/<[^<]+?>/', '', $current_title );
				$heading_name = ! empty( $heading_name ) ? strtolower( str_replace( ' ', '-', preg_replace( '/[^\p{L}\p{N}\s]/u', '', $heading_name ) ) ) : '';
				preg_match( '/id="(.+?)"/', $current_title, $matches_id );
				$heading_id = isset( $matches_id[1] ) ? strtolower( $matches_id[1] ) : '';
				$tag_number = ! empty( $heading_id ) ? $heading_id : ( ! empty( $heading_name ) && $dynamic_toc_title_switch ? $heading_name : $tag_counter . '-toc-title' );

				$new_data             = new Node();
				$new_data->key        = $current_tag_number;
				$new_data->tag        = $current_tag;
				$new_data->title      = $current_title;
				$new_data->tag_number = $tag_number;
				$new_data->items      = [];

				if ( $last_data->key != null && $current_tag_number <= $last_data->key ) {
					while ( $stack[ count( $stack ) - 1 ]->key != null && $stack[ count( $stack ) - 1 ]->key >= $current_tag_number ) {
						array_pop( $stack );
					}
					$last_data = $stack[ count( $stack ) - 1 ];
				}

				array_push( $last_data->items, $new_data );

				if ( $toc_hierarchy != 'off' && $toc_hierarchy != '' ) {
					array_push( $stack, $new_data );
				}

				++$tag_counter;
			}

			return $root;
		}

		return null;
	}
}
