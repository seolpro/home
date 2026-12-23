<?php
// Temporary read-only diagnostic; remove after use.
// No credentials, vehicle data, absolute paths, or raw exception messages are printed.
declare(strict_types=1);
ini_set('display_errors','0');
ini_set('log_errors','1');
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if(!isset($_GET['key'])||!is_string($_GET['key'])||!hash_equals('f3c82127a98d4cebb62f',$_GET['key'])){
 http_response_code(404);exit('Not found');
}
register_shutdown_function(static function(){
 $err=error_get_last();
 if($err&&in_array($err['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR],true)){
  echo "\n[FATAL] ".basename($err['file']).' line '.(int)$err['line'].' / PHP error type '.(int)$err['type']."\n";
 }
});
function pdiag(string $name,string $state):void{echo $name.' : '.$state."\n";}
function pdiag_config(string $path){
 ob_start();
 try{return (static function($file){return require $file;})($path);}
 finally{ob_end_clean();}
}
echo "PARKING SERVER CHECK\n====================\n";
pdiag('PHP',PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION);
pdiag('HTTPS',!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'?'OK':'NOT DETECTED');
foreach(['pdo_mysql','mbstring','gd','curl','tokenizer'] as $ext)pdiag('PHP extension '.$ext,extension_loaded($ext)?'OK':'MISSING');
$root=realpath(dirname(__DIR__));
if($root===false){pdiag('www root','FAIL');exit;}
$private=$root.'/private_config';$storage=$root.'/private_storage/parking';$photo=$storage.'/photos';
echo "\n[1] Paths and protection files\n";
foreach(['private_config'=>$private,'private_storage/parking'=>$storage,'photos'=>$photo] as $label=>$dir){
 pdiag($label,is_dir($dir)?'FOUND':'MISSING');
 pdiag($label.'/.htaccess',is_readable($dir.'/.htaccess')?'FOUND':'MISSING / UNREADABLE');
 $rules=@file_get_contents($dir.'/.htaccess');
 pdiag($label.' deny directive',is_string($rules)&&preg_match('/^[ \t]*(?:Require[ \t]+all[ \t]+denied|Deny[ \t]+from[ \t]+all)[ \t]*\r?$/mi',$rules)?'FOUND':'NOT FOUND');
}
pdiag('photo folder writable',is_writable($photo)?'OK':'NO');
echo "NOTE: actual HTTP 403 must be tested separately; these checks inspect files only.\n";
echo "\n[2] PHP syntax\n";
$files=[];
foreach(['index.php','common.php','logic.php','message.php','xlsx.php','setup.php','view.php','photo.php','cron.php'] as $f)$files[$f]=__DIR__.'/'.$f;
foreach(['parking_config.php','parking_bizppurio.php','db_common.php'] as $f)$files[$f]=$private.'/'.$f;
$parse=[];
foreach($files as $label=>$f){
 if(!is_readable($f)){pdiag($label,'MISSING / UNREADABLE'.($label==='setup.php'?' (normal after installation)':''));continue;}
 if(!function_exists('token_get_all')){pdiag($label,'NOT TESTED: tokenizer missing');continue;}
 try{token_get_all(file_get_contents($f),TOKEN_PARSE);$parse[$label]=true;pdiag($label,'SYNTAX OK');}
 catch(Throwable $e){$parse[$label]=false;pdiag($label,'SYNTAX FAIL line '.$e->getLine().' ('.get_class($e).')');}
}
$src=@file_get_contents(__DIR__.'/common.php');
pdiag('v1.1 www path patch detected',is_string($src)&&strpos($src,'$root=realpath(dirname(__DIR__));')!==false?'YES':'NO / DIFFERENT VERSION');
echo "\n[3] Parking configuration and database\n";
if(!is_readable($files['parking_config.php'])||($parse['parking_config.php']??true)===false){pdiag('parking config','STOP: fix file first');exit;}
try{$cfg=pdiag_config($files['parking_config.php']);}catch(Throwable $e){pdiag('parking config','EXECUTION FAIL '.get_class($e).' line '.$e->getLine());exit;}
if(!is_array($cfg)){pdiag('parking config','FAIL: not an array');exit;}
pdiag('parking config','ARRAY OK');
pdiag('base_url',rtrim((string)($cfg['base_url']??''),'/')==='https://seolhopro.mycafe24.com/parking'?'OK':'MISMATCH / MISSING');
pdiag('setup key',(isset($cfg['setup_key'])&&is_string($cfg['setup_key'])&&strlen($cfg['setup_key'])>=32&&!str_starts_with($cfg['setup_key'],'CHANGE_'))?'PRESENT':'INVALID / MISSING');
$dsn=(string)($cfg['dsn']??'');$dbUser=(string)($cfg['db_user']??'');$dbPass=(string)($cfg['db_password']??'');
$explicit=$dsn!==''&&$dbUser!==''&&!str_contains($dsn,'YOUR_DB')&&$dbUser!=='YOUR_DB_USER';
$useCommon=array_key_exists('use_common_db',$cfg)?$cfg['use_common_db']===true:!$explicit;
pdiag('DB configuration source',$useCommon?'db_common.php':'parking_config.php');
if($useCommon){
 if(!is_readable($files['db_common.php'])||($parse['db_common.php']??true)===false){pdiag('common db config','STOP: fix file first');exit;}
 try{$c=pdiag_config($files['db_common.php']);}catch(Throwable $e){pdiag('common db config','EXECUTION FAIL '.get_class($e).' line '.$e->getLine());exit;}
 if(!is_array($c)){pdiag('common db config','FAIL: not an array');exit;}
 $valid=true;foreach(['host','name','user','pass','charset'] as $k){$ok=array_key_exists($k,$c)&&is_string($c[$k])&&($k==='pass'||trim($c[$k])!=='');pdiag('common config field '.$k,$ok?'OK':'MISSING / INVALID');$valid=$valid&&$ok;}
 if(!$valid)exit;
 if(!preg_match('/^[A-Za-z0-9_]+$/D',$c['charset'])||preg_match('/[;\r\n]/',$c['host'].$c['name'])){pdiag('common db config','FAIL: invalid format');exit;}
 $dsn='mysql:host='.$c['host'].';dbname='.$c['name'].';charset='.$c['charset'];$dbUser=$c['user'];$dbPass=$c['pass'];unset($c);
}
if(!$useCommon&&!$explicit){pdiag('DB configuration','FAIL: placeholder or missing');exit;}
if(!extension_loaded('pdo_mysql')){pdiag('DB connection','STOP: pdo_mysql missing');exit;}
try{
 $db=new PDO($dsn,$dbUser,$dbPass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>6]);
 pdiag('DB connection','OK');
 $db->exec("SET time_zone='+09:00'");pdiag('DB time zone','OK');
 $exists=$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='park_users'")->fetchColumn();
 pdiag('park_users table',(int)$exists>0?'FOUND':'MISSING: initial installation required');
 if((int)$exists>0){
  $count=(int)$db->query('SELECT COUNT(*) FROM park_users')->fetchColumn();
  pdiag('administrator/account data',$count>0?'EXISTS':'NONE: initial installation required');
 }
}catch(PDOException $e){
 $state=preg_replace('/[^A-Z0-9]/','',(string)$e->getCode());$driver=(int)($e->errorInfo[1]??0);
 pdiag('DB test','FAIL SQLSTATE '.$state.' driver code '.$driver);
}catch(Throwable $e){pdiag('DB test','FAIL '.get_class($e).' line '.$e->getLine());}
echo "\nFINISHED. Remove this check file from the server.\n";
