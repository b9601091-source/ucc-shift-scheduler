<?php
/* 外部入口登入（例如公會會員專區、會務後台）1.5.0
 * 同一台主機上的入口程式確認使用者已在入口登入後，簽一張短效（預設 120 秒）、只能用一次的票，導到 sso.php?portal=票：
 *   票＝base64url(JSON) . '.' . HMAC-SHA256 十六進位；金鑰由本系統產生（_props PORTAL_KEY），寫在 data/portal.json 給入口程式讀
 *   （data/ 有 .htaccess 擋外部讀取）。JSON：r＝m（會員：no 會員編號、n 姓名）或 a（後台管理者：n 後台帳號姓名）；t＝簽發時間（秒）；x＝亂數。
 * 會員 → 排班名單的對照（會員編號）在後臺「會員專區對照」維護，存 _props PORTAL_MAP，
 * 並同步寫到 data/portal.json 的 members（入口程式用它決定要不要顯示「UCC 排班」選單）。
 * config.php 沒有 PORTAL 或 PORTAL.enabled＝false 時整個功能關閉。 */
if (!defined('UCC')) { http_response_code(404); exit; }

function portalCfg_() {
  $c = !empty($GLOBALS['UCC_PORTAL_CFG']) ? (array)$GLOBALS['UCC_PORTAL_CFG'] : (array)(CFG()['PORTAL'] ?? []);   // 測試可用 $GLOBALS 覆蓋
  return $c + ['enabled' => false, 'memberLogin' => '', 'memberHome' => '', 'memberLabel' => '會員專區', 'adminHome' => '', 'adminLabel' => '後台',
    'adminAs' => '', 'memberDays' => 7, 'adminDays' => 1, 'ticketSec' => 120, 'passwordLogin' => true];
}
function portalOn_() { return !empty(portalCfg_()['enabled']); }
function portalFile_() { return dataDir_() . '/portal.json'; }
/** 給前端的設定（關閉時 null） */
function portalPublic_() {
  if (!portalOn_()) return null;
  $c = portalCfg_();
  return ['memberLogin' => (string)$c['memberLogin'], 'memberHome' => (string)$c['memberHome'], 'memberLabel' => (string)$c['memberLabel'],
    'adminHome' => (string)$c['adminHome'], 'adminLabel' => (string)$c['adminLabel'], 'passwordLogin' => !empty($c['passwordLogin'])];
}
function portalKey_() {
  $k = (string)prop_('PORTAL_KEY');
  if (preg_match('/^[0-9a-f]{64}$/', $k)) return $k;
  // 第一次：鎖內 INSERT OR IGNORE 再讀回，兩個請求同時進來也只會有一把
  return withLock_(function () {
    x_('INSERT OR IGNORE INTO _props (k, v) VALUES (?, ?)', ['PORTAL_KEY', bin2hex(random_bytes(32))]);
    $k = (string)prop_('PORTAL_KEY');
    if (!preg_match('/^[0-9a-f]{64}$/', $k)) { $k = bin2hex(random_bytes(32)); setProp_('PORTAL_KEY', $k); }
    return $k;
  });
}
/** 姓名 → 會員編號 */
function portalMap_() {
  $o = [];
  foreach (jdec_(prop_('PORTAL_MAP')) as $n => $no) if (is_string($n) && $n !== '' && str_($no) !== '') $o[$n] = str_($no);
  return $o;
}
function portalNo_($no) { return preg_replace('/\s+/u', '', str_($no)); }
function portalSameName_($a, $b) { return preg_replace('/\s+/u', '', (string)$a) === preg_replace('/\s+/u', '', (string)$b); }
/** 目前有效的對照（只算名單上、不是超級管理者的人） */
function portalActiveMap_() {
  $valid = array_flip(rosterNames_()); $o = [];
  foreach (portalMap_() as $n => $no) if (isset($valid[$n]) && !isAdminUser_($n)) $o[$n] = $no;
  return $o;
}
/** 把金鑰與會員編號名單寫到 data/portal.json（入口程式讀這個檔）；$force＝內容沒變也重寫 */
function portalSync_($force = false) {
  if (!portalOn_()) return false;
  $nos = array_values(array_unique(array_values(portalActiveMap_())));
  sort($nos, SORT_STRING);
  $f = portalFile_();
  if (!$force && is_file($f)) {
    $old = jdec_(@file_get_contents($f));
    if (($old['key'] ?? '') === portalKey_() && ($old['members'] ?? null) === $nos) return true;
  }
  if (!is_dir(dataDir_())) @mkdir(dataDir_(), 0755, true);
  $tmp = $f . '.tmp' . bin2hex(random_bytes(3));
  if (@file_put_contents($tmp, jenc_(['key' => portalKey_(), 'members' => $nos, 'updated' => nowStr_()]), LOCK_EX) === false) return false;
  @chmod($tmp, 0640);
  if (!@rename($tmp, $f)) { @unlink($tmp); return false; }
  return true;
}
/** 人員被移除時一併清掉對照 */
function portalForget_($name) {
  $m = portalMap_();
  if (!isset($m[$name])) return;
  unset($m[$name]);
  if ($m) setProp_('PORTAL_MAP', jenc_($m)); else delProp_('PORTAL_MAP');
}
function portalGc_() {
  $now = time();
  foreach (qa_("SELECT k, v FROM _props WHERE k LIKE 'ptn_%'") as $r) if ((int)$r['v'] < $now) delProp_($r['k']);
}
function b64uDec_($s) { $s = strtr((string)$s, '-_', '+/'); return base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true); }

/** 驗票：成功回 JSON 陣列，失敗 throw（訊息是給紀錄看的代碼） */
function portalVerify_($tk) {
  if (!portalOn_()) throw new Exception('off');
  if (!preg_match('/^([A-Za-z0-9_-]{10,1200})\.([0-9a-f]{64})$/', (string)$tk, $m)) throw new Exception('format');
  if (!hash_equals(hash_hmac('sha256', $m[1], portalKey_()), $m[2])) throw new Exception('signature');
  $d = json_decode((string)b64uDec_($m[1]), true);
  if (!is_array($d)) throw new Exception('json');
  $age = time() - (int)($d['t'] ?? 0);
  if ($age < -30 || $age > (int)portalCfg_()['ticketSec']) throw new Exception('expired');
  $x = str_($d['x'] ?? '');
  if (!preg_match('/^[0-9a-f]{16,64}$/', $x)) throw new Exception('nonce');
  $used = withLock_(function () use ($x) {
    if (prop_('ptn_' . $x) !== null) return true;
    setProp_('ptn_' . $x, (string)(time() + 600));
    return false;
  });
  if ($used) throw new Exception('used');
  portalGc_();
  return $d;
}

/** sso.php?portal=票 → 回傳要導向的網址 */
function portalHandle_($tk) {
  $base = ssoBaseUrl_();
  try { $d = portalVerify_($tk); }
  catch (Exception $e) {
    $why = $e->getMessage();
    // 簽章都不對的（亂碼、偽造）不寫進系統紀錄，免得被灌爆；只留在 php-error.log
    if (in_array($why, ['format', 'signature', 'json'], true)) error_log('[' . date('c') . '] portal ticket rejected: ' . $why . ' ip=' . ($_SERVER['REMOTE_ADDR'] ?? ''));
    else log_('入口登入失敗', '', '', '', '', '票無效：' . $why);
    return $base . '?sso=error&m=' . ($why === 'off' ? 'off' : 'expired');
  }
  $c = portalCfg_();
  $r = str_($d['r'] ?? '');
  if ($r === 'm') {
    $no = portalNo_($d['no'] ?? ''); $mn = str_($d['n'] ?? '');
    $name = '';
    foreach (portalActiveMap_() as $n => $v) if ($v === $no) $name = $n;
    if ($no === '' || $name === '') { log_('入口登入失敗', '', '', '', $mn, $c['memberLabel'] . '：會員編號 ' . $no . ' 不在排班名單對照'); return $base . '?sso=error&m=nomember'; }
    if (!portalSameName_($name, $mn)) { log_('入口登入失敗', '', '', '', $name, $c['memberLabel'] . '：會員編號 ' . $no . ' 的姓名是「' . $mn . '」，與排班名單不符'); return $base . '?sso=error&m=mismatch'; }
    // 入口端偵測到是後台人員「代會員登入」的工作階段（by=proxy）：照樣放行，但紀錄標明、token 只給 1 天
    if (str_($d['by'] ?? '') === 'proxy') {
      $via = $c['memberLabel'] . '後台代登';
      log_('登入', '', '', '', $name, '從' . $via . '進入');
      return $base . '#sso_tok=' . rawurlencode(makeToken_($name, 1, $via)) . '&p=member';
    }
    log_('登入', '', '', '', $name, '從' . $c['memberLabel'] . '進入');
    return $base . '#sso_tok=' . rawurlencode(makeToken_($name, max(1, (int)$c['memberDays']))) . '&p=member';
  }
  if ($r === 'a') {
    $as = str_($c['adminAs']); $who = preg_replace('/[|\s<>]+/u', '', str_($d['n'] ?? ''));
    if ((int)($d['id'] ?? 0) > 0) $who .= '#' . (int)$d['id'];   // 帶後台編號，同名也分得出來
    if ($as === '' || !in_array($as, rosterNames_(), true) || $who === '') { log_('入口登入失敗', '', '', '', $who, $c['adminLabel'] . '：adminAs 設定不對'); return $base . '?sso=error&m=denied'; }
    log_('登入', '', '', '', $as, '從' . $c['adminLabel'] . '進入（' . $who . '）');
    return $base . '#sso_tok=' . rawurlencode(makeToken_($as, max(1, (int)$c['adminDays']), $c['adminLabel'] . '：' . $who)) . '&p=admin';
  }
  return $base . '?sso=error&m=expired';
}

/* ================= 後臺「會員專區對照」 ================= */
function apiPortalMap($p = []) {
  if ($d = requireAdmin_($p, 'roster')) return $d;
  if (!portalOn_()) return ['ok' => false, 'msg' => '入口登入功能未開啟（config.php 的 PORTAL）'];
  $map = portalMap_(); $rows = [];
  foreach (rosterList_() as $r) {
    if (isAdminUser_($r['name'])) continue;
    $rows[] = ['seq' => $r['seq'], 'name' => $r['name'], 'staff' => isReadOnly_($r['name']), 'no' => $map[$r['name']] ?? ''];
  }
  $file = is_file(portalFile_());
  return ['ok' => true, 'rows' => $rows, 'label' => portalCfg_()['memberLabel'], 'fileOk' => $file];
}
function apiPortalSetMap($p = []) {
  if ($d = requireAdmin_($p, 'roster')) return $d;
  if (!portalOn_()) return ['ok' => false, 'msg' => '入口登入功能未開啟（config.php 的 PORTAL）'];
  $name = str_($p['name'] ?? ''); $no = portalNo_($p['no'] ?? '');
  if (!in_array($name, rosterNames_(), true)) return ['ok' => false, 'msg' => '名單裡沒有「' . $name . '」'];
  if (isAdminUser_($name)) return ['ok' => false, 'msg' => $name . ' 是超級管理者帳號，請從' . portalCfg_()['adminLabel'] . '進入，不做會員對照'];
  if ($no !== '' && !preg_match('/^[0-9A-Za-z-]{1,20}$/', $no)) return ['ok' => false, 'msg' => '會員編號只能是英數字（最多 20 字）'];
  return withLock_(function () use ($name, $no, $p) {
    $m = portalMap_();
    if ($no !== '') foreach ($m as $n => $v) if ($v === $no && $n !== $name) return ['ok' => false, 'msg' => '會員編號 ' . $no . ' 已對照到「' . $n . '」'];
    $old = $m[$name] ?? '';
    if ($no === '') unset($m[$name]); else $m[$name] = $no;
    if ($m) setProp_('PORTAL_MAP', jenc_($m)); else delProp_('PORTAL_MAP');
    $synced = portalSync_(true);
    log_('會員專區對照', '', '', '', $name, ($old !== '' ? $old : '（無）') . ' → ' . ($no !== '' ? $no : '（清除）') . '（操作者 ' . actorOf_($p) . '）');
    $msg = $no !== '' ? $name . ' 已對照會員編號 ' . $no : '已清除 ' . $name . ' 的會員編號';
    if (!$synced) $msg .= '；但入口名單檔寫入失敗，請通知系統管理者';
    return ['ok' => true, 'msg' => $msg];
  });
}
