<?php
/**
 * Plugin Name: Classic Menu Sync for Block
 * Plugin URI: https://github.com/WEBLAZER/classic-menu-sync-for-block
 * GitHub Plugin URI: https://github.com/WEBLAZER/classic-menu-sync-for-block
 * Description: Automatically synchronizes Navigation blocks with classic menus using WordPress native import system.
 * Version: 1.0.3
 * Author: weblazer
 * Author URI: https://profiles.wordpress.org/weblazer/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: classic-menu-sync-for-block
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Classic_Menu_Sync_For_Block {

	/**
	 * Initialize the plugin.
	 */
	public static function init() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_editor_assets' ) );
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'sync_navigation_blocks_on_menu_save' ), 10, 1 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_action( 'init', array( __CLASS__, 'register_meta_fields' ) );

		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'handle_review_notice_action' ) );
			add_action( 'admin_notices', array( __CLASS__, 'render_review_notice' ) );
			add_action( 'wp_ajax_cmsb_dismiss_review_notice', array( __CLASS__, 'handle_ajax_dismiss_review_notice' ) );
		}
	}

	/**
	 * Enqueue editor assets.
	 */
	public static function enqueue_editor_assets() {
		wp_enqueue_script(
			'classic-menu-sync-for-block',
			plugins_url( 'assets/editor.js', __FILE__ ),
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-i18n', 'wp-block-editor', 'wp-compose', 'wp-hooks', 'wp-api-fetch' ),
			'1.0.3',
			true
		);

		wp_enqueue_style(
			'classic-menu-sync-for-block',
			plugins_url( 'assets/editor.css', __FILE__ ),
			array(),
			'1.0.2'
		);

		// Pass available menus to JavaScript
		$menus = wp_get_nav_menus();
		$menu_options = array();
		foreach ( $menus as $menu ) {
			$menu_options[] = array(
				'label' => $menu->name,
				'value' => $menu->term_id,
			);
		}

		wp_localize_script(
			'classic-menu-sync-for-block',
			'classicMenuSyncForBlock',
			array(
				'menus' => $menu_options,
				'nonce' => wp_create_nonce( 'classic_menu_sync_for_block' ),
			)
		);
	}

	/**
	 * Register REST API routes.
	 */
	public static function register_rest_routes() {
		register_rest_route(
			'classic-menu-sync-for-block/v1',
			'/sync/(?P<post_id>\d+)/(?P<menu_id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_sync_navigation' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_theme_options' );
				},
				'args'                => array(
					'post_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'menu_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'classic-menu-sync-for-block/v1',
			'/settings/(?P<post_id>\d+)',
			array(
				'methods'             => array( WP_REST_Server::READABLE, WP_REST_Server::CREATABLE ),
				'callback'            => array( __CLASS__, 'rest_handle_settings' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_theme_options' );
				},
				'args'                => array(
					'post_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'linked_menu_id' => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'auto_sync_enabled' => array(
						'type' => 'boolean',
					),
				),
			)
		);
	}

	/**
	 * REST callback to sync a navigation block with a classic menu.
	 */
	public static function rest_sync_navigation( WP_REST_Request $request ) {
		$post_id = $request->get_param( 'post_id' );
		$menu_id = $request->get_param( 'menu_id' );

		$result = self::sync_navigation_with_classic_menu( $post_id, $menu_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array( 'success' => true ) );
	}

	/**
	 * REST callback to handle navigation settings (GET and POST).
	 */
	public static function rest_handle_settings( WP_REST_Request $request ) {
		$post_id = $request->get_param( 'post_id' );

		if ( $request->get_method() === 'POST' ) {
			// Save settings
			$linked_menu_id = $request->get_param( 'linked_menu_id' );
			$auto_sync_enabled = $request->get_param( 'auto_sync_enabled' );

			if ( $linked_menu_id !== null ) {
				if ( $linked_menu_id ) {
					update_post_meta( $post_id, '_nas_linked_menu_id', $linked_menu_id );
				} else {
					// Remove the link if menu ID is null/empty (disable sync)
					delete_post_meta( $post_id, '_nas_linked_menu_id' );
				}
			}

			if ( $auto_sync_enabled !== null ) {
				update_post_meta( $post_id, '_nas_auto_sync_enabled', $auto_sync_enabled ? '1' : '0' );
			}
		}

		// Return current settings
		$linked_menu_id = get_post_meta( $post_id, '_nas_linked_menu_id', true );
		$auto_sync_enabled = get_post_meta( $post_id, '_nas_auto_sync_enabled', true );
		$last_sync = get_post_meta( $post_id, '_nas_last_sync', true );

		return rest_ensure_response( array(
			'linked_menu_id' => $linked_menu_id ? intval( $linked_menu_id ) : null,
			'auto_sync_enabled' => $auto_sync_enabled === '1',
			'last_sync' => $last_sync ? intval( $last_sync ) : null,
		) );
	}

	/**
	 * Sync navigation blocks when a classic menu is saved.
	 */
	public static function sync_navigation_blocks_on_menu_save( $menu_id ) {
		// Check cache first to avoid repeated queries
		$cache_key = 'classic_menu_sync_nav_posts_' . $menu_id;
		$linked_navigations = wp_cache_get( $cache_key, 'classic_menu_sync_for_block' );
		
		if ( false === $linked_navigations ) {
			// Use WP_Query for better performance control and WordPress compliance
			$query = new WP_Query( array(
				'post_type'      => 'wp_navigation',
				'post_status'    => 'publish',
				'meta_query'     => array(
					array(
						'key'     => '_nas_linked_menu_id',
						'value'   => $menu_id,
						'compare' => '=',
					),
				),
				'fields'         => 'ids',
				'posts_per_page' => 100, // Reasonable limit instead of -1
				'no_found_rows'  => true, // Skip counting for performance
				'update_post_meta_cache' => false, // Skip meta cache
				'update_post_term_cache' => false, // Skip term cache
			) );
			
			$linked_navigations = $query->posts;
			
			// Cache for 5 minutes
			wp_cache_set( $cache_key, $linked_navigations, 'classic_menu_sync_for_block', 300 );
		}

		foreach ( $linked_navigations as $navigation_id ) {
			// Clear cache when syncing to ensure fresh data
			wp_cache_delete( 'classic_menu_sync_nav_posts_' . $menu_id, 'classic_menu_sync_for_block' );
			self::sync_navigation_with_classic_menu( (int) $navigation_id, $menu_id );
		}
	}

	/**
	 * Sync a navigation post with a classic menu using WordPress native converter.
	 */
	public static function sync_navigation_with_classic_menu( $post_id, $menu_id ) {
		if ( ! class_exists( 'WP_Classic_To_Block_Menu_Converter' ) ) {
			return new WP_Error( 'converter_not_available', __( 'Menu converter not available.', 'classic-menu-sync-for-block' ) );
		}

		$menu = wp_get_nav_menu_object( $menu_id );
		if ( ! $menu ) {
			return new WP_Error( 'invalid_menu', __( 'Menu not found.', 'classic-menu-sync-for-block' ) );
		}

		// Convert classic menu to blocks using WordPress native converter
		$blocks_content = WP_Classic_To_Block_Menu_Converter::convert( $menu );

		if ( is_wp_error( $blocks_content ) ) {
			return $blocks_content;
		}

		// Update the navigation post
		$result = wp_update_post( array(
			'ID'           => $post_id,
			'post_content' => $blocks_content,
		) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Store the link between navigation and menu (only if not already set)
		if ( ! get_post_meta( $post_id, '_nas_linked_menu_id', true ) ) {
			update_post_meta( $post_id, '_nas_linked_menu_id', $menu_id );
		}
		update_post_meta( $post_id, '_nas_last_sync', time() );

		return true;
	}

	/**
	 * Get the linked menu ID for a navigation post.
	 */
	public static function get_linked_menu_id( $post_id ) {
		return get_post_meta( $post_id, '_nas_linked_menu_id', true );
	}

	/**
	 * Check if auto-sync is enabled for a navigation post.
	 */
	public static function is_auto_sync_enabled( $post_id ) {
		return get_post_meta( $post_id, '_nas_auto_sync_enabled', true ) === '1';
	}

	/**
	 * Register meta fields for REST API access.
	 */
	public static function register_meta_fields() {
		register_post_meta( 'wp_navigation', '_nas_linked_menu_id', array(
			'type'         => 'integer',
			'single'       => true,
			'show_in_rest' => true,
		) );

		register_post_meta( 'wp_navigation', '_nas_auto_sync_enabled', array(
			'type'         => 'string',
			'single'       => true,
			'show_in_rest' => true,
		) );

		register_post_meta( 'wp_navigation', '_nas_last_sync', array(
			'type'         => 'integer',
			'single'       => true,
			'show_in_rest' => true,
		) );
	}

	/**
	 * Renders a non-intrusive review & Ko-fi notice after 7 days of activation.
	 */
	public static function render_review_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$test_notice = isset( $_GET['cmsb_test_review_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['cmsb_test_review_notice'] ) ) : '';
		$is_testing  = ( '1' === $test_notice );

		if ( ! $is_testing && ! self::should_show_review_notice() ) {
			return;
		}

		$nonce       = wp_create_nonce( 'cmsb_review_notice_nonce' );
		$review_url  = 'https://wordpress.org/support/plugin/classic-menu-sync-for-block/reviews/#new-post';
		$action_base = admin_url( 'admin-post.php?action=cmsb_dismiss_review_notice&_wpnonce=' . $nonce );
		$later_url   = add_query_arg( array( 'mode' => 'later' ), $action_base );
		$never_url   = add_query_arg( array( 'mode' => 'never' ), $action_base );
		?>
		<div class="notice notice-info is-dismissible cmsb-review-notice" data-nonce="<?php echo esc_attr( $nonce ); ?>" style="padding: 12px 14px; border-left-color: #2271b1;">
			<?php if ( $is_testing ) : ?>
				<div style="background: #fcf8e3; color: #8a6d3b; border: 1px solid #faebcc; padding: 3px 8px; margin-bottom: 8px; border-radius: 3px; font-weight: 600; font-size: 11px; display: inline-block;">
					<?php esc_html_e( 'TEST MODE ACTIVE (?cmsb_test_review_notice=1)', 'classic-menu-sync-for-block' ); ?>
				</div>
			<?php endif; ?>
			<p style="font-size: 14px; font-weight: 600; color: #1d2327; margin: 2px 0 4px 0;">
				<?php esc_html_e( 'Enjoying Classic Menu Sync for Block?', 'classic-menu-sync-for-block' ); ?>
			</p>
			<p style="margin: 0 0 10px 0; font-size: 13px; line-height: 1.5; color: #50575e; max-width: 900px;">
				<?php esc_html_e( 'Thank you for using our plugin! If it saves you time syncing your WordPress menus, could you take a minute to leave a 5-star review on WordPress.org? It really helps independent development.', 'classic-menu-sync-for-block' ); ?>
			</p>
			<div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
				<a href="<?php echo esc_url( $review_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary cmsb-review-done">
					<?php esc_html_e( 'Leave a 5-star review', 'classic-menu-sync-for-block' ); ?>
				</a>
				<a href="https://ko-fi.com/weblazer" target="_blank" rel="noopener noreferrer" class="button button-secondary">
					<?php esc_html_e( 'Buy me a coffee (Ko-fi)', 'classic-menu-sync-for-block' ); ?>
				</a>
				<a href="<?php echo esc_url( $later_url ); ?>" class="button button-secondary">
					<?php esc_html_e( 'Remind me later (14 days)', 'classic-menu-sync-for-block' ); ?>
				</a>
				<a href="<?php echo esc_url( $never_url ); ?>" class="button-link" style="color: #646970; text-decoration: underline; font-size: 12px; margin-left: 4px;">
					<?php esc_html_e( 'Already done / Dismiss', 'classic-menu-sync-for-block' ); ?>
				</a>
			</div>
		</div>
		<script>
		(function () {
			var notice = document.querySelector('.cmsb-review-notice');
			if (!notice || typeof ajaxurl === 'undefined') return;
			var nonce = notice.getAttribute('data-nonce');
			var sendDismiss = function (mode) {
				var body = new URLSearchParams();
				body.append('action', 'cmsb_dismiss_review_notice');
				body.append('mode', mode);
				body.append('_wpnonce', nonce);
				fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body });
			};
			notice.addEventListener('click', function (e) {
				if (e.target.closest('.notice-dismiss')) {
					sendDismiss('later');
				} else if (e.target.closest('.cmsb-review-done')) {
					sendDismiss('done');
					notice.style.display = 'none';
				}
			});
		})();
		</script>
		<?php
	}

	/**
	 * Handles non-AJAX dismissal links.
	 */
	public static function handle_review_notice_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'cmsb_dismiss_review_notice' !== $action ) {
			return;
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'cmsb_review_notice_nonce' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'classic-menu-sync-for-block' ) );
		}

		$mode = isset( $_GET['mode'] ) ? sanitize_text_field( wp_unslash( $_GET['mode'] ) ) : 'later';
		self::save_review_notice_state( $mode );

		$redirect = wp_get_referer() ? wp_get_referer() : admin_url();
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handles AJAX dismissal.
	 */
	public static function handle_ajax_dismiss_review_notice() {
		check_ajax_referer( 'cmsb_review_notice_nonce', '_wpnonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}

		$mode = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : 'later';
		self::save_review_notice_state( $mode );

		wp_send_json_success();
	}

	/**
	 * Determines whether the review notice should be displayed.
	 *
	 * @return bool
	 */
	private static function should_show_review_notice() {
		$dismissed_state = get_option( 'cmsb_review_notice_dismissed', false );

		if ( 'never' === $dismissed_state || 'done' === $dismissed_state ) {
			return false;
		}

		if ( is_numeric( $dismissed_state ) && time() < (int) $dismissed_state ) {
			return false;
		}

		$first_activated = (int) get_option( 'cmsb_first_activated', 0 );

		if ( 0 === $first_activated ) {
			update_option( 'cmsb_first_activated', time(), false );
			return false;
		}

		return time() >= ( $first_activated + ( 7 * DAY_IN_SECONDS ) );
	}

	/**
	 * Saves the dismissal state.
	 *
	 * @param string $mode Dismissal mode ('done', 'never', or 'later').
	 */
	private static function save_review_notice_state( $mode ) {
		if ( 'done' === $mode || 'never' === $mode ) {
			update_option( 'cmsb_review_notice_dismissed', 'never', false );
		} elseif ( 'later' === $mode ) {
			$snooze_until = time() + ( 14 * DAY_IN_SECONDS );
			update_option( 'cmsb_review_notice_dismissed', (string) $snooze_until, false );
		}
	}
}

// Initialize the plugin
Classic_Menu_Sync_For_Block::init();