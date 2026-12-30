<?php
/**
 * Settings and Administration for Graphso.
 *
 * @package Graphso
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Graphso_Settings
 */
class Graphso_Settings {

	/**
	 * Option name in wp_options.
	 */
	const OPTION_KEY = 'graphso_settings';

	/**
	 * Initialize settings hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'wp_ajax_graphso_test_ai_connection', array( __CLASS__, 'ajax_test_connection' ) );
	}

	/**
	 * Allowed AI connection modes.
	 *
	 * @return array
	 */
	public static function get_allowed_connection_modes() {
		return array( 'wp_ai_client', 'direct' );
	}

	/**
	 * Determine default AI connection mode for fresh installs.
	 * Uses WordPress Core AI Client automatically when ready, otherwise falls back to Direct API.
	 *
	 * @return string
	 */
	public static function get_default_connection_mode() {
		if ( class_exists( 'Graphso_AI_Engine' ) ) {
			$wp_ai = Graphso_AI_Engine::get_wp_ai_client_status();
			if ( ! empty( $wp_ai['text_ready'] ) ) {
				return 'wp_ai_client';
			}
		}
		return 'direct';
	}

	/**
	 * Allowed AI providers (Direct API fallback mode).
	 *
	 * @return array
	 */
	public static function get_allowed_providers() {
		return array( 'gemini', 'openai', 'openrouter' );
	}

	/**
	 * Allowed summary tones.
	 *
	 * @return array
	 */
	public static function get_allowed_tones() {
		return array( 'journalistic', 'punchy', 'analytical' );
	}

	/**
	 * Allowed card font families.
	 *
	 * @return array
	 */
	public static function get_allowed_fonts() {
		return array( 'vazirmatn', 'shabnam', 'system' );
	}

	/**
	 * Allowed social network keys.
	 *
	 * @return array
	 */
	public static function get_allowed_social_networks() {
		$networks = array( 'x', 'facebook', 'linkedin', 'whatsapp', 'telegram', 'pinterest', 'reddit' );
		
		return $networks;
	}

	/**
	 * Validate and sanitize an OpenRouter model identifier.
	 * Accepts standard provider/model(:variant) slugs and falls back to 'openrouter/free' if invalid.
	 *
	 * @param string $model
	 * @return string
	 */
	public static function sanitize_openrouter_model( $model ) {
		$model = trim( sanitize_text_field( (string) $model ) );
		if ( empty( $model ) || false !== strpos( $model, 'gemini-2.0-flash-exp' ) ) {
			return 'openrouter/free';
		}
		// Must match valid model slug pattern: vendor/model-name or openrouter/free (max 120 chars)
		if ( strlen( $model ) > 120 || ! preg_match( '/^[a-zA-Z0-9._-]+\/[a-zA-Z0-9._:-]+$/', $model ) ) {
			return 'openrouter/free';
		}
		return $model;
	}

	/**
	 * Validate and sanitize a general AI model identifier (Gemini / OpenAI).
	 *
	 * @param string $model
	 * @param string $default
	 * @return string
	 */
	public static function sanitize_ai_model( $model, $default = 'gemini-2.5-flash' ) {
		$model = trim( sanitize_text_field( (string) $model ) );
		if ( empty( $model ) || strlen( $model ) > 100 || ! preg_match( '/^[a-zA-Z0-9._:-]+$/', $model ) ) {
			return $default;
		}
		return $model;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			// AI Configuration.
			'ai_connection_mode'   => self::get_default_connection_mode(),
			'ai_provider'          => 'gemini',
			'gemini_api_key'       => '',
			'gemini_model'         => 'gemini-2.5-flash',
			'openai_api_key'       => '',
			'openai_model'         => 'gpt-4o-mini',
			'openrouter_api_key'   => '',
			'openrouter_model'     => 'openrouter/free',
			'ai_model'             => 'gemini-2.5-flash',
			'summary_tone'         => 'journalistic',
			'summary_word_limit'   => 30,
			'bullet_count'         => 3,
			'auto_language'        => 1,
			'custom_language'      => 'fa',

			// Design & Presets.
			'default_template'     => 'editorial',
			'primary_color'        => '#2563eb',
			'brand_name'           => function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : 'Graphso News',
			'font_family'          => 'vazirmatn',
			'show_plugin_credit'   => 0,

			// Display & Socials.
			'show_editor_metabox'  => 0,
			'enabled_post_types'   => array( 'post' ),
			'show_download_btn'    => 1,
			'social_networks'      => array( 'x', 'facebook', 'linkedin', 'whatsapp', 'telegram', 'pinterest' ),
		);
	}

	/**
	 * Get all options merged with defaults and strictly validated against allowed values.
	 *
	 * @return array
	 */
	public static function get_options() {
		$defaults = self::get_defaults();
		$options  = get_option( self::OPTION_KEY, array() );
		$raw_opts = is_array( $options ) ? $options : array();
		$merged   = wp_parse_args( $raw_opts, $defaults );

		// Backward compatibility: existing sites with a saved direct API key stay on 'direct'.
		if ( ! array_key_exists( 'ai_connection_mode', $raw_opts ) ) {
			$has_legacy_key = ! empty( $raw_opts['gemini_api_key'] ) || ! empty( $raw_opts['openai_api_key'] ) || ! empty( $raw_opts['openrouter_api_key'] );
			if ( $has_legacy_key ) {
				$merged['ai_connection_mode'] = 'direct';
			}
		}

		// Validate ai_connection_mode against strict allowlist
		if ( ! in_array( $merged['ai_connection_mode'], self::get_allowed_connection_modes(), true ) ) {
			$merged['ai_connection_mode'] = self::get_default_connection_mode();
		}

		// Validate ai_provider against strict allowlist
		if ( ! in_array( $merged['ai_provider'], self::get_allowed_providers(), true ) ) {
			$merged['ai_provider'] = 'gemini';
		}

		// Validate models
		$merged['gemini_model']     = self::sanitize_ai_model( $merged['gemini_model'], 'gemini-2.5-flash' );
		$merged['openai_model']     = self::sanitize_ai_model( $merged['openai_model'], 'gpt-4o-mini' );
		$merged['openrouter_model'] = self::sanitize_openrouter_model( $merged['openrouter_model'] );
		$merged['ai_model']         = self::sanitize_ai_model( $merged['ai_model'], 'gemini-2.5-flash' );

		// Validate summary_tone
		if ( ! in_array( $merged['summary_tone'], self::get_allowed_tones(), true ) ) {
			$merged['summary_tone'] = 'journalistic';
		}

		// Validate numeric bounds
		$word_limit                   = absint( $merged['summary_word_limit'] );
		$merged['summary_word_limit'] = ( $word_limit >= 15 && $word_limit <= 60 ) ? $word_limit : 30;
		$bullet_count                 = absint( $merged['bullet_count'] );
		$merged['bullet_count']       = ( $bullet_count >= 1 && $bullet_count <= 10 ) ? $bullet_count : 3;

		// Validate default_template against valid templates
		$valid_tpl_ids = class_exists( 'Graphso_Templates' ) ? Graphso_Templates::get_valid_ids() : array( 'editorial', 'clean_minimal' );
		if ( ! in_array( $merged['default_template'], $valid_tpl_ids, true ) ) {
			$merged['default_template'] = 'editorial';
		}

		// Validate primary_color hex
		$clean_color             = sanitize_hex_color( $merged['primary_color'] );
		$merged['primary_color'] = ! empty( $clean_color ) ? $clean_color : '#2563eb';

		// Validate font_family
		if ( ! in_array( $merged['font_family'], self::get_allowed_fonts(), true ) ) {
			$merged['font_family'] = 'vazirmatn';
		}

		// Validate booleans (0 or 1)
		$merged['auto_language']       = ! empty( $merged['auto_language'] ) ? 1 : 0;
		$merged['show_plugin_credit']  = ! empty( $merged['show_plugin_credit'] ) ? 1 : 0;
		$merged['show_editor_metabox'] = ! empty( $merged['show_editor_metabox'] ) ? 1 : 0;
		$merged['show_download_btn']   = ! empty( $merged['show_download_btn'] ) ? 1 : 0;

		// Validate social_networks against allowlist
		$allowed_socials = self::get_allowed_social_networks();
		if ( is_array( $merged['social_networks'] ) ) {
			$merged['social_networks'] = array_values( array_intersect( array_map( 'sanitize_key', $merged['social_networks'] ), $allowed_socials ) );
		} else {
			$merged['social_networks'] = $defaults['social_networks'];
		}

		// Validate enabled_post_types
		if ( is_array( $merged['enabled_post_types'] ) && ! empty( $merged['enabled_post_types'] ) ) {
			$merged['enabled_post_types'] = array_values( array_filter( array_map( 'sanitize_key', $merged['enabled_post_types'] ) ) );
		} else {
			$merged['enabled_post_types'] = array( 'post' );
		}

		return $merged;
	}

	/**
	 * Add admin menu item and submenus (Dashboard + Settings).
	 */
	public static function add_admin_menu() {
		$is_rtl = Graphso_i18n::is_rtl();

		add_menu_page(
			__('Graphso Dashboard', 'graphso'),
			__('Graphso AI', 'graphso'),
			'edit_posts',
			'graphso-dashboard',
			array( 'Graphso_Dashboard', 'render_dashboard_page' ),
			'dashicons-format-gallery',
			30
		);

		add_submenu_page(
			'graphso-dashboard',
			__('Dashboard & Cards', 'graphso'),
			__('Dashboard', 'graphso'),
			'edit_posts',
			'graphso-dashboard',
			array( 'Graphso_Dashboard', 'render_dashboard_page' )
		);

		add_submenu_page(
			'graphso-dashboard',
			__('Graphso Settings', 'graphso'),
			__('Settings & Templates', 'graphso'),
			'manage_options',
			'graphso-settings',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Register settings with WordPress Settings API.
	 */
	public static function register_settings() {
		register_setting(
			'graphso_settings_group',
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => self::get_defaults(),
			)
		);
	}

	/**
	 * Sanitize submitted settings.
	 *
	 * @param array $input
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		$defaults  = self::get_defaults();
		$existing  = self::get_options();
		$output    = wp_parse_args( $existing, $defaults );
		$input     = is_array( $input ) ? $input : array();
		$saved_tab = isset( $input['_active_tab'] ) ? sanitize_key( $input['_active_tab'] ) : '';

		// 0. AI Connection Mode (strictly 'wp_ai_client' or 'direct')
		if ( isset( $input['ai_connection_mode'] ) ) {
			$mode                         = sanitize_key( $input['ai_connection_mode'] );
			$output['ai_connection_mode'] = in_array( $mode, self::get_allowed_connection_modes(), true ) ? $mode : self::get_default_connection_mode();
		} elseif ( ! in_array( $output['ai_connection_mode'], self::get_allowed_connection_modes(), true ) ) {
			$output['ai_connection_mode'] = self::get_default_connection_mode();
		}

		// 1. AI Provider (strictly 'gemini', 'openai', or 'openrouter'; safe default: 'gemini')
		if ( isset( $input['ai_provider'] ) ) {
			$provider              = sanitize_key( $input['ai_provider'] );
			$output['ai_provider'] = in_array( $provider, self::get_allowed_providers(), true ) ? $provider : 'gemini';
		} elseif ( ! in_array( $output['ai_provider'], self::get_allowed_providers(), true ) ) {
			$output['ai_provider'] = 'gemini';
		}

		// 2. API Keys & Models
		if ( isset( $input['gemini_api_key'] ) ) {
			$output['gemini_api_key'] = trim( sanitize_text_field( $input['gemini_api_key'] ) );
		}
		if ( isset( $input['gemini_model'] ) ) {
			$output['gemini_model'] = self::sanitize_ai_model( $input['gemini_model'], 'gemini-2.5-flash' );
		} else {
			$output['gemini_model'] = self::sanitize_ai_model( $output['gemini_model'], 'gemini-2.5-flash' );
		}
		if ( isset( $input['openai_api_key'] ) ) {
			$output['openai_api_key'] = trim( sanitize_text_field( $input['openai_api_key'] ) );
		}
		if ( isset( $input['openai_model'] ) ) {
			$output['openai_model'] = self::sanitize_ai_model( $input['openai_model'], 'gpt-4o-mini' );
		} else {
			$output['openai_model'] = self::sanitize_ai_model( $output['openai_model'], 'gpt-4o-mini' );
		}
		if ( isset( $input['openrouter_api_key'] ) ) {
			$output['openrouter_api_key'] = trim( sanitize_text_field( $input['openrouter_api_key'] ) );
		}
		if ( isset( $input['openrouter_model'] ) ) {
			$output['openrouter_model'] = self::sanitize_openrouter_model( $input['openrouter_model'] );
		} else {
			$output['openrouter_model'] = self::sanitize_openrouter_model( $output['openrouter_model'] );
		}
		if ( isset( $input['ai_model'] ) ) {
			$output['ai_model'] = self::sanitize_ai_model( $input['ai_model'], 'gemini-2.5-flash' );
		} else {
			$output['ai_model'] = ( 'openai' === $output['ai_provider'] )
				? $output['openai_model']
				: ( 'openrouter' === $output['ai_provider'] ? $output['openrouter_model'] : $output['gemini_model'] );
		}

		// 3. Summary Tone (strictly 'journalistic', 'punchy', or 'analytical')
		if ( isset( $input['summary_tone'] ) ) {
			$tone                   = sanitize_key( $input['summary_tone'] );
			$output['summary_tone'] = in_array( $tone, self::get_allowed_tones(), true ) ? $tone : 'journalistic';
		} elseif ( ! in_array( $output['summary_tone'], self::get_allowed_tones(), true ) ) {
			$output['summary_tone'] = 'journalistic';
		}

		// 4. Word Limit & Bullet Count (strictly bounded integers)
		if ( isset( $input['summary_word_limit'] ) ) {
			$limit                        = absint( $input['summary_word_limit'] );
			$output['summary_word_limit'] = ( $limit >= 15 && $limit <= 60 ) ? $limit : 30;
		}
		if ( isset( $input['bullet_count'] ) ) {
			$b_count                = absint( $input['bullet_count'] );
			$output['bullet_count'] = ( $b_count >= 1 && $b_count <= 10 ) ? $b_count : 3;
		}

		if ( 'ai_engine' === $saved_tab || empty( $saved_tab ) ) {
			$output['auto_language'] = ! empty( $input['auto_language'] ) ? 1 : 0;
		}

		$allowed_langs = array( 'fa', 'en', 'ar', 'tr', 'ru', 'fr', 'de', 'es' );
		if ( isset( $input['custom_language'] ) ) {
			$lang                      = sanitize_key( $input['custom_language'] );
			$output['custom_language'] = in_array( $lang, $allowed_langs, true ) ? $lang : 'fa';
		}

		// 5. Card Template (strictly validated against valid template IDs)
		$valid_tpl_ids = Graphso_Templates::get_valid_ids();
		if ( isset( $input['default_template'] ) ) {
			$tpl_candidate              = sanitize_key( $input['default_template'] );
			$output['default_template'] = in_array( $tpl_candidate, $valid_tpl_ids, true ) ? $tpl_candidate : 'editorial';
		} elseif ( empty( $output['default_template'] ) || ! in_array( $output['default_template'], $valid_tpl_ids, true ) ) {
			$output['default_template'] = 'editorial';
		}

		// 6. Primary Color (strictly valid hex color with safe fallback '#2563eb')
		if ( isset( $input['primary_color'] ) ) {
			$hex                     = sanitize_hex_color( $input['primary_color'] );
			$output['primary_color'] = ! empty( $hex ) ? $hex : '#2563eb';
		} elseif ( empty( sanitize_hex_color( $output['primary_color'] ) ) ) {
			$output['primary_color'] = '#2563eb';
		}

		// 7. Brand Name
		if ( isset( $input['brand_name'] ) ) {
			$output['brand_name'] = Graphso_i18n::utf8_substr( sanitize_text_field( $input['brand_name'] ), 0, 100 );
		}

		// 8. Font Family (strictly 'vazirmatn', 'shabnam', or 'system')
		if ( isset( $input['font_family'] ) ) {
			$font                  = sanitize_key( $input['font_family'] );
			$output['font_family'] = in_array( $font, self::get_allowed_fonts(), true ) ? $font : 'vazirmatn';
		} elseif ( ! in_array( $output['font_family'], self::get_allowed_fonts(), true ) ) {
			$output['font_family'] = 'vazirmatn';
		}

		if ( 'templates' === $saved_tab || empty( $saved_tab ) ) {
			$output['show_plugin_credit'] = ! empty( $input['show_plugin_credit'] ) ? 1 : 0;
		}

		// 9. Display & Social Networks (strictly validated against allowed social network keys)
		if ( 'socials' === $saved_tab || empty( $saved_tab ) ) {
			$output['show_editor_metabox'] = ! empty( $input['show_editor_metabox'] ) ? 1 : 0;
			$output['show_download_btn']   = ! empty( $input['show_download_btn'] ) ? 1 : 0;

			if ( isset( $input['social_networks'] ) && is_array( $input['social_networks'] ) ) {
				$allowed_socials           = self::get_allowed_social_networks();
				$sanitized_socials         = array_map( 'sanitize_key', $input['social_networks'] );
				$output['social_networks'] = array_values( array_intersect( $sanitized_socials, $allowed_socials ) );
			} else {
				$output['social_networks'] = array();
			}
		}

		if ( isset( $input['enabled_post_types'] ) && is_array( $input['enabled_post_types'] ) ) {
			$public_pts                   = get_post_types( array( 'public' => true ), 'names' );
			$sanitized_pts                = array_map( 'sanitize_key', $input['enabled_post_types'] );
			$valid_pts                    = ! empty( $public_pts ) ? array_values( array_intersect( $sanitized_pts, array_keys( $public_pts ) ) ) : $sanitized_pts;
			$output['enabled_post_types'] = ! empty( $valid_pts ) ? $valid_pts : array( 'post' );
		}

		unset( $output['_active_tab'] );
		return $output;
	}

	/**
	 * Get live connection status of currently active AI provider.
	 *
	 * @return array
	 */
	public static function get_connection_status() {
		$options  = self::get_options();
		$mode     = $options['ai_connection_mode'];
		$provider = $options['ai_provider'];
		$wp_ai    = class_exists( 'Graphso_AI_Engine' )
			? Graphso_AI_Engine::get_wp_ai_client_status()
			: array(
				'available'   => false,
				'supported'   => false,
				'text_ready'  => false,
				'status_code' => 'unavailable',
			);

		if ( 'wp_ai_client' === $mode ) {
			return array(
				'connected'      => ! empty( $wp_ai['text_ready'] ),
				'mode'           => 'wp_ai_client',
				'provider'       => 'wp_ai_client',
				'provider_label' => __( 'WordPress AI Client', 'graphso' ),
				'model'          => __( 'Site Default Connector', 'graphso' ),
				'wp_ai'          => $wp_ai,
			);
		}

		$has_key = false;
		if ( 'openrouter' === $provider && ! empty( $options['openrouter_api_key'] ) ) {
			$has_key = true;
		} elseif ( 'gemini' === $provider && ! empty( $options['gemini_api_key'] ) ) {
			$has_key = true;
		} elseif ( 'openai' === $provider && ! empty( $options['openai_api_key'] ) ) {
			$has_key = true;
		}

		return array(
			'connected'      => $has_key,
			'mode'           => 'direct',
			'provider'       => $provider,
			'provider_label' => ucfirst( $provider ),
			'model'          => 'openrouter' === $provider ? $options['openrouter_model'] : ( 'gemini' === $provider ? $options['gemini_model'] : $options['openai_model'] ),
			'wp_ai'          => $wp_ai,
		);
	}

	/**
	 * Enqueue admin scripts & styles.
	 *
	 * @param string $hook
	 */
	public static function enqueue_admin_assets( $hook ) {
		// Enqueue on dashboard, settings page, and post edit screens.
		if ( false === strpos( $hook, 'graphso-settings' ) && false === strpos( $hook, 'graphso-dashboard' ) && 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}

		// Enqueue card template & layout stylesheet in admin so post editor live preview renders all 6 templates properly.
		wp_enqueue_style(
			'graphso-frontend',
			GRAPHSO_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			GRAPHSO_VERSION
		);

		wp_enqueue_style(
			'graphso-admin',
			GRAPHSO_PLUGIN_URL . 'assets/css/admin.css',
			array( 'graphso-frontend' ),
			GRAPHSO_VERSION
		);

		if ( is_rtl() ) {
			wp_enqueue_style(
				'graphso-frontend-rtl',
				GRAPHSO_PLUGIN_URL . 'assets/css/frontend-rtl.css',
				array( 'graphso-frontend' ),
				GRAPHSO_VERSION
			);
			wp_enqueue_style(
				'graphso-admin-rtl',
				GRAPHSO_PLUGIN_URL . 'assets/css/admin-rtl.css',
				array( 'graphso-admin' ),
				GRAPHSO_VERSION
			);
		}

		wp_enqueue_script(
			'graphso-admin-js',
			GRAPHSO_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			GRAPHSO_VERSION,
			true
		);

		$conn_status = self::get_connection_status();

		wp_localize_script(
			'graphso-admin-js',
			'graphsoAdmin',
			array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'nonce'            => wp_create_nonce( 'graphso_admin_nonce' ),
				'isRtl'            => is_rtl(),
				'isAiConnected'    => ! empty( $conn_status['connected'] ),
				'connectionMode'   => $conn_status['mode'],
				'wpAiStatus'       => isset( $conn_status['wp_ai']['status_code'] ) ? $conn_status['wp_ai']['status_code'] : 'unavailable',
				'canManageOptions' => current_user_can( 'manage_options' ),
				'aiSettingsUrl'    => admin_url( 'admin.php?page=graphso-settings&tab=ai_engine#graphso_ai_connect_section' ),
				'i18n'             => array(
					'generating'       => __( 'AI is reading post & extracting highlights...', 'graphso' ),
					'generateSuccess'  => __( 'Card successfully generated!', 'graphso' ),
					'generateFailed'   => __( 'Failed to generate card. Check AI connection settings.', 'graphso' ),
					'copySuccess'      => __( 'Copied to clipboard!', 'graphso' ),
					'confirmRegen'     => __( 'Regenerate card? Any manual edits will be overwritten.', 'graphso' ),
					'enterKey'         => __( 'Please enter an API key first.', 'graphso' ),
					'testingConn'      => __( 'Testing connection...', 'graphso' ),
					/* translators: %s: provider name */
					'connectedTo'      => __( 'Connected to %s', 'graphso' ),
					'connectionError'  => __( 'Connection error.', 'graphso' ),
					'disconnected'     => __( 'Disconnected', 'graphso' ),
					'serverError'      => __( 'Server error while sending request.', 'graphso' ),
					'activeOnFrontend' => __( '✔ Live below post', 'graphso' ),
					'disabled'         => __( 'Disabled', 'graphso' ),
					'approvedLive'     => __( '✔ Approved & Live', 'graphso' ),
					'hidden'           => __( 'Hidden', 'graphso' ),
					'processing'       => __( 'Processing...', 'graphso' ),
					'saving'           => __( 'Saving...', 'graphso' ),
					'liveOnSite'       => __( '✔ Live on Site', 'graphso' ),
					'regenerating'     => __( 'Regenerating...', 'graphso' ),
					'confirmDelete'    => __( 'Are you sure you want to delete this card? (The article will not be deleted)', 'graphso' ),
					'aiKeyMissingAdmin'=> __( 'AI connection is not configured yet. Please configure WordPress AI Client or a direct API key in Graphso Settings > AI Engine.', 'graphso' ),
				),
			)
		);
	}

	/**
	 * Render settings page with tabs.
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'graphso' ) );
		}

		$options    = self::get_options();
		$is_rtl     = Graphso_i18n::is_rtl();
		$active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'ai_engine'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap graphso-wrap <?php echo esc_attr( $is_rtl ? 'is-rtl' : 'is-ltr' ); ?>">
			<div class="graphso-header">
				<div class="graphso-logo-area">
					<span class="graphso-icon dashicons dashicons-format-gallery"></span>
					<div>
						<h1 class="graphso-title">
							<?php esc_html_e( 'Graphso', 'graphso' ); ?>
							<span class="graphso-version">v<?php echo esc_html( GRAPHSO_VERSION ); ?></span>
							
						</h1>
						<p class="graphso-tagline"><?php esc_html_e( 'AI News Summary & Social Share Cards for WordPress', 'graphso' ); ?></p>
					</div>
				</div>
				<div class="graphso-header-actions">
					<?php $status = self::get_connection_status(); ?>
					<div class="graphso-status-pill <?php echo esc_attr( $status['connected'] ? 'is-connected' : 'is-disconnected' ); ?>" id="graphso_header_status_pill">
						<span class="graphso-status-dot"></span>
						<span class="graphso-status-label">
							<?php
							if ( $status['connected'] ) {
								$status_provider_label = ! empty( $status['provider_label'] ) ? $status['provider_label'] : ucfirst( $status['provider'] );
								/* translators: %s: provider name */
								printf( esc_html__( 'AI Connected (%s)', 'graphso' ), esc_html( $status_provider_label ) );
							} else {
								esc_html_e( 'AI Disconnected', 'graphso' );
							}
							?>
						</span>
					</div>
					<a href="https://graphsopro.seonema.workers.dev/" target="_blank" rel="noopener noreferrer" class="button">
						<?php esc_html_e( 'Documentation', 'graphso' ); ?>
					</a>
				</div>
			</div>

			<h2 class="nav-tab-wrapper">
				<a href="?page=graphso-settings&tab=ai_engine" class="nav-tab <?php echo esc_attr( 'ai_engine' === $active_tab ? 'nav-tab-active' : '' ); ?>">
					<span class="dashicons dashicons-rest-api"></span>
					<?php esc_html_e( 'AI Engine', 'graphso' ); ?>
				</a>
				<a href="?page=graphso-settings&tab=templates" class="nav-tab <?php echo esc_attr( 'templates' === $active_tab ? 'nav-tab-active' : '' ); ?>">
					<span class="dashicons dashicons-art"></span>
					<?php esc_html_e( 'Design & Templates', 'graphso' ); ?>
				</a>
				<a href="?page=graphso-settings&tab=socials" class="nav-tab <?php echo esc_attr( 'socials' === $active_tab ? 'nav-tab-active' : '' ); ?>">
					<span class="dashicons dashicons-share"></span>
					<?php esc_html_e( 'Display & Socials', 'graphso' ); ?>
				</a>
			</h2>

			<form method="post" action="options.php" class="graphso-form">
				<input type="hidden" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[_active_tab]" value="<?php echo esc_attr( $active_tab ); ?>" />
				<?php
				settings_fields( 'graphso_settings_group' );

				if ( 'ai_engine' === $active_tab ) {
					self::render_ai_tab( $options );
				} elseif ( 'templates' === $active_tab ) {
					self::render_templates_tab( $options );
				} elseif ( 'socials' === $active_tab ) {
					self::render_socials_tab( $options );
				} else {
					self::render_ai_tab( $options );
				}

				submit_button( __( 'Save All Changes', 'graphso' ) );
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render Tab 1: AI Engine.
	 *
	 * @param array $options
	 */
	private static function render_ai_tab( $options ) {
		$conn_status      = self::get_connection_status();
		$current_or_model = ! empty( $options['openrouter_model'] ) ? $options['openrouter_model'] : 'openrouter/free';
		$popular_or_models = array(
			'openrouter/free'                    => __( 'openrouter/free (Auto-routes to active free models - Recommended)', 'graphso' ),
			'google/gemma-4-26b-a4b-it:free'     => __( 'google/gemma-4-26b-a4b-it:free (Google Gemma 4 - Free & High Quality)', 'graphso' ),
			'nvidia/nemotron-3.5-lightning:free' => __( 'nvidia/nemotron-3.5-lightning:free (NVIDIA Lightning - Ultra Fast)', 'graphso' ),
			'qwen/qwen3.8-27b:free'              => __( 'qwen/qwen3.8-27b:free (Qwen 3.8 - Multilingual Farsi/English)', 'graphso' ),
		);
		$is_custom_or = ! array_key_exists( $current_or_model, $popular_or_models );

		$current_gemini_model = ! empty( $options['gemini_model'] ) ? $options['gemini_model'] : 'gemini-2.5-flash';
		$gemini_models        = array(
			'gemini-2.5-flash' => __( 'Gemini 2.5 Flash (Fast & Recommended)', 'graphso' ),
			'gemini-2.5-pro'   => __( 'Gemini 2.5 Pro (High Accuracy)', 'graphso' ),
			'gemini-2.0-flash' => __( 'Gemini 2.0 Flash (Lightweight)', 'graphso' ),
		);
		if ( ! array_key_exists( $current_gemini_model, $gemini_models ) ) {
			$gemini_models[ $current_gemini_model ] = $current_gemini_model;
		}

		$current_openai_model = ! empty( $options['openai_model'] ) ? $options['openai_model'] : 'gpt-4o-mini';
		$openai_models        = array(
			'gpt-4o-mini' => __( 'GPT-4o Mini (Fast & Cost-Effective)', 'graphso' ),
			'gpt-4o'      => __( 'GPT-4o (Flagship Quality)', 'graphso' ),
			'gpt-4.1-mini'=> __( 'GPT-4.1 Mini', 'graphso' ),
		);
		if ( ! array_key_exists( $current_openai_model, $openai_models ) ) {
			$openai_models[ $current_openai_model ] = $current_openai_model;
		}
		$connection_mode = ! empty( $options['ai_connection_mode'] ) ? $options['ai_connection_mode'] : self::get_default_connection_mode();
		$wp_ai           = isset( $conn_status['wp_ai'] ) && is_array( $conn_status['wp_ai'] )
			? $conn_status['wp_ai']
			: array(
				'available'   => false,
				'supported'   => false,
				'text_ready'  => false,
				'status_code' => 'unavailable',
			);
		$wp_ai_code      = isset( $wp_ai['status_code'] ) ? $wp_ai['status_code'] : 'unavailable';
		$connectors_url  = admin_url( 'options-connectors.php' );
		?>
		<?php if ( empty( $conn_status['connected'] ) ) : ?>
			<div class="graphso-ai-setup-guide" id="graphso_ai_setup_guide">
				<div class="graphso-ai-setup-guide-icon">
					<span class="dashicons dashicons-info-outline"></span>
				</div>
				<div class="graphso-ai-setup-guide-body">
					<h4><?php esc_html_e( 'Quick AI Connection Guide', 'graphso' ); ?></h4>
					<p><?php esc_html_e( 'Choose one of the two supported connection methods below to activate card generation:', 'graphso' ); ?></p>
					<ol class="graphso-setup-steps">
						<li>
							<strong><?php esc_html_e( 'Recommended (WordPress 7.0+):', 'graphso' ); ?></strong>
							<?php esc_html_e( 'Select WordPress AI Client and manage your AI provider centrally under Settings → Connectors.', 'graphso' ); ?>
						</li>
						<li>
							<strong><?php esc_html_e( 'Alternative (WordPress 6.x or custom keys):', 'graphso' ); ?></strong>
							<?php esc_html_e( 'Select Direct API Connection and paste a key from', 'graphso' ); ?>
							<a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener noreferrer">Google AI Studio</a>,
							<a href="https://openrouter.ai/keys" target="_blank" rel="noopener noreferrer">OpenRouter</a>, <?php esc_html_e( 'or', 'graphso' ); ?>
							<a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">OpenAI</a>.
						</li>
						<li><?php esc_html_e( 'Click the test button to verify and save your connection immediately.', 'graphso' ); ?></li>
					</ol>
				</div>
			</div>
		<?php endif; ?>

		<!-- Essential AI Settings -->
		<div class="graphso-card" id="graphso_ai_connect_section">
			<h3><?php esc_html_e( 'Essential AI Settings', 'graphso' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Choose how Graphso connects to AI, then customize your summary style below.', 'graphso' ); ?></p>

			<!-- Dual-Mode Connection Selector -->
			<div class="graphso-conn-mode-section">
				<div class="graphso-conn-mode-heading"><?php esc_html_e( 'Connection Method', 'graphso' ); ?></div>
				<div class="graphso-conn-mode-grid">
					<label class="graphso-conn-mode-card <?php echo esc_attr( 'wp_ai_client' === $connection_mode ? 'is-selected' : '' ); ?>" for="graphso_mode_wp_ai_client">
						<input type="radio" id="graphso_mode_wp_ai_client" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[ai_connection_mode]" value="wp_ai_client" <?php checked( $connection_mode, 'wp_ai_client' ); ?> />
						<div class="graphso-conn-mode-card-body">
							<div class="graphso-conn-mode-card-top">
								<span class="dashicons dashicons-wordpress-alt"></span>
								<strong><?php esc_html_e( 'WordPress AI Client', 'graphso' ); ?></strong>
								<span class="graphso-mode-badge is-recommended"><?php esc_html_e( 'Recommended', 'graphso' ); ?></span>
							</div>
							<p><?php esc_html_e( 'Uses WordPress 7.0+ native AI Connectors centrally with no API keys stored inside Graphso.', 'graphso' ); ?></p>
						</div>
					</label>

					<label class="graphso-conn-mode-card <?php echo esc_attr( 'direct' === $connection_mode ? 'is-selected' : '' ); ?>" for="graphso_mode_direct">
						<input type="radio" id="graphso_mode_direct" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[ai_connection_mode]" value="direct" <?php checked( $connection_mode, 'direct' ); ?> />
						<div class="graphso-conn-mode-card-body">
							<div class="graphso-conn-mode-card-top">
								<span class="dashicons dashicons-admin-network"></span>
								<strong><?php esc_html_e( 'Direct API Connection', 'graphso' ); ?></strong>
								<span class="graphso-mode-badge is-alternative"><?php esc_html_e( 'Alternative', 'graphso' ); ?></span>
							</div>
							<p><?php esc_html_e( 'Connect directly using your own Google Gemini, OpenRouter, or OpenAI API key (supports WordPress 6.0+).', 'graphso' ); ?></p>
						</div>
					</label>
				</div>
			</div>

			<!-- Panel A: WordPress 7.0+ Core AI Client -->
			<div id="graphso_panel_wp_ai_client" class="graphso-conn-panel" style="<?php echo esc_attr( 'wp_ai_client' === $connection_mode ? '' : 'display:none;' ); ?>">
				<?php if ( 'ready' === $wp_ai_code ) : ?>
					<div class="graphso-wpai-status-box is-ready">
						<span class="dashicons dashicons-yes-alt"></span>
						<div class="graphso-wpai-status-content">
							<strong><?php esc_html_e( 'WordPress AI Client is ready', 'graphso' ); ?></strong>
							<p><?php esc_html_e( 'Your site has WordPress AI Client enabled with a text-capable connector. Graphso will send prompts through your site default AI connector.', 'graphso' ); ?></p>
							<div class="graphso-wpai-actions">
								<button type="button" class="button button-primary graphso-btn-test-wp-ai" data-provider="wp_ai_client">
									<span class="dashicons dashicons-yes-alt"></span>
									<?php esc_html_e( 'Test & Activate WordPress AI', 'graphso' ); ?>
								</button>
								<a href="<?php echo esc_url( $connectors_url ); ?>" class="button button-secondary">
									<?php esc_html_e( 'Manage Connectors', 'graphso' ); ?>
								</a>
							</div>
							<div class="graphso-test-feedback-wrap" id="graphso_test_feedback_wp_ai_client"></div>
						</div>
					</div>
				<?php elseif ( 'no_connector' === $wp_ai_code ) : ?>
					<div class="graphso-wpai-status-box is-warning">
						<span class="dashicons dashicons-warning"></span>
						<div class="graphso-wpai-status-content">
							<strong><?php esc_html_e( 'No AI connector configured yet', 'graphso' ); ?></strong>
							<p><?php esc_html_e( 'Your WordPress version supports the AI Client API, but no text-generation connector is configured yet. Add an AI connector in WordPress Settings → Connectors, or switch to Direct API Connection.', 'graphso' ); ?></p>
							<div class="graphso-wpai-actions">
								<a href="<?php echo esc_url( $connectors_url ); ?>" class="button button-primary">
									<?php esc_html_e( 'Open Settings → Connectors', 'graphso' ); ?>
								</a>
								<button type="button" class="button button-secondary graphso-switch-to-direct">
									<?php esc_html_e( 'Use Direct API Instead', 'graphso' ); ?>
								</button>
							</div>
						</div>
					</div>
				<?php elseif ( 'disabled' === $wp_ai_code ) : ?>
					<div class="graphso-wpai-status-box is-warning">
						<span class="dashicons dashicons-warning"></span>
						<div class="graphso-wpai-status-content">
							<strong><?php esc_html_e( 'WordPress AI support is disabled', 'graphso' ); ?></strong>
							<p><?php esc_html_e( 'The AI Client API is present, but disabled on this site (WP_AI_SUPPORT or wp_supports_ai filter). Enable it or switch to Direct API Connection.', 'graphso' ); ?></p>
							<div class="graphso-wpai-actions">
								<button type="button" class="button button-secondary graphso-switch-to-direct">
									<?php esc_html_e( 'Use Direct API Instead', 'graphso' ); ?>
								</button>
							</div>
						</div>
					</div>
				<?php else : ?>
					<div class="graphso-wpai-status-box is-unavailable">
						<span class="dashicons dashicons-info-outline"></span>
						<div class="graphso-wpai-status-content">
							<strong><?php esc_html_e( 'Requires WordPress 7.0 or newer', 'graphso' ); ?></strong>
							<p>
								<?php
								/* translators: %s: current WordPress version */
								printf( esc_html__( 'This site is running WordPress %s, which does not include the Core AI Client API yet. Please switch to Direct API Connection until you upgrade to WordPress 7.0+.', 'graphso' ), esc_html( get_bloginfo( 'version' ) ) );
								?>
							</p>
							<div class="graphso-wpai-actions">
								<button type="button" class="button button-primary graphso-switch-to-direct">
									<?php esc_html_e( 'Switch to Direct API Connection', 'graphso' ); ?>
								</button>
							</div>
						</div>
					</div>
				<?php endif; ?>
			</div>

			<!-- Panel B: Direct API Connection (Alternative / Legacy Fallback) -->
			<div id="graphso_panel_direct_api" class="graphso-conn-panel" style="<?php echo esc_attr( 'direct' === $connection_mode ? '' : 'display:none;' ); ?>">
				<table class="form-table" role="presentation">
					<!-- 1. AI Provider -->
					<tr>
						<th scope="row"><?php esc_html_e( 'AI Provider', 'graphso' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[ai_provider]" id="graphso_ai_provider">
								<option value="gemini" <?php selected( $options['ai_provider'], 'gemini' ); ?>><?php esc_html_e( 'Google Gemini (Fast & Free Tier)', 'graphso' ); ?></option>
								<option value="openrouter" <?php selected( $options['ai_provider'], 'openrouter' ); ?>><?php esc_html_e( 'OpenRouter (Free Models & Multi-LLM Hub)', 'graphso' ); ?></option>
								<option value="openai" <?php selected( $options['ai_provider'], 'openai' ); ?>><?php esc_html_e( 'OpenAI (GPT-4o / Mini)', 'graphso' ); ?></option>
							</select>
						</td>
					</tr>

					<!-- 2. API Key (Active Provider) -->
					<tr id="row_gemini_key">
						<th scope="row"><?php esc_html_e( 'Google Gemini API Key', 'graphso' ); ?></th>
						<td>
							<div class="graphso-input-with-test">
								<input type="password" id="graphso_gemini_key_input" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[gemini_api_key]" value="<?php echo esc_attr( $options['gemini_api_key'] ); ?>" class="regular-text" placeholder="AIza..." />
								<button type="button" class="button button-primary graphso-btn-test-key" data-provider="gemini">
									<span class="dashicons dashicons-yes-alt"></span>
									<?php esc_html_e( 'Test & Validate Key', 'graphso' ); ?>
								</button>
							</div>
							<p class="description">
								<?php esc_html_e( 'Get your free Gemini API key from Google AI Studio (ai.google.dev).', 'graphso' ); ?>
							</p>
							<div class="graphso-test-feedback-wrap" id="graphso_test_feedback_gemini"></div>
						</td>
					</tr>
					<tr id="row_openrouter_key">
						<th scope="row"><?php esc_html_e( 'OpenRouter API Key', 'graphso' ); ?></th>
						<td>
							<div class="graphso-input-with-test">
								<input type="password" id="graphso_openrouter_key_input" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[openrouter_api_key]" value="<?php echo esc_attr( isset( $options['openrouter_api_key'] ) ? $options['openrouter_api_key'] : '' ); ?>" class="regular-text" placeholder="sk-or-v1-..." />
								<button type="button" class="button button-primary graphso-btn-test-key" data-provider="openrouter">
									<span class="dashicons dashicons-yes-alt"></span>
									<?php esc_html_e( 'Test & Validate Key', 'graphso' ); ?>
								</button>
							</div>
							<p class="description">
								<?php esc_html_e( 'Get your free API key from OpenRouter (openrouter.ai/keys). Clicking Test will validate and save it instantly without reloading.', 'graphso' ); ?>
							</p>
							<div class="graphso-test-feedback-wrap" id="graphso_test_feedback_openrouter"></div>
						</td>
					</tr>
					<tr id="row_openai_key">
						<th scope="row"><?php esc_html_e( 'OpenAI API Key', 'graphso' ); ?></th>
						<td>
							<div class="graphso-input-with-test">
								<input type="password" id="graphso_openai_key_input" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[openai_api_key]" value="<?php echo esc_attr( $options['openai_api_key'] ); ?>" class="regular-text" placeholder="sk-..." />
								<button type="button" class="button button-primary graphso-btn-test-key" data-provider="openai">
									<span class="dashicons dashicons-yes-alt"></span>
									<?php esc_html_e( 'Test & Validate Key', 'graphso' ); ?>
								</button>
							</div>
							<div class="graphso-test-feedback-wrap" id="graphso_test_feedback_openai"></div>
						</td>
					</tr>

					<!-- 3. Select Model (Unified for Active Provider) -->
					<tr id="row_ai_model">
						<th scope="row"><?php esc_html_e( 'Select AI Model', 'graphso' ); ?></th>
						<td>
							<div id="graphso_gemini_model_wrap">
								<select id="graphso_gemini_model_select" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[gemini_model]" style="max-width: 480px; width: 100%;">
									<?php foreach ( $gemini_models as $m_val => $m_label ) : ?>
										<option value="<?php echo esc_attr( $m_val ); ?>" <?php selected( $current_gemini_model, $m_val ); ?>><?php echo esc_html( $m_label ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>

							<div id="graphso_openrouter_model_wrap">
								<select id="graphso_openrouter_model_select" style="max-width: 480px; width: 100%;">
									<?php foreach ( $popular_or_models as $m_val => $m_label ) : ?>
										<option value="<?php echo esc_attr( $m_val ); ?>" <?php selected( $current_or_model, $m_val ); ?>><?php echo esc_html( $m_label ); ?></option>
									<?php endforeach; ?>
									<option value="custom" <?php selected( $is_custom_or, true ); ?>><?php esc_html_e( 'Custom Model (Set in Advanced Settings)...', 'graphso' ); ?></option>
								</select>
							</div>

							<div id="graphso_openai_model_wrap">
								<select id="graphso_openai_model_select" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[openai_model]" style="max-width: 480px; width: 100%;">
									<?php foreach ( $openai_models as $m_val => $m_label ) : ?>
										<option value="<?php echo esc_attr( $m_val ); ?>" <?php selected( $current_openai_model, $m_val ); ?>><?php echo esc_html( $m_label ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</td>
					</tr>
				</table>
			</div>

			<!-- Shared Summary Options (Applies to both connection methods) -->
			<div class="graphso-conn-shared-options">
				<table class="form-table" role="presentation">
					<!-- Summary Tone -->
					<tr>
						<th scope="row"><?php esc_html_e( 'Summary Tone', 'graphso' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[summary_tone]">
								<option value="journalistic" <?php selected( $options['summary_tone'], 'journalistic' ); ?>><?php esc_html_e( 'Journalistic & Factual (Recommended for News)', 'graphso' ); ?></option>
								<option value="punchy" <?php selected( $options['summary_tone'], 'punchy' ); ?>><?php esc_html_e( 'Punchy & Social Viral (Great for Instagram/Telegram)', 'graphso' ); ?></option>
								<option value="analytical" <?php selected( $options['summary_tone'], 'analytical' ); ?>><?php esc_html_e( 'Analytical & Academic', 'graphso' ); ?></option>
							</select>
						</td>
					</tr>

					<!-- Summary Length -->
					<tr>
						<th scope="row"><?php esc_html_e( 'Summary Length (Words)', 'graphso' ); ?></th>
						<td>
							<input type="number" min="15" max="60" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[summary_word_limit]" value="<?php echo esc_attr( ! empty( $options['summary_word_limit'] ) ? $options['summary_word_limit'] : 30 ); ?>" class="small-text" />
							<span class="description"><?php esc_html_e( 'Target word count for the smart summary (recommended: 25-35 words for optimal card balance).', 'graphso' ); ?></span>
						</td>
					</tr>
				</table>
			</div>
		</div>

		<!-- Advanced Model & Less-Used Settings -->
		<details class="graphso-card graphso-advanced-section" id="graphso_ai_advanced_section" <?php echo $is_custom_or ? 'open' : ''; ?>>
			<summary class="graphso-advanced-summary">
				<span class="dashicons dashicons-admin-tools"></span>
				<span><?php esc_html_e( 'Advanced Settings (Specialized Model & Language Options)', 'graphso' ); ?></span>
				<span class="dashicons dashicons-arrow-down-alt2 graphso-advanced-chevron"></span>
			</summary>
			<div class="graphso-advanced-body">
				<table class="form-table" role="presentation">
					<tr id="graphso_advanced_openrouter_model_row">
						<th scope="row"><?php esc_html_e( 'Custom OpenRouter Model Slug', 'graphso' ); ?></th>
						<td>
							<div id="graphso_custom_model_wrapper">
								<input type="text" dir="ltr" id="graphso_openrouter_model_input" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[openrouter_model]" value="<?php echo esc_attr( $current_or_model ); ?>" class="regular-text" placeholder="e.g. meta-llama/llama-3.3-70b-instruct:free" />
							</div>
							<p class="description">
								<?php esc_html_e( 'For specialized OpenRouter models, enter any valid vendor/model-id slug here (automatically synced with the OpenRouter model selector above).', 'graphso' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Language Matching', 'graphso' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[auto_language]" value="1" <?php checked( $options['auto_language'], 1 ); ?> />
								<?php esc_html_e( 'Automatically detect post language (Persian, Arabic, English, etc.)', 'graphso' ); ?>
							</label>
						</td>
					</tr>
				</table>
			</div>
		</details>
		<?php
	}

	/**
	 * Render Tab 2: Design & Templates.
	 *
	 * @param array $options
	 */
	private static function render_templates_tab( $options ) {
		$templates   = Graphso_Templates::get_all();
		$is_rtl      = Graphso_i18n::is_rtl();
		$current_tpl = ! empty( $options['default_template'] ) ? $options['default_template'] : 'editorial';
		if ( ! in_array( $current_tpl, Graphso_Templates::get_valid_ids(), true ) ) {
			$current_tpl = 'editorial';
		}
		?>
		<!-- 1. TEMPLATE SELECTION SECTION -->
		<div class="graphso-card graphso-section-card">
			<div class="graphso-card-section-header">
				<div class="graphso-section-title-wrap">
					<span class="dashicons dashicons-art graphso-section-icon"></span>
					<div>
						<h3><?php esc_html_e( '1. Select Card Theme & Visual Style', 'graphso' ); ?></h3>
						<p class="description"><?php esc_html_e( 'Choose a visual news card template. AI summarizes the content, and Graphso deterministically styles the layout.', 'graphso' ); ?></p>
					</div>
				</div>
			</div>

			<div class="graphso-template-grid">
				<?php
				foreach ( $templates as $tpl ) :
					$is_active = ( $current_tpl === $tpl['id'] );
					?>
					<label class="graphso-template-item <?php echo esc_attr( $is_active ? 'is-selected' : '' ); ?>" for="graphso_tpl_<?php echo esc_attr( $tpl['id'] ); ?>">
						<input type="radio" id="graphso_tpl_<?php echo esc_attr( $tpl['id'] ); ?>" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[default_template]" value="<?php echo esc_attr( $tpl['id'] ); ?>" <?php checked( $is_active, true ); ?> />
						<div class="graphso-template-card">
							<div class="graphso-template-preview preview-<?php echo esc_attr( $tpl['id'] ); ?>">
								<!-- 1. محل قرارگیری عنوان -->
								<div class="tpl-slot-title">
									<span class="tpl-badge"><?php echo esc_html( $tpl['badge'] ); ?></span>
									<div class="tpl-slot-title-text"><?php echo esc_html( $is_rtl ? 'محل قرارگیری عنوان' : 'News Title Area' ); ?></div>
								</div>

								<!-- 2. محل قرارگیری تصویر -->
								<div class="tpl-slot-image">
									<span class="dashicons dashicons-format-image"></span>
									<span class="tpl-slot-image-text"><?php echo esc_html( $is_rtl ? 'محل قرارگیری تصویر' : 'Image Area' ); ?></span>
								</div>

								<!-- 3. محل قرارگیری زیرعنوان -->
								<div class="tpl-slot-subtitle">
									<span class="tpl-slot-subtitle-text"><?php echo esc_html( $is_rtl ? 'محل قرارگیری زیرعنوان' : 'Subtitle Area' ); ?></span>
								</div>
							</div>
							<div class="graphso-template-info">
								<h4><?php echo esc_html( $tpl['name'] ); ?></h4>
								<p><?php echo esc_html( $tpl['description'] ); ?></p>
							</div>
						</div>
					</label>
				<?php endforeach; ?>
			</div>
		</div>

		<!-- 2. BRAND IDENTITY & CUSTOMIZATION -->
		<div class="graphso-card graphso-section-card">
			<div class="graphso-card-section-header">
				<div class="graphso-section-title-wrap">
					<span class="dashicons dashicons-admin-appearance graphso-section-icon"></span>
					<div>
						<h3><?php esc_html_e( '2. Brand Identity & Visual Settings', 'graphso' ); ?></h3>
						<p class="description"><?php esc_html_e( 'These details are embedded into the footer of your news cards to preserve your newsroom identity.', 'graphso' ); ?></p>
					</div>
				</div>
			</div>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Brand / Site Name', 'graphso' ); ?></th>
					<td>
						<input type="text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[brand_name]" value="<?php echo esc_attr( $options['brand_name'] ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. TechNews Daily or My Website', 'graphso' ); ?>" />
						<p class="description"><?php esc_html_e( 'Displayed in the card footer alongside the brand logo badge.', 'graphso' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Primary Accent Color', 'graphso' ); ?></th>
					<td>
						<div class="graphso-color-picker-wrap">
							<input type="color" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[primary_color]" value="<?php echo esc_attr( $options['primary_color'] ); ?>" id="graphso_primary_color" />
							<span class="graphso-color-hex"><?php echo esc_html( $options['primary_color'] ); ?></span>
						</div>
						<p class="description"><?php esc_html_e( 'Used for highlights, borders, and decorative badge accents.', 'graphso' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Card Typography', 'graphso' ); ?></th>
					<td>
						<select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[font_family]" class="regular-text">
							<option value="vazirmatn" <?php selected( $options['font_family'], 'vazirmatn' ); ?>>Vazirmatn (Modern Clean Sans)</option>
							<option value="shabnam" <?php selected( $options['font_family'], 'shabnam' ); ?>>Shabnam (Editorial Sans)</option>
							<option value="system" <?php selected( $options['font_family'], 'system' ); ?>>System UI Sans-Serif</option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Optional Plugin Credit', 'graphso' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[show_plugin_credit]" value="1" <?php checked( ! empty( $options['show_plugin_credit'] ), true ); ?> />
							<?php esc_html_e( 'Show subtle "Graphso" credit in card footer (Optional - disabled by default)', 'graphso' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'Graphso never forces watermarks. News cards remain 100% white-label and professional.', 'graphso' ); ?>
						</p>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Render Tab 3: Display & Socials.
	 *
	 * @param array $options
	 */
	private static function render_socials_tab( $options ) {
		$is_rtl       = Graphso_i18n::is_rtl();
		$all_networks = array(
			'x'         => __( 'X (formerly Twitter)', 'graphso' ),
			'facebook'  => __( 'Facebook', 'graphso' ),
			'linkedin'  => __( 'LinkedIn', 'graphso' ),
			'whatsapp'  => __( 'WhatsApp', 'graphso' ),
			'telegram'  => __( 'Telegram', 'graphso' ),
			'pinterest' => __( 'Pinterest', 'graphso' ),
			'reddit'    => __( 'Reddit', 'graphso' ),
		);
		?>
		<div class="graphso-card">
			<h3><?php esc_html_e( 'Display & Social Sharing Settings', 'graphso' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Configure how cards appear to visitors at the bottom of articles and which social sharing buttons are enabled.', 'graphso' ); ?></p>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<?php esc_html_e( 'Show Graphso Box in Post Editor', 'graphso' ); ?>
					</th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[show_editor_metabox]" value="1" <?php checked( ! empty( $options['show_editor_metabox'] ), true ); ?> />
							<strong>
								<?php esc_html_e( 'Show card generation & editing meta box inside the post editor (Default: Off — centralized management in Dashboard)', 'graphso' ); ?>
							</strong>
						</label>
						<p class="description">
							<?php esc_html_e( 'Disabled by default to keep the post editor clean while managing all card generation, live visual previews, editing, and regeneration directly from the Graphso Dashboard. Enable this if you also want the meta box inside the post editor.', 'graphso' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Direct Download Button', 'graphso' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[show_download_btn]" value="1" <?php checked( $options['show_download_btn'], 1 ); ?> />
							<?php esc_html_e( 'Show "Download Image Card" button for readers', 'graphso' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Enabled Social Networks', 'graphso' ); ?></th>
					<td>
						<fieldset>
							<?php foreach ( $all_networks as $key => $label ) : ?>
								<label style="display: block; margin-bottom: 6px;">
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[social_networks][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $options['social_networks'], true ) ); ?> />
									<?php echo esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
						</fieldset>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * AJAX handler for live testing & auto-saving API connection.
	 */
	public static function ajax_test_connection() {
		check_ajax_referer( 'graphso_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'graphso' ) ) );
		}

		$raw_provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'gemini';

		// Mode 1 (Recommended): WordPress 7.0+ Core AI Client test & auto-save.
		if ( 'wp_ai_client' === $raw_provider ) {
			$result = Graphso_AI_Engine::test_wp_ai_client_connection();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}

			$options                       = self::get_options();
			$options['ai_connection_mode'] = 'wp_ai_client';
			update_option( self::OPTION_KEY, self::sanitize_settings( $options ) );

			$wp_label = __( 'WordPress AI Client', 'graphso' );
			wp_send_json_success(
				array(
					/* translators: %s: provider name */
					'message'    => sprintf( __( 'Connected successfully to %s! Connection mode saved.', 'graphso' ), $wp_label ),
					'provider'   => $wp_label,
					/* translators: %s: provider name */
					'statusPill' => sprintf( __( 'AI Connected (%s)', 'graphso' ), $wp_label ),
				)
			);
		}

		// Mode 2 (Alternative): Direct API provider test & auto-save.
		$provider  = in_array( $raw_provider, self::get_allowed_providers(), true ) ? $raw_provider : 'gemini';
		$api_key   = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
		$raw_model = isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : '';
		$model     = ( 'openrouter' === $provider )
			? self::sanitize_openrouter_model( $raw_model )
			: self::sanitize_ai_model( $raw_model, 'gemini' === $provider ? 'gemini-2.5-flash' : 'gpt-4o-mini' );

		if ( empty( $api_key ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter an API key first.', 'graphso' ) ) );
		}

		$result = Graphso_AI_Engine::test_ai_connection( $provider, $api_key, $model );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// Auto-save the validated settings immediately without requiring manual save or page reload!
		$options                       = self::get_options();
		$options['ai_connection_mode'] = 'direct';
		$options['ai_provider']        = $provider;

		if ( 'openrouter' === $provider ) {
			$options['openrouter_api_key'] = $api_key;
			$options['openrouter_model']   = $model;
		} elseif ( 'gemini' === $provider ) {
			$options['gemini_api_key'] = $api_key;
			if ( ! empty( $raw_model ) ) {
				$options['gemini_model'] = $model;
			}
		} elseif ( 'openai' === $provider ) {
			$options['openai_api_key'] = $api_key;
			if ( ! empty( $raw_model ) ) {
				$options['openai_model'] = $model;
			}
		}

		update_option( self::OPTION_KEY, self::sanitize_settings( $options ) );

		wp_send_json_success(
			array(
				/* translators: %s: provider name */
				'message'    => sprintf( __( 'Connected successfully to %s! Credentials verified and saved.', 'graphso' ), ucfirst( $provider ) ),
				'provider'   => ucfirst( $provider ),
				/* translators: %s: provider name */
				'statusPill' => sprintf( __( 'AI Connected (%s)', 'graphso' ), ucfirst( $provider ) ),
			)
		);
	}
}
