<?php
/**
 * Frontend Interactive Visitor Widget & Social Sharing Suite.
 *
 * Displays the shareable AI visual news card at the bottom of posts
 * for site visitors to view, download as high-res PNG,
 * share the image natively on mobile, or share rich summaries to global social networks.
 *
 * @package Graphso
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Graphso_Frontend
 */
class Graphso_Frontend {

	/**
	 * Track rendered post IDs to prevent duplicate injection on page builders.
	 *
	 * @var array
	 */
	private static $rendered_posts = array();

	/**
	 * Init frontend hooks.
	 */
	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'append_card_to_content' ), 25 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_frontend_assets' ) );
		add_shortcode( 'graphso_card', array( __CLASS__, 'shortcode_card' ) );
		add_action( 'wp_ajax_graphso_proxy_image', array( __CLASS__, 'ajax_proxy_image' ) );
		add_action( 'wp_ajax_nopriv_graphso_proxy_image', array( __CLASS__, 'ajax_proxy_image' ) );
	}

	/**
	 * Maximum allowed byte size for proxied external images (1.5 MB).
	 * Enforced during HTTP streaming via `limit_response_size`, cURL progress callback, and Streams notifications.
	 */
	const PROXY_MAX_IMAGE_BYTES = 1572864;

	/**
	 * Maximum allowed manual redirect hops (each hop is independently validated against SSRF & DNS Rebinding).
	 */
	const PROXY_MAX_REDIRECT_HOPS = 2;

	/**
	 * Maximum concurrent outbound image proxy downloads per client IP.
	 */
	const PROXY_MAX_CONCURRENT_PER_IP = 3;

	/**
	 * Maximum concurrent outbound image proxy downloads globally across the site.
	 */
	const PROXY_MAX_CONCURRENT_GLOBAL = 12;

	/**
	 * Build a signed, SSRF-safe same-origin proxy URL for external/AI images so HTML5 Canvas export never fails due to CORS.
	 * Uses lightweight transient caching without cluttering the WordPress Media Library.
	 *
	 * @param string $img_url
	 * @return string
	 */
	public static function get_cors_safe_proxy_url( $img_url ) {
		if ( empty( $img_url ) || ! is_string( $img_url ) ) {
			return '';
		}
		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$img_host  = wp_parse_url( $img_url, PHP_URL_HOST );

		// Same-origin images do not need proxying
		if ( ! empty( $home_host ) && ! empty( $img_host ) && strtolower( $home_host ) === strtolower( $img_host ) ) {
			return $img_url;
		}

		// Do not generate proxy URLs for non-HTTP(S) schemes or SVG files
		$scheme = strtolower( (string) wp_parse_url( $img_url, PHP_URL_SCHEME ) );
		$path   = strtolower( (string) wp_parse_url( $img_url, PHP_URL_PATH ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || preg_match( '/\.svgz?$/i', $path ) ) {
			return '';
		}

		$sig = hash_hmac( 'sha256', $img_url, wp_salt( 'auth' ) );
		return add_query_arg(
			array(
				'action' => 'graphso_proxy_image',
				'url'    => $img_url,
				'sig'    => $sig,
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * Strictly validate that an IPv4 or IPv6 address is globally routable (public).
	 * Blocks:
	 * - Loopback (127.0.0.0/8, ::1)
	 * - Private networks (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, fc00::/7)
	 * - Link-local & Cloud Metadata (169.254.0.0/16, fe80::/10)
	 * - Carrier-Grade NAT (100.64.0.0/10)
	 * - Special/Reserved/Documentation/Multicast ranges
	 * - IPv4-mapped IPv6 addresses (::ffff:0:0/96) or IPv4-compatible IPv6 addresses pointing to non-public IPv4s
	 *
	 * @param string $ip
	 * @return bool
	 */
	public static function is_public_ip_address( $ip ) {
		if ( ! is_string( $ip ) ) {
			return false;
		}
		$ip = trim( $ip, '[] ' );
		if ( '' === $ip ) {
			return false;
		}

		// Strip IPv6 zone index if present (e.g. fe80::1%eth0 -> rejected)
		if ( false !== strpos( $ip, '%' ) ) {
			return false;
		}

		// Standard PHP filter check for valid public IPv4 or IPv6 (no private or reserved ranges)
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}

		// Additional explicit checks for IPv4 (4 bytes)
		if ( 4 === strlen( $packed ) ) {
			$b0 = ord( $packed[0] );
			$b1 = ord( $packed[1] );
			// Block CGNAT 100.64.0.0/10 (100.64.0.0 - 100.127.255.255)
			if ( 100 === $b0 && $b1 >= 64 && $b1 <= 127 ) {
				return false;
			}
			// Block 0.0.0.0/8, 127.0.0.0/8, 169.254.0.0/16, >=224.0.0.0
			if ( 0 === $b0 || 127 === $b0 || ( 169 === $b0 && 254 === $b1 ) || $b0 >= 224 ) {
				return false;
			}
			return true;
		}

		// Additional explicit checks for IPv6 (16 bytes)
		if ( 16 === strlen( $packed ) ) {
			// Unspecified (::) or Loopback (::1)
			if ( str_repeat( "\x00", 16 ) === $packed || ( str_repeat( "\x00", 15 ) . "\x01" ) === $packed ) {
				return false;
			}

			// IPv4-mapped IPv6 (::ffff:w.x.y.z) or IPv4-compatible IPv6 (::w.x.y.z)
			if ( 0 === strpos( $packed, str_repeat( "\x00", 10 ) . "\xff\xff" ) || 0 === strpos( $packed, str_repeat( "\x00", 12 ) ) ) {
				$ipv4_bytes = substr( $packed, 12, 4 );
				$ipv4_str   = inet_ntop( $ipv4_bytes );
				if ( ! $ipv4_str || ! self::is_public_ip_address( $ipv4_str ) ) {
					return false;
				}
			}

			// NAT64 well-known prefix 64:ff9b::/96 or 64:ff9b:1::/48 -> validate embedded IPv4 in last 4 bytes
			if ( "\x00\x64\xff\x9b" === substr( $packed, 0, 4 ) ) {
				$ipv4_bytes = substr( $packed, 12, 4 );
				$ipv4_str   = inet_ntop( $ipv4_bytes );
				if ( ! $ipv4_str || ! self::is_public_ip_address( $ipv4_str ) ) {
					return false;
				}
			}

			// 6to4 prefix 2002::/16 -> embeds IPv4 in bytes 2..5
			if ( "\x20\x02" === substr( $packed, 0, 2 ) ) {
				$ipv4_bytes = substr( $packed, 2, 4 );
				$ipv4_str   = inet_ntop( $ipv4_bytes );
				if ( ! $ipv4_str || ! self::is_public_ip_address( $ipv4_str ) ) {
					return false;
				}
			}

			$b0 = ord( $packed[0] );
			$b1 = ord( $packed[1] );
			// Unique Local fc00::/7 (fc00..fdff), Link-Local fe80::/10, Site-Local fec0::/10, Multicast ff00::/8
			if ( 0xFC === ( $b0 & 0xFE ) || ( 0xFE === $b0 && ( $b1 & 0xC0 ) >= 0x80 ) || 0xFF === $b0 ) {
				return false;
			}
			// Documentation 2001:db8::/32
			if ( "\x20\x01\x0d\xb8" === substr( $packed, 0, 4 ) ) {
				return false;
			}

			return true;
		}

		return false;
	}

	/**
	 * Validate target URL and resolve + verify all IPv4 (A) and IPv6 (AAAA) records.
	 * Returns structured host/port/pinned-IP metadata so the HTTP transport can pin the exact validated IP
	 * (`CURLOPT_RESOLVE`), eliminating the TOCTOU window used by DNS Rebinding attacks.
	 *
	 * @param string $url
	 * @return array|false { 'url' => string, 'host' => string, 'port' => int, 'scheme' => string, 'pinned_ip' => string, 'ips' => array } or false.
	 */
	public static function validate_and_resolve_external_url( $url ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048 ) {
			return false;
		}

		$validated_url = wp_http_validate_url( $url );
		if ( ! $validated_url ) {
			return false;
		}

		$parts = wp_parse_url( $validated_url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		// Reject embedded credentials
		if ( ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) ) {
			return false;
		}

		// Only allow standard HTTP/HTTPS ports (80, 443)
		$port = ! empty( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		if ( ! in_array( $port, array( 80, 443 ), true ) ) {
			return false;
		}

		// Block SVG extensions at URL level
		$path = isset( $parts['path'] ) ? strtolower( $parts['path'] ) : '';
		if ( preg_match( '/\.svgz?$/i', $path ) ) {
			return false;
		}

		$raw_host = trim( $parts['host'] );
		$host     = strtolower( trim( $raw_host, '[]' ) );

		// Block internal/local hostnames and local TLDs
		if (
			'' === $host ||
			in_array( $host, array( 'localhost', 'localhost.localdomain', 'ip6-localhost', 'ip6-loopback', 'metadata', 'metadata.google.internal', 'instance-data' ), true ) ||
			preg_match( '/\.(local|internal|localhost|lan|home|corp|intranet)$/i', $host )
		) {
			return false;
		}

		$resolved_ips = array();

		// Case A: Host is a literal IPv4 or IPv6 address
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			if ( ! self::is_public_ip_address( $host ) ) {
				return false;
			}
			$resolved_ips[] = $host;
		} else {
			// Reject single-label internal hostnames without a dot
			if ( false === strpos( $host, '.' ) ) {
				return false;
			}

			// Reject numeric/octal/hex IP-like hostnames that bypass standard DNS
			if ( preg_match( '/^[0-9.]+$/', $host ) || preg_match( '/^0x/i', $host ) ) {
				return false;
			}

			// Resolve IPv4 (A) records
			$ipv4_list = function_exists( 'gethostbynamel' ) ? gethostbynamel( $host ) : false;
			if ( is_array( $ipv4_list ) ) {
				foreach ( $ipv4_list as $ip4 ) {
					$resolved_ips[] = $ip4;
				}
			}

			// Resolve IPv6 (AAAA) and IPv4 (A) records via dns_get_record when available
			if ( function_exists( 'dns_get_record' ) && defined( 'DNS_A' ) && defined( 'DNS_AAAA' ) ) {
				$dns_records = dns_get_record( $host, DNS_A | DNS_AAAA );
				if ( is_array( $dns_records ) ) {
					foreach ( $dns_records as $rec ) {
						if ( ! empty( $rec['ip'] ) ) {
							$resolved_ips[] = $rec['ip'];
						}
						if ( ! empty( $rec['ipv6'] ) ) {
							$resolved_ips[] = $rec['ipv6'];
						}
					}
				}
			}

			$resolved_ips = array_values( array_unique( array_filter( $resolved_ips ) ) );
			if ( empty( $resolved_ips ) ) {
				return false;
			}

			// Every single resolved IPv4 and IPv6 address MUST be public; if any record points to a private/reserved IP, block the request
			foreach ( $resolved_ips as $candidate_ip ) {
				if ( ! self::is_public_ip_address( $candidate_ip ) ) {
					return false;
				}
			}
		}

		// Prefer an IPv4 address for pinning when available for maximum transport compatibility, otherwise first validated IPv6
		$pinned_ip = $resolved_ips[0];
		foreach ( $resolved_ips as $candidate_ip ) {
			if ( filter_var( $candidate_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				$pinned_ip = $candidate_ip;
				break;
			}
		}

		return array(
			'url'       => $validated_url,
			'host'      => $host,
			'port'      => $port,
			'scheme'    => $scheme,
			'pinned_ip' => $pinned_ip,
			'ips'       => $resolved_ips,
		);
	}

	/**
	 * Backwards-compatible boolean wrapper for URL safety validation.
	 *
	 * @param string $url
	 * @return bool
	 */
	private static function is_safe_external_image_url( $url ) {
		return false !== self::validate_and_resolve_external_url( $url );
	}

	/**
	 * Detect actual binary raster image MIME type from file signature (magic bytes) and disallow SVG/XML/HTML payloads.
	 *
	 * @param string $binary_prefix First bytes of response body.
	 * @return string|false Detected safe MIME ('image/jpeg', 'image/png', 'image/webp', 'image/gif') or false.
	 */
	private static function detect_safe_raster_mime( $binary_prefix ) {
		if ( ! is_string( $binary_prefix ) || strlen( $binary_prefix ) < 12 ) {
			return false;
		}

		// Explicitly reject any XML/SVG/HTML/script content even if disguised
		$head_sample = strtolower( ltrim( substr( $binary_prefix, 0, 512 ) ) );
		if ( 0 === strpos( $head_sample, '<svg' ) || 0 === strpos( $head_sample, '<?xml' ) || 0 === strpos( $head_sample, '<!doctype' ) || 0 === strpos( $head_sample, '<html' ) || false !== strpos( $head_sample, '<svg' ) ) {
			return false;
		}

		// JPEG: FF D8 FF
		if ( "\xFF\xD8\xFF" === substr( $binary_prefix, 0, 3 ) ) {
			return 'image/jpeg';
		}
		// PNG: 89 50 4E 47 0D 0A 1A 0A
		if ( "\x89PNG\r\n\x1a\n" === substr( $binary_prefix, 0, 8 ) ) {
			return 'image/png';
		}
		// GIF: GIF87a or GIF89a
		$gif_sig = substr( $binary_prefix, 0, 6 );
		if ( 'GIF87a' === $gif_sig || 'GIF89a' === $gif_sig ) {
			return 'image/gif';
		}
		// WebP: RIFF....WEBP
		if ( 'RIFF' === substr( $binary_prefix, 0, 4 ) && 'WEBP' === substr( $binary_prefix, 8, 4 ) ) {
			return 'image/webp';
		}

		return false;
	}

	/**
	 * Execute a single HTTP GET hop using WordPress Requests (`WpOrg\Requests` in WP 6.2+/6.4+, or legacy `Requests` in WP 6.0-6.1)
	 * with isolated per-request `Hooks`, explicit cURL transport enforcement, and `CURLOPT_RESOLVE` IP pinning.
	 * Fails closed if cURL / `CURLOPT_RESOLVE` or Requests transport pinning cannot be verified.
	 *
	 * @param array $resolved  Output from `validate_and_resolve_external_url()`.
	 * @param int   $max_bytes Maximum allowed response body size in bytes.
	 * @return object|WP_Error Requests response object or WP_Error.
	 */
	private static function perform_pinned_requests_get( $resolved, $max_bytes ) {
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_setopt' ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return new WP_Error( 'ip_pinning_unavailable', 'IP pinning requires cURL with CURLOPT_RESOLVE support', array( 'status' => 500 ) );
		}

		if ( ! class_exists( '\WpOrg\Requests\Requests' ) && defined( 'ABSPATH' ) && defined( 'WPINC' ) && file_exists( ABSPATH . WPINC . '/Requests/src/Autoload.php' ) ) {
			require_once ABSPATH . WPINC . '/Requests/src/Autoload.php';
			if ( class_exists( '\WpOrg\Requests\Autoload' ) ) {
				\WpOrg\Requests\Autoload::register();
			}
		}

		$requests_class  = '';
		$hooks           = null;
		$transport_class = '';

		if ( class_exists( '\WpOrg\Requests\Requests' ) && class_exists( '\WpOrg\Requests\Hooks' ) && class_exists( '\WpOrg\Requests\Transport\Curl' ) ) {
			$requests_class  = '\WpOrg\Requests\Requests';
			$hooks           = new \WpOrg\Requests\Hooks();
			$transport_class = '\WpOrg\Requests\Transport\Curl';
		} else {
			if ( ! class_exists( 'Requests' ) && defined( 'ABSPATH' ) && defined( 'WPINC' ) && file_exists( ABSPATH . WPINC . '/class-requests.php' ) ) {
				require_once ABSPATH . WPINC . '/class-requests.php';
				if ( class_exists( 'Requests' ) ) {
					Requests::register_autoloader();
				}
			}
			if ( class_exists( 'Requests' ) && class_exists( 'Requests_Hooks' ) && class_exists( 'Requests_Transport_cURL' ) ) {
				$requests_class  = 'Requests';
				$hooks           = new Requests_Hooks();
				$transport_class = 'Requests_Transport_cURL';
			}
		}

		if ( '' === $requests_class || null === $hooks || '' === $transport_class ) {
			return new WP_Error( 'ip_pinning_unavailable', 'WordPress Requests cURL transport is unavailable', array( 'status' => 500 ) );
		}

		$needs_ssl = ( 'https' === $resolved['scheme'] );
		if ( ! call_user_func( array( $transport_class, 'test' ), array( 'ssl' => $needs_ssl ) ) ) {
			return new WP_Error( 'ip_pinning_unavailable', 'Requests cURL transport failed capability check', array( 'status' => 500 ) );
		}

		$is_ip_literal   = (bool) filter_var( $resolved['host'], FILTER_VALIDATE_IP );
		$pinning_applied = false;

		$hooks->register(
			'curl.before_send',
			static function ( $handle ) use ( $resolved, $is_ip_literal, &$pinning_applied ) {
				if ( ! function_exists( 'curl_setopt' ) || ( ! is_resource( $handle ) && ! is_object( $handle ) ) ) {
					return;
				}

				if ( defined( 'CURLOPT_CONNECTTIMEOUT' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Enforces per-hop connect timeout inside Requests curl.before_send.
					curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, 5 );
				}
				if ( defined( 'CURLOPT_FOLLOWLOCATION' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Disables native cURL redirects for hop-by-hop SSRF validation.
					curl_setopt( $handle, CURLOPT_FOLLOWLOCATION, false );
				}
				if ( defined( 'CURLOPT_MAXREDIRS' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Disables native cURL redirects for hop-by-hop SSRF validation.
					curl_setopt( $handle, CURLOPT_MAXREDIRS, 0 );
				}
				if ( defined( 'CURLOPT_PROTOCOLS' ) && defined( 'CURLPROTO_HTTP' ) && defined( 'CURLPROTO_HTTPS' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Restricts cURL transport protocols to HTTP/HTTPS for SSRF defense.
					curl_setopt( $handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
				}
				if ( defined( 'CURLOPT_REDIR_PROTOCOLS' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Disallows redirect protocols at the cURL transport level.
					curl_setopt( $handle, CURLOPT_REDIR_PROTOCOLS, 0 );
				}

				if ( $is_ip_literal ) {
					$pinning_applied = true;
					return;
				}

				if ( defined( 'CURLOPT_FRESH_CONNECT' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Prevents reusing stale/unpinned connections across hops.
					curl_setopt( $handle, CURLOPT_FRESH_CONNECT, true );
				}
				if ( defined( 'CURLOPT_FORBID_REUSE' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Prevents connection reuse to avoid DNS-rebinding bypasses.
					curl_setopt( $handle, CURLOPT_FORBID_REUSE, true );
				}
				if ( defined( 'CURLOPT_DNS_CACHE_TIMEOUT' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Disables cURL DNS cache so CURLOPT_RESOLVE pinning is authoritative.
					curl_setopt( $handle, CURLOPT_DNS_CACHE_TIMEOUT, 0 );
				}

				$pinned_ip     = trim( (string) $resolved['pinned_ip'], '[]' );
				$resolve_addr  = filter_var( $pinned_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 )
					? '[' . $pinned_ip . ']'
					: $pinned_ip;
				$resolve_entry = $resolved['host'] . ':' . (int) $resolved['port'] . ':' . $resolve_addr;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Required for CURLOPT_RESOLVE SSRF/DNS-rebinding IP pinning (unavailable in wp_remote_get).
				if ( curl_setopt( $handle, CURLOPT_RESOLVE, array( $resolve_entry ) ) ) {
					$pinning_applied = true;
				}
			}
		);

		$ca_bundle = ( defined( 'ABSPATH' ) && defined( 'WPINC' ) && file_exists( ABSPATH . WPINC . '/certificates/ca-bundle.crt' ) )
			? ABSPATH . WPINC . '/certificates/ca-bundle.crt'
			: true;

		$req_headers = array(
			'Accept' => 'image/webp,image/png,image/jpeg,image/gif;q=0.9,*/*;q=0.1',
		);

		$req_options = array(
			'timeout'          => 10,
			'connect_timeout'  => 5,
			'useragent'        => 'WordPress/Graphso-Image-Proxy',
			'follow_redirects' => false,
			'redirects'        => 0,
			'max_bytes'        => $max_bytes + 1,
			'verify'           => $ca_bundle,
			'verifyname'       => true,
			'hooks'            => $hooks,
			'transport'        => $transport_class,
		);

		try {
			$response = call_user_func(
				array( $requests_class, 'request' ),
				$resolved['url'],
				$req_headers,
				array(),
				'GET',
				$req_options
			);
		} catch ( \Throwable $e ) {
			return new WP_Error( 'upstream_error', $e->getMessage(), array( 'status' => 502 ) );
		}

		if ( ! $pinning_applied ) {
			return new WP_Error( 'ip_pinning_failed', 'Transport-level IP pinning could not be verified', array( 'status' => 502 ) );
		}

		if ( ! is_object( $response ) || ! isset( $response->status_code ) ) {
			return new WP_Error( 'upstream_error', 'Invalid HTTP response object', array( 'status' => 502 ) );
		}

		return $response;
	}

	/**
	 * Retrieve a single header value cleanly from a Requests Response object.
	 *
	 * @param object $response
	 * @param string $header_name
	 * @return string
	 */
	private static function extract_response_header( $response, $header_name ) {
		if ( ! is_object( $response ) || empty( $response->headers ) ) {
			return '';
		}
		if ( is_object( $response->headers ) && method_exists( $response->headers, 'getValues' ) ) {
			$values = $response->headers->getValues( $header_name );
			if ( is_array( $values ) && ! empty( $values ) ) {
				return trim( (string) reset( $values ) );
			}
		}
		if ( isset( $response->headers[ $header_name ] ) ) {
			$val = $response->headers[ $header_name ];
			if ( is_array( $val ) ) {
				$val = reset( $val );
			}
			return trim( (string) $val );
		}
		return '';
	}

	/**
	 * Unified, hardened external image fetcher used by `ajax_proxy_image()`.
	 * Guarantees that NO code path in the plugin can bypass:
	 * 1. Full IPv4 & IPv6 SSRF validation (blocking loopback, private, link-local, CGNAT, NAT64, 6to4, IPv4-mapped IPv6, metadata).
	 * 2. DNS Rebinding protection via WordPress Requests (`WpOrg\Requests\Hooks` + `Curl` transport) `CURLOPT_RESOLVE` IP pinning, failing closed if pinning cannot be applied.
	 * 3. Manual hop-by-hop redirect validation (`follow_redirects => false`): every 3xx `Location` target is resolved and validated before following.
	 * 4. In-flight streaming size enforcement (`PROXY_MAX_IMAGE_BYTES`) via Requests `max_bytes` plus strict post-download length validation.
	 * 5. Execution time cap (`timeout => 10`, `connect_timeout => 5`) and per-IP + global concurrency locks.
	 * 6. Strict raster-only MIME & binary magic-byte verification (JPEG, PNG, WebP, GIF only; external SVG is strictly blocked).
	 *
	 * @param string $raw_url
	 * @param int    $max_bytes
	 * @return array|WP_Error { 'body' => string, 'mime' => string, 'status' => int } or WP_Error with HTTP status code in data.
	 */
	public static function fetch_safe_external_image( $raw_url, $max_bytes = self::PROXY_MAX_IMAGE_BYTES ) {
		$max_bytes     = max( 65536, min( (int) $max_bytes, self::PROXY_MAX_IMAGE_BYTES ) );
		$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' );

		// 1. Check transient cache first (avoids network I/O if already validated and cached)
		$cache_key = 'graphso_img_' . md5( $raw_url );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			$max_encoded_len = (int) ceil( $max_bytes / 3 ) * 4;
			$is_valid_cache  = (
				is_array( $cached ) &&
				isset( $cached['encoding'], $cached['mime'], $cached['body'] ) &&
				'base64' === $cached['encoding'] &&
				is_string( $cached['mime'] ) &&
				in_array( $cached['mime'], $allowed_mimes, true ) &&
				is_string( $cached['body'] ) &&
				'' !== $cached['body'] &&
				strlen( $cached['body'] ) <= $max_encoded_len &&
				( 0 === strlen( $cached['body'] ) % 4 ) &&
				strspn( $cached['body'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=' ) === strlen( $cached['body'] )
			);

			if ( $is_valid_cache ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Safely decodes Base64-encoded binary image data from WordPress transient cache.
				$raw_cached_body = base64_decode( $cached['body'], true );
				if (
					is_string( $raw_cached_body ) &&
					'' !== $raw_cached_body &&
					strlen( $raw_cached_body ) <= $max_bytes &&
					self::detect_safe_raster_mime( substr( $raw_cached_body, 0, 512 ) ) === $cached['mime']
				) {
					return array(
						'body'   => $raw_cached_body,
						'mime'   => $cached['mime'],
						'status' => 200,
					);
				}
			}

			delete_transient( $cache_key );
		}

		// 2. Per-IP rate limiting (max 30 uncached fetches per minute) & concurrency control (per-IP and global)
		$client_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$ip_hash   = md5( $client_ip );
		$rate_key  = 'graphso_px_rl_' . $ip_hash;
		$req_count = (int) get_transient( $rate_key );
		if ( $req_count >= 30 ) {
			return new WP_Error( 'rate_limited', 'Too Many Requests', array( 'status' => 429 ) );
		}

		$ip_conc_key     = 'graphso_px_cc_' . $ip_hash;
		$global_conc_key = 'graphso_px_cc_global';
		$ip_active       = (int) get_transient( $ip_conc_key );
		$global_active   = (int) get_transient( $global_conc_key );

		if ( $ip_active >= self::PROXY_MAX_CONCURRENT_PER_IP || $global_active >= self::PROXY_MAX_CONCURRENT_GLOBAL ) {
			return new WP_Error( 'concurrency_limit', 'Too Many Concurrent Requests', array( 'status' => 429 ) );
		}

		set_transient( $rate_key, $req_count + 1, MINUTE_IN_SECONDS );
		set_transient( $ip_conc_key, $ip_active + 1, 15 );
		set_transient( $global_conc_key, $global_active + 1, 15 );

		try {
			$current_url = $raw_url;
			$response    = null;

			// 3. Manual redirect loop (`follow_redirects => false`): validate and pin DNS for every hop
			for ( $hop = 0; $hop <= self::PROXY_MAX_REDIRECT_HOPS; $hop++ ) {
				$resolved = self::validate_and_resolve_external_url( $current_url );
				if ( ! $resolved ) {
					return new WP_Error( 'unsafe_url', 'Forbidden destination URL or IP', array( 'status' => 403 ) );
				}

				$response = self::perform_pinned_requests_get( $resolved, $max_bytes );
				if ( is_wp_error( $response ) ) {
					return $response;
				}

				$status_code = (int) $response->status_code;

				// Handle 3xx redirects manually by resolving and validating the new Location URL
				if ( in_array( $status_code, array( 301, 302, 303, 307, 308 ), true ) ) {
					if ( $hop >= self::PROXY_MAX_REDIRECT_HOPS ) {
						return new WP_Error( 'too_many_redirects', 'Too many redirects', array( 'status' => 502 ) );
					}
					$location = self::extract_response_header( $response, 'location' );
					if ( '' === $location ) {
						return new WP_Error( 'invalid_redirect', 'Empty redirect location', array( 'status' => 502 ) );
					}
					// Resolve relative redirect URLs against current scheme, host, and port
					if ( 0 === strpos( $location, '//' ) ) {
						$location = $resolved['scheme'] . ':' . $location;
					} elseif ( 0 === strpos( $location, '/' ) ) {
						$port_part = ( 80 === (int) $resolved['port'] || 443 === (int) $resolved['port'] ) ? '' : ':' . $resolved['port'];
						$location  = $resolved['scheme'] . '://' . $resolved['host'] . $port_part . $location;
					} elseif ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $location ) ) {
						$curr_path = (string) wp_parse_url( $resolved['url'], PHP_URL_PATH );
						$dir_path  = '/' === $curr_path ? '/' : trailingslashit( dirname( $curr_path ) );
						if ( '/' !== substr( $dir_path, 0, 1 ) ) {
							$dir_path = '/' . $dir_path;
						}
						$port_part = ( 80 === (int) $resolved['port'] || 443 === (int) $resolved['port'] ) ? '' : ':' . $resolved['port'];
						$location  = $resolved['scheme'] . '://' . $resolved['host'] . $port_part . $dir_path . ltrim( $location, './' );
					}
					$current_url = $location;
					continue;
				}

				break;
			}

			if ( ! is_object( $response ) || 200 !== (int) $response->status_code ) {
				return new WP_Error( 'bad_status', 'Upstream returned non-200 status', array( 'status' => 502 ) );
			}

			// Verify Content-Length header if provided
			$content_length = self::extract_response_header( $response, 'content-length' );
			if ( is_numeric( $content_length ) && (int) $content_length > $max_bytes ) {
				return new WP_Error( 'response_too_large', 'Content-Length exceeds limit', array( 'status' => 413 ) );
			}

			$body = isset( $response->body ) ? (string) $response->body : '';
			$len  = strlen( $body );
			if ( 0 === $len || $len > $max_bytes ) {
				return new WP_Error(
					$len > $max_bytes ? 'response_too_large' : 'empty_body',
					'Invalid response size',
					array( 'status' => $len > $max_bytes ? 413 : 502 )
				);
			}

			$header_mime = self::extract_response_header( $response, 'content-type' );
			$header_mime = strtolower( trim( explode( ';', $header_mime )[0] ) );
			if ( 'image/jpg' === $header_mime ) {
				$header_mime = 'image/jpeg';
			}

			// Explicitly block SVG or non-raster MIME types and verify binary magic bytes
			$detected_mime = self::detect_safe_raster_mime( substr( $body, 0, 512 ) );
			if ( ! $detected_mime || ! in_array( $detected_mime, $allowed_mimes, true ) ) {
				return new WP_Error( 'unsupported_media_type', 'Only safe raster images are allowed', array( 'status' => 415 ) );
			}

			if ( ! empty( $header_mime ) && ! in_array( $header_mime, $allowed_mimes, true ) ) {
				return new WP_Error( 'unsupported_media_type', 'Disallowed Content-Type header', array( 'status' => 415 ) );
			}

			// Cache validated image in transient as Base64 (6 hours) to avoid storing raw binary data directly.
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Safely encodes binary image data for WordPress transient storage.
			$encoded_body = base64_encode( $body );
			if ( is_string( $encoded_body ) && '' !== $encoded_body ) {
				set_transient(
					$cache_key,
					array(
						'encoding' => 'base64',
						'mime'     => $detected_mime,
						'body'     => $encoded_body,
					),
					6 * HOUR_IN_SECONDS
				);
			}

			return array(
				'body'   => $body,
				'mime'   => $detected_mime,
				'status' => 200,
			);
		} finally {
			// Always decrement active concurrency counters
			$curr_ip = (int) get_transient( $ip_conc_key );
			if ( $curr_ip <= 1 ) {
				delete_transient( $ip_conc_key );
			} else {
				set_transient( $ip_conc_key, $curr_ip - 1, 15 );
			}

			$curr_global = (int) get_transient( $global_conc_key );
			if ( $curr_global <= 1 ) {
				delete_transient( $global_conc_key );
			} else {
				set_transient( $global_conc_key, $curr_global - 1, 15 );
			}
		}
	}

	/**
	 * AJAX handler: Stream external/AI image from same origin with transient cache so Canvas toBlob() never gets tainted by CORS.
	 */
	public static function ajax_proxy_image() {
		$raw_url = isset( $_GET['url'] ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$sig     = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( empty( $raw_url ) || empty( $sig ) ) {
			status_header( 400 );
			exit;
		}

		// Handle cases where url query argument might have been double percent-encoded
		if ( false !== strpos( $raw_url, '%3A' ) || false !== strpos( $raw_url, '%3a' ) ) {
			$raw_url = rawurldecode( $raw_url );
		}

		$raw_url = esc_url_raw( trim( $raw_url ) );
		if ( empty( $raw_url ) ) {
			status_header( 400 );
			exit;
		}

		// Verify cryptographic HMAC signature so only URLs signed by this WordPress site can be requested
		$expected_sig = hash_hmac( 'sha256', $raw_url, wp_salt( 'auth' ) );
		if ( ! hash_equals( $expected_sig, $sig ) ) {
			// Fallback check: in case rawurldecode or raw url was hashed
			$decoded_url = rawurldecode( $raw_url );
			if ( $decoded_url !== $raw_url && hash_equals( hash_hmac( 'sha256', $decoded_url, wp_salt( 'auth' ) ), $sig ) ) {
				$raw_url = $decoded_url;
			} else {
				status_header( 403 );
				exit;
			}
		}

		$result = self::fetch_safe_external_image( $raw_url, self::PROXY_MAX_IMAGE_BYTES );
		if ( is_wp_error( $result ) ) {
			$err_data  = $result->get_error_data();
			$http_code = ( is_array( $err_data ) && ! empty( $err_data['status'] ) ) ? (int) $err_data['status'] : 502;
			status_header( $http_code );
			exit;
		}

		// Determine exact same-origin CORS header (RFC 6454 scheme://host[:port] without subfolder path)
		$home_parsed  = wp_parse_url( home_url() );
		$site_scheme  = ! empty( $home_parsed['scheme'] ) ? $home_parsed['scheme'] : 'https';
		$site_host    = ! empty( $home_parsed['host'] ) ? $home_parsed['host'] : '';
		$site_port    = ! empty( $home_parsed['port'] ) ? ':' . $home_parsed['port'] : '';
		$site_origin  = $site_scheme . '://' . $site_host . $site_port;
		$allow_origin = $site_origin;

		$req_origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) ) : '';
		if ( ! empty( $req_origin ) ) {
			$req_host = wp_parse_url( $req_origin, PHP_URL_HOST );
			if ( ! empty( $req_host ) && strtolower( $req_host ) === strtolower( $site_host ) ) {
				$allow_origin = $req_origin;
			}
		}

		status_header( 200 );
		header( 'Content-Type: ' . $result['mime'] ); // phpcs:ignore WordPress.Security.SafeRedirect.HeaderPresent, Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_header
		header( 'X-Content-Type-Options: nosniff' ); // phpcs:ignore WordPress.Security.SafeRedirect.HeaderPresent, Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_header
		header( 'Content-Security-Policy: default-src \'none\'; img-src \'self\' data:; style-src \'none\'; script-src \'none\'' ); // phpcs:ignore WordPress.Security.SafeRedirect.HeaderPresent, Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_header
		header( 'Access-Control-Allow-Origin: ' . esc_url_raw( $allow_origin ) ); // phpcs:ignore WordPress.Security.SafeRedirect.HeaderPresent, Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_header
		header( 'Vary: Origin' ); // phpcs:ignore WordPress.Security.SafeRedirect.HeaderPresent, Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_header
		header( 'Cache-Control: public, max-age=86400' ); // phpcs:ignore WordPress.Security.SafeRedirect.HeaderPresent, Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_header
		echo $result['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Enqueue frontend CSS and JS.
	 */
	public static function enqueue_frontend_assets() {
		if ( is_admin() ) {
			return;
		}

		wp_enqueue_style(
			'graphso-frontend',
			GRAPHSO_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			GRAPHSO_VERSION
		);

		if ( is_rtl() ) {
			wp_enqueue_style(
				'graphso-frontend-rtl',
				GRAPHSO_PLUGIN_URL . 'assets/css/frontend-rtl.css',
				array( 'graphso-frontend' ),
				GRAPHSO_VERSION
			);
		}

		wp_enqueue_script(
			'graphso-frontend-js',
			GRAPHSO_PLUGIN_URL . 'assets/js/frontend.js',
			array(),
			GRAPHSO_VERSION,
			true
		);

		$is_fa = Graphso_i18n::is_rtl();

		wp_localize_script(
			'graphso-frontend-js',
			'graphsoFront',
			array(
				'isRtl'        => $is_fa,
				'downloadText' => __( 'Preparing high-res image...', 'graphso' ),
				'downloadedOk' => __( 'Card image downloaded successfully!', 'graphso' ),
				'copiedText'   => __( 'Summary & link copied!', 'graphso' ),
				'shareTitle'       => __( 'Share News Card', 'graphso' ),
				'shareCopied'      => __( 'Card image copied & downloaded! Ready to share.', 'graphso' ),
				'igStoryPreparing' => __( 'Preparing Story image...', 'graphso' ),
				'igStorySaved'     => __( 'Story image saved & caption copied! Open Instagram to add it to your Story.', 'graphso' ),
				'igStoryShared'    => __( 'Ready to share! Choose Instagram Stories from the share menu.', 'graphso' ),
				'tagOfficial'      => __( 'OFFICIAL PRESS', 'graphso' ),
				'tagSummary'   => __( 'NEWS SUMMARY', 'graphso' ),
				'tagBreaking'  => __( 'BREAKING NEWS', 'graphso' ),
				'tagSpecial'   => __( 'SPECIAL REPORT', 'graphso' ),
				'tagPaper'     => __( 'EDITORIAL ANALYSIS', 'graphso' ),
			)
		);
	}

	/**
	 * Append card at the end of post content if enabled.
	 * Works reliably across Classic themes, Gutenberg, Elementor, Jannah, Sahifa, etc.
	 *
	 * @param string $content
	 * @return string
	 */
	public static function append_card_to_content( $content ) {
		if ( is_admin() || is_feed() || ! is_singular() ) {
			return $content;
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			$queried = get_queried_object();
			if ( isset( $queried->ID ) ) {
				$post_id = (int) $queried->ID;
			}
		}

		if ( ! $post_id || isset( self::$rendered_posts[ $post_id ] ) ) {
			return $content;
		}

		// Ensure we are rendering for the main queried post (compatible with Elementor & custom theme loops)
		$queried_id = get_queried_object_id();
		if ( $queried_id && (int) $queried_id !== (int) $post_id && ! in_the_loop() ) {
			return $content;
		}

		$enabled = get_post_meta( $post_id, Graphso_Meta_Box::META_ENABLE, true );
		if ( '1' !== (string) $enabled ) {
			return $content;
		}

		$card_data = get_post_meta( $post_id, Graphso_Meta_Box::META_DATA, true );
		if ( empty( $card_data ) || ! is_array( $card_data ) || empty( $card_data['headline'] ) ) {
			return $content;
		}

		self::$rendered_posts[ $post_id ] = true;

		$template  = get_post_meta( $post_id, Graphso_Meta_Box::META_TEMPLATE, true );
		$card_html = self::render_full_frontend_block( $post_id, $card_data, $template );

		return $content . $card_html;
	}

	/**
	 * Shortcode callback: [graphso_card id="123"]
	 *
	 * @param array $atts
	 * @return string
	 */
	public static function shortcode_card( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'       => get_the_ID(),
				'template' => '',
			),
			$atts,
			'graphso_card'
		);

		$post_id = absint( $atts['id'] );
		if ( ! $post_id ) {
			return '';
		}

		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return '';
		}

		if ( function_exists( 'is_post_publicly_viewable' ) ) {
			if ( ! is_post_publicly_viewable( $post ) ) {
				return '';
			}
		} elseif ( function_exists( 'is_post_type_viewable' ) && ! is_post_type_viewable( $post->post_type ) ) {
			return '';
		}

		if ( function_exists( 'post_password_required' ) && post_password_required( $post ) ) {
			return '';
		}

		$enabled = get_post_meta( $post_id, Graphso_Meta_Box::META_ENABLE, true );
		if ( '1' !== (string) $enabled ) {
			return '';
		}

		$card_data = get_post_meta( $post_id, Graphso_Meta_Box::META_DATA, true );

		if ( empty( $card_data ) || ! is_array( $card_data ) || empty( $card_data['headline'] ) ) {
			return '';
		}

		$template = ! empty( $atts['template'] ) ? sanitize_key( $atts['template'] ) : get_post_meta( $post_id, Graphso_Meta_Box::META_TEMPLATE, true );

		return self::render_full_frontend_block( $post_id, $card_data, $template );
	}

	/**
	 * Render interactive visitor card widget with aspect ratio switcher, native download/share, and social bar.
	 *
	 * @param int    $post_id
	 * @param array  $card_data
	 * @param string $template
	 * @return string
	 */
	public static function render_full_frontend_block( $post_id, $card_data, $template = '' ) {
		$options   = Graphso_Settings::get_options();
		$is_rtl    = Graphso_i18n::is_rtl();
		$valid_ids = Graphso_Templates::get_valid_ids();
		if ( empty( $template ) ) {
			$template = ! empty( $options['default_template'] ) ? $options['default_template'] : 'editorial';
		}
		if ( ! in_array( $template, $valid_ids, true ) ) {
			$template = 'editorial';
		}

		$permalink   = get_permalink( $post_id );
		$brand_name  = ! empty( $options['brand_name'] ) ? $options['brand_name'] : get_bloginfo( 'name' );
		$primary_col = ! empty( $options['primary_color'] ) ? $options['primary_color'] : '#2563eb';

		$headline = ! empty( $card_data['headline'] ) ? $card_data['headline'] : get_the_title( $post_id );
		$summary  = ! empty( $card_data['summary'] ) ? $card_data['summary'] : '';

		// Build rich share caption for social networks & clipboard copy
		$share_caption = "📌 " . $headline . "\n\n" . $summary . "\n\n🔗 " . $brand_name . ":\n" . $permalink;

		$img_1_1 = Graphso_AI_Engine::resolve_card_image( $post_id, '1:1', $card_data );

		// Export payload for HTML5 Canvas high-res PNG generator (100% Unified with Preview + CORS-safe)
		$export_payload = array(
			'postId'           => $post_id,
			'template'         => $template,
			'primaryColor'     => $primary_col,
			'fontFamily'       => ! empty( $options['font_family'] ) ? $options['font_family'] : 'vazirmatn',
			'headline'         => $headline,
			'summary'          => $summary,
			'focalCrop'        => ! empty( $card_data['focal_crop'] ) ? $card_data['focal_crop'] : 'center',
			'brandName'        => $brand_name,
			'imageSquare'      => $img_1_1,
			'imageSquareProxy' => self::get_cors_safe_proxy_url( $img_1_1 ),
			'articleUrl'       => $permalink,
			'showPluginCredit' => ! empty( $options['show_plugin_credit'] ),
			'isRtl'            => $is_rtl,
		);

		ob_start();
		?>
		<section class="graphso-frontend-wrapper graphso-compact-mode <?php echo esc_attr( $is_rtl ? 'graphso-rtl' : 'graphso-ltr' ); ?>"
			id="graphso_wrapper_<?php echo esc_attr( $post_id ); ?>"
			dir="<?php echo esc_attr( $is_rtl ? 'rtl' : 'ltr' ); ?>"
			style="--graphso-primary: <?php echo esc_attr( $primary_col ); ?>;"
			data-active-aspect="1:1"
			data-has-story="0"
			data-card-payload="<?php echo esc_attr( wp_json_encode( $export_payload ) ); ?>"
			data-share-caption="<?php echo esc_attr( $share_caption ); ?>">

			<!-- 1. INITIAL STATE: Sleek, Minimal Pill Button with Mini-Card Icon -->
			<div class="graphso-compact-trigger-bar">
				<button type="button" class="graphso-compact-trigger-btn" aria-expanded="false">
					<span class="graphso-mini-card-icon" aria-hidden="true">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
							<rect x="3" y="2.5" width="15" height="19" rx="3" fill="currentColor" fill-opacity="0.14" stroke="currentColor" stroke-width="1.8"/>
							<rect x="6" y="6" width="9" height="1.8" rx="0.9" fill="currentColor"/>
							<rect x="6" y="9.5" width="9" height="5" rx="1.2" fill="currentColor" fill-opacity="0.35"/>
							<rect x="6" y="16.2" width="6.5" height="1.6" rx="0.8" fill="currentColor"/>
							<path d="M19 5.5L19.9 7.6L22 8.5L19.9 9.4L19 11.5L18.1 9.4L16 8.5L18.1 7.6L19 5.5Z" fill="currentColor"/>
						</svg>
					</span>
					<span class="graphso-trigger-label">
						<?php esc_html_e( 'Share Visual News Card', 'graphso' ); ?>
					</span>
					<span class="graphso-trigger-chevron" aria-hidden="true">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
					</span>
				</button>
			</div>

			<!-- 2. EXPANDABLE COMPACT DRAWER (Hidden until clicked by visitor) -->
			<div class="graphso-compact-drawer" style="display:none;">
				<div class="graphso-compact-drawer-card">
					<div class="graphso-compact-drawer-header">
						<span class="graphso-compact-drawer-title">
							<?php esc_html_e( 'Visual Card', 'graphso' ); ?>
						</span>

						<div class="graphso-compact-header-controls">
							<button type="button" class="graphso-compact-close-btn" title="<?php esc_attr_e( 'Close', 'graphso' ); ?>">&times;</button>
						</div>
					</div>

					<!-- Miniature Visual Card Preview -->
					<div class="graphso-card-view graphso-mini-preview-scale">
						<div class="graphso-visitor-pane">
							<?php
							$rendered_card = Graphso_Renderer::render_card(
								$card_data,
								array(
									'template'     => $template,
									'aspect_ratio' => '1:1',
									'image_url'    => $img_1_1,
									'article_url'  => $permalink,
									'id'           => 'graphso_card_' . $post_id,
								)
							);
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							echo $rendered_card;
							?>
						</div>
					</div>

					<!-- Compact Action & Social Sharing Bar -->
					<div class="graphso-social-toolbar graphso-compact-toolbar">
						<div class="graphso-primary-actions">
							<?php if ( ! empty( $options['show_download_btn'] ) ) : ?>
								<button type="button" class="graphso-btn graphso-btn-download">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
									<span><?php esc_html_e( 'Save Image', 'graphso' ); ?></span>
								</button>
							<?php endif; ?>

							<button type="button" class="graphso-btn graphso-btn-native-share">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/></svg>
								<span><?php esc_html_e( 'Share Card', 'graphso' ); ?></span>
							</button>

							<button type="button" class="graphso-btn graphso-btn-copy-summary" title="<?php esc_attr_e( 'Copy Summary', 'graphso' ); ?>">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
								<span><?php esc_html_e( 'Copy Text', 'graphso' ); ?></span>
							</button>
						</div>

						<button type="button" class="graphso-btn graphso-btn-instagram-story" title="<?php esc_attr_e( 'Share card image to Instagram Story', 'graphso' ); ?>">
							<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="2" width="20" height="20" rx="5" ry="5"/><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"/><line x1="17.5" y1="6.5" x2="17.51" y2="6.5"/></svg>
							<span><?php esc_html_e( 'Instagram Story', 'graphso' ); ?></span>
						</button>

						<div class="graphso-share-networks-group">
							<div class="graphso-share-icons">
								<?php
								$networks        = (array) $options['social_networks'];
								$encoded_url     = rawurlencode( $permalink );
								$encoded_summary = rawurlencode( "📌 " . $headline . "\n\n" . $summary . "\n" );
								$full_whatsapp   = rawurlencode( $share_caption );

								if ( in_array( 'x', $networks, true ) ) : ?>
									<a href="<?php echo esc_url( 'https://x.com/intent/tweet?url=' . $encoded_url . '&text=' . $encoded_summary ); ?>" target="_blank" rel="noopener noreferrer" class="graphso-icon-btn graphso-share-x" title="<?php esc_attr_e( 'X (Twitter)', 'graphso' ); ?>">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z"/></svg>
									</a>
								<?php endif;
								if ( in_array( 'linkedin', $networks, true ) ) : ?>
									<a href="<?php echo esc_url( 'https://www.linkedin.com/sharing/share-offsite/?url=' . $encoded_url ); ?>" target="_blank" rel="noopener noreferrer" class="graphso-icon-btn graphso-share-linkedin" title="<?php esc_attr_e( 'LinkedIn', 'graphso' ); ?>">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M19 3a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h14m-.5 15.5v-5.3a3.26 3.26 0 0 0-3.26-3.26c-.85 0-1.84.52-2.28 1.3v-1.11h-2.79v8.37h2.79v-4.93c0-.77.62-1.4 1.39-1.4a1.4 1.4 0 0 1 1.4 1.4v4.93h2.75M6.88 8.56a1.68 1.68 0 0 0 1.68-1.68c0-.93-.75-1.69-1.68-1.69a1.69 1.69 0 0 0-1.69 1.69c0 .93.76 1.68 1.69 1.68m1.39 9.94v-8.37H5.5v8.37h2.77z"/></svg>
									</a>
								<?php endif;
								if ( in_array( 'whatsapp', $networks, true ) ) : ?>
									<a href="<?php echo esc_url( 'https://api.whatsapp.com/send?text=' . $full_whatsapp ); ?>" target="_blank" rel="noopener noreferrer" class="graphso-icon-btn graphso-share-whatsapp" title="<?php esc_attr_e( 'WhatsApp', 'graphso' ); ?>">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor"><path d="M.057 24l1.687-6.163c-1.041-1.804-1.588-3.849-1.587-5.946.003-6.556 5.338-11.891 11.893-11.891 3.181.001 6.167 1.24 8.413 3.488 2.245 2.248 3.481 5.236 3.48 8.414-.003 6.557-5.338 11.892-11.893 11.892-1.99-.001-3.951-.5-5.688-1.448l-6.305 1.654zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884-.001 2.225.651 3.891 1.746 5.634l-.999 3.648 3.742-.981z"/></svg>
									</a>
								<?php endif;
								if ( in_array( 'telegram', $networks, true ) ) : ?>
									<a href="<?php echo esc_url( 'https://t.me/share/url?url=' . $encoded_url . '&text=' . $encoded_summary ); ?>" target="_blank" rel="noopener noreferrer" class="graphso-icon-btn graphso-share-telegram" title="<?php esc_attr_e( 'Telegram', 'graphso' ); ?>">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor"><path d="M11.944 0A12 12 0 0 0 0 12a12 12 0 0 0 12 12 12 12 0 0 0 12-12A12 12 0 0 0 12 0a12 12 0 0 0-.056 0zm4.962 7.224c.1-.002.321.023.465.14a.506.506 0 0 1 .171.325c.016.093.036.306.02.472-.18 1.898-.962 6.502-1.36 8.627-.168.9-.499 1.201-.82 1.23-.696.065-1.225-.46-1.9-.902-1.056-.693-1.653-1.124-2.678-1.8-1.185-.78-.417-1.21.258-1.91.177-.184 3.247-2.977 3.307-3.23.007-.032.014-.15-.056-.212s-.174-.041-.249-.024c-.106.024-1.793 1.14-5.061 3.345-.48.33-.913.49-1.302.48-.428-.008-1.252-.241-1.865-.44-.752-.245-1.349-.374-1.297-.789.027-.216.325-.437.893-.663 3.498-1.524 5.83-2.529 6.998-3.014 3.332-1.386 4.025-1.627 4.476-1.635z"/></svg>
									</a>
								<?php endif;
								if ( in_array( 'facebook', $networks, true ) ) : ?>
									<a href="<?php echo esc_url( 'https://www.facebook.com/sharer/sharer.php?u=' . $encoded_url ); ?>" target="_blank" rel="noopener noreferrer" class="graphso-icon-btn graphso-share-facebook" title="<?php esc_attr_e( 'Facebook', 'graphso' ); ?>">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
									</a>
								<?php endif; ?>
								<?php if ( in_array( 'pinterest', $networks, true ) ) : ?>
									<a href="<?php echo esc_url( 'https://pinterest.com/pin/create/button/?url=' . $encoded_url . '&description=' . $encoded_summary . ( ! empty( $img_1_1 ) ? ( '&media=' . rawurlencode( $img_1_1 ) ) : '' ) ); ?>" target="_blank" rel="noopener noreferrer" class="graphso-icon-btn graphso-share-pinterest" title="<?php esc_attr_e( 'Pinterest', 'graphso' ); ?>">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor"><path d="M12.017 0C5.396 0 .029 5.367.029 11.987c0 5.079 3.158 9.417 7.618 11.162-.105-.949-.199-2.403.041-3.439.219-.937 1.406-5.957 1.406-5.957s-.359-.72-.359-1.781c0-1.663.967-2.911 2.168-2.911 1.024 0 1.518.769 1.518 1.69 0 1.029-.655 2.568-.994 3.995-.283 1.194.599 2.169 1.777 2.169 2.133 0 3.772-2.249 3.772-5.495 0-2.873-2.064-4.882-5.012-4.882-3.414 0-5.418 2.561-5.418 5.207 0 1.031.397 2.138.893 2.738a.36.36 0 0 1 .083.345l-.333 1.36c-.053.22-.174.267-.402.161-1.499-.698-2.436-2.889-2.436-4.649 0-3.785 2.75-7.262 7.929-7.262 4.163 0 7.398 2.967 7.398 6.931 0 4.136-2.607 7.464-6.227 7.464-1.216 0-2.359-.631-2.75-1.378l-.748 2.853c-.271 1.043-1.002 2.35-1.492 3.146C9.57 23.812 10.763 24 12.017 24c6.627 0 12-5.373 12-12 0-6.62-5.373-11.987-12-11.987z"/></svg>
									</a>
								<?php endif; ?>
								<?php if ( in_array( 'reddit', $networks, true ) ) : ?>
									<a href="<?php echo esc_url( 'https://reddit.com/submit?url=' . $encoded_url . '&title=' . rawurlencode( $headline ) ); ?>" target="_blank" rel="noopener noreferrer" class="graphso-icon-btn graphso-share-reddit" title="<?php esc_attr_e( 'Reddit', 'graphso' ); ?>">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor"><path d="M12 0A12 12 0 0 0 0 12a12 12 0 0 0 12 12 12 12 0 0 0 12-12A12 12 0 0 0 12 0zm5.01 4.744c.688 0 1.25.561 1.25 1.249a1.25 1.25 0 0 1-2.498.056l-2.597-.547-.8 3.747c1.824.07 3.48.632 4.674 1.488.308-.309.73-.491 1.207-.491.968 0 1.754.786 1.754 1.754 0 .716-.435 1.333-1.01 1.614a3.111 3.111 0 0 1 .042.52c0 2.694-3.13 4.87-7.004 4.87-3.874 0-7.004-2.176-7.004-4.87 0-.183.015-.366.043-.534A1.748 1.748 0 0 1 4.028 12c0-.968.786-1.754 1.754-1.754.463 0 .898.196 1.207.49 1.207-.883 2.878-1.43 4.744-1.487l.885-4.182a.342.342 0 0 1 .14-.197.35.35 0 0 1 .238-.042l2.906.617a1.214 1.214 0 0 1 1.108-.703zM9.25 12C8.561 12 8 12.562 8 13.25c0 .687.561 1.248 1.25 1.248.687 0 1.248-.561 1.248-1.249 0-.688-.561-1.249-1.249-1.249zm5.5 0c-.687 0-1.248.561-1.248 1.25 0 .687.561 1.248 1.249 1.248.688 0 1.249-.561 1.249-1.249 0-.688-.562-1.249-1.25-1.249zm-4.966 3.989c-.061 0-.121.019-.172.057-.184.14-.224.4-.083.584.77 1.006 2.008 1.503 3.471 1.503 1.463 0 2.701-.497 3.471-1.503a.473.473 0 0 0-.083-.584.472.472 0 0 0-.584.083c-.596.779-1.623 1.154-2.804 1.154-1.18 0-2.208-.375-2.804-1.154a.465.465 0 0 0-.412-.14z"/></svg>
									</a>
								<?php endif; ?>
							</div>
						</div>
					</div>
					<!-- Live Visitor Feedback Toast -->
					<div class="graphso-visitor-toast" style="display:none;"></div>
				</div>
			</div>
		</section>
		<?php
		return ob_get_clean();
	}
}
