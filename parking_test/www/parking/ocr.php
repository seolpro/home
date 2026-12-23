<?php
declare(strict_types=1);
require __DIR__.'/common.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function ocr_reply(int $status,array $payload):never {
 http_response_code($status);echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;
}
function ocr_fail(int $status,string $message):never {ocr_reply($status,['ok'=>false,'error'=>$message]);}
if($_SERVER['REQUEST_METHOD']!=='POST')ocr_fail(405,'POST 요청만 허용됩니다.');
if(!user())ocr_fail(401,'로그인이 필요합니다.');
try{check_csrf();}catch(Throwable $e){ocr_fail(403,'보안 토큰이 만료되었습니다. 새로고침하세요.');}
try{
 $file=$privateDir.'/parking_ocr.php';$conf=is_file($file)?require $file:[];
 if(!is_array($conf)||($conf['enabled']??false)!==true)ocr_fail(503,'외부 OCR이 비활성화되어 있습니다.');
 $url=trim((string)($conf['invoke_url']??''));$secret=trim((string)($conf['secret_key']??''));
 $parts=parse_url($url);
 if(!$parts||($parts['scheme']??'')!=='https'||!preg_match('/\A[a-z0-9-]+\.apigw\.ntruss\.com\z/i',(string)($parts['host']??''))||
    isset($parts['user'],$parts['pass'])||isset($parts['user'])||isset($parts['pass'])||
    (isset($parts['port'])&&$parts['port']!==443)||isset($parts['query'])||isset($parts['fragment'])||
    !str_ends_with((string)($parts['path']??''),'/general')||$secret===''||preg_match('/[\r\n]/',$secret))
  ocr_fail(503,'CLOVA OCR Invoke URL 및 Secret Key 설정을 확인하세요.');
 $f=$_FILES['image']??null;if(!is_array($f)||($f['error']??-1)!==UPLOAD_ERR_OK||!is_string($f['tmp_name']??null)||!is_uploaded_file($f['tmp_name']))ocr_fail(400,'인식 이미지가 없습니다.');
 $size=filesize($f['tmp_name']);if($size===false||$size<100||$size>2*1024*1024)ocr_fail(400,'OCR 사진은 2MB 이하 JPEG여야 합니다.');
 $info=@getimagesize($f['tmp_name']);if(!$info||$info[2]!==IMAGETYPE_JPEG||$info[0]>3000||$info[1]>3000||$info[0]<10||$info[1]<10)ocr_fail(400,'번호판 JPEG 이미지 형식을 확인하세요.');
 $data=file_get_contents($f['tmp_name']);if($data===false)ocr_fail(400,'이미지를 읽을 수 없습니다.');
 if(!function_exists('curl_init'))ocr_fail(503,'PHP cURL 확장이 필요합니다.');
 // Global month-based attempt limit. File is stored in the existing denied directory.
 $limit=max(1,min(100000,(int)($conf['monthly_limit']??100)));
 $h=fopen($storageDir.'/ocr_api_usage.json','c+');if(!$h)ocr_fail(503,'OCR 사용량 파일 쓰기 권한을 확인하세요.');
 if(!flock($h,LOCK_EX)){fclose($h);ocr_fail(503,'OCR 사용량 잠금 실패');}
 $previous=stream_get_contents($h);$usage=json_decode($previous?:'[]',true);$month=date('Y-m');
 if(!is_array($usage)||($usage['month']??'')!==$month)$usage=['month'=>$month,'count'=>0,'last'=>0];
 if((int)$usage['count']>=$limit){flock($h,LOCK_UN);fclose($h);ocr_fail(429,'이번 달 OCR 호출 한도에 도달했습니다. 직접 입력하세요.');}
 if(time()-(int)($usage['last']??0)<2){flock($h,LOCK_UN);fclose($h);ocr_fail(429,'잠시 후 다시 인식하세요.');}
 $usage['count']=(int)$usage['count']+1;$usage['last']=time();rewind($h);ftruncate($h,0);$written=fwrite($h,json_encode($usage));fflush($h);flock($h,LOCK_UN);fclose($h);
 if($written===false)ocr_fail(503,'OCR 사용량 기록에 실패했습니다.');
 session_write_close();
 $payload=json_encode(['version'=>'V2','requestId'=>bin2hex(random_bytes(16)),'timestamp'=>(int)round(microtime(true)*1000),'lang'=>'ko','images'=>[['format'=>'jpg','name'=>'plate','data'=>base64_encode($data)]],'enableTableDetection'=>false],JSON_THROW_ON_ERROR);
 $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-OCR-SECRET: '.$secret],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
 $response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
 if($response===false)ocr_fail(502,'OCR 서버 연결 실패. 직접 입력하거나 다시 시도하세요.');
 if($status===401||$status===403)ocr_fail(502,'OCR 인증 오류. Invoke URL과 Secret Key를 확인하세요.');
 if($status===429)ocr_fail(429,'OCR 서비스 호출 한도에 도달했습니다.');
 if($status!==200)ocr_fail(502,'OCR 서비스 응답 오류 (HTTP '.$status.').');
 $json=json_decode($response,true);$image=$json['images'][0]??[];
 if(($image['inferResult']??'')!=='SUCCESS')ocr_fail(502,'OCR 서비스가 이미지 인식에 실패했습니다.');
 $lines=[];$line=[];
 foreach(($image['fields']??[]) as $field){
  $t=trim((string)($field['inferText']??''));if($t!=='')$line[]=$t;
  if(!empty($field['lineBreak'])&&$line){$lines[]=implode(' ',$line);$line=[];}
 }
 if($line)$lines[]=implode(' ',$line);
 ocr_reply(200,['ok'=>true,'text'=>mb_substr(implode("\n",$lines),0,500),'remaining'=>max(0,$limit-$usage['count'])]);
}catch(Throwable $e){ocr_fail(500,'OCR 처리 오류입니다. 관리자에게 설정 확인을 요청하세요.');}
