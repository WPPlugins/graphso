<?php
/**
 * Internationalization and RTL support helpers for Graphso.
 *
 * @package Graphso
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Graphso_i18n
 */
class Graphso_i18n {

	/**
	 * Check if current WordPress environment is RTL.
	 *
	 * @return bool
	 */
	public static function is_rtl() {
		return function_exists( 'is_rtl' ) ? is_rtl() : false;
	}

	/**
	 * Get current site locale or language code.
	 *
	 * @return string
	 */
	public static function get_locale() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : ( function_exists( 'get_locale' ) ? get_locale() : 'en_US' );
		return $locale ? $locale : 'en_US';
	}

	/**
	 * Check if current language is Persian or Arabic.
	 *
	 * @return bool
	 */
	public static function is_persian_or_arabic() {
		$locale = strtolower( self::get_locale() );
		return ( 0 === strpos( $locale, 'fa' ) || 0 === strpos( $locale, 'ar' ) );
	}

	/**
	 * Safe UTF-8 character length without mandatory dependency on the PHP `mbstring` extension.
	 *
	 * @param string $str
	 * @return int
	 */
	public static function utf8_strlen( $str ) {
		$str = (string) $str;
		if ( '' === $str ) {
			return 0;
		}
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $str, 'UTF-8' );
		}
		if ( function_exists( 'iconv_strlen' ) ) {
			$len = iconv_strlen( $str, 'UTF-8' );
			if ( false !== $len ) {
				return (int) $len;
			}
		}
		$count = preg_match_all( '/./us', $str, $matches );
		if ( false !== $count ) {
			return (int) $count;
		}
		// Pure UTF-8 byte-sequence counting fallback (counts non-continuation bytes)
		$byte_len = strlen( $str );
		$chars    = 0;
		for ( $i = 0; $i < $byte_len; $i++ ) {
			if ( ( ord( $str[ $i ] ) & 0xC0 ) !== 0x80 ) {
				$chars++;
			}
		}
		return $chars;
	}

	/**
	 * Safe UTF-8 substring slicing without mandatory dependency on the PHP `mbstring` extension.
	 * Never slices mid-character or corrupts Persian/Arabic multi-byte sequences.
	 *
	 * @param string   $str
	 * @param int      $start
	 * @param int|null $length
	 * @return string
	 */
	public static function utf8_substr( $str, $start, $length = null ) {
		$str = (string) $str;
		if ( '' === $str ) {
			return '';
		}
		if ( function_exists( 'mb_substr' ) ) {
			return null === $length
				? (string) mb_substr( $str, (int) $start, null, 'UTF-8' )
				: (string) mb_substr( $str, (int) $start, (int) $length, 'UTF-8' );
		}
		// Use WordPress core _mb_substr() if loaded
		if ( function_exists( '_mb_substr' ) ) {
			return (string) _mb_substr( $str, (int) $start, $length, 'UTF-8' );
		}
		if ( function_exists( 'iconv_substr' ) ) {
			$sub = null === $length
				? iconv_substr( $str, (int) $start, self::utf8_strlen( $str ), 'UTF-8' )
				: iconv_substr( $str, (int) $start, (int) $length, 'UTF-8' );
			if ( false !== $sub ) {
				return (string) $sub;
			}
		}
		// Pure PCRE UTF-8 codepoint slicing (never breaks Persian/UTF-8 characters)
		$chars = preg_split( '//u', $str, -1, PREG_SPLIT_NO_EMPTY );
		if ( is_array( $chars ) ) {
			$slice = null === $length
				? array_slice( $chars, (int) $start )
				: array_slice( $chars, (int) $start, (int) $length );
			return implode( '', $slice );
		}
		return $str;
	}
}
