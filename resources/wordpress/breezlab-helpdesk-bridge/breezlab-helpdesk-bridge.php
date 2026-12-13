<?php
/**
 * Plugin Name: Breezlab Helpdesk Bridge
 * Description: Private S3 attachments for the Breezlab WordPress helpdesk.
 * Version: 0.4.1
 * Author: Breezlab PTE. LTD.
 * Requires at least: 6.5
 * Requires PHP: 8.1
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Breezlab_Helpdesk_Attachments {
    private const META_KEY = '_breezlab_private_attachments';
    private const MAX_FILE_SIZE = 26214400; // 25 MiB.

    public static function boot(): void {
        add_action('add_meta_boxes_support_ticket', [self::class, 'add_meta_box']);
        add_action('wp_ajax_breezlab_upload_attachment', [self::class, 'upload']);
        add_action('admin_post_breezlab_download_attachment', [self::class, 'download']);
        add_action('admin_post_breezlab_delete_attachment', [self::class, 'delete']);
        add_action('rest_api_init', [self::class, 'register_rest_routes']);
    }

    public static function register_rest_routes(): void {
        register_rest_route(
            'breezlab-helpdesk/v1',
            '/tickets/(?P<ticket_reference>[A-Za-z0-9_-]+)/attachments',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [self::class, 'rest_upload'],
                'permission_callback' => [self::class, 'rest_upload_permission'],
                'args'                => [
                    'ticket_reference' => [
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        register_rest_route(
            'breezlab-helpdesk/v1',
            '/tickets/(?P<ticket_reference>[A-Za-z0-9_-]+)/replies/(?P<reply_id>\d+)/attachments',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [self::class, 'rest_reply_upload'],
                'permission_callback' => [self::class, 'rest_reply_upload_permission'],
                'args'                => [
                    'ticket_reference' => [
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'reply_id' => [
                        'required'          => true,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );
    }

    public static function rest_upload_permission(WP_REST_Request $request) {
        if (!is_user_logged_in()) {
            return new WP_Error(
                'breezlab_attachment_authentication_required',
                'Authentication is required.',
                ['status' => 401]
            );
        }

        $ticket_id = self::resolve_ticket_id(
            (string) $request->get_param('ticket_reference')
        );

        if (!$ticket_id) {
            return new WP_Error(
                'breezlab_attachment_ticket_not_found',
                'Support Ticket not found.',
                ['status' => 404]
            );
        }

        if (function_exists('breezlab_ticket_api_user_has_ticket_access')) {
            $allowed = breezlab_ticket_api_user_has_ticket_access(
                $ticket_id,
                'edit_post'
            );
        } else {
            $allowed = current_user_can('edit_post', $ticket_id);
        }

        if (!$allowed) {
            return new WP_Error(
                'breezlab_attachment_forbidden',
                'You do not have permission to upload to this ticket.',
                ['status' => 403]
            );
        }

        return true;
    }

    public static function rest_upload(WP_REST_Request $request): WP_REST_Response {
        $ticket_id = self::resolve_ticket_id(
            (string) $request->get_param('ticket_reference')
        );
        $file_params = $request->get_file_params();
        $files       = $file_params['files'] ?? $file_params['breezlab_files'] ?? null;

        if (!is_array($files) || empty($files['name'])) {
            return new WP_REST_Response([
                'uploaded' => 0,
                'files'    => [],
                'errors'   => ['WordPress received no files. Use multipart field files[].'],
            ], 400);
        }

        $files  = self::normalize_files($files);
        $result = self::upload_ticket_files($ticket_id, $files);

        if ($result['uploaded'] < 1) {
            $status = 400;
        } elseif (!empty($result['errors'])) {
            $status = 207;
        } else {
            $status = 201;
        }

        return new WP_REST_Response([
            'ticket_id'     => $ticket_id,
            'ticket_number' => (string) get_post_meta(
                $ticket_id,
                'ticket_number',
                true
            ),
            'uploaded'      => $result['uploaded'],
            'files'         => $result['files'],
            'errors'        => $result['errors'],
        ], $status);
    }

    public static function rest_reply_upload_permission(WP_REST_Request $request) {
        $ticket_permission = self::rest_upload_permission($request);

        if (is_wp_error($ticket_permission)) {
            return $ticket_permission;
        }

        $ticket_id = self::resolve_ticket_id(
            (string) $request->get_param('ticket_reference')
        );
        $reply_id = absint($request->get_param('reply_id'));

        if (!$reply_id || get_post_type($reply_id) !== 'support_reply') {
            return new WP_Error(
                'breezlab_attachment_reply_not_found',
                'Support Reply not found.',
                ['status' => 404]
            );
        }

        $reply_ticket_id = absint(
            get_post_meta($reply_id, 'support_ticket', true)
        );

        if (!$reply_ticket_id) {
            $reply_ticket_id = (int) wp_get_post_parent_id($reply_id);
        }

        if ($reply_ticket_id !== $ticket_id) {
            return new WP_Error(
                'breezlab_attachment_reply_ticket_mismatch',
                'The reply does not belong to this ticket.',
                ['status' => 400]
            );
        }

        return true;
    }

    public static function rest_reply_upload(WP_REST_Request $request): WP_REST_Response {
        $ticket_id = self::resolve_ticket_id(
            (string) $request->get_param('ticket_reference')
        );
        $reply_id    = absint($request->get_param('reply_id'));
        $file_params = $request->get_file_params();
        $files       = $file_params['files'] ?? $file_params['breezlab_files'] ?? null;

        if (!is_array($files) || empty($files['name'])) {
            return new WP_REST_Response([
                'uploaded' => 0,
                'files'    => [],
                'errors'   => ['WordPress received no files. Use multipart field files[].'],
            ], 400);
        }

        $files  = self::normalize_files($files);
        $result = self::upload_reply_files($ticket_id, $reply_id, $files);

        if ($result['uploaded'] < 1) {
            $status = 400;
        } elseif (!empty($result['errors'])) {
            $status = 207;
        } else {
            $status = 201;
        }

        return new WP_REST_Response([
            'ticket_id'     => $ticket_id,
            'ticket_number' => (string) get_post_meta(
                $ticket_id,
                'ticket_number',
                true
            ),
            'reply_id'      => $reply_id,
            'uploaded'      => $result['uploaded'],
            'files'         => $result['files'] ?? [],
            'errors'        => $result['errors'],
        ], $status);
    }

    public static function add_meta_box(): void {
        add_meta_box(
            'breezlab-private-attachments',
            'Attachments',
            [self::class, 'render_meta_box'],
            'support_ticket',
            'normal',
            'default'
        );
    }

    public static function render_meta_box(WP_Post $post): void {
        if (!current_user_can('edit_post', $post->ID)) {
            echo '<p>You do not have permission to access these attachments.</p>';
            return;
        }

        $attachments = array_values(array_filter(
            self::get_attachments($post->ID),
            static fn($attachment) => empty($attachment['reply_ref'])
        ));
        if ($attachments) {
            echo '<table class="widefat striped"><thead><tr><th>File</th><th>Uploaded by</th><th>Date</th><th></th></tr></thead><tbody>';
            foreach ($attachments as $attachment) {
                if (empty($attachment['id']) || empty($attachment['name'])) {
                    continue;
                }

                $download_url = wp_nonce_url(
                    admin_url('admin-post.php?action=breezlab_download_attachment&ticket_id=' . $post->ID . '&attachment_id=' . rawurlencode($attachment['id'])),
                    'breezlab_download_attachment_' . $post->ID . '_' . $attachment['id']
                );
                $delete_url = wp_nonce_url(
                    admin_url('admin-post.php?action=breezlab_delete_attachment&ticket_id=' . $post->ID . '&attachment_id=' . rawurlencode($attachment['id'])),
                    'breezlab_delete_attachment_' . $post->ID . '_' . $attachment['id']
                );
                $user = !empty($attachment['user_id']) ? get_userdata((int) $attachment['user_id']) : false;
                $uploaded_by = $user ? $user->display_name : 'Unknown user';
                $date = !empty($attachment['uploaded_at']) ? wp_date('Y-m-d H:i', (int) $attachment['uploaded_at']) : '';

                echo '<tr>';
                echo '<td><a href="' . esc_url($download_url) . '">' . esc_html($attachment['name']) . '</a><br><small>' . esc_html(size_format((int) ($attachment['size'] ?? 0))) . '</small></td>';
                echo '<td>' . esc_html($uploaded_by) . '</td>';
                echo '<td>' . esc_html($date) . '</td>';
                echo '<td><a class="button-link-delete" href="' . esc_url($delete_url) . '" onclick="return confirm(\'Delete this private attachment?\');">Delete</a></td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        } else {
            echo '<p>No private attachments yet.</p>';
        }

        $field_id = 'breezlab-private-files-' . $post->ID;
        $status_id = 'breezlab-private-status-' . $post->ID;
        echo '<hr>';
        echo '<p><input id="' . esc_attr($field_id) . '" type="file" multiple></p>';
        echo '<p class="description">Allowed: images, PDF, Office documents, text/CSV, ZIP, audio and video. Maximum 25 MB per file.</p>';
        echo '<p><button type="button" class="button button-primary" id="breezlab-private-upload-' . esc_attr((string) $post->ID) . '">Upload</button> <span id="' . esc_attr($status_id) . '"></span></p>';
        ?>
        <script>
        (function () {
            const button = document.getElementById(<?php echo wp_json_encode('breezlab-private-upload-' . $post->ID); ?>);
            const input = document.getElementById(<?php echo wp_json_encode($field_id); ?>);
            const status = document.getElementById(<?php echo wp_json_encode($status_id); ?>);
            if (!button || !input || !status) return;

            button.addEventListener('click', async function () {
                if (!input.files.length) {
                    status.textContent = 'Please choose at least one file.';
                    return;
                }
                button.disabled = true;
                status.textContent = 'Uploading…';
                const data = new FormData();
                data.append('action', 'breezlab_upload_attachment');
                data.append('ticket_id', <?php echo wp_json_encode((string) $post->ID); ?>);
                data.append('nonce', <?php echo wp_json_encode(wp_create_nonce('breezlab_upload_attachment_' . $post->ID)); ?>);
                for (const file of input.files) data.append('breezlab_files[]', file, file.name);

                try {
                    const response = await fetch(ajaxurl, {method: 'POST', body: data, credentials: 'same-origin'});
                    const result = await response.json();
                    if (!response.ok || !result.success) {
                        throw new Error(result?.data?.message || 'Upload failed.');
                    }
                    status.textContent = result.data.message;
                    window.location.reload();
                } catch (error) {
                    status.textContent = error.message || 'Upload failed.';
                    button.disabled = false;
                }
            });
        }());
        </script>
        <?php
    }

    public static function upload(): void {
        $ticket_id = isset($_POST['ticket_id']) ? absint($_POST['ticket_id']) : 0;
        if (!$ticket_id || get_post_type($ticket_id) !== 'support_ticket') {
            wp_send_json_error(['message' => 'Invalid support ticket.'], 400);
        }
        if (!is_user_logged_in() || !current_user_can('edit_post', $ticket_id)) {
            wp_send_json_error(['message' => 'You do not have permission to edit this ticket.'], 403);
        }
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'breezlab_upload_attachment_' . $ticket_id)) {
            wp_send_json_error(['message' => 'Security check failed. Reload this ticket and try again.'], 403);
        }

        if (empty($_FILES['breezlab_files']) || !is_array($_FILES['breezlab_files']['name'] ?? null)) {
            wp_send_json_error(['message' => 'WordPress received no files.'], 400);
        }

        $files = $_FILES['breezlab_files'];
        $attachments = self::get_attachments($ticket_id);
        $errors = [];
        $uploaded = 0;

        foreach ($files['name'] as $index => $original_name) {
            $error = (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                $errors[] = sanitize_file_name((string) $original_name) . ': upload error ' . $error;
                continue;
            }

            $tmp_name = (string) ($files['tmp_name'][$index] ?? '');
            $size = (int) ($files['size'][$index] ?? 0);
            $name = sanitize_file_name(wp_unslash((string) $original_name));
            $max_size = (int) apply_filters('breezlab_helpdesk_max_attachment_size', self::MAX_FILE_SIZE, $ticket_id);

            if ($name === '' || !is_uploaded_file($tmp_name)) {
                $errors[] = ($name ?: 'Unnamed file') . ': invalid upload.';
                continue;
            }
            if ($size < 1 || $size > $max_size) {
                $errors[] = $name . ': file must be between 1 byte and ' . size_format($max_size) . '.';
                continue;
            }

            $filetype = wp_check_filetype($name, self::allowed_mimes());
            if (empty($filetype['type']) || empty($filetype['ext'])) {
                $errors[] = $name . ': file type is not allowed.';
                continue;
            }

            $contents = file_get_contents($tmp_name);
            if ($contents === false) {
                $errors[] = $name . ': could not read uploaded file.';
                continue;
            }

            $id = wp_generate_uuid4();
            $key = 'tickets/' . $ticket_id . '/' . $id . '-' . $name;
            $result = (new Breezlab_Helpdesk_S3())->put($key, $contents, $filetype['type']);

            if (is_wp_error($result)) {
                $errors[] = $name . ': ' . $result->get_error_message();
                continue;
            }

            $attachments[] = [
                'id'          => $id,
                'key'         => $key,
                'name'        => $name,
                'type'        => $filetype['type'],
                'size'        => $size,
                'user_id'     => get_current_user_id(),
                'uploaded_at' => time(),
                'reply_ref'   => '',
            ];
            $uploaded++;
        }

        if ($uploaded > 0) {
            update_post_meta($ticket_id, self::META_KEY, $attachments);
        }
        $message = $uploaded . ' private attachment(s) uploaded.';
        if ($errors) {
            $message .= ' ' . implode(' ', $errors);
        }
        if ($uploaded < 1) {
            wp_send_json_error(['message' => $message], 400);
        }
        wp_send_json_success(['message' => $message]);
    }

    /** Store one or more direct ticket attachments received by the REST API. */
    public static function upload_ticket_files(int $ticket_id, array $files): array {
        if (!$ticket_id || get_post_type($ticket_id) !== 'support_ticket') {
            return [
                'uploaded' => 0,
                'files'    => [],
                'errors'   => ['Invalid support ticket.'],
            ];
        }

        $attachments = self::get_attachments($ticket_id);
        $errors       = [];
        $uploaded     = [];

        if (!is_array($files['name'] ?? null)) {
            return [
                'uploaded' => 0,
                'files'    => [],
                'errors'   => ['WordPress received no files.'],
            ];
        }

        foreach ($files['name'] as $index => $original_name) {
            $error = (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE);

            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $name = sanitize_file_name(
                wp_unslash((string) $original_name)
            );

            if ($error !== UPLOAD_ERR_OK) {
                $errors[] = ($name ?: 'Unnamed file') . ': upload error ' . $error;
                continue;
            }

            $tmp_name = (string) ($files['tmp_name'][$index] ?? '');
            $size     = (int) ($files['size'][$index] ?? 0);
            $max_size = (int) apply_filters(
                'breezlab_helpdesk_max_attachment_size',
                self::MAX_FILE_SIZE,
                $ticket_id
            );

            if ($name === '' || !is_uploaded_file($tmp_name)) {
                $errors[] = ($name ?: 'Unnamed file') . ': invalid upload.';
                continue;
            }

            if ($size < 1 || $size > $max_size) {
                $errors[] = $name . ': file must be between 1 byte and ' .
                    size_format($max_size) . '.';
                continue;
            }

            $filetype = wp_check_filetype($name, self::allowed_mimes());

            if (empty($filetype['type']) || empty($filetype['ext'])) {
                $errors[] = $name . ': file type is not allowed.';
                continue;
            }

            $contents = file_get_contents($tmp_name);

            if ($contents === false) {
                $errors[] = $name . ': could not read uploaded file.';
                continue;
            }

            $id     = wp_generate_uuid4();
            $key    = 'tickets/' . $ticket_id . '/' . $id . '-' . $name;
            $result = (new Breezlab_Helpdesk_S3())->put(
                $key,
                $contents,
                $filetype['type']
            );

            if (is_wp_error($result)) {
                $errors[] = $name . ': ' . $result->get_error_message();
                continue;
            }

            $attachment = [
                'id'          => $id,
                'key'         => $key,
                'name'        => $name,
                'type'        => $filetype['type'],
                'size'        => $size,
                'user_id'     => get_current_user_id(),
                'uploaded_at' => time(),
                'reply_ref'   => '',
            ];

            $attachments[] = $attachment;
            $uploaded[]    = [
                'attachment_id' => $id,
                'name'          => $name,
                'type'          => $filetype['type'],
                'size'          => $size,
                'uploaded_at'   => wp_date('c', $attachment['uploaded_at']),
            ];
        }

        if ($uploaded) {
            update_post_meta($ticket_id, self::META_KEY, $attachments);
            wp_update_post(['ID' => $ticket_id]);
        }

        return [
            'uploaded' => count($uploaded),
            'files'    => $uploaded,
            'errors'   => $errors,
        ];
    }

    /**
     * Store files submitted with a newly-created Support Reply.
     * Returns counts/messages so the existing reply AJAX handler can respond safely.
     */
    public static function upload_reply_files(int $ticket_id, int $reply_id, array $files): array {
        if (!$ticket_id || get_post_type($ticket_id) !== 'support_ticket' ||
            !$reply_id || get_post_type($reply_id) !== 'support_reply') {
            return ['uploaded' => 0, 'files' => [], 'errors' => ['Invalid ticket or reply.']];
        }

        $attachments = self::get_attachments($ticket_id);
        $errors = [];
        $uploaded = [];

        if (!is_array($files['name'] ?? null)) {
            return ['uploaded' => 0, 'files' => [], 'errors' => ['WordPress received no reply attachments.']];
        }

        foreach ($files['name'] as $index => $original_name) {
            $error = (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                $errors[] = sanitize_file_name((string) $original_name) . ': upload error ' . $error;
                continue;
            }

            $tmp_name = (string) ($files['tmp_name'][$index] ?? '');
            $size = (int) ($files['size'][$index] ?? 0);
            $name = sanitize_file_name(wp_unslash((string) $original_name));
            $max_size = (int) apply_filters('breezlab_helpdesk_max_attachment_size', self::MAX_FILE_SIZE, $ticket_id);

            if ($name === '' || !is_uploaded_file($tmp_name)) {
                $errors[] = ($name ?: 'Unnamed file') . ': invalid upload.';
                continue;
            }
            if ($size < 1 || $size > $max_size) {
                $errors[] = $name . ': file must be between 1 byte and ' . size_format($max_size) . '.';
                continue;
            }

            $filetype = wp_check_filetype($name, self::allowed_mimes());
            if (empty($filetype['type']) || empty($filetype['ext'])) {
                $errors[] = $name . ': file type is not allowed.';
                continue;
            }

            $contents = file_get_contents($tmp_name);
            if ($contents === false) {
                $errors[] = $name . ': could not read uploaded file.';
                continue;
            }

            $id = wp_generate_uuid4();
            $key = 'tickets/' . $ticket_id . '/replies/' . $reply_id . '/' . $id . '-' . $name;
            $result = (new Breezlab_Helpdesk_S3())->put($key, $contents, $filetype['type']);

            if (is_wp_error($result)) {
                $errors[] = $name . ': ' . $result->get_error_message();
                continue;
            }

            $attachment = [
                'id'          => $id,
                'key'         => $key,
                'name'        => $name,
                'type'        => $filetype['type'],
                'size'        => $size,
                'user_id'     => get_current_user_id(),
                'uploaded_at' => time(),
                'reply_ref'   => $reply_id,
            ];

            $attachments[] = $attachment;
            $uploaded[] = [
                'attachment_id' => $id,
                'name'          => $name,
                'type'          => $filetype['type'],
                'size'          => $size,
                'uploaded_at'   => wp_date('c', $attachment['uploaded_at']),
            ];
        }

        if ($uploaded) {
            update_post_meta($ticket_id, self::META_KEY, $attachments);
            wp_update_post(['ID' => $ticket_id]);
        }

        return [
            'uploaded' => count($uploaded),
            'files'    => $uploaded,
            'errors'   => $errors,
        ];
    }

    /** Display private download links beneath one reply. */
    public static function render_reply_attachments(int $ticket_id, int $reply_id): void {
        $matched = array_filter(self::get_attachments($ticket_id), static function ($attachment) use ($reply_id) {
            return (int) ($attachment['reply_ref'] ?? 0) === $reply_id;
        });

        if (!$matched) {
            return;
        }

        echo '<div class="breezlab-reply-attachments"><strong>Attachments</strong><ul>';
        foreach ($matched as $attachment) {
            if (empty($attachment['id']) || empty($attachment['name'])) {
                continue;
            }
            $url = wp_nonce_url(
                admin_url('admin-post.php?action=breezlab_download_attachment&ticket_id=' . $ticket_id . '&attachment_id=' . rawurlencode($attachment['id'])),
                'breezlab_download_attachment_' . $ticket_id . '_' . $attachment['id']
            );
            echo '<li><a href="' . esc_url($url) . '">' . esc_html($attachment['name']) . '</a> <small>(' . esc_html(size_format((int) ($attachment['size'] ?? 0))) . ')</small></li>';
        }
        echo '</ul></div>';
    }

    public static function download(): void {
        $ticket_id = isset($_GET['ticket_id']) ? absint($_GET['ticket_id']) : 0;
        $attachment_id = isset($_GET['attachment_id']) ? sanitize_text_field(wp_unslash($_GET['attachment_id'])) : '';
        self::authorize($ticket_id, 'breezlab_download_attachment_' . $ticket_id . '_' . $attachment_id);

        $attachment = self::find_attachment($ticket_id, $attachment_id);
        if (!$attachment) {
            wp_die('Attachment not found.', 'Not found', ['response' => 404]);
        }

        $result = (new Breezlab_Helpdesk_S3())->get($attachment['key']);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), 'Download failed', ['response' => 502]);
        }

        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . ($attachment['type'] ?: 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $attachment['name']) . '"');
        header('Content-Length: ' . strlen($result['body']));
        echo $result['body'];
        exit;
    }

    public static function delete(): void {
        $ticket_id = isset($_GET['ticket_id']) ? absint($_GET['ticket_id']) : 0;
        $attachment_id = isset($_GET['attachment_id']) ? sanitize_text_field(wp_unslash($_GET['attachment_id'])) : '';
        self::authorize($ticket_id, 'breezlab_delete_attachment_' . $ticket_id . '_' . $attachment_id);

        $attachments = self::get_attachments($ticket_id);
        foreach ($attachments as $index => $attachment) {
            if (($attachment['id'] ?? '') !== $attachment_id) {
                continue;
            }
            $result = (new Breezlab_Helpdesk_S3())->delete($attachment['key']);
            if (is_wp_error($result)) {
                self::redirect($ticket_id, $result->get_error_message(), 'error');
            }
            unset($attachments[$index]);
            update_post_meta($ticket_id, self::META_KEY, array_values($attachments));
            self::redirect($ticket_id, 'Private attachment deleted.', 'success');
        }
        self::redirect($ticket_id, 'Attachment not found.', 'error');
    }

    private static function authorize(int $ticket_id, string $nonce_action): void {
        if (!$ticket_id || get_post_type($ticket_id) !== 'support_ticket') {
            wp_die('Invalid support ticket.', 'Invalid request', ['response' => 400]);
        }
        if (!is_user_logged_in() || !current_user_can('edit_post', $ticket_id)) {
            wp_die('You do not have permission to access this ticket.', 'Forbidden', ['response' => 403]);
        }
        check_admin_referer($nonce_action);
    }

    /** Accept either files[] or a single multipart files field. */
    private static function normalize_files(array $files): array {
        if (is_array($files['name'] ?? null)) {
            return $files;
        }

        return [
            'name'     => [$files['name'] ?? ''],
            'type'     => [$files['type'] ?? ''],
            'tmp_name' => [$files['tmp_name'] ?? ''],
            'error'    => [$files['error'] ?? UPLOAD_ERR_NO_FILE],
            'size'     => [$files['size'] ?? 0],
        ];
    }

    /** Resolve a WordPress post ID or an HD-YYYY-##### ticket number. */
    private static function resolve_ticket_id(string $reference): int {
        $reference = trim($reference);

        if ($reference === '') {
            return 0;
        }

        if (function_exists('breezlab_ticket_api_resolve_id')) {
            return (int) breezlab_ticket_api_resolve_id($reference);
        }

        if (ctype_digit($reference)) {
            $ticket_id = absint($reference);
            return get_post_type($ticket_id) === 'support_ticket' ? $ticket_id : 0;
        }

        $tickets = get_posts([
            'post_type'      => 'support_ticket',
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => 'ticket_number',
            'meta_value'     => strtoupper($reference),
        ]);

        return $tickets ? (int) $tickets[0] : 0;
    }

    private static function get_attachments(int $ticket_id): array {
        $attachments = get_post_meta($ticket_id, self::META_KEY, true);
        return is_array($attachments) ? $attachments : [];
    }

    private static function find_attachment(int $ticket_id, string $attachment_id): ?array {
        foreach (self::get_attachments($ticket_id) as $attachment) {
            if (($attachment['id'] ?? '') === $attachment_id) {
                return $attachment;
            }
        }
        return null;
    }

    private static function allowed_mimes(): array {
        return [
            'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
            'pdf' => 'application/pdf', 'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'txt' => 'text/plain', 'csv' => 'text/csv', 'zip' => 'application/zip',
            'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg',
            'mp4' => 'video/mp4', 'mov' => 'video/quicktime',
        ];
    }

    private static function redirect(int $ticket_id, string $message, string $type): void {
        $url = add_query_arg([
            'post'              => $ticket_id,
            'action'            => 'edit',
            'breezlab_s3_notice'=> $message,
            'breezlab_s3_type'  => $type,
        ], admin_url('post.php'));
        wp_safe_redirect($url);
        exit;
    }
}

Breezlab_Helpdesk_Attachments::boot();

add_action('admin_notices', function (): void {
    $notice = get_transient('breezlab_s3_notice_' . get_current_user_id());
    if (is_array($notice) && isset($notice['message'], $notice['type'])) {
        delete_transient('breezlab_s3_notice_' . get_current_user_id());
        $type = $notice['type'] === 'success' ? 'success' : 'error';
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
        return;
    }

    if (empty($_GET['breezlab_s3_notice'])) {
        return;
    }
    $type = isset($_GET['breezlab_s3_type']) && $_GET['breezlab_s3_type'] === 'success' ? 'success' : 'error';
    $message = sanitize_text_field(wp_unslash($_GET['breezlab_s3_notice']));
    echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
});

final class Breezlab_Helpdesk_S3 {
    private string $bucket;
    private string $region;
    private string $access_key;
    private string $secret_key;

    public function __construct() {
        $this->bucket     = defined('BREEZLAB_HELPDESK_S3_BUCKET') ? BREEZLAB_HELPDESK_S3_BUCKET : '';
        $this->region     = defined('BREEZLAB_HELPDESK_S3_REGION') ? BREEZLAB_HELPDESK_S3_REGION : '';
        $this->access_key = defined('BREEZLAB_HELPDESK_S3_ACCESS_KEY') ? BREEZLAB_HELPDESK_S3_ACCESS_KEY : '';
        $this->secret_key = defined('BREEZLAB_HELPDESK_S3_SECRET_KEY') ? BREEZLAB_HELPDESK_S3_SECRET_KEY : '';
    }

    public function is_configured(): bool {
        return $this->bucket !== '' && $this->region !== '' && $this->access_key !== '' && $this->secret_key !== '';
    }

    public function put(string $key, string $contents, string $content_type = 'application/octet-stream') {
        return $this->request('PUT', $key, $contents, $content_type);
    }

    public function get(string $key) {
        return $this->request('GET', $key);
    }

    public function delete(string $key) {
        return $this->request('DELETE', $key);
    }

    private function request(string $method, string $key, string $body = '', string $content_type = '') {
        if (!$this->is_configured()) {
            return new WP_Error('breezlab_s3_not_configured', 'The Breezlab S3 constants are missing from wp-config.php.');
        }

        $key = ltrim($key, '/');
        if ($key === '' || !str_starts_with($key, 'tickets/')) {
            return new WP_Error('breezlab_s3_invalid_key', 'S3 object keys must begin with tickets/.');
        }

        $host = sprintf('%s.s3.%s.amazonaws.com', $this->bucket, $this->region);
        $uri  = '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $url  = 'https://' . $host . $uri;

        $timestamp    = gmdate('Ymd\THis\Z');
        $date          = gmdate('Ymd');
        $payload_hash  = hash('sha256', $body);
        $signed_headers = 'host;x-amz-content-sha256;x-amz-date';

        $canonical_headers =
            'host:' . $host . "\n" .
            'x-amz-content-sha256:' . $payload_hash . "\n" .
            'x-amz-date:' . $timestamp . "\n";

        $canonical_request =
            $method . "\n" .
            $uri . "\n" .
            "\n" .
            $canonical_headers . "\n" .
            $signed_headers . "\n" .
            $payload_hash;

        $scope = $date . '/' . $this->region . '/s3/aws4_request';
        $string_to_sign =
            "AWS4-HMAC-SHA256\n" .
            $timestamp . "\n" .
            $scope . "\n" .
            hash('sha256', $canonical_request);

        $date_key    = hash_hmac('sha256', $date, 'AWS4' . $this->secret_key, true);
        $region_key  = hash_hmac('sha256', $this->region, $date_key, true);
        $service_key = hash_hmac('sha256', 's3', $region_key, true);
        $signing_key = hash_hmac('sha256', 'aws4_request', $service_key, true);
        $signature   = hash_hmac('sha256', $string_to_sign, $signing_key);

        $authorization =
            'AWS4-HMAC-SHA256 ' .
            'Credential=' . $this->access_key . '/' . $scope . ', ' .
            'SignedHeaders=' . $signed_headers . ', ' .
            'Signature=' . $signature;

        $headers = [
            'Authorization'         => $authorization,
            'Host'                  => $host,
            'x-amz-content-sha256'  => $payload_hash,
            'x-amz-date'            => $timestamp,
        ];

        if ($content_type !== '') {
            $headers['Content-Type'] = $content_type;
        }

        $response = wp_remote_request($url, [
            'method'      => $method,
            'headers'     => $headers,
            'body'        => $body,
            'timeout'     => 30,
            'redirection' => 0,
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $status = wp_remote_retrieve_response_code($response);
        $expected = [
            'PUT'    => [200],
            'GET'    => [200],
            'DELETE' => [204],
        ];

        if (!in_array($status, $expected[$method] ?? [200], true)) {
            $message = trim(wp_strip_all_tags(wp_remote_retrieve_body($response)));
            if ($message === '') {
                $message = 'Amazon S3 returned HTTP ' . $status . '.';
            }

            return new WP_Error('breezlab_s3_request_failed', $message, ['status' => $status]);
        }

        return [
            'status'  => $status,
            'body'    => wp_remote_retrieve_body($response),
            'headers' => wp_remote_retrieve_headers($response),
        ];
    }
}

add_action('admin_menu', function () {
    add_submenu_page(
        'edit.php?post_type=support_ticket',
        'Helpdesk S3 Test',
        'S3 Connection Test',
        'manage_options',
        'breezlab-helpdesk-s3-test',
        'breezlab_render_s3_test_page'
    );
});

function breezlab_render_s3_test_page(): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to access this page.', 'breezlab-helpdesk'));
    }

    $result = null;

    if (isset($_POST['breezlab_run_s3_test'])) {
        check_admin_referer('breezlab_run_s3_test');

        $s3      = new Breezlab_Helpdesk_S3();
        $test_id = wp_generate_uuid4();
        $key     = 'tickets/system-tests/' . $test_id . '.txt';
        $content = 'Breezlab Helpdesk S3 test ' . $test_id;

        $upload = $s3->put($key, $content, 'text/plain; charset=utf-8');

        if (is_wp_error($upload)) {
            $result = $upload;
        } else {
            $download = $s3->get($key);

            if (is_wp_error($download)) {
                $result = $download;
            } elseif (!hash_equals($content, $download['body'])) {
                $result = new WP_Error('breezlab_s3_content_mismatch', 'The test object was downloaded, but its contents did not match.');
            } else {
                $delete = $s3->delete($key);
                $result = is_wp_error($delete) ? $delete : true;
            }
        }
    }
    ?>
    <div class="wrap">
        <h1>Breezlab Helpdesk S3 Connection Test</h1>
        <p>This test uploads a small private text object, reads it back, verifies it, and deletes it.</p>

        <?php if ($result === true) : ?>
            <div class="notice notice-success inline"><p><strong>S3 connection successful.</strong> Upload, private retrieval, and deletion all worked.</p></div>
        <?php elseif (is_wp_error($result)) : ?>
            <div class="notice notice-error inline"><p><strong>S3 test failed:</strong> <?php echo esc_html($result->get_error_message()); ?></p></div>
        <?php endif; ?>

        <table class="widefat striped" style="max-width:760px;margin:20px 0;">
            <tbody>
                <tr><th style="width:220px;">Bucket</th><td><?php echo esc_html(defined('BREEZLAB_HELPDESK_S3_BUCKET') ? BREEZLAB_HELPDESK_S3_BUCKET : 'Not configured'); ?></td></tr>
                <tr><th>Region</th><td><?php echo esc_html(defined('BREEZLAB_HELPDESK_S3_REGION') ? BREEZLAB_HELPDESK_S3_REGION : 'Not configured'); ?></td></tr>
                <tr><th>Access key</th><td><?php echo defined('BREEZLAB_HELPDESK_S3_ACCESS_KEY') ? 'Configured (hidden)' : 'Not configured'; ?></td></tr>
                <tr><th>Secret key</th><td><?php echo defined('BREEZLAB_HELPDESK_S3_SECRET_KEY') ? 'Configured (hidden)' : 'Not configured'; ?></td></tr>
            </tbody>
        </table>

        <form method="post">
            <?php wp_nonce_field('breezlab_run_s3_test'); ?>
            <p><button type="submit" name="breezlab_run_s3_test" class="button button-primary">Run Private S3 Test</button></p>
        </form>
    </div>
    <?php
}
