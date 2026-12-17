<?php
require dirname(__DIR__).'/src/bootstrap.php';
require_roles(['owner','administrator']);
$row=db()->query('SELECT signature_filename FROM platform_company_settings WHERE id=1 LIMIT 1')->fetch_assoc();
$filename=(string)($row['signature_filename']??'');
if($filename===''||!preg_match('/^[a-f0-9]{40}\.png$/',$filename)){http_response_code(404);exit;}
$base=realpath(dirname(__DIR__).'/storage/company-signature');
$file=$base?realpath($base.'/'.$filename):false;
if(!$base||!$file||strpos($file,$base.DIRECTORY_SEPARATOR)!==0||!is_file($file)){http_response_code(404);exit;}
header('Content-Type: image/png');
header('Content-Length: '.filesize($file));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($file);
