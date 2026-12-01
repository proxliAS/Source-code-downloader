<?php
declare(strict_types=1);
ob_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors','0');
error_reporting(0);
@set_time_limit(90);

function json_out(array $data,int $status=200): void {
    while(ob_get_level()>0){@ob_end_clean();}
    if(!headers_sent()){http_response_code($status);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');}
    $json=json_encode($data,JSON_INVALID_UTF8_SUBSTITUTE|JSON_PARTIAL_OUTPUT_ON_ERROR);
    echo $json!==false?$json:'{"success":false,"error":"JSON encoding failed."}';
    exit;
}
function fail(string $message,int $status=400): void { json_out(['success'=>false,'error'=>$message],$status); }
set_exception_handler(function(Throwable $e):void{json_out(['success'=>false,'error'=>'Server exception: '.$e->getMessage()],500);});
register_shutdown_function(function():void{
    $e=error_get_last();
    if($e && in_array($e['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR],true)){
        json_out(['success'=>false,'error'=>'PHP fatal error: '.$e['message'].' at line '.$e['line']],500);
    }
});
if(!function_exists('str_contains')){function str_contains(string $h,string $n):bool{return $n===''||strpos($h,$n)!==false;}}
if(!function_exists('str_starts_with')){function str_starts_with(string $h,string $n):bool{return $n===''||strpos($h,$n)===0;}}
if(!function_exists('str_ends_with')){function str_ends_with(string $h,string $n):bool{return $n===''||substr($h,-strlen($n))===$n;}}

function public_host(string $host):bool{
    static $cache=[];
    $host=trim(strtolower($host),'[]');
    if(array_key_exists($host,$cache))return $cache[$host];
    if($host===''||$host==='localhost'||str_ends_with($host,'.local')||str_ends_with($host,'.internal'))return $cache[$host]=false;
    if(filter_var($host,FILTER_VALIDATE_IP))return $cache[$host]=(bool)filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);
    $ips=[];
    if(function_exists('dns_get_record')){
        foreach((@dns_get_record($host,DNS_A|DNS_AAAA)?:[]) as $r){
            if(!empty($r['ip']))$ips[]=$r['ip'];
            if(!empty($r['ipv6']))$ips[]=$r['ipv6'];
        }
    }
    if(!$ips)$ips=@gethostbynamel($host)?:[];
    if(!$ips)return $cache[$host]=false;
    foreach(array_unique($ips) as $ip){
        if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))return $cache[$host]=false;
    }
    return $cache[$host]=true;
}
function valid_url(string $url):bool{
    if(strlen($url)>4096||!filter_var($url,FILTER_VALIDATE_URL))return false;
    $p=parse_url($url);
    return $p && in_array(strtolower($p['scheme']??''),['http','https'],true)&&!empty($p['host'])&&!isset($p['user'])&&!isset($p['pass'])&&public_host($p['host']);
}
function resolve_url(string $base,string $ref):?string{
    $ref=trim(html_entity_decode($ref,ENT_QUOTES|ENT_HTML5,'UTF-8'));
    if($ref===''||preg_match('~^(data:|javascript:|mailto:|tel:|blob:|#)~i',$ref))return null;
    if(preg_match('~^https?://~i',$ref))return preg_replace('~#.*$~','',$ref);
    $p=parse_url($base);if(!$p||empty($p['host']))return null;
    $scheme=$p['scheme']??'https';$host=$p['host'];$port=isset($p['port'])?':'.$p['port']:'';
    if(str_starts_with($ref,'//'))return $scheme.':'.$ref;
    $r=parse_url($ref);if($r===false)return null;
    if(isset($r['host']))return $scheme.'://'.$r['host'].(isset($r['port'])?':'.$r['port']:'').($r['path']??'/').(isset($r['query'])?'?'.$r['query']:'');
    $path=$r['path']??'';$query=isset($r['query'])?'?'.$r['query']:'';
    if($path==='')$new=$p['path']??'/';
    elseif(str_starts_with($path,'/'))$new=$path;
    else{$bp=$p['path']??'/';$dir=preg_replace('~/[^/]*$~','/',$bp);$new=$dir.$path;}
    $segments=[];
    foreach(explode('/',$new) as $seg){
        if($seg===''||$seg==='.')continue;
        if($seg==='..'){array_pop($segments);continue;}
        $segments[]=$seg;
    }
    return $scheme.'://'.$host.$port.'/'.implode('/',$segments).$query;
}
function fetch_url(string $url,int $limit,int $timeout=18,string $referer=''):?array{
    $current=$url;
    for($hop=0;$hop<=5;$hop++){
        if(!valid_url($current))return ['error'=>'Redirect/resource URL failed public-host validation.','status'=>400];
        $body='';$status=0;$mime='';$location='';
        if(function_exists('curl_init')){
            $ch=curl_init($current);
            curl_setopt_array($ch,[
                CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>$timeout,
                CURLOPT_USERAGENT=>'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                CURLOPT_HTTPHEADER=>array_merge(['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8','Accept-Language: en-US,en;q=0.9','Cache-Control: no-cache'], $referer!==''?['Referer: '.$referer]:[]),
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_ENCODING=>'',
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION=>function($ch,$line)use(&$location){if(preg_match('~^Location:\s*(.+)$~i',trim($line),$m))$location=trim($m[1]);return strlen($line);},
                CURLOPT_WRITEFUNCTION=>function($ch,$chunk)use(&$body,$limit){if(strlen($body)+strlen($chunk)>$limit)return 0;$body.=$chunk;return strlen($chunk);}
            ]);
            $ok=curl_exec($ch);$err=curl_error($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$mime=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);curl_close($ch);
            if($ok===false||$err!=='')return ['error'=>'Connection failed: '.$err,'status'=>502];
        }else{
            if(!ini_get('allow_url_fopen'))return ['error'=>'Enable PHP cURL or allow_url_fopen in cPanel.','status'=>503];
            $ctx=stream_context_create(['http'=>['method'=>'GET','timeout'=>$timeout,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,'header'=>"User-Agent: Mozilla/5.0 ASStudioSourceViewer\r\nAccept: */*\r\nAccept-Language: en-US,en;q=0.9\r\n"],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
            $fp=@fopen($current,'rb',false,$ctx);if(!$fp)return ['error'=>'Could not open remote URL. Check outbound HTTP, DNS and TLS on hosting.','status'=>502];
            foreach((stream_get_meta_data($fp)['wrapper_data']??[]) as $h){
                if(preg_match('~^HTTP/\S+\s+(\d{3})~i',$h,$m))$status=(int)$m[1];
                if(preg_match('~^Content-Type:\s*(.+)$~i',$h,$m))$mime=trim($m[1]);
                if(preg_match('~^Location:\s*(.+)$~i',$h,$m))$location=trim($m[1]);
            }
            while(!feof($fp)){$chunk=fread($fp,65536);if($chunk===false)break;$body.=$chunk;if(strlen($body)>$limit){fclose($fp);return ['error'=>'Remote resource exceeds size limit.','status'=>413];}}
            fclose($fp);
        }
        if(in_array($status,[301,302,303,307,308],true)&&$location!==''){
            if($hop===5)return ['error'=>'Too many redirects.','status'=>508];
            $next=resolve_url($current,$location);if(!$next)return ['error'=>'Invalid redirect URL.','status'=>502];$current=$next;continue;
        }
        if($status<200||$status>=300)return ['error'=>'Target returned HTTP '.$status.($status===403?' (Forbidden / WAF rule).':''),'status'=>$status,'url'=>$current];
        return ['data'=>$body,'mime'=>strtolower(trim(explode(';',$mime)[0])),'status'=>$status,'url'=>$current];
    }
    return ['error'=>'Redirect limit reached.','status'=>508];
}
function attrs(string $tag):array{
    $out=[];
    $pattern="~([a-zA-Z_:][-a-zA-Z0-9_:.]*)\\s*=\\s*(?:\"([^\"]*)\"|'([^']*)'|([^\\s>]+))~";
    if(preg_match_all($pattern,$tag,$m,PREG_SET_ORDER)){
        foreach($m as $a){
            // PREG_SET_ORDER can leave unmatched capture groups as NULL.
            $double=isset($a[2])?(string)$a[2]:'';
            $single=isset($a[3])?(string)$a[3]:'';
            $bare=isset($a[4])?(string)$a[4]:'';
            $value=$double!==''?$double:($single!==''?$single:$bare);
            $out[strtolower((string)$a[1])]=html_entity_decode($value,ENT_QUOTES|ENT_HTML5,'UTF-8');
        }
    }
    return $out;
}
function clean_path_name(string $url,int $n):string{
    $path=rawurldecode(parse_url($url,PHP_URL_PATH)?:'');$parts=array_values(array_filter(explode('/',$path),fn($x)=>$x!==''&&$x!=='.'&&$x!=='..'));
    if(!$parts)$parts=['asset-'.$n];
    $parts=array_map(function($part){$part=preg_replace('/[^a-zA-Z0-9._-]/','_',$part);return substr($part,0,80)?:'asset';},$parts);
    return substr(implode('/',$parts),0,180);
}
function add_ref(array &$queue,array &$seen,string $url,string $kind):void{
    if(count($queue)>=220||isset($seen[$url])||isset($queue[$url]))return;
    $queue[$url]=$kind;
}
function css_refs(string $css,string $base):array{
    $out=[];
    if(preg_match_all('~@import\s+(?:url\(\s*)?[\'"]?([^\'"\s\)]+)[\'"]?\s*\)?[^;]*;~i',$css,$m)){
        foreach($m[1] as $r){$u=resolve_url($base,$r);if($u)$out[$u]='CSS';}
    }
    if(preg_match_all('~url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)~i',$css,$m)){
        foreach($m[1] as $r){$u=resolve_url($base,trim($r));if($u)$out[$u]='ASSET';}
    }
    return $out;
}
function js_refs(string $js,string $base):array{
    $out=[];
    $patterns=[
        '~(?:from\s*|import\s*\()\s*[\'"]([^\'"]+)[\'"]~',
        '~import\s*[\'"]([^\'"]+)[\'"]~',
        '~(?:fetch|Worker|SharedWorker)\s*\(\s*[\'"]([^\'"]+)[\'"]~'
    ];
    foreach($patterns as $p)if(preg_match_all($p,$js,$m))foreach($m[1] as $r){
        if(str_starts_with($r,'.')||str_starts_with($r,'/')){$u=resolve_url($base,$r);if($u)$out[$u]='JS';}
    }
    // Bundlers sometimes keep chunk names in string arrays rather than import() calls.
    if(preg_match_all('~[\'\"]((?:\\./|/)[^\'\"]+\\.(?:m?js|css|json|wasm|svg|png|jpe?g|webp|woff2?)(?:\\?[^\'\"]*)?)[\'\"]~i',$js,$m)){
        foreach($m[1] as $r){$u=resolve_url($base,$r);if($u)$out[$u]=preg_match('~\\.css(?:\\?|$)~i',$r)?'CSS':'JS';}
    }
    return $out;
}
function add_tag_refs(string $html,string $base,array &$queue,array &$seen):void{
    if(preg_match_all('~<(?:link|script|img|source|video|audio|iframe|object|embed|input|meta)\b[^>]*>~is',$html,$tags)){
        foreach($tags[0] as $tag){
            $a=attrs($tag);$tagName=strtolower((string)strtok(substr($tag,1),' >'));
            foreach(['href','src','content','data-src','data-lazy-src','data-original','data-background','poster'] as $key){
                if(empty($a[$key]))continue;if($key==='content'&&!(strtolower($a['property']??'')==='og:image'||strtolower($a['property']??'')==='og:image:url'))continue;$kind='ASSET';
                if($key==='href'&&str_contains(strtolower($a['rel']??''),'stylesheet'))$kind='CSS';
                elseif($key==='href'&&str_contains(strtolower($a['rel']??''),'icon'))$kind='IMAGE';
                elseif($key==='href'&&(str_contains(strtolower($a['rel']??''),'modulepreload')||strtolower($a['as']??'')==='script'))$kind='JS';
                elseif($tagName==='meta'&&in_array(strtolower($a['property']??''),['og:image','og:image:url'],true))$kind='IMAGE';
                elseif($tagName==='script')$kind='JS';
                elseif(in_array($tagName,['img','source'],true))$kind='IMAGE';
                elseif(in_array($tagName,['video','audio'],true)||$key==='poster')$kind='MEDIA';
                elseif($tagName==='iframe')$kind='HTML';
                $ref=$key==='href'&&$tagName==='meta'?($a['content']??''):$a[$key];$u=resolve_url($base,$ref);if($u)add_ref($queue,$seen,$u,$kind);
            }
            foreach(['srcset','data-srcset'] as $key)if(!empty($a[$key])){
                foreach(preg_split('/\s*,\s*/',$a[$key]) as $candidate){$u=resolve_url($base,preg_split('/\s+/',trim($candidate))[0]??'');if($u)add_ref($queue,$seen,$u,'IMAGE');}
            }
            if(!empty($a['style']))foreach(css_refs($a['style'],$base) as $u=>$k)add_ref($queue,$seen,$u,$k);
        }
    }
    if(preg_match_all('~<style\b[^>]*>(.*?)</style>~is',$html,$m))foreach($m[1] as $css)foreach(css_refs($css,$base) as $u=>$k)add_ref($queue,$seen,$u,$k);
    if(preg_match_all('~<script\b[^>]*>(.*?)</script>~is',$html,$m))foreach($m[1] as $js)foreach(js_refs($js,$base) as $u=>$k)add_ref($queue,$seen,$u,$k);
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')fail('POST required',405);
$input=json_decode(file_get_contents('php://input'),true);
if(!is_array($input))fail('Invalid request JSON.');
$url=trim((string)($input['url']??''));
if(!valid_url($url))fail('URL invalid hai, ya domain DNS/public internet se resolve nahi ho raha. Pura https:// URL paste karein.',422);
if(!function_exists('curl_init')&&!ini_get('allow_url_fopen'))fail('cURL ya allow_url_fopen enable karna zaroori hai.',503);
$page=fetch_url($url,4*1024*1024,25);
if(!$page||isset($page['error']))fail($page['error']??'Target page fetch failed. Check hosting outbound access.',(int)($page['status']??502));
if(!str_contains($page['mime'],'html')&&!str_contains($page['mime'],'xhtml'))fail('URL HTML page return nahi kar raha (Content-Type: '.($page['mime']??'unknown').').',415);
$finalUrl=$page['url'];$html=$page['data'];
// Honor <base href>, which is common in static-site builds and changes all relative asset paths.
if(preg_match('~<base\b[^>]*href\s*=\s*(["\'])(.*?)\1~is',$html,$bm)){
    $base=resolve_url($finalUrl,$bm[2])?:$finalUrl;
}else{$base=$finalUrl;}
$title='';if(preg_match('~<title[^>]*>(.*?)</title>~is',$html,$tm))$title=trim(html_entity_decode(strip_tags($tm[1]),ENT_QUOTES|ENT_HTML5,'UTF-8'));
$queue=[];$seen=[];add_tag_refs($html,$base,$queue,$seen);
$files=[['name'=>'index.html','url'=>$finalUrl,'kind'=>'HTML','mime'=>'text/html','encoding'=>'text','content'=>$html,'size_label'=>number_format(strlen($html)).' B']];
$cssText='';$jsText='';$warnings=[];$totalBytes=strlen($html);$maxBytes=18*1024*1024;$maxFiles=180;$deadline=microtime(true)+70;
$urls=array_keys($queue);$kinds=$queue;
for($i=0;$i<count($urls)&&count($files)<$maxFiles&&$totalBytes<$maxBytes;$i++){
    if(microtime(true)>$deadline){$warnings[]=['url'=>'','reason'=>'Fetch time budget reached; remaining assets skipped'];break;}
    $assetUrl=$urls[$i];$kind=$kinds[$assetUrl]??'ASSET';
    $res=fetch_url($assetUrl,2*1024*1024,8,$finalUrl);
    if(!$res||isset($res['error'])){$warnings[]=['url'=>$assetUrl,'reason'=>$res['error']??'fetch failed'];continue;}
    $mime=$res['mime']?:'application/octet-stream';$raw=$res['data'];$totalBytes+=strlen($raw);
    if($totalBytes>$maxBytes){$warnings[]=['url'=>$assetUrl,'reason'=>'Total collection size limit reached'];break;}
    $name=clean_path_name($assetUrl,count($files)+1);
    $isText=str_starts_with($mime,'text/')||str_contains($mime,'javascript')||str_contains($mime,'json')||str_contains($mime,'xml')||str_contains($mime,'svg')||in_array($kind,['CSS','JS','HTML'],true);
    $encoding=$isText?'text':'base64';$content=$isText?$raw:base64_encode($raw);
    $files[]=['name'=>$name,'url'=>$assetUrl,'kind'=>$kind,'mime'=>$mime,'encoding'=>$encoding,'content'=>$content,'size_label'=>number_format(strlen($raw)).' B'];
    if($kind==='CSS'&&$isText){$cssText.="\n/* SOURCE: ".$assetUrl." */\n".$raw."\n";foreach(css_refs($raw,$assetUrl) as $u=>$nested)add_ref($queue,$seen,$u,$nested);}
    if($kind==='JS'&&$isText){$jsText.="\n// SOURCE: ".$assetUrl."\n".$raw."\n";foreach(js_refs($raw,$assetUrl) as $u=>$nested)add_ref($queue,$seen,$u,$nested);}
    if(preg_match('~sourceMappingURL=([^\s*]+)~',$raw,$sm) && (str_contains($mime,'javascript')||str_contains($mime,'css'))){$map=resolve_url($assetUrl,trim($sm[1]));if($map)add_ref($queue,$seen,$map,'ASSET');}
    // Some HTML documents embed nested resources (iframe documents, manifests).
    if($kind==='HTML'&&$isText){add_tag_refs($raw,$assetUrl,$queue,$seen);}
}
$source=['html'=>$html,'css'=>$cssText,'js'=>$jsText,'full'=>"<!-- HTML -->\n".$html."\n\n/* CSS */\n".$cssText."\n\n// JS */\n".$jsText];
// Keep the ZIP payload on the server. The browser receives a short token instead of
// POSTing tens of megabytes of base64 image/font data back to PHP.
$exportToken=bin2hex(random_bytes(20));
$exportPath=sys_get_temp_dir().DIRECTORY_SEPARATOR.'asstudio_export_'.$exportToken.'.json';
$exportJson=json_encode(['files'=>$files,'source'=>$source],JSON_INVALID_UTF8_SUBSTITUTE|JSON_PARTIAL_OUTPUT_ON_ERROR);
if($exportJson===false||file_put_contents($exportPath,$exportJson,LOCK_EX)===false)$exportToken='';
else{
    // Opportunistic cleanup of old exports from this tool.
    foreach(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'asstudio_export_*.json')?:[] as $oldFile){
        if(@filemtime($oldFile)<time()-3600)@unlink($oldFile);
    }
}
$fileMeta=array_map(static function(array $f):array { unset($f['content']); return $f; },$files);
json_out(['success'=>true,'title'=>$title,'final_url'=>$finalUrl,'status'=>$page['status'],'bytes'=>$totalBytes,'source'=>['html_bytes'=>strlen($html),'css_bytes'=>strlen($cssText),'js_bytes'=>strlen($jsText)],'files'=>$fileMeta,'export_token'=>$exportToken,'warnings'=>$warnings,'collected'=>count($files),'warning_count'=>count($warnings)]);
