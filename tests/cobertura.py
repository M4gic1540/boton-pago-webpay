"""Resume la cobertura de líneas por función. Uso: cobertura.py carpeta archivo.php minimo"""
import json
import pathlib
import re
import sys

carpeta, archivo, minimo = sys.argv[1], sys.argv[2], float(sys.argv[3])
lineas = {}
for f in pathlib.Path(carpeta).iterdir():
    for n, veces in json.loads(f.read_text()).items():
        lineas[int(n)] = max(lineas.get(int(n), -1), veces)
if not lineas:
    sys.exit("No se registró cobertura.")

funcion, resumen = "(archivo)", {}
for n, texto in enumerate(pathlib.Path(archivo).read_text().splitlines(), 1):
    m = re.match(r"\t(?:public|private) static function (\w+)", texto)
    funcion = m[1] if m else funcion
    if n in lineas:
        resumen.setdefault(funcion, []).append((n, lineas[n] > 0))

print("== cobertura")
for nombre, datos in resumen.items():
    faltan = [str(n) for n, cubierta in datos if not cubierta]
    if faltan:
        print(f"  {nombre}: {len(datos) - len(faltan)}/{len(datos)}, faltan líneas {', '.join(faltan)}")
total = sum(v > 0 for v in lineas.values())
porcentaje = 100 * total / len(lineas)
print(f"Total: {porcentaje:.1f} % ({total} de {len(lineas)} líneas). Mínimo: {minimo:g} %")
sys.exit(porcentaje < minimo)
