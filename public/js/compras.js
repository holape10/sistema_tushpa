// Registro y edición de compras. Los cálculos aquí son solo para ver; el servidor recalcula todo al guardar.
document.addEventListener('alpine:init', () => {
    const CFG = window.COMPRA;
    const F = Number(CFG.factorIgv) || 1.18;
    const r2 = n => Math.round((Number(n) || 0) * 100) / 100;
    const r4 = n => Math.round((Number(n) || 0) * 10000) / 10000;

    Alpine.data('compraForm', () => ({
        cfg: CFG,
        doc: {},
        prov: { tdicod: '6', num: '', nom: '', dir: '' },
        items: [],
        conLote: false,
        actualizarCosto: true,
        enTransito: false,
        guardando: false,
        _key: 1,

        busqueda: '', resultados: [], resultadosAbiertos: false, resultadoActivo: 0, buscando: false, _ctrl: null,
        buscandoProv: false, sugerencias: [], sugActiva: 0, msgProv: { texto: '', ok: true }, _ultimoProv: '',
        avisos: [],
        elegir: null, // producto con presentaciones esperando que se elija cómo se compra
        elegirActivo: 0, // fila marcada en el modal (flechas arriba/abajo + Enter, como en la caja)

        iniciar() {
            const c = CFG.compra;
            const contado = CFG.estadopagos.find(e => e.cre_dia_tip === 'CONTADO') || CFG.estadopagos[0];
            this.doc = c ? {
                tdocod: c.tdocod, serie: c.serie, numero: c.numero, fecEmi: c.fecEmi, fecVen: c.fecVen, fecIng: c.fecIng || c.fecEmi,
                estadopago: c.estadopago, moneda: c.moneda || 'PEN', tip_cam: c.tip_cam, id_almacen: c.id_almacen, observaciones: c.observaciones || '',
            } : {
                tdocod: '01', serie: '', numero: '', fecEmi: CFG.hoy, fecVen: CFG.hoy, fecIng: CFG.hoy,
                estadopago: contado?.cre_dia_id, moneda: 'PEN', tip_cam: null, id_almacen: CFG.almacenes[0]?.id_almacen, observaciones: '',
            };
            // Compra que viene de una orden aprobada: proveedor, moneda, almacén y productos ya llenos
            const o = !c && CFG.desdeOrden;
            if (o) {
                this.doc.moneda = o.moneda || 'PEN';
                if (o.tdocod) this.doc.tdocod = o.tdocod;
                // Leído de la foto, el PDF o el XML del comprobante: serie, número, fecha y las líneas que no se reconocieron
                if (o.serie) this.doc.serie = o.serie;
                if (o.numero) this.doc.numero = o.numero;
                if (o.fecha) { this.doc.fecEmi = o.fecha; this.doc.fecIng = o.fecha; this.doc.fecVen = o.fecha; }
                this.pendientes = (o.pendientes || []).map((x, i) => ({ ...x, key: 'p' + i }));
                this.avisosLectura = o.avisos || [];
                this.totalLeido = o.total_leido || 0;
                this.doc.tip_cam = o.tip_cam;
                if (o.id_almacen) this.doc.id_almacen = o.id_almacen;
                this.doc.observaciones = o.observaciones || '';
                this.prov = { ...o.proveedor };
                this._ultimoProv = o.proveedor.num;
                this.items = o.items.map(i => ({ ...i, key: this._key++, flash: false }));
            }
            if (c) {
                this.prov = { ...c.proveedor };
                this._ultimoProv = c.proveedor.num;
                this.items = c.items.map(i => ({ ...i, key: this._key++, flash: false }));
                this.conLote = c.items.some(i => i.lote || i.vencimiento || i.control_lote);
            }
            this.$nextTick(() => (c || o ? this.$refs.serie || this.$refs.buscador : this.$refs.provNum)?.focus());
        },

        get soloLectura() { return !!CFG.compra && CFG.compra.estado !== 'Registrado'; },
        get titulo() {
            return CFG.compra ? `Compra ${CFG.compra.serie}-${CFG.compra.numero}` + (this.soloLectura ? ' (anulada)' : '') : 'Nueva compra';
        },
        get esContado() {
            const e = CFG.estadopagos.find(x => x.cre_dia_id == this.doc.estadopago);
            return !e || e.cre_dia_tip === 'CONTADO';
        },

        // ---------- Cálculos por línea (costo = costo unitario con IGV) ----------
        gravado(it) { return it.tip_igv === '10'; },
        total(it) { return r2(it.cantidad * it.costo); },
        subtotal(it) { return this.gravado(it) ? r2(this.total(it) / F) : this.total(it); },
        valUni(it) { return this.gravado(it) ? r4(it.costo / F) : r4(it.costo); },
        fleteUnd(it) { return it.cantidad > 0 ? r4((Number(it.flete) || 0) / it.cantidad) : 0; },
        // Tipo de cambio SUNAT (venta) de la fecha de emisión, como pide SUNAT para compras en dólares
        buscandoTc: false, tcInfo: '',
        async consultarTipoCambio() {
            this.buscandoTc = true; this.tcInfo = '';
            try {
                const d = await (await fetch(`${CFG.rutas.tipoCambio}?moneda=USD&fecha=${encodeURIComponent(this.doc.fecEmi)}`, { headers: { Accept: 'application/json' } })).json();
                if (d.ok) { this.doc.tip_cam = d.venta; this.tcInfo = `SUNAT ${d.fecha_sunat || d.fecha}: compra ${d.compra} · venta ${d.venta}`; }
                else this.aviso(d.mensaje || 'No se pudo consultar el tipo de cambio.', 'error');
            } catch (e) { this.aviso('No se pudo consultar el tipo de cambio.', 'error'); } finally { this.buscandoTc = false; }
        },
        costoFinal(it) { return r4((Number(it.costo) + this.fleteUnd(it)) * (this.doc.moneda === 'USD' ? (Number(this.doc.tip_cam) || 0) : 1)); },
        setValUni(it, v) { v = Math.max(0, parseFloat(v) || 0); it.costo = r4(this.gravado(it) ? v * F : v); },
        setTotal(it, v) { v = Math.max(0, parseFloat(v) || 0); if (it.cantidad > 0) it.costo = r4(v / it.cantidad); },
        setSubtotal(it, v) { v = Math.max(0, parseFloat(v) || 0); if (it.cantidad > 0) it.costo = r4((this.gravado(it) ? v * F : v) / it.cantidad); },

        get totales() {
            const t = { grav: 0, exo: 0, inaf: 0, igv: 0, total: 0 };
            for (const it of this.items) {
                const sub = this.subtotal(it), tot = this.total(it);
                if (it.tip_igv === '10') t.grav += sub; else if (it.tip_igv === '20') t.exo += sub; else t.inaf += sub;
                t.igv += tot - sub;
                t.total += tot;
            }
            for (const k in t) t[k] = r2(t[k]);
            return t;
        },

        num(n) { return String(r2(n)); },
        /** ¿Este producto se compra solo por sus presentaciones? (sucursal con «Vender solo por presentaciones») */
        soloPresentaciones(p) {
            return !!CFG.soloPresentaciones && (p.presentaciones || []).length > 0;
        },
        /** Opciones del modal: la unidad base (null) y las presentaciones, igual que en la caja */
        opcionesElegir() {
            if (!this.elegir) return [];
            return [...(this.soloPresentaciones(this.elegir) ? [] : [null]), ...this.elegir.presentaciones];
        },
        /** Con «Vender solo por presentaciones», lo que se compra según su unidad de medida: «Docena x12» (factor 1: «Paquete») */
        unidadPresentacion(pr, p) {
            if (!CFG.soloPresentaciones) return pr.nombre + ' x' + this.num(pr.factor) + ' ' + (p?.unidad || '');
            const um = pr.unidad || pr.nombre;
            return Number(pr.factor) === 1 ? um : um + ' x' + this.num(pr.factor);
        },
        num2(n) { return (Number(n) || 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
        fmt4(n) { return String(r4(n)); },
        enfocar(id) { this.$nextTick(() => { const el = document.getElementById(id); el?.focus(); el?.select?.(); }); },

        cambioPago() {
            const e = CFG.estadopagos.find(x => x.cre_dia_id == this.doc.estadopago);
            if (e && e.cre_dia_tip !== 'CONTADO') {
                const f = new Date(this.doc.fecEmi + 'T00:00:00');
                f.setDate(f.getDate() + (parseInt(e.cre_dia_fac) || 30));
                this.doc.fecVen = f.toISOString().slice(0, 10);
            }
        },

        // ---------- Productos ----------
        async buscar() {
            const q = this.busqueda.trim();
            if (q.length < 2) { this.resultados = []; this.resultadosAbiertos = false; return []; }
            this._ctrl?.abort();
            this._ctrl = new AbortController();
            this.buscando = true;
            try {
                const r = await fetch(`${CFG.rutas.productos}?q=${encodeURIComponent(q)}&almacen=${this.doc.id_almacen}`, { headers: { Accept: 'application/json' }, signal: this._ctrl.signal });
                const data = await r.json();
                if (this.busqueda.trim() !== q) return [];
                this.resultados = data; this.resultadoActivo = 0; this.resultadosAbiertos = true;
                return data;
            } catch (e) { return []; } finally { this.buscando = false; }
        },

        async enterBuscador() {
            const q = this.busqueda.trim();
            if (!q) return;
            if (!/\s/.test(q)) {
                try {
                    const r = await fetch(`${CFG.rutas.productos}?codigo=${encodeURIComponent(q)}&almacen=${this.doc.id_almacen}`, { headers: { Accept: 'application/json' } });
                    const exacto = (await r.json())[0];
                    if (exacto) { this.agregar(exacto, exacto.presentacion ? (exacto.presentaciones.find(x => x.id === exacto.presentacion) || null) : (this.soloPresentaciones(exacto) ? undefined : null), true); return; }
                } catch (e) { /* sigue con la búsqueda por nombre */ }
            }
            const lista = this.resultadosAbiertos && this.resultados.length ? this.resultados : await this.buscar();
            if (lista.length) this.agregar(lista[this.resultadoActivo] || lista[0]);
            else this.aviso(`“${q}” no pertenece a ningún producto que maneje stock`, 'error');
        },

        moverResultado(p) {
            if (!this.resultados.length) return;
            this.resultadosAbiertos = true;
            this.resultadoActivo = Math.min(Math.max(this.resultadoActivo + p, 0), this.resultados.length - 1);
        },

        /**
         * @param pres undefined = si tiene presentaciones se pregunta con el modal; null = unidad base; objeto = esa presentación
         * @param directo true = lector de barras: suma 1 sin preguntar; false = se pide cantidad y costo en el modal
         */
        agregar(p, pres, directo = false, cantidad = 1, costoElegido = null) {
            if (pres === undefined) {
                // Sucursal que vende solo por presentaciones: tampoco se compra por la unidad base (con una sola, entra directo)
                if (this.soloPresentaciones(p) && p.presentaciones.length === 1) {
                    pres = p.presentaciones[0];
                } else if ((p.presentaciones || []).length) {
                    this.elegir = p;
                    this.elegirActivo = 0;
                    this.$refs.buscador.blur();
                    this.busqueda = ''; this.resultados = []; this.resultadosAbiertos = false;
                    return;
                }
                pres = null;
            }
            this.elegir = null;
            if (!directo && !p.control_serie) { this.abrirPedir(p, pres); return; }
            const confirmado = costoElegido !== null;
            // Con lote, el mismo producto puede venir en varias líneas; sin lote se suma a la existente
            // Farmacia: los productos con control de lote abren las columnas de lote y vencimiento
            if (p.control_lote) this.conLote = true;
            let it = this.conLote || p.control_serie ? null : this.items.find(x => x.id === p.id && (x.presentacion || null) === (pres?.id ?? null));
            if (it) {
                it.cantidad = r2(it.cantidad + cantidad);
                if (confirmado) it.costo = r4(costoElegido);
            } else {
                // El costo sugerido de una presentación es el costo unitario x factor
                this.items.push({ key: this._key++, id: p.id, codigo: p.codigo, nombre: p.nombre, tip_igv: CFG.tipIgvPred,
                    presentacion: pres?.id ?? null, factor: pres?.factor ?? 1,
                    presentacion_nombre: pres ? this.unidadPresentacion(pres, p) : null,
                    cantidad: r2(cantidad), costo: confirmado ? r4(costoElegido) : this.costoSugerido(p, pres), flete: 0, lote: '', vencimiento: '', control_lote: !!p.control_lote,
                    control_serie: !!p.control_serie, series: '', flash: false, venta: Number(p.venta) || 0 });
                it = this.items[this.items.length - 1];
            }
            it.flash = true;
            setTimeout(() => { it.flash = false; }, 600);
            this.busqueda = ''; this.resultados = []; this.resultadosAbiertos = false;
            if (it.control_serie) this.enfocar('series-' + it.key);
            else this.$refs.buscador.focus();
        },

        // ---------- Líneas del comprobante leído que no se reconocieron: se buscan o se crean ----------
        pendientes: [], avisosLectura: [], totalLeido: 0, pendienteActivo: null, aprendidos: [],
        buscarPendiente(i) {
            this.pendienteActivo = i;
            this.busqueda = this.pendientes[i].descripcion.split(/\s+/).slice(0, 3).join(' ');
            this.buscar();
            this.$refs.buscador.focus();
        },
        crearPendiente(i) {
            this.pendienteActivo = i;
            this.busqueda = this.pendientes[i].descripcion;
            this.abrirNuevo();
            if (this.nuevo) this.nuevo.costo = this.pendientes[i].costo;
        },
        quitarPendiente(i) { this.pendientes.splice(i, 1); this.pendienteActivo = null; },

        // ---------- Modal: producto nuevo (se crea aquí y pasa a la compra sin perder lo avanzado) ----------
        nuevo: null,
        abrirNuevo() {
            this.nuevo = { pronom: (this.busqueda || '').toUpperCase(), promocion: String(CFG.tipoNuevo), umecod: 'NIU', cat_id: '', codigo_barra: '',
                           costo: '', propun: '', error: '', guardando: false };
            // Si lo buscado es un código de barras, va a ese campo
            if (/^\d{6,}$/.test(this.nuevo.pronom)) { this.nuevo.codigo_barra = this.nuevo.pronom; this.nuevo.pronom = ''; }
            this.resultadosAbiertos = false;
            this.enfocar('nuevo-nombre');
        },
        cerrarNuevo() {
            this.nuevo = null;
            this.$nextTick(() => this.$refs.buscador.focus());
        },
        async guardarNuevo() {
            if (!this.nuevo || this.nuevo.guardando) return;
            this.nuevo.guardando = true; this.nuevo.error = '';
            try {
                const { error, guardando, ...datos } = this.nuevo;
                const r = await fetch(CFG.rutas.productoNuevo, { method: 'POST', body: JSON.stringify(datos),
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CFG.csrf } });
                const d = await r.json();
                if (!r.ok) {
                    this.nuevo.error = d.message || Object.values(d.errors || {}).flat()[0] || 'No se pudo crear el producto.';
                    return;
                }
                this.nuevo = null;
                this.aviso('Producto ' + d.nombre + ' creado');
                this.abrirPedir(d, null);
            } catch (e) {
                this.nuevo.error = 'No se pudo crear el producto. Revisa tu conexión.';
            } finally { if (this.nuevo) this.nuevo.guardando = false; }
        },

        // ---------- Modal: cantidad y costo antes de pasar al detalle ----------
        pedir: null,
        /** Costo de la presentación si lo tiene; si no, el costo unitario x factor */
        costoSugerido(p, pres) {
            return pres && Number(pres.costo) > 0 ? r4(pres.costo) : r4(p.costo * (pres?.factor ?? 1));
        },
        abrirPedir(p, pres) {
            const pend = this.pendienteActivo !== null ? this.pendientes[this.pendienteActivo] : null;
            this.pedir = { p, pres, cantidad: pend ? pend.cantidad : 1, costo: pend ? r4(pend.costo) : this.costoSugerido(p, pres),
                           detalle: pres ? pres.nombre + ' x' + this.num(pres.factor) + ' ' + (p.unidad || '') : (p.unidad || 'Unidad') };
            this.busqueda = ''; this.resultados = []; this.resultadosAbiertos = false;
            this.enfocar('pedir-cantidad');
        },
        confirmarPedir() {
            if (!this.pedir) return;
            const cantidad = r2(this.pedir.cantidad), costo = r4(this.pedir.costo);
            if (!(cantidad > 0)) { this.aviso('Escribe una cantidad mayor a 0', 'error'); this.enfocar('pedir-cantidad'); return; }
            if (!(costo >= 0)) { this.aviso('Escribe un costo válido', 'error'); this.enfocar('pedir-costo'); return; }
            const { p, pres } = this.pedir;
            this.pedir = null;
            this.agregar(p, pres, true, cantidad, costo);
            // Era una línea del comprobante: queda resuelta y el sistema aprende qué producto es para la próxima vez
            if (this.pendienteActivo !== null) {
                this.aprendidos.push({ descripcion: this.pendientes[this.pendienteActivo].descripcion, id: p.id });
                this.pendientes.splice(this.pendienteActivo, 1);
                this.pendienteActivo = null;
            }
        },
        cerrarPedir() {
            this.pedir = null;
            this.pendienteActivo = null;
            this.$nextTick(() => this.$refs.buscador.focus());
        },

        /** Series escritas o escaneadas (una por línea); la cantidad es la cantidad de series */
        seriesDe(it) {
            return String(it.series || '').split(/[\r\n,;]+/).map(s => s.trim().toUpperCase()).filter(Boolean);
        },
        contarSeries(it) {
            const n = this.seriesDe(it).length;
            if (n > 0) it.cantidad = r2(n / (it.factor || 1));
        },

        // ---------- Proveedor ----------
        autoBuscarProv() {
            const v = this.prov.num.trim();
            if (/^\d{11}$/.test(v)) { this.prov.tdicod = '6'; if (v !== this._ultimoProv) this.buscarProv(); }
            else if (/^\d{8}$/.test(v)) this.prov.tdicod = '1';
        },

        async buscarProv() {
            const doc = this.prov.num.trim();
            if (!doc || this.buscandoProv) return;
            this._ultimoProv = doc;
            this.buscandoProv = true;
            this.msgProv = { texto: doc.length === 11 ? 'Buscando RUC…' : 'Buscando…', ok: true };
            try {
                const d = await (await fetch(`${CFG.rutas.proveedor}/${encodeURIComponent(doc)}`, { headers: { Accept: 'application/json' } })).json();
                if (d.error) { this.msgProv = { texto: d.error, ok: false }; return; }
                this.prov.nom = d.nom; this.prov.dir = d.dir && d.dir !== '--' ? d.dir : '';
                if (d.tdicod) this.prov.tdicod = d.tdicod;
                this.msgProv = { texto: '✔ Proveedor encontrado', ok: true };
            } catch (e) {
                this.msgProv = { texto: 'No se pudo consultar. Escribe los datos.', ok: false };
            } finally { this.buscandoProv = false; }
        },

        async sugerirProv() {
            const q = this.prov.nom.trim();
            if (q.length < 2) { this.sugerencias = []; return; }
            try {
                this.sugerencias = await (await fetch(`${CFG.rutas.proveedores}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } })).json();
                this.sugActiva = 0;
            } catch (e) { this.sugerencias = []; }
        },

        usarProv(p) {
            this.prov = { tdicod: p.tdicod || (String(p.num).length === 11 ? '6' : '1'), num: p.num, nom: p.nom, dir: p.dir && p.dir !== '--' ? p.dir : '' };
            this._ultimoProv = p.num;
            this.sugerencias = [];
            this.msgProv = { texto: '✔ Proveedor seleccionado', ok: true };
        },

        // ---------- Guardar ----------
        validar() {
            if (!this.doc.serie.trim() || !String(this.doc.numero).trim()) return 'Completa la serie y el número del documento.';
            if (!/^\d+$/.test(String(this.doc.numero).trim())) return 'El número del documento solo lleva dígitos.';
            if (!this.prov.num.trim() || !this.prov.nom.trim()) return 'Completa el documento y el nombre del proveedor.';
            if (this.doc.moneda === 'USD' && !(this.doc.tip_cam > 0)) return 'Ingresa el tipo de cambio.';
            if (!this.items.length) return 'Agrega al menos un producto.';
            if (this.items.some(it => !(it.cantidad > 0))) return 'Todas las cantidades deben ser mayores a 0.';
            const conSerie = this.items.find(it => it.control_serie && this.seriesDe(it).length !== Math.round(it.cantidad * (it.factor || 1)));
            if (conSerie) return `${conSerie.nombre}: escribe o escanea una serie por cada unidad (${Math.round(conSerie.cantidad * (conSerie.factor || 1))}).`;
            const repetida = this.items.find(it => it.control_serie && new Set(this.seriesDe(it)).size !== this.seriesDe(it).length);
            if (repetida) return `${repetida.nombre}: hay una serie repetida.`;
            if (this.items.some(it => !(it.costo >= 0))) return 'Revisa los costos.';
            if (!this.esContado && this.doc.fecVen < this.doc.fecEmi) return 'El vencimiento no puede ser antes de la emisión.';
            const sinLote = this.items.find(it => it.control_lote && (!String(it.lote || '').trim() || !it.vencimiento));
            if (sinLote) return `Ingresa el lote y la fecha de vencimiento de ${sinLote.nombre}.`;
            const vencido = this.conLote && this.items.find(it => it.vencimiento && it.vencimiento < this.doc.fecIng);
            if (vencido) return `El lote de ${vencido.nombre} ya está vencido (${vencido.vencimiento}).`;
            return null;
        },

        async guardar() {
            if (this.guardando || this.soloLectura) return;
            const error = this.validar();
            if (error) { this.aviso(error, 'error'); return; }
            if (this.pendientes.length && !confirm(`Quedan ${this.pendientes.length} línea(s) del comprobante sin pasar a la compra. ¿Guardar igual?`)) return;
            if (this.items.some(it => !(it.costo > 0)) && !confirm('Hay productos con costo 0 (por ejemplo, bonificaciones). ¿Guardar igual?')) return;
            // Costo absurdo (por ejemplo, un código de barras escrito en el precio): malogra el kardex
            const raros = this.items.filter(it => it.venta > 0 && it.costo / (it.factor || 1) >= 100 && it.costo / (it.factor || 1) > it.venta * 20);
            if (raros.length && !confirm('Revisa el costo de:\n' + raros.map(it => `• ${it.nombre}: costo ${this.num(it.costo)}, se vende a ${this.num(it.venta)}`).join('\n')
                + '\n\n¿Seguro que el costo está bien?')) return;

            const body = {
                ...this.doc,
                numero: String(this.doc.numero).trim(),
                serie: this.doc.serie.trim().toUpperCase(),
                fecVen: this.esContado ? null : this.doc.fecVen,
                prov_tdicod: this.prov.tdicod, prov_num: this.prov.num.trim(), prov_nom: this.prov.nom.trim(), prov_dir: this.prov.dir.trim(),
                actualizar_costo: this.actualizarCosto,
                en_transito: !CFG.compra && this.enTransito,
                orden_id: CFG.desdeOrden && CFG.desdeOrden.tipo !== 'requerimiento' ? CFG.desdeOrden.id : null,
                requerimiento_id: CFG.desdeOrden && CFG.desdeOrden.tipo === 'requerimiento' ? CFG.desdeOrden.id : null,
                aprendidos: this.aprendidos,
                items: this.items.map(it => ({
                    id: it.id, presentacion: it.presentacion || null, tip_igv: it.tip_igv, cantidad: it.cantidad, costo: it.costo, flete: Number(it.flete) || 0,
                    lote: this.conLote ? it.lote : null, vencimiento: this.conLote ? (it.vencimiento || null) : null,
                    ...(it.control_serie ? { series: this.seriesDe(it).join('\n') } : {}),
                })),
            };

            this.guardando = true;
            try {
                const r = await fetch(CFG.rutas.guardar, {
                    method: CFG.rutas.metodo,
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': CFG.csrf },
                    body: JSON.stringify(body),
                });
                if (r.status === 419) { this.aviso('La sesión expiró. Recarga la página.', 'error'); return; }
                const d = await r.json();
                if (r.status === 422) { this.aviso(Object.values(d.errors)[0][0], 'error'); return; }
                if (d.estado !== 'success') { this.aviso(d.mensaje || 'No se pudo guardar.', 'error'); return; }
                window.location.href = d.redirect;
            } catch (e) {
                this.aviso('Error de conexión con el servidor.', 'error');
            } finally {
                this.guardando = false;
            }
        },

        teclaGlobal(e) {
            if (this.elegir) {
                const ops = this.opcionesElegir();
                if (e.key === 'Escape') { e.preventDefault(); this.elegir = null; }
                else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    this.elegirActivo = Math.min(Math.max(this.elegirActivo + (e.key === 'ArrowDown' ? 1 : -1), 0), ops.length - 1);
                } else if (e.key === 'Enter') {
                    // El mismo Enter del buscador que abrió el modal llega aquí: ese no elige
                    if (e.target === this.$refs.buscador) return;
                    e.preventDefault();
                    this.agregar(this.elegir, ops[this.elegirActivo] ?? null);
                } else if (/^[1-9]$/.test(e.key)) {
                    if (Number(e.key) <= ops.length) { e.preventDefault(); this.agregar(this.elegir, ops[Number(e.key) - 1]); }
                }
                return;
            }
            if (this.pedir) {
                if (e.key === 'Escape') { e.preventDefault(); this.cerrarPedir(); }
                return;
            }
            if (e.key === 'F2') { e.preventDefault(); this.$refs.buscador.focus(); }
            if (e.key === 'F9') { e.preventDefault(); this.guardar(); }
        },

        aviso(texto, tipo = 'info') {
            const id = Date.now() + Math.random();
            this.avisos.push({ id, texto, tipo });
            setTimeout(() => { this.avisos = this.avisos.filter(a => a.id !== id); }, tipo === 'error' ? 4500 : 2500);
        },
    }));
});
