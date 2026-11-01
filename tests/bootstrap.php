<?php

define( 'ABSPATH', __DIR__ . '/wordpress/' );
define( 'ACF_BLOCKS_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'ACF_BLOCKS_PLUGIN_URL', 'https://example.test/wp-content/plugins/acf-blocks-plugin/' );
define( 'ACF_BLOCKS_VERSION', 'test' );

$GLOBALS['acf_blocks_test_options'] = array();
$GLOBALS['acf_blocks_test_styles']  = array();
$GLOBALS['acf_blocks_test_block_styles'] = array();

$GLOBALS['acf_blocks_test_actions'] = array();
$GLOBALS['acf_blocks_test_scripts'] = array();
$GLOBALS['acf_blocks_test_script_data'] = array();

function add_action( $hook = '', $callback = null ) { $GLOBALS['acf_blocks_test_actions'][ $hook ][] = $callback; }
function add_filter() {}
function is_admin() { return ! empty( $GLOBALS['acf_blocks_test_is_admin'] ); }
function apply_filters( $hook, $value ) { return $value; }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', (string) $path ); }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function __( $text, $domain = null ) { return $text; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( $path, '/' ); }
function wp_script_is( $handle, $status = 'enqueued' ) { return 'registered' === $status && isset( $GLOBALS['acf_blocks_test_scripts'][ $handle ] ); }
function wp_register_script( $handle, $src, $deps = array(), $ver = false, $in_footer = false ) {
    $GLOBALS['acf_blocks_test_scripts'][ $handle ] = compact( 'src', 'deps', 'ver', 'in_footer' );
    return true;
}
function wp_localize_script( $handle, $name, $data ) {
    if ( ! isset( $GLOBALS['acf_blocks_test_scripts'][ $handle ] ) ) {
        return false; // Core refuses to localize an unregistered handle.
    }
    $GLOBALS['acf_blocks_test_script_data'][ $handle ][ $name ] = $data;
    return true;
}
function get_option( $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['acf_blocks_test_options'] ) ? $GLOBALS['acf_blocks_test_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) { $GLOBALS['acf_blocks_test_options'][ $name ] = $value; return true; }
function wp_upload_dir() { return array( 'basedir' => $GLOBALS['acf_blocks_test_uploads'], 'baseurl' => 'https://example.test/uploads', 'error' => false ); }
function wp_mkdir_p( $directory ) { return is_dir( $directory ) || mkdir( $directory, 0755, true ); }
function wp_delete_file( $file ) { if ( is_file( $file ) ) unlink( $file ); }
function wp_enqueue_style( $handle, $src, $dependencies = array(), $version = false ) {
    $GLOBALS['acf_blocks_test_styles'][ $handle ] = compact( 'src', 'dependencies', 'version' );
}
function wp_enqueue_block_style( $block_name, $args ) {
    // Keyed by handle too: each block receives several shared sheets.
    $GLOBALS['acf_blocks_test_block_styles'][ $block_name . '|' . $args['handle'] ] = $args;
}

require_once dirname( __DIR__ ) . '/includes/functions.php';

// Pure transform helpers are unit-testable; the file's admin hooks are inert
// against the stubs above.
require_once dirname( __DIR__ ) . '/includes/block-migrator.php';
require_once dirname( __DIR__ ) . '/includes/performance-manager.php';

// Exposes acfb_minify_css()/acfb_minify_js(); the build body self-guards and
// does not run when the file is required rather than invoked.
require_once dirname( __DIR__ ) . '/tools/build-assets.php';

// Star Rating storage and REST helpers; database work only runs inside the
// functions, so requiring the file just defines them and records its hooks.
require_once dirname( __DIR__ ) . '/blocks/star-rating-block/extra.php';

// Product Box pure helpers (price parsing, savings, dates, colors). Only its
// image-size hook is registered on require.
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url( $value ) { return esc_attr( $value ); }
function esc_html( $value ) { return esc_attr( $value ); }
function esc_html_e( $value, $domain = null ) { echo esc_html( $value ); }
function esc_attr__( $value, $domain = null ) { return esc_attr( $value ); }
function esc_attr_e( $value, $domain = null ) { echo esc_attr( $value ); }
function wp_kses_post( $value ) { return (string) $value; }
function get_field( $name ) { return null; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_unique_id( $prefix = '' ) { static $counter = 0; return $prefix . ++$counter; }
require_once dirname( __DIR__ ) . '/includes/compat.php';
require_once dirname( __DIR__ ) . '/blocks/product-box/extra.php';

// Pros & Cons pure color helper.
require_once dirname( __DIR__ ) . '/blocks/pros-cons/extra.php';
