<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('ABSPATH', __DIR__.'/');
function add_action(...$args) {} function register_deactivation_hook(...$args) {}
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, ...$args) { $GLOBALS['options'][$key] = $value; }
function post_type_exists($type) { return $type === 'wpcf7_contact_form' && $GLOBALS['forms_available']; }
function get_posts($args) { return array(11, 22); }
function current_user_can($cap) { return $cap === 'manage_options' && $GLOBALS['admin']; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return esc_html($text); }
function esc_url($text) { return esc_html($text); }
function settings_errors() {}
function settings_fields($group) {}
function submit_button(...$args) {}
function admin_url($path) { return 'https://test.invalid/wp-admin/'.$path; }
function wp_nonce_field($action) { echo '<input name="_wpnonce" value="fixture">'; }
function checked($actual, $expected, $echo) { return $actual === $expected ? ' checked="checked"' : ''; }
function get_post($id) { return (object) array('post_type'=>'wpcf7_contact_form','post_title'=>'宅配 <'.$id.'>'); }
function check_admin_referer($action) { if (($GLOBALS['nonce'] ?? false) !== true) { throw new RuntimeException('nonce'); } }
function wp_die($message, $title, $args) { throw new RuntimeException($message, $args['response']); }
function wp_safe_redirect($url) { throw new RuntimeException('redirect', 302); }
function add_query_arg($key, $value, $url) { return $url.'&'.$key.'='.$value; }
function add_settings_error(...$args) { $GLOBALS['invalid'] = true; }
function apply_filters($key, $value) { return $key === 'cfdb7_retention_policy' ? ($GLOBALS['fixture_policy'] ?? $value) : $value; }
function current_datetime() { return new DateTimeImmutable('2026-11-01 12:00:00', new DateTimeZone('Asia/Tokyo')); }
function current_time($format) { return '2026-11-01 12:00:00'; }
function cfdb7_before_send_mail() {}
function wp_cache_delete(...$args) {}
function wp_salt($scheme) { return 'test-only-secret'; }
define('ARRAY_A', 'ARRAY_A');
class TestDB {
    public $prefix = 'wp_'; public $last_error = ''; public $deletes = 0; public $lock = 1; public $rows = array();
    function prepare($sql, ...$args) { return $sql; }
    function get_var($sql) { return $this->lock; }
    function get_results(...$args) { return $this->rows; }
    function query($sql) { $this->deletes++; return 1; }
}
require dirname(__DIR__).'/cfdb7-retention.php';
function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } echo "PASS $message\n"; }
$options = array('home'=>'https://test.invalid'); $wpdb = new TestDB();
foreach (array(0, '', -1, '1.5', 'abc', array(1), 36501) as $days) {
    $options[CFDB7_Retention::OPTION] = $days; CFDB7_Retention::run();
}
check($wpdb->deletes === 0, 'disabled and invalid retention never delete');
$options[CFDB7_Retention::OPTION] = 3; CFDB7_Retention::run();
check($wpdb->deletes === 0, 'three days alone never enables retention');
check(CFDB7_Retention::retention_days() === 3, 'existing setting 3 stays valid');
$row = array('form_id'=>'1','form_post_id'=>'2','form_value'=>base64_encode(serialize(array('test'=>array("日本語", "a\0b")))),'form_date'=>'2025-01-01 00:00:00');
function stream_for($row, $footer = true, $site = 'https://test.invalid') {
    $f = tmpfile();
    $text = json_encode(array('format'=>'cfdb7-backup','version'=>2,'site'=>$site,'table'=>'wp_db7_forms'))."\n".json_encode($row)."\n";
    fwrite($f, $text);
    if ($footer) { fwrite($f, json_encode(array('count'=>1,'sha256'=>hash_hmac('sha256',$text,wp_salt('auth'))))."\n"); }
    rewind($f); return $f;
}
$f = stream_for($row); $rows = iterator_to_array(CFDB7_Backup::rows($f,'wp_db7_forms')); fclose($f);
check($rows[0]['form_value'] === base64_decode($row['form_value']), 'serialized values preserve bytes');
foreach (array('truncated','other-site','duplicate','checksum') as $case) {
    $bad = $row;
    $f=stream_for($bad, $case!=='truncated', $case==='other-site'?'https://other.invalid':'https://test.invalid');
    if ($case==='duplicate') { fseek($f,0,SEEK_END); fwrite($f,json_encode($row)."\n"); }
    if ($case==='checksum') { fseek($f,-6,SEEK_END); fwrite($f,'ffff'); }
    $rejected=false;
    try { iterator_to_array(CFDB7_Backup::rows($f,'wp_db7_forms')); } catch (RuntimeException $e) { $rejected=true; }
    fclose($f); check($rejected, $case.' rejected');
}

foreach (array('a:1:{broken', 'O:8:"stdClass":0:{}') as $legacy) {
    $old=$row; $old['form_value']=base64_encode($legacy);
    $f=stream_for($old);$decoded=iterator_to_array(CFDB7_Backup::rows($f,'wp_db7_forms'));fclose($f);
    check($decoded[0]['form_value']===$legacy,'signed legacy bytes preserved without deserialization');
}

$admin = true;
$nonce = true;
$forms_available = true;
check(CFDB7_Retention::selected_forms() === array(), 'missing scope never authorizes cleanup');
final class FixtureOptInPolicy {
    public static function supported_forms() { return array(11, 22); }
    public static function default_forms($supported) { throw new RuntimeException('Legacy default must not be called'); }
    public static function enabled() { return true; }
}
$fixture_policy = FixtureOptInPolicy::class;
$options[CFDB7_Retention::OPTION] = 3;
check(!CFDB7_Retention::enabled(), 'legacy policy cannot enable deletion without saved forms');
$options[CFDB7_Retention::FORM_OPTION] = array(22);
unset($options[CFDB7_Retention::OPTION]);
check(!CFDB7_Retention::enabled(), 'saved forms alone cannot enable deletion');
$options[CFDB7_Retention::OPTION] = true;
check(!CFDB7_Retention::enabled(), 'invalid stored retention cannot enable deletion');
$options[CFDB7_Retention::OPTION] = '3';
check(CFDB7_Retention::enabled() && CFDB7_Retention::selected_forms() === array(22), 'server opt-in and both saved settings enable only the selected form');
unset($fixture_policy, $options[CFDB7_Retention::FORM_OPTION], $options[CFDB7_Retention::OPTION]);
$_SERVER['REQUEST_METHOD'] = 'POST';
function save_forms_fixture($post, $code) {
    $_POST = $post + array('cleanup_mode'=>array_key_exists('retention_days', $post) && $post['retention_days'] !== '0' ? 'elapsed' : 'stop');
    try { CFDB7_Retention::save_forms(); }
    catch (RuntimeException $error) { return $error->getCode() === $code; }
    return false;
}
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('22')),302), 'save handler persists a supported subset');
check(CFDB7_Retention::selected_forms() === array(22), 'settings read-back preserves only the selected form');
ob_start(); CFDB7_Retention::page(); $html=ob_get_clean();
check(strpos($html,'value="22" checked="checked"') !== false
    && strpos($html,'value="11" checked="checked"') === false
    && strpos($html,'宅配 &lt;22&gt;') !== false, 'admin screen renders correct checks and escapes titles');
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('99')),400)
    && CFDB7_Retention::selected_forms() === array(22), 'unapproved form is rejected without changing saved selection');
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('11 OR 1=1')),400), 'malformed ID is rejected');
$nonce=false;
check(save_forms_fixture(array('forms_present'=>'1'),0), 'missing nonce does not change selection');
$nonce=true;
$admin=false;
check(save_forms_fixture(array('forms_present'=>'1'),403), 'non-admin cannot save');
$admin=true;
$wpdb->lock=0;
check(save_forms_fixture(array('forms_present'=>'1'),409)
    && CFDB7_Retention::selected_forms() === array(22), 'concurrent cleanup or restore blocks saving');
$wpdb->lock=1;
check(save_forms_fixture(array('forms_present'=>'1'),302)
    && CFDB7_Retention::selected_forms() === array(), 'empty selection saves and never falls back to legacy');
$options[CFDB7_Retention::FORM_OPTION] = array(99);
check(CFDB7_Retention::selected_forms() === array(), 'malformed stored scope stops deletion');
$forms_available = false;
unset($options[CFDB7_Retention::FORM_OPTION]);
check(CFDB7_Retention::selected_forms() === array(), 'missing Contact Form 7 post type stops deletion');

$forms_available = true;
$fixture_policy = FixtureLimitedPolicy::class;
final class FixtureLimitedPolicy {
    public static $ids = array(11);
    public static function supported_forms() { return self::$ids; }
    public static function enabled() { return true; }
    public static function description() { return ''; }
}
$options[CFDB7_Retention::OPTION] = 3;
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('22')),302), 'unsupported existing form can be explicitly saved');
check(!CFDB7_Retention::enabled() && CFDB7_Retention::selected_forms() === array(), 'held-only selection cannot activate cleanup');
ob_start(); CFDB7_Retention::page(); $html=ob_get_clean();
check(strpos($html,'value="22" checked="checked"') !== false
    && strpos($html,'保留') !== false && strpos($html,'disabled') === false, 'held form is checked, editable and visibly explained');
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('11','22')),302)
    && CFDB7_Retention::selected_forms() === array(11), 'mixed selection does not expand the deletion scope');
FixtureLimitedPolicy::$ids = array(11,22);
check(CFDB7_Retention::selected_forms() === array(11), 'allowlist change does not automatically promote a held choice');
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('11','22')),302)
    && CFDB7_Retention::selected_forms() === array(11,22), 'administrator can explicitly resave after approval');
check(save_forms_fixture(array('forms_present'=>'1'),302)
    && !CFDB7_Retention::enabled(), 'clear-all disables cleanup after mixed selections');

$fixture_policy = FixtureLimitedPolicy::class;
FixtureLimitedPolicy::$ids = array(11);
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('11'),'retention_days'=>'14'),400)
    && CFDB7_Retention::retention_days() === 0, 'positive retention for eligible forms requires confirmation');
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('11','22'),'retention_days'=>'14','confirm_cleanup'=>'1'),302)
    && CFDB7_Retention::retention_days() === 14
    && CFDB7_Retention::selected_forms() === array(11), 'confirmed 14 days saves without allowing held rows');
foreach (array('', '-1', '1.5', '1e3', '36501', true, array('14')) as $bad_days) {
    check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('11'),'retention_days'=>$bad_days,'confirm_cleanup'=>'1'),400)
        && CFDB7_Retention::retention_days() === 14, 'invalid input leaves saved period and scope unchanged');
}
check(CFDB7_Retention::cutoff_epoch(2000000000, 14) === 1998790400, 'custom cutoff uses exact elapsed days');
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('11'),'retention_days'=>'0'),302)
    && !CFDB7_Retention::enabled(), 'explicit zero disables without requiring confirmation');

check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('11'),'cleanup_mode'=>'elapsed','retention_days'=>'0','confirm_cleanup'=>'1'),400)
    && CFDB7_Retention::retention_days() === 0, 'zero cannot be used to opt in to cleanup');
check(save_forms_fixture(array('forms_present'=>'1','form_ids'=>array('11'),'cleanup_mode'=>'stop','retention_days'=>'14'),302)
    && !CFDB7_Retention::enabled(), 'explicit stop overrides a stale days field');
