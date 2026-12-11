<?php
namespace WPDeveloper\BetterDocs\FrontEnd;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}


use WPDeveloper\BetterDocs\Utils\Base;
use WPDeveloper\BetterDocs\Utils\Views;
use WPDeveloper\BetterDocs\Utils\Database;
use WPDeveloper\BetterDocs\Dependencies\DI\Container;

class TemplateLoader extends Base {
	public $is_fse_theme = false;
	private $templates_dir;
	private $block_templates_dir;
	private $container;
	private $database;
	private $views;

	public function __construct( Container $container ) {
		$this->container = $container;
		$this->database  = $this->container->get( Database::class );
		$this->views     = $this->container->get( Views::class );
	}

	/**
	 * Whether the Single Doc "Encyclopedia Layout" (`layout-7`) can be used: it
	 * ships with Pro and only fits while Encyclopedia is on with Docs as its
	 * source.
	 *
	 * @since 4.9.8
	 *
	 * @return bool
	 */
	public static function encyclopedia_single_layout_available() {
		$available = betterdocs()->is_pro_active()
			&& (bool) betterdocs()->settings->get( 'enable_encyclopedia', false )
			&& 'docs' === betterdocs()->settings->get( 'encyclopedia_source', 'docs' );

		/**
		 * Filters whether single docs may use the Encyclopedia Layout.
		 *
		 * @since 4.9.8
		 *
		 * @param bool $available
		 */
		return (bool) apply_filters( 'betterdocs_encyclopedia_single_layout_available', $available );
	}

	/**
	 * Resolve a stored Single Doc layout that can no longer be used.
	 *
	 * The Encyclopedia Layout prints the A-Z trail and template for every doc.
	 * The Customizer stops offering it once Encyclopedia is off or sourced from
	 * Glossaries, but the stored value was never re-checked, so docs kept the
	 * Encyclopedia trail with no visible way to change it (#309). Hooked on
	 * `theme_mod_betterdocs_single_layout_select`, so every reader agrees.
	 *
	 * @since 4.9.8
	 *
	 * @param mixed $layout Stored layout.
	 * @return mixed
	 */
	public function resolve_single_layout( $layout ) {
		if ( 'layout-7' !== $layout || self::encyclopedia_single_layout_available() ) {
			return $layout;
		}

		/**
		 * Filters the layout used instead of an unavailable Encyclopedia Layout.
		 *
		 * @since 4.9.8
		 *
		 * @param string $fallback Default `layout-8`.
		 */
		$fallback = sanitize_key( (string) apply_filters( 'betterdocs_single_layout_encyclopedia_fallback', 'layout-8' ) );

		return ( '' === $fallback || 'layout-7' === $fallback ) ? 'layout-8' : $fallback;
	}

	/**
	 * @since 4.9.8
	 *
	 * @return void
	 */
	public function register_single_layout_guard() {
		add_filter( 'theme_mod_betterdocs_single_layout_select', [ $this, 'resolve_single_layout' ] );
	}

	public function init() {
		$this->is_fse_theme = $this->is_fse_theme();

		if ( $this->is_fse_theme ) {
			// Block themes have no PHP template-hierarchy hook for the glossaries
			// (encyclopedia) taxonomy, so single glossary entries fall through to the
			// theme's default block template and render the generic docs/archive
			// output instead of the BetterDocs glossary template (fbs-79870). Force
			// the glossary template via template_include, which runs after
			// locate_block_template() so it wins over the block-template fallback.
			add_filter( 'template_include', [ $this, 'fse_glossaries_template' ], 99 );
		}

		if ( ! $this->is_fse_theme ) {
			add_filter( 'archive_template', [ $this, 'archive_template' ] );
			add_filter( 'single_template', [ $this, 'single_template' ] );
		}
	}

	/**
	 * Load the BetterDocs glossary template for single glossary (encyclopedia)
	 * taxonomy pages under block (FSE) themes. Mirrors the glossaries branch of
	 * archive_template() used for classic themes. Runs late on template_include
	 * so it overrides the block-template fallback that would otherwise render the
	 * generic docs archive. (fbs-79870)
	 *
	 * @param string $template The template path resolved so far.
	 * @return string
	 */
	public function fse_glossaries_template( $template ) {
		if ( ! is_tax( 'glossaries' ) ) {
			return $template;
		}

		$_default_template = 'templates/single/layout-1';
		$layout            = 'templates/single/layout-7';
		$eligible_template = $this->views->path( $layout, $_default_template );

		if ( file_exists( $eligible_template ) ) {
			$template = $eligible_template;
		}

		return apply_filters( 'betterdocs_archives_template', $template, $layout, $_default_template, $this->views );
	}

	/**
	 * Render Thrive Header Markup
	 *
	 * Outputs the header section and starts the main container for the page content.
	 *
	 * @return void
	 */
	public function render_thrive_header() {
		// Retrieve and sanitize the header content allowing limited HTML
		$header_content = thrive_template()->render_theme_hf_section( THRIVE_HEADER_SECTION );
		echo '<div id="wrapper">' . wp_kses_post( $header_content ) . '<div id="content"><div class="main-container">';
	}

	/**
	 * Render Thrive Footer Markup
	 *
	 * Outputs the footer section and closes the main content container.
	 *
	 * @return void
	 */
	public function render_thrive_footer() {
		// Retrieve and sanitize the footer content allowing limited HTML
		$footer_content = thrive_template()->render_theme_hf_section( THRIVE_FOOTER_SECTION );
		echo '</div></div>' . wp_kses_post( $footer_content ) . '</div>';
	}


	/**
	 * Returns the archive template for the 'docs' custom post type.
	 * If the post type is not 'docs' or it's an embed request, returns the original template.
	 * If custom archive templates are found in the theme, returns the appropriate template.
	 * Otherwise, returns the default archive template based on the selected layout.
	 * @param string $template The original template.
	 * @return string The archive template.
	 */
	public function archive_template( $template ) {
		if( is_tax('doc_category') ) {
			// If 'archive-doc_category.php' exists in the theme, return it
			$theme_template = locate_template( 'archive-doc_category.php' );
			if ( $theme_template ) {
				return $theme_template;
			}
		}

		if ( is_tax( 'glossaries' ) ) {
			// Use a custom taxonomy template for your custom taxonomy

			$_default_template = 'templates/single/layout-1';
			$layout            = 'templates/single/layout-7';

			$eligible_template = $this->views->path( $layout, $_default_template );

			if ( file_exists( $eligible_template ) ) {
				$template = &$eligible_template;
			}

			return apply_filters( 'betterdocs_archives_template', $template, $layout, $_default_template, $this->views );
		}

		if ( get_post_type() !== 'docs' && ! is_tax('doc_category') && ! is_tax( 'doc_tag' ) && ! is_tax( 'knowledge_base' ) ) {
			return $template;
		}

		if ( is_embed() ) {
			return $template;
		}

		if ( $this->locate_archives() ) {
			return $this->locate_archives();
		}

		$_default_template = 'templates/archives/layout-1';
		$layout            = $this->database->get_theme_mod( 'betterdocs_docs_layout_select', 'layout-7' );
		$_template         = 'templates/archives/' . $layout;
		
		if ( is_tax( 'doc_category' ) ) {
			$category_layout = $this->database->get_theme_mod( 'betterdocs_archive_layout_select', 'layout-7' );
			if ( $category_layout == 'layout-7' || $category_layout == 'layout-8' ) {
				$_template = 'templates/archives/categories/' . $category_layout;
			} else {
				$_template = 'templates/taxonomy-doc_category';
			}
			$_default_template = $_template;
		} elseif ( is_tax( 'doc_tag' ) ) {
			$_template         = 'templates/taxonomy-doc_tag';
			$_default_template = $_template;
		}

		$eligible_template = $this->views->path( $_template, $_default_template );

		//Render The Header Footer When Thrive Builder Theme Is Activated
		if ( wp_get_theme() == 'Thrive Theme Builder' ) {
			$this->render_thrive_header_footer();
		}

		if ( file_exists( $eligible_template ) ) {
			$template = &$eligible_template;
		}

		return apply_filters( 'betterdocs_archives_template', $template, $layout, $_default_template, $this->views );
	}

	/**
	 * Locates custom archive templates from the theme.
	 * Checks for 'archive-docs.php', 'taxonomy-doc_category.php', 'taxonomy-doc_tag.php', and 'taxonomy-knowledge_base.php'.
	 * Returns the template path if found, otherwise returns false.
	 * @return string|false The template path or false if not found.
	 */
	public function locate_archives() {
		$archive_docs   = locate_template( 'archive-docs.php' );
		$doc_category   = locate_template( 'taxonomy-doc_category.php' );
		$doc_tag        = locate_template( 'taxonomy-doc_tag.php' );
		$knowledge_base = locate_template( 'taxonomy-knowledge_base.php' );

		if ( is_post_type_archive( 'docs' ) && $archive_docs ) {
			return $archive_docs;
		} elseif ( is_tax( 'doc_category' ) && $doc_category ) {
			return $doc_category;
		} elseif ( is_tax( 'doc_tag' ) && $doc_tag ) {
			return $doc_tag;
		} elseif ( is_tax( 'knowledge_base' ) && $archive_docs ) {
			return $knowledge_base;
		}

		return false;
	}

	/**
	 * Render Thriver Header Footer When Thrive Theme Is Activated
	 *
	 * @return void
	 */
	public function render_thrive_header_footer() {
		add_action( 'get_header', [ $this, 'render_thrive_header' ], 10 );
		add_action( 'get_footer', [ $this, 'render_thrive_footer' ], 10 );
	}

	/**
	 * Returns the template for single 'docs' custom post type.
	 * If the current post type is not 'docs', returns the original template.
	 * If 'single-docs.php' exists in the theme, returns it.
	 * Otherwise, returns the default single template based on the selected layout.
	 * @param string $template The original template.
	 * @return string The single template.
	 */
	public function single_template( $template ) {
		if ( ! is_singular( 'docs' ) ) {
			return $template;
		}

		// If 'single-docs.php' exists in the theme, return it
		$theme_template = locate_template( 'single-docs.php' );
		if ( $theme_template ) {
			return $theme_template;
		}

		//Render The Header Footer When Thrive Builder Theme Is Activated
		if ( wp_get_theme() == 'Thrive Theme Builder' ) {
			$this->render_thrive_header_footer();
		}

		$_default_template = 'templates/single/layout-1';
		$layout            = $this->database->get_theme_mod( 'betterdocs_single_layout_select', 'layout-8' );
		$layout            = 'templates/single/' . $layout;

		$eligible_template = $this->views->path( $layout, $_default_template );

		if ( file_exists( $eligible_template ) ) {
			$template = &$eligible_template;
		}

		return apply_filters( 'betterdocs_single_template', $template, $layout, $_default_template, $this->views );
	}

	/**
	 * Summary of is_fse_theme
	 * @return bool
	 *
	 * @suppress PHP0417
	 */
	private function is_fse_theme() {
		if ( function_exists( 'wp_is_block_theme' ) ) {
			return (bool) wp_is_block_theme();
		}
		if ( function_exists( 'gutenberg_is_fse_theme' ) ) {
			return (bool) gutenberg_is_fse_theme();
		}

		return false;
	}
}
