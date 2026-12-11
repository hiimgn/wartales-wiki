<?php

namespace WPDeveloper\BetterDocs\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class NoticePointers {
	const PROMOTION_URL = 'https://betterdocs.co/bfcm2026/admin-notice';
	const BETTERDOCS_POINTER_ID = 'toplevel_page_betterdocs-dashboard';
	const DISMISS_ACTION_KEY = 'betterdocs_black_friday_pointer_2026';
	const USER_META_KEY = 'betterdocs_introduction_meta';

	public function __construct() {
		add_action( 'admin_print_footer_scripts', [ $this, 'enqueue_notice' ] );
	}

	public function enqueue_notice() {
		// Only show on BetterDocs screens
		$screen = get_current_screen();

		if ( ! $screen ) {
			return;
		}

		// Check if we're on allowed pages
		if ( ! $this->is_allowed_page( $screen ) ) {
			return;
		}

		// Check basic conditions
		if ( ! self::is_user_allowed() || self::is_dismissed() || ! self::is_campaign_time() || self::has_pro() ) {
			return;
		}

		$this->enqueue_dependencies();

		$pointer_content = '<h3>' . esc_html__( 'Black Friday Is On!', 'betterdocs' ) . '</h3>';
		$pointer_content .= '<p>' . esc_html__( 'Up to 40% off BetterDocs Pro. Unlock API documentation, advanced analytics & content intelligence with AI-powered knowledge bases.', 'betterdocs' ) . '</p>';
		$pointer_content .= sprintf(
			'<p class="betterdocs-bf-pointer-cta"><a class="button button-primary" href="%s" target="_blank">%s</a></p>',
			self::PROMOTION_URL,
			esc_html__( 'View Deals', 'betterdocs' )
		);

		$allowed_tags = [
			'h3' => [],
			'p' => [
				'class' => [],
			],
			'a' => [
				'class' => [],
				'target' => [ '_blank' ],
				'href' => [],
			],
		];
		$edge = is_rtl() ? 'right' : 'left';
		?>

		<style>
			/* "View Deals" and the pointer's own Dismiss link on one row. */
			.wp-pointer.betterdocs-bf-pointer .wp-pointer-content {
				display: flex;
				flex-wrap: wrap;
				align-items: center;
			}

			.wp-pointer.betterdocs-bf-pointer .wp-pointer-content > h3,
			.wp-pointer.betterdocs-bf-pointer .wp-pointer-content > p {
				flex: 0 0 100%;
				box-sizing: border-box;
			}

			.wp-pointer.betterdocs-bf-pointer .wp-pointer-content > p.betterdocs-bf-pointer-cta {
				flex: 1 1 auto;
				margin: 12px 0 0;
			}

			.wp-pointer.betterdocs-bf-pointer .wp-pointer-buttons {
				flex: 0 0 auto;
				margin-top: 12px;
				padding: 0 20px;
			}
		</style>

		<script>
			jQuery( document ).ready( function( $ ) {
				// Centre on the whole BetterDocs menu block (link + submenu), so
				// the pointer sits beside the menu and clear of the top notice.
				var $target = $( "#<?php echo esc_attr( self::BETTERDOCS_POINTER_ID ); ?>" );

				if ( ! $target.length ) {
					return;
				}

				$target.pointer( {
					pointerClass: "wp-pointer betterdocs-bf-pointer",
					content: '<?php echo wp_kses( $pointer_content, $allowed_tags ); ?>',
					position: {
						edge: "<?php echo esc_js( $edge ); ?>",
						align: "center"
					},
					close: function() {
						// Send AJAX request to mark as dismissed
						$.ajax({
							url: ajaxurl,
							type: 'POST',
							data: {
								action: 'betterdocs_dismiss_black_friday_pointer',
								nonce: '<?php echo esc_js( wp_create_nonce( 'betterdocs_dismiss_pointer' ) ); ?>',
								introduction_key: '<?php echo esc_attr( self::DISMISS_ACTION_KEY ); ?>'
							}
						});
					}
				} ).pointer( "open" );

				// Keep the pointer stuck to the admin menu. While the menu is
				// pinned (body.sticky-menu) it doesn't scroll, so the pointer
				// is fixed too; otherwise both scroll with the page.
				var $pointer = $target.pointer( "widget" );
				var isFixed = null;

				function stickPointer( force ) {
					var fixed = $( document.body ).hasClass( "sticky-menu" );

					if ( ! $pointer.is( ":visible" ) || ( ! force && fixed === isFixed ) ) {
						return;
					}

					isFixed = fixed;
					$pointer.css( "position", fixed ? "fixed" : "absolute" );
					$target.pointer( "reposition" );
				}

				// common.js toggles sticky-menu in its own scroll/resize
				// handlers, so read it on the next frame.
				$( window ).on( "scroll.betterdocsPointer", function() {
					window.requestAnimationFrame( function() { stickPointer( false ); } );
				} ).on( "resize.betterdocsPointer", function() {
					window.requestAnimationFrame( function() { stickPointer( true ); } );
				} );

				stickPointer( true );
			} );
		</script>
		<?php
	}

	public static function should_display_notice(): bool {
		return self::is_user_allowed() &&
			! self::is_dismissed() &&
			self::is_campaign_time();
	}

	/**
	 * Check if current page is allowed to show the pointer
	 *
	 * @param WP_Screen $screen Current screen object
	 * @return bool
	 */
	private function is_allowed_page( $screen ): bool {
		// BetterDocs admin pages only — never the WP Dashboard or Plugins screen
		// (WP.org guideline 11).
		$betterdocs_screens = [
			'toplevel_page_betterdocs-dashboard',
			'betterdocs_page_betterdocs-admin',
			'betterdocs_page_betterdocs-settings',
			'betterdocs_page_betterdocs-analytics',
			'betterdocs_page_betterdocs-glossaries',
			'betterdocs_page_betterdocs-faq',
			'betterdocs_page_betterdocs-ai-chatbot',
			'edit-doc_category',
			'edit-doc_tag',
			'edit-knowledge_base',
		];

		return in_array( $screen->id, $betterdocs_screens, true );
	}

	private static function is_user_allowed(): bool {
		return current_user_can( 'manage_options' ) || current_user_can( 'edit_docs' );
	}

	private static function is_campaign_time() {
		// 15 November to 14 December 2026 in the site's own time, the same
		// window as the 'black-friday-26' notice in Core\Admin::notices().
		$timezone = wp_timezone();
		$start = new \DateTime( '2026-11-15 00:00:00', $timezone );
		$end = new \DateTime( '2026-12-14 23:59:59', $timezone );
		$now = new \DateTime( 'now', $timezone );

		return $now >= $start && $now <= $end;
	}

	private function enqueue_dependencies() {
		wp_enqueue_script( 'wp-pointer' );
		wp_enqueue_style( 'wp-pointer' );
	}

	private static function is_dismissed(): bool {
		return self::get_introduction_meta( self::DISMISS_ACTION_KEY );
	}

	/**
	 * Get introduction meta for the current user
	 *
	 * @param string|null $key Optional. Specific key to retrieve.
	 * @return mixed
	 */
	public static function get_introduction_meta( $key = null ) {
		$user_id = get_current_user_id();
		$introduction_meta = get_user_meta( $user_id, self::USER_META_KEY, true );

		if ( ! is_array( $introduction_meta ) ) {
			$introduction_meta = [];
		}

		if ( $key ) {
			return isset( $introduction_meta[ $key ] ) ? $introduction_meta[ $key ] : false;
		}

		return $introduction_meta;
	}

	/**
	 * Set introduction meta for the current user
	 *
	 * @param string $key The introduction key to set.
	 * @return void
	 */
	public static function set_introduction_viewed( $key ) {
		$user_id = get_current_user_id();
		$introduction_meta = self::get_introduction_meta();

		$introduction_meta[ $key ] = true;

		update_user_meta( $user_id, self::USER_META_KEY, $introduction_meta );
	}

	private static function has_pro(): bool {
		return is_plugin_active( 'betterdocs-pro/betterdocs-pro.php' );
	}
}

