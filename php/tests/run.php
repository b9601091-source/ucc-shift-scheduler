<?php
/* 後端測試（PHP 版）：php php/tests/run.php（最後一行印「通過 N／失敗 N」，有失敗時 exit 1）
 * 每個測試環境＝系統暫存資料夾下一個全新 SQLite，結束時清掉。 */
define('UCC', 1);
error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ucc_test_error.log');   // 入口亂碼票會 error_log；不寫到 stderr（PowerShell 5.1 部署腳本會把 stderr 當錯誤中止）
$LIB = dirname(__DIR__) . '/ucc/lib';
$GLOBALS['UCC_SSO_NO_FILE'] = 1;   // 測試不讀真實的 lib/sso_keys.php（正式金鑰裝好後「沒金鑰」案例才不會假失敗）
require $LIB . '/' . (is_file($LIB . '/config.php') ? 'config' : 'config.example') . '.php';
foreach (['core', 'auth', 'sched', 'admin', 'sso', 'portal'] as $f) require $LIB . '/' . $f . '.php';
date_default_timezone_set(CFG()['TZ']);
set_error_handler(function ($no, $str, $file, $line) {
  if (!(error_reporting() & $no)) return false;
  if ($no === E_DEPRECATED || $no === E_USER_DEPRECATED || $no === E_NOTICE) return true;
  throw new ErrorException($str, 0, $no, $file, $line);
});
$PASS = 0; $FAILS = 0;
$GLOBALS['UCC_OPEN_DAY_BATCHES'] = [];   // 一般測試不套用年度開設表；開設表另有一段測試
function j_($v) { $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR); return strlen($s) > 900 ? substr($s, 0, 900) . '…' : $s; }
function ok($cond, $label, $extra = null) { global $PASS, $FAILS; if ($cond) { $PASS++; return; } $FAILS++; echo '✗ ' . $label . (func_num_args() >= 3 ? '  → ' . j_($extra) : '') . "\n"; }
class Env {
  public $dir, $today; public static $all = [];
  function __construct($today) { $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ucc_test_' . getmypid() . '_' . count(self::$all) . '_' . bin2hex(random_bytes(3)); mkdir($this->dir, 0755, true); $this->today = $today; self::$all[] = $this; }
  function use_() { $GLOBALS['UCC_DATA_DIR'] = $this->dir; $GLOBALS['UCC_TODAY'] = $this->today; db_(); return $this; }
  /** 回傳值經與 api.php 相同的 JSON 編碼再解回：斷言看到的就是前端收到的 */
  function __call($fn, $args) { $this->use_(); $out = call_user_func_array($fn, $args); return json_decode(json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), true); }
}
function env($today = '2026-09-08') { $C = new Env($today); $C->ensureSetup_(); return $C; }
/** 依 Apps Script 版 exportAll 的格式造一份匯出資料 */
function gasExport($names, $months, $fills = [], $props = []) {
  $ms = [];
  foreach ($months as $mn) {
    $info = decodeMonth_($mn); $y = $info['y']; $m = $info['m'];
    $nd = (int)(new DateTimeImmutable(isoOf_($y, $m, 1)))->format('t');
    $days = [];
    // 模擬格線含前後月補位（匯入應略過非當月）
    $days[] = ['iso' => isoAdd_(isoOf_($y, $m, 1), -1), 'inMonth' => false, 'amClosed' => true, 'pmClosed' => true, 'am' => null, 'pm' => null];
    for ($d = 1; $d <= $nd; $d++) {
      $iso = isoOf_($y, $m, $d); $open = dow_($iso) === 0;
      $day = ['iso' => $iso, 'inMonth' => true, 'amClosed' => !$open, 'pmClosed' => !$open, 'am' => $open ? '' : null, 'pm' => $open ? '' : null];
      foreach ($fills as $f) if ($f[0] === $iso) $day[$f[1]] = $f[2];
      $days[] = $day;
    }
    $order = []; foreach (array_values($names) as $i => $n) $order[] = ['seq' => chr(65 + $i), 'name' => $n, 'done' => false];
    $ms[] = ['name' => $mn, 'days' => $days, 'order' => $order, 'notes' => $mn === $months[0] ? "1. 測試注意事項\n2. 第二行" : ''];
  }
  return ['format' => 'ucc-export-1', 'months' => $ms, 'openDays' => [['iso' => '2026-10-10', 'open' => '是', 'note' => '國慶日'], ['iso' => '2026-10-24', 'open' => '否', 'note' => '光復節']],
    'props' => $props, 'log' => [['ts' => '2026-09-01 10:00:00', 'action' => '登入', 'name' => '王小明']]];
}
$NAMES = ['王小明', '陳小美', '林小華'];
function NAMES_ALL_() { global $NAMES; return array_values(array_unique(array_merge($NAMES, CFG()['ADMIN_NAMES'], CFG()['SETUP_ROSTER']))); }

/* ================= 1. 空資料庫＋SETUP_ROSTER ================= */
echo "=== 空資料庫\n";
$E = env('2026-09-08');
$b = $E->apiGetBootstrap([]);
ok($b['months'] === [] && count($b['roster']) === 1 && $b['roster'][0]['label'] === 'Ｚ．會務人員', '沒有月份時只有會務帳號', $b['roster']);
ok(isset($b['ui']['pilotNote']) && $b['ui']['appVersion'] === APP_VERSION && count($b['ui']['changelog']) >= 1, 'bootstrap 帶 ui／版次／更新紀錄');
$t = $E->apiLogin(['seq' => 'Z', 'pw' => '0000']);
ok($t['ok'] && $t['readOnly'] === true, '會務人員可登入');

/* ================= 2. 整批搬移（Apps Script 格式） ================= */
echo "=== 整批搬移\n";
$secret = 'abc123secret';
$hashB = hash('sha256', $secret . '|陳小美|5678');
$exp = gasExport($NAMES, ['115/09', '115/10'], [['2026-10-04', 'pm', '林小華'], ['2026-09-06', 'am', '王小明']],
  ['AUTH_SECRET' => $secret, 'pw_陳小美' => $hashB, 'perm_會務人員' => '["lock","roster"]', 'LOCK' => '', 'UI_OVERRIDE' => '{"titleMobile":"藥師 搬移測試"}']);
$r = $E->apiImportAll(['token' => 'x', 'data' => $exp]);
ok(!$r['ok'] && !empty($r['needLogin']), '未登入不能匯入');
$r = $E->apiImportAll(['token' => $t['token'], 'data' => $exp]);
ok($r['ok'] && $r['counts']['months'] === 2 && $r['counts']['slots'] === 122 && $r['counts']['roster'] === 6 && $r['counts']['users'] === 2 && $r['counts']['openDays'] === 2 && $r['counts']['log'] === 1, '匯入計數（30+31 天×2 班、非當月補位被略過）', $r);
$b = $E->apiGetBootstrap([]);
ok(array_map(function ($m) { return $m['name']; }, $b['months']) === ['115/10', '115/09'] && $b['defaultMonth'] === '115/10', '月份新→舊、預設次月', $b['months']);
ok(array_map(function ($r) { return $r['label']; }, $b['roster']) === ['Ａ．王○明', 'Ｂ．陳○美', 'Ｃ．林○華', 'Ｚ．會務人員'], '登入下拉遮罩', $b['roster']);
ok($b['ui']['titleMobile'] === '藥師 搬移測試', 'UI_OVERRIDE 一併搬來');
ok($E->apiLogin(['seq' => 'B', 'pw' => '5678'])['ok'] === true && $E->apiLogin(['seq' => 'B', 'pw' => '0000'])['ok'] === false, '搬移後原密碼可登入、預設密碼不行（同 secret 同公式）');
$r2 = $E->apiImportAll(['token' => $t['token'], 'data' => $exp]);
ok(!$r2['ok'] && !empty($r2['needLogin']), '匯入後 secret 換了 → 舊 token 失效要重新登入');
$tZ = $E->apiLogin(['seq' => 'Z', 'pw' => '0000']);   // Z 密碼未搬（沒有 pw_會務人員）→ 仍 0000
ok($tZ['ok'], 'Z 仍用預設密碼');
$r2 = $E->apiImportAll(['token' => $tZ['token'], 'data' => $exp]);
ok(!$r2['ok'] && strpos($r2['msg'], '已有月份') !== false, '已有資料不帶 replace 會擋', $r2);

/* ================= 3. 月份資料 ================= */
echo "=== 月份資料\n";
$tA = $E->apiLogin(['seq' => 'A', 'pw' => '0000']); $tB = $E->apiLogin(['seq' => 'B', 'pw' => '5678']);
$m10 = $E->apiGetMonth(['token' => $tA['token'], 'month' => '115/10']);
ok(count($m10['days']) === 35 && count(array_filter($m10['days'], function ($d) { return $d['inMonth']; })) === 31, '115/10 格線 5 週、31 天', count($m10['days']));
ok(count(array_filter($m10['days'], function ($d) { return $d['open']; })) === 4, '週日 4 天開放');
$d4 = null; foreach ($m10['days'] as $d) if ($d['iso'] === '2026-10-04') $d4 = $d;
ok($d4 && $d4['pm'] === '林小華' && $d4['am'] === '' && $d4['longHoliday'] === false, '10/4 晚班林小華', $d4);
ok($m10['days'][0]['inMonth'] === false && $m10['days'][0]['open'] === false && $m10['days'][0]['am'] === null, '補位日不開放');
ok($m10['prevMonths'] === ['9月'] && $m10['prevCounts'] === ['王小明' => 1], '前月班數', [$m10['prevMonths'], $m10['prevCounts']]);
ok($m10['viewer']['canAdmin'] === false && $m10['viewer']['defaultPw'] === '0000', 'A 無後臺');
$mB = $E->apiGetMonth(['token' => $tB['token'], 'month' => '115/10']);
ok($mB['viewer']['isSuper'] === false && $mB['viewer']['canAdmin'] === false, 'B 不是超管（超管＝會務人員）');
$mZ = $E->apiGetMonth(['token' => $tZ['token'], 'month' => '115/10']);
ok($mZ['viewer']['isSuper'] === true && $mZ['viewer']['perms']['grant'] === true && $mZ['viewer']['perms']['brand'] === true, 'Z 是超管、全權限');
ok($m10['notes'] === "1. 測試注意事項\n2. 第二行" || $E->apiGetMonth(['token' => $tA['token'], 'month' => '115/09'])['notes'] === "1. 測試注意事項\n2. 第二行", '注意事項搬來');

/* ================= 4. 填班／取消／交棒 ================= */
echo "=== 填班\n";
$r = $E->apiSubmitShift(['token' => $tA['token'], 'month' => '115/10', 'iso' => '2026-10-11', 'shift' => 'am', 'name' => '王小明']);
ok($r['ok'] && $r['data']['days'][0]['iso'] !== '', 'A 填 10/11 早班');
$r = $E->apiSubmitShift(['token' => $tB['token'], 'month' => '115/10', 'iso' => '2026-10-11', 'shift' => 'am', 'name' => '陳小美']);
ok(!$r['ok'] && strpos($r['msg'], '慢了一步') !== false, '搶同一格被擋', $r['msg']);
$r = $E->apiSubmitShift(['token' => $tA['token'], 'month' => '115/10', 'iso' => '2026-10-12', 'shift' => 'am', 'name' => '王小明']);
ok(!$r['ok'] && strpos($r['msg'], '不開放') !== false, '不開放日被擋');
$r = $E->apiSubmitShift(['token' => $tZ['token'], 'month' => '115/10', 'iso' => '2026-10-18', 'shift' => 'am', 'name' => '會務人員']);
ok(!$r['ok'] && strpos($r['msg'], '不參與排班') !== false, '會務人員不能填自己');
$r = $E->apiSubmitShift(['token' => $tZ['token'], 'month' => '115/10', 'iso' => '2026-10-18', 'shift' => 'am', 'name' => '陳小美']);
ok($r['ok'], '超管（會務）可代填藥師');
$r = $E->apiCancelShift(['token' => $tZ['token'], 'month' => '115/10', 'iso' => '2026-10-18', 'shift' => 'am']);
ok($r['ok'], '超管（會務）可取消代填的班');
$r = $E->apiCancelShift(['token' => $tB['token'], 'month' => '115/10', 'iso' => '2026-10-11', 'shift' => 'am']);
ok(!$r['ok'] && strpos($r['msg'], '只有本人') !== false, 'B 不能取消 A 的班');
$r = $E->apiCancelShift(['token' => $tZ['token'], 'month' => '115/10', 'iso' => '2026-10-11', 'shift' => 'am']);
ok($r['ok'], '超管可取消他人的班');
$r = $E->apiSetDone(['token' => $tA['token'], 'month' => '115/10', 'name' => '王小明', 'done' => true]);
ok($r['ok'] && $r['data']['order'][0]['done'] === true, 'A 交棒');
$r = $E->apiSetDone(['token' => $tA['token'], 'month' => '115/10', 'name' => '陳小美', 'done' => true]);
ok(!$r['ok'], 'A 不能替 B 交棒');
$r = $E->apiAdminSkip(['token' => $tZ['token'], 'month' => '115/10', 'name' => '陳小美']);
ok($r['ok'] && $r['data']['order'][1]['done'] === true, '超管標記 B 逾期');

/* ================= 5. 鎖定 ================= */
echo "=== 鎖定\n";
ok(!$E->apiSetLock(['token' => $tA['token'], 'month' => '115/10'])['ok'], 'A 不能鎖');
$r = $E->apiSetLock(['token' => $tZ['token'], 'month' => '115/10']);
ok($r['ok'] && $r['lock']['locked'] && $r['lock']['until'] === '2026-10-01', '鎖 115/10 到 10/1');
$r = $E->apiSubmitShift(['token' => $tA['token'], 'month' => '115/10', 'iso' => '2026-10-18', 'shift' => 'am', 'name' => '王小明']);
ok(!$r['ok'] && strpos($r['msg'], '鎖定') !== false, '鎖定期間 A 不能填');
$b = $E->apiGetBootstrap([]);
ok($b['defaultMonth'] === '115/09' && $b['lock']['locked'], '鎖定期間預設開當月');
ok($E->apiClearLock(['token' => $tZ['token']])['ok'] && !$E->apiGetBootstrap([])['lock']['locked'], '解鎖');
$E->today = '2026-10-01';   // 同一個資料庫、換「今天」
$E->apiSetLock(['token' => $tZ['token'], 'month' => '115/10']);
ok(!$E->apiSetLock(['token' => $tZ['token'], 'month' => '115/10'])['ok'], '到期月份鎖了沒作用');
$E->today = '2026-09-08';

/* ================= 6. 開放日、注意事項 ================= */
echo "=== 開放日與注意事項\n";
$r = $E->apiSetSlotOpen(['token' => $tZ['token'], 'month' => '115/10', 'iso' => '2026-10-10', 'shift' => 'am', 'open' => true]);
ok($r['ok'], '開放 10/10 早班');
$d10 = null; foreach ($r['data']['days'] as $d) if ($d['iso'] === '2026-10-10') $d10 = $d;
ok($d10['open'] && !$d10['amClosed'] && $d10['pmClosed'], '半開放：早班開、晚班仍 X', $d10);
$r = $E->apiSetSlotOpen(['token' => $tZ['token'], 'month' => '115/10', 'iso' => '2026-10-04', 'shift' => 'pm', 'open' => false]);
ok(!$r['ok'] && strpos($r['msg'], '林小華') !== false, '有人填班的格子不能關');
$r = $E->apiSaveNotes(['token' => $tZ['token'], 'month' => '115/10', 'notes' => "甲\r\n乙\n\n丙"]);
ok($r['ok'] && $r['data']['notes'] === "甲\n乙\n丙", '注意事項去空行', $r['data']['notes']);
ok(!$E->apiSaveNotes(['token' => $tA['token'], 'month' => '115/10', 'notes' => 'x'])['ok'], 'A 不能改注意事項');

/* ================= 7. 權限授權 ================= */
echo "=== 權限授權\n";
$r = $E->apiSetPerms(['token' => $tZ['token'], 'name' => '陳小美', 'perms' => ['notes', 'bogus']]);
ok($r['ok'] && strpos($r['msg'], '編輯注意事項') !== false, '超管授權 B notes');
ok($E->apiSaveNotes(['token' => $tB['token'], 'month' => '115/10', 'notes' => 'ok'])['ok'], 'B 授權後可改注意事項');
ok(!$E->apiSetLock(['token' => $tB['token'], 'month' => '115/10'])['ok'], 'B 仍不能鎖');
$au = $E->apiAdminUsers(['token' => $tZ['token']]);
ok($au['isSuper'] && count($au['keys']) === 9 && count($au['rows']) === 4, '名單與 9 個鍵');
$au2 = $E->apiAdminUsers(['token' => $tA['token']]);
ok(!$au2['ok'], 'A 不能看名單');
ok(!$E->apiSetPerms(['token' => $tB['token'], 'name' => '王小明', 'perms' => ['lock']])['ok'], 'B 不能授權');

/* ================= 8. 增減排班人員 ================= */
echo "=== 增減排班人員\n";
$r = $E->apiRosterAdd(['token' => $tZ['token'], 'name' => '黃小婷']);
ok($r['ok'] && $r['seq'] === 'D', '加入黃小婷 D', $r);
$o = $E->apiGetMonth(['token' => $tA['token'], 'month' => '115/10'])['order'];
ok(count($o) === 4 && $o[3]['name'] === '黃小婷' && $o[3]['done'] === false, '115/10 順位 4 人');
ok(count($E->apiGetMonth(['token' => $tA['token'], 'month' => '115/09'])['order']) === 4, '115/09（本月）也加了');
ok($E->apiLogin(['seq' => 'D', 'pw' => '0000'])['ok'], '新人可登入');
$r = $E->apiRosterRemove(['token' => $tZ['token'], 'name' => '林小華']);
ok(!$r['ok'] && strpos($r['msg'], '115年10月') !== false, '林小華有班 → 擋', $r['msg']);
$E->apiCancelShift(['token' => $tZ['token'], 'month' => '115/10', 'iso' => '2026-10-04', 'shift' => 'pm']);
$r = $E->apiRosterRemove(['token' => $tZ['token'], 'name' => '林小華']);
ok($r['ok'], '取消班後可移除');
$o = $E->apiGetMonth(['token' => $tA['token'], 'month' => '115/10'])['order'];
ok(array_map(function ($x) { return $x['seq'] . $x['name']; }, $o) === ['A王小明', 'B陳小美', 'D黃小婷'], '順位重排 A,B,D', $o);
ok(!$E->apiRosterRemove(['token' => $tZ['token'], 'name' => '會務人員'])['ok'], '會務帳號不能移除');
$r = $E->apiRosterAdd(['token' => $tZ['token'], 'name' => '林小華']);
ok($r['ok'] && $r['seq'] === 'C', '再加回 → 重用 C');

/* ================= 9. 建立月份 ================= */
echo "=== 建立月份\n";
$r = $E->apiCreateNextMonth(['token' => $tZ['token']]);
ok($r['ok'] && $r['month'] === '115/11' && $r['data']['name'] === '115/11', '建立 115/11', $r['month'] ?? $r);
$o = $r['data']['order'];
ok(array_map(function ($x) { return $x['seq'] . $x['name']; }, $o) === ['B陳小美', 'D黃小婷', 'C林小華', 'A王小明'] && !array_filter($o, function ($x) { return $x['done']; }), '順位左移、完成歸零', $o);
$open11 = array_filter($r['data']['days'], function ($d) { return $d['open']; });
ok(count($open11) === 5, '115/11 週日 5 天（11/1、8、15、22、29）', count($open11));
$r = $E->apiCreateMonthsThrough(['token' => $tZ['token'], 'roc' => 116, 'month' => 2]);
ok($r['ok'] && $r['made'] === ['115/12', '116/01', '116/02'], '一路建到 116/2', $r);
$m2 = $E->apiGetMonth(['token' => $tA['token'], 'month' => '116/02']);
ok($m2['year'] === 2027 && $m2['month'] === 2 && count(array_filter($m2['days'], function ($d) { return $d['inMonth']; })) === 28, '116/02 ＝ 2027 年 2 月 28 天');
ok($E->apiGetBootstrap([])['months'][0]['name'] === '116/02', '最新月份排最前');

/* ================= 10. 頁首頁尾文字、密碼 ================= */
echo "=== 頁首頁尾與密碼\n";
$u = $E->apiGetUiSettings(['token' => $tZ['token']]);
ok($u['ok'] && count($u['keys']) === 8 && $u['values']['titleMobile'] === '藥師 搬移測試' && $u['overridden'] === ['titleMobile'], '讀到覆蓋值');
$u = $E->apiSaveUiSettings(['token' => $tZ['token'], 'values' => ['__reset' => true]]);
ok($u['ok'] && $u['ui']['titleMobile'] === CFG()['UI']['titleMobile'], '還原');
$u = $E->apiSaveUiSettings(['token' => $tZ['token'], 'values' => ['titleDesktop' => '<b>x</b> 新標題']]);
ok($u['ui']['titleDesktop'] === 'bx/b 新標題', '去尖括號', $u['ui']['titleDesktop']);
$r = $E->apiChangePassword(['token' => $tA['token'], 'oldPw' => '0000', 'newPw' => '1234']);
ok($r['ok'] && $E->apiLogin(['seq' => 'A', 'pw' => '1234'])['ok'] && !$E->apiLogin(['seq' => 'A', 'pw' => '0000'])['ok'], 'A 改密碼');
for ($i = 0; $i < 10; $i++) $E->apiLogin(['seq' => 'A', 'pw' => '9999']);
$r = $E->apiLogin(['seq' => 'A', 'pw' => '1234']);
ok(!$r['ok'] && strpos($r['msg'], '鎖定') !== false, '連錯 10 次鎖定，正確密碼也不放行', $r['msg']);
ok($E->apiAdminResetPw(['token' => $tZ['token'], 'name' => '王小明'])['ok'] && $E->apiLogin(['seq' => 'A', 'pw' => '0000'])['ok'], '重設密碼並解鎖');
$st = $E->apiAdminPwStatus(['token' => $tZ['token']]);
ok($st['ok'] && count($st['rows']) === 5, '密碼狀態 5 人');

/* ================= 11. 匯出 ================= */
echo "=== 匯出\n";
$x = $E->apiExportXlsx(['token' => $tA['token'], 'month' => '115/10']);
ok($x['ok'] && substr(base64_decode($x['base64']), 0, 2) === 'PK' && strpos($x['filename'], '.xlsx') !== false, 'xlsx 是 zip', $x['filename'] ?? $x);
$bin = base64_decode($x['base64']);
ok(substr_count($bin, '>林小華<') === 1 && strpos($bin, '排序') !== false && strpos($bin, '10/4') !== false, 'xlsx 內容（林小華只在順位欄出現一次、有順位標題與日期）', substr_count($bin, '>林小華<'));
$xa = $E->apiExportXlsx(['token' => $tA['token'], 'month' => 'all']);
ok($xa['ok'] && substr_count(base64_decode($xa['base64']), 'worksheets/sheet') >= 6, '全部月份多張工作表');
$ex = $E->apiExportAll(['token' => $tZ['token']]);
ok($ex['ok'] && count($ex['data']['months']) === 6 && isset($ex['data']['props']['AUTH_SECRET']) && isset($ex['data']['props']['pw_陳小美']), '備份 JSON 含 secret 與密碼雜湊');
ok(!$E->apiExportAll(['token' => $tA['token']])['ok'], 'A 不能備份');
// 匯出再匯入到新環境 → 一致
$F = env('2026-09-08');
$r = $F->apiImportAll(['token' => $F->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'], 'data' => $ex['data']]);
ok($r['ok'] && $r['counts']['months'] === 6, '本系統匯出可再匯入', $r);
ok($F->apiLogin(['seq' => 'B', 'pw' => '5678'])['ok'], '匯入後 B 密碼仍可登入');
$mF = $F->apiGetMonth(['token' => $F->apiLogin(['seq' => 'A', 'pw' => '0000'])['token'], 'month' => '115/10']);
$mE = $E->apiGetMonth(['token' => $E->apiLogin(['seq' => 'A', 'pw' => '0000'])['token'], 'month' => '115/10']);
ok($mF['days'] === $mE['days'] && $mF['order'] === $mE['order'] && $mF['notes'] === $mE['notes'], '匯出入前後月份資料一致');

/* ================= 12. 診斷 ================= */
$E->use_();
ok(strpos(diagText_(), 'APP_VERSION = ' . APP_VERSION) === 0 && strpos(smokeText_(), 'SMOKE OK') === 0, 'diag／smoke');
// 診斷頁管理金鑰：沒帶、帶錯都拒絕；有金鑰檔時帶對才通過
unset($_SERVER['HTTP_X_DIAG_KEY']); $_GET = [];
ok(diagKeyOk_() === false, 'diag 無金鑰拒絕');
$_GET = ['k' => 'wrong-key'];
ok(diagKeyOk_() === false, 'diag 金鑰錯誤拒絕');
$_GET = [];
$keyTxt = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'diag_key.txt';
if (is_file($keyTxt) && is_file(dirname(__DIR__) . '/ucc/lib/diag_key.php')) {
  $_SERVER['HTTP_X_DIAG_KEY'] = trim(file_get_contents($keyTxt));
  ok(diagKeyOk_() === true, 'diag 帶標頭金鑰通過');
  unset($_SERVER['HTTP_X_DIAG_KEY']);
}


/* ================= 13. 快速登入（LINE／Google，假的提供者） ================= */
echo "=== 快速登入\n";
$G = env('2026-11-05');
$G->apiImportAll(['token' => $G->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'], 'data' => gasExport($NAMES, ['115/11'], [], ['AUTH_SECRET' => 'ssosecret'])]);
$G->use_();
unset($GLOBALS['UCC_SSO_KEYS']);
$_SERVER['HTTPS'] = 'on'; $_SERVER['HTTP_HOST'] = 'www.example.org'; $_SERVER['SCRIPT_NAME'] = '/web/ucc/sso.php';
ok($G->apiGetBootstrap([])['sso'] === [], '沒金鑰 → bootstrap 不開放任何快速登入');
ok(strpos($G->ssoHandleStart_('line', ''), 'sso=error&m=off') !== false, '沒開通時 start 回錯誤');
$GLOBALS['UCC_SSO_KEYS'] = ['line_channel_id' => '1234567890', 'line_channel_secret' => 'secretLINE', 'google_client_id' => 'abc.apps.googleusercontent.com'];
// 重置 ssoKeys_ 的 static 快取：另開一個環境即可（static 在函式內，整個程序共用）→ 改用反射不可行，這裡直接重新 include 不可能；所以測試一開始就設定 keys 再第一次呼叫
$H = env('2026-11-05');
$tZ = $H->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$H->apiImportAll(['token' => $tZ, 'data' => gasExport($NAMES, ['115/11'], [], ['AUTH_SECRET' => 'ssosecret'])]);
$H->use_();
$tZ = $H->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$tA = $H->apiLogin(['seq' => 'A', 'pw' => '0000'])['token'];
ok($H->apiGetBootstrap([])['sso'] === ['line', 'google'], 'bootstrap 列出 line、google');
$u = $H->ssoHandleStart_('line', '');
ok(strpos($u, 'https://access.line.me/oauth2/v2.1/authorize?') === 0 && strpos($u, 'client_id=1234567890') !== false && strpos($u, rawurlencode('https://www.example.org/web/ucc/sso.php')) !== false, 'LINE 授權網址（回呼＝sso.php 不帶參數）', $u);
parse_str(parse_url($u, PHP_URL_QUERY), $q1);
$st1 = $q1['state'];
ok(preg_match('/^[0-9a-f]{32}$/', $st1) === 1 && jdec_(prop_('sso_' . $st1))['mode'] === 'login', 'state 已存、模式 login');
// 假的 LINE：token 端點回 id_token，verify 端點回 sub
$calls = [];
$GLOBALS['UCC_SSO_HTTP'] = function ($url, $post) use (&$calls) {
  $calls[] = [$url, $post];
  if (strpos($url, '/oauth2/v2.1/token') !== false) return [$post['code'] === 'GOODCODE' ? 200 : 400, jenc_(['id_token' => 'IDT', 'access_token' => 'AT'])];
  if (strpos($url, '/oauth2/v2.1/verify') !== false) return [200, jenc_(['sub' => 'Uline001', 'name' => '小明的LINE', 'nonce' => $post['nonce']])];
  if (strpos($url, 'tokeninfo') !== false) {
    $m = []; parse_str(parse_url($url, PHP_URL_QUERY), $m);
    $fake = jdec_(base64_decode($m['id_token']));   // 測試用：id_token 直接是 base64 的 JSON
    return [empty($fake) ? 400 : 200, jenc_($fake)];
  }
  return [404, ''];
};
// 未綁定就用 LINE 登入 → unbound
$r = $H->ssoHandleCallback_(['code' => 'GOODCODE', 'state' => $st1]);
ok(strpos($r, 'sso=unbound&p=line') !== false, '未綁定 → 回 unbound', $r);
ok(prop_('sso_' . $st1) === null, 'state 用過即刪');
ok(strpos($H->ssoHandleCallback_(['code' => 'GOODCODE', 'state' => $st1]), 'm=expired') !== false, '重放同一個 state → expired');
// 綁定：先登入拿票
$t = $H->apiSsoBindTicket(['token' => $tA, 'provider' => 'line']);
ok($t['ok'] && strpos($t['url'], 'sso.php?go=') === 0, 'A 拿到綁定票', $t);
$bad = $H->apiSsoBindTicket(['token' => $tZ, 'provider' => 'line']);
ok(!$bad['ok'] && strpos($bad['msg'], '超級管理者') !== false, '超管不能綁定');
$go = substr($t['url'], strlen('sso.php?go='));
$u2 = $H->ssoHandleStart_('', $go);
ok(strpos($u2, 'access.line.me') === 0 || strpos($u2, 'https://access.line.me') === 0, '票換成授權網址', $u2);
ok(strpos($H->ssoHandleStart_('', $go), 'm=expired') !== false, '票只能用一次');
parse_str(parse_url($u2, PHP_URL_QUERY), $q2);
$r = $H->ssoHandleCallback_(['code' => 'BADCODE', 'state' => $q2['state']]);
ok(strpos($r, 'm=verify') !== false, '換取失敗 → verify 錯誤', $r);
$u2 = $H->ssoHandleStart_('', substr($H->apiSsoBindTicket(['token' => $tA, 'provider' => 'line'])['url'], 11));
parse_str(parse_url($u2, PHP_URL_QUERY), $q2);
$r = $H->ssoHandleCallback_(['code' => 'GOODCODE', 'state' => $q2['state']]);
ok(strpos($r, 'sso=bound&p=line') !== false, 'A 綁定 LINE 成功', $r);
$lst = $H->apiSsoList(['token' => $tA]);
ok($lst['ok'] && $lst['allowed'] && count($lst['bound']) === 1 && $lst['bound'][0]['provider'] === 'line' && $lst['bound'][0]['label'] === '小明的LINE', '列出 A 的綁定', $lst);
// 用 LINE 登入 → 拿到 token
$u3 = $H->ssoHandleStart_('line', ''); parse_str(parse_url($u3, PHP_URL_QUERY), $q3);
$r = $H->ssoHandleCallback_(['code' => 'GOODCODE', 'state' => $q3['state']]);
ok(preg_match('#/web/ucc/\#sso_tok=([^&]+)&p=line$#', $r, $mm) === 1, 'LINE 登入 → 導回首頁帶 #sso_tok', $r);
$tok = rawurldecode($mm[1]);
$H->use_();
ok(tokenName_($tok) === '王小明', 'token 是王小明的');
$parts = explode('|', $tok);
ok(((float)$parts[1] - nowMs_()) <= 7 * 86400000 + 1000 && ((float)$parts[1] - nowMs_()) > 6 * 86400000, '快速登入 token 7 天（比密碼登入短）');
ok($H->apiGetMonth(['token' => $tok, 'month' => '115/11'])['viewer']['name'] === '王小明', '用這個 token 可讀月份');
// 同一個 LINE 不能再綁給 B
$tB = $H->apiLogin(['seq' => 'B', 'pw' => '0000'])['token'];
$u4 = $H->ssoHandleStart_('', substr($H->apiSsoBindTicket(['token' => $tB, 'provider' => 'line'])['url'], 11)); parse_str(parse_url($u4, PHP_URL_QUERY), $q4);
$r = $H->ssoHandleCallback_(['code' => 'GOODCODE', 'state' => $q4['state']]);
ok(strpos($r, 'm=taken') !== false, '同一個 LINE 已屬於 A → B 綁不了', $r);
// 取消
$u5 = $H->ssoHandleStart_('line', ''); parse_str(parse_url($u5, PHP_URL_QUERY), $q5);
ok(strpos($H->ssoHandleCallback_(['error' => 'access_denied', 'state' => $q5['state']]), 'sso=cancel') !== false, '使用者取消 → cancel');
// Google：id_token 驗 aud／nonce／exp
$u6 = $H->ssoHandleStart_('', substr($H->apiSsoBindTicket(['token' => $tA, 'provider' => 'google'])['url'], 11)); parse_str(parse_url($u6, PHP_URL_QUERY), $q6);
ok(strpos($u6, 'https://accounts.google.com/o/oauth2/v2/auth?') === 0 && strpos($u6, 'response_mode=form_post') !== false && strpos($u6, 'response_type=id_token') !== false, 'Google 授權網址（OIDC 隱含流程、form_post）');
$mk = function ($over) use (&$q6) { return base64_encode(jenc_($over + ['sub' => 'G777', 'aud' => 'abc.apps.googleusercontent.com', 'nonce' => $q6['nonce'], 'exp' => (int)(nowMs_() / 1000) + 300, 'email' => 'a@example.org', 'name' => '王小明G'])); };
$r = $H->ssoHandleCallback_(['id_token' => $mk(['aud' => 'other']), 'state' => $q6['state']]);
ok(strpos($r, 'm=verify') !== false, 'aud 不符 → 擋', $r);
$u6 = $H->ssoHandleStart_('', substr($H->apiSsoBindTicket(['token' => $tA, 'provider' => 'google'])['url'], 11)); parse_str(parse_url($u6, PHP_URL_QUERY), $q6);
$r = $H->ssoHandleCallback_(['id_token' => $mk(['nonce' => 'wrong']), 'state' => $q6['state']]);
ok(strpos($r, 'm=verify') !== false, 'nonce 不符 → 擋');
$u6 = $H->ssoHandleStart_('', substr($H->apiSsoBindTicket(['token' => $tA, 'provider' => 'google'])['url'], 11)); parse_str(parse_url($u6, PHP_URL_QUERY), $q6);
$r = $H->ssoHandleCallback_(['id_token' => $mk([]), 'state' => $q6['state']]);
ok(strpos($r, 'sso=bound&p=google') !== false, 'A 綁定 Google 成功', $r);
ok(count($H->apiSsoList(['token' => $tA])['bound']) === 2, 'A 兩種都綁了');
$st = $H->apiAdminPwStatus(['token' => $tZ]);
$rowA = null; foreach ($st['rows'] as $x) if ($x['name'] === '王小明') $rowA = $x;
ok($rowA && $rowA['sso'] === ['google', 'line'], '密碼狀態列出 A 的綁定', $rowA);
// 備份含綁定、匯入還原
$ex = $H->apiExportAll(['token' => $tZ]);
ok(count($ex['data']['sso']) === 2, '備份含 2 筆綁定');
// 解除
ok($H->apiSsoUnbind(['token' => $tA, 'provider' => 'google'])['ok'] && count($H->apiSsoList(['token' => $tA])['bound']) === 1, 'A 自己解除 Google');
ok($H->apiAdminSsoUnbind(['token' => $tZ, 'name' => '王小明'])['ok'] && count($H->apiSsoList(['token' => $tA])['bound']) === 0, '超管解除 A 全部綁定');
ok(!$H->apiAdminSsoUnbind(['token' => $tA, 'name' => '陳小美'])['ok'], 'A 沒有 resetpw 權限不能替人解除');
// 解除後用 LINE 登入 → unbound
$u7 = $H->ssoHandleStart_('line', ''); parse_str(parse_url($u7, PHP_URL_QUERY), $q7);
ok(strpos($H->ssoHandleCallback_(['code' => 'GOODCODE', 'state' => $q7['state']]), 'sso=unbound') !== false, '解除後 LINE 登入 → unbound');
// 匯入備份還原綁定
$I = env('2026-11-05');
$tZi = $I->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$I->apiImportAll(['token' => $tZi, 'data' => $ex['data']]);
$I->use_();
ok(count(qa_('SELECT * FROM sso')) === 2, '匯入後綁定還原');
// 移除人員 → 綁定一起刪
$tZi = $I->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$I->apiRosterRemove(['token' => $tZi, 'name' => '王小明']);
$I->use_();
ok(count(qa_('SELECT * FROM sso WHERE name = ?', ['王小明'])) === 0, '移除人員連綁定一起刪');
unset($GLOBALS['UCC_SSO_HTTP'], $GLOBALS['UCC_SSO_KEYS']);

/* ================= 開設日期表 ================= */
echo "=== 開設日期表\n";
$O = env('2026-11-19');
$tO = $O->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$O->apiImportAll(['token' => $tO, 'data' => gasExport($NAMES, ['115/11', '115/12'], [['2026-12-27', 'am', '王小明']])]);
$GLOBALS['UCC_OPEN_DAY_BATCHES'] = [['id' => 't1', 'source' => '測試表', 'through' => [116, 3], 'days' => [
  ['2026-12-26', 1, '週六開'], ['2026-12-20', 0, '週日沒人填→關'], ['2026-12-27', 0, '週日有人填→不動'],
  ['2027-01-01', 0, '不開設'], ['2027-01-02', 1, '連假'], ['2027-01-03', 0, '週日也能關']]]];
$O->ensureSetup_();
$names = function ($C) { return array_map(function ($m) { return $m['name']; }, $C->apiGetBootstrap([])['months']); };
ok($names($O) === ['116/03', '116/02', '116/01', '115/12', '115/11'], '一路建到 116/03', $names($O));
$tA2 = $O->apiLogin(['seq' => 'A', 'pw' => '0000'])['token'];
$dayOpen = function ($C, $tok, $mn, $iso) { foreach ($C->apiGetMonth(['token' => $tok, 'month' => $mn])['days'] as $d) if ($d['iso'] === $iso && $d['inMonth']) return $d['open']; return null; };
ok($dayOpen($O, $tA2, '115/12', '2026-12-26') === true && $dayOpen($O, $tA2, '115/12', '2026-12-20') === false, '既有月份：週六改開、沒人填的週日改關');
$m12 = $O->apiGetMonth(['token' => $tA2, 'month' => '115/12']);
$am27 = null; foreach ($m12['days'] as $d) if ($d['iso'] === '2026-12-27') $am27 = $d['am'];
ok($dayOpen($O, $tA2, '115/12', '2026-12-27') === true && strpos(json_encode($am27, JSON_UNESCAPED_UNICODE), '王') !== false, '已有人填的格子不動', $am27);
ok($dayOpen($O, $tA2, '116/01', '2027-01-02') === true && $dayOpen($O, $tA2, '116/01', '2027-01-01') === false && $dayOpen($O, $tA2, '116/01', '2027-01-03') === false && $dayOpen($O, $tA2, '116/01', '2027-01-10') === true, '新月份照表：1/2 開、1/1 與 1/3 關、其他週日開');
$o12 = array_map(function ($x) { return $x['seq']; }, $O->apiGetMonth(['token' => $tA2, 'month' => '115/12'])['order']);
$o01 = array_map(function ($x) { return $x['seq']; }, $O->apiGetMonth(['token' => $tA2, 'month' => '116/01'])['order']);
ok($o01 === array_merge(array_slice($o12, 1), array_slice($o12, 0, 1)), '順位逐月左移一位', [$o12, $o01]);
$O->ensureSetup_(); $O->ensureSetup_();
$O->use_();
ok(count($names($O)) === 5 && (int)q1_("SELECT COUNT(*) AS n FROM log WHERE action = '套用開設日期表'")['n'] === 1, '同一批只套用一次');
ok(json_decode(prop_('OPEN_DAYS_BATCH_t1'), true)['made'] === ['116/01', '116/02', '116/03'], '套用紀錄記下建了哪些月份');
$GLOBALS['UCC_OPEN_DAY_BATCHES'][] = ['id' => 't2', 'source' => '只改開放日', 'through' => null, 'days' => [['2027-01-01', 1, '改開']]];
$O->ensureSetup_();
ok(count($names($O)) === 5 && $dayOpen($O, $tA2, '116/01', '2027-01-01') === true, '新批次：只改開放日、不建月份');
// 沒有月份時不套用（等整批搬移）
$GLOBALS['UCC_OPEN_DAY_BATCHES'] = [['id' => 't3', 'through' => [116, 1], 'days' => [['2027-01-02', 1, 'x']]]];
$P = env('2026-11-19');
$P->use_();
ok(prop_('OPEN_DAYS_BATCH_t3') === null && !listMonths_(), '沒有月份時先不套用');
// 正式設定檔的 116 年開設表：逐月開放天數要對得上開設日期表（藍＋綠、扣掉打叉）
$real = function_exists('OPEN_DAY_BATCHES') ? OPEN_DAY_BATCHES() : [];
if ($real) {
  $GLOBALS['UCC_OPEN_DAY_BATCHES'] = [];
  $Q = env('2026-11-19');
  $tQ = $Q->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
  $Q->apiImportAll(['token' => $tQ, 'data' => gasExport($NAMES, ['115/12'])]);
  $GLOBALS['UCC_OPEN_DAY_BATCHES'] = $real;
  $Q->ensureSetup_();
  $tQA = $Q->apiLogin(['seq' => 'A', 'pw' => '0000'])['token'];
  $cnt = [];
  for ($mm = 1; $mm <= 12; $mm++) {
    $md = $Q->apiGetMonth(['token' => $tQA, 'month' => encodeMonth_(116, $mm)]);
    $cnt[] = count(array_filter($md['days'] ?? [], function ($d) { return $d['inMonth'] && $d['open']; }));
  }
  ok($cnt === [6, 10, 5, 6, 6, 4, 4, 5, 4, 7, 4, 5], '116 年各月開放天數＝開設日期表（共 66 天）', $cnt);
  $isos = array_map(function ($d) { return $d[0]; }, $real[0]['days']);
  ok(count($isos) === count(array_unique($isos)) && !array_filter($real[0]['days'], function ($d) { return (int)$d[1] === 1 && dow_($d[0]) === 0; }), '開設表沒有重複日期、不必列週日');
}
$GLOBALS['UCC_OPEN_DAY_BATCHES'] = [];

/* ================= 管理人員 ================= */
echo "=== 管理人員\n";
$M = env('2026-11-19');
$tM = $M->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$M->apiImportAll(['token' => $tM, 'data' => gasExport($NAMES, ['116/01'])]);
$tM = $M->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$tMA = $M->apiLogin(['seq' => 'A', 'pw' => '0000'])['token'];
ok(!$M->apiStaffAdd(['token' => $tMA, 'name' => '鄭大同', 'title' => '常務'])['ok'], '一般人不能新增管理人員');
$r = $M->apiStaffAdd(['token' => $tM, 'name' => ' 鄭 大同 ', 'title' => '常務']);
ok($r['ok'] && $r['seq'] === 'Y', '超管新增管理人員，代號從 Z 往前取（Y）', $r);
ok(!$M->apiStaffAdd(['token' => $tM, 'name' => '陳小美'])['ok'] && !$M->apiStaffAdd(['token' => $tM, 'name' => '鄭大同'])['ok'], '不能和排班人員或既有帳號同名');
ok(!$M->apiStaffAdd(['token' => $tM, 'name' => '甲', 'title' => '一二三四五六七八九'])['ok'], '職稱最多 8 字');
$lab = array_map(function ($x) { return $x['label']; }, $M->apiGetBootstrap([])['roster']);
ok(in_array('Ｙ．鄭○同（常務）', $lab, true) && in_array('Ｚ．會務人員', $lab, true), '登入下拉：個人帳號遮罩加職稱、職務帳號全名', $lab);
$tY = $M->apiLogin(['seq' => 'Y', 'pw' => '0000']);
ok($tY['ok'] && $tY['readOnly'] === true, '管理人員用預設密碼登入、不參與排班', $tY);
$M->use_();
ok(ssoAllowed_('鄭大同') === true && ssoAllowed_('會務人員') === false, '管理人員可綁快速登入、超管不行');
$r = $M->apiSubmitShift(['token' => $tY['token'], 'month' => '116/01', 'iso' => '2027-01-03', 'shift' => 'am']);
ok(empty($r['ok']), '管理人員不能填班', $r);
ok($M->apiSetPerms(['token' => $tM, 'name' => '鄭大同', 'perms' => ['lock']])['ok'], '可以被授權後臺功能');
$u = $M->apiAdminUsers(['token' => $tM]);
$row = null; foreach ($u['rows'] as $x) if ($x['name'] === '鄭大同') $row = $x;
ok($row && $row['staff'] && !$row['cfgStaff'] && $row['title'] === '常務' && $row['perms'] === ['lock'], '名單帶出職稱、非設定檔帳號', $row);
ok(!$M->apiRosterRemove(['token' => $tM, 'name' => '鄭大同'])['ok'], '增減排班人員不能移除管理人員');
ok($M->apiRosterAdd(['token' => $tM, 'name' => '新排班'])['ok'] && seqToName_('D') === '新排班', '排班人員代號照舊從 A 往後取');
$ex = $M->apiExportAll(['token' => $tM]);
ok(strpos(json_encode($ex['data']['props'], JSON_UNESCAPED_UNICODE), '鄭大同') !== false, '備份含管理人員');
ok(!$M->apiStaffRemove(['token' => $tM, 'name' => '會務人員'])['ok'], '設定檔的職務帳號不能從後臺移除');
$r = $M->apiStaffRemove(['token' => $tM, 'name' => '鄭大同']);
$M->use_();
ok($r['ok'] && !isReadOnly_('鄭大同') && !userRow_('鄭大同') && seqToName_('Y') === '', '移除後帳號、授權一併清除', $r);
$I2 = env('2026-11-19');
$tI2 = $I2->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$I2->apiImportAll(['token' => $tI2, 'data' => $ex['data']]);
$I2->use_();
ok(seqToName_('Y') === '鄭大同' && staffTitle_('鄭大同') === '常務', '匯入備份還原管理人員');

/* ================= 加入行事曆 ================= */
echo "=== 加入行事曆\n";
$K = env('2026-11-19');
$bc = $K->apiGetBootstrap([])['cal'];
ok(is_array($bc) && strpos($bc['title'], '{班別}') !== false && $bc['tz'] === CFG()['TZ'] && $bc['ics'] === true, 'bootstrap 帶行事曆設定', $bc);
$K->use_();
$pm = icsText_('2027-01-17', 'pm'); $am = icsText_('2027-01-02', 'am');
ok(strpos($pm, "DTSTART:20270117T080000Z\r\n") !== false && strpos($pm, "DTEND:20270117T160000Z\r\n") !== false, '晚班 16:00–24:00（臺北）＝UTC 08:00–16:00', $pm);
ok(strpos($am, "DTSTART:20270102T000000Z\r\n") !== false && strpos($am, "DTEND:20270102T080000Z\r\n") !== false, '早班 08:00–16:00（臺北）＝UTC 00:00–08:00');
ok(substr_count($pm, 'BEGIN:VALARM') === 2 && strpos($pm, 'TRIGGER:-P1D') !== false && strpos($pm, 'TRIGGER:-PT2H') !== false, '兩個提醒：前一天、2 小時前');
ok(strpos($pm, 'SUMMARY:' . icsEsc_(str_replace('{班別}', CFG()['UI']['shifts']['pm']['label'], $bc['title']))) !== false && strpos($pm, 'UID:ucc-20270117-pm@') !== false, '標題與 UID');
$lines = explode("\r\n", rtrim($pm, "\r\n"));
ok(!array_filter($lines, function ($l) { return strlen($l) > 75; }) && strpos($pm, "\n") === strpos($pm, "\r\n") + 1 && substr($pm, -2) === "\r\n" && $lines[0] === 'BEGIN:VCALENDAR' && end($lines) === 'END:VCALENDAR', '每行 ≤75 位元組、CRLF', array_map('strlen', $lines));
$unf = str_replace("\r\n ", '', $pm);
ok(strpos($unf, 'DESCRIPTION:' . icsEsc_($bc['details'])) !== false, '摺行後還原得回完整說明');
ok(icsEsc_("a;b,c\\d\ne") === 'a\;b\,c\\\\d\ne', '跳脫分號逗號反斜線換行');
ok(icsText_('2027-02-30', 'pm') === null && icsText_('2027-01-17', 'xx') === null && icsText_('20270117', 'am') === null && icsText_('2027-01-17<x>', 'am') === null, '參數不對回 null');
foreach (NAMES_ALL_() as $n) if (strpos($pm . $am, $n) !== false) ok(false, '行事曆檔不含姓名', $n);
ok(true, '行事曆檔不含姓名');

/* ================= 外部入口登入（1.5.0 會員專區／會務後台） ================= */
echo "=== 外部入口登入\n";
// 不依賴 config.php 的 PORTAL（開源範本預設關閉）：測試自帶一組設定
$GLOBALS['UCC_PORTAL_CFG'] = ['enabled' => true, 'memberLogin' => '/member/go.php?to=ucc', 'memberHome' => '/member/', 'memberLabel' => '會員專區',
  'adminHome' => '/admin/', 'adminLabel' => '會務後台', 'adminAs' => CFG()['ADMIN_NAMES'][0], 'memberDays' => 7, 'adminDays' => 1, 'ticketSec' => 120, 'passwordLogin' => true];
/** 模擬入口程式簽票（與主機 libs/ucc_portal.php 同一算法） */
function ptk_($key, $payload, $t = null) {
  $payload['t'] = $t ?? time(); $payload['x'] = $payload['x'] ?? bin2hex(random_bytes(16));
  $b = rtrim(strtr(base64_encode(json_encode($payload, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
  return $b . '.' . hash_hmac('sha256', $b, $key);
}
$P = env('2026-12-08');
$tP = $P->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$P->apiImportAll(['token' => $tP, 'data' => gasExport($NAMES, ['116/01'])]);
$tP = $P->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$tPA = $P->apiLogin(['seq' => 'A', 'pw' => '0000'])['token'];
$P->use_();
$pf = jdec_(@file_get_contents(portalFile_()));
ok(preg_match('/^[0-9a-f]{64}$/', $pf['key'] ?? '') === 1 && ($pf['members'] ?? null) === [], '建置時寫出入口名單檔（金鑰＋空名單）', $pf);
$KEY = $pf['key'];
$bp = $P->apiGetBootstrap([])['portal'];
ok($bp['memberLabel'] === portalCfg_()['memberLabel'] && $bp['passwordLogin'] === true && !isset($bp['adminAs']), 'bootstrap 帶入口設定（不含內部帳號設定）', $bp);
ok(!$P->apiPortalMap(['token' => $tPA])['ok'], '沒有「增減排班人員」權限不能看對照');
$pm = $P->apiPortalMap(['token' => $tP]);
ok($pm['ok'] && count($pm['rows']) === 3 && !in_array('會務人員', array_column($pm['rows'], 'name'), true) && $pm['fileOk'] === true, '對照清單＝排班人員（不含超管）', $pm);
ok($P->apiPortalSetMap(['token' => $tP, 'name' => '王小明', 'no' => ' A-001 '])['ok'], '王小明對照會員編號');
$P->use_();
ok(jdec_(file_get_contents(portalFile_()))['members'] === ['A-001'], '入口名單檔同步更新');
ok(!$P->apiPortalSetMap(['token' => $tP, 'name' => '陳小美', 'no' => 'A-001'])['ok'], '同一會員編號不能對到兩個人');
ok(!$P->apiPortalSetMap(['token' => $tP, 'name' => '陳小美', 'no' => '<b>'])['ok'], '會員編號格式不對擋下');
ok(!$P->apiPortalSetMap(['token' => $tP, 'name' => '會務人員', 'no' => 'Z9'])['ok'], '超管帳號不做會員對照');
ok(!$P->apiPortalSetMap(['token' => $tP, 'name' => '路人甲', 'no' => 'Z9'])['ok'], '名單外的人不能對照');
// 會員進入
$P->use_();
$tk = ptk_($KEY, ['r' => 'm', 'no' => 'A-001', 'n' => '王 小明']);
$u = portalHandle_($tk);
ok(strpos($u, 'https://www.example.org/web/ucc/#sso_tok=') === 0 && substr($u, -9) === '&p=member', '會員票 → 帶 token 回首頁、p=member', $u);
preg_match('/#sso_tok=([^&]+)/', $u, $mm);
$tokM = rawurldecode($mm[1]);
ok(tokenName_($tokM) === '王小明' && actorOf_(['token' => $tokM]) === '王小明' && empty($GLOBALS['UCC_VIA']), 'token 是王小明本人、沒有「經由」');
ok(strpos(portalHandle_($tk), 'm=expired') !== false, '同一張票不能用第二次');
ok(strpos(portalHandle_(ptk_($KEY, ['r' => 'm', 'no' => 'A-001', 'n' => '王小明'], time() - 500)), 'm=expired') !== false, '過期的票擋下');
ok(strpos(portalHandle_(ptk_(str_repeat('0', 64), ['r' => 'm', 'no' => 'A-001', 'n' => '王小明'])), 'm=expired') !== false, '金鑰不對的票擋下');
ok(strpos(portalHandle_(substr($tk, 0, -1) . 'x'), 'm=expired') !== false, '格式不對的票擋下');
ok(strpos(portalHandle_(ptk_($KEY, ['r' => 'm', 'no' => 'B-002', 'n' => '陳小美'])), 'm=nomember') !== false, '沒對照的會員 → nomember');
ok(strpos(portalHandle_(ptk_($KEY, ['r' => 'm', 'no' => 'A-001', 'n' => '王大明'])), 'm=mismatch') !== false, '會員編號對到但姓名不符 → mismatch');
ok(strpos(portalHandle_(ptk_($KEY, ['r' => 'x', 'no' => 'A-001', 'n' => '王小明'])), 'm=expired') !== false, '不認得的角色擋下');
// 會務後台進入
$ua = portalHandle_(ptk_($KEY, ['r' => 'a', 'n' => '王 會|務', 'id' => 7]));
ok(substr($ua, -8) === '&p=admin' && strpos($ua, '#sso_tok=') !== false, '後台票 → p=admin', $ua);
preg_match('/#sso_tok=([^&]+)/', $ua, $mm);
$tokA = rawurldecode($mm[1]);
ok(tokenName_($tokA) === portalCfg_()['adminAs'] && isAdminUser_(tokenName_($tokA)), '後台進來＝超級管理者帳號');
$r = $P->apiAdminResetPw(['token' => $tokA, 'name' => '陳小美']);
$P->use_();
$lg = q1_('SELECT note FROM log ORDER BY id DESC LIMIT 1');
ok($r['ok'] && strpos($lg['note'], '（經' . portalCfg_()['adminLabel'] . '：王會務#7）') !== false, '後台使用者做的動作，紀錄註明經由誰（含後台編號）', $lg);
// 審查第 1 項：姓名裡的 | 不能冒充 token 欄位
ok(!$P->apiRosterAdd(['token' => $tP, 'name' => '會務人員|9e99'])['ok'] && !$P->apiRosterAdd(['token' => $tP, 'name' => '王<b>'])['ok'], '新增排班人員拒收 | < > 等符號');
$P->use_();
$forge = '會務人員|9e99|' . (nowMs_() + 86400000); $forge .= '|' . hash_hmac('sha256', $forge, secret_());
ok(tokenName_($forge) === null, '到期欄不是 13 位數字的 token 一律無效');
$thrown = false; try { makeToken_('甲|乙'); } catch (Exception $e) { $thrown = true; }
ok($thrown, '姓名含 | 不發 token');
// 審查第 3 項：後台代會員登入的工作階段
$up = portalHandle_(ptk_($KEY, ['r' => 'm', 'no' => 'A-001', 'n' => '王小明', 'by' => 'proxy']));
preg_match('/#sso_tok=([^&]+)/', $up, $mm);
$ti = tokenInfo_(rawurldecode($mm[1] ?? ''));
ok($ti && $ti[0] === '王小明' && strpos($ti[1], '後台代登') !== false, '代登：仍是本人、token 帶「後台代登」', $ti);
// 審查第 5 項：亂碼票不寫系統紀錄
$n0 = (int)q1_('SELECT COUNT(*) AS n FROM log')['n'];
portalHandle_('garbage'); portalHandle_(ptk_(str_repeat('1', 64), ['r' => 'm', 'no' => 'A-001', 'n' => '王小明']));
ok((int)q1_('SELECT COUNT(*) AS n FROM log')['n'] === $n0, '格式或簽章不對的票不寫系統紀錄');
// 審查第 4 項：金鑰與名單檔不一致會自己修好
$pj = jdec_(file_get_contents(portalFile_()));
file_put_contents(portalFile_(), jenc_(['key' => str_repeat('a', 64), 'members' => []]));
$P->ensureSetup_();
$P->use_();
ok(jdec_(file_get_contents(portalFile_()))['key'] === $KEY && jdec_(file_get_contents(portalFile_()))['members'] === $pj['members'], '名單檔金鑰被換掉 → 下次請求自動改回');
ok($P->apiAdminResetPw(['token' => $tP, 'name' => '陳小美'])['ok'], '密碼登入的超管也能重設');
$P->use_();
$lg2 = q1_('SELECT note FROM log ORDER BY id DESC LIMIT 1');
ok(strpos($lg2['note'], '經') === false, '一般密碼登入的人做的動作不帶「經由」', $lg2);
ok(tokenName_($tP) === '會務人員', '舊格式（兩段）token 照樣有效');
$parts = explode('|', $tokA); $parts[2] = '別人';
ok(tokenName_(implode('|', $parts)) === null, '竄改「經由」→ token 失效');
// 管理人員也能對照
ok($P->apiStaffAdd(['token' => $tP, 'name' => '鄭大同', 'title' => '常務'])['ok'] && $P->apiPortalSetMap(['token' => $tP, 'name' => '鄭大同', 'no' => 'C3'])['ok'], '管理人員可以對照');
$P->use_();
ok(strpos(portalHandle_(ptk_($KEY, ['r' => 'm', 'no' => 'C3', 'n' => '鄭大同'])), '&p=member') !== false, '管理人員從會員專區進入');
// 備份與移除
$ex = $P->apiExportAll(['token' => $tP]);
ok(isset($ex['data']['props']['PORTAL_MAP']) && strpos($ex['data']['props']['PORTAL_MAP'], 'A-001') !== false && !isset($ex['data']['props']['PORTAL_KEY']), '備份含對照、不含入口金鑰');
ok($P->apiRosterRemove(['token' => $tP, 'name' => '王小明'])['ok'], '移除王小明');
$P->use_();
ok(!isset(portalMap_()['王小明']) && jdec_(file_get_contents(portalFile_()))['members'] === ['C3'], '移除人員一併清對照、名單檔同步');
ok(strpos(portalHandle_(ptk_($KEY, ['r' => 'm', 'no' => 'A-001', 'n' => '王小明'])), 'm=nomember') !== false, '移除後不能再從會員專區進入');
ok($P->apiStaffRemove(['token' => $tP, 'name' => '鄭大同'])['ok'], '移除管理人員');
$P->use_();
ok(portalMap_() === [] && jdec_(file_get_contents(portalFile_()))['members'] === [], '管理人員移除也清對照');
$I3 = env('2026-12-08');
$tI3 = $I3->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'];
$I3->apiImportAll(['token' => $tI3, 'data' => $ex['data']]);
$I3->use_();
ok(portalMap_()['王小明'] === 'A-001' && jdec_(file_get_contents(portalFile_()))['members'] === ['A-001', 'C3'], '匯入備份還原對照並重寫名單檔');
@unlink(portalFile_());
$I3->ensureSetup_();
ok(is_file(portalFile_()), '名單檔被刪掉 → 下次請求自動重寫');
ok(strpos($I3->diagText_(), 'portal = 開啟，對照 2 人') !== false, '診斷頁列出入口狀態');
$I4 = env('2026-12-08');
$I4->apiImportAll(['token' => $I4->apiLogin(['seq' => 'Z', 'pw' => '0000'])['token'], 'data' => gasExport(['王小明', '冒|名'], ['116/01'])]);
$I4->use_();
ok(in_array('冒名', rosterNames_(), true) && !in_array('冒|名', rosterNames_(), true), '匯入時去掉姓名裡的 |', rosterNames_());

foreach (Env::$all as $e) { foreach (glob($e->dir . '/*') as $f) @unlink($f); @rmdir($e->dir); }
echo "通過 {$PASS}／失敗 {$FAILS}\n";
exit($FAILS ? 1 : 0);
