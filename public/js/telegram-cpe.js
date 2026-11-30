/*
 * Enviar un comprobante por Telegram (Panel de ventas).
 *   TushpaTelegram.abrir(idComprobante, boton)
 *
 * - Cliente que usa el sistema con Avisos por Telegram (y la empresa es una de las propias): el PDF le llega por el
 *   bot, de un clic.
 * - Si no: Telegram no deja que un bot le escriba primero a un número, así que se abre su Telegram con el mensaje.
 *   Con su celular abre su chat (el mensaje queda copiado para pegarlo) o se elige el contacto en Telegram.
 * En la página: <script src="js/telegram-cpe.js" data-base="{{ url('/') }}" data-csrf="{{ csrf_token() }}"></script>
 */
(function () {
    const script = document.currentScript;
    const BASE = (script && script.dataset.base) || '';
    const TOKEN = (script && script.dataset.csrf) || '';
    const csrf = () => TOKEN || document.querySelector('meta[name=csrf-token]')?.content || '';
    let datos = null, idActual = null, modal = null;

    const estilos = `
        .ttg-fondo{position:fixed;inset:0;background:rgba(15,23,42,.6);z-index:2147482000;display:flex;align-items:flex-end;justify-content:center;font-family:system-ui,-apple-system,'Segoe UI',sans-serif}
        @media(min-width:640px){.ttg-fondo{align-items:center}}
        .ttg-caja{background:#fff;width:100%;max-width:420px;border-radius:24px 24px 0 0;padding:22px 20px calc(20px + env(safe-area-inset-bottom));box-shadow:0 20px 50px rgba(0,0,0,.3)}
        @media(min-width:640px){.ttg-caja{border-radius:24px}}
        .ttg-cab{display:flex;align-items:center;gap:12px}
        .ttg-logo{width:46px;height:46px;border-radius:50%;background:#229ed9;display:flex;align-items:center;justify-content:center;flex:0 0 46px;color:#fff;font-size:24px}
        .ttg-t{font-size:18px;font-weight:800;color:#0f172a;margin:0}
        .ttg-s{font-size:13px;color:#64748b;margin:2px 0 0}
        .ttg-lbl{display:block;font-size:13px;font-weight:700;color:#334155;margin:18px 0 6px}
        .ttg-fila{display:flex;border:2px solid #e2e8f0;border-radius:14px;overflow:hidden}
        .ttg-fila:focus-within{border-color:#229ed9}
        .ttg-pre{padding:0 12px;display:flex;align-items:center;background:#f8fafc;color:#475569;font-weight:700;font-size:16px}
        .ttg-in{flex:1;border:0;outline:0;font-size:20px;font-weight:700;padding:12px;letter-spacing:1px;min-width:0}
        .ttg-ayuda{font-size:12px;color:#94a3b8;margin:6px 0 0}
        .ttg-error{font-size:13px;color:#b45309;background:#fffbeb;border-radius:10px;padding:8px 10px;margin:10px 0 0;display:none}
        .ttg-btn{width:100%;border:0;border-radius:14px;padding:15px;font-size:16px;font-weight:800;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:8px;margin-top:12px}
        .ttg-azul{background:#229ed9;color:#fff}.ttg-azul:hover{background:#1b8cc2}
        .ttg-borde{background:#fff;color:#1b8cc2;border:2px solid #229ed9}
        .ttg-gris{background:#f1f5f9;color:#475569;font-weight:700;padding:12px}
        .ttg-btn:disabled{opacity:.6;cursor:wait}`;

    function aviso(texto, ok) {
        if (window.tushpaAviso) window.tushpaAviso(texto, ok); else alert(texto);
    }

    function cerrar() { modal?.remove(); modal = null; }

    async function copiar(texto) {
        try { await navigator.clipboard.writeText(texto); return true; } catch (e) { return false; }
    }

    /** Su chat por el número (si el cliente deja que lo encuentren por su número); el mensaje va copiado para pegarlo */
    async function abrirChat(numero) {
        const copiado = await copiar(datos.texto);
        window.open('https://t.me/+' + numero, '_blank', 'noopener');
        aviso(copiado ? 'Mensaje copiado: pégalo en el chat de Telegram (Ctrl+V) y envíalo.' : 'Escribe o pega el mensaje en el chat de Telegram.', true);
    }

    /** Telegram pregunta a quién mandarlo (con el mensaje y el enlace al PDF) */
    function elegirContacto() {
        const texto = datos.texto.replace(datos.pdf, '').trim();
        window.open('https://t.me/share/url?url=' + encodeURIComponent(datos.pdf) + '&text=' + encodeURIComponent(texto), '_blank', 'noopener');
    }

    function mostrarModal() {
        cerrar();
        if (!document.getElementById('ttg-estilos')) {
            const st = document.createElement('style'); st.id = 'ttg-estilos'; st.textContent = estilos; document.head.appendChild(st);
        }
        const local = (datos.telefono || '').replace(/^51(?=9\d{8}$)/, '');
        modal = document.createElement('div');
        modal.className = 'ttg-fondo';
        modal.innerHTML = `
            <div class="ttg-caja" role="dialog" aria-modal="true">
                <div class="ttg-cab"><div class="ttg-logo"><i class="fab fa-telegram"></i></div>
                    <div style="min-width:0"><p class="ttg-t">Enviar por Telegram</p><p class="ttg-s"></p></div></div>
                <label class="ttg-lbl" for="ttg-num">Celular del cliente</label>
                <div class="ttg-fila"><span class="ttg-pre">+51</span><input id="ttg-num" class="ttg-in" inputmode="tel" maxlength="15" placeholder="987 654 321" autocomplete="off"></div>
                <p class="ttg-ayuda">Se guarda en el cliente para la próxima vez.</p>
                <p class="ttg-error"></p>
                <button type="button" class="ttg-btn ttg-azul" data-accion="chat">Abrir su chat de Telegram</button>
                <button type="button" class="ttg-btn ttg-borde" data-accion="contacto">Elegir el contacto en Telegram</button>
                <button type="button" class="ttg-btn ttg-gris" data-accion="cerrar">Cancelar</button>
            </div>`;
        modal.querySelector('.ttg-s').textContent = datos.numero + ' · ' + datos.cliente;
        const input = modal.querySelector('#ttg-num');
        input.value = local;
        const error = modal.querySelector('.ttg-error');

        modal.addEventListener('click', async (e) => {
            if (e.target === modal) return cerrar();
            const b = e.target.closest('[data-accion]');
            if (!b) return;
            const accion = b.dataset.accion;
            if (accion === 'cerrar') return cerrar();
            if (accion === 'contacto') { elegirContacto(); return cerrar(); }
            const numero = input.value.replace(/\D/g, '');
            if (!(numero.length === 9 && numero.startsWith('9')) && !(numero.length >= 10 && numero.length <= 15)) {
                error.textContent = 'Escribe el celular de 9 dígitos (empieza con 9).'; error.style.display = 'block'; input.focus(); return;
            }
            b.disabled = true;
            let completo = numero.length === 9 ? '51' + numero : numero;
            try {
                const r = await fetch(BASE + '/ventas/' + idActual + '/telefono', { method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                    body: JSON.stringify({ telefono: numero }) });
                const d = await r.json();
                if (!d.ok) { error.textContent = d.mensaje || 'Revisa el número.'; error.style.display = 'block'; b.disabled = false; return; }
                completo = d.telefono;
            } catch (err) { /* sin conexión: igual se abre el chat */ }
            await abrirChat(completo);
            cerrar();
        });
        input.addEventListener('keydown', (e) => { if (e.key === 'Enter') modal.querySelector('[data-accion=chat]').click(); if (e.key === 'Escape') cerrar(); });
        document.body.appendChild(modal);
        setTimeout(() => input.focus(), 50);
    }

    window.TushpaTelegram = {
        async abrir(id, boton) {
            idActual = id;
            if (boton) boton.disabled = true;
            try {
                // Primero el bot (cliente que usa el sistema con Telegram activado): le llega el PDF de un clic
                const r = await fetch(BASE + '/ventas/' + id + '/telegram', { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() } });
                const d = await r.json();
                if (d.bot) {
                    return aviso(d.ok ? '✈️ PDF enviado por Telegram a ' + d.enviados + ' administrador(es) del cliente.' : (d.mensaje || 'No se pudo enviar.'), d.ok);
                }
                const w = await fetch(BASE + '/ventas/' + id + '/whatsapp', { headers: { 'Accept': 'application/json' } });
                if (!w.ok) throw new Error();
                datos = await w.json();
                mostrarModal();
            } catch (e) {
                aviso('No se pudo preparar el envío. Revisa tu conexión.', false);
            } finally {
                if (boton) boton.disabled = false;
            }
        },
    };
})();
