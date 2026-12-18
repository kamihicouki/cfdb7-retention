<?php
// Synthetic rows only; requires an empty, disposable MariaDB database on loopback.
$port = getenv('CFDB7_TEST_MARIADB_PORT');
if (PHP_SAPI !== 'cli' || !preg_match('/\A[0-9]{5}\z/D', $port ?: '')) {
    throw new RuntimeException('Set the disposable loopback MariaDB port.');
}
$conn = new PDO("mysql:host=127.0.0.1;port=$port;dbname=cfdb7_retention_test;charset=utf8mb4", 'root', '',
    array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
if ($conn->query('SHOW TABLES')->fetchColumn() !== false) { throw new RuntimeException('Database is not empty.'); }
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
define('HOUR_IN_SECONDS', 3600);
define('CFDB7_RETENTION_ENABLE_CLEANUP', true);
function add_action(...$args) {}
function register_deactivation_hook(...$args) {}
function cfdb7_before_send_mail() {}
function wp_cache_delete(...$args) {}
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function apply_filters($key, $value) { return $value; }
function post_type_exists($type) { return $type === 'wpcf7_contact_form'; }
function get_posts($args) { return array(11,22); }
function wp_timezone() { return new DateTimeZone($GLOBALS['tz']); }
function wp_date($fmt, $stamp, $zone) { return (new DateTimeImmutable('@'.$stamp))->setTimezone($zone)->format($fmt); }
require dirname(__DIR__).'/cfdb7-retention.php';

final class FixtureDB {
    public $last_error = '';
    public $prefix = 'fixture_';
    private $conn;
    public function __construct($conn) { $this->conn = $conn; }
    public function prepare($sql, ...$args) {
        return preg_replace_callback('/%[sd]/', function ($key) use (&$args) {
            $value = array_shift($args);
            return $key[0] === '%d' ? (int) $value : $this->conn->quote($value);
        }, $sql);
    }
    public function get_results($sql, $unused) { return $this->conn->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
    public function get_var($sql) { return $this->conn->query($sql)->fetchColumn(); }
    public function query($sql) { return $this->conn->exec($sql); }
}
function check($condition, $label) {
    if (!$condition) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}
$wpdb = new FixtureDB($conn);
$tz = 'Asia/Tokyo';
$now = strtotime('2026-05-16T03:00:00Z');
$cutoff = CFDB7_Cleanup::cutoff($now, 3);
check($cutoff === '2026-05-13 12:00:00', 'local cutoff is exclusive');
$tz = 'America/New_York';
try { CFDB7_Cleanup::cutoff(strtotime('2026-11-04T06:30:00Z'), 3); $held = false; }
catch (RuntimeException $e) { $held = $e->getMessage() === 'CLOCK_TRANSITION'; }
check($held, 'clock transition holds rows instead of choosing an ambiguous time');
check(CFDB7_Cleanup::cutoff(strtotime('2026-12-10T12:00:00Z'), 30) === '2026-11-10 07:00:00', 'long periods work when cutoff is unambiguous');
$tz = 'Asia/Tokyo';
$conn->exec('CREATE TABLE fixture_db7_forms (form_id BIGINT PRIMARY KEY, form_post_id BIGINT, form_date DATETIME, form_value LONGTEXT) ENGINE=InnoDB');
$insert = $conn->prepare('INSERT INTO fixture_db7_forms VALUES (?,?,?,?)');
for ($id=1; $id<=102; $id++) { $insert->execute(array($id,11,'2026-05-13 11:59:59',serialize(array('test'=>'sample')))); }
$insert->execute(array(103,22,'2026-05-13 11:59:59','fixture'));
$insert->execute(array(104,11,'2026-05-13 11:59:59','imagecfdb7_file'));
$insert->execute(array(105,11,$cutoff,'fixture'));
$options = array(CFDB7_Retention::OPTION=>0, CFDB7_Retention::FORM_OPTION=>array(11));
check(CFDB7_Cleanup::delete_batch($wpdb, $cutoff, 3) === 0, 'server opt-in alone does not delete');
$options[CFDB7_Retention::OPTION] = 14;
check(CFDB7_Cleanup::delete_batch($wpdb, $cutoff, 3) === 0, 'stale cutoff cannot delete after retention changes');
$options[CFDB7_Retention::OPTION] = 3;
$report = CFDB7_Cleanup::preview($wpdb, $cutoff);
check($report['selectedFormIds'] === array(11) && (int) $report['forms'][0]['eligible'] === 102, 'read-only preview counts only selected eligible rows');
check(CFDB7_Cleanup::delete_batch($wpdb, $cutoff, 3) === 100, 'enforces the per-run batch limit');
$options[CFDB7_Retention::FORM_OPTION] = array();
check(CFDB7_Cleanup::delete_batch($wpdb, $cutoff, 3) === 0, 'empty selection pauses cleanup');
$options[CFDB7_Retention::FORM_OPTION] = array(11);
check(CFDB7_Cleanup::delete_batch($wpdb, $cutoff, 3) === 2
    && array_map('intval', $conn->query('SELECT form_id FROM fixture_db7_forms ORDER BY form_id')->fetchAll(PDO::FETCH_COLUMN)) === array(103,104,105),
    'other form, attachment and exact cutoff remain untouched');
