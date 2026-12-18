# CFDB7 Retention

Independent WordPress add-on for [Database Addon for Contact Form 7 (CFDB7)](https://wordpress.org/plugins/contact-form-cfdb7/). Manage cleanup per form and export or restore submission rows. This add-on is not the CFDB7 or Contact Form 7 plugin.

## Install

Place the directory in `wp-content/plugins/cfdb7-retention/`, activate **CFDB7 Retention**, and open **Settings → CFDB7 データ保持**. WordPress 5.3+, PHP 7.2+, Contact Form 7 and Contact Form CFDB7 are required. Cleanup requires the default WordPress database with an InnoDB CFDB7 table. The UI is in Japanese.

## Choose forms and review cleanup

1. Select only the forms you intend to clean up under **自動削除の対象フォーム** and save. An installation deletes nothing until an administrator saves both a supported retention period and at least one eligible form, and the server-level opt-in is enabled. An unset or empty selection stops cleanup, even if a site policy supplies legacy defaults.
2. Back up the data, then run `wp cfdb7-retention preview` to review counts without deletion. Confirm results on a disposable copy first. This policy assumes CFDB7 used the same WordPress site timezone when saving the rows. If the site timezone has changed, leave cleanup disabled until you have validated the timestamps.
3. To enable automatic cleanup, set a positive whole-number retention period (for example **14** days) and deliberately set `define('CFDB7_RETENTION_ENABLE_CLEANUP', true);` in `wp-config.php`. Either switch alone is insufficient. Only selected rows **older than the configured number of 24-hour days** are eligible, up to 100 per hourly execution. Cleanup skips detected CFDB7 attachment references and never edits attachments. Scheduled execution depends on WP-Cron.
4. To stop, set the retention period to **0**, unselect all forms, or remove the server opt-in. Deletions cannot be undone without a suitable backup.

Cleanup does not verify downstream delivery or that another system has processed the submission. Do not enable automatic cleanup for workflows that require such evidence unless your site provides its own policy. Near daylight-saving transitions, the default cleanup holds rows instead of guessing ambiguous local timestamps.

## Backup and restore

Export covers all CFDB7 submission rows, not just selected forms. The integrity-signed NDJSON is **not encrypted** and does not include attachment files. Keep it private. A restore accepts a file from the same site and with the same WordPress signing key, inserts only missing rows, rolls back on conflicts, and sets retention to 0. The upload limit is 64 MiB or the server limit, whichever is lower. Both tools require the WordPress administrator capability and CFDB7's access capability.

## Site policy extension

A site's private plugin can hook `cfdb7_retention_policy` and supply a class implementing the static methods of `CFDB7_Cleanup`: `supported_forms`, `enabled`, `description`, `database`, `cutoff`, `preview`, `delete_batch`. Call `CFDB7_Retention::selected_forms()` in the concrete preview/delete path and use the same `CFDB7_Backup::lock` scope as the settings form and restore. The built-in policy does not enable cleanup automatically.

## Tests

Run `php tests/retention-test.php` without WordPress. For the deletion integration suite, create an empty disposable loopback MariaDB database named `cfdb7_retention_test` and run `CFDB7_TEST_MARIADB_PORT=<port> php tests/cleanup-sql-test.php`. Never point the fixture at a production database.


## License

GPL-2.0-or-later. Do not include site settings, credentials, backups, or form submissions in issues or patches.

### フォームの選択と保留

管理画面には公開済みの Contact Form 7 フォームをすべて表示します。サイト固有ポリシーで未承認のフォームも選んで保存できますが、保留として表示され、自動削除の対象にはなりません。ポリシー変更だけで保留が解除されることはなく、管理者がフォームを確認して再保存する必要があります。バックアップの対象範囲は変わりません。

The admin defaults to **Do not delete (stopped)**. When scheduled cleanup is selected, enter a whole number from 1 to 36,500 days. The stopped state is stored as 0 internally; 0 is never an immediate-deletion setting. Existing 3-day settings are retained. The save form requires acknowledgement for a positive retention change when an eligible form is selected. A cleanup skips its batch if the retention changed before it acquired the lock.
