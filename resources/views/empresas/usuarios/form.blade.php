@extends('layouts.app')
@section('title', $usuario ? 'Editar Empleado' : 'Nuevo Empleado')
@section('content')
    @include('empresas.partials.alert')

    @php
        $in = 'block w-full h-9 py-1 mt-0.5 rounded-lg border-gray-300 text-sm font-normal text-gray-800 focus:border-indigo-500 focus:ring-indigo-500';
        $lb = 'text-xs font-semibold text-gray-600';
        $tit = 'text-xs font-bold uppercase tracking-wide mb-2';
        $conCredito = \App\Support\Creditos::disponible();
        $v = fn($campo, $defecto = null) => old($campo, $empleado->$campo ?? $usuario->$campo ?? $defecto);
        $rolSel = (int) old('role_id', $rolActual);
        $modSel = array_map('intval', old('modulos', $modulosAsignados));
    @endphp

    {{-- Un solo envío: un doble clic (o el celular que reenvía) creaba el usuario dos veces --}}
    <form method="POST" action="{{ $usuario ? route('usuarios.update', $usuario->IdUsuario) : route('usuarios.store') }}" enctype="multipart/form-data"
          onsubmit="if (this.dataset.enviando) { return false; } this.dataset.enviando = '1'; const b = this.querySelector('[data-enviar]'); b.disabled = true; b.textContent = 'Guardando…';"
          class="max-w-7xl space-y-3" x-data="formUsuario({{ $rolSel ?: 'null' }}, {{ $usuario ? 'true' : 'false' }})">
        @csrf
        @if ($usuario) @method('PUT') @endif

        {{-- DATOS DEL TRABAJADOR --}}
        <div class="bg-white rounded-2xl shadow-sm p-4">
            <h3 class="{{ $tit }} text-indigo-700">Datos del trabajador</h3>
            <div class="flex flex-col sm:flex-row gap-4">
                {{-- Foto: se muestra en su tarjeta del kiosko de asistencia --}}
                <div class="flex sm:flex-col items-center gap-2 sm:w-24 shrink-0" x-data="{ vista: @js($empleado?->emp_foto ? asset($empleado->emp_foto) : null), quitar: false }">
                    <div class="w-20 h-20 rounded-2xl overflow-hidden bg-indigo-50 ring-2 ring-indigo-100 flex items-center justify-center shrink-0">
                        <img x-show="vista && !quitar" :src="vista" alt="Foto del trabajador" class="w-full h-full object-cover">
                        <svg x-show="!vista || quitar" class="w-10 h-10 text-indigo-300" fill="currentColor" viewBox="0 0 24 24"><path d="M12 12a5 5 0 100-10 5 5 0 000 10zm0 2c-4.42 0-8 2.24-8 5v1h16v-1c0-2.76-3.58-5-8-5z"/></svg>
                    </div>
                    <label class="cursor-pointer text-xs font-semibold text-indigo-700 hover:underline" title="Se ve en el control de asistencia. JPG o PNG, hasta 5 MB">
                        <span x-text="vista ? 'Cambiar foto' : 'Subir foto'"></span>
                        <input type="file" name="foto" accept="image/*" class="hidden"
                               @change="const f = $event.target.files[0]; if (f) { vista = URL.createObjectURL(f); quitar = false; }">
                    </label>
                    @if ($empleado?->emp_foto)
                        <label class="flex items-center gap-1 text-xs text-rose-600">
                            <input type="checkbox" name="quitar_foto" value="1" x-model="quitar" class="rounded border-gray-300"> Quitar
                        </label>
                    @endif
                </div>

                <div class="flex-1 min-w-0 grid grid-cols-2 lg:grid-cols-12 gap-x-3 gap-y-2">
                    {{-- N° de documento con búsqueda en RENIEC y el nombre completo en una sola línea --}}
                    <div class="col-span-2 lg:col-span-12 grid grid-cols-2 lg:grid-cols-12 gap-x-3 gap-y-2"
                         x-data="{ dni: @js((string) $v('emp_num_doc')), nombre: @js((string) old('nombre_completo', $empleado ? trim(preg_replace('/\s+/', ' ', $empleado->emp_nom.' '.$empleado->emp_ape_pat.' '.$empleado->emp_ape_mat)) : '')),
                                   buscando: false, aviso: '',
                                   async buscarDni() {
                                       this.aviso = '';
                                       if (!/^\d{8}$/.test(this.dni)) { this.aviso = 'El DNI tiene 8 números.'; return; }
                                       this.buscando = true;
                                       try {
                                           const r = await (await fetch('{{ url('/usuarios/dni') }}/' + this.dni, { headers: { Accept: 'application/json' } })).json();
                                           if (r.ok) { this.nombre = r.nombre; } else { this.aviso = r.mensaje; }
                                       } catch (e) { this.aviso = 'No se pudo consultar. Escribe el nombre a mano.'; }
                                       this.buscando = false;
                                   } }">
                        <label class="{{ $lb }} lg:col-span-2">Tipo doc.
                            <select name="tdicod" class="{{ $in }}">
                                @foreach ($documentos as $d)
                                    <option value="{{ $d->tdicod }}" @selected($v('tdicod', '1') == $d->tdicod)>{{ $d->tdides }}</option>
                                @endforeach
                            </select></label>
                        <label class="{{ $lb }} lg:col-span-3">N° documento
                            <span class="flex gap-1">
                                <input name="emp_num_doc" x-model="dni" maxlength="15" placeholder="DNI / CE" inputmode="numeric" class="{{ $in }} min-w-0"
                                       @keydown.enter.prevent="buscarDni()" @input="dni.length === 8 && /^\d{8}$/.test(dni) && !nombre && buscarDni()">
                                <button type="button" @click="buscarDni()" :disabled="buscando" title="Buscar el nombre en RENIEC"
                                        class="h-9 w-9 shrink-0 rounded-lg bg-indigo-600 text-white flex items-center justify-center hover:bg-indigo-700 disabled:opacity-50">
                                    <svg class="w-4 h-4" :class="buscando ? 'animate-pulse' : ''" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path stroke-linecap="round" d="M20 20l-4-4"/></svg></button>
                            </span>
                            <span x-show="aviso" x-text="aviso" class="block text-xs font-normal text-amber-700"></span></label>
                        <label class="{{ $lb }} col-span-2 lg:col-span-7">Nombre completo *
                            <input name="nombre_completo" x-model="nombre" required maxlength="200" placeholder="Nombres y apellidos" class="{{ $in }} uppercase"></label>
                    </div>

                    <label class="{{ $lb }} col-span-2 lg:col-span-4">Sucursal de trabajo
                        <select name="id_empresa_negocio" class="{{ $in }}">
                            @foreach ($sucursales as $s)
                                <option value="{{ $s->id_empresa_negocio }}" @selected($v('id_empresa_negocio', auth()->user()->id_empresa_negocio) == $s->id_empresa_negocio)>
                                    {{ $s->nombre_comercial }}</option>
                            @endforeach
                        </select></label>
                    <label class="{{ $lb }} lg:col-span-2">Género
                        <select name="sex_cod" class="{{ $in }}">
                            <option value="">—</option>
                            <option value="M" @selected($v('sex_cod') == 'M')>Masculino</option>
                            <option value="F" @selected($v('sex_cod') == 'F')>Femenino</option>
                        </select></label>
                    <label class="{{ $lb }} lg:col-span-2">Nacimiento
                        <input type="date" name="emp_fec_nac" value="{{ $v('emp_fec_nac') }}" max="{{ now()->subDay()->toDateString() }}" class="{{ $in }}"></label>
                    <label class="{{ $lb }} lg:col-span-2">Estado
                        <select name="estusu" class="{{ $in }}">
                            <option value="1" @selected((string) old('estusu', $usuario->estusu ?? 1) === '1')>Activo</option>
                            <option value="0" @selected((string) old('estusu', $usuario->estusu ?? 1) === '0')>Inactivo</option>
                        </select></label>
                    <label class="{{ $lb }} lg:col-span-2">Marca asistencia
                        <select name="asistencia" class="{{ $in }}">
                            <option value="0" @selected((string) $v('asistencia', 0) === '0')>No</option>
                            <option value="1" @selected((string) $v('asistencia', 0) === '1')>Sí</option>
                        </select></label>

                    <label class="{{ $lb }} lg:col-span-2">Celular<input name="emp_cel" value="{{ $v('emp_cel') }}" maxlength="20" inputmode="tel" class="{{ $in }}"></label>
                    <label class="{{ $lb }} lg:col-span-2">Teléfono fijo<input name="emp_tel" value="{{ $v('emp_tel') }}" maxlength="20" inputmode="tel" class="{{ $in }}"></label>
                    <label class="{{ $lb }} col-span-2 lg:col-span-3">Correo
                        <input type="email" name="emp_cor" value="{{ $v('emp_cor') }}" maxlength="100" placeholder="Opcional" class="{{ $in }}"></label>
                    <label class="{{ $lb }} col-span-2 {{ $conCredito ? 'lg:col-span-3' : 'lg:col-span-5' }}">Dirección<input name="emp_dir" value="{{ $v('emp_dir') }}" maxlength="200" class="{{ $in }}"></label>
                    @if ($conCredito)
                        <label class="{{ $lb }} col-span-2 lg:col-span-2" title="Hasta cuánto puede consumir al crédito. Se le descuenta de su pago">Límite de crédito S/
                            <input type="number" step="0.01" min="0" name="limite_credito" value="{{ old('limite_credito', $limiteCredito ?? '') }}" placeholder="Sin límite" class="{{ $in }}">
                            <span class="text-[11px] font-normal text-gray-400">0 = sin crédito · vacío = sin límite</span></label>
                    @endif
                </div>
            </div>
        </div>

        {{-- CREDENCIALES --}}
        <div class="bg-white rounded-2xl shadow-sm p-4">
            <h3 class="{{ $tit }} text-amber-700">Acceso al sistema</h3>
            <div class="grid grid-cols-2 lg:grid-cols-5 gap-x-3 gap-y-2">
                <label class="{{ $lb }}">Usuario *
                    <input name="email" value="{{ old('email', $usuario->email ?? '') }}" required maxlength="50" autocomplete="off"
                           placeholder="Nombre de usuario" class="{{ $in }}"></label>
                <label class="{{ $lb }}">Rol *
                    <select name="role_id" x-model.number="rol" @change="aplicarPreset()" required class="{{ $in }}">
                        <option value="">Elige…</option>
                        @foreach ($roles as $r)
                            <option value="{{ $r->id }}" @selected($rolSel === (int) $r->id)>{{ $r->description }}</option>
                        @endforeach
                    </select></label>
                <label class="{{ $lb }}">Código móvil <span x-show="conCodigo()" class="text-red-600">*</span>
                    <input name="codigo_movil" value="{{ old('codigo_movil', $usuario->codigo_movil ?? '') }}" inputmode="numeric" maxlength="8"
                           :required="conCodigo()" placeholder="De 1 a 8 números" oninput="this.value = this.value.replace(/\D/g, '')"
                           :class="conCodigo() ? 'bg-sky-50 border-sky-400' : ''" class="{{ $in }}"></label>
                <label class="{{ $lb }}" x-show="!conCodigo() || editando">Contraseña <span x-show="!editando && !conCodigo()">*</span>
                    <span class="relative block" x-data="{ ver: false }">
                        <input :type="ver ? 'text' : 'password'" name="password" :required="!editando && !conCodigo()" minlength="4" autocomplete="new-password"
                               placeholder="{{ $usuario ? 'Vacío = no cambia' : '' }}" class="{{ $in }} pr-9">
                        <button type="button" @click="ver = !ver" class="absolute inset-y-0 right-0 px-2 text-gray-400 text-xs">👁</button>
                    </span></label>
                <label class="{{ $lb }}" x-show="!conCodigo() || editando">Repetir contraseña
                    <input type="password" name="password_confirmation" autocomplete="new-password" class="{{ $in }}"></label>
            </div>
            <p class="text-xs text-gray-500 mt-2" x-show="conCodigo()" x-cloak>Con el código móvil entra desde el celular o la tablet. No necesita contraseña.</p>
            <p class="text-xs text-emerald-700 mt-2" x-show="Number(rol) === 12" x-cloak>🛵 Al entrar va directo a sus repartos y queda en la lista de Motorizados.</p>
        </div>

        {{-- PERMISOS --}}
        <div class="bg-white rounded-2xl shadow-sm p-4">
            <div class="flex flex-wrap items-center gap-2 mb-2">
                <h3 class="text-xs font-bold text-gray-700 uppercase tracking-wide" title="Opciones del menú que verá. Al elegir el rol se marcan unas sugeridas">Lo que verá en su menú</h3>
                <button type="button" @click="aplicarPreset(true)" class="ml-auto text-xs px-3 py-1 rounded-lg bg-indigo-50 text-indigo-700 hover:bg-indigo-100">Marcar según el rol</button>
                <button type="button" @click="marcarTodos(false)" class="text-xs px-3 py-1 rounded-lg bg-gray-100 text-gray-600 hover:bg-gray-200">Desmarcar todo</button>
            </div>
            {{-- En columnas: los grupos cortos no dejan huecos --}}
            <div class="columns-2 md:columns-3 xl:columns-5 gap-2">
                @foreach ($modulos as $grupo => $items)
                    <div class="border border-gray-200 rounded-xl px-2.5 py-2 bg-gray-50 mb-2 break-inside-avoid">
                        <h4 class="text-[11px] font-bold text-gray-700 uppercase mb-1">{{ $grupo }}</h4>
                        @foreach ($items as $mod)
                            <label class="flex items-start gap-1.5 text-xs text-gray-600 py-0.5">
                                <input type="checkbox" name="modulos[]" value="{{ $mod->mod_id }}" class="chk-modulo mt-px w-3.5 h-3.5 rounded border-gray-300 text-indigo-600"
                                       @checked(in_array($mod->mod_id, $modSel, true))>
                                {{ $mod->mod_nom }}
                            </label>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>

        {{-- PERMISOS ESPECIALES: lo delicado, aparte del menú (el administrador siempre puede todo) --}}
        @php
            $accSel = old('acciones_enviadas') ? (array) old('acciones', []) : \App\Support\Acciones::marcadas($usuario);
        @endphp
        <div class="bg-white rounded-2xl shadow-sm p-4">
            <input type="hidden" name="acciones_enviadas" value="1">
            <h3 class="{{ $tit }} text-rose-700">Permisos especiales</h3>
            <p x-show="Number(rol) === 2" x-cloak class="text-sm text-gray-500">El administrador puede hacer todo esto siempre.</p>
            <div x-show="Number(rol) !== 2">
                <p class="text-xs text-gray-500 mb-2">Marca solo lo que esta persona puede hacer sin pedirle al administrador.</p>
                <div class="grid sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-2">
                    @foreach (\App\Support\Acciones::LISTA as $clave => [$nombre, $detalle])
                        <label class="flex items-start gap-2 rounded-xl border border-gray-200 bg-gray-50 px-2.5 py-2 text-xs cursor-pointer hover:border-rose-300">
                            <input type="checkbox" name="acciones[]" value="{{ $clave }}" class="mt-0.5 rounded border-gray-300 text-rose-600" @checked(in_array($clave, $accSel, true))>
                            <span><span class="font-semibold text-gray-700">{{ $nombre }}</span><span class="block text-[11px] text-gray-500">{{ $detalle }}</span></span>
                        </label>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Guardar siempre a la vista --}}
        <div class="sticky bottom-0 z-10 flex justify-end gap-3 bg-white rounded-2xl shadow-lg border border-gray-100 p-3">
            <a href="{{ route('usuarios.index') }}" class="px-6 py-2.5 rounded-xl border border-gray-300 text-sm font-medium text-gray-700 hover:bg-gray-50">✕ Cancelar</a>
            <button data-enviar class="px-6 py-2.5 rounded-xl bg-indigo-600 text-white text-sm font-semibold hover:bg-indigo-700 disabled:opacity-60">
                {{ $usuario ? 'GUARDAR CAMBIOS' : 'REGISTRAR EMPLEADO' }}</button>
        </div>
    </form>

    <script>
        const PRESETS = @json($presets);
        function formUsuario(rol, editando) {
            // Mozo (8) y promotor (13): entran con su código móvil, sin contraseña
            return {
                rol, editando,
                conCodigo() { return [8, 13, 14].includes(Number(this.rol)); },
                // Al crear, elegir el rol marca los módulos sugeridos; al editar solo si se pide con el botón
                aplicarPreset(forzar = false) {
                    if (editando && !forzar) return;
                    const ids = (PRESETS[this.rol] || []).map(Number);
                    document.querySelectorAll('.chk-modulo').forEach(c => c.checked = ids.includes(Number(c.value)));
                },
                marcarTodos(v) { document.querySelectorAll('.chk-modulo').forEach(c => c.checked = v); },
            };
        }
    </script>
@endsection
