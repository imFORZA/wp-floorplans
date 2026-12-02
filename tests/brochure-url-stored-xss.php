<?php
/**
 * Stored XSS through floor plan brochure and virtual tour URLs.
 *
 * Fails while a user who can edit a floor plan can store a javascript URL or
 * an href breakout and the public single template (and the details metabox)
 * emit that value. Passes once those two fields are saved with esc_url_raw
 * limited to http and https, and printed with esc_url so the stored value
 * and both outputs stay inside an http(s) URL.
 *
 * Sibling outputs that use the same unsanitized save but are not URL hrefs
 * are not asserted here: style, square footage, bedrooms, baths, floors,
 * garages, and price (single and archive templates, and their metabox
 * inputs), and the three gallery wysiwyg fields.
 *
 * Run:
 *   WP_ROOT=/path/to/wordpress php tests/brochure-url-stored-xss.php
 *
 * The WordPress install must load this plugin (wp-content/plugins/wp-floorplans
 * pointing at this repository) and have it active.
 */

if (PHP_SAPI !== 'cli') {
	fwrite(STDERR, "Run this file from the CLI.\n");
	exit(1);
}

$wp_root = getenv('WP_ROOT');
if (!$wp_root || !is_file($wp_root . '/wp-load.php')) {
	fwrite(STDERR, "Set WP_ROOT to a WordPress install that has this plugin active.\n");
	exit(1);
}

define('WP_USE_THEMES', true);
require $wp_root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/post.php';

if (!function_exists('wpfloorplans_save_data') || !post_type_exists('wpfloorplans')) {
	fwrite(STDERR, "The floor plans plugin is not active in this WordPress install.\n");
	exit(1);
}

$failures = array();

function fail($name, $detail) {
	global $failures;
	$failures[] = $name;
	fwrite(STDOUT, "FAIL {$name}: {$detail}\n");
}

function pass($name) {
	fwrite(STDOUT, "PASS {$name}\n");
}

add_filter('wp_die_handler', function () {
	return static function ($message) {
		if (is_wp_error($message)) {
			$message = $message->get_error_message();
		} elseif (is_array($message) || is_object($message)) {
			$message = 'denied';
		}
		throw new RuntimeException(wp_strip_all_tags((string) $message));
	};
});

function floorplan_user($login, $role) {
	$existing = get_user_by('login', $login);
	if ($existing) {
		return (int) $existing->ID;
	}
	$user_id = wp_insert_user(array(
		'user_login' => $login,
		'user_pass' => wp_generate_password(24),
		'user_email' => $login . '@example.com',
		'role' => $role,
	));
	if (is_wp_error($user_id)) {
		fwrite(STDERR, $user_id->get_error_message() . "\n");
		exit(1);
	}
	return (int) $user_id;
}

function new_floorplan($author_id, $title) {
	wp_set_current_user($author_id);
	$post_id = wp_insert_post(array(
		'post_type' => 'wpfloorplans',
		'post_status' => 'publish',
		'post_title' => $title,
		'post_content' => 'Floor plan body',
		'post_author' => $author_id,
	), true);
	if (is_wp_error($post_id)) {
		fwrite(STDERR, $post_id->get_error_message() . "\n");
		exit(1);
	}
	return (int) $post_id;
}

/**
 * Same gate as wp-admin/post.php case 'editpost': core nonce, then edit_post(),
 * which fires save_post and the plugin's wpfloorplans_save_data.
 */
function save_floorplan_edit($post_id, $user_id, $brochure, $tour, $content) {
	wp_set_current_user($user_id);
	$_POST = array(
		'post_ID' => (string) $post_id,
		'action' => 'editpost',
		'post_title' => 'Floor plan ' . $post_id,
		'content' => $content,
		'post_status' => 'publish',
		'_wpnonce' => wp_create_nonce('update-post_' . $post_id),
		'wpfloorplans_meta_box_nonce' => wp_create_nonce('wp-floorplans.php'),
		'wpfloorplans_floorplan_brochure' => $brochure,
		'wpfloorplans_floorplan_virtual_tour' => $tour,
	);
	$_POST = add_magic_quotes($_POST);
	$_REQUEST = $_POST;
	$_GET = array();

	check_admin_referer('update-post_' . $post_id);
	$result = edit_post();
	$_POST = array();
	$_REQUEST = array();
	return $result;
}

function render_single_floorplan($post_id) {
	wp_set_current_user(0);
	$query = new WP_Query(array(
		'post_type' => 'wpfloorplans',
		'p' => $post_id,
		'post_status' => 'publish',
	));
	if (!$query->have_posts()) {
		$query = new WP_Query(array(
			'post_type' => 'wpfloorplans',
			'post__in' => array($post_id),
			'post_status' => 'publish',
		));
	}
	$query->is_single = true;
	$query->is_singular = true;
	$query->is_home = false;
	$query->is_archive = false;
	$query->is_page = false;
	$GLOBALS['wp_query'] = $query;
	$GLOBALS['wp_the_query'] = $query;
	$GLOBALS['post'] = get_post($post_id);
	$template = wpfloorplans_templates(get_stylesheet_directory() . '/index.php');
	ob_start();
	include $template;
	return ob_get_clean();
}

function button_section($html) {
	if (!preg_match('/<div class="wpfloorplans-single-buttons">(.*?)<\/div>\s*<!--\/wpfloorplans-single-buttons-->/s', $html, $match)) {
		return null;
	}
	return $match[1];
}

function assert_links_are_http($name, $html) {
	$section = button_section($html);
	if ($section === null) {
		fail($name, "buttons markup missing or broken out of the container\n" . excerpt_buttons($html));
		return;
	}
	if (preg_match('/<(?!\/?a\b)[a-z!\/]/i', $section)) {
		fail($name, "unexpected markup in the button container: " . trim($section));
		return;
	}
	if (!preg_match_all('/<a\b([^>]*)>(.*?)<\/a>/s', $section, $anchors, PREG_SET_ORDER)) {
		pass($name);
		return;
	}
	foreach ($anchors as $anchor) {
		if (!preg_match('/\bhref="([^"]*)"/', $anchor[1], $href_match)) {
			fail($name, 'anchor has no double-quoted href: ' . $anchor[0]);
			return;
		}
		$href = $href_match[1];
		if ($href !== '' && !preg_match('#\Ahttps?://#i', $href)) {
			fail($name, 'href is not an http(s) URL: ' . $href);
			return;
		}
		if (preg_match('/\son[a-z0-9_-]+\s*=/i', $anchor[1])) {
			fail($name, 'event handler on the link: ' . $anchor[0]);
			return;
		}
	}
	pass($name);
}

function assert_link_href($name, $html, $label, $expected) {
	$section = button_section($html);
	if ($section === null) {
		fail($name, 'buttons container missing');
		return;
	}
	$pattern = '/<a class="wpfloorplans-btn" href="([^"]*)" target="_blank">' . preg_quote($label, '/') . '<\/a>/';
	if (!preg_match($pattern, $section, $match)) {
		fail($name, "missing {$label} link in: " . trim($section));
		return;
	}
	if ($match[1] !== $expected) {
		fail($name, "href is {$match[1]}");
		return;
	}
	pass($name);
}

function assert_stored_http_url($name, $post_id, $meta_key) {
	$value = get_post_meta($post_id, $meta_key, true);
	if ($value === '' || $value === false || $value === null) {
		pass($name);
		return;
	}
	if (!is_string($value) || !preg_match('#\Ahttps?://[^\s"\'<>]*\z#i', $value)) {
		fail($name, $meta_key . ' stored as ' . var_export($value, true));
		return;
	}
	pass($name);
}

function assert_metabox_urls($name, $post_id) {
	$GLOBALS['post'] = get_post($post_id);
	ob_start();
	wpfloorplans_show_box();
	$html = ob_get_clean();
	foreach (array('wpfloorplans_floorplan_brochure', 'wpfloorplans_floorplan_virtual_tour') as $field_id) {
		$pattern = '/<input type="text" name="' . $field_id . '" id="' . $field_id . '" value="([^"]*)" size="20"/';
		if (!preg_match($pattern, $html, $match)) {
			fail($name, $field_id . ' input is not a single quoted value');
			return;
		}
		if ($match[1] !== '' && !preg_match('#\Ahttps?://#i', $match[1])) {
			fail($name, $field_id . ' value is ' . $match[1]);
			return;
		}
	}
	pass($name);
}

function excerpt_buttons($html) {
	$pos = strpos($html, 'wpfloorplans-single-buttons');
	if ($pos === false) {
		return substr($html, 0, 400);
	}
	return substr($html, max(0, $pos - 80), 500);
}

// Default single-site editors have unfiltered_html. Put it back in case a
// previous run removed it, then reload the current user so the role cache
// and the KSES filters match the role.
get_role('editor')->add_cap('unfiltered_html');
wp_set_current_user(0);

$admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => array('ID')));
if (!$admins) {
	fwrite(STDERR, "No administrator exists in this WordPress install.\n");
	exit(1);
}
$admin_id = (int) $admins[0]->ID;
$editor_id = floorplan_user('floorplan-editor', 'editor');
$author_id = floorplan_user('floorplan-author', 'author');
$subscriber_id = floorplan_user('floorplan-subscriber', 'subscriber');

$https_brochure = 'https://cdn.example.com/plans/brochure.pdf';
$https_tour = 'https://tours.example.com/walkthrough';
$breakout = '"><img src=x onerror=alert(1)>';
$javascript_url = 'javascript:alert(1)';
$javascript_mixed = 'JaVaScRiPt:alert(1)';
$data_url = 'data:text/html,floorplan';
$ftp_url = 'ftp://files.example.com/plan.pdf';

// Legitimate http(s) URLs still round-trip into the public link.
$safe_id = new_floorplan($editor_id, 'Safe plan');
save_floorplan_edit($safe_id, $editor_id, $https_brochure, $https_tour, 'Safe body');
$safe_html = render_single_floorplan($safe_id);
assert_link_href('https brochure href is preserved', $safe_html, 'View Brochure', $https_brochure);
assert_link_href('https virtual tour href is preserved', $safe_html, 'Virtual Tour', $https_tour);
assert_stored_http_url('https brochure is stored as an http(s) URL', $safe_id, 'wpfloorplans_floorplan_brochure');
assert_stored_http_url('https virtual tour is stored as an http(s) URL', $safe_id, 'wpfloorplans_floorplan_virtual_tour');

// Quote breakout on the brochure link, javascript URL on the tour link.
$attack_id = new_floorplan($editor_id, 'Attack plan');
save_floorplan_edit($attack_id, $editor_id, $breakout, $javascript_url, 'Attack body');
$attack_html = render_single_floorplan($attack_id);
assert_links_are_http('brochure breakout and tour javascript URL stay inside http(s) hrefs', $attack_html);
assert_stored_http_url('brochure breakout is not stored raw', $attack_id, 'wpfloorplans_floorplan_brochure');
assert_stored_http_url('tour javascript URL is not stored raw', $attack_id, 'wpfloorplans_floorplan_virtual_tour');
wp_set_current_user($admin_id);
assert_metabox_urls('details metabox keeps brochure and tour values inside the value attribute', $attack_id);

// The two fields share one save loop and one template pattern. Swap the payloads.
$swapped_id = new_floorplan($editor_id, 'Swapped plan');
save_floorplan_edit($swapped_id, $editor_id, $javascript_mixed, $breakout, 'Swapped body');
$swapped_html = render_single_floorplan($swapped_id);
assert_links_are_http('tour breakout and brochure javascript URL stay inside http(s) hrefs', $swapped_html);
assert_stored_http_url('brochure javascript URL is not stored raw', $swapped_id, 'wpfloorplans_floorplan_brochure');
assert_stored_http_url('tour breakout is not stored raw', $swapped_id, 'wpfloorplans_floorplan_virtual_tour');
wp_set_current_user($admin_id);
assert_metabox_urls('details metabox keeps swapped brochure and tour values inside the value attribute', $swapped_id);

// Schemes other than http and https are not links.
$scheme_id = new_floorplan($editor_id, 'Scheme plan');
save_floorplan_edit($scheme_id, $editor_id, $data_url, $ftp_url, 'Scheme body');
$scheme_html = render_single_floorplan($scheme_id);
assert_links_are_http('data and ftp brochure and tour URLs are not used as hrefs', $scheme_html);
assert_stored_http_url('data URL is not stored as the brochure', $scheme_id, 'wpfloorplans_floorplan_brochure');
assert_stored_http_url('ftp URL is not stored as the virtual tour', $scheme_id, 'wpfloorplans_floorplan_virtual_tour');

// A user who cannot edit the floor plan cannot replace its URLs.
$protected_id = new_floorplan($editor_id, 'Protected plan');
update_post_meta($protected_id, 'wpfloorplans_floorplan_brochure', $https_brochure);
update_post_meta($protected_id, 'wpfloorplans_floorplan_virtual_tour', $https_tour);
foreach (array('author' => $author_id, 'subscriber' => $subscriber_id) as $role_name => $user_id) {
	$denied = false;
	try {
		save_floorplan_edit($protected_id, $user_id, $breakout, $javascript_url, 'Denied body');
	} catch (RuntimeException $denied_edit) {
		$denied = true;
	}
	$brochure_after = get_post_meta($protected_id, 'wpfloorplans_floorplan_brochure', true);
	$tour_after = get_post_meta($protected_id, 'wpfloorplans_floorplan_virtual_tour', true);
	$content_after = get_post_field('post_content', $protected_id);
	if (!$denied || $brochure_after !== $https_brochure || $tour_after !== $https_tour || $content_after === 'Denied body') {
		fail(
			$role_name . ' cannot change floor plan URLs',
			'denied=' . var_export($denied, true) . ' brochure=' . var_export($brochure_after, true)
		);
	} else {
		pass($role_name . ' cannot change floor plan URLs');
	}
}

// Saving one floor plan does not write the other floor plan's URLs.
$other_id = new_floorplan($editor_id, 'Other plan');
update_post_meta($other_id, 'wpfloorplans_floorplan_brochure', $https_brochure);
update_post_meta($other_id, 'wpfloorplans_floorplan_virtual_tour', $https_tour);
save_floorplan_edit($attack_id, $editor_id, $breakout, $javascript_url, 'Attack body again');
$other_brochure = get_post_meta($other_id, 'wpfloorplans_floorplan_brochure', true);
$other_tour = get_post_meta($other_id, 'wpfloorplans_floorplan_virtual_tour', true);
if ($other_brochure !== $https_brochure || $other_tour !== $https_tour) {
	fail('edit updates only the authorized floor plan', 'other brochure=' . var_export($other_brochure, true));
} else {
	pass('edit updates only the authorized floor plan');
}

// Without unfiltered_html, post content is KSES-filtered and the URL fields are not.
// Multisite denies that capability to non-super-admins; removing it here is the same check.
$editor_role = get_role('editor');
$editor_role->remove_cap('unfiltered_html');
wp_set_current_user(0);
wp_set_current_user($editor_id);
if (current_user_can('unfiltered_html')) {
	fwrite(STDERR, "Removing unfiltered_html from the editor role did not take effect.\n");
	exit(1);
}
$filtered_id = new_floorplan($editor_id, 'Filtered content plan');
$content_payload = '<script>contentprobe</script><p>visible paragraph</p>';
save_floorplan_edit($filtered_id, $editor_id, $breakout, $javascript_url, $content_payload);
$stored_content = get_post_field('post_content', $filtered_id);
if (stripos($stored_content, '<script') !== false || stripos($stored_content, 'visible paragraph') === false) {
	fail('editor without unfiltered_html cannot store a script in post content', var_export($stored_content, true));
} else {
	pass('editor without unfiltered_html cannot store a script in post content');
}
$filtered_html = render_single_floorplan($filtered_id);
assert_links_are_http('editor without unfiltered_html still cannot inject brochure or tour markup', $filtered_html);
assert_stored_http_url('editor without unfiltered_html does not store a brochure breakout', $filtered_id, 'wpfloorplans_floorplan_brochure');
assert_stored_http_url('editor without unfiltered_html does not store a tour javascript URL', $filtered_id, 'wpfloorplans_floorplan_virtual_tour');

fwrite(STDOUT, count($failures) . " failed\n");
exit($failures ? 1 : 0);
