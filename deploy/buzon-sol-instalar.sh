#!/usr/bin/env bash
# =====================================================================================
#  Buzón SOL de SUNAT: lo que necesita el servidor para leer el buzón (correr UNA vez como root):
#     bash /var/www/html/sistema_tushpa/deploy/buzon-sol-instalar.sh
#  - Google Chrome (SUNAT corta los navegadores "ocultos": se usa un Chrome real)
#  - Una pantalla virtual (Xvfb; en AlmaLinux 10, xwfb-run; o Xvnc) para que ese Chrome sea visible dentro del servidor
#  - Playwright (solo en deploy/buzon-sol, aparte de lo del sistema)
#  Al final hace una prueba de que Chrome abre. No toca el sistema ni reinicia nada.
# =====================================================================================
set -euo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Corre este script como root."; exit 1; }
DIR="$(cd "$(dirname "$0")/.." && pwd)"

echo "==> Pantalla virtual (Xvfb; en AlmaLinux 10, xwfb-run de Xwayland; si no, Xvnc)"
hay_pantalla() { command -v xvfb-run >/dev/null || command -v xwfb-run >/dev/null || command -v Xvnc >/dev/null; }
probar_dnf() { dnf install -y "$@" >>/tmp/buzon-sol-dnf.log 2>&1; }
: > /tmp/buzon-sol-dnf.log
if ! hay_pantalla; then
    # AlmaLinux 9: Xvfb. AlmaLinux 10 ya no lo trae: xwayland-run (xwfb-run) con su compositor
    probar_dnf xorg-x11-server-Xvfb xorg-x11-xauth || probar_dnf xwayland-run || true
fi
if ! hay_pantalla; then
    probar_dnf epel-release || true
    dnf config-manager --set-enabled crb >>/tmp/buzon-sol-dnf.log 2>&1 || true
    probar_dnf xwayland-run || probar_dnf xorg-x11-server-Xvfb xorg-x11-xauth || probar_dnf tigervnc-server-minimal || true
fi
if command -v xwfb-run >/dev/null && ! command -v xvfb-run >/dev/null; then
    # xwfb-run necesita un compositor sin pantalla (weston o mutter): si no vino con el paquete, se pone uno
    rpm -q weston >/dev/null 2>&1 || rpm -q mutter >/dev/null 2>&1 || probar_dnf weston || probar_dnf mutter || true
fi
if command -v xvfb-run >/dev/null; then echo "    Xvfb listo"
elif command -v xwfb-run >/dev/null; then echo "    xwfb-run (Xwayland) listo"
elif command -v Xvnc >/dev/null; then echo "    Xvnc listo"
else
    echo "No se pudo instalar una pantalla virtual. Mándale esto a soporte:"
    head -3 /etc/os-release
    tail -15 /tmp/buzon-sol-dnf.log
    exit 1
fi

echo "==> Google Chrome"
if ! command -v google-chrome >/dev/null; then
    dnf install -y https://dl.google.com/linux/direct/google-chrome-stable_current_x86_64.rpm >/dev/null
fi
google-chrome --version

echo "==> Playwright (usa el Chrome instalado: no descarga otro navegador)"
cd "${DIR}/deploy/buzon-sol"
# Si la conexión con npm se corta (ECONNRESET), se reintenta solo
for intento in 1 2 3; do
    PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm install --no-audit --no-fund --omit=dev --fetch-retries=5 --fetch-retry-mintimeout=20000 >/dev/null && break
    [ "${intento}" = 3 ] && { echo "npm no pudo descargar Playwright (problema de red). Vuelve a correr este instalador en unos minutos."; exit 1; }
    echo "    se cortó la descarga, reintentando (${intento}/3)…"; sleep 15
done
chown -R apache:apache "${DIR}/deploy/buzon-sol"
command -v restorecon >/dev/null && restorecon -R "${DIR}/deploy/buzon-sol" || true

echo "==> Prueba: abrir Chrome en la pantalla virtual"
sudo -u apache HOME=/tmp bash "${DIR}/deploy/buzon-sol/pantalla.sh" node -e "
import('playwright').then(async ({ chromium }) => {
  const b = await chromium.launch({ channel: 'chrome', headless: false });
  const p = await b.newPage(); await p.goto('about:blank'); console.log('Chrome OK:', b.version()); await b.close();
}).catch(e => { console.error('Chrome NO abre:', e.message); process.exit(1); });
"
echo "==> Prueba: SUNAT deja entrar desde este servidor (sin clave: solo abre su página de ingreso)"
echo '{"probar": true, "timeout_ms": 60000}' | sudo -u apache HOME=/tmp bash "${DIR}/deploy/buzon-sol/pantalla.sh" node "${DIR}/deploy/buzon-sol/revisar.mjs"
echo
echo "Si arriba dice FORMULARIO_OK, ya está. Prueba una empresa con:  php artisan sunat:buzon --ruc=RUC_CLIENTE --empresa=RUC_EMPRESA"
