<?php
/**
 * Plugin Name: Flickerer
 * Description: Sends WordPress posts to Flickr using the first post image, stripped content as caption, and EXIF-based image tags.
 * Version: 0.1.0
 * Author: Flickerer
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

class Flickrer_To_Flickr {
    const OPTION_KEY = 'flickrer_to_flickr_settings';
    const NONCE_ACTION_SEND = 'flickrer_send_to_flickr';
    const NONCE_ACTION_MATCH = 'flickrer_match_flickr_photo';
    const NONCE_ACTION_SET_PHOTO = 'flickrer_set_flickr_photo';
    const NONCE_ACTION_CLEAR_PHOTO = 'flickrer_clear_flickr_photo';
    const NONCE_ACTION_BULK_MATCH = 'flickrer_bulk_match';
    const MATCHES_PER_PAGE_OPTION = 'flickrer_matches_per_page';
    const MATCHES_PER_PAGE_DEFAULT = 20;
    const META_LAST_UPLOAD_ID = '_flickrer_last_flickr_photo_id';
    const META_LAST_UPLOAD_TIME = '_flickrer_last_flickr_upload_gmt';
    const TRANSIENT_REQUEST_TOKEN = 'flickrer_flickr_request_token_';
    const TRANSIENT_REQUEST_TOKEN_BY_TOKEN = 'flickrer_flickr_request_token_by_token_';
    const AUTO_SEND_DELAY_SECONDS = 90;
    const AUTO_SEND_LOCK_TIMEOUT_SECONDS = 600;

    private $matches_page_hook = '';

    public function __construct() {
        add_action('admin_menu', array($this, 'register_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_matches_page_script'));
        add_filter('set_screen_option_' . self::MATCHES_PER_PAGE_OPTION, array($this, 'validate_matches_per_page'), 10, 3);

        add_action('add_meta_boxes', array($this, 'add_flickr_metabox'));
        add_action('admin_post_flickrer_send_to_flickr', array($this, 'handle_manual_send'));
        add_action('admin_notices', array($this, 'render_admin_notice'));
        add_action('admin_post_flickrer_match_flickr_photo', array($this, 'handle_match_flickr_photo'));
        add_action('admin_post_flickrer_set_flickr_photo', array($this, 'handle_set_flickr_photo'));
        add_action('admin_post_flickrer_clear_flickr_photo', array($this, 'handle_clear_flickr_photo'));
        add_action('admin_footer', array($this, 'render_editor_clear_form'));
        add_action('wp_ajax_flickrer_bulk_match', array($this, 'handle_bulk_match'));
        add_action('template_redirect', array($this, 'disable_admin_post_cache'));
        add_filter('the_content', array($this, 'render_frontend_flickr_controls'));

        add_action('transition_post_status', array($this, 'handle_publish_post'), 10, 3);
        add_action('flickrer_process_auto_send', array($this, 'process_auto_send'), 10, 1);

        add_action('admin_post_flickrer_flickr_connect', array($this, 'handle_flickr_connect'));
        add_action('admin_post_flickrer_flickr_disconnect', array($this, 'handle_flickr_disconnect'));
        add_action('admin_post_flickrer_flickr_callback', array($this, 'handle_flickr_callback'));
        add_action('admin_post_nopriv_flickrer_flickr_callback', array($this, 'handle_flickr_callback'));
    }

    public function register_settings_page() {
        add_options_page(
            'Flickerer',
            'Flickerer',
            'manage_options',
            'flickrer-to-flickr',
            array($this, 'render_settings_page')
        );
        $this->matches_page_hook = add_submenu_page(
            'options-general.php',
            'Flickr Photo Matches',
            'Flickr Photo Matches',
            'manage_options',
            'flickrer-photo-matches',
            array($this, 'render_matches_page')
        );
        if ($this->matches_page_hook) {
            add_action('load-' . $this->matches_page_hook, array($this, 'register_matches_screen_options'));
        }
    }

    public function register_matches_screen_options() {
        add_screen_option('per_page', array(
            'default' => self::MATCHES_PER_PAGE_DEFAULT,
            'option' => self::MATCHES_PER_PAGE_OPTION,
        ));
    }

    public function validate_matches_per_page($status, $option, $value) {
        if (!is_scalar($value) || !preg_match('/^[0-9]+$/D', (string) $value)) {
            return false;
        }
        $value = (int) $value;
        return $value >= 1 && $value <= 999 ? $value : false;
    }

    public function enqueue_matches_page_script($hook) {
        if ($hook !== $this->matches_page_hook || !current_user_can('manage_options')) {
            return;
        }
        wp_enqueue_script('flickrer-matches', plugins_url('admin-matches.js', __FILE__), array(), '0.1.0', true);
        wp_localize_script('flickrer-matches', 'FlickrerBulk', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE_ACTION_BULK_MATCH),
        ));
    }

    public function render_matches_page() {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }
        $filter = isset($_GET['match_status']) && is_string($_GET['match_status']) ? wp_unslash($_GET['match_status']) : 'unmatched';
        if (!in_array($filter, array('matched', 'unmatched'), true)) {
            $filter = 'unmatched';
        }
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        $per_page = (int) get_user_option(self::MATCHES_PER_PAGE_OPTION);
        if ($per_page < 1) {
            $per_page = self::MATCHES_PER_PAGE_DEFAULT;
        }
        $per_page = max(1, (int) apply_filters(self::MATCHES_PER_PAGE_OPTION, $per_page));
        $meta_query = $filter === 'matched'
            ? array(array('key' => self::META_LAST_UPLOAD_ID, 'value' => '', 'compare' => '!='))
            : array(
                'relation' => 'OR',
                array('key' => self::META_LAST_UPLOAD_ID, 'compare' => 'NOT EXISTS'),
                array('key' => self::META_LAST_UPLOAD_ID, 'value' => '', 'compare' => '='),
            );
        $query = new WP_Query(array(
            'post_type' => 'post',
            'post_status' => 'publish',
            'posts_per_page' => $per_page,
            'paged' => $page,
            'meta_query' => $meta_query,
        ));
        $base_url = add_query_arg('page', 'flickrer-photo-matches', admin_url('options-general.php'));
        echo '<div class="wrap"><h1>Flickr Photo Matches</h1>';
        echo '<p>Published posts are shown by association status. Posts without a usable image cannot be matched.</p>';
        echo '<p>';
        foreach (array('unmatched' => 'Unmatched', 'matched' => 'Matched') as $value => $label) {
            $url = add_query_arg('match_status', $value, $base_url);
            echo '<a href="' . esc_url($url) . '"' . ($filter === $value ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a> ';
        }
        echo '</p><p><button type="button" class="button button-primary" id="flickrer-bulk-match" disabled>Match selected posts</button> ';
        echo '<span id="flickrer-bulk-summary" role="status" aria-live="polite"></span></p>';
        echo '<noscript><p>JavaScript is required for bulk matching.</p></noscript>';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th scope="col"><input type="checkbox" id="flickrer-select-all" aria-label="Select all unmatched posts on this page" /></th>';
        echo '<th scope="col">Photo</th><th scope="col">Post</th><th scope="col">Flickr association</th><th scope="col">Bulk result</th>';
        echo '</tr></thead><tbody>';
        $visible = 0;
        foreach ($query->posts as $post) {
            if (!current_user_can('edit_post', $post->ID)) {
                continue;
            }
            $visible++;
            $photo_id = get_post_meta($post->ID, self::META_LAST_UPLOAD_ID, true);
            $image_url = $this->get_post_image_preview_url($post);
            echo '<tr data-post-id="' . (int) $post->ID . '"><td>';
            if ($photo_id === '') {
                echo '<input type="checkbox" class="flickrer-select-post" value="' . (int) $post->ID . '" aria-label="' . esc_attr('Select ' . $post->post_title) . '" />';
            }
            echo '</td><td>';
            if ($image_url) {
                echo '<img src="' . esc_url($image_url) . '" alt="" loading="lazy" style="max-width:90px;max-height:90px;width:auto;height:auto" />';
            } else {
                echo 'No image';
            }
            echo '</td><td>';
            $post_url = get_permalink($post);
            if ($post_url) {
                echo '<a href="' . esc_url($post_url) . '">' . esc_html($post->post_title) . '</a>';
            } else {
                echo esc_html($post->post_title);
            }
            echo '</td><td class="flickrer-association">';
            if ($photo_id !== '' && preg_match('/^\d+$/', (string) $photo_id)) {
                echo '<a href="' . esc_url('https://www.flickr.com/photo.gne?id=' . rawurlencode((string) $photo_id)) . '">View photo on Flickr</a>';
            } elseif ($photo_id !== '') {
                echo 'Invalid Flickr photo ID';
            } else {
                echo 'Unmatched';
            }
            echo '</td><td class="flickrer-bulk-result" aria-live="polite"></td></tr>';
        }
        if (!$visible) {
            echo '<tr><td colspan="5">No editable posts found on this page.</td></tr>';
        }
        echo '</tbody></table>';
        $pagination = paginate_links(array(
            'base' => $base_url . '&match_status=' . $filter . '&paged=%#%',
            'format' => '',
            'current' => $page,
            'total' => $query->max_num_pages,
        ));
        if ($pagination) {
            echo '<p>' . wp_kses_post($pagination) . '</p>';
        }
        echo '</div>';
    }

    private function get_post_image_preview_url($post) {
        $src = $this->get_first_image_src($post);
        if ($src !== '') {
            $attachment_id = attachment_url_to_postid($src);
            $thumbnail = $attachment_id ? wp_get_attachment_image_url($attachment_id, 'thumbnail') : false;
            return $thumbnail ? $thumbnail : $src;
        }
        return get_the_post_thumbnail_url($post->ID, 'thumbnail');
    }

    public function handle_bulk_match() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions.'), 403);
        }
        if (!check_ajax_referer(self::NONCE_ACTION_BULK_MATCH, 'nonce', false)) {
            wp_send_json_error(array('message' => 'The request expired. Reload the page and try again.'), 403);
        }
        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        $post = $post_id ? get_post($post_id) : null;
        if (!$post || $post->post_type !== 'post' || $post->post_status !== 'publish' || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(array('message' => 'Only editable published posts can be matched.'), 403);
        }
        $result = $this->match_unassociated_post($post);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()), 400);
        }
        wp_send_json_success(array('photo_id' => $result, 'message' => 'Matched.'));
    }

    public function register_settings() {
        register_setting(
            'flickrer_to_flickr_group',
            self::OPTION_KEY,
            array($this, 'sanitize_settings')
        );

        add_settings_section(
            'flickrer_to_flickr_api_section',
            'Flickr API Credentials',
            function () {
                echo '<p>Enter your Flickr API key/secret, then connect your account.</p>';
            },
            'flickrer-to-flickr'
        );

        $text_fields = array(
            'api_key' => 'API Key',
            'api_secret' => 'API Secret',
            'default_tags' => 'Default Tags (space-separated)',
        );

        foreach ($text_fields as $key => $label) {
            add_settings_field(
                'flickrer_' . $key,
                $label,
                array($this, 'render_text_field'),
                'flickrer-to-flickr',
                'flickrer_to_flickr_api_section',
                array('key' => $key)
            );
        }

        $visibility_fields = array(
            'is_public' => array(
                'label' => 'Public Upload',
                'help' => 'Visible to everyone on Flickr.',
            ),
            'is_friend' => array(
                'label' => 'Friend Visibility',
                'help' => 'Visible to your Flickr friends.',
            ),
            'is_family' => array(
                'label' => 'Family Visibility',
                'help' => 'Visible to your Flickr family contacts.',
            ),
        );

        foreach ($visibility_fields as $key => $field) {
            add_settings_field(
                'flickrer_' . $key,
                $field['label'],
                array($this, 'render_checkbox_field'),
                'flickrer-to-flickr',
                'flickrer_to_flickr_api_section',
                array(
                    'key' => $key,
                    'help' => $field['help'],
                )
            );
        }
    }

    public function sanitize_settings($input) {
        $existing = $this->get_settings();

        $clean = array(
            'api_key' => isset($input['api_key']) ? sanitize_text_field($input['api_key']) : '',
            'api_secret' => isset($input['api_secret']) ? sanitize_text_field($input['api_secret']) : '',
            'default_tags' => isset($input['default_tags']) ? sanitize_text_field($input['default_tags']) : '',
            'is_public' => isset($input['is_public']) ? (int) (bool) $input['is_public'] : 0,
            'is_friend' => isset($input['is_friend']) ? (int) (bool) $input['is_friend'] : 0,
            'is_family' => isset($input['is_family']) ? (int) (bool) $input['is_family'] : 0,
            // Allow internal update_option() calls to persist token fields while
            // preserving existing values when these fields are absent from settings form POST.
            'oauth_token' => isset($input['oauth_token']) ? sanitize_text_field($input['oauth_token']) : (isset($existing['oauth_token']) ? $existing['oauth_token'] : ''),
            'oauth_token_secret' => isset($input['oauth_token_secret']) ? sanitize_text_field($input['oauth_token_secret']) : (isset($existing['oauth_token_secret']) ? $existing['oauth_token_secret'] : ''),
            'user_nsid' => isset($input['user_nsid']) ? sanitize_text_field($input['user_nsid']) : (isset($existing['user_nsid']) ? $existing['user_nsid'] : ''),
            'username' => isset($input['username']) ? sanitize_text_field($input['username']) : (isset($existing['username']) ? $existing['username'] : ''),
            'request_token' => isset($input['request_token']) ? sanitize_text_field($input['request_token']) : (isset($existing['request_token']) ? $existing['request_token'] : ''),
            'request_token_secret' => isset($input['request_token_secret']) ? sanitize_text_field($input['request_token_secret']) : (isset($existing['request_token_secret']) ? $existing['request_token_secret'] : ''),
        );

        return $clean;
    }

    public function render_text_field($args) {
        $settings = $this->get_settings();
        $key = $args['key'];
        $value = isset($settings[$key]) ? $settings[$key] : '';

        printf(
            '<input type="text" class="regular-text" name="%1$s[%2$s]" value="%3$s" />',
            esc_attr(self::OPTION_KEY),
            esc_attr($key),
            esc_attr($value)
        );
    }

    public function render_checkbox_field($args) {
        $settings = $this->get_settings();
        $key = $args['key'];
        $value = !empty($settings[$key]) ? 1 : 0;
        $help = isset($args['help']) ? $args['help'] : '';

        printf(
            '<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s /> Enable</label>',
            esc_attr(self::OPTION_KEY),
            esc_attr($key),
            checked($value, 1, false)
        );

        if ($help !== '') {
            echo '<p class="description">' . esc_html($help) . '</p>';
        }
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = $this->get_settings();
        $has_access = !empty($settings['oauth_token']) && !empty($settings['oauth_token_secret']);
        ?>
        <div class="wrap">
            <h1>Flickerer</h1>
            <form action="options.php" method="post">
                <?php
                settings_fields('flickrer_to_flickr_group');
                do_settings_sections('flickrer-to-flickr');
                submit_button('Save Settings');
                ?>
            </form>

            <hr />
            <h2>Flickr Account Connection</h2>
            <?php if ($has_access) : ?>
                <p>
                    Connected as
                    <strong><?php echo esc_html(!empty($settings['username']) ? $settings['username'] : $settings['user_nsid']); ?></strong>
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="flickrer_flickr_disconnect" />
                    <?php wp_nonce_field('flickrer_flickr_disconnect'); ?>
                    <?php submit_button('Disconnect Flickr Account', 'delete'); ?>
                </form>
            <?php else : ?>
                <p>Connect your Flickr account to allow uploads.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="flickrer_flickr_connect" />
                    <?php wp_nonce_field('flickrer_flickr_connect'); ?>
                    <?php submit_button('Connect Flickr Account', 'primary'); ?>
                </form>
            <?php endif; ?>

            <p>
                After connecting, this plugin auto-uploads when a post transitions from non-published to published.
                You can also manually send a post from the post editor.
            </p>
        </div>
        <?php
    }

    public function add_flickr_metabox() {
        add_meta_box(
            'flickrer_to_flickr_box',
            'Flickr',
            array($this, 'render_flickr_metabox'),
            'post',
            'side',
            'default'
        );
    }

    public function render_flickr_metabox($post) {
        if (!current_user_can('edit_post', $post->ID)) {
            return;
        }

        $last_id = get_post_meta($post->ID, self::META_LAST_UPLOAD_ID, true);
        $last_time = get_post_meta($post->ID, self::META_LAST_UPLOAD_TIME, true);
        $settings = $this->get_settings();
        $missing = $this->get_missing_flickr_config($settings);

        echo '<p>Manually send this post to Flickr for testing or one-off posting.</p>';

        if (!empty($missing)) {
            echo '<p><strong>Setup required:</strong> Complete Flickr settings before sending.</p>';
            echo '<p><a href="' . esc_url(admin_url('options-general.php?page=flickrer-to-flickr')) . '">Open Flickerer settings</a></p>';
        }

        if (!empty($last_id)) {
            echo '<p><strong>Last Flickr Photo ID:</strong> ' . esc_html($last_id) . '</p>';
        }

        if (!empty($last_time)) {
            echo '<p><strong>Last Upload (GMT):</strong> ' . esc_html($last_time) . '</p>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="flickrer_send_to_flickr" />';
        echo '<input type="hidden" name="post_id" value="' . (int) $post->ID . '" />';
        wp_nonce_field(self::NONCE_ACTION_SEND . '_' . (int) $post->ID);
        echo '<p><button type="submit" class="button button-primary">Send to Flickr</button></p>';
        echo '</form>';

        if ($last_id !== '' && current_user_can('manage_options')) {
            echo '<p><button type="submit" class="button" form="flickrer-editor-clear-form">Clear Flickr photo ID</button></p>';
        }
    }

    public function render_editor_clear_form() {
        global $post;
        $screen = get_current_screen();
        if (!$screen || $screen->base !== 'post' || !$post || $post->post_type !== 'post'
            || !current_user_can('manage_options') || !current_user_can('edit_post', $post->ID)
            || get_post_meta($post->ID, self::META_LAST_UPLOAD_ID, true) === '') {
            return;
        }

        echo '<form id="flickrer-editor-clear-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="flickrer_clear_flickr_photo" />';
        echo '<input type="hidden" name="post_id" value="' . (int) $post->ID . '" />';
        echo '<input type="hidden" name="return_to" value="editor" />';
        wp_nonce_field(self::NONCE_ACTION_CLEAR_PHOTO . '_' . $post->ID);
        echo '</form>';
    }

    public function handle_manual_send() {
        $post_id = 0;

        if (isset($_POST['post_id'])) {
            $post_id = absint(wp_unslash($_POST['post_id']));
        } elseif (isset($_GET['post_id'])) {
            $post_id = absint(wp_unslash($_GET['post_id']));
        }

        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            wp_die('Insufficient permissions.');
        }

        if (!check_admin_referer(self::NONCE_ACTION_SEND . '_' . $post_id)) {
            wp_die('Invalid request.');
        }

        $result = $this->send_post_to_flickr($post_id, true);

        if (is_wp_error($result)) {
            $this->set_admin_notice('error', $result->get_error_message());
        } else {
            $this->set_admin_notice('success', 'Sent to Flickr successfully. Flickr photo ID: ' . $result);
        }

        $edit_link = get_edit_post_link($post_id, 'url');
        if (!$edit_link) {
            $edit_link = admin_url('post.php?post=' . $post_id . '&action=edit');
        }

        wp_safe_redirect($edit_link);
        exit;
    }

    public function disable_admin_post_cache() {
        if (is_singular('post') && current_user_can('manage_options')) {
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            nocache_headers();
        }
    }

    public function render_frontend_flickr_controls($content) {
        if (!is_singular('post') || !in_the_loop() || !is_main_query() || !current_user_can('manage_options')) {
            return $content;
        }

        $post_id = get_the_ID();
        if (!current_user_can('edit_post', $post_id)) {
            return $content;
        }

        $notice_key = 'flickrer_match_notice_' . get_current_user_id() . '_' . $post_id;
        $notice = get_transient($notice_key);
        $controls = '<div class="flickrer-admin-controls">';
        if (is_string($notice) && $notice !== '') {
            delete_transient($notice_key);
            $controls .= '<p>' . esc_html($notice) . '</p>';
        }

        $controls .= '<div class="flickrer-primary-actions" style="display:flex;align-items:center;gap:1em;flex-wrap:wrap;margin:1em 0">';
        $photo_id = get_post_meta($post_id, self::META_LAST_UPLOAD_ID, true);
        if ($photo_id !== '') {
            if (preg_match('/^\d+$/', (string) $photo_id)) {
                $url = 'https://www.flickr.com/photo.gne?id=' . rawurlencode((string) $photo_id);
                $preview = $this->get_flickr_preview_url((string) $photo_id);
                if (is_wp_error($preview)) {
                    $controls .= '<p style="margin:0"><a href="' . esc_url($url) . '">View photo on Flickr</a><br />';
                    $controls .= '<small>Flickr preview unavailable: ' . esc_html($preview->get_error_message()) . '</small></p>';
                } else {
                    $controls .= '<style>.flickrer-preview-link{position:relative;display:inline-block}';
                    $controls .= '.flickrer-preview{display:none;position:absolute;top:100%;left:0;z-index:9999;padding:5px;background:#fff;box-shadow:0 2px 8px #555}';
                    $controls .= '.flickrer-preview img{display:block;width:auto;height:auto;max-width:min(320px,80vw);max-height:320px}';
                    $controls .= '.flickrer-preview-link:hover .flickrer-preview,.flickrer-preview-link:focus .flickrer-preview{display:block}</style>';
                    $controls .= '<p style="margin:0"><a class="flickrer-preview-link" href="' . esc_url($url) . '">View photo on Flickr';
                    $controls .= '<span class="flickrer-preview"><img src="' . esc_url($preview) . '" alt="Flickr photo preview" /></span></a></p>';
                }
            } else {
                $controls .= '<p style="margin:0">Stored Flickr photo ID is invalid.</p>';
            }
            $controls .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:0">';
            $controls .= '<input type="hidden" name="action" value="flickrer_clear_flickr_photo" />';
            $controls .= '<input type="hidden" name="post_id" value="' . (int) $post_id . '" />';
            $controls .= wp_nonce_field(self::NONCE_ACTION_CLEAR_PHOTO . '_' . $post_id, '_wpnonce', true, false);
            $controls .= '<button type="submit">Clear Flickr photo ID</button></form>';
        } else {
            $controls .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:0">';
            $controls .= '<input type="hidden" name="action" value="flickrer_match_flickr_photo" />';
            $controls .= '<input type="hidden" name="post_id" value="' . (int) $post_id . '" />';
            $controls .= wp_nonce_field(self::NONCE_ACTION_MATCH . '_' . $post_id, '_wpnonce', true, false);
            $controls .= '<p style="margin:0"><button type="submit">Find matching Flickr photo</button></p></form>';
        }

        $navigation = '';
        $previous_post = get_previous_post();
        $next_post = get_next_post();
        if ($previous_post && ($previous_url = get_permalink($previous_post))) {
            $navigation .= '<a href="' . esc_url($previous_url) . '">Previous post</a>';
        }
        if ($next_post && ($next_url = get_permalink($next_post))) {
            $navigation .= '<a href="' . esc_url($next_url) . '">Next post</a>';
        }
        if ($navigation !== '') {
            $controls .= '<nav aria-label="Post navigation" style="display:flex;gap:1em;flex-wrap:wrap">' . $navigation . '</nav>';
        }
        $controls .= '</div>';

        $controls .= '<details><summary>Set or change Flickr photo</summary>';
        $controls .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $controls .= '<input type="hidden" name="action" value="flickrer_set_flickr_photo" />';
        $controls .= '<input type="hidden" name="post_id" value="' . (int) $post_id . '" />';
        $controls .= wp_nonce_field(self::NONCE_ACTION_SET_PHOTO . '_' . $post_id, '_wpnonce', true, false);
        $controls .= '<p><label for="flickrer-photo-reference">Flickr photo ID or full photo URL</label><br />';
        $controls .= '<input id="flickrer-photo-reference" name="photo_reference" type="text" required /><br />';
        $controls .= '<small>Use a numeric ID or full flickr.com photo URL, not a flic.kr short link. Check the link after saving.</small></p>';
        $controls .= '<p><button type="submit">Save Flickr photo</button></p></form></details>';

        return $controls . '</div>' . $content;
    }

    private function get_flickr_preview_url($photo_id) {
        $settings = $this->get_settings();
        if ($this->get_missing_flickr_config($settings)) {
            return new WP_Error('missing_credentials', 'Connect Flickr in Settings -> Flickerer to load previews.');
        }
        $cache_key = 'flickrer_preview_' . hash('sha256', $photo_id . '|' . $settings['api_key'] . '|' . $settings['oauth_token'] . '|' . $settings['oauth_token_secret']);
        $cached = get_transient($cache_key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = $this->flickr_oauth_request(
            'https://api.flickr.com/services/rest/',
            'GET',
            array(
                'method' => 'flickr.photos.getSizes',
                'photo_id' => $photo_id,
                'format' => 'json',
                'nojsoncallback' => 1,
            ),
            $settings['oauth_token'],
            $settings['oauth_token_secret']
        );
        if (is_wp_error($response)) {
            return $response;
        }
        $data = json_decode($response, true);
        if (!is_array($data) || !isset($data['stat'])) {
            return new WP_Error('flickr_preview_response', 'Flickr returned an invalid response.');
        }
        if ($data['stat'] !== 'ok') {
            return new WP_Error('flickr_preview_error', isset($data['message']) && is_string($data['message']) ? $data['message'] : 'Flickr could not load this photo.');
        }
        if (!isset($data['sizes']['size']) || !is_array($data['sizes']['size'])) {
            return new WP_Error('flickr_preview_response', 'Flickr did not return image sizes.');
        }

        foreach (array('Small 320', 'Small', 'Thumbnail', 'Large Square', 'Square') as $label) {
            foreach ($data['sizes']['size'] as $size) {
                if (!isset($size['label'], $size['source'], $size['media']) || $size['label'] !== $label || $size['media'] !== 'photo' || !is_string($size['source'])) {
                    continue;
                }
                $source = wp_parse_url($size['source']);
                if (!is_array($source) || !isset($source['scheme'], $source['host'])
                    || !in_array(strtolower($source['scheme']), array('http', 'https'), true)
                    || !preg_match('/(^|\.)staticflickr\.com$/i', $source['host'])) {
                    continue;
                }
                $url = preg_replace('~^http://~i', 'https://', $size['source']);
                set_transient($cache_key, $url, HOUR_IN_SECONDS);
                return $url;
            }
        }
        return new WP_Error('flickr_preview_missing', 'Flickr did not return a usable photo preview.');
    }

    public function handle_match_flickr_photo() {
        $post = $this->get_frontend_action_post(self::NONCE_ACTION_MATCH);
        $post_id = $post->ID;

        $result = $this->match_unassociated_post($post);
        $message = is_wp_error($result) ? $result->get_error_message() : 'Matched this post to a Flickr photo.';

        $this->finish_frontend_action($post_id, $message);
    }

    private function match_unassociated_post($post) {
        if (get_post_meta($post->ID, self::META_LAST_UPLOAD_ID, true) !== '') {
            return new WP_Error('already_associated', 'This post is already associated with a Flickr photo.');
        }
        $result = $this->find_matching_flickr_photo($post);
        if (is_wp_error($result)) {
            return $result;
        }
        if (!add_post_meta($post->ID, self::META_LAST_UPLOAD_ID, $result, true)) {
            return new WP_Error('association_not_saved', 'The Flickr association could not be saved or already exists. Reload the page and try again.');
        }
        return $result;
    }

    public function handle_set_flickr_photo() {
        $post = $this->get_frontend_action_post(self::NONCE_ACTION_SET_PHOTO);
        $reference = isset($_POST['photo_reference']) && is_string($_POST['photo_reference'])
            ? trim(wp_unslash($_POST['photo_reference'])) : '';
        $photo_id = $this->parse_flickr_photo_reference($reference);

        if ($photo_id === '') {
            $message = 'Enter a Flickr photo ID or full Flickr photo URL.';
        } else {
            $saved = update_post_meta($post->ID, self::META_LAST_UPLOAD_ID, $photo_id);
            if ($saved === false && get_post_meta($post->ID, self::META_LAST_UPLOAD_ID, true) !== $photo_id) {
                $message = 'The Flickr association could not be saved.';
            } else {
                $message = 'Flickr photo association saved.';
            }
        }

        $this->finish_frontend_action($post->ID, $message);
    }

    public function handle_clear_flickr_photo() {
        $post = $this->get_frontend_action_post(self::NONCE_ACTION_CLEAR_PHOTO);
        $deleted = delete_post_meta($post->ID, self::META_LAST_UPLOAD_ID);
        if (!$deleted && metadata_exists('post', $post->ID, self::META_LAST_UPLOAD_ID)) {
            $message = 'The Flickr association could not be cleared.';
            $type = 'error';
        } else {
            $message = 'Flickr photo association cleared.';
            $type = 'success';
        }

        if (isset($_POST['return_to']) && $_POST['return_to'] === 'editor') {
            $this->set_admin_notice($type, $message);
            $edit_link = get_edit_post_link($post->ID, 'url');
            wp_safe_redirect($edit_link ? $edit_link : admin_url('post.php?post=' . $post->ID . '&action=edit'));
            exit;
        }

        $this->finish_frontend_action($post->ID, $message);
    }

    private function parse_flickr_photo_reference($reference) {
        if (strlen($reference) > 2048) {
            return '';
        }
        if (preg_match('/^[1-9][0-9]*$/D', $reference)) {
            return $reference;
        }
        $url = wp_parse_url($reference);
        if (!is_array($url) || !isset($url['scheme'], $url['host'], $url['path'])
            || !in_array(strtolower($url['scheme']), array('http', 'https'), true)
            || !in_array(strtolower($url['host']), array('flickr.com', 'www.flickr.com'), true)) {
            return '';
        }
        if (preg_match('~^/photos/[^/]+/([1-9][0-9]*)(?:/|$)~D', $url['path'], $match)) {
            return $match[1];
        }
        if ($url['path'] === '/photo.gne' && isset($url['query'])) {
            parse_str($url['query'], $query);
            if (isset($query['id']) && is_string($query['id']) && preg_match('/^[1-9][0-9]*$/D', $query['id'])) {
                return $query['id'];
            }
        }
        return '';
    }

    private function get_frontend_action_post($nonce_action) {
        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        if (!$post_id || !current_user_can('manage_options') || !current_user_can('edit_post', $post_id)) {
            wp_die('Insufficient permissions.');
        }
        check_admin_referer($nonce_action . '_' . $post_id);

        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'post') {
            wp_die('Only standard posts can be associated with Flickr.');
        }
        return $post;
    }

    private function finish_frontend_action($post_id, $message) {
        set_transient('flickrer_match_notice_' . get_current_user_id() . '_' . $post_id, $message, 60);
        $permalink = get_permalink($post_id);
        wp_safe_redirect($permalink ? $permalink : admin_url('post.php?post=' . $post_id . '&action=edit'));
        exit;
    }

    private function find_matching_flickr_photo($post) {
        $settings = $this->get_settings();
        if ($this->get_missing_flickr_config($settings)) {
            return new WP_Error('missing_credentials', 'Connect Flickr in Settings -> Flickerer before searching.');
        }
        $title = $this->normalize_match_title($post->post_title);
        if ($title === '') {
            return new WP_Error('missing_title', 'A post title is required to match a Flickr photo.');
        }
        if (!function_exists('exif_read_data')) {
            return new WP_Error('missing_exif', 'The PHP EXIF extension is required to match capture dates.');
        }

        $image = $this->resolve_first_image($post);
        if (is_wp_error($image)) {
            return $image;
        }
        $exif = @exif_read_data($image['path'], null, true);
        if (!empty($image['temp']) && file_exists($image['path'])) {
            @unlink($image['path']);
        }
        $date = isset($exif['EXIF']['DateTimeOriginal']) ? $exif['EXIF']['DateTimeOriginal'] : '';
        $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y:m:d H:i:s', $date, new DateTimeZone('UTC')) : false;
        if (!$parsed || $parsed->format('Y:m:d H:i:s') !== $date) {
            return new WP_Error('missing_capture_date', 'The post image must have a valid EXIF DateTimeOriginal capture timestamp.');
        }
        $date = $parsed->format('Y-m-d H:i:s');

        $matches = array();
        $page = 1;
        do {
            $response = $this->flickr_oauth_request(
                'https://api.flickr.com/services/rest/',
                'GET',
                array(
                    'method' => 'flickr.people.getPhotos',
                    'user_id' => 'me',
                    'min_taken_date' => $date,
                    'max_taken_date' => $date,
                    'extras' => 'date_taken,media',
                    'per_page' => 500,
                    'page' => $page,
                    'format' => 'json',
                    'nojsoncallback' => 1,
                ),
                $settings['oauth_token'],
                $settings['oauth_token_secret']
            );
            if (is_wp_error($response)) {
                return $response;
            }
            $data = json_decode($response, true);
            if (!is_array($data) || !isset($data['stat'])) {
                return new WP_Error('flickr_response', 'Flickr returned an invalid response.');
            }
            if ($data['stat'] !== 'ok') {
                return new WP_Error('flickr_error', 'Flickr search failed: ' . (isset($data['message']) ? $data['message'] : 'Unknown error.'));
            }
            if (!isset($data['photos']['pages'], $data['photos']['photo']) || !is_numeric($data['photos']['pages']) || !is_array($data['photos']['photo'])) {
                return new WP_Error('flickr_response', 'Flickr returned an incomplete photo list.');
            }
            foreach ($data['photos']['photo'] as $photo) {
                if (!isset($photo['id'], $photo['title'], $photo['datetaken'], $photo['datetakengranularity'], $photo['media']) || !preg_match('/^\d+$/', (string) $photo['id'])) {
                    return new WP_Error('flickr_response', 'Flickr returned incomplete photo details.');
                }
                if ($photo['media'] === 'photo' && (string) $photo['datetakengranularity'] === '0'
                    && (!isset($photo['datetakenunknown']) || (string) $photo['datetakenunknown'] === '0')
                    && $photo['datetaken'] === $date && $this->normalize_match_title($photo['title']) === $title) {
                    $matches[(string) $photo['id']] = true;
                    if (count($matches) > 1) {
                        return new WP_Error('ambiguous_match', 'More than one Flickr photo matches the title and capture time; no association was made.');
                    }
                }
            }
            $page++;
        } while ($page <= (int) $data['photos']['pages']);

        if (!$matches) {
            return new WP_Error('no_match', 'No Flickr photo matched both the title and capture time.');
        }
        return (string) key($matches);
    }

    private function normalize_match_title($title) {
        $title = html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = str_replace(array("\u{2018}", "\u{2019}", "\u{02BC}", "\u{FF07}"), "'", $title);
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $title)), 'UTF-8');
    }

    public function handle_publish_post($new_status, $old_status, $post) {
        if (!($post instanceof WP_Post)) {
            return;
        }

        if ($post->post_type !== 'post') {
            return;
        }

        if (wp_is_post_revision($post->ID) || wp_is_post_autosave($post->ID)) {
            return;
        }

        // Only send when transitioning into publish, not on publish updates.
        if ($new_status !== 'publish' || $old_status === 'publish') {
            return;
        }

        // Queue a delayed verification instead of uploading immediately to avoid
        // conflicts with plugins that mutate publish <-> future states in the same request.
        if (!wp_next_scheduled('flickrer_process_auto_send', array((int) $post->ID))) {
            wp_schedule_single_event(time() + self::AUTO_SEND_DELAY_SECONDS, 'flickrer_process_auto_send', array((int) $post->ID));
        }
    }

    public function process_auto_send($post_id) {
        $post_id = (int) $post_id;
        $post = get_post($post_id);

        if (!$post || !($post instanceof WP_Post) || $post->post_type !== 'post') {
            return;
        }

        if ($post->post_status !== 'publish') {
            return;
        }

        // Do not send while the effective publish time is still in the future.
        $publish_ts = get_post_time('U', true, $post);
        if ($publish_ts && $publish_ts > time()) {
            return;
        }

        if ($this->has_upload_record($post->ID)) {
            error_log('Flickerer skipped scheduled upload for post ' . $post->ID . ': an upload is already recorded.');
            return;
        }

        $lock_value = $this->acquire_auto_send_lock($post->ID);
        if ($lock_value === false) {
            error_log('Flickerer skipped scheduled upload for post ' . $post->ID . ': another scheduled upload is in progress.');
            return;
        }

        try {
            $post = get_post($post_id);
            if (!$post || !($post instanceof WP_Post) || $post->post_type !== 'post' || $post->post_status !== 'publish') {
                return;
            }

            $publish_ts = get_post_time('U', true, $post);
            if ($publish_ts && $publish_ts > time()) {
                return;
            }

            if ($this->has_upload_record($post->ID)) {
                error_log('Flickerer skipped scheduled upload for post ' . $post->ID . ': an upload is already recorded.');
                return;
            }

            $this->send_post_to_flickr($post->ID, false);
        } finally {
            if (!$this->release_auto_send_lock($post_id, $lock_value)) {
                error_log('Flickerer could not release the scheduled upload lock for post ' . $post_id . '.');
            }
        }
    }

    private function has_upload_record($post_id) {
        return get_post_meta($post_id, self::META_LAST_UPLOAD_ID, true) !== ''
            || get_post_meta($post_id, self::META_LAST_UPLOAD_TIME, true) !== '';
    }

    private function acquire_auto_send_lock($post_id) {
        global $wpdb;

        $option_name = '_flickrer_auto_send_lock_' . (int) $post_id;
        $lock_value = time() . ':' . wp_generate_password(20, false, false);
        if (add_option($option_name, $lock_value, '', false)) {
            return $lock_value;
        }

        $existing = get_option($option_name, false);
        if (!is_string($existing)
            || !preg_match('/^(\d+):[a-zA-Z0-9]+$/', $existing, $matches)
            || (int) $matches[1] > time() - self::AUTO_SEND_LOCK_TIMEOUT_SECONDS) {
            return false;
        }

        $deleted = $wpdb->delete(
            $wpdb->options,
            array('option_name' => $option_name, 'option_value' => $existing),
            array('%s', '%s')
        );
        if ($deleted !== 1) {
            return false;
        }

        wp_cache_delete($option_name, 'options');
        wp_cache_delete('alloptions', 'options');

        return add_option($option_name, $lock_value, '', false) ? $lock_value : false;
    }

    private function release_auto_send_lock($post_id, $lock_value) {
        global $wpdb;

        $deleted = $wpdb->delete(
            $wpdb->options,
            array(
                'option_name' => '_flickrer_auto_send_lock_' . (int) $post_id,
                'option_value' => $lock_value,
            ),
            array('%s', '%s')
        );
        if ($deleted === false) {
            return false;
        }
        if ($deleted) {
            wp_cache_delete('_flickrer_auto_send_lock_' . (int) $post_id, 'options');
            wp_cache_delete('alloptions', 'options');
        }
        return true;
    }

    public function handle_flickr_connect() {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        check_admin_referer('flickrer_flickr_connect');

        $settings = $this->get_settings();
        if (empty($settings['api_key']) || empty($settings['api_secret'])) {
            $this->set_admin_notice('error', 'Save API Key and API Secret before connecting Flickr.');
            wp_safe_redirect(admin_url('options-general.php?page=flickrer-to-flickr'));
            exit;
        }

        $callback = admin_url('admin-post.php?action=flickrer_flickr_callback');
        $params = array(
            'oauth_callback' => $callback,
        );

        $response = $this->flickr_oauth_request('https://www.flickr.com/services/oauth/request_token', 'GET', $params, '', '');
        if (is_wp_error($response)) {
            $this->set_admin_notice('error', 'Flickr connect failed: ' . $response->get_error_message());
            wp_safe_redirect(admin_url('options-general.php?page=flickrer-to-flickr'));
            exit;
        }

        parse_str($response, $token_data);

        if (empty($token_data['oauth_token']) || empty($token_data['oauth_token_secret'])) {
            $this->set_admin_notice('error', 'Unexpected Flickr request token response.');
            wp_safe_redirect(admin_url('options-general.php?page=flickrer-to-flickr'));
            exit;
        }

        $settings['request_token'] = sanitize_text_field($token_data['oauth_token']);
        $settings['request_token_secret'] = sanitize_text_field($token_data['oauth_token_secret']);
        update_option(self::OPTION_KEY, $settings);

        set_transient(
            self::TRANSIENT_REQUEST_TOKEN . get_current_user_id(),
            array(
                'oauth_token' => $settings['request_token'],
                'oauth_token_secret' => $settings['request_token_secret'],
            ),
            15 * MINUTE_IN_SECONDS
        );

        set_transient(
            self::TRANSIENT_REQUEST_TOKEN_BY_TOKEN . $settings['request_token'],
            array(
                'oauth_token' => $settings['request_token'],
                'oauth_token_secret' => $settings['request_token_secret'],
            ),
            15 * MINUTE_IN_SECONDS
        );

        $auth_url = add_query_arg(
            array(
                'oauth_token' => $settings['request_token'],
                'perms' => 'write',
            ),
            'https://www.flickr.com/services/oauth/authorize'
        );

        wp_redirect(esc_url_raw($auth_url));
        exit;
    }

    public function handle_flickr_callback() {
        $oauth_problem = isset($_GET['oauth_problem']) ? sanitize_text_field(wp_unslash($_GET['oauth_problem'])) : '';
        if (!empty($oauth_problem)) {
            $this->set_admin_notice('error', 'Flickr authorization failed: ' . $oauth_problem);
            wp_safe_redirect(admin_url('options-general.php?page=flickrer-to-flickr'));
            exit;
        }

        $oauth_token = isset($_GET['oauth_token']) ? sanitize_text_field(wp_unslash($_GET['oauth_token'])) : '';
        $oauth_verifier = isset($_GET['oauth_verifier']) ? sanitize_text_field(wp_unslash($_GET['oauth_verifier'])) : '';

        $settings = $this->get_settings();
        $backup_by_user = null;
        if (is_user_logged_in()) {
            $backup_by_user = get_transient(self::TRANSIENT_REQUEST_TOKEN . get_current_user_id());
        }

        $backup_by_token = null;
        if (!empty($oauth_token)) {
            $backup_by_token = get_transient(self::TRANSIENT_REQUEST_TOKEN_BY_TOKEN . $oauth_token);
        }

        $request_token_secret = isset($settings['request_token_secret']) ? $settings['request_token_secret'] : '';

        if (empty($request_token_secret) && is_array($backup_by_token) && !empty($backup_by_token['oauth_token_secret'])) {
            $request_token_secret = $backup_by_token['oauth_token_secret'];
        }

        if (empty($request_token_secret) && is_array($backup_by_user) && !empty($backup_by_user['oauth_token_secret'])) {
            if (empty($oauth_token) || (isset($backup_by_user['oauth_token']) && $backup_by_user['oauth_token'] === $oauth_token)) {
                $request_token_secret = $backup_by_user['oauth_token_secret'];
            }
        }

        if (empty($oauth_token) || empty($oauth_verifier) || empty($request_token_secret)) {
            $details = array();
            if (empty($oauth_token)) {
                $details[] = 'oauth_token';
            }
            if (empty($oauth_verifier)) {
                $details[] = 'oauth_verifier';
            }
            if (empty($request_token_secret)) {
                $details[] = 'request token secret';
            }

            $this->set_admin_notice('error', 'Invalid Flickr callback response. Missing: ' . implode(', ', $details));
            wp_safe_redirect(admin_url('options-general.php?page=flickrer-to-flickr'));
            exit;
        }

        $params = array('oauth_verifier' => $oauth_verifier);
        $response = $this->flickr_oauth_request(
            'https://www.flickr.com/services/oauth/access_token',
            'GET',
            $params,
            $oauth_token,
            $request_token_secret
        );

        if (is_wp_error($response)) {
            $this->set_admin_notice('error', 'Flickr access token exchange failed: ' . $response->get_error_message());
            wp_safe_redirect(admin_url('options-general.php?page=flickrer-to-flickr'));
            exit;
        }

        parse_str($response, $access_data);

        if (empty($access_data['oauth_token']) || empty($access_data['oauth_token_secret'])) {
            $this->set_admin_notice('error', 'Unexpected Flickr access token response.');
            wp_safe_redirect(admin_url('options-general.php?page=flickrer-to-flickr'));
            exit;
        }

        $settings['oauth_token'] = sanitize_text_field($access_data['oauth_token']);
        $settings['oauth_token_secret'] = sanitize_text_field($access_data['oauth_token_secret']);
        $settings['user_nsid'] = isset($access_data['user_nsid']) ? sanitize_text_field($access_data['user_nsid']) : '';
        $settings['username'] = isset($access_data['username']) ? sanitize_text_field($access_data['username']) : '';
        $settings['request_token'] = '';
        $settings['request_token_secret'] = '';

        update_option(self::OPTION_KEY, $settings);
        if (is_user_logged_in()) {
            delete_transient(self::TRANSIENT_REQUEST_TOKEN . get_current_user_id());
        }
        if (!empty($oauth_token)) {
            delete_transient(self::TRANSIENT_REQUEST_TOKEN_BY_TOKEN . $oauth_token);
        }

        $this->set_admin_notice('success', 'Flickr account connected.');
        wp_safe_redirect(admin_url('options-general.php?page=flickrer-to-flickr'));
        exit;
    }

    public function handle_flickr_disconnect() {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        check_admin_referer('flickrer_flickr_disconnect');

        $settings = $this->get_settings();
        $settings['oauth_token'] = '';
        $settings['oauth_token_secret'] = '';
        $settings['user_nsid'] = '';
        $settings['username'] = '';
        $settings['request_token'] = '';
        $settings['request_token_secret'] = '';

        update_option(self::OPTION_KEY, $settings);
        if (is_user_logged_in()) {
            delete_transient(self::TRANSIENT_REQUEST_TOKEN . get_current_user_id());
        }

        $this->set_admin_notice('success', 'Flickr account disconnected.');
        wp_safe_redirect(admin_url('options-general.php?page=flickrer-to-flickr'));
        exit;
    }

    private function send_post_to_flickr($post_id, $is_manual) {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'post') {
            return new WP_Error('invalid_post', 'Only standard posts can be sent to Flickr.');
        }

        $settings = $this->get_settings();
        $missing = $this->get_missing_flickr_config($settings);
        if (!empty($missing)) {
            $labels = array(
                'api_key' => 'API Key',
                'api_secret' => 'API Secret',
                'oauth_token' => 'Connected Flickr account token',
                'oauth_token_secret' => 'Connected Flickr account token secret',
            );

            $missing_labels = array();
            foreach ($missing as $key) {
                $missing_labels[] = isset($labels[$key]) ? $labels[$key] : $key;
            }

            $settings_url = admin_url('options-general.php?page=flickrer-to-flickr');
            $message = sprintf(
                'Flickr is not fully configured. Missing: %1$s. Complete setup in Settings -> Flickerer: %2$s',
                implode(', ', $missing_labels),
                $settings_url
            );

            return new WP_Error('missing_credentials', $message);
        }

        $image_data = $this->resolve_first_image($post);
        if (is_wp_error($image_data)) {
            return $image_data;
        }

        $caption = $this->build_caption($post);
        $title = $post->post_title;

        $tags = array();

        if (!empty($settings['default_tags'])) {
            $tags = array_merge($tags, preg_split('/\s+/', trim($settings['default_tags'])));
        }

        $exif_tags = $this->extract_exif_tags($image_data['path']);
        $tags = array_merge($tags, $exif_tags);
        $tags = $this->normalize_tags($tags);

        $upload_params = array(
            'title' => $title,
            'description' => $caption,
            'tags' => implode(' ', $tags),
            'is_public' => isset($settings['is_public']) ? (int) $settings['is_public'] : 0,
            'is_friend' => isset($settings['is_friend']) ? (int) $settings['is_friend'] : 0,
            'is_family' => isset($settings['is_family']) ? (int) $settings['is_family'] : 0,
            'hidden' => 1,
        );

        $upload_result = $this->flickr_upload_photo(
            $image_data['path'],
            $upload_params,
            $settings['api_key'],
            $settings['api_secret'],
            $settings['oauth_token'],
            $settings['oauth_token_secret']
        );

        if (!empty($image_data['temp']) && file_exists($image_data['path'])) {
            @unlink($image_data['path']);
        }

        if (is_wp_error($upload_result)) {
            if ($is_manual) {
                return $upload_result;
            }

            error_log('Flickerer upload failed for post ' . $post_id . ': ' . $upload_result->get_error_message());
            return $upload_result;
        }

        update_post_meta($post_id, self::META_LAST_UPLOAD_ID, $upload_result);
        update_post_meta($post_id, self::META_LAST_UPLOAD_TIME, gmdate('Y-m-d H:i:s'));

        return $upload_result;
    }

    private function build_caption($post) {
        $content = wp_strip_all_tags($post->post_content, true);
        $content = trim(preg_replace('/\s+/', ' ', $content));
        return mb_substr($content, 0, 5000);
    }

    private function get_first_image_src($post) {
        if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $post->post_content, $m)) {
            return $m[1];
        }
        return '';
    }

    private function resolve_first_image($post) {
        $src = $this->get_first_image_src($post);
        if ($src !== '') {
            $resolved = $this->resolve_image_src_to_path($src);
            if (!is_wp_error($resolved)) {
                return $resolved;
            }
        }

        $thumb_id = get_post_thumbnail_id($post->ID);
        if ($thumb_id) {
            $path = get_attached_file($thumb_id);
            if ($path && file_exists($path)) {
                return array('path' => $path, 'temp' => false);
            }
        }

        return new WP_Error('no_image', 'No usable image was found. Add an image to the post content or set a featured image.');
    }

    private function resolve_image_src_to_path($src) {
        $attachment_id = attachment_url_to_postid($src);
        if ($attachment_id) {
            $path = get_attached_file($attachment_id);
            if ($path && file_exists($path)) {
                return array('path' => $path, 'temp' => false);
            }
        }

        if (filter_var($src, FILTER_VALIDATE_URL)) {
            $tmp = download_url($src);
            if (!is_wp_error($tmp) && file_exists($tmp)) {
                return array('path' => $tmp, 'temp' => true);
            }
        }

        return new WP_Error('image_not_resolved', 'Unable to resolve first image source to a local file.');
    }

    private function extract_exif_tags($image_path) {
        $tags = array();

        if (!function_exists('exif_read_data')) {
            return $tags;
        }

        $exif = @exif_read_data($image_path, null, true);
        if (!$exif || !is_array($exif)) {
            return $tags;
        }

        $wanted = array(
            'IFD0' => array('Make', 'Model', 'ImageDescription'),
            'EXIF' => array('LensModel', 'DateTimeOriginal', 'FNumber', 'ExposureTime', 'FocalLength', 'ISOSpeedRatings'),
            'GPS' => array('GPSLatitudeRef', 'GPSLongitudeRef'),
        );

        foreach ($wanted as $section => $keys) {
            if (empty($exif[$section]) || !is_array($exif[$section])) {
                continue;
            }

            foreach ($keys as $key) {
                if (!isset($exif[$section][$key])) {
                    continue;
                }

                $value = $exif[$section][$key];

                if (is_array($value)) {
                    $value = implode('_', array_map('strval', $value));
                } else {
                    $value = (string) $value;
                }

                $value = trim($value);
                if ($value === '') {
                    continue;
                }

                $parts = preg_split('/[\s,;:\/\\]+/', $value);
                if (!is_array($parts)) {
                    continue;
                }

                foreach ($parts as $part) {
                    $part = sanitize_title($part);
                    if ($part !== '') {
                        $tags[] = $part;
                    }
                }
            }
        }

        return $tags;
    }

    private function normalize_tags($tags) {
        $clean = array();

        foreach ($tags as $tag) {
            $tag = sanitize_text_field((string) $tag);
            $tag = strtolower(trim($tag));
            $tag = preg_replace('/\s+/', '_', $tag);
            $tag = preg_replace('/[^a-z0-9_\-]/', '', $tag);

            if ($tag === '') {
                continue;
            }

            $clean[] = $tag;
        }

        $clean = array_values(array_unique($clean));

        return array_slice($clean, 0, 20);
    }

    private function flickr_upload_photo($photo_path, $params, $api_key, $api_secret, $oauth_token, $oauth_token_secret) {
        if (!function_exists('curl_init')) {
            return new WP_Error('curl_missing', 'cURL extension is required for Flickr uploads.');
        }

        if (!file_exists($photo_path)) {
            return new WP_Error('file_missing', 'Image file does not exist at upload time.');
        }

        $oauth_params = $this->build_oauth_params($api_key, $oauth_token);
        $oauth_params['oauth_signature'] = $this->oauth_signature(
            'POST',
            'https://up.flickr.com/services/upload/',
            array_merge($oauth_params, $params),
            $api_secret,
            $oauth_token_secret
        );

        $post_fields = array_merge($params, $oauth_params);
        $post_fields['photo'] = curl_file_create($photo_path, mime_content_type($photo_path), basename($photo_path));

        $ch = curl_init('https://up.flickr.com/services/upload/');

        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        $response = curl_exec($ch);
        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);

        curl_close($ch);

        if ($response === false) {
            return new WP_Error('upload_http', 'Flickr upload transport failure: ' . $curl_err);
        }

        if ($http_code < 200 || $http_code >= 300) {
            return new WP_Error('upload_http_status', 'Flickr upload returned HTTP ' . $http_code);
        }

        $xml = simplexml_load_string($response);
        if (!$xml) {
            return new WP_Error('upload_parse', 'Unable to parse Flickr upload response.');
        }

        if ((string) $xml['stat'] !== 'ok') {
            $err_msg = isset($xml->err['msg']) ? (string) $xml->err['msg'] : 'Unknown Flickr upload error.';
            return new WP_Error('upload_failed', $err_msg);
        }

        $photo_id = (string) $xml->photoid;
        if ($photo_id === '') {
            return new WP_Error('upload_missing_photo_id', 'Flickr response did not include a photo ID.');
        }

        return $photo_id;
    }

    private function flickr_oauth_request($url, $method, $extra_params, $token, $token_secret) {
        $settings = $this->get_settings();
        $api_key = isset($settings['api_key']) ? $settings['api_key'] : '';
        $api_secret = isset($settings['api_secret']) ? $settings['api_secret'] : '';

        if (empty($api_key) || empty($api_secret)) {
            return new WP_Error('missing_api', 'Missing Flickr API key/secret.');
        }

        $oauth = $this->build_oauth_params($api_key, $token);
        $all = array_merge($oauth, $extra_params);

        $oauth['oauth_signature'] = $this->oauth_signature($method, $url, $all, $api_secret, $token_secret);

        $query = array_merge($extra_params, $oauth);

        $request_url = $url;
        $encoded_query = $this->build_rfc3986_query($query);

        if (strtoupper($method) === 'GET') {
            $request_url = $url . '?' . $encoded_query;
            $response = wp_remote_get($request_url, array(
                'timeout' => 30,
                'headers' => array(
                    'Accept' => '*/*',
                ),
            ));
        } else {
            $response = wp_remote_post($request_url, array(
                'timeout' => 30,
                'headers' => array(
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'Accept' => '*/*',
                ),
                'body' => $encoded_query,
            ));
        }

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return new WP_Error('oauth_http_status', 'Flickr OAuth endpoint returned HTTP ' . $code);
        }

        return wp_remote_retrieve_body($response);
    }

    private function build_rfc3986_query($params) {
        $pairs = array();

        foreach ($params as $k => $v) {
            $pairs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }

        return implode('&', $pairs);
    }

    private function build_oauth_params($api_key, $token = '') {
        $params = array(
            'oauth_consumer_key' => $api_key,
            'oauth_nonce' => wp_generate_password(24, false, false),
            'oauth_signature_method' => 'HMAC-SHA1',
            'oauth_timestamp' => time(),
            'oauth_version' => '1.0',
        );

        if (!empty($token)) {
            $params['oauth_token'] = $token;
        }

        return $params;
    }

    private function oauth_signature($method, $url, $params, $consumer_secret, $token_secret = '') {
        ksort($params);

        $pairs = array();
        foreach ($params as $k => $v) {
            $pairs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }

        $base = strtoupper($method) . '&' . rawurlencode($url) . '&' . rawurlencode(implode('&', $pairs));
        $key = rawurlencode($consumer_secret) . '&' . rawurlencode($token_secret);

        return base64_encode(hash_hmac('sha1', $base, $key, true));
    }

    private function get_settings() {
        $defaults = array(
            'api_key' => '',
            'api_secret' => '',
            'oauth_token' => '',
            'oauth_token_secret' => '',
            'user_nsid' => '',
            'username' => '',
            'request_token' => '',
            'request_token_secret' => '',
            'default_tags' => 'wordpress flickr',
            'is_public' => 1,
            'is_friend' => 0,
            'is_family' => 0,
        );

        $saved = get_option(self::OPTION_KEY, array());

        if (!is_array($saved)) {
            $saved = array();
        }

        return array_merge($defaults, $saved);
    }

    private function get_missing_flickr_config($settings) {
        $required = array('api_key', 'api_secret', 'oauth_token', 'oauth_token_secret');
        $missing = array();

        foreach ($required as $key) {
            if (empty($settings[$key])) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    private function set_admin_notice($type, $message) {
        if (!is_user_logged_in()) {
            return;
        }

        $user_id = get_current_user_id();
        set_transient('flickrer_notice_' . $user_id, array(
            'type' => $type,
            'message' => $message,
        ), 60);
    }

    public function render_admin_notice() {
        if (!is_user_logged_in()) {
            return;
        }

        $user_id = get_current_user_id();
        $notice = get_transient('flickrer_notice_' . $user_id);

        if (!$notice || !is_array($notice)) {
            return;
        }

        delete_transient('flickrer_notice_' . $user_id);

        $class = 'notice notice-info';
        if (!empty($notice['type']) && $notice['type'] === 'error') {
            $class = 'notice notice-error';
        } elseif (!empty($notice['type']) && $notice['type'] === 'success') {
            $class = 'notice notice-success';
        }

        echo '<div class="' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
    }
}

new Flickrer_To_Flickr();
