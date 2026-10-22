<?php
/**
 * Plugin Name: Semplice Bridge
 * Description: Token-authenticated REST API to probe, read, and write Semplice page-builder content directly — no editor needed.
 * Version: 1.1.0
 * Author: Amaze Interactive
 */

if (!defined('ABSPATH')) exit;

define('SEMP_BRIDGE_OPT', 'semplice_bridge_token');
define('SEMP_BRIDGE_NS', 'semplice-bridge/v1');

/* ---------- token ---------- */

function semp_bridge_token($regenerate = false) {
    $t = get_option(SEMP_BRIDGE_OPT);
    if (!$t || $regenerate) {
        $t = bin2hex(random_bytes(32));
        update_option(SEMP_BRIDGE_OPT, $t, false);
    }
    return $t;
}

function semp_bridge_activate() {
    semp_bridge_token();
}
register_activation_hook(__FILE__, 'semp_bridge_activate');

function semp_bridge_check_token(WP_REST_Request $req) {
    $given = $req->get_header('X-Bridge-Token');
    if (!$given) {
        $given = $req->get_param('token');
    }
    $expect = get_option(SEMP_BRIDGE_OPT, '');
    return is_string($given) && $expect !== '' && hash_equals($expect, $given);
}

/* ---------- admin settings page ---------- */

add_action('admin_menu', function () {
    add_options_page(
        'Semplice Bridge',
        'Semplice Bridge',
        'manage_options',
        'semplice-bridge',
        'semp_bridge_settings_page'
    );
});

function semp_bridge_settings_page() {
    if (!current_user_can('manage_options')) return;
    if (isset($_POST['semp_bridge_regen']) && check_admin_referer('semp_bridge_regen')) {
        semp_bridge_token(true);
        echo '<div class="notice notice-success"><p>Token regenerated.</p></div>';
    }
    $token = semp_bridge_token();
    $base = esc_url(rest_url(SEMP_BRIDGE_NS));
    ?>
    <div class="wrap">
        <h1>Semplice Bridge</h1>
        <p>Token-authenticated REST API for reading/writing Semplice content directly. Keep the token secret.</p>
        <table class="form-table">
            <tr>
                <th scope="row">Bridge token</th>
                <td><input type="text" readonly value="<?php echo esc_attr($token); ?>" size="70" onclick="this.select()" /></td>
            </tr>
        </table>
        <form method="post">
            <?php wp_nonce_field('semp_bridge_regen'); ?>
            <input type="submit" name="semp_bridge_regen" class="button button-secondary" value="Regenerate token" />
        </form>
        <h2>Endpoints</h2>
        <p>Authenticate with header <code>X-Bridge-Token</code> or query param <code>?token=</code>.</p>
        <ul>
            <li><code>GET <?php echo $base; ?>/probe/&lt;post_id&gt;</code> — list post meta keys with sizes</li>
            <li><code>GET <?php echo $base; ?>/content/&lt;post_id&gt;?key=&lt;meta_key&gt;</code> — read raw Semplice content (auto-detects key if omitted)</li>
            <li><code>POST <?php echo $base; ?>/content/&lt;post_id&gt;</code> — body <code>{key, raw_b64}</code> (base64 preferred; <code>raw</code> also accepted); backs up previous value first, byte-verifies the write</li>
            <li><code>POST <?php echo $base; ?>/restore/&lt;post_id&gt;</code> — body <code>{key, backup}</code>; restores a backup server-side</li>
            <li><code>GET <?php echo $base; ?>/diagnose/&lt;post_id&gt;</code> — what the frontend sees: post_content snapshot, Semplice options/transients</li>
            <li><code>GET <?php echo $base; ?>/backups/&lt;post_id&gt;</code> — list backups for a post</li>
        </ul>
    </div>
    <?php
}

/* ---------- helpers ---------- */

function semp_bridge_raw_meta($post_id, $meta_key) {
    global $wpdb;
    return $wpdb->get_var($wpdb->prepare(
        "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
        $post_id, $meta_key
    ));
}

function semp_bridge_detect_key($post_id) {
    global $wpdb;
    $keys = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d",
        $post_id
    ));
    // Prefer keys that look like Semplice content storage.
    foreach ($keys as $k) {
        if (stripos($k, 'semplice') !== false && stripos($k, 'content') !== false) return $k;
    }
    foreach ($keys as $k) {
        if (stripos($k, 'semplice') !== false) return $k;
    }
    return null;
}

/* ---------- REST routes ---------- */

add_action('rest_api_init', function () {
    $ns = SEMP_BRIDGE_NS;

    register_rest_route($ns, '/probe/(?P<id>\d+)', [
        'methods' => 'GET',
        'callback' => function (WP_REST_Request $req) {
            global $wpdb;
            $id = (int) $req['id'];
            $post = get_post($id);
            if (!$post) return new WP_Error('no_post', 'Post not found', ['status' => 404]);
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT meta_key, LENGTH(meta_value) AS bytes FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_key",
                $id
            ), ARRAY_A);
            $out = [];
            foreach ($rows as $r) {
                $k = $r['meta_key'];
                if (!isset($out[$k])) {
                    $raw = semp_bridge_raw_meta($id, $k);
                    $out[$k] = [
                        'rows' => 0,
                        'bytes' => 0,
                        'preview' => $raw === null ? null : mb_substr((string) $raw, 0, 200),
                    ];
                }
                $out[$k]['rows']++;
                $out[$k]['bytes'] += (int) $r['bytes'];
            }
            return [
                'post_id' => $id,
                'post_type' => $post->post_type,
                'post_title' => $post->post_title,
                'post_status' => $post->post_status,
                'detected_content_key' => semp_bridge_detect_key($id),
                'meta' => $out,
            ];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    register_rest_route($ns, '/content/(?P<id>\d+)', [
        'methods' => 'GET',
        'callback' => function (WP_REST_Request $req) {
            $id = (int) $req['id'];
            if (!get_post($id)) return new WP_Error('no_post', 'Post not found', ['status' => 404]);
            $key = $req->get_param('key') ?: semp_bridge_detect_key($id);
            if (!$key) return new WP_Error('no_key', 'No Semplice content key detected; pass ?key=', ['status' => 404]);
            $raw = semp_bridge_raw_meta($id, $key);
            if ($raw === null) return new WP_Error('no_value', 'Meta key has no value', ['status' => 404]);
            $decoded = json_decode($raw, true);
            $resp = [
                'post_id' => $id,
                'key' => $key,
                'bytes' => strlen($raw),
                'is_json' => $decoded !== null,
                'raw' => $raw,
            ];
            if (is_array($decoded)) {
                $resp['top_level_keys'] = array_keys($decoded);
            }
            return $resp;
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    register_rest_route($ns, '/content/(?P<id>\d+)', [
        'methods' => 'POST',
        'callback' => function (WP_REST_Request $req) {
            $id = (int) $req['id'];
            if (!get_post($id)) return new WP_Error('no_post', 'Post not found', ['status' => 404]);
            // Parse the raw body ourselves: WP's param helpers run wp_unslash(),
            // which strips backslashes and corrupts JSON payloads. Base64 is immune.
            $params = json_decode($req->get_body(), true);
            if (!is_array($params)) $params = [];
            $key = isset($params['key']) ? (string) $params['key'] : semp_bridge_detect_key($id);
            if (!$key) return new WP_Error('no_key', 'No content key given or detected', ['status' => 400]);
            if (isset($params['raw_b64']) && is_string($params['raw_b64'])) {
                $raw = base64_decode($params['raw_b64'], true);
                if ($raw === false) return new WP_Error('bad_b64', 'raw_b64 is not valid base64', ['status' => 400]);
            } elseif (isset($params['raw']) && is_string($params['raw'])) {
                $raw = $params['raw'];
            } else {
                return new WP_Error('no_raw', 'Body must include {key, raw_b64} (preferred) or {key, raw}', ['status' => 400]);
            }
            // Backup previous value before overwriting.
            $prev = semp_bridge_raw_meta($id, $key);
            if ($prev !== null) {
                update_option('semplice_bridge_backup_' . $id . '_' . time(), $prev, false);
            }
            update_post_meta($id, $key, wp_slash($raw)); // meta API unslashes; pre-slash to keep backslashes intact
            // Verify.
            $after = semp_bridge_raw_meta($id, $key);
            return [
                'post_id' => $id,
                'key' => $key,
                'bytes_written' => strlen($raw),
                'verified' => ($after === $raw),
                'had_backup' => ($prev !== null),
            ];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    // Restore a backup directly on the server (no transport, no slash risk).
    register_rest_route($ns, '/restore/(?P<id>\d+)', [
        'methods' => 'POST',
        'callback' => function (WP_REST_Request $req) {
            $id = (int) $req['id'];
            if (!get_post($id)) return new WP_Error('no_post', 'Post not found', ['status' => 404]);
            $params = json_decode($req->get_body(), true);
            if (!is_array($params)) $params = [];
            $backup = isset($params['backup']) ? (string) $params['backup'] : '';
            $key = isset($params['key']) ? (string) $params['key'] : semp_bridge_detect_key($id);
            if (!preg_match('/^semplice_bridge_backup_' . $id . '_\d+$/', $backup)) {
                return new WP_Error('bad_backup', 'Invalid backup name', ['status' => 400]);
            }
            $val = get_option($backup, null);
            if (!is_string($val)) return new WP_Error('no_backup', 'Backup not found', ['status' => 404]);
            update_post_meta($id, $key, wp_slash($val)); // meta API unslashes; pre-slash to keep backslashes intact
            $after = semp_bridge_raw_meta($id, $key);
            return [
                'post_id' => $id,
                'key' => $key,
                'backup' => $backup,
                'restored' => ($after === $val),
                'bytes' => strlen($val),
            ];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    register_rest_route($ns, '/backups/(?P<id>\d+)', [
        'methods' => 'GET',
        'callback' => function (WP_REST_Request $req) {
            global $wpdb;
            $id = (int) $req['id'];
            $names = $wpdb->get_col($wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name DESC",
                $wpdb->esc_like('semplice_bridge_backup_' . $id . '_') . '%'
            ));
            return ['post_id' => $id, 'backups' => array_values($names)];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    // Diagnose what the frontend actually renders for a post.
    register_rest_route($ns, '/diagnose/(?P<id>\d+)', [
        'methods' => 'GET',
        'callback' => function (WP_REST_Request $req) {
            global $wpdb;
            $id = (int) $req['id'];
            $post = get_post($id);
            if (!$post) return new WP_Error('no_post', 'Post not found', ['status' => 404]);
            $key = semp_bridge_detect_key($id);
            $raw = $key ? semp_bridge_raw_meta($id, $key) : null;
            // Options that might hold versioned/cached Semplice content.
            $opts = $wpdb->get_results(
                "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name LIKE '%semplice%' ORDER BY option_name",
                ARRAY_A
            );
            // Transients possibly caching rendered output for this post.
            $trans = $wpdb->get_results($wpdb->prepare(
                "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                $wpdb->esc_like('_transient_semplice_' . $id) . '%',
                $wpdb->esc_like('_transient_timeout_semplice_' . $id) . '%'
            ), ARRAY_A);
            return [
                'post_id' => $id,
                'post_name' => $post->post_name,
                'guid' => $post->guid,
                'post_modified' => $post->post_modified,
                'ext_object_cache' => wp_using_ext_object_cache(),
                'active_plugins' => get_option('active_plugins', []),
                'post_content_bytes' => strlen($post->post_content),
                'post_content_md5' => md5($post->post_content),
                'post_content_preview' => mb_substr($post->post_content, 0, 300),
                'content_key' => $key,
                'meta_bytes' => $raw === null ? null : strlen($raw),
                'meta_is_json' => $raw === null ? null : (json_decode($raw, true) !== null),
                'meta_has_visualized' => $raw === null ? null : (strpos($raw, 'VISUALIZED') !== false),
                'meta_has_new_subject' => $raw === null ? null : (strpos($raw, 'local-service lead generation') !== false),
                'api_meta' => (function () use ($id, $key) {
                    if (!$key) return null;
                    $v = get_post_meta($id, $key, true);
                    if (!is_string($v)) return ['type' => gettype($v)];
                    return [
                        'bytes' => strlen($v),
                        'md5' => md5($v),
                        'has_visualized' => strpos($v, 'VISUALIZED') !== false,
                        'has_new_subject' => strpos($v, 'local-service lead generation') !== false,
                    ];
                })(),
                'semplice_options' => $opts,
                'semplice_transients' => $trans,
                'semplice_tables' => $wpdb->get_col("SHOW TABLES LIKE '%semplice%'"),
                'all_postmeta_keys' => $wpdb->get_col($wpdb->prepare(
                    "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d", $id
                )),
            ];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    // List Semplice revisions for a post.
    register_rest_route($ns, '/revisions/(?P<id>\d+)', [
        'methods' => 'GET',
        'callback' => function (WP_REST_Request $req) {
            global $wpdb;
            $id = (int) $req['id'];
            $table = $wpdb->prefix . 'semplice_revisions';
            $cols = $wpdb->get_results("DESCRIBE {$table}", ARRAY_A);
            $colnames = array_column($cols, 'Field');
            // Find likely column names.
            $postcol = null; $contentcol = null; $namecol = null;
            foreach ($colnames as $cn) {
                $l = strtolower($cn);
                if (!$postcol && (strpos($l, 'post') !== false || $l === 'post_id' || $l === 'pid')) $postcol = $cn;
                if (!$contentcol && (strpos($l, 'content') !== false || strpos($l, 'data') !== false)) $contentcol = $cn;
                if (!$namecol && (strpos($l, 'name') !== false || strpos($l, 'version') !== false || strpos($l, 'title') !== false)) $namecol = $cn;
            }
            $rows = [];
            if ($postcol) {
                $select = $postcol;
                if ($namecol) $select .= ", {$namecol}";
                $select .= ", LENGTH({$contentcol}) AS bytes";
                // find a created/date column for ordering
                $datecol = null;
                foreach ($colnames as $cn) {
                    if (stripos($cn, 'date') !== false || stripos($cn, 'created') !== false || stripos($cn, 'time') !== false) { $datecol = $cn; break; }
                }
                if ($datecol) $select .= ", {$datecol} AS created";
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT {$select} FROM {$table} WHERE {$postcol} = %d ORDER BY {$postcol} DESC LIMIT 50",
                    $id
                ), ARRAY_A);
            }
            return [
                'table' => $table,
                'columns' => $colnames,
                'detected' => ['post' => $postcol, 'content' => $contentcol, 'name' => $namecol],
                'revisions' => $rows,
            ];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    // Update a post's revision content (keeps frontend in sync with _semplice_content).
    register_rest_route($ns, '/revisions/(?P<id>\d+)', [
        'methods' => 'POST',
        'callback' => function (WP_REST_Request $req) {
            global $wpdb;
            $id = (int) $req['id'];
            $table = $wpdb->prefix . 'semplice_revisions';
            $raw = $req->get_param('raw_b64');
            if (!$raw) return ['ok' => false, 'error' => 'missing raw_b64'];
            $new = base64_decode($raw, true);
            if ($new === false) return ['ok' => false, 'error' => 'bad base64'];
            // Backup current revision content.
            $cur = $wpdb->get_var($wpdb->prepare(
                "SELECT content FROM {$table} WHERE post_id = %d LIMIT 1", $id
            ));
            if ($cur !== null) {
                update_option('semplice_bridge_revbackup_' . $id . '_' . time(), $cur, false);
            }
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET content = %s WHERE post_id = %d",
                $new, $id
            ));
            $stored = $wpdb->get_var($wpdb->prepare(
                "SELECT content FROM {$table} WHERE post_id = %d LIMIT 1", $id
            ));
            return [
                'ok' => ($stored === $new),
                'intended_bytes' => strlen($new),
                'stored_bytes' => strlen((string) $stored),
                'md5' => md5((string) $stored),
            ];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    // Upload an image to the media library. POST {filename, data_b64}.
    register_rest_route($ns, '/media', [
        'methods' => 'POST',
        'callback' => function (WP_REST_Request $req) {
            $filename = sanitize_file_name($req->get_param('filename'));
            $data = base64_decode($req->get_param('data_b64'), true);
            if (!$filename || $data === false) {
                return ['ok' => false, 'error' => 'missing filename or bad base64'];
            }
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $upload = wp_upload_bits($filename, null, $data);
            if (!empty($upload['error'])) {
                return ['ok' => false, 'error' => $upload['error']];
            }
            $filetype = wp_check_filetype($filename, null);
            $attachment = [
                'post_mime_type' => $filetype['type'],
                'post_title' => preg_replace('/\.[^.]+$/', '', $filename),
                'post_content' => '',
                'post_status' => 'inherit',
            ];
            $attach_id = wp_insert_attachment($attachment, $upload['file']);
            if (is_wp_error($attach_id)) {
                return ['ok' => false, 'error' => $attach_id->get_error_message()];
            }
            $metadata = wp_generate_attachment_metadata($attach_id, $upload['file']);
            wp_update_attachment_metadata($attach_id, $metadata);
            return [
                'ok' => true,
                'attachment_id' => $attach_id,
                'url' => wp_get_attachment_url($attach_id),
            ];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    // Read any wp option. GET /option/<name>
    register_rest_route($ns, '/option/(?P<name>[a-zA-Z0-9_\-]+)', [
        'methods' => 'GET',
        'callback' => function (WP_REST_Request $req) {
            $name = $req['name'];
            $val = get_option($name, null);
            if ($val === null) return ['found' => false, 'name' => $name];
            return ['found' => true, 'name' => $name, 'value' => $val];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    // Update any wp option. POST /option/<name> {value_b64} (base64 of serialized or raw string)
    register_rest_route($ns, '/option/(?P<name>[a-zA-Z0-9_\-]+)', [
        'methods' => 'POST',
        'callback' => function (WP_REST_Request $req) {
            $name = $req['name'];
            $raw = $req->get_param('value_b64');
            if (!$raw) return ['ok' => false, 'error' => 'missing value_b64'];
            $decoded = base64_decode($raw, true);
            if ($decoded === false) return ['ok' => false, 'error' => 'bad base64'];
            // Try to unserialize; if it fails, store as plain string.
            $maybe = @unserialize($decoded);
            $value = ($maybe !== false || $decoded === 'b:0;') ? $maybe : $decoded;
            $old = get_option($name, null);
            if ($old !== null) {
                update_option('semplice_bridge_optbackup_' . $name . '_' . time(), $old, false);
            }
            $ok = update_option($name, $value);
            return ['ok' => (bool) $ok, 'name' => $name];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    // Search media library. GET /media-search?s=logo
    register_rest_route($ns, '/media-search', [
        'methods' => 'GET',
        'callback' => function (WP_REST_Request $req) {
            global $wpdb;
            $s = '%' . $wpdb->esc_like($req->get_param('s')) . '%';
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_title, guid FROM {$wpdb->posts}
                 WHERE post_type = 'attachment' AND post_status = 'inherit'
                 AND (post_title LIKE %s OR guid LIKE %s)
                 ORDER BY ID DESC LIMIT 40",
                $s, $s
            ), ARRAY_A);
            foreach ($rows as &$r) {
                $r['url'] = wp_get_attachment_url((int) $r['ID']);
            }
            return ['results' => $rows];
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);

    // Raw DB check: get option value directly via SQL (bypasses get_option filters/cache).
    register_rest_route($ns, '/raw-option/(?P<name>[a-zA-Z0-9_\-]+)', [
        'methods' => 'GET',
        'callback' => function (WP_REST_Request $req) {
            global $wpdb;
            $name = $req['name'];
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                $name
            ), ARRAY_A);
            if (!$row) return ['found' => false];
            $val = $row['option_value'];
            // Try JSON decode to extract logo_type
            $j = json_decode($val, true);
            $info = ['found' => true, 'autoload' => $row['autoload'], 'bytes' => strlen($val)];
            if (is_array($j)) {
                foreach ($j as $nid => $nav) {
                    if (is_array($nav) && isset($nav['logo_type'])) {
                        $info['navs'][$nid] = [
                            'logo_type' => $nav['logo_type'],
                            'logo_img' => $nav['logo_img'] ?? null,
                        ];
                    }
                }
            }
            return $info;
        },
        'permission_callback' => 'semp_bridge_check_token',
    ]);
});
