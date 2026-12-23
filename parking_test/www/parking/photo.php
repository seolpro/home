<?php
require __DIR__.'/common.php';
$id=(int)get('id');$ph=one('SELECT * FROM park_photos WHERE id=? AND deleted_at IS NULL',[$id]);
if(!$ph){http_response_code(404);exit;}
$u=user();$v=null;if(get('t')!==''||!$u){$v=lookup_token(get('t'));if(!$v||(int)$v['id']!==(int)$ph['violation_id']){http_response_code(403);exit;}}
elseif($u['role']!=='admin'&&!one('SELECT id FROM park_violations WHERE id=? AND guard_id=?',[$ph['violation_id'],$u['id']])){http_response_code(403);exit;}
if(!preg_match('/^[a-f0-9]{40}\.(webp|jpg)$/D',$ph['filename'])){http_response_code(404);exit;}
$file=$cfg['photo_dir'].'/'.$ph['filename'];if(!is_file($file)){http_response_code(404);exit;}
header('Content-Type: '.$ph['mime']);header('Content-Length: '.filesize($file));header('Content-Disposition: inline');readfile($file);
