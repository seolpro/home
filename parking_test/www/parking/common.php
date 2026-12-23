<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Seoul');
ini_set('display_errors','0');ini_set('log_errors','1');
// v1.1: parking, private_config, private_storage are siblings inside www.
$root=realpath(dirname(__DIR__));
if($root===false){http_response_code(503);exit('www 경로를 확인하세요.');}
$privateDir=$root.'/private_config';
$storageDir=$root.'/private_storage/parking';
$photoDir=$storageDir.'/photos';
// Require explicit deny rules on each of these directories.
// Actual HTTP access must additionally be checked using the supplied harmless probe files.
foreach([$privateDir,$storageDir,$photoDir] as $protectedDir){
 $rules=$protectedDir.'/.htaccess';
 if(!is_dir($protectedDir)||realpath($protectedDir)!==$protectedDir||!is_file($rules)||!is_readable($rules)){
  http_response_code(503);exit('주차관리 비공개 폴더/.htaccess 설치 상태를 확인하세요.');
 }
 $denyRules=file_get_contents($rules);
 if($denyRules===false||!preg_match('/^[ \t]*(?:Require[ \t]+all[ \t]+denied|Deny[ \t]+from[ \t]+all)[ \t]*\r?$/mi',$denyRules)){
  http_response_code(503);exit('비공개 폴더 접근 차단 규칙을 확인하세요.');
 }
}
$path=$privateDir.'/parking_config.php';
if(!is_file($path)){http_response_code(503);exit('/www/private_config/parking_config.php를 설치하세요.');}
$cfg=require $path;
if(!is_array($cfg)){http_response_code(503);exit('parking_config.php 배열 설정을 확인하세요.');}
// 기존 설정 파일은 덮어쓰지 않고 새 경로만 실행 중 적용합니다.
$cfg['photo_dir']=$photoDir;
// 이미 직접 입력한 DB 설정을 보존하며, 공통 DB는 미설정 또는 명시 선택 시 이용합니다.
$dsn=(string)($cfg['dsn']??'');
$oldUser=(string)($cfg['db_user']??'');
$explicitDb=$dsn!==''&&$oldUser!==''&&!str_contains($dsn,'YOUR_DB')&&$oldUser!=='YOUR_DB_USER';
$useCommon=array_key_exists('use_common_db',$cfg)?($cfg['use_common_db']===true):!$explicitDb;
if($useCommon){
 $dbPath=$privateDir.'/db_common.php';
 if(!is_file($dbPath)){http_response_code(503);exit('/www/private_config/db_common.php를 확인하세요.');}
 $dbCommon=require $dbPath;
 if(!is_array($dbCommon)){http_response_code(503);exit('공통 DB 설정 반환 배열을 확인하세요.');}
 foreach(['host','name','user','pass','charset'] as $key){
  if(!array_key_exists($key,$dbCommon)||!is_string($dbCommon[$key])||($key!=='pass'&&trim($dbCommon[$key])==='')){
   http_response_code(503);exit('공통 DB 설정의 host, name, user, pass, charset 값을 확인하세요.');
  }
 }
 if(!preg_match('/^[A-Za-z0-9_]+$/D',$dbCommon['charset'])||preg_match('/[;\r\n]/',$dbCommon['host'].$dbCommon['name'])){
  http_response_code(503);exit('공통 DB 설정 형식을 확인하세요.');
 }
 $cfg['dsn']='mysql:host='.$dbCommon['host'].';dbname='.$dbCommon['name'].';charset='.$dbCommon['charset'];
 $cfg['db_user']=$dbCommon['user'];
 $cfg['db_password']=$dbCommon['pass'];
 unset($dbCommon);
}elseif(!$explicitDb){http_response_code(503);exit('parking_config.php의 DB 접속정보를 확인하세요.');}
$isCli=PHP_SAPI==='cli';
if(!$isCli){
 if(!empty($cfg['https_required']) && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off')) {http_response_code(403);exit('HTTPS로 접속하세요.');}
 header('Cache-Control: no-store, private');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');
 session_name('PARKSESSID');session_set_cookie_params(['lifetime'=>0,'path'=>rtrim(parse_url($cfg['base_url'],PHP_URL_PATH)?:'/','/').'/','secure'=>!empty($cfg['https_required']),'httponly'=>true,'samesite'=>'Lax']);session_start();
}
try{$db=new PDO($cfg['dsn'],$cfg['db_user'],$cfg['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$db->exec("SET time_zone='+09:00'");}
catch(Throwable $e){http_response_code(503);exit('DB 연결 설정을 확인하세요.');}
function q(string $sql,array $p=[]):PDOStatement{global $db;$s=$db->prepare($sql);$s->execute($p);return $s;}
function one(string $sql,array $p=[]):?array{$r=q($sql,$p)->fetch();return $r?:null;}
function all(string $sql,array $p=[]):array{return q($sql,$p)->fetchAll();}
function scalar(string $sql,array $p=[]){return q($sql,$p)->fetchColumn();}
function e($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function post(string $k,string $d=''):string{return isset($_POST[$k])&&is_string($_POST[$k])?trim($_POST[$k]):$d;}
function get(string $k,string $d=''):string{return isset($_GET[$k])&&is_string($_GET[$k])?trim($_GET[$k]):$d;}
function clip(string $s,int $n):string{return mb_substr($s,0,$n,'UTF-8');}
function plate(string $p):string{$p=preg_replace('/[\s\-]+/u','',$p)??'';if(!preg_match('/^[가-힣]{0,4}[0-9]{1,3}[가-힣][0-9]{4}$/u',$p))throw new RuntimeException('차량번호를 확인하세요. (예: 123가4567)');return $p;}
function phone(string $s):string{$s=preg_replace('/\D/','',$s);if(!preg_match('/^01[016789][0-9]{7,8}$/',$s))throw new RuntimeException('휴대전화번호를 확인하세요.');return $s;}
function csrf():string{if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(24));return $_SESSION['csrf'];}
function csrf_field():string{return '<input type="hidden" name="csrf" value="'.e(csrf()).'">';}
function check_csrf():void{if(!hash_equals(csrf(),post('csrf')))throw new RuntimeException('보안 토큰이 만료되었습니다. 새로고침해 주세요.');}
function user():?array{if(empty($_SESSION['uid']))return null;return one('SELECT id,username,name,role FROM park_users WHERE id=? AND active=1',[(int)$_SESSION['uid']]);}
function require_user(bool $admin=false):array{$u=user();if(!$u){header('Location: index.php?p=login');exit;}if($admin&&$u['role']!=='admin'){http_response_code(403);exit('권한이 없습니다.');}return $u;}
function audit(string $a,string $subject,string $detail='',?int $uid=null):void{q('INSERT INTO park_audit_logs(user_id,action,subject,detail) VALUES(?,?,?,?)',[$uid,$a,clip($subject,100),clip($detail,500)]);}
function settings():array{return one('SELECT * FROM park_settings WHERE id=1')??throw new RuntimeException('설치가 필요합니다.');}
function go(string $p,string $msg=''):void{if($msg!=='')$_SESSION['flash']=$msg;header('Location: index.php?p='.$p);exit;}
function flash():string{$s=$_SESSION['flash']??'';unset($_SESSION['flash']);return $s;}
function lock_plate(string $p):void{q('INSERT IGNORE INTO park_plate_locks(plate) VALUES(?)',[$p]);one('SELECT plate FROM park_plate_locks WHERE plate=? FOR UPDATE',[$p]);}
function cutoff(int $days):string{return date('Y-m-d H:i:s',time()-$days*86400);}
function quota_bytes():int{global $cfg;return (int)$cfg['photo_quota_mb']*1000000;}
function usage_bytes():int{return (int)scalar('SELECT COALESCE(SUM(bytes),0) FROM park_photos WHERE deleted_at IS NULL');}
function url_for_token(string $t):string{global $cfg;return rtrim($cfg['base_url'],'/').'/view.php?t='.rawurlencode($t);}
function lookup_token(string $t):?array{if(!preg_match('/^[a-f0-9]{32}$/D',$t))return null;return one('SELECT * FROM park_violations WHERE token_hash=? AND token_expires>=NOW()',[hash('sha256',$t)]);}
function csrf_form(string $action):string{return '<input type="hidden" name="action" value="'.e($action).'">'.csrf_field();}
function opts(array $rows,$selected=null):string{$out='';foreach($rows as $r)$out.='<option value="'.e($r['id']).'"'.((string)$selected===(string)$r['id']?' selected':'').'>'.e($r['name']).'</option>';return $out;}
