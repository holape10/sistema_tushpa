{{--
    Lo que necesita una empresa del estudio: Clave SOL principal, API SIRE y cuentas por defecto. Lo usan "Nueva
    empresa" y "Configurar". $e = la empresa (null al crear) y $cta = sus cuentas (concar_config). Las claves nunca se
    muestran: vacías = se conserva la guardada.
--}}
@php
    $e ??= null;
    $cta ??= null;
    // Lo escrito antes (si falló el registro) solo vuelve en "Nueva empresa", nunca en el "Configurar" de otra empresa
    $valor = fn (string $campo) => $e ? ($e->{$campo} ?? '') : old($campo, '');
@endphp
<fieldset class="space-y-2">
    <legend class="text-xs font-bold uppercase text-slate-500">1 · Clave SOL principal</legend>
    <input name="sol_usuario" value="{{ $valor('sol_usuario') }}" placeholder="Usuario SOL principal" autocomplete="off" class="w-full h-9 rounded-lg border-slate-300 text-sm uppercase">
    <div class="relative" x-data="{ ver: false }">
        <input type="password" :type="ver ? 'text' : 'password'" name="sol_clave" placeholder="{{ ($e->sol_usuario ?? null) ? 'Clave guardada · escribe para cambiar' : 'Clave SOL principal' }}" autocomplete="new-password" class="w-full h-9 rounded-lg border-slate-300 text-sm pr-10">
        @include('partials.ojo_clave')
    </div>
    <p class="text-xs text-slate-400">Con ella se traen los XML de compras y se entra al SIRE. Se guarda cifrada.</p>
    @if (\Illuminate\Support\Facades\Schema::hasColumn('empresa', 'buzon_activo'))
        <label class="flex items-center gap-2 text-sm font-semibold text-slate-700">
            <input type="hidden" name="buzon_activo" value="0">
            <input type="checkbox" name="buzon_activo" value="1" @checked($e ? ($e->buzon_activo ?? false) : old('buzon_activo')) class="rounded text-indigo-600"> 📩 Revisar su Buzón SUNAT</label>
        @if (\Illuminate\Support\Facades\Schema::hasColumn('empresa', 'buzon_sunafil'))
            <label class="flex items-center gap-2 text-sm font-semibold text-slate-700">
                <input type="hidden" name="buzon_sunafil" value="0">
                <input type="checkbox" name="buzon_sunafil" value="1" @checked($e ? ($e->buzon_sunafil ?? false) : old('buzon_sunafil')) class="rounded text-indigo-600"> ⚖️ Y su casilla SUNAFIL</label>
        @endif
    @endif
</fieldset>
<fieldset class="space-y-2">
    <legend class="text-xs font-bold uppercase text-slate-500">2 · Credenciales API SUNAT (SIRE)</legend>
    <input name="client_id" value="{{ $valor('client_id') }}" placeholder="ID (client_id)" autocomplete="off" class="w-full h-9 rounded-lg border-slate-300 text-sm">
    <div class="relative" x-data="{ ver: false }">
        <input type="password" :type="ver ? 'text' : 'password'" name="client_secret" placeholder="{{ ($e->client_id ?? null) ? 'CLAVE guardada · escribe para cambiar' : 'CLAVE (client_secret)' }}" autocomplete="new-password" class="w-full h-9 rounded-lg border-slate-300 text-sm pr-10">
        @include('partials.ojo_clave')
    </div>
    <details class="text-xs text-slate-500" @if ($e->sire_usuario ?? null) open @endif>
        <summary class="cursor-pointer font-semibold text-indigo-700">¿Otro usuario SOL para el SIRE? (opcional)</summary>
        <p class="mt-1">Vacío = se entra con la Clave SOL principal. Pon aquí un usuario secundario solo si la empresa creó uno con permiso para el SIRE.</p>
        <input name="sire_usuario" value="{{ $valor('sire_usuario') }}" placeholder="Usuario SOL secundario" autocomplete="off" class="mt-1 w-full h-9 rounded-lg border-slate-300 text-sm uppercase">
        <div class="relative mt-2" x-data="{ ver: false }">
            <input type="password" :type="ver ? 'text' : 'password'" name="sire_clave" placeholder="{{ ($e->sire_usuario ?? null) ? 'Clave guardada · escribe para cambiar' : 'Su clave SOL' }}" autocomplete="new-password" class="w-full h-9 rounded-lg border-slate-300 text-sm pr-10">
            @include('partials.ojo_clave')
        </div>
    </details>
    <p class="text-xs text-slate-400">El ID y la CLAVE se generan en SUNAT SOL → "Credenciales de API SUNAT".</p>
</fieldset>
<fieldset class="grid grid-cols-2 gap-2 content-start">
    <legend class="col-span-2 text-xs font-bold uppercase text-slate-500">3 · Tipo de empresa y cuentas por defecto (asientos y .dbf)</legend>
    <label class="col-span-2 text-xs font-semibold text-slate-500">Tipo de empresa <span class="font-normal text-slate-400">(en el tienfact.dbf el total va a SERVI, MERCA, PROTE u OTR)</span>
        <select name="tipo_empresa" class="mt-0.5 w-full h-9 rounded-lg border-slate-300 text-sm">
            <option value="">— Sin elegir —</option>
            @foreach (\App\Support\Estudio::TIPOS_EMPRESA as $clave => $nombre)
                <option value="{{ $clave }}" @selected($valor('tipo_empresa') === $clave)>{{ $nombre }}</option>
            @endforeach
        </select></label>
    @foreach (['cta_compras' => 'Compras (cargo)', 'cta_por_pagar' => 'Por pagar (abono)', 'cta_por_cobrar' => 'Por cobrar (cargo)', 'cta_ventas' => 'Ventas gravadas', 'cta_ventas_exo' => 'Ventas exoneradas'] as $campo => $texto)
        <label class="text-xs font-semibold text-slate-500">{{ $texto }}
            <input name="{{ $campo }}" value="{{ $e ? ($cta->{$campo} ?? '') : old($campo, '') }}" maxlength="12" inputmode="numeric" placeholder="{{ \App\Support\Concar::DEFECTO[$campo] }}" class="mt-0.5 w-full h-9 rounded-lg border-slate-300 text-sm font-mono"></label>
    @endforeach
</fieldset>
