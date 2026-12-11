@extends('layouts.app')
@section('title', 'Empresas')

@section('content')
    @include('empresas.partials.alert')

    <div class="flex flex-col sm:flex-row justify-between gap-3 mb-4">
        <div>
            <h2 class="text-2xl font-bold text-gray-800">Empresas Registradas</h2>
            <p class="text-gray-500 text-sm mt-1">Gestiona las empresas del sistema</p>
        </div>

        {{-- Las empresas nuevas las crea el panel TUSHPA; en un estudio contable, "Empresas del estudio" --}}
        @if (\App\Support\Estudio::activo() && auth()->user()->esAdmin())
            <a href="{{ route('estudio.index') }}"
               class="inline-flex justify-center items-center gap-2 px-4 py-2 rounded-xl bg-indigo-600 text-white text-sm font-semibold hover:bg-indigo-700 transition whitespace-nowrap">
                <i class="fas fa-plus"></i>
                Empresas del estudio
            </a>
        @endif
    </div>

    <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-gray-500 text-xs uppercase">
                <tr>
                    <th class="px-4 py-3 text-left">RUC</th>
                    <th class="px-4 py-3 text-left">Razón Social</th>
                    <th class="px-4 py-3 text-left">Dirección</th>
                    <th class="px-4 py-3 text-center">SUNAT</th>
                    <th class="px-4 py-3 text-left">Estado</th>
                    <th class="px-4 py-3 text-right">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($empresas as $empresa)
                    <tr class="hover:bg-gray-50">
                        <td class="px-4 py-3 font-medium text-gray-700">{{ $empresa->IdEmpresa }}</td>
                        <td class="px-4 py-3 text-gray-700">
                            @php $logo = \App\Support\LogoNegocio::de(null, $empresa->LogEmpresa); @endphp
                            <div class="flex items-center gap-3">
                                <span class="w-10 h-10 rounded-lg border border-gray-100 bg-white flex items-center justify-center overflow-hidden shrink-0">
                                    @if ($logo)<img src="{{ asset($logo) }}" alt="" class="w-full h-full object-contain p-0.5">@else<i class="fas fa-building text-gray-300"></i>@endif
                                </span>
                                {{ $empresa->NomEmpresa }}
                            </div>
                        </td>
                        <td class="px-4 py-3 text-gray-500">{{ Str::limit($empresa->DirEmpresa, 40) }}</td>
                        <td class="px-4 py-3 text-center">
                            {{-- Producción = los comprobantes valen ante SUNAT; Beta = solo pruebas --}}
                            @if ((string) $empresa->produccion === '1')
                                <span class="px-2 py-0.5 rounded-full text-xs font-bold bg-emerald-100 text-emerald-700">PRODUCCIÓN</span>
                            @else
                                <span class="px-2 py-0.5 rounded-full text-xs font-bold bg-amber-100 text-amber-700">BETA</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-center">
                            <span class="px-2 py-0.5 rounded-full text-xs {{ $empresa->EstEmpresa == 'Activo' ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700' }}">
                                {{ $empresa->EstEmpresa }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-right space-x-2 whitespace-nowrap">
                            <a href="{{ route('empresas.edit', $empresa->IdEmpresa) }}" 
                               class="text-indigo-600 hover:underline inline-flex items-center gap-1">
                                <i class="fas fa-edit"></i> Editar
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-6 text-center text-gray-400">
                            <i class="fas fa-folder-open text-3xl mb-2"></i>
                            <p>No hay empresas registradas</p>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($empresas->hasPages())
        <div class="mt-4">{{ $empresas->links() }}</div>
    @endif
@endsection