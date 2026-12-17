"""Pantallas de administración: ajustes, permisos, avisos y listado de pagos."""
import html
import os

import requests

from comun import *

AJUSTES = B + "/wp-admin/admin.php?page=bpw-ajustes"
PAGOS = B + "/wp-admin/admin.php?page=bpw"


def entrar(usuario, clave):
    s = requests.Session()
    s.get(B + "/wp-login.php")
    s.post(B + "/wp-login.php", data={"log": usuario, "pwd": clave, "testcookie": "1"})
    return s


def guardar(s, **campos):
    """Envía el formulario completo, como el navegador."""
    nonce = re.search(r'name="_wpnonce" value="(\w+)"', s.get(AJUSTES).text)[1]
    datos = {"option_page": "bpw", "action": "update", "_wpnonce": nonce, "_wp_http_referer": "/wp-admin/admin.php?page=bpw-ajustes",
             "bpw_ambiente": "integracion", "bpw_productos": "inscripcion | Inscripción general | 10000", "bpw_cmf_llave": "",
             "bpw_dolar_fijo": "", "bpw_comercio": "", "bpw_llave": "", "bpw_aviso": "admin@example.com", **campos}
    return s.post(B + "/wp-admin/options.php", data=datos)


def opcion(nombre):
    return wp("option", "get", nombre).strip()


modo("ok"); cmf("ok"); falla(""); https(False)
admin = entrar("admin", os.environ["BPW_ADMIN"])

r = guardar(admin, bpw_llave="llave-ficticia", bpw_cmf_llave="cmf-ficticia", bpw_comercio="597 000-000001")
ok("guarda las llaves", opcion("bpw_llave") == "llave-ficticia" and opcion("bpw_cmf_llave") == "cmf-ficticia")
ok("limpia el código de comercio", opcion("bpw_comercio") == "597000000001")
ok("las llaves no aparecen en la página", "llave-ficticia" not in r.text and "cmf-ficticia" not in r.text and "Guardada. D" in r.text)
guardar(admin)
ok("en blanco conserva las llaves", opcion("bpw_llave") == "llave-ficticia" and opcion("bpw_cmf_llave") == "cmf-ficticia")
guardar(admin, bpw_dolar_fijo="950,5")
ok("dólar fijo acepta coma", opcion("bpw_dolar_fijo") == "950.5")
r = guardar(admin, bpw_dolar_fijo="95")
ok("dólar fijo fuera de rango se rechaza", opcion("bpw_dolar_fijo") == "950.5" and "entre 300 y 3000" in r.text)
guardar(admin)
ok("dólar fijo se puede borrar", opcion("bpw_dolar_fijo") == "")
guardar(admin, bpw_ambiente="cualquiera")
ok("ambiente desconocido queda en integración", opcion("bpw_ambiente") == "integracion")
r = guardar(admin, bpw_ambiente="produccion", bpw_comercio="597000000001")
ok("avisa si producción no tiene HTTPS", "debe usar HTTPS" in r.text)
guardar(admin)
r = guardar(admin, bpw_productos='x | "><script>alert(1)</script> | 10')
ok("ajustes escapa los productos", "<script>alert(1)" not in r.text)
guardar(admin)

wp("post", "create", "--post_type=page", "--post_status=publish", "--post_name=roto", "--post_title=Roto", '--post_content=[boton_pago producto="nada"]')
ok("el administrador ve por qué falta el botón", "no existe en Pagos Webpay" in html.unescape(admin.get(B + "/roto/").text))
ok("el visitante no ve el motivo", "no existe en Pagos Webpay" not in html.unescape(requests.get(B + "/roto/").text))
wp("option", "delete", "bpw_dolar"); cmf("caida")
wp("option", "update", "bpw_productos", "congreso | Congreso | USD 100")
wp("post", "create", "--post_type=page", "--post_status=publish", "--post_name=usd", "--post_title=USD", '--post_content=[boton_pago producto="congreso"]')
ok("el administrador ve si falta el dólar", "No hay un valor del dólar vigente" in html.unescape(admin.get(B + "/usd/").text))
cmf("ok"); guardar(admin)

sql("delete from wp_bpw_ordenes")
ok("listado vacío", has(admin.get(PAGOS), "Todavía no hay pagos"))
requests.get(R, params={"token_ws": tok(bpw_nombre="Eva Rojas")})
sql("update wp_bpw_ordenes set nombre='<script>alert(2)</script>'")
r = admin.get(PAGOS)
ok("listado muestra el pago", has(r, "pagada (prueba)") and "$10.000" in r.text and "1213" in r.text)
ok("listado escapa los datos", "<script>alert(2)" not in r.text and "&lt;script&gt;alert(2)" in r.text)
for _ in range(50):
    sql("insert into wp_bpw_ordenes (clave,orden,estado,ambiente,producto,descripcion,monto,nombre,email,creada) values (uuid(),left(replace(uuid(),'-',''),26),'anulada','integracion','p','p',1,'n','e',utc_timestamp())")
ok("listado pagina de a 50", "pagada (prueba)" not in admin.get(PAGOS).text and "pagada (prueba)" in admin.get(PAGOS + "&paged=2").text)

wp("user", "create", "lector", "lector@example.com", "--role=editor", "--user_pass=" + os.environ["BPW_ADMIN"])
lector = entrar("lector", os.environ["BPW_ADMIN"])
ok("un editor no ve pagos ni ajustes", lector.get(PAGOS).status_code == 403 and lector.get(AJUSTES).status_code == 403)
terminar()
