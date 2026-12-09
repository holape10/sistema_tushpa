@extends('admin.layout')
@section('title', 'Clientes')
@section('ancho', 'max-w-screen-2xl')

@section('content')
    @if ($c = session('creado'))
        {{-- Datos de acceso: la contraseña solo se muestra esta vez --}}
        <div class="mb-6 rounded-2xl bg-emerald-50 border border-emerald-200 p-5">
            <p class="font-bold text-emerald-800">✔ Se creó {{ $c['razon_social'] }}</p>
            <p class="text-sm text-emerald-700 mb-3">Datos de acceso para entregar al cliente:</p>
            <dl class="grid sm:grid-cols-2 gap-x-6 gap-y-1 text-sm">
                <dt class="text-slate-500">Acceso</dt><dd><a href="{{ $c['url'] }}" target="_blank" class="font-semibold text-indigo-700 underline">{{ $c['url'] }}</a></dd>
                <dt class="text-slate-500">Usuario</dt><dd class="font-mono font-semibold">{{ $c['usuario'] }}</dd>
                <dt class="text-slate-500">Contraseña</dt><dd class="font-mono font-semibold">{{ $c['password'] }}</dd>
                <dt class="text-slate-500">Base de datos</dt><dd class="font-mono">{{ $c['base'] }}</dd>
            </dl>
            <p class="mt-3 text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                🔒 El candado https de este subdominio se activa solo en <strong>1 a 2 minutos</strong>.
                Si el navegador dice "La conexión no es privada", espera un momento o entra mientras tanto por
                <a href="{{ preg_replace('#^https://#', 'http://', $c['url']) }}" target="_blank" class="font-semibold underline">{{ preg_replace('#^https://#', 'http://', $c['url']) }}</a>.
            </p>
            @isset($c['id'])
                <a href="{{ route('admin.clientes.contrato', $c['id']) }}" class="mt-3 inline-flex items-center gap-2 px-4 h-10 rounded-xl bg-indigo-600 text-white text-sm font-bold">📄 Generar su contrato</a>
            @endisset
        </div>
    @endif

    <div id="cabecera-clientes" class="flex flex-wrap items-center gap-3 mb-4">
        <h1 class="text-xl font-bold">Clientes</h1>
        <div data-totales class="flex gap-2 text-xs font-semibold">
            {{-- Cada contador es un filtro: un clic muestra solo esas empresas, otro clic vuelve a todas --}}
            @foreach (['alertas' => ['⚠️ con alertas por revisar', 'bg-red-600 text-white ring-red-300 animate-pulse'], 'activos' => ['activos', 'bg-emerald-100 text-emerald-700 ring-emerald-500'], 'suspendidos' => ['suspendidos', 'bg-rose-100 text-rose-700 ring-rose-500'],
                'vencidos' => ['vencidos sin pagar', 'bg-orange-100 text-orange-700 ring-orange-500'], 'por_vencer' => ['vencen en 7 días', 'bg-amber-100 text-amber-700 ring-amber-500'],
                'certificados' => ['🔐 certificados por vencer', 'bg-violet-100 text-violet-700 ring-violet-500']] as $valor => [$texto, $color])
                @if ($valor === 'activos' || $totales[$valor] || $filtro === $valor)
                    <a href="{{ route('admin.clientes.index', array_filter(['filtro' => $filtro === $valor ? '' : $valor, 'q' => $q, 'usuario' => $usuario, 'rubro' => $rubro])) }}"
                       title="{{ $filtro === $valor ? 'Ver todos' : 'Ver solo estos' }}"
                       class="px-2.5 py-1 rounded-full hover:ring-2 {{ $color }} {{ $filtro === $valor ? 'ring-2' : '' }}">{{ $totales[$valor] }} {{ $texto }}</a>
                @endif
            @endforeach
            <span class="px-2.5 py-1 rounded-full bg-indigo-100 text-indigo-700">Ingreso mensual S/ {{ number_format($totales['ingreso'], 2) }}</span>
            <span class="px-2.5 py-1 rounded-full bg-amber-100 text-amber-800" title="Consultas de XML de compras a json.pe este mes (cada una usa créditos)">📄 XML este mes: {{ number_format($totales['xml']) }}</span>
        </div>
        {{-- Filtros: prueba gratis (registro desde la web) y las suspendidas hace tiempo, para eliminar --}}
        <div data-totales class="w-full flex flex-wrap gap-2 text-xs font-semibold">
            @foreach (['' => 'Todos', 'prueba' => '🎁 En prueba ('.$totales['en_prueba'].')', 'web' => '🌐 Desde la web',
                'eliminar' => '🗑 Para eliminar ('.$totales['para_eliminar'].')', 'eliminados' => 'Eliminados'] as $valor => $texto)
                <a href="{{ route('admin.clientes.index', array_filter(['filtro' => $valor, 'q' => $q, 'usuario' => $usuario, 'rubro' => $rubro])) }}"
                   class="px-3 py-1.5 rounded-full border {{ $filtro === $valor ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-400' }}">{{ $texto }}</a>
            @endforeach
        </div>
        {{-- Busca mientras escribes (sin recargar la página) y, para el dueño, ver solo las empresas de un usuario --}}
        <form class="ml-auto flex flex-wrap gap-2" method="GET" x-data="buscadorClientes()" @submit.prevent="buscar()">
            @if ($usuarios->isNotEmpty())
                <select name="usuario" @change="buscar()" class="rounded-xl border-slate-300 text-sm h-10">
                    <option value="">Todos los usuarios</option>
                    @foreach ($usuarios as $id => $nombre)
                        <option value="{{ $id }}" @selected($usuario === (int) $id)>{{ $nombre }} ({{ $porUsuario[$id] ?? 0 }})</option>
                    @endforeach
                </select>
            @endif
            {{-- Rubro del negocio: solo restobares, solo comercios… --}}
            <select name="rubro" @change="buscar()" class="rounded-xl border-slate-300 text-sm h-10">
                <option value="">Todos los rubros</option>
                @foreach (\App\Support\Rubros::RUBROS as $clave => $r)
                    @if (($porRubro[$clave] ?? 0) || $rubro === $clave)
                        <option value="{{ $clave }}" @selected($rubro === $clave)>{{ $r['nombre'] }} ({{ $porRubro[$clave] ?? 0 }})</option>
                    @endif
                @endforeach
                @php $sinRubroTotal = $porRubro->filter(fn ($n, $k) => $k === null || $k === '')->sum(); @endphp
                @if ($sinRubroTotal || $rubro === 'sin')<option value="sin" @selected($rubro === 'sin')>Sin rubro ({{ $sinRubroTotal }})</option>@endif
            </select>
            <div class="relative">
                <input type="search" name="q" value="{{ $q }}" placeholder="RUC o nombre" autocomplete="off" @input.debounce.300ms="buscar()"
                       class="rounded-xl border-slate-300 text-sm h-10 w-56 sm:w-64 pr-8">
                <span x-show="cargando" x-cloak class="absolute right-3 top-2.5 text-slate-400 text-sm animate-spin">◌</span>
            </div>
            @if ($filtro)<input type="hidden" name="filtro" value="{{ $filtro }}">@endif
        </form>
        <a href="{{ route('admin.clientes.create') }}" class="px-4 h-10 inline-flex items-center rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-bold">+ Nuevo cliente</a>
    </div>

    <div id="lista-clientes">
    <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
        <table class="w-full text-sm tabla-movil">
            <thead class="bg-slate-50 text-slate-500 text-xs uppercase">
                <tr>
                    <th class="text-left px-4 py-3">Empresa</th>
                    <th class="text-left px-4 py-3">Acceso</th>
                    <th class="text-left px-4 py-3">Plan</th>
                    <th class="text-left px-4 py-3">Vence</th>
                    <th class="text-left px-4 py-3">Estado</th>
                    <th class="text-left px-4 py-3">Comprobantes</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($clientes as $cl)
                    <tr class="{{ $cl->activo() ? '' : 'bg-rose-50/50' }}">
                        <td class="px-4 py-3 min-w-56" data-label="Empresa">
                            <p class="font-semibold">{{ $cl->nombre_comercial ?: $cl->razon_social }}
                                @if ($cl->rubro)<span class="ml-1 px-1.5 py-0.5 rounded text-[10px] font-bold bg-indigo-50 text-indigo-700">{{ \App\Support\Rubros::RUBROS[$cl->rubro]['nombre'] ?? $cl->rubro }}</span>@endif</p>
                            <p class="text-xs text-slate-400">{{ $cl->ruc }} · {{ $cl->razon_social }}</p>
                            @if ($nAlertas = $alertas[$cl->id] ?? 0)
                                {{-- Cambios delicados por revisar (editó la empresa o una sucursal, importó precios, usuarios) --}}
                                <a href="{{ route('admin.clientes.alertas', $cl->id) }}" title="Cambios delicados por revisar"
                                   class="mt-1 inline-flex items-center gap-1 rounded-full bg-red-600 px-2 py-0.5 text-[11px] font-bold text-white hover:bg-red-700">⚠️ {{ $nAlertas }} {{ $nAlertas === 1 ? 'alerta' : 'alertas' }} por revisar</a>
                            @else
                                <a href="{{ route('admin.clientes.alertas', $cl->id) }}" class="mt-0.5 inline-block text-[11px] text-slate-400 hover:text-indigo-600" title="Alertas y bitácora en Excel">🗂 Bitácora</a>
                            @endif
                            @if ($xmlMes = $consumoXml[$cl->id] ?? null)
                                <p class="mt-0.5 text-[11px] font-semibold text-amber-700" title="Consultas a json.pe este mes">📄 {{ number_format($xmlMes->consultas) }} XML pedidos · {{ number_format($xmlMes->traidos) }} traídos</p>
                            @endif
                            @if ($cl->estudio_empresas !== null)
                                {{-- Cuántas empresas lleva el estudio (se actualiza al registrar o desactivar una, y cada noche) --}}
                                <p class="mt-0.5 text-[11px] font-semibold text-indigo-700">🏢 {{ number_format($cl->estudio_empresas) }} empresa(s) activa(s){{ $cl->max_empresas ? ' de '.$cl->max_empresas.' del plan' : '' }}{{ $cl->estudio_inactivas ? ' · '.$cl->estudio_inactivas.' desactivada(s)' : '' }}</p>
                            @elseif ($cl->max_empresas)
                                <p class="text-[11px] text-indigo-600">Estudio: hasta {{ $cl->max_empresas }} empresas</p>
                            @endif
                        </td>
                        <td class="px-4 py-3" data-label="Acceso">
                            <a href="{{ $cl->url() }}" target="_blank" class="text-indigo-700 hover:underline">{{ $cl->host() }}</a>
                            <div class="mt-1 flex items-center gap-2 text-xs">
                                @if ($cl->tieneHttps())
                                    <span class="text-emerald-600 font-semibold">🔒 https activo</span>
                                @else
                                    <span class="text-amber-600 font-semibold">⚠ sin https</span>
                                    <form method="POST" action="{{ route('admin.clientes.https', $cl) }}" class="inline">
                                        @csrf
                                        <button class="px-2 py-0.5 rounded-lg bg-amber-500 hover:bg-amber-600 text-white font-semibold">Activar https</button>
                                    </form>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3" data-label="Plan">
                            {{ $cl->plan ?: '—' }}
                            @if ($cl->planContratado)<span class="block text-xs text-slate-400">S/ {{ number_format($cl->planContratado->precio, 2) }} /mes</span>@endif
                        </td>
                        <td class="px-4 py-3" data-label="Vence">
                            @if ($cl->vence_el)
                                <span class="{{ $cl->vence_el->isPast() ? 'text-rose-600 font-semibold' : ($cl->vence_el->lte(now()->addDays(7)) ? 'text-amber-600 font-semibold' : '') }}">{{ $cl->vence_el->format('d/m/Y') }}</span>
                            @else — @endif
                            {{-- Certificado digital: rojo vencido, ámbar en 30 días. El manual es el que ve el cliente; el real, el del archivo --}}
                            @foreach (array_filter(['Manual' => $cl->cert_vence_manual, 'Real' => $cl->cert_vence]) as $tipoCert => $fechaCert)
                                @php $diasCert = (int) now()->startOfDay()->diffInDays($fechaCert, false); @endphp
                                <span class="block text-xs {{ $diasCert < 0 ? 'text-rose-600 font-semibold' : ($diasCert <= 30 ? 'text-amber-600 font-semibold' : 'text-slate-400') }}"
                                      title="{{ $tipoCert === 'Manual' ? 'Vencimiento del certificado puesto a mano (lo ve el cliente)' : 'Vencimiento real del certificado' }}">🔐 {{ $cl->cert_vence_manual ? $tipoCert : 'Cert.' }}{{ $diasCert < 0 ? ' venció' : '' }} {{ $fechaCert->format('d/m/Y') }}</span>
                            @endforeach
                        </td>
                        <td class="px-4 py-3" data-label="Estado">
                            @if ($cl->estado === 'ELIMINADO')
                                <span class="px-2 py-0.5 rounded-full bg-slate-200 text-slate-600 text-xs font-semibold" title="{{ $cl->motivo_suspension }}">Eliminado</span>
                            @elseif ($cl->activo() && $cl->enPrueba())
                                @php $diasPrueba = $cl->diasPrueba(); @endphp
                                <span class="px-2 py-0.5 rounded-full text-xs font-semibold {{ $diasPrueba <= 3 ? 'bg-amber-100 text-amber-700' : 'bg-indigo-100 text-indigo-700' }}"
                                      title="Prueba gratis hasta el {{ $cl->prueba_hasta->format('d/m/Y') }}">🎁 Prueba · {{ max(0, $diasPrueba) }} {{ $diasPrueba === 1 ? 'día' : 'días' }}</span>
                            @elseif ($cl->activo())
                                <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 text-xs font-semibold">Activo</span>
                            @else
                                <span class="px-2 py-0.5 rounded-full bg-rose-100 text-rose-700 text-xs font-semibold" title="{{ $cl->motivo_suspension }}">Suspendido</span>
                                @if ($cl->suspendido_el && $cl->suspendido_el->toDateString() <= $limiteEliminar)
                                    <span class="block mt-1 text-[11px] font-semibold text-rose-600">desde {{ $cl->suspendido_el->format('d/m/Y') }} · para eliminar</span>
                                @elseif ($cl->suspendido_el)
                                    <span class="block mt-1 text-[11px] text-slate-400">desde {{ $cl->suspendido_el->format('d/m/Y') }}</span>
                                @endif
                            @endif
                            @if ($cl->origen === 'web')<span class="block mt-1 text-[11px] text-slate-400">🌐 registro web</span>@endif
                        </td>
                        <td class="px-4 py-3" data-label="Comprobantes">
                            @php $cp = $comprobantes[$cl->id] ?? ['tipos' => [], 'total' => 0, 'mes' => 0]; @endphp
                            @if ($cp['total'])
                                <p class="font-semibold">{{ number_format($cp['total']) }} <span class="text-xs font-normal text-slate-400">· {{ number_format($cp['mes']) }} este mes</span></p>
                                <p class="text-xs text-slate-500 whitespace-nowrap">
                                    @foreach ($cp['tipos'] as $t => $n)<span class="mr-1.5" title="{{ ['01' => 'Facturas', '03' => 'Boletas', '07' => 'Notas de crédito', '08' => 'Notas de débito', '13' => 'Notas de venta'][$t] ?? 'Tipo ' . $t }}">{{ $t }}: {{ number_format($n) }}</span>@endforeach
                                </p>
                            @else <span class="text-slate-400">—</span> @endif
                            {{-- Lo de su campanita: comprobantes sin respuesta de SUNAT; un clic y se revisan aquí mismo --}}
                            @if (($cp['pendientes'] ?? 0) > 0)
                                <a href="{{ route('admin.clientes.comprobantes', [$cl->id, 'filtro' => 'pendientes']) }}" title="Comprobantes sin respuesta de SUNAT (su campanita)"
                                   class="mt-1 inline-flex items-center gap-1 rounded-full bg-rose-600 px-2 py-0.5 text-[11px] font-bold text-white hover:bg-rose-700">🔔 {{ number_format($cp['pendientes']) }} por enviar</a>
                            @endif
                            @if ($usuarios->isNotEmpty() && $cl->creado_por)<p class="text-[11px] text-slate-400 mt-0.5">De: {{ $usuarios[$cl->creado_por] ?? '—' }}</p>@endif
                        </td>
                        <td class="px-4 py-3 text-right celda-acciones">
                            <div class="flex flex-wrap justify-start md:justify-end items-center gap-y-1.5 md:max-w-64 md:ml-auto">
                            @if ($cl->contacto_telefono && $cl->estado !== 'ELIMINADO')
                                <a href="https://wa.me/51{{ preg_replace('/\D/', '', $cl->contacto_telefono) }}?text={{ rawurlencode('Hola '.($cl->contacto_nombre ?: '').', te saludamos de TUSHPA por tu sistema '.($cl->nombre_comercial ?: $cl->razon_social).'.') }}"
                                   target="_blank" rel="noopener" class="text-xs font-semibold text-emerald-600 hover:text-emerald-700 mr-2" title="Escribirle por WhatsApp">💬</a>
                            @endif
                            @if ($cl->activo() && $cl->enPrueba())
                                <form method="POST" action="{{ route('admin.clientes.pagado', $cl) }}" class="inline" onsubmit="return confirm('¿Ya pagó? Sale de la prueba y vence en un mes.')">
                                    @csrf
                                    <button class="text-xs font-semibold text-indigo-600 hover:text-indigo-800 mr-2">Ya pagó</button>
                                </form>
                            @endif
                            @if ($cl->estado === 'ELIMINADO')
                                <span class="text-xs text-slate-400">Eliminado</span>
                            @else
                            <a href="{{ route('admin.clientes.diagnostico', $cl->id) }}" class="text-xs font-bold text-emerald-700 hover:text-emerald-800 mr-2" title="Su estado de salud, arreglos de un clic, ver como el cliente y su línea de tiempo">🩺 Diagnóstico</a>
                            <a href="{{ route('admin.clientes.edit', $cl) }}" class="text-xs font-semibold text-slate-600 hover:text-indigo-700 mr-2">Editar</a>
                            @if (auth('superadmin')->user()->es_dueno)
                                <a href="{{ route('admin.anuncios.index', ['empresa' => $cl->id]) }}" class="text-xs font-semibold text-slate-600 hover:text-indigo-700 mr-2" title="Mostrarle un mensaje arriba de su sistema">Anunciar</a>
                            @endif
                            <a href="{{ route('admin.clientes.accesos', $cl->id) }}" class="text-xs font-semibold text-slate-600 hover:text-indigo-700 mr-2" title="Ver sus usuarios y ponerles una contraseña nueva">Contraseñas</a>
                            <a href="{{ route('admin.clientes.comprobantes', $cl->id) }}" class="text-xs font-semibold text-slate-600 hover:text-indigo-700 mr-2" title="Pendientes y rechazados de SUNAT">Comprobantes</a>
                            <a href="{{ route('admin.clientes.contrato', $cl->id) }}" class="text-xs font-semibold text-slate-600 hover:text-indigo-700 mr-2" title="Generar el contrato, ver su DNI y el contrato firmado">Contrato</a>
                            @if ($cl->activo())
                                <button type="button" x-data class="text-xs font-semibold text-amber-600 hover:text-amber-700 mr-2"
                                        @click="$dispatch('advertir', @js(['id' => $cl->id, 'nombre' => $cl->nombre_comercial ?: $cl->razon_social, 'telefono' => $cl->contacto_telefono,
                                            'mensaje' => $cl->aviso_mensaje, 'fecha' => $cl->aviso_fecha ? \Illuminate\Support\Carbon::parse($cl->aviso_fecha)->toDateString() : null, 'suspender' => (bool) $cl->aviso_suspender,
                                            'accion' => route('admin.clientes.aviso', $cl), 'quitar' => route('admin.clientes.aviso.quitar', $cl)]))">{{ $cl->aviso_mensaje ? '⚠ Advertido' : 'Advertir' }}</button>
                            @endif
                            <form method="POST" action="{{ route('admin.clientes.estado', $cl) }}" class="inline"
                                  onsubmit="{{ $cl->activo() ? "const m = prompt('Motivo de la suspensión (lo verá el cliente):', 'Falta de pago'); if (m === null) return false; this.motivo.value = m;" : "return confirm('¿Reactivar este cliente?')" }}">
                                @csrf
                                <input type="hidden" name="motivo">
                                <button class="text-xs font-semibold {{ $cl->activo() ? 'text-rose-600' : 'text-emerald-600' }}">{{ $cl->activo() ? 'Suspender' : 'Reactivar' }}</button>
                            </form>
                            {{-- Dejar en cero: borra los movimientos de prueba antes de empezar a trabajar (con la misma advertencia y el RUC para confirmar) --}}
                            <a href="{{ route('admin.clientes.reiniciar', $cl) }}" class="ml-2 text-xs font-semibold text-slate-500 hover:text-amber-700">Dejar en cero</a>
                            {{-- Eliminar (solo el dueño, solo suspendidas): se saca un respaldo antes de borrar la base --}}
                            @if (! $cl->activo() && auth('superadmin')->user()->es_dueno)
                                <form method="POST" action="{{ route('admin.clientes.eliminar', $cl) }}" class="inline"
                                      data-aviso="{{ 'Se borrará la base de datos de '.$cl->razon_social.' (antes se guarda un respaldo). Para confirmar escribe su RUC: '.$cl->ruc }}"
                                      onsubmit="const r = prompt(this.dataset.aviso); if (r === null) return false; this.confirmacion.value = r;">
                                    @csrf
                                    <input type="hidden" name="confirmacion">
                                    <button class="ml-2 text-xs font-semibold text-slate-500 hover:text-rose-700">Eliminar</button>
                                </form>
                                {{-- Eliminar todo: su base, sus copias, sus contratos, tickets y pagos, y su registro del panel --}}
                                <form method="POST" action="{{ route('admin.clientes.eliminar.todo', $cl) }}" class="inline"
                                      data-aviso="{{ 'Se borrará TODO de '.$cl->razon_social.': su base de datos, sus copias, sus contratos, tickets y pagos, y desaparecerá del panel. No se puede deshacer. Para confirmar escribe su RUC: '.$cl->ruc }}"
                                      onsubmit="const r = prompt(this.dataset.aviso); if (r === null) return false; this.confirmacion.value = r; this.copia.value = confirm('¿Guardar una copia de su base en Respaldos por si acaso?\n\nAceptar = sí, guardar copia · Cancelar = no, borrar todo sin copia') ? 1 : 0;">
                                    @csrf
                                    <input type="hidden" name="confirmacion"><input type="hidden" name="copia" value="1">
                                    <button class="ml-2 text-xs font-bold text-rose-600 hover:text-rose-800">Eliminar todo</button>
                                </form>
                            @endif
                            @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-10 text-center text-slate-400">Aún no hay clientes. Crea el primero con “+ Nuevo cliente”.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $clientes->links() }}</div>
    </div>

    {{-- Advertencia antes de suspender --}}
    <div x-data="advertencia()" @advertir.window="abrir($event.detail)" x-show="c" x-cloak class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
        <form method="POST" :action="c?.accion" class="bg-white rounded-2xl shadow-2xl w-full max-w-lg p-5 space-y-3" @click.outside="c = null">
            @csrf
            <h2 class="text-lg font-bold">⚠ Advertir a <span x-text="c?.nombre"></span></h2>
            <p class="text-sm text-slate-500">Lo verá en todas las pantallas de su sistema hasta que pague o quites la advertencia.</p>
            <label class="block text-sm font-semibold text-slate-600">Fecha límite de pago
                <input type="date" name="aviso_fecha" x-model="fecha" @change="armar()" min="{{ now()->toDateString() }}" class="mt-1 w-full rounded-xl border-slate-300"></label>
            <label class="block text-sm font-semibold text-slate-600">Mensaje
                <textarea name="aviso_mensaje" x-model="mensaje" rows="5" required minlength="10" maxlength="600" class="mt-1 w-full rounded-xl border-slate-300 text-sm"></textarea></label>
            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="aviso_suspender" value="1" x-model="suspender" class="mt-0.5 rounded border-slate-300">
                <span>Suspender automáticamente si no paga hasta esa fecha</span></label>
            <div class="flex flex-wrap gap-2 pt-1">
                <button class="px-4 h-10 rounded-xl bg-amber-500 text-white text-sm font-bold">Enviar advertencia</button>
                <a x-show="c?.telefono" :href="'https://wa.me/' + tel() + '?text=' + encodeURIComponent(mensaje)" target="_blank" rel="noopener"
                   class="px-4 h-10 inline-flex items-center rounded-xl bg-green-600 text-white text-sm font-bold">También por WhatsApp</a>
                <button type="button" x-show="c?.mensaje" @click="quitar()" class="px-4 h-10 rounded-xl bg-slate-100 text-sm font-semibold">Quitar advertencia</button>
                <button type="button" @click="c = null" class="px-4 h-10 rounded-xl text-sm text-slate-500">Cancelar</button>
            </div>
        </form>
        <form x-ref="quitar" method="POST" :action="c?.quitar" class="hidden">@csrf</form>
    </div>
    <script>
        function buscadorClientes() {
            let peticion = 0;
            return {
                cargando: false,
                async buscar() {
                    const params = new URLSearchParams(new FormData(this.$root));
                    [...params.keys()].filter(k => !params.get(k)).forEach(k => params.delete(k));
                    const url = location.pathname + (params.toString() ? '?' + params : '');
                    const yo = ++peticion;
                    this.cargando = true;
                    try {
                        const html = await (await fetch(url, { headers: { Accept: 'text/html' } })).text();
                        if (yo !== peticion) return;
                        const nuevo = new DOMParser().parseFromString(html, 'text/html');
                        document.getElementById('lista-clientes').innerHTML = nuevo.getElementById('lista-clientes').innerHTML;
                        // Con el usuario también cambian los totales y los filtros
                        const cab = document.getElementById('cabecera-clientes'), cabNueva = nuevo.getElementById('cabecera-clientes');
                        if (cab && cabNueva) cab.querySelectorAll('[data-totales]').forEach((el, i) => { el.innerHTML = cabNueva.querySelectorAll('[data-totales]')[i]?.innerHTML ?? el.innerHTML; });
                        history.replaceState(null, '', url);
                    } catch (e) {
                        location.href = url;
                    } finally {
                        if (yo === peticion) this.cargando = false;
                    }
                },
            };
        }

        function advertencia() {
            return {
                c: null, fecha: '', mensaje: '', suspender: true,
                abrir(c) {
                    this.c = c;
                    const d = new Date(); d.setDate(d.getDate() + 5);
                    this.fecha = c.fecha || d.toISOString().slice(0, 10);
                    this.suspender = c.mensaje ? c.suspender : true;
                    if (c.mensaje) this.mensaje = c.mensaje; else this.armar();
                },
                fechaTexto() { const [a, m, d] = this.fecha.split('-'); return `${d}/${m}/${a}`; },
                armar() {
                    if (this.c?.mensaje) return;
                    this.mensaje = `Estimado cliente ${this.c.nombre}: tiene pendiente el pago del servicio TUSHPA de este mes. `
                        + `Si no se regulariza hasta el ${this.fechaTexto()}, el sistema se suspenderá automáticamente. `
                        + 'Si ya pagó, envíenos su comprobante por WhatsApp. Gracias.';
                },
                tel() { const n = (this.c?.telefono || '').replace(/\D/g, ''); return n.length === 9 ? '51' + n : n; },
                quitar() { if (confirm('¿Quitar la advertencia?')) this.$refs.quitar.submit(); },
            };
        }
    </script>
@endsection
