#!/usr/bin/env bash
# =====================================================================================
#  Buzón SOL de SUNAT: lo que necesita el servidor para leer el buzón (correr UNA vez como root):
#     bash /var/www/html/sistema_tushpa/deploy/buzon-sol-instalar.sh
#  - Google Chrome (SUNAT corta los navegadores "ocultos": se usa un Chrome real)
#  - Una pantalla virtual (Xvfb o Xvnc) para que ese Chrome sea visible dentro del servidor
#  - Playwright (solo en deploy/buzon-sol, aparte de lo del sistema)
#  Al final hace una prueba de que Chrome abre. No toca el sistema ni reinicia nada.
# =====================================================================================
set -euo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Corre este script como root."; exit 1; }
DIR="$(cd "$(dirname "$0")/.." && pwd)"

echo "==> Pantalla virtual (Xvfb o, si no existe en esta versión de AlmaLinux, Xvnc)"
dnf install -y which >/dev/null 2>&1 || true
if ! command -v xvfb-run >/dev/null && ! command -v Xvnc >/dev/null; then
    dnf install -y xorg-x11-server-Xvfb xorg-x11-xauth >/dev/null 2>&1         || { dnf install -y epel-release >/dev/null 2>&1; dnf config-manager --set-enabled crb >/dev/null 2>&1 || true;
             dnf install -y xorg-x11-server-Xvfb xorg-x11-xauth >/dev/null 2>&1; }         || dnf install -y tigervnc-server-minimal >/dev/null 2>&1         || dnf install -y tigervnc-server >/dev/null 2>&1 || true
fi
if command -v xvfb-run >/dev/null; then echo "    Xvfb listo"
elif command -v Xvnc >/dev/null; then echo "    Xvnc listo"
else echo "No se pudo instalar una pantalla virtual (ni Xvfb ni Xvnc). Mándale esto a soporte:"; cat /etc/os-release | head -3; exit 1; fi

echo "==> Google Chrome"
if ! command -v google-chrome >/dev/null; then
    dnf install -y https://dl.google.com/linux/direct/google-chrome-stable_current_x86_64.rpm >/dev/null
fi
google-chrome --version

echo "==> Playwright (usa el Chrome instalado: no descarga otro navegador)"
cd "${DIR}/deploy/buzon-sol"
PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm install --no-audit --no-fund --omit=dev >/dev/null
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
