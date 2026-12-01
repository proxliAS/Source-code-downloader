<?php
declare(strict_types=1);
ob_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors','0');
error_reporting(0);
$php=PHP_VERSION;
$curl=function_exists('curl_init');
$allow=filter_var(ini_get('allow_url_fopen'),FILTER_VALIDATE_BOOLEAN);
$zlib=function_exists('gzdeflate');
$dns=function_exists('gethostbyname')?gethostbyname('invitations-agency.netlify.app'):'';
$dnsOk=$dns!==''&&$dns!=='invitations-agency.netlify.app';
$tmp=sys_get_temp_dir();
echo json_encode([
 'success'=>true,
 'version'=>'3.0-solid-collector',
 'php_version'=>$php,
 'php_supported'=>version_compare($php,'7.4.0','>='),
 'curl_enabled'=>$curl,
 'allow_url_fopen'=>$allow,
 'zlib_enabled'=>$zlib,
 'target_domain_dns'=>$dnsOk?'ok':'failed',
 'target_domain_ip'=>$dnsOk?$dns:null,
 'temp_dir_writable'=>is_writable($tmp),
 'temp_dir'=>$tmp,
 'post_max_size'=>ini_get('post_max_size'),
 'upload_max_filesize'=>ini_get('upload_max_filesize'),
 'memory_limit'=>ini_get('memory_limit'),
 'max_execution_time'=>ini_get('max_execution_time'),
 'api'=>'AS Studio Source Viewer diagnostics'
],JSON_INVALID_UTF8_SUBSTITUTE|JSON_PARTIAL_OUTPUT_ON_ERROR);
