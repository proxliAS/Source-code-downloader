<?php
declare(strict_types=1);
ob_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
ini_set('display_errors','0'); error_reporting(0);
function out(array $v,int $status=200): void { while(ob_get_level()>0){@ob_end_clean();} if(!headers_sent()){http_response_code($status);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');} echo json_encode($v,JSON_INVALID_UTF8_SUBSTITUTE|JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{"success":false,"error":"JSON encode failed"}'; exit; }
$token=(string)($_GET['token']??'');
if(!preg_match('/^[a-f0-9]{40}$/',$token)) out(['success'=>false,'error'=>'Invalid or missing export token.'],400);
$path=sys_get_temp_dir().DIRECTORY_SEPARATOR.'asstudio_export_'.$token.'.json';
if(!is_file($path)||!is_readable($path)) out(['success'=>false,'error'=>'Source session expired. Run Analyze & Inspect again.'],404);
$data=json_decode((string)file_get_contents($path),true);
if(!is_array($data)) out(['success'=>false,'error'=>'Stored source session is corrupted.'],500);
if(isset($_GET['asset'])) {
 $i=filter_var($_GET['asset'],FILTER_VALIDATE_INT); if($i===false||!isset($data['files'][$i])) out(['success'=>false,'error'=>'Asset not found.'],404);
 $f=$data['files'][$i]; $raw=(string)($f['encoding']==='base64'?base64_decode((string)$f['content'],true):($f['content']??''));
 if(!is_string($raw)) out(['success'=>false,'error'=>'Asset decode failed.'],500);
 while(ob_get_level()>0){@ob_end_clean();} header('Content-Type: '.($f['mime']??'application/octet-stream')); header('Content-Length: '.strlen($raw)); header('Content-Disposition: inline; filename="'.str_replace('"','',(string)($f['name']??'asset')).'"'); echo $raw; exit;
}
$part=(string)($_GET['part']??''); if(!in_array($part,['html','css','js'],true)) out(['success'=>false,'error'=>'Unknown source part.'],400);
$source=(string)($data['source'][$part]??''); $total=strlen($source); $offset=max(0,(int)($_GET['offset']??0)); $limit=min(262144,max(1024,(int)($_GET['limit']??262144)));
if($offset>$total) out(['success'=>false,'error'=>'Chunk offset exceeds source length.'],416);
out(['success'=>true,'part'=>$part,'offset'=>$offset,'total'=>$total,'content'=>substr($source,$offset,$limit),'next_offset'=>min($total,$offset+$limit),'done'=>($offset+$limit)>=$total]);
