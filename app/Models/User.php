<?php

// app/Models/User.php

namespace App\Models;

use App\Support\Acciones;
use App\Support\Clinica;
use App\Support\Tenancy\ModoSoporte;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    use Notifiable;

    protected $table = 'users';

    protected $primaryKey = 'IdUsuario';

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    public function sucursal()
    {
        return $this->belongsTo(EmpresaNegocio::class, 'id_empresa_negocio', 'id_empresa_negocio');
    }

    public function roles()
    {
        return $this->belongsToMany(\stdClass::class, 'role_user', 'user_IdUsuario', 'role_id');
        // si luego quieres un Model Role, cámbialo por Role::class
    }

    public function modulos()
    {
        return $this->belongsToMany(Modulo::class, 'modulos_usuario', 'user_IdUsuario', 'mod_id');
    }

    public function rolPrincipal(): ?string
    {
        return DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('user_IdUsuario', $this->IdUsuario)
            ->value('roles.name');
    }

    // IDs de la tabla roles: 2 = admin, 4 = caja, 8 = mozo
    public function tieneRol(array $roleIds): bool
    {
        return (bool) array_intersect($this->rolesIds(), array_map('intval', $roleIds));
    }

    /** @var array<int, int>|null Roles leídos una sola vez por petición (el menú y los permisos los consultan varias veces) */
    private ?array $rolesCache = null;

    /** @return array<int, int> */
    private function rolesIds(): array
    {
        return $this->rolesCache ??= array_values(array_unique(array_merge(
            DB::table('role_user')->where('user_IdUsuario', $this->IdUsuario)->pluck('role_id')->map(fn ($id) => (int) $id)->all(),
            // Soporte con «Puede hacer cambios» trabaja como administrador, aunque haya entrado como otro usuario
            ModoSoporte::conTodo() && (int) $this->IdUsuario === (int) Auth::guard('web')->id() ? [2] : []
        )));
    }

    public function esAdmin(): bool
    {
        return $this->tieneRol([2]);
    }

    /** ¿Puede hacer esta acción especial (anular ventas, cobrar a otro precio…)? Ver App\Support\Acciones */
    public function puede(string $accion): bool
    {
        return Acciones::puede($this, $accion);
    }

    /** ¿Tiene asignada esta opción del menú? (el administrador tiene todo) */
    public function tieneModulo(string $url): bool
    {
        return $this->esAdmin() || $this->modulos()->where('mod_url', $url)->exists();
    }

    public function esAdminOCaja(): bool
    {
        return $this->tieneRol([2, 4]);
    }

    /**
     * Puede abrir turno de caja y cobrar: administrador y caja; en clínicas, también el doctor si la sucursal lo permite
     * (Sucursales › "Los doctores pueden cobrar sus atenciones").
     */
    public function puedeCobrar(): bool
    {
        return $this->esAdminOCaja() || ($this->tieneRol([Clinica::ROL_DOCTOR])
            && (bool) DB::table('empresa_negocios')->where('id_empresa_negocio', $this->id_empresa_negocio)->value('clinica_doctor_cobra'));
    }

    /** Contador: solo ve lo contable y tributario que el administrador le dio en su menú */
    public function esContador(): bool
    {
        return $this->tieneRol([15]);
    }

    /** ¿Es contador y tiene en su menú alguna de estas opciones? */
    public function contadorCon(string ...$urls): bool
    {
        if (! $this->esContador()) {
            return false;
        }
        foreach ($urls as $url) {
            if ($this->tieneModulo($url)) {
                return true;
            }
        }

        return false;
    }

    /** Vendedor: arma pedidos (proformas) en el punto de venta sin abrir caja; la caja los cobra */
    public function esVendedor(): bool
    {
        return $this->tieneRol([5]);
    }

    public function esMozo(): bool
    {
        return $this->tieneRol([8]);
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class, 'emp_id', 'emp_id');
    }

    public function rutaInicio(): string
    {
        return match ($this->rolPrincipal()) {
            'mozo' => 'comandas.seleccion', // el mozo entra directo a las mesas
            'entrenador' => 'entrenador.index', // el entrenador entra a su panel
            'motorizado' => 'repartidor.mio', // el motorizado entra a sus repartos
            'promotor' => 'comandas.seleccion', // el promotor toma pedidos como un mozo
            'cobrador' => 'prestamos.cobranza', // el cobrador de préstamos entra a su ruta del día
            // El vendedor entra a armar pedidos: a Tomar Pedido si su sucursal trabaja con pedidos
            'vendedor' => (bool) DB::table('empresa_negocios')->where('id_empresa_negocio', $this->id_empresa_negocio)->value('trabaja_pedidos') ? 'pv.pedido' : 'pv.index',
            'caja' => 'inicio', // accesos del menú del usuario
            default => 'inicio', // admin y cualquier otro caso
        };
    }
}
