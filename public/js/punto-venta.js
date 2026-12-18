// Punto Venta de escritorio: detalle editable, líneas libres, medios de pago con comisión y lector de barras.
// Componente de Alpine; los datos del servidor llegan en window.PV.
document.addEventListener('alpine:init', () => {
    const CFG = window.PV;
    const PORTADOR = { tdicod: '1', num: '00000000', nom: 'VENTA AL PORTADOR', dir: '' };
    const NOMBRES_COMPROBANTE = { '01': 'Factura', '03': 'Boleta', '13': 'N. Venta' };
    const BASE_BORRADOR = (CFG.farmacia ? 'pv_farmacia_' : 'pv_escritorio_') + CFG.usuario;

    /**
     * Cada ventana tiene su propia venta en curso: con dos ventanas abiertas, una no recupera lo de la otra.
     * La ventana se reconoce al recargar (sessionStorage). Cada ventana abierta avisa que sigue viva; una ventana nueva
     * solo recupera la venta de una ventana que ya se cerró (o se colgó), como antes.
     */
    const VIVA = 3 * 60000; // las pestañas de fondo avisan poco (el navegador las frena)
    const INSTANCIA = Math.random().toString(36).slice(2);
    const borradores = () => Object.keys(localStorage).filter(k => k === BASE_BORRADOR || k.startsWith(BASE_BORRADOR + '_v'));
    const leerBorrador = (k) => { try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (e) { return null; } };
    const enUso = (b) => b && b.instancia && b.instancia !== INSTANCIA && b.vivo && Date.now() - b.vivo < VIVA;
    const CLAVE_BORRADOR = (() => {
        try {
            let id = sessionStorage.getItem('pv_ventana');
            // Pestaña duplicada: trae el mismo código que la original, que sigue abierta
            if (!id || enUso(leerBorrador(BASE_BORRADOR + '_v' + id))) {
                id = Date.now().toString(36) + Math.random().toString(36).slice(2, 6);
                sessionStorage.setItem('pv_ventana', id);
            }
            const clave = BASE_BORRADOR + '_v' + id;
            // Ventana nueva sin venta: recupera la de una ventana que ya se cerró (la más reciente)
            if (!leerBorrador(clave)?.carrito?.length) {
                const huerfana = borradores().filter(k => k !== clave).map(k => ({ k, b: leerBorrador(k) }))
                    .filter(x => x.b?.carrito?.length && !enUso(x.b)).sort((a, z) => (z.b.vivo || 0) - (a.b.vivo || 0))[0];
                if (huerfana) {
                    localStorage.setItem(clave, JSON.stringify(huerfana.b));
                    localStorage.removeItem(huerfana.k);
                }
            }
            return clave;
        } catch (e) {
            return BASE_BORRADOR;
        }
    })();
    const redondear = n => Math.round((Number(n) || 0) * 100) / 100;
    // Cantidades: 3 decimales (gramos), como las guarda el sistema
    const r3 = n => Math.round((Number(n) || 0) * 1000) / 1000;

    // Internet lento: lo ya buscado se guarda 60 s (escribir más letras filtra aquí mismo, sin volver a pedir)
    // y una consulta colgada se corta a los 12 s
    const BUSQUEDAS = new Map(), VIGENCIA = 60000, MAXIMO = 20;
    const normal = t => String(t ?? '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    const traer = (url, opciones = {}, ms = 12000) => {
        const corte = new AbortController(), reloj = setTimeout(() => corte.abort(), ms);
        opciones.signal?.addEventListener('abort', () => corte.abort());
        return fetch(url, { ...opciones, signal: corte.signal }).finally(() => clearTimeout(reloj));
    };
    const vigente = q => { const c = BUSQUEDAS.get(q); return c && Date.now() - c.hora < VIGENCIA ? c.lista : null; };
    // Si una búsqueda más corta trajo menos del máximo, ya tiene todos los resultados: se filtra sin ir al servidor
    const desdeCache = q => {
        for (let n = q.length - 1; n >= 2; n--) {
            const lista = vigente(q.slice(0, n));
            if (lista && lista.length < MAXIMO) {
                const palabras = normal(q).split(/\s+/).filter(Boolean);
                return lista.filter(p => palabras.every(w => normal(p.nombre).includes(w) || normal(p.codigo).startsWith(w) || String(p.codigo_barra ?? '') === w));
            }
        }
        return null;
    };
    const porCodigoLocal = codigo => {
        for (const { lista, hora } of BUSQUEDAS.values()) {
            if (Date.now() - hora >= VIGENCIA) continue;
            const p = lista.find(x => x.codigo === codigo || (x.codigo_barra && x.codigo_barra === codigo));
            if (p) return p;
        }
        return null;
    };

    Alpine.data('puntoVenta', () => ({
        cfg: CFG,
        // Balanza por cable (balanza.js): el peso entra solo en la cantidad de los productos que se venden por kilo
        balanza: { kg: null, estable: false, conectada: false },
        // Punto Venta IA (punto-venta-ia.js): el cajero arma y cobra la venta hablando
        ...(window.PV_IA ? window.PV_IA(CFG) : {}),

        // Búsqueda
        busqueda: '',
        resultados: [],
        resultadosAbiertos: false,
        resultadoActivo: 0,
        buscando: false,
        cantidadPendiente: 1,
        _ctrl: null,

        // Buscar por voz (como en el PV Móvil): "3 inca kola" busca INCA KOLA y, si es uno solo, lo agrega con cantidad 3
        vozDisponible: !!(window.SpeechRecognition || window.webkitSpeechRecognition),
        escuchando: false,
        dictandoLinea: false,
        _teclas: '',
        _horaTecla: 0,

        // Venta
        carrito: [],
        observaciones: '',
        _sigKey: 1,
        tdocod: CFG.tdocodPred,
        estadopago: null,
        fechaEmision: CFG.hoy,
        // Contingencia: se pasa al sistema una factura o boleta hecha en PAPEL (serie numérica, número y fecha impresos)
        contingencia: { activa: false, serie: '0001', numero: '' },
        // Detracción: sola desde S/ 700 (si la empresa lo pidió) hasta que el cajero la marque o la quite
        detr: { tocado: false, usar: false, codigo: (CFG.detraccion && CFG.detraccion.codigo) || '' },
        fecVen: '',
        // Crédito en cuotas: vacío = una sola por el total al vencimiento
        cuotas: [],
        nCuotas: 2,
        diasCuota: 30,
        medios: [],
        // QR de cobro mostrado en grande al cliente (el medio de pago con su QR)
        qrGrande: null,
        nuevoMedio: null,
        nuevoMonto: null,
        paga: null,
        // Descuento a la venta (si la sucursal lo permite): en soles o en %; más del máximo del cajero pide la clave del administrador
        descuento: { tipo: 'S', valor: '', motivo: '', clave: '' },

        // Cliente
        cliente: { ...PORTADOR },
        msgCliente: { texto: '', ok: true },
        buscandoDoc: false,
        _ultimoDoc: '',
        sugerencias: [],
        sugActiva: 0,

        procesando: false,
        _claveVenta: null, // clave de la venta en curso (se repite en los reintentos)
        ultima: null,
        avisos: [],

        // Producto con presentaciones esperando que el cajero elija cómo venderlo (unidad, SACO, CAJA…)
        elegir: null,
        elegirActivo: 0,
        // Producto esperando cantidad y precio antes de ir al detalle
        pedir: null,

        // Proforma abierta (editar o cobrar) y la última guardada
        proformaId: null,
        proformaNumero: '',
        ultimaProforma: null,
        // Pedidos del día: el número que la caja escribe para traer el pedido, y el que se acaba de guardar (Tomar Pedido)
        numeroPedido: '',
        buscandoPedido: false,
        pedidoGuardado: null,
        // Tomar Pedido: el número del pedido que se está cambiando
        pedidoAbierto: null,
        verProforma: false,
        // Separado (apartado): el cliente deja un adelanto y el producto queda reservado hasta que termine de pagar
        separado: null,

        // Venta del Panel de Ventas que se está corrigiendo (aún no enviada a SUNAT)
        edicion: null,

        // Atención de la clínica que se está cobrando (pedido 'Clinica')
        clinicaId: null,
        clinicaNombre: '',

        iniciar() {
            // Precio x Mayor automático: cada cambio del carrito revisa si alguna línea llegó (o bajó de) su cantidad
            // y la lista de precios del cliente (Por mayor / Especial)
            if (window.PrecioMayor) {
                this.$watch('carrito', () => PrecioMayor.aplicar(this.carrito, this.cliente.lista || null));
                this.$watch('cliente.lista', () => PrecioMayor.aplicar(this.carrito, this.cliente.lista || null));
            }
            if (CFG.balanza && window.Balanza?.disponible()) {
                window.addEventListener('balanza', e => this.pesoBalanza(e.detail));
                Balanza.reconectar();
            }
            if (!CFG.comprobantes.some(c => c.tdocod === this.tdocod)) this.tdocod = CFG.comprobantes[0]?.tdocod;
            this.nuevoMedio = CFG.medios[0]?.id ?? null;
            this.reiniciarPago();

            if (CFG.edicion) {
                this.cargarEdicion(CFG.edicion);
            } else if (CFG.clinica) {
                this.cargarClinica(CFG.clinica);
            } else if (CFG.proforma) {
                this.cargarProforma(CFG.proforma);
            } else {
                try {
                    const b = JSON.parse(localStorage.getItem(CLAVE_BORRADOR) || 'null');
                    if (b && Array.isArray(b.carrito) && b.carrito.length) {
                        this.carrito = b.carrito.map(it => ({ factor: 1, presentaciones: [], presentacion: null, ...it, key: this._sigKey++, flash: false }));
                        this.observaciones = b.observaciones || '';
                        this.proformaId = b.proformaId || null;
                        this.proformaNumero = b.proformaNumero || '';
                        this.aviso(this.proformaId ? `Se recuperó la proforma ${this.proformaNumero} en edición` : 'Se recuperó la venta que estaba en curso');
                    }
                } catch (e) { /* sin almacenamiento */ }
            }

            const guardar = () => {
                // La venta que se corrige y la atención de la clínica no reemplazan el borrador de la venta en curso
                if (this.edicion || this.clinicaId) return;
                try {
                    // Sin productos no se guarda nada (no quedan borradores vacíos de cada ventana)
                    if (!this.carrito.length && !this.proformaId) { localStorage.removeItem(CLAVE_BORRADOR); return; }
                    localStorage.setItem(CLAVE_BORRADOR, JSON.stringify({
                        carrito: this.carrito.map(({ flash, key, ...it }) => it), observaciones: this.observaciones,
                        proformaId: this.proformaId, proformaNumero: this.proformaNumero, instancia: INSTANCIA, vivo: Date.now(),
                    }));
                } catch (e) { /* sin almacenamiento */ }
            };
            // Esta ventana sigue abierta: su venta no la toma otra ventana
            setInterval(() => { if (this.carrito.length) guardar(); }, 20000);
            // Al cerrar o recargar se suelta (al recargar la misma ventana la recupera; si se cerró, la toma la próxima)
            window.addEventListener('pagehide', () => {
                const b = leerBorrador(CLAVE_BORRADOR);
                if (b) { try { localStorage.setItem(CLAVE_BORRADOR, JSON.stringify({ ...b, vivo: 0 })); } catch (e) { /* sin almacenamiento */ } }
            });
            this.$watch('carrito', guardar);
            this.$watch('observaciones', guardar);
            this.$watch('proformaId', guardar);
            // La venta recuperada ya es de esta ventana (otra ventana no la toma)
            if (this.carrito.length) guardar();

            this.$nextTick(() => this.enfocarInicio());
        },

        /** Caja que trabaja con pedidos: el cursor empieza en el N° de pedido (F3); si no, en el buscador (F2) */
        enfocarInicio() {
            const pedido = document.getElementById('numero-pedido');
            if (pedido && !this.carrito.length) pedido.focus();
            else this.$refs.buscador.focus();
        },

        // ---------- Totales ----------
        // Suma de las líneas (antes del descuento)
        get bruto() { return redondear(this.carrito.reduce((s, it) => s + this.totalDe(it), 0)); },
        // Descuento a la venta, calculado igual que en el servidor (Descuentos::aplicar)
        get montoDescuento() {
            if (!CFG.descuentos || this.edicion) return 0;
            const v = redondear(Number(this.descuento.valor) || 0);
            if (v <= 0) return 0;
            return this.descuento.tipo === 'P' ? redondear(this.bruto * v / 100) : v;
        },
        get porcentajeDescuento() { return this.bruto > 0 ? this.montoDescuento / this.bruto * 100 : 0; },
        // Más del máximo del cajero (y no es administrador): pide la clave de un administrador
        get pideClaveDescuento() {
            if (CFG.esAdmin) return false;
            if (this.productoPasaMaximo) return true;
            if (this.montoDescuento <= 0) return false;
            return CFG.descuentoMaxTipo === 'S' ? this.montoDescuento > CFG.descuentoMax + 0.001 : this.porcentajeDescuento > CFG.descuentoMax + 0.001;
        },
        // Lo que se cobra: la suma de las líneas menos el descuento
        get base() { return redondear(Math.max(0, this.bruto - this.montoDescuento)); },
        // Total de la línea: cantidad × precio, o el que escribió la caja para redondear (hasta 5 céntimos: 25.85 → 25.90)
        // Total de la línea antes de su descuento (cantidad × precio, o el redondeado)
        totalLineaDe(it) {
            if (it.bonif) return 0; // Bonificación: va gratis
            return it.importe != null ? it.importe : this.redondeoAuto(redondear(it.cantidad * it.precio));
        },
        // Descuento a este producto (en soles), si la sucursal permite descuentos
        descuentoDe(it) {
            if (!CFG.descuentos || this.edicion || it.bonif) return 0;
            return redondear(Math.max(0, Number(it.dscto) || 0));
        },
        totalDe(it) { return redondear(Math.max(0, this.totalLineaDe(it) - this.descuentoDe(it))); },
        get descuentoProductos() { return redondear(this.carrito.reduce((s, it) => s + this.descuentoDe(it), 0)); },
        // Producto con más descuento que el máximo por producto
        get productoPasaMaximo() {
            return this.carrito.find(it => {
                const d = this.descuentoDe(it), t = this.totalLineaDe(it);
                if (d <= 0 || t <= 0) return false;
                return (CFG.descuentoItemTipo === 'P' ? d / t * 100 : d) > CFG.descuentoItemMax + 0.001;
            }) || null;
        },
        get textoClaveDescuento() {
            const max = (tipo, n) => tipo === 'S' ? this.soles(n) : n + '%';
            const p = this.productoPasaMaximo;
            return p ? `${p.descripcion} pasa el máximo por producto (${max(CFG.descuentoItemTipo, CFG.descuentoItemMax)})`
                : `Pasa el máximo de ${max(CFG.descuentoMaxTipo, CFG.descuentoMax)}`;
        },
        // La sucursal redondea sola el total de la línea a 10 céntimos (al más cercano o hacia abajo); como mucho 5 céntimos
        redondeoAuto(total) {
            if (CFG.redondeo === 'CERCANO') return redondear(Math.round(redondear(total * 10)) / 10);
            if (CFG.redondeo === 'ABAJO') return redondear(Math.floor(redondear(total * 10)) / 10);
            return total;
        },
        cambiarTotal(it, valor) {
            const v = redondear(Number(valor) || 0);
            const calculado = redondear(it.cantidad * it.precio);
            if (Math.abs(v - calculado) < 0.005) { it.importe = null; return; }
            if (Math.abs(v - calculado) <= 0.0501) { it.importe = v; return; }
            this.aviso(`El total solo se redondea hasta 5 céntimos (${this.soles(calculado)} → ${this.soles(redondear(calculado - 0.05))} o ${this.soles(redondear(calculado + 0.05))}). Para otro monto cambia la cantidad o el precio.`, 'error');
        },
        get detrUsar() {
            if (this.tdocod !== '01' || !CFG.detraccion) return false;
            if (this.detr.tocado) return this.detr.usar;
            return !!(CFG.detraccion.auto && this.detr.codigo && this.total > (this.detr.codigo === '027' ? 400 : 700));
        },
        get detrMonto() {
            const d = CFG.detraccion && CFG.detraccion.catalogo[this.detr.codigo];
            return this.detrUsar && d ? Math.round(this.total * d[1] / 100) : 0;
        },
        get esContado() {
            const e = CFG.estadopagos.find(x => x.cre_dia_id == this.estadopago);
            return !e || e.cre_dia_tip === 'CONTADO';
        },
        get esPortador() { return this.cliente.num.trim() === PORTADOR.num; },
        // El medio AUTO (el predeterminado) toma lo que falta para completar el total
        montoDe(m) {
            if (!m.auto) return redondear(m.monto);
            const otros = this.medios.filter(x => x !== m).reduce((s, x) => s + redondear(x.monto), 0);
            return redondear(Math.max(0, this.base - otros));
        },
        comisionDe(m) { return redondear(this.montoDe(m) * (m.comision || 0) / 100); },
        get sumaMedios() { return this.esContado ? redondear(this.medios.reduce((s, m) => s + this.montoDe(m), 0)) : 0; },
        get comisionTotal() { return this.esContado ? redondear(this.medios.reduce((s, m) => s + this.comisionDe(m), 0)) : 0; },
        get total() { return redondear(this.base + this.comisionTotal); },
        get sumaCuotas() { return redondear(this.cuotas.reduce((s, c) => s + (Number(c.monto) || 0), 0)); },
        get diferencia() { return redondear(this.base - this.sumaMedios); },

        // ---------- Formato ----------
        soles(n) { return 'S/ ' + this.num2(n); },
        num2(n) { return (Number(n) || 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
        num(n) { return String(redondear(n)); },
        redondear,
        nombreComprobante(cod) { return NOMBRES_COMPROBANTE[cod] || CFG.comprobantes.find(c => c.tdocod === cod)?.tdodes || cod; },
        // ---------- Farmacia: lotes ----------
        textoVence(l) {
            if (!l.vence) return 'sin fecha';
            const f = l.vence.split('-').reverse().join('/');
            if (l.dias === null || l.dias === undefined) return 'vence ' + f;
            if (l.dias < 0) return 'VENCIDO ' + f;
            if (l.dias === 0) return 'vence HOY';
            return 'vence ' + f + ' (' + l.dias + (l.dias === 1 ? ' día)' : ' días)');
        },
        /** Color según cercanía al vencimiento; suave = fondo claro para el detalle */
        colorLote(l, suave = false) {
            const conDias = l.dias !== null && l.dias !== undefined;
            const vencido = l.vencido || (conDias && l.dias < 0);
            const pronto = !vencido && conDias && l.dias <= CFG.diasAlerta;
            if (suave) return vencido ? 'bg-rose-100 text-rose-700' : (pronto ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-700');
            return vencido ? 'bg-rose-600' : (pronto ? 'bg-amber-500' : 'bg-emerald-600');
        },
        /** De qué lotes saldrá la línea (mismo orden que el servidor: elegido, vigentes por vencimiento, sin lote, vencidos) */
        planLotes(it) {
            if (!it.lotes || !it.lotes.length) return [];
            const vigentes = it.lotes.filter(l => !l.vencido);
            const elegido = vigentes.find(l => l.lote === it.lote);
            const orden = [...(elegido ? [elegido] : []), ...vigentes.filter(l => l !== elegido),
                           { lote: null, stock: it.sin_lote || 0 }, ...it.lotes.filter(l => l.vencido)];
            let falta = r3((Number(it.cantidad) || 0) * (it.factor || 1));
            const plan = [];
            for (const l of orden) {
                if (falta <= 0) break;
                const toma = Math.min(falta, l.stock);
                if (toma > 0) { plan.push({ ...l, cantidad: r3(toma) }); falta = r3(falta - toma); }
            }
            if (falta > 0) {
                const sin = plan.find(p => !p.lote);
                if (sin) sin.cantidad = r3(sin.cantidad + falta); else plan.push({ lote: null, cantidad: falta });
            }
            return plan;
        },

        enfocar(id) { this.$nextTick(() => { const el = document.getElementById(id); if (el) { el.focus(); el.select?.(); } }); },

        // ---------- Balanza ----------
        balanzaDisponible() { return !!(CFG.balanza && window.Balanza?.disponible()); },
        async conectarBalanza() {
            if (this.balanza.conectada) {
                if (confirm('¿Cambiar la velocidad o el comando de la balanza? (Cancelar = desconectarla)')) {
                    if (Balanza.configurar()) { await Balanza.desconectar(); Balanza.reconectar(); }
                } else Balanza.desconectar();
                return;
            }
            try { await Balanza.conectar(); this.aviso('Balanza conectada: pon el producto y el peso entra solo.'); }
            catch (e) { if (e.name !== 'NotFoundError') this.aviso(e.message || 'No se pudo conectar la balanza.', 'error'); }
        },
        /** Se vende por kilo (o gramo): la cantidad la da la balanza */
        porPeso(p, pres) { return !pres && ['KGM', 'GRM'].includes(p?.umecod); },
        pesoBalanza(d) {
            this.balanza = d;
            // Con la ventana de cantidad abierta y sin escribir a mano, la cantidad sigue al peso
            if (this.pedir?.porPeso && !this.pedir.aMano && d.kg > 0) {
                this.pedir.cantidad = this.pedir.p.umecod === 'GRM' ? Math.round(d.kg * 1000) : d.kg;
            }
        },

        // ---------- Cámara: leer el código de barras sin lector (el mismo lector de PV Móvil) ----------
        escanearCamara() {
            if (!window.EscanerBarras) { this.aviso('No se pudo cargar el lector de la cámara.', 'error'); return; }
            EscanerBarras.abrir(codigo => this.porCodigo(codigo).then(p => p ? this.agregar(p, false, this.presDeCodigo(p))
                : (this.sonido(false), this.aviso(`El código ${codigo} no pertenece a ningún producto`, 'error'))));
        },

        // ---------- Voz ----------
        alternarVoz() {
            if (this.escuchando) { this._reconocedor?.stop(); return; }
            if (!window.isSecureContext) {
                this.aviso('La voz necesita HTTPS (o localhost). Abre el sistema con https://', 'error');
                return;
            }
            const NUMEROS = {
                un: 1, uno: 1, una: 1, dos: 2, tres: 3, cuatro: 4, cinco: 5, seis: 6, siete: 7, ocho: 8, nueve: 9, diez: 10,
                once: 11, doce: 12, docena: 12, quince: 15, veinte: 20,
            };
            const Rec = window.SpeechRecognition || window.webkitSpeechRecognition;
            const rec = new Rec();
            rec.lang = 'es-PE';
            rec.interimResults = true;
            rec.maxAlternatives = 1;

            rec.onstart = () => { this.escuchando = true; this.busqueda = ''; };
            rec.onend = () => { this.escuchando = false; };
            rec.onerror = e => {
                this.escuchando = false;
                if (e.error === 'not-allowed') this.aviso('Permite el uso del micrófono para buscar por voz.', 'error');
                else if (e.error !== 'no-speech' && e.error !== 'aborted') this.aviso('No se pudo usar el micrófono.', 'error');
            };
            rec.onresult = async e => {
                const res = e.results[e.results.length - 1];
                const texto = res[0].transcript.trim();
                this.busqueda = texto;
                if (!res.isFinal) return;

                // "3 inca kola" / "tres inca kola" => cantidad 3 + búsqueda
                const m = texto.toLowerCase().match(/^(\d+(?:[.,]\d+)?|[a-záéíóú]+)\s+(.+)$/i);
                let cantidad = 1;
                if (m) {
                    const n = /^\d/.test(m[1]) ? parseFloat(m[1].replace(',', '.')) : NUMEROS[m[1]];
                    if (n > 0) { cantidad = n; this.busqueda = m[2]; }
                }
                this.cantidadPendiente = cantidad;
                const lista = await this.buscar();
                if (lista.length === 1) {
                    const p = lista[0];
                    // Con presentaciones o varios precios se pregunta cuál; si no, entra directo con la cantidad dicha
                    if (this.hayQueElegir(p) || p.control_serie) this.agregar(p);
                    else this.agregar(p, false, null, cantidad, p.precio);
                } else if (!lista.length) {
                    this.sonido(false);
                } else {
                    this.$refs.buscador?.focus();
                }
            };

            this._reconocedor = rec;
            rec.start();
        },

        // ---------- Búsqueda ----------
        // Botica: todas las marcas con el mismo principio activo
        async alternativas(p) {
            if (!p.principio) return;
            this.busqueda = p.principio;
            const lista = await this.buscar();
            if (lista.length <= 1) this.aviso('No hay otro producto con ' + p.principio + '.', 'info');
        },

        async buscar() {
            const q = this.busqueda.trim();
            if (q.length < 2) { this.resultados = []; this.resultadosAbiertos = false; return []; }
            this._ctrl?.abort();
            const local = vigente(q.toLowerCase()) || desdeCache(q.toLowerCase());
            if (local) {
                this.resultados = local;
                this.resultadoActivo = 0;
                this.resultadosAbiertos = true;
                return local;
            }
            this._ctrl = new AbortController();
            this.buscando = true;
            try {
                const r = await traer(CFG.rutas.productos + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, signal: this._ctrl.signal });
                const data = await r.json();
                BUSQUEDAS.set(q.toLowerCase(), { lista: data, hora: Date.now() });
                if (this.busqueda.trim() !== q) return [];
                this.resultados = data;
                this.resultadoActivo = 0;
                this.resultadosAbiertos = true;
                return data;
            } catch (e) {
                if (e.name !== 'AbortError') this.aviso('No se pudo buscar. Revisa tu conexión.', 'error');
                else if (this.busqueda.trim() === q && !this._ctrl.signal.aborted) this.aviso('El internet está lento: la búsqueda tardó demasiado. Intenta otra vez.', 'error');
                return [];
            } finally {
                this.buscando = false;
            }
        },

        async porCodigo(codigo) {
            // Lector de barras: si el producto ya está en lo buscado, entra sin esperar al servidor
            const local = porCodigoLocal(codigo);
            if (local) return local;
            try {
                const r = await traer(CFG.rutas.productos + '?codigo=' + encodeURIComponent(codigo), { headers: { Accept: 'application/json' } });
                return (await r.json())[0] || null;
            } catch (e) {
                this.aviso('No se pudo consultar el código.', 'error');
                return null;
            }
        },

        // Enter: código exacto (lector de barras) o el resultado resaltado
        async enterBuscador() {
            const q = this.busqueda.trim();
            if (!q) return;
            if (/\s/.test(q) && this.resultadosAbiertos && this.resultados[this.resultadoActivo]) {
                this.agregar(this.resultados[this.resultadoActivo]);
                return;
            }
            const exacto = await this.porCodigo(q);
            if (exacto && exacto.etiqueta) { this.agregarEtiqueta(exacto); return; }
            if (exacto) { this.agregar(exacto, false, this.presDeCodigo(exacto)); return; }
            const lista = this.resultadosAbiertos && this.resultados.length ? this.resultados : await this.buscar();
            if (lista.length) this.agregar(lista[this.resultadoActivo] || lista[0]);
            else { this.sonido(false); this.aviso(`“${q}” no pertenece a ningún producto`, 'error'); }
        },

        /**
         * Etiqueta de la balanza etiquetadora: el producto con su peso (o su precio) ya puesto, en su propia línea (cada
         * bolsa pesada es una línea). En modo precio la cantidad sale del precio y el total es el de la etiqueta.
         */
        agregarEtiqueta(p) {
            const e = p.etiqueta;
            const cantidad = e.cantidad != null ? e.cantidad : (p.precio > 0 ? Math.round(e.importe / p.precio * 1000) / 1000 : 1);
            const it = this.nuevoItem(p, null, { cantidad, ...(e.importe != null ? { importe: e.importe, porImporte: true } : {}) });
            this.carrito.push(it);
            const linea = this.carrito[this.carrito.length - 1];
            linea.flash = true;
            setTimeout(() => { linea.flash = false; }, 600);
            this.sonido(true);
            this.busqueda = '';
            this.resultados = [];
            this.resultadosAbiertos = false;
            this.$refs.buscador.focus();
        },

        moverResultado(paso) {
            if (!this.resultados.length) return;
            this.resultadosAbiertos = true;
            this.resultadoActivo = Math.min(Math.max(this.resultadoActivo + paso, 0), this.resultados.length - 1);
        },

        // ---------- Detalle ----------
        /** @param editar true = pide cantidad y precio en el modal (búsqueda); false = suma directo y sigue escaneando (código de barras) */
        /**
         * @param pres undefined = si tiene presentaciones se pregunta con el modal; null = unidad base; objeto = esa presentación
         */
        agregar(p, editar = true, pres, cantidad = 1, precioElegido = null, importe = null) {
            if (this.edicion?.soloCabecera) { this.aviso('En esta venta los productos no cambian (es de mesa o tiene descuento o cortesía).', 'error'); return; }
            if (CFG.soloConStock && !this.edicion && p.stock !== null && p.stock !== undefined && p.stock <= 0) {
                this.sonido(false);
                this.aviso(p.nombre + ': sin stock.', 'error');
                return;
            }
            if (pres === undefined) {
                if (this.hayQueElegir(p)) { this.abrirElegir(p, editar); return; }
                pres = null;
            }
            // Elegido en la búsqueda: primero se pide cantidad y precio (como el sistema anterior); el lector de barras suma directo
            if (editar && !p.control_serie) { this.abrirPedir(p, pres); return; }
            const confirmado = precioElegido !== null;
            const precio = confirmado ? precioElegido : (pres ? pres.precio : p.precio);
            // Una línea que pasó sola al Precio x Mayor sigue siendo la misma línea del producto
            // Con el total escrito (S/ 9.00 de avena) va en su propia línea: su total no se mezcla ni se vuelve a calcular
            let it = importe !== null ? null : this.carrito.find(x => x.id === p.id && !x.porImporte && (x.presentacion || null) === (pres?.id ?? null)
                && (redondear(x.precio) === redondear(precio) || (x.autoPrecio && redondear(x.precioBase) === redondear(precio))) && !x.lote);
            // Con número de serie: una sola línea por producto; la cantidad es la cantidad de series elegidas
            if (it && it.control_serie) {
                this.enfocar('serie-' + it.key);
                return;
            }
            if (it) {
                it.cantidad = r3(it.cantidad + cantidad);
                it.importe = null;
            } else {
                it = this.nuevoItem(p, pres, confirmado ? { cantidad: r3(cantidad), precio: redondear(precio), ...(importe !== null ? { importe, porImporte: true } : {}) } : {});
                this.carrito.push(it);
                it = this.carrito[this.carrito.length - 1];
            }
            it.flash = true;
            setTimeout(() => { it.flash = false; }, 600);
            this.sonido(true);
            // Producto con lote: avisa qué lote vender si está pronto a vencer, o si todo lo que queda está vencido
            if (it.lotes && it.lotes.length) {
                const primero = it.lotes.find(l => !l.vencido);
                if (!primero) this.aviso(`⚠ ${it.descripcion}: todos sus lotes están VENCIDOS`, 'error');
                else if (primero.dias !== null && primero.dias <= CFG.diasAlerta) this.aviso(`📦 Vender lote ${primero.lote}: ${this.textoVence(primero)}`);
            }
            this.busqueda = '';
            this.resultados = [];
            this.resultadosAbiertos = false;
            if (it.control_serie) this.enfocar('serie-' + it.key);
            else if (editar) this.enfocar('cant-' + it.key);
            else this.$refs.buscador.focus();
        },

        /** ¿Se pregunta presentación o precio? El Precio x Mayor automático no se pregunta: se aplica solo por la cantidad */
        hayQueElegir(p) {
            return (p.presentaciones || []).length > 0 || (p.precios || []).some(x => !(p.mayor && Math.abs(x.precio - p.mayor.precio) < 0.005));
        },

        /** Línea del detalle a partir de un producto del buscador (con su presentación, si se eligió) */
        nuevoItem(p, pres = null, extra = {}) {
            return { key: this._sigKey++, id: p.id, codigo: p.codigo, descripcion: p.nombre, nombre: p.nombre, cantidad: 1,
                     precio: pres ? pres.precio : p.precio, precioBase: pres ? pres.precio : p.precio, precioUnidad: p.precio,
                     dinamico: !!p.dinamico, unidad: p.unidad || 'Unidad', presentaciones: p.presentaciones || [],
                     presentacion: pres?.id ?? null, factor: pres?.factor ?? 1,
                     mayor: pres ? null : (p.mayor || null), precio2: pres ? (pres.precio2 ?? null) : (p.precio2 ?? null), precio3: pres ? (pres.precio3 ?? null) : (p.precio3 ?? null),
                     mayorAuto: false, listaAuto: false, autoPrecio: null, autoValor: null,
                     stock: p.stock, flash: false,
                     lotes: p.lotes || [], sin_lote: p.sin_lote || 0, control_lote: !!p.control_lote, lote: '',
                     control_serie: !!p.control_serie, seriesDisponibles: p.series || [], series: [], serieTexto: '', garantia: p.garantia || 0,
                     ...(p.control_serie ? { cantidad: 0 } : {}), ...extra };
        },

        // ---------- Números de serie (electrodomésticos, celulares) ----------
        /** Agrega la serie escrita o escaneada (Enter) a la línea; la cantidad es la cantidad de series */
        agregarSerie(it, texto) {
            const serie = String(texto ?? it.serieTexto ?? '').trim().toUpperCase();
            it.serieTexto = '';
            if (!serie) return;
            if (this.carrito.some(x => x.id === it.id && (x.series || []).includes(serie))) { this.aviso(`La serie ${serie} ya está en la venta`, 'error'); return; }
            if (!it.seriesDisponibles.includes(serie)) { this.sonido(false); this.aviso(`La serie ${serie} no está disponible para ${it.descripcion} (no se registró su ingreso o ya se vendió)`, 'error'); return; }
            it.series.push(serie);
            it.cantidad = it.series.length;
            it.importe = null;
            this.sonido(true);
        },
        quitarSerie(it, serie) {
            it.series = it.series.filter(s => s !== serie);
            it.cantidad = it.series.length;
            it.importe = null;
        },
        seriesLibres(it) {
            return it.seriesDisponibles.filter(s => !this.carrito.some(x => x.id === it.id && (x.series || []).includes(s)));
        },

        /** Código leído (lector o cámara): si era el de una presentación va esa; si era el del producto, la unidad base */
        presDeCodigo(p) {
            if (p.presentacion) return (p.presentaciones || []).find(x => x.id === p.presentacion) || null;
            // Solo por presentaciones: el código del producto pregunta cuál (undefined)
            return CFG.soloPresentaciones && (p.presentaciones || []).length ? undefined : null;
        },

        /** Bajar o subir el precio de lista: cada uno con su permiso («Bajar el precio de lista», «Subir el precio de lista») */
        bajaSinPermiso(precio, lista) {
            if (!(Number(lista) > 0)) return false;
            if (!CFG.puedeBajar && Number(precio) < Number(lista) - 0.005) {
                this.aviso('No tienes permiso para bajar el precio: el de lista es ' + this.soles(lista) + '.', 'error');
                return true;
            }
            if (!CFG.puedeSubir && Number(precio) > Number(lista) + 0.005) {
                this.aviso('No tienes permiso para subir el precio: el de lista es ' + this.soles(lista) + '.', 'error');
                return true;
            }
            return false;
        },

        // ---------- Modal: cantidad y precio (subir el precio, todos; bajarlo, con permiso) ----------
        abrirPedir(p, pres) {
            const precio = pres ? pres.precio : p.precio;
            const porPeso = this.balanza.conectada && this.porPeso(p, pres);
            const kg = this.balanza.kg > 0 ? this.balanza.kg : null;
            this.pedir = { p, pres, porPeso, aMano: false, otras: null, importe: null, cantidad: porPeso && kg ? (p.umecod === 'GRM' ? Math.round(kg * 1000) : kg) : 1, precio: redondear(precio),
                           detalle: pres?.alterno ? (p.unidad || 'Unidad') + ' · ' + pres.nombre
                               : (pres ? this.nombrePresentacion({ presentacion: pres.id, presentaciones: p.presentaciones, unidad: p.unidad }) : (p.unidad || 'Unidad')) };
            this.busqueda = '';
            this.resultados = [];
            this.resultadosAbiertos = false;
            this.enfocar('pedir-cantidad');
            // Sin stock aquí: de una vez se ve en qué otra tienda hay
            if (CFG.rutas.stockOtras && p.stock !== null && p.stock !== undefined && p.stock <= 0) this.verOtrasTiendas();
        },
        /** Stock del producto del modal en las otras sucursales de la empresa */
        async verOtrasTiendas() {
            const pedir = this.pedir;
            if (!CFG.rutas.stockOtras || !pedir || !pedir.p.id || pedir.otras) return;
            pedir.otras = { cargando: true, lista: [], error: '' };
            try {
                const r = await traer(CFG.rutas.stockOtras + '/' + pedir.p.id, { headers: { Accept: 'application/json' } });
                const d = r.ok ? await r.json() : null;
                if (this.pedir !== pedir) return;
                pedir.otras = d ? { cargando: false, lista: d.sucursales || [], error: '' } : { cargando: false, lista: [], error: 'No se pudo ver el stock de las otras tiendas.' };
            } catch (e) {
                if (this.pedir === pedir) pedir.otras = { cargando: false, lista: [], error: 'Sin conexión: intenta otra vez.' };
            }
        },
        confirmarPedir() {
            if (!this.pedir) return;
            const cantidad = r3(this.pedir.cantidad), importe = this.pedir.importe;
            const precio = CFG.editarPrecio ? redondear(this.pedir.precio) : redondear(this.pedir.pres ? this.pedir.pres.precio : this.pedir.p.precio);
            if (!(cantidad > 0)) { this.aviso('Escribe una cantidad mayor a 0', 'error'); this.enfocar('pedir-cantidad'); return; }
            if (!(precio >= 0)) { this.aviso('Escribe un precio válido', 'error'); this.enfocar('pedir-precio'); return; }
            if (this.bajaSinPermiso(precio, this.pedir.pres ? this.pedir.pres.precio : this.pedir.p.precio)) { this.enfocar('pedir-precio'); return; }
            const { p, pres } = this.pedir;
            this.pedir = null;
            this.agregar(p, false, pres, cantidad, precio, importe > 0 ? importe : null);
        },
        /** Total del modal: el escrito por la caja, o cantidad × precio */
        get pedirTotal() { return this.pedir ? (this.pedir.importe ?? redondear(r3(this.pedir.cantidad) * redondear(this.pedir.precio))) : 0; },
        /** "Deme 9 soles": con el total y el precio sale la cantidad (3 decimales) y se cobra justo ese total */
        pedirPorTotal(valor) {
            const total = redondear(valor), precio = redondear(this.pedir.precio);
            this.pedir.aMano = true;
            if (!(total > 0) || !(precio > 0)) { this.pedir.importe = null; return; }
            this.pedir.importe = total;
            this.pedir.cantidad = r3(total / precio);
        },
        cerrarPedir() {
            this.pedir = null;
            this.$nextTick(() => this.$refs.buscador.focus());
        },

        // ---------- Modal: elegir presentación ----------
        abrirElegir(p, editar) {
            // Precio 2 y 3: la misma unidad base a otro precio de lista
            const alternos = (p.precios || []).map(x => ({ ...x, id: null, factor: 1, alterno: true }));
            // Sucursal que vende solo por presentaciones: la unidad base no sale (con una sola opción, entra directo)
            const base = CFG.soloPresentaciones && (p.presentaciones || []).length ? [] : [null];
            const opciones = [...base, ...(p.presentaciones || []), ...alternos];
            if (opciones.length === 1) { this.agregar(p, editar, opciones[0]); return; }
            this.elegir = { p, editar, opciones };
            this.elegirActivo = 0;
            this.busqueda = '';
            this.resultados = [];
            this.resultadosAbiertos = false;
            this.$refs.buscador.blur();
        },
        elegirOpcion(i) {
            if (!this.elegir) return;
            const { p, editar, opciones } = this.elegir;
            this.elegir = null;
            this.agregar(p, editar, opciones[i] ?? null);
        },
        cerrarElegir() {
            this.elegir = null;
            this.$nextTick(() => this.$refs.buscador.focus());
        },
        /** Nombre de la presentación elegida en una línea del detalle */
        nombrePresentacion(it) {
            const pr = it.presentacion ? (it.presentaciones || []).find(x => x.id === it.presentacion) : null;
            if (!pr) return it.unidad || 'Unidad';
            // «Vender solo por presentaciones»: por su unidad de medida (Docena x12); si no, con su nombre
            return CFG.soloPresentaciones ? this.unidadPresentacion(pr) : pr.nombre + ' x' + this.num(pr.factor) + ' ' + (it.unidad || '');
        },
        /** Lo que se vende según su unidad de medida: «Docena x12» (con factor 1, solo «Paquete») */
        unidadPresentacion(pr) {
            const um = pr.unidad || pr.nombre;
            return Number(pr.factor) === 1 ? um : um + ' x' + this.num(pr.factor);
        },
        /** ¿Alguna opción del modal tiene precio por mayor o especial? (si no, esas columnas no salen) */
        elegirTiene(campo) {
            return (this.elegir?.opciones || []).some(op => op && Number(op[campo]) > 0);
        },

        // Línea libre en S/ 0: es texto (ej. el detalle de un servicio en varias líneas); se imprime con el ítem de al lado y no va a SUNAT
        esTexto(it) {
            return !it.id && !(Number(it.precio) > 0);
        },

        /** Línea libre dictada: "disco de embrague 3 unidades a 12 soles" → descripción, cantidad, unidad y precio (sin IA) */
        vozLineaLibre() {
            if (this.dictandoLinea) { this._dictado?.stop(); return; }
            if (!window.isSecureContext) { this.aviso('La voz necesita HTTPS (o localhost). Abre el sistema con https://', 'error'); return; }
            const Rec = window.SpeechRecognition || window.webkitSpeechRecognition;
            if (!Rec || !window.LineaVoz) { this.aviso('Este navegador no permite dictar: usa Chrome o Edge.', 'error'); return; }
            const rec = new Rec();
            rec.lang = 'es-PE';
            rec.interimResults = false;
            rec.maxAlternatives = 1;
            rec.onstart = () => { this.dictandoLinea = true; };
            rec.onend = () => { this.dictandoLinea = false; };
            rec.onerror = e => {
                this.dictandoLinea = false;
                if (e.error === 'not-allowed') this.aviso('Permite el uso del micrófono para dictar.', 'error');
                else if (e.error !== 'no-speech' && e.error !== 'aborted') this.aviso('No se pudo usar el micrófono.', 'error');
            };
            rec.onresult = e => {
                const texto = e.results[e.results.length - 1][0].transcript.trim();
                const l = window.LineaVoz.interpretar(texto);
                if (!l.descripcion) { this.sonido(false); this.aviso('No se entendió: «' + texto + '». Intenta otra vez.', 'error'); return; }
                const it = { key: this._sigKey++, id: null, codigo: '', descripcion: l.descripcion.slice(0, 150), cantidad: l.cantidad, precio: redondear(l.precio),
                             precioBase: redondear(l.precio), stock: null, flash: true, presentaciones: [], presentacion: null, factor: 1, control_serie: false, umecod: l.umecod };
                this.carrito.push(it);
                const linea = this.carrito[this.carrito.length - 1];
                setTimeout(() => { linea.flash = false; }, 600);
                this.sonido(true);
                this.aviso('🎤 ' + l.descripcion + ' · ' + this.num(l.cantidad) + ' × ' + this.soles(l.precio));
                // Sin precio dicho: el cursor va al precio de esa línea; si algo se entendió mal, se corrige en la misma línea
                if (!(l.precio > 0)) this.enfocar('pre-' + it.key);
            };
            this._dictado = rec;
            rec.start();
        },

        lineaLibre() {
            const it = { key: this._sigKey++, id: null, codigo: '', descripcion: '', cantidad: 1, precio: 0, precioBase: 0, stock: null, flash: false,
                         presentaciones: [], presentacion: null, factor: 1, control_serie: false, umecod: 'NIU' };
            this.carrito.push(it);
            this.enfocar('des-' + it.key);
        },

        normalizar(it) {
            it.importe = null; // cambió la cantidad o el precio: el redondeo del total se vuelve a hacer si hace falta
            if (it.control_serie) it.cantidad = it.series.length;
            else if (!(Number(it.cantidad) > 0)) it.cantidad = 1;
            if (!(Number(it.precio) >= 0)) it.precio = it.precioBase;
            if (it.id && this.bajaSinPermiso(it.precio, it.precioBase)) it.precio = it.precioBase;
            it.porImporte = false;
            it.cantidad = r3(it.cantidad);
            it.precio = redondear(it.precio);
        },

        quitar(i) { this.carrito.splice(i, 1); },

        vaciar() {
            if (confirm('¿Quitar todas las líneas del detalle?')) { this.carrito = []; this.$refs.buscador.focus(); }
        },

        // ---------- Pago ----------
        reiniciarPago() {
            const contado = CFG.estadopagos.find(e => e.cre_dia_tip === 'CONTADO') || CFG.estadopagos[0];
            this.estadopago = contado ? contado.cre_dia_id : null;
            const pred = CFG.medios.find(m => m.predeterminado) || CFG.medios[0];
            this.medios = pred ? [{ ...pred, monto: 0, auto: true }] : [];
            this.paga = null;
            this.descuento = { tipo: 'S', valor: '', motivo: '', clave: '' };
            this.nuevoMonto = null;
            this.fecVen = '';
            this.cuotas = [];
        },

        // ---------- Cuotas del crédito ----------
        sumarDias(fecha, dias) {
            const f = new Date((fecha || CFG.hoy) + 'T00:00:00');
            f.setDate(f.getDate() + dias);
            return f.toISOString().slice(0, 10);
        },
        dividirCuotas() {
            const n = Math.min(36, Math.max(2, parseInt(this.nCuotas) || 2));
            const dias = Math.max(1, parseInt(this.diasCuota) || 30);
            const parte = Math.floor(this.total / n * 100) / 100;
            this.cuotas = Array.from({ length: n }, (_, i) => ({
                fecha: this.sumarDias(this.fechaEmision || CFG.hoy, dias * (i + 1)),
                // La última se lleva los céntimos que sobran, para que sumen exacto el total
                monto: i < n - 1 ? parte : redondear(this.total - parte * (n - 1)),
            }));
            this.sincronizarVencimiento();
        },
        agregarCuota() {
            if (!this.cuotas.length) this.cuotas.push({ fecha: this.fecVen || this.sumarDias(this.fechaEmision, 30), monto: this.total });
            const ultima = this.cuotas[this.cuotas.length - 1];
            const falta = redondear(this.total - this.sumaCuotas);
            this.cuotas.push({ fecha: this.sumarDias(ultima.fecha, Math.max(1, parseInt(this.diasCuota) || 30)), monto: falta > 0 ? falta : 0 });
            this.sincronizarVencimiento();
        },
        quitarCuota(i) {
            this.cuotas.splice(i, 1);
            this.sincronizarVencimiento();
        },
        // El comprobante vence con la última cuota
        sincronizarVencimiento() {
            const fechas = this.cuotas.map(c => c.fecha).filter(Boolean).sort();
            if (fechas.length) this.fecVen = fechas[fechas.length - 1];
        },

        cambioEstadoPago() {
            const e = CFG.estadopagos.find(x => x.cre_dia_id == this.estadopago);
            if (e && e.cre_dia_tip !== 'CONTADO') {
                const f = new Date(CFG.hoy + 'T00:00:00');
                f.setDate(f.getDate() + (parseInt(e.cre_dia_fac) || 1));
                this.fecVen = f.toISOString().slice(0, 10);
                this.paga = null;
            }
        },

        agregarMedio() {
            const medio = CFG.medios.find(m => m.id == this.nuevoMedio);
            if (!medio) return;
            const monto = redondear(this.nuevoMonto ?? Math.max(0, this.diferencia));
            if (!(monto > 0)) { this.aviso('Ingresa el monto del medio de pago.', 'error'); return; }

            const existe = this.medios.find(m => m.id === medio.id);
            if (existe) {
                // Si era el AUTO queda fijo con el monto escrito; si no, se suma a lo que ya tenía
                existe.monto = existe.auto ? monto : redondear(existe.monto + monto);
                existe.auto = false;
            } else {
                this.medios.push({ ...medio, monto, auto: false });
            }
            // El medio AUTO se queda con el resto; si ya no queda nada, se quita
            const auto = this.medios.find(m => m.auto);
            if (auto && this.montoDe(auto) <= 0) this.medios = this.medios.filter(m => m !== auto);
            this.nuevoMonto = null;
        },

        editarMonto(m, valor) {
            m.auto = false;
            m.monto = redondear(Math.max(0, parseFloat(valor) || 0));
        },

        quitarMedio(i) { this.medios.splice(i, 1); },

        // ---------- Cliente ----------
        nuevoCliente() {
            this.cliente = { tdicod: '1', num: '', nom: '', dir: '' };
            this._ultimoDoc = '';
            this.mensajeCliente('Escribe el DNI o RUC: se busca solo. Si no existe, completa el nombre y se guarda con la venta.', true);
            this.$nextTick(() => this.$refs.doc.focus());
        },

        clienteVarios() {
            this.cliente = { ...PORTADOR };
            this._ultimoDoc = '';
            this.mensajeCliente('', true);
        },

        autoBuscarDoc() {
            const v = this.cliente.num.trim();
            if (/^\d{11}$/.test(v)) this.cliente.tdicod = '6';
            else if (/^\d{8}$/.test(v)) this.cliente.tdicod = '1';
            if (/^(10|15|17|20)\d{9}$/.test(v) && v !== this._ultimoDoc) this.buscarDoc();
        },

        blurDoc() {
            const v = this.cliente.num.trim();
            if (/^\d{8}$/.test(v) && v !== PORTADOR.num && v !== this._ultimoDoc) this.buscarDoc();
            if (v === '') this.clienteVarios();
        },

        async buscarDoc() {
            const doc = this.cliente.num.trim();
            if (!doc || doc === PORTADOR.num || this.buscandoDoc) return;
            this._ultimoDoc = doc;
            this.buscandoDoc = true;
            this.mensajeCliente(doc.length === 11 ? 'Buscando RUC en SUNAT…' : 'Buscando cliente…', true);
            try {
                const r = await fetch(CFG.rutas.cliente + '/' + encodeURIComponent(doc), { headers: { Accept: 'application/json' } });
                const d = await r.json();
                if (d.error) { this.cliente.nom = ''; this.cliente.dir = ''; this.mensajeCliente(d.error, false); return; }
                this.usarCliente({ num: doc, credito: null, ...d });
            } catch (e) {
                this.mensajeCliente('No se pudo consultar. Escribe los datos manualmente.', false);
            } finally {
                this.buscandoDoc = false;
            }
        },

        // Elegido por su nombre (la lista no trae su crédito): lo que debe y cuánto le queda de su límite
        async traerCredito(doc) {
            try {
                const d = await (await fetch(CFG.rutas.cliente + '/' + encodeURIComponent(doc), { headers: { Accept: 'application/json' } })).json();
                if (d.credito && this.cliente.num === doc) this.cliente.credito = d.credito;
            } catch (e) { /* sin conexión: se vende igual */ }
        },

        async sugerirClientes() {
            const q = this.cliente.nom.trim();
            if (q.length < 2 || q === PORTADOR.nom) { this.sugerencias = []; return; }
            try {
                const r = await fetch(CFG.rutas.clientes + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } });
                this.sugerencias = await r.json();
                this.sugActiva = 0;
            } catch (e) { this.sugerencias = []; }
        },

        usarCliente(c) {
            this.cliente = { tdicod: c.tdicod || (String(c.num).length === 11 ? '6' : '1'), num: c.num, nom: c.nom || '', dir: c.dir && c.dir !== '--' ? c.dir : '',
                             dirs: Array.isArray(c.dirs) ? c.dirs : [], lista: c.lista || null, credito: c.credito || null };
            if (this.cliente.lista) this.aviso(this.cliente.lista === 'mayor' ? '📦 Cliente por mayor: se cobra con el Precio x Mayor.' : '⭐ Cliente especial: se cobra con el Precio Especial.', 'ok');
            this._ultimoDoc = c.num;
            this.sugerencias = [];
            if (c.credito === undefined && c.num !== PORTADOR.num) this.traerCredito(c.num);
            if (this.cliente.tdicod === '6' && CFG.comprobantes.some(x => x.tdocod === '01')) {
                this.tdocod = '01';
                this.mensajeCliente('✔ Cliente con RUC: se cambió a FACTURA.', true);
            } else {
                if (this.tdocod === '01') this.tdocod = CFG.tdocodPred === '01' ? '03' : CFG.tdocodPred;
                this.mensajeCliente('✔ Cliente seleccionado.', true);
            }
        },

        mensajeCliente(texto, ok) { this.msgCliente = { texto, ok }; },

        elegirComprobante(cod) {
            this.tdocod = cod;
            if (cod === '01' && this.cliente.tdicod !== '6') {
                this.mensajeCliente('La factura necesita el RUC del cliente.', false);
                if (this.esPortador) { this.cliente = { tdicod: '6', num: '', nom: '', dir: '' }; }
                this.$nextTick(() => this.$refs.doc.focus());
            } else if (!this.msgCliente.ok) {
                this.mensajeCliente('', true);
            }
        },

        // ---------- Registrar ----------
        /** Vendedor elegido: la PC recuerda el último (varios venden en la misma computadora) */
        vendedor: (() => {
            if (!CFG.vendedores || !CFG.vendedores.length) return null;
            try {
                const v = Number(localStorage.getItem('pv_vendedor_' + CFG.sucursal));
                return CFG.vendedores.some(x => x.id === v) ? v : null;
            } catch (e) { return null; }
        })(),
        guardarVendedor() {
            try { localStorage.setItem('pv_vendedor_' + CFG.sucursal, this.vendedor || ''); } catch (e) { /* sin almacenamiento: se elige cada vez */ }
        },

        validar() {
            if (CFG.vendedores && CFG.vendedores.length && !this.vendedor) return 'Elige el vendedor que hizo la venta.';
            if (!this.carrito.length) return 'Agrega al menos un producto.';
            if (this.carrito.some(it => !it.descripcion.trim())) return 'Escribe la descripción de todas las líneas.';
            const sinSerie = this.carrito.find(it => it.control_serie && (!it.series.length || it.series.length !== it.cantidad));
            if (sinSerie) return `Elige o escanea la serie de cada unidad de ${sinSerie.descripcion}.`;
            if (this.carrito.some(it => !(it.cantidad > 0) || (!(it.precio > 0) && !this.esTexto(it)))) return 'Revisa las cantidades y precios (deben ser mayores a 0).';
            if (this.carrito.every(it => this.esTexto(it))) return 'Las líneas libres en S/ 0 son solo texto: agrega al menos una con precio.';
            const caro = this.carrito.find(it => this.descuentoDe(it) > 0 && this.descuentoDe(it) >= this.totalLineaDe(it));
            if (caro) return `El descuento de ${caro.descripcion} no puede ser igual o mayor que su total.`;
            if (this.montoDescuento > 0) {
                if (this.descuento.tipo === 'P' && Number(this.descuento.valor) >= 100) return 'El descuento no puede ser del 100%.';
                if (this.montoDescuento >= this.bruto) return 'El descuento no puede ser igual o mayor que el total de la venta.';
            }
            if (this.pideClaveDescuento && !String(this.descuento.clave).trim()) return this.textoClaveDescuento + ': pide la clave del administrador.';
            if (this.contingencia.activa) {
                if (!['01', '03'].includes(this.tdocod)) return 'En contingencia solo se pasan facturas y boletas en papel.';
                if (!/^\d{1,4}$/.test(String(this.contingencia.serie).trim()) || !(Number(this.contingencia.numero) > 0)) return 'Escribe la serie (números, ej. 0001) y el número impreso en el papel.';
            }
            const num = this.cliente.num.trim();
            if (!num || !this.cliente.nom.trim()) return 'Completa el documento y el nombre del cliente.';
            if (this.tdocod === '01' && !(this.cliente.tdicod === '6' && /^(10|15|17|20)\d{9}$/.test(num))) return 'La factura necesita un RUC válido.';
            if (this.tdocod === '03' && this.total >= 700 && num === PORTADOR.num) return 'Para boletas desde S/ 700 debes identificar al cliente (DNI).';
            if (!this.esContado) {
                if (num === PORTADOR.num) return 'Para vender a crédito debes identificar al cliente.';
                if (!this.fecVen || this.fecVen <= CFG.hoy) return 'La fecha de vencimiento debe ser posterior a hoy.';
                if (this.cuotas.length) {
                    let anterior = this.fechaEmision || CFG.hoy;
                    for (const [i, c] of this.cuotas.entries()) {
                        if (!c.fecha || !(Number(c.monto) > 0)) return `Cuota ${i + 1}: pon su fecha y un monto mayor a 0.`;
                        if (c.fecha <= anterior) return `Cuota ${i + 1}: su fecha debe ser posterior a la emisión y a la cuota anterior.`;
                        anterior = c.fecha;
                    }
                    if (Math.abs(this.sumaCuotas - this.total) > 0.009) return `Las cuotas suman ${this.soles(this.sumaCuotas)} y el total es ${this.soles(this.total)}: deben ser iguales.`;
                }
            } else {
                if (!this.medios.some(m => this.montoDe(m) > 0)) return 'Agrega un medio de pago.';
                if (Math.abs(this.diferencia) > 0.01) return 'Los medios de pago no cuadran con el total (' + (this.diferencia > 0 ? 'faltan ' : 'sobran ') + this.soles(Math.abs(this.diferencia)) + ').';
            }
            return null;
        },

        async registrar(imprimir) {
            if (this.procesando) return;
            if (CFG.soloPedido) { this.aviso('Guarda el pedido con F8: la caja lo cobra desde Proformas.', 'error'); return; }
            const error = this.validar();
            if (error) { this.sonido(false); this.aviso(error, 'error'); return; }

            const paga = this.esContado ? (Number(this.paga) || 0) : 0;
            if (paga > 0 && paga < this.total && !confirm(`El cliente paga ${this.soles(paga)} y el total es ${this.soles(this.total)}. ¿Continuar igual?`)) return;

            // Producto con lote: confirmar si alguna línea saldría de un lote vencido (no alcanza el stock vigente)
            {
                const vencida = this.carrito.find(it => this.planLotes(it).some(p => p.lote && p.vencido));
                if (vencida && !confirm(`${vencida.descripcion} saldría de un lote VENCIDO porque no alcanza el stock vigente. ¿Vender igual?`)) return;
            }

            const medios = this.esContado ? this.medios.filter(m => this.montoDe(m) > 0) : [];
            const body = {
                items: this.itemsParaEnviar(),
                vendedor: this.vendedor || null,
                proforma_id: this.proformaId,
                pedido_id: this.clinicaId,
                tdocod: this.tdocod,
                estadopago: this.estadopago,
                fecEmi: this.fechaEmision || CFG.hoy,
                fecVen: this.esContado ? null : this.fecVen,
                ...(!this.esContado && this.cuotas.length ? { cuotas: this.cuotas.map(c => ({ fecha: c.fecha, monto: Number(c.monto) })) } : {}),
                ...(this.contingencia.activa ? { contingencia: { serie: String(this.contingencia.serie).trim(), numero: Number(this.contingencia.numero) } } : {}),
                ...(this._forzarCredito ? { forzar_credito: true } : {}),
                // Factura: con o sin detracción, lo que decidió el cajero ('' = sin)
                ...(this.tdocod === '01' && CFG.detraccion ? { detraccion_codigo: this.detrUsar ? this.detr.codigo : '' } : {}),
                tdicod: this.cliente.tdicod,
                clinum: this.cliente.num.trim(),
                clinom: this.cliente.nom.trim(),
                clidir: this.cliente.dir.trim(),
                observaciones: this.observaciones.trim(),
                paga,
                // Montos sin comisión: el servidor calcula y suma la comisión de cada medio
                id_med_pag: medios.map(m => m.id),
                mon_med_pag: medios.map(m => this.montoDe(m)),
                op_med_pag: medios.map(m => String(m.operacion || '').trim()),
                // Descuento a la venta: el servidor revisa el permiso, el máximo y la clave, y lo reparte entre las líneas
                ...(this.montoDescuento > 0 ? { descuento_tipo: this.descuento.tipo, descuento_valor: Number(this.descuento.valor) } : {}),
                ...(this.montoDescuento > 0 || this.descuentoProductos > 0 ? { descuento_motivo: String(this.descuento.motivo).trim(), clave_admin: String(this.descuento.clave).trim() } : {}),
            };

            // La misma clave en cada reintento: si la venta ya se registró y no llegó la respuesta, no se duplica
            this._claveVenta ||= (crypto.randomUUID ? crypto.randomUUID() : Date.now() + '-' + Math.random().toString(36).slice(2));
            body.clave_venta = this._claveVenta;
            this.procesando = true;
            try {
                // Volvió el internet: primero suben las ventas hechas sin internet (pueden usar la misma serie)
                if (window.CajaOffline?.pcLocal?.() && (await CajaOffline.pendientes().catch(() => [])).some(v => v.estado === 'PENDIENTE')) {
                    await CajaOffline.sincronizar().catch(() => {});
                }
                const r = await fetch(this.edicion ? CFG.rutas.editar : CFG.rutas.registrar, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': CFG.csrf },
                    body: JSON.stringify(body),
                });
                if (r.status === 419) { this.aviso('La sesión expiró. Recarga la página (la venta se conserva).', 'error'); return; }
                if (r.status === 401) { window.location.reload(); return; }
                const d = await r.json();
                if (r.status === 422) { this.sonido(false); this.aviso(Object.values(d.errors)[0][0], 'error'); return; }
                // Cliente pasado de su límite de crédito: el administrador puede venderle igual
                if (d.credito_excedido && !body.forzar_credito && confirm(d.mensaje + '\n\n¿Venderle al crédito igual?')) {
                    this.procesando = false;
                    this._forzarCredito = true;
                    return this.registrar(imprimir);
                }
                if (d.estado !== 'success') { this.sonido(false); this.aviso(d.mensaje || 'No se pudo registrar la venta.', 'error'); return; }

                this.ultima = d;
                window.CajaOffline?.anotarNumero?.(d.numero).catch(() => {});
                this._claveVenta = null;
                this._forzarCredito = false;
                BUSQUEDAS.clear(); // el stock cambió
                this.sonido(true);
                if (this.edicion) {
                    // Corregida: se imprime si se pidió y se vuelve al Panel de Ventas
                    this.aviso(`✔ ${d.numero} corregida`, 'ok');
                    if (imprimir) await this.imprimirUltima();
                    setTimeout(() => { window.location.href = d.panel || CFG.rutas.panel; }, imprimir ? 2500 : 900);
                    return;
                }
                this.aviso(`✔ ${d.numero} registrada` + (d.vuelto > 0 ? ` · Vuelto ${this.soles(d.vuelto)}` : ''), 'ok');
                if (imprimir) this.imprimirUltima();
                if (this.clinicaId) {
                    // Atención cobrada: vuelve a la agenda de la clínica (ya no sale en "Por cobrar")
                    setTimeout(() => { window.location.href = CFG.agendaClinica; }, imprimir ? 2500 : 1200);
                    return;
                }
                this.nuevaVenta();
            } catch (e) {
                this.aviso('Error de conexión con el servidor. Intenta otra vez.', 'error');
            } finally {
                this.procesando = false;
            }
        },

        async imprimirUltima() {
            if (!this.ultima) return;
            // Primero directo a la impresora (sin vista previa); si el agente no está conectado, por el navegador
            const directo = await (window.TushpaImpresion ? TushpaImpresion.comprobante(this.ultima.id) : false);
            // Con impresora configurada nunca se muestra en pantalla: si el agente está apagado queda en cola
            if (directo) { this.aviso(`🖨 ${this.ultima.numero}: ${directo.mensaje || 'enviado a la impresora'}`, 'ok'); return; }
            // El ticket se imprime solo al cargar (imprimir=1) dentro de un iframe oculto
            this.$refs.impresion.src = this.ultima.ticket + '&imprimir=1&t=' + Date.now();
        },

        nuevaVenta() {
            // Pasando varios papeles seguidos: el siguiente número ya queda puesto
            if (this.contingencia.activa && Number(this.contingencia.numero) > 0) this.contingencia.numero = Number(this.contingencia.numero) + 1;
            this.carrito = [];
            this.observaciones = '';
            this.soltarProforma(false);
            this.clienteVarios();
            this.tdocod = CFG.tdocodPred;
            this.reiniciarPago();
            this.$nextTick(() => this.enfocarInicio());
        },

        cancelar() {
            if (this.edicion) {
                if (confirm('¿Salir sin guardar los cambios de ' + this.edicion.numero + '?')) window.location.href = CFG.rutas.panel;
                return;
            }
            if (this.carrito.length && !confirm('¿Cancelar esta venta? Se borrará el detalle.')) return;
            this.nuevaVenta();
        },

        // ---------- Proformas ----------
        itemsParaEnviar() {
            return this.carrito.map(it => ({ id: it.id, presentacion: it.presentacion || null, descripcion: it.descripcion.trim(),
                cantidad: it.cantidad, precio: it.precio, lote: it.lote || null, ...(it.control_serie ? { series: it.series } : {}),
                // Bonificación: va gratis (el precio queda como valor de referencia)
                ...(it.bonif && it.id ? { bonificacion: true } : {}),
                // Total redondeado (a mano o el automático de la sucursal): va como importe de la línea
                ...(!it.bonif && (it.porImporte || Math.abs(this.totalLineaDe(it) - redondear(it.cantidad * it.precio)) >= 0.005) ? { importe: this.totalLineaDe(it) } : {}),
                // Descuento a este producto (en soles): el servidor revisa el máximo y lo descuenta de la línea
                ...(this.descuentoDe(it) > 0 ? { descuento: this.descuentoDe(it) } : {}),
                // Línea libre: la unidad que eligió la caja (los productos usan la suya)
                ...(it.id ? {} : { umecod: it.umecod || 'NIU' }) }));
        },

        cargarProforma(pf) {
            this.carrito = pf.items.map(i => {
                if (!i.producto) {
                    // Línea libre, o producto que ya no se vende: queda como línea libre (no mueve stock)
                    return { key: this._sigKey++, id: null, codigo: '', descripcion: i.descripcion, cantidad: i.cantidad, precio: i.precio,
                             precioBase: i.precio, stock: null, flash: false, presentaciones: [], presentacion: null, factor: 1, control_serie: false, umecod: i.umecod || 'NIU',
                             importe: i.importe ?? null, porImporte: i.importe != null };
                }
                const pres = i.presentacion ? (i.producto.presentaciones || []).find(x => x.id === i.presentacion) : null;
                return { ...this.nuevoItem(i.producto, pres, { descripcion: i.descripcion, cantidad: i.cantidad, precio: i.precio, precioBase: i.precio, lote: i.lote || '' }),
                    importe: i.importe ?? null, porImporte: i.importe != null };
            });
            if (pf.items.some(i => i.no_disponible)) this.aviso('Algún producto de la proforma ya no está activo: quedó como línea libre.', 'error');
            this.observaciones = pf.observaciones || '';
            this.proformaId = pf.id;
            this.proformaNumero = pf.numero;
            if (pf.cliente && pf.cliente.num) this.usarCliente(pf.cliente);
            this.pedidoAbierto = pf.pedido || null;
            this.aviso(pf.pedido ? (CFG.modoPedido ? `Pedido N° ${pf.pedido} abierto` : `Pedido N° ${pf.pedido}: revisa y cobra (IMPRIMIR)`) : `Proforma ${pf.numero} abierta: edítala o cóbrala`, 'ok');
        },

        /** Caja: trae el pedido de hoy con ese número (sus productos y su cliente) para cobrarlo e imprimirlo */
        async buscarPedido() {
            const n = parseInt(String(this.numeroPedido).trim(), 10);
            if (!CFG.buscarPedido || this.buscandoPedido) return;
            if (!(n > 0)) { this.aviso('Escribe el número del pedido.', 'error'); return; }
            if (this.carrito.length && !confirm('Hay productos en el detalle. ¿Reemplazarlos por el pedido N° ' + n + '?')) return;
            this.buscandoPedido = true;
            try {
                const r = await fetch(CFG.buscarPedido + '?numero=' + n, { headers: { Accept: 'application/json' } });
                if (r.status === 401 || r.status === 419) { window.location.reload(); return; }
                const d = await r.json().catch(() => null);
                if (!d || !d.ok) { this.sonido(false); this.aviso(d?.mensaje || (d?.errors ? Object.values(d.errors)[0][0] : 'No se pudo traer el pedido.'), 'error'); return; }
                this.carrito = [];
                this.cargarProforma(d.pedido);
                this.numeroPedido = '';
                this.sonido(true);
            } catch (e) {
                this.aviso('Error de conexión con el servidor. Intenta otra vez.', 'error');
            } finally {
                this.buscandoPedido = false;
            }
        },

        /** Atención de la clínica por cobrar: sus líneas pendientes y el paciente como cliente (como una proforma) */
        cargarClinica(at) {
            this.carrito = at.items.map(i => {
                if (!i.producto) {
                    return { key: this._sigKey++, id: null, codigo: '', descripcion: i.descripcion, cantidad: i.cantidad, precio: i.precio,
                             precioBase: i.precio, stock: null, flash: false, presentaciones: [], presentacion: null, factor: 1, control_serie: false, umecod: i.umecod || 'NIU' };
                }
                return this.nuevoItem(i.producto, null, { descripcion: i.descripcion, cantidad: i.cantidad, precio: i.precio, precioBase: i.precio });
            });
            this.clinicaId = at.id;
            this.clinicaNombre = at.numero;
            if (at.cliente && at.cliente.num) this.usarCliente(at.cliente);
            this.aviso(`Atención de ${at.cliente?.nom || at.numero}: revisa y cobra`, 'ok');
        },

        /** Abre una venta del Panel de Ventas para corregirla: productos, cliente, comprobante y medios de pago */
        cargarEdicion(v) {
            this.edicion = v;
            this.carrito = v.items.map(i => {
                if (!i.producto) {
                    return { key: this._sigKey++, id: null, codigo: '', descripcion: i.descripcion, cantidad: i.cantidad, precio: i.precio,
                             precioBase: i.precio, stock: null, flash: false, presentaciones: [], presentacion: null, factor: 1, control_serie: false, umecod: i.umecod || 'NIU',
                             importe: i.importe ?? null, porImporte: i.importe != null };
                }
                const pres = i.presentacion ? (i.producto.presentaciones || []).find(x => x.id === i.presentacion) : null;
                return this.nuevoItem(i.producto, pres, { descripcion: i.descripcion, cantidad: i.cantidad, precio: i.precio, precioBase: i.precio, importe: i.importe ?? null, porImporte: i.importe != null,
                                                          ...(i.producto.control_serie ? { series: [...(i.series || [])] } : {}) });
            });
            if (v.items.some(i => i.no_disponible)) this.aviso('Algún producto de la venta ya no está activo: quedó como línea libre.', 'error');
            this.observaciones = v.observaciones || '';
            this.tdocod = v.tdocod;
            this.estadopago = v.estadopago;
            if (v.fecVen) this.fecVen = v.fecVen;
            if (v.cliente && v.cliente.num) this.usarCliente(v.cliente);
            // Medios como se cobraron; el último se ajusta solo si cambia el total
            const medios = v.medios.map(m => ({ ...(CFG.medios.find(x => x.id === m.id) || { id: m.id, nombre: 'Medio', comision: 0 }),
                                                monto: m.monto, operacion: m.operacion || '', auto: false }));
            if (medios.length) { medios[medios.length - 1].auto = true; this.medios = medios; }
            this.aviso(`Editando ${v.numero}: corrige y presiona REGISTRAR`, 'ok');
        },

        /** Tomar Pedido: el cliente ya no quiere el pedido abierto; queda anulado (su número no se vuelve a dar) */
        async anularPedido() {
            if (!CFG.anularPedido || !this.proformaId || this.procesando) return;
            if (!confirm('¿Anular el pedido N° ' + this.pedidoAbierto + '?')) return;
            this.procesando = true;
            try {
                const r = await fetch(CFG.anularPedido.replace(/\/0\/anular$/, '/' + this.proformaId + '/anular'), { method: 'POST',
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': CFG.csrf } });
                if (r.status === 401 || r.status === 419) { window.location.reload(); return; }
                const d = await r.json().catch(() => null);
                if (!d || !d.ok) { this.sonido(false); this.aviso(d?.mensaje || 'No se pudo anular el pedido.', 'error'); return; }
                this.sonido(true);
                this.aviso('✔ ' + d.mensaje, 'ok');
                this.nuevaVenta();
            } catch (e) {
                this.aviso('Error de conexión con el servidor. Intenta otra vez.', 'error');
            } finally {
                this.procesando = false;
            }
        },

        /** Deja de editar la proforma; el detalle queda como una venta nueva */
        soltarProforma(limpiarUrl = true) {
            this.proformaId = null;
            this.proformaNumero = '';
            this.pedidoAbierto = null;
            if (limpiarUrl || new URLSearchParams(location.search).has('proforma')) {
                history.replaceState(null, '', location.pathname);
            }
        },

        // ---------- Separar (apartado) ----------
        abrirSeparar() {
            if (!this.carrito.length) { this.aviso('Agrega los productos que el cliente quiere separar.', 'error'); return; }
            if (this.cliente.num.trim() === PORTADOR.num || !this.cliente.nom.trim()) { this.aviso('Para separar pon el DNI y el nombre del cliente.', 'error'); return; }
            const vence = new Date(Date.now() + CFG.separados.dias * 86400000).toISOString().slice(0, 10);
            const pred = CFG.medios.find(m => m.predeterminado) || CFG.medios[0];
            this.separado = { adelanto: '', medio: pred?.id ?? null, vence, telefono: '' };
            this.enfocar('separar-adelanto');
        },
        async separar(imprimir = true) {
            const s = this.separado;
            const adelanto = Number(s.adelanto) || 0;
            if (!(adelanto > 0)) { this.aviso('Escribe el adelanto que deja el cliente.', 'error'); return; }
            if (adelanto >= this.total) { this.aviso('Ese adelanto paga todo: mejor cóbralo y entrégalo.', 'error'); return; }
            if (!s.vence || s.vence <= CFG.hoy) { this.aviso('La fecha para recogerlo debe ser después de hoy.', 'error'); return; }
            // Lo mismo que se revisa al cobrar, menos los medios de pago (el adelanto es el pago de hoy)
            if (CFG.vendedores && CFG.vendedores.length && !this.vendedor) { this.aviso('Elige el vendedor que hizo la venta.', 'error'); return; }
            if (this.carrito.some(it => !it.descripcion.trim() || !(it.cantidad > 0) || !(it.precio > 0))) { this.aviso('Revisa los productos: cantidades y precios mayores a 0.', 'error'); return; }
            if (this.tdocod === '01' && !(this.cliente.tdicod === '6' && /^(10|15|17|20)\d{9}$/.test(this.cliente.num.trim()))) { this.aviso('La factura necesita un RUC válido.', 'error'); return; }
            this.procesando = true;
            try {
                const r = await fetch(CFG.separados.crear, {
                    method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': CFG.csrf },
                    body: JSON.stringify({
                        items: this.itemsParaEnviar(), vendedor: this.vendedor || null, tdocod: this.tdocod, fecEmi: CFG.hoy,
                        tdicod: this.cliente.tdicod, clinum: this.cliente.num.trim(), clinom: this.cliente.nom.trim(), clidir: this.cliente.dir.trim(),
                        observaciones: this.observaciones.trim(), adelanto, adelanto_medio: s.medio, vence: s.vence, telefono: String(s.telefono || '').trim() || null,
                    }),
                });
                if (r.status === 419) { this.aviso('La sesión expiró. Recarga la página.', 'error'); return; }
                const d = await r.json();
                if (r.status === 422) { this.sonido(false); this.aviso(Object.values(d.errors)[0][0], 'error'); return; }
                if (d.estado !== 'success') { this.sonido(false); this.aviso(d.mensaje || 'No se pudo separar.', 'error'); return; }
                this.sonido(true);
                this.separado = null;
                this.ultima = d.venta;
                BUSQUEDAS.clear(); // el stock cambió: lo separado ya no está disponible
                this.aviso(`📦 ${d.codigo} separado · falta ${this.soles(d.saldo)}`, 'ok');
                if (imprimir) this.imprimirUltima();
                this.nuevaVenta();
            } catch (e) {
                this.aviso('Error de conexión con el servidor. Intenta otra vez.', 'error');
            } finally {
                this.procesando = false;
            }
        },

        async guardarProforma() {
            if (this.procesando) return;
            if (!this.carrito.length) { this.aviso('Agrega productos a la proforma.', 'error'); return; }
            if (this.carrito.some(it => !it.descripcion.trim())) { this.aviso('Escribe la descripción de todas las líneas.', 'error'); return; }
            if (this.carrito.some(it => !(it.cantidad > 0) || (!(it.precio > 0) && !this.esTexto(it)))) { this.aviso('Revisa las cantidades y precios (deben ser mayores a 0).', 'error'); return; }
            if (this.carrito.every(it => this.esTexto(it))) { this.aviso('Las líneas libres en S/ 0 son solo texto: agrega al menos una con precio.', 'error'); return; }
            if (!this.cliente.num.trim() || !this.cliente.nom.trim()) { this.aviso('Completa el documento y el nombre del cliente.', 'error'); return; }

            this.procesando = true;
            try {
                const r = await fetch(CFG.rutas.proforma, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': CFG.csrf },
                    body: JSON.stringify({
                        id: this.proformaId, origen: CFG.modoPedido ? 'PEDIDO' : (CFG.farmacia ? 'FARMACIA' : 'PV'), items: this.itemsParaEnviar(),
                        tdicod: this.cliente.tdicod, clinum: this.cliente.num.trim(), clinom: this.cliente.nom.trim(),
                        clidir: this.cliente.dir.trim(), observaciones: this.observaciones.trim(),
                        // Sale sola en la impresora de caja (el vendedor que solo toma pedidos no imprime)
                        imprimir: !CFG.soloPedido,
                    }),
                });
                if (r.status === 419) { this.aviso('La sesión expiró. Recarga la página (el detalle se conserva).', 'error'); return; }
                if (r.status === 401) { window.location.reload(); return; }
                const d = await r.json();
                if (r.status === 422) { this.sonido(false); this.aviso(Object.values(d.errors)[0][0], 'error'); return; }
                if (d.estado !== 'success') { this.sonido(false); this.aviso(d.mensaje || 'No se pudo guardar la proforma.', 'error'); return; }

                this.ultimaProforma = d;
                this.sonido(true);
                // Tomar Pedido: el número del día, grande, para el cliente (no se imprime)
                if (CFG.modoPedido && d.pedido) this.pedidoGuardado = d;
                this.aviso(CFG.modoPedido && d.pedido ? `✔ Pedido N° ${d.pedido} guardado` : `✔ Proforma ${d.numero} ${d.editada ? 'actualizada' : 'guardada'}` + (d.impresora ? ` · impresa en ${d.impresora}` : ''), 'ok');
                this.nuevaVenta();
                // Como los comprobantes: con impresora de caja ya salió directo; sin impresora, por el navegador en el
                // formato de la sucursal (Ticket o A4). Para verla en pantalla está «Ver» en la última proforma.
                if (!CFG.soloPedido && !d.impresora) this.imprimirProforma();
            } catch (e) {
                this.aviso('Error de conexión con el servidor. Intenta otra vez.', 'error');
            } finally {
                this.procesando = false;
            }
        },

        imprimirProforma() {
            if (this.ultimaProforma) this.$refs.impresion.src = this.ultimaProforma.imprimir + '?imprimir=1&t=' + Date.now();
        },

        // ---------- Teclado ----------
        teclaGlobal(e) {
            // Caja en pausa: ningún atajo (F9, F10…) hace nada hasta que vuelva el cajero
            if (window.cajaEnPausa) return;
            if (this.elegir) {
                // Modal de presentación: flechas + Enter, o el número de la opción; Esc cancela
                const n = this.elegir.opciones.length;
                if (e.key === 'ArrowDown') { e.preventDefault(); this.elegirActivo = (this.elegirActivo + 1) % n; }
                else if (e.key === 'ArrowUp') { e.preventDefault(); this.elegirActivo = (this.elegirActivo - 1 + n) % n; }
                else if (e.key === 'Enter') { e.preventDefault(); this.elegirOpcion(this.elegirActivo); }
                else if (e.key === 'Escape') { e.preventDefault(); this.cerrarElegir(); }
                else if (/^[1-9]$/.test(e.key) && Number(e.key) <= n) { e.preventDefault(); this.elegirOpcion(Number(e.key) - 1); }
                return;
            }
            if (this.pedir) {
                if (e.key === 'Escape') { e.preventDefault(); this.cerrarPedir(); }
                if (e.key === 'F7') { e.preventDefault(); this.verOtrasTiendas(); }
                return;
            }
            if (e.key === 'F2') { e.preventDefault(); this.$refs.buscador.focus(); return; }
            if (e.key === 'F3' && document.getElementById('numero-pedido')) { e.preventDefault(); this.enfocar('numero-pedido'); return; }
            // Punto Venta IA: F4 = hablar
            if (e.key === 'F4' && this.iaEscuchar) { e.preventDefault(); this.iaEscuchar(); return; }
            if (e.key === 'F9') { e.preventDefault(); this.registrar(true); return; }
            if (e.key === 'F10') { e.preventDefault(); this.registrar(false); return; }
            if (e.key === 'F8') { e.preventDefault(); if (!this.edicion) this.guardarProforma(); return; }

            // Lector de barras con el foco fuera de los campos: teclas muy seguidas terminadas en Enter
            if (e.target.closest('input, textarea, select')) return;
            const ahora = Date.now();
            if (ahora - this._horaTecla > 60) this._teclas = '';
            this._horaTecla = ahora;
            if (e.key === 'Enter' && this._teclas.length >= 3) {
                e.preventDefault();
                const codigo = this._teclas;
                this._teclas = '';
                this.porCodigo(codigo).then(p => p ? this.agregar(p, false, this.presDeCodigo(p))
                    : (this.sonido(false), this.aviso(`El código ${codigo} no pertenece a ningún producto`, 'error')));
            } else if (e.key.length === 1) {
                this._teclas += e.key;
                // Teclas 1 a 9 = botones de más vendidos. El lector de barras teclea muy seguido: si llega otra tecla enseguida, no cuenta
                if (/^[1-9]$/.test(e.key) && this._teclas.length === 1 && (CFG.masVendidos || [])[e.key - 1]) {
                    const marca = ahora;
                    setTimeout(() => {
                        if (this._horaTecla === marca && this._teclas === e.key) { this._teclas = ''; this.tocarRapido(Number(e.key) - 1); }
                    }, 120);
                }
            }
        },

        /** Botón de más vendidos: entra directo con cantidad 1 (si tiene presentaciones, pregunta cuál) */
        rapidoTocado: null,
        tocarRapido(i) {
            const p = (CFG.masVendidos || [])[i];
            if (!p) return;
            this.agregar(p, false);
            this.rapidoTocado = i;
            clearTimeout(this._rapidoTimer);
            this._rapidoTimer = setTimeout(() => { this.rapidoTocado = null; }, 500);
            // Sin el foco en el buscador, las teclas 1 a 9 y el lector de barras siguen funcionando
            this.$nextTick(() => { if (document.activeElement === this.$refs.buscador) this.$refs.buscador.blur(); });
        },

        // ---------- Avisos y sonido ----------
        aviso(texto, tipo = 'info') {
            const id = Date.now() + Math.random();
            this.avisos.push({ id, texto, tipo });
            if (this.avisos.length > 3) this.avisos.shift();
            setTimeout(() => { this.avisos = this.avisos.filter(a => a.id !== id); }, tipo === 'error' ? 4500 : 2500);
        },

        sonido(ok) {
            try {
                this._audio = this._audio || new (window.AudioContext || window.webkitAudioContext)();
                const osc = this._audio.createOscillator();
                const gan = this._audio.createGain();
                osc.frequency.value = ok ? 1250 : 220;
                gan.gain.value = 0.06;
                osc.connect(gan).connect(this._audio.destination);
                osc.start();
                osc.stop(this._audio.currentTime + (ok ? 0.06 : 0.25));
            } catch (e) { /* sin audio */ }
        },
    }));
});
