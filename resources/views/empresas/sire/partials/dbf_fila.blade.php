{{--
    Un comprobante de la propuesta tal como va al .dbf: si se lleva, sus montos, sus cuentas y (en compras) lo que se
    compró con la cuenta de cada línea y su PDF. Lo usan "Contabilidad (DBF)" y "Compras con detalle".
    Variables: $c (de SireDbf::delPeriodo), $compras, $tipos, $cfg (cuentas por defecto)
--}}
@php
    $m = $c['montos'];
    // En compras se edita la base y el IGV de cada destino (IGV_1, IGV_2, IGV_3); el ISC va en "otros"
    if ($compras) {
        $m = collect(\App\Support\Contabilidad\SireDbf::MONTOS_COMPRA)->mapWithKeys(fn ($k) => [$k => (float) ($m[$k] ?? 0)])->all();
        $m['otros'] = round($m['otros'] + $m['isc'], 2);
        $m['isc'] = 0;
    }
    $sinCuenta = $compras && ($c['sinCtaCargo'] ?? false) ? 1 : 0;
    $xmlId = $c['xml_id'] ?? ($c['lineas'][0]->compra_xml_id ?? null);
    $centros = $compras ? \App\Support\Contabilidad\CuentasCompras::centros((string) auth()->user()->IdEmpresa) : [];
    $datosFila = ['clave' => $c['clave'], 'excluido' => $c['excluido'], 'ctacargo' => $c['ctacargo'], 'ctaabono' => $c['ctaabono'], 'ctacance' => $c['ctacance'] ?? '', 'mpago' => $c['mpago'] ?? '', 'fepago' => $c['fepago'] ?? '', 'ccosto' => $c['ccosto'] ?? '',
        'fpago' => $c['fpago'] ?? '01', 'ncheque' => $c['ncheque'] ?? '',
        'montos' => $m, 'diferencia' => $c['diferencia'], 'alerta' => $c['alerta'] ?? null, 'editado' => $c['editado'], 'redondeo' => $c['redondeo'],
        'xml' => (bool) $c['lineas'], 'sinCuenta' => $sinCuenta, 'moneda' => $c['moneda'], 'tipo' => $c['tipo'],
        'xml_dif' => $c['xml_dif'] ?? null,
        // Su asiento contable (provisión, pago o cobranza y destino), como va a asiento / asiento5
        'asiento' => \App\Support\Contabilidad\SireAsientos::paraPantalla((string) auth()->user()->IdEmpresa, $compras ? 'compras' : 'ventas', $c),
        'buscar' => mb_strtolower($c['serie'].'-'.$c['numero'].' '.$c['serie'].'-'.str_pad($c['numero'], 8, '0', STR_PAD_LEFT).' '.$c['numero'].' '.$c['ruc'].' '.$c['nombre'])];
    $soles = fn ($n) => number_format((float) $n, 2);
@endphp
<section class="bg-white rounded-2xl shadow-sm overflow-hidden" x-data="filaDbf(@js($datosFila))" x-show="visible(fila)"
         :class="{ 'opacity-50': fila.excluido, 'ring-2 ring-rose-300': !fila.excluido && (Math.abs(fila.diferencia) >= 0.01 || fila.alerta) }">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 px-4 pt-1 pb-1">
        <label class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-500 cursor-pointer" title="Llevar al .dbf">
            <input type="checkbox" :checked="!fila.excluido" @change="fila.excluido = !$event.target.checked; guardar({ excluido: fila.excluido })" class="rounded text-indigo-600">
            Llevar
        </label>
        <span class="font-bold whitespace-nowrap">{{ $c['serie'] }}-{{ $c['numero'] }}</span>
        <span class="text-xs text-slate-400 whitespace-nowrap">{{ $tipos[$c['tipo']] ?? 'Tipo '.$c['tipo'] }} · {{ $c['fecha'] ? date('d/m/Y', strtotime($c['fecha'])) : '' }}</span>
        {{-- En dólares: que se vea (los montos de abajo están en esa moneda) --}}
        @if ($c['moneda'] !== 'PEN')
            <span class="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-extrabold text-amber-800" title="Los montos están en {{ $c['moneda'] }}">{{ $c['moneda'] === 'USD' ? 'US$ DÓLARES' : $c['moneda'] }} · TC {{ $c['tc'] }} · <span x-text="'= ' + soles((Number(fila.montos.total) || 0) * {{ (float) $c['tc'] }})"></span></span>
            {{-- SUNAT (o una edición) lo tenía en soles: se pasó a dólares, como su XML --}}
            @if ($c['de_soles'] ?? null)<span class="text-[11px] font-semibold text-sky-700" title="Los montos venían en soles; se pasaron a dólares con el TC {{ $c['tc'] }}">venía en S/ {{ number_format((float) $c['de_soles'], 2) }} → en dólares, como su XML</span>@endif
        @endif
        <span class="flex-1 min-w-[180px] text-sm text-slate-700">{{ $c['nombre'] }} <span class="text-xs text-slate-400">{{ $c['ruc'] }}</span>
            @if ($s = ($ssco ?? [])[$c['ruc']] ?? null)<span class="ml-1 rounded bg-rose-600 px-1.5 text-[10px] font-black text-white" title="{{ \App\Support\Sunat\Ssco::NOMBRES[$s->tipo] }}: no da crédito fiscal">⛔ SSCO</span>@endif
            @if ($c['anulado'])<span class="ml-1 rounded bg-slate-200 px-1.5 text-[11px] font-bold text-slate-600">ANULADO</span>@endif
            {{-- Agregado a mano (SUNAT aún no lo tiene) o ya agregado en otro mes --}}
            @if (! empty($c['manual']))
                <span class="ml-1 rounded bg-indigo-100 px-1.5 text-[11px] font-bold text-indigo-700" title="Agregado a mano: SUNAT aún no lo tiene en la propuesta">MANUAL</span>
                <button type="button" onclick="sireQuitarManual(@js(route('sire.dbf.quitar_manual', $c['manual'])), @js($c['serie'].'-'.$c['numero']))"
                        class="ml-1 text-[11px] font-bold text-rose-600 hover:underline">Borrar</button>
            @endif
            @if (! empty($c['yaManual']))
                <span class="ml-1 rounded bg-amber-100 px-1.5 text-[11px] font-bold text-amber-800">Ya se agregó a mano en {{ substr($c['yaManual'], 4, 2) }}/{{ substr($c['yaManual'], 0, 4) }}: no se lleva</span>
            @endif</span>
        @if ($compras || $c['lineas'])
            @if ($c['lineas'])
                <span x-show="fila.sinCuenta" class="rounded-full bg-rose-100 px-2 py-0.5 text-[11px] font-bold text-rose-700" x-text="'Sin Cta. cargo'"></span>
                @if ($xmlId)
                    <a href="{{ route($compras ? 'sire.detalle.pdf' : 'sire.ventas.pdf', $xmlId) }}" target="_blank" class="text-xs font-bold text-slate-600 hover:text-indigo-700">📄 PDF</a>
                @endif
                <button type="button" @click="detalle = !detalle" class="text-xs font-bold text-indigo-700 hover:underline" x-text="detalle ? 'Ocultar detalle' : 'Ver detalle ({{ count($c['lineas']) }})'"></button>
            @else
                <span class="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-bold text-amber-800">sin XML</span>
            @endif
        @endif
        <button type="button" x-show="fila.asiento.lineas.length || fila.asiento.errores.length" @click="verAsiento = !verAsiento" class="text-xs font-bold hover:underline"
                :class="fila.asiento.errores.length ? 'text-rose-600' : 'text-indigo-700'"
                x-text="verAsiento ? 'Ocultar asiento' : '📒 Ver asiento' + (fila.asiento.errores.length ? ' ⚠' : '')"></button>
        <span x-show="guardando" class="text-[11px] text-slate-400">Guardando…</span>
    </div>

    <div class="grid grid-cols-2 sm:grid-cols-4 {{ $compras ? 'lg:grid-cols-[repeat(9,minmax(0,1fr))_minmax(4.75rem,0.8fr)_repeat(3,minmax(0,1fr))]' : 'lg:grid-cols-[repeat(12,minmax(0,1fr))]' }} gap-x-2 gap-y-1 px-4 pb-1 text-xs">
        @if ($compras)
            @foreach (['base_dg' => ['BI Gravado DG', ''], 'igv_dg' => ['IGV / IPM DG', 'bg-indigo-50/60'], 'base_dgng' => ['BI Gravado DGNG', ''],
                'igv_dgng' => ['IGV / IPM DGNG', 'bg-indigo-50/60'], 'base_dng' => ['BI Gravado DNG', ''], 'igv_dng' => ['IGV / IPM DNG', 'bg-indigo-50/60'],
                'no_gravado' => ['Valor Adq. NG', ''], 'otros' => ['ISC / Otros Trib.', ''], 'total' => ['Total CP', '']] as $k => [$texto, $fondo])
                <label class="font-semibold text-slate-500 whitespace-nowrap"><span class="lg:hidden">{{ $texto }}</span>
                    <input type="number" step="0.01" :value="dos(fila.montos.{{ $k }})" @change="fila.montos.{{ $k }} = Number($event.target.value) || 0; $event.target.value = dos(fila.montos.{{ $k }}); cambiarMontos()"
                           class="block mt-0.5 lg:mt-0 w-full h-8 rounded-lg border-slate-300 px-2 text-right text-sm text-slate-900 {{ $fondo }} {{ $k === 'total' ? 'font-extrabold' : 'font-semibold' }} [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"></label>
            @endforeach
        @else
            {{-- Ventas: lo que va en tienfact (GRAVADA, IGV, EXONERADA, INAFECTA, EXPORTA, ISC, IBOLSAS, OTROS, TOTAL) --}}
            @foreach (['gravada' => ['BI Gravada', ''], 'igv' => ['IGV / IPM', 'bg-indigo-50/60'], 'exonerada' => ['Mto. Exonerado', ''], 'inafecta' => ['Mto. Inafecto', ''],
                'exporta' => ['Valor Fact. Exportación', ''], 'isc' => ['ISC', ''], 'icbper' => ['ICBPER', ''], 'otros' => ['Otros Tributos', ''], 'total' => ['Total CP', '']] as $k => [$texto, $fondo])
                <label class="font-semibold text-slate-500 whitespace-nowrap"><span class="lg:hidden">{{ $texto }}</span>
                    <input type="number" step="0.01" :value="dos(fila.montos.{{ $k }})" @change="fila.montos.{{ $k }} = Number($event.target.value) || 0; $event.target.value = dos(fila.montos.{{ $k }}); cambiarMontos()"
                           class="block mt-0.5 lg:mt-0 w-full h-8 rounded-lg border-slate-300 px-2 text-right text-sm text-slate-900 {{ $fondo }} {{ $k === 'total' ? 'font-extrabold' : 'font-semibold' }} [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"></label>
            @endforeach
        @endif
        {{-- Forma de pago (FPAGO): 01 contado, 02 crédito --}}
            <label class="font-semibold text-slate-500"><span class="lg:hidden">F. pago</span>
                <select x-model="fila.fpago" @change="guardar({ fpago: fila.fpago })" class="block mt-0.5 lg:mt-0 w-full h-8 rounded-lg border-slate-300 pl-2 pr-6 text-xs">
                    @foreach (\App\Support\Contabilidad\SireDbf::FORMAS_PAGO as $codigo => $nombre)<option value="{{ $codigo }}">{{ mb_substr($nombre, 0, 4) }}</option>@endforeach
                </select></label>
        <label class="font-semibold text-slate-500"><span class="lg:hidden">Cta. cargo</span>
            <input type="text" maxlength="12" list="plan_cuentas" x-model="fila.ctacargo" @change="cambiarCargo()"
                   class="block mt-0.5 lg:mt-0 w-full h-8 rounded-lg border-slate-300 text-sm font-mono"></label>
        @if ($compras)
            {{-- Centro de costo (almaingr.IMP7): obligatorio en cuentas de gasto 62–68 --}}
            <label class="font-semibold text-slate-500"><span class="lg:hidden">C. costo</span>
                <select x-model="fila.ccosto" @change="guardar({ ccosto: fila.ccosto })" :disabled="!requiereCC(fila.ctacargo)" data-corto
                        :class="!requiereCC(fila.ctacargo) ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : (fila.ccosto ? '' : 'bg-rose-50 border-rose-300')"
                        class="block mt-0.5 lg:mt-0 w-full h-8 rounded-lg border-slate-300 pl-1 pr-4 text-sm text-center [text-align-last:center] [background-position:right_0.1rem_center]">
                    <option value="" data-corto="—" data-largo="—">—</option>
                    @foreach ($centros as $codigo => $nombre)<option value="{{ $codigo }}" data-corto="{{ $codigo }}" data-largo="{{ $codigo }} {{ $nombre }}">{{ $codigo }}</option>@endforeach
                </select></label>
        @endif
        <label class="font-semibold text-slate-500"><span class="lg:hidden">Cta. abono</span>
            <input type="text" maxlength="12" list="plan_cuentas" x-model="fila.ctaabono" @change="guardar({ ctaabono: fila.ctaabono })"
                   class="block mt-0.5 lg:mt-0 w-full h-8 rounded-lg border-slate-300 text-sm font-mono"></label>
    </div>

    {{-- Cancelación (debajo de la provisión, en otro color): al contado, medio de pago, N° de operación, fecha y cuenta.
         En ventas la cuenta va en tienfact.NUMERO --}}
        <div class="mx-4 mb-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 rounded-lg px-3 py-0.5 text-xs"
             :class="fila.fpago === '01' ? (faltaOperacion() ? 'bg-rose-50 ring-1 ring-rose-200' : 'bg-emerald-50 ring-1 ring-emerald-100') : 'bg-slate-50 ring-1 ring-slate-200'">
            <span class="font-bold" :class="fila.fpago === '01' ? 'text-emerald-800' : 'text-slate-500'">💳 Cancelación</span>
            <span x-show="fila.fpago !== '01'" class="text-slate-500">Crédito</span>
            <div x-show="fila.fpago === '01'" class="contents">
                    <label class="flex items-center gap-1.5 font-semibold text-slate-600">Medio
                        <select x-model="fila.mpago" @change="guardar({ mpago: fila.mpago })" class="h-7 w-56 rounded-lg border-slate-300 bg-white py-0 text-xs">
                            <option value="">08 EFECTIVO</option>
                            @foreach (\App\Support\Contabilidad\SireDbf::MEDIOS_PAGO as $codigo => $nombre)@if ($codigo !== '08')<option value="{{ $codigo }}">{{ $codigo }} {{ $nombre }}</option>@endif @endforeach
                        </select></label>
                    <label x-show="!efectivo(fila.mpago)" class="flex items-center gap-1.5 font-semibold text-slate-600">N° operación
                        <input type="text" maxlength="15" x-model="fila.ncheque" @change="guardar({ ncheque: fila.ncheque })"
                               :class="faltaOperacion() ? 'bg-rose-50 border-rose-300' : 'bg-white'" class="h-7 w-36 rounded-lg border-slate-300 text-xs font-mono uppercase"></label>
                    <label class="flex items-center gap-1.5 font-semibold text-slate-600">Fecha de pago
                        <input type="date" x-model="fila.fepago" @change="guardar({ fepago: fila.fepago })" class="h-7 w-36 rounded-lg border-slate-300 bg-white py-0 text-xs"></label>
                    <label class="flex items-center gap-1.5 font-semibold text-slate-600">Cta. cancelación
                        <input type="text" maxlength="12" list="plan_cuentas" x-model="fila.ctacance" @change="guardar({ ctacance: fila.ctacance })"
                               class="h-7 w-28 rounded-lg border-slate-300 bg-white text-xs font-mono"></label>
                    <span class="ml-auto font-semibold text-emerald-800">Cancela {{ $c['moneda'] === 'USD' ? 'US$' : 'S/' }} <span x-text="dos(fila.montos.total)"></span></span>
            </div>
        </div>
    {{-- El asiento contable del comprobante (cambia al momento si se cambian sus cuentas o su pago) --}}
    <div x-show="verAsiento" x-cloak class="mx-4 mb-1 rounded-lg bg-indigo-50/50 ring-1 ring-indigo-100 overflow-x-auto">
        <table class="w-full text-xs">
            <thead class="text-[10px] uppercase text-slate-500">
                <tr><th class="text-left px-3 py-1">Diario</th><th class="text-left px-2 py-1">Cuenta</th><th class="text-left px-2 py-1">Nombre</th>
                    <th class="text-right px-2 py-1">Debe</th><th class="text-right px-3 py-1">Haber</th></tr>
            </thead>
            <tbody>
                <template x-for="(l, i) in fila.asiento.lineas" :key="i">
                    <tr class="border-t border-indigo-100" :class="l.tcomp === '99' ? 'text-slate-500' : 'text-slate-800'">
                        <td class="px-3 py-1 whitespace-nowrap"><b x-text="l.tcomp"></b> <span x-text="l.diario"></span></td>
                        <td class="px-2 py-1 font-mono" x-text="l.cta"></td>
                        <td class="px-2 py-1" x-text="l.nombre + (l.ccosto ? ' · C. costo ' + l.ccosto : '')"></td>
                        <td class="px-2 py-1 text-right font-semibold" x-text="l.debe ? dos(l.debe) : ''"></td>
                        <td class="px-3 py-1 text-right font-semibold" x-text="l.haber ? dos(l.haber) : ''"></td>
                    </tr>
                </template>
            </tbody>
        </table>
        <p class="px-3 py-1 text-xs font-semibold border-t border-indigo-100" :class="fila.asiento.errores.length ? 'text-rose-600' : 'text-emerald-700'"
           x-text="fila.asiento.errores.length ? '⚠ ' + fila.asiento.errores.join(' ') : '✔ Cuadra'"></p>
    </div>
    <div x-show="Math.abs(fila.diferencia) >= 0.01 || fila.alerta || fila.editado || fila.redondeo || Math.abs(fila.xml_dif || 0) >= 0.01" class="flex flex-wrap items-center gap-3 px-4 pb-1 text-xs">
        @if (($c['xml_total'] ?? null) !== null)
            <span x-show="Math.abs(fila.xml_dif || 0) >= 0.01" class="font-bold text-orange-600"
                  x-text="'≠ XML: el XML dice {{ ($c['xml_moneda'] ?? 'PEN') === 'USD' ? 'US$' : 'S/' }} {{ number_format((float) $c['xml_total'], 2) }} · diferencia ' + soles(fila.xml_dif)"></span>
        @endif
        <span x-show="fila.redondeo && !fila.editado && Math.abs(fila.diferencia) < 0.01" class="font-semibold text-sky-700"
              x-text="'Redondeo del proveedor corregido solo: ' + soles(fila.redondeo) + ' (su XML no cuadraba por céntimos)'"></span>
        <span x-show="Math.abs(fila.diferencia) >= 0.01" class="font-bold text-rose-600" x-text="'No cuadra: las partes suman ' + soles(fila.montos.total - fila.diferencia) + ' y el total es ' + soles(fila.montos.total)"></span>
        <span x-show="fila.alerta" class="font-bold text-rose-600" x-text="'⚠ ' + fila.alerta"></span>
        <button type="button" x-show="fila.editado" @click="restaurar()" class="font-semibold text-slate-500 hover:text-indigo-700 underline">Volver a los montos de SUNAT</button>
    </div>

    @if ($c['lineas'])
        <div x-show="detalle" x-cloak class="border-t border-slate-100">
            <div class="overflow-x-auto">
                <table class="w-full text-xs">
                    <thead class="bg-slate-50 text-slate-500 uppercase">
                        <tr><th class="text-left px-4 py-1.5">Lo que se compró</th><th class="text-right px-3 py-1.5">Cant.</th><th class="text-right px-3 py-1.5">V. unit.</th>
                            <th class="text-right px-3 py-1.5">Base</th><th class="text-right px-3 py-1.5">IGV</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($c['lineas'] as $l)
                            <tr class="border-t border-slate-100">
                                <td class="px-4 py-1.5">{{ $l->descripcion }} @if ($l->codigo)<span class="text-slate-400">{{ $l->codigo }}</span>@endif</td>
                                <td class="px-3 py-1.5 text-right whitespace-nowrap">{{ rtrim(rtrim(number_format($l->cantidad, 4, '.', ''), '0'), '.') }} {{ $l->unidad }}</td>
                                <td class="px-3 py-1.5 text-right">{{ $soles($l->precio) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ $soles($l->base) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ $soles($l->igv) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</section>
