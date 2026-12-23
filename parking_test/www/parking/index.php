<?php
declare(strict_types=1);
require __DIR__.'/common.php';require __DIR__.'/logic.php';require __DIR__.'/xlsx.php';
function valid_new_parking_password(string $password):bool{return preg_match('/\A(?=.*[A-Za-z])(?=.*[0-9])[\x21-\x7E]{8}\z/',$password)===1;}
// Store only a masked vehicle-owner name; accounts and guard names are unrelated.
function parking_mask_owner(string $name):string{
 if(!mb_check_encoding($name,'UTF-8'))return '';
 $name=preg_replace('/^\s+|\s+$/u','',clip($name,80))??'';
 if($name==='')return '';
 $masked=preg_replace('/^(\S)(\s*)\S/u','${1}${2}*',$name,1,$count);
 return $count>0?($masked??''):'*';
}
$p=get('p','');$err='';$json=($_SERVER['HTTP_X_PARKING_JSON']??'')==='1';
try{$installed=(int)scalar('SELECT COUNT(*) FROM park_users')>0;}catch(Throwable $x){$installed=false;}
if(!$installed){header('Location: setup.php');exit;}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
 check_csrf();$act=post('action');
 if($act==='login'){
  if(($_SESSION['login_after']??0)>time())throw new RuntimeException('잠시 후 다시 시도하세요.');
  $bucket=hash('sha256',($_SERVER['REMOTE_ADDR']??'unknown'));
  q('INSERT IGNORE INTO park_login_limits(bucket) VALUES(?)',[$bucket]);$db->beginTransaction();$lim=one('SELECT * FROM park_login_limits WHERE bucket=? FOR UPDATE',[$bucket]);
  if(strtotime($lim['window_start'])<=time()-600){q('UPDATE park_login_limits SET attempts=0,window_start=NOW() WHERE bucket=?',[$bucket]);$lim['attempts']=0;}
  if((int)$lim['attempts']>=12){$db->commit();throw new RuntimeException('로그인 시도가 많습니다. 10분 후 재시도하세요.');}
  $u=one('SELECT * FROM park_users WHERE username=? AND active=1',[post('username')]);if(!$u||!password_verify(post('password'),$u['password_hash'])){q('UPDATE park_login_limits SET attempts=attempts+1 WHERE bucket=?',[$bucket]);$db->commit();$_SESSION['login_after']=time()+3;throw new RuntimeException('아이디 또는 비밀번호를 확인하세요.');}
  q('DELETE FROM park_login_limits WHERE bucket=?',[$bucket]);$db->commit();
  session_regenerate_id(true);$_SESSION['uid']=$u['id'];unset($_SESSION['csrf'],$_SESSION['login_after']);audit('login',(string)$u['id'],'',(int)$u['id']);go($u['role']==='admin'?'dashboard':'guard');
 }
 $u=require_user($act!=='logout'&&$act!=='violation_add'&&$act!=='password');
 if($act==='logout'){$_SESSION=[];session_destroy();go('login');}
 if($act==='password'){$pw=post('new_password');$old=one('SELECT password_hash FROM park_users WHERE id=?',[$u['id']]);if(!password_verify(post('old_password'),$old['password_hash']))throw new RuntimeException('현재 비밀번호가 일치하지 않습니다.');if(!valid_new_parking_password($pw))throw new RuntimeException('새 비밀번호는 영문과 숫자를 포함한 8자리로 입력하세요.');q('UPDATE park_users SET password_hash=? WHERE id=?',[password_hash($pw,PASSWORD_DEFAULT),$u['id']]);session_regenerate_id(true);audit('password_change',(string)$u['id'],'',(int)$u['id']);go('password','비밀번호 변경 완료');}
 if($act==='violation_add'){
  $id=register_violation($u); // 등록 성공과 발송 실패는 분리
  try{send_pending(10);}catch(Throwable $x){}
  if($json){header('Content-Type: application/json');echo json_encode(['ok'=>true,'id'=>$id]);exit;}go('detail&id='.$id,'단속 등록 완료');
 }
 $uid=(int)$u['id'];
 if($act==='vehicle_save'){
  $plate=plate(post('plate'));$owner=parking_mask_owner(post('owner'));if(!$owner)throw new RuntimeException('차주명 필수');
  $tel=phone(post('phone'));$active=post('active')==='1'?1:0;$exempt=post('exempt')==='1'?1:0;
  $db->beginTransaction();lock_plate($plate);
  q('INSERT INTO park_vehicles(plate,owner,phone,building,unit,active,exempt) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE owner=VALUES(owner),phone=VALUES(phone),building=VALUES(building),unit=VALUES(unit),active=VALUES(active),exempt=VALUES(exempt)',[$plate,$owner,$tel,clip(post('building'),30),clip(post('unit'),30),$active,$exempt]);
  refresh_candidate($plate,settings());audit('vehicle_save',$plate,'',$uid);$db->commit();go('vehicles','차량정보 저장 완료 · 차주명 마스킹 적용');
 }
 if($act==='vehicle_import'){
  $f=$_FILES['csv']??[];if(($f['error']??1)!==UPLOAD_ERR_OK||$f['size']>2*1024*1024)throw new RuntimeException('2MB 이하 XLSX 또는 CSV 파일을 선택하세요.');
  $ext=strtolower(pathinfo((string)$f['name'],PATHINFO_EXTENSION));if(!in_array($ext,['xlsx','csv'],true))throw new RuntimeException('XLSX/CSV 파일만 업로드하세요.');
  if($ext==='xlsx'){$xlsxRows=read_xlsx($f['tmp_name']);$hf=fopen('php://temp','r+');foreach($xlsxRows as $rr)fputcsv($hf,$rr,',','"','');rewind($hf);$data=stream_get_contents($hf);fclose($hf);}else $data=file_get_contents($f['tmp_name']);$data=preg_replace('/^\xEF\xBB\xBF/','',$data);
  if(!mb_check_encoding($data,'UTF-8'))$data=mb_convert_encoding($data,'UTF-8','CP949');
  $h=fopen('php://temp','r+');fwrite($h,$data);rewind($h);$head=fgetcsv($h,0,',','"','');$head=array_map('trim',$head?:[]);
  $map=[];foreach(['plate'=>['차량번호','plate'],'owner'=>['차주명','성명','owner'],'phone'=>['연락처','휴대전화번호','phone'],'building'=>['동','building'],'unit'=>['호수','unit']] as $k=>$aliases){foreach($aliases as $a){$idx=array_search($a,$head,true);if($idx!==false){$map[$k]=$idx;break;}}}
  foreach(['plate','owner','phone'] as $k)if(!isset($map[$k]))throw new RuntimeException('필수 제목: 차량번호, 차주명, 연락처');
  $rows=[];$line=1;while(($r=fgetcsv($h,0,',','"',''))!==false){$line++;if(count($r)===1&&trim((string)$r[0])==='')continue;if(count($rows)>=5000)throw new RuntimeException('한 번에 5000건 이하');
   try{$p0=plate((string)($r[$map['plate']]??''));$o=parking_mask_owner((string)($r[$map['owner']]??''));if(!$o||isset($rows[$p0]))throw new RuntimeException('차주명 누락 또는 차량번호 중복');$rows[$p0]=[$p0,$o,phone((string)preg_replace('/^(1[016789][0-9]{7,8})$/','0$1',trim((string)($r[$map['phone']]??'')))),clip(trim((string)($r[$map['building']??-1]??'')),30),clip(trim((string)($r[$map['unit']??-1]??'')),30)];}catch(Throwable $x){throw new RuntimeException($line.'행: '.$x->getMessage());}}
  fclose($h);if(!$rows)throw new RuntimeException('등록할 데이터 없음');
  ksort($rows);$db->beginTransaction();foreach($rows as $r){lock_plate($r[0]);q('INSERT INTO park_vehicles(plate,owner,phone,building,unit) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE owner=VALUES(owner),phone=VALUES(phone),building=VALUES(building),unit=VALUES(unit)',$r);refresh_candidate($r[0],settings());}audit('vehicle_import','CSV',count($rows).'건',$uid);$db->commit();go('vehicles',count($rows).'건 일괄 저장 완료 (차주명 마스킹 · 기존 행 상태 유지)');
 }
 if($act==='vehicle_mask_existing'){
  $db->beginTransaction();$changed=0;
  foreach(all('SELECT id,owner FROM park_vehicles ORDER BY id FOR UPDATE') as $v){
   $masked=parking_mask_owner((string)$v['owner']);
   if($masked!==''&&$masked!==(string)$v['owner']){
    $changed+=q('UPDATE park_vehicles SET owner=? WHERE id=?',[$masked,$v['id']])->rowCount();
   }
  }
  audit('vehicle_mask_existing','vehicle_owner',$changed.'건',$uid);$db->commit();
  go('vehicles','기존 차주명 '.$changed.'건 마스킹 완료');
 }
 if($act==='cancel_violation'){$id=(int)post('id');$db->beginTransaction();cancel_violation($id,post('reason'),$uid);$db->commit();go('detail&id='.$id,'단속 취소 및 누적 재산정 완료');}
 if($act==='restriction'){
  $rid=(int)post('id');$op=post('op');
  $db->beginTransaction();restriction_action($rid,$op,$uid);$db->commit();
  if(in_array($op,['gate','release'],true)){
   $event=($op==='gate'?'restriction:':'release:').$rid;
   try{send_pending(1,$event,true);}catch(Throwable $x){}
   $m=one('SELECT state,result_code FROM park_message_logs WHERE event_key=?',[$event]);
   $label=match($m['state']??''){'accepted'=>'알림톡 API 접수','delivered'=>'수신 성공','queued'=>'알림톡 발송 대기','rejected'=>'알림톡 API 거부','skipped'=>'차주 알림 미발송','unknown','sending'=>'발송결과 확인 필요',default=>'알림톡 기록 확인 필요'};
   go('restrictions','처리 완료 · '.$label.(!empty($m['result_code'])?' ('.$m['result_code'].')':''));
  }
  go('restrictions',$op==='approve'?'제한 승인 완료. 실제 차단기 등록 완료 후 차주 알림톡을 요청합니다.':'처리 완료');
 }
 if($act==='appeal'){
  $a=one('SELECT a.*,v.plate FROM park_appeals a JOIN park_violations v ON v.id=a.violation_id WHERE a.id=?',[(int)post('id')]);if(!$a||$a['state']!=='open')throw new RuntimeException('이미 처리되었거나 없는 신청');
  $answer=clip(post('answer'),1000);$decision=post('decision');if(!$answer||!in_array($decision,['accepted','rejected'],true))throw new RuntimeException('결과와 사유를 입력하세요.');
  $db->beginTransaction();lock_plate($a['plate']);$fresh=one('SELECT state FROM park_appeals WHERE id=? FOR UPDATE',[$a['id']]);if($fresh['state']!=='open')throw new RuntimeException('이미 처리됨');
  if($decision==='accepted')cancel_violation((int)$a['violation_id'],$answer,$uid);
  q('UPDATE park_appeals SET state=?,answer=?,decided_by=?,decided_at=NOW() WHERE id=?',[$decision,$answer,$uid,$a['id']]);audit('appeal_'.$decision,(string)$a['id'],'',$uid);$db->commit();go('appeals','이의신청 처리 완료');
 }
 if($act==='settings'){
  $vals=[];foreach(['period_days'=>[1,3650],'threshold_count'=>[2,100],'restriction_days'=>[1,365],'duplicate_minutes'=>[0,1440],'retention_days'=>[1,3650],'link_days'=>[1,365]] as $k=>$range){$v=filter_var(post($k),FILTER_VALIDATE_INT);if($v===false||$v<$range[0]||$v>$range[1])throw new RuntimeException('설정 범위 확인: '.$k);$vals[]=$v;}
  q('UPDATE park_settings SET period_days=?,threshold_count=?,restriction_days=?,duplicate_minutes=?,retention_days=?,link_days=? WHERE id=1',$vals);audit('settings','policy','',$uid);go('settings','설정 저장 완료. 후보는 다음 단속/재산정 시 갱신됩니다.');
 }
 if($act==='admin_notice_save'){
  admin_notice_save(post('admin_phones'),post('admin_threshold')==='1',post('admin_appeal')==='1');
  audit('admin_notice_settings','notification','수신자 및 알림 설정 변경',$uid);go('settings','관리자 알림 설정 저장 완료');
 }
 if($act==='lookup_save'){
  $table=post('kind')==='type'?'park_violation_types':'park_locations';$name=clip(post('name'),80);if(!$name)throw new RuntimeException('명칭 필수');
  $id=(int)post('id');$active=post('active')==='1'?1:0;
  if($table==='park_violation_types'){if($id)q("UPDATE $table SET name=?,active=?,needs_memo=? WHERE id=?",[$name,$active,post('needs_memo')==='1'?1:0,$id]);else q("INSERT INTO $table(name,active,needs_memo) VALUES(?,?,?)",[$name,$active,post('needs_memo')==='1'?1:0]);}
  else {if($id)q("UPDATE $table SET name=?,active=? WHERE id=?",[$name,$active,$id]);else q("INSERT INTO $table(name,active) VALUES(?,?)",[$name,$active]);}
  audit('lookup_save',$table,$name,$uid);go('settings','항목 저장 완료');
 }
 if($act==='user_save'){
  $id=(int)post('id');$name=clip(post('name'),80);$username=post('username');$pw=post('password');$role=post('role')==='admin'?'admin':'guard';$active=post('active')==='1'?1:0;
  if(!$name||!preg_match('/^[a-zA-Z0-9_.-]{4,40}$/',$username))throw new RuntimeException('아이디 4자 이상, 이름 필수');if((!$id||$pw!=='')&&!valid_new_parking_password($pw))throw new RuntimeException('비밀번호는 영문과 숫자를 포함한 8자리로 입력하세요.');
  if($id===$uid&&(!$active||$role!=='admin'))throw new RuntimeException('자신의 관리자 권한을 해제할 수 없습니다.');
  if($id){q('UPDATE park_users SET username=?,name=?,role=?,active=? WHERE id=?',[$username,$name,$role,$active,$id]);if($pw)q('UPDATE park_users SET password_hash=? WHERE id=?',[password_hash($pw,PASSWORD_DEFAULT),$id]);}
  else q('INSERT INTO park_users(username,name,role,active,password_hash) VALUES(?,?,?,?,?)',[$username,$name,$role,$active,password_hash($pw,PASSWORD_DEFAULT)]);
  audit('user_save',$username,'',$uid);go('users','계정 저장 완료');
 }
 if($act==='test_msg'){
  if(empty(biz_config()['enabled']))throw new RuntimeException('발송 잠금을 해제하고 테스트하세요.');
  $tel=phone(post('test_phone'));$s=settings();$v=['plate'=>'123가4567','occurred_at'=>date('Y-m-d H:i:s'),'location_name'=>'지하 1층','type_name'=>'주차구역위반','count_at_registration'=>1];
  $kind=post('test_kind','violation');
  if(!in_array($kind,['violation','restriction','admin_threshold','admin_appeal'],true))throw new RuntimeException('테스트 종류를 선택하세요.');
  if(empty(biz_config()['templates'][$kind]))throw new RuntimeException('승인된 템플릿코드를 먼저 설정하세요.');
  $body=match($kind){'restriction'=>restriction_body($v['plate'],(int)$s['threshold_count'],date('Y-m-d H:i:s'),date('Y-m-d H:i:s',time()+(int)$s['restriction_days']*86400)),'admin_threshold'=>admin_threshold_body($v['plate'],(int)$s['threshold_count'],$s),'admin_appeal'=>admin_appeal_body($v,date('Y-m-d H:i:s')),default=>violation_body($v,$s,bin2hex(random_bytes(16)))};
  $ref=bin2hex(random_bytes(16));$event='test:'.$ref;
  q("INSERT INTO park_message_logs(event_key,kind,plate,phone,body,refkey,state) VALUES(?,?,?,?,?,?,?)",[$event,$kind,$v['plate'],$tel,$body,$ref,'queued']);
  audit('message_test',$ref,'',$uid);send_pending(1,$event);go('messages','테스트 발송 요청 기록 완료. 최종 수신 여부를 확인하세요.');

 }
 if($act==='send_queue'){$n=send_pending(20);go('messages','요청 처리: '.$n.'건. API 접수는 최종 수신과 다릅니다.');}
 if($act==='retry_msg'){
  $id=(int)post('id');$m=one('SELECT * FROM park_message_logs WHERE id=?',[$id]);if(!$m||!message_retry_allowed($m))throw new RuntimeException('24시간 이내 API 거부 또는 복구 가능한 미발송 출입제한 건만 재시도 가능');
  if(q("UPDATE park_message_logs SET state='queued',refkey=?,result_code=NULL WHERE id=? AND state=?",[bin2hex(random_bytes(16)),$id,$m['state']])->rowCount()!==1)throw new RuntimeException('이미 다른 요청에서 처리되었습니다.');
  audit('message_retry',(string)$id,'',$uid);send_pending(1,$m['event_key'],true);
  $result=one('SELECT state,result_code FROM park_message_logs WHERE id=?',[$id]);
  $label=restriction_notice_error_label($result['result_code']??null);
  go('messages','재시도 처리'.($label!==''?' · '.$label:''));
 }
 if($act==='message_result'){
  $id=(int)post('id');$state=post('result');if(!in_array($state,['delivered','failed'],true)||!post('note'))throw new RuntimeException('비즈뿌리오 결과 확인 후 근거를 입력하세요.');
  if(q("UPDATE park_message_logs SET state=?,result_code=? WHERE id=? AND state IN('accepted','unknown')",[$state,clip(post('note'),80),$id])->rowCount()!==1)throw new RuntimeException('확인 가능한 상태가 아닙니다.');
  audit('message_result',(string)$id,post('note'),$uid);go('messages','최종 결과 수동 확인 완료');
 }
 if($act==='recalc'){
  foreach(all("SELECT DISTINCT plate FROM park_violations WHERE occurred_at>=?",[cutoff((int)settings()['period_days'])]) as $r){$db->beginTransaction();lock_plate($r['plate']);refresh_candidate($r['plate'],settings());$db->commit();}
  foreach(all("SELECT DISTINCT plate FROM park_restrictions WHERE state='pending'") as $r){$db->beginTransaction();lock_plate($r['plate']);refresh_candidate($r['plate'],settings());$db->commit();}
  try{send_pending(20);}catch(Throwable $x){}go('restrictions','전체 후보 재산정 완료');
 }
 throw new RuntimeException('잘못된 요청');
 }catch(Throwable $x){if($db->inTransaction())$db->rollBack();$err=$x instanceof PDOException?'DB 처리 중 오류가 발생했습니다. 중복값 및 설정을 확인하세요.':$x->getMessage();if($json){http_response_code(400);header('Content-Type: application/json');echo json_encode(['ok'=>false,'error'=>$err],JSON_UNESCAPED_UNICODE);exit;}}
}
$u=user();if(!$p)$p=$u?($u['role']==='admin'?'dashboard':'guard'):'login';
if($p!=='login'){$u=require_user(!in_array($p,['guard','history','detail','password','lookup'],true));}
elseif($u&&$err==='')go($u['role']==='admin'?'dashboard':'guard');
$admin=$u&&$u['role']==='admin';
$stateNames=['pending'=>'승인대기','approved'=>'차단기 등록대기','active'=>'출입제한 중','release_due'=>'차단기 해제대기','released'=>'해제완료','cancelled'=>'취소'];
$msgNames=['queued'=>'대기','sending'=>'전송 중','accepted'=>'API 접수','rejected'=>'API 거부','unknown'=>'결과 확인 필요','delivered'=>'수신 성공','failed'=>'최종 실패','skipped'=>'미발송'];
if($p==='lookup'){
 header('Content-Type: application/json; charset=UTF-8');
 try{$plate0=plate(get('plate'));$s=settings();$v0=one('SELECT exempt FROM park_vehicles WHERE plate=? AND active=1',[$plate0]);$n=count_valid($plate0,$s);echo json_encode(['ok'=>true,'registered'=>(bool)$v0,'exempt'=>!empty($v0['exempt']),'count'=>$n,'threshold'=>(int)$s['threshold_count'],'days'=>(int)$s['period_days']]);}catch(Throwable $x){http_response_code(400);echo json_encode(['ok'=>false]);}exit;
}
if($p==='export'){
 header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="parking_violations.csv"');$out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");fputcsv($out,['차량번호','단속일시','위반종류','단속장소','누적횟수','상태','단속원'],',','"','');foreach(all('SELECT v.*,u.name guard_name FROM park_violations v LEFT JOIN park_users u ON u.id=v.guard_id ORDER BY v.id DESC LIMIT 20000') as $r){$fields=[$r['plate'],$r['occurred_at'],$r['type_name'],$r['location_name'],$r['count_at_registration'],$r['state'],trim((string)($r['guard_name']??''))?:'확인 불가'];foreach($fields as &$val){if(is_string($val)&&preg_match('/^[=+@\-]/',$val))$val="'".$val;}unset($val);fputcsv($out,$fields,',','"','');}fclose($out);exit;
}
function af(string $act,string $label,string $extra='',string $class=''):string{return '<form method="post">'.csrf_form($act).$extra.'<button class="'.e($class).'">'.e($label).'</button></form>';}
function hid(string $name,$val):string{return '<input type="hidden" name="'.e($name).'" value="'.e($val).'">';}
function parking_vehicle_badge($id,$active):string{
 if($id===null)return '<span class="badge" style="background:#fff0d8;color:#8b4b00">미등록</span>';
 if(!(int)$active)return '<span class="badge" style="background:#fce7e7;color:#9b3030">말소·비활성</span>';
 return '<span class="badge" style="background:#e0f2e9;color:#176044">등록</span>';
}
function parking_vehicle_link(string $plate,$id):string{
 return 'index.php?p=vehicles&'.($id===null?'new_plate='.rawurlencode($plate):'edit='.(int)$id);
}
function parking_history_url(string $search,string $registration,int $page=1):string{
 return 'index.php?'.http_build_query(['p'=>'history','q'=>$search,'registration'=>$registration,'page'=>$page]);
}
function row_start():void{echo '<div class="scroll"><table>';}
?><!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($cfg['site_name'])?></title><link rel="stylesheet" href="assets/app.css?v=1.5.1-evidence-picker"><link rel="manifest" href="manifest.json"><meta name="theme-color" content="#173951"><style>
#parking-pilot{width:min(540px,calc(100% - 24px));max-width:none;max-height:calc(100vh - 24px);max-height:calc(100dvh - 24px);margin:auto;padding:0;border:1px solid #d7e4e9;border-radius:18px;background:white;color:#172d3c;box-shadow:0 18px 70px #122b4055;overflow:hidden}
#parking-pilot:not([open]){display:none}
#parking-pilot[open]{display:flex;flex-direction:column}
#parking-pilot::backdrop{background:#142c40a6}
#parking-pilot .pilot-heading{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;background:#173951;color:#fff;padding:20px 22px 18px;flex:none}
#parking-pilot .pilot-tag{display:inline-block;background:#daf1ee;color:#08665f;border-radius:7px;padding:3px 9px;font-weight:700;font-size:12px;margin-bottom:8px}
#parking-pilot h2{font-size:21px;line-height:1.35;margin:0;color:#fff;word-break:keep-all}
#parking-pilot .pilot-x{background:#31566d;color:white;padding:5px;min-width:40px;min-height:40px;line-height:1;border-radius:9px;flex:none}
#parking-pilot .pilot-content{padding:16px 22px 20px;overflow-y:auto;overscroll-behavior:contain;min-height:0}
#parking-pilot .pilot-content>p{margin:0 0 18px;color:#3b5568;font-size:14px;word-break:keep-all}
#parking-pilot h3{font-size:16px;margin:0 0 10px}
#parking-pilot .pilot-steps{list-style:none;margin:0;padding:0}
#parking-pilot .pilot-steps li{display:flex;gap:11px;padding:12px 0;border-bottom:1px solid #e5edf0}
#parking-pilot .pilot-steps li:first-child{padding-top:2px}
#parking-pilot .pilot-steps li:last-child{border:none}
#parking-pilot .pilot-step-no{display:grid;place-items:center;width:30px;height:30px;border-radius:9px;background:#e1f3ef;color:#08665f;font-weight:800;flex:none}
#parking-pilot .pilot-steps p{color:#536b7a;font-size:13px;margin:3px 0 0;line-height:1.55;word-break:keep-all}
#parking-pilot .pilot-note{background:#fff5e3;border:1px solid #fae3b9;color:#694a1c;border-radius:10px;padding:12px 14px;margin-top:8px;font-size:13px}
#parking-pilot .pilot-note ul{padding-left:18px;margin:5px 0 0}
#parking-pilot .pilot-note li+li{margin-top:4px}
#parking-pilot .pilot-footer{padding:12px 22px max(12px,env(safe-area-inset-bottom));border-top:1px solid #dce5ec;background:#fff;flex:none}
#parking-pilot .pilot-hide{display:flex;align-items:center;gap:7px;margin:0 0 10px;font-size:13px;font-weight:500;cursor:pointer}
#parking-pilot .pilot-hide input{margin:0;width:17px;height:17px;accent-color:#0d766e}
#parking-pilot .pilot-actions{display:grid;grid-template-columns:1fr 1.7fr;gap:8px}
#parking-pilot .pilot-actions>*{min-height:44px;text-align:center}
@media(max-width:480px){#parking-pilot .pilot-heading{padding:15px 16px}#parking-pilot h2{font-size:19px}#parking-pilot .pilot-content{padding:13px 16px}#parking-pilot .pilot-footer{padding:10px 16px max(10px,env(safe-area-inset-bottom))}#parking-pilot .pilot-steps li{padding:9px 0}}
</style>
</head><body>
<header><div><strong><?=e($cfg['site_name'])?></strong><?php if($u):?><small> · <?=e($u['name'])?> (<?=$admin?'관리자':'경비원'?>)</small><?php endif;?></div><?php if($u):?><?=af('logout','로그아웃')?><?php endif;?></header>
<?php if($u):?><nav><?php $menus=$admin?['dashboard'=>'대시보드','guard'=>'단속등록','history'=>'단속내역','vehicles'=>'차량관리','restrictions'=>'출입제한','appeals'=>'이의신청','messages'=>'알림톡','users'=>'계정관리','settings'=>'설정','password'=>'비밀번호']:['guard'=>'단속등록','history'=>'내 단속내역','password'=>'비밀번호'];foreach($menus as $k=>$label):?><a class="<?=$k===$p?'active':''?>" href="index.php?p=<?=$k?>"><?=e($label)?></a><?php endforeach;?><button type="button" class="ghost compact" data-pilot-open>📖 이용안내</button></nav><?php endif;?>
<main class="<?=in_array($p,['login','guard','password'],true)?'narrow':''?>"><?php if($err):?><div class="alert error"><?=e($err)?></div><?php endif;?><?php if($f=flash()):?><div class="alert"><?=e($f)?></div><?php endif;?>
<?php if($p==='login'):?>
<section class="panel"><h1>로그인</h1><p class="muted">관리사무소 및 경비원 계정</p><form method="post"><?=csrf_form('login')?><label>아이디<input name="username" autocomplete="username" required></label><label>비밀번호<input type="password" name="password" autocomplete="current-password" required></label><button class="full">로그인</button></form><button type="button" class="ghost full" data-pilot-open style="margin-top:10px">📖 파일럿 운영 이용안내</button></section>
<?php elseif($p==='password'):?>
<section class="panel"><h1>비밀번호 변경</h1><form method="post"><?=csrf_form('password')?><label>현재 비밀번호<input type="password" name="old_password" autocomplete="current-password" required></label><label>새 비밀번호 (영문·숫자 포함 8자리)<input type="password" name="new_password" autocomplete="new-password" minlength="8" maxlength="8" pattern="(?=.*[A-Za-z])(?=.*[0-9])[\x21-\x7E]{8}" title="영문과 숫자를 포함한 8자리" required></label><p class="muted">영문과 숫자를 반드시 포함하세요. 특수문자는 선택사항입니다.</p><button>변경</button></form></section>
<?php elseif($p==='guard'): $s=settings();$ocrPath=$privateDir.'/parking_ocr.php';$ocrOpt=is_file($ocrPath)?require $ocrPath:[];$cloudOcr=is_array($ocrOpt)&&($ocrOpt['enabled']??false)===true;unset($ocrOpt);?>
<section class="panel"><h1>주차위반 등록</h1><p>단속원: <strong><?=e($u['name'])?></strong></p><p class="muted">사진을 촬영하고 차량번호를 확인하세요. OCR은 보조 기능입니다.</p><form id="guard-form" method="post" enctype="multipart/form-data"><?=csrf_form('violation_add')?><?=hid('request_key',bin2hex(random_bytes(16)))?><input type="hidden" id="ocr_raw" name="ocr_raw"><input type="hidden" name="ocr_mode" id="ocr_mode" value="manual">
<label>① 번호판 사진 (필수)</label><div class="image-preview"><span id="photo-placeholder" class="muted">번호판만 화면에 크게 나오도록 가까이 촬영하세요.</span><div id="ocr-frame" hidden><img id="preview" hidden alt="번호판 사진 미리보기"></div></div>
<div class="photo-actions"><button type="button" id="take-photo" class="camera-primary">📷 번호판 촬영</button><button type="button" id="select-photo" class="ghost">🖼️ 기존 사진 선택</button></div>
<input id="capture" name="capture[]" type="file" accept="image/*" capture="environment" hidden><input id="gallery" name="capture[]" type="file" accept="image/*" hidden>
<p class="muted photo-hint"><?=$cloudOcr?'번호판 사진만 선택하세요. 선택한 사진은 CLOVA OCR로 자동 전송·인식됩니다.':(!empty($cfg['ocr_enabled'])?'번호판 사진을 선택하면 자동으로 번호를 인식합니다.':'번호판 사진을 선택하고 차량번호를 직접 입력하세요.')?></p>
<label>차량번호 (직접 수정 가능)<input class="plate" id="plate" name="plate" placeholder="123가4567" maxlength="32" required autocomplete="off" aria-describedby="ocr-status plate-check-help"></label>
<div class="alert" id="ocr-status" role="status" aria-live="polite" data-cloud="<?=$cloudOcr?'1':'0'?>" data-enabled="<?=($cloudOcr||!empty($cfg['ocr_enabled']))?'1':'0'?>" hidden></div>
<p class="muted" id="plate-check-help">실제 번호판과 일치하는지 확인하고, 틀리면 차량번호를 직접 수정하세요.</p>
<div class="evidence-section"><label>② 위반현장 사진 (필수)</label><div class="image-preview" id="evidence-preview-wrap"><span id="evidence-placeholder" class="muted">차량 전체와 위반 위치가 보이도록 촬영하세요.</span><img id="evidence-preview" hidden alt="위반현장 미리보기"></div><div class="photo-actions"><button type="button" id="evidence-take" class="camera-primary">📷 현장사진 촬영</button><button type="button" id="evidence-select" class="ghost">🖼️ 기존 사진 선택</button></div><input id="extra1" name="capture[]" type="file" accept="image/*" capture="environment" hidden><input id="evidence-gallery" name="capture[]" type="file" accept="image/*" hidden><details><summary>③ 추가 증거사진 (선택)</summary>
<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:8px">
<button type="button" id="extra-take" class="compact" style="min-height:40px">📷 현장사진 촬영</button>
<button type="button" id="extra-select" class="compact ghost" style="min-height:40px">🖼️ 기존 사진 선택</button>
</div>
<input id="extra2" name="capture[]" type="file" accept="image/*" capture="environment" hidden>
<input id="extra-gallery" name="capture[]" type="file" accept="image/*" hidden>
<p id="extra-status" class="muted" role="status" style="overflow-wrap:anywhere;margin-bottom:6px">추가 증거사진은 1장까지 등록할 수 있습니다.</p>
<img id="extra-preview" alt="추가 증거사진 미리보기" hidden style="display:block;max-width:100%;width:180px;max-height:140px;object-fit:contain;border-radius:8px;margin-bottom:6px">
<button type="button" id="extra-remove" class="compact ghost" hidden>✕ 추가사진 제외</button>
</details><p class="muted" id="photo-status">번호판 사진과 위반현장 사진을 모두 등록해야 합니다.</p></div><p class="muted">단속일시는 등록 시 서버에서 자동 기록됩니다.</p><div class="alert" id="vehicle-status" hidden></div><label>위반종류<select name="type" required><option value="">선택하세요</option><?=opts(all('SELECT id,name FROM park_violation_types WHERE active=1 ORDER BY id'))?></select></label>
<label>단속장소<select name="location" required><option value="">선택하세요</option><?=opts(all('SELECT id,name FROM park_locations WHERE active=1 ORDER BY id'))?></select></label>
<label>특이사항 (기타 위반은 필수)<textarea name="memo" maxlength="500" rows="2"></textarea></label><p class="muted">최근 <?=$s['period_days']?>일 <?=$s['threshold_count']?>회 도달 시 관리자 승인 대상. 확인한 번호로 차주 알림톡을 요청합니다.</p>
<button class="full" id="send" disabled>단속 등록 및 알림톡 요청</button><noscript>사진 압축 및 등록에는 JavaScript가 필요합니다.</noscript></form></section><script src="assets/guard.js?v=1.9.1-extra-photo"></script>
<?php elseif($p==='dashboard'): expire_restrictions();$s=settings();$today=scalar("SELECT COUNT(*) FROM park_violations WHERE state='valid' AND occurred_at>=CURDATE()");$month=scalar("SELECT COUNT(*) FROM park_violations WHERE state='valid' AND occurred_at>=DATE_FORMAT(NOW(),'%Y-%m-01')");$candidate=scalar("SELECT COUNT(*) FROM park_restrictions WHERE state IN('pending','approved')");$active=scalar("SELECT COUNT(*) FROM park_restrictions WHERE state IN('active','release_due')");$bytes=usage_bytes();$pct=$bytes/max(1,quota_bytes())*100;?>
<h1>주차관리 대시보드</h1><div class="cards"><?php foreach([['오늘 단속',$today],['이번 달 단속',$month],['제한 후보·승인',$candidate],['제한·해제대기',$active]] as $m):?><div class="metric"><span><?=e($m[0])?></span><b><?=e($m[1])?>건</b></div><?php endforeach;?></div>
<div class="split"><section class="panel"><h2>이번 달 위반 유형</h2><?php foreach(all("SELECT type_name,COUNT(*) n FROM park_violations WHERE state='valid' AND occurred_at>=DATE_FORMAT(NOW(),'%Y-%m-01') GROUP BY type_name ORDER BY n DESC") as $r):?><div class="listline"><?=e($r['type_name'])?> · <?=$r['n']?>건<div class="bar"><div style="width:<?=round($r['n']/max(1,$month)*100)?>%"></div></div></div><?php endforeach;?></section><section class="panel"><h2>사진 저장공간</h2><p><strong><?=number_format($bytes/1e6,1)?> MB</strong> / <?=number_format(quota_bytes()/1e6)?> MB (앱 할당량)</p><div class="bar"><div style="width:<?=min(100,$pct)?>%"></div></div><p class="<?=$pct>=80?'error':'muted'?>"><?=number_format($pct,1)?>% 사용 · <?=$s['retention_days']?>일 보관</p><p>이의신청 미처리 <?=scalar("SELECT COUNT(*) FROM park_appeals WHERE state='open'")?>건 / 해제 확인 대기 <?=scalar("SELECT COUNT(*) FROM park_restrictions WHERE state='release_due'")?>건</p><a class="btn ghost" href="index.php?p=restrictions">출입제한 확인</a></section></div><section class="panel"><h2>최근 단속</h2><?php row_start();?><tr><th>차량번호</th><th>단속일시</th><th>위반유형</th><th>단속원</th><th>누적(당시)</th></tr><?php foreach(all('SELECT v.*,u.name guard_name FROM park_violations v LEFT JOIN park_users u ON u.id=v.guard_id ORDER BY v.id DESC LIMIT 10') as $r):?><tr><td><a href="index.php?p=detail&id=<?=$r['id']?>"><?=e($r['plate'])?></a></td><td><?=e($r['occurred_at'])?></td><td><?=e($r['type_name'])?></td><td><?=e(trim((string)($r['guard_name']??''))?:'확인 불가')?></td><td><?=$r['count_at_registration']?>회</td></tr><?php endforeach;?></table></div></section>
<?php elseif($p==='history'):
 $search=clip(get('q'),80);$page=min(3334,max(1,(int)get('page','1')));$offset=($page-1)*30;
 $registration=get('registration','all');if(!in_array($registration,['all','registered','unregistered','inactive'],true))$registration='all';
 $where=$admin?'1=1':'v.guard_id=?';$par=$admin?[]:[$u['id']];
 if($search!==''){$where.=' AND v.plate LIKE ?';$par[]='%'.$search.'%';}
 if($registration==='registered')$where.=' AND c.active=1';
 elseif($registration==='unregistered')$where.=' AND c.id IS NULL';
 elseif($registration==='inactive')$where.=' AND c.active=0';
 $rows=all("SELECT v.*,u.name guard_name,c.id vehicle_id,c.active vehicle_active FROM park_violations v LEFT JOIN park_users u ON u.id=v.guard_id LEFT JOIN park_vehicles c ON c.plate=v.plate WHERE $where ORDER BY v.id DESC LIMIT 31 OFFSET ".$offset,$par);
 $hasNext=count($rows)>30;if($hasNext)array_pop($rows);
?>
<section class="panel"><h1>단속내역</h1>
<form class="row" method="get"><input type="hidden" name="p" value="history"><label>차량번호 검색<input name="q" value="<?=e($search)?>"></label><label>차량 등록상태<select name="registration"><?php foreach(['all'=>'전체','registered'=>'등록차량','unregistered'=>'미등록차량','inactive'=>'말소·비활성'] as $k=>$label):?><option value="<?=e($k)?>" <?=$registration===$k?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></label><button class="fit">검색</button><a class="btn ghost fit" href="?p=history">초기화</a><?php if($admin):?><a class="btn ghost fit" href="index.php?p=export">전체 CSV 내보내기</a><a class="btn ghost fit" href="index.php?p=vehicles#unregistered">미등록 차량 관리</a><?php endif;?></form>
<p class="muted">등록상태는 현재 차량대장 기준입니다. 미등록·말소 차량도 기존 단속내역은 유지됩니다.</p>
<?php row_start();?><tr><th>차량번호</th><th>등록상태</th><th>일시</th><th>위반유형·장소</th><th>단속원</th><th>누적(당시)</th><th>상태</th></tr>
<?php if(!$rows):?><tr><td colspan="7">조회된 단속내역이 없습니다.</td></tr><?php endif;?>
<?php foreach($rows as $r):?><tr><td><a href="index.php?p=detail&id=<?=$r['id']?>"><?=e($r['plate'])?></a></td><td><?=parking_vehicle_badge($r['vehicle_id'],$r['vehicle_active'])?><?php if($admin&&!$r['vehicle_active']):?><br><a href="<?=e(parking_vehicle_link($r['plate'],$r['vehicle_id']))?>"><?=$r['vehicle_id']===null?'차량 등록':'등록정보 확인'?></a><?php endif;?></td><td><?=e($r['occurred_at'])?></td><td><?=e($r['type_name'].' / '.$r['location_name'])?></td><td><?=e(trim((string)($r['guard_name']??''))?:'확인 불가')?></td><td><?=$r['count_at_registration']?>회</td><td><?=e($r['state']==='valid'?'유효':'취소')?></td></tr><?php endforeach;?></table></div>
<div class="row"><?php if($page>1):?><a class="btn ghost" href="<?=e(parking_history_url($search,$registration,$page-1))?>">이전</a><?php endif;?><?php if($hasNext&&$page<3334):?><a class="btn ghost" href="<?=e(parking_history_url($search,$registration,$page+1))?>">다음</a><?php endif;?></div></section>
<?php elseif($p==='detail'): $r=one('SELECT v.*,u.name guard_name FROM park_violations v LEFT JOIN park_users u ON u.id=v.guard_id WHERE v.id=?',[(int)get('id')]);if(!$r||(!$admin&&(int)$r['guard_id']!==(int)$u['id'])): echo '<section class="panel">조회 권한이 없습니다.</section>'; else: $photos=all('SELECT id,bytes FROM park_photos WHERE violation_id=? AND deleted_at IS NULL ORDER BY id',[$r['id']]);$vehicle=one('SELECT id,active FROM park_vehicles WHERE plate=?',[$r['plate']]); ?>
<section class="panel"><span class="badge"><?=e($r['state']==='valid'?'유효 단속':'취소된 단속')?></span><h1 class="plate"><?=e($r['plate'])?></h1><p>현재 등록상태: <?=parking_vehicle_badge($vehicle['id']??null,$vehicle['active']??null)?> <?php if($admin&&empty($vehicle['active'])):?><a class="btn ghost compact" href="<?=e(parking_vehicle_link($r['plate'],$vehicle['id']??null))?>"><?=$vehicle?'등록정보 확인':'차량정보 등록'?></a><?php endif;?></p><?php if(empty($vehicle['active'])):?><div class="alert">현재 활성 차량등록 정보가 없습니다. 차주 알림톡을 발송할 수 없으나 위반내역은 누적 관리됩니다.</div><?php endif;?><p>단속일시: <?=e($r['occurred_at'])?></p><p>단속원: <strong><?=e(trim((string)($r['guard_name']??''))?:'확인 불가')?></strong></p><p><?=e($r['type_name'])?> / <?=e($r['location_name'])?></p><p>누적(단속 당시) <?=$r['count_at_registration']?>회 · 현재 유효 미제재 <?=count_valid($r['plate'],settings())?>회</p><?php $ocrInfo=(string)($r['ocr_raw']??'');$ocrEngine='기존 기록 또는 미확인';$ocrResult=$ocrInfo!==''?($r['ocr_mode']==='manual'?'인식 실패 또는 수동 등록':'인식 결과 사용'):'미실행 또는 미확인';
if(preg_match('/^\[PARKOCR:(clova|local|none):(ok|miss|error|none|pending)\]/',$ocrInfo,$om)){
$ocrEngine=['clova'=>'네이버 CLOVA OCR','local'=>'무료 OCR','none'=>'미실행'][$om[1]];
$ocrResult=['ok'=>'번호판 후보 인식 성공','miss'=>'번호판 후보 미인식','error'=>'OCR 실행 오류','none'=>'미실행','pending'=>'등록 전 인식 미완료'][$om[2]];
}
$ocrMethod=['auto'=>'OCR 자동 입력','corrected'=>'직접 수정 / 보정','manual'=>'직접 입력'][$r['ocr_mode']]??'미확인';?>
<div class="ocr-result-summary"><h3>차량번호 입력 및 인식 결과</h3><p>입력 방식: <strong><?=e($ocrMethod)?></strong></p><p>OCR: <?=e($ocrEngine)?> · <?=e($ocrResult)?></p></div><p><?=e($r['memo'])?></p><div class="photo-list"><?php foreach($photos as $pi=>$ph):?><a href="photo.php?id=<?=$ph['id']?>"><img src="photo.php?id=<?=$ph['id']?>" alt="단속사진"><span class="muted"><?=isset($om[0])?e(['번호판 사진','위반현장 사진','추가 증거사진'][$pi]??'사진'):'단속사진'?> · <?=round($ph['bytes']/1000)?>KB</span></a><?php endforeach;?></div><h3>알림톡 요청 상태</h3><?php foreach(all('SELECT kind,state,phone,result_code FROM park_message_logs WHERE event_key IN(?,?)',['violation:'.$r['id'],'warning:'.$r['id']]) as $m):?><p><?=e($m['kind'])?> · <?=e($msgNames[$m['state']])?><?php if($m['state']==='skipped'&&$m['phone']===''&&empty($m['result_code'])):?> (발송 당시 수신 연락처 없음)<?php endif;?></p><?php endforeach;?><?php if($admin&&$r['state']==='valid'):?><form method="post" onsubmit="return confirm('단속을 취소하고 누적에서 제외할까요?')"><?=csrf_form('cancel_violation')?><?=hid('id',$r['id'])?><label>취소사유<input name="reason" required maxlength="500"></label><button class="danger">단속 취소</button></form><?php endif;?><?php if($r['cancel_reason']):?><p>취소사유: <?=e($r['cancel_reason'])?></p><?php endif;?><a class="btn" href="index.php?p=guard">다음 단속 등록</a></section>
<?php endif;?>
<?php elseif($p==='vehicles'):
 $edit=get('edit')?one('SELECT * FROM park_vehicles WHERE id=?',[(int)get('edit')]):null;
 $prefill='';
 if(!$edit&&get('new_plate')!==''){
  try{$prefill=plate(get('new_plate'));$edit=one('SELECT * FROM park_vehicles WHERE plate=?',[$prefill]);}catch(RuntimeException $x){$prefill='';}
 }
 $search=get('q');$maskedSearch=mb_strlen($search,'UTF-8')>=2?parking_mask_owner($search):$search;
 $rows=all('SELECT * FROM park_vehicles WHERE plate LIKE ? OR owner LIKE ? OR owner LIKE ? ORDER BY id DESC LIMIT 100',['%'.$search.'%','%'.$search.'%','%'.($maskedSearch!==''?$maskedSearch:$search).'%']);?>
<div class="split"><section class="panel"><h1>차량 등록 / 수정</h1><form method="post"><?=csrf_form('vehicle_save')?><label>차량번호<input name="plate" required value="<?=e($edit['plate']??$prefill)?>" <?=$edit?'readonly':''?>></label><label>차주명<input name="owner" required maxlength="80" autocomplete="off" value="<?=e(parking_mask_owner((string)($edit['owner']??'')))?>"></label><p class="muted">저장 시 두 번째 글자를 자동으로 * 처리합니다. (예: 홍길동 → 홍*동)</p><label>연락처<input name="phone" type="tel" required value="<?=e($edit['phone']??'')?>"></label><div class="row"><label>동<input name="building" value="<?=e($edit['building']??'')?>"></label><label>호수<input name="unit" value="<?=e($edit['unit']??'')?>"></label></div><label><input type="checkbox" name="active" value="1" <?=($edit['active']??1)?'checked':''?>>등록 활성</label><label><input type="checkbox" name="exempt" value="1" <?=!empty($edit['exempt'])?'checked':''?>>단속 예외차량</label><button>저장</button> <a href="?p=vehicles" class="btn ghost">신규</a></form></section><section class="panel"><h2>엑셀 / CSV 일괄 등록</h2><p class="muted">엑셀 XLSX 또는 CSV UTF-8을 업로드하세요. 제목열 차량번호, 차주명, 연락처, 동, 호수. 열 순서는 자유. 같은 차량번호는 정보만 수정합니다. 차주명은 자동 마스킹한 값만 DB에 저장합니다.</p><a class="btn ghost" href="assets/vehicle_sample.csv" download>CSV 양식</a><form method="post" enctype="multipart/form-data"><?=csrf_form('vehicle_import')?><label>엑셀 / CSV 파일<input type="file" name="csv" accept=".csv,.xlsx" required></label><button>일괄 저장</button></form></section></div>
<section class="panel"><form method="get" class="row"><input type="hidden" name="p" value="vehicles"><label>차량번호 또는 차주명<input name="q" value="<?=e($search)?>"></label><button class="fit">검색</button></form><p class="muted">최대 100건 표시 · 차량번호 또는 마스킹된 차주명(예: 홍*동)으로 검색할 수 있습니다.</p>
<details><summary>기존 차량정보 개인정보보호</summary><p class="muted">기존 DB에 남아 있는 원본 차주명을 일괄 마스킹합니다. 실행 후 원본 이름은 복구할 수 없으므로 필요한 경우 먼저 DB를 백업하세요. 연락처·차량번호·단속내역은 변경하지 않습니다.</p><form method="post" onsubmit="return confirm('기존 차량의 차주명을 모두 마스킹하시겠습니까? 원본 이름은 복구할 수 없습니다. DB 백업 여부를 확인하세요.')"><?=csrf_form('vehicle_mask_existing')?><button class="ghost compact">기존 차주명 일괄 마스킹</button></form></details>
<?php row_start();?><tr><th>차량번호</th><th>차주명</th><th>연락처</th><th>동/호수</th><th>등록상태</th><th>수정</th></tr><?php foreach($rows as $r):?><tr><td><?=e($r['plate'])?></td><td><?=e(parking_mask_owner((string)$r['owner']))?></td><td><?=e($r['phone'])?></td><td><?=e($r['building'].' / '.$r['unit'])?></td><td><?=$r['active']?'등록':'말소'?> <?=$r['exempt']?'· 예외':''?></td><td><a href="?p=vehicles&edit=<?=$r['id']?>">수정</a></td></tr><?php endforeach;?></table></div></section>
<?php
 $us=clip(get('uq'),80);$upage=min(3334,max(1,(int)get('upage','1')));$s=settings();$ucut=cutoff((int)$s['period_days']);
 $unknown=all("SELECT v.plate,c.id vehicle_id,c.active vehicle_active,COUNT(*) total_valid,MAX(v.occurred_at) last_seen,SUM(CASE WHEN v.restriction_id IS NULL AND v.occurred_at>=? THEN 1 ELSE 0 END) current_count FROM park_violations v LEFT JOIN park_vehicles c ON c.plate=v.plate WHERE v.state='valid' AND (c.id IS NULL OR c.active=0) AND v.plate LIKE ? GROUP BY v.plate,c.id,c.active ORDER BY last_seen DESC,v.plate ASC LIMIT 31 OFFSET ".(($upage-1)*30),[$ucut,'%'.$us.'%']);
 $uNext=count($unknown)>30;if($uNext)array_pop($unknown);
 $utotal=(int)scalar("SELECT COUNT(DISTINCT v.plate) FROM park_violations v LEFT JOIN park_vehicles c ON c.plate=v.plate WHERE v.state='valid' AND (c.id IS NULL OR c.active=0) AND v.plate LIKE ?",['%'.$us.'%']);
?>
<section class="panel" id="unregistered"><h2>미등록·말소 차량 관리 <span class="badge"><?=$utotal?>대</span></h2>
<p class="muted">유효 단속내역이 있는 미등록·말소 차량을 번호별로 모아 관리합니다. 신규 등록 또는 재활성화 후 목록에서 자동 제외되며 기존 단속내역과 누적횟수는 그대로 유지됩니다.</p>
<form class="row" method="get" action="index.php#unregistered"><input type="hidden" name="p" value="vehicles"><label>차량번호 검색<input name="uq" value="<?=e($us)?>"></label><button class="fit">검색</button><a class="btn ghost fit" href="?p=vehicles#unregistered">전체 보기</a></form>
<?php row_start();?><tr><th>차량번호</th><th>등록상태</th><th>현재 유효 미제재<br>(최근 <?=$s['period_days']?>일)</th><th>전체 유효 단속</th><th>최근 단속</th><th>관리</th></tr>
<?php if(!$unknown):?><tr><td colspan="6">조회된 미등록·말소 차량이 없습니다.</td></tr><?php endif;?>
<?php foreach($unknown as $r):?><tr><td><strong><?=e($r['plate'])?></strong></td><td><?=parking_vehicle_badge($r['vehicle_id'],$r['vehicle_active'])?></td><td><strong><?=$r['current_count']?>회</strong> / <?=$s['threshold_count']?>회</td><td><?=$r['total_valid']?>회</td><td><?=e($r['last_seen'])?></td><td><a class="btn ghost compact" href="<?=e(parking_vehicle_link($r['plate'],$r['vehicle_id']))?>"><?=$r['vehicle_id']===null?'차량 등록':'등록정보 확인'?></a> <a href="<?=e(parking_history_url($r['plate'],'all'))?>">단속내역</a></td></tr><?php endforeach;?></table></div>
<div class="row"><?php if($upage>1):?><a class="btn ghost" href="<?=e('index.php?'.http_build_query(['p'=>'vehicles','uq'=>$us,'upage'=>$upage-1]).'#unregistered')?>">이전</a><?php endif;?><?php if($uNext&&$upage<3334):?><a class="btn ghost" href="<?=e('index.php?'.http_build_query(['p'=>'vehicles','uq'=>$us,'upage'=>$upage+1]).'#unregistered')?>">다음</a><?php endif;?></div></section>
<?php elseif($p==='restrictions'):expire_restrictions();?>
<section class="panel"><h1>차량출입 제한 관리</h1><p class="muted">시스템 승인과 실제 차단기 수동 등록/해제는 별개입니다. 제한 승인 후 실제 차단기 등록 완료 · 차주 통보 버튼을 누르면 제한 시작·종료일이 확정되고 차주에게 알림톡이 자동 요청됩니다. 만료 시 해제대기로 전환됩니다.</p><?=af('recalc','전체 후보 재산정','','ghost')?><p></p><?php row_start();?><tr><th>차량번호</th><th>상태</th><th>유효 미제재</th><th>제한기간 / 비고</th><th>차주 통보</th><th>처리</th></tr><?php foreach(all("SELECT r.*,m.state AS notice_state,m.result_code AS notice_code FROM park_restrictions r LEFT JOIN park_message_logs m ON m.event_key=CONCAT('restriction:',r.id) ORDER BY FIELD(r.state,'release_due','pending','approved','active','released','cancelled'),r.id DESC LIMIT 200") as $r):?><tr><td><?=e($r['plate'])?></td><td><span class="badge"><?=e($stateNames[$r['state']])?></span></td><td><?=count_valid($r['plate'],settings())?>회</td><td><?=e(($r['starts_at']??'-').' ~ '.($r['ends_at']??'-'))?><p><?=e($r['note'])?></p></td><td><?php if($r['notice_state']):?><span class="badge"><?=e($msgNames[$r['notice_state']]??$r['notice_state'])?></span><?php if($r['notice_code']):?><p class="muted"><?=e($r['notice_code'])?></p><?php endif;?><a href="index.php?p=messages">발송내역</a><?php else:?>-<?php endif;?></td><td><?php $actions=match($r['state']){'pending'=>['approve'=>'제한 승인'],'approved'=>['gate'=>'차단기 등록 완료 · 차주 통보','cancel'=>'승인취소'],'active','release_due'=>['release'=>'차단기 해제 완료'],default=>[]};foreach($actions as $op=>$label):?><form method="post" onsubmit="return confirm('<?=$label?> 처리하시겠습니까? 실제 차단기 작업 여부를 확인하세요.')"><?=csrf_form('restriction')?><?=hid('id',$r['id'])?><?=hid('op',$op)?><button class="<?=$op==='cancel'?'ghost':''?>"><?=$label?></button></form><?php endforeach;?></td></tr><?php endforeach;?></table></div></section>
<?php elseif($p==='appeals'):?>
<section class="panel"><h1>이의신청 관리</h1><?php foreach(all("SELECT a.*,v.plate,v.type_name FROM park_appeals a JOIN park_violations v ON v.id=a.violation_id ORDER BY FIELD(a.state,'open','accepted','rejected'),a.id DESC LIMIT 100") as $a):?><div class="listline"><h3><?=e($a['plate'].' · '.$a['type_name'])?> <span class="badge"><?=e(['open'=>'접수','accepted'=>'수용','rejected'=>'기각'][$a['state']])?></span></h3><p><?=e($a['reason'])?></p><a href="?p=detail&id=<?=$a['violation_id']?>">단속·사진 확인</a><?php if($a['state']==='open'):?><form method="post" onsubmit="return confirm('이의신청 결과를 확정하시겠습니까?')"><?=csrf_form('appeal')?><?=hid('id',$a['id'])?><label>결과<select name="decision"><option value="accepted">수용 (단속 취소 및 누적 제외)</option><option value="rejected">기각</option></select></label><label>처리사유<textarea name="answer" required maxlength="1000" rows="2"></textarea></label><button>결과 확정</button></form><?php else:?><p>결과: <?=e($a['answer'])?></p><?php endif;?></div><?php endforeach;?></section>
<?php elseif($p==='messages'): $bc=biz_config();?>
<section class="panel"><h1>알림톡·LMS 발송 관리</h1><div class="alert <?=empty($bc['enabled'])?'error':''?>"><?=empty($bc['enabled'])?'실제 발송 잠금 상태입니다. 템플릿 승인과 테스트 후 private_config에서 활성화하세요.':'실제 발송 설정 활성화 · 최종 수신은 비즈뿌리오 결과로 확인'?></div><p class="muted">대기는 등록 직후 또는 cron에서 발송 요청합니다. API 접수는 수신 성공과 다릅니다. 미등록차량은 차주 알림 미발송, 관리자 알림은 별도 수신자 기준. 24시간 경과 대기 건은 자동 전송하지 않습니다.</p><?=af('send_queue','대기건 처리','','ghost')?><details><summary>알림톡 테스트 (승인 템플릿 사용)</summary><form method="post" onsubmit="return confirm('입력한 본인 또는 동의받은 테스트 번호로 발송 요청합니까?')"><?=csrf_form('test_msg')?><label>테스트 종류<select name="test_kind"><option value="violation">차주 주차위반 안내</option><option value="restriction">차주 차량출입 제한 통보</option><option value="admin_threshold">관리자 누적 기준 도달 안내</option><option value="admin_appeal">관리자 이의신청 접수 안내</option></select></label><label>테스트 수신번호<input type="tel" name="test_phone" required></label><p class="muted">가상 차량번호로 테스트합니다. 차주용 예시 링크는 열리지 않으며 관리자용 링크는 로그인 후 확인합니다.</p><button <?=empty($bc['enabled'])?'disabled':''?>>테스트 발송</button></form></details><?php row_start();?><tr><th>일시·차량</th><th>종류·수신자</th><th>상태</th><th>본문 / 처리</th></tr><?php foreach(all('SELECT * FROM park_message_logs ORDER BY id DESC LIMIT 150') as $m):?><tr><td><?=e($m['created_at'])?><br><?=e($m['plate'])?></td><td><?=e(['restriction'=>'차주·출입제한','release'=>'차주·제한해제','admin_threshold'=>'관리자·누적 기준','admin_appeal'=>'관리자·이의신청'][$m['kind']]??$m['kind'])?><br><?=e($m['phone']?substr($m['phone'],0,3).'****'.substr($m['phone'],-4):'-')?></td><td><?=e($msgNames[$m['state']])?><br><span class="muted"><?=e($m['result_code'])?></span><?php if($why=restriction_notice_error_label($m['result_code']??null)):?><p class="muted"><?=e($why)?></p><?php endif;?></td><td><details><summary>본문 보기</summary><p><?=nl2br(e($m['body']))?></p><small>refkey: <?=e($m['refkey'])?> / msgid: <?=e($m['provider_id'])?></small></details><?php if(message_retry_allowed($m)):?><form method="post" onsubmit="return confirm('이 알림톡을 재시도하시겠습니까? 현재 유효한 출입제한과 등록된 차주 연락처를 재확인합니다.')"><?=csrf_form('retry_msg')?><?=hid('id',$m['id'])?><button class="ghost"><?=$m['state']==='skipped'?'미발송 건 재시도':'거부건 재시도'?></button></form><?php endif;?><?php if(in_array($m['state'],['accepted','unknown'],true)):?><form method="post"><?=csrf_form('message_result')?><?=hid('id',$m['id'])?><select name="result"><option value="delivered">수신 성공 확인</option><option value="failed">최종 실패 확인</option></select><input name="note" placeholder="비즈뿌리오 확인 근거" required maxlength="80"><button class="ghost">결과 기록</button></form><?php endif;?></td></tr><?php endforeach;?></table></div></section>
<?php elseif($p==='users'): $edit=get('edit')?one('SELECT * FROM park_users WHERE id=?',[(int)get('edit')]):null;?>
<section class="panel"><h1>계정 등록 / 수정</h1><form method="post"><?=csrf_form('user_save')?><?=hid('id',$edit['id']??0)?><div class="row"><label>아이디<input name="username" required value="<?=e($edit['username']??'')?>"></label><label>이름<input name="name" required value="<?=e($edit['name']??'')?>"></label></div><div class="row"><label>비밀번호<?=$edit?' (변경할 때만 입력)':''?><input type="password" name="password" autocomplete="new-password" <?=$edit?'':'required'?> minlength="8" maxlength="8" pattern="(?=.*[A-Za-z])(?=.*[0-9])[\x21-\x7E]{8}" title="영문과 숫자를 포함한 8자리"><span class="muted">영문·숫자 포함 8자리<?=$edit?' · 빈칸이면 기존 비밀번호 유지':''?></span></label><label>권한<select name="role"><option value="guard">경비원</option><option value="admin" <?=($edit['role']??'')==='admin'?'selected':''?>>관리자</option></select></label></div><label><input type="checkbox" name="active" value="1" <?=($edit['active']??1)?'checked':''?>>활성</label><button>저장</button> <a class="btn ghost" href="?p=users">↩️입력초기화</a></form></section><section class="panel"><?php row_start();?><tr><th>아이디</th><th>이름</th><th>권한</th><th>활성</th><th>관리</th></tr><?php foreach(all('SELECT id,username,name,role,active FROM park_users ORDER BY id') as $r):?><tr><td><?=e($r['username'])?></td><td><?=e($r['name'])?></td><td><?=e($r['role'])?></td><td><?=$r['active']?'활성':'정지'?></td><td><a href="?p=users&edit=<?=$r['id']?>">수정</a></td></tr><?php endforeach;?></table></div></section>
<?php elseif($p==='settings'): $s=settings();$an=admin_notice_settings();$ac=biz_config();?>
<section class="panel"><h1>운영정책 설정</h1><form method="post"><?=csrf_form('settings')?><div class="split"><?php foreach(['period_days'=>['누적 산정기간(일)',1,3650],'threshold_count'=>['제한 기준(회)',2,100],'restriction_days'=>['출입제한 기간(일)',1,365],'duplicate_minutes'=>['중복단속 방지(분, 0=미사용)',0,1440],'retention_days'=>['사진 보관기간(일)',1,3650],'link_days'=>['차주 조회링크 유효기간(일)',1,365]] as $key=>$r):?><label><?=$r[0]?><input type="number" name="<?=$key?>" min="<?=$r[1]?>" max="<?=$r[2]?>" value="<?=e($s[$key])?>" required></label><?php endforeach;?></div><button>정책 저장</button><p class="muted">사전경고는 제한 기준 1회 전. 이미 승인된 제재의 기간은 변경하지 않습니다. 기간 변경 후 출입제한 메뉴에서 후보 재산정 권장.</p></form></section>
<section class="panel"><h2>관리자 알림톡 설정</h2><form method="post"><?=csrf_form('admin_notice_save')?><label>관리자 수신번호 (최대 5명)<textarea name="admin_phones" rows="4" placeholder="01012345678&#10;01023456789"><?=e(implode("\n",$an['phones']))?></textarea><span class="muted">한 줄에 한 번호씩 입력하세요. 중복번호는 자동 제거됩니다.</span></label><label><input type="checkbox" name="admin_threshold" value="1" <?=$an['admin_threshold']?'checked':''?>> 누적 기준 도달 / 출입제한 신규 검토 대상</label><p class="muted">템플릿: <?=empty($ac['templates']['admin_threshold'])?'미설정':'코드 설정됨'?></p><label><input type="checkbox" name="admin_appeal" value="1" <?=$an['admin_appeal']?'checked':''?>> 차주 이의신청 접수</label><p class="muted">템플릿: <?=empty($ac['templates']['admin_appeal'])?'미설정':'코드 설정됨'?></p><button>관리자 알림 설정 저장</button> <a class="btn ghost" href="?p=messages">알림톡 테스트 / 발송내역</a><p class="muted">승인된 템플릿코드를 private_config에 등록한 다음 알림을 활성화하세요. 새로 발생하는 건부터 발송되며 사유·사진은 관리자 로그인 후 확인합니다.</p></form></section>
<div class="split"><?php foreach(['type'=>'위반유형','location'=>'단속장소'] as $kind=>$label):$table=$kind==='type'?'park_violation_types':'park_locations';?><section class="panel"><h2><?=$label?> 관리</h2><?php foreach(array_merge(all("SELECT * FROM $table ORDER BY id"),[['id'=>0,'name'=>'','active'=>1,'needs_memo'=>0]]) as $r):?><form class="listline" method="post"><?=csrf_form('lookup_save')?><?=hid('kind',$kind)?><?=hid('id',$r['id'])?><label><?=$r['id']?'명칭 수정':'새 항목'?><input name="name" required value="<?=e($r['name'])?>"></label><label><input type="checkbox" name="active" value="1" <?=$r['active']?'checked':''?>>활성</label><?php if($kind==='type'):?><label><input type="checkbox" name="needs_memo" value="1" <?=!empty($r['needs_memo'])?'checked':''?>>사유 필수</label><?php endif;?><button class="compact ghost">저장</button></form><?php endforeach;?></section><?php endforeach;?></div>
<?php else:?><section class="panel">페이지를 찾을 수 없습니다.</section><?php endif;?>
</main><footer>스마트 주차관리 · v1.9.5 · 파일럿 운영</footer>
<?php /* Versioned pilot guide; auto-open only on the signed-in landing screens. */ ?>
<dialog id="parking-pilot" aria-labelledby="parking-pilot-title" aria-describedby="parking-pilot-intro" data-auto="<?=($u&&in_array($p,['dashboard','guard'],true)&&!$err)?'1':'0'?>" data-scope="<?=e((string)($u['id']??'guest'))?>">
 <div class="pilot-heading">
  <div><span class="pilot-tag">🚗 파일럿 운영</span><h2 id="parking-pilot-title">스마트 주차관리 이용안내</h2></div>
  <button type="button" class="pilot-x" data-pilot-close aria-label="안내 닫기">✕</button>
 </div>
 <div class="pilot-content">
  <p id="parking-pilot-intro">아파트의 안전하고 쾌적한 주차환경을 위해 스마트 주차관리 시스템을 시범 운영합니다.</p>
  <h3>단속등록 방법</h3>
  <ol class="pilot-steps">
   <li><span class="pilot-step-no" aria-hidden="true">1</span><div><strong>번호판 사진 촬영</strong><p>번호판만 크고 선명하게 촬영하거나 기존 사진을 선택하세요. OCR 자동 인식 후 실제 번호판과 비교하고, 다르면 직접 수정하세요.</p></div></li>
   <li><span class="pilot-step-no" aria-hidden="true">2</span><div><strong>위반현장 사진 촬영</strong><p>차량 전체와 위반 위치가 보이도록 촬영하세요. 기존 사진도 선택할 수 있습니다. 필요하면 ③ 추가 증거사진을 1장 등록하세요.</p></div></li>
   <li><span class="pilot-step-no" aria-hidden="true">3</span><div><strong>위반종류와 장소 선택</strong><p>위반종류, 단속장소를 선택하고 필요한 경우 특이사항을 입력하세요. 기타 위반은 사유를 입력해야 합니다.</p></div></li>
   <li><span class="pilot-step-no" aria-hidden="true">4</span><div><strong>확인 후 단속 등록</strong><p>차량번호와 위반내용을 다시 확인하고 <b>단속 등록 및 알림톡 요청</b> 버튼을 누르세요. 등록된 차주 연락처가 있으면 알림톡이 요청됩니다.</p></div></li>
  </ol>
  <aside class="pilot-note"><strong>시범운영 중 유의사항</strong><ul><li>테스트가 필요한 경우 관리사무소와 협의된 테스트 차량을 이용하세요.</li><li>번호판과 사진, 위반내용을 반드시 확인하고 동일 건을 중복 등록하지 마세요.</li><li>누적 위반 시 관리자가 출입제한 여부를 별도로 판단합니다.</li><li>오류나 불편사항은 관리사무소에 전달해 주세요.</li></ul></aside>
 </div>
 <div class="pilot-footer">
  <?php if($u):?><label class="pilot-hide"><input type="checkbox" id="pilot-hide-today"> 오늘 하루 보지 않기</label><?php endif;?>
  <div class="pilot-actions">
   <button type="button" class="ghost" data-pilot-close>닫기</button>
   <?php if($u&&$p!=='guard'):?><a class="btn" href="index.php?p=guard" data-pilot-go>단속등록 바로가기</a><?php else:?><button type="button" data-pilot-close>확인</button><?php endif;?>
  </div>
 </div>
</dialog>
<script>
(() => {
 const dialog = document.getElementById('parking-pilot');
 if (!dialog || typeof dialog.showModal !== 'function') return;
 const day = () => new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Seoul',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
 const key = 'parking-pilot-v1.9.5-' + dialog.dataset.scope;
 const read = (type) => {try{return window[type].getItem(key);}catch{return null;}};
 const write = (type,value) => {try{window[type].setItem(key,value);}catch{}};
 const hide = document.getElementById('pilot-hide-today');
 const persist = () => {
   write('sessionStorage', day());
   if(hide && hide.checked) write('localStorage', day());
 };
 const show = () => {
   if (dialog.open) return;
   if(hide) hide.checked=read('localStorage')===day();
   dialog.showModal();
 };
 document.querySelectorAll('[data-pilot-open]').forEach(button => button.addEventListener('click',show));
 dialog.querySelectorAll('[data-pilot-close]').forEach(button => button.addEventListener('click',() => {persist();dialog.close();}));
 dialog.addEventListener('cancel',() => persist());
 dialog.querySelectorAll('[data-pilot-go]').forEach(link => link.addEventListener('click',persist));
 if(dialog.dataset.auto==='1' && read('sessionStorage')!==day() && read('localStorage')!==day()) show();
})();
</script>
</body></html>
