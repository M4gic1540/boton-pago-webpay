"""Ayudas compartidas por las pruebas. Se ejecutan con tests/correr.sh"""
import os
import re
import shlex
import subprocess
import sys

import requests

B = "http://localhost:8080"
R = B + "/pago-webpay/retorno/"
D = os.environ["BPW_TMP"] + "/"
MYSQL = ["mysql", "-h", os.environ["DB_HOST"], "-u", os.environ["DB_USER"], "-p" + os.environ["DB_PASS"], os.environ["DB_NAME"]]
PHP = ["php", *shlex.split(os.environ.get("BPW_PHP", ""))]
fallas = []


def ok(nombre, condicion):
    print("OK   " if condicion else "FALLA", nombre)
    if not condicion:
        fallas.append(nombre)


def terminar():
    sys.exit("%d pruebas fallaron" % len(fallas) if fallas else 0)


def escribir(archivo, texto):
    with open(D + archivo, "w") as f:
        f.write(texto)


def rd(archivo):
    if not os.path.exists(D + archivo):
        return []
    with open(D + archivo) as f:
        return f.read().splitlines()


def modo(m):
    """Cómo responde Transbank: ok, rechazo, monto, timeout, caido, llave."""
    escribir("modo", m)


def cmf(m):
    """Cómo responde la CMF: ok, feriado, xml, caida, raro, llave."""
    escribir("cmf", m)
    wp("transient", "delete", "bpw_dolar_espera")


def falla(m):
    """Falla local: bd_orden, bd_token, correo, gancho, o vacío para ninguna."""
    escribir("falla", m)


def https(activo):
    """Hace que WordPress crea que el sitio usa HTTPS."""
    escribir("https", "1" if activo else "")


def wp(*a):
    return subprocess.run([*PHP, D + "wp.phar", "--allow-root", "--path=" + D + "site", *a], capture_output=True, text=True).stdout


def sql(q):
    return subprocess.run([*MYSQL, "-Ne", q], capture_output=True, text=True).stdout.strip()


def estado():
    return sql("select estado from wp_bpw_ordenes order by id desc limit 1")


def envejecer(tiempo):
    sql("update wp_bpw_ordenes set creada=utc_timestamp()-interval %s order by id desc limit 1" % tiempo)


def nuevo(**k):
    datos = {"bpw_producto": "inscripcion", "bpw_nombre": "Ana <b>O'Higgins</b>", "bpw_email": "ana@example.com", **k}
    return requests.post(B + "/pago-webpay/iniciar/", data=datos)


def tok(**k):
    return re.search(r'token_ws" value="(\w+)', nuevo(**k).text)[1]


def volver(**k):
    """Vuelve desde Webpay sin seguir la redirección."""
    return requests.get(R, params=k, allow_redirects=False)


def has(r, texto):
    return r.status_code == 200 and texto in r.text
