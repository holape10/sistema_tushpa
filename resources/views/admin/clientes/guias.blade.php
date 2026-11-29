@extends('admin.layout')
@section('title', 'Guías · '.$cliente->razon_social)

@section('content')
    {{-- Guías de remisión de la empresa: enviar, consultar, anular o borrar, de una en una o marcando varias --}}
    @php
        $color = ['ACEPTADO' => 'bg-emerald-100 text-emerald-700', 'RECHAZADO' => 'bg-rose-100 text-rose-700', 'ERROR' => 'bg-orange-100 text-orange-700',
            'ENVIADO' => 'bg-sky-100 text-sky-700', 'ANULADO' => 'bg-slate-200 text-slate-600'];
    @endphp
    <div class="flex flex-wrap items-center gap-3 mb-4">
        <a href="{{ route('admin.clientes.index') }}" class="h-9 px-3 rounded-xl bg-white shadow-sm text-sm font-semibold flex items-center">← Clientes</a>
        <div>
            <h1 class="text-xl font-bold">Comprobantes SUNAT</h1>
            <p class="text-sm text-slate-500">{{ $cliente->nombre_comercial ?: $cliente->razon_social }} · RUC {{ $cliente->ruc }}
                · <a href="{{ $cliente->url() }}" target="_blank" class="font-semibold text-indigo-700 underline">{{ $cliente->host() }}</a></p>
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-2 mb-4">
        <div class="flex gap-1 p-1 bg-white rounded-xl shadow-sm text-sm">
            @foreach (\App\Http\Controllers\Admin\ComprobanteController::FILTROS as $valor => $texto)
                <a href="{{ route('admin.clientes.comprobantes', [$cliente->id, 'filtro' => $valor]) }}"
                   class="px-3 py-1.5 rounded-lg font-semibold {{ $filtro === $valor ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}">
                    {{ $texto }}@if ($valor === 'guias') <span class="opacity-70">({{ $porRevisar }})</span>@endif</a>
            @endforeach
        </div>
        <form method="GET" class="ml-auto flex gap-2">
            <input type="hidden" name="filtro" value="guias">
            <select name="estado" onchange="this.form.submit()" class="rounded-xl border-slate-300 text-sm">
                <option value="">Por revisar</option>
                <option value="enviadas" @selected($estado === 'enviadas')>Enviadas sin respuesta</option>
                <option value="todas" @selected($todas)>Todas</option>
            </select>
            <input type="date" name="desde" value="{{ $desde }}" title="Desde" onchange="this.form.submit()" class="rounded-xl border-slate-300 text-sm">
            <input type="date" name="hasta" value="{{ $hasta }}" title="Hasta" onchange="this.form.submit()" class="rounded-xl border-slate-300 text-sm">
            <input name="q" value="{{ $q }}" placeholder="T001-5, destinatario o RUC" class="rounded-xl border-slate-300 text-sm w-56">
        </form>
    </div>

    <div x-data="guiasPanel()">
        <div class="bg-white rounded-2xl shadow-sm p-3 mb-3 flex flex-wrap items-center gap-2 text-sm">
            <span class="font-semibold" x-text="sel.length + ' marcada(s)'"></span>
            @foreach (['enviar' => ['📤 Enviar a SUNAT', 'bg-indigo-50 text-indigo-700'], 'consultar' => ['🔎 Consultar', 'bg-sky-50 text-sky-700'],
                'anular' => ['✖ Anular', 'bg-rose-50 text-rose-700'], 'eliminar' => ['🗑 Eliminar', 'bg-red-600 text-white']] as $valor => [$texto, $clase])
                <button type="button" @click="ejecutar('{{ $valor }}')" :disabled="trabajando"
                        class="px-3 py-1.5 rounded-lg font-semibold disabled:opacity-50 {{ $clase }}">{{ $texto }}</button>
            @endforeach
            <input x-model="motivo" maxlength="70" placeholder="Motivo (para anular)" class="ml-auto rounded-lg border-slate-300 text-sm w-56">
            <p x-show="progreso" x-text="progreso" class="w-full text-sm font-semibold text-indigo-700"></p>
        </div>

        <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-slate-500 text-xs uppercase">
                    <tr><th class="px-3 py-2"><input type="checkbox" :checked="sel.length > 0 && sel.length === disponibles()" :disabled="trabajando || disponibles() === 0"
                        @change="sel = $event.target.checked ? [...$root.querySelectorAll('[data-id]:not(:disabled)')].map(x => x.value) : []" class="rounded"></th>
                        <th class="px-3 py-2 text-left">Fecha</th><th class="px-3 py-2 text-left">Guía</th><th class="px-3 py-2 text-left">Destinatario</th>
                        <th class="px-3 py-2 text-left">Motivo</th><th class="px-3 py-2 text-left">SUNAT</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($guias as $g)
                        <tr data-fila="{{ $g->gre_id }}" @class(['opacity-50' => $g->est_sunat === 'ANULADO'])>
                            <td class="px-3 py-2"><input type="checkbox" value="{{ $g->gre_id }}" data-id x-model="sel" class="rounded" @disabled($g->est_sunat === 'ANULADO')></td>
                            <td class="px-3 py-2 whitespace-nowrap">{{ \Carbon\Carbon::parse($g->fecha_emision)->format('d/m/Y') }}</td>
                            <td class="px-3 py-2 whitespace-nowrap"><b>{{ $g->serie }}-{{ $g->numero }}</b>
                                @if ($g->doc_numero)<span class="block text-xs text-slate-400">{{ $g->doc_numero }}</span>@endif</td>
                            <td class="px-3 py-2">{{ $g->dest_nom }}<span class="block text-xs text-slate-400">{{ $g->dest_num }}</span></td>
                            <td class="px-3 py-2 text-xs text-slate-500">{{ $motivos[$g->motivo] ?? $g->motivo }}</td>
                            <td class="px-3 py-2 max-w-sm"><span class="js-estado px-2 py-0.5 rounded-lg text-xs font-bold {{ $color[$g->est_sunat] ?? 'bg-slate-100 text-slate-600' }}">{{ $g->est_sunat ?: 'PENDIENTE' }}</span>
                                <span class="js-msg block text-[11px] text-slate-500 mt-0.5 line-clamp-2" title="{{ $g->mensaje }}">{{ $g->mensaje }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-3 py-10 text-center text-slate-400">{{ $estado === '' ? 'Ninguna guía por revisar 🎉' : 'No hay guías.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <script>
        function guiasPanel() {
            const URL_BASE = @js(route('admin.clientes.guias.accion', [$cliente->id, 0])).replace(/0$/, '');
            const COLOR = @js($color);
            const NOMBRE = { enviar: 'Enviando', consultar: 'Consultando', anular: 'Anulando', eliminar: 'Eliminando' };
            return {
                sel: [], motivo: '', trabajando: false, progreso: '',
                disponibles() { return document.querySelectorAll('[data-id]:not(:disabled)').length; },
                async uno(accion, id) {
                    const fila = document.querySelector(`tr[data-fila="${id}"]`);
                    fila.querySelector('.js-estado').textContent = '⏳ ' + NOMBRE[accion] + '…';
                    let r;
                    try {
                        const res = await fetch(URL_BASE + id, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) },
                            body: JSON.stringify({ accion, motivo: this.motivo }) });
                        r = await res.json();
                    } catch (e) { r = { ok: false, mensaje: 'Sin conexión con el servidor.' }; }
                    if (r.ok && r.eliminado) {
                        fila.remove();
                        this.sel = this.sel.filter(x => x !== String(id));
                        return true;
                    }
                    const etiqueta = fila.querySelector('.js-estado');
                    etiqueta.className = 'js-estado px-2 py-0.5 rounded-lg text-xs font-bold ' + (COLOR[r.estado] || 'bg-slate-100 text-slate-600');
                    etiqueta.textContent = r.estado || 'ERROR';
                    const msg = fila.querySelector('.js-msg');
                    msg.textContent = r.mensaje || ''; msg.title = r.mensaje || '';
                    msg.className = 'js-msg block text-[11px] mt-0.5 line-clamp-2 ' + (r.ok ? 'text-slate-500' : 'text-rose-600 font-semibold');
                    if (r.anulado || (r.ok && r.estado === 'ACEPTADO')) {
                        if (r.anulado) fila.classList.add('opacity-50');
                        const chk = fila.querySelector('[data-id]');
                        chk.checked = false;
                        chk.disabled = true;
                        this.sel = this.sel.filter(x => x !== String(id));
                    }
                    return r.ok;
                },
                async ejecutar(accion) {
                    const ids = [...this.sel];
                    if (!ids.length) { alert('Marca al menos una guía.'); return; }
                    const avisos = {
                        anular: `¿Anular ${ids.length} guía(s)? Si SUNAT ya la aceptó, dala de baja también en SUNAT Operaciones en Línea.`,
                        eliminar: `¿Eliminar ${ids.length} guía(s)? Solo se borran las que no llegaron a SUNAT. No se puede deshacer.`,
                    };
                    if (avisos[accion] && !confirm(avisos[accion])) return;
                    this.trabajando = true;
                    const juntos = ['enviar', 'consultar'].includes(accion) ? 3 : 1;
                    let ok = 0, hechos = 0, siguiente = 0;
                    this.progreso = `${NOMBRE[accion]} 0 de ${ids.length}…`;
                    const trabajador = async () => {
                        while (siguiente < ids.length) {
                            const id = ids[siguiente++];
                            if (await this.uno(accion, id)) ok++;
                            this.progreso = `${NOMBRE[accion]} ${++hechos} de ${ids.length}…`;
                        }
                    };
                    await Promise.all(Array.from({ length: Math.min(juntos, ids.length) }, trabajador));
                    this.progreso = `Listo: ${ok} bien, ${ids.length - ok} con problema.`;
                    this.sel = [];
                    this.trabajando = false;
                },
            };
        }
    </script>
    @if ($guias instanceof \Illuminate\Contracts\Pagination\Paginator)
        <div class="mt-4">{{ $guias->links() }}</div>
    @endif
@endsection
