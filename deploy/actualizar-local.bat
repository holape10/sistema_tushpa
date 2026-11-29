@echo off
rem Actualiza el sistema en una PC con Laragon (Windows), sin tocar lo que no se ha subido:
rem   deploy\actualizar-local.bat
cd /d "%~dp0.."

echo ==^> Bajando los cambios
git pull || goto error

echo ==^> Paquetes
call composer install --no-interaction || goto error
call npm install --no-audit --no-fund || goto error

echo ==^> Estilos
call npm run build || goto error

echo ==^> Base de datos
php artisan migrate --force || goto error
php artisan migrate --database=central --path=database/migrations/central --force
php artisan clientes:migrar

echo ==^> Limpiando lo guardado
php artisan optimize:clear

echo.
echo Listo. Si usas "php artisan serve", cierralo y vuelve a abrirlo.
exit /b 0

:error
echo.
echo Algo fallo: revisa el mensaje de arriba.
exit /b 1
