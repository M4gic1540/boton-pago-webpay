<?php
// El servidor de PHP no aplica auto_prepend_file cuando usa un router.
if ( getenv( 'BPW_COBERTURA' ) ) { require_once __DIR__ . '/cobertura.php'; }
$p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH); $r=getenv('BPW_TMP').'/site';
if(is_file($r.$p)) return false; if(is_dir($r.$p)&&is_file($r.rtrim($p,'/').'/index.php')&&$p!=='/'){ $_SERVER['SCRIPT_NAME']=$_SERVER['PHP_SELF']=rtrim($p,'/').'/index.php'; chdir($r.$p); require $r.rtrim($p,'/').'/index.php'; return;}
$_SERVER['SCRIPT_NAME']=$_SERVER['PHP_SELF']='/index.php'; chdir($r); require $r.'/index.php';
