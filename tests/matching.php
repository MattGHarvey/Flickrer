<?php
// Run with: php tests/matching.php (requires the EXIF and GD extensions).
define('ABSPATH', __DIR__);
define('HOUR_IN_SECONDS', 3600);

class WP_Error {
    private $message;
    public function __construct($code, $message) { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
class WP_Post {
    public $ID;
    public $post_type;
    public $post_status;
    public $post_title;
    public $post_content;
}
class Json_Response extends Exception {
    public $success;
    public $data;
    public function __construct($success, $data) { $this->success = $success; $this->data = $data; }
}
class WP_Query {
    public $posts;
    public $max_num_pages;
    public function __construct($args) {
        global $query_posts, $last_query, $query_pages;
        $last_query = $args;
        $this->posts = $query_posts;
        $this->max_num_pages = $query_pages;
    }
}

$settings = array('api_key' => 'key', 'api_secret' => 'secret', 'oauth_token' => 'token', 'oauth_token_secret' => 'secret');
$admin = true;
$can_edit = true;
$meta = '';
$meta_save_fails = false;
$meta_delete_fails = false;
$options = array();
$notice = array();
$responses = array();
$requests = array();
$post = (object) array('ID' => 42, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => '  Summer  Day ', 'post_content' => '');
$query_posts = array($post);
$last_query = array();
$query_pages = 1;
$last_pagination = array();
$actions = array();
$filters = array();
$screen_options = array();
$user_options = array();
$enqueued_scripts = array();
$previous_post = null;
$next_post = null;
$image_path = '';
$redirect_url = '';
$screen_base = 'post';

function add_action($name, $callback, ...$args) { global $actions; $actions[$name] = $callback; }
function add_filter($name, $callback, ...$args) { global $filters; $filters[$name] = $callback; }
function apply_filters($name, $value, ...$args) {
    global $filters;
    return isset($filters[$name]) ? call_user_func($filters[$name], $value, ...$args) : $value;
}
function add_screen_option($name, $args) { global $screen_options; $screen_options[$name] = $args; }
function get_user_option($name) { global $user_options; return isset($user_options[$name]) ? $user_options[$name] : false; }
function add_options_page(...$args) {}
function add_submenu_page(...$args) { return 'settings_page_flickrer-photo-matches'; }
function wp_enqueue_script($handle, ...$args) { global $enqueued_scripts; $enqueued_scripts[] = $handle; }
function wp_localize_script(...$args) {}
function wp_create_nonce($action) { return 'bulk'; }
function plugins_url($path, $file) { return 'https://example.test/plugins/' . $path; }
function get_option($key, $default = false) {
    global $settings, $options;
    return $key === 'flickrer_to_flickr_settings' ? $settings : (isset($options[$key]) ? $options[$key] : $default);
}
function add_option($key, $value, $deprecated = '', $autoload = null) {
    global $options;
    if (isset($options[$key])) { return false; }
    $options[$key] = $value;
    return true;
}
function wp_cache_delete($key, $group = '') { return true; }
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_strip_all_tags($value) { return strip_tags($value); }
function get_post_thumbnail_id($id) { return 1; }
function get_attached_file($id) { global $image_path; return $image_path; }
function wp_generate_password() { return 'nonce'; }
function wp_remote_get($url, $args) {
    global $responses, $requests;
    parse_str(parse_url($url, PHP_URL_QUERY), $params);
    $requests[] = $params;
    $response = array_shift($responses);
    if (is_wp_error($response)) { return $response; }
    return array('code' => 200, 'body' => json_encode($response));
}
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function is_singular($type) { return true; }
function in_the_loop() { return true; }
function is_main_query() { return true; }
function current_user_can($capability, ...$args) {
    global $admin, $can_edit;
    return $admin && ($capability !== 'edit_post' || $can_edit);
}
function get_the_ID() { return 42; }
function get_current_user_id() { return 7; }
function get_transient($key) { global $notice; return isset($notice[$key]) ? $notice[$key] : false; }
function set_transient($key, $value, $expiry) { global $notice; $notice[$key] = $value; }
function delete_transient($key) { global $notice; unset($notice[$key]); }
function get_post_meta($id, $key, $single) { global $meta; return $meta; }
function add_post_meta($id, $key, $value, $unique) {
    global $meta;
    if ($meta !== '') { return false; }
    $meta = $value;
    return 1;
}
function update_post_meta($id, $key, $value) {
    global $meta, $meta_save_fails;
    if ($meta_save_fails || $meta === $value) { return false; }
    $meta = $value;
    return 1;
}
function delete_post_meta($id, $key) {
    global $meta, $meta_delete_fails;
    if ($meta_delete_fails || $meta === '') { return false; }
    $meta = '';
    return true;
}
function metadata_exists($type, $id, $key) { global $meta; return $meta !== ''; }
function wp_parse_url($url) { return parse_url($url); }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_url($value) { return esc_html($value); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($key, $value, $url) { return $url . (strpos($url, '?') === false ? '?' : '&') . rawurlencode($key) . '=' . rawurlencode($value); }
function paginate_links($args) { global $last_pagination; $last_pagination = $args; return ''; }
function wp_kses_post($value) { return $value; }
function attachment_url_to_postid($src) { return 0; }
function wp_get_attachment_image_url($id, $size) { return false; }
function get_the_post_thumbnail_url($id, $size) { return 'https://example.test/featured.jpg'; }
function wp_nonce_field($action, $name = '_wpnonce', $referer = true, $echo = true) {
    $field = '<input type="hidden" name="' . $name . '" value="valid">';
    if ($echo) { echo $field; }
    return $field;
}
function absint($value) { return abs((int) $value); }
function wp_unslash($value) { return $value; }
function check_admin_referer($action) {
    $expected = strpos($action, 'flickrer_set_flickr_photo_') === 0 ? 'manual'
        : (strpos($action, 'flickrer_clear_flickr_photo_') === 0 ? 'clear' : 'valid');
    if (!isset($_POST['_wpnonce']) || $_POST['_wpnonce'] !== $expected) { throw new Exception('nonce'); }
}
function check_ajax_referer($action, $key, $die) { return isset($_POST[$key]) && $_POST[$key] === 'bulk'; }
function wp_send_json_error($data, $status = null) { throw new Json_Response(false, $data); }
function wp_send_json_success($data, $status = null) { throw new Json_Response(true, $data); }
function wp_die($message) { throw new Exception($message); }
function get_post($id) { global $post; return $post; }
function get_post_time($format, $gmt, $post) { return 0; }
function get_current_screen() { global $screen_base; return (object) array('base' => $screen_base); }
function get_edit_post_link($id, $context) { return 'https://example.test/wp-admin/post.php?post=' . $id . '&action=edit'; }
function is_user_logged_in() { return true; }
function get_previous_post() { global $previous_post; return $previous_post; }
function get_next_post() { global $next_post; return $next_post; }
function get_permalink($post) {
    if (is_object($post)) { return 'https://example.test/post/' . $post->ID . '/'; }
    return 'https://example.test/post/';
}
function wp_safe_redirect($url) { global $redirect_url; $redirect_url = $url; throw new Exception('redirect'); }

require dirname(__DIR__) . '/flickerer/flickerer.php';

function expect($condition, $message) {
    if (!$condition) {
        throw new Exception($message);
    }
}
function photo($id, $title = 'Summer Day', $date = '2021-05-06 12:34:56', $granularity = '0', $media = 'photo') {
    return array('id' => $id, 'title' => $title, 'datetaken' => $date, 'datetakengranularity' => $granularity, 'media' => $media);
}
function page($photos, $pages = 1) {
    return array('stat' => 'ok', 'photos' => array('pages' => $pages, 'photo' => $photos));
}
function match_photo($plugin, $post) {
    $method = new ReflectionMethod($plugin, 'find_matching_flickr_photo');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invoke($plugin, $post);
}
function submit_match($plugin) {
    try {
        $plugin->handle_match_flickr_photo();
    } catch (Exception $exception) {
        return $exception->getMessage();
    }
    throw new Exception('Handler did not redirect.');
}
function submit_manual($plugin) {
    try {
        $plugin->handle_set_flickr_photo();
    } catch (Exception $exception) {
        return $exception->getMessage();
    }
    throw new Exception('Handler did not redirect.');
}
function submit_clear($plugin) {
    try {
        $plugin->handle_clear_flickr_photo();
    } catch (Exception $exception) {
        return $exception->getMessage();
    }
    throw new Exception('Handler did not redirect.');
}
function submit_bulk($plugin) {
    try {
        $plugin->handle_bulk_match();
    } catch (Json_Response $response) {
        return $response;
    }
    throw new Exception('Bulk handler did not return JSON.');
}

if (!function_exists('imagecreatetruecolor') || !function_exists('exif_read_data')) {
    throw new Exception('The GD and EXIF extensions are required for these tests.');
}

$image_path = tempnam(sys_get_temp_dir(), 'flickrer-test-');
try {
    $image = imagecreatetruecolor(1, 1);
    ob_start();
    imagejpeg($image);
    $jpeg = ob_get_clean();
    $tiff = 'II' . pack('vV', 42, 8)
        . pack('v', 1) . pack('vvVV', 0x8769, 4, 1, 26) . pack('V', 0)
        . pack('v', 1) . pack('vvVV', 0x9003, 2, 20, 44) . pack('V', 0)
        . "2021:05:06 12:34:56\0";
    $exif = "Exif\0\0" . $tiff;
    file_put_contents($image_path, substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));
    $plugin = new Flickrer_To_Flickr();

    $responses = array(page(array(photo('123', 'summer day'))));
    expect(match_photo($plugin, $post) === '123', 'Expected normalized title and exact capture time to match.');
    expect($requests[0]['user_id'] === 'me' && $requests[0]['min_taken_date'] === '2021-05-06 12:34:56' && $requests[0]['max_taken_date'] === '2021-05-06 12:34:56', 'Expected an authenticated, capture-time bounded search.');
    $post->post_title = "Dad's Photo";
    foreach (array("Dad\u{2019}s Photo", 'Dad&#8217;s Photo', "Dad\u{02BC}s Photo", "Dad\u{FF07}s Photo") as $flickr_title) {
        $responses = array(page(array(photo('123', $flickr_title))));
        expect(match_photo($plugin, $post) === '123', 'Equivalent apostrophes should match across WordPress and Flickr titles.');
    }
    $post->post_title = "Dad\u{2018}s Photo";
    $responses = array(page(array(photo('123', 'Dad&#039;s Photo'))));
    expect(match_photo($plugin, $post) === '123', 'An encoded straight apostrophe should match a typographic apostrophe.');
    $responses = array(page(array(photo('123', "Dad's Photo"), photo('456', "Dad\u{2019}s Photo"))));
    expect(is_wp_error(match_photo($plugin, $post)), 'Equivalent apostrophe variants must still be rejected as ambiguous.');
    $responses = array(page(array(photo('123', 'Dads Photo'), photo('456', "Dad's Photo", '2021-05-06 12:34:57'))));
    expect(is_wp_error(match_photo($plugin, $post)), 'A missing apostrophe or different capture time must not match.');
    $post->post_title = '  Summer  Day ';
    $responses = array(page(array(photo('123')), 2), page(array(photo('456')), 2));
    expect(is_wp_error(match_photo($plugin, $post)), 'Matches on separate pages must be ambiguous.');
    $unknown = photo('111');
    $unknown['datetakenunknown'] = '1';
    $responses = array(page(array(photo('123', 'Summer Day', '2021-05-06 12:34:57'), photo('456', 'Different'), photo('789', 'Summer Day', '2021-05-06 12:34:56', '4'), photo('987', 'Summer Day', '2021-05-06 12:34:56', '0', 'video'), $unknown)));
    expect(is_wp_error(match_photo($plugin, $post)), 'Wrong time, title, imprecise or unknown dates, and videos must not match.');
    $responses = array(array('stat' => 'fail', 'message' => 'API unavailable'));
    expect(strpos(match_photo($plugin, $post)->get_error_message(), 'API unavailable') !== false, 'Flickr errors must be reported.');
    file_put_contents($image_path, $jpeg);
    expect(is_wp_error(match_photo($plugin, $post)), 'Missing EXIF must not match.');

    $admin = false;
    expect($plugin->render_frontend_flickr_controls('content') === 'content', 'Visitors must not see the controls.');
    $_POST = array('post_id' => 42, '_wpnonce' => 'valid');
    expect(submit_match($plugin) === 'Insufficient permissions.', 'Visitors must not submit matching requests.');
    $admin = true;
    $html = $plugin->render_frontend_flickr_controls('content');
    expect(strpos($html, 'Find matching Flickr photo') !== false && substr($html, -13) === '</div>content', 'Admins should see the matching button above the post content.');
    expect(strpos($html, 'Post navigation') === false, 'Navigation must be omitted when there are no adjacent posts.');
    $previous_post = (object) array('ID' => 41);
    $next_post = (object) array('ID' => 43);
    $html = $plugin->render_frontend_flickr_controls('content');
    expect(strpos($html, 'https://example.test/post/41/">Previous post') !== false && strpos($html, 'https://example.test/post/43/">Next post') !== false, 'Admins should see links to both adjacent posts beside the matching button.');
    $_POST = array('post_id' => 42);
    expect(submit_match($plugin) === 'nonce', 'Matching must require a nonce.');
    $_POST['_wpnonce'] = 'valid';
    expect(submit_match($plugin) === 'redirect' && $meta === '', 'An unsuccessful match must not create an association.');
    expect(strpos($plugin->render_frontend_flickr_controls('content'), 'DateTimeOriginal') !== false, 'Matching errors should be displayed to the administrator.');
    $meta = '999';
    $request_count = count($requests);
    expect(submit_match($plugin) === 'redirect' && $meta === '999' && count($requests) === $request_count, 'Existing associations must not be replaced or searched.');
    $responses = array(array('stat' => 'ok', 'sizes' => array('size' => array(
        array('label' => 'Small', 'source' => 'https://live.staticflickr.com/small.jpg', 'media' => 'photo'),
        array('label' => 'Small 320', 'source' => 'http://live.staticflickr.com/preview.jpg', 'media' => 'photo'),
    ))));
    $html = $plugin->render_frontend_flickr_controls('content');
    expect(strpos($html, 'photo.gne?id=999') !== false && strpos($html, 'Find matching Flickr photo') === false, 'Admins should see the existing Flickr link instead of the button.');
    expect(strpos($html, 'Previous post') !== false && strpos($html, 'Next post') !== false, 'Navigation should remain available beside the existing Flickr link.');
    expect(substr($html, -13) === '</div>content', 'The Flickr link should appear above the post content.');
    expect(strpos($html, 'https://live.staticflickr.com/preview.jpg') !== false && strpos($html, ':hover .flickrer-preview') !== false && strpos($html, ':focus .flickrer-preview') !== false, 'The Flickr preview must appear on hover and keyboard focus.');
    expect(end($requests)['method'] === 'flickr.photos.getSizes' && end($requests)['photo_id'] === '999', 'The preview must request sizes for the associated photo.');
    $request_count = count($requests);
    expect(strpos($plugin->render_frontend_flickr_controls('content'), 'preview.jpg') !== false && count($requests) === $request_count, 'Successful previews should be cached.');
    $admin = false;
    expect($plugin->render_frontend_flickr_controls('content') === 'content', 'Visitors must not see the Flickr link.');
    expect(count($requests) === $request_count, 'Visitors must not trigger preview requests.');

    $admin = true;
    $previous_post = null;
    $html = $plugin->render_frontend_flickr_controls('content');
    expect(strpos($html, 'Previous post') === false && strpos($html, 'Next post') !== false, 'Only the available adjacent post should be shown at a boundary.');
    $meta = '998';
    $responses = array(array('stat' => 'fail', 'message' => 'Photo not found'));
    $html = $plugin->render_frontend_flickr_controls('content');
    expect(strpos($html, 'photo.gne?id=998') !== false && strpos($html, 'Flickr preview unavailable: Photo not found') !== false, 'Preview errors should be reported without hiding the link.');
    $responses = array(array('stat' => 'ok', 'sizes' => array('size' => array(array('label' => 'Small', 'source' => 'https://staticflickr.com.example.org/image.jpg', 'media' => 'photo')))));
    expect(strpos($plugin->render_frontend_flickr_controls('content'), 'did not return a usable photo preview') !== false, 'Preview sources must be from Flickr.');

    file_put_contents($image_path, substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));
    $admin = true;
    $meta = '';
    $responses = array(page(array(photo('123'))));
    expect(submit_match($plugin) === 'redirect' && $meta === '123', 'A unique match should be saved.');
    expect(strpos($plugin->render_frontend_flickr_controls('content'), 'photo.gne?id=123') !== false, 'The newly matched Flickr link should be shown.');

    $meta = '';
    $html = $plugin->render_frontend_flickr_controls('content');
    expect(strpos($html, 'Set or change Flickr photo') !== false && strpos($html, 'photo_reference') !== false, 'Admins should be able to set a photo when none is associated.');
    expect(strpos($html, 'Clear Flickr photo ID') === false, 'The clear action should only be shown for an existing association.');
    $_POST = array('post_id' => 42, '_wpnonce' => 'manual', 'photo_reference' => '  18446744073709551615  ');
    expect(submit_manual($plugin) === 'redirect' && $meta === '18446744073709551615', 'Manual IDs must be saved without integer truncation.');
    $html = $plugin->render_frontend_flickr_controls('content');
    expect(strpos($html, 'Set or change Flickr photo') !== false && strpos($html, 'photo.gne?id=18446744073709551615') !== false, 'Admins should be able to correct an existing association.');
    $_POST['photo_reference'] = 'https://www.flickr.com/photos/example/456/in/album-1/';
    expect(submit_manual($plugin) === 'redirect' && $meta === '456', 'A Flickr photo-page URL should replace the existing association.');
    $_POST['photo_reference'] = 'https://www.flickr.com/photo.gne?id=789';
    expect(submit_manual($plugin) === 'redirect' && $meta === '789', 'A Flickr photo.gne URL should be accepted.');
    expect(submit_manual($plugin) === 'redirect' && $meta === '789', 'Saving the existing ID should succeed.');
    foreach (array('', '0', '-1', '123abc', 'https://flickr.com.example.org/photos/example/123/', 'https://www.flickr.com/photos/example/', 'https://www.flickr.com/photo.gne?id[]=123', array('123')) as $invalid) {
        $_POST['photo_reference'] = $invalid;
        expect(submit_manual($plugin) === 'redirect' && $meta === '789', 'Invalid references must not overwrite an association.');
        expect(strpos($plugin->render_frontend_flickr_controls('content'), 'Enter a Flickr photo ID') !== false, 'Invalid references must show an error.');
    }
    $_POST['photo_reference'] = '999';
    $meta_save_fails = true;
    expect(submit_manual($plugin) === 'redirect' && $meta === '789', 'A failed save must not overwrite the association.');
    expect(strpos($plugin->render_frontend_flickr_controls('content'), 'could not be saved') !== false, 'A failed save must be reported.');
    $meta_save_fails = false;
    $_POST['_wpnonce'] = 'valid';
    expect(submit_manual($plugin) === 'nonce' && $meta === '789', 'Manual changes require their own nonce.');
    $_POST['_wpnonce'] = 'manual';
    $admin = false;
    expect(submit_manual($plugin) === 'Insufficient permissions.' && $meta === '789', 'Visitors must not change associations.');
    expect($plugin->render_frontend_flickr_controls('content') === 'content', 'Visitors must not see the manual form.');

    $admin = true;
    expect(isset($actions['admin_post_flickrer_clear_flickr_photo']), 'The clear handler must be registered.');
    expect(strpos($plugin->render_frontend_flickr_controls('content'), 'Clear Flickr photo ID') !== false, 'Admins should be able to clear an existing association.');
    $_POST = array('post_id' => 42, '_wpnonce' => 'manual');
    expect(submit_clear($plugin) === 'nonce' && $meta === '789', 'Clearing requires its own nonce.');
    $_POST['_wpnonce'] = 'clear';
    $admin = false;
    expect(submit_clear($plugin) === 'Insufficient permissions.' && $meta === '789', 'Visitors must not clear associations.');
    $admin = true;
    $can_edit = false;
    expect(submit_clear($plugin) === 'Insufficient permissions.' && $meta === '789', 'Administrators must be able to edit the post to clear its association.');
    $can_edit = true;
    $meta_delete_fails = true;
    expect(submit_clear($plugin) === 'redirect' && $meta === '789', 'A failed clear must preserve the association.');
    expect(strpos($plugin->render_frontend_flickr_controls('content'), 'could not be cleared') !== false, 'A failed clear must be reported.');
    $meta_delete_fails = false;
    expect(submit_clear($plugin) === 'redirect' && $meta === '', 'Clearing must remove the association.');
    $html = $plugin->render_frontend_flickr_controls('content');
    expect(strpos($html, 'association cleared') !== false && strpos($html, 'Find matching Flickr photo') !== false && strpos($html, 'Clear Flickr photo ID') === false, 'After clearing, the matching action should be available again.');
    $_POST = array('post_id' => 42, '_wpnonce' => 'valid');
    $responses = array(page(array(photo('123'))));
    expect(submit_match($plugin) === 'redirect' && $meta === '123', 'A cleared post should be matchable again.');

    ob_start();
    $plugin->render_flickr_metabox($post);
    $metabox = ob_get_clean();
    ob_start();
    $plugin->render_editor_clear_form();
    $clear_form = ob_get_clean();
    expect(strpos($metabox, 'Send to Flickr') < strpos($metabox, 'Clear Flickr photo ID') && strpos($metabox, 'form="flickrer-editor-clear-form"') !== false, 'The clear button must appear below Send to Flickr and target the separate form.');
    expect(strpos($clear_form, 'id="flickrer-editor-clear-form"') !== false && strpos($clear_form, 'name="return_to" value="editor"') !== false, 'The editor clear form must target the clear handler and return to the editor.');
    $_POST = array('post_id' => 42, '_wpnonce' => 'clear', 'return_to' => 'editor');
    $meta_delete_fails = true;
    expect(submit_clear($plugin) === 'redirect' && $meta === '123' && $redirect_url === 'https://example.test/wp-admin/post.php?post=42&action=edit', 'A failed editor clear must preserve the association and return to the editor.');
    expect($notice['flickrer_notice_7']['type'] === 'error', 'A failed editor clear must show an admin error.');
    $meta_delete_fails = false;
    expect(submit_clear($plugin) === 'redirect' && $meta === '' && $notice['flickrer_notice_7']['type'] === 'success', 'An editor clear must remove the association and show an admin success notice.');
    ob_start();
    $plugin->render_flickr_metabox($post);
    $metabox = ob_get_clean();
    expect(strpos($metabox, 'Clear Flickr photo ID') === false, 'The editor clear button must be hidden when no ID is stored.');

    $meta = '';
    $post->post_content = '<img src="https://example.test/first.jpg">';
    expect(isset($actions['wp_ajax_flickrer_bulk_match']), 'The authenticated bulk AJAX handler must be registered.');
    $plugin->register_settings_page();
    expect(isset($actions['load-settings_page_flickrer-photo-matches']), 'The matches page must register its screen options on load.');
    call_user_func($actions['load-settings_page_flickrer-photo-matches']);
    expect($screen_options['per_page']['option'] === Flickrer_To_Flickr::MATCHES_PER_PAGE_OPTION && $screen_options['per_page']['default'] === 20, 'The matches page must use the WordPress per-page screen option.');
    $screen_filter = 'set_screen_option_' . Flickrer_To_Flickr::MATCHES_PER_PAGE_OPTION;
    expect(isset($filters[$screen_filter]) && call_user_func($filters[$screen_filter], false, Flickrer_To_Flickr::MATCHES_PER_PAGE_OPTION, '50') === 50, 'A valid per-page setting must be accepted.');
    expect(call_user_func($filters[$screen_filter], false, Flickrer_To_Flickr::MATCHES_PER_PAGE_OPTION, '1') === 1 && call_user_func($filters[$screen_filter], false, Flickrer_To_Flickr::MATCHES_PER_PAGE_OPTION, '999') === 999, 'The WordPress per-page limits must be supported.');
    foreach (array('0', '1000', '-1', 'invalid', array('10')) as $invalid_size) {
        expect(call_user_func($filters[$screen_filter], false, Flickrer_To_Flickr::MATCHES_PER_PAGE_OPTION, $invalid_size) === false, 'Invalid per-page settings must not be saved.');
    }
    $plugin->enqueue_matches_page_script('other-admin-page');
    expect(count($enqueued_scripts) === 0, 'The bulk script must not load on unrelated admin pages.');
    $plugin->enqueue_matches_page_script('settings_page_flickrer-photo-matches');
    expect($enqueued_scripts === array('flickrer-matches'), 'The bulk script must load on the matches page.');
    $query_pages = 3;
    $_GET = array('match_status' => 'unmatched', 'paged' => '2');
    ob_start();
    $plugin->render_matches_page();
    $html = ob_get_clean();
    expect($last_query['post_status'] === 'publish' && $last_query['meta_query'][0]['compare'] === 'NOT EXISTS', 'The unmatched view must query only published posts without associations.');
    expect($last_query['posts_per_page'] === 20, 'The matches page should default to 20 posts per page.');
    expect($last_query['paged'] === 2 && $last_pagination['total'] === 3 && strpos($last_pagination['base'], 'match_status=unmatched&paged=%#%') !== false, 'Pagination should retain the selected filter.');
    expect(strpos($html, 'https://example.test/first.jpg') !== false && strpos($html, 'flickrer-select-post') !== false, 'The unmatched view should show the first photo and a selection checkbox.');
    $meta = '999';
    $user_options[Flickrer_To_Flickr::MATCHES_PER_PAGE_OPTION] = '50';
    $_GET = array('match_status' => 'matched');
    ob_start();
    $plugin->render_matches_page();
    $html = ob_get_clean();
    expect($last_query['post_status'] === 'publish' && $last_query['meta_query'][0]['compare'] === '!=', 'The matched view must query only published posts with associations.');
    expect($last_query['posts_per_page'] === 50, 'The saved user setting must control pagination in the matched view.');
    expect(strpos($html, 'photo.gne?id=999') !== false && strpos($html, 'class="flickrer-select-post"') === false, 'Matched posts should have Flickr links and cannot be selected.');
    $_GET = array('match_status' => 'unmatched');
    ob_start();
    $plugin->render_matches_page();
    ob_end_clean();
    expect($last_query['posts_per_page'] === 50, 'The saved user setting must also apply to unmatched posts.');
    $post->post_content = '';
    $_POST = array('post_id' => 42, 'nonce' => 'bulk');
    $request_count = count($requests);
    $result = submit_bulk($plugin);
    expect(!$result->success && $meta === '999' && count($requests) === $request_count, 'Bulk matching must not replace an existing association.');
    $meta = '';
    $post->post_status = 'draft';
    $result = submit_bulk($plugin);
    expect(!$result->success && $meta === '', 'Bulk matching must reject unpublished posts.');
    $post->post_status = 'publish';
    $_POST['nonce'] = 'invalid';
    expect(!submit_bulk($plugin)->success, 'Bulk matching must require a valid nonce.');
    $_POST['nonce'] = 'bulk';
    $admin = false;
    expect(!submit_bulk($plugin)->success, 'Bulk matching must require administrator permissions.');
    $admin = true;
    $can_edit = false;
    expect(!submit_bulk($plugin)->success, 'Bulk matching must require permission to edit each post.');
    $can_edit = true;
    $responses = array(page(array(photo('123'))));
    $result = submit_bulk($plugin);
    expect($result->success && $meta === '123' && $result->data['photo_id'] === '123', 'Bulk matching should save a unique match.');
    $meta = '';
    $responses = array(page(array(photo('123'), photo('456'))));
    $result = submit_bulk($plugin);
    expect(!$result->success && $meta === '' && strpos($result->data['message'], 'More than one') !== false, 'Bulk matching must report ambiguous matches without saving.');

    $scheduled_post = new WP_Post();
    $scheduled_post->ID = 42;
    $scheduled_post->post_type = 'post';
    $scheduled_post->post_status = 'publish';
    $post = $scheduled_post;
    $meta = 'already-uploaded';
    $request_count = count($requests);
    $plugin->process_auto_send(42);
    expect(count($requests) === $request_count, 'Scheduled sends must skip posts with an existing Flickr association.');

    $meta = '';
    $options['_flickrer_auto_send_lock_42'] = time() . ':active-lock';
    $plugin->process_auto_send(42);
    expect(count($requests) === $request_count, 'Scheduled sends must skip posts with an active upload lock.');

    echo "Matching tests passed.\n";
} finally {
    unlink($image_path);
}
