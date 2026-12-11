<?php
namespace WPDeveloper\BetterDocs\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}


use WP_Post;
use WPDeveloper\BetterDocs\Utils\Base;
use WPDeveloper\BetterDocs\Utils\Database;

class Rewrite extends Base {
	protected $settings;
	protected $database;

	public function __construct( Settings $settings, Database $database ) {
		$this->settings = $settings;
		$this->database = $database;
	}

	public function init() {
		add_action( 'init', [ $this, 'rules' ] );
		add_action( 'betterdocs::settings::saved', [ $this, 'save_permalink_structure' ], 2, 3 );
		add_action( 'template_redirect', [ $this, 'handle_pagination_redirect' ] );
		add_filter( 'term_link', [ $this, 'taxonomy_term_link' ], 10, 3 );

		if ( is_admin() ) {
			// `all_admin_notices`, not `admin_notices`: BetterDocs screens clear
			// every `admin_notices` callback before printing their own.
			add_action( 'all_admin_notices', [ $this, 'root_mismatch_notice' ] );
			add_action( 'admin_init', [ $this, 'dismiss_root_mismatch_notice' ] );
		}
	}

	/**
	 * Per-user dismissal of the Root Slug notice, keyed to the values it was
	 * about, so a different mismatch later shows again.
	 *
	 * @since 4.9.8
	 */
	const ROOT_MISMATCH_DISMISSED = 'betterdocs_permalink_root_notice_dismissed';

	/**
	 * Tell a site already saved with a Single Docs Permalink outside the Root
	 * Slug, which no settings save will ever surface on its own (#149).
	 *
	 * A configuration warning, not a promotion: shown to settings managers on
	 * BetterDocs screens and Settings → Permalinks only.
	 *
	 * @since 4.9.8
	 *
	 * @return void
	 */
	public function root_mismatch_notice() {
		if ( ! current_user_can( 'edit_docs_settings' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ( false === strpos( (string) $screen->id, 'betterdocs' ) && 'options-permalink' !== $screen->id ) ) {
			return;
		}

		$mismatch = $this->stored_root_mismatch();

		if ( null === $mismatch ) {
			return;
		}

		$signature = md5( $mismatch['root'] . '|' . $mismatch['structure'] );

		if ( get_user_meta( get_current_user_id(), self::ROOT_MISMATCH_DISMISSED, true ) === $signature ) {
			return;
		}

		$tags     = strpos( $mismatch['structure'], '%' ) !== false ? substr( $mismatch['structure'], strpos( $mismatch['structure'], '%' ) ) : '';
		$settings = admin_url( 'admin.php?page=betterdocs-settings' );
		$dismiss  = wp_nonce_url( add_query_arg( 'betterdocs_dismiss_permalink_root', $signature ), 'betterdocs_dismiss_permalink_root' );

		printf(
			'<div class="notice notice-warning betterdocs-permalink-root-notice"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a href="%5$s">%6$s</a></p></div>',
			esc_html__( 'BetterDocs:', 'betterdocs' ),
			sprintf(
				/* translators: 1: the saved Single Docs Permalink, 2: the BetterDocs Root Slug, 3: the extra leading path, 4: a corrected permalink. */
				esc_html__( 'The Single Docs Permalink "%1$s" does not start with the BetterDocs Root Slug "%2$s". Every doc is served under "/%3$s/" while its archive is under "/%2$s/", which can give multilingual sites the wrong language. Change it to "%4$s" under BetterDocs → Settings → General, then re-save Settings → Permalinks.', 'betterdocs' ),
				esc_html( $mismatch['structure'] ),
				esc_html( $mismatch['root'] ),
				esc_html( $mismatch['literal'] ),
				esc_html( $mismatch['root'] . '/' . $tags )
			),
			esc_url( $settings ),
			esc_html__( 'Open BetterDocs Settings', 'betterdocs' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'betterdocs' )
		);
	}

	/**
	 * Handle the notice's Dismiss link.
	 *
	 * @since 4.9.8
	 *
	 * @return void
	 */
	public function dismiss_root_mismatch_notice() {
		if ( empty( $_GET['betterdocs_dismiss_permalink_root'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
			return;
		}

		check_admin_referer( 'betterdocs_dismiss_permalink_root' );

		update_user_meta(
			get_current_user_id(),
			self::ROOT_MISMATCH_DISMISSED,
			sanitize_key( wp_unslash( $_GET['betterdocs_dismiss_permalink_root'] ) )
		);

		wp_safe_redirect( remove_query_arg( array( 'betterdocs_dismiss_permalink_root', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Swap a BetterDocs taxonomy base slug for its WPML-translated value in term links.
	 *
	 * doc_tag / doc_category are registered with the default-language slug, so
	 * WordPress' core get_term_link() always builds `/docs-tag/{slug}/` etc. When
	 * WPML translates the "URL <taxonomy> tax slug" string, rewrite the base segment
	 * to the active language's slug so term links match the translated archive URL.
	 * No-op for other taxonomies, when the slug isn't translated, or when the base
	 * segment isn't present (e.g. MKB category permalinks that omit it).
	 *
	 * @param string   $termlink
	 * @param \WP_Term $term
	 * @param string   $taxonomy
	 * @return string
	 */
	public function taxonomy_term_link( $termlink, $term, $taxonomy ) {
		if ( ! is_string( $termlink ) ) {
			return $termlink;
		}

		$slug_map = [
			'doc_tag'      => trim( $this->settings->get( 'tag_slug', 'docs-tag' ), '/' ),
			'doc_category' => trim( $this->settings->get( 'category_slug', 'docs-category' ), '/' ),
		];

		if ( ! isset( $slug_map[ $taxonomy ] ) || $slug_map[ $taxonomy ] === '' ) {
			return $termlink;
		}

		$default    = $slug_map[ $taxonomy ];
		$translated = \WPDeveloper\BetterDocs\Utils\Helper::wpml_translated_tax_slug( $taxonomy, $default );

		if ( $translated === $default ) {
			return $termlink;
		}

		return preg_replace( '#/' . preg_quote( $default, '#' ) . '/#', '/' . $translated . '/', $termlink, 1 );
	}

	/**
	 * Handle pagination redirect
	 * Redirects pagination attempts to main archive
	 */
	public function handle_pagination_redirect() {
		if ( ! is_post_type_archive( 'docs' ) ) {
			return;
		}

		$paged = get_query_var( 'paged' );
		if ( $paged > 1 ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}

	public function remove_knowledge_base_placeholder( $permalink ) {
		$permalink_array = $this->permalink_structure( $permalink, 'arraywithpercent' );
		$permalink_array = array_filter(
			$permalink_array,
			function ( $item ) {
				return $item !== '%knowledge_base%';
			}
		);

		return trailingslashit( implode( '/', $permalink_array ) );
	}

	/**
	 * This method is hooked with an action called 'betterdocs::settings::saved'
	 *
	 * @since 2.5.0
	 *
	 * @param bool $_saved
	 * @param array $_settings
	 * @param array $_old_settings
	 *
	 * @return void
	 */
	public function save_permalink_structure( $_saved, $_settings, $_old_settings ) {
		if ( ! isset( $_settings['permalink_structure'] ) ) {
			return;
		}

		$_permalink_structure = $_settings['permalink_structure'];

		/**
		 * TODO: Let's re-check later to optimize it.
		 */
		if ( ! betterdocs()->is_pro_active() ) {
			$_permalink_structure = $this->remove_knowledge_base_placeholder( $_permalink_structure );
		}

		if ( $_permalink_structure !== $_old_settings['permalink_structure'] ) {
			$this->settings->save( 'permalink_structure', $this->permalink_structure( $_permalink_structure ) );
		}

		$old_docs_page     = isset( $_old_settings['docs_page'] ) ? $_old_settings['docs_page'] : '';
		$current_docs_page = isset( $_settings['docs_page'] ) ? $_settings['docs_page'] : '';

		// Switches the doc_category rewrite rules between flat and hierarchical
		// (PostType::enable_nested_hierarchy_doc_category_slug()), so the stored
		// rules must be rebuilt; without that, hierarchical category URLs didn't
		// resolve until something else flushed (#238).
		$old_hierarchy_slugs     = ! empty( $_old_settings['enable_category_hierarchy_slugs'] );
		$current_hierarchy_slugs = ! empty( $_settings['enable_category_hierarchy_slugs'] );

		/**
		 * This block of code decides whether it needs to be flushed or not.
		 * Flush happens after register the post type.
		 */
		switch ( true ) {
			case $_permalink_structure !== $_old_settings['permalink_structure']:
			case $_settings['docs_slug'] !== $_old_settings['docs_slug']:
			case $_settings['builtin_doc_page'] !== $_old_settings['builtin_doc_page']:
			case $current_docs_page !== $old_docs_page:
			case $_settings['tag_slug'] !== $_old_settings['tag_slug']:
			case $_settings['category_slug'] !== $_old_settings['category_slug']:
			case $current_hierarchy_slugs !== $old_hierarchy_slugs:
				$this->database->set_transient( 'betterdocs_flush_rewrite_rules', true );
				break;
		}
	}

	public function permalink_structure( $structure = '', $output = 'string' ) {
		if ( empty( $structure ) ) {
			$structure = $this->settings->get( 'permalink_structure', 'docs' );
		}

		$docs_slug = $this->get_base_slug();

		$_structure_array = explode( '%', $structure );
		if ( $_structure_array[0] == '/' ) {
			$structure = $docs_slug . $structure;
		} elseif ( $_structure_array[0] == '' ) {
			$structure = $docs_slug . '/' . $structure;
		}

		$structure = trim( $structure, '/' );

		if ( $output === 'string' ) {
			return $structure;
		}

		if ( $output === 'array' ) {
			$structure = explode( '/', $structure );
			$structure = array_map(
				function ( $item ) {
					return trim( $item, '/%' );
				},
				$structure
			);
		}

		if ( $output === 'arraywithpercent' ) {
			$structure = explode( '/', $structure );
			$structure = array_map(
				function ( $item ) {
					return trim( $item, '/' );
				},
				$structure
			);
		}

		return $structure;
	}

	public function hierarchy_based_slug_switch() {
		$hierarchy_slug = $this->settings->get( 'enable_category_hierarchy_slugs', false );
		return $hierarchy_slug;
	}

	public function get_base_slug() {
		return self::base_slug_for(
			$this->settings->get( 'docs_slug', 'docs' ),
			$this->settings->get( 'builtin_doc_page', true ),
			$this->settings->get( 'docs_page', 0 )
		);
	}

	/**
	 * The root every docs URL lives under: the BetterDocs Root Slug, or the
	 * chosen docs page's slug when the built-in docs page is off.
	 *
	 * @since 4.9.8
	 *
	 * @param string     $docs_slug        BetterDocs Root Slug.
	 * @param bool|mixed $builtin_doc_page Whether the built-in docs page is on.
	 * @param int|mixed  $docs_page        Docs page id when it is off.
	 * @return string
	 */
	public static function base_slug_for( $docs_slug, $builtin_doc_page, $docs_page ) {
		if ( ! $builtin_doc_page && ! empty( $docs_page ) ) {
			$post_info = get_post( (int) $docs_page );
			$docs_slug = $post_info instanceof WP_Post ? $post_info->post_name : $docs_slug;
		}

		return trim( (string) $docs_slug, '/' );
	}

	/**
	 * The literal path a Single Docs Permalink puts in front of its first
	 * `%tag%` when it does not start with the Root Slug, or null when it does.
	 *
	 * permalink_structure() prepends the root only to a structure that starts
	 * with a tag or a slash; one that opens with its own literal segment is used
	 * as written. Archives always live under the root, so `pl/helpdesk/%doc_category%`
	 * with root `helpdesk` served every article under a language prefix while
	 * the archive and its 404-ing article URLs stayed under `/helpdesk/` (#149).
	 *
	 * @since 4.9.8
	 *
	 * @param string $structure Single Docs Permalink as entered.
	 * @param string $root      Root slug ({@see self::base_slug_for()}).
	 * @return string|null
	 */
	public static function structure_root_mismatch( $structure, $root ) {
		$structure = trim( (string) $structure );
		$root      = trim( (string) $root, '/' );

		// Empty falls back to the default; a leading tag or slash gets the root prepended.
		if ( '' === $structure || '' === $root || '/' === $structure[0] || '%' === $structure[0] ) {
			return null;
		}

		$literal = trim( strtok( $structure, '%' ), '/' );

		if ( '' === $literal ) {
			return null;
		}

		$root_parts    = explode( '/', strtolower( $root ) );
		$literal_parts = explode( '/', strtolower( $literal ) );

		return array_slice( $literal_parts, 0, count( $root_parts ) ) === $root_parts ? null : $literal;
	}

	/**
	 * The mismatch on the stored settings, for the admin notice.
	 *
	 * @since 4.9.8
	 *
	 * @return array|null `{ root, structure, literal }`, or null when they agree.
	 */
	public function stored_root_mismatch() {
		$root      = $this->get_base_slug();
		$structure = (string) $this->settings->get( 'permalink_structure', '' );
		$literal   = self::structure_root_mismatch( $structure, $root );

		return null === $literal ? null : [
			'root'      => $root,
			'structure' => $structure,
			'literal'   => $literal
		];
	}

	public function normalzie_doc_perma_structure( $structure ) {
		$structure = $this->permalink_structure( $structure, 'arraywithpercent' );
		$structure = array_reduce(
			$structure,
			function ( $carry, $item ) {
				if ( strpos( $item, '%' ) !== false ) {
					$carry[] = $item;
				} elseif ( $carry && strpos( end( $carry ), '%' ) === false ) {
						$carry[ count( $carry ) - 1 ] .= "/$item";
				} else {
					$carry[] = $item;
				}

				return $carry;
			},
			[]
		);

		$structure[] = '%docs%';

		$group = array_filter(
			$structure,
			function ( $item ) {
				return strpos( $item, '%' ) === 0;
			}
		);

		return [
			'raw'   => $structure,
			'group' => $group
		];
	}

	public function make_regex( $segments ) {
		return array_reduce(
			$segments,
			function ( $carry, $item ) {
				$carry .= ( strpos( $item, '%' ) !== false ? '([^/]+)' : $item ) . '/';
				return $carry;
			},
			'^'
		) . '?$';
	}

	public function make_query( $segments ) {
		$query   = [];
		$matchId = 1;

		foreach ( $segments as $segment ) {
			$query[] = trim( $segment, '%' ) . '=$matches[' . $matchId . ']';
			++$matchId;
		}

		return 'index.php?' . implode( '&', $query ) . '&post_type=docs';
	}

	public function rules() {
		/**
		 * docs can be dynamic / as its a root slug
		 *
		 * https://url/docs/kb-slug
		 * https://url/docs/kb-slug/category-slug
		 * https://url/docs-category/category-slug
		 *
		 * Docs Visit:
		 * docs can be dynamic / as its a root slug
		 * or docs can be change by settings.
		 *
		 * https://url/docs/(docs-slug)
		 * https://url/docs/(cat-slug)/(docs-slug)
		 * https://url/docs/(kb-slug)/(docs-slug)
		 * https://url/docs/(kb-slug)/(cat-slug)/(docs-slug)
		 * https://url/docs/(cat-slug)/(kb-slug)/(docs-slug)
		 */

		$base 			= $this->get_base_slug();
		$hierarchy_slug = $this->hierarchy_based_slug_switch();

		// Add rule to handle pagination attempts
		$this->add_rewrite_rule(
			'^' . $base . '/page/([0-9]+)/?$',
			'index.php?post_type=docs',
			'top'
		);

        $base = $this->get_base_slug();
        $this->add_rewrite_rule( '^' . $base . '/(feed|rdf|rss|rss2|atom)/?$', 'index.php?post_type=docs&feed=$matches[1]' );
        $this->add_rewrite_rule( '^' . $base . '/authors/([0-9]+)/?$', 'index.php?post_type=docs&author=$matches[1]' );
		$this->add_rewrite_rule( '^' . $base . '/authors/([0-9]+)/page/([0-9]+)/?$', 'index.php?post_type=docs&author=$matches[1]&page=$matches[2]' );

		/**
		 * This code of blocks used to determine single docs permalink.
		 */
		$_docs_perma_struct    = betterdocs()->settings->get( 'permalink_structure', 'docs' );
		$_normalized_structure = $this->normalzie_doc_perma_structure( $_docs_perma_struct );

		if( $hierarchy_slug ) { // register hierarchy based slug rewrite rule, for single doc permalink
			// When MKB or WPML is used, the actual base for single docs might differ from the generic $base
			$perma_base = isset( $_normalized_structure['raw'][0] ) && strpos( $_normalized_structure['raw'][0], '%' ) === false 
				? $_normalized_structure['raw'][0] 
				: $base;
				
			$this->add_rewrite_rule( '^' . $perma_base . '/(.+?)/([^/]+)(?:/([0-9]+))?/?$', 'index.php?doc_category=$matches[1]&docs=$matches[2]&post_type=docs', 'top' );
			
			// Removed flush_rewrite_rules() from here. Calling flush_rewrite_rules() on the 'init' hook causes 
			// infinite database updates and destroys custom rules when WPML or MKB dynamically filters keys.
		}

		$_feed_regex   = $_normalized_structure['raw'];
		$_feed_regex[] = '(feed|rdf|rss|rss2|atom)';
		$_feed_group   = $_normalized_structure['group'];
		$_feed_group[] = '%feed%';

		$this->add_rewrite_rule( $this->make_regex( $_feed_regex ), $this->make_query( $_feed_group ) );

		$this->add_rewrite_rule(
			$this->make_regex( $_normalized_structure['raw'] ),
			$this->make_query( $_normalized_structure['group'] )
		);

		$this->add_rewrite_rule( '^' . $base . '/(feed|rdf|rss|rss2|atom)/?$', 'index.php?post_type=docs&feed=$matches[1]' );
	}

	public function add_rewrite_rule( $regex, $query, $after = 'top' ) {
		add_rewrite_rule( $regex, $query, $after );
	}

	public function docs_type_rewrite( $rewrite, $slug ) {
		$permalink           = betterdocs()->settings->get( 'permalink_structure', 'docs/' );
		$permalink_structure = $this->permalink_structure( $permalink, 'array' );
		$permalink           = apply_filters( 'betterdocs_docs_type_rewrite_permalink', $permalink, $slug, $permalink_structure );

		/**
		 * TODO: Let's re-check later for optimization.
		 */
		if ( ! betterdocs()->is_pro_active() ) {
			$permalink = $this->remove_knowledge_base_placeholder( $permalink );
		}

		return apply_filters(
			'betterdocs_docs_rewrite',
			[
				'slug'       => trim( $permalink, '/' ),
				'with_front' => false
			],
			$slug
		);
	}
}
