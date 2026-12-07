<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescricoes', function (Blueprint $table) {
            $table->timestamp('cancelada_em')->nullable();
            $table->foreignId('cancelada_por_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motivo_cancelamento')->nullable();
        });

        DB::statement("ALTER TABLE prescricao_semanas MODIFY status ENUM('agendada','fila_aplicacao','atendimento','aplicada','aplicacao_parcial','cancelada') NOT NULL DEFAULT 'agendada'");
        DB::statement("ALTER TABLE prescricao_semana_itens MODIFY status ENUM('aberto','aplicado','pendente','cancelado') NOT NULL DEFAULT 'aberto'");
        DB::statement("ALTER TABLE financeiro_parcelas MODIFY status ENUM('aberta','paga','parcial','cancelada') NOT NULL DEFAULT 'aberta'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE financeiro_parcelas MODIFY status ENUM('aberta','paga','parcial') NOT NULL DEFAULT 'aberta'");
        DB::statement("ALTER TABLE prescricao_semana_itens MODIFY status ENUM('aberto','aplicado','pendente') NOT NULL DEFAULT 'aberto'");
        DB::statement("ALTER TABLE prescricao_semanas MODIFY status ENUM('agendada','fila_aplicacao','atendimento','aplicada','aplicacao_parcial') NOT NULL DEFAULT 'agendada'");

        Schema::table('prescricoes', function (Blueprint $table) {
            $table->dropForeign(['cancelada_por_user_id']);
            $table->dropColumn(['cancelada_em', 'cancelada_por_user_id', 'motivo_cancelamento']);
        });
    }
};
