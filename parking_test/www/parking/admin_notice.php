<?php
// Operational notification settings in the already protected, writable storage directory.
function admin_notice_settings():array{
 global $storageDir;
 $defaults=['phones'=>[],'admin_threshold'=>false,'admin_appeal'=>false];
 $path=$storageDir.'/admin_notice.json';
 if(!is_file($path))return $defaults;
 $raw=@file_get_contents($path);
 $data=is_string($raw)?json_decode($raw,true):null;
 if(!is_array($data)||!is_array($data['phones']??null)){error_log('Parking: invalid admin notice settings');return $defaults;}
 $phones=[];
 foreach($data['phones'] as $tel)if(is_string($tel)&&preg_match('/\A01[016789][0-9]{7,8}\z/',$tel))$phones[$tel]=$tel;
 if(count($phones)>5)return $defaults;
 return ['phones'=>array_values($phones),'admin_threshold'=>($data['admin_threshold']??false)===true,'admin_appeal'=>($data['admin_appeal']??false)===true];
}
function admin_notice_save(string $text,bool $threshold,bool $appeal):void{
 global $storageDir;
 $phones=[];
 foreach(preg_split('/[\r\n,;]+/',trim($text),-1,PREG_SPLIT_NO_EMPTY)?:[] as $part){
  $part=trim($part);if($part==='')continue;
  if(!preg_match('/\A[0-9 ()-]+\z/',$part))throw new RuntimeException('수신번호는 전화번호만 입력하세요.');
  $tel=phone($part);$phones[$tel]=$tel;
 }
 if(count($phones)>5)throw new RuntimeException('관리자 수신번호는 최대 5개입니다.');
 if(($threshold||$appeal)&&!$phones)throw new RuntimeException('수신번호를 먼저 지정하세요.');
 $c=biz_config();
 if(($threshold&&empty($c['templates']['admin_threshold']))||($appeal&&empty($c['templates']['admin_appeal'])))throw new RuntimeException('승인된 관리자 템플릿코드를 설정한 뒤 알림을 활성화하세요.');
 $data=json_encode(['phones'=>array_values($phones),'admin_threshold'=>$threshold,'admin_appeal'=>$appeal],JSON_THROW_ON_ERROR);
 $tmp=tempnam($storageDir,'admin_notice_');
 if($tmp===false||dirname($tmp)!==$storageDir){if(is_string($tmp))@unlink($tmp);throw new RuntimeException('관리자 알림 설정 저장소를 확인하세요.');}
 try{
  if(!chmod($tmp,0600)||file_put_contents($tmp,$data,LOCK_EX)!==strlen($data)||!rename($tmp,$storageDir.'/admin_notice.json'))throw new RuntimeException('관리자 알림 설정 저장 실패');
 }finally{if(is_file($tmp))@unlink($tmp);}
}
function admin_notice_url(string $kind):string{
 global $cfg;return rtrim($cfg['base_url'],'/').'/index.php?p='.($kind==='admin_threshold'?'restrictions':'appeals');
}
function admin_threshold_body(string $plate,int $count,array $s):string{
 return "[주차위반 누적 기준 도달 안내]\n차량번호 : $plate\n누적횟수 : {$count}회 / {$s['threshold_count']}회\n누적 산정기간 : 최근 {$s['period_days']}일\n출입제한 검토 대상 차량입니다. 관리자 페이지에서 단속내역을 확인한 후 조치 여부를 판단해 주세요.\n출입제한 관리 : ".admin_notice_url('admin_threshold');
}
function admin_appeal_body(array $v,string $at):string{
 return "[주차위반 이의신청 접수 안내]\n차량번호 : {$v['plate']}\n접수일시 : $at\n위반종류 : {$v['type_name']}\n위반장소 : {$v['location_name']}\n차주가 이의신청을 접수했습니다. 관리자 페이지에서 신청 내용 및 단속 증거를 확인해 주세요.\n이의신청 관리 : ".admin_notice_url('admin_appeal');
}
// Called inside the existing event transaction; unique event_key deduplicates per recipient.
function enqueue_admin_notice(string $kind,int $id,string $plate,string $body):void{
 if(!in_array($kind,['admin_threshold','admin_appeal'],true))return;
 $s=admin_notice_settings();if(!$s[$kind])return;
 foreach($s['phones'] as $tel){
  q("INSERT IGNORE INTO park_message_logs(event_key,kind,plate,phone,body,refkey,state) VALUES(?,?,?,?,?,?,'queued')",[$kind.':'.$id.':'.$tel,$kind,$plate,$tel,$body,bin2hex(random_bytes(16))]);
 }
}
function admin_notice_still_valid(array $m):bool{
 $kind=$m['kind'];$s=admin_notice_settings();
 if(empty($s[$kind])||!in_array((string)$m['phone'],$s['phones'],true))return false;
 if(!preg_match('/\A(admin_threshold|admin_appeal):([0-9]+):(01[016789][0-9]{7,8})\z/',$m['event_key'],$parts)||$parts[1]!==$kind||$parts[3]!==$m['phone'])return false;
 if($kind==='admin_threshold'){
  $r=one("SELECT plate,state FROM park_restrictions WHERE id=?",[$parts[2]]);
  return $r&&$r['plate']===$m['plate']&&$r['state']==='pending';
 }
 $r=one("SELECT v.plate,a.state FROM park_appeals a JOIN park_violations v ON v.id=a.violation_id WHERE a.id=?",[$parts[2]]);
 return $r&&$r['plate']===$m['plate']&&$r['state']==='open';
}
