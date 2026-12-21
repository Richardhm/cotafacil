<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PIX avulso (21/12/2026): cobrança de valor livre gerada pelo desenvolvedor no
 * /financeiro e enviada à mão ao cliente (QR Code + copia e cola), sem abrir o app
 * do banco. Reaproveita pix_pendentes: tipo 'avulso' + colunas de exibição.
 *
 * Rodar em produção SOMENTE com:
 *   php artisan migrate --force --path=database/migrations/2026_12_21_000001_add_avulso_to_pix_pendentes_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        // MODIFY/ENUM é MySQL puro — no sqlite dos testes a coluna já é string.
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE pix_pendentes MODIFY COLUMN tipo ENUM('new_user', 'renewal', 'team_user', 'avulso') NOT NULL DEFAULT 'new_user'");
            // 'cancelled' = avulso removido na Efi pelo recebedor (valor digitado errado etc.)
            DB::statement("ALTER TABLE pix_pendentes MODIFY COLUMN status ENUM('pending', 'approved', 'cancelled') NOT NULL DEFAULT 'pending'");
        }

        Schema::table('pix_pendentes', function (Blueprint $table) {
            $table->string('descricao', 140)->nullable();   // solicitacaoPagador (máx. 140 na Efi); sem after(): fica no fim
            $table->string('pagador_nome', 200)->nullable()->after('descricao');
            $table->unsignedBigInteger('loc_id')->nullable()->after('pagador_nome'); // loc.id da Efi: regera o QR depois
            $table->text('copia_cola')->nullable()->after('loc_id');
            $table->timestamp('expira_em')->nullable()->after('copia_cola');
            $table->timestamp('pago_em')->nullable()->after('expira_em');
        });
    }

    public function down(): void
    {
        Schema::table('pix_pendentes', function (Blueprint $table) {
            $table->dropColumn(['descricao', 'pagador_nome', 'loc_id', 'copia_cola', 'expira_em', 'pago_em']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE pix_pendentes MODIFY COLUMN tipo ENUM('new_user', 'renewal', 'team_user') NOT NULL DEFAULT 'new_user'");
            DB::statement("ALTER TABLE pix_pendentes MODIFY COLUMN status ENUM('pending', 'approved') NOT NULL DEFAULT 'pending'");
        }
    }
};
