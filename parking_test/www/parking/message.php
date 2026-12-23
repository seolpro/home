<?php
require_once __DIR__.'/admin_notice.php';
function biz_config():array{global $root;return require $root.'/private_config/parking_bizppurio.php';}
function enqueue(string $event,string $kind,string $plate,string $body):void{
 $v=one('SELECT phone FROM park_vehicles WHERE plate=? AND active=1',[$plate]);$tel=$v['phone']??'';
 q("INSERT IGNORE INTO park_message_logs(event_key,kind,plate,phone,body,refkey,state) VALUES(?,?,?,?,?,?,?)",[$event,$kind,$plate,$tel,$body,bin2hex(random_bytes(16)),$tel?'queued':'skipped']);
}
// Four variables in the approved owner restriction template. Preserve actual activation times.
function restriction_body(string $plate,int $count,string $start,string $end):string{
 return "[주차규정 위반에 따른 차량출입 제한 안내]\n\n귀하의 차량은 아파트 주차관리규정에 따른 주차 위반의 누적으로 차량출입이 제한 되었음을 안내드립니다.\n\n• 차량번호 : $plate\n• 누적 위반횟수 : {$count}회\n• 출입제한 시작일 : $start\n• 출입제한 종료일 : $end\n\n입주민의 쾌적하고 질서있는 주차 환경 조성을 위한 불가피한 조치이오니 협조하여 주시기 바랍니다.\n\n- 능동역센트럴경남아너스빌 관리사무소 -";
}
function violation_body(array $v,array $s,string $token):string{
 return "[주차위반 단속 안내]\n차량번호 : {$v['plate']}\n단속일시 : {$v['occurred_at']}\n위반장소 : {$v['location_name']}\n위반내용 : {$v['type_name']}\n누적횟수 : {$v['count_at_registration']}회 / {$s['threshold_count']}회 (최근 {$s['period_days']}일)\n주차관리규정을 준수하여 주시기 바랍니다. 반복 위반 시 차량출입이 제한될 수 있습니다.\n단속내역 및 현장사진 확인 : ".url_for_token($token)."\n관리사무소 드림";
}
function request_json(string $url,array $headers,?array $payload=null):array{
 $h=curl_init($url);curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_FOLLOWLOCATION=>false]);
 if($payload!==null)curl_setopt($h,CURLOPT_POSTFIELDS,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
 $raw=curl_exec($h);$status=curl_getinfo($h,CURLINFO_RESPONSE_CODE);$err=curl_errno($h);curl_close($h);
 return [$status,is_string($raw)?json_decode($raw,true):null,$err];
}
// Return a safe diagnostic code rather than discarding the token API response.
function biz_token(array $c,?string &$failure=null):?string{
 global $root;
 $failure=null;
 $dir=$root.'/private_storage/parking';$file=$dir.'/biz_token.json';
 $fingerprint=hash('sha256',$c['api_base']."\0".$c['account']."\0".$c['api_key']);
 $f=@fopen($file,'c+');if(!$f){$failure='TOKEN_CACHE_OPEN';return null;}@chmod($file,0600);
 try{
  if(!flock($f,LOCK_EX)){$failure='TOKEN_CACHE_LOCK';return null;}
  $old=json_decode(stream_get_contents($f)?:'{}',true);
  // Do not reuse a token after switching credentials or environments.
  if(is_array($old)&&($old['fingerprint']??'')===$fingerprint&&($old['expires']??0)>time()+60&&!empty($old['token'])&&is_string($old['token']))return $old['token'];
  [$status,$j,$err]=request_json($c['api_base'].'/v1/token',[
   'Authorization: Basic '.base64_encode($c['account'].':'.$c['api_key']),
   'Accept: application/json',
  ]);
  if($err){$failure='TOKEN_CURL_'.(int)$err;return null;}
  $token=is_array($j)?($j['accessToken']??$j['accesstoken']??$j['access_token']??$j['token']??null):null;
  if($status!==200||!is_string($token)||$token===''||preg_match('/[\x00-\x20\x7f]/',$token)){
   $code=is_array($j)?($j['code']??$j['resultCode']??$j['errorCode']??null):null;
   // Only numeric vendor codes and HTTP status are recorded; never auth headers,
   // token, credential, or raw response.
   if((is_string($code)||is_int($code))&&preg_match('/\A[0-9]{1,8}\z/',(string)$code))$failure='TOKEN_'.(string)$code.'_HTTP_'.(int)$status;
   else $failure='TOKEN_HTTP_'.(int)$status.($status===200?'_NO_ACCESS_TOKEN':'');
   return null;
  }
  $cache=json_encode(['fingerprint'=>$fingerprint,'token'=>$token,'expires'=>time()+23*3600],JSON_THROW_ON_ERROR);
  if(!ftruncate($f,0)||!rewind($f)||fwrite($f,$cache)!==strlen($cache)||!fflush($f)){
   $failure='TOKEN_CACHE_WRITE';return null;
  }
  return $token;
 }catch(Throwable $e){$failure='TOKEN_INTERNAL_ERROR';return null;}
 finally{flock($f,LOCK_UN);fclose($f);}
}

// Frozen text from the queued record preserves the count and dates at registration.
// Only known, single-line field values are extracted; malformed records never send.
function ppurio_vars(array $m,array $c):?array{
 $body=str_replace("\r\n","\n",(string)$m['body']);
 $patterns=[
  'admin_threshold'=>'~\A\[주차위반 누적 기준 도달 안내\]\n차량번호 : ([^\r\n]+)\n누적횟수 : ([0-9]+)회 / ([0-9]+)회\n누적 산정기간 : 최근 ([0-9]+)일\n[^\r\n]+\n출입제한 관리 : [^\r\n]+\z~u',
  'admin_appeal'=>'~\A\[주차위반 이의신청 접수 안내\]\n차량번호 : ([^\r\n]+)\n접수일시 : ([^\r\n]+)\n위반종류 : ([^\r\n]+)\n위반장소 : ([^\r\n]+)\n[^\r\n]+\n이의신청 관리 : [^\r\n]+\z~u',
  'violation'=>'~\A\[주차위반 단속 안내\]\n차량번호 : ([^\r\n]+)\n단속일시 : ([^\r\n]+)\n위반장소 : ([^\r\n]+)\n위반내용 : ([^\r\n]+)\n누적횟수 : ([0-9]+)회 / ([0-9]+)회 \(최근 ([0-9]+)일\)\n[^\r\n]*\n단속내역 및 현장사진 확인 : ([^\r\n]+)\n관리사무소 드림\z~u',
  'warning'=>'~\A\[차량출입 제한 사전경고\]\n차량번호 : ([^\r\n]+)\n누적횟수 : ([0-9]+)회 / ([0-9]+)회\n[^\r\n]*\n단속내역 확인 : ([^\r\n]+)\n관리사무소 드림\z~u',
  'restriction'=>'~\A\[주차규정 위반에 따른 차량출입 제한 안내\]\n\n[^\r\n]+\n\n• 차량번호 : ([^\r\n]+)\n• 누적 위반횟수 : ([0-9]+)회\n• 출입제한 시작일 : (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\n• 출입제한 종료일 : (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\n\n[^\r\n]+\n\n- 능동역센트럴경남아너스빌 관리사무소 -\z~u',
  'release'=>'~\A\[차량출입 제한 해제 안내\]\n차량번호 : ([^\r\n]+)\n해제일시 : ([^\r\n]+)\n[^\r\n]*\n[^\r\n]*\n관리사무소 드림\z~u',
 ];
 $kind=(string)$m['kind'];
 if(!isset($patterns[$kind])||preg_match($patterns[$kind],$body,$a)!==1||$a[1]!==$m['plate'])return null;
 if(in_array($kind,['violation','warning'],true)){
  $i=$kind==='violation'?8:4;
  $url=$a[$i];
  if(!preg_match('~\Ahttps://[^\r\n]+/view\.php\?t=([a-f0-9]{32})\z~D',$url,$t)||$url!==url_for_token($t[1]))return null;
  // The approved template normally contains a fixed URL prefix and a token variable.
  // If the entire URL is a variable instead, explicitly set link_variable=full_url.
  $mode=$c['link_variable']??'token';
  if(!in_array($mode,['token','full_url'],true))return null;
  $a[$i]=$mode==='token'?$t[1]:$url;
 }
 $vars=[];for($i=1;$i<count($a);$i++)$vars['var'.$i]=(string)$a[$i];
 return $vars;
}
// A queued/rejected legacy restriction notice contained three variables. Recover
// its missing count from the same active restriction, never from unrelated recent violations.
function restriction_notice_record(array $m):?array{
 if(!preg_match('/\Arestriction:([1-9][0-9]*)\z/',(string)$m['event_key'],$id))return null;
 $r=one("SELECT * FROM park_restrictions WHERE id=? AND state='active' AND ends_at>NOW()",[(int)$id[1]]);
 if(!$r||$r['plate']!==$m['plate'])return null;
 $vars=ppurio_vars($m,[]);
 if($vars!==null)return $vars['var3']===$r['starts_at']&&$vars['var4']===$r['ends_at']?$m:null;
 $old='~\A\[차량출입 제한 확정 안내\]\n차량번호 : ([^\r\n]+)\n제한기간 : ([^\r\n]+) ~ ([^\r\n]+)\n제한사유 : 주차위반 누적\n[^\r\n]*\n관리사무소 드림\z~u';
 if(preg_match($old,(string)$m['body'],$a)!==1||$a[1]!==$r['plate']||$a[2]!==$r['starts_at']||$a[3]!==$r['ends_at'])return null;
 $n=(int)scalar("SELECT COUNT(*) FROM park_violations WHERE restriction_id=? AND state='valid'",[(int)$id[1]]);
 if($n<(int)$r['threshold_at_approval'])return null;
 $m['body']=restriction_body($r['plate'],$n,$r['starts_at'],$r['ends_at']);
 return $m;
}
function ppurio_response_code($j,int $status,int $err):string{
 if(is_array($j)){
  $code=$j['code']??$j['resultCode']??$j['errorCode']??null;
  if((is_string($code)||is_int($code))&&preg_match('/\A[0-9]{1,8}\z/',(string)$code)){
   // Only documented, fixed description labels are stored; never arbitrary provider text.
   $reasons=['1000'=>'OK','2000'=>'INVALID_MESSAGE','3001'=>'INVALID_AUTH_HEADER','3002'=>'INVALID_TOKEN','3003'=>'INVALID_IP','3004'=>'INVALID_ACCOUNT','3005'=>'INVALID_TOKEN','3006'=>'INVALID_AUTH_HEADER','3008'=>'TOO_MANY_REQUESTS','4004'=>'API_DISABLED','4006'=>'INVALID_AUTH_KEY','4007'=>'NO_AUTH_KEY'];
   return 'PPURIO_'.(string)$code.'_HTTP_'.$status.(isset($reasons[(string)$code])?'_'.$reasons[(string)$code]:'');
  }
 }
 return 'HTTP_'.$status.'_CURL_'.$err;
}
function send_pending(int $limit=5,?string $eventPrefix=null,bool $exactEvent=false):int{
 $c=biz_config();if(empty($c['enabled'])||!extension_loaded('curl'))return 0;
 if(($c['api_base']??'')!=='https://message.ppurio.com'||empty($c['account'])||empty($c['api_key']))return 0;
 $profile=trim((string)($c['sender_profile']??''));
 $ownerMessageType=(string)($c['message_type']??'ALT');
 $ownerFallback=!empty($c['fallback_lms']);
 $from=preg_replace('/\D/','',(string)($c['from']??''));
 $sent=0;
 $sql="SELECT * FROM park_message_logs WHERE state='queued' AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)";
 $params=[];if($eventPrefix!==null){if($exactEvent){$sql.=" AND event_key=?";$params=[$eventPrefix];}else{$sql.=" AND LEFT(event_key,CHAR_LENGTH(?))=?";$params=[$eventPrefix,$eventPrefix];}}
 foreach(all($sql." ORDER BY id LIMIT ".max(1,min(50,$limit)),$params) as $m){
   $isAdminNotice=in_array($m['kind'],['admin_threshold','admin_appeal'],true);
   $messageType=($isAdminNotice||$m['kind']==='restriction')?'ALT':$ownerMessageType;
   $fallback=$isAdminNotice?false:$ownerFallback;
   $code=trim((string)($c['templates'][$m['kind']]??''));if(!$code){
    if($m['kind']==='restriction')q("UPDATE park_message_logs SET state='rejected',result_code='CONFIG_RESTRICTION_TEMPLATE_REQUIRED' WHERE id=? AND state='queued'",[$m['id']]);
    continue;
   }
   if(!str_starts_with($m['event_key'],'test:')&&$isAdminNotice){
    if(!admin_notice_still_valid($m)){q("UPDATE park_message_logs SET state='skipped',result_code='ADMIN_NOTICE_NO_LONGER_VALID' WHERE id=? AND state='queued'",[$m['id']]);continue;}
   }elseif(!str_starts_with($m['event_key'],'test:')){
    $v=one('SELECT phone FROM park_vehicles WHERE plate=? AND active=1',[$m['plate']]);
    if(!$v||$v['phone']!==$m['phone']){q("UPDATE park_message_logs SET state='skipped',result_code='RECIPIENT_CHANGED' WHERE id=? AND state='queued'",[$m['id']]);continue;}
   }
   if(q("UPDATE park_message_logs SET state='sending',attempts=attempts+1 WHERE id=? AND state='queued'",[$m['id']])->rowCount()!==1)continue;
   try{
    // PPURIO /v1/kakao required-field validation, according to the supplied guide.
    if($profile===''||mb_strlen($profile,'UTF-8')>20){q("UPDATE park_message_logs SET state='rejected',result_code='CONFIG_SENDER_PROFILE_REQUIRED' WHERE id=?",[$m['id']]);continue;}
    if(!in_array($messageType,['ALT','ALL','ALH','ALI'],true)){q("UPDATE park_message_logs SET state='rejected',result_code='CONFIG_MESSAGE_TYPE' WHERE id=?",[$m['id']]);continue;}
    if(mb_strlen((string)$c['account'],'UTF-8')>20||!is_string($code)||mb_strlen($code,'UTF-8')>100){q("UPDATE park_message_logs SET state='rejected',result_code='CONFIG_ACCOUNT_OR_TEMPLATE_LENGTH' WHERE id=?",[$m['id']]);continue;}
    if(!preg_match('/\A[0-9]{8,16}\z/',(string)$m['phone'])||!preg_match('/\A[a-f0-9]{32}\z/',(string)$m['refkey'])){q("UPDATE park_message_logs SET state='rejected',result_code='INVALID_TARGET_OR_REFKEY' WHERE id=?",[$m['id']]);continue;}
    if($m['kind']==='restriction'&&!str_starts_with($m['event_key'],'test:')){
     $valid=restriction_notice_record($m);
     if($valid===null){q("UPDATE park_message_logs SET state='skipped',result_code='RESTRICTION_NO_LONGER_VALID_OR_INVALID_DATA' WHERE id=?",[$m['id']]);continue;}
     if($valid['body']!==$m['body']){
      $m=$valid;q('UPDATE park_message_logs SET body=? WHERE id=?',[$m['body'],$m['id']]);
     }
    }
    $vars=ppurio_vars($m,$c);
    if($vars===null){q("UPDATE park_message_logs SET state='rejected',result_code='TEMPLATE_VARIABLES_INVALID' WHERE id=?",[$m['id']]);continue;}
    $tooLong=false;foreach($vars as $var){if(mb_strlen($var,'UTF-8')>100){$tooLong=true;break;}}
    if($tooLong){q("UPDATE park_message_logs SET state='rejected',result_code='TEMPLATE_VARIABLE_TOO_LONG' WHERE id=?",[$m['id']]);continue;}
    if($fallback&&strlen((string)$m['body'])>2000){q("UPDATE park_message_logs SET state='rejected',result_code='FALLBACK_CONTENT_TOO_LONG' WHERE id=?",[$m['id']]);continue;}
    if($fallback&&!preg_match('/\A[0-9]{8,16}\z/',$from)){q("UPDATE park_message_logs SET state='rejected',result_code='CONFIG_FALLBACK_FROM' WHERE id=?",[$m['id']]);continue;}
    $tokenError=null;$token=biz_token($c,$tokenError);if(!$token){q("UPDATE park_message_logs SET state='rejected',result_code=? WHERE id=?",[$tokenError??'TOKEN_FAILURE',$m['id']]);continue;}
    $payload=[
     'account'=>$c['account'],'messageType'=>$messageType,'senderProfile'=>$profile,'templateCode'=>$code,
     'duplicateFlag'=>'N','targetCount'=>1,
     'targets'=>[['to'=>$m['phone'],'changeWord'=>$vars]],
     'isResend'=>$fallback?'Y':'N','refKey'=>$m['refkey'],
    ];
    if($fallback)$payload['resend']=['messageType'=>'LMS','from'=>$from,'subject'=>'주차관리 안내','content'=>$m['body']];
    [$status,$j,$err]=request_json($c['api_base'].'/v1/kakao',['Authorization: Bearer '.$token,'Content-Type: application/json; charset=utf-8','Accept: application/json'],$payload);
    $key=is_array($j)?($j['messsageKey']??$j['messageKey']??$j['messagekey']??$j['data']['messageKey']??$j['result']['messageKey']??$j['targets'][0]['messageKey']??null):null;
    $key=is_string($key)&&preg_match('/\A[A-Za-z0-9_-]{1,100}\z/',$key)?$key:'';
    // The supplied guide specifies HTTP 200 + code 1000 = accepted, even if the
    // receipt key is absent. Other replies do not become success just by having a key.
    $resultCode=is_array($j)?($j['code']??null):null;
    $state=(!$err&&$status===200&&(string)$resultCode==='1000')?'accepted':((!$err&&in_array($status,[400,401,403,422],true))?'rejected':'unknown');
    q('UPDATE park_message_logs SET state=?,provider_id=?,result_code=? WHERE id=?',[$state,$key,ppurio_response_code($j,$status,$err),$m['id']]);$sent++;
   }catch(Throwable $e){q("UPDATE park_message_logs SET state='unknown',result_code='CHECK_PROVIDER' WHERE id=?",[$m['id']]);}
 }
 return $sent;
}
