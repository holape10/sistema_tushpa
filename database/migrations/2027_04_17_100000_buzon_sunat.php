<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Buzón SOL de SUNAT (apagado hasta activarlo en cada empresa):
 *  - buzon_sunat: cada notificación que el sistema leyó del buzón (solo la lista: no se abren, siguen "no leídas")
 *  - buzon_sunat_revisiones: cada vez que el sistema entró a revisar y cómo le fue (para avisar si no pudo)
 *  - empresa: si se revisa y, opcional, un usuario SOL secundario solo para el buzón (si no, la clave SOL principal)
 *  - users.telegram_sunat: el aviso por Telegram de cada notificación nueva
 *  - el menú "Buzón SUNAT" para administradores y contadores
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('buzon_sunat')) {
            Schema::create('buzon_sunat', function (Blueprint $t) {
                $t->id();
                $t->string('IdEmpresa', 11);
                $t->char('huella', 40);
                $t->string('asunto', 500);
                $t->dateTime('fecha');
                $t->string('etiqueta', 80)->nullable();
                $t->string('tipo', 80)->nullable();
                $t->string('numero', 40)->nullable();
                $t->boolean('urgente')->default(false);
                $t->dateTime('visto_at')->nullable();
                $t->timestamps();
                $t->unique(['IdEmpresa', 'huella']);
                $t->index(['IdEmpresa', 'fecha']);
            });
        }
        if (! Schema::hasTable('buzon_sunat_revisiones')) {
            Schema::create('buzon_sunat_revisiones', function (Blueprint $t) {
                $t->id();
                $t->string('IdEmpresa', 11);
                $t->string('estado', 20);
                $t->string('mensaje', 255)->nullable();
                $t->unsignedInteger('total')->nullable();
                $t->unsignedInteger('nuevas')->default(0);
                $t->timestamp('created_at')->nullable();
                $t->index(['IdEmpresa', 'id']);
            });
        }
        if (Schema::hasTable('empresa') && ! Schema::hasColumn('empresa', 'buzon_activo')) {
            Schema::table('empresa', function (Blueprint $t) {
                $t->boolean('buzon_activo')->default(false);
                $t->string('buzon_usuario', 20)->nullable();
                $t->text('buzon_clave')->nullable();
            });
        }
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'telegram_sunat')) {
            Schema::table('users', fn (Blueprint $t) => $t->boolean('telegram_sunat')->default(true));
        }

        if (Schema::hasTable('modulos') && Schema::hasTable('modulos_usuario')) {
            $id = DB::table('modulos')->where('mod_url', '/sunat/buzon')->value('mod_id');
            if (! $id) {
                $grupo = DB::table('modulos')->where('mod_url', '/sunat/envios')->value('mod_gen') ?? 'SUNAT';
                $id = DB::table('modulos')->insertGetId(['mod_nom' => 'Buzón SUNAT', 'mod_url' => '/sunat/buzon', 'mod_gen' => $grupo]);
            }
            // Administradores y contadores
            $usuarios = DB::table('role_user')->whereIn('role_id', [2, 15])->pluck('user_IdUsuario')->unique();
            foreach ($usuarios as $usuario) {
                if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $id)->exists()) {
                    DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('modulos')) {
            $id = DB::table('modulos')->where('mod_url', '/sunat/buzon')->value('mod_id');
            DB::table('modulos_usuario')->where('mod_id', $id)->delete();
            DB::table('modulos')->where('mod_id', $id)->delete();
        }
        if (Schema::hasColumn('users', 'telegram_sunat')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('telegram_sunat'));
        }
        if (Schema::hasColumn('empresa', 'buzon_activo')) {
            Schema::table('empresa', fn (Blueprint $t) => $t->dropColumn(['buzon_activo', 'buzon_usuario', 'buzon_clave']));
        }
        Schema::dropIfExists('buzon_sunat_revisiones');
        Schema::dropIfExists('buzon_sunat');
    }
};
