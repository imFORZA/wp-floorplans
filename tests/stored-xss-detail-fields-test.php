<?php
/**
 * Stored XSS in floor-plan detail fields.
 *
 * Run: php tests/stored-xss-detail-fields-test.php
 *
 * These assertions describe the safe behavior. They fail while detail values
 * are written into HTML without encoding.
 *
 * Untested on purpose: the three gallery wysiwyg fields
 * (wpfloorplans_floorplan_floorplan_gallery, wpfloorplans_floorplan_photo_gallery,
 * wpfloorplans_floorplan_listings_gallery) and wpfloorplans_show_gallerybox(),
 * wpfloorplans_save_gallerydata(), wpfloorplans_floorplan_gallery(),
 * wpfloorplans_photo_gallery(), and wpfloorplans_listing_gallery(). Those fields
 * are HTML editors. Their output is not the text-attribute bug covered here.
 */

require __DIR__ . '/bootstrap.php';

$plugin = getenv( 'WPFLOORPLANS_PLUGIN' );
if ( ! $plugin ) {
	$plugin = dirname( __DIR__ ) . '/wp-floorplans.php';
}
require $plugin;

do_action( 'init' );

$nonce_action = basename( $plugin );

const WPFLOORPLANS_TEST_POST_ID = 42;

$failures = array();

function wp_test_fail( $name, $message ) {
	global $failures;
	$failures[] = $name . ': ' . $message;
	fwrite( STDERR, "FAIL {$name}: {$message}\n" );
}

function wp_test_pass( $name ) {
	fwrite( STDOUT, "PASS {$name}\n" );
}

function wp_test_capture( $callback ) {
	ob_start();
	call_user_func( $callback );
	return ob_get_clean();
}

function wp_test_load_html( $html ) {
	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="UTF-8"><div id="wp-test-root">' . $html . '</div>' );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	return $document;
}

function wp_test_executable_markup( $html ) {
	$document = wp_test_load_html( $html );
	$found    = array();
	if ( $document->getElementsByTagName( 'script' )->length > 0 ) {
		$found[] = 'script element';
	}
	if ( $document->getElementsByTagName( 'img' )->length > 0 ) {
		$found[] = 'img element';
	}
	foreach ( $document->getElementsByTagName( '*' ) as $element ) {
		if ( ! $element->hasAttributes() ) {
			continue;
		}
		foreach ( $element->attributes as $attribute ) {
			if ( preg_match( '/^on/i', $attribute->name ) ) {
				$found[] = $element->tagName . ' ' . $attribute->name;
			}
		}
	}
	return $found;
}

function wp_test_reset_meta() {
	$GLOBALS['wp_test_meta'] = array();
}

function wp_test_seed_meta( $key, $value ) {
	$GLOBALS['wp_test_meta'][ WPFLOORPLANS_TEST_POST_ID ][ $key ] = $value;
}

function wp_test_install_floor_plan() {
	global $post;
	$post                 = new stdClass();
	$post->ID             = WPFLOORPLANS_TEST_POST_ID;
	$post->post_type      = 'wpfloorplans';
	$post->post_status    = 'publish';
	$post->post_author    = 1;
	$GLOBALS['wp_test_posts'][ WPFLOORPLANS_TEST_POST_ID ] = $post;
}

function wp_test_as_editor() {
	wp_test_set_user( 2, wp_test_editor_caps() );
}

function wp_test_detail_fields() {
	global $wpfloorplans_meta_box;
	return $wpfloorplans_meta_box['fields'];
}

/**
 * Attribute breakout that sanitize_text_field() does not remove, because the
 * payload contains no tag characters. Formatting.php 4087-4096 only strips
 * tags when the string contains "<".
 */
function wp_test_handler_payload() {
	return '" onfocus="alert(1)" autofocus="';
}

function wp_test_script_payload() {
	return '"><script>alert(1)</script>';
}

function wp_test_body_payload() {
	return '</span><script>alert(1)</script><span>';
}

wp_test_install_floor_plan();
wp_test_as_editor();

$registered = $GLOBALS['wp_test_post_types']['wpfloorplans'];
if ( 'page' !== $registered->capability_type || true !== $registered->map_meta_cap ) {
	wp_test_fail( 'test_floor_plan_uses_page_capabilities', 'capability_type=' . var_export( $registered->capability_type, true ) );
} else {
	wp_test_pass( 'test_floor_plan_uses_page_capabilities' );
}

if ( ! current_user_can( 'edit_post', WPFLOORPLANS_TEST_POST_ID ) ) {
	wp_test_fail( 'test_editor_can_edit_floor_plan_without_admin_caps', 'editor cannot edit_post' );
} elseif ( current_user_can( 'create_users' ) || current_user_can( 'manage_options' ) ) {
	wp_test_fail( 'test_editor_can_edit_floor_plan_without_admin_caps', 'editor was granted an administrator capability' );
} else {
	wp_test_pass( 'test_editor_can_edit_floor_plan_without_admin_caps' );
}

wp_test_set_user( 3, wp_test_author_caps() );
if ( current_user_can( 'edit_post', WPFLOORPLANS_TEST_POST_ID ) ) {
	wp_test_fail( 'test_author_cannot_edit_floor_plan', 'author can edit_post' );
} else {
	wp_test_pass( 'test_author_cannot_edit_floor_plan' );
}
wp_test_reset_meta();
$_POST = wp_test_magic_quotes(
	array(
		'wpfloorplans_meta_box_nonce'    => wp_create_nonce( $nonce_action ),
		'wpfloorplans_floorplan_style'   => wp_test_script_payload(),
	)
);
do_action( 'save_post', WPFLOORPLANS_TEST_POST_ID );
if ( '' !== get_post_meta( WPFLOORPLANS_TEST_POST_ID, 'wpfloorplans_floorplan_style', true ) ) {
	wp_test_fail( 'test_author_save_does_not_store_detail_fields', 'author save stored a detail value' );
} else {
	wp_test_pass( 'test_author_save_does_not_store_detail_fields' );
}

wp_test_as_editor();

foreach ( wp_test_detail_fields() as $field ) {
	$field_id = $field['id'];
	foreach ( array( 'handler' => wp_test_handler_payload(), 'script' => wp_test_script_payload() ) as $kind => $payload ) {
		$name = "test_admin_detail_{$field_id}_{$kind}_is_text";
		wp_test_reset_meta();
		wp_test_seed_meta( $field_id, $payload );
		$html = wp_test_capture( 'wpfloorplans_show_box' );
		$bad  = wp_test_executable_markup( $html );
		$document = wp_test_load_html( $html );
		$input    = $document->getElementById( $field_id );
		$value    = $input ? $input->getAttribute( 'value' ) : null;
		if ( $bad || $value !== $payload ) {
			$detail = $bad ? ( 'parsed as ' . implode( ', ', $bad ) ) : 'value did not round-trip';
			wp_test_fail( $name, $detail . "\n" . $html );
		} else {
			wp_test_pass( $name );
		}
	}
}

foreach ( wp_test_detail_fields() as $field ) {
	$field_id = $field['id'];
	$payload  = wp_test_handler_payload();
	$name     = "test_editor_save_then_admin_render_{$field_id}";
	wp_test_reset_meta();
	$_POST    = wp_test_magic_quotes(
		array(
			'wpfloorplans_meta_box_nonce' => wp_create_nonce( $nonce_action ),
			$field_id                     => $payload,
		)
	);
	do_action( 'save_post', WPFLOORPLANS_TEST_POST_ID );
	$stored = get_post_meta( WPFLOORPLANS_TEST_POST_ID, $field_id, true );
	$html   = wp_test_capture( 'wpfloorplans_show_box' );
	$bad    = wp_test_executable_markup( $html );
	if ( '' === $stored ) {
		wp_test_fail( $name, 'editor save did not store the detail field' );
	} elseif ( $bad ) {
		wp_test_fail( $name, 'after save, admin markup parsed as ' . implode( ', ', $bad ) . "\n" . $html );
	} else {
		wp_test_pass( $name );
	}
}

$public_html = array(
	'wpfloorplans_style'    => array( 'wpfloorplans_floorplan_style', 'floorplan-style' ),
	'wpfloorplans_sqft'     => array( 'wpfloorplans_floorplan_sqft', 'floorplan-square-footage' ),
	'wpfloorplans_beds'     => array( 'wpfloorplans_floorplan_beds', 'floorplan-beds' ),
	'wpfloorplans_baths'    => array( 'wpfloorplans_floorplan_baths', 'floorplan-baths' ),
	'wpfloorplans_floors'   => array( 'wpfloorplans_floorplan_floors', 'floorplan-floors' ),
	'wpfloorplans_garages'  => array( 'wpfloorplans_floorplan_garages', 'floorplan-garages' ),
	'wpfloorplans_price'    => array( 'wpfloorplans_floorplan_price', 'floorplan-price' ),
);

foreach ( $public_html as $function => $spec ) {
	list( $meta_key, $element_id ) = $spec;
	$payload = wp_test_body_payload();
	$name    = "test_public_{$function}_is_text";
	wp_test_reset_meta();
	wp_test_seed_meta( $meta_key, $payload );
	$html     = wp_test_capture( $function );
	$bad      = wp_test_executable_markup( $html );
	$document = wp_test_load_html( $html );
	$element  = $document->getElementById( $element_id );
	$text     = $element ? $element->textContent : null;
	if ( $bad || $text !== $payload ) {
		$detail = $bad ? ( 'parsed as ' . implode( ', ', $bad ) ) : 'visible text did not round-trip';
		wp_test_fail( $name, $detail . "\n" . $html );
	} else {
		wp_test_pass( $name );
	}
}

$public_href = array(
	'wpfloorplans_brochure_url'     => 'wpfloorplans_floorplan_brochure',
	'wpfloorplans_virtual_tour_url' => 'wpfloorplans_floorplan_virtual_tour',
);

foreach ( $public_href as $function => $meta_key ) {
	$payload = wp_test_handler_payload();
	$name    = "test_public_{$function}_href_is_attribute_text";
	wp_test_reset_meta();
	wp_test_seed_meta( $meta_key, $payload );
	$url  = wp_test_capture( $function );
	$html = '<a class="wpfloorplans-btn" href="' . $url . '" target="_blank">link</a>';
	$bad  = wp_test_executable_markup( $html );
	$document = wp_test_load_html( $html );
	$anchor   = $document->getElementsByTagName( 'a' )->item( 0 );
	$href     = $anchor ? $anchor->getAttribute( 'href' ) : null;
	if ( $bad || $href !== $payload ) {
		$detail = $bad ? ( 'parsed as ' . implode( ', ', $bad ) ) : 'href did not round-trip';
		wp_test_fail( $name, $detail . "\n" . $html );
	} else {
		wp_test_pass( $name );
	}
}

$name = 'test_benign_style_value_is_preserved';
wp_test_reset_meta();
wp_test_seed_meta( 'wpfloorplans_floorplan_style', 'Craftsman' );
$html     = wp_test_capture( 'wpfloorplans_show_box' );
$document = wp_test_load_html( $html );
$input    = $document->getElementById( 'wpfloorplans_floorplan_style' );
if ( ! $input || 'Craftsman' !== $input->getAttribute( 'value' ) ) {
	wp_test_fail( $name, 'benign style value was not preserved' );
} else {
	wp_test_pass( $name );
}

if ( $failures ) {
	fwrite( STDERR, count( $failures ) . " assertion(s) failed\n" );
	exit( 1 );
}

fwrite( STDOUT, "all assertions passed\n" );
exit( 0 );
