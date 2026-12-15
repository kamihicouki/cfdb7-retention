<?php
if (!defined('ABSPATH')) { exit; }

/** 管理画面から受け渡す復元用データ。恒久保存先は使用しない。 */
final class CFDB7_Backup {
    const MAX_BYTES = 67108864;
    const MAX_LINE = 4194304;

    public static function connection() {
        global $wpdb;
        if (!function_exists('cfdb7_before_send_mail')) { throw new RuntimeException('CFDB7を有効化してください。'); }
        $db = apply_filters('cfdb7_database', $wpdb);
        $table = $db->prefix.'db7_forms';
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table)) { throw new RuntimeException('保存先が不正です。'); }
        return array($db, $table);
    }

    public static function lock($db, $table) {
        $lock = 'cfdb7_retention_'.substr(hash('sha256', $table), 0, 32);
        if ('1' !== (string) $db->get_var($db->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            throw new RuntimeException('他の処理が実行中です。時間をおいて再試行してください。');
        }
        return $lock;
    }

    private static function transaction($db, $table) {
        $engine = $db->get_var($db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table));
        if ($engine !== 'InnoDB') { throw new RuntimeException('この機能はInnoDB形式の保存テーブルで利用できます。'); }
        if ($db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false || $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT') === false) {
            throw new RuntimeException('データ処理を開始できません。');
        }
    }

    private static function write($stream, $value, $hash = null) {
        $line = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($line === false || strlen($line) + 1 >= self::MAX_LINE) { throw new RuntimeException('1件のデータが大きすぎるか、変換できません。'); }
        $line .= "\n";
        if (ftell($stream) + strlen($line) > self::MAX_BYTES || fwrite($stream, $line) !== strlen($line)) { throw new RuntimeException('バックアップの上限64MiBを超えたか、一時保存に失敗しました。'); }
        if ($hash) { hash_update($hash, $line); }
    }

    /** 呼び出し側が必ずfcloseする。PHPが一時ファイルを自動削除する。 */
    public static function export() {
        list($db, $table) = self::connection();
        $lock = self::lock($db, $table);
        $stream = tmpfile();
        if (!$stream) { $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lock)); throw new RuntimeException('一時ファイルを作成できません。'); }
        try {
            self::transaction($db, $table);
            $hash = hash_init('sha256', HASH_HMAC, wp_salt('auth'));
            self::write($stream, array('format' => 'cfdb7-backup', 'version' => 2, 'site' => get_option('home'), 'table' => $table), $hash);
            $last = 0; $count = 0;
            do {
                $rows = $db->get_results($db->prepare("SELECT form_id, form_post_id, form_value, form_date FROM `$table` WHERE form_id > %d ORDER BY form_id LIMIT 100", $last), ARRAY_A);
                if ($db->last_error || !is_array($rows)) { throw new RuntimeException('送信データを取得できません。'); }
                foreach ($rows as $row) {
                    $last = $row['form_id'];
                    $row['form_value'] = base64_encode($row['form_value']);
                    self::write($stream, $row, $hash); $count++;
                }
            } while (count($rows) === 100);
            self::write($stream, array('count' => $count, 'sha256' => hash_final($hash)));
            if ($db->query('COMMIT') === false) { throw new RuntimeException('エクスポートの確定に失敗しました。'); }
            rewind($stream);
            return $stream;
        } catch (Throwable $e) {
            $db->query('ROLLBACK'); fclose($stream); throw $e;
        } finally { $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
    }

    /** 署名の検証を終えるまで、アップロード内のPHP保存形式を解釈しない。 */
    private static function authenticate($stream) {
        rewind($stream); $hash = hash_init('sha256', HASH_HMAC, wp_salt('auth')); $bytes = 0;
        while (($line = fgets($stream, self::MAX_LINE)) !== false) {
            $bytes += strlen($line);
            if ($bytes > self::MAX_BYTES || substr($line, -1) !== "\n") { throw new RuntimeException('バックアップが大きすぎるか、途中で切れています。'); }
            $data = json_decode($line, true);
            if (!is_array($data)) { throw new RuntimeException('バックアップの形式が不正です。'); }
            if (isset($data['sha256'])) {
                if (!is_string($data['sha256']) || !hash_equals(hash_final($hash), $data['sha256']) || fgetc($stream) !== false) { throw new RuntimeException('バックアップの署名が一致しません。このサイトで保存した未編集のファイルを選んでください。'); }
                rewind($stream); return;
            }
            hash_update($hash, $line);
        }
        throw new RuntimeException('バックアップの完了記録がありません。');
    }

    /** ファイル全体・件数・チェックサムを検査し、固定列のみを返す。 */
    public static function rows($stream, $table) {
        self::authenticate($stream);
        rewind($stream); $hash = hash_init('sha256', HASH_HMAC, wp_salt('auth')); $count = 0; $last = 0; $header = true; $bytes = 0;
        while (($line = fgets($stream, self::MAX_LINE)) !== false) {
            $bytes += strlen($line);
            if ($bytes > self::MAX_BYTES || substr($line, -1) !== "\n") { throw new RuntimeException('バックアップが大きすぎるか、途中で切れています。'); }
            $data = json_decode($line, true);
            if (!is_array($data)) { throw new RuntimeException('バックアップの形式が不正です。'); }
            if ($header) {
                if (($data['format'] ?? '') !== 'cfdb7-backup' || ($data['version'] ?? 0) !== 2 || ($data['site'] ?? '') !== get_option('home') || ($data['table'] ?? '') !== $table) { throw new RuntimeException('このサイト用の復元ファイルではありません。'); }
                hash_update($hash, $line); $header = false; continue;
            }
            if (isset($data['sha256'])) {
                if (($data['count'] ?? -1) !== $count || !is_string($data['sha256']) || !hash_equals(hash_final($hash), $data['sha256']) || fgetc($stream) !== false) { throw new RuntimeException('バックアップの件数または照合値が一致しません。'); }
                return;
            }
            if (count($data) !== 4 || !isset($data['form_id'], $data['form_post_id'], $data['form_value'], $data['form_date'])) { throw new RuntimeException('復元データの列が不正です。'); }
            foreach (array('form_id', 'form_post_id') as $key) {
                if (!is_string($data[$key]) || !preg_match('/^[1-9][0-9]{0,18}$/D', $data[$key]) || (string) (int) $data[$key] !== $data[$key]) { throw new RuntimeException('復元データのIDが不正です。'); }
            }
            if ((int) $data['form_id'] <= $last || !is_string($data['form_date']) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $data['form_date']) || !is_string($data['form_value'])) { throw new RuntimeException('復元データの順序または日付が不正です。'); }
            $raw = base64_decode($data['form_value'], true);
            if ($raw === false) { throw new RuntimeException('復元データを読み取れません。'); }
            // 署名済みの元データを解釈せず保存する。旧データの壊れた保存形式も加工しない。
            hash_update($hash, $line); $last = (int) $data['form_id']; $count++;
            $data['form_value'] = $raw;
            yield array('form_id' => $data['form_id'], 'form_post_id' => $data['form_post_id'], 'form_value' => $raw, 'form_date' => $data['form_date']);
        }
        throw new RuntimeException('バックアップの完了記録がありません。');
    }

    public static function restore($stream) {
        list($db, $table) = self::connection();
        // 不完全なファイルはDBへ触れる前に拒否する。
        foreach (self::rows($stream, $table) as $row) {}
        $lock = self::lock($db, $table); $inserted = 0; $skipped = 0;
        try {
            self::transaction($db, $table);
            foreach (self::rows($stream, $table) as $row) {
                $existing = $db->get_row($db->prepare("SELECT form_id, form_post_id, form_value, form_date FROM `$table` WHERE form_id = %d FOR UPDATE", $row['form_id']), ARRAY_A);
                if ($db->last_error) { throw new RuntimeException('既存データを確認できません。'); }
                if ($existing) {
                    foreach ($row as $key => $value) { if ($existing[$key] !== $value) { throw new RuntimeException('同じIDで内容の違うデータがあります。上書きせず取込を中止しました。'); } }
                    $skipped++; continue;
                }
                if ($db->insert($table, $row, array('%d', '%d', '%s', '%s')) !== 1) { throw new RuntimeException('取込に失敗しました。変更を取り消します。'); }
                $inserted++;
            }
            // 同じロックの保持中に無期限へ戻し、復元直後の再削除を防ぐ。
            update_option(CFDB7_Retention::OPTION, 0);
            if ((int) get_option(CFDB7_Retention::OPTION, -1) !== 0) { throw new RuntimeException('保持期間を無期限に戻せないため中止しました。'); }
            if ($db->query('COMMIT') === false) { throw new RuntimeException('取込の確定に失敗しました。'); }
            return array('inserted' => $inserted, 'skipped' => $skipped);
        } catch (Throwable $e) {
            $db->query('ROLLBACK');
            wp_cache_delete(CFDB7_Retention::OPTION, 'options'); wp_cache_delete('alloptions', 'options');
            throw $e;
        }
        finally { $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
    }

    public static function authorize($action) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { wp_die('POSTで操作してください。', '', array('response' => 405)); }
        if (!current_user_can('manage_options') || !current_user_can('cfdb7_access')) { wp_die('操作する権限がありません。', '', array('response' => 403)); }
        check_admin_referer($action);
    }

    public static function download() {
        self::authorize('cfdb7_backup_export');
        try { $stream = self::export(); }
        catch (Throwable $e) { wp_die(esc_html($e->getMessage())); }
        while (ob_get_level()) { ob_end_clean(); }
        nocache_headers();
        header('Cache-Control: no-store, no-cache, must-revalidate, private');
        header('Content-Type: application/x-ndjson');
        header('Content-Disposition: attachment; filename="cfdb7-backup-'.gmdate('Ymd-His').'.ndjson"');
        header('X-Content-Type-Options: nosniff');
        fpassthru($stream); fclose($stream); exit;
    }

    public static function upload() {
        self::authorize('cfdb7_backup_import');
        $file = $_FILES['backup'] ?? array();
        if (($_POST['confirm_restore'] ?? '') !== '1' || !isset($file['error'], $file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name']) || filesize($file['tmp_name']) > self::MAX_BYTES) { wp_die('復元の確認欄と、64MiB以内のアップロードファイルを確認してください。'); }
        $stream = fopen($file['tmp_name'], 'rb');
        if (!$stream) { wp_die('アップロードを読み取れません。'); }
        try {
            $result = self::restore($stream);
            $message = $result['inserted'].'件復元、'.$result['skipped'].'件は同一のため変更なし。保持期間を無期限に戻しました。';
        } catch (Throwable $e) { $message = $e->getMessage(); }
        finally { fclose($stream); }
        update_option('cfdb7_retention_import_result', $message, false);
        wp_safe_redirect(admin_url('options-general.php?page=cfdb7-retention')); exit;
    }
}
add_action('admin_post_cfdb7_backup_export', array('CFDB7_Backup', 'download'));
add_action('admin_post_cfdb7_backup_import', array('CFDB7_Backup', 'upload'));
