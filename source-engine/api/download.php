<?php
declare(strict_types=1);
function send_error(string $message,int $status=400):void{
    http_response_code($status);header('Content-Type: application/json; charset=utf-8');echo json_encode(['success'=>false,'error'=>$message]);exit;
}
function dos_datetime():array{
    $t=getdate();$time=(($t['hours']&31)<<11)|(($t['minutes']&63)<<5)|((int)($t['seconds']/2)&31);
    $date=((($t['year']-1980)&127)<<9)|(($t['mon']&15)<<5)|($t['mday']&31);return [$time,$date];
}
function make_zip(array $entries):string{
    $body='';$central='';$offset=0;[$dt,$dd]=dos_datetime();
    foreach($entries as $name=>$data){
        $name=str_replace('\\','/',$name);$name=ltrim($name,'/');$name=preg_replace('~(^|/)\.\.?(/|$)~','_',$name);$name=substr($name,0,220);$raw=(string)$data;
        $compressed=gzdeflate($raw,6);if($compressed===false)$compressed=$raw;$method=8;$crc=(int)sprintf('%u',crc32($raw));
        $nl=strlen($name);$cl=strlen($compressed);$ul=strlen($raw);
        $local=pack('VvvvvvVVVvv',0x04034b50,20,0,$method,$dt,$dd,$crc,$cl,$ul,$nl,0).$name.$compressed;$body.=$local;
        $central.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0,$method,$dt,$dd,$crc,$cl,$ul,$nl,0,0,0,0,0,$offset).$name;$offset+=strlen($local);
    }
    $count=count($entries);$cs=strlen($central);$co=strlen($body);return $body.$central.pack('VvvvvVVv',0x06054b50,0,0,$count,$count,$cs,$co,0);
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')send_error('POST required',405);
$input=json_decode(file_get_contents('php://input'),true);
if(!is_array($input))send_error('Invalid request JSON.');
$files=[];
$token=(string)($input['token']??'');
if($token!==''){
    if(!preg_match('/^[a-f0-9]{40}$/',$token))send_error('Invalid export token.',403);
    $path=sys_get_temp_dir().DIRECTORY_SEPARATOR.'asstudio_export_'.$token.'.json';
    if(!is_file($path)||@filemtime($path)<time()-3600)send_error('Export expired. Please analyze the URL again.',410);
    $stored=json_decode((string)file_get_contents($path),true);
    if(!is_array($stored)||!is_array($stored['files']??null))send_error('Stored export could not be read.',500);
    $files=$stored['files'];
}else{$files=$input['files']??[];}
if(!is_array($files)||count($files)<1||count($files)>180)send_error('Invalid file list.');
$entries=['README-ASStudio.txt'=>"AS Studio Source Viewer export\nPublicly accessible source and linked assets only.\nThis is a static source collection; runtime-generated content may require a browser renderer.\n"];
$used=[];$total=0;
foreach($files as $i=>$f){
    if(!is_array($f))continue;
    $name=(string)($f['name']??('file-'.$i));$name=str_replace('\\','/',$name);$name=preg_replace('~(^|/)\.\.?(/|$)~','_',$name);
    $name=preg_replace('/[^a-zA-Z0-9._\\/-]/','_',$name);$name=trim($name,'/');
    if($name===''||$name==='.')$name='file-'.$i;
    $kind=(string)($f['kind']??'FILE');$content=(string)($f['content']??'');
    if(($f['encoding']??'')==='base64'){$decoded=base64_decode($content,true);if($decoded===false)continue;$content=$decoded;}
    $total+=strlen($content);if($total>18*1024*1024)send_error('Export exceeds 18 MB safety limit.',413);
    $folder='assets';if($kind==='CSS')$folder='css';elseif($kind==='JS')$folder='js';elseif($kind==='IMAGE')$folder='images';elseif($kind==='MEDIA')$folder='media';elseif($kind==='HTML')$folder='html';
    $entry=$folder.'/'.$name;$n=1;
    while(isset($used[$entry])){$ext=pathinfo($name,PATHINFO_EXTENSION);$stem=pathinfo($name,PATHINFO_FILENAME);$entry=$folder.'/'.$stem.'-'.$n.($ext!==''?'.'.$ext:'');$n++;}
    $used[$entry]=true;$entries[$entry]=$content;
}
if(count($entries)<=1)send_error('No valid files available for ZIP.');
$zip=make_zip($entries);
if($token!=='')@unlink($path);
header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="ASStudio-Website-Source.zip"');header('Content-Length: '.strlen($zip));header('Cache-Control: no-store');echo $zip;
