<?php
require __DIR__.'/common.php';
if(!extension_loaded('mbstring')||!extension_loaded('gd')||!extension_loaded('pdo_mysql'))exit('PHP mbstring, GD, pdo_mysql 확장 필요');
$done=false;try{$done=(int)scalar('SELECT COUNT(*) FROM park_users')>0;}catch(Throwable $e){}
if($done)exit('초기 설치가 끝났습니다. 보안을 위해 setup.php를 삭제하세요.');
$key=(string)$cfg['setup_key'];
if(strlen($key)<32||str_starts_with($key,'CHANGE_'))exit('private_config의 setup_key를 32자 이상의 무작위 값으로 변경하세요.');
$err='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
 check_csrf();if(!hash_equals($key,post('key')))throw new RuntimeException('설치키 불일치');
 $name=post('username');$password=post('password');
 if(!preg_match('/^[a-zA-Z0-9_.-]{4,40}$/',$name)||strlen($password)<12)throw new RuntimeException('아이디 4자 이상, 비밀번호 12자 이상');
 if(!is_dir($cfg['photo_dir'])&&!mkdir($cfg['photo_dir'],0700,true))throw new RuntimeException('사진 폴더 생성 실패');
 if(!is_writable($cfg['photo_dir']))throw new RuntimeException('사진 폴더 쓰기 권한 확인');
 $real=realpath($cfg['photo_dir']);$expected=realpath($root.'/private_storage/parking/photos');if(!$real||!$expected||$real!==$expected||$expected!==$cfg['photo_dir'])throw new RuntimeException('사진 저장소 경로를 확인하세요.');
 $sql=file_get_contents($root.'/private_config/parking_schema.sql');foreach(explode(';',$sql) as $st){if(trim($st)!=='')$db->exec($st);}
 $db->beginTransaction();one('SELECT id FROM park_settings WHERE id=1 FOR UPDATE');
 if((int)scalar('SELECT COUNT(*) FROM park_users')>0)throw new RuntimeException('이미 설치 완료');
 q('INSERT INTO park_users(username,name,password_hash,role) VALUES(?,?,?,?)',[$name,'관리자',password_hash($password,PASSWORD_DEFAULT),'admin']);$db->commit();
 header('Location: index.php?p=login');exit;
 }catch(Throwable $ex){if($db->inTransaction())$db->rollBack();$err=$ex instanceof PDOException?'DB 설치 오류: 테이블 생성 권한을 확인하세요.':$ex->getMessage();}
}
?><!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="assets/app.css"><body><main class="narrow"><section class="panel"><h1>주차관리 초기 설치</h1><p><?=e($err)?></p><form method="post"><?=csrf_field()?><label>설치 키<input type="password" name="key" required></label><label>관리자 아이디<input name="username" required minlength="4"></label><label>관리자 비밀번호 (12자 이상)<input name="password" type="password" required minlength="12"></label><button>설치 시작</button></form></section></main></body></html>
