<?php
require_once __DIR__.'/message.php';
function count_valid(string $p,array $s):int{return (int)scalar("SELECT COUNT(*) FROM park_violations WHERE plate=? AND state='valid' AND restriction_id IS NULL AND occurred_at>=?",[$p,cutoff((int)$s['period_days'])]);}
function refresh_candidate(string $p,array $s):void{
 global $db;
 $n=count_valid($p,$s);$r=one("SELECT id,state FROM park_restrictions WHERE plate=? AND state IN('pending','approved','active','release_due') ORDER BY id DESC LIMIT 1",[$p]);
 $v=one('SELECT exempt FROM park_vehicles WHERE plate=? AND active=1',[$p]);$eligible=empty($v['exempt'])&&$n>=(int)$s['threshold_count'];
 if($r&&$r['state']==='pending'&&!$eligible)q("UPDATE park_restrictions SET state='cancelled',note='누적기준 미달 또는 예외차량' WHERE id=?",[$r['id']]);
 if(!$r&&$eligible){
  q("INSERT INTO park_restrictions(plate,state) VALUES(?,'pending')",[$p]);
  $rid=(int)$db->lastInsertId();
  enqueue_admin_notice('admin_threshold',$rid,$p,admin_threshold_body($p,$n,$s));
 }
}
function save_photo(array $f):array{
 global $cfg;
 if(($f['error']??1)!==UPLOAD_ERR_OK||!is_uploaded_file($f['tmp_name'])||$f['size']>8*1024*1024)throw new RuntimeException('사진 업로드 오류 또는 8MB 제한 초과');
 $info=@getimagesize($f['tmp_name']);if(!$info||$info[0]*$info[1]>18000000||!in_array($info['mime'],['image/jpeg','image/png','image/webp'],true))throw new RuntimeException('JPEG, PNG, WebP 사진만 허용합니다.');
 $im=@imagecreatefromstring(file_get_contents($f['tmp_name']));if(!$im)throw new RuntimeException('이미지를 읽을 수 없습니다.');
 $w=imagesx($im);$h=imagesy($im);$scale=min(1,1600/max($w,$h));$dw=max(1,(int)round($w*$scale));$dh=max(1,(int)round($h*$scale));
 $out=imagecreatetruecolor($dw,$dh);imagefill($out,0,0,imagecolorallocate($out,255,255,255));imagecopyresampled($out,$im,0,0,0,0,$dw,$dh,$w,$h);imagedestroy($im);
 $webp=function_exists('imagewebp')&&(imagetypes()&IMG_WEBP);$ext=$webp?'webp':'jpg';$mime=$webp?'image/webp':'image/jpeg';
 $filename=bin2hex(random_bytes(20)).'.'.$ext;$path=rtrim($cfg['photo_dir'],'/').'/'.$filename;
 try{
  if(!is_dir($cfg['photo_dir'])||!is_writable($cfg['photo_dir']))throw new RuntimeException('사진저장소 권한 확인');
  // 품질 하한을 유지하고 목표를 초과해도 증거의 가독성 우선.
  foreach([82,76,70] as $quality){$ok=$webp?imagewebp($out,$path,$quality):imagejpeg($out,$path,$quality);clearstatcache(true,$path);if(!$ok)throw new RuntimeException('사진 저장 실패');if(filesize($path)<=250000)break;}
  chmod($path,0600);$bytes=filesize($path);if(!$bytes)throw new RuntimeException('사진 저장 실패');
  return ['filename'=>$filename,'mime'=>$mime,'bytes'=>$bytes,'sha256'=>hash_file('sha256',$path)];
 }catch(Throwable $e){if(is_file($path))unlink($path);throw $e;}finally{imagedestroy($out);}
}
function register_violation(array $u):int{
 global $db,$cfg;
 $p=plate(post('plate'));$key=post('request_key');if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('요청키 오류');
 $s=settings();$type=one('SELECT * FROM park_violation_types WHERE id=? AND active=1',[(int)post('type')]);$loc=one('SELECT * FROM park_locations WHERE id=? AND active=1',[(int)post('location')]);
 if(!$type||!$loc)throw new RuntimeException('위반유형과 장소를 선택하세요.');
 $memo=clip(post('memo'),500);if($type['needs_memo']&&!$memo)throw new RuntimeException('기타 위반사유를 입력하세요.');
 $files=[];$up=$_FILES['photos']??[];if(!isset($up['name'])||!is_array($up['name']))throw new RuntimeException('현장사진을 첨부하세요.');
 $n=count($up['name']);if($n<2||$n>3)throw new RuntimeException('번호판 사진과 위반현장 사진을 모두 등록하세요. (2~3장)');
 try{
  $db->beginTransaction();lock_plate($p);
  $old=one('SELECT id,guard_id FROM park_violations WHERE request_key=?',[$key]);if($old){if((int)$old['guard_id']!==(int)$u['id'])throw new RuntimeException('요청키 충돌');$db->commit();return (int)$old['id'];}
  $car=one('SELECT exempt FROM park_vehicles WHERE plate=? AND active=1',[$p]);if(!empty($car['exempt']))throw new RuntimeException('단속 예외차량입니다. 관리자에게 확인하세요.');
  $dup=one("SELECT id FROM park_violations WHERE plate=? AND type_id=? AND state='valid' AND occurred_at>=? ORDER BY id DESC LIMIT 1",[$p,$type['id'],date('Y-m-d H:i:s',time()-(int)$s['duplicate_minutes']*60)]);
  if($dup&&(int)$s['duplicate_minutes']>0)throw new RuntimeException('설정시간 내 동일 차량·위반종류 단속이 이미 존재합니다.');
  // 전체 저장용량 검사 직렬화
  one('SELECT id FROM park_settings WHERE id=1 FOR UPDATE');
  for($i=0;$i<$n;$i++){if($up['error'][$i]===UPLOAD_ERR_NO_FILE)continue;$f=[];foreach(['name','tmp_name','error','size'] as $k)$f[$k]=$up[$k][$i];$files[]=save_photo($f);}
  if(count($files)<2)throw new RuntimeException('번호판 사진과 위반현장 사진을 모두 등록하세요.');
  if(usage_bytes()+array_sum(array_column($files,'bytes'))>quota_bytes())throw new RuntimeException('사진 할당량을 초과했습니다. 관리자에게 문의하세요.');
  $count=count_valid($p,$s)+1;$t=bin2hex(random_bytes(16));$now=date('Y-m-d H:i:s');
  $ocr=clip(post('ocr_raw'),500);$mode=in_array(post('ocr_mode'),['auto','corrected','manual'],true)?post('ocr_mode'):'manual';
  q('INSERT INTO park_violations(request_key,plate,type_id,type_name,location_id,location_name,memo,ocr_raw,ocr_mode,guard_id,occurred_at,count_at_registration,token_hash,token_expires) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$key,$p,$type['id'],$type['name'],$loc['id'],$loc['name'],$memo,$ocr,$mode,$u['id'],$now,$count,hash('sha256',$t),date('Y-m-d H:i:s',time()+(int)$s['link_days']*86400)]);
  $id=(int)$db->lastInsertId();foreach($files as $f)q('INSERT INTO park_photos(violation_id,filename,mime,bytes,sha256) VALUES(?,?,?,?,?)',[$id,$f['filename'],$f['mime'],$f['bytes'],$f['sha256']]);
  $v=one('SELECT * FROM park_violations WHERE id=?',[$id]);enqueue('violation:'.$id,'violation',$p,violation_body($v,$s,$t));
  if($count===(int)$s['threshold_count']-1)enqueue('warning:'.$id,'warning',$p,"[차량출입 제한 사전경고]\n차량번호 : $p\n누적횟수 : {$count}회 / {$s['threshold_count']}회\n추가 위반 시 차량출입이 제한될 수 있으니 주의 바랍니다.\n단속내역 확인 : ".url_for_token($t)."\n관리사무소 드림");
  refresh_candidate($p,$s);audit('violation_create',(string)$id,$mode,(int)$u['id']);$db->commit();return $id;
 }catch(Throwable $ex){if($db->inTransaction())$db->rollBack();foreach($files as $f){$path=$cfg['photo_dir'].'/'.$f['filename'];if(is_file($path))unlink($path);}throw $ex;}
}
function cancel_violation(int $id,string $reason,int $uid):void{
 global $db;if(!$reason)throw new RuntimeException('취소사유 필수');
 $v=one('SELECT * FROM park_violations WHERE id=?',[$id]);if(!$v)throw new RuntimeException('단속내역 없음');
 lock_plate($v['plate']);$v=one('SELECT * FROM park_violations WHERE id=? FOR UPDATE',[$id]);
 if($v['state']!=='valid')return;
 q("UPDATE park_violations SET state='cancelled',cancel_reason=?,cancelled_by=? WHERE id=?",[clip($reason,500),$uid,$id]);
 q("UPDATE park_message_logs SET state='skipped',result_code='CANCELLED' WHERE event_key IN(?,?) AND state='queued'",['violation:'.$id,'warning:'.$id]);
 if($v['restriction_id']){
  $r=one('SELECT * FROM park_restrictions WHERE id=?',[$v['restriction_id']]);
  if($r&&in_array($r['state'],['approved','active','release_due'],true)){
   $left=(int)scalar("SELECT COUNT(*) FROM park_violations WHERE restriction_id=? AND state='valid'",[$r['id']]);
   if($left<(int)$r['threshold_at_approval']){
    if($r['state']==='approved'){q("UPDATE park_restrictions SET state='cancelled',note='단속취소로 기준 미달' WHERE id=?",[$r['id']]);q('UPDATE park_violations SET restriction_id=NULL WHERE restriction_id=?',[$r['id']]);}
    else q("UPDATE park_restrictions SET state='release_due',note='단속취소: 즉시 차단기 해제 확인 필요' WHERE id=?",[$r['id']]);
   }
  }
 }
 refresh_candidate($v['plate'],settings());audit('violation_cancel',(string)$id,$reason,$uid);
}
function restriction_action(int $id,string $act,int $uid):void{
 global $db;$r=one('SELECT * FROM park_restrictions WHERE id=?',[$id]);if(!$r)throw new RuntimeException('제한 내역 없음');
 lock_plate($r['plate']);$r=one('SELECT * FROM park_restrictions WHERE id=? FOR UPDATE',[$id]);$p=$r['plate'];$s=settings();
 if($act==='approve'&&$r['state']==='pending'){
  $v=one('SELECT exempt FROM park_vehicles WHERE plate=? AND active=1',[$p]);if(!empty($v['exempt']))throw new RuntimeException('예외차량입니다.');
  if(count_valid($p,$s)<(int)$s['threshold_count'])throw new RuntimeException('현재 누적기준 미달');
  q("UPDATE park_restrictions SET state='approved',approved_at=NOW(),approved_by=?,duration_days=?,threshold_at_approval=? WHERE id=?",[$uid,$s['restriction_days'],$s['threshold_count'],$id]);
  q("UPDATE park_violations SET restriction_id=? WHERE plate=? AND state='valid' AND restriction_id IS NULL AND occurred_at>=?",[$id,$p,cutoff((int)$s['period_days'])]);
 }elseif($act==='gate'&&$r['state']==='approved'){
  $n=(int)scalar("SELECT COUNT(*) FROM park_violations WHERE restriction_id=? AND state='valid'",[$id]);
  if($n<(int)$r['threshold_at_approval'])throw new RuntimeException('현재 기준 미달: 승인취소 후 재검토');
  $start=date('Y-m-d H:i:s');$end=date('Y-m-d H:i:s',time()+(int)$r['duration_days']*86400);
  q("UPDATE park_restrictions SET state='active',starts_at=?,ends_at=?,gate_by=? WHERE id=?",[$start,$end,$uid,$id]);
  enqueue('restriction:'.$id,'restriction',$p,"[차량출입 제한 확정 안내]\n차량번호 : $p\n제한기간 : $start ~ $end\n제한사유 : 주차위반 누적\n주차관리규정에 따라 위 기간 동안 해당 차량의 출입이 제한됨을 안내드립니다.\n관리사무소 드림");
 }elseif($act==='release'&&in_array($r['state'],['active','release_due'],true)){
  $now=date('Y-m-d H:i:s');q("UPDATE park_restrictions SET state='released',released_at=?,release_by=? WHERE id=?",[$now,$uid,$id]);enqueue('release:'.$id,'release',$p,"[차량출입 제한 해제 안내]\n차량번호 : $p\n해제일시 : $now\n해당 차량의 출입제한이 해제되었습니다.\n주차관리규정을 준수하여 주시기 바랍니다.\n관리사무소 드림");refresh_candidate($p,$s);
 }elseif($act==='cancel'&&$r['state']==='approved'){
  q("UPDATE park_restrictions SET state='cancelled',note='승인 취소' WHERE id=?",[$id]);q('UPDATE park_violations SET restriction_id=NULL WHERE restriction_id=?',[$id]);refresh_candidate($p,$s);
 }else throw new RuntimeException('현재 상태에서 처리할 수 없습니다.');
 audit('restriction_'.$act,(string)$id,$p,$uid);
}
function expire_restrictions():void{q("UPDATE park_restrictions SET state='release_due' WHERE state='active' AND ends_at<=NOW()");}
