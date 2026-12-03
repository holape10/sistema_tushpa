#!/usr/bin/env bash
# Corre un comando (el lector del Buzón SOL) con una pantalla virtual, para que Chrome sea "visible" dentro del servidor:
# Xvfb (xvfb-run) si está; en AlmaLinux 10, xwfb-run (Xwayland); si no, Xvnc solo para esta máquina. Al terminar la cierra.
set -u
if command -v xvfb-run >/dev/null 2>&1; then
    exec xvfb-run -a -s "-screen 0 1400x900x24" "$@"
fi
# AlmaLinux 10 (sin Xvfb): Xwayland con un compositor sin pantalla
if command -v xwfb-run >/dev/null 2>&1; then
    exec xwfb-run -- "$@"
fi
if command -v Xvnc >/dev/null 2>&1; then
    D=""
    for n in $(seq 90 140); do
        if [ ! -e "/tmp/.X11-unix/X${n}" ] && [ ! -e "/tmp/.X${n}-lock" ]; then D="${n}"; break; fi
    done
    [ -n "${D}" ] || { echo '{"estado":"ERROR","mensaje":"No hay pantalla virtual libre.","mensajes":[]}'; exit 1; }
    Xvnc ":${D}" -localhost -SecurityTypes None -geometry 1400x900 -depth 24 >/dev/null 2>&1 &
    PID=$!
    for _ in $(seq 1 50); do [ -e "/tmp/.X11-unix/X${D}" ] && break; sleep 0.1; done
    DISPLAY=":${D}" "$@"
    R=$?
    kill "${PID}" 2>/dev/null
    wait "${PID}" 2>/dev/null
    exit "${R}"
fi
echo '{"estado":"ERROR","mensaje":"El servidor no tiene pantalla virtual: corre deploy/buzon-sol-instalar.sh","mensajes":[]}'
exit 1
