<?php
/**
 * Plugin Name:			Bakehouse
 * Description:			A WordPress plugin to manage user contexts and cookies.
 * Requires at least:	6.4.3
 * Requires PHP:		7.1.0
 * Version:           	0.1.0
 * Author:				Andrew Hateley-Browne
 * Author URI:			https://afterword.com.au
 * Update URI:			https://afterword.com.au/plugins/bakehouse
 * License:				GPL-2.0-or-later
 * License URI:			https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:			aw_bakehouse
 *
 * @link       https://afterword.com.au/plugins/bakehouse
 * @package    After\Bakehouse
 * @author     Andrew Hateley-Browne <andrew@afterword.com.au>
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

const AW_COOKIE_PREFIX = 'access_context_';

add_action( 'init', 'init_access_context', 11 );
function init_access_context() {
	set_context_cookies();
}

//add_action( 'init', 'init_config', 10 );
function config() {

    static $config = null;

    if ( $config === null ) {
        $config = json_decode(
            file_get_contents( plugin_dir_path( __FILE__ ) . 'config.json' ),
            true
        );
    }

    return $config;
}

// Adds custom variable to Google Analytics if cookie is present before page load
// Should this be in head?
// add_action('wp_head', 'flag_access_context_prop', 12);
add_action( 'wp_footer', 'flag_access_context_prop', 99 );
function flag_access_context_prop() {

    $cookie_names = get_context_cookie_names();

    ?>
    <script>
	const contextCookies = <?php echo wp_json_encode( $cookie_names ); ?>;
    const props = {};

    contextCookies.forEach(function(cookieName) {

			if (
				document.cookie
					.split('; ')
					.some(row => row.startsWith(cookieName + '='))
			) {
				props[cookieName] = 'true';
			}
	});

	console.log(props);

	if (
		typeof gtag !== 'undefined' &&
		Object.keys(props).length
	) {
		gtag('set', 'user_properties', props);
	}
    </script>
    <?php
}

function get_context_cookie_name( string $context ): string {

    if( str_starts_with( $context, AW_COOKIE_PREFIX ) ) {
        return $context;
    }
    return AW_COOKIE_PREFIX . $context;
}

function get_context_cookie_names( array $contexts = [] ): array {

    $contexts   = ( empty( $contexts ) )
                ? get_all_context_names()
                : $contexts;

    $cookies    = array_map(
                    'get_context_cookie_name',
                    $contexts
                );

    return $cookies;
}

function get_all_context_names() {

    return [ 
        'public', 
        'network' 
    ];
}

function get_context_name( string $cookie ): string {

    if( !str_starts_with( $cookie, AW_COOKIE_PREFIX ) ) {
        return $cookie;
    }
    return str_replace( AW_COOKIE_PREFIX, '', $cookie);
}

function get_context_names( array $cookies = [] ): array {

    if( empty( $cookies ) ) {
        return get_all_context_names();
    }

    $contexts   = array_map( 
                    'get_context_name',
                    $cookies
                );

    return $contexts;
}

function has_context( string $context_name ): bool {

	$context_name = get_context_name( $context_name );
    $contextFn = "is_{$context_name}_context";

    if ( ! is_callable( $contextFn ) ) {

        if ( WP_DEBUG ) {
            trigger_error(
                "Unknown context detector: {$contextFn}",
                E_USER_WARNING
            );
        }       

        return false;
    }

    return $contextFn();
}

function has_contexts( array $context_names = [] ): array {

    if ( empty( $context_names ) ) {
        $context_names = get_all_context_names();
    }
	
    $contexts = [];

    foreach ( $context_names as $context ) {
        $contexts[ $context ] = has_context( $context );
    }

    return $contexts;
}

function is_public_context(): bool {
    return isset( $_GET[ 'access_context' ] ) && sanitize_key( $_GET[ 'access_context' ] ) === 'public';
}

function is_network_context(): bool {
    $ip = filter_var(
        $_SERVER[ 'REMOTE_ADDR' ],
        FILTER_VALIDATE_IP
    );

    return ip_in_range( $ip );
}

function get_context_expiry( $context ) {

    return match ( $context ) {
        'public'  => 43200,
        'network' => 3600,
        default   => 3600,
    };
}

function has_context_cookie( string $cookie_name ): bool {

    $cookie_name = get_context_cookie_name( $cookie_name );
    return isset( $_COOKIE[ $cookie_name ] );
}

function has_context_cookies( array $cookie_names = [] ): array {

    $checked_cookies    = [];
    $cookie_names       = ( empty( $cookie_names ) )
                        ? get_context_cookie_names()
                        : $cookie_names;

    foreach ( $cookie_names as $cookie ) {
        $checked_cookies[ $cookie ] = has_context_cookie( $cookie );
    }
	
	return $checked_cookies;
}

/**
 * Sets access context cookies
 *
 * @param  array||string 	$contexts
 */
function set_context_cookies( array $contexts = [] ): void {
	
    // If specific contexts are not requested, check contexts before setting cookies
    if( empty( $contexts ) ) {
        $contexts = has_contexts();
    }

	foreach( $contexts as $context => $value ) {

		if ( !isset( $_COOKIE[ get_context_cookie_name( $context ) ] ) && $value === true ) {
			set_context_cookie( $context );
		}
	}

	if ( isset( $contexts[ 'public' ] ) && $contexts[ 'public' ] ) {
		wp_safe_redirect( remove_query_arg( 'access_context' ) );
		exit;
	}
}

/**
 * Sets an access context cookie
 *
 * @param  string 	$context
 */
function set_context_cookie( $context ) {

    $cookie_name = get_context_cookie_name( $context );

	setcookie( $cookie_name, "1", [
        'expires'  => time() + get_context_expiry( $context ),
        'path'     => '/',
        'secure'   => is_ssl(),
        'httponly' => false,
        'samesite' => 'Lax',
    ] );

    $_COOKIE[ $cookie_name ] = "1";
} 

// Source - https://stackoverflow.com/a/26071962
// Posted by codefreak, modified by community. See post 'Timeline' for change history
// Retrieved 2026-02-02, License - CC BY-SA 4.0

/**
 * Checks if a given ip is in a network
 *
 * @param  string 	$ip    	IP to check in IPV4 format eg. 127.0.0.1
 * @param  string 	$range 	IP/CIDR netmask eg. 127.0.0.0/24, also 127.0.0.1 is accepted and /32 assumed
 * @return boolean	true 	If the ip is in this range / false if not.
 **/
function ip_in_range( $ip, $range = '204.15.41.149' ): bool { 
	
    if ( strpos( $range, '/' ) === false ) {
        $range .= '/32';
    }
	
    // $range is in IP/CIDR format eg 127.0.0.1/24
    list( $range, $netmask ) = explode( '/', $range, 2 );
    $range_decimal = ip2long( $range );
    $ip_decimal = ip2long( $ip );
    $wildcard_decimal = pow( 2, ( 32 - $netmask ) ) - 1;
    $netmask_decimal = ~ $wildcard_decimal;

    $in_range = ( ( $ip_decimal & $netmask_decimal ) == ( $range_decimal & $netmask_decimal ) );

	return $in_range;
}

/*add_action( 'wp_body_open', 'aw_output_public_terminal_notice' );*/
add_action( 'fl_before_top_bar', 'aw_output_public_terminal_notice');
function aw_output_public_terminal_notice() {

    if( has_context_cookie( 'public' ) ) {

        $notice_query = new WP_Query( [
            'post_type'         => 'aw_notice',
            'posts_per_page'    => 1,
            'post_status'       => 'publish',
            'orderby'           => 'date',
            'order'             => 'DESC',
            'aw_public_terminal_notice_query' => true,
            'tax_query' => [
                [
                    'taxonomy'  => 'aw_notice_type',
                    'field'     => 'slug',
                    'terms'     => [ 'public-terminals' ],
                ],
            ],
        ] );

        if ( $notice_query->have_posts() ) {

            while ( $notice_query->have_posts() ) {

                $notice_query->the_post();
                $title = get_the_title();

                echo '<div class="aw-notice_wrapper"><aside class="aw-notice aw-notice-public-terminal">';
                echo '<p class="aw-notice-title">' . esc_html( $title ) . '</p>';
                    the_content();
                echo '</aside></div>';
            }
            wp_reset_postdata();
        }
    }
}

add_action( 'pre_get_posts', 'aw_exclude_public_terminal_notices' );
function aw_exclude_public_terminal_notices( $query ) {

    // Ignore admin
    if ( is_admin() ) {
        return;
    }

    // Allow dedicated banner query
    if ( $query->get( 'aw_public_terminal_notice_query' ) ) {
        return;
    }

    $post_type = $query->get( 'post_type' );

    // Only affect aw_notice queries
    if (
        $post_type !== 'aw_notice'
        && ! (
            is_array( $post_type )
            && in_array( 'aw_notice', $post_type, true )
        )
    ) {
        return;
    }

    $tax_query = (array) $query->get( 'tax_query' );
    $tax_query['relation'] = 'AND';
    $tax_query[] = [
        'taxonomy' => 'aw_notice_type',
        'field'    => 'slug',
        'terms'    => [ 'public-terminals' ],
        'operator' => 'NOT IN',
    ];

    $query->set( 'tax_query', $tax_query );
}
