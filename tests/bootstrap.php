<?php
/**
 * Stand-in for the WordPress 4.3.1 APIs this plugin calls on the floor-plan
 * detail save and edit path. Behavior is taken from the 4.3.1 sources read
 * for this test (wordpress.org tag 4.3.1 / WordPress/WordPress@4.3.1):
 *
 * - wp-includes/functions.php add_magic_quotes (835-844), maybe_serialize (382-393),
 *   maybe_unserialize (272-276), is_serialized (290-343), absint (3361-3363)
 * - wp-includes/formatting.php wp_unslash (4247-4249), stripslashes_deep (1958-1971),
 *   esc_attr (3412-3427), esc_html (3387-3402), sanitize_text_field (4087-4118),
 *   wp_strip_all_tags (4063-4071), wp_pre_kses_less_than (3775-3790),
 *   wp_check_invalid_utf8 (958-995)
 * - wp-includes/meta.php update_metadata (144-202), add_metadata (31-125),
 *   get_metadata (459-515), sanitize_meta (1663-1680)
 * - wp-includes/post.php update_post_meta (1990-1996), get_post_meta (1968-1970),
 *   delete_post_meta (1948-1954), register_post_type map_meta_cap default (1382-1388),
 *   get_post_type_capabilities (1540-1584)
 * - wp-includes/capabilities.php map_meta_cap edit_post (1188-1233),
 *   current_user_can (1440-1450)
 * - wp-includes/load.php wp_magic_quotes (581-597) slashes $_POST via add_magic_quotes
 * - wp-includes/pluggable.php wp_verify_nonce (1788-1824) and wp_create_nonce (1837-1848)
 *   compare a token for the action and user. They do not modify other request fields.
 * - wp-admin/includes/schema.php Editor caps (669-688 and 720-741) and the
 *   absence of create_users / manage_options, which populate_roles_210 grants
 *   only to the administrator (743-747)
 *
 * _wp_specialchars() ultimately calls htmlspecialchars() with ENT_QUOTES for
 * esc_attr/esc_html (formatting.php 825-876). These payloads have no
 * pre-existing entities, so htmlspecialchars() is the same transformation.
 */

$GLOBALS['wp_test_actions'] = array();
$GLOBALS['wp_test_filters'] = array();
$GLOBALS['wp_test_meta'] = array();
$GLOBALS['wp_test_posts'] = array();
$GLOBALS['wp_test_post_types'] = array();
$GLOBALS['wp_test_user'] = null;

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['wp_test_actions'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['wp_test_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
}

function do_action( $hook ) {
	$args = array_slice( func_get_args(), 1 );
	if ( empty( $GLOBALS['wp_test_actions'][ $hook ] ) ) {
		return;
	}
	$priorities = $GLOBALS['wp_test_actions'][ $hook ];
	ksort( $priorities );
	foreach ( $priorities as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			call_user_func_array( $callback[0], array_slice( $args, 0, $callback[1] ) );
		}
	}
}

function apply_filters( $hook, $value ) {
	$args = array_slice( func_get_args(), 1 );
	if ( empty( $GLOBALS['wp_test_filters'][ $hook ] ) ) {
		return $value;
	}
	$priorities = $GLOBALS['wp_test_filters'][ $hook ];
	ksort( $priorities );
	foreach ( $priorities as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$call_args  = array_slice( $args, 0, $callback[1] );
			$value      = call_user_func_array( $callback[0], $call_args );
			$args[0]    = $value;
		}
	}
	return $value;
}

function __ ( $text ) {
	return $text;
}

function _x( $text ) {
	return $text;
}

function get_option( $key, $default = false ) {
	if ( 'blog_charset' === $key ) {
		return 'UTF-8';
	}
	return $default;
}

function load_plugin_textdomain() {}
function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}
function plugins_url() {
	return '';
}
function is_admin() {
	return true;
}
function wp_register_style() {}
function wp_enqueue_style() {}
function register_activation_hook() {}
function register_deactivation_hook() {}
function register_taxonomy() {}
function add_meta_box() {}
function wp_editor( $content ) {
	echo $content;
}

function register_post_type( $post_type, $args ) {
	$args = (object) $args;
	if ( empty( $args->capabilities ) && ! isset( $args->map_meta_cap ) && in_array( $args->capability_type, array( 'post', 'page' ), true ) ) {
		$args->map_meta_cap = true;
	}
	if ( ! isset( $args->map_meta_cap ) ) {
		$args->map_meta_cap = false;
	}
	$GLOBALS['wp_test_post_types'][ $post_type ] = $args;
}

function get_post_type_object( $post_type ) {
	if ( empty( $GLOBALS['wp_test_post_types'][ $post_type ] ) ) {
		return null;
	}
	$args = $GLOBALS['wp_test_post_types'][ $post_type ];
	$cap  = new stdClass();
	$type = $args->capability_type;
	$cap->edit_posts           = 'edit_' . $type . 's';
	$cap->edit_others_posts    = 'edit_others_' . $type . 's';
	$cap->edit_published_posts = 'edit_published_' . $type . 's';
	$cap->edit_private_posts   = 'edit_private_' . $type . 's';
	$object                    = new stdClass();
	$object->map_meta_cap      = (bool) $args->map_meta_cap;
	$object->cap               = $cap;
	return $object;
}

function get_post( $post_id ) {
	return isset( $GLOBALS['wp_test_posts'][ $post_id ] ) ? $GLOBALS['wp_test_posts'][ $post_id ] : null;
}

function wp_is_post_revision() {
	return false;
}

function absint( $maybeint ) {
	return abs( intval( $maybeint ) );
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	if ( is_string( $value ) ) {
		return stripslashes( $value );
	}
	return $value;
}

function wp_slash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_slash', $value );
	}
	return addslashes( $value );
}

/**
 * Same effect as wp_magic_quotes() on $_POST: addslashes each string value.
 */
function wp_test_magic_quotes( $value ) {
	return wp_slash( $value );
}

function is_serialized( $data, $strict = true ) {
	if ( ! is_string( $data ) ) {
		return false;
	}
	$data = trim( $data );
	if ( 'N;' === $data ) {
		return true;
	}
	if ( strlen( $data ) < 4 ) {
		return false;
	}
	if ( ':' !== $data[1] ) {
		return false;
	}
	if ( $strict ) {
		$lastc = substr( $data, -1 );
		if ( ';' !== $lastc && '}' !== $lastc ) {
			return false;
		}
	} else {
		$semicolon = strpos( $data, ';' );
		$brace     = strpos( $data, '}' );
		if ( false === $semicolon && false === $brace ) {
			return false;
		}
		if ( false !== $semicolon && $semicolon < 3 ) {
			return false;
		}
		if ( false !== $brace && $brace < 4 ) {
			return false;
		}
	}
	$token = $data[0];
	switch ( $token ) {
		case 's':
			if ( $strict ) {
				if ( '"' !== substr( $data, -2, 1 ) ) {
					return false;
				}
			} elseif ( false === strpos( $data, '"' ) ) {
				return false;
			}
		case 'a':
		case 'O':
			return (bool) preg_match( "/^{$token}:[0-9]+:/s", $data );
		case 'b':
		case 'i':
		case 'd':
			$end = $strict ? '$' : '';
			return (bool) preg_match( "/^{$token}:[0-9.E-]+;$end/", $data );
	}
	return false;
}

function maybe_serialize( $data ) {
	if ( is_array( $data ) || is_object( $data ) ) {
		return serialize( $data );
	}
	if ( is_serialized( $data, false ) ) {
		return serialize( $data );
	}
	return $data;
}

function maybe_unserialize( $original ) {
	if ( is_serialized( $original ) ) {
		return unserialize( $original );
	}
	return $original;
}

function wp_check_invalid_utf8( $string, $strip = false ) {
	$string = (string) $string;
	if ( 0 === strlen( $string ) ) {
		return '';
	}
	$is_utf8 = in_array( get_option( 'blog_charset' ), array( 'utf8', 'utf-8', 'UTF8', 'UTF-8' ), true );
	if ( ! $is_utf8 ) {
		return $string;
	}
	if ( 1 === @preg_match( '/^./us', $string ) ) {
		return $string;
	}
	if ( $strip && function_exists( 'iconv' ) ) {
		return iconv( 'utf-8', 'utf-8', $string );
	}
	return '';
}

function esc_html( $text ) {
	$safe_text = wp_check_invalid_utf8( $text );
	$safe_text = htmlspecialchars( $safe_text, ENT_QUOTES, 'UTF-8' );
	return apply_filters( 'esc_html', $safe_text, $text );
}

function esc_attr( $text ) {
	$safe_text = wp_check_invalid_utf8( $text );
	$safe_text = htmlspecialchars( $safe_text, ENT_QUOTES, 'UTF-8' );
	return apply_filters( 'attribute_escape', $safe_text, $text );
}

function wp_strip_all_tags( $string, $remove_breaks = false ) {
	$string = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $string );
	$string = strip_tags( $string );
	if ( $remove_breaks ) {
		$string = preg_replace( '/[\r\n\t ]+/', ' ', $string );
	}
	return trim( $string );
}

function wp_pre_kses_less_than_callback( $matches ) {
	if ( false === strpos( $matches[0], '>' ) ) {
		return esc_html( $matches[0] );
	}
	return $matches[0];
}

function wp_pre_kses_less_than( $text ) {
	return preg_replace_callback( '%<[^>]*?((?=<)|>|$)%', 'wp_pre_kses_less_than_callback', $text );
}

function sanitize_text_field( $str ) {
	$filtered = wp_check_invalid_utf8( $str );
	if ( strpos( $filtered, '<' ) !== false ) {
		$filtered = wp_pre_kses_less_than( $filtered );
		$filtered = wp_strip_all_tags( $filtered, true );
	} else {
		$filtered = trim( preg_replace( '/[\r\n\t ]+/', ' ', $filtered ) );
	}
	$found = false;
	while ( preg_match( '/%[a-f0-9]{2}/i', $filtered, $match ) ) {
		$filtered = str_replace( $match[0], '', $filtered );
		$found    = true;
	}
	if ( $found ) {
		$filtered = trim( preg_replace( '/ +/', ' ', $filtered ) );
	}
	return apply_filters( 'sanitize_text_field', $filtered, $str );
}

function sanitize_meta( $meta_key, $meta_value, $meta_type ) {
	return apply_filters( "sanitize_{$meta_type}_meta_{$meta_key}", $meta_value, $meta_key, $meta_type );
}

function add_metadata( $meta_type, $object_id, $meta_key, $meta_value, $unique = false ) {
	if ( ! $meta_type || ! $meta_key || ! is_numeric( $object_id ) ) {
		return false;
	}
	$object_id = absint( $object_id );
	if ( ! $object_id ) {
		return false;
	}
	$meta_key   = wp_unslash( $meta_key );
	$meta_value = wp_unslash( $meta_value );
	$meta_value = sanitize_meta( $meta_key, $meta_value, $meta_type );
	$check      = apply_filters( "add_{$meta_type}_metadata", null, $object_id, $meta_key, $meta_value, $unique );
	if ( null !== $check ) {
		return $check;
	}
	$meta_value = maybe_serialize( $meta_value );
	$GLOBALS['wp_test_meta'][ $object_id ][ $meta_key ] = $meta_value;
	return 1;
}

function update_metadata( $meta_type, $object_id, $meta_key, $meta_value, $prev_value = '' ) {
	if ( ! $meta_type || ! $meta_key || ! is_numeric( $object_id ) ) {
		return false;
	}
	$object_id = absint( $object_id );
	if ( ! $object_id ) {
		return false;
	}
	$passed_value = $meta_value;
	$meta_key     = wp_unslash( $meta_key );
	$meta_value   = wp_unslash( $meta_value );
	$meta_value   = sanitize_meta( $meta_key, $meta_value, $meta_type );
	$check        = apply_filters( "update_{$meta_type}_metadata", null, $object_id, $meta_key, $meta_value, $prev_value );
	if ( null !== $check ) {
		return (bool) $check;
	}
	if ( ! isset( $GLOBALS['wp_test_meta'][ $object_id ][ $meta_key ] ) ) {
		return add_metadata( $meta_type, $object_id, $meta_key, $passed_value );
	}
	$GLOBALS['wp_test_meta'][ $object_id ][ $meta_key ] = maybe_serialize( $meta_value );
	return true;
}

function update_post_meta( $post_id, $meta_key, $meta_value, $prev_value = '' ) {
	if ( $revision = wp_is_post_revision( $post_id ) ) {
		$post_id = $revision;
	}
	return update_metadata( 'post', $post_id, $meta_key, $meta_value, $prev_value );
}

function delete_metadata( $meta_type, $object_id, $meta_key ) {
	$object_id = absint( $object_id );
	$meta_key  = wp_unslash( $meta_key );
	unset( $GLOBALS['wp_test_meta'][ $object_id ][ $meta_key ] );
	return true;
}

function delete_post_meta( $post_id, $meta_key, $meta_value = '' ) {
	if ( $revision = wp_is_post_revision( $post_id ) ) {
		$post_id = $revision;
	}
	return delete_metadata( 'post', $post_id, $meta_key );
}

function get_metadata( $meta_type, $object_id, $meta_key = '', $single = false ) {
	if ( ! $meta_type || ! is_numeric( $object_id ) ) {
		return false;
	}
	$object_id = absint( $object_id );
	if ( ! $object_id ) {
		return false;
	}
	$check = apply_filters( "get_{$meta_type}_metadata", null, $object_id, $meta_key, $single );
	if ( null !== $check ) {
		if ( $single && is_array( $check ) ) {
			return $check[0];
		}
		return $check;
	}
	if ( '' === $meta_key ) {
		return isset( $GLOBALS['wp_test_meta'][ $object_id ] ) ? $GLOBALS['wp_test_meta'][ $object_id ] : array();
	}
	if ( ! isset( $GLOBALS['wp_test_meta'][ $object_id ][ $meta_key ] ) ) {
		return $single ? '' : array();
	}
	$value = maybe_unserialize( $GLOBALS['wp_test_meta'][ $object_id ][ $meta_key ] );
	return $single ? $value : array( $value );
}

function get_post_meta( $post_id, $key = '', $single = false ) {
	return get_metadata( 'post', $post_id, $key, $single );
}

function wp_create_nonce( $action = -1 ) {
	$uid = isset( $GLOBALS['wp_test_user']['id'] ) ? (int) $GLOBALS['wp_test_user']['id'] : 0;
	return substr( hash( 'sha256', $uid . '|' . $action . '|test-session-token' ), -12, 10 );
}

function wp_verify_nonce( $nonce, $action = -1 ) {
	$nonce = (string) $nonce;
	if ( '' === $nonce ) {
		return false;
	}
	return hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false;
}

/**
 * Editor primitive caps from schema.php populate_roles_160 and populate_roles_210.
 * create_users and manage_options are not among them.
 */
function wp_test_editor_caps() {
	return array(
		'moderate_comments'      => true,
		'manage_categories'      => true,
		'manage_links'           => true,
		'upload_files'           => true,
		'unfiltered_html'        => true,
		'edit_posts'             => true,
		'edit_others_posts'      => true,
		'edit_published_posts'   => true,
		'publish_posts'          => true,
		'edit_pages'             => true,
		'read'                   => true,
		'edit_others_pages'      => true,
		'edit_published_pages'   => true,
		'publish_pages'          => true,
		'delete_pages'           => true,
		'delete_others_pages'    => true,
		'delete_published_pages' => true,
		'delete_posts'           => true,
		'delete_others_posts'    => true,
		'delete_published_posts' => true,
		'delete_private_posts'   => true,
		'edit_private_posts'     => true,
		'read_private_posts'     => true,
		'delete_private_pages'   => true,
		'edit_private_pages'     => true,
		'read_private_pages'     => true,
	);
}

/**
 * Author primitive caps from schema.php. No page capabilities.
 */
function wp_test_author_caps() {
	return array(
		'upload_files'           => true,
		'edit_posts'             => true,
		'edit_published_posts'   => true,
		'publish_posts'          => true,
		'read'                   => true,
		'delete_posts'           => true,
		'delete_published_posts' => true,
	);
}

function wp_test_set_user( $id, $caps ) {
	$GLOBALS['wp_test_user'] = array(
		'id'   => $id,
		'caps' => $caps,
	);
}

function map_meta_cap( $cap, $user_id ) {
	$args = array_slice( func_get_args(), 2 );
	$caps = array();
	switch ( $cap ) {
		case 'edit_post':
		case 'edit_page':
			$post = get_post( $args[0] );
			if ( empty( $post ) ) {
				$caps[] = 'do_not_allow';
				break;
			}
			$post_type = get_post_type_object( $post->post_type );
			if ( ! $post_type->map_meta_cap ) {
				$caps[] = $post_type->cap->$cap;
				break;
			}
			if ( $post->post_author && (int) $user_id === (int) $post->post_author ) {
				if ( 'publish' === $post->post_status ) {
					$caps[] = $post_type->cap->edit_published_posts;
				} else {
					$caps[] = $post_type->cap->edit_posts;
				}
			} else {
				$caps[] = $post_type->cap->edit_others_posts;
				if ( 'publish' === $post->post_status ) {
					$caps[] = $post_type->cap->edit_published_posts;
				} elseif ( 'private' === $post->post_status ) {
					$caps[] = $post_type->cap->edit_private_posts;
				}
			}
			break;
		default:
			$caps[] = $cap;
	}
	return $caps;
}

function current_user_can( $capability ) {
	$user = $GLOBALS['wp_test_user'];
	if ( empty( $user ) ) {
		return false;
	}
	$args = array_slice( func_get_args(), 1 );
	$caps = call_user_func_array( 'map_meta_cap', array_merge( array( $capability, $user['id'] ), $args ) );
	foreach ( $caps as $cap ) {
		if ( 'do_not_allow' === $cap || empty( $user['caps'][ $cap ] ) ) {
			return false;
		}
	}
	return true;
}

function get_the_ID() {
	global $post;
	return $post->ID;
}
