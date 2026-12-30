<?php
use local_ustar\harmony_security as H8Security;
// USTAR Harmony V8. Single-origin Moodle, single host with shared local tempdir.
require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/authlib.php');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(self), microphone=()');
header('X-Content-Type-Options: nosniff');
$utnonce=base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-{$utnonce}'; connect-src 'self'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$origin = $CFG->wwwroot;
$path = '/local/ustar/harmonyquick.php';
$PAGE->set_url(new moodle_url($path, optional_param('device', 0, PARAM_BOOL) ? ['device'=>1] : []));
$PAGE->set_context(context_system::instance());
function uq_stop($status = 403) {
    http_response_code($status);
    exit('Запрос недоступен. Войдите обычным способом.');
}
function uq_reply($data) {
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode($data, JSON_THROW_ON_ERROR));
}
function uq_block($u) {
    global $CFG;
    if (!$u || $u->deleted || $u->suspended || !$u->confirmed || isguestuser($u)) {
        return 'Для этой учётной записи быстрый вход недоступен. Обратитесь к администратору.';
    }
    if ($u->auth!=='manual' || !is_enabled_auth('manual') || (int)$u->mnethostid!==(int)$CFG->mnet_localhost_id) {
        return 'Для этого способа авторизации QR недоступен. Войдите на компьютере привычным способом.';
    }
    if (empty($u->password) || $u->password===AUTH_PASSWORD_NOT_CACHED || login_is_lockedout($u)) {
        return 'Вход временно ограничен. Проверьте обычный вход по паролю.';
    }
    if (get_user_preferences('auth_forcepasswordchange',0,$u->id) ||
            (get_config('auth_manual','expiration') && !(get_auth_plugin('manual')->password_expire($u->username)>0))) {
        return 'Сначала обновите пароль Академии.';
    }
    return '';
}
function uq_eligible($u) {
    return uq_block($u)==='';
}
function uq_page($title, $html) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>USTAR Академия</title><style>body{background:#f4f5f8;color:#28212a;font:17px/1.45 system-ui;padding:16px;margin:auto;max-width:440px}main{margin:3vh auto;background:white;padding:24px;border-radius:22px;box-shadow:0 12px 40px #55223912}h1{font-size:25px}b,a{color:#444552}input,button{box-sizing:border-box;font:inherit;width:100%;padding:13px;border-radius:12px;border:1px solid #bbb;margin:8px 0}button{background:#444552;color:white;border:0}button[value=deny]{background:#eee;color:#242225}button{font-weight:600;cursor:pointer}video{display:block;width:100%;aspect-ratio:1;object-fit:cover;background:#171820;border-radius:20px} [hidden]{display:none!important}nav{display:flex;gap:14px;flex-wrap:wrap;margin:22px 0 12px;font-size:15px}nav a{text-decoration:none}nav [aria-current]{font-weight:700;border-bottom:2px solid #444552}h1{font-size:24px;line-height:1.2;margin:24px 0}main{box-shadow:0 12px 44px #25263a0e}button[value=revoke]{background:#fff;color:#9b3041;border:1px solid #d5b8be}button:disabled{opacity:.55}input{font-size:16px}</style>';
    global $utnonce;
    if (isloggedin() && !isguestuser()) {
        $scan=optional_param('scan',0,PARAM_BOOL);
        $nav='<nav><a href="/local/ustar/profile_settings.php">Профиль</a><a '.(!$scan?'aria-current="page"':'').' href="?device=1">Безопасность</a><a '.($scan?'aria-current="page"':'').' href="?scan=1">Войти по QR</a></nav>';
    } else {$nav='';}
    $html=str_replace('<script>', '<script nonce="'.$utnonce.'">', $html);
    echo '<main><b>USTAR · АКАДЕМИЯ</b>'.$nav.'<h1 id="title">'.s($title).'</h1>'.$html.'</main></html>';
    exit;
}
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if (!preg_match('~^https://[a-zA-Z0-9.-]+$~D', $origin) || !is_moodle_cookie_secure()
        || empty($CFG->cookiehttponly) || !empty($CFG->maintenance_enabled) || !empty($CFG->alternateloginurl)
        || get_config('tool_mfa','enabled') || login_captcha_enabled()
        || !empty($CFG->sessioncookiedomain) || !empty($USER->realuser) || (isloggedin() && isguestuser()) || (int)($CFG->limitconcurrentlogins??0)===1) {
    uq_stop();
}
if ($post && (($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin || !confirm_sesskey())) {
    uq_stop();
}
if (isloggedin() && (\local_ustar\view_as::active() || \core\session\manager::is_loggedinas())) {uq_stop();}
$action = $post ? required_param('action', PARAM_ALPHA) : 'scan';
$device = optional_param('device', 0, PARAM_BOOL);
function ut_verify_client(string $json, string $kind, string $origin): void {
    $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    if (($data['origin'] ?? '') !== $origin || ($data['type'] ?? '') !== $kind ||
            ($data['crossOrigin'] ?? false) !== false || isset($data['topOrigin'])) {
        throw new RuntimeException('Unexpected client context');
    }
}
function ut_web(string $origin) {
    return new \lbuchs\WebAuthn\WebAuthn('USTAR Академия', parse_url($origin, PHP_URL_HOST), ['none']);
}
function ut_create($origin, $client, $att, $challenge, $credential, $admin) {
    ut_verify_client($client, 'webauthn.create', $origin);
    $response = ut_web($origin)->processCreate($client, $att, $challenge, true, true, false);
    if (!hash_equals($response->credentialId, $credential) || !$response->credentialPublicKey) {
        throw new RuntimeException('Credential mismatch');
    }
    return $response;
}
function ut_verify($origin, $client, $data, $signature, $public, $challenge, $counter) {
    ut_verify_client($client, 'webauthn.get', $origin);
    $web = ut_web($origin);
    if (!$web->processGet($client, $data, $signature, $public, $challenge, $counter, true, true)) {
        throw new RuntimeException('Verification failed');
    }
    return (int)$web->getSignatureCounter();
}
function ut_lifetime(array $rec, string $generation, int $now): bool {
    return !empty($rec['version']) && hash_equals($rec['version'],$generation) &&
        $rec['created'] <= $now && $rec['end'] > $now && $rec['end'] <= $rec['created'] + 2592000;
}
function ut_bound_proof(array $proof, string $purpose, string $target, string $version, int $now): bool {
    return ($proof['until']??0)>$now && $proof['purpose']===$purpose &&
        hash_equals($proof['target'],$target) && hash_equals($proof['version'],$version);
}
const UT_COOKIE = '__Host-USTAR-Device3';

function ut_raw($name, $max=4096) {
    $s = required_param($name, PARAM_RAW);
    if (!is_string($s) || strlen($s)>$max || $s==='') {
        uq_stop();
    }
    $val=base64_decode($s,true);
    if ($val===false || !hash_equals(base64_encode($val),$s)) {
        uq_stop();
    }
    return $val;
}
function ut_path(int $uid) {
    if ($uid<1) {
        uq_stop();
    }
    return make_upload_directory('local_ustar_trust3').'/'.$uid.'.json';
}
function ut_current(int $uid): array {
    $p=ut_path($uid);
    if (!is_file($p)) {
        return [];
    }
    return json_decode(file_get_contents($p),true,16,JSON_THROW_ON_ERROR);
}
function ut_save(int $uid,array $rec) {
    $file=ut_path($uid);
    $tmp=tempnam(dirname($file),'dev');
    try {
        $json=json_encode($rec,JSON_THROW_ON_ERROR);
        if (!$tmp || !chmod($tmp,0600) || file_put_contents($tmp,$json)!==strlen($json) || !rename($tmp,$file)) {
            throw new RuntimeException('Trust write failed');
        }
    } finally {
        if ($tmp && is_file($tmp)) {
            unlink($tmp);
        }
    }
}
function ut_lock($uid) {
    $lock=\core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('device3:'.(int)$uid,5);
    if (!$lock) {
        uq_stop(503);
    }
    return $lock;
}
function ut_stamp($u) {
    global $origin;
    return hash('sha256',$origin."\0".$u->id."\0".$u->username."\0".$u->password);
}
function ut_valid($u,$rec,$generation) {
    if (!$u || !ut_lifetime($rec,$generation,time()) || !uq_eligible($u)) {return false;}
    $days=H8Security::days($u);
    if ($days===7 && ($rec['policy']??0)!==7) {return false;}
    if (isset($rec['policy']) && $rec['policy']!==$days) {return false;}
    return H8Security::until($rec,$days)>time() && hash_equals($rec['stamp'],ut_stamp($u));
}
function ut_cookie($value,$end) {
    if (!setcookie(UT_COOKIE,$value,['expires'=>$end,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict'])) {
        throw new RuntimeException('Cookie not set');
    }
}
function ut_binding() {
    $cookie=$_COOKIE[UT_COOKIE]??'';
    if (!is_string($cookie) || !preg_match('/^([1-9][0-9]{0,12})\.([a-f0-9]{64})$/D',$cookie,$m)) {
        return [0,''];
    }
    return [(int)$m[1],hash('sha256',$m[2])];
}
function ut_generation($record) {
    return $record['version']??'';
}
function ut_login($user,$method) {
    global $SESSION;
    unset($SESSION->wantsurl,$SESSION->ustarqrid,$SESSION->ustarqrseen,$SESSION->utproof,$SESSION->utbind);
    $SESSION->ustarqrdesktop=($method==='qr');
    complete_user_login($user,['ustar_channel'=>$method]);
    \core\session\manager::apply_concurrent_login_limit($user->id,session_id());
}
function ut_match($uid,$token,$u,$rec) {
    return $uid>0 && $rec && hash_equals($rec['browser'],$token) && ut_valid($u,$rec,ut_generation($rec));
}
function ut_csrf(){
    return '<input id="csrf" type="hidden" name="sesskey" value="'.s(sesskey()).'">';
}
function ut_script(){
    return <<<'UTJS'
<script>
const pack=b=>btoa(String.fromCharCode(...new Uint8Array(b)))
const unpack=s=>Uint8Array.from(atob(s),c=>c.charCodeAt(0))
async function enrollKey(o){
 const c=await navigator.credentials.create({publicKey:{
  challenge:unpack(o.challenge),rp:{name:'USTAR Академия',id:location.hostname},
  user:{id:unpack(o.handle),name:o.name,displayName:o.name},
  pubKeyCredParams:[{type:'public-key',alg:-7}],timeout:90000,
  authenticatorSelection:{authenticatorAttachment:'platform',residentKey:'preferred',userVerification:'required'},
  attestation:'none'
 }})
 return {client:pack(c.response.clientDataJSON),attestation:pack(c.response.attestationObject),credential:pack(c.rawId)}
}
async function proveKey(o){
 const c=await navigator.credentials.get({publicKey:{
  challenge:unpack(o.challenge),rpId:location.hostname,userVerification:'required',timeout:85000,
  allowCredentials:[{type:'public-key',id:unpack(o.credential),transports:['internal']}]
 }})
 return {client:pack(c.response.clientDataJSON),authdata:pack(c.response.authenticatorData),signature:pack(c.response.signature),credential:pack(c.rawId)}
}
const byId=id=>document.getElementById(id)
const actionButton=byId('go'), statusText=byId('status')
async function send(action,fields){
 const r=await fetch(location.pathname,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
 headers:{'X-Ustar-QR':'1'},body:new URLSearchParams({action,sesskey:byId('csrf').value,...fields})})
 if(!r.ok)throw Error('rejected')
 return r.json()
}
const enrolling=byId('go').dataset.mode==='bind'
if(!enrolling)actionButton.textContent='Войти с ключом доступа'
if(!window.PublicKeyCredential||!window.isSecureContext){
 actionButton.disabled=true
 statusText.textContent='Используйте обычный вход. Этот браузер не поддерживает ключи доступа.'
}
actionButton.onclick=async()=>{
 actionButton.disabled=true
 statusText.textContent='Подтвердите действие на устройстве…'
 try{
  if(enrolling){
   const o=JSON.parse(byId('options').value)
   const result=await send('bind',await enrollKey(o))
   if(result.state!=='bound')throw Error()
   location.replace('?device=1')
  }else{
   const o=await send('challenge',{purpose:'resume'})
   if(!o.credential)throw Error()
   const result=await send('resume',await proveKey(o))
   if(result.state!=='done')throw Error()
   location.replace('/')
  }
 }catch(e){
  statusText.textContent=enrolling?'Ключ не подключён. Вернитесь в управление и повторите настройку.':'Подтверждение не выполнено. Проверьте ключ в разделе «Безопасность» или войдите по паролю.'
  actionButton.disabled=enrolling
 }
}

</script>
UTJS;
}
if (!class_exists(\lbuchs\WebAuthn\WebAuthn::class) || !extension_loaded('openssl') ||
    ($post && (int)($_SERVER['CONTENT_LENGTH']??0)>64000)) {
    uq_stop();
}

if (!$post && optional_param('desktop',0,PARAM_BOOL)) {
    if ($_SERVER['REQUEST_METHOD']!=='GET' || ($_SERVER['HTTP_X_USTAR_QR']??'')!=='1' ||
            ($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin') {uq_stop();}
    if (isloggedin()) {uq_reply(['state'=>'signedin']);}
    uq_reply(['state'=>'session','key'=>sesskey(),'policy'=>'h85']);
}
if (!$post && optional_param('scan',0,PARAM_BOOL)) {
    require_login(null,false);
    $uid=(int)$USER->id;
    $u=get_complete_user_data('id',$uid);
    [$bound,$browser]=ut_binding();
    $rec=ut_current($uid);
    $why=uq_block($u);
    if ($why==='') {
        if (!empty($SESSION->ustarqrdesktop)) {
            if ($uid===$bound && ut_match($uid,$browser,$u,$rec)) {
                uq_page('Подтвердите устройство','<p>Этот сеанс открыт по QR. Подтвердите личный вход с помощью ключа в новом сеансе или войдите по паролю.</p><a href="/">В Академию</a>');
            }
            $why='Этот сеанс открыт по QR. Для сканирования выйдите на телефоне и войдите по паролю или ключу устройства.';
        }
    }
    if ($why!=='') {uq_page('Войти по QR','<p>'.s($why).'</p><a href="/">В Академию</a>');}
    if ($bound!==$uid || !ut_match($uid,$browser,$u,$rec)) {
        uq_page('Подключите телефон','<p>Для входа по QR один раз создайте ключ в этом браузере. Если ключ уже есть, откройте Академию в том браузере, где он создан.</p><a href="?device=1">Безопасность → Подключить устройство</a>');
    }
    $scanner=<<<'SCANJS'
<script>
const pack=b=>btoa(String.fromCharCode(...new Uint8Array(b)))
const unpack=s=>Uint8Array.from(atob(s),c=>c.charCodeAt(0))
async function proveKey(o){
 const c=await navigator.credentials.get({publicKey:{
  challenge:unpack(o.challenge),rpId:location.hostname,userVerification:'required',timeout:85000,
  allowCredentials:[{type:'public-key',id:unpack(o.credential),transports:['internal']}]
 }})
 return {client:pack(c.response.clientDataJSON),authdata:pack(c.response.authenticatorData),signature:pack(c.response.signature),credential:pack(c.rawId)}
}
const video=document.querySelector('video'),msg=document.getElementById('message'),retry=document.getElementById('retry')
const csrf=document.getElementById('csrf').value
const canvas=document.createElement('canvas'),ctx=canvas.getContext('2d',{willReadFrequently:true})
let stream,run=0
function stop(){
 ++run
 stream?.getTracks().forEach(t=>t.stop())
 stream=null
 video.srcObject=null
 video.hidden=true
}
function notice(text,fn,label='Открыть камеру'){
 msg.textContent=text
 retry.hidden=!fn
 retry.textContent=label
 retry.onclick=fn||null
}
async function post(action,id,extra){
 const res=await fetch(location.pathname,{method:'POST',cache:'no-store',credentials:'same-origin',redirect:'error',
 headers:{'X-Ustar-QR':'1'},body:new URLSearchParams({action,id,sesskey:csrf,...extra})})
 if(!res.ok)throw Error('session')
 return res.json()
}
async function approve(id,saved){
 stop()
 const current=run
 let challenge=saved
 notice('Подтвердите вход в Академию на своём компьютере ключом телефона.')
 try{
  if(!challenge)challenge=await post('challenge',id,{purpose:'approve'})
  if(current!==run)return
  if(!challenge.credential) return notice('QR устарел. Откройте новый код на компьютере.',openCamera)
  const proof=await proveKey(challenge)
  if(current!==run)return
  const result=await post('approve',id,proof)
  if(current!==run)return
  if(result.state==='approved')notice('Готово. Компьютер войдёт автоматически. Можно вернуться в Академию.')
  else notice('Код уже использован или истёк. Откройте новый QR.',openCamera)
 }catch(e){
  if(current!==run)return
  if(['NotAllowedError','AbortError','SecurityError'].includes(e.name)){
   notice('Телефон не подтвердил запрос. Проверьте, что открыли QR на своём компьютере.',()=>approve(id,challenge),'Подтвердить ключом')
  }else notice('Проверьте вход на телефоне и привязку в разделе «Безопасность». Затем откройте новый QR.',openCamera)
 }
}
async function openCamera(){
 stop()
 const current=run
 notice('Разрешите доступ к камере.')
 try{
  const camera=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'},width:{ideal:1280}},audio:false})
  if(current!==run){camera.getTracks().forEach(t=>t.stop());return}
  stream=camera
  video.hidden=false
  video.srcObject=camera
  await video.play()
  if(current!==run)return
  notice('Наведите камеру на QR на своём компьютере.')
  const until=Date.now()+90000
  function frame(){
   if(current!==run)return
   if(Date.now()>until){stop();notice('Камера остановлена.',openCamera);return}
   try{
    if(video.readyState>=2 && video.videoWidth){
     const n=Math.min(video.videoWidth,video.videoHeight),size=Math.min(720,n)
     canvas.width=canvas.height=size
     ctx.drawImage(video,(video.videoWidth-n)/2,(video.videoHeight-n)/2,n,n,0,0,size,size)
     const qr=jsQR(ctx.getImageData(0,0,size,size).data,size,size,{inversionAttempts:'dontInvert'})
     if(qr){
      const match=/^USTAR8:([a-f0-9]{64})$/.exec(qr.data)
      if(match){approve(match[1]);return}
      msg.textContent='Нужен новый QR со страницы входа ustart.ru.'
     }
    }
   }catch{stop();notice('Камера не смогла прочитать изображение. Обновите страницу.',openCamera);return}
   setTimeout(frame,180)
  }
  frame()
 }catch(e){
  if(current!==run)return
  stop()
  notice(e.name==='NotAllowedError'?'Разрешите камеру для ustart.ru в настройках браузера.':'Камера недоступна. Закройте другие приложения камеры и повторите.',openCamera)
 }
}
function pause(){
 if(stream){stop();notice('Камера на паузе.',openCamera)}
}
document.addEventListener('visibilitychange',()=>{if(document.hidden)pause()})
window.addEventListener('pagehide',stop)
window.addEventListener('pageshow',e=>{if(e.persisted)notice('Камера на паузе.',openCamera)})
if(!window.PublicKeyCredential||!navigator.mediaDevices||!window.jsQR)notice('Откройте Академию в актуальной версии Safari или Chrome.')
else openCamera()

</script>
SCANJS;
    uq_page('Войти по QR',ut_csrf().'<p>Сканируйте только свой экран на <b>'.s($origin).'</b>. Не используйте присланные коды.</p><video autoplay muted playsinline hidden></video><p role="status" id="message"></p><button id="retry" hidden></button><a href="/">В Академию</a><script nonce="'.$utnonce.'" src="/local/ustar/h8qr.js"></script>'.$scanner);
}
$manage=$device || in_array($action,['enrol','bind','revoke','emergency'],true);
if ($manage) {
    require_login(null,false);
    $uid=(int)$USER->id;
    $u=get_complete_user_data('id',$uid);
    if (\core\session\manager::is_loggedinas() || !$u || isguestuser()) {
        uq_stop();
    }
    $rec=ut_current($uid);
    $link='<p><a href="?device=1">Управление устройством</a> · <a href="/">В Академию</a></p>';
    $home='<p><a href="/">Вернуться в Академию</a></p>';
    $form='<form method="post" action="'.s($path).'">'.ut_csrf();
    $days=H8Security::days($u);
    $duration=$days.' дней';
    if ($days===7) {$duration.=' · подтверждение ключом устройства';}
    $panel='';
    if (!$post) {
        $panel='<hr>'.H8Security::history().'<details><summary>Экстренное завершение всех сеансов</summary>'.
          '<p>Будет отозван ключ и закрыты все веб-сеансы Академии, включая этот. Понадобится пароль.</p>'.
          $form.'<label><input style="width:auto" type="checkbox" name="confirmall" value="1" required> Завершить все сеансы</label>'.
          '<button style="background:#8c273b" name="action" value="emergency">Выйти на всех устройствах</button></form></details>';
    }
    if ($post && in_array($action,['revoke','emergency'],true)) {
        if ($action==='emergency' && !optional_param('confirmall',0,PARAM_BOOL)) {uq_stop();}
        $lock=ut_lock($uid);
        try {
            $file=ut_path($uid);
            if (is_file($file) && !unlink($file)) {
                throw new RuntimeException('Revoke failed');
            }
            unset($SESSION->utproof,$SESSION->utbind);
        } finally {
            $lock->release();
        }
        if (ut_binding()[0]===$uid) {
            ut_cookie('',time()-3600);
        }
        \core\session\manager::destroy_user_sessions($uid,session_id());
        if ($action==='emergency') {
            require_logout();
            uq_page('Сеансы завершены','<p>Ключ отозван. Войдите по паролю.</p><a href="/login/index.php">Войти</a>');
        }
        uq_page('Доступ отозван','<p>Остальные сеансы завершены. На этом устройстве вы остались в Академии.</p>'.$home);
    }
    if (!$post && !uq_eligible($u) && $rec) {
        uq_page('Безопасность','<p>'.s(uq_block($u)).' Можно отозвать старый ключ.</p>'.$form.'<button name="action" value="revoke">Отозвать ключ и завершить остальные сеансы</button></form>'.$panel.$home);
    }
    if (!$post && !uq_eligible($u)) {
        uq_page('Безопасность','<p>'.s(uq_block($u)).'</p>'.$panel.$home);
    }
    if (!uq_eligible($u) || empty($u->password)) {
        uq_stop();
    }
    if (!$post) {
        $valid=ut_valid($u,$rec,ut_generation($rec));
        $info=$valid?'Ключ действует до '.s(userdate(H8Security::until($rec,$days))).'.':'Действующей привязки нет.';
        [$localid,$browser]=ut_binding();
        $here=$valid && $localid===$uid && ut_match($uid,$browser,$u,$rec);
        if ($valid) {$info.= $here?' Ключ подключён в этом браузере.':' Ключ подключён в другом браузере.';}
        $revoke=$rec?$form.'<button name="action" value="revoke">Отозвать ключ и завершить остальные сеансы</button></form>':'';
        $add=empty($SESSION->ustarqrdesktop)?$form.'<input type="hidden" name="logintoken" value="'.s(\core\session\manager::get_login_token()).'"><label>Подтвердите пароль Академии<input type="password" name="password" autocomplete="current-password" required></label><button name="action" value="enrol">Подключить это устройство</button></form>':'<p>Для привязки войдите по паролю на личном телефоне.</p>';
        if ($here) {$add='<p><a href="?scan=1">Открыть сканер QR</a></p>';}
        uq_page('Безопасность · Доверенное устройство','<strong>'.s(fullname($u)).'</strong><p>'.$info.'</p><p>Один браузер на '.$duration.'. Новая привязка заменит старую. Используйте только личное устройство с блокировкой экрана. Обычный выход сохранит привязку.</p>'.$add.$revoke.$panel.$home);
    }
    if (!empty($SESSION->ustarqrdesktop)) {
        uq_stop();
    }
    if ($action==='enrol') {
        unset($SESSION->utbind);
        $why=null;
        $token=required_param('logintoken',PARAM_RAW);
        $ok=$token!=='' && ($verified=authenticate_user_login($u->username,required_param('password',PARAM_RAW),false,$why,$token))
            && (int)$verified->id===$uid;
        unset($_POST['password'],$_REQUEST['password']);
        if (!$ok) {
            uq_page('Не удалось подтвердить пароль',$link);
        }
        $u=get_complete_user_data('id',$uid);
        if (!uq_eligible($u)) {
            uq_stop();
        }
        $c=base64_encode(random_bytes(32));
        $SESSION->utbind=['c'=>$c,'uid'=>$uid,'until'=>time()+120,'stamp'=>ut_stamp($u),'days'=>$days,'prior'=>ut_generation($rec)];
        $o=['challenge'=>$c,'handle'=>base64_encode(random_bytes(32)),'name'=>$u->username,'admin'=>$days===7];
        uq_page('Создание ключа','<p>'.($days===7?'Подтвердите действие с помощью Face ID, отпечатка или PIN устройства.':'Подтвердите действие с помощью PIN-кода или биометрии устройства.').'</p>'.ut_csrf().'<input type="hidden" id="options" value="'.s(json_encode($o)).'"><button id="go" data-mode="bind">Создать ключ на '.$duration.'</button><p id="status" role="status"></p>'.$link.ut_script());
    }
    if ($action!=='bind' || ($_SERVER['HTTP_X_USTAR_QR']??'')!=='1') {
        uq_stop();
    }
    $bind=$SESSION->utbind??[];
    unset($SESSION->utbind);
    if (($bind['days']??0)!==$days || ($bind['until']??0)<=time() || $bind['uid']!==$uid || !hash_equals($bind['stamp'],ut_stamp($u))) {
        uq_stop();
    }
    try {
        $registration=ut_create($origin,ut_raw('client'),ut_raw('attestation',24000),base64_decode($bind['c']),ut_raw('credential'),$days===7);
    } catch (Throwable $ex) {
        uq_stop();
    }
    $secret=bin2hex(random_bytes(32));
    $now=time();
    $entry=['version'=>bin2hex(random_bytes(16)),'browser'=>hash('sha256',$secret),'stamp'=>$bind['stamp'],
        'created'=>$now,'end'=>$now+$days*86400,'policy'=>$days,'key'=>$registration->credentialPublicKey,
        'credential'=>base64_encode($registration->credentialId),'counter'=>(int)$registration->signatureCounter];
    $lock=ut_lock($uid);
    try {
        $currentuser=get_complete_user_data('id',$uid);
        if (!uq_eligible($currentuser) || H8Security::days($currentuser)!==$days || !hash_equals($bind['stamp'],ut_stamp($currentuser))) {uq_stop();}
        if ($bind['prior']!==ut_generation(ut_current($uid))) {
            throw new RuntimeException('Changed binding');
        }
        ut_save($uid,$entry);
    } finally {
        $lock->release();
    }
    ut_cookie($uid.'.'.$secret,$entry['end']);
    uq_reply(['state'=>'bound']);
}
if (!$post) {
    $links='<p><a href="?device=1">Настроить или отозвать доверие</a></p><p><a href="/login/index.php">Вход по паролю</a></p>';
    uq_page('Вход на личном устройстве',ut_csrf().'<button id="go">Подтвердить</button><p id="status" role="status"></p>'.$links.ut_script());
}
if (($_SERVER['HTTP_X_USTAR_QR']??'')!=='1' || !in_array($action,['start','poll','cancel','consume','challenge','approve','resume'],true)) {
    uq_stop();
}
$phone=$action==='approve';
if (in_array($action,['challenge','approve','resume'],true)) {
    [$uid,$browser]=ut_binding();
    if (!$uid || (isloggedin() && (int)$USER->id!==$uid) || !empty($SESSION->ustarqrdesktop)) {
        uq_stop();
    }
    $purpose=$action==='challenge'?required_param('purpose',PARAM_ALPHA):$action;
    if (!in_array($purpose,['resume','approve'],true)) {
        uq_stop();
    }
    $target='';
    if ($purpose==='approve') {
        if (!isloggedin() || (int)$USER->id!==$uid) {uq_stop();}
        $id=required_param('id',PARAM_RAW);
        if (!preg_match('/^[a-f0-9]{64}$/D',$id)) {uq_stop();}
        $target=hash('sha256','USTAR8:'.$id);
    }
    $u=get_complete_user_data('id',$uid);
    $rec=ut_current($uid);
    if (!ut_match($uid,$browser,$u,$rec)) {
        uq_stop();
    }
    if ($action==='challenge') {
        if ($purpose==='approve') {
            $pendingfile=make_temp_directory('ustar_harmony_qr84').'/pending.json';
            $pending=is_file($pendingfile)?json_decode(file_get_contents($pendingfile),true,512,JSON_THROW_ON_ERROR):[];
            $entry=$pending[hash('sha256',$id)]??[];
            if (($entry['end']??0)<=time() || !empty($entry['uid'])) {uq_reply(['state'=>'expired']);}
        }
        $c=base64_encode(random_bytes(32));
        $SESSION->utproof=['nonce'=>$c,'until'=>time()+90,'version'=>$rec['version'],'purpose'=>$purpose,'target'=>$target];
        uq_reply(['challenge'=>$c,'credential'=>$rec['credential'],'admin'=>H8Security::days($u)===7]);
    }
    $proof=$SESSION->utproof??[];
    unset($SESSION->utproof);
    if (!ut_bound_proof($proof,$purpose,$target,$rec['version'],time()) || !hash_equals(base64_decode($rec['credential']),ut_raw('credential'))) {
        uq_stop();
    }
    try {
        $counter=ut_verify($origin,ut_raw('client'),ut_raw('authdata'),ut_raw('signature'),$rec['key'],base64_decode($proof['nonce']),$rec['counter']);
    } catch (Throwable $ex) {
        uq_stop();
    }
    $lock=ut_lock($uid);
    try {
        $latest=ut_current($uid);
        $good=$rec===$latest && ut_match($uid,$browser,$u,$latest);
        if ($good) {
            $rec['counter']=$counter;
            ut_save($uid,$rec);
        }
    } finally {
        $lock->release();
    }
    if (!$good) {
        uq_stop();
    }
    $generation=$rec['version'];
    if ($purpose==='resume') {
        if (!isloggedin()) {
            $guard=ut_lock($uid);
            try {
                $fresh=get_complete_user_data('id',$uid);
                if (!ut_match($uid,$browser,$fresh,ut_current($uid)) || ut_generation(ut_current($uid))!==$generation) {uq_stop();}
                ut_login($fresh,'passkey');
            } finally {$guard->release();}
        }
        uq_reply(['state'=>'done']);
    }
} else if (isloggedin()) {
    uq_stop();
}
$now = time();
$dir = make_temp_directory('ustar_harmony_qr84');
$phone = in_array($action, ['approve','deny'], true);
if ($action === 'start') {
    if (($SESSION->ustarqrnext ?? 0) > $now) {
        uq_reply(['state'=>'busy','message'=>'Подождите несколько секунд и повторите.']);
    }
    $SESSION->ustarqrnext = $now + 5;
    $id = bin2hex(random_bytes(32));
} else {
    $id = required_param('id', PARAM_RAW);
    if (!preg_match('/^[a-f0-9]{64}$/D', $id) ||
            (!$phone && !hash_equals($SESSION->ustarqrid ?? '',hash('sha256',$id)))) {
        uq_stop();
    }
}
$idx = hash('sha256',$id);
$ip = hash('sha256',getremoteaddr());
$lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('harmonyquick84',3);
if (!$lock) {
    uq_stop(503);
}
$file = $dir.'/pending.json';
$result = ['state'=>'expired'];
$account = null;
try {
    $data = is_file($file) ? json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR) : [];
    $old = $data;
    foreach ($data as $k=>$rec) {
        if ($rec['end'] <= $now) {
            unset($data[$k]);
        }
    }
    if ($action === 'start') {
        unset($data[$SESSION->ustarqrid ?? '']);
        if (count($data) >= 500 || count(array_filter($data, fn($v)=>$v['ip']===$ip))>=40) {
            $result = ['state'=>'busy','message'=>'Много запросов. Повторите через две минуты.'];
        } else {
            $data[$idx]=['end'=>$now+90,'ip'=>$ip];
            $SESSION->ustarqrid=$idx;
            $result=['state'=>'pending','nonce'=>$id,'ticket'=>'USTAR8:'.$id,'ttl'=>90];
        }
    } else if (isset($data[$idx])) {
        $rec=$data[$idx];
        if ($action==='cancel') {
            unset($data[$idx]);
            $result=['state'=>'cancelled'];
        } else if ($action==='approve' && empty($rec['uid'])) {
                $data[$idx]['uid']=$uid;
                $data[$idx]['generation']=$generation;
                $data[$idx]['end']=min($rec['end'],$now+40);
                $result=['state'=>'approved'];
        } else if (!$phone && !empty($rec['uid'])) {
            $u=get_complete_user_data('id',$rec['uid']);
            if (!ut_valid($u,ut_current($rec['uid']),$rec['generation'])) {
                unset($data[$idx]);
            } else if ($action==='poll') {
                $SESSION->ustarqrseen=$idx;
                $result=['state'=>'ready'];
            } else if ($action==='consume' && ($SESSION->ustarqrseen ?? '')===$idx) {
                unset($data[$idx]);
                $account=$u;
                $approvedversion=$rec['generation'];
            }
        } else if ($action==='poll') {
            $result=['state'=>'pending'];
        }
    }
    if ($data!==$old) {
        $tmp=tempnam($dir,'save');
        $bytes=json_encode($data,JSON_THROW_ON_ERROR);
        if (!$tmp || file_put_contents($tmp,$bytes)!==strlen($bytes) || !rename($tmp,$file)) {
            throw new RuntimeException('QR state unavailable');
        }
    }
} finally {
    $lock->release();
}

if ($account) {
    $guard=ut_lock($account->id);
    try {
    $fresh=get_complete_user_data('id',$account->id);
    if (!ut_valid($fresh,ut_current($account->id),$approvedversion)) {
        uq_stop();
    }
    ut_login($fresh,'qr');
    } finally {$guard->release();}
    uq_reply(['state'=>'done','url'=>$origin.'/']);
}
uq_reply($result);
