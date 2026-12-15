{{-- Delivery y recojo pedidos por la carta: a caja y al administrador les avisa en cualquier pantalla (en la de mesas ya salen) --}}
@if (auth()->user() instanceof \App\Models\User && auth()->user()->esAdminOCaja() && ! request()->routeIs('comandas.seleccion'))
    @if (\App\Support\PedidoCarta::recibe(\App\Models\EmpresaNegocio::find(auth()->user()->id_empresa_negocio)))
        @include('empresas.comandas.partials.solicitudes_carta', ['soloWeb' => true])
    @endif
@endif
