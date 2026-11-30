<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liga o PIX de equipe aos pedidos que ele paga. Antes, cada clique em "gerar PIX"
 * criava um txid novo e o pedido (pending_team_users.txid) só guardava o último:
 * pagar um QR antigo não ativava ninguém (caso Amuedo, 26/11/2026).
 *
 * Rodar SÓ com --path:
 *   php artisan migrate --path=database/migrations/2026_11_27_000001_add_pending_ids_to_pix_pendentes_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pix_pendentes', function (Blueprint $table) {
            $table->json('pending_ids')->nullable()->after('assinatura_id');
        });
    }

    public function down(): void
    {
        Schema::table('pix_pendentes', function (Blueprint $table) {
            $table->dropColumn('pending_ids');
        });
    }
};
