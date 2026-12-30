<?php
/**
 * AI Engine Connector for Graphso.
 *
 * @package Graphso
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Graphso_AI_Engine
 */
class Graphso_AI_Engine {

	/**
	 * Per-request ownership tokens for acquired generation locks so release never deletes another worker's lock.
	 *
	 * @var array<string, string>
	 */
	private static $active_lock_tokens = array();

	/**
	 * Detect actual language/script of the post content so output matches 100% on the first try.
	 *
	 * @param string $title
	 * @param string $content
	 * @param string $fallback_locale
	 * @return array { 'code' => string, 'name' => string, 'is_rtl_script' => bool, 'is_persian' => bool }
	 */
	public static function detect_content_language( $title, $content, $fallback_locale = '' ) {
		$sample = wp_strip_all_tags( $title . ' ' . Graphso_i18n::utf8_substr( $content, 0, 1500 ) );

		// Count Persian/Arabic script characters vs Latin characters
		$rtl_matches   = preg_match_all( '/[\x{0600}-\x{06FF}]/u', $sample, $m1 );
		$latin_matches = preg_match_all( '/[a-zA-Z]/u', $sample, $m2 );

		// Check for Persian-specific letters (پ چ ژ گ ی ک)
		$persian_specific = preg_match_all( '/[پچژگیک]/u', $sample, $m3 );

		if ( $rtl_matches > 10 && $rtl_matches >= ( $latin_matches * 0.25 ) ) {
			if ( $persian_specific > 0 || 0 === strpos( strtolower( $fallback_locale ), 'fa' ) ) {
				return array(
					'code'          => 'fa',
					'name'          => 'Persian (Farsi - فارسی معیار و سلیس)',
					'is_rtl_script' => true,
					'is_persian'    => true,
				);
			}
			return array(
				'code'          => 'ar',
				'name'          => 'Arabic (العربية الفصحى)',
				'is_rtl_script' => true,
				'is_persian'    => false,
			);
		}

		// Check Cyrillic, Turkish, European, or fallback to English/Locale
		if ( preg_match_all( '/[\x{0400}-\x{04FF}]/u', $sample, $m_cyr ) > 15 ) {
			return array(
				'code'          => 'ru',
				'name'          => 'Russian',
				'is_rtl_script' => false,
				'is_persian'    => false,
			);
		}

		// If title & content are very short and site locale is fa_IR, respect fa_IR
		if ( $rtl_matches === 0 && $latin_matches < 10 && 0 === strpos( strtolower( $fallback_locale ), 'fa' ) ) {
			return array(
				'code'          => 'fa',
				'name'          => 'Persian (Farsi - فارسی معیار و سلیس)',
				'is_rtl_script' => true,
				'is_persian'    => true,
			);
		}

		return array(
			'code'          => 'en',
			'name'          => 'the exact same language as the article (Fluent Editorial English or article native language)',
			'is_rtl_script' => false,
			'is_persian'    => false,
		);
	}

	/**
	 * Build specialized Dual-Mode Social Card Prompts (News vs Long-Form Article)
	 * tailored for either Persian or International languages.
	 *
	 * @param array  $lang_info
	 * @param int    $word_limit
	 * @param string $tone
	 * @param string $title
	 * @param string $clean_content
	 * @return array { 'system' => string, 'user' => string }
	 */
	private static function build_prompts( $lang_info, $word_limit, $tone, $title, $clean_content ) {
		$min_words = max( 15, $word_limit - 5 );
		$max_words = $word_limit + 6;

		if ( $lang_info['is_persian'] ) {
			$tone_fa = 'رسمی، ژورنالیستی، معتبر و روان';
			if ( 'punchy' === $tone ) {
				$tone_fa = 'جذاب، پرکشش، وایرال و مناسب شبکه‌های اجتماعی';
			} elseif ( 'analytical' === $tone ) {
				$tone_fa = 'تحلیلی، عمیق، دقیق و آموزشی';
			}

			$system_prompt = "شما سردبیر ارشد یک رسانه معتبر فارسی‌زبان و متخصص تولید محتوای «کارت‌های گرافیکی خبری و اشتراک‌گذاری (Social News Card)» هستید.
وظیفه شما تولید یک «تیتر کوبنده» و یک «چکیده بی‌نقص» از متن ورودی است تا مستقیماً داخل کادر محدود یک کارت گرافیکی قرار بگیرد.

قوانین طلایی و الزامی:
۱. تشخیص هوشمند نوع مطلب (خبر در برابر مقاله):
   - اگر مطلب یک «خبر یا رویداد» است: مهم‌ترین، داغ‌ترین و برجسته‌ترین اصل خبر (لید اصلی، آمار کلیدی یا نتیجه نهایی رویداد) را استخراج کنید تا مخاطب در یک نگاه کل ماجرا را بفهمد.
   - اگر مطلب یک «مقاله بلند، آموزشی، تحلیلی یا راهنما» است: به جای خلاصه کردن خشک کل مقاله، جذاب‌ترین نکته کلیدی، پیام طلایی و کاربردی‌ترین چکیده درخور اشتراک‌گذاری (Shareable Key Takeaway) را استخراج کنید که برای مخاطب ارزش افزوده فوری داشته باشد.
۲. فارسیِ معیار، سلیس و ۱۰۰٪ طبیعی:
   - متن `headline` و `summary` باید کاملاً به زبان فارسی معیار، روان، خوش‌خوان و با نگارش صحیح روزنامه‌نگاری باشد.
   - اکیداً از نوشتن کلمات انگلیسی در متن فارسی، عبارات نامفهوم، ترجمه تحت‌اللفظی ماشینی، یا جملات ناقص خودداری کنید.
   - هرگز نام سایت، لینک، هشتگ یا ایموجی اضافه نکنید (چیدمان و لوگوی سایت توسط خود افزونه انجام می‌شود).
۳. ابعاد دقیق متن برای جای‌گیری در قالب کارت:
   - `headline`: تیتر جذاب، کامل و حساب‌شده (بین ۶ تا ۱۲ کلمه فارسی).
   - `summary`: یک پاراگراف کوتاه، منسجم و دارای فعل کامل در حدود {$min_words} تا {$max_words} کلمه فارسی (لحن: {$tone_fa}). جمله آخر حتماً باید کامل و معنادار تمام شود.
   - `image_prompt`: یک توصیف کوتاه ۸ تا ۱۲ کلمه‌ای به انگلیسی برای تولید عکس خبری مرتبط (فقط در صورتی استفاده می‌شود که مطلب تصویر شاخص نداشته باشد).
   - `focal_crop`: نقطه کانونی برش تصویر ('center' یا 'top').

فقط و فقط یک آبجکت JSON خام و معتبر (بدون هیچ توضیح اضافه، بدون تگ markdown و بدون backtick) دقیقاً در این ساختار برگردانید:
{
  \"headline\": \"تیتر جذاب و حرفه‌ای به زبان فارسی روان\",
  \"summary\": \"چکیده کامل، جذاب و درخور اشتراک‌گذاری برای کارت گرافیکی در حدود {$word_limit} کلمه با جمله‌بندی کامل و سلیس فارسی.\",
  \"image_prompt\": \"Realistic editorial photojournalism scene in English\",
  \"focal_crop\": \"center\"
}";

			$user_prompt = "عنوان مطلب: {$title}\n\nمتن کامل مطلب:\n{$clean_content}\n\nلطفاً خروجی JSON را با رعایت کامل فارسی معیار و کیفیت ژورنالیستی برای کارت خبری تولید کن:";
		} else {
			$tone_en = 'Authoritative, factual, journalistic, and engaging';
			if ( 'punchy' === $tone ) {
				$tone_en = 'High-impact, viral, punchy, and optimized for social feeds';
			} elseif ( 'analytical' === $tone ) {
				$tone_en = 'Analytical, insightful, and thought-provoking';
			}

			$target_lang = $lang_info['name'];

			$system_prompt = "You are an Executive Editor-in-Chief and Social Media Visual Card Strategist.
Your task is to distill the provided text into a high-impact Headline and a share-worthy Summary specifically designed to fit inside a visual Social News Card template.

STRICT EDITORIAL RULES:
1. Content-Type Intelligence (Breaking News vs. Long-Form Article):
   - IF NEWS / EVENT: Extract the single most important lead, core fact, key figure, or outcome so the reader grasps the entire story at a glance.
   - IF LONG-FORM ARTICLE / GUIDE / ANALYSIS: Extract the most compelling, high-value insight or share-worthy key takeaway that hooks readers on social media.
2. Language Purity & Fluency:
   - Write `headline` and `summary` strictly in {$target_lang} matching the language of the input article.
   - Use natural, publication-grade phrasing. Zero gibberish, zero meta-commentary, zero hashtags, and zero site URLs (the plugin's layout engine handles branding automatically).
3. Exact Slot Sizing:
   - `headline`: A crisp, magnetic headline (strictly 6 to 12 words).
   - `summary`: A complete, cohesive 1-2 sentence abstract of {$min_words} to {$max_words} words (Tone: {$tone_en}). Must end with a complete, grammatically finished sentence.
   - `image_prompt`: A concise 8-12 word English photojournalism prompt describing a realistic editorial photo for this topic.
   - `focal_crop`: Best image crop alignment ('center' or 'top').

Respond ONLY with a single raw valid JSON object (no markdown code blocks, no backticks, no intro/outro text; start directly with '{'):
{
  \"headline\": \"Magnetic publication-grade headline\",
  \"summary\": \"Cohesive, share-worthy {$word_limit}-word summary designed for a visual news card.\",
  \"image_prompt\": \"Realistic editorial photojournalism scene in English\",
  \"focal_crop\": \"center\"
}";

			$user_prompt = "Article Title: {$title}\n\nArticle Content:\n{$clean_content}";
		}

		return array(
			'system' => $system_prompt,
			'user'   => $user_prompt,
		);
	}

	/**
	 * Validate that the generated card data is clean, non-empty, and matches the article script
	 * (e.g. prevents English gibberish or model thinking tokens when the article is in Persian/Arabic).
	 *
	 * @param array|WP_Error $data
	 * @param array          $lang_info
	 * @return bool
	 */
	private static function is_valid_language_output( $data, $lang_info ) {
		if ( is_wp_error( $data ) || ! is_array( $data ) ) {
			return false;
		}

		$headline = isset( $data['headline'] ) ? trim( $data['headline'] ) : '';
		$summary  = isset( $data['summary'] ) ? trim( $data['summary'] ) : '';

		if ( Graphso_i18n::utf8_strlen( $headline ) < 8 || Graphso_i18n::utf8_strlen( $summary ) < 20 ) {
			return false;
		}

		// Reject if output looks like leaked AI reasoning instructions
		if ( preg_match( '/(let\'s analyze|here is the json|word count|as a senior|chief news editor|json object)/i', $headline . ' ' . $summary ) ) {
			return false;
		}

		// If source article is Persian/Arabic (RTL script), verify that both headline and summary are predominantly RTL script
		if ( ! empty( $lang_info['is_rtl_script'] ) ) {
			$head_rtl   = preg_match_all( '/[\x{0600}-\x{06FF}]/u', $headline, $mh1 );
			$head_latin = preg_match_all( '/[a-zA-Z]/u', $headline, $mh2 );

			$sum_rtl    = preg_match_all( '/[\x{0600}-\x{06FF}]/u', $summary, $ms1 );
			$sum_latin  = preg_match_all( '/[a-zA-Z]/u', $summary, $ms2 );

			// Headline and summary must have strong RTL presence and minimal Latin characters
			if ( $head_rtl < 6 || $sum_rtl < 20 ) {
				return false;
			}
			if ( $head_latin > $head_rtl || $sum_latin > ( $sum_rtl * 0.35 ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check whether the WordPress Core AI Client API exists in this WordPress version (7.0+).
	 *
	 * @return bool
	 */
	public static function is_wp_ai_client_available() {
		return function_exists( 'wp_supports_ai' ) && function_exists( 'wp_ai_client_prompt' );
	}

	/**
	 * Check whether the WordPress Core AI Client is both available and enabled for this site.
	 *
	 * @return bool
	 */
	public static function is_wp_ai_client_supported() {
		if ( ! self::is_wp_ai_client_available() ) {
			return false;
		}
		return (bool) wp_supports_ai();
	}

	/**
	 * Inspect the live status of WordPress Core AI Client without making any external request.
	 *
	 * @return array { available: bool, supported: bool, text_ready: bool, status_code: string }
	 */
	public static function get_wp_ai_client_status() {
		if ( ! self::is_wp_ai_client_available() ) {
			return array(
				'available'   => false,
				'supported'   => false,
				'text_ready'  => false,
				'status_code' => 'unavailable',
			);
		}

		if ( ! wp_supports_ai() ) {
			return array(
				'available'   => true,
				'supported'   => false,
				'text_ready'  => false,
				'status_code' => 'disabled',
			);
		}

		$text_ready = true;
		try {
			$builder = wp_ai_client_prompt( 'ping' );
			if ( ! is_object( $builder ) ) {
				$text_ready = false;
			} elseif ( method_exists( $builder, 'is_supported_for_text_generation' ) ) {
				$text_ready = (bool) $builder->is_supported_for_text_generation();
			}
		} catch ( \Throwable $e ) {
			$text_ready = false;
		}

		return array(
			'available'   => true,
			'supported'   => true,
			'text_ready'  => $text_ready,
			'status_code' => $text_ready ? 'ready' : 'no_connector',
		);
	}

	/**
	 * JSON Schema passed to WP_AI_Client_Prompt_Builder::as_json_response().
	 *
	 * @return array
	 */
	private static function get_card_json_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'headline'     => array(
					'type'        => 'string',
					'description' => 'Catchy, concise news card headline (6 to 12 words).',
				),
				'summary'      => array(
					'type'        => 'string',
					'description' => 'Cohesive 1-2 sentence summary designed for a visual news card.',
				),
				'image_prompt' => array(
					'type'        => 'string',
					'description' => 'Concise 8-12 word English editorial photojournalism prompt.',
				),
				'focal_crop'   => array(
					'type' => 'string',
					'enum' => array( 'center', 'top' ),
				),
			),
			'required'             => array( 'headline', 'summary' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Build a configured WP_AI_Client_Prompt_Builder instance.
	 *
	 * @param string $system_prompt System instruction text.
	 * @param string $user_prompt   User prompt text.
	 * @param bool   $use_schema    Whether to attach the strict JSON schema.
	 * @return object|WP_Error
	 */
	private static function build_wp_ai_prompt( $system_prompt, $user_prompt, $use_schema = true ) {
		$builder = wp_ai_client_prompt( $user_prompt );
		if ( ! is_object( $builder ) ) {
			return new WP_Error( 'wp_ai_invalid_builder', __( 'WordPress AI Client returned an invalid prompt builder.', 'graphso' ) );
		}

		if ( method_exists( $builder, 'is_supported_for_text_generation' ) && ! $builder->is_supported_for_text_generation() ) {
			return new WP_Error(
				'wp_ai_no_connector',
				__( 'No text-capable AI connector is configured in WordPress Settings → Connectors. Configure one there or switch to Direct API Connection in Graphso Settings.', 'graphso' )
			);
		}

		if ( method_exists( $builder, 'using_system_instruction' ) ) {
			$builder = $builder->using_system_instruction( $system_prompt );
		}
		if ( method_exists( $builder, 'using_temperature' ) ) {
			$builder = $builder->using_temperature( 0.25 );
		}
		if ( method_exists( $builder, 'using_max_tokens' ) ) {
			$builder = $builder->using_max_tokens( 1200 );
		}
		if ( $use_schema && method_exists( $builder, 'as_json_response' ) ) {
			$builder = $builder->as_json_response( self::get_card_json_schema() );
		}

		return $builder;
	}

	/**
	 * Determine whether a WP_Error from the AI Client indicates an unsupported JSON schema
	 * (safe to retry once without strict schema) rather than an auth, quota, or network error.
	 *
	 * @param WP_Error $error
	 * @return bool
	 */
	private static function is_schema_unsupported_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$haystack = strtolower( $error->get_error_code() . ' ' . $error->get_error_message() );
		if ( preg_match( '/(unauthoriz|forbidden|api[_\s-]?key|quota|rate[_\s-]?limit|billing|timeout|timed out|http_request_failed|401|403|429)/', $haystack ) ) {
			return false;
		}
		return (bool) preg_match( '/(schema|json[_\s-]?response|structured|additionalproperties|response[_\s-]?format|unsupported)/', $haystack );
	}

	/**
	 * Generate structured card data via WordPress 7.0+ Core AI Client.
	 *
	 * @param string $system_prompt System instruction text.
	 * @param string $user_prompt   User prompt text.
	 * @return array|WP_Error
	 */
	private static function call_wp_ai_client( $system_prompt, $user_prompt ) {
		if ( ! self::is_wp_ai_client_available() ) {
			return new WP_Error(
				'wp_ai_unavailable',
				__( 'WordPress AI Client requires WordPress 7.0 or newer. Please update WordPress or switch to Direct API Connection in Graphso Settings.', 'graphso' )
			);
		}

		if ( ! wp_supports_ai() ) {
			return new WP_Error(
				'wp_ai_disabled',
				__( 'AI support is disabled on this WordPress site. Enable AI Connectors or switch to Direct API Connection in Graphso Settings.', 'graphso' )
			);
		}

		try {
			$builder = self::build_wp_ai_prompt( $system_prompt, $user_prompt, true );
			if ( is_wp_error( $builder ) ) {
				return $builder;
			}

			$raw_text = $builder->generate_text();

			// Only retry without strict schema if the connector specifically rejected the JSON schema.
			if ( is_wp_error( $raw_text ) && self::is_schema_unsupported_error( $raw_text ) ) {
				$fallback_builder = self::build_wp_ai_prompt( $system_prompt, $user_prompt, false );
				if ( ! is_wp_error( $fallback_builder ) ) {
					$raw_text = $fallback_builder->generate_text();
				}
			}
		} catch ( \Throwable $e ) {
			return new WP_Error( 'wp_ai_exception', $e->getMessage() );
		}

		if ( is_wp_error( $raw_text ) ) {
			return $raw_text;
		}

		if ( ! is_string( $raw_text ) || '' === trim( $raw_text ) ) {
			return new WP_Error( 'empty_response', __( 'AI returned an empty response.', 'graphso' ) );
		}

		return self::parse_and_sanitize_response( $raw_text );
	}

	/**
	 * Generate structured card summary for a given text/post.
	 *
	 * @param string $title Post title.
	 * @param string $content Post content text.
	 * @param string $locale Optional language code.
	 * @return array|WP_Error
	 */
	public static function generate_card_data( $title, $content, $locale = '' ) {
		$options         = Graphso_Settings::get_options();
		$connection_mode = isset( $options['ai_connection_mode'] ) ? $options['ai_connection_mode'] : 'direct';
		$provider        = isset( $options['ai_provider'] ) && in_array( $options['ai_provider'], Graphso_Settings::get_allowed_providers(), true )
			? $options['ai_provider']
			: 'gemini';

		if ( empty( $locale ) ) {
			$locale = Graphso_i18n::get_locale();
		}

		// Normalize HTML entities and whitespace so AI receives crystal-clear text
		$clean_title   = html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$clean_content = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$clean_content = preg_replace( '/\s+/u', ' ', trim( $clean_content ) );

		$words = explode( ' ', $clean_content );
		if ( count( $words ) > 900 ) {
			$clean_content = implode( ' ', array_slice( $words, 0, 900 ) );
		}

		// Detect actual language from article text (with fallback to locale)
		$lang_info = self::detect_content_language( $clean_title, $clean_content, $locale );

		$word_limit = isset( $options['summary_word_limit'] ) ? absint( $options['summary_word_limit'] ) : 30;
		if ( $word_limit < 15 || $word_limit > 60 ) {
			$word_limit = 30;
		}
		$tone = isset( $options['summary_tone'] ) && in_array( $options['summary_tone'], Graphso_Settings::get_allowed_tones(), true )
			? $options['summary_tone']
			: 'journalistic';

		$prompts        = self::build_prompts( $lang_info, $word_limit, $tone, $clean_title, $clean_content );
		$system_prompt  = $prompts['system'];
		$user_prompt    = $prompts['user'];

		// Primary (Recommended): WordPress 7.0+ Core AI Client.
		if ( 'wp_ai_client' === $connection_mode ) {
			return self::call_wp_ai_client( $system_prompt, $user_prompt );
		}

		// Alternative / Legacy fallback: Direct API provider connection.
		if ( 'gemini' === $provider ) {
			return self::call_gemini( $system_prompt, $user_prompt, $options, $lang_info );
		} elseif ( 'openrouter' === $provider ) {
			return self::call_openrouter( $system_prompt, $user_prompt, $options, $lang_info );
		} else {
			return self::call_openai( $system_prompt, $user_prompt, $options, $lang_info );
		}
	}

	/**
	 * Extract clean assistant message content from OpenRouter JSON response.
	 * Strictly ignores internal `reasoning` tokens so English thinking steps never leak into cards.
	 *
	 * @param array $json
	 * @return string
	 */
	private static function extract_openrouter_content( $json ) {
		$raw_text = '';
		if ( ! empty( $json['choices'][0]['message']['content'] ) ) {
			if ( is_string( $json['choices'][0]['message']['content'] ) ) {
				$raw_text = $json['choices'][0]['message']['content'];
			} elseif ( is_array( $json['choices'][0]['message']['content'] ) ) {
				foreach ( $json['choices'][0]['message']['content'] as $part ) {
					if ( isset( $part['text'] ) ) {
						$raw_text .= $part['text'];
					}
				}
			}
		} elseif ( ! empty( $json['choices'][0]['text'] ) && is_string( $json['choices'][0]['text'] ) ) {
			$raw_text = $json['choices'][0]['text'];
		}

		// Strip <think>...</think> blocks if any model includes inline thinking tags
		$raw_text = preg_replace( '/<think>[\s\S]*?<\/think>/iu', '', (string) $raw_text );
		return trim( $raw_text );
	}

	/**
	 * Call OpenRouter API with Smart Multi-Model Fallback & First-Try Language Guard.
	 *
	 * @param string $system_prompt
	 * @param string $user_prompt
	 * @param array  $options
	 * @param array  $lang_info
	 * @return array|WP_Error
	 */
	private static function call_openrouter( $system_prompt, $user_prompt, $options, $lang_info = array() ) {
		$api_key = ! empty( $options['openrouter_api_key'] ) ? $options['openrouter_api_key'] : '';

		if ( empty( $api_key ) ) {
			return new WP_Error( 'missing_api_key', __( 'OpenRouter API key is not configured in Graphso settings. Please enter your API key.', 'graphso' ) );
		}

		$configured_model = ! empty( $options['openrouter_model'] )
			? Graphso_Settings::sanitize_openrouter_model( $options['openrouter_model'] )
			: 'openrouter/free';

		// Build prioritized model chain:
		// If user selected 'openrouter/free' and content is Persian/RTL, prioritize top multilingual free models first
		// so the very first click produces fluent Persian instead of routing to an English-only tiny model.
		$model_candidates = array();
		if ( 'openrouter/free' === $configured_model && ! empty( $lang_info['is_rtl_script'] ) ) {
			$model_candidates = array(
				'google/gemma-4-26b-a4b-it:free',
				'qwen/qwen3.8-27b:free',
				'openrouter/free',
			);
		} else {
			$model_candidates = array(
				$configured_model,
				'google/gemma-4-26b-a4b-it:free',
				'qwen/qwen3.8-27b:free',
				'openrouter/free',
			);
		}
		$model_candidates = array_values( array_unique( $model_candidates ) );

		$endpoint   = 'https://openrouter.ai/api/v1/chat/completions';
		$site_url   = home_url();
		$site_title = function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : 'Graphso';

		$last_error  = null;
		$best_parsed = null;

		foreach ( $model_candidates as $candidate_model ) {
			$body = array(
				'model'       => $candidate_model,
				'temperature' => 0.25,
				'max_tokens'  => 1400,
				'messages'    => array(
					array( 'role' => 'system', 'content' => $system_prompt ),
					array( 'role' => 'user', 'content' => $user_prompt ),
				),
			);

			$response = wp_remote_post(
				$endpoint,
				array(
					'timeout' => 45,
					'headers' => array(
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $api_key,
						'HTTP-Referer'  => esc_url( $site_url ),
						'X-Title'       => sanitize_text_field( $site_title ),
					),
					'body'    => wp_json_encode( $body ),
				)
			);

			if ( is_wp_error( $response ) ) {
				$last_error = $response;
				continue;
			}

			$code          = wp_remote_retrieve_response_code( $response );
			$response_body = wp_remote_retrieve_body( $response );

			if ( 200 !== $code ) {
				/* translators: 1: HTTP status code, 2: API response body */
				$last_error = new WP_Error( 'api_error', sprintf( __( 'OpenRouter returned HTTP %1$d: %2$s', 'graphso' ), $code, $response_body ) );
				continue;
			}

			$json = json_decode( $response_body, true );
			if ( isset( $json['error'] ) ) {
				$err_msg = is_array( $json['error'] ) && isset( $json['error']['message'] )
					? $json['error']['message']
					: wp_json_encode( $json['error'] );
				/* translators: %s: error message */
				$last_error = new WP_Error( 'openrouter_error', sprintf( __( 'OpenRouter error: %s', 'graphso' ), $err_msg ) );
				continue;
			}

			$raw_text = self::extract_openrouter_content( $json );
			if ( empty( $raw_text ) ) {
				continue;
			}

			$parsed = self::parse_and_sanitize_response( $raw_text );
			if ( ! is_wp_error( $parsed ) && ! empty( $parsed['headline'] ) ) {
				$best_parsed = $parsed;
				// Verify language purity (e.g. no English gibberish on Persian posts)
				if ( self::is_valid_language_output( $parsed, $lang_info ) ) {
					return $parsed;
				}
			}
		}

		if ( ! empty( $best_parsed ) ) {
			return $best_parsed;
		}

		if ( is_wp_error( $last_error ) ) {
			return $last_error;
		}

		return new WP_Error( 'empty_response', __( 'OpenRouter returned an empty response. Please try again or select Google Gemini / another model in Graphso Settings.', 'graphso' ) );
	}

	/**
	 * Call Google Gemini API.
	 *
	 * @param string $system_prompt
	 * @param string $user_prompt
	 * @param array  $options
	 * @return array|WP_Error
	 */
	private static function call_gemini( $system_prompt, $user_prompt, $options ) {
		$api_key = ! empty( $options['gemini_api_key'] ) ? $options['gemini_api_key'] : '';

		if ( empty( $api_key ) ) {
			return new WP_Error( 'missing_api_key', __( 'Gemini API key is not configured in Graphso settings. Please enter your API key.', 'graphso' ) );
		}

		$gemini_model = ! empty( $options['gemini_model'] )
			? Graphso_Settings::sanitize_ai_model( $options['gemini_model'], 'gemini-2.5-flash' )
			: 'gemini-2.5-flash';
		$endpoint     = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $gemini_model ) . ':generateContent?key=' . rawurlencode( $api_key );

		$body = array(
			'contents' => array(
				array(
					'role'  => 'user',
					'parts' => array(
						array( 'text' => $system_prompt . "\n\n" . $user_prompt ),
					),
				),
			),
			'generationConfig' => array(
				'temperature'     => 0.3,
				'responseMimeType'=> 'application/json',
				'maxOutputTokens' => 800,
			),
		);

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 60,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );

		if ( 200 !== $code ) {
			/* translators: 1: HTTP status code, 2: API response body */
			return new WP_Error( 'api_error', sprintf( __( 'Gemini API returned HTTP %1$d: %2$s', 'graphso' ), $code, $response_body ) );
		}

		$json = json_decode( $response_body, true );
		$raw_text = isset( $json['candidates'][0]['content']['parts'][0]['text'] ) ? $json['candidates'][0]['content']['parts'][0]['text'] : '';

		if ( empty( $raw_text ) ) {
			return new WP_Error( 'empty_response', __( 'AI returned an empty response.', 'graphso' ) );
		}

		return self::parse_and_sanitize_response( $raw_text );
	}

	/**
	 * Call OpenAI API.
	 *
	 * @param string $system_prompt
	 * @param string $user_prompt
	 * @param array  $options
	 * @return array|WP_Error
	 */
	private static function call_openai( $system_prompt, $user_prompt, $options ) {
		$api_key = $options['openai_api_key'];

		if ( empty( $api_key ) ) {
			return new WP_Error( 'missing_api_key', __( 'OpenAI API key is not configured in Graphso settings.', 'graphso' ) );
		}

		$openai_model = ! empty( $options['openai_model'] )
			? Graphso_Settings::sanitize_ai_model( $options['openai_model'], 'gpt-4o-mini' )
			: 'gpt-4o-mini';
		$endpoint     = 'https://api.openai.com/v1/chat/completions';

		$body = array(
			'model'       => $openai_model,
			'temperature' => 0.3,
			'max_tokens'  => 1500,
			'messages'    => array(
				array( 'role' => 'system', 'content' => $system_prompt ),
				array( 'role' => 'user', 'content' => $user_prompt ),
			),
			'response_format' => array( 'type' => 'json_object' ),
		);

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 60,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );

		if ( 200 !== $code ) {
			/* translators: 1: HTTP status code, 2: API response body */
			return new WP_Error( 'api_error', sprintf( __( 'OpenAI returned HTTP %1$d: %2$s', 'graphso' ), $code, $response_body ) );
		}

		$json = json_decode( $response_body, true );
		$raw_text = isset( $json['choices'][0]['message']['content'] ) ? $json['choices'][0]['message']['content'] : '';

		if ( empty( $raw_text ) ) {
			return new WP_Error( 'empty_response', __( 'OpenAI returned an empty response.', 'graphso' ) );
		}

		return self::parse_and_sanitize_response( $raw_text );
	}

	/**
	 * Robustly parse AI output and convert to sanitized card data.
	 * Multi-stage parser handles standard JSON, unescaped quotes, truncated output, and natural text.
	 *
	 * @param string $raw_text
	 * @return array|WP_Error
	 */
	private static function parse_and_sanitize_response( $raw_text ) {
		$raw_text = trim( (string) $raw_text );

		if ( empty( $raw_text ) ) {
			return new WP_Error( 'empty_response', __( 'AI returned an empty response.', 'graphso' ) );
		}

		// Stage 1: Strip markdown code block wrapper if present
		$cleaned = preg_replace( '/^```(?:json)?\s*/i', '', $raw_text );
		$cleaned = preg_replace( '/\s*```$/', '', $cleaned );
		$cleaned = trim( $cleaned );

		// Stage 2: Direct json_decode
		$parsed = json_decode( $cleaned, true );

		// Stage 3: Extract outermost { ... }
		if ( ! is_array( $parsed ) && preg_match( '/\{[\s\S]*\}/', $cleaned, $matches ) ) {
			$candidate = $matches[0];
			$parsed = json_decode( $candidate, true );

			// If failed, try stripping trailing commas
			if ( ! is_array( $parsed ) ) {
				$candidate_clean = preg_replace( '/,\s*([\}\]])/', '$1', $candidate );
				$parsed = json_decode( $candidate_clean, true );
			}
		}

		// Stage 4: Regex-based field extraction (handles unescaped internal quotes and truncated JSON!)
		if ( ! is_array( $parsed ) || empty( $parsed['headline'] ) ) {
			$extracted_headline = '';
			$extracted_summary  = '';

			// Extract headline
			if ( preg_match( '/["\']headline["\']\s*:\s*["\']([\s\S]*?)["\']\s*(?:,|\n|\})/u', $raw_text, $m_head ) ) {
				$extracted_headline = trim( $m_head[1] );
			}

			// Extract summary
			if ( preg_match( '/["\']summary["\']\s*:\s*["\']([\s\S]*?)["\']\s*(?:,|\n|\})/u', $raw_text, $m_sum ) ) {
				$extracted_summary = trim( $m_sum[1] );
			}

			// If truncated (e.g. summary was cut without closing quote before max_tokens)
			if ( empty( $extracted_summary ) && preg_match( '/["\']summary["\']\s*:\s*["\']([\s\S]*)$/u', $raw_text, $m_sum_trunc ) ) {
				$extracted_summary = trim( $m_sum_trunc[1], " \t\n\r\0\x0B\"'}" );
			}

			if ( ! empty( $extracted_headline ) || ! empty( $extracted_summary ) ) {
				$extracted_img_prompt = '';
				if ( preg_match( '/["\']image_prompt["\']\s*:\s*["\']([\s\S]*?)["\']\s*(?:,|\n|\})/u', $raw_text, $m_img ) ) {
					$extracted_img_prompt = trim( $m_img[1] );
				}
				$parsed = array(
					'headline'     => $extracted_headline,
					'summary'      => $extracted_summary,
					'image_prompt' => $extracted_img_prompt,
				);
			}
		}

		// Stage 5: Intelligent plain text parser if model didn't use JSON keys at all
		if ( ! is_array( $parsed ) || ( empty( $parsed['headline'] ) && empty( $parsed['summary'] ) ) ) {
			$text_lines = array_filter( array_map( 'trim', explode( "\n", $cleaned ) ) );
			$clean_lines = array();
			foreach ( $text_lines as $line ) {
				$line = trim( $line, "{}[]\"," );
				$line = preg_replace( '/^["\']?(?:headline|summary|title|bullets|image_prompt|focal_crop)["\']?\s*:\s*["\']?/iu', '', $line );
				$line = trim( $line, " \"'," );
				if ( ! empty( $line ) ) {
					$clean_lines[] = $line;
				}
			}

			if ( ! empty( $clean_lines ) ) {
				$parsed = array(
					'headline' => array_shift( $clean_lines ),
					'summary'  => implode( ' ', $clean_lines ),
				);
			}
		}

		// Ensure we always have an array with sanitized data
		if ( ! is_array( $parsed ) ) {
			$parsed = array(
				'headline' => '',
				'summary'  => '',
			);
		}

		return self::sanitize_card_data( $parsed );
	}

	/**
	 * Sanitize and validate extracted card data.
	 *
	 * @param array $data
	 * @return array
	 */
	public static function sanitize_card_data( $data ) {
		$headline = isset( $data['headline'] ) ? sanitize_text_field( $data['headline'] ) : '';
		
		$summary = '';
		if ( isset( $data['summary'] ) ) {
			$summary = sanitize_textarea_field( $data['summary'] );
		}

		$bullets = array();
		if ( isset( $data['bullets'] ) && is_array( $data['bullets'] ) ) {
			foreach ( $data['bullets'] as $b ) {
				$clean_b = sanitize_text_field( $b );
				if ( ! empty( $clean_b ) ) {
					$bullets[] = $clean_b;
				}
			}
		}

		// Fallback sync between summary and bullets
		if ( empty( $summary ) && ! empty( $bullets ) ) {
			$summary = implode( ' ', $bullets );
		}

		// Enforce configured word limit using sentence-safe trimming so sentences are NEVER cut mid-way
		$options    = Graphso_Settings::get_options();
		$word_limit = isset( $options['summary_word_limit'] ) ? absint( $options['summary_word_limit'] ) : 30;
		if ( $word_limit >= 15 && ! empty( $summary ) ) {
			$words = preg_split( '/\s+/u', trim( $summary ) );
			if ( is_array( $words ) && count( $words ) > ( $word_limit + 18 ) ) {
				// Split into sentences by Persian/Latin full stops
				$sentences = preg_split( '/(?<=[.؟!।])\s+/u', trim( $summary ) );
				if ( is_array( $sentences ) && count( $sentences ) > 1 ) {
					$accumulated = '';
					foreach ( $sentences as $sentence ) {
						$candidate = empty( $accumulated ) ? $sentence : $accumulated . ' ' . $sentence;
						$cand_words = preg_split( '/\s+/u', $candidate );
						if ( count( $cand_words ) <= ( $word_limit + 14 ) || empty( $accumulated ) ) {
							$accumulated = $candidate;
						} else {
							break;
						}
					}
					if ( ! empty( $accumulated ) ) {
						$summary = $accumulated;
					}
				}
			}
		}

		if ( empty( $bullets ) && ! empty( $summary ) ) {
			$lines = array_filter( array_map( 'trim', explode( "\n", $summary ) ) );
			$bullets = ! empty( $lines ) ? array_values( $lines ) : array( $summary );
		}

		$image_prompt      = isset( $data['image_prompt'] ) ? sanitize_text_field( $data['image_prompt'] ) : '';
		$focal_crop        = isset( $data['focal_crop'] ) && in_array( $data['focal_crop'], array( 'center', 'top' ), true ) ? $data['focal_crop'] : 'center';

		return array(
			'headline'          => $headline,
			'summary'           => $summary,
			'bullets'           => $bullets,
			'image_prompt'      => $image_prompt,
			'focal_crop'        => $focal_crop,
			'quote'             => isset( $data['quote'] ) ? sanitize_text_field( $data['quote'] ) : '',
			'read_time'         => isset( $data['read_time'] ) ? sanitize_text_field( $data['read_time'] ) : '',
			'category_tag'      => isset( $data['category_tag'] ) ? sanitize_text_field( $data['category_tag'] ) : '',
		);
	}

	/**
	 * Compute the generation lock TTL in seconds to safely cover the maximum real duration
	 * of the configured AI provider (including OpenRouter multi-model sequential fallback
	 * and optional image sideloading/processing).
	 *
	 * @param string $provider Optional AI provider slug.
	 * @return int Lock TTL in seconds.
	 */
	public static function get_generation_lock_ttl( $provider = '' ) {
		if ( empty( $provider ) ) {
			$options = Graphso_Settings::get_options();
			if ( isset( $options['ai_connection_mode'] ) && 'wp_ai_client' === $options['ai_connection_mode'] ) {
				return 120;
			}
			$provider = isset( $options['ai_provider'] ) ? $options['ai_provider'] : 'gemini';
		}

		if ( 'wp_ai_client' === $provider ) {
			return 120;
		}

		// OpenRouter can try up to 4 candidate models sequentially (4 x 45s = 180s) plus processing/media buffer.
		if ( 'openrouter' === $provider ) {
			return 240;
		}

		// Gemini and OpenAI perform a single 60s request plus processing/media buffer.
		return 120;
	}

	/**
	 * Generation Lock: Atomically prevent duplicate/concurrent AI generation requests (double-clicks,
	 * simultaneous tabs, parallel cron workers, retries) from consuming extra API quota or overwriting in-flight generation.
	 *
	 * @param int $post_id
	 * @param int $ttl_seconds Lock expiration in seconds (0 = automatic based on active AI provider max duration).
	 * @return true|WP_Error
	 */
	public static function acquire_generation_lock( $post_id, $ttl_seconds = 0 ) {
		global $wpdb;

		$lock_key    = self::get_generation_lock_key( $post_id );
		$ttl_seconds = absint( $ttl_seconds );
		if ( $ttl_seconds <= 0 ) {
			$ttl_seconds = self::get_generation_lock_ttl();
		}
		$now         = time();
		$token       = self::generate_lock_token();
		$new_value   = wp_json_encode(
			array(
				'token'      => $token,
				'expires_at' => $now + $ttl_seconds,
			)
		);
		if ( ! is_string( $new_value ) || '' === $new_value ) {
			$new_value = $token . '|' . ( $now + $ttl_seconds );
		}

		// Primary atomic lock store: WordPress MySQL `$wpdb->options` (bypasses Redis/Memcached object-cache
		// limitations where wp_cache_* lacks atomic compare-and-delete across drop-ins).
		// Works atomically across single-node and multi-worker sites even when external object cache is active.
		if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) ) {
			$option_name = '_' . $lock_key;

			for ( $attempt = 0; $attempt < 3; $attempt++ ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$inserted = $wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
						$option_name,
						$new_value
					)
				);

				if ( 1 === (int) $inserted ) {
					self::$active_lock_tokens[ $lock_key ] = $new_value;
					return true;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$existing_raw = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
						$option_name
					)
				);

				if ( null === $existing_raw ) {
					// Lock was just released between INSERT IGNORE and SELECT; retry loop.
					continue;
				}

				$expires_at = self::extract_lock_expiry( $existing_raw );
				if ( $expires_at > $now ) {
					return self::build_generation_lock_error();
				}

				// Expired lock: atomic Compare-And-Swap so only one worker takes ownership.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$swapped = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
						$new_value,
						$option_name,
						(string) $existing_raw
					)
				);

				if ( 1 === (int) $swapped ) {
					self::$active_lock_tokens[ $lock_key ] = $new_value;
					return true;
				}
			}

			return self::build_generation_lock_error();
		}

		// DB-less defensive fallback: use wp_cache_add (and atomic CAS takeover if supported), never unsafe two-step delete.
		if ( function_exists( 'wp_cache_add' ) ) {
			if ( wp_cache_add( $lock_key, $new_value, 'graphso_locks', $ttl_seconds ) ) {
				self::$active_lock_tokens[ $lock_key ] = $new_value;
				return true;
			}
			if ( function_exists( 'wp_cache_get_with_cas' ) && function_exists( 'wp_cache_cas' ) ) {
				$cas_token    = null;
				$existing_raw = wp_cache_get_with_cas( $lock_key, 'graphso_locks', $cas_token );
				$expires_at   = self::extract_lock_expiry( $existing_raw );
				if ( $expires_at <= $now && null !== $cas_token && wp_cache_cas( $cas_token, $lock_key, $new_value, 'graphso_locks', $ttl_seconds ) ) {
					self::$active_lock_tokens[ $lock_key ] = $new_value;
					return true;
				}
			}
			return self::build_generation_lock_error();
		}

		return self::build_generation_lock_error();
	}

	/**
	 * Release the Generation Lock after AI request completes or fails.
	 * Uses single-statement atomic compare-and-delete (`DELETE ... WHERE option_value = %s`) so an
	 * expired/slow worker can never delete another worker's active lock.
	 *
	 * @param int $post_id
	 */
	public static function release_generation_lock( $post_id ) {
		global $wpdb;

		$lock_key = self::get_generation_lock_key( $post_id );
		if ( empty( self::$active_lock_tokens[ $lock_key ] ) ) {
			return;
		}

		$owned_value = self::$active_lock_tokens[ $lock_key ];
		unset( self::$active_lock_tokens[ $lock_key ] );

		if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) ) {
			$option_name = '_' . $lock_key;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
					$option_name,
					$owned_value
				)
			);
			return;
		}

		// In DB-less cache-only environments, only release if an atomic CAS primitive exists (mark released with 1s TTL);
		// never perform non-atomic wp_cache_get() followed by wp_cache_delete().
		if ( function_exists( 'wp_cache_get_with_cas' ) && function_exists( 'wp_cache_cas' ) ) {
			$cas_token = null;
			$current   = wp_cache_get_with_cas( $lock_key, 'graphso_locks', $cas_token );
			if ( $current === $owned_value && null !== $cas_token ) {
				wp_cache_cas( $cas_token, $lock_key, wp_json_encode( array( 'token' => 'released', 'expires_at' => 0 ) ), 'graphso_locks', 1 );
			}
		}
	}

	/**
	 * Generate a unique lock ownership token.
	 *
	 * @return string
	 */
	private static function generate_lock_token() {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}
		if ( function_exists( 'random_bytes' ) ) {
			try {
				return bin2hex( random_bytes( 16 ) );
			} catch ( Exception $e ) {
				// Fallback below.
			}
		}
		return uniqid( 'lock_', true ) . '_' . wp_rand( 100000, 999999 );
	}

	/**
	 * Extract numeric expiration timestamp from a stored lock payload.
	 *
	 * @param mixed $raw_value
	 * @return int
	 */
	private static function extract_lock_expiry( $raw_value ) {
		if ( is_string( $raw_value ) && '' !== $raw_value ) {
			$decoded = json_decode( $raw_value, true );
			if ( is_array( $decoded ) && isset( $decoded['expires_at'] ) ) {
				return (int) $decoded['expires_at'];
			}
			if ( false !== strpos( $raw_value, '|' ) ) {
				$parts = explode( '|', $raw_value );
				return (int) end( $parts );
			}
		}
		if ( is_numeric( $raw_value ) ) {
			return (int) $raw_value;
		}
		return 0;
	}

	/**
	 * Build localized WP_Error when a post generation lock is currently held.
	 *
	 * @return WP_Error
	 */
	private static function build_generation_lock_error() {
		$is_rtl = Graphso_i18n::is_rtl();
		return new WP_Error(
			'generation_locked',
			$is_rtl
				? 'یک درخواست تولید کارت برای این نوشته در حال انجام است. لطفاً چند ثانیه صبر کنید تا فرآیند تکمیل شود.'
				: __( 'A card generation request is already in progress for this post. Please wait a few seconds.', 'graphso' )
		);
	}

	/**
	 * Build deterministic lock key per post (or per current user if unsaved post_id = 0).
	 *
	 * @param int $post_id
	 * @return string
	 */
	private static function get_generation_lock_key( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id > 0 ) {
			return 'graphso_gen_lock_post_' . $post_id;
		}
		$user_id = function_exists( 'get_current_user_id' ) ? absint( get_current_user_id() ) : 0;
		return 'graphso_gen_lock_user_' . $user_id;
	}

	/**
	 * Smart Image Resolver & Cropper for Card Templates (uses Post Featured Image):
	 *
	 * @param int    $post_id
	 * @param string $aspect_ratio '1:1'
	 * @param array  $card_data
	 * @return string Image URL ready for template slot.
	 */
	public static function resolve_card_image( $post_id, $aspect_ratio = '1:1', $card_data = array() ) {
		$slot_size_name = 'graphso_slot_square';
		$card_size_name = 'graphso_card_square';
		$target_w       = 952;
		$target_h       = 420;
		$card_w         = 1080;
		$card_h         = 1080;

		// Post has a WordPress Featured Image -> Crop & resize to exact template slot and card aspect ratio
		if ( $post_id && has_post_thumbnail( $post_id ) ) {
			$thumb_id = get_post_thumbnail_id( $post_id );
			if ( $thumb_id ) {
				$meta = wp_get_attachment_metadata( $thumb_id );
				if ( empty( $meta['sizes'][ $slot_size_name ] ) || empty( $meta['sizes'][ $card_size_name ] ) ) {
					$file_path = get_attached_file( $thumb_id );
					if ( $file_path && file_exists( $file_path ) && function_exists( 'wp_get_image_editor' ) ) {
						$focal = ! empty( $card_data['focal_crop'] ) && 'top' === $card_data['focal_crop']
							? array( 'center', 'top' )
							: array( 'center', 'center' );

						$editor = wp_get_image_editor( $file_path );
						if ( ! is_wp_error( $editor ) ) {
							$resized_slot = $editor->make_subsize(
								array(
									'width'  => $target_w,
									'height' => $target_h,
									'crop'   => $focal,
								)
							);
							if ( ! is_wp_error( $resized_slot ) && is_array( $meta ) ) {
								$meta['sizes'][ $slot_size_name ] = $resized_slot;
							}
						}

						$editor_card = wp_get_image_editor( $file_path );
						if ( ! is_wp_error( $editor_card ) ) {
							$resized_card = $editor_card->make_subsize(
								array(
									'width'  => $card_w,
									'height' => $card_h,
									'crop'   => $focal,
								)
							);
							if ( ! is_wp_error( $resized_card ) && is_array( $meta ) ) {
								$meta['sizes'][ $card_size_name ] = $resized_card;
							}
						}

						if ( is_array( $meta ) ) {
							wp_update_attachment_metadata( $thumb_id, $meta );
						}
					}
				}

				$img_src = wp_get_attachment_image_src( $thumb_id, $slot_size_name );
				if ( ! empty( $img_src[0] ) ) {
					return $img_src[0];
				}
				$card_src = wp_get_attachment_image_src( $thumb_id, $card_size_name );
				if ( ! empty( $card_src[0] ) ) {
					return $card_src[0];
				}
				$fallback_src = get_the_post_thumbnail_url( $post_id, 'large' );
				if ( ! empty( $fallback_src ) ) {
					return $fallback_src;
				}
			}
		}

		return '';
	}

	/**
	 * Fast lightweight connection test to validate provider & API key.
	 *
	 * @param string $provider
	 * @param string $api_key
	 * @param string $model
	 * @return true|WP_Error
	 */
	public static function test_ai_connection( $provider, $api_key, $model = '' ) {
		if ( empty( $api_key ) ) {
			return new WP_Error( 'empty_key', __( 'API key cannot be empty.', 'graphso' ) );
		}

		$provider = in_array( $provider, Graphso_Settings::get_allowed_providers(), true ) ? $provider : 'gemini';

		if ( 'openrouter' === $provider ) {
			$model    = Graphso_Settings::sanitize_openrouter_model( $model );
			$endpoint = 'https://openrouter.ai/api/v1/chat/completions';
			$body = array(
				'model'       => $model,
				'messages'    => array(
					array( 'role' => 'user', 'content' => 'Ping. Respond with word OK.' ),
				),
				'max_tokens'  => 10,
			);
			$res = wp_remote_post(
				$endpoint,
				array(
					'timeout' => 15,
					'headers' => array(
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $api_key,
						'HTTP-Referer'  => home_url(),
						'X-Title'       => get_bloginfo( 'name' ),
					),
					'body'    => wp_json_encode( $body ),
				)
			);
		} elseif ( 'gemini' === $provider ) {
			$gemini_model = Graphso_Settings::sanitize_ai_model( $model, 'gemini-2.5-flash' );
			$endpoint     = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $gemini_model ) . ':generateContent?key=' . rawurlencode( $api_key );
			$body = array(
				'contents' => array(
					array(
						'role'  => 'user',
						'parts' => array( array( 'text' => 'Ping. Respond with OK.' ) ),
					),
				),
				'generationConfig' => array( 'maxOutputTokens' => 10 ),
			);
			$res = wp_remote_post(
				$endpoint,
				array(
					'timeout' => 15,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( $body ),
				)
			);
		} else {
			// OpenAI
			$openai_model = Graphso_Settings::sanitize_ai_model( $model, 'gpt-4o-mini' );
			$endpoint     = 'https://api.openai.com/v1/chat/completions';
			$body = array(
				'model'      => $openai_model,
				'messages'   => array(
					array( 'role' => 'user', 'content' => 'Ping. Respond with OK.' ),
				),
				'max_tokens' => 10,
			);
			$res = wp_remote_post(
				$endpoint,
				array(
					'timeout' => 15,
					'headers' => array(
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $api_key,
					),
					'body'    => wp_json_encode( $body ),
				)
			);
		}

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code = wp_remote_retrieve_response_code( $res );
		$body_str = wp_remote_retrieve_body( $res );

		if ( 200 !== $code ) {
			$parsed = json_decode( $body_str, true );
			$err_msg = isset( $parsed['error']['message'] ) ? $parsed['error']['message'] : ( 'HTTP ' . $code );
			/* translators: 1: HTTP status code, 2: error message */
			return new WP_Error( 'api_fail', sprintf( __( 'Connection failed (%1$s): %2$s', 'graphso' ), $code, $err_msg ) );
		}

		return true;
	}

	/**
	 * Test connectivity using WordPress 7.0+ Core AI Client.
	 *
	 * @return true|WP_Error
	 */
	public static function test_wp_ai_client_connection() {
		if ( ! self::is_wp_ai_client_available() ) {
			return new WP_Error(
				'wp_ai_unavailable',
				__( 'WordPress AI Client requires WordPress 7.0 or newer.', 'graphso' )
			);
		}

		if ( ! wp_supports_ai() ) {
			return new WP_Error(
				'wp_ai_disabled',
				__( 'AI support is disabled on this WordPress site.', 'graphso' )
			);
		}

		try {
			$builder = wp_ai_client_prompt( 'Ping. Respond with the word OK.' );
			if ( ! is_object( $builder ) ) {
				return new WP_Error( 'wp_ai_invalid_builder', __( 'WordPress AI Client returned an invalid prompt builder.', 'graphso' ) );
			}
			if ( method_exists( $builder, 'is_supported_for_text_generation' ) && ! $builder->is_supported_for_text_generation() ) {
				return new WP_Error(
					'wp_ai_no_connector',
					__( 'No text-capable AI connector is configured in WordPress Settings → Connectors.', 'graphso' )
				);
			}
			if ( method_exists( $builder, 'using_max_tokens' ) ) {
				$builder = $builder->using_max_tokens( 10 );
			}
			$response = $builder->generate_text();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'wp_ai_exception', $e->getMessage() );
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! is_string( $response ) || '' === trim( $response ) ) {
			return new WP_Error( 'empty_response', __( 'AI returned an empty response.', 'graphso' ) );
		}

		return true;
	}
}
