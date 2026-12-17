<?php
// Transbank, la CMF y el correo simulados. Solo para pruebas: no instalar en un sitio real.
define( 'BPW_TMP', getenv( 'BPW_TMP' ) );
add_filter('pre_wp_mail',function($n,$a){file_put_contents(BPW_TMP . '/mail.log',json_encode($a['to'].' | '.$a['subject'],JSON_UNESCAPED_UNICODE)."\n",FILE_APPEND|LOCK_EX);return true;},10,2);
add_filter('pre_http_request',function($pre,$a,$url){
 if(strpos($url,'api.cmfchile.cl')!==false){ file_put_contents(BPW_TMP . '/cmf.log',"x\n",FILE_APPEND); $c=trim(@file_get_contents(BPW_TMP . '/cmf'));
  if($c==='caida')return new WP_Error('http_request_failed','t'); $j=fn($b)=>['headers'=>[],'body'=>json_encode($b),'response'=>['code'=>isset($b['CodigoHTTP'])?$b['CodigoHTTP']:200,'message'=>''],'cookies'=>[],'filename'=>null];
  $hoy=strpos($url,wp_date('Y/m',null,new DateTimeZone('America/Santiago')).'/dias/'.wp_date('d',null,new DateTimeZone('America/Santiago')))!==false;
  if($c==='feriado'&&$hoy)return $j(['CodigoHTTP'=>404]); return $j(['Dolares'=>[['Valor'=>$c==='raro'?'9,50':'1.050,55']]]);}
 if(strpos($url,'transbank.cl')===false) return new WP_Error('net','bloqueado');
 $m=trim(@file_get_contents(BPW_TMP . '/modo')); $d=BPW_TMP . '/tx/'; @mkdir($d);
 $ok=fn($b,$c=200)=>['headers'=>[],'body'=>json_encode($b),'response'=>['code'=>$c,'message'=>''],'cookies'=>[],'filename'=>null];
 file_put_contents(BPW_TMP . '/calls.log',$a['method'].' '.$url.' '.$a['headers']['Tbk-Api-Key-Id']."\n",FILE_APPEND|LOCK_EX);
 if($a['method']==='POST'){ if($m==='caido')return new WP_Error('net','timeout'); $t=bin2hex(random_bytes(32)); file_put_contents($d.$t,json_encode(json_decode($a['body'],true)+['status'=>'INITIALIZED'])); return $ok(['token'=>$t,'url'=>'http://localhost:8080/fake-webpay']);}
 $t=basename($url); $x=json_decode(file_get_contents($d.$t),true);
 if($a['method']==='PUT'){ usleep(200000); if($m==='rechazo')$x=['status'=>'FAILED','response_code'=>-1]+$x; else $x=['status'=>'AUTHORIZED','response_code'=>0,'authorization_code'=>'1213']+$x; if($m==='monto')$x['amount']=1; file_put_contents($d.$t,json_encode($x)); if($m==='timeout')return new WP_Error('net','timeout');}
 return $ok($x);
},10,3);
