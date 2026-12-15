{{--
    Lo que piden los clientes desde su celular, para aceptarlo o rechazarlo:
     - en la mesa (QR): un pedido, "llamar al mozo" o "la cuenta". Se ve en la pantalla de mesas.
     - de fuera (carta): delivery o recojo, con los datos del cliente. Solo para caja y el administrador.
    Se revisa cada 8 segundos y suena cuando llega algo nuevo; lo de fuera vuelve a sonar hasta que lo atiendan.
    Antes de aceptar un pedido se puede bajar o quitar lo que el cliente pidió de más.

    $soloWeb: para las demás pantallas de caja. Muestra un botón flotante que abre los pedidos de fuera, sin tapar la venta.
--}}
@php $soloWeb = $soloWeb ?? false; @endphp
@if ($soloWeb)
    <div id="solicitudes_web" class="pointer-events-none print:hidden fixed top-2 md:top-auto md:bottom-3 left-1/2 -translate-x-1/2 z-[60] w-[min(420px,calc(100vw-1rem))]" style="display:none">
        <button type="button" id="solicitudes_boton" class="pointer-events-auto mx-auto flex h-11 items-center gap-2 rounded-full bg-rose-600 px-5 text-sm font-black text-white shadow-xl ring-4 ring-rose-200 animate-pulse"></button>
        <div id="solicitudes_carta" class="{{ request()->routeIs('delivery.index') ? '' : 'hidden' }} pointer-events-auto mt-2 max-h-[80vh] space-y-2 overflow-y-auto md:absolute md:bottom-full md:mb-2 md:w-full"></div>
    </div>
@else
    <div id="solicitudes_carta" class="fixed bottom-4 right-4 z-40 w-[min(380px,calc(100vw-2rem))] max-h-[85vh] overflow-y-auto space-y-2"></div>
@endif
<script>
    (function () {
        const cont = document.getElementById('solicitudes_carta');
        const SOLO_WEB = @json($soloWeb);
        const URL_LISTA = @json(route('comandas.solicitudes')) + (SOLO_WEB ? '?web=1' : '');
        const URL_BASE = @json(url('comandas/solicitudes')) + '/';
        const CSRF_CARTA = @json(csrf_token());
        let vistas = new Set(), primera = true, lista = [], ultimoTimbre = 0;
        // Lo que se bajó o quitó de cada pedido antes de aceptarlo: { idSolicitud: [cantidad por línea] }
        const ajustes = {}, envios = {};

        const esc = (t) => { const d = document.createElement('div'); d.textContent = t ?? ''; return d.innerHTML; };
        const soles = (n) => 'S/ ' + Number(n || 0).toFixed(2);
        const avisar = (texto, ok) => (window.tushpaAviso || alert)(texto, ok ? 'ok' : 'aviso');
        const esWeb = (s) => s.tipo === 'DELIVERY' || s.tipo === 'RECOJO';
        const conItems = (s) => s.tipo === 'PEDIDO' || esWeb(s);

        // Un "ding" corto (sin archivos de sonido)
        function sonar() {
            ultimoTimbre = Date.now();
            try {
                const ctx = new (window.AudioContext || window.webkitAudioContext)();
                [0, .18].forEach((t, i) => {
                    const o = ctx.createOscillator(), g = ctx.createGain();
                    o.frequency.value = i ? 1320 : 880;
                    g.gain.setValueAtTime(.25, ctx.currentTime + t);
                    g.gain.exponentialRampToValueAtTime(.001, ctx.currentTime + t + .35);
                    o.connect(g).connect(ctx.destination);
                    o.start(ctx.currentTime + t);
                    o.stop(ctx.currentTime + t + .4);
                });
                setTimeout(() => ctx.close(), 1500);
            } catch (e) {}
            if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
        }

        // Colores bien distintos para no confundir
        const ESTILO = {
            PEDIDO: { titulo: '🔔 Pedido desde la mesa', caja: 'ring-amber-400 bg-amber-50', franja: 'bg-amber-400', mesa: 'text-amber-800' },
            MOZO: { titulo: '🙋 Llaman al mozo', caja: 'ring-sky-500 bg-sky-100', franja: 'bg-sky-500', mesa: 'text-sky-800', boton: 'bg-sky-600', texto: '✔ Voy' },
            CUENTA: { titulo: '🧾 Piden la cuenta', caja: 'ring-fuchsia-500 bg-fuchsia-100', franja: 'bg-fuchsia-500', mesa: 'text-fuchsia-800', boton: 'bg-fuchsia-600', texto: '✔ Ya la llevo' },
            DELIVERY: { titulo: '🛵 Delivery por la carta', caja: 'ring-emerald-500 bg-emerald-50', franja: 'bg-emerald-500', mesa: 'text-emerald-900' },
            RECOJO: { titulo: '🛍️ Recojo en el local', caja: 'ring-orange-500 bg-orange-50', franja: 'bg-orange-500', mesa: 'text-orange-900' },
        };

        const cantidadesDe = (s) => ajustes[s.id] || s.items.map((i) => Number(i.cantidad));
        const envioDe = (s) => envios[s.id] ?? (s.datos && s.datos.envio !== null ? Number(s.datos.envio).toFixed(2) : '');
        const totalDe = (s) => s.items.reduce((t, i, n) => t + cantidadesDe(s)[n] * (Number(i.precio) || 0), 0) + (s.tipo === 'DELIVERY' ? Number(envioDe(s)) || 0 : 0);

        /** Quién es, a dónde va y cómo paga (pedidos de fuera) */
        function datosCliente(s) {
            const d = s.datos, fila = (t) => `<p>${t}</p>`;
            return `<div class="mt-1 space-y-0.5 text-sm text-gray-700">
                ${d.telefono ? fila(`📱 ${esc(d.telefono)}${d.whatsapp ? ` <a href="${d.whatsapp}" target="_blank" rel="noopener" class="ml-1 font-bold text-emerald-700 underline">WhatsApp</a>` : ''}`) : ''}
                ${d.direccion ? fila(`📍 ${esc(d.direccion)}${d.mapa ? ` <a href="${d.mapa}" target="_blank" rel="noopener" class="ml-1 font-bold text-indigo-700 underline">Ver mapa</a>` : ''}${d.km !== null ? ` · ${d.km.toFixed(1)} km` : ''}`) : ''}
                ${d.referencia ? fila('🏠 ' + esc(d.referencia)) : ''}
                ${s.tipo === 'RECOJO' ? fila('🕐 ' + (d.hora ? 'Pasa a las <b>' + esc(d.hora) + '</b>' : 'Lo antes posible')) : ''}
                ${d.pago ? fila(`💵 ${esc(d.pago)}${d.paga_con ? ' · paga con ' + soles(d.paga_con) : ''}`) : ''}
                ${s.nota ? fila('📝 ' + esc(s.nota)) : ''}</div>`;
        }

        function tarjeta(s) {
            const e = ESTILO[s.tipo];
            const cant = cantidadesDe(s);
            const editado = cant.some((c, n) => c !== Number(s.items[n].cantidad));
            const items = s.items.map((i, n) => {
                const quitado = cant[n] === 0;
                const controles = conItems(s)
                    ? (quitado
                        ? `<button type="button" data-volver="${s.id}" data-linea="${n}" title="Volver a ponerlo" class="h-7 rounded-lg bg-white px-2 text-xs font-bold text-gray-600 ring-1 ring-gray-300">↺</button>`
                        : `<button type="button" data-bajar="${s.id}" data-linea="${n}" title="Bajar uno" class="h-7 w-7 rounded-lg bg-white text-base font-black text-gray-700 ring-1 ring-gray-300">−</button>
                           <button type="button" data-quitar="${s.id}" data-linea="${n}" title="Quitar" class="h-7 w-7 rounded-lg bg-white text-sm font-black text-rose-600 ring-1 ring-rose-200">✕</button>`)
                    : '';
                return `<li class="flex items-center gap-2 py-0.5 ${quitado ? 'line-through text-gray-400' : ''}">
                    <span class="flex-1">${cant[n]}× ${esc(i.nombre)}${i.nota ? ` <span class="text-gray-500">(${esc(i.nota)})</span>` : ''}</span>${controles}</li>`;
            }).join('');
            const botones = conItems(s)
                ? `<button type="button" data-aceptar="${s.id}" class="h-10 flex-1 rounded-xl bg-emerald-600 text-sm font-black text-white disabled:opacity-50">${esWeb(s) ? '✔ Confirmar y a cocina' : '✔ Aceptar y a cocina'}</button>
                   <button type="button" data-rechazar="${s.id}" class="h-10 rounded-xl bg-white px-3 text-sm font-bold text-rose-600 ring-1 ring-rose-200">Rechazar</button>`
                : `<button type="button" data-aceptar="${s.id}" class="h-10 flex-1 rounded-xl ${e.boton} text-sm font-black text-white">${e.texto}</button>`;
            const envio = s.tipo === 'DELIVERY'
                ? `<label class="mt-1 flex items-center justify-end gap-2 text-sm text-gray-700">Envío S/
                    <input type="number" min="0" step="0.10" data-envio="${s.id}" value="${envioDe(s)}" placeholder="0.00" class="h-8 w-24 rounded-lg border-gray-300 text-right text-sm"></label>` : '';
            return `<div class="overflow-hidden rounded-2xl shadow-xl ring-2 ring-inset ${e.caja}"><div class="h-2 ${e.franja}"></div><div class="p-3">
                <div class="flex items-baseline justify-between gap-2"><p class="font-black text-gray-800">${e.titulo}</p>
                    <span class="text-xs text-gray-500">${s.hace < 1 ? 'ahora' : 'hace ' + Math.floor(s.hace) + ' min'}</span></div>
                <p class="text-lg font-black ${e.mesa}">${esWeb(s) ? esc(s.nombre) : esc(s.mesa) + (s.nombre ? ` <span class="text-sm font-semibold text-gray-600">· ${esc(s.nombre)}</span>` : '')}</p>
                ${esWeb(s) ? datosCliente(s) : ''}
                ${items ? `<ul class="mt-1 text-sm text-gray-800">${items}</ul>${envio}
                    <p class="text-right text-sm font-black">${editado ? '<span class="mr-1 text-xs font-bold text-amber-700">(corregido)</span>' : ''}<span data-total="${s.id}">${soles(conItems(s) ? totalDe(s) : s.total)}</span></p>` : ''}
                <div class="mt-2 flex gap-2">${botones}</div></div></div>`;
        }

        function pintar() {
            // Mientras escriben el envío no se redibuja (perderían lo que van poniendo)
            if (!cont.contains(document.activeElement) || !document.activeElement.matches('[data-envio]')) cont.innerHTML = lista.map(tarjeta).join('');
            if (SOLO_WEB) {
                document.getElementById('solicitudes_web').style.display = lista.length ? '' : 'none';
                document.getElementById('solicitudes_boton').textContent = '🔔 ' + lista.length + (lista.length === 1 ? ' pedido de la carta' : ' pedidos de la carta');
            }
        }

        function cargar() {
            return fetch(URL_LISTA, { headers: { Accept: 'application/json' } }).then((r) => r.ok ? r.json() : Promise.reject()).then((nueva) => {
                lista = nueva;
                pintar();
                const nuevas = lista.filter((s) => !vistas.has(s.id));
                if ((nuevas.length && !primera) || (lista.some(esWeb) && Date.now() - ultimoTimbre > 30000)) sonar();
                vistas = new Set(lista.map((s) => s.id));
                primera = false;
            }).catch(() => {});
        }

        if (SOLO_WEB) document.getElementById('solicitudes_boton').addEventListener('click', () => cont.classList.toggle('hidden'));

        cont.addEventListener('input', (e) => {
            if (!e.target.matches('[data-envio]')) return;
            const s = lista.find((x) => x.id === Number(e.target.dataset.envio));
            if (!s) return;
            envios[s.id] = e.target.value;
            cont.querySelector(`[data-total="${s.id}"]`).textContent = soles(totalDe(s));
        });

        cont.addEventListener('click', (e) => {
            // Bajar, quitar o volver a poner un producto del pedido (no se guarda todavía: va al aceptar)
            const cambio = e.target.closest('[data-bajar],[data-quitar],[data-volver]');
            if (cambio) {
                const id = Number(cambio.dataset.bajar || cambio.dataset.quitar || cambio.dataset.volver), n = Number(cambio.dataset.linea);
                const s = lista.find((x) => x.id === id);
                if (!s) return;
                const cant = ajustes[id] = cantidadesDe(s).slice();
                cant[n] = cambio.dataset.volver ? Number(s.items[n].cantidad) : cambio.dataset.quitar ? 0 : Math.max(0, cant[n] - 1);
                pintar();
                return;
            }
            const boton = e.target.closest('[data-aceptar],[data-rechazar]');
            if (!boton) return;
            const aceptar = boton.dataset.aceptar !== undefined, id = Number(aceptar ? boton.dataset.aceptar : boton.dataset.rechazar);
            const s = lista.find((x) => x.id === id);
            const datos = {};
            if (aceptar) {
                if (ajustes[id]) {
                    if (!ajustes[id].some((c) => c > 0)) { avisar('Quitaste todo: usa "Rechazar" para avisarle al cliente.'); return; }
                    datos.cantidades = ajustes[id];
                }
                if (s && s.tipo === 'DELIVERY' && envioDe(s) !== '') datos.envio = envioDe(s);
            } else {
                const motivo = prompt('¿Por qué no se acepta? (el cliente lo verá)', 'Se acabó un plato');
                if (motivo === null) return;
                datos.motivo = motivo;
            }
            boton.disabled = true;
            fetch(URL_BASE + id + (aceptar ? '/aceptar' : '/rechazar'), { method: 'POST', body: JSON.stringify(datos),
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': CSRF_CARTA } })
                .then((r) => r.json()).catch(() => ({ ok: false, mensaje: 'Sin conexión. Intenta de nuevo.' })).then((d) => {
                    avisar(d.mensaje || d.message || (d.ok ? 'Listo' : 'No se pudo.'), d.ok);
                    boton.disabled = false;
                    if (d.ok) { delete ajustes[id]; delete envios[id]; }
                    cargar();
                    if (aceptar && typeof refrescarTodo === 'function') refrescarTodo();
                });
        });

        // Con tiempo real se entera al instante y solo pregunta cada minuto por si acaso
        let ultima = Date.now(), vivo = { conectado: () => false };
        const alVolver = () => { if (!document.hidden) cargar(); };
        const conectar = () => { if (window.tushpaEnVivo) vivo = window.tushpaEnVivo(['solicitudes'], alVolver); };
        document.readyState === 'complete' ? conectar() : window.addEventListener('load', conectar);
        setInterval(() => {
            if (document.hidden || (vivo.conectado() && !lista.length && Date.now() - ultima < 60000)) return;
            ultima = Date.now();
            cargar();
        }, 8000);
        document.addEventListener('visibilitychange', alVolver);
        cargar();
    })();
</script>
