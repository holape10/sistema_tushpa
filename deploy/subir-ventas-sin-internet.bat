@echo off
chcp 65001 >nul
title Subir ventas de la caja sin internet
:: Pide permiso de administrador (hace falta para el archivo hosts)
net session >nul 2>&1
if errorlevel 1 (
    powershell -NoProfile -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)
set "HOSTS=%SystemRoot%\System32\drivers\etc\hosts"
echo.
echo  Subir las ventas que quedaron en la caja sin internet
echo  ----------------------------------------------------
echo  Escribe el nombre de tu sistema, lo que iba antes de .wilcatsystems.pe
echo  Ejemplo: si entrabas a charapa.wilcatsystems.pe, escribe: charapa
echo.
set /p "SUB=  Nombre: "
if "%SUB%"=="" goto :eof
echo.>>"%HOSTS%"
echo 169.58.14.211 %SUB%.wilcatsystems.pe>>"%HOSTS%"
ipconfig /flushdns >nul
set "URL=https://%SUB%.wilcatsystems.pe/caja-sin-internet"
set "CHROME="
if exist "%ProgramFiles%\Google\Chrome\Application\chrome.exe" set "CHROME=%ProgramFiles%\Google\Chrome\Application\chrome.exe"
if exist "%ProgramFiles(x86)%\Google\Chrome\Application\chrome.exe" set "CHROME=%ProgramFiles(x86)%\Google\Chrome\Application\chrome.exe"
if exist "%LocalAppData%\Google\Chrome\Application\chrome.exe" set "CHROME=%LocalAppData%\Google\Chrome\Application\chrome.exe"
if defined CHROME start "" "%CHROME%" "%URL%"
if not defined CHROME start "" "%URL%"
echo.
echo  Se abrio Chrome. Si pide, entra con el MISMO usuario que vendio.
echo  Espera a que las ventas pendientes suban (salen en verde).
echo.
echo  NO CIERRES ESTA VENTANA. Cuando ya subieron, presiona una tecla aqui.
pause >nul
powershell -NoProfile -Command "$h = Join-Path $env:SystemRoot 'System32\drivers\etc\hosts'; (Get-Content $h) | Where-Object { $_ -notmatch 'wilcatsystems\.pe' } | Set-Content $h -Encoding ASCII"
ipconfig /flushdns >nul
echo.
echo  Listo. Desde ahora entra a %SUB%.wilcat.pe
pause
