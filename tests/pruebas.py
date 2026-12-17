"""Pruebas contra un WordPress real con Transbank y la CMF simulados. Se ejecuta con tests/correr.sh"""
import datetime
import json
import os
import re
import subprocess
import sys

import requests
from concurrent.futures import ThreadPoolExecutor
B="http://localhost:8080"; D=os.environ["BPW_TMP"]+"/"
MYSQL=["mysql","-h",os.environ["DB_HOST"],"-u",os.environ["DB_USER"],"-p"+os.environ["DB_PASS"],os.environ["DB_NAME"]]
fallas=[]
def modo(m): open(D+"modo","w").write(m)
def rd(f): return open(D+f).read().splitlines() if os.path.exists(D+f) else []
def nuevo(**k):
    r=requests.post(B+"/pago-webpay/iniciar/",data={"bpw_producto":"inscripcion","bpw_nombre":"Ana <b>O'Higgins</b>","bpw_email":"ana@example.com",**k}); return r
def tok(**k): return re.search(r'token_ws" value="(\w+)',nuevo(**k).text)[1]
R=B+"/pago-webpay/retorno/"
def ok(n,c):
    print("OK   " if c else "FALLA",n)
    if not c: fallas.append(n)
def has(r,t): return r.status_code==200 and t in r.text
modo("ok"); m0=len(rd("mail.log")); t=tok(monto=1,precio=1)
r=requests.get(R,params={"token_ws":t}); ok("aprobado",has(r,"Pago aprobado") and "1213" in r.text); ok("precio servidor","$10.000" in r.text)
ok("resultado sin cache","no-cache" in r.headers.get("cache-control",""))
ok("recarga",has(requests.get(R,params={"token_ws":t}),"Pago aprobado")); ok("2 correos",len(rd("mail.log"))-m0==2)
t=tok(); m0=len(rd("mail.log")); p0=sum(l.startswith("PUT") for l in rd("calls.log"))
with ThreadPoolExecutor(6) as e: list(e.map(lambda _:requests.get(R,params={"token_ws":t}),range(6)))
ok("simultaneos: 1 commit",sum(l.startswith("PUT") for l in rd("calls.log"))-p0==1 and len(rd("mail.log"))-m0==2)
ok("anulado POST",has(requests.post(R,data={"TBK_TOKEN":tok()}),"Anulaste"))
t=tok(); ok("ambos tokens",has(requests.get(R,params={"TBK_TOKEN":t,"token_ws":t}),"Anulaste"))
t=tok(); o=json.load(open(D+"tx/"+t))["buy_order"]; ok("expirado",has(requests.get(R,params={"TBK_ORDEN_COMPRA":o,"TBK_ID_SESION":"x"}),"tiempo para pagar"))
modo("rechazo"); ok("rechazado",has(requests.get(R,params={"token_ws":tok()}),"rechazado"))
modo("monto"); ok("monto distinto",has(requests.get(R,params={"token_ws":tok()}),"verificando"))
modo("timeout"); m0=len(rd("mail.log")); r=requests.get(R,params={"token_ws":tok()}); ok("timeout->verificando",has(r,"verificando"))
def wp(*a): return subprocess.run(["php",D+"wp.phar","--allow-root","--path="+D+"site",*a],capture_output=True,text=True).stdout
modo("ok"); subprocess.run([*MYSQL,"-e","update wp_bpw_ordenes set creada=utc_timestamp()-interval 1 hour where estado='revision'"])
wp("cron","event","run","bpw_reconciliar"); ok("reconciliado",has(requests.get(r.url),"Pago aprobado") and len(rd("mail.log"))-m0==2)
modo("caido"); ok("transbank caido",nuevo().status_code==502); modo("ok")
ok("producto malo",nuevo(bpw_producto="x").status_code==400); ok("correo malo",nuevo(bpw_email="x").status_code==400); ok("array",nuevo(**{"bpw_nombre":""}).status_code==400)
ok("token falso",has(requests.get(R,params={"token_ws":"x' or 1=1"}),"No encontramos")); ok("GET iniciar",requests.get(B+"/pago-webpay/iniciar/").url==B+"/")
ok("pagina normal",requests.get(B+"/").status_code==200)

def cmf(m): open(D+"cmf","w").write(m); wp("transient","delete","bpw_dolar_espera")
def sql(q): return subprocess.run([*MYSQL,"-Ne",q],capture_output=True,text=True).stdout.strip()
ok("migracion", "usd_centavos" in sql("show columns from wp_bpw_ordenes"))
wp("option","update","bpw_productos","inscripcion | Inscripción general | 10000\ncongreso | Congreso | USD 99.50\nmalo | Malo | USD 1.2.3")
wp("option","update","bpw_cmf_llave","k"); cmf("ok"); wp("option","delete","bpw_dolar")
clp=round(99.5*1050.55)
pg=wp("eval",'echo do_shortcode("[boton_pago producto=congreso]");'); ok("muestra USD y CLP", "USD 99,50 ($%s CLP)"%f"{clp:,}".replace(",",".") in pg and "1.050,55" in pg)
n=len(rd("cmf.log")); wp("eval",'echo do_shortcode("[boton_pago producto=congreso]");'); ok("usa cache",len(rd("cmf.log"))==n)
r=nuevo(bpw_producto="congreso",bpw_visto=str(clp)); t=re.search(r'token_ws" value="(\w+)',r.text)[1]
ok("cobra CLP",json.load(open(D+"tx/"+t))["amount"]==clp); r=requests.get(R,params={"token_ws":t}); ok("resultado USD",has(r,"aprobado") and "USD 99,50" in r.text)
ok("guarda dolar",sql("select usd_centavos,dolar from wp_bpw_ordenes order by id desc limit 1")=="9950\t1050.55")
c=sql("select count(*) from wp_bpw_ordenes"); r=nuevo(bpw_producto="congreso",bpw_visto="1"); ok("monto visto distinto pide confirmar","Confirma el monto" in r.text and c==sql("select count(*) from wp_bpw_ordenes"))
wp("option","delete","bpw_dolar"); cmf("feriado"); ok("feriado usa dia previo",has(nuevo(bpw_producto="congreso",bpw_visto=str(clp)),"token_ws"))
cmf("caida"); ok("CMF caida usa ultimo",has(nuevo(bpw_producto="congreso",bpw_visto=str(clp)),"token_ws"))
wp("option","update","bpw_dolar",'{"valor":900,"fecha":"'+(datetime.date.today()-datetime.timedelta(days=30)).isoformat()+'"}',"--format=json"); cmf("caida"); ok("valor viejo no cobra",nuevo(bpw_producto="congreso",bpw_visto="1").status_code==503)
cmf("raro"); ok("fuera de rango no cobra",nuevo(bpw_producto="congreso",bpw_visto="1").status_code==503)
wp("option","update","bpw_dolar_fijo","1000"); r=nuevo(bpw_producto="congreso",bpw_visto="99500"); ok("dolar fijo",json.load(open(D+"tx/"+re.search(r'token_ws" value="(\w+)',r.text)[1]))["amount"]==99500); wp("option","delete","bpw_dolar_fijo")
ok("producto mal escrito",nuevo(bpw_producto="malo").status_code==400)
sql("update wp_bpw_ordenes set creada='2020-01-01',estado='pendiente' order by id desc limit 1"); g=sum(l.startswith("GET") for l in rd("calls.log")); wp("cron","event","run","bpw_reconciliar"); wp("cron","event","run","bpw_reconciliar")
ok("vieja a revision sin consultar",sql("select estado from wp_bpw_ordenes order by id desc limit 1")=="revision")
sys.exit("%d pruebas fallaron"%len(fallas) if fallas else 0)
