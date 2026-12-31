<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importação automática das tabelas de preço Hapvida (PDFs da operadora).
 *
 * hapvida_importacoes       = um arquivo PDF enviado (hash, tipo, status).
 * hapvida_importacao_itens  = uma cidade × plano lida do PDF, com os valores
 *                             novos, os atuais (na análise) e os anteriores
 *                             (guardados na gravação, para desfazer).
 *
 * Nada aqui toca em `tabelas`/`pdf`: a gravação só acontece depois da
 * conferência, pelo ImportacaoService.
 *
 * No deploy: php artisan migrate --path=database/migrations/2026_12_30_000001_create_hapvida_importacoes_tables.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hapvida_importacoes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('arquivo_nome');
            $table->string('arquivo_hash', 64)->index();
            $table->string('arquivo_caminho')->nullable();
            $table->string('tipo', 20)->nullable();          // individual | super_simples | ambulatorial | misto
            $table->unsignedSmallInteger('paginas')->default(0);
            $table->string('status', 20)->default('analisado'); // analisado | gravado | parcial | desfeito
            $table->json('opcoes')->nullable();              // formato_valor, formato_isento
            $table->json('avisos')->nullable();
            $table->timestamp('gravado_em')->nullable();
            $table->timestamp('desfeito_em')->nullable();
            $table->timestamps();
        });

        Schema::create('hapvida_importacao_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('importacao_id')->constrained('hapvida_importacoes')->cascadeOnDelete();
            $table->unsignedSmallInteger('pagina');
            $table->string('cidade_pdf', 80)->nullable();
            $table->string('uf_pdf', 2)->nullable();
            $table->unsignedBigInteger('tabela_origens_id')->nullable()->index();
            $table->unsignedBigInteger('plano_id')->nullable()->index();
            $table->string('titulo', 60)->nullable();        // NOSSO PLANO, NOSSO MEDICO, PLENO...
            $table->string('titulo_pdf', 80)->nullable();    // como está impresso ("NOSSO PLANO - FRANQUIA")
            $table->string('tipo_item', 10);                 // tabelas | pdf
            $table->boolean('ambulatorial')->default(false);
            $table->string('status', 20)->default('pronto'); // pronto | pendente | ignorado | gravado | desfeito
            $table->decimal('promo', 8, 2)->nullable();
            $table->decimal('valor_odonto', 8, 2)->nullable(); // VALOR (cheio) do odonto na página, usado quando não há VALOR PROMO
            $table->decimal('fator', 7, 4)->default(1);
            $table->json('dados_novos')->nullable();
            $table->json('dados_atuais')->nullable();
            $table->json('dados_anteriores')->nullable();
            $table->json('pendencias')->nullable();
            $table->json('alertas')->nullable();
            $table->json('obs')->nullable();
            $table->timestamp('gravado_em')->nullable();
            $table->timestamp('desfeito_em')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hapvida_importacao_itens');
        Schema::dropIfExists('hapvida_importacoes');
    }
};
