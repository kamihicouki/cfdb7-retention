<?php
/**
 * Plugin Name: CFDB7 Retention
 * Description: CFDB7の保存期間と復元用データのエクスポート・インポートを管理します。
 * Version: 1.3.2
 * License: GPL-2.0-or-later
 * Requires PHP: 7.2
 * Requires at least: 5.3
 */
if (!defined('ABSPATH')) { exit; }

final class CFDB7_Retention {
    const OPTION = 'cfdb7_retention_days';
    const FORM_OPTION = 'cfdb7_retention_form_ids';
    const HOOK = 'cfdb7_retention_cleanup';

    public static function init() {
        add_action('admin_menu', function () {
            add_options_page('CFDB7 データ保持', 'CFDB7 データ保持', 'manage_options', 'cfdb7-retention', array(__CLASS__, 'page'));
        });
        add_action('admin_init', function () {
            register_setting('cfdb7_retention', self::OPTION, array('sanitize_callback' => array(__CLASS__, 'sanitize'), 'default' => 0));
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

    public static function sanitize($value) {
        if (!in_array($value, array(0, 3, '0', '3'), true)) {
            add_settings_error(self::OPTION, 'invalid', '保持期間は0または3を指定してください。');
            return (string) get_option(self::OPTION, 0) === '3' ? 3 : 0;
        }
        return (int) $value;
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
        if (!$catalog || $forms === null) {
            wp_die('対象フォームの設定が無効です。設定は変更されていません。', '', array('response' => 400));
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
            update_option(self::FORM_OPTION, $scope, false);
            self::clear_option_cache();
            $saved = get_option(self::FORM_OPTION, null) === $scope;
        } finally {
            $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if (!$saved) { wp_die('対象フォームを保存できませんでした。', '', array('response' => 500)); }
        wp_safe_redirect(add_query_arg('cfdb7_forms_saved', '1', admin_url('options-general.php?page=cfdb7-retention')));
        exit;
    }

    public static function clear_option_cache() {
        foreach (array('alloptions', 'notoptions', self::OPTION, self::FORM_OPTION) as $key) {
            wp_cache_delete($key, 'options');
        }
    }

    private static function form_settings() {
        $catalog = self::catalog();
        $supported = self::supported_forms();
        echo '<h2>自動削除の対象フォーム</h2>';
        echo '<p>対象フォームと保持期間（3日）の両方を保存するまでは自動削除しません。全てのチェックを外して保存すると削除対象はなくなります。バックアップはこの設定に関係なく全フォームが対象です。</p>';
        if (isset($_GET['cfdb7_forms_saved']) && $_GET['cfdb7_forms_saved'] === '1') {
            echo '<div class="notice notice-success"><p>対象フォームを保存しました。</p></div>';
        }
        if (!$catalog) {
            echo '<p>公開済みの Contact Form 7 フォームが見つかりません。ここでは設定を変更できません。</p>';
            return;
        }
        list($approved, $held) = self::saved_scope();
        $selected = array_merge($approved, $held);
        $eligible = self::selected_forms();
        $hold_reason = apply_filters('cfdb7_retention_held_reason', 'このサイトの自動削除条件を満たしていません。');
        echo '<p>'.esc_html(sprintf('登録フォーム %d件／自動削除の候補 %d件', count($catalog), count(array_intersect($catalog, $supported)))).'</p>';
        if (array_diff($catalog, $supported) || array_diff($held, $eligible)) {
            echo '<p><strong>保留：</strong>チェックして保存できますが、保留中の送信データは自動削除しません。理由が解消された後、対象フォームを確認して保存し直してください。</p>';
        }
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('cfdb7_retention_forms');
        echo '<input type="hidden" name="action" value="cfdb7_retention_forms">';
        echo '<input type="hidden" name="forms_present" value="1"><fieldset><legend class="screen-reader-text">対象フォーム</legend>';
        foreach ($catalog as $id) {
            $post = get_post($id);
            $title = $post && $post->post_type === 'wpcf7_contact_form' ? $post->post_title : '';
            $supported_here = in_array($id, $supported, true);
            $notice = !$supported_here ? $hold_reason
                : (in_array($id, $held, true) ? '条件を満たしました。自動削除の候補にするには再保存が必要です。' : '');
            $notice_id = 'cfdb7-form-note-'.$id;
            echo '<p><label><input type="checkbox" name="form_ids[]" value="'.esc_attr($id).'"'
                .checked(in_array($id, $selected, true) || in_array((string) $id, $selected, true), true, false)
                .($notice !== '' ? ' aria-describedby="'.esc_attr($notice_id).'"' : '').'> '
                .esc_html(($title !== '' ? $title : 'フォーム名未確認').'（ID: '.$id.'）').'</label>';
            if ($notice !== '') {
                echo '<br><span class="description" id="'.esc_attr($notice_id).'"><strong>保留：</strong> '.esc_html($notice).'</span>';
            }
            echo '</p>';
        }
        echo '</fieldset>';
        submit_button('対象フォームを保存', 'secondary');
        echo '</form>';
    }

    public static function enabled() {
        $policy = self::policy();
        return $policy::enabled() && in_array(get_option(self::OPTION, 0), array(3, '3'), true)
            && self::selected_forms() !== array();
    }

    public static function page() {
        if (!current_user_can('manage_options')) { return; }
        echo '<div class="wrap"><h1>CFDB7 データ保持</h1>';
        settings_errors();
        echo '<form method="post" action="options.php">';
        settings_fields('cfdb7_retention');
        echo '<p><label for="retention-days">保持期間（日）</label> <input id="retention-days" type="number" min="0" max="3" step="3" name="'.esc_attr(self::OPTION).'" value="'.esc_attr((string) get_option(self::OPTION, 0) === '3' ? 3 : 0).'"></p>';
        $policy = self::policy();
        echo '<p>'.esc_html($policy::description()).'</p>';
        submit_button();
        echo '</form><p>最終結果: '.esc_html(get_option('cfdb7_retention_result', '未実行')).'</p>';
        self::form_settings();
        if (current_user_can('cfdb7_access')) {
            echo '<h2>バックアップ</h2><p>送信データ全件を復元用ファイルとして保存します。CFDB7標準CSVとは異なります。添付ファイル本体は含みません。サイトの認証キーを変更した後は、このファイルを取り込めません。ファイルには個人情報が含まれるため大切に保管してください。ディレクトリ設定は不要です。</p>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('cfdb7_backup_export');
            echo '<input type="hidden" name="action" value="cfdb7_backup_export">';
            submit_button('バックアップをエクスポート', 'secondary');
            echo '</form><h2>バックアップから復元</h2><p>この画面で保存した同じサイトのファイルを選択してください。既存データは上書きしません。同じIDで内容が異なる場合は取込全体を中止します。復元後は自動削除を停止するため保持期間を0に戻します。取込中は新しい送信の保存が待たされる場合があるため、アクセスの少ない時間に操作してください。上限64MiB（サーバーのアップロード上限 '.esc_html(size_format(wp_max_upload_size())).'）。</p>';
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
            $policy = self::policy();
            $db = $policy::database();
            $previous = $db->suppress_errors(true);
            try {
                $report = $policy::preview($db, $policy::cutoff(time()));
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
        try {
            $policy = self::policy();
            $db = $policy::database();
            $previous = $db->suppress_errors(true);
            try {
                $count = $policy::delete_batch($db, $policy::cutoff(time()));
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
