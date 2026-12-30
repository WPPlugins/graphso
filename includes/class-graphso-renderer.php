<?php
/**
 * Visual Card Renderer for Graphso.
 *
 * Strictly enforces separation of concerns:
 * - AI provides ONLY the calculated headline, pre-defined word-limit summary, and image focal crop.
 * - Graphso_Renderer deterministically places Headline, Image, Summary, and Brand Footer into the selected template.
 *
 * @package Graphso
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Graphso_Renderer
 */
class Graphso_Renderer {

	/**
	 * Render HTML structure of the card.
	 *
	 * @param array $card_data
	 * @param array $args
	 * @return string HTML output
	 */
	public static function render_card( $card_data, $args = array() ) {
		$options = Graphso_Settings::get_options();

		$valid_templates = Graphso_Templates::get_valid_ids();
		$template_id     = ! empty( $args['template'] ) ? sanitize_key( $args['template'] ) : $options['default_template'];
		if ( empty( $template_id ) || ! in_array( $template_id, $valid_templates, true ) ) {
			$template_id = 'editorial';
		}

		$raw_color     = ! empty( $options['primary_color'] ) ? sanitize_hex_color( $options['primary_color'] ) : '';
		$primary_color = ! empty( $raw_color ) ? $raw_color : '#2563eb';
		$brand_name    = ! empty( $options['brand_name'] ) ? $options['brand_name'] : get_bloginfo( 'name' );
		$font_family   = ( ! empty( $options['font_family'] ) && in_array( $options['font_family'], Graphso_Settings::get_allowed_fonts(), true ) ) ? $options['font_family'] : 'vazirmatn';
		$show_credit   = ! empty( $options['show_plugin_credit'] );
		$is_rtl        = Graphso_i18n::is_rtl();

		$headline   = ! empty( $card_data['headline'] ) ? $card_data['headline'] : '';
		$summary    = ! empty( $card_data['summary'] ) ? $card_data['summary'] : ( ! empty( $card_data['bullets'] ) ? implode( ' ', (array) $card_data['bullets'] ) : '' );
		$focal_crop = ! empty( $card_data['focal_crop'] ) && 'top' === $card_data['focal_crop'] ? 'center top' : 'center center';
		$image_url  = ! empty( $args['image_url'] ) ? $args['image_url'] : '';

		$default_host = function_exists( 'wp_parse_url' ) ? wp_parse_url( home_url(), PHP_URL_HOST ) : '';
		$site_display = ! empty( $brand_name ) ? $brand_name : $default_host;

		$bg_style          = 'linear-gradient(155deg, #0a1738 0%, #0f2759 50%, #163e7c 100%)';
		$border_top_style  = '5px solid ' . ( ! empty( $raw_color ) ? $primary_color : '#38bdf8' );
		$card_border_style = '2px solid rgba(56, 189, 248, 0.4)';
		$text_color        = '#ffffff';
		$sub_color         = '#cbd5e1';

		if ( 'clean_minimal' === $template_id ) {
			$bg_style          = 'linear-gradient(150deg, #022c22 0%, #064e3b 50%, #065f46 100%)';
			$border_top_style  = '5px solid #10b981';
			$card_border_style = '2px solid #059669';
			$text_color        = '#ffffff';
			$sub_color         = '#d1fae5';
		}

		$card_classes = array(
			'graphso-card-container',
			'graphso-tpl-' . esc_attr( $template_id ),
			'graphso-aspect-square',
			'graphso-font-' . esc_attr( $font_family ),
			$is_rtl ? 'graphso-rtl' : 'graphso-ltr',
		);

		ob_start();
		?>
		<div class="<?php echo esc_attr( implode( ' ', $card_classes ) ); ?>"
			id="<?php echo esc_attr( ! empty( $args['id'] ) ? $args['id'] : 'graphso_card_' . wp_rand( 1000, 9999 ) ); ?>"
			data-template="<?php echo esc_attr( $template_id ); ?>"
			data-aspect="1:1"
			data-canvas-width="1080"
			data-canvas-height="1080"
			dir="<?php echo esc_attr( $is_rtl ? 'rtl' : 'ltr' ); ?>"
			style="--graphso-primary: <?php echo esc_attr( $primary_color ); ?>; width: 100%; max-width: 432px; aspect-ratio: 1 / 1; margin: 0 auto; border-radius: 16px; overflow: hidden; box-shadow: 0 12px 28px rgba(15, 23, 42, 0.14);">

			<div class="graphso-canvas-wrapper" style="width: 100%; height: 100%;">
				<div class="graphso-card-inner graphso-news-card-layout graphso-theme-<?php echo esc_attr( $template_id ); ?> is-square-format"
					style="background: <?php echo esc_attr( $bg_style ); ?>; border-top: <?php echo esc_attr( $border_top_style ); ?>; border: <?php echo esc_attr( $card_border_style ); ?>; color: <?php echo esc_attr( $text_color ); ?>; padding: 24px 25px 18px; width: 100%; height: 100%; aspect-ratio: 1 / 1; display: flex; flex-direction: column; justify-content: flex-start; box-sizing: border-box;">

					<!-- 1. HEADLINE SLOT AT THE TOP -->
					<header class="graphso-news-header" style="margin-bottom: 8px; flex-shrink: 0;">
						<?php if ( 'clean_minimal' === $template_id ) : ?>
							<div class="graphso-clean-tag" style="display: inline-flex; align-items: center; gap: 5px; background: rgba(16, 185, 129, 0.22); color: #34d399; border: 1px solid rgba(52, 211, 153, 0.4); padding: 2px 9px; border-radius: 999px; font-size: 9.5px; font-weight: 800; margin-bottom: 6px;">
								<span class="graphso-tag-dot" style="width: 5px; height: 5px; border-radius: 50%; background: #34d399;"></span>
								<span><?php esc_html_e( 'NEWS SUMMARY', 'graphso' ); ?></span>
							</div>
						<?php else : ?>
							<div class="graphso-editorial-tag" style="display: inline-flex; align-items: center; gap: 5px; background: rgba(37, 99, 235, 0.35); color: #93c5fd; border: 1px solid rgba(147, 197, 253, 0.4); padding: 3px 9px; border-radius: 5px; font-size: 9.5px; font-weight: 800; margin-bottom: 6px;">
								<span class="graphso-tag-dot" style="width: 6px; height: 6px; border-radius: 50%; background: #60a5fa;"></span>
								<span><?php esc_html_e( 'OFFICIAL PRESS', 'graphso' ); ?></span>
							</div>
						<?php endif; ?>
						<h2 class="graphso-headline" style="margin: 0; font-size: 15.5px; font-weight: 800; line-height: 1.45; color: <?php echo esc_attr( $text_color ); ?>; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden;"><?php echo esc_html( $headline ); ?></h2>
					</header>

					<!-- 2. SMART CROPPED IMAGE SLOT IN THE MIDDLE (Exact 952:420 Square ratio matching 1080p Canvas) -->
					<div class="graphso-news-image-frame" style="width: 100%; aspect-ratio: 952 / 420; height: auto; flex-shrink: 0; border-radius: 10px; overflow: hidden; margin-bottom: 11px; position: relative; background: #0a1428; border: 1px solid rgba(255, 255, 255, 0.18); box-shadow: 0 4px 14px rgba(0, 0, 0, 0.2);">
						<?php if ( $image_url ) : ?>
							<img src="<?php echo esc_url( $image_url ); ?>" alt="<?php echo esc_attr( $headline ); ?>" class="graphso-news-image-el" style="width: 100%; height: 100%; object-fit: cover; object-position: <?php echo esc_attr( $focal_crop ); ?>; display: block;" />
						<?php else : ?>
							<div class="graphso-news-image graphso-image-placeholder" style="width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; color: #94a3b8;">
								<span class="dashicons dashicons-format-image" style="font-size: 38px; width: 38px; height: 38px;"></span>
							</div>
						<?php endif; ?>
					</div>

					<!-- 3. CALCULATED SUMMARY SLOT BELOW IMAGE -->
					<div class="graphso-news-body" style="margin-bottom: 10px; flex: 1 1 auto; overflow: hidden;">
						<p class="graphso-summary-text" style="margin: 0; font-size: 11.5px; line-height: 1.68; color: <?php echo esc_attr( $sub_color ); ?>; display: -webkit-box; -webkit-line-clamp: 5; -webkit-box-orient: vertical; overflow: hidden;"><?php echo esc_html( $summary ); ?></p>
					</div>

					<!-- 4. BRAND FOOTER -->
					<footer class="graphso-news-footer" style="margin-top: auto; padding-top: 10px; border-top: 1px solid rgba(255,255,255,0.14); display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-shrink: 0;">
						<div class="graphso-footer-brand" style="display: flex; align-items: center; gap: 7px; min-width: 0;">
							<span class="graphso-footer-icon-badge" style="width: 25px; height: 25px; border-radius: 7px; background: rgba(56,189,248,0.15); color: #38bdf8; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;">
								<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
							</span>
							<div class="graphso-footer-brand-meta" style="display: flex; flex-direction: column; line-height: 1.2;">
								<span class="graphso-site-identity" style="font-size: 11.5px; font-weight: 800; color: <?php echo esc_attr( 'clean_minimal' === $template_id ? '#34d399' : '#60a5fa' ); ?>;"><?php echo esc_html( $site_display ); ?></span>
							</div>
						</div>
						<?php if ( $show_credit ) : ?>
							<span class="graphso-plugin-credit" style="font-size: 9.5px; font-weight: 700; color: #94a3b8; opacity: 0.78; letter-spacing: 0.3px;">Graphso</span>
						<?php endif; ?>
					</footer>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}
