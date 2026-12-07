<?php

namespace App\Services;

use App\Enums\StatusParcela;
use App\Enums\StatusSemana;
use App\Enums\StatusSemanaItem;
use App\Enums\TipoLogPrescricao;
use App\Models\Prescricao;
use App\Models\PrescricaoLog;
use Illuminate\Support\Facades\DB;

class PrescricaoCancelamentoService
{
    public function cancelar(Prescricao $prescricao, string $motivo): void
    {
        DB::transaction(function () use ($prescricao, $motivo) {
            $prescricao = Prescricao::query()->lockForUpdate()->findOrFail($prescricao->id);

            if ($prescricao->cancelada_em) {
                return;
            }

            $agora = now();
            $usuarioId = auth()->id();

            $prescricao->semanas()->with(['itens', 'atendimentos' => fn ($query) => $query->whereNull('finalizado_em')])
                ->lockForUpdate()->get()->each(function ($semana) use ($agora, $usuarioId) {
                    $semana->itens->each(function ($item) {
                        if ($item->status !== StatusSemanaItem::Aplicado) {
                            $item->update(['status' => StatusSemanaItem::Cancelado->value]);
                        }
                    });

                    if (in_array($semana->status, [StatusSemana::Agendada, StatusSemana::FilaAplicacao, StatusSemana::Atendimento, StatusSemana::AplicacaoParcial], true)) {
                        $semana->update(['status' => StatusSemana::Cancelada->value]);
                    }

                    foreach ($semana->atendimentos as $atendimento) {
                        $observacao = trim((string) $atendimento->observacao);
                        $linha = 'Atendimento encerrado pelo cancelamento da prescrição.';
                        $atendimento->update([
                            'finalizado_em' => $agora,
                            'finalizado_por_user_id' => $usuarioId,
                            'observacao' => $observacao === '' ? $linha : $observacao."\n".$linha,
                        ]);
                    }
                });

            $prescricao->financeiro?->parcelas()
                ->whereIn('status', [StatusParcela::Aberta->value, StatusParcela::Parcial->value])
                ->update(['status' => StatusParcela::Cancelada->value, 'updated_at' => $agora]);

            $prescricao->forceFill([
                'cancelada_em' => $agora,
                'cancelada_por_user_id' => $usuarioId,
                'motivo_cancelamento' => $motivo,
            ])->save();

            PrescricaoLog::registrar($prescricao, TipoLogPrescricao::Cancelamento, 'Prescrição cancelada.', [
                'detalhes' => [
                    'Motivo' => $motivo,
                    'Semanas abertas canceladas' => (string) $prescricao->semanas()->where('status', StatusSemana::Cancelada->value)->count(),
                    'Parcelas abertas canceladas' => (string) ($prescricao->financeiro?->parcelas()->where('status', StatusParcela::Cancelada->value)->count() ?? 0),
                ],
            ]);
        });
    }
}
