"""Producción, órdenes abandonadas y fallas de Transbank, la CMF, la base de datos y el correo."""
import requests

from comun import *

modo("ok"); cmf("ok"); falla(""); https(False)
wp("option", "update", "bpw_productos", "inscripcion | Inscripción general | 10000\ncongreso | Congreso | USD 100\nincompleta")

# Producción
wp("option", "update", "bpw_ambiente", "produccion")
ok("producción sin credenciales no cobra", nuevo().status_code == 503)
wp("option", "update", "bpw_comercio", "597000000001"); wp("option", "update", "bpw_llave", "llave-ficticia")
ok("producción sin HTTPS no cobra", nuevo().status_code == 503)
https(True)
t = tok()
ok("producción usa su servidor y credenciales", rd("calls.log")[-1].startswith("POST https://webpay3g.transbank.cl/") and rd("calls.log")[-1].endswith("597000000001 llave-ficticia"))
wp("option", "update", "bpw_ambiente", "integracion")
volver(token_ws=t)
ok("la orden se confirma en el ambiente en que nació", "https://webpay3g.transbank.cl/" in rd("calls.log")[-1] and estado() == "pagada")
ok("correo de producción sin marca de prueba", "PRUEBA" not in rd("mail.log")[-1])
https(False)
t = tok()
ok("integración usa su servidor y la llave pública", "https://webpay3gint.transbank.cl/" in rd("calls.log")[-1] and " 597055555532 " in rd("calls.log")[-1] and "llave-ficticia" not in rd("calls.log")[-1])

# Órdenes abandonadas
envejecer("5 minute"); wp("cron", "event", "run", "bpw_reconciliar")
ok("orden reciente sigue pendiente", estado() == "pendiente")
envejecer("1 hour"); modo("llave"); wp("cron", "event", "run", "bpw_reconciliar")
ok("sin respuesta de Transbank no cambia", estado() == "pendiente")
modo("ok"); wp("cron", "event", "run", "bpw_reconciliar")
ok("orden abandonada expira", estado() == "expirada")
n = len(rd("calls.log")); volver(token_ws=t)
ok("orden expirada no se cobra al volver", estado() == "expirada" and len(rd("calls.log")) == n)

# Respuestas de error
modo("llave")
ok("llave inválida al iniciar", nuevo().status_code == 502 and estado() == "error")
modo("ok"); t = tok(); modo("llave"); volver(token_ws=t)
ok("error al confirmar queda en revisión", estado() == "revision")
modo("ok")
wp("option", "delete", "bpw_dolar"); wp("option", "delete", "bpw_cmf_llave"); cmf("ok")
ok("sin clave de la CMF no cobra en USD", nuevo(bpw_producto="congreso").status_code == 503)
wp("option", "update", "bpw_cmf_llave", "clave-ficticia"); cmf("llave")
ok("clave de la CMF inválida no cobra en USD", nuevo(bpw_producto="congreso").status_code == 503)
cmf("xml")
ok("feriado informado en XML usa el día previo", "Confirma el monto" in nuevo(bpw_producto="congreso").text)
ok("línea de producto incompleta se ignora", nuevo(bpw_producto="incompleta").status_code == 400)

# Base de datos, correo y código de terceros
n = len(rd("calls.log")); falla("bd_orden")
ok("sin guardar la orden no llama a Transbank", nuevo().status_code == 500 and len(rd("calls.log")) == n)
falla("bd_token")
ok("sin guardar el token no envía a pagar", nuevo().status_code == 500)
for f, nombre in (("correo", "correo caído no deshace el pago"), ("gancho", "error en código propio no deshace el pago")):
    falla(""); t = tok(); falla(f)
    r = requests.get(R, params={"token_ws": t})
    ok(nombre, has(r, "Pago aprobado") and estado() == "pagada")
falla("")

# Instalación
wp("option", "update", "permalink_structure", "")
ok("enlaces simples no cobra", nuevo().status_code == 503)
wp("rewrite", "structure", "/%postname%/")
sql("alter table wp_bpw_ordenes drop column usd_centavos, drop column dolar"); wp("option", "update", "bpw_tabla_version", "1")
n = sql("select count(*) from wp_bpw_ordenes"); requests.get(B)
ok("actualiza la tabla de 1.0.0 sin perder pagos", "usd_centavos" in sql("show columns from wp_bpw_ordenes") and n == sql("select count(*) from wp_bpw_ordenes"))
wp("cron", "event", "delete", "bpw_reconciliar"); requests.get(B)
ok("repone la tarea si se pierde", "bpw_reconciliar" in wp("cron", "event", "list"))
wp("plugin", "deactivate", "boton-pago-webpay")
ok("desactivar quita la tarea y conserva los pagos", "bpw_reconciliar" not in wp("cron", "event", "list") and n == sql("select count(*) from wp_bpw_ordenes"))
paginas = sql("select count(*) from wp_posts where post_title='Resultado del pago' and post_status='publish'")
wp("plugin", "activate", "boton-pago-webpay")
ok("reactivar no duplica la página de resultado", paginas == sql("select count(*) from wp_posts where post_title='Resultado del pago' and post_status='publish'") == "1")
terminar()
