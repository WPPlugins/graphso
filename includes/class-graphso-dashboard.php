<?php
/**
 * Graphso Admin Dashboard & Smart Card Manager.
 *
 * Provides a clean, fast, and visual dashboard with:
 * 1. Top Quick Overview Metrics (Total Cards, Active on Front-End, Uncarded Posts).
 * 2. Recent Generated Cards Grid (Live scaled card preview, Live Front-End Toggle, Quick Edit Modal, Regenerate, Delete, View Post).
 * 3. Smart Recommendations for New Cards (Popular/Most Discussed & Newly Published posts without cards + 1-Click AI Generation).
 *
 * @package Graphso
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Graphso_Dashboard
 */
class Graphso_Dashboard {

	/**
	 * Initialize dashboard AJAX hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_graphso_dashboard_delete_card', array( __CLASS__, 'ajax_delete_card' ) );
		add_action( 'wp_ajax_graphso_dashboard_quick_generate', array( __CLASS__, 'ajax_quick_generate' ) );
		add_action( 'wp_ajax_graphso_dashboard_regenerate', array( __CLASS__, 'ajax_regenerate_card' ) );
	}

	/**
	 * Query post view count if a popular views meta key exists, or fall back to comment count.
	 *
	 * @param int $post_id
	 * @return int
	 */
	public static function get_post_popularity_metric( $post_id ) {
		$view_keys = array( 'post_views_count', 'views', '_post_views', 'tie_views', 'wpb_post_views_count' );
		foreach ( $view_keys as $key ) {
			$val = get_post_meta( $post_id, $key, true );
			if ( '' !== $val && is_numeric( $val ) ) {
				return (int) $val;
			}
		}
		return 0;
	}

	/**
	 * Build the rendered Dashboard HTML for a single post ID (used after AJAX edit/regeneration actions).
	 *
	 * @param int $post_id
	 * @return string
	 */
	public static function build_single_card_html_for_post( $post_id ) {
		$post_id = absint( $post_id );
		$post    = get_post( $post_id );
		if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) {
			return '';
		}

		$is_rtl      = Graphso_i18n::is_rtl();
		$options     = Graphso_Settings::get_options();
		$templates   = Graphso_Templates::get_all();
		$default_tpl = ! empty( $options['default_template'] ) ? $options['default_template'] : 'editorial';
		$c_data      = get_post_meta( $post_id, Graphso_Meta_Box::META_DATA, true );

		if ( empty( $c_data ) || ! is_array( $c_data ) || empty( $c_data['headline'] ) ) {
			return '';
		}

		$is_enabled = ( '1' === (string) get_post_meta( $post_id, Graphso_Meta_Box::META_ENABLE, true ) );

		$tpl_id = get_post_meta( $post_id, Graphso_Meta_Box::META_TEMPLATE, true );
		if ( empty( $tpl_id ) || ! in_array( $tpl_id, Graphso_Templates::get_valid_ids(), true ) ) {
			$tpl_id = $default_tpl;
		}

		$item = array(
			'post_id'      => $post_id,
			'post_title'   => get_the_title( $post_id ),
			'post_date'    => get_the_date( '', $post_id ),
			'permalink'    => get_permalink( $post_id ),
			'edit_link'    => get_edit_post_link( $post_id, 'raw' ),
			'enabled'      => $is_enabled,
			'template'     => $tpl_id,
			'template_lbl' => isset( $templates[ $tpl_id ]['name'] ) ? $templates[ $tpl_id ]['name'] : $tpl_id,
			'headline'     => ! empty( $c_data['headline'] ) ? $c_data['headline'] : get_the_title( $post_id ),
			'summary'      => ! empty( $c_data['summary'] ) ? $c_data['summary'] : '',
			'image_url'    => Graphso_AI_Engine::resolve_card_image( $post_id, '1:1', $c_data ),
			'card_data'    => $c_data,
		);

		return self::render_dashboard_card_item( $item, $is_rtl );
	}

	/**
	 * Render the main Graphso Dashboard page.
	 */
	public static function render_dashboard_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'graphso' ) );
		}

		$is_rtl      = Graphso_i18n::is_rtl();
		$options     = Graphso_Settings::get_options();
		$conn_status = Graphso_Settings::get_connection_status();
		$post_types  = ! empty( $options['enabled_post_types'] ) ? (array) $options['enabled_post_types'] : array( 'post' );
		$templates   = Graphso_Templates::get_all();
		$default_tpl = ! empty( $options['default_template'] ) ? $options['default_template'] : 'editorial';

		// 1. Fetch generated cards
		$cards_query = new WP_Query(
			array(
				'post_type'      => $post_types,
				'post_status'    => array( 'publish', 'draft', 'future', 'pending' ),
				'posts_per_page' => 24,
				'meta_query'     => array(
					array(
						'key'     => Graphso_Meta_Box::META_DATA,
						'compare' => 'EXISTS',
					),
				),
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);

		$generated_cards       = array();
		$active_frontend_count = 0;
		$carded_post_ids       = array();

		if ( $cards_query->have_posts() ) {
			foreach ( $cards_query->posts as $p ) {
				if ( ! current_user_can( 'edit_post', $p->ID ) ) {
					continue;
				}
				$c_data = get_post_meta( $p->ID, Graphso_Meta_Box::META_DATA, true );
				if ( ! is_array( $c_data ) || empty( $c_data['headline'] ) ) {
					continue;
				}

				$is_enabled = ( '1' === (string) get_post_meta( $p->ID, Graphso_Meta_Box::META_ENABLE, true ) );
				if ( $is_enabled ) {
					$active_frontend_count++;
				}

				$carded_post_ids[] = $p->ID;
				$tpl_id            = get_post_meta( $p->ID, Graphso_Meta_Box::META_TEMPLATE, true );
				if ( empty( $tpl_id ) || ! in_array( $tpl_id, Graphso_Templates::get_valid_ids(), true ) ) {
					$tpl_id = $default_tpl;
				}

				$generated_cards[] = array(
					'post_id'      => $p->ID,
					'post_title'   => get_the_title( $p->ID ),
					'post_date'    => get_the_date( '', $p->ID ),
					'permalink'    => get_permalink( $p->ID ),
					'edit_link'    => get_edit_post_link( $p->ID, 'raw' ),
					'enabled'      => $is_enabled,
					'template'     => $tpl_id,
					'template_lbl' => isset( $templates[ $tpl_id ]['name'] ) ? $templates[ $tpl_id ]['name'] : $tpl_id,
					'headline'     => ! empty( $c_data['headline'] ) ? $c_data['headline'] : get_the_title( $p->ID ),
					'summary'      => ! empty( $c_data['summary'] ) ? $c_data['summary'] : '',
					'image_url'    => Graphso_AI_Engine::resolve_card_image( $p->ID, '1:1', $c_data ),
					'card_data'    => $c_data,
				);
			}
		}

		// 2. Fetch Smart Suggestions (Published posts that do NOT have a card yet)
		$suggest_args = array(
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => 12,
			'post__not_in'   => ! empty( $carded_post_ids ) ? $carded_post_ids : array( 0 ),
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		$suggest_query = new WP_Query( $suggest_args );
		$suggestions   = array();

		if ( $suggest_query->have_posts() ) {
			foreach ( $suggest_query->posts as $sp ) {
				if ( ! current_user_can( 'edit_post', $sp->ID ) ) {
					continue;
				}
				$views    = self::get_post_popularity_metric( $sp->ID );
				$comments = (int) get_comments_number( $sp->ID );
				$has_img  = has_post_thumbnail( $sp->ID );

				$reason_badge = __( 'New Article', 'graphso' );
				$reason_class = 'badge-new';
				if ( $views >= 100 ) {
					/* translators: %d: number of post views */
					$reason_badge = sprintf( __( 'Popular (%d views)', 'graphso' ), $views );
					$reason_class = 'badge-hot';
				} elseif ( $comments >= 2 ) {
					/* translators: %d: number of post comments */
					$reason_badge = sprintf( __( 'Trending (%d comments)', 'graphso' ), $comments );
					$reason_class = 'badge-hot';
				}

				$suggestions[] = array(
					'post_id'      => $sp->ID,
					'title'        => get_the_title( $sp->ID ),
					/* translators: %s: relative time */
					'date'         => sprintf( __( '%s ago', 'graphso' ), human_time_diff( get_post_time( 'U', true, $sp->ID ), current_time( 'timestamp', true ) ) ),
					'thumb'        => $has_img ? get_the_post_thumbnail_url( $sp->ID, 'thumbnail' ) : '',
					'edit_link'    => get_edit_post_link( $sp->ID, 'raw' ),
					'permalink'    => get_permalink( $sp->ID ),
					'reason_badge' => $reason_badge,
					'reason_class' => $reason_class,
				);
			}
		}

		$total_cards_count = count( $generated_cards );
		$suggestions_count = (int) $suggest_query->found_posts;
		?>
		<div class="wrap graphso-wrap graphso-dashboard-wrap <?php echo esc_attr( $is_rtl ? 'is-rtl' : 'is-ltr' ); ?>" dir="<?php echo esc_attr( $is_rtl ? 'rtl' : 'ltr' ); ?>">
			<!-- Top Header Bar -->
			<div class="graphso-header">
				<div class="graphso-logo-area">
					<span class="graphso-icon dashicons dashicons-format-gallery"></span>
					<div>
						<h1 class="graphso-title">
							<?php esc_html_e( 'Graphso Dashboard', 'graphso' ); ?>
							<span class="graphso-version">v<?php echo esc_html( GRAPHSO_VERSION ); ?></span>
						</h1>
						<p class="graphso-tagline">
							<?php esc_html_e( 'Manage generated news cards, front-end post visibility, and smart AI card suggestions', 'graphso' ); ?>
						</p>
					</div>
				</div>

				<div class="graphso-header-actions">
					<?php if ( $conn_status['connected'] ) : ?>
						<div class="graphso-status-pill is-connected">
							<span class="graphso-status-dot"></span>
							<span class="graphso-status-label">
								<?php
								$dash_provider_label = ! empty( $conn_status['provider_label'] ) ? $conn_status['provider_label'] : ucfirst( $conn_status['provider'] );
								/* translators: %s: AI provider name */
								echo esc_html( sprintf( __( 'AI Connected (%s)', 'graphso' ), $dash_provider_label ) );
								?>
							</span>
						</div>
					<?php else : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=graphso-settings&tab=ai_engine#graphso_ai_connect_section' ) ); ?>" class="graphso-status-pill is-disconnected graphso-status-pill-link">
							<span class="graphso-status-dot"></span>
							<span class="graphso-status-label"><?php echo esc_html__( 'AI Not Connected', 'graphso' ); ?></span>
						</a>
					<?php endif; ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=graphso-settings' ) ); ?>" class="button button-secondary graphso-dash-settings-btn">
						<span class="dashicons dashicons-admin-generic"></span>
						<span><?php esc_html_e( 'Settings & Templates', 'graphso' ); ?></span>
					</a>
				</div>
			</div>

			<?php if ( empty( $conn_status['connected'] ) ) : ?>
				<!-- Direct AI Onboarding Callout when AI connection is not ready -->
				<div class="graphso-onboarding-banner" id="graphso_dashboard_ai_onboarding">
					<div class="graphso-onboarding-content">
						<div class="graphso-onboarding-icon">
							<span class="dashicons dashicons-admin-network"></span>
						</div>
						<div class="graphso-onboarding-text">
							<h3><?php esc_html_e( 'Step 1: Connect AI to Start Generating Cards', 'graphso' ); ?></h3>
							<p><?php esc_html_e( 'Connect using WordPress AI Client (recommended for WordPress 7.0+) or enter a direct Google Gemini, OpenRouter, or OpenAI API key in Settings.', 'graphso' ); ?></p>
						</div>
					</div>
					<div class="graphso-onboarding-actions">
						<?php if ( current_user_can( 'manage_options' ) ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=graphso-settings&tab=ai_engine#graphso_ai_connect_section' ) ); ?>" class="button button-primary button-large graphso-btn-connect-ai">
								<span class="dashicons dashicons-rest-api"></span>
								<span><?php esc_html_e( 'Configure AI Connection', 'graphso' ); ?></span>
							</a>
						<?php else : ?>
							<span class="graphso-onboarding-admin-note"><?php esc_html_e( 'Please ask your site administrator to configure the AI connection in Graphso Settings.', 'graphso' ); ?></span>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>

			<!-- Section 1: 3 Clean KPI Summary Cards -->
			<div class="graphso-kpi-grid">
				<div class="graphso-kpi-card">
					<div class="graphso-kpi-icon kpi-blue">
						<span class="dashicons dashicons-images-alt2"></span>
					</div>
					<div class="graphso-kpi-info">
						<span class="graphso-kpi-value" id="graphso_stat_total"><?php echo esc_html( number_format_i18n( $total_cards_count ) ); ?></span>
						<span class="graphso-kpi-label"><?php esc_html_e( 'Total Generated Cards', 'graphso' ); ?></span>
					</div>
				</div>

				<div class="graphso-kpi-card">
					<div class="graphso-kpi-icon kpi-emerald">
						<span class="dashicons dashicons-visibility"></span>
					</div>
					<div class="graphso-kpi-info">
						<span class="graphso-kpi-value" id="graphso_stat_active"><?php echo esc_html( number_format_i18n( $active_frontend_count ) ); ?></span>
						<span class="graphso-kpi-label"><?php esc_html_e( 'Active Below Posts', 'graphso' ); ?></span>
					</div>
				</div>

				<div class="graphso-kpi-card">
					<div class="graphso-kpi-icon kpi-amber">
						<span class="dashicons dashicons-lightbulb"></span>
					</div>
					<div class="graphso-kpi-info">
						<span class="graphso-kpi-value" id="graphso_stat_suggestions"><?php echo esc_html( number_format_i18n( $suggestions_count ) ); ?></span>
						<span class="graphso-kpi-label"><?php esc_html_e( 'Suggested Posts Ready for Card', 'graphso' ); ?></span>
					</div>
				</div>
			</div>

			<!-- Main 2-Column Workspace: Recent Generated Cards + Smart Suggestions -->
			<div class="graphso-dashboard-main-grid">

				<!-- Column A: Recent Generated Cards Management -->
				<div class="graphso-dash-panel graphso-dash-cards-panel">
					<div class="graphso-dash-panel-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
						<div>
							<h2>
								<span class="dashicons dashicons-grid-view"></span>
								<?php esc_html_e( 'Cards Management', 'graphso' ); ?>
							</h2>
							<p><?php esc_html_e( 'Preview cards, edit text and template, regenerate with AI, and toggle card visibility below posts.', 'graphso' ); ?></p>
						</div>
					</div>

					<div id="graphso_dashboard_cards_list" class="graphso-dash-cards-grid">
						<?php if ( empty( $generated_cards ) ) : ?>
							<div class="graphso-dash-empty" id="graphso_empty_cards_state">
								<span class="dashicons dashicons-format-gallery"></span>
								<h3><?php esc_html_e( 'No cards generated yet', 'graphso' ); ?></h3>
								<p><?php esc_html_e( 'Use the Smart Recommendations panel to generate your first card with one click!', 'graphso' ); ?></p>
							</div>
						<?php else : ?>
							<?php foreach ( $generated_cards as $item ) : ?>
								<?php echo self::render_dashboard_card_item( $item, $is_rtl ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php endforeach; ?>
						<?php endif; ?>
					</div>
				</div>

				<!-- Column B: Smart AI Suggestions for New Cards -->
				<div class="graphso-dash-panel graphso-dash-suggestions-panel">
					<div class="graphso-dash-panel-header">
						<div>
							<h2>
								<span class="dashicons dashicons-superhero-alt"></span>
								<?php esc_html_e( 'Smart Card Suggestions', 'graphso' ); ?>
							</h2>
							<p><?php esc_html_e( 'Popular or newly published articles without a visual card (generate with 1 click directly from the Dashboard):', 'graphso' ); ?></p>
						</div>
					</div>

					<div id="graphso_dashboard_suggestions_list" class="graphso-suggest-list">
						<?php if ( empty( $suggestions ) ) : ?>
							<div class="graphso-dash-empty graphso-dash-empty-sm">
								<span class="dashicons dashicons-yes-alt"></span>
								<h4><?php esc_html_e( 'All published posts have cards!', 'graphso' ); ?></h4>
								<p><?php esc_html_e( 'Every published article on your site already has a generated card.', 'graphso' ); ?></p>
							</div>
						<?php else : ?>
							<?php foreach ( $suggestions as $sug ) : ?>
								<div class="graphso-suggest-item" id="graphso_suggest_row_<?php echo esc_attr( $sug['post_id'] ); ?>">
									<div class="graphso-suggest-thumb">
										<?php if ( ! empty( $sug['thumb'] ) ) : ?>
											<img src="<?php echo esc_url( $sug['thumb'] ); ?>" alt="<?php echo esc_attr( $sug['title'] ); ?>" />
										<?php else : ?>
											<span class="dashicons dashicons-media-document"></span>
										<?php endif; ?>
									</div>
									<div class="graphso-suggest-content">
										<div class="graphso-suggest-badges">
											<span class="graphso-suggest-badge <?php echo esc_attr( $sug['reason_class'] ); ?>">
												<?php echo esc_html( $sug['reason_badge'] ); ?>
											</span>
											<span class="graphso-suggest-date"><?php echo esc_html( $sug['date'] ); ?></span>
										</div>
										<h4 class="graphso-suggest-title">
											<a href="<?php echo esc_url( $sug['permalink'] ); ?>" target="_blank">
												<?php echo esc_html( wp_trim_words( $sug['title'], 12, '...' ) ); ?>
											</a>
										</h4>
									</div>
									<div class="graphso-suggest-actions">
										<button type="button" class="button button-primary graphso-btn-quick-gen" data-post-id="<?php echo esc_attr( $sug['post_id'] ); ?>">
											<span class="dashicons dashicons-superhero"></span>
											<span><?php esc_html_e( 'Quick Generate', 'graphso' ); ?></span>
										</button>
									</div>
								</div>
							<?php endforeach; ?>
						<?php endif; ?>
					</div>
				</div>

			</div>

			<!-- Quick Preview, Edit & Regenerate Modal in Dashboard -->
			<div id="graphso_dash_modal" class="graphso-dash-modal" style="display:none;">
				<div class="graphso-dash-modal-backdrop"></div>
				<div class="graphso-dash-modal-content">
					<div class="graphso-dash-modal-header">
						<h3 id="graphso_modal_title"><?php esc_html_e( 'Preview, Edit & Regenerate Card', 'graphso' ); ?></h3>
						<button type="button" class="graphso-dash-modal-close" id="graphso_modal_close_btn">&times;</button>
					</div>
					<div class="graphso-dash-modal-body">
						<div class="graphso-dash-modal-preview" id="graphso_modal_preview_area"></div>
						<div class="graphso-dash-modal-form">
							<input type="hidden" id="graphso_modal_post_id" value="" />
							<div class="graphso-field-group">
								<label class="graphso-label"><strong><?php esc_html_e( 'Card Headline:', 'graphso' ); ?></strong></label>
								<input type="text" id="graphso_modal_headline" class="widefat graphso-headline-input" />
							</div>
							<div class="graphso-field-group" style="margin-top:14px;">
								<label class="graphso-label"><strong><?php esc_html_e( 'Card Summary:', 'graphso' ); ?></strong></label>
								<textarea id="graphso_modal_summary" rows="5" class="widefat graphso-summary-textarea"></textarea>
							</div>
							<div class="graphso-field-group" style="margin-top:14px;">
								<label class="graphso-label"><strong><?php esc_html_e( 'Card Template:', 'graphso' ); ?></strong></label>
								<select id="graphso_modal_template" class="widefat">
									<?php foreach ( $templates as $tpl ) : ?>
										<option value="<?php echo esc_attr( $tpl['id'] ); ?>"><?php echo esc_html( $tpl['name'] ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="graphso-field-group" style="margin-top:14px;">
								<label class="graphso-switch-label" style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;">
									<input type="checkbox" id="graphso_modal_enabled" value="1" />
									<strong><?php esc_html_e( 'Show below post on Front-End', 'graphso' ); ?></strong>
								</label>
							</div>
							<div class="graphso-dash-modal-footer" style="margin-top:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
								<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
									<button type="button" class="button button-primary button-large" id="graphso_modal_save_btn">
										<span class="dashicons dashicons-saved" style="margin-top:4px;"></span>
										<span><?php esc_html_e( 'Save Changes', 'graphso' ); ?></span>
									</button>
									<button type="button" class="button button-secondary" id="graphso_modal_regen_btn">
										<span class="dashicons dashicons-update" style="margin-top:4px;"></span>
										<span><?php esc_html_e( 'Regenerate with AI', 'graphso' ); ?></span>
									</button>
								</div>
								<a href="#" id="graphso_modal_view_post" target="_blank" class="button button-secondary">
									<span class="dashicons dashicons-external" style="margin-top:4px;"></span>
									<span><?php esc_html_e( 'View Post on Site', 'graphso' ); ?></span>
								</a>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a single generated card item in the Dashboard grid.
	 *
	 * @param array $item
	 * @param bool  $is_rtl
	 * @return string
	 */
	public static function render_dashboard_card_item( $item, $is_rtl = true ) {
		$full_card_html = '';
		if ( ! empty( $item['card_data']['headline'] ) ) {
			$full_card_html = Graphso_Renderer::render_card(
				$item['card_data'],
				array(
					'template'     => $item['template'],
					'aspect_ratio' => '1:1',
					'image_url'    => $item['image_url'],
					'article_url'  => $item['permalink'],
				)
			);
		}

		$status_class = $item['enabled'] ? 'is-live' : 'is-hidden';
		$status_label = $item['enabled'] ? __( '✔ Live on Site', 'graphso' ) : __( 'Hidden on Site', 'graphso' );

		ob_start();
		?>
		<div class="graphso-dash-card-item"
			id="graphso_dash_card_<?php echo esc_attr( $item['post_id'] ); ?>"
			data-post-id="<?php echo esc_attr( $item['post_id'] ); ?>"
			data-headline="<?php echo esc_attr( $item['headline'] ); ?>"
			data-summary="<?php echo esc_attr( $item['summary'] ); ?>"
			data-template="<?php echo esc_attr( $item['template'] ); ?>"
			data-aspect="1:1"
			data-enabled="<?php echo esc_attr( $item['enabled'] ? '1' : '0' ); ?>"
			data-permalink="<?php echo esc_url( $item['permalink'] ); ?>">

			<!-- Hidden rendered card HTML for instant modal preview -->
			<script type="text/template" class="graphso-dash-rendered-template"><?php echo $full_card_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></script>

			<!-- Live Scaled Mini-Card Preview -->
			<div class="graphso-dash-card-visual graphso-dash-live-card-stage graphso-btn-dash-preview is-square-stage" title="<?php esc_attr_e( 'Click to edit or regenerate card', 'graphso' ); ?>">
				<?php if ( ! empty( $full_card_html ) ) : ?>
					<div class="graphso-dash-scaled-card-wrap">
						<?php echo $full_card_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
					<div class="graphso-dash-card-hover-overlay">
						<span class="graphso-dash-hover-pill">
							<span class="dashicons dashicons-edit"></span>
							<?php esc_html_e( 'Edit / Regenerate Card', 'graphso' ); ?>
						</span>
					</div>
				<?php else : ?>
					<div class="graphso-dash-card-noimg"><span class="dashicons dashicons-format-image"></span></div>
				<?php endif; ?>
				<span class="graphso-dash-tpl-badge"><?php echo esc_html( $item['template_lbl'] ); ?></span>
				<span class="graphso-dash-status-pill <?php echo esc_attr( $status_class ); ?>">
					<?php echo esc_html( $status_label ); ?>
				</span>
			</div>

			<!-- Card Meta -->
			<div class="graphso-dash-card-body">
				<div class="graphso-dash-post-meta" style="border-top:none;padding-top:0;margin-bottom:4px;">
					<span class="dashicons dashicons-admin-post"></span>
					<a href="<?php echo esc_url( $item['permalink'] ); ?>" target="_blank" title="<?php echo esc_attr( $item['post_title'] ); ?>">
						<?php echo esc_html( wp_trim_words( $item['post_title'], 10, '...' ) ); ?>
					</a>
				</div>
			</div>

			<!-- Card Footer Controls: Toggle Visibility, Quick Edit/Preview, Regenerate, Delete -->
			<div class="graphso-dash-card-footer">
				<label class="graphso-dash-toggle-wrap" title="<?php esc_attr_e( 'Toggle visibility below post', 'graphso' ); ?>">
					<input type="checkbox" class="graphso-dash-toggle-frontend" data-post-id="<?php echo esc_attr( $item['post_id'] ); ?>" <?php checked( $item['enabled'], true ); ?> />
					<span><?php esc_html_e( 'Show in Post', 'graphso' ); ?></span>
				</label>

				<div class="graphso-dash-action-btns">
					<button type="button" class="graphso-dash-icon-btn graphso-btn-dash-preview" title="<?php esc_attr_e( 'Edit Card', 'graphso' ); ?>">
						<span class="dashicons dashicons-edit"></span>
					</button>
					<button type="button" class="graphso-dash-icon-btn graphso-btn-dash-regenerate" data-post-id="<?php echo esc_attr( $item['post_id'] ); ?>" title="<?php esc_attr_e( 'Regenerate Card with AI', 'graphso' ); ?>">
						<span class="dashicons dashicons-update"></span>
					</button>
					<a href="<?php echo esc_url( $item['permalink'] ); ?>" target="_blank" class="graphso-dash-icon-btn" title="<?php esc_attr_e( 'View Post on Frontend', 'graphso' ); ?>">
						<span class="dashicons dashicons-external"></span>
					</a>
					<button type="button" class="graphso-dash-icon-btn is-danger graphso-btn-dash-delete" data-post-id="<?php echo esc_attr( $item['post_id'] ); ?>" title="<?php esc_attr_e( 'Delete Card', 'graphso' ); ?>">
						<span class="dashicons dashicons-trash"></span>
					</button>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * AJAX handler: Delete a generated card from a post.
	 */
	public static function ajax_delete_card() {
		check_ajax_referer( 'graphso_admin_nonce', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'graphso' ) ) );
		}

		delete_post_meta( $post_id, Graphso_Meta_Box::META_DATA );
		delete_post_meta( $post_id, Graphso_Meta_Box::META_ENABLE );

		wp_send_json_success( array( 'post_id' => $post_id ) );
	}

	/**
	 * AJAX handler: 1-Click Quick Generate Card from Smart Suggestions in Dashboard.
	 */
	public static function ajax_quick_generate() {
		check_ajax_referer( 'graphso_admin_nonce', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'graphso' ) ) );
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			wp_send_json_error( array( 'message' => __( 'Post not found.', 'graphso' ) ) );
		}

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
			$result = Graphso_AI_Engine::generate_card_data( $post->post_title, $post->post_content );
			if ( is_wp_error( $result ) ) {
				$error_payload = array( 'message' => $result->get_error_message() );
			} else {
				$options  = Graphso_Settings::get_options();
				$template = ! empty( $options['default_template'] ) ? $options['default_template'] : 'editorial';
				if ( ! in_array( $template, Graphso_Templates::get_valid_ids(), true ) ) {
					$template = 'editorial';
				}

				update_post_meta( $post_id, Graphso_Meta_Box::META_DATA, $result );
				update_post_meta( $post_id, Graphso_Meta_Box::META_ENABLE, '1' );
				update_post_meta( $post_id, Graphso_Meta_Box::META_TEMPLATE, $template );

				$card_html       = self::build_single_card_html_for_post( $post_id );
				$success_payload = array(
					'post_id'   => $post_id,
					'card_data' => $result,
					'card_html' => $card_html,
				);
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
	 * AJAX handler: Regenerate an existing card directly from the Dashboard.
	 */
	public static function ajax_regenerate_card() {
		check_ajax_referer( 'graphso_admin_nonce', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'graphso' ) ) );
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			wp_send_json_error( array( 'message' => __( 'Post not found.', 'graphso' ) ) );
		}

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
			$result = Graphso_AI_Engine::generate_card_data( $post->post_title, $post->post_content );
			if ( is_wp_error( $result ) ) {
				$error_payload = array( 'message' => $result->get_error_message() );
			} else {
				$options   = Graphso_Settings::get_options();
				$saved_tpl = get_post_meta( $post_id, Graphso_Meta_Box::META_TEMPLATE, true );
				$template  = ( ! empty( $saved_tpl ) && in_array( $saved_tpl, Graphso_Templates::get_valid_ids(), true ) )
					? $saved_tpl
					: ( ! empty( $options['default_template'] ) ? $options['default_template'] : 'editorial' );

				update_post_meta( $post_id, Graphso_Meta_Box::META_DATA, $result );
				update_post_meta( $post_id, Graphso_Meta_Box::META_TEMPLATE, $template );

				$updated_html    = self::build_single_card_html_for_post( $post_id );
				$success_payload = array(
					'post_id'   => $post_id,
					'card_data' => $result,
					'enabled'   => (string) get_post_meta( $post_id, Graphso_Meta_Box::META_ENABLE, true ),
					'card_html' => $updated_html,
				);
			}
		} finally {
			Graphso_AI_Engine::release_generation_lock( $post_id );
		}

		if ( null !== $error_payload ) {
			wp_send_json_error( $error_payload );
		}

		wp_send_json_success( $success_payload );
	}
}
