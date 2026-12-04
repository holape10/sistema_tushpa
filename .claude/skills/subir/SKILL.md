---
name: subir
description: "Revisa lo que cambió, corre las pruebas, avisa si la actualización pondrá el sistema en mantenimiento, hace el commit, lo sube a GitHub y da los pasos para actualizar el servidor por PuTTY. Solo cuando el usuario escribe /subir."
disable-model-invocation: true
---

# /subir: subir los cambios a producción

El usuario escribió `/subir`: quiere que lo que está en su PC llegue a los clientes. Eso autoriza el commit y el push a
`main` de este repositorio (es la rama que despliega `deploy/actualizar.sh`). Si algo de las revisiones falla, se para
**antes** del commit y se le explica qué falló, en corto.

Al usuario se le habla en español, informal ("hermano"), sin palabras técnicas de más.

## 1. Qué cambió

- `git status --short` y `git diff --stat`. Si no hay nada que subir, decirlo y terminar.
- `git fetch origin main` y revisar si GitHub tiene commits que la PC no tiene (`git log HEAD..origin/main --oneline`).
  Si los tiene, parar y preguntar: alguien subió algo desde otro lado.
- Resumir los cambios por tema, en pocas líneas (lo que verá el cliente, no la lista de archivos).

## 2. Que no se suba lo que no debe

En los archivos nuevos o cambiados (`git diff` más los archivos nuevos sin seguimiento):
- Nada de `.env`, claves, contraseñas, tokens ni bases de datos de clientes (`.sql`, `.dbf`, `.zip` con datos).
- Nada de depuración olvidada en lo agregado: `dd(`, `dump(`, `ray(`, `var_dump(`, `console.log(` nuevos.
- Nada de archivos de prueba sueltos en `storage/`, `public/` o la raíz.
Si aparece algo, parar y preguntar.

## 3. Revisiones

Con el PHP de Laragon: `/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php`.

1. `vendor/bin/pint --dirty --format agent`.
2. `node --check` a cada `public/js/*.js` cambiado.
3. Si cambió algo de `resources/` o de los estilos: `npm run build` (solo para revisar que compila; `public/build` no se sube,
   lo arma el servidor).
4. Migraciones nuevas: `php artisan migrate --no-interaction` en local, para ver que corren.
5. Pruebas, según el tamaño del cambio (el usuario quiere que subir sea rápido):
   - **Solo pantallas** (`resources/views`, textos, estilos, botones): no se corren pruebas; basta con que compilen las vistas
     (`php artisan view:cache` y luego `view:clear`). Se sube en menos de un minuto.
   - **Cambio chico de lógica** (uno o dos temas): solo las pruebas de ese tema (`php artisan test --compact <archivo>`).
   - **Suite completa** (`php artisan test --compact`, unos 7 minutos, en segundo plano) solo si hay migraciones nuevas, si
     se tocó algo de ventas, caja, comprobantes, SUNAT, stock o `app/Support` compartido, o si el cambio es grande. Si ya se
     corrió completa en esta sesión después del último cambio de lógica, no se repite.
   - `EtiquetasProductoTest` a veces falla sola: si es la única, se corre sola y si pasa, sigue.
   - Si falla otra, parar, ver si la causó el cambio y arreglarla (o explicarle al usuario si no es del cambio).

## 4. ¿Los clientes verán "Estamos actualizando"?

`deploy/actualizar.sh` pone mantenimiento solo si:
- cambió `composer.json` o `composer.lock`, o
- una migración nueva tiene la palabra `MANTENIMIENTO`, o
- en el `up()` de una migración nueva hay `Schema::table/drop/rename` o `DB::table(...)->update/delete/truncate/increment/decrement`
  sobre tablas delicadas: `cpe_cabecera`, `cpe_detalle`, `pedidos`, `pedidos_detalle`, `movimientos_productos`,
  `producto_stock`, `venta_medio_pago`, `movimientoscaja`.

Revisar las migraciones nuevas con esa regla. Si una cambia o corrige datos de esas tablas y no lo detecta la regla,
agregarle `// MANTENIMIENTO: motivo`. Decirle al usuario en una línea qué va a pasar:
- "Se actualiza en caliente: los clientes siguen trabajando." o
- "Va a mostrar 'Estamos actualizando' unos segundos, porque …". En ese caso recomendar subirlo cuando haya menos ventas
  (temprano o de noche).

## 5. Commit y push

- `git add` de los archivos del cambio (por nombre, no `git add -A` a ciegas).
- Mensaje corto en español, como los que ya usa el usuario (por ejemplo: "Limite de credito a clientes, precio x mayor…"),
  más la línea de coautor que indique el sistema.
- `git push origin main`. Si falla, mostrar el error y no forzar nada.

## 6. Pasos para el usuario

Darlos **numerados y separados**, cada comando en su propio bloque, sin mezclar explicaciones dentro:

1. Entrar al servidor por PuTTY.
2. Correr:
   ```
   bash /var/www/html/sistema_tushpa/deploy/actualizar.sh
   ```
3. Esperar a que termine (al final dice cuánto demoró cada paso).
4. Lo que hay que revisar en el sistema para ver el cambio funcionando (concreto: qué pantalla y qué probar).
5. Solo si el cambio toca archivos de las cajas (`public/js`): en las PC de caja, recargar con **Ctrl+F5**.

Si el usuario después pega un error del servidor, revisar primero:
- error 500 justo después de actualizar: archivos de `root` en `storage/` → `chown -R apache:apache storage bootstrap/cache`;
- "incomplete object" en caché: se guardó un objeto en `Cache::remember` (debe ser arreglo).

## 7. Cierre

Un resumen de 3 a 5 líneas: qué se subió, si las pruebas pasaron (con números), si habrá mantenimiento y los pasos.
