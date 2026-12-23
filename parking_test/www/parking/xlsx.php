<?php
// 최소 XLSX 판독 (첫 번째 시트, 값만; 매크로/수식 실행 없음)
function read_xlsx(string $path):array{
 if(!class_exists('ZipArchive')||!class_exists('DOMDocument'))throw new RuntimeException('XLSX 사용에는 PHP zip, dom 확장이 필요합니다. 또는 CSV로 저장하세요.');
 $z=new ZipArchive();if($z->open($path)!==true)throw new RuntimeException('XLSX 파일을 열 수 없습니다.');
 try{
 $load=function(string $name,bool $required=true)use($z):?DOMDocument{
  $stat=$z->statName($name);if(!$stat){if($required)throw new RuntimeException('XLSX 구조 오류');return null;}
  if($stat['size']>8*1024*1024)throw new RuntimeException('XLSX 내부 파일이 너무 큽니다.');
  $s=$z->getFromName($name);if(!is_string($s)||stripos($s,'<!DOCTYPE')!==false||stripos($s,'<!ENTITY')!==false)throw new RuntimeException('XLSX XML 구조 오류');
  $d=new DOMDocument();if(!@$d->loadXML($s,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))throw new RuntimeException('XLSX XML 해석 오류');return $d;
 };
 $work=$load('xl/workbook.xml');$wx=new DOMXPath($work);$first=$wx->query("//*[local-name()='sheets']/*[local-name()='sheet']")->item(0);if(!$first)throw new RuntimeException('엑셀 시트가 없습니다.');
 $rid=$first->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships','id');$rels=$load('xl/_rels/workbook.xml.rels');$rx=new DOMXPath($rels);$target='';
 foreach($rx->query("//*[local-name()='Relationship']") as $rel)if($rel->getAttribute('Id')===$rid){$target=$rel->getAttribute('Target');break;}
 $target=ltrim($target,'/');if(!str_starts_with($target,'xl/'))$target='xl/'.$target;
 if(!preg_match('#^xl/worksheets/[a-zA-Z0-9_.-]+\.xml$#D',$target))throw new RuntimeException('첫 시트 형식이 지원되지 않습니다.');
 $strings=[];$ss=$load('xl/sharedStrings.xml',false);if($ss){$sx=new DOMXPath($ss);foreach($sx->query("//*[local-name()='si']") as $si){$v='';foreach($sx->query(".//*[local-name()='t']",$si) as $tx)$v.=$tx->textContent;$strings[]=$v;if(count($strings)>50000)throw new RuntimeException('공유문자열이 너무 많습니다.');}}
 $sheet=$load($target);$x=new DOMXPath($sheet);$rows=[];
 foreach($x->query("//*[local-name()='sheetData']/*[local-name()='row']") as $row){
  if(count($rows)>5000)throw new RuntimeException('5000건 이하로 나누세요.');
  $cells=[];foreach($x->query("./*[local-name()='c']",$row) as $c){
   if(!preg_match('/^([A-Z]+)[0-9]+$/D',$c->getAttribute('r'),$m))continue;$col=0;foreach(str_split($m[1]) as $ch)$col=$col*26+ord($ch)-64;$col--;if($col>100)continue;
   $v=$x->query("./*[local-name()='v']",$c)->item(0)?->textContent??'';$t=$c->getAttribute('t');
   if($t==='s')$v=$strings[(int)$v]??'';elseif($t==='inlineStr'){$v='';foreach($x->query(".//*[local-name()='t']",$c) as $tx)$v.=$tx->textContent;}
   $cells[$col]=$v;
  }
  if(!$cells)continue;$r=array_fill(0,max(array_keys($cells))+1,'');foreach($cells as $k=>$v)$r[$k]=$v;$rows[]=$r;
 }
 return $rows;
 }finally{$z->close();}
}
