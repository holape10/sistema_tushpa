{{-- Estado del formulario de producto (crear y editar): código de barras, imagen, equivalencia, presentaciones y precios dinámicos --}}
@php
    $p = $producto ?? null;
    $hora = fn($h) => $h ? substr($h, 0, 5) : '';
    $inicial = [
        'tipo' => (string) old('promocion', $p ? (int) $p->promocion : (in_array((int) request('tipo'), \App\Support\Rubros::tiposProducto(), true) ? (int) request('tipo') : 0)),
        'umecod' => old('umecod', $p->umecod ?? 'NIU'),
        'precio' => old('propun', $p ? (float) $p->propun : ''),
        'costo' => old('costo', $p ? (float) $p->costo : 0),
        'codigoBarra' => old('codigo_barra', $p->codigo_barra ?? ''),
        'imagen' => $p?->imagen_url,
        'fotosExtra' => $p ? array_map(fn ($r) => ['ruta' => $r, 'url' => asset($r)], $p->fotos_extra) : [],
        'umeEquivalente' => old('ume_equivalente', $p->ume_equivalente ?? ''),
        'factorEquivalente' => old('factor_equivalente', $p && $p->ume_equivalente ? (float) $p->factor_equivalente : ''),
        'presentaciones' => array_values(old('presentaciones', $p ? $p->presentaciones->map(fn($x) => [
            'id' => $x->id_presentacion, 'umecod' => $x->umecod, 'nombre' => $x->nombre,
            'factor' => (float) $x->factor, 'precio' => (float) $x->precio, 'codigo_barra' => $x->codigo_barra,
            'precio2' => (float) $x->precio2 ?: '', 'precio3' => (float) $x->precio3 ?: '', 'costo' => (float) $x->costo ?: '',
        ])->all() : [])),
        'precios' => array_values(old('precios', $p ? $p->preciosDinamicos->map(fn($r) => [
            'dia' => (int) $r->dia, 'hora_inicio' => $hora($r->hora_inicio), 'hora_fin' => $hora($r->hora_fin),
            'precio' => (float) $r->precio, 'activo' => (bool) $r->activo,
        ])->all() : [])),
        'unidades' => $unidades->pluck('umenom', 'umecod'),
    ];
@endphp
<script src="{{ asset('js/escaner-barras.js') }}?v={{ filemtime(public_path('js/escaner-barras.js')) }}"></script>
<script>
    function productoForm() {
        const ini = @json($inicial);
        let key = 1;
        // Las fotos adicionales nuevas (archivos de verdad, fuera de Alpine para que el navegador las acepte tal cual)
        const archivosExtra = [];
        return {
            ...ini,
            quitarImagen: false,
            vistaImagen: ini.imagen,
            fotosNuevas: [],
            quitarExtra: [],
            modalPrecios: false,
            presentaciones: ini.presentaciones.map(x => ({ key: key++, id: x.id ?? null, umecod: x.umecod || 'NIU', nombre: x.nombre || '',
                factor: x.factor ?? '', precio: x.precio ?? '', codigo_barra: x.codigo_barra || '',
                precio2: x.precio2 || '', precio3: x.precio3 || '', costo: x.costo || '' })),
            precios: ini.precios.map(r => ({ key: key++, dia: String(r.dia ?? 0), hora_inicio: r.hora_inicio || '', hora_fin: r.hora_fin || '',
                precio: r.precio ?? '', activo: r.activo === undefined ? true : (r.activo === true || r.activo === '1' || r.activo === 1) })),

            get conPresentaciones() { return @js(array_map('strval', \App\Models\Producto::CON_PRESENTACIONES)).includes(String(this.tipo)); },
            get usaEquivalente() { return this.tipo == '4' && !!this.umeEquivalente; },
            nombreUnidad(c) { return this.unidades[c] || c || ''; },
            soles(n) { return 'S/ ' + (Number(n) || 0).toFixed(2); },
            cruzaMedianoche(r) { return r.hora_inicio && r.hora_fin && r.hora_fin <= r.hora_inicio; },

            escanear(destino) {
                EscanerBarras.abrir(codigo => {
                    if (destino === 'producto') this.codigoBarra = codigo;
                    else destino.codigo_barra = codigo;
                });
            },

            // Fotos adicionales: cada vez que se eligen (o se toman con la cámara) se SUMAN a las anteriores, sin pasar de 3
            // entre las que ya tiene y las nuevas. Las nuevas se pueden quitar antes de guardar.
            elegirFotosExtra(e) {
                const libres = {{ \App\Models\Producto::MAX_IMAGENES - 1 }} - this.fotosExtra.length - archivosExtra.length;
                let archivos = [...e.target.files];
                if (archivos.some(a => a.size > 8 * 1024 * 1024)) {
                    alert('Cada foto debe pesar hasta 8 MB.');
                    archivos = archivos.filter(a => a.size <= 8 * 1024 * 1024);
                }
                if (archivos.length > libres) {
                    alert(libres > 0 ? 'Solo entran ' + libres + ' foto(s) más (4 en total con la principal).' : 'Ya tienes las 4 fotos (con la principal). Quita una para poner otra.');
                    archivos = archivos.slice(0, Math.max(0, libres));
                }
                archivosExtra.push(...archivos);
                this.fotosNuevas.push(...archivos.map(a => URL.createObjectURL(a)));
                this.sincronizarExtras(e.target);
            },
            quitarFotoNueva(i) {
                URL.revokeObjectURL(this.fotosNuevas[i]);
                archivosExtra.splice(i, 1);
                this.fotosNuevas.splice(i, 1);
                this.sincronizarExtras(this.$refs.fotosExtra);
            },
            // El campo del formulario lleva exactamente las fotos nuevas que se ven en pantalla
            sincronizarExtras(campo) {
                const dt = new DataTransfer();
                archivosExtra.forEach(a => dt.items.add(a));
                campo.files = dt.files;
            },
            quitarFotoExtra(f) {
                this.fotosExtra = this.fotosExtra.filter(x => x.ruta !== f.ruta);
                this.quitarExtra.push(f.ruta);
            },
            elegirImagen(e) {
                const archivo = e.target.files[0];
                if (!archivo) return;
                if (archivo.size > 8 * 1024 * 1024) { alert('La imagen pesa más de 8 MB. Elige una más liviana.'); e.target.value = ''; return; }
                this.vistaImagen = URL.createObjectURL(archivo);
                this.quitarImagen = false;
            },
            borrarImagen() {
                this.vistaImagen = null;
                this.quitarImagen = true;
                this.$refs.imagen.value = '';
            },

            agregarPresentacion() {
                this.presentaciones.push({ key: key++, id: null, umecod: this.tipo == '2' ? 'NIU' : 'BX', nombre: '', factor: '', precio: '', codigo_barra: '', precio2: '', precio3: '', costo: '' });
            },
            sugerido(pr) {
                const s = (Number(pr.factor) || 0) * (Number(this.precio) || 0);
                return s > 0 ? s.toFixed(2) : '0.00';
            },

            agregarPrecio() {
                this.precios.push({ key: key++, dia: '0', hora_inicio: '', hora_fin: '', precio: '', activo: true });
            },
        };
    }
</script>
