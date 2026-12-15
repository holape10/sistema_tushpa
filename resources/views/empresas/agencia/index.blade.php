@extends('layouts.app')
@section('title', 'Vender pasajes')

@section('content')
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
@php
    use App\Support\AgenciaViajes;
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $proveedoresJs = $proveedores->map(fn ($p) => ['id' => $p->id, 'comision_tipo' => $p->comision_tipo, 'comision_valor' => (float) $p->comision_valor])->values();
    $campo = 'mt-1 w-full h-12 rounded-xl border-gray-300 text-base';
    $verVentas = request()->hasAny(['q', 'desde', 'hasta']);
    $efectivo = $medios->first(fn ($m) => mb_strtoupper(trim((string) $m->nom_med_pag)) === 'EFECTIVO')?->id_med_pag;
@endphp
<div class="max-w-3xl mx-auto space-y-4" x-data="{ ver: @js($verVentas ? 'ventas' : 'vender') }">
    @include('empresas.partials.alert')

    <div class="grid grid-cols-2 gap-1 bg-gray-200/70 rounded-2xl p-1 font-bold">
        <button type="button" @click="ver = 'vender'" :class="ver === 'vender' ? 'bg-white shadow-sm text-indigo-700' : 'text-gray-500'" class="h-11 rounded-xl"><i class="fa-solid fa-plane-departure"></i> Vender</button>
        <button type="button" @click="ver = 'ventas'" :class="ver === 'ventas' ? 'bg-white shadow-sm text-indigo-700' : 'text-gray-500'" class="h-11 rounded-xl"><i class="fa-solid fa-list"></i> Ventas</button>
    </div>

    @if ($proveedores->isEmpty())
        <div class="bg-amber-50 border border-amber-200 text-amber-900 rounded-2xl p-4">
            Primero registra las empresas cuyos pasajes vendes.
            @if (auth()->user()->esAdmin())<a href="{{ route('agencia.proveedores') }}" class="font-bold underline">Registrar empresa</a>@endif
        </div>
    @elseif (! $turno)
        <div class="bg-amber-50 border border-amber-200 text-amber-900 rounded-2xl p-4">
            Abre tu caja antes de vender. <a href="{{ route('turnos.index') }}" class="font-bold underline">Abrir caja</a>
        </div>
    @endif

    <form method="POST" action="{{ route('agencia.vender') }}" x-show="ver === 'vender'" @if ($verVentas) x-cloak @endif class="space-y-4"
        x-data="agenciaVenta()" @submit="enviar($event)" @keydown.enter="if ($event.target.tagName === 'INPUT') $event.preventDefault()">
        @csrf
        <datalist id="lugares">@foreach ($lugares as $l)<option value="{{ $l }}"></option>@endforeach</datalist>

        {{-- 1. El viaje --}}
        <section class="bg-white rounded-2xl shadow-sm p-4 sm:p-5">
            <h2 class="font-black text-gray-800 text-lg mb-3">1. ¿A dónde viaja?</h2>
            <div class="grid grid-cols-2 gap-3">
                <label class="text-sm font-semibold text-gray-600">De<input name="origen" value="{{ old('origen') }}" list="lugares" required maxlength="80" placeholder="Lima" autocomplete="off" class="{{ $campo }}"></label>
                <label class="text-sm font-semibold text-gray-600">A<input name="destino" value="{{ old('destino') }}" list="lugares" required maxlength="80" placeholder="Cusco" autocomplete="off" class="{{ $campo }}"></label>
                <label class="text-sm font-semibold text-gray-600">Día<input type="date" x-model="dia" required class="{{ $campo }}"></label>
                <label class="text-sm font-semibold text-gray-600">Hora<input type="time" x-model="hora" required class="{{ $campo }}"></label>
                <input type="hidden" name="salida" :value="salida">
                <label class="text-sm font-semibold text-gray-600 col-span-2">Viaja con
                    <select name="proveedor_id" x-model="proveedor" required class="{{ $campo }}">
                        <option value="">Elige la empresa…</option>
                        @foreach ($proveedores as $p)<option value="{{ $p->id }}">{{ $p->nombre }}</option>@endforeach
                    </select>
                </label>
            </div>
            <button type="button" @click="masViaje = ! masViaje" class="mt-3 text-sm font-semibold text-indigo-600">
                <i class="fa-solid" :class="masViaje ? 'fa-chevron-up' : 'fa-plus'"></i> Regreso, vuelo y reserva
            </button>
            <div x-show="masViaje" x-cloak class="grid grid-cols-2 gap-3 mt-3">
                <label class="text-sm font-semibold text-gray-600">Código de reserva<input name="reserva" value="{{ old('reserva') }}" maxlength="30" class="{{ $campo }} uppercase"></label>
                <label class="text-sm font-semibold text-gray-600">N° de vuelo o bus<input name="numero" value="{{ old('numero') }}" maxlength="30" class="{{ $campo }} uppercase"></label>
                <label class="text-sm font-semibold text-gray-600">Regreso<input type="datetime-local" name="regreso" value="{{ old('regreso') }}" class="{{ $campo }}"></label>
                <label class="text-sm font-semibold text-gray-600">N° al regreso<input name="numero_regreso" value="{{ old('numero_regreso') }}" maxlength="30" class="{{ $campo }} uppercase"></label>
            </div>
        </section>

        {{-- 2. Los pasajeros --}}
        <section class="bg-white rounded-2xl shadow-sm p-4 sm:p-5">
            <h2 class="font-black text-gray-800 text-lg mb-3">2. ¿Quiénes viajan?</h2>
            <div class="space-y-3">
                <template x-for="(p, i) in pasajeros" :key="p.k">
                    <div class="rounded-2xl border border-gray-200 p-3 sm:p-4">
                        <div class="flex items-center justify-between gap-2 mb-2">
                            <span class="font-bold text-gray-700" x-text="'Pasajero ' + (i + 1)"></span>
                            <button type="button" x-show="pasajeros.length > 1" @click="pasajeros.splice(i, 1)" class="text-sm text-red-600 font-semibold px-2 py-1">Quitar</button>
                        </div>
                        <div class="flex flex-wrap gap-2 mb-3 text-sm font-semibold">
                            <template x-for="t in [['1', 'Con DNI'], ['0', 'Menor sin DNI'], ['7', 'Extranjero']]" :key="t[0]">
                                <button type="button" @click="documento(p, t[0])" x-text="t[1]" class="px-3 h-9 rounded-full border"
                                    :class="(p.tdicod === '4' ? '7' : p.tdicod) === t[0] ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-gray-300 text-gray-600'"></button>
                            </template>
                        </div>
                        <div class="grid grid-cols-2 sm:grid-cols-[150px_1fr_130px] gap-3">
                            <label class="text-sm font-semibold text-gray-600" x-show="p.tdicod === '1'">DNI
                                <input x-model="p.doc" @input="buscar(p)" :disabled="p.tdicod !== '1'" required inputmode="numeric" maxlength="8" pattern="\d{8}" title="8 números" autocomplete="off" class="{{ $campo }}">
                            </label>
                            <label class="text-sm font-semibold text-gray-600" x-show="p.tdicod === '0'">Nacimiento
                                <input type="date" x-model="p.fecha_nac" :disabled="p.tdicod !== '0'" required max="{{ now()->toDateString() }}" class="{{ $campo }}">
                            </label>
                            <label class="text-sm font-semibold text-gray-600" x-show="p.tdicod === '7' || p.tdicod === '4'">
                                <select x-model="p.tdicod" class="border-0 p-0 pr-7 h-5 text-sm font-semibold text-gray-600"><option value="7">Pasaporte</option><option value="4">Carné ext.</option></select>
                                <input x-model="p.doc" :disabled="p.tdicod !== '7' && p.tdicod !== '4'" required maxlength="20" autocomplete="off" class="{{ $campo }} uppercase">
                            </label>
                            <label class="text-sm font-semibold text-gray-600 order-last sm:order-none col-span-2 sm:col-span-1">Nombre completo
                                <input :name="`pasajeros[${i}][nombre]`" x-model="p.nombre" @input="p.auto = false" required maxlength="150" autocomplete="off" class="{{ $campo }} uppercase">
                                <span class="text-xs font-normal text-gray-500" x-show="p.aviso" x-text="p.aviso"></span>
                            </label>
                            <label class="text-sm font-semibold text-gray-600">Precio S/
                                <input type="number" inputmode="decimal" step="0.01" min="0.01" x-model="p.precio" required class="{{ $campo }} font-bold">
                            </label>
                        </div>
                        <p class="text-sm text-red-600 mt-2" x-show="num(p.precio) > 0 && tarifa(p) < 0" x-text="'El precio no cubre el cargo' + (num(p.tasas) ? ' y las tasas' : '') + ' (' + soles(num(p.cargo) + num(p.tasas)) + ').'"></p>
                        <div class="flex flex-wrap items-center justify-between gap-2 mt-2 text-xs text-gray-500">
                            <span x-show="num(p.precio) > 0 && tarifa(p) >= 0" x-text="detalle(p)"></span>
                            <button type="button" @click="p.mas = ! p.mas" class="ml-auto text-sm font-semibold text-indigo-600" x-text="p.mas ? 'Menos datos' : 'Más datos'"></button>
                        </div>
                        <div x-show="p.mas" class="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-2">
                            <label class="text-sm font-semibold text-gray-600">N° de boleto<input :name="`pasajeros[${i}][boleto]`" x-model="p.boleto" maxlength="30" class="{{ $campo }}"></label>
                            <label class="text-sm font-semibold text-gray-600">Mi cargo S/<input type="number" step="0.01" min="0" x-model="p.cargo" class="{{ $campo }}"></label>
                            <label class="text-sm font-semibold text-gray-600">Tasas S/<input type="number" step="0.01" min="0" x-model="p.tasas" class="{{ $campo }}"></label>
                            <label class="text-sm font-semibold text-gray-600" x-show="p.tdicod !== '0'">Nacimiento<input type="date" x-model="p.fecha_nac" max="{{ now()->toDateString() }}" class="{{ $campo }}"></label>
                        </div>
                        <input type="hidden" :name="`pasajeros[${i}][tdicod]`" :value="p.tdicod">
                        <input type="hidden" :name="`pasajeros[${i}][doc]`" :value="p.tdicod === '0' ? '' : p.doc">
                        <input type="hidden" :name="`pasajeros[${i}][fecha_nac]`" :value="p.fecha_nac">
                        <input type="hidden" :name="`pasajeros[${i}][tarifa]`" :value="tarifa(p).toFixed(2)">
                        <input type="hidden" :name="`pasajeros[${i}][tasas]`" :value="num(p.tasas).toFixed(2)">
                        <input type="hidden" :name="`pasajeros[${i}][cargo]`" :value="num(p.cargo).toFixed(2)">
                    </div>
                </template>
            </div>
            <p x-show="porcentaje()" x-cloak class="text-xs text-gray-500 mt-2">¿El pasaje incluye tasas? Ponlas en «Más datos»: no dan comisión.</p>
            <button type="button" @click="agregar()" class="mt-3 w-full h-12 rounded-xl border-2 border-dashed border-indigo-300 text-indigo-700 font-bold"><i class="fa-solid fa-user-plus"></i> Agregar otro pasajero</button>
        </section>

        {{-- 3. El cobro --}}
        <section class="bg-white rounded-2xl shadow-sm p-4 sm:p-5">
            <h2 class="font-black text-gray-800 text-lg mb-3">3. ¿Cómo paga?</h2>
            <input type="hidden" name="tdocod" :value="tdocod">
            <div class="grid grid-cols-3 gap-2 mb-3 text-sm font-bold">
                <template x-for="t in [['03', 'Boleta'], ['01', 'Factura'], ['13', 'Nota de venta']]" :key="t[0]">
                    <button type="button" @click="tdocod = t[0]" x-text="t[1]" class="h-11 rounded-xl border" :class="tdocod === t[0] ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-gray-300 text-gray-600'"></button>
                </template>
            </div>
            <div x-show="tdocod === '01' || otro" x-cloak class="grid sm:grid-cols-[170px_1fr] gap-3 mb-3">
                <label class="text-sm font-semibold text-gray-600"><span x-text="tdocod === '01' ? 'RUC' : 'DNI o RUC de quien paga'"></span>
                    <input name="clinum" x-model="clinum" @input="buscarCliente()" :disabled="tdocod !== '01' && ! otro" required inputmode="numeric" maxlength="11"
                        :pattern="tdocod === '01' ? '\\d{11}' : '\\d{8}|\\d{11}'" :title="tdocod === '01' ? '11 números' : 'DNI de 8 números o RUC de 11'" autocomplete="off" class="{{ $campo }}">
                </label>
                <label class="text-sm font-semibold text-gray-600"><span x-text="tdocod === '01' ? 'Razón social' : 'Nombre'"></span>
                    <input name="clinom" x-model="clinom" :disabled="tdocod !== '01' && ! otro" required maxlength="200" class="{{ $campo }} uppercase">
                </label>
                <label class="text-sm font-semibold text-gray-600 sm:col-span-2" x-show="tdocod === '01'">Dirección
                    <input name="clidir" x-model="clidir" :disabled="tdocod !== '01'" maxlength="200" class="{{ $campo }} uppercase">
                </label>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <label class="text-sm font-semibold text-gray-600">Paga con
                    <select name="id_med_pag" x-model="medio" class="{{ $campo }}">@foreach ($medios as $m)<option value="{{ $m->id_med_pag }}">{{ $m->nom_med_pag }}</option>@endforeach</select>
                </label>
                <label class="text-sm font-semibold text-gray-600">Celular (WhatsApp)<input name="telefono" value="{{ old('telefono') }}" inputmode="tel" maxlength="20" class="{{ $campo }}"></label>
                <label class="text-sm font-semibold text-gray-600 col-span-2" x-show="medio != efectivo" x-cloak>N° de operación<input name="operacion" value="{{ old('operacion') }}" :disabled="medio == efectivo" maxlength="30" class="{{ $campo }}"></label>
            </div>
            <div class="flex flex-wrap gap-x-5 gap-y-2 mt-3 text-sm text-gray-700">
                <label class="flex items-center gap-2"><input type="checkbox" x-model="parte" class="rounded w-5 h-5"> Paga solo una parte</label>
                <label class="flex items-center gap-2" x-show="tdocod !== '01'"><input type="checkbox" x-model="otro" class="rounded w-5 h-5"> Paga otra persona</label>
                <label class="flex items-center gap-2"><input type="checkbox" x-model="nota" class="rounded w-5 h-5"> Poner una nota</label>
            </div>
            <div x-show="parte" x-cloak class="mt-3">
                <label class="text-sm font-semibold text-gray-600">¿Cuánto paga hoy? S/
                    <input type="number" inputmode="decimal" step="0.01" min="0.01" name="a_cuenta" x-model="aCuenta" :disabled="! parte" required class="{{ $campo }} font-bold">
                </label>
                <p class="text-sm mt-1" :class="debe() > 0 ? 'text-gray-600' : 'text-red-600'" x-show="num(aCuenta) > 0" x-text="debe() > 0 ? 'Queda debiendo ' + soles(debe()) : 'Eso ya cubre todo: quita «Paga solo una parte».'"></p>
            </div>
            <label x-show="nota" x-cloak class="block mt-3 text-sm font-semibold text-gray-600">Nota<input name="observacion" value="{{ old('observacion') }}" :disabled="! nota" maxlength="300" class="{{ $campo }}"></label>
        </section>

        {{-- Total y cobrar: siempre a la vista --}}
        <div class="sticky bottom-0 z-10 bg-white rounded-2xl shadow-lg border border-gray-200 p-3 sm:p-4 flex items-center justify-between gap-3">
            <div class="min-w-0">
                <p class="text-2xl font-black text-gray-900" x-text="soles(total())"></p>
                <p class="text-xs text-gray-500" x-text="pasajeros.length + (pasajeros.length === 1 ? ' pasajero' : ' pasajeros') + (total() > 0 ? ' · ganas ' + soles(ganancia()) : '')"></p>
            </div>
            <button class="px-7 sm:px-10 h-14 rounded-2xl bg-green-600 text-white text-lg font-black disabled:opacity-50" :disabled="enviando || @js($proveedores->isEmpty() || ! $turno)" x-text="enviando ? 'Guardando…' : 'Cobrar'">Cobrar</button>
        </div>
    </form>

    {{-- Ventas --}}
    <section class="bg-white rounded-2xl shadow-sm p-4 sm:p-5" x-show="ver === 'ventas'" @unless ($verVentas) x-cloak @endunless>
        <form class="grid grid-cols-2 sm:flex gap-2 mb-3">
            <input name="q" value="{{ $q }}" placeholder="Nombre, DNI, boleto o reserva" class="col-span-2 sm:flex-1 h-11 rounded-xl border-gray-300">
            <input type="date" name="desde" value="{{ $desde }}" class="h-11 rounded-xl border-gray-300 text-sm">
            <input type="date" name="hasta" value="{{ $hasta }}" class="h-11 rounded-xl border-gray-300 text-sm">
            <button class="col-span-2 px-5 h-11 rounded-xl bg-gray-800 text-white font-semibold">Buscar</button>
        </form>
        <div class="divide-y">
            @forelse ($ventas as $v)
                <a href="{{ route('agencia.ver', $v->id) }}" class="flex items-center justify-between gap-3 py-3 {{ $v->anulada ? 'opacity-50 line-through' : '' }}">
                    <div class="min-w-0">
                        <p class="font-bold text-gray-800 truncate">{{ $v->clinom }}</p>
                        <p class="text-sm text-gray-600">{{ mb_strtoupper($v->origen) }} → {{ mb_strtoupper($v->destino) }} · {{ \Carbon\Carbon::parse($v->salida)->format('d/m/Y H:i') }}</p>
                        <p class="text-xs text-gray-500">{{ $v->proveedor }} · {{ $v->pasajeros }} pas.{{ $v->serdoc ? ' · '.$v->serdoc.'-'.$v->numdoc : '' }}{{ $v->reserva ? ' · '.$v->reserva : '' }}</p>
                    </div>
                    <div class="text-right shrink-0">
                        <p class="font-black text-gray-900">{{ $soles($v->total) }}</p>
                        <p class="text-xs text-gray-500">{{ \Carbon\Carbon::parse($v->created_at)->format('d/m H:i') }}</p>
                        @if ($v->saldo_pasaje > 0 && ! $v->anulada)<p class="text-xs font-bold text-red-600">Debe {{ $soles($v->saldo_pasaje) }}</p>@endif
                    </div>
                </a>
            @empty
                <p class="py-8 text-center text-gray-400">Sin ventas en estas fechas.</p>
            @endforelse
        </div>
        @if ($ventas->count() >= AgenciaViajes::LISTA)
            <p class="text-xs text-gray-500 mt-2">Se muestran las últimas {{ AgenciaViajes::LISTA }}.</p>
        @endif
    </section>
</div>

<script>
    function agenciaVenta() {
        const cargo = {{ (float) $config->cargo_defecto }};
        const num = x => parseFloat(x) || 0;
        const centavos = n => Math.round(n * 100) / 100;
        let k = 0;
        // Se escribe un solo precio (lo que paga el pasajero); la tarifa de la empresa es lo que queda sin las tasas ni el cargo
        const nuevo = (p = {}) => ({ k: ++k, tdicod: '1', doc: '', nombre: '', fecha_nac: '', boleto: '', precio: '', tasas: '', cargo: cargo || '', mas: false, auto: false, aviso: '', ...p });
        const anteriores = @js(collect(old('pasajeros', []))->values())
            .map(p => nuevo({ ...p, tdicod: String(p.tdicod ?? '1'), doc: p.doc ?? '', fecha_nac: p.fecha_nac ?? '', boleto: p.boleto ?? '',
                precio: centavos(num(p.tarifa) + num(p.tasas) + num(p.cargo)), mas: !! (p.boleto || num(p.tasas)) }));
        const [dia, hora] = @js((string) old('salida', '')).split('T');
        return {
            proveedores: @js($proveedoresJs), proveedor: @js((string) old('proveedor_id', $proveedores->count() === 1 ? $proveedores->first()->id : '')),
            dia: dia || '', hora: hora || '', masViaje: @js((bool) (old('regreso') || old('numero') || old('reserva') || old('numero_regreso'))),
            pasajeros: anteriores.length ? anteriores : [nuevo()],
            tdocod: @js(old('tdocod', '03')), clinum: @js(old('clinum', '') ?? ''), clinom: @js(old('clinom', '') ?? ''), clidir: @js(old('clidir', '') ?? ''),
            medio: @js((string) old('id_med_pag', $medios->first()?->id_med_pag)), efectivo: @js((string) $efectivo),
            parte: @js((bool) old('a_cuenta')), aCuenta: @js(old('a_cuenta', '') ?? ''), otro: @js(old('tdocod') !== '01' && (bool) old('clinum')), nota: @js((bool) old('observacion')),
            enviando: false, num,
            get salida() { return this.dia && this.hora ? this.dia + 'T' + this.hora : '' },
            soles(n) { return 'S/ ' + centavos(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) },
            agregar() {
                const u = this.pasajeros[this.pasajeros.length - 1];
                this.pasajeros.push(nuevo({ precio: u?.precio || '', tasas: u?.tasas || '', cargo: u?.cargo ?? cargo }));
            },
            documento(p, tipo) { if (p.tdicod !== tipo) Object.assign(p, { tdicod: tipo, doc: '', fecha_nac: '', aviso: '', nombre: p.auto ? '' : p.nombre, auto: false }) },
            tarifa(p) { return centavos(num(p.precio) - num(p.tasas) - num(p.cargo)) },
            comision(p) {
                const e = this.proveedores.find(x => x.id == this.proveedor);
                if (! e) return 0;
                if (e.comision_tipo === 'PORCENTAJE') return centavos(Math.max(0, this.tarifa(p)) * e.comision_valor / 100);
                return e.comision_tipo === 'MONTO' ? e.comision_valor : 0;
            },
            porcentaje() { return this.proveedores.some(x => x.id == this.proveedor && x.comision_tipo === 'PORCENTAJE') },
            detalle(p) {
                const partes = ['Pasaje ' + this.soles(this.tarifa(p))];
                if (num(p.tasas)) partes.push('tasas ' + this.soles(num(p.tasas)));
                if (num(p.cargo)) partes.push('mi cargo ' + this.soles(num(p.cargo)));
                return partes.length > 1 ? partes.join(' + ') : '';
            },
            total() { return centavos(this.pasajeros.reduce((s, p) => s + num(p.precio), 0)) },
            ganancia() { return centavos(this.pasajeros.reduce((s, p) => s + num(p.cargo) + this.comision(p), 0)) },
            debe() { return centavos(this.total() - num(this.aCuenta)) },
            enviar(e) {
                if (this.enviando || this.pasajeros.some(p => this.tarifa(p) < 0) || (this.parte && this.debe() <= 0)) { e.preventDefault(); return; }
                this.enviando = true;
            },
            async consultar(doc) {
                try {
                    const r = await fetch(@js(url('/cobros/cliente')) + '/' + encodeURIComponent(doc), { headers: { Accept: 'application/json' } });
                    return r.ok ? await r.json() : {};
                } catch (e) { return {} }
            },
            async buscar(p) {
                if (p.auto) { p.nombre = ''; p.fecha_nac = ''; p.auto = false; }
                p.aviso = '';
                if (! /^\d{8}$/.test(p.doc)) return;
                const doc = p.doc;
                p.aviso = 'Buscando…';
                const d = await this.consultar(doc);
                if (p.doc !== doc) return;
                p.aviso = d.nom || p.nombre ? '' : 'No se encontró: escribe el nombre.';
                if (d.nom && ! p.nombre) Object.assign(p, { nombre: d.nom, fecha_nac: d.nac ? String(d.nac).slice(0, 10) : p.fecha_nac, auto: true });
            },
            async buscarCliente() {
                const doc = this.clinum;
                if (! /^(\d{8}|\d{11})$/.test(doc)) return;
                const d = await this.consultar(doc);
                if (this.clinum === doc && d.nom) { this.clinom = d.nom; this.clidir = d.dir || ''; }
            },
        };
    }
    // Si se vuelve con «Atrás», el botón no se queda en «Guardando…»
    window.addEventListener('pageshow', e => { if (e.persisted) location.reload() });
</script>
@endsection
