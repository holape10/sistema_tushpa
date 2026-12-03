// Lee la lista del Buzón SOL de SUNAT de una empresa con un Chrome real (SUNAT corta los navegadores ocultos) y la
// devuelve en JSON por la salida estándar. Lo llama el sistema (App\Support\Sunat\BuzonSol) con una pantalla virtual en el servidor (pantalla.sh).
//
// Entrada (stdin, JSON): { ruc, usuario, clave, login_url?, timeout_ms? }
// Salida (stdout, JSON):  { estado, mensaje, total, origen, mensajes: [{ asunto, fecha, etiqueta }], llaves? }
//   estado: OK | VACIO | CAPTCHA | LOGIN_FALLIDO | SESION_ACTIVA | TIMEOUT | SIN_CONFIRMAR | ERROR
//
// Reglas: solo se LEE la lista (nunca se abre una notificación, así siguen "no leídas"), nunca se dice VACIO sin que
// SUNAT lo confirme, y al terminar se cierra la sesión (SUNAT deja una sola sesión por RUC).
import { chromium } from 'playwright';

const URL_MENU = 'https://e-menu.sunat.gob.pe/cl-ti-itmenu/MenuInternet.htm';
const URL_BUZON = URL_MENU + '?pestana=*&agrupacion=*&exe=buzon';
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
async function abrirNavegador() {
    try {
        return await chromium.launch({ channel: 'chrome', headless: false });
    } catch {
        return await chromium.launch({ headless: false });
    }
}

async function login(page, d, hasta) {
    await page.goto(d.login_url || (URL_MENU + '?pestana=*&agrupacion=*'), { waitUntil: 'domcontentloaded', timeout: 45000 });
    await page.waitForSelector('#txtRuc, #btnPorRuc', { timeout: 45000 });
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
        if (url.includes('e-menu.sunat.gob.pe')) return { estado: 'OK' };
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
        if (!rescate && url.includes('api-seguridad') && url.includes('code=')) {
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
        for (const sel of ['#btnSalir', 'text=Salir']) {
            try {
                const b = frame.locator(sel).first();
                if (await b.isVisible({ timeout: 300 })) { await b.click({ timeout: 3000 }); await pausa(1500); return; }
            } catch { /* sigue con el siguiente */ }
        }
    }
}

async function main() {
    const d = await leerEntrada();
    const hasta = Date.now() + (Number(d.timeout_ms) || 90000);
    const navegador = await abrirNavegador();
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
            await page.goto(d.login_url || (URL_MENU + '?pestana=*&agrupacion=*'), { waitUntil: 'domcontentloaded', timeout: 45000 });
            await page.waitForSelector('#txtRuc, #btnPorRuc', { timeout: 45000 });
            return salir({ estado: 'FORMULARIO_OK', mensaje: 'SUNAT respondió y muestra el formulario de ingreso.', url: page.url().split('?')[0], mensajes: [] });
        }
        const ingreso = await login(page, d, hasta);
        if (ingreso.estado !== 'OK') return salir({ ...ingreso, mensajes: [] });

        if (!page.url().includes('exe=buzon')) await page.goto(URL_BUZON, { waitUntil: 'domcontentloaded', timeout: 45000 });
        let pantalla = { mensajes: [], total: null };
        while (Date.now() < hasta) {
            await pausa(1200);
            pantalla = await leerPantalla(page);
            if (pantalla.mensajes.length || (pantalla.total === 0 && lista.status === 200)) break;
            if (lista.json && desdeJson(lista.json).mensajes.length) break;
        }
        const porJson = lista.json ? desdeJson(lista.json) : { mensajes: [], llaves: [] };
        const mensajes = pantalla.mensajes.length >= porJson.mensajes.length ? pantalla.mensajes : porJson.mensajes;
        const origen = pantalla.mensajes.length >= porJson.mensajes.length ? 'pantalla' : 'json';
        if (mensajes.length) return salir({ estado: 'OK', mensaje: null, total: pantalla.total ?? mensajes.length, origen, mensajes, llaves: porJson.llaves });
        // Vacío solo si SUNAT lo confirma: contador en 0 y la lista respondió bien
        if (pantalla.total === 0 && lista.status === 200) return salir({ estado: 'VACIO', mensaje: null, total: 0, origen: 'pantalla', mensajes: [] });
        return salir({ estado: 'SIN_CONFIRMAR', mensaje: 'Entró al buzón pero no pudo leer la lista.', total: pantalla.total, mensajes: [], llaves: porJson.llaves });
    } catch (e) {
        return salir({ estado: 'ERROR', mensaje: String(e && e.message || e).slice(0, 250), mensajes: [] });
    } finally {
        await cerrarSesion(page).catch(() => {});
        await navegador.close().catch(() => {});
    }
}

main().catch(e => salir({ estado: 'ERROR', mensaje: String(e && e.message || e).slice(0, 250), mensajes: [] }));
