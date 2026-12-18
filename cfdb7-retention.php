<?php
/**
 * Plugin Name: CFDB7 Retention
 * Description: CFDB7送信データの自動削除を設定し、バックアップと復元を行います。
 * Version: 1.4.1
 * License: GPL-2.0-or-later
 * Requires PHP: 7.2
 * Requires at least: 5.3
 */
if (!defined('ABSPATH')) { exit; }

final class CFDB7_Retention {
    const OPTION = 'cfdb7_retention_days';
    const FORM_OPTION = 'cfdb7_retention_form_ids';
    const HOOK = 'cfdb7_retention_cleanup';
    const DAY_SECONDS = 86400;
    const MAX_DAYS = 36500;

    public static function init() {
        add_action('admin_menu', function () {
            add_options_page('CFDB7 自動削除', 'CFDB7 自動削除', 'manage_options', 'cfdb7-retention', array(__CLASS__, 'page'));
        });
        add_action('admin_enqueue_scripts', function ($screen) {
            if ($screen !== 'settings_page_cfdb7-retention') { return; }
            wp_enqueue_style('cfdb7-retention-admin', plugins_url('assets/admin.css', __FILE__), array(), '1.4.1');
            wp_enqueue_script('cfdb7-retention-admin', plugins_url('assets/admin.js', __FILE__), array(), '1.4.1', true);
        });
        add_action('admin_post_cfdb7_retention_forms', array(__CLASS__, 'save_forms'));
        add_action('init', function () {
            if (self::enabled() && !wp_next_scheduled(self::HOOK)) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::HOOK);
            }
        });
        add_action(self::HOOK, array(__CLASS__, 'run'));
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('cfdb7-retention preview', array(__CLASS__, 'preview'));
        }
    }

    private static function parse_days($value) {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A(?:0|[1-9][0-9]{0,4})\z/', (string) $value)) {
            return null;
        }
        $days = (int) $value;
        return $days <= min(self::MAX_DAYS, intdiv(PHP_INT_MAX, self::DAY_SECONDS)) ? $days : null;
    }

    public static function retention_days() {
        return self::parse_days(get_option(self::OPTION, 0)) ?? 0;
    }

    public static function cutoff_epoch($now, $days) {
        if (!is_int($days) || $days !== self::parse_days($days) || $days === 0) {
            throw new RuntimeException('RETENTION_DISABLED');
        }
        return $now - $days * self::DAY_SECONDS;
    }

    public static function policy() {
        return apply_filters('cfdb7_retention_policy', CFDB7_Cleanup::class);
    }

    public static function supported_forms() {
        $policy = self::policy();
        $ids = $policy::supported_forms();
        if (!is_array($ids)) { return array(); }
        $result = array();
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]*\z/', (string) $id)
                || (string) (int) $id !== (string) $id) {
                return array();
            }
            $result[] = (int) $id;
        }
        return array_values(array_unique($result));
    }

    private static function normalize_forms($value, $supported) {
        if (!is_array($value) || count($value) > count($supported)) { return null; }
        $ids = array();
        foreach ($value as $id) {
            if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]*\z/', (string) $id)
                || (string) (int) $id !== (string) $id || !in_array((int) $id, $supported, true)) {
                return null;
            }
            $ids[] = (int) $id;
        }
        return array_values(array_intersect($supported, $ids));
    }

    private static function catalog() {
        if (!post_type_exists('wpcf7_contact_form')) { return array(); }
        $ids = get_posts(array(
            'post_type' => 'wpcf7_contact_form', 'post_status' => 'publish', 'numberposts' => -1,
            'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids', 'suppress_filters' => true,
        ));
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    private static function saved_scope() {
        $value = get_option(self::FORM_OPTION, array());
        if (!is_array($value)) { return array(array(), array()); }
        if (array_key_exists('approved', $value) || array_key_exists('held', $value)) {
            return count($value) === 2 && isset($value['approved'], $value['held'])
                && is_array($value['approved']) && is_array($value['held'])
                ? array($value['approved'], $value['held']) : array(array(), array());
        }
        return array($value, array()); // Existing installs store a flat array.
    }

    public static function selected_forms() {
        $supported = self::supported_forms();
        list($approved) = self::saved_scope();
        return self::normalize_forms($approved, $supported) ?? array();
    }

    public static function save_forms() {
        if (!current_user_can('manage_options')) { wp_die('この設定を変更する権限がありません。', '', array('response' => 403)); }
        check_admin_referer('cfdb7_retention_forms');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['forms_present'] ?? '') !== '1') {
            wp_die('対象フォームを保存できません。', '', array('response' => 400));
        }
        $catalog = self::catalog();
        $forms = self::normalize_forms($_POST['form_ids'] ?? array(), $catalog);
        $mode = $_POST['cleanup_mode'] ?? '';
        $days = $mode === 'stop' ? 0 : ($mode === 'elapsed' ? self::parse_days($_POST['retention_days'] ?? null) : null);
        if ($mode === 'elapsed' && $days === 0) { $days = null; }
        if ($days === null || $forms === null || (!$catalog && $days > 0)) {
            wp_die('保持日数または対象フォームが無効です。設定は変更されていません。', '', array('response' => 400));
        }
        $supported = self::supported_forms();
        $approved = array_values(array_intersect($forms, $supported));
        $held = array_values(array_diff($forms, $supported));
        // A form held at save time is never promoted by a policy change alone.
        $scope = $held ? array('approved' => $approved, 'held' => $held) : $approved;
        try {
            list($db, $table) = CFDB7_Backup::connection();
            $lock = CFDB7_Backup::lock($db, $table);
        } catch (Throwable $error) {
            wp_die('自動削除または復元の実行中です。少し待ってからもう一度保存してください。', '', array('response' => 409));
        }
        try {
            self::clear_option_cache();
            $previous_days = self::retention_days();
            $old_scope = get_option(self::FORM_OPTION, array());
            if (($days !== $previous_days || $scope !== $old_scope) && $days > 0 && $approved
                && ($_POST['confirm_cleanup'] ?? '') !== '1') {
                wp_die('自動削除の条件を確認してから保存してください。', '', array('response' => 400));
            }
            $saved = true;
            if ($days !== $previous_days || $scope !== $old_scope) {
                // Fail closed: a partial save can pause cleanup, but cannot activate a mismatched scope.
                $saved = self::save_days(0);
                if ($saved && $scope !== $old_scope) {
                    update_option(self::FORM_OPTION, $scope, false);
                    self::clear_option_cache();
                    $saved = get_option(self::FORM_OPTION, null) === $scope;
                }
                if ($saved && $days > 0) { $saved = self::save_days($days); }
            }
        } finally {
            $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if (!$saved) { wp_die('対象フォームを保存できませんでした。', '', array('response' => 500)); }
        wp_safe_redirect(add_query_arg('cfdb7_forms_saved', '1', admin_url('options-general.php?page=cfdb7-retention')));
        exit;
    }

    private static function save_days($days) {
        update_option(self::OPTION, $days, false);
        self::clear_option_cache();
        return self::parse_days(get_option(self::OPTION, 0)) === $days;
    }

    public static function clear_option_cache() {
        foreach (array('alloptions', 'notoptions', self::OPTION, self::FORM_OPTION) as $key) {
            wp_cache_delete($key, 'options');
        }
    }

    private static function form_settings() {
        $catalog = self::catalog();
        $supported = self::supported_forms();
        $approved_count = count(array_intersect($catalog, $supported));
        $days = self::retention_days();
        list($approved, $held) = self::saved_scope();
        $selected = array_map('strval', array_filter(array_merge($approved, $held), function ($id) {
            return is_int($id) || is_string($id);
        }));
        $policy = self::policy();
        $hold_reason = apply_filters('cfdb7_retention_held_reason', 'このサイトの自動削除条件を満たしていません。');
        if (isset($_GET['cfdb7_forms_saved']) && $_GET['cfdb7_forms_saved'] === '1') {
            echo '<div class="notice notice-success inline"><p>自動削除の設定を保存しました。</p></div>';
        }
        echo '<form class="cfdb7-editor" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('cfdb7_retention_forms');
        echo '<input type="hidden" name="action" value="cfdb7_retention_forms">';
        echo '<input type="hidden" name="forms_present" value="1">';
        echo '<fieldset class="cfdb7-period"><legend><strong>自動削除の設定</strong></legend>';
        echo '<label class="cfdb7-mode"><input type="radio" name="cleanup_mode" value="stop"'.checked($days === 0, true, false).' required> 削除しない（停止）</label>';
        echo '<label class="cfdb7-mode"><input type="radio" name="cleanup_mode" value="elapsed"'.checked($days > 0, true, false).'> 指定日数後に削除</label>';
        echo '<span class="cfdb7-days"><label for="retention-days">削除までの日数</label> ';
        echo '<input id="retention-days" type="number" inputmode="numeric" min="1" max="'.esc_attr(self::MAX_DAYS).'" step="1" name="retention_days" value="'.esc_attr($days > 0 ? $days : '').'" aria-describedby="cfdb7-days-help"> 日</span>';
        echo '<p id="cfdb7-days-help">'.esc_html($policy::description()).'</p></fieldset>';
        echo '<div class="cfdb7-list-title"><h2>対象フォーム</h2><span>登録 '.esc_html(count($catalog)).'件</span></div>';
        echo '<div class="cfdb7-tools" hidden><div class="cfdb7-filters" role="group" aria-label="対象フォームを絞り込む">';
        foreach (array('all'=>'すべて '.count($catalog), 'candidate'=>'削除候補 '.$approved_count, 'held'=>'保留 '.(count($catalog)-$approved_count)) as $key=>$label) {
            echo '<button class="button" type="button" data-cfdb7-filter="'.esc_attr($key).'" aria-pressed="'.($key==='all'?'true':'false').'">'.esc_html($label).'</button>';
        }
        echo '</div><label for="cfdb7-search" class="screen-reader-text">フォーム名・IDで検索</label><input id="cfdb7-search" type="search" placeholder="フォーム名・IDで検索"></div>';
        echo '<p class="description">保留でも選択を保存できますが、送信データは削除しません。</p>';
        echo '<div class="cfdb7-table-scroll" tabindex="0" role="region" aria-label="フォーム一覧"><table class="widefat cfdb7-table"><thead><tr><th scope="col"><span class="screen-reader-text">選択</span></th><th scope="col">フォーム名</th><th scope="col">ID</th><th scope="col">状態</th></tr></thead><tbody>';
        foreach ($catalog as $id) {
            $post = get_post($id);
            $title = $post && $post->post_type === 'wpcf7_contact_form' && $post->post_title !== '' ? $post->post_title : 'フォーム名未確認';
            $supported_here = in_array($id, $supported, true);
            // Reapproved forms are rendered as held until the administrator resaves.
            $was_held = in_array($id, $held, true);
            $status = $supported_here && !$was_held ? 'candidate' : 'held';
            $label = $status === 'candidate' ? '削除候補' : '保留';
            $notice = !$supported_here ? $hold_reason : ($was_held ? '条件を満たしました。対象にするには保存し直してください。' : '');
            $name = 'cfdb7-form-'.$id;
            echo '<tr data-cfdb7-state="'.esc_attr($status).'" data-cfdb7-approved="'.($supported_here?'1':'0').'"><td>';
            echo '<input id="'.esc_attr($name).'" type="checkbox" name="form_ids[]" value="'.esc_attr($id).'"'.checked(in_array((string)$id, $selected, true), true, false).'></td>';
            echo '<th scope="row"><label for="'.esc_attr($name).'">'.esc_html($title).'</label></th>';
            echo '<td>'.esc_html($id).'</td><td>';
            if ($notice !== '') {
                echo '<details class="cfdb7-held"><summary>'.esc_html($label).' <span class="screen-reader-text">の理由</span></summary><p>'.esc_html($notice).'</p></details>';
            } else {
                echo '<span class="cfdb7-badge">'.esc_html($label).'</span>';
            }
            echo '</td></tr>';
        }
        echo '<tr id="cfdb7-empty"'.($catalog?' hidden':'').'><td colspan="4">該当するフォームはありません。</td></tr></tbody></table></div>';
        echo '<details class="cfdb7-confirm" open><summary>変更内容を確認</summary><p id="cfdb7-review-summary" aria-live="polite">削除までの日数と選択対象を確認してください。</p>';
        echo '<label><input type="checkbox" name="confirm_cleanup" value="1"> 選択した削除候補の送信データが、指定した日数を過ぎると削除されることを確認しました。</label>';
        echo '<div class="cfdb7-save">';
        submit_button('設定を保存', 'primary', 'submit', false);
        echo '</div></details></form>';
    }

    public static function enabled() {
        $policy = self::policy();
        return $policy::enabled() && self::retention_days() > 0 && self::selected_forms() !== array();
    }

    public static function page() {
        if (!current_user_can('manage_options')) { return; }
        $backup_allowed = current_user_can('cfdb7_access');
        $is_backup = $backup_allowed && ($_GET['view'] ?? '') === 'backup';
        $url = admin_url('options-general.php?page=cfdb7-retention');
        echo '<div class="wrap cfdb7-admin"><div class="cfdb7-title"><h1>CFDB7 自動削除</h1><span class="cfdb7-badge">'.(self::enabled()?'自動削除は有効':'自動削除は停止中').'</span></div>';
        if ($backup_allowed) {
            echo '<nav class="cfdb7-nav" aria-label="CFDB7設定">';
            echo '<a href="'.esc_url($url).'"'.(!$is_backup?' aria-current="page"':'').'>削除設定</a>';
            echo '<a href="'.esc_url(add_query_arg('view', 'backup', $url)).'"'.($is_backup?' aria-current="page"':'').'>バックアップ / 復元</a></nav>';
        }
        if (!$is_backup) {
            self::form_settings();
            echo '<p class="description">最終結果: '.esc_html(get_option('cfdb7_retention_result', '未実行')).'</p></div>';
            return;
        }
        if ($backup_allowed) {
            echo '<h2>バックアップ</h2><p>送信データ全件を復元用ファイルとして保存します。CFDB7標準CSVとは異なります。添付ファイル本体は含みません。サイトの認証キーを変更した後は、このファイルを取り込めません。ファイルには個人情報が含まれるため大切に保管してください。ディレクトリ設定は不要です。</p>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('cfdb7_backup_export');
            echo '<input type="hidden" name="action" value="cfdb7_backup_export">';
            submit_button('バックアップをエクスポート', 'secondary');
            echo '</form><h2>バックアップから復元</h2><p>この画面で保存した同じサイトのファイルを選択してください。既存データは上書きしません。同じIDで内容が異なる場合は取込全体を中止します。復元後は「削除しない（停止）」に切り替わります。取込中は新しい送信の保存が待たされる場合があるため、アクセスの少ない時間に操作してください。上限64MiB（サーバーのアップロード上限 '.esc_html(size_format(wp_max_upload_size())).'）。</p>';
            echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('cfdb7_backup_import');
            echo '<input type="hidden" name="action" value="cfdb7_backup_import"><p><label for="cfdb7-backup">復元用ファイル</label> <input type="file" id="cfdb7-backup" name="backup" accept=".ndjson" required></p><p><label><input type="checkbox" name="confirm_restore" value="1" required>不足している送信データを復元し、保持期間を無期限に戻します。</label></p>';
            submit_button('バックアップをインポート', 'secondary');
            echo '</form><p>'.esc_html(get_option('cfdb7_retention_import_result', '')).'</p>';
        }
        echo '</div>';
    }

    public static function preview() {
        try {
            $days = self::retention_days();
            if ($days === 0) {
                WP_CLI::line(wp_json_encode(array('retentionDays'=>0, 'eligible'=>0, 'state'=>'disabled')));
                return;
            }
            $policy = self::policy();
            $db = $policy::database();
            $previous = $db->suppress_errors(true);
            try {
                $report = $policy::preview($db, $policy::cutoff(time(), $days));
            } finally {
                $db->suppress_errors($previous);
            }
            WP_CLI::line(wp_json_encode($report));
        } catch (Throwable $error) {
            WP_CLI::error('対象と削除候補を確認できません。');
        }
    }

    public static function run() {
        if (!self::enabled()) { return; }
        $days = self::retention_days();
        try {
            $policy = self::policy();
            $db = $policy::database();
            $previous = $db->suppress_errors(true);
            try {
                $count = $policy::delete_batch($db, $policy::cutoff(time(), $days), $days);
            } finally {
                $db->suppress_errors($previous);
            }
            update_option('cfdb7_retention_result', current_time('mysql').' 完了: '.$count.'件削除', false);
        } catch (Throwable $error) {
            // WordPress diagnostics can include SQL inputs. Use a fixed message.
            update_option('cfdb7_retention_result', current_time('mysql').' 停止: 候補・証拠または実行結果を確認できません。', false);
        }
    }
}
require_once __DIR__.'/class-cfdb7-cleanup.php';
require_once __DIR__.'/class-cfdb7-backup.php';
CFDB7_Retention::init();
register_deactivation_hook(__FILE__, function () { wp_clear_scheduled_hook(CFDB7_Retention::HOOK); });
