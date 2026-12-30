<?php
/**
 * Pre-designed Card Themes & Styles Registry.
 *
 * @package Graphso
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Graphso_Templates
 */
class Graphso_Templates {

	/**
	 * Get list of available pre-designed visual design themes.
	 *
	 * @return array
	 */
	public static function get_all() {
		return array(
			'editorial' => array(
				'id'          => 'editorial',
				'name'        => __( 'Editorial Press', 'graphso' ),
				'description' => __( 'Authoritative press and journalistic design with deep royal navy background, cyan framing, and clean typography.', 'graphso' ),
				'badge'       => 'EDITORIAL',
				'accent'      => '#38bdf8',
				'bg'          => '#0f2759',
			),
			'clean_minimal' => array(
				'id'          => 'clean_minimal',
				'name'        => __( 'Clean Minimal', 'graphso' ),
				'description' => __( 'Modern emerald green design with sharp contrast, subtle borders, and minimal distraction.', 'graphso' ),
				'badge'       => 'MINIMAL',
				'accent'      => '#10b981',
				'bg'          => '#064e3b',
			),
		);
	}

	/**
	 * Get array of valid template IDs.
	 *
	 * @return array
	 */
	public static function get_valid_ids() {
		return array( 'editorial', 'clean_minimal' );
	}

	/**
	 * Get single template by ID.
	 *
	 * @param string $template_id
	 * @return array
	 */
	public static function get( $template_id ) {
		$templates = self::get_all();
		return isset( $templates[ $template_id ] ) ? $templates[ $template_id ] : $templates['editorial'];
	}
}
