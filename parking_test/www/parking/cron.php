<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require __DIR__.'/common.php';require __DIR__.'/logic.php';
if((int)scalar("SELECT GET_LOCK('park_cron_v1',0)")!==1)exit;
try{
 expire_restrictions();q("DELETE FROM park_login_limits WHERE window_start<DATE_SUB(NOW(),INTERVAL 1 DAY)");$s=settings();
 // 만료 이미지 삭제: 분쟁 중인 단속 및 확정/진행 중인 제재 증거는 보존
 foreach(all("SELECT p.id,p.filename,p.violation_id FROM park_photos p JOIN park_violations v ON v.id=p.violation_id WHERE p.deleted_at IS NULL AND p.created_at<? AND NOT EXISTS(SELECT 1 FROM park_appeals a WHERE a.violation_id=v.id AND a.state='open') AND NOT EXISTS(SELECT 1 FROM park_restrictions r WHERE r.id=v.restriction_id AND r.state IN('approved','active','release_due')) LIMIT 500",[cutoff((int)$s['retention_days'])]) as $ph){
  $v=one('SELECT plate FROM park_violations WHERE id=?',[$ph['violation_id']]);if(!$v)continue;
  $db->beginTransaction();try{lock_plate($v['plate']);$hold=one("SELECT a.id FROM park_appeals a WHERE a.violation_id=? AND a.state='open'",[$ph['violation_id']]);$hold2=one("SELECT r.id FROM park_restrictions r JOIN park_violations v ON v.restriction_id=r.id WHERE v.id=? AND r.state IN('approved','active','release_due')",[$ph['violation_id']]);if(!$hold&&!$hold2&&preg_match('/^[a-f0-9]{40}\.(jpg|webp)$/D',$ph['filename'])){$path=$cfg['photo_dir'].'/'.$ph['filename'];if(!is_file($path)||unlink($path))q('UPDATE park_photos SET deleted_at=NOW() WHERE id=?',[$ph['id']]);}$db->commit();}catch(Throwable $e){$db->rollBack();}
 }
 q("UPDATE park_message_logs SET state='unknown',result_code='CHECK_PROVIDER_TIMEOUT' WHERE state='sending' AND updated_at<DATE_SUB(NOW(),INTERVAL 10 MINUTE)");
 send_pending(30);
 echo date('c')." parking maintenance complete\n";
}finally{scalar("SELECT RELEASE_LOCK('park_cron_v1')");}
