{{-- Lo que hace cada fila del .dbf: guardar al momento, ver si cuadra y si el IGV está en su casilla. Variables: $libro, $periodo --}}
<script>
    const SIRE_DBF = { libro: @json($libro), periodo: @json($periodo), url: @json(route('sire.dbf.guardar')), cuenta: @json(route('sire.detalle.cuenta')),
        centro: @json(route('sire.detalle.centro')), conCentro: @json(\App\Support\Contabilidad\CuentasCompras::activo() ? \App\Support\Contabilidad\CuentasCompras::CON_CENTRO : []) };
    /** Cuentas de gasto 62, 63, 64, 65, 67 y 68: llevan centro de costo */
    const requiereCC = c => SIRE_DBF.conCentro.includes(String(c || '').trim().slice(0, 2));
    const solesDbf = n => 'S/ ' + (Number(n) || 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    /** Selects con data-corto (centro de costo): abiertos muestran el nombre; cerrados, solo el código */
    (function () {
        const texto = (sel, campo) => [...sel.options].forEach(o => { if (o.dataset[campo]) o.textContent = o.dataset[campo]; });
        const esCorto = e => e.target instanceof HTMLSelectElement && 'corto' in e.target.dataset;
        ['mousedown', 'focusin', 'keydown'].forEach(ev => document.addEventListener(ev, e => { if (esCorto(e)) texto(e.target, 'largo'); }, true));
        ['change', 'focusout'].forEach(ev => document.addEventListener(ev, e => { if (esCorto(e)) texto(e.target, 'corto'); }, true));
    })();

    /**
     * Ayuda de cuentas: al escribir números muestra solo las cuentas que EMPIEZAN con ellos (61 → 61, 611, 6111…); con
     * letras busca por el nombre. Reemplaza la lista del navegador, que buscaba el texto en cualquier parte de la cuenta.
     */
    (function () {
        const iniciar = () => {
            const lista = document.getElementById('plan_cuentas');
            if (!lista) return;
            const plan = [...lista.options].map(o => ({ n: o.value, nombre: o.textContent.split('·').slice(1).join('·').trim() }));
            document.querySelectorAll('input[list="plan_cuentas"]').forEach(i => { i.removeAttribute('list'); i.dataset.cuentas = '1'; i.autocomplete = 'off'; });

            const caja = document.createElement('div');
            caja.className = 'fixed z-[60] max-h-72 overflow-y-auto rounded-xl bg-white shadow-xl ring-1 ring-slate-200 text-sm hidden';
            caja.addEventListener('mousedown', e => e.preventDefault());   // que el campo no pierda el foco al elegir
            document.body.appendChild(caja);
            let campo = null, opciones = [], activo = -1, eligiendo = false;

            const cerrar = () => { caja.classList.add('hidden'); campo = null; activo = -1; };
            const ubicar = () => {
                if (!campo) return;
                const r = campo.getBoundingClientRect();
                const abajo = window.innerHeight - r.bottom > 300 || r.top < 300;
                caja.style.left = Math.min(r.left, window.innerWidth - 340) + 'px';
                caja.style.minWidth = Math.max(r.width, 320) + 'px';
                caja.style.top = abajo ? (r.bottom + 4) + 'px' : '';
                caja.style.bottom = abajo ? '' : (window.innerHeight - r.top + 4) + 'px';
            };
            const marcar = () => [...caja.children].forEach((b, i) => b.classList.toggle('bg-indigo-50', i === activo));
            const elegir = p => {
                const input = campo;
                cerrar();
                input.value = p.n;
                // Avisa a la pantalla (guarda) sin volver a abrir la lista
                eligiendo = true;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.dispatchEvent(new Event('change', { bubbles: true }));
                eligiendo = false;
            };
            const mostrar = input => {
                const q = input.value.trim().toUpperCase();
                opciones = !q ? [] : (/^\d/.test(q) ? plan.filter(p => p.n.startsWith(q)) : plan.filter(p => p.nombre.toUpperCase().includes(q))).slice(0, 80);
                if (!opciones.length) { cerrar(); return; }
                campo = input;
                activo = -1;
                caja.replaceChildren(...opciones.map(p => {
                    const b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'block w-full text-left px-3 py-1.5 hover:bg-indigo-50';
                    const n = document.createElement('b');
                    n.className = 'font-mono text-slate-800';
                    n.textContent = p.n;
                    const t = document.createElement('span');
                    t.className = 'ml-2 text-slate-500';
                    t.textContent = p.nombre;
                    b.append(n, t);
                    b.addEventListener('click', () => elegir(p));
                    return b;
                }));
                caja.classList.remove('hidden');
                ubicar();
            };

            document.addEventListener('input', e => { if (e.target.dataset?.cuentas && !eligiendo) mostrar(e.target); });
            document.addEventListener('focusin', e => { if (e.target.dataset?.cuentas && e.target.value.trim()) mostrar(e.target); });
            document.addEventListener('focusout', e => { if (e.target === campo) setTimeout(() => { if (document.activeElement !== campo) cerrar(); }, 100); });
            document.addEventListener('keydown', e => {
                if (!campo || e.target !== campo || caja.classList.contains('hidden')) return;
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    activo = (activo + (e.key === 'ArrowDown' ? 1 : -1) + opciones.length) % opciones.length;
                    marcar();
                    caja.children[activo]?.scrollIntoView({ block: 'nearest' });
                } else if (e.key === 'Enter' && activo >= 0) {
                    e.preventDefault();
                    elegir(opciones[activo]);
                } else if (e.key === 'Escape') {
                    cerrar();
                }
            });
            window.addEventListener('scroll', ubicar, true);
            window.addEventListener('resize', ubicar);
        };
        document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', iniciar) : iniciar();
    })();

    /** Igual que SireDbf::revisarIgv: cada IGV va del 10 % al 18 % de su base (si no, está en otra casilla) */
    function igvAlertaDbf(m) {
        const pares = SIRE_DBF.libro === 'ventas' ? [['gravada', 'igv', 'IGV', 'Gravada']]
            : [['base_dg', 'igv_dg', 'IGV 1', 'B.I. gravadas'], ['base_dgng', 'igv_dgng', 'IGV 2', 'B.I. grav. y no grav.'], ['base_dng', 'igv_dng', 'IGV 3', 'B.I. no gravadas']];
        const dos = n => (Number(n) || 0).toFixed(2);
        for (const [kb, ki, nIgv, nBase] of pares) {
            const base = Math.round((Number(m[kb]) || 0) * 100) / 100, igv = Math.round((Number(m[ki]) || 0) * 100) / 100;
            if (!base && !igv) continue;
            if (!base) return `${nIgv} tiene monto pero su base (${nBase}) está en 0: el IGV va al lado de su base.`;
            if (!igv) return `${nBase} tiene monto pero su ${nIgv} está en 0. Si no lleva IGV, va en «No gravado».`;
            const tol = Math.max(0.10, Math.abs(base) * 0.005);
            if ((igv > 0) !== (base > 0) || Math.abs(igv) < Math.abs(base) * 0.10 - tol || Math.abs(igv) > Math.abs(base) * 0.18 + tol) {
                return `${nIgv} (${dos(igv)}) no corresponde a su base ${nBase} (${dos(base)}; al 18 % sería ${dos(base * 0.18)}). Revisa que cada monto esté en su casilla.`;
            }
        }
        return null;
    }

    function sireDbf(totales) {
        return {
            totales, filtro: 'todos', busca: '', tipoDoc: '', soles: solesDbf,
            visible(f) {
                // Buscador: número (con o sin ceros), serie-número, RUC o nombre
                const q = this.busca.trim().toLowerCase().replace(/^0+(?=\d)/, '');
                if (this.tipoDoc && f.tipo !== this.tipoDoc) return false;
                if (q && !q.split(/\s+/).every(p => f.buscar.includes(p))) return false;
                return this.filtro === 'todos' || (this.filtro === 'descuadre' && !f.excluido && (Math.abs(f.diferencia) >= 0.01 || f.alerta))
                    || (this.filtro === 'excluidos' && f.excluido) || (this.filtro === 'sinxml' && !f.xml) || (this.filtro === 'sincuenta' && f.sinCuenta > 0)
                    || (this.filtro === 'dolares' && f.moneda === 'USD') || (this.filtro === 'xml' && Math.abs(f.xml_dif || 0) >= 0.01);
            },
        };
    }

    function filaDbf(fila) {
        return {
            fila, detalle: false, verAsiento: false, guardando: false, soles: solesDbf, requiereCC,
            /** Un monto con sus 2 decimales (47 → 47.00) */
            dos(n) { return (Math.round((Number(n) || 0) * 100) / 100).toFixed(2); },
            /** 08 y 09 (y sin elegir = 08) son efectivo: no llevan N° de operación */
            efectivo(medio) { return !medio || ['08', '09'].includes(medio); },
            /** Cta. cargo: si ya no es de gasto (62–68), su centro de costo se quita (el campo queda bloqueado) */
            cambiarCargo() {
                if (this.fila.ctacargo.trim()) this.fila.sinCuenta = 0;
                const cambios = { ctacargo: this.fila.ctacargo };
                if (!requiereCC(this.fila.ctacargo) && this.fila.ccosto) {
                    this.fila.ccosto = '';
                    cambios.ccosto = '';
                }
                this.guardar(cambios);
            },
            faltaOperacion() { return this.fila.fpago === '01' && !this.efectivo(this.fila.mpago) && !String(this.fila.ncheque || '').trim(); },
            /** Centro de costo de una o varias líneas del XML */
            async centroLinea(lineas, centro) {
                try {
                    const r = await fetch(SIRE_DBF.centro, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) },
                        body: JSON.stringify({ lineas, centro }),
                    });
                    if (!r.ok) tushpaAviso('No se pudo guardar el centro de costo.', false);
                } catch (e) {
                    tushpaAviso('Se cortó la conexión: el centro de costo no se guardó.', false);
                }
            },
            async guardar(cambios) {
                this.guardando = true;
                try {
                    const r = await fetch(SIRE_DBF.url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) },
                        body: JSON.stringify({ libro: SIRE_DBF.libro, periodo: SIRE_DBF.periodo, clave: this.fila.clave, ...cambios }),
                    });
                    const d = await r.json();
                    if (!r.ok) {
                        tushpaAviso(d.message || 'No se pudo guardar.', false);
                        return;
                    }
                    this.fila.diferencia = d.diferencia;
                    this.fila.alerta = d.alerta;
                    this.fila.editado = d.editado;
                    this.fila.xml_dif = d.xml_dif;
                    if (d.asiento) this.fila.asiento = d.asiento;
                    // Al elegir el medio de pago, su cuenta de cancelación se pone sola
                    if (cambios.mpago !== undefined && d.ctacance) this.fila.ctacance = d.ctacance;
                    // En efectivo la fecha de pago es la de emisión (si no se puso otra)
                    if (cambios.mpago !== undefined || cambios.fpago !== undefined) this.fila.fepago = d.fepago || '';
                    this.totales = d.totales;
                } catch (e) {
                    tushpaAviso('Se cortó la conexión: el cambio no se guardó.', false);
                } finally {
                    this.guardando = false;
                }
            },
            /** Al tocar un monto se ve al instante si cuadra y si el IGV está en su casilla; se guarda igual */
            cambiarMontos() {
                const m = this.fila.montos;
                const partes = Object.entries(m).filter(([k]) => k !== 'total').reduce((s, [, v]) => s + (Number(v) || 0), 0);
                this.fila.diferencia = Math.round((m.total - partes) * 100) / 100;
                this.fila.alerta = igvAlertaDbf(m);
                this.guardar({ montos: m });
            },
            async restaurar() {
                await this.guardar({ montos: null });
                location.reload();
            },
            /** Cuenta de una o varias líneas del XML: el sistema la aprende; si la puso también a otras, recarga para mostrarlas */
            async cuentaLinea(lineas, campo, todas = false) {
                const cuenta = campo.value.trim();
                if (!cuenta) return;
                campo.disabled = true;
                try {
                    const r = await fetch(SIRE_DBF.cuenta, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) },
                        body: JSON.stringify({ lineas, cuenta }),
                    });
                    const d = await r.json();
                    if (!r.ok) {
                        tushpaAviso(d.message || 'No se pudo guardar la cuenta.', false);
                        return;
                    }
                    if (todas || d.cambiadas > lineas.length) {
                        location.reload();
                        return;
                    }
                    if (campo.dataset.vacia === '1') {
                        campo.dataset.vacia = '0';
                        this.fila.sinCuenta = Math.max(0, this.fila.sinCuenta - 1);
                    }
                    campo.classList.remove('bg-rose-50');
                    campo.classList.add('bg-emerald-50');
                } catch (e) {
                    tushpaAviso('Se cortó la conexión: la cuenta no se guardó.', false);
                } finally {
                    campo.disabled = false;
                }
            },
        };
    }
</script>
