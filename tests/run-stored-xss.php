<?php
/**
 * Stored XSS in floor-plan detail fields.
 *
 * These tests exercise the plugin save handler and the public archive,
 * single, and detail helpers. They fail while detail fields are stored
 * and printed without sanitization or escaping, and pass once that output
 * can no longer run as markup.
 *
 * Run from the repository root:
 *   php tests/run-stored-xss.php
 *
 * WordPress is installed under /tmp because this plugin does not vendor it.
 * The plugin declares "Tested up to: 4.3". PHP 8.3 cannot boot WordPress 4.3,
 * so the harness runs WordPress 6.7.1. The save, kses, capability, and meta
 * functions that decide this bug were read at 4.3 and at 6.7.1; the relevant
 * behavior matches.
 *
 * Not covered: the three gallery helpers. They are wysiwyg fields that
 * intentionally print HTML after the_content, which is a different output
 * contract than the text detail fields. Floors is covered through
 * wpfloorplans_floors(); the archive and single templates do not call it.
 */

declare(strict_types=1);

const WPFP_WP_VERSION = '6.7.1';
const WPFP_SQLITE_VERSION = '2.1.16';
const WPFP_ROOT = '/tmp/wpfloorplans-wp';
const WPFP_PLUGIN_DIR = WPFP_ROOT . '/wp-content/plugins/wp-floorplans';
const WPFP_MARKER = 'Plan A';
const WPFP_IMG_PAYLOAD = 'Plan A <img src=x onerror=alert(1)>';
const WPFP_URL_BREAKOUT = 'http://example.test/" onmouseover="alert(1)';
const WPFP_JS_URL = 'javascript:alert(1)';

$failures = array();
$passes = array();

function wpfp_fail(string $name, string $message): void {
	global $failures;
	$failures[] = $name;
	fwrite(STDERR, "FAIL {$name}: {$message}\n");
}

function wpfp_pass(string $name): void {
	global $passes;
	$passes[] = $name;
	fwrite(STDOUT, "PASS {$name}\n");
}

function wpfp_assert(string $name, bool $condition, string $message): void {
	if ($condition) {
		wpfp_pass($name);
		return;
	}
	wpfp_fail($name, $message);
}

function wpfp_download(string $url, string $dest): void {
	if (file_exists($dest) && filesize($dest) > 0) {
		return;
	}
	$ch = curl_init($url);
	$fh = fopen($dest, 'wb');
	if ($ch === false || $fh === false) {
		throw new RuntimeException('Could not download ' . $url);
	}
	curl_setopt($ch, CURLOPT_FILE, $fh);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
	curl_setopt($ch, CURLOPT_FAILONERROR, true);
	$ok = curl_exec($ch);
	curl_close($ch);
	fclose($fh);
	if ($ok !== true) {
		throw new RuntimeException('Download failed: ' . $url);
	}
}

function wpfp_install_wordpress(): void {
	if (file_exists(WPFP_ROOT . '/wp-load.php') && file_exists(WPFP_ROOT . '/wp-content/db.php')) {
		return;
	}

	$tarball = '/tmp/wordpress-' . WPFP_WP_VERSION . '.tar.gz';
	wpfp_download('https://wordpress.org/wordpress-' . WPFP_WP_VERSION . '.tar.gz', $tarball);
	if (!is_dir('/tmp/wordpress-' . WPFP_WP_VERSION)) {
		$cmd = 'tar -xzf ' . escapeshellarg($tarball) . ' -C /tmp && mv /tmp/wordpress ' . escapeshellarg('/tmp/wordpress-' . WPFP_WP_VERSION);
		passthru($cmd, $status);
		if ($status !== 0) {
			throw new RuntimeException('Could not extract WordPress.');
		}
	}
	if (!is_dir(WPFP_ROOT)) {
		mkdir(WPFP_ROOT, 0777, true);
	}
	passthru('cp -a ' . escapeshellarg('/tmp/wordpress-' . WPFP_WP_VERSION) . '/. ' . escapeshellarg(WPFP_ROOT), $status);
	if ($status !== 0) {
		throw new RuntimeException('Could not copy WordPress into the test root.');
	}

	$sqlite_zip = '/tmp/sqlite-database-integration.' . WPFP_SQLITE_VERSION . '.zip';
	wpfp_download(
		'https://downloads.wordpress.org/plugin/sqlite-database-integration.' . WPFP_SQLITE_VERSION . '.zip',
		$sqlite_zip
	);
	$sqlite_stage = '/tmp/sqlite-database-integration-' . WPFP_SQLITE_VERSION;
	if (!is_dir($sqlite_stage)) {
		mkdir($sqlite_stage, 0777, true);
		passthru('unzip -q ' . escapeshellarg($sqlite_zip) . ' -d ' . escapeshellarg($sqlite_stage), $status);
		if ($status !== 0) {
			throw new RuntimeException('Could not extract the SQLite integration plugin.');
		}
	}
	$sqlite_src = $sqlite_stage . '/sqlite-database-integration';
	$sqlite_dest = WPFP_ROOT . '/wp-content/plugins/sqlite-database-integration';
	passthru('rm -rf ' . escapeshellarg($sqlite_dest) . ' && cp -a ' . escapeshellarg($sqlite_src) . ' ' . escapeshellarg($sqlite_dest), $status);
	if ($status !== 0) {
		throw new RuntimeException('Could not install the SQLite integration plugin.');
	}
	copy($sqlite_src . '/db.copy', WPFP_ROOT . '/wp-content/db.php');

	$theme = WPFP_ROOT . '/wp-content/themes/wpfp-blank';
	if (!is_dir($theme)) {
		mkdir($theme, 0777, true);
	}
	file_put_contents(
		$theme . '/style.css',
		"/*\nTheme Name: WPFP Blank\n*/\n"
	);
	file_put_contents($theme . '/index.php', "<?php\n");
	file_put_contents($theme . '/header.php', "<?php\n");
	file_put_contents($theme . '/footer.php', "<?php\n");

	$nonce_salts = array(
		'AUTH_KEY' => 'placeholder-not-a-secret',
		'SECURE_AUTH_KEY' => 'placeholder-not-a-secret',
		'LOGGED_IN_KEY' => 'placeholder-not-a-secret',
		'NONCE_KEY' => 'placeholder-not-a-secret',
		'AUTH_SALT' => 'placeholder-not-a-secret',
		'SECURE_AUTH_SALT' => 'placeholder-not-a-secret',
		'LOGGED_IN_SALT' => 'placeholder-not-a-secret',
		'NONCE_SALT' => 'placeholder-not-a-secret',
	);
	$defines = '';
	foreach ($nonce_salts as $name => $value) {
		$defines .= "define('" . $name . "', '" . $value . "');\n";
	}
	file_put_contents(
		WPFP_ROOT . '/wp-config.php',
		"<?php\n" .
		"define('DB_NAME', 'wpfp');\n" .
		"define('DB_USER', 'unused');\n" .
		"define('DB_PASSWORD', 'placeholder-not-a-secret');\n" .
		"define('DB_HOST', 'localhost');\n" .
		"define('DB_CHARSET', 'utf8');\n" .
		"define('DB_COLLATE', '');\n" .
		$defines .
		"\$table_prefix = 'wp_';\n" .
		"define('WP_DEBUG', true);\n" .
		"define('WP_DEBUG_DISPLAY', false);\n" .
		"if (!defined('ABSPATH')) {\n\tdefine('ABSPATH', __DIR__ . '/');\n}\n" .
		"require_once ABSPATH . 'wp-settings.php';\n"
	);
}

function wpfp_link_plugin(): void {
	if (is_link(WPFP_PLUGIN_DIR) || is_dir(WPFP_PLUGIN_DIR)) {
		if (is_link(WPFP_PLUGIN_DIR)) {
			$target = readlink(WPFP_PLUGIN_DIR);
			if ($target === dirname(__DIR__)) {
				return;
			}
			unlink(WPFP_PLUGIN_DIR);
		} else {
			return;
		}
	}
	symlink(dirname(__DIR__), WPFP_PLUGIN_DIR);
}

function wpfp_database_installed(): bool {
	$db = WPFP_ROOT . '/wp-content/database/.ht.sqlite';
	if (!file_exists($db)) {
		return false;
	}
	$pdo = new PDO('sqlite:' . $db);
	$stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='wp_options'");
	if ($stmt === false) {
		return false;
	}
	return $stmt->fetchColumn() !== false;
}

function wpfp_prepare_request(): void {
	$_SERVER['HTTP_HOST'] = 'example.test';
	$_SERVER['SERVER_NAME'] = 'example.test';
	$_SERVER['REQUEST_URI'] = '/';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['SERVER_PORT'] = '80';
}

function wpfp_finish_install(): void {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	if (!get_option('siteurl')) {
		wp_install(
			'WP Floorplans XSS Test',
			'wpfp-admin',
			'wpfp-admin@example.test',
			true,
			'',
			'placeholder-not-a-secret'
		);
		switch_theme('wpfp-blank');
	}

	$plugin = 'wp-floorplans/wp-floorplans.php';
	if (!is_plugin_active($plugin)) {
		$activated = activate_plugin($plugin);
		if (is_wp_error($activated)) {
			throw new RuntimeException($activated->get_error_message());
		}
	}

	if (!post_type_exists('wpfloorplans')) {
		wpfloorplans_floorplans_cpt();
	}
}

/**
 * @return array<int, array{key:string, helper:string, archive:bool, single:bool}>
 */
function wpfp_text_fields(): array {
	return array(
		array('key' => 'wpfloorplans_floorplan_style', 'helper' => 'wpfloorplans_style', 'archive' => true, 'single' => true),
		array('key' => 'wpfloorplans_floorplan_sqft', 'helper' => 'wpfloorplans_sqft', 'archive' => true, 'single' => true),
		array('key' => 'wpfloorplans_floorplan_beds', 'helper' => 'wpfloorplans_beds', 'archive' => true, 'single' => true),
		array('key' => 'wpfloorplans_floorplan_baths', 'helper' => 'wpfloorplans_baths', 'archive' => true, 'single' => true),
		array('key' => 'wpfloorplans_floorplan_floors', 'helper' => 'wpfloorplans_floors', 'archive' => false, 'single' => false),
		array('key' => 'wpfloorplans_floorplan_garages', 'helper' => 'wpfloorplans_garages', 'archive' => false, 'single' => true),
		array('key' => 'wpfloorplans_floorplan_price', 'helper' => 'wpfloorplans_price', 'archive' => true, 'single' => true),
	);
}

function wpfp_create_user(string $login, string $role): int {
	$existing = get_user_by('login', $login);
	if ($existing instanceof WP_User) {
		$user_id = (int) $existing->ID;
	} else {
		$user_id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass' => 'placeholder-not-a-secret',
				'user_email' => $login . '@example.test',
				'role' => $role,
			)
		);
		if (is_wp_error($user_id)) {
			throw new RuntimeException($user_id->get_error_message());
		}
		$user_id = (int) $user_id;
	}
	$user = new WP_User($user_id);
	$user->set_role($role);
	return $user_id;
}

function wpfp_create_floorplan(int $author_id): int {
	$_POST = array();
	$post_id = wp_insert_post(
		array(
			'post_type' => 'wpfloorplans',
			'post_status' => 'publish',
			'post_title' => 'Test floor plan ' . wp_generate_password(6, false),
			'post_content' => 'Visible description',
			'post_author' => $author_id,
		),
		true
	);
	if (is_wp_error($post_id)) {
		throw new RuntimeException($post_id->get_error_message());
	}
	return (int) $post_id;
}

/**
 * Save through wp_update_post so the real save_post callbacks run.
 *
 * $nonce_mode is "valid", "invalid", or "missing". A valid nonce is created
 * for $user_id, because WordPress binds nonces to the current user.
 *
 * @param array<string, string> $meta
 */
function wpfp_save_via_edit_form(int $post_id, int $user_id, array $meta, string $nonce_mode, string $post_content): void {
	wp_set_current_user($user_id);
	$_POST = array();
	if ($nonce_mode === 'valid') {
		$_POST['wpfloorplans_meta_box_nonce'] = wp_create_nonce('wp-floorplans.php');
	} elseif ($nonce_mode === 'invalid') {
		$_POST['wpfloorplans_meta_box_nonce'] = 'not-a-valid-nonce';
	} elseif ($nonce_mode !== 'missing') {
		throw new InvalidArgumentException('Unknown nonce mode ' . $nonce_mode);
	}
	foreach ($meta as $key => $value) {
		$_POST[$key] = $value;
	}
	$result = wp_update_post(
		array(
			'ID' => $post_id,
			'post_type' => 'wpfloorplans',
			'post_content' => $post_content,
			'post_status' => 'publish',
		),
		true
	);
	if (is_wp_error($result)) {
		throw new RuntimeException($result->get_error_message());
	}
}

function wpfp_render_helper(int $post_id, string $helper): string {
	global $post;
	$post = get_post($post_id);
	setup_postdata($post);
	ob_start();
	$helper();
	$html = (string) ob_get_clean();
	wp_reset_postdata();
	return $html;
}

function wpfp_render_template(int $post_id, string $template): string {
	global $wp_query, $wp_the_query, $post, $query_string;
	$wp_query = new WP_Query(
		array(
			'p' => $post_id,
			'post_type' => 'wpfloorplans',
			'posts_per_page' => 1,
		)
	);
	$wp_the_query = $wp_query;
	$post = get_post($post_id);
	$query_string = 'post_type=wpfloorplans&p=' . $post_id;
	if ($template === 'archive') {
		$wp_query->is_archive = true;
		$wp_query->is_post_type_archive = true;
		$wp_query->is_single = false;
		$wp_query->is_singular = false;
		$path = dirname(__DIR__) . '/templates/archive-wpfloorplans.php';
	} else {
		$wp_query->is_single = true;
		$wp_query->is_singular = true;
		$wp_query->is_archive = false;
		$path = dirname(__DIR__) . '/templates/single-wpfloorplans.php';
	}
	ob_start();
	include $path;
	return (string) ob_get_clean();
}

function wpfp_contains_live_img(string $html): bool {
	return (bool) preg_match('/<img\b/i', $html);
}

function wpfp_role_without_unfiltered_html(): string {
	$role_name = 'wpfp_site_editor';
	$editor = get_role('editor');
	if (!$editor instanceof WP_Role) {
		throw new RuntimeException('The editor role is missing.');
	}
	$caps = $editor->capabilities;
	unset($caps['unfiltered_html']);
	remove_role($role_name);
	add_role($role_name, 'Site Editor Without Unfiltered HTML', $caps);
	return $role_name;
}

function wpfp_test_editor_save_does_not_publish_live_markup(): void {
	$editor_id = wpfp_create_user('wpfp-editor', 'editor');
	$post_id = wpfp_create_floorplan($editor_id);
	$meta = array();
	foreach (wpfp_text_fields() as $field) {
		$meta[$field['key']] = WPFP_IMG_PAYLOAD;
	}
	$meta['wpfloorplans_floorplan_brochure'] = WPFP_URL_BREAKOUT;
	$meta['wpfloorplans_floorplan_virtual_tour'] = WPFP_JS_URL;

	wpfp_save_via_edit_form($post_id, $editor_id, $meta, 'valid', 'Visible description');
	wp_set_current_user(0);

	foreach (wpfp_text_fields() as $field) {
		$stored = (string) get_post_meta($post_id, $field['key'], true);
		wpfp_assert(
			'stored meta has no markup: ' . $field['key'],
			strpos($stored, '<') === false && strpos($stored, WPFP_MARKER) !== false,
			'stored value was ' . var_export($stored, true)
		);
		$html = wpfp_render_helper($post_id, $field['helper']);
		wpfp_assert(
			'helper does not emit a live image tag: ' . $field['helper'],
			strpos($html, WPFP_MARKER) !== false && !wpfp_contains_live_img($html),
			'helper output was ' . var_export($html, true)
		);
	}

	$archive = wpfp_render_template($post_id, 'archive');
	$single = wpfp_render_template($post_id, 'single');
	foreach (wpfp_text_fields() as $field) {
		if ($field['archive']) {
			wpfp_assert(
				'archive template does not emit a live image tag: ' . $field['helper'],
				strpos($archive, WPFP_MARKER) !== false && !wpfp_contains_live_img($archive),
				'archive output contained live markup'
			);
		}
		if ($field['single']) {
			wpfp_assert(
				'single template does not emit a live image tag: ' . $field['helper'],
				strpos($single, WPFP_MARKER) !== false && !wpfp_contains_live_img($single),
				'single output contained live markup'
			);
		}
	}

	wpfp_assert(
		'brochure href does not break out of the attribute',
		strpos($single, 'onmouseover=') === false && strpos($single, WPFP_URL_BREAKOUT) === false,
		'single template kept the brochure breakout payload'
	);
	wpfp_assert(
		'virtual tour href is not a javascript URL',
		!preg_match('/href\s*=\s*["\']\s*javascript:/i', $single),
		'single template kept a javascript URL in the virtual tour link'
	);
}

function wpfp_test_existing_meta_is_escaped_on_output(): void {
	$editor_id = wpfp_create_user('wpfp-editor', 'editor');
	$post_id = wpfp_create_floorplan($editor_id);
	foreach (wpfp_text_fields() as $field) {
		update_post_meta($post_id, $field['key'], WPFP_IMG_PAYLOAD);
	}
	update_post_meta($post_id, 'wpfloorplans_floorplan_brochure', WPFP_URL_BREAKOUT);
	update_post_meta($post_id, 'wpfloorplans_floorplan_virtual_tour', WPFP_JS_URL);
	wp_set_current_user(0);

	foreach (wpfp_text_fields() as $field) {
		$html = wpfp_render_helper($post_id, $field['helper']);
		wpfp_assert(
			'pre-stored meta is escaped by ' . $field['helper'],
			strpos($html, '&lt;') !== false && !wpfp_contains_live_img($html) && strpos($html, WPFP_MARKER) !== false,
			'helper output was ' . var_export($html, true)
		);
	}

	$single = wpfp_render_template($post_id, 'single');
	wpfp_assert(
		'pre-stored brochure value cannot break out of href',
		strpos($single, 'onmouseover=') === false,
		'single template rendered the brochure attribute breakout'
	);
	wpfp_assert(
		'pre-stored virtual tour value is not a javascript URL',
		!preg_match('/href\s*=\s*["\']\s*javascript:/i', $single),
		'single template rendered a javascript virtual tour URL'
	);
}

function wpfp_test_plain_detail_values_still_render(): void {
	$editor_id = wpfp_create_user('wpfp-editor', 'editor');
	$post_id = wpfp_create_floorplan($editor_id);
	$meta = array(
		'wpfloorplans_floorplan_style' => 'Ranch',
		'wpfloorplans_floorplan_sqft' => '2400',
		'wpfloorplans_floorplan_beds' => '3',
		'wpfloorplans_floorplan_baths' => '2.5',
		'wpfloorplans_floorplan_floors' => '2',
		'wpfloorplans_floorplan_garages' => '1',
		'wpfloorplans_floorplan_price' => '$450,000',
		'wpfloorplans_floorplan_brochure' => 'https://example.test/brochure.pdf',
		'wpfloorplans_floorplan_virtual_tour' => 'https://example.test/tour',
	);
	wpfp_save_via_edit_form($post_id, $editor_id, $meta, 'valid', 'Visible description');
	wp_set_current_user(0);
	$html = wpfp_render_helper($post_id, 'wpfloorplans_style');
	$single = wpfp_render_template($post_id, 'single');
	wpfp_assert(
		'plain style text is still displayed',
		strpos($html, 'Ranch') !== false,
		'style helper output was ' . var_export($html, true)
	);
	wpfp_assert(
		'plain brochure URL is still linked',
		strpos($single, 'https://example.test/brochure.pdf') !== false,
		'single template dropped the brochure URL'
	);
	wpfp_assert(
		'plain virtual tour URL is still linked',
		strpos($single, 'https://example.test/tour') !== false,
		'single template dropped the virtual tour URL'
	);
}

function wpfp_test_missing_or_invalid_nonce_does_not_save(): void {
	$editor_id = wpfp_create_user('wpfp-editor', 'editor');
	$post_id = wpfp_create_floorplan($editor_id);
	update_post_meta($post_id, 'wpfloorplans_floorplan_style', 'Original');

	wpfp_save_via_edit_form(
		$post_id,
		$editor_id,
		array('wpfloorplans_floorplan_style' => WPFP_IMG_PAYLOAD),
		'missing',
		'Visible description'
	);
	$stored = (string) get_post_meta($post_id, 'wpfloorplans_floorplan_style', true);
	wpfp_assert(
		'missing meta box nonce does not save detail fields',
		$stored === 'Original',
		'style meta became ' . var_export($stored, true)
	);

	update_post_meta($post_id, 'wpfloorplans_floorplan_style', 'Original');
	wpfp_save_via_edit_form(
		$post_id,
		$editor_id,
		array('wpfloorplans_floorplan_style' => WPFP_IMG_PAYLOAD),
		'invalid',
		'Visible description'
	);
	$stored = (string) get_post_meta($post_id, 'wpfloorplans_floorplan_style', true);
	wpfp_assert(
		'invalid meta box nonce does not save detail fields',
		$stored === 'Original',
		'style meta became ' . var_export($stored, true)
	);
}

function wpfp_test_user_who_cannot_edit_pages_cannot_store_markup(): void {
	$editor_id = wpfp_create_user('wpfp-editor', 'editor');
	$author_id = wpfp_create_user('wpfp-author', 'author');
	$subscriber_id = wpfp_create_user('wpfp-subscriber', 'subscriber');
	$post_id = wpfp_create_floorplan($editor_id);
	update_post_meta($post_id, 'wpfloorplans_floorplan_style', 'Original');

	foreach (array('author' => $author_id, 'subscriber' => $subscriber_id) as $role => $user_id) {
		wpfp_save_via_edit_form(
			$post_id,
			$user_id,
			array('wpfloorplans_floorplan_style' => WPFP_IMG_PAYLOAD),
			'valid',
			'Visible description'
		);
		$stored = (string) get_post_meta($post_id, 'wpfloorplans_floorplan_style', true);
		wpfp_assert(
			$role . ' cannot store detail markup',
			$stored === 'Original',
			'style meta became ' . var_export($stored, true)
		);
	}
}

function wpfp_test_user_without_unfiltered_html_bypasses_post_kses(): void {
	$role = wpfp_role_without_unfiltered_html();
	$user_id = wpfp_create_user('wpfp-site-editor', $role);
	wp_set_current_user($user_id);
	if (current_user_can('unfiltered_html')) {
		throw new RuntimeException('Precondition failed: the site-editor stand-in still has unfiltered_html.');
	}
	if (!current_user_can('edit_pages')) {
		throw new RuntimeException('Precondition failed: the site-editor stand-in cannot edit pages.');
	}

	$post_id = wpfp_create_floorplan($user_id);
	wpfp_save_via_edit_form(
		$post_id,
		$user_id,
		array('wpfloorplans_floorplan_style' => WPFP_IMG_PAYLOAD),
		'valid',
		WPFP_IMG_PAYLOAD
	);

	$content = (string) get_post($post_id)->post_content;
	if (stripos($content, 'onerror') !== false) {
		throw new RuntimeException(
			'Precondition failed: post content still contains an event handler, so kses did not run. Content was ' . var_export($content, true)
		);
	}

	$stored = (string) get_post_meta($post_id, 'wpfloorplans_floorplan_style', true);
	wp_set_current_user(0);
	$html = wpfp_render_helper($post_id, 'wpfloorplans_style');
	wpfp_assert(
		'user without unfiltered_html cannot persist markup in style meta',
		strpos($stored, '<') === false && strpos($stored, WPFP_MARKER) !== false,
		'style meta was ' . var_export($stored, true) . ' while post content was filtered to ' . var_export($content, true)
	);
	wpfp_assert(
		'user without unfiltered_html does not publish a live style tag',
		strpos($html, WPFP_MARKER) !== false && !wpfp_contains_live_img($html),
		'style helper output was ' . var_export($html, true)
	);
}

wpfp_install_wordpress();
wpfp_link_plugin();
wpfp_prepare_request();
$wpfp_installing = !wpfp_database_installed();
if ($wpfp_installing) {
	define('WP_INSTALLING', true);
}
define('WP_USE_THEMES', false);
require WPFP_ROOT . '/wp-load.php';
wpfp_finish_install();
if ($wpfp_installing) {
	passthru(PHP_BINARY . ' ' . escapeshellarg(__FILE__), $wpfp_status);
	exit($wpfp_status);
}

global $wpfloorplans_meta_box;
if (!is_array($wpfloorplans_meta_box) || empty($wpfloorplans_meta_box['fields'])) {
	throw new RuntimeException('Plugin detail fields were not loaded as globals. The save path under test did not initialize.');
}

wpfp_test_editor_save_does_not_publish_live_markup();
wpfp_test_existing_meta_is_escaped_on_output();
wpfp_test_plain_detail_values_still_render();
wpfp_test_missing_or_invalid_nonce_does_not_save();
wpfp_test_user_who_cannot_edit_pages_cannot_store_markup();
wpfp_test_user_without_unfiltered_html_bypasses_post_kses();

echo "\n" . count($passes) . " passed, " . count($failures) . " failed\n";
exit(count($failures) > 0 ? 1 : 0);
