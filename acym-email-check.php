<?php
/**
 * Plugin Name: AcyMailing E-Mail-Check
 * Description: Rates AcyMailing subscribers for suspicious e-mail addresses. Delete, deactivate or mark them as safe.
 * Text Domain: acym-email-check
 * Domain Path: /languages
 * Version: 1.5.0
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
    const VERSION = '1.5.0';
    const BATCH = 100;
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
            'blocked' => __('Blocked by your list', 'acym-email-check'),
            'nameword' => __('Forbidden word in name: %s', 'acym-email-check'),
            'namelen' => __('Name too long', 'acym-email-check'),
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
            foreach (['aec_cleanup', 'aec_scheduled_scan', 'aec_scheduled_step'] as $hook) {
                wp_clear_scheduled_hook($hook);
            }
        });
        add_action('admin_init', function () {
            if (get_option('aec_version') !== self::VERSION) {
                self::install();
            }
        });
        add_action('aec_cleanup', [__CLASS__, 'cleanup']);
        add_action('init', [__CLASS__, 'load_language']);
        add_filter('cron_schedules', function ($schedules) {
            $schedules['aec_weekly'] = ['interval' => WEEK_IN_SECONDS, 'display' => 'AEC weekly'];
            $schedules['aec_monthly'] = ['interval' => 30 * DAY_IN_SECONDS, 'display' => 'AEC monthly'];
            return $schedules;
        });
        add_action('aec_scheduled_scan', [__CLASS__, 'scheduled_step']);
        add_action('aec_scheduled_step', [__CLASS__, 'scheduled_step']);
        add_action('acym_load_installed_integrations', function (&$integrations) {
            if (self::settings()['check_acym']) {
                $integrations[] = ['className' => 'plgAcymAecemailcheck', 'path' => __DIR__ . '/integration'];
            }
        }, 10, 1);
        add_filter('registration_errors', [__CLASS__, 'check_wp_registration'], 10, 3);
        add_filter('woocommerce_registration_errors', [__CLASS__, 'check_wp_registration'], 10, 3);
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
        dbDelta('CREATE TABLE ' . self::table('aec_log') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created datetime NOT NULL,
            action varchar(20) NOT NULL,
            email varchar(255) NOT NULL,
            reasons text NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY created (created)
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
        $limit = gmdate('Y-m-d H:i:s', time() - (int) self::settings()['logdays'] * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table('aec_log') . ' WHERE created < %s', $limit));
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
        return wp_parse_args(get_option('aec_settings', []), [
            'threshold' => 40, 'disposable' => '', 'safe' => '', 'blocked' => '', 'namewords' => '', 'namemax' => 0,
            'check_acym' => 0, 'check_wp' => 0, 'schedule' => '', 'notify' => 0, 'logdays' => 90,
        ]);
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
        // Gegenprobe: Liefert der Resolver nicht einmal gmail.com, sind leere Antworten wertlos.
        static $dns_works = null;
        if ($dns_works === null) {
            $dns_works = (bool) @dns_get_record('gmail.com.', DNS_MX);
        }
        if (!$dns_works) {
            return true;
        }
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

    /** Trifft die Domain selbst oder eine übergeordnete Domain einen Eintrag der Liste? */
    private static function in_domain_list($domain, array $list)
    {
        $parts = explode('.', $domain);
        while (count($parts) > 1) {
            if (isset($list[implode('.', $parts)])) {
                return true;
            }
            array_shift($parts);
        }
        return false;
    }

    private static function disposable_list()
    {
        static $list = null;
        if ($list === null) {
            $lines = file(__DIR__ . '/data/disposable.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $list = array_flip($lines ? $lines : []);
        }
        $own = array_map([__CLASS__, 'canonical'], self::words(self::settings()['disposable']));
        return $list + array_flip($own);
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

        foreach (self::words($s['blocked']) as $entry) {
            $entry = self::canonical(ltrim($entry, '@'));
            $suffix = '.' . ltrim($entry, '.');
            if ($email === $entry || $domain === $entry || substr($domain, -strlen($suffix)) === $suffix) {
                $add(100, 'blocked');
                break;
            }
        }
        foreach (array_filter(array_map('trim', preg_split('/[,\r\n]+/', $s['namewords']))) as $word) {
            if (self::contains((string) $user->name, $word)) {
                $add(100, 'nameword', $word);
                break;
            }
        }
        $length = function_exists('mb_strlen') ? mb_strlen((string) $user->name, 'UTF-8') : strlen((string) $user->name);
        if ((int) $s['namemax'] > 0 && $length > (int) $s['namemax']) {
            $add(100, 'namelen');
        }
        if (self::in_domain_list($domain, self::disposable_list())) {
            $add(60, 'disposable');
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

    private static function contains($text, $word)
    {
        return function_exists('mb_stripos') ? mb_stripos($text, $word, 0, 'UTF-8') !== false : stripos($text, $word) !== false;
    }

    /* ---------- Schutz bei der Anmeldung ---------- */

    /** Leerer Text = erlaubt. Blockiert nur klare Fälle, keine Muster-Vermutungen. */
    public static function check_registration($email, $name)
    {
        $user = (object) ['email' => $email, 'name' => $name, 'confirmed' => 1];
        list(, $reasons) = self::evaluate($user, true, 0);
        $hard = ['syntax', 'nomail', 'link', 'disposable', 'blocked', 'nameword', 'namelen'];
        $hits = array_values(array_filter($reasons, function ($r) use ($hard) {
            return in_array($r[0], $hard, true);
        }));
        if (!$hits) {
            return '';
        }
        self::log('blocked', $email, wp_json_encode($hits));
        return in_array($hits[0][0], ['link', 'nameword', 'namelen'], true)
            ? __('Please enter a valid name.', 'acym-email-check')
            : __('Please enter a valid e-mail address.', 'acym-email-check');
    }

    public static function check_wp_registration($errors, $login, $email)
    {
        if (self::settings()['check_wp'] && $email !== '') {
            $message = self::check_registration($email, $login);
            if ($message !== '') {
                $errors->add('aec_blocked', esc_html($message));
            }
        }
        return $errors;
    }

    private static function log($action, $email, $reasons = '')
    {
        global $wpdb;
        $wpdb->insert(self::table('aec_log'), [
            'created' => gmdate('Y-m-d H:i:s'),
            'action'  => $action,
            'email'   => (string) $email,
            'reasons' => $reasons,
            'user_id' => get_current_user_id(),
        ]);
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
            throw new RuntimeException(__('Database error:', 'acym-email-check') . ' ' . $wpdb->last_error);
        }
    }

    public static function ajax_scan()
    {
        check_ajax_referer('aec_scan');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied', 'acym-email-check'), 403);
        }
        try {
            wp_send_json_success(self::scan_step(isset($_POST['last']) ? absint($_POST['last']) : 0));
        } catch (RuntimeException $e) {
            wp_send_json_error($e->getMessage());
        }
    }

    public static function scheduled_step($last = 0)
    {
        try {
            $step = self::scan_step((int) $last);
        } catch (RuntimeException $e) {
            error_log('AcyMailing E-Mail Check: ' . $e->getMessage());
            return;
        }
        if (!$step['finished']) {
            wp_schedule_single_event(time() + 30, 'aec_scheduled_step', [$step['last']]);
            return;
        }
        global $wpdb;
        $total = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('aec_results'));
        if ($total && self::settings()['notify']) {
            wp_mail(
                get_option('admin_email'),
                __('AcyMailing E-mail Check', 'acym-email-check'),
                sprintf(__('The scheduled scan found %d suspicious subscribers.', 'acym-email-check'), $total)
                    . "\n\n" . admin_url('tools.php?page=' . self::SLUG)
            );
        }
    }

    private static function scan_step($last)
    {
        global $wpdb;
        $users = self::table('acym_user');
        if (!self::column_exists($users, 'email')) {
            throw new RuntimeException(__('AcyMailing table not found.', 'acym-email-check'));
        }
        $results = self::table('aec_results');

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

        return (['last' => $last, 'done' => $done, 'skipped' => $skipped, 'finished' => !$batch || (count($batch) < self::BATCH && $done === count($batch))]);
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
        if (!file_exists($init)) {
            return false;
        }
        include_once $init;
        return class_exists('AcyMailing\Classes\UserClass');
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
            foreach ($wpdb->get_col("SELECT email FROM $white WHERE user_id IN ($in)") as $email) {
                self::log('unmarked', $email);
            }
            $wpdb->query("DELETE FROM $white WHERE user_id IN ($in)");
            self::back('unmarked', count($ids), 'safe');
        }

        // Nur Einträge bearbeiten, deren Adresse noch der geprüften entspricht.
        $rows = $wpdb->get_results("SELECT r.user_id, r.email, r.reasons FROM $results r INNER JOIN $users u ON u.id = r.user_id AND BINARY u.email = BINARY r.email WHERE r.user_id IN ($in)");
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
                // Zweiter Parameter = forceDelete: sonst filtert AcyMailing die IDs nach seinen eigenen
                // Rechten und löscht unter Umständen nichts. Die Berechtigung ist oben bereits geprüft.
                try {
                    $class->delete($valid, true);
                } catch (\Throwable $e) {
                    set_transient('aec_error', $e->getMessage(), MINUTE_IN_SECONDS * 5);
                }
                if ($wpdb->last_error !== '') {
                    set_transient('aec_error', $wpdb->last_error, MINUTE_IN_SECONDS * 5);
                }
                $left = array_map('intval', $wpdb->get_col("SELECT id FROM $users WHERE id IN ($in)"));
                foreach ($rows as $row) {
                    if (!in_array((int) $row->user_id, $left, true)) {
                        self::log('deleted', $row->email, $row->reasons);
                    }
                }
                self::cleanup();
                if ($left) {
                    self::back('partial', count($left), 'results', $changed);
                }
                $code = 'deleted';
            }
        }
        if ($code !== 'deleted') {
            foreach ($rows as $row) {
                self::log($code, $row->email, $row->reasons);
            }
        }
        $wpdb->query("DELETE FROM $results WHERE user_id IN ($in)");
        self::back($code, count($valid), 'results', $changed);
    }

    public static function save_settings()
    {
        self::guard('aec_settings');
        $text = function ($key) {
            return sanitize_textarea_field(wp_unslash($_POST[$key] ?? ''));
        };
        $schedule = sanitize_key($_POST['schedule'] ?? '');
        $schedule = in_array($schedule, ['aec_weekly', 'aec_monthly'], true) ? $schedule : '';
        $old = self::settings()['schedule'];
        update_option('aec_settings', [
            'threshold'  => max(1, min(100, absint($_POST['threshold'] ?? 40))),
            'disposable' => $text('disposable'),
            'safe'       => $text('safe'),
            'blocked'    => $text('blocked'),
            'namewords'  => $text('namewords'),
            'namemax'    => absint($_POST['namemax'] ?? 0),
            'check_acym' => empty($_POST['check_acym']) ? 0 : 1,
            'check_wp'   => empty($_POST['check_wp']) ? 0 : 1,
            'schedule'   => $schedule,
            'notify'     => empty($_POST['notify']) ? 0 : 1,
            'logdays'    => max(1, absint($_POST['logdays'] ?? 90)),
        ]);
        if ($schedule !== $old) {
            wp_clear_scheduled_hook('aec_scheduled_scan');
            wp_clear_scheduled_hook('aec_scheduled_step');
            if ($schedule) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, $schedule, 'aec_scheduled_scan');
            }
        }
        self::back('saved', 0, 'settings');
    }

    /* ---------- Oberfläche ---------- */

    public static function page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $changed = absint($_GET['c'] ?? 0);
        $error = get_transient('aec_error');
        if ($error) {
            delete_transient('aec_error');
            echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
        }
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
        foreach (['results' => __('Suspicious', 'acym-email-check'), 'safe' => __('Safe', 'acym-email-check'), 'test' => __('Single test', 'acym-email-check'), 'log' => __('Log', 'acym-email-check'), 'settings' => __('Settings', 'acym-email-check')] as $key => $label) {
            printf('<a class="nav-tab %s" href="%s">%s</a>', $tab === $key ? 'nav-tab-active' : '', esc_url(admin_url('tools.php?page=' . self::SLUG . '&tab=' . $key)), esc_html($label));
        }
        echo '</h2>';
        if ($tab === 'settings') {
            self::settings_form();
        } elseif ($tab === 'test') {
            self::single_test();
        } elseif ($tab === 'log') {
            self::log_list();
        } else {
            self::listing($tab === 'safe');
        }
        echo '</div>';
    }

    private static function settings_form()
    {
        $s = self::settings();
        $area = function ($key, $label) use ($s) {
            echo '<p><label>' . esc_html($label) . '<br><textarea name="' . esc_attr($key) . '" rows="4" cols="60">' . esc_textarea($s[$key]) . '</textarea></label></p>';
        };
        $number = function ($key, $label) use ($s) {
            echo '<p><label>' . esc_html($label) . '<br><input type="number" min="0" name="' . esc_attr($key) . '" value="' . (int) $s[$key] . '"></label></p>';
        };
        $box = function ($key, $label) use ($s) {
            echo '<p><label><input type="checkbox" name="' . esc_attr($key) . '" value="1" ' . checked($s[$key], 1, false) . '> ' . esc_html($label) . '</label></p>';
        };
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="aec_settings">';
        wp_nonce_field('aec_settings');
        echo '<h2>' . esc_html(__('Rules', 'acym-email-check')) . '</h2>';
        $number('threshold', __('Threshold (1–100)', 'acym-email-check'));
        $area('safe', __('Exceptions (addresses or domains)', 'acym-email-check'));
        $area('blocked', __('Blocked addresses, domains or endings such as .ru', 'acym-email-check'));
        $area('disposable', __('Additional disposable domains', 'acym-email-check'));
        $area('namewords', __('Forbidden words in names (comma separated)', 'acym-email-check'));
        $number('namemax', __('Maximum name length (0 = no limit)', 'acym-email-check'));
        echo '<h2>' . esc_html(__('Protection at signup', 'acym-email-check')) . '</h2>';
        $box('check_acym', __('Check new AcyMailing subscribers', 'acym-email-check'));
        $box('check_wp', __('Check WordPress and WooCommerce registrations', 'acym-email-check'));
        echo '<h2>' . esc_html(__('Scheduled scan and log', 'acym-email-check')) . '</h2>';
        echo '<p><label>' . esc_html(__('Scan automatically', 'acym-email-check')) . '<br><select name="schedule">';
        foreach (['' => __('Off', 'acym-email-check'), 'aec_weekly' => __('Weekly', 'acym-email-check'), 'aec_monthly' => __('Monthly', 'acym-email-check')] as $value => $label) {
            echo '<option value="' . esc_attr($value) . '" ' . selected($s['schedule'], $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></p>';
        $box('notify', __('Send an e-mail to the administrator when something is found', 'acym-email-check'));
        $number('logdays', __('Keep log entries for this many days', 'acym-email-check'));
        submit_button(__('Save', 'acym-email-check'));
        echo '</form>';
    }

    private static function single_test()
    {
        $email = '';
        $name = '';
        if (isset($_POST['aec_email'])) {
            check_admin_referer('aec_test');
            $email = sanitize_text_field(wp_unslash($_POST['aec_email']));
            $name = sanitize_text_field(wp_unslash($_POST['aec_name'] ?? ''));
        }
        echo '<form method="post">';
        wp_nonce_field('aec_test');
        echo '<p><label>' . esc_html(__('E-mail', 'acym-email-check')) . '<br><input type="text" class="regular-text" name="aec_email" value="' . esc_attr($email) . '" required></label></p>';
        echo '<p><label>' . esc_html(__('Name', 'acym-email-check')) . '<br><input type="text" class="regular-text" name="aec_name" value="' . esc_attr($name) . '"></label></p>';
        submit_button(__('Test', 'acym-email-check'));
        echo '</form>';
        if ($email === '') {
            return;
        }
        // Wie ein unbestätigter Abonnent ohne Klicks und Bounces.
        list($score, $reasons) = self::evaluate((object) ['email' => $email, 'name' => $name, 'confirmed' => 0], false, 0);
        $listed = $score >= (int) self::settings()['threshold'];
        echo '<p><strong>' . esc_html(sprintf(__('Score: %d', 'acym-email-check'), $score)) . '</strong> – ';
        echo esc_html($listed ? __('would be listed as suspicious', 'acym-email-check') : __('would not be listed', 'acym-email-check')) . '</p>';
        echo '<p>' . esc_html(self::format_reasons(wp_json_encode($reasons))) . '</p>';
    }

    private static function log_list()
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT * FROM ' . self::table('aec_log') . ' ORDER BY id DESC LIMIT 500');
        $actions = [
            'blocked' => __('Signup blocked', 'acym-email-check'), 'deleted' => __('Deleted', 'acym-email-check'), 'deactivated' => __('Deactivated', 'acym-email-check'),
            'safe' => __('Marked as safe', 'acym-email-check'), 'unmarked' => __('Mark removed', 'acym-email-check'),
        ];
        echo '<p>' . esc_html(__('The latest 500 entries', 'acym-email-check')) . '</p><table class="widefat striped"><thead><tr><th>'
            . esc_html(__('Date', 'acym-email-check')) . '</th><th>' . esc_html(__('Action', 'acym-email-check')) . '</th><th>' . esc_html(__('E-mail', 'acym-email-check')) . '</th><th>'
            . esc_html(__('Reasons', 'acym-email-check')) . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td>' . esc_html(get_date_from_gmt($row->created)) . '</td><td>' . esc_html($actions[$row->action] ?? $row->action)
                . '</td><td>' . esc_html($row->email) . '</td><td>' . esc_html(self::format_reasons($row->reasons)) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function status_icon($on)
    {
        $label = $on ? esc_attr__('Yes', 'acym-email-check') : esc_attr__('No', 'acym-email-check');
        $class = $on ? 'acymicon-check-circle acym__color__green' : 'acymicon-times-circle acym__color__red';
        return '<i class="' . $class . '" title="' . $label . '" aria-label="' . $label . '" role="img"></i>';
    }

    /** Bindet die Icon-Schrift von AcyMailing ein; ohne Schrift werden normale Zeichen angezeigt. */
    private static function icon_style()
    {
        $base = WP_PLUGIN_DIR . '/acymailing/media';
        $font = '';
        foreach (['', '/*', '/*/*'] as $depth) {
            $found = glob($base . $depth . '/fonts/acymicon.woff2');
            if ($found) {
                $font = plugins_url(substr($found[0], strlen(WP_PLUGIN_DIR) + 1));
                break;
            }
        }
        $check = $font ? '\\e206' : '\\2714';
        $times = $font ? '\\ef08' : '\\2716';
        echo '<style>';
        if ($font) {
            echo '@font-face{font-family:"acymicon";src:url("' . esc_url($font) . '") format("woff2")}';
        }
        echo '#aec-list i[class^="acymicon-"]{font-family:' . ($font ? '"acymicon"' : 'inherit') . ';font-style:normal;font-size:18px}'
            . '#aec-list .acymicon-check-circle::before{content:"' . $check . '"}'
            . '#aec-list .acymicon-times-circle::before{content:"' . $times . '"}'
            . '#aec-list .acym__color__green{color:#00a32a}#aec-list .acym__color__red{color:#d63638}</style>';
    }

    private static function listing($safe)
    {
        global $wpdb;
        self::cleanup();
        $table = self::table($safe ? 'aec_whitelist' : 'aec_results');
        $order = $safe ? 't.marked_at DESC' : 't.score DESC, t.user_id';
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $paged = min($pages, max(1, absint($_GET['paged'] ?? 1)));
        $users = self::table('acym_user');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT t.*, u.name AS acy_name, u.active, u.confirmed, u.creation_date FROM $table t LEFT JOIN $users u ON u.id = t.user_id ORDER BY $order LIMIT %d OFFSET %d", self::PER_PAGE, ($paged - 1) * self::PER_PAGE));

        if (!$safe) {
            echo '<p><button class="button button-primary" id="aec-scan">' . esc_html__('Start scan', 'acym-email-check') . '</button> <span id="aec-status"></span></p>';
            self::script();
        }
        self::icon_style();
        echo '<p>' . esc_html(sprintf(__('Entries: %d', 'acym-email-check'), $total)) . '</p>';
        echo '<form id="aec-list" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="aec_action">';
        wp_nonce_field('aec_action');
        echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox"></td><th>' . esc_html__('E-mail', 'acym-email-check') . '</th>';
        echo '<th>' . esc_html__('Name', 'acym-email-check') . '</th><th>' . esc_html__('Active', 'acym-email-check') . '</th><th>'
            . esc_html__('Confirmed', 'acym-email-check') . '</th><th>' . esc_html__('Registered on', 'acym-email-check') . '</th>';
        echo $safe
            ? '<th>' . esc_html__('Marked on', 'acym-email-check') . '</th>'
            : '<th>' . esc_html__('Score', 'acym-email-check') . '</th><th>' . esc_html__('Reasons', 'acym-email-check') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $url = admin_url('admin.php?page=acymailing_users&ctrl=users&task=edit&userId=' . (int) $row->user_id);
            // Gespeicherte Daten sind in UTC; Anzeige in der Zeitzone der Website.
            $registered = $row->creation_date ? get_date_from_gmt($row->creation_date, get_option('date_format') . ' H:i') : '';
            echo '<tr><th class="check-column"><input type="checkbox" name="ids[]" value="' . (int) $row->user_id . '"></th>';
            echo '<td><a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html($row->email) . '</a></td>';
            echo '<td>' . esc_html((string) $row->acy_name) . '</td>';
            echo '<td>' . self::status_icon($row->active) . '</td><td>' . self::status_icon($row->confirmed) . '</td>';
            echo '<td>' . esc_html($registered) . '</td>';
            if ($safe) {
                echo '<td>' . esc_html($row->marked_at) . '</td>';
            } else {
                echo '<td>' . (int) $row->score . '</td><td>' . esc_html(self::format_reasons($row->reasons)) . '</td>';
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
