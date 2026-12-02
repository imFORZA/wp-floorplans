<?php
/**
 * Stored gallery XSS specs for WP FloorPlans.
 *
 * These assertions describe the safe behavior. They fail while gallery markup
 * is stored raw and printed after htmlspecialchars_decode().
 *
 * Run against a configured WordPress install (this plugin does not vendor WordPress):
 *
 *   WORDPRESS_PATH=/path/to/wordpress php tests/gallery-stored-xss.php
 *
 * The install's database is used. Created floor plans are deleted before exit.
 * WordPress 4.3.1 is the release this plugin declares as tested, and its
 * content filters do not strip script tags on display. This harness runs on
 * the WordPress tree in WORDPRESS_PATH (development here used 7.1.5, because
 * 4.3.1 does not run on current PHP). DISALLOW_UNFILTERED_HTML is set before
 * bootstrap so the editor lacks unfiltered_html. map_meta_cap() treats that
 * the same as a multisite site editor who is not a super admin: both branches
 * require the do_not_allow capability, and kses then filters post content.
 */

if (!defined('DISALLOW_UNFILTERED_HTML')) {
	define('DISALLOW_UNFILTERED_HTML', true);
}

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'POST';

$wordpress = getenv('WORDPRESS_PATH');
if (!$wordpress || !is_file(rtrim($wordpress, '/') . '/wp-load.php')) {
	fwrite(STDERR, "Set WORDPRESS_PATH to a WordPress install that contains wp-load.php\n");
	exit(2);
}

require rtrim($wordpress, '/') . '/wp-load.php';

$plugin_file = dirname(__DIR__) . '/wp-floorplans.php';
if (!function_exists('wpfloorplans_save_gallerydata')) {
	require $plugin_file;
}
if (!post_type_exists('wpfloorplans')) {
	wpfloorplans_floorplans_cpt();
}
if (!taxonomy_exists('highlights') && function_exists('wpfloorplans_highlights_tax')) {
	wpfloorplans_highlights_tax();
}
if (!taxonomy_exists('community') && function_exists('wpfloorplans_community_tax')) {
	wpfloorplans_community_tax();
}

require_once ABSPATH . 'wp-admin/includes/post.php';

$failures = array();

function gallery_xss_fail($message) {
	global $failures;
	$failures[] = $message;
	fwrite(STDERR, "FAIL {$message}\n");
}

function gallery_xss_pass($message) {
	fwrite(STDOUT, "PASS {$message}\n");
}

function gallery_xss_expect($condition, $message) {
	if ($condition) {
		gallery_xss_pass($message);
	} else {
		gallery_xss_fail($message);
	}
}

function gallery_xss_user($login, $role) {
	$id = username_exists($login);
	if (!$id) {
		$id = wp_insert_user(array(
			'user_login' => $login,
			'user_pass' => 'placeholder-not-a-secret',
			'user_email' => $login . '@example.com',
			'role' => $role,
		));
		if (is_wp_error($id)) {
			fwrite(STDERR, $id->get_error_message() . "\n");
			exit(2);
		}
	}
	$user = get_user_by('id', $id);
	$user->set_role($role);
	return (int) $id;
}

function gallery_xss_probe_scripts($html) {
	$dom = new DOMDocument();
	$previous = libxml_use_internal_errors(true);
	$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
	libxml_clear_errors();
	libxml_use_internal_errors($previous);
	$count = 0;
	foreach ($dom->getElementsByTagName('script') as $script) {
		if (strpos($script->textContent, '__floorplanProbe') !== false) {
			$count++;
		}
	}
	return $count;
}

function gallery_xss_gallery_fragment($html) {
	if (preg_match('/<!-- GALLERY SECTION -->(.*)<!-- \/GALLERY SECTION -->/s', $html, $matches)) {
		return trim($matches[1]);
	}
	return $html;
}

function gallery_xss_install_die_handler() {
	add_filter('wp_die_handler', static function () {
		return static function ($message) {
			if (is_wp_error($message)) {
				$text = $message->get_error_message();
			} elseif (is_string($message)) {
				$text = wp_strip_all_tags($message);
			} else {
				$text = 'wp_die';
			}
			throw new RuntimeException($text);
		};
	});
}

/**
 * Save through wp-admin/post.php's editpost action: core nonce, then edit_post().
 *
 * @param array<string,string> $galleries
 * @param bool                 $include_gallery_nonce
 */
function gallery_xss_edit_post($post_id, $user_id, array $galleries, $content, $include_gallery_nonce) {
	wp_set_current_user($user_id);
	$payload = array(
		'post_ID' => (string) $post_id,
		'post_type' => 'wpfloorplans',
		'post_title' => 'Floor plan',
		'content' => $content,
		'post_status' => 'publish',
		'action' => 'editpost',
		'_wpnonce' => wp_create_nonce('update-post_' . $post_id),
	);
	if ($include_gallery_nonce) {
		$payload['wpfloorplans_gallery_boxes_nonce'] = wp_create_nonce(basename(dirname(__DIR__) . '/wp-floorplans.php'));
	}
	foreach ($galleries as $key => $value) {
		$payload[$key] = $value;
	}
	$_POST = add_magic_quotes($payload);
	$_GET = array();
	$_REQUEST = array_merge($_GET, $_POST);
	check_admin_referer('update-post_' . $post_id);
	return edit_post();
}

/**
 * Render the gallery block from templates/single-wpfloorplans.php as a visitor.
 */
function gallery_xss_render_public_page($post_id) {
	wp_set_current_user(0);
	$query = new WP_Query(array(
		'post_type' => 'wpfloorplans',
		'p' => $post_id,
	));
	$GLOBALS['wp_query'] = $query;
	$GLOBALS['wp_the_query'] = $query;
	$GLOBALS['post'] = null;

	ob_start();
	include dirname(__DIR__) . '/templates/single-wpfloorplans.php';
	$html = ob_get_clean();
	wp_reset_postdata();
	return $html;
}

global $wpfloorplans_gallery_boxes;
if (empty($wpfloorplans_gallery_boxes['fields']) || count($wpfloorplans_gallery_boxes['fields']) !== 3) {
	fwrite(STDERR, "Gallery meta box globals were not loaded from the plugin file.\n");
	exit(2);
}

$editor_id = gallery_xss_user('floorplan_editor', 'editor');
$author_id = gallery_xss_user('floorplan_author', 'author');
gallery_xss_install_die_handler();

wp_set_current_user($editor_id);
gallery_xss_expect(!current_user_can('unfiltered_html'), 'editor is denied unfiltered_html');
gallery_xss_expect(current_user_can('edit_pages'), 'editor can edit pages, the floor plan capability base');
$mapped = map_meta_cap('unfiltered_html', $editor_id);
gallery_xss_expect($mapped === array('do_not_allow'), 'unfiltered_html maps to do_not_allow for this editor');

$raw_script = '<script>window.__floorplanProbe=1</script>';
$upper_script = '<SCRIPT>window.__floorplanProbe=1</SCRIPT>';
$entity_script = '&lt;script&gt;window.__floorplanProbe=1&lt;/script&gt;';
$keys = array(
	'floorplan' => 'wpfloorplans_floorplan_floorplan_gallery',
	'photo' => 'wpfloorplans_floorplan_photo_gallery',
	'listings' => 'wpfloorplans_floorplan_listings_gallery',
);

$created = array();

function gallery_xss_new_plan($editor_id) {
	global $created;
	$_POST = array();
	$_REQUEST = array();
	wp_set_current_user($editor_id);
	$post_id = wp_insert_post(array(
		'post_type' => 'wpfloorplans',
		'post_status' => 'publish',
		'post_title' => 'Gallery XSS spec ' . wp_generate_password(8, false),
		'post_content' => 'Safe body',
		'post_author' => $editor_id,
	), true);
	if (is_wp_error($post_id)) {
		fwrite(STDERR, $post_id->get_error_message() . "\n");
		exit(2);
	}
	$created[] = (int) $post_id;
	return (int) $post_id;
}

try {
	$raw_post = gallery_xss_new_plan($editor_id);
	gallery_xss_expect(
		current_user_can('edit_post', $raw_post),
		'editor can edit the floor plan being saved'
	);
	gallery_xss_expect(get_post_status($raw_post) === 'publish', 'editor-created floor plan is public');

	gallery_xss_edit_post($raw_post, $editor_id, array(
		$keys['floorplan'] => $raw_script,
		$keys['photo'] => $raw_script,
		$keys['listings'] => $upper_script,
	), $raw_script, true);

	$stored_body = get_post_field('post_content', $raw_post);
	gallery_xss_expect(
		stripos($stored_body, '<script') === false,
		'the same raw script is stripped from post content for this editor'
	);

	$raw_page = gallery_xss_render_public_page($raw_post);
	gallery_xss_expect(
		gallery_xss_probe_scripts($raw_page) === 0,
		'public floor plan page does not run a raw or uppercase script from any gallery, got: ' . gallery_xss_gallery_fragment($raw_page)
	);

	$entity_post = gallery_xss_new_plan($editor_id);
	gallery_xss_edit_post($entity_post, $editor_id, array(
		$keys['floorplan'] => $entity_script,
		$keys['photo'] => $entity_script,
		$keys['listings'] => $entity_script,
	), $entity_script, true);

	$entity_body = get_post_field('post_content', $entity_post);
	gallery_xss_expect(
		gallery_xss_probe_scripts($entity_body) === 0,
		'entity-encoded script stays inert in post content'
	);
	$entity_page = gallery_xss_render_public_page($entity_post);
	gallery_xss_expect(
		gallery_xss_probe_scripts($entity_page) === 0,
		'public floor plan page does not decode entity-encoded gallery script tags, got: ' . gallery_xss_gallery_fragment($entity_page)
	);

	$nonce_post = gallery_xss_new_plan($editor_id);
	gallery_xss_edit_post($nonce_post, $editor_id, array(
		$keys['floorplan'] => $raw_script,
		$keys['photo'] => $entity_script,
		$keys['listings'] => $upper_script,
	), 'Safe body', false);
	$nonce_page = gallery_xss_render_public_page($nonce_post);
	gallery_xss_expect(
		gallery_xss_probe_scripts($nonce_page) === 0,
		'omitting the gallery nonce still must not publish live gallery script, got: ' . gallery_xss_gallery_fragment($nonce_page)
	);

	$rejected_post = gallery_xss_new_plan($editor_id);
	$before = array();
	foreach ($keys as $key) {
		$before[$key] = get_post_meta($rejected_post, $key, true);
	}
	wp_set_current_user($author_id);
	gallery_xss_expect(
		!current_user_can('edit_post', $rejected_post),
		'author cannot edit this floor plan'
	);
	$author_blocked = false;
	try {
		gallery_xss_edit_post($rejected_post, $author_id, array(
			$keys['floorplan'] => $raw_script,
			$keys['photo'] => $raw_script,
			$keys['listings'] => $raw_script,
		), $raw_script, true);
	} catch (RuntimeException $blocked) {
		$author_blocked = true;
	}
	gallery_xss_expect($author_blocked, 'author edit of the floor plan is refused');
	foreach ($keys as $name => $key) {
		gallery_xss_expect(
			get_post_meta($rejected_post, $key, true) === $before[$key],
			"author save does not write the {$name} gallery"
		);
	}
	gallery_xss_expect(
		gallery_xss_probe_scripts(gallery_xss_render_public_page($rejected_post)) === 0,
		'refused author save does not leave a gallery script on the public page'
	);
} catch (Throwable $error) {
	gallery_xss_fail('unexpected ' . get_class($error) . ': ' . $error->getMessage());
}

foreach ($created as $post_id) {
	wp_delete_post($post_id, true);
}

if ($failures) {
	fwrite(STDERR, count($failures) . " assertion(s) failed\n");
	exit(1);
}

fwrite(STDOUT, "all gallery XSS assertions passed\n");
exit(0);
