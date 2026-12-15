@extends('layouts.app')
@section('title', 'Vender pasajes')

@section('content')
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
@php
    use App\Support\AgenciaViajes;
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $modo = $config->modo_factura;
    $proveedoresJs = $proveedores->map(fn ($p) => ['id' => $p->id, 'nombre' => $p->nombre, 'tipo' => $p->tipo, 'comision_tipo' => $p->comision_tipo, 'comision_valor' => (float) $p->comision_valor])->values();
    $pasajerosOld = collect(old('pasajeros', []))->values();
@endphp
<div class="max-w-7xl mx-auto space-y-5">
    @include('empresas.partials.alert')

    @if ($proveedores->isEmpty())
        <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-2xl p-4 text-sm">
            Primero registra las empresas cuyos pasajes vendes.
            @if (auth()->user()->esAdmin())<a href="{{ route('agencia.proveedores') }}" class="font-bold underline">Empresas y comisiones</a>@endif
        </div>
    @endif

    <form method="POST" action="{{ route('agencia.vender') }}" class="bg-white rounded-2xl shadow-sm p-5 space-y-5"
        x-data="agenciaVenta({ proveedores: @js($proveedoresJs), cargo: {{ (float) $config->cargo_defecto }}, modo: @js($modo),
            pasajeros: @js($pasajerosOld), proveedor: @js(old('proveedor_id', '')), salida: @js(old('salida', '')) })">
        @csrf
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-xl font-black text-gray-800"><i class="fa-solid fa-plane-departure text-indigo-600"></i> Vender pasajes</h1>
            <span class="text-xs font-semibold px-3 py-1 rounded-full bg-indigo-50 text-indigo-700">{{ AgenciaViajes::MODOS[$modo] }}</span>
        </div>

        {{-- El viaje --}}
        <div class="grid sm:grid-cols-2 lg:grid-cols-6 gap-3">
            <label class="text-xs font-semibold text-gray-600 lg:col-span-2">Empresa
                <select name="proveedor_id" x-model="proveedor" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                    <option value="">Elegir…</option>
                    @foreach ($proveedores as $p)
                        <option value="{{ $p->id }}">{{ $p->nombre }} · {{ AgenciaViajes::TIPOS[$p->tipo][0] ?? $p->tipo }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-xs font-semibold text-gray-600">Origen<input name="origen" value="{{ old('origen') }}" required maxlength="80" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm uppercase"></label>
            <label class="text-xs font-semibold text-gray-600">Destino<input name="destino" value="{{ old('destino') }}" required maxlength="80" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm uppercase"></label>
            <label class="text-xs font-semibold text-gray-600">Código de reserva<input name="reserva" value="{{ old('reserva') }}" maxlength="30" placeholder="PNR" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm uppercase"></label>
            <div></div>
            <label class="text-xs font-semibold text-gray-600 lg:col-span-2">Salida<input type="datetime-local" name="salida" x-model="salida" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
            <label class="text-xs font-semibold text-gray-600">Vuelo / bus<input name="numero" value="{{ old('numero') }}" maxlength="30" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm uppercase"></label>
            <label class="text-xs font-semibold text-gray-600 lg:col-span-2">Regreso (opcional)<input type="datetime-local" name="regreso" value="{{ old('regreso') }}" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
            <label class="text-xs font-semibold text-gray-600">Vuelo / bus regreso<input name="numero_regreso" value="{{ old('numero_regreso') }}" maxlength="30" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm uppercase"></label>
        </div>

        {{-- Pasajeros --}}
        <div>
            <div class="flex items-center justify-between mb-2">
                <h2 class="font-bold text-gray-700">Pasajeros <span class="text-gray-400" x-text="'(' + pasajeros.length + ')'"></span></h2>
                <button type="button" @click="agregar()" class="px-3 h-9 rounded-xl bg-indigo-600 text-white text-sm font-semibold"><i class="fa-solid fa-user-plus"></i> Agregar</button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm min-w-[1050px]">
                    <thead class="text-xs text-gray-500 text-left">
                        <tr>
                            <th class="p-1 w-8">#</th><th class="p-1 w-32">Documento</th><th class="p-1 w-28">Número</th><th class="p-1">Nombre</th>
                            <th class="p-1 w-36">Nacimiento</th><th class="p-1 w-28">Tipo</th><th class="p-1 w-28">N° boleto</th>
                            <th class="p-1 w-24">Tarifa</th><th class="p-1 w-20">Tasas</th><th class="p-1 w-20">Cargo</th><th class="p-1 w-24 text-right">Total</th><th class="w-8"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(p, i) in pasajeros" :key="p.k">
                            <tr class="border-t align-top">
                                <td class="p-1 pt-3 text-gray-400" x-text="i + 1"></td>
                                <td class="p-1">
                                    <select :name="`pasajeros[${i}][tdicod]`" x-model="p.tdicod" class="w-full h-9 rounded-lg border-gray-300 text-sm">
                                        @foreach (AgenciaViajes::DOCUMENTOS as $cod => $nom)<option value="{{ $cod }}">{{ $nom }}</option>@endforeach
                                    </select>
                                </td>
                                <td class="p-1">
                                    <input :name="`pasajeros[${i}][doc]`" x-model="p.doc" :disabled="p.tdicod === '0'" :required="p.tdicod !== '0'" maxlength="20"
                                        @change="buscar(p)" @keydown.enter.prevent="buscar(p)" class="w-full h-9 rounded-lg border-gray-300 text-sm disabled:bg-gray-100">
                                    <p x-show="p.buscando" class="text-[11px] text-gray-400">Buscando…</p>
                                </td>
                                <td class="p-1"><input :name="`pasajeros[${i}][nombre]`" x-model="p.nombre" required maxlength="150" class="w-full h-9 rounded-lg border-gray-300 text-sm uppercase"></td>
                                <td class="p-1"><input type="date" :name="`pasajeros[${i}][fecha_nac]`" x-model="p.fecha_nac" @change="porEdad(p)" :required="p.tdicod === '0'" class="w-full h-9 rounded-lg border-gray-300 text-sm"></td>
                                <td class="p-1">
                                    <select :name="`pasajeros[${i}][tipo]`" x-model="p.tipo" class="w-full h-9 rounded-lg border-gray-300 text-sm">
                                        @foreach (AgenciaViajes::PASAJEROS as $cod => $nom)<option value="{{ $cod }}">{{ $nom }}</option>@endforeach
                                    </select>
                                </td>
                                <td class="p-1"><input :name="`pasajeros[${i}][boleto]`" x-model="p.boleto" maxlength="30" class="w-full h-9 rounded-lg border-gray-300 text-sm"></td>
                                <td class="p-1"><input type="number" step="0.01" min="0" :name="`pasajeros[${i}][tarifa]`" x-model="p.tarifa" class="w-full h-9 rounded-lg border-gray-300 text-sm"></td>
                                <td class="p-1"><input type="number" step="0.01" min="0" :name="`pasajeros[${i}][tasas]`" x-model="p.tasas" class="w-full h-9 rounded-lg border-gray-300 text-sm"></td>
                                <td class="p-1"><input type="number" step="0.01" min="0" :name="`pasajeros[${i}][cargo]`" x-model="p.cargo" class="w-full h-9 rounded-lg border-gray-300 text-sm"></td>
                                <td class="p-1 pt-3 text-right font-semibold" x-text="soles(totalDe(p))"></td>
                                <td class="p-1 pt-2"><button type="button" @click="pasajeros.splice(i, 1)" x-show="pasajeros.length > 1" class="text-red-500 px-1"><i class="fa-solid fa-xmark"></i></button></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap justify-end gap-x-6 gap-y-1 text-sm mt-3 text-gray-600">
                <span>Pasajes: <b x-text="soles(suma('pasaje'))"></b></span>
                <span>Cargos: <b x-text="soles(suma('cargo'))"></b></span>
                <span>Comisión: <b x-text="soles(suma('comision'))"></b></span>
                <span class="text-green-700">Ganancia: <b x-text="soles(suma('cargo') + suma('comision'))"></b></span>
                <span class="text-lg text-gray-900">Cobrar: <b x-text="soles(suma('pasaje') + suma('cargo'))"></b></span>
            </div>
            <p x-show="modo === 'SERVICIO'" class="text-right text-xs text-gray-500 mt-1">El comprobante sale solo por los cargos: <b x-text="soles(suma('cargo'))"></b>. El pasaje entra a caja aparte.</p>
        </div>

        {{-- Cobro --}}
        <div class="grid sm:grid-cols-2 lg:grid-cols-6 gap-3 border-t pt-4">
            <label class="text-xs font-semibold text-gray-600">Comprobante
                <select name="tdocod" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                    <option value="03" @selected(old('tdocod', '03') === '03')>Boleta</option>
                    <option value="01" @selected(old('tdocod') === '01')>Factura</option>
                    <option value="13" @selected(old('tdocod') === '13')>Nota de venta</option>
                </select>
            </label>
            <label class="text-xs font-semibold text-gray-600">DNI / RUC de quien paga<input name="clinum" x-model="clinum" @change="buscarCliente()" maxlength="11" placeholder="Si es otro" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
            <label class="text-xs font-semibold text-gray-600 lg:col-span-2">Nombre / razón social<input name="clinom" x-model="clinom" maxlength="200" placeholder="El primer pasajero, si se deja vacío" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm uppercase"></label>
            <label class="text-xs font-semibold text-gray-600 lg:col-span-2">Dirección<input name="clidir" x-model="clidir" maxlength="200" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm uppercase"></label>
            <label class="text-xs font-semibold text-gray-600">Celular<input name="telefono" value="{{ old('telefono') }}" maxlength="20" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
            <label class="text-xs font-semibold text-gray-600">Medio de pago
                <select name="id_med_pag" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                    @foreach ($medios as $m)<option value="{{ $m->id_med_pag }}" @selected((int) old('id_med_pag') === (int) $m->id_med_pag)>{{ $m->nom_med_pag }}</option>@endforeach
                </select>
            </label>
            <label class="text-xs font-semibold text-gray-600">N° operación<input name="operacion" value="{{ old('operacion') }}" maxlength="30" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
            <label class="text-xs font-semibold text-gray-600">Paga hoy (si es a cuenta)<input type="number" step="0.01" min="0" name="a_cuenta" value="{{ old('a_cuenta') }}" placeholder="Todo" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
            <label class="text-xs font-semibold text-gray-600 lg:col-span-2">Observación<input name="observacion" value="{{ old('observacion') }}" maxlength="300" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
        </div>
        <div class="flex justify-end">
            <button class="px-6 h-11 rounded-xl bg-green-600 text-white font-bold" @disabled($proveedores->isEmpty())><i class="fa-solid fa-check"></i> Vender</button>
        </div>
    </form>

    {{-- Ventas --}}
    <section class="bg-white rounded-2xl shadow-sm p-5">
        <form class="flex flex-wrap items-end gap-2 mb-3">
            <h2 class="font-bold text-gray-700 mr-auto">Ventas</h2>
            <input type="date" name="desde" value="{{ $desde }}" class="h-9 rounded-xl border-gray-300 text-sm">
            <input type="date" name="hasta" value="{{ $hasta }}" class="h-9 rounded-xl border-gray-300 text-sm">
            <input name="q" value="{{ $q }}" placeholder="Pasajero, DNI, boleto o reserva" class="h-9 rounded-xl border-gray-300 text-sm w-60">
            <button class="px-3 h-9 rounded-xl bg-gray-800 text-white text-sm"><i class="fa-solid fa-magnifying-glass"></i></button>
        </form>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-xs text-gray-500 text-left border-b">
                    <tr><th class="py-2">Fecha</th><th>Viaje</th><th>Empresa</th><th>Cliente</th><th class="text-center">Pas.</th><th>Comprobante</th><th class="text-right">Total</th><th class="text-right">Ganancia</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse ($ventas as $v)
                        <tr class="border-b {{ $v->anulada ? 'text-gray-400 line-through' : '' }}">
                            <td class="py-2 whitespace-nowrap">{{ \Carbon\Carbon::parse($v->created_at)->format('d/m H:i') }}</td>
                            <td>{{ mb_strtoupper($v->origen) }} → {{ mb_strtoupper($v->destino) }}<div class="text-xs text-gray-500">{{ \Carbon\Carbon::parse($v->salida)->format('d/m/Y H:i') }} {{ $v->reserva ? '· '.$v->reserva : '' }}</div></td>
                            <td>{{ $v->proveedor }}</td>
                            <td>{{ $v->clinom }}</td>
                            <td class="text-center">{{ $v->pasajeros }}</td>
                            <td>{{ $v->serdoc ? $v->serdoc.'-'.$v->numdoc : '—' }}</td>
                            <td class="text-right">{{ $soles($v->total) }}</td>
                            <td class="text-right text-green-700">{{ $soles($v->ganancia) }}</td>
                            <td class="text-right"><a href="{{ route('agencia.ver', $v->id) }}" class="text-indigo-600 px-2" title="Ver"><i class="fa-solid fa-eye"></i></a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="py-6 text-center text-gray-400">Sin ventas.</td></tr>
                    @endforelse
                </tbody>
            </table>
            @if ($ventas->count() >= AgenciaViajes::LISTA)
                <p class="text-xs text-gray-500 mt-2">Se muestran las últimas {{ AgenciaViajes::LISTA }}.</p>
            @endif
        </div>
    </section>
</div>

<script>
    function agenciaVenta({ proveedores, cargo, modo, pasajeros, proveedor, salida }) {
        let k = 0;
        const nuevo = (p = {}) => ({ k: ++k, tdicod: '1', doc: '', nombre: '', fecha_nac: '', tipo: 'ADULTO', boleto: '', tarifa: '', tasas: '', cargo: cargo || '', buscando: false, ...p });
        return {
            proveedores, modo, proveedor, salida, clinum: @js(old('clinum', '')), clinom: @js(old('clinom', '')), clidir: @js(old('clidir', '')),
            pasajeros: pasajeros.length ? pasajeros.map(p => nuevo(p)) : [nuevo()],
            agregar() { const u = this.pasajeros[this.pasajeros.length - 1]; this.pasajeros.push(nuevo({ tarifa: u?.tarifa || '', tasas: u?.tasas || '', cargo: u?.cargo ?? cargo })); },
            num(x) { return parseFloat(x) || 0 },
            soles(n) { return 'S/ ' + (Math.round(n * 100) / 100).toFixed(2) },
            totalDe(p) { return this.num(p.tarifa) + this.num(p.tasas) + this.num(p.cargo) },
            comision(p) {
                const e = this.proveedores.find(x => x.id == this.proveedor);
                if (!e) return 0;
                if (e.comision_tipo === 'PORCENTAJE') return Math.round(this.num(p.tarifa) * e.comision_valor) / 100;
                return e.comision_tipo === 'MONTO' ? e.comision_valor : 0;
            },
            suma(que) {
                return this.pasajeros.reduce((s, p) => s + (que === 'pasaje' ? this.num(p.tarifa) + this.num(p.tasas) : que === 'cargo' ? this.num(p.cargo) : this.comision(p)), 0);
            },
            porEdad(p) {
                if (!p.fecha_nac) return;
                const viaje = this.salida ? new Date(this.salida) : new Date();
                const n = new Date(p.fecha_nac + 'T00:00:00');
                let edad = viaje.getFullYear() - n.getFullYear();
                if (viaje.getMonth() < n.getMonth() || (viaje.getMonth() === n.getMonth() && viaje.getDate() < n.getDate())) edad--;
                p.tipo = edad < 2 ? 'INFANTE' : (edad < 12 ? 'NINO' : 'ADULTO');
            },
            async consultar(doc) {
                const r = await fetch(@js(url('/cobros/cliente')) + '/' + encodeURIComponent(doc), { headers: { Accept: 'application/json' } });
                return r.ok ? r.json() : {};
            },
            async buscar(p) {
                if (p.tdicod !== '1' || !/^\d{8}$/.test(p.doc) || p.nombre) return;
                p.buscando = true;
                try { const d = await this.consultar(p.doc); if (d.nom) { p.nombre = d.nom; if (d.nac) { p.fecha_nac = String(d.nac).slice(0, 10); this.porEdad(p); } } } catch (e) {}
                p.buscando = false;
            },
            async buscarCliente() {
                if (!/^(\d{8}|\d{11})$/.test(this.clinum)) return;
                try { const d = await this.consultar(this.clinum); if (d.nom) { this.clinom = d.nom; this.clidir = d.dir || this.clidir; } } catch (e) {}
            },
        };
    }
</script>
@endsection
