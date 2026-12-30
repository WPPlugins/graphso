<?php
/**
 * Plugin Name:       Graphso – Creating a Shareable Graphics Card
 * Plugin URI:        https://graphsopro.seonema.workers.dev/
 * Description:       Turn WordPress posts into shareable graphics cards with AI, templates, PNG export, Instagram Story support, and one-click sharing.
 * Version:           1.4.8
 * Author:            seonema
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       graphso
 * Requires at least: 6.0
 * Requires PHP:      7.4
 *
 * @package Graphso
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin Constants.
define( 'GRAPHSO_VERSION', '1.4.8' );
define( 'GRAPHSO_PLUGIN_FILE', __FILE__ );
define( 'GRAPHSO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GRAPHSO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'GRAPHSO_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Main Graphso Class.
 */
final class Graphso {

	/**
	 * Single instance of the class.
	 *
	 * @var Graphso|null
	 */
	private static $instance = null;

	/**
	 * Main Graphso Instance.
	 *
	 * @return Graphso
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->includes();
		$this->init_hooks();
	}

	/**
	 * Include required core files.
	 */
	private function includes() {
		require_once GRAPHSO_PLUGIN_DIR . 'includes/class-graphso-i18n.php';
		require_once GRAPHSO_PLUGIN_DIR . 'includes/class-graphso-templates.php';
		require_once GRAPHSO_PLUGIN_DIR . 'includes/class-graphso-settings.php';
		require_once GRAPHSO_PLUGIN_DIR . 'includes/class-graphso-dashboard.php';
		require_once GRAPHSO_PLUGIN_DIR . 'includes/class-graphso-ai-engine.php';
		require_once GRAPHSO_PLUGIN_DIR . 'includes/class-graphso-renderer.php';
		require_once GRAPHSO_PLUGIN_DIR . 'includes/class-graphso-meta-box.php';
		require_once GRAPHSO_PLUGIN_DIR . 'includes/class-graphso-frontend.php';
	}

	/**
	 * Initialize hooks.
	 */
	private function init_hooks() {
		// Register custom image crop dimensions for card template slots.
		add_action( 'after_setup_theme', array( $this, 'register_image_sizes' ) );

		// Initialize modular subsystems.
		Graphso_Settings::init();
		Graphso_Dashboard::init();
		Graphso_Meta_Box::init();
		Graphso_Frontend::init();

		// Activation & Deactivation.
		register_activation_hook( __FILE__, array( $this, 'activate' ) );
		register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );

		// Add Settings link on plugins page.
		add_filter( 'plugin_action_links_' . GRAPHSO_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Register dedicated WordPress image crop sizes matching the card ratios.
	 */
	public function register_image_sizes() {
		if ( function_exists( 'add_image_size' ) ) {
			// Exact 1:1 Square card ratio and inner image slot
			add_image_size( 'graphso_card_square', 1080, 1080, array( 'center', 'center' ) );
			add_image_size( 'graphso_slot_square', 952, 420, array( 'center', 'center' ) );
		}
	}

	/**
	 * Plugin activation callback.
	 */
	public function activate() {
		// Set default settings if not exists.
		if ( ! get_option( 'graphso_settings' ) ) {
			update_option( 'graphso_settings', Graphso_Settings::get_defaults() );
		}

		// Flush rewrite rules on activation to ensure permalinks and all post URLs work without 404.
		flush_rewrite_rules( false );
	}

	/**
	 * Plugin deactivation callback.
	 */
	public function deactivate() {
		// Flush rewrite rules on deactivation to maintain clean permalinks.
		flush_rewrite_rules( false );
	}

	/**
	 * Action links on Plugins list table.
	 *
	 * @param array $links Array of links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$settings_url = admin_url( 'admin.php?page=graphso-settings' );
		$custom_links = array(
			'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'graphso' ) . '</a>',
		);
		return array_merge( $custom_links, (array) $links );
	}
}

/**
 * Initialize Graphso plugin.
 */
function graphso() {
	return Graphso::instance();
}

// Start the plugin.
graphso();
