<?php
/**
 * Plugin Name: AcyMailing E-Mail-Check
 * Description: Rates AcyMailing subscribers for suspicious e-mail addresses. Delete, deactivate or mark them as safe.
 * Text Domain: acym-email-check
 * Domain Path: /languages
 * Version: 1.3.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Acym_Email_Check
{
    const SLUG = 'acym-email-check';
    const PER_PAGE = 100;
    const VERSION = '1.3.0';
    const BATCH = 100;
    const DISPOSABLE = 'mailinator.com guerrillamail.com 10minutemail.com tempmail.com temp-mail.org yopmail.com trashmail.com trashmail.de wegwerfmail.de sharklasers.com getnada.com dispostable.com maildrop.cc throwawaymail.com fakeinbox.com mailnesia.com mintemail.com emailondeck.com mohmal.com spam4.me';
    const TYPOS = [
        'gmial.com' => 'gmail.com', 'gmai.com' => 'gmail.com', 'gamil.com' => 'gmail.com', 'gnail.com' => 'gmail.com',
        'gmail.con' => 'gmail.com', 'gmail.co' => 'gmail.com', 'hotmial.com' => 'hotmail.com', 'hotmai.com' => 'hotmail.com',
        'hotmail.con' => 'hotmail.com', 'outlok.com' => 'outlook.com', 'yaho.com' => 'yahoo.com', 'gmx.ed' => 'gmx.de',
        'gmx.d' => 'gmx.de', 'web.ed' => 'web.de', 'bluewin.c' => 'bluewin.ch', 't-onlin.de' => 't-online.de',
    ];
    private static function messages()
    {
        return [
            'none' => __('Nothing selected.', 'acym-email-check'),
            'unmarked' => __('Mark removed from %d entries.', 'acym-email-check'),
            'safe' => __('%d entries marked as safe.', 'acym-email-check'),
            'deactivated' => __('%d subscribers deactivated.', 'acym-email-check'),
            'deleted' => __('%d subscribers deleted.', 'acym-email-check'),
            'partial' => __('%d subscribers could not be deleted, the others were removed.', 'acym-email-check'),
            'changed' => __('%d entries have changed since the scan and were not processed. Please scan again.', 'acym-email-check'),
            'noacym' => __('AcyMailing could not be loaded, nothing was changed.', 'acym-email-check'),
            'skipped' => __('%d suspicious entries could not be saved and are missing from the list.', 'acym-email-check'),
            'saved' => __('Settings saved. Please scan again.', 'acym-email-check'),
        ];
    }

    private static function format_reasons($stored)
    {
        $list = json_decode($stored, true);
        if (!is_array($list)) {
            return $stored;
        }
        $labels = [
            'syntax' => __('Invalid syntax', 'acym-email-check'),
            'nomail' => __('Domain does not accept e-mail', 'acym-email-check'),
            'link' => __('Link in name', 'acym-email-check'),
            'disposable' => __('Disposable domain', 'acym-email-check'),
            'typo' => __('Typo? Meant %s', 'acym-email-check'),
            'bounce' => __('Bounce recorded', 'acym-email-check'),
            'dots' => __('Unusually many dots', 'acym-email-check'),
            'consonants' => __('Long consonant sequence', 'acym-email-check'),
            'vowels' => __('Hardly any vowels', 'acym-email-check'),
            'digits' => __('Many digits', 'acym-email-check'),
            'role' => __('Role address', 'acym-email-check'),
            'random' => __('Name looks random', 'acym-email-check'),
            'unconfirmed' => __('Not confirmed', 'acym-email-check'),
        ];
        $out = [];
        foreach ($list as $r) {
            list($code, $points, $arg) = $r;
            $label = $labels[$code] ?? $code;
            $out[] = ($arg !== '' ? sprintf($label, $arg) : $label) . ($points ? ' (+' . $points . ')' : '');
        }
        return implode(', ', $out);
    }

    public static function load_language()
    {
        // Eine Datei für alle deutschen Varianten (de_DE, de_CH, de_AT, formal/informal).
        if (strpos(determine_locale(), 'de') === 0) {
            load_textdomain('acym-email-check', __DIR__ . '/languages/acym-email-check-de_DE.mo');
        }
    }

    public static function init()
    {
        register_activation_hook(__FILE__, [__CLASS__, 'install']);
        register_deactivation_hook(__FILE__, function () {
            wp_clear_scheduled_hook('aec_cleanup');
        });
        add_action('admin_init', function () {
            if (get_option('aec_version') !== self::VERSION) {
                self::install();
            }
        });
        add_action('aec_cleanup', [__CLASS__, 'cleanup']);
        add_action('init', [__CLASS__, 'load_language']);
        add_action('admin_menu', function () {
            add_management_page(__('E-mail check', 'acym-email-check'), __('AcyMailing E-mail Check', 'acym-email-check'), 'manage_options', self::SLUG, [__CLASS__, 'page']);
        });
        add_action('wp_ajax_aec_scan', [__CLASS__, 'ajax_scan']);
        add_action('admin_post_aec_action', [__CLASS__, 'handle_action']);
        add_action('admin_post_aec_settings', [__CLASS__, 'save_settings']);
    }

    private static function table($name)
    {
        global $wpdb;
        return $wpdb->prefix . $name;
    }

    public static function install()
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        dbDelta('CREATE TABLE ' . self::table('aec_results') . " (
            user_id bigint(20) unsigned NOT NULL,
            email varchar(255) NOT NULL,
            name varchar(255) NOT NULL DEFAULT '',
            score int NOT NULL,
            reasons text NOT NULL,
            PRIMARY KEY  (user_id)
        ) $charset;");
        dbDelta('CREATE TABLE ' . self::table('aec_whitelist') . " (
            user_id bigint(20) unsigned NOT NULL,
            email varchar(255) NOT NULL,
            marked_by bigint(20) unsigned NOT NULL,
            marked_at datetime NOT NULL,
            PRIMARY KEY  (user_id)
        ) $charset;");
        if (!wp_next_scheduled('aec_cleanup')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'aec_cleanup');
        }
        update_option('aec_version', self::VERSION, false);
    }

    /** Entfernt Einträge zu gelöschten oder geänderten Abonnenten. */
    public static function cleanup()
    {
        global $wpdb;
        $users = self::table('acym_user');
        if (!self::column_exists($users, 'email')) {
            return;
        }
        foreach (['aec_results', 'aec_whitelist'] as $name) {
            $t = self::table($name);
            $wpdb->query("DELETE t FROM $t t LEFT JOIN $users u ON u.id = t.user_id WHERE u.id IS NULL OR BINARY u.email <> BINARY t.email");
        }
    }

    private static function settings()
    {
        return wp_parse_args(get_option('aec_settings', []), ['threshold' => 40, 'disposable' => '', 'safe' => '']);
    }

    private static function words($text)
    {
        return array_filter(preg_split('/[\s,;]+/', strtolower($text)));
    }

    /* ---------- Prüfung ---------- */

    /** Punycode über intl oder die in WordPress enthaltene Requests-Bibliothek; null, wenn unmöglich. */
    private static function ascii_domain($domain)
    {
        $domain = strtolower(trim($domain, " \t."));
        if (!preg_match('/[^\x00-\x7F]/', $domain)) {
            return $domain;
        }
        if (function_exists('idn_to_ascii')) {
            return idn_to_ascii($domain) ?: $domain;
        }
        if (class_exists('WpOrg\Requests\IdnaEncoder')) {
            try {
                return \WpOrg\Requests\IdnaEncoder::encode($domain);
            } catch (\Exception $e) {
                return null;
            }
        }
        return null;
    }

    /** Vereinheitlicht Adressen, Domains und "@domain" für Vergleiche. */
    private static function canonical($entry)
    {
        $entry = trim($entry);
        $entry = function_exists('mb_strtolower') ? mb_strtolower($entry, 'UTF-8') : strtolower($entry);
        $at = strrpos($entry, '@');
        $local = $at === false ? '' : substr($entry, 0, $at);
        $domain = $at === false ? $entry : substr($entry, $at + 1);
        $ascii = self::ascii_domain($domain);
        $domain = $ascii === null ? $domain : $ascii;
        return $local === '' ? $domain : $local . '@' . $domain;
    }

    /** false = nimmt sicher keine Mail an; bei DNS-Fehlern true (keine Strafpunkte). */
    private static function accepts_mail($domain)
    {
        $key = 'aec_dns_' . md5($domain);
        $cached = get_transient($key);
        if ($cached !== false) {
            return $cached === 'yes';
        }
        $mx = @dns_get_record($domain . '.', DNS_MX);
        if ($mx === false) {
            return true;
        }
        if ($mx) {
            $ok = !(count($mx) === 1 && in_array($mx[0]['target'], ['', '.'], true));
        } else {
            $a = @dns_get_record($domain . '.', DNS_A);
            $aaaa = @dns_get_record($domain . '.', DNS_AAAA);
            if ($a === false || $aaaa === false) {
                return true;
            }
            $ok = $a || $aaaa;
        }
        set_transient($key, $ok ? 'yes' : 'no', DAY_IN_SECONDS);
        return $ok;
    }

    public static function evaluate($user, $clicked, $bounces)
    {
        $s = self::settings();
        $email = self::canonical($user->email);
        $at = strrpos($email, '@');
        $local = $at === false ? '' : substr($email, 0, $at);
        $domain = $at === false ? '' : substr($email, $at + 1);

        $safe = array_map([__CLASS__, 'canonical'], self::words($s['safe']));
        if (in_array($email, $safe, true) || in_array($domain, $safe, true)) {
            return [0, []];
        }
        // Lässt sich eine Umlaut-Domain nicht umwandeln, wird sie nicht bemängelt.
        $unconvertible = (bool) preg_match('/[^\x00-\x7F]/', $domain);
        $check = $unconvertible ? preg_replace('/[^\x00-\x7F]+/', 'x', $domain) : $domain;
        if (!filter_var($local . '@' . $check, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)) {
            return [100, [['syntax', 0, '']]];
        }
        if (!$unconvertible && !self::accepts_mail($domain)) {
            return [100, [['nomail', 0, '']]];
        }

        $score = 0;
        $reasons = [];
        $add = function ($points, $code, $arg = '') use (&$score, &$reasons) {
            $score += $points;
            $reasons[] = [$code, $points, $arg];
        };

        $disposable = array_map([__CLASS__, 'canonical'], array_merge(self::words(self::DISPOSABLE), self::words($s['disposable'])));
        foreach ($disposable as $d) {
            if ($domain === $d || substr($domain, -strlen($d) - 1) === '.' . $d) {
                $add(60, 'disposable');
                break;
            }
        }
        if (isset(self::TYPOS[$domain])) {
            $add(50, 'typo', self::TYPOS[$domain]);
        }
        if ($bounces > 0) {
            $add(min(60, 30 * $bounces), 'bounce');
        }
        $name = trim((string) $user->name);
        $link = (bool) preg_match('~https?://|www\.|\[url~i', $name);
        if ($link) {
            $add(60, 'link');
        }
        // Ein Klick entkräftet nur die Muster-Indizien, nicht Wegwerf-Domain oder Bounce.
        if ($clicked) {
            return [min(100, $score), $reasons];
        }
        $base = explode('+', $local)[0];
        $dots = substr_count($base, '.');
        $gmail = $domain === 'gmail.com' || $domain === 'googlemail.com';
        if ($dots >= 4 || ($gmail && $dots >= 3)) {
            $add(40, 'dots');
        }
        $letters = preg_replace('/[^a-z]/', '', $base);
        $sounds = str_replace(['tsch', 'sch', 'ch', 'ck', 'ph', 'th'], 'X', $base);
        if (preg_match('/[bcdfghjklmnpqrstvwxzX]{6,}/', $sounds)) {
            $add(25, 'consonants');
        }
        if (strlen($letters) >= 8 && preg_match_all('/[aeiouy]/', $letters) / strlen($letters) < 0.15) {
            $add(20, 'vowels');
        }
        if (preg_match_all('/\d/', $base) >= 6) {
            $add(15, 'digits');
        }
        if (in_array($base, ['info', 'admin', 'office', 'kontakt', 'contact', 'sales', 'webmaster', 'noreply', 'no-reply'], true)) {
            $add(10, 'role');
        }

        if (!$link && preg_match_all('/[a-z][A-Z]/', $name) >= 3) {
            $add(30, 'random');
        }
        if (!(int) $user->confirmed) {
            $add(15, 'unconfirmed');
        }

        return [min(100, $score), $reasons];
    }

    private static function column_exists($table, $column)
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table
            && $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `$table` LIKE %s", $column)) !== null;
    }

    private static function db_check()
    {
        global $wpdb;
        if ($wpdb->last_error !== '') {
            wp_send_json_error(__('Database error:', 'acym-email-check') . ' ' . $wpdb->last_error);
        }
    }

    public static function ajax_scan()
    {
        global $wpdb;
        check_ajax_referer('aec_scan');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied', 'acym-email-check'), 403);
        }
        $users = self::table('acym_user');
        if (!self::column_exists($users, 'email')) {
            wp_send_json_error(__('AcyMailing table not found.', 'acym-email-check'));
        }
        $results = self::table('aec_results');
        $last = isset($_POST['last']) ? absint($_POST['last']) : 0;

        if ($last === 0) {
            $wpdb->query("DELETE FROM $results");
            self::db_check();
            self::cleanup();
            self::db_check();
        }

        $batch = $wpdb->get_results($wpdb->prepare("SELECT id, email, name, confirmed FROM $users WHERE id > %d ORDER BY id LIMIT %d", $last, self::BATCH));
        self::db_check();
        $stats = self::table('acym_user_stat');
        $clicks = self::table('acym_url_click');
        $has_bounce = self::column_exists($stats, 'bounce');
        $has_click = self::column_exists($clicks, 'user_id');
        $threshold = (int) self::settings()['threshold'];
        $start = time();
        $done = 0;
        $skipped = 0;

        foreach ($batch as $user) {
            $last = (int) $user->id;
            $done++;
            $safe = $wpdb->get_var($wpdb->prepare('SELECT email FROM ' . self::table('aec_whitelist') . ' WHERE user_id = %d', $user->id));
            self::db_check();
            if ($safe === null || strcasecmp($safe, $user->email) !== 0) {
                $clicked = $has_click && $wpdb->get_var($wpdb->prepare("SELECT 1 FROM $clicks WHERE user_id = %d LIMIT 1", $user->id));
                self::db_check();
                $bounces = $has_bounce ? (int) $wpdb->get_var($wpdb->prepare("SELECT SUM(bounce) FROM $stats WHERE user_id = %d", $user->id)) : 0;
                self::db_check();
                list($score, $reasons) = self::evaluate($user, $clicked, $bounces);
                if ($score >= $threshold) {
                    $row = [
                        'user_id' => $user->id,
                        'email'   => $user->email,
                        'name'    => (string) $user->name,
                        'score'   => $score,
                        'reasons' => wp_json_encode($reasons),
                    ];
                    if ($wpdb->replace($results, $row) === false) {
                        // Alte utf8-Tabellen können z. B. keine Emojis speichern.
                        $row['name'] = (string) preg_replace('/[^\x{0000}-\x{FFFF}]/u', '?', $row['name']);
                        if ($wpdb->replace($results, $row) === false) {
                            $skipped++;
                        }
                    }
                }
            }
            if (time() - $start > 15) {
                break;
            }
        }

        wp_send_json_success(['last' => $last, 'done' => $done, 'skipped' => $skipped, 'finished' => !$batch || (count($batch) < self::BATCH && $done === count($batch))]);
    }

    /* ---------- Aktionen ---------- */

    private static function back($code, $count = 0, $tab = 'results', $changed = 0)
    {
        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'tab' => $tab, 'msg' => $code, 'n' => (int) $count, 'c' => (int) $changed], admin_url('tools.php')));
        exit;
    }

    private static function guard($nonce)
    {
        if (!current_user_can('manage_options')) {
            wp_die(__('Permission denied', 'acym-email-check'), 403);
        }
        check_admin_referer($nonce);
    }

    private static function load_acym()
    {
        $init = WP_PLUGIN_DIR . '/acymailing/back/Core/init.php';
        return file_exists($init) && include_once $init
            && class_exists('AcyMailing\Classes\UserClass');
    }

    public static function handle_action()
    {
        global $wpdb;
        self::guard('aec_action');
        $ids = isset($_POST['ids']) ? array_values(array_filter(array_map('absint', (array) $_POST['ids']))) : [];
        $do = isset($_POST['do']) ? sanitize_key($_POST['do']) : '';
        if (!$ids || !in_array($do, ['unmark', 'safe', 'deactivate', 'delete'], true)) {
            self::back('none');
        }
        $in = implode(',', $ids);
        $results = self::table('aec_results');
        $white = self::table('aec_whitelist');
        $users = self::table('acym_user');

        if ($do === 'unmark') {
            $wpdb->query("DELETE FROM $white WHERE user_id IN ($in)");
            self::back('unmarked', count($ids), 'safe');
        }

        // Nur Einträge bearbeiten, deren Adresse noch der geprüften entspricht.
        $rows = $wpdb->get_results("SELECT r.user_id, r.email FROM $results r INNER JOIN $users u ON u.id = r.user_id AND BINARY u.email = BINARY r.email WHERE r.user_id IN ($in)");
        $valid = array_map('intval', wp_list_pluck($rows, 'user_id'));
        $changed = count($ids) - count($valid);
        if (!$valid) {
            self::cleanup();
            self::back('changed', $changed);
        }
        $in = implode(',', $valid);

        if ($do === 'safe') {
            foreach ($rows as $row) {
                $wpdb->replace($white, ['user_id' => $row->user_id, 'email' => $row->email, 'marked_by' => get_current_user_id(), 'marked_at' => current_time('mysql')]);
            }
            $code = 'safe';
        } else {
            if (!self::load_acym()) {
                self::back('noacym');
            }
            $class = new \AcyMailing\Classes\UserClass();
            if ($do === 'deactivate') {
                $class->deactivate($valid);
                $code = 'deactivated';
            } else {
                $class->delete($valid);
                $left = array_map('intval', $wpdb->get_col("SELECT id FROM $users WHERE id IN ($in)"));
                self::cleanup();
                if ($left) {
                    self::back('partial', count($left), 'results', $changed);
                }
                $code = 'deleted';
            }
        }
        $wpdb->query("DELETE FROM $results WHERE user_id IN ($in)");
        self::back($code, count($valid), 'results', $changed);
    }

    public static function save_settings()
    {
        self::guard('aec_settings');
        update_option('aec_settings', [
            'threshold'  => max(1, min(100, absint($_POST['threshold'] ?? 40))),
            'disposable' => sanitize_textarea_field(wp_unslash($_POST['disposable'] ?? '')),
            'safe'       => sanitize_textarea_field(wp_unslash($_POST['safe'] ?? '')),
        ], false);
        self::back('saved', 0, 'settings');
    }

    /* ---------- Oberfläche ---------- */

    public static function page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $changed = absint($_GET['c'] ?? 0);
        $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'results';
        echo '<div class="wrap"><h1>' . esc_html__('AcyMailing E-mail Check', 'acym-email-check') . '</h1>';
        $code = isset($_GET['msg']) ? sanitize_key($_GET['msg']) : '';
        if (isset(self::messages()[$code])) {
            echo '<div class="notice notice-info"><p>' . esc_html(sprintf(self::messages()[$code], absint($_GET['n'] ?? 0))) . '</p></div>';
        }
        if ($changed) {
            echo '<div class="notice notice-warning"><p>' . esc_html(sprintf(self::messages()['changed'], $changed)) . '</p></div>';
        }
        echo '<h2 class="nav-tab-wrapper">';
        foreach (['results' => __('Suspicious', 'acym-email-check'), 'safe' => __('Safe', 'acym-email-check'), 'settings' => __('Settings', 'acym-email-check')] as $key => $label) {
            printf('<a class="nav-tab %s" href="%s">%s</a>', $tab === $key ? 'nav-tab-active' : '', esc_url(admin_url('tools.php?page=' . self::SLUG . '&tab=' . $key)), esc_html($label));
        }
        echo '</h2>';
        if ($tab === 'settings') {
            self::settings_form();
        } else {
            self::listing($tab === 'safe');
        }
        echo '</div>';
    }

    private static function settings_form()
    {
        $s = self::settings();
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="aec_settings">';
        wp_nonce_field('aec_settings');
        echo '<p><label>' . esc_html__('Threshold (1–100)', 'acym-email-check') . '<br><input type="number" name="threshold" min="1" max="100" value="' . (int) $s['threshold'] . '"></label></p>';
        echo '<p><label>' . esc_html__('Additional disposable domains', 'acym-email-check') . '<br><textarea name="disposable" rows="6" cols="60">' . esc_textarea($s['disposable']) . '</textarea></label></p>';
        echo '<p><label>' . esc_html__('Exceptions (addresses or domains)', 'acym-email-check') . '<br><textarea name="safe" rows="6" cols="60">' . esc_textarea($s['safe']) . '</textarea></label></p>';
        submit_button(__('Save', 'acym-email-check'));
        echo '</form>';
    }

    private static function listing($safe)
    {
        global $wpdb;
        self::cleanup();
        $table = self::table($safe ? 'aec_whitelist' : 'aec_results');
        $order = $safe ? 'marked_at DESC' : 'score DESC, user_id';
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $paged = min($pages, max(1, absint($_GET['paged'] ?? 1)));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table ORDER BY $order LIMIT %d OFFSET %d", self::PER_PAGE, ($paged - 1) * self::PER_PAGE));

        if (!$safe) {
            echo '<p><button class="button button-primary" id="aec-scan">' . esc_html__('Start scan', 'acym-email-check') . '</button> <span id="aec-status"></span></p>';
            self::script();
        }
        echo '<p>' . esc_html(sprintf(__('Entries: %d', 'acym-email-check'), $total)) . '</p>';
        echo '<form id="aec-list" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="aec_action">';
        wp_nonce_field('aec_action');
        echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox"></td><th>' . esc_html__('E-mail', 'acym-email-check') . '</th>';
        echo $safe ? '<th>' . esc_html__('Marked on', 'acym-email-check') . '</th>' : '<th>' . esc_html__('Name', 'acym-email-check') . '</th><th>' . esc_html__('Score', 'acym-email-check') . '</th><th>' . esc_html__('Reasons', 'acym-email-check') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><th class="check-column"><input type="checkbox" name="ids[]" value="' . (int) $row->user_id . '"></th><td>' . esc_html($row->email) . '</td>';
            if ($safe) {
                echo '<td>' . esc_html($row->marked_at) . '</td>';
            } else {
                echo '<td>' . esc_html($row->name) . '</td><td>' . (int) $row->score . '</td><td>' . esc_html(self::format_reasons($row->reasons)) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table><p>';
        if ($safe) {
            echo '<button class="button" name="do" value="unmark">' . esc_html__('Remove mark', 'acym-email-check') . '</button>';
        } else {
            echo '<button class="button" name="do" value="safe">' . esc_html__('Mark as safe', 'acym-email-check') . '</button> ';
            echo '<button class="button" name="do" value="deactivate" onclick="return confirm(' . esc_attr(wp_json_encode(__('Deactivate selected?', 'acym-email-check'))) . ')">' . esc_html__('Deactivate', 'acym-email-check') . '</button> ';
            echo '<button class="button button-link-delete" name="do" value="delete" onclick="return confirm(' . esc_attr(wp_json_encode(__('Permanently delete selected?', 'acym-email-check'))) . ')">' . esc_html__('Delete', 'acym-email-check') . '</button>';
        }
        echo '</p></form>';
        echo paginate_links(['base' => add_query_arg('paged', '%#%', remove_query_arg(['msg', 'n', 'c'])), 'format' => '', 'current' => $paged, 'total' => $pages]);
    }

    private static function script()
    {
        ?>
        <script>
        document.getElementById('aec-scan').addEventListener('click', async function () {
            const status = document.getElementById('aec-status');
            this.disabled = true;
            let last = 0, count = 0, skipped = 0;
            try {
                while (true) {
                    const body = new URLSearchParams({action: 'aec_scan', _ajax_nonce: <?php echo wp_json_encode(wp_create_nonce('aec_scan')); ?>, last: last});
                    const response = await fetch(ajaxurl, {method: 'POST', body: body});
                    const json = await response.json();
                    if (!json.success) throw new Error(json.data);
                    last = json.data.last;
                    count += json.data.done;
                    skipped += json.data.skipped || 0;
                    status.textContent = <?php echo wp_json_encode(__('%d checked …', 'acym-email-check')); ?>.replace('%d', count);
                    if (json.data.finished) break;
                }
                const url = new URL(location.href);
                url.searchParams.delete('msg');
                url.searchParams.delete('n');
                url.searchParams.delete('c');
                url.searchParams.delete('paged');
                if (skipped) {
                    url.searchParams.set('msg', 'skipped');
                    url.searchParams.set('n', skipped);
                }
                location.href = url.toString();
            } catch (e) {
                status.textContent = <?php echo wp_json_encode(__('Error:', 'acym-email-check')); ?> + ' ' + e.message;
                this.disabled = false;
            }
        });
        </script>
        <?php
    }
}

Acym_Email_Check::init();
