// Lee la lista del Buzón SOL de SUNAT de una empresa con un Chrome real (SUNAT corta los navegadores ocultos) y la
// devuelve en JSON por la salida estándar. Lo llama el sistema (App\Support\Sunat\BuzonSol) con una pantalla virtual en el servidor (pantalla.sh).
//
// Entrada (stdin, JSON): { ruc, usuario, clave, login_url?, timeout_ms? }
//   Modo leer (además): { leer: { fecha: 'dd/mm/yyyy HH:MM', numero?: '...' }, carpeta: '/ruta' } → abre ESA notificación
//   (SUNAT la marca leída), guarda sus adjuntos y una captura en la carpeta y devuelve { estado: LEIDO, detalle, archivos }
// Salida (stdout, JSON):  { estado, mensaje, total, origen, mensajes: [{ asunto, fecha, etiqueta }], llaves? }
//   estado: OK | VACIO | CAPTCHA | LOGIN_FALLIDO | SESION_ACTIVA | TIMEOUT | SIN_CONFIRMAR | ERROR
//
// Reglas: solo se LEE la lista (nunca se abre una notificación, así siguen "no leídas"), nunca se dice VACIO sin que
// SUNAT lo confirme, y al terminar se cierra la sesión (SUNAT deja una sola sesión por RUC).
import { chromium } from 'playwright';

const URL_MENU = 'https://e-menu.sunat.gob.pe/cl-ti-itmenu/MenuInternet.htm';
const URL_BUZON = URL_MENU + '?pestana=*&agrupacion=*&exe=buzon';
// Casilla electrónica de SUNAFIL: entra con la misma Clave SOL (el ingreso es el de SUNAT)
const URL_SUNAFIL = 'https://casillaelectronica.sunafil.gob.pe/si.inbox/Login/Empresa';
const RE_FECHA_CORTA = /(\d{2}\/\d{2}\/\d{4})(?:\s+(\d{2}:\d{2})(:\d{2})?)?/;
const RE_FECHA = /(\d{2}\/\d{2}\/\d{4})\s+(\d{2}:\d{2})(:\d{2})?/;
const RE_SESION_ACTIVA = /sesi[oó]n\s+(activa|abierta)|ya se encuentra conectad/i;

const pausa = ms => new Promise(r => setTimeout(r, ms));
const salir = (r) => { process.stdout.write(JSON.stringify(r)); };

async function leerEntrada() {
    let texto = '';
    for await (const trozo of process.stdin) texto += trozo;
    return JSON.parse(texto || '{}');
}

async function visible(page, selector) {
    try { return await page.locator(selector).first().isVisible({ timeout: 300 }); } catch { return false; }
}

/** Abre Chrome visible (en el servidor, dentro de la pantalla virtual de xvfb-run) */
async function abrirNavegador(proxy) {
    const opciones = { headless: false, ...(proxy ? { proxy: { server: proxy } } : {}) };
    try {
        return await chromium.launch({ channel: 'chrome', ...opciones });
    } catch {
        return await chromium.launch(opciones);
    }
}

async function login(page, d, hasta) {
    const sunafil = d.sistema === 'SUNAFIL';
    const espera = sunafil ? 90000 : 45000;
    await page.goto(sunafil ? URL_SUNAFIL : (d.login_url || (URL_MENU + '?pestana=*&agrupacion=*')), { waitUntil: sunafil ? 'commit' : 'domcontentloaded', timeout: espera });
    await page.waitForSelector('#txtRuc, #btnPorRuc', { timeout: espera });
    if (await visible(page, '#btnPorRuc')) await page.click('#btnPorRuc');
    if (await visible(page, '#txtCaptcha')) return { estado: 'CAPTCHA', mensaje: 'SUNAT pide un código de imagen (captcha).' };
    await page.fill('#txtRuc', String(d.ruc));
    await page.fill('#txtUsuario', String(d.usuario).toUpperCase());
    await page.fill('#txtContrasena', String(d.clave));
    await page.click('#btnAceptar');

    let rescate = false;
    while (Date.now() < hasta) {
        await pausa(700);
        const url = page.url();
        if (url.includes(sunafil ? 'casillaelectronica.sunafil.gob.pe' : 'e-menu.sunat.gob.pe') && !(await visible(page, '#txtRuc'))) return { estado: 'OK' };
        for (const sel of ['#divMensajeError', '#spanMensajeError']) {
            if (await visible(page, sel)) {
                const texto = (await page.locator(sel).first().innerText().catch(() => '')).trim();
                if (texto) return { estado: RE_SESION_ACTIVA.test(texto) ? 'SESION_ACTIVA' : 'LOGIN_FALLIDO', mensaje: texto.slice(0, 250) };
            }
        }
        const cuerpo = await page.locator('body').innerText().catch(() => '');
        if (RE_SESION_ACTIVA.test(cuerpo)) return { estado: 'SESION_ACTIVA', mensaje: 'La clave SOL ya tiene una sesión abierta en otro lado.' };
        if (await visible(page, '#txtCaptcha')) return { estado: 'CAPTCHA', mensaje: 'SUNAT pide un código de imagen (captcha).' };
        if (await visible(page, '#btnWithOutCode')) await page.click('#btnWithOutCode').catch(() => {});
        // Entró, pero SUNAT se queda en su página de seguridad: se va directo al buzón una vez
        if (!sunafil && !rescate && url.includes('api-seguridad') && url.includes('code=')) {
            rescate = true;
            await page.goto(URL_BUZON, { waitUntil: 'domcontentloaded', timeout: 45000 }).catch(() => {});
        }
    }
    return { estado: 'TIMEOUT', mensaje: 'SUNAT no respondió al ingresar.' };
}

/** Convierte el texto de una tarjeta del buzón en { asunto, fecha, etiqueta } */
function desdeTexto(texto) {
    const limpio = String(texto).replace(/\s+/g, ' ').trim();
    const m = limpio.match(RE_FECHA);
    if (!m) return null;
    const antes = limpio.slice(0, m.index).replace(/^.*?ASUNTO:\s*/i, '').trim();
    const despues = limpio.slice(m.index + m[0].length).trim();
    return { asunto: antes || limpio.slice(0, 300), fecha: m[1] + ' ' + m[2] + (m[3] || ':00'), etiqueta: despues.toUpperCase().slice(0, 80) };
}

/** Lo que muestran los marcos (iframes) del buzón: las tarjetas y el contador "1-16 de 16" */
async function leerPantalla(page) {
    const tarjetas = [];
    let contador = null;
    for (const frame of page.frames()) {
        const r = await frame.evaluate(() => {
            const fecha = /\d{2}\/\d{2}\/\d{4}\s+\d{2}:\d{2}/;
            let nodos = [...document.querySelectorAll('.list-group-item')].map(e => e.innerText);
            if (!nodos.length) {
                nodos = [...document.querySelectorAll('li, tr, div, a')]
                    .filter(e => fecha.test(e.innerText) && (e.innerText.match(/ASUNTO:/gi) || []).length === 1)
                    .filter(e => ![...e.children].some(h => fecha.test(h.innerText) && /ASUNTO:/i.test(h.innerText)))
                    .map(e => e.innerText);
            }
            const cant = document.querySelector('.cant-correo');
            return { nodos, contador: cant ? cant.innerText : null };
        }).catch(() => ({ nodos: [], contador: null }));
        tarjetas.push(...r.nodos);
        if (r.contador && contador === null) contador = r.contador;
    }
    const m = contador ? contador.match(/(\d+)\s*-\s*(\d+)\s+de\s+(\d+)/) : null;

    return { mensajes: tarjetas.map(desdeTexto).filter(Boolean), total: m ? Number(m[3]) : null };
}

/** Busca en la respuesta JSON de la lista los mensajes (asunto y fecha), sin depender de nombres exactos */
function desdeJson(json) {
    const listas = [];
    const recorrer = (v) => {
        if (Array.isArray(v)) { if (v.length && typeof v[0] === 'object') listas.push(v); v.forEach(recorrer); }
        else if (v && typeof v === 'object') Object.values(v).forEach(recorrer);
    };
    recorrer(json);
    const lista = listas.sort((a, b) => b.length - a.length)[0] || [];
    const campo = (o, re) => { const k = Object.keys(o).find(x => re.test(x)); return k ? String(o[k] ?? '') : ''; };
    const mensajes = lista.map(o => {
        const asunto = campo(o, /asunto|titulo|desmsj|des_?asu/i);
        const fechaTxt = campo(o, /fec|fecha/i);
        const m = fechaTxt.match(RE_FECHA);
        return asunto && m ? { asunto: asunto.trim(), fecha: m[1] + ' ' + m[2] + (m[3] || ':00'), etiqueta: campo(o, /etiq|color|tipo/i).toUpperCase().slice(0, 80) } : null;
    }).filter(Boolean);
    return { mensajes, llaves: lista[0] ? Object.keys(lista[0]).slice(0, 30) : [] };
}

async function cerrarSesion(page) {
    for (const frame of [page, ...page.frames()]) {
        for (const sel of ['#btnSalir', 'text=Salir', 'text=Cerrar sesión', 'text=Cerrar Sesión']) {
            try {
                const b = frame.locator(sel).first();
                if (await b.isVisible({ timeout: 300 })) { await b.click({ timeout: 3000 }); await pausa(1500); return; }
            } catch { /* sigue con el siguiente */ }
        }
    }
}

/** Todo el texto visible de cada marco (para ver qué apareció al abrir la notificación) */
async function textos(page) {
    const r = [];
    for (const frame of page.frames()) {
        r.push(await frame.evaluate(() => document.body ? document.body.innerText : '').catch(() => ''));
    }
    return r.join('\n');
}

/** Hace clic en la tarjeta de la lista que tiene esa fecha (y ese número, si se sabe) */
async function abrirTarjeta(page, buscada) {
    for (const frame of page.frames()) {
        const ok = await frame.evaluate(({ fecha, numero }) => {
            const limpia = t => String(t).replace(/\s+/g, ' ');
            let nodos = [...document.querySelectorAll('.list-group-item')];
            if (!nodos.length) {
                nodos = [...document.querySelectorAll('li, tr, div, a')].filter(e => /ASUNTO:/i.test(e.innerText))
                    .filter(e => ![...e.children].some(h => /ASUNTO:/i.test(h.innerText)));
            }
            const el = nodos.find(e => limpia(e.innerText).includes(fecha) && (!numero || limpia(e.innerText).includes(numero)));
            if (!el) return false;
            (el.querySelector('a') || el).click();
            return true;
        }, buscada).catch(() => false);
        if (ok) return true;
    }
    return false;
}

/** Guarda lo que se pueda bajar de la notificación abierta: PDFs mostrados en un marco y enlaces de descarga */
async function guardarAdjuntos(page, contexto, carpeta) {
    const fs = await import('node:fs');
    const path = await import('node:path');
    const archivos = [];
    const nombreLibre = (n) => {
        const base = String(n || 'documento.pdf').replace(/[^\w.\-]+/g, '_').slice(-80);
        let final = base, i = 2;
        while (archivos.some(a => a.nombre === final)) final = base.replace(/(\.\w+)?$/, `_${i++}$1`);
        return final;
    };
    const guardarUrl = async (url, nombre) => {
        try {
            const r = await contexto.request.get(url, { timeout: 30000 });
            const tipo = r.headers()['content-type'] || '';
            if (!r.ok() || !/pdf|octet|zip|image/i.test(tipo)) return;
            const n = nombreLibre(nombre || (path.basename(new URL(url).pathname) || 'documento') + (/pdf/i.test(tipo) && !/\.pdf$/i.test(url) ? '.pdf' : ''));
            fs.writeFileSync(path.join(carpeta, n), await r.body());
            archivos.push({ nombre: n });
        } catch { /* ese no se pudo */ }
    };
    // PDFs que SUNAT muestra dentro de un marco
    for (const frame of page.frames()) {
        const url = frame.url();
        if (/\.pdf|descarg|archivo|verDoc|documento/i.test(url) && !/MenuInternet|AutenticaMenu/i.test(url)) await guardarUrl(url);
    }
    // Enlaces o botones de descarga: cada uno puede bajar un archivo o abrir otra pestaña con el PDF
    for (const frame of page.frames()) {
        const enlaces = frame.locator('a, button').filter({ hasText: /descargar|\.pdf|adjunto|ver documento|ver archivo|constancia/i });
        const n = Math.min(await enlaces.count().catch(() => 0), 6);
        for (let i = 0; i < n; i++) {
            const el = enlaces.nth(i);
            try {
                const bajada = page.waitForEvent('download', { timeout: 12000 }).catch(() => null);
                const pestana = contexto.waitForEvent('page', { timeout: 12000 }).catch(() => null);
                await el.click({ timeout: 5000 });
                const [d, p] = await Promise.all([bajada, pestana]);
                if (d) {
                    const nom = nombreLibre(d.suggestedFilename());
                    await d.saveAs(path.join(carpeta, nom));
                    archivos.push({ nombre: nom });
                }
                if (p) {
                    await p.waitForLoadState('domcontentloaded', { timeout: 15000 }).catch(() => {});
                    await guardarUrl(p.url());
                    await p.close().catch(() => {});
                }
            } catch { /* sigue con el siguiente */ }
        }
    }
    return archivos;
}

/** Baja hasta el final de las listas (SUNAT carga más tarjetas al bajar) */
async function bajarListas(page) {
    for (const frame of page.frames()) {
        await frame.evaluate(() => {
            for (const e of document.querySelectorAll('*')) {
                const st = getComputedStyle(e);
                if (e.scrollHeight > e.clientHeight + 20 && /auto|scroll/.test(st.overflowY)) e.scrollTop = e.scrollHeight;
            }
            window.scrollTo(0, document.body ? document.body.scrollHeight : 0);
        }).catch(() => {});
    }
}

/** Sigue bajando hasta tener todas (según el contador "1-25 de 40") o hasta que ya no aparezcan más */
async function completarLista(page, pantalla, hasta) {
    let quietas = 0;
    for (let i = 0; i < 20 && Date.now() < hasta; i++) {
        if (pantalla.total !== null && pantalla.mensajes.length >= pantalla.total) break;
        await bajarListas(page);
        await pausa(1500);
        const otra = await leerPantalla(page);
        if (otra.mensajes.length > pantalla.mensajes.length) { pantalla = otra; quietas = 0; } else if (++quietas >= 2) break;
    }
    return pantalla;
}

/** Abre otra carpeta del buzón (ej. "Buzón Mensajes") y espera a que cambie la lista */
async function abrirCarpeta(page, nombre, hasta) {
    const firma = async () => { const p = await leerPantalla(page); return (p.mensajes[0] ? p.mensajes[0].asunto + p.mensajes[0].fecha : '') + '|' + p.total; };
    const antes = await firma();
    let clic = false;
    for (const frame of page.frames()) {
        const el = frame.locator('a, li, span, div').filter({ hasText: nombre }).last();
        try {
            if (await el.isVisible({ timeout: 500 })) { await el.click({ timeout: 5000 }); clic = true; break; }
        } catch { /* sigue con el siguiente marco */ }
    }
    if (!clic) return false;
    for (let i = 0; i < 15 && Date.now() < hasta; i++) {
        await pausa(1000);
        if ((await firma()) !== antes) return true;
    }
    return true;   // pudo ser la misma lista (o vacía): igual se lee
}

/** SUNAFIL: las filas de su bandeja (una tabla con la fecha de cada notificación) */
async function leerSunafil(page) {
    const filas = [];
    let vacia = false;
    for (const frame of page.frames()) {
        const r = await frame.evaluate(() => {
            const fecha = /\d{2}\/\d{2}\/\d{4}/;
            const texto = document.body ? document.body.innerText : '';
            let nodos = [...document.querySelectorAll('tbody tr')].filter(tr => fecha.test(tr.innerText));
            if (!nodos.length) nodos = [...document.querySelectorAll('li, .card, .list-group-item')].filter(e => fecha.test(e.innerText) && e.innerText.length < 600);
            return { filas: nodos.map(n => [...(n.cells || [])].length ? [...n.cells].map(c => c.innerText.trim()) : [n.innerText.trim()]),
                vacia: /no (hay|tiene|se encontraron|existen) (notificaciones|mensajes|registros|documentos)|sin (notificaciones|registros)/i.test(texto) };
        }).catch(() => ({ filas: [], vacia: false }));
        filas.push(...r.filas);
        vacia = vacia || r.vacia;
    }
    const mensajes = filas.map(celdas => {
        const todo = celdas.join(' | ').replace(/\s+/g, ' ');
        const m = todo.match(RE_FECHA_CORTA);
        if (!m) return null;
        // El asunto: la celda más larga que no sea la fecha; el estado (leído o no), si aparece
        const asunto = celdas.filter(c => !RE_FECHA_CORTA.test(c) && c.length > 3).sort((a, b) => b.length - a.length)[0] || todo;
        const estado = celdas.find(c => /^(no )?le[ií]d[oa]$|^nuevo$|^pendiente$/i.test(c.trim())) || '';
        return { asunto: asunto.replace(/\s+/g, ' ').trim().slice(0, 480), fecha: m[1] + ' ' + (m[2] || '00:00') + (m[3] || ':00'), etiqueta: estado.toUpperCase().slice(0, 80) };
    }).filter(Boolean);
    return { mensajes, vacia };
}

async function revisarSunafil(page, hasta) {
    let r = { mensajes: [], vacia: false };
    for (let i = 0; i < 20 && Date.now() < hasta; i++) {
        await pausa(1500);
        r = await leerSunafil(page);
        if (r.mensajes.length || r.vacia) break;
    }
    if (r.mensajes.length) {
        await bajarListas(page);
        await pausa(1500);
        const mas = await leerSunafil(page);
        if (mas.mensajes.length > r.mensajes.length) r = mas;
        return { estado: 'OK', mensaje: null, total: r.mensajes.length, mensajes: r.mensajes.map(m => ({ ...m, buzon: 'SUNAFIL' })) };
    }
    if (r.vacia) return { estado: 'VACIO', mensaje: null, total: 0, mensajes: [] };
    const muestra = (await textos(page)).replace(/\s+/g, ' ').slice(0, 200);
    return { estado: 'SIN_CONFIRMAR', mensaje: 'Entró a la casilla de SUNAFIL pero no pudo leer la lista. Pantalla: ' + muestra, mensajes: [] };
}

async function main() {
    const d = await leerEntrada();
    const hasta = Date.now() + (Number(d.timeout_ms) || 90000);
    const navegador = await abrirNavegador(d.proxy);
    const contexto = await navegador.newContext({ locale: 'es-PE', viewport: { width: 1400, height: 900 } });
    const page = await contexto.newPage();
    let lista = { status: null, json: null };
    page.on('response', async (r) => {
        if (!r.url().includes('listNotiMenPag')) return;
        lista.status = r.status();
        try { lista.json = await r.json(); } catch { /* no era JSON */ }
    });

    try {
        // Prueba sin clave: solo abre la página de ingreso de SUNAT y confirma que está el formulario (no escribe nada)
        if (d.probar) {
            await page.goto(d.sistema === 'SUNAFIL' ? URL_SUNAFIL : (d.login_url || (URL_MENU + '?pestana=*&agrupacion=*')), { waitUntil: 'domcontentloaded', timeout: 45000 });
            await page.waitForSelector('#txtRuc, #btnPorRuc', { timeout: 45000 });
            return salir({ estado: 'FORMULARIO_OK', mensaje: 'SUNAT respondió y muestra el formulario de ingreso.', url: page.url().split('?')[0], mensajes: [] });
        }
        const ingreso = await login(page, d, hasta);
        if (ingreso.estado !== 'OK') return salir({ ...ingreso, mensajes: [] });
        if (d.sistema === 'SUNAFIL') return salir(await revisarSunafil(page, hasta));

        if (!page.url().includes('exe=buzon')) await page.goto(URL_BUZON, { waitUntil: 'domcontentloaded', timeout: 45000 });
        // 1) Buzón Notificaciones (el que abre SUNAT): la lista entera, bajando hasta el final si hay más de una página
        let pantalla = { mensajes: [], total: null };
        while (Date.now() < hasta) {
            await pausa(1200);
            pantalla = await leerPantalla(page);
            if (pantalla.mensajes.length || (pantalla.total === 0 && lista.status === 200)) break;
            if (lista.json && desdeJson(lista.json).mensajes.length) break;
        }
        if (pantalla.mensajes.length) pantalla = await completarLista(page, pantalla, hasta);

        if (d.leer) {
            // La que se abre puede estar en el Buzón Mensajes
            if (d.leer.buzon === 'MENSAJES' && !(await abrirCarpeta(page, /Buz[oó]n\s+Mensajes/i, hasta))) {
                return salir({ estado: 'NO_ENCONTRADA', mensaje: 'No se pudo abrir el Buzón Mensajes.', mensajes: [] });
            }
            const antes = await textos(page);
            if (!(await abrirTarjeta(page, d.leer))) return salir({ estado: 'NO_ENCONTRADA', mensaje: 'No se encontró esa notificación en el buzón.', mensajes: [] });
            await pausa(5000);
            const despues = await textos(page);
            const vistas = new Set(antes.split('\n').map(l => l.trim()));
            const detalle = despues.split('\n').map(l => l.trim()).filter(l => l && !vistas.has(l)).join('\n').slice(0, 20000);
            const fs = await import('node:fs');
            fs.mkdirSync(d.carpeta, { recursive: true });
            await page.screenshot({ path: d.carpeta + '/captura.png', fullPage: true }).catch(() => {});
            const archivos = await guardarAdjuntos(page, contexto, d.carpeta);
            return salir({ estado: 'LEIDO', mensaje: null, detalle, archivos, mensajes: [] });
        }
        const porJson = lista.json ? desdeJson(lista.json) : { mensajes: [], llaves: [] };
        const notificaciones = (pantalla.mensajes.length >= porJson.mensajes.length ? pantalla.mensajes : porJson.mensajes)
            .map(m => ({ ...m, buzon: 'NOTIFICACIONES' }));
        const origen = pantalla.mensajes.length >= porJson.mensajes.length ? 'pantalla' : 'json';
        const vacio = !notificaciones.length && pantalla.total === 0 && lista.status === 200;

        // 2) Buzón Mensajes (avisos de SUNAT). Si no se pudo abrir, lo de Notificaciones vale igual
        let mensajes = [];
        let mensajesError = null;
        if (notificaciones.length || vacio) {
            if (await abrirCarpeta(page, /Buz[oó]n\s+Mensajes/i, hasta)) {
                let carpeta = { mensajes: [], total: null };
                for (let i = 0; i < 12 && Date.now() < hasta; i++) {
                    await pausa(1200);
                    carpeta = await leerPantalla(page);
                    if (carpeta.mensajes.length || carpeta.total === 0) break;
                }
                if (carpeta.mensajes.length) carpeta = await completarLista(page, carpeta, hasta);
                mensajes = carpeta.mensajes.map(m => ({ ...m, buzon: 'MENSAJES' }));
            } else {
                mensajesError = 'No se pudo abrir el Buzón Mensajes.';
            }
        }

        if (notificaciones.length || mensajes.length) {
            return salir({ estado: 'OK', mensaje: mensajesError, total: pantalla.total ?? notificaciones.length, origen, mensajes: [...notificaciones, ...mensajes], llaves: porJson.llaves });
        }
        // Vacío solo si SUNAT lo confirma: contador en 0 y la lista respondió bien
        if (vacio) return salir({ estado: 'VACIO', mensaje: mensajesError, total: 0, origen: 'pantalla', mensajes: [] });
        return salir({ estado: 'SIN_CONFIRMAR', mensaje: 'Entró al buzón pero no pudo leer la lista.', total: pantalla.total, mensajes: [], llaves: porJson.llaves });
    } catch (e) {
        const texto = String(e && e.message || e);
        if (/Timeout \d+ms exceeded/i.test(texto)) {
            return salir({ estado: 'TIMEOUT', mensaje: (d.sistema === 'SUNAFIL' ? 'La página de SUNAFIL' : 'La página de SUNAT') + ' no cargó a tiempo desde el servidor.', mensajes: [] });
        }
        return salir({ estado: 'ERROR', mensaje: texto.split('\n')[0].slice(0, 250), mensajes: [] });
    } finally {
        await cerrarSesion(page).catch(() => {});
        await navegador.close().catch(() => {});
    }
}

main().catch(e => salir({ estado: 'ERROR', mensaje: String(e && e.message || e).slice(0, 250), mensajes: [] }));
