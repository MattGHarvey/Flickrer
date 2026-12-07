<?php
// Run with: php tests/matching.php (requires the EXIF and GD extensions).
define('ABSPATH', __DIR__);
define('HOUR_IN_SECONDS', 3600);

class WP_Error {
    private $message;
    public function __construct($code, $message) { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}

$settings = array('api_key' => 'key', 'api_secret' => 'secret', 'oauth_token' => 'token', 'oauth_token_secret' => 'secret');
$admin = true;
$meta = '';
$meta_save_fails = false;
$notice = array();
$responses = array();
$requests = array();
$post = (object) array('ID' => 42, 'post_type' => 'post', 'post_title' => '  Summer  Day ', 'post_content' => '');
$previous_post = null;
$next_post = null;
$image_path = '';

function add_action() {}
function add_filter() {}
function get_option($key, $default) { global $settings; return $settings; }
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
function current_user_can($capability, ...$args) { global $admin; return $admin; }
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
function wp_parse_url($url) { return parse_url($url); }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_url($value) { return esc_html($value); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function wp_nonce_field($action, $name, $referer, $echo) { return '<input type="hidden" name="_wpnonce" value="valid">'; }
function absint($value) { return abs((int) $value); }
function wp_unslash($value) { return $value; }
function check_admin_referer($action) {
    $expected = strpos($action, 'flickrer_set_flickr_photo_') === 0 ? 'manual' : 'valid';
    if (!isset($_POST['_wpnonce']) || $_POST['_wpnonce'] !== $expected) { throw new Exception('nonce'); }
}
function wp_die($message) { throw new Exception($message); }
function get_post($id) { global $post; return $post; }
function get_previous_post() { global $previous_post; return $previous_post; }
function get_next_post() { global $next_post; return $next_post; }
function get_permalink($post) {
    if (is_object($post)) { return 'https://example.test/post/' . $post->ID . '/'; }
    return 'https://example.test/post/';
}
function wp_safe_redirect($url) { throw new Exception('redirect'); }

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
    echo "Matching tests passed.\n";
} finally {
    unlink($image_path);
}
