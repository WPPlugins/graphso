<?php
/**
 * Post Editor Meta Box for Graphso.
 *
 * @package Graphso
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Graphso_Meta_Box
 */
class Graphso_Meta_Box {

	/**
	 * Meta keys.
	 */
	const META_ENABLE   = '_graphso_enable';
	const META_TEMPLATE = '_graphso_template';
	const META_DATA     = '_graphso_card_data';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'save_meta_box' ) );
		add_action( 'wp_ajax_graphso_generate_card', array( __CLASS__, 'ajax_generate_card' ) );
		add_action( 'wp_ajax_graphso_toggle_frontend_card', array( __CLASS__, 'ajax_toggle_frontend_card' ) );
	}

	/**
	 * Register meta box on enabled post types when user has enabled the optional editor meta box setting.
	 */
	public static function add_meta_box() {
		$options = Graphso_Settings::get_options();
		if ( empty( $options['show_editor_metabox'] ) ) {
			return;
		}

		$post_types = isset( $options['enabled_post_types'] ) ? (array) $options['enabled_post_types'] : array( 'post' );

		foreach ( $post_types as $pt ) {
			add_meta_box(
				'graphso_meta_box',
				__( 'Graphso – AI Social Card', 'graphso' ),
				array( __CLASS__, 'render_meta_box' ),
				$pt,
				'normal',
				'high'
			);
		}
	}

	/**
	 * Render meta box HTML.
	 *
	 * @param WP_Post $post
	 */
	public static function render_meta_box( $post ) {
		wp_nonce_field( 'graphso_meta_box_save', 'graphso_meta_nonce' );

		$enabled   = get_post_meta( $post->ID, self::META_ENABLE, true );
		$card_data = get_post_meta( $post->ID, self::META_DATA, true );

		$options  = Graphso_Settings::get_options();
		$template = ! empty( $options['default_template'] ) ? $options['default_template'] : 'editorial';
		if ( ! in_array( $template, Graphso_Templates::get_valid_ids(), true ) ) {
			$template = 'editorial';
		}

		if ( ! is_array( $card_data ) ) {
			$card_data = array(
				'headline' => '',
				'summary'  => '',
				'bullets'  => array(),
			);
		}

		$has_data     = ! empty( $card_data['headline'] );
		$summary_text = ! empty( $card_data['summary'] ) ? $card_data['summary'] : ( ! empty( $card_data['bullets'] ) ? implode( "\n", $card_data['bullets'] ) : '' );
		$conn_status  = Graphso_Settings::get_connection_status();
		?>
		<div class="graphso-mb-container">
			<div id="graphso_launchpad" class="graphso-initial-action" style="<?php echo esc_attr( $has_data ? 'display:none;' : '' ); ?>">
				<?php if ( empty( $conn_status['connected'] ) ) : ?>
					<div class="graphso-mb-ai-missing">
						<span><?php esc_html_e( 'AI connection is not configured yet. Connect WordPress AI Client or a direct API provider first to generate cards.', 'graphso' ); ?></span>
						<?php if ( current_user_can( 'manage_options' ) ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=graphso-settings&tab=ai_engine#graphso_ai_connect_section' ) ); ?>" class="button button-primary">
								<span class="dashicons dashicons-rest-api" style="margin-top:4px;"></span>
								<?php esc_html_e( 'Configure AI Connection', 'graphso' ); ?>
							</a>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<button type="button" class="button button-primary button-large graphso-btn-blue-standalone" id="graphso_btn_generate_ai" data-post-id="<?php echo esc_attr( $post->ID ); ?>">
						<span class="dashicons dashicons-superhero"></span>
						<?php esc_html_e( 'Generate News Card with AI', 'graphso' ); ?>
					</button>
					<span class="spinner" id="graphso_ai_spinner"></span>
				<?php endif; ?>
			</div>

			<div id="graphso_editor_panel" class="graphso-editor-panel" style="<?php echo esc_attr( ! $has_data ? 'display:none;' : '' ); ?>">
				<div class="graphso-mb-header">
					<label class="graphso-switch-label" style="display: inline-flex; align-items: center; gap: 8px; cursor: pointer;">
						<input type="checkbox" name="graphso_enable_card" id="graphso_enable_card_toggle" data-post-id="<?php echo esc_attr( $post->ID ); ?>" value="1" <?php checked( $enabled, '1' ); ?> />
						<strong><?php esc_html_e( 'Display News Card Below Post (Front-End)', 'graphso' ); ?></strong>
						<span id="graphso_frontend_status_badge" style="font-size: 11px; padding: 2px 8px; border-radius: 999px; font-weight: 700; <?php echo esc_attr( ( '1' === (string) $enabled ) ? 'background:#dcfce7;color:#166534;' : 'background:#f1f5f9;color:#64748b;' ); ?>">
							<?php echo ( '1' === (string) $enabled ) ? esc_html__( '✔ Live below post', 'graphso' ) : esc_html__( 'Hidden', 'graphso' ); ?>
						</span>
					</label>
					<div class="graphso-mb-actions">
						<button type="button" class="button button-primary graphso-btn-regenerate" id="graphso_btn_regenerate_ai" data-post-id="<?php echo esc_attr( $post->ID ); ?>">
							<span class="dashicons dashicons-update"></span>
							<?php esc_html_e( 'Regenerate with AI', 'graphso' ); ?>
						</button>
						<span class="spinner" id="graphso_ai_spinner_panel"></span>
					</div>
				</div>

				<div class="graphso-mb-body">
					<div class="graphso-preview-column">
						<div class="graphso-preview-header">
							<h4><?php esc_html_e( 'News Card Preview (1:1 Square)', 'graphso' ); ?></h4>
						</div>

						<div id="graphso_preview_box" class="graphso-preview-box" data-size-setting="1:1">
							<?php
							if ( $has_data ) {
								$resolved_img = Graphso_AI_Engine::resolve_card_image( $post->ID, '1:1', $card_data );
								$rendered_mb_card = Graphso_Renderer::render_card(
									$card_data,
									array(
										'template'     => $template,
										'aspect_ratio' => '1:1',
										'image_url'    => $resolved_img,
										'article_url'  => get_permalink( $post->ID ),
									)
								);
								// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								echo $rendered_mb_card;
							}
							?>
						</div>
					</div>

					<div class="graphso-fields-column">
						<div class="graphso-field-group">
							<label class="graphso-label" for="graphso_fld_headline">
								<strong><?php esc_html_e( 'Headline:', 'graphso' ); ?></strong>
							</label>
							<input type="text" name="graphso_data[headline]" id="graphso_fld_headline" value="<?php echo esc_attr( $card_data['headline'] ); ?>" class="widefat graphso-headline-input" placeholder="<?php esc_attr_e( 'Catchy news headline...', 'graphso' ); ?>" />
						</div>

						<div class="graphso-field-group">
							<label class="graphso-label" for="graphso_fld_summary">
								<strong><?php esc_html_e( 'Summary & Key Points:', 'graphso' ); ?></strong>
							</label>
							<textarea name="graphso_data[summary]" id="graphso_fld_summary" rows="6" class="widefat graphso-summary-textarea" placeholder="<?php esc_attr_e( 'Concise news summary bullet points displayed below the image...', 'graphso' ); ?>"><?php echo esc_textarea( $summary_text ); ?></textarea>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Save meta box data when post is saved.
	 *
	 * @param int $post_id
	 */
	public static function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['graphso_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['graphso_meta_nonce'] ) ), 'graphso_meta_box_save' ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Enable switch.
		$enable = ( isset( $_POST['graphso_enable_card'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['graphso_enable_card'] ) ) ) ? '1' : '0';
		update_post_meta( $post_id, self::META_ENABLE, $enable );

		// Card structured data (merge with existing saved data so focal_crop is preserved).
		if ( isset( $_POST['graphso_data'] ) && is_array( $_POST['graphso_data'] ) ) {
			$existing = get_post_meta( $post_id, self::META_DATA, true );
			$raw_data = wp_unslash( $_POST['graphso_data'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( is_array( $existing ) ) {
				$raw_data = array_merge( $existing, $raw_data );
			}
			$sanitized = Graphso_AI_Engine::sanitize_card_data( $raw_data );
			update_post_meta( $post_id, self::META_DATA, $sanitized );
		}
	}

	/**
	 * AJAX handler for "Generate Card with AI".
	 */
	public static function ajax_generate_card() {
		check_ajax_referer( 'graphso_admin_nonce', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;

		if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'graphso' ) ) );
		} elseif ( ! $post_id && ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'graphso' ) ) );
		}

		// Acquire Generation Lock to prevent duplicate clicks, concurrent tabs, or unwanted retries from consuming extra API quota
		$lock = Graphso_AI_Engine::acquire_generation_lock( $post_id, Graphso_AI_Engine::get_generation_lock_ttl() );
		if ( is_wp_error( $lock ) ) {
			wp_send_json_error(
				array(
					'message' => $lock->get_error_message(),
					'locked'  => true,
				)
			);
		}

		$error_payload   = null;
		$success_payload = null;

		try {
			$title             = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
			$content           = isset( $_POST['content'] ) ? wp_kses_post( wp_unslash( $_POST['content'] ) ) : '';
			$live_featured_img = isset( $_POST['featured_image_url'] ) ? esc_url_raw( wp_unslash( $_POST['featured_image_url'] ) ) : '';

			if ( empty( $title ) && $post_id ) {
				$post = get_post( $post_id );
				if ( $post ) {
					$title   = $post->post_title;
					$content = $post->post_content;
				}
			}

			if ( empty( $title ) && empty( $content ) ) {
				$error_payload = array( 'message' => __( 'Please write an article title and content before generating the card.', 'graphso' ) );
			} else {
				$result = Graphso_AI_Engine::generate_card_data( $title, $content );

				if ( is_wp_error( $result ) ) {
					$err_msg = $result->get_error_message();
					if ( false !== strpos( $err_msg, 'timed out' ) || false !== strpos( $err_msg, 'cURL error 28' ) ) {
						$err_msg = __( 'Connection to AI server timed out. OpenRouter free models can sometimes be busy. Please try generating again, or select another fast model in Graphso Settings.', 'graphso' );
					}
					$error_payload = array( 'message' => $err_msg );
				} else {
					$options  = Graphso_Settings::get_options();
					$template = ! empty( $options['default_template'] ) ? $options['default_template'] : 'editorial';
					if ( ! in_array( $template, Graphso_Templates::get_valid_ids(), true ) ) {
						$template = 'editorial';
					}
					$art_url = $post_id ? get_permalink( $post_id ) : home_url();

					$img_url = ( $post_id && has_post_thumbnail( $post_id ) )
						? Graphso_AI_Engine::resolve_card_image( $post_id, '1:1', $result )
						: ( ! empty( $live_featured_img ) ? $live_featured_img : Graphso_AI_Engine::resolve_card_image( $post_id, '1:1', $result ) );

					$preview_html = Graphso_Renderer::render_card(
						$result,
						array(
							'template'     => $template,
							'aspect_ratio' => '1:1',
							'image_url'    => $img_url,
							'article_url'  => $art_url,
						)
					);

					if ( $post_id ) {
						update_post_meta( $post_id, self::META_DATA, $result );
						update_post_meta( $post_id, self::META_ENABLE, '1' );
					}

					$success_payload = array(
						'card_data'    => $result,
						'card_size'    => '1:1',
						'preview_html' => $preview_html,
					);
				}
			}
		} finally {
			Graphso_AI_Engine::release_generation_lock( $post_id );
		}

		if ( null !== $error_payload ) {
			wp_send_json_error( $error_payload );
		}

		wp_send_json_success( $success_payload );
	}

	/**
	 * AJAX handler to immediately persist the Frontend Display checkbox and edited headline/summary
	 * even before the user clicks Gutenberg's Update button.
	 */
	public static function ajax_toggle_frontend_card() {
		check_ajax_referer( 'graphso_admin_nonce', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'graphso' ) ) );
		}

		$enabled = ( isset( $_POST['enabled'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) ) ) ? '1' : '0';
		update_post_meta( $post_id, self::META_ENABLE, $enabled );

		if ( isset( $_POST['template'] ) ) {
			$tpl_candidate = sanitize_key( wp_unslash( $_POST['template'] ) );
			if ( in_array( $tpl_candidate, Graphso_Templates::get_valid_ids(), true ) ) {
				update_post_meta( $post_id, self::META_TEMPLATE, $tpl_candidate );
			}
		}

		if ( isset( $_POST['headline'] ) || isset( $_POST['summary'] ) ) {
			$existing = get_post_meta( $post_id, self::META_DATA, true );
			if ( ! is_array( $existing ) ) {
				$existing = array();
			}
			if ( isset( $_POST['headline'] ) ) {
				$existing['headline'] = sanitize_text_field( wp_unslash( $_POST['headline'] ) );
			}
			if ( isset( $_POST['summary'] ) ) {
				$existing['summary'] = sanitize_textarea_field( wp_unslash( $_POST['summary'] ) );
			}
			update_post_meta( $post_id, self::META_DATA, Graphso_AI_Engine::sanitize_card_data( $existing ) );
		}

		$updated_card_html = class_exists( 'Graphso_Dashboard' ) ? Graphso_Dashboard::build_single_card_html_for_post( $post_id ) : '';

		wp_send_json_success(
			array(
				'enabled'   => $enabled,
				'card_html' => $updated_card_html,
			)
		);
	}
}
