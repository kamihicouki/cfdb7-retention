<?php
if (!defined('ABSPATH')) { exit; }

/** Default policy for ordinary installations of Contact Form CFDB7. */
final class CFDB7_Cleanup {
    const LIMIT = 100;

    public static function supported_forms() {
        if (!post_type_exists('wpcf7_contact_form')) { return array(); }
        return get_posts(array(
            'post_type' => 'wpcf7_contact_form', 'post_status' => 'publish', 'numberposts' => -1,
            'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids', 'suppress_filters' => true,
        ));
    }

    public static function enabled() {
        return defined('CFDB7_RETENTION_ENABLE_CLEANUP') && CFDB7_RETENTION_ENABLE_CLEANUP === true;
    }

    public static function description() {
        return '「削除しない（停止）」では自動削除しません。削除を選んだ場合、設定日数×24時間を超えた選択フォームの送信データが対象です。添付の参照を検出した送信は残します。削除はサーバー側で明示的に有効にした場合のみ、毎時最大100件です。';
    }

    public static function database() {
        list($db) = CFDB7_Backup::connection();
        global $wpdb;
        if ($db !== $wpdb) { throw new RuntimeException('EXTERNAL_DATABASE_UNSUPPORTED'); }
        return $db;
    }

    private static function table($db) {
        $table = $db->prefix.'db7_forms';
        if (!preg_match('/\\A[A-Za-z0-9_]+\\z/', $table)) { throw new RuntimeException('INVALID_TABLE'); }
        return $table;
    }

    public static function cutoff($now, $days) {
        $cutoff = CFDB7_Retention::cutoff_epoch($now, $days);
        $zone = wp_timezone();
        // Local DATETIME is ambiguous near clock changes; hold rather than delete early.
        $transitions = $zone->getTransitions($cutoff - 24 * HOUR_IN_SECONDS, $cutoff + 24 * HOUR_IN_SECONDS);
        if (is_array($transitions) && count($transitions) > 1) {
            throw new RuntimeException('CLOCK_TRANSITION');
        }
        return wp_date('Y-m-d H:i:s', $cutoff, $zone);
    }

    private static function scope($db, $cutoff, $forms) {
        $ids = implode(',', array_map('intval', $forms));
        return ($ids ? "form_post_id IN ($ids)" : '0')
            . $db->prepare(" AND form_date > '0000-00-00 00:00:00' AND form_date < %s", $cutoff)
            . " AND LOCATE('cfdb7_file', LOWER(form_value))=0";
    }

    public static function preview($db, $cutoff) {
        $table = self::table($db);
        $forms = CFDB7_Retention::selected_forms();
        $scope = self::scope($db, $cutoff, $forms);
        $rows = $db->get_results("SELECT form_post_id, COUNT(*) AS eligible FROM `$table` WHERE $scope GROUP BY form_post_id", ARRAY_A);
        if ($db->last_error !== '' || !is_array($rows)) { throw new RuntimeException('PREVIEW_FAILED'); }
        return array('cutoffExclusive' => $cutoff, 'selectedFormIds' => $forms, 'maximumPerRun' => self::LIMIT, 'forms' => $rows);
    }

    public static function delete_batch($db, $cutoff, $expected_days) {
        $table = self::table($db);
        $lock = CFDB7_Backup::lock($db, $table);
        try {
            CFDB7_Retention::clear_option_cache();
            if (!CFDB7_Retention::enabled() || CFDB7_Retention::retention_days() !== $expected_days) { return 0; }
            $engine = $db->get_var($db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table));
            if ($engine !== 'InnoDB' || $db->query('START TRANSACTION') === false) {
                throw new RuntimeException('TRANSACTION_UNAVAILABLE');
            }
            try {
                $scope = self::scope($db, $cutoff, CFDB7_Retention::selected_forms());
                // A single atomic DELETE applies the complete scope and the per-run ceiling.
                $count = $db->query("DELETE FROM `$table` WHERE ($scope)"
                    .$db->prepare(' AND IS_USED_LOCK(%s)=CONNECTION_ID()', $lock)
                    .' ORDER BY form_id LIMIT '.self::LIMIT);
                if ($count === false
                    || (string) $db->get_var($db->prepare('SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', $lock)) !== '1'
                    || $db->query('COMMIT') === false) {
                    throw new RuntimeException('DELETE_FAILED');
                }
                return $count;
            } catch (Throwable $error) {
                $db->query('ROLLBACK');
                throw $error;
            }
        } finally {
            $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
