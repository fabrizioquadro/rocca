<?php

namespace App\Models;

use App\Enums\StatusSemana;
use App\Enums\StatusSemanaItem;
use App\Enums\TipoMedicamento;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class PrescricaoSemana extends Model
{
    use HasFactory;

    /**
     * Nome da tabela.
     *
     * @var string
     */
    protected $table = 'prescricao_semanas';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'prescricao_id',
        'numero',
        'data_prevista',
        'sem_aplicacao',
        'status',
        'liberado_por_user_id',
        'liberado_em',
        'chegada_em',
        'observacao',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'data_prevista' => 'date',
        'sem_aplicacao' => 'boolean',
        'status' => StatusSemana::class,
        'liberado_em' => 'datetime',
        'chegada_em' => 'datetime',
    ];

    /**
     * Prescrição da semana.
     */
    public function prescricao()
    {
        return $this->belongsTo(Prescricao::class, 'prescricao_id');
    }

    /**
     * Medicamentos/combos da semana.
     */
    public function itens()
    {
        return $this->hasMany(PrescricaoSemanaItem::class, 'prescricao_semana_id');
    }

    /**
     * Parcelas geradas a partir desta semana.
     */
    public function parcelas()
    {
        return $this->hasMany(FinanceiroParcela::class, 'prescricao_semana_id');
    }

    /**
     * Administrador que liberou a semana sem a parcela paga.
     */
    public function liberadoPor()
    {
        return $this->belongsTo(User::class, 'liberado_por_user_id');
    }

    /**
     * Atendimentos da semana: o paciente pode vir mais de uma vez quando a
     * aplicação fica parcial.
     */
    public function atendimentos()
    {
        return $this->hasMany(PrescricaoSemanaAtendimento::class, 'prescricao_semana_id')->orderBy('iniciado_em');
    }

    /**
     * Atendimento aberto — é ele que mantém a semana em "Em Atendimento".
     */
    public function atendimentoAberto()
    {
        return $this->hasOne(PrescricaoSemanaAtendimento::class, 'prescricao_semana_id')
            ->whereNull('finalizado_em');
    }

    /**
     * A semana pode iniciar um atendimento agora? (primeira vez na fila ou
     * volta do paciente depois de uma aplicação parcial)
     */
    public function getPodeIniciarAtendimentoAttribute(): bool
    {
        return ! $this->prescricao?->esta_cancelada
            && in_array($this->status, [StatusSemana::FilaAplicacao, StatusSemana::AplicacaoParcial], true)
            && $this->atendimentoAberto === null;
    }

    /**
     * O usuário logado é quem está com o atendimento aberto desta semana?
     */
    public function getAtendimentoEmAbertoDoUsuarioAttribute(): bool
    {
        $atendimento = $this->atendimentoAberto;

        return $atendimento !== null
            && (int) $atendimento->iniciado_por_user_id === (int) auth()->id();
    }

    /**
     * O atendimento desta semana está livre para o usuário logado mexer?
     * (não tem atendimento aberto ou o atendimento aberto é dele)
     */
    public function getAtendimentoLivreParaMimAttribute(): bool
    {
        return $this->atendimentoAberto === null || $this->atendimento_em_aberto_do_usuario;
    }

    /**
     * Chegada do paciente formatada (d/m/Y H:i).
     */
    public function getChegadaEmFormatadaAttribute(): ?string
    {
        return $this->chegada_em?->format('d/m/Y H:i');
    }

    /**
     * Tempo de espera desde a chegada — só enquanto a semana está na fila.
     */
    public function getTempoDeEsperaAttribute(): ?string
    {
        if (! $this->chegada_em || $this->status !== StatusSemana::FilaAplicacao) {
            return null;
        }

        $minutos = (int) $this->chegada_em->diffInMinutes(now());

        return $minutos < 60
            ? $minutos.' min'
            : intdiv($minutos, 60).'h '.($minutos % 60).'min';
    }

    /**
     * A semana foi liberada para a fila sem a parcela paga?
     */
    public function getFoiLiberadaAttribute(): bool
    {
        return $this->liberado_por_user_id !== null;
    }

    /**
     * Texto da liberação: "Liberada sem pagamento por Fulano em 15/09/2026 14:30".
     */
    public function getLiberacaoDescricaoAttribute(): ?string
    {
        if (! $this->foi_liberada) {
            return null;
        }

        return 'Liberada sem pagamento por '.($this->liberadoPor?->nome ?? 'usuário removido')
            .($this->liberado_em ? ' em '.$this->liberado_em->format('d/m/Y H:i') : '');
    }

    /**
     * Valor total da semana (quantidade cobrada x valor de cada item).
     */
    public function getValorTotalAttribute(): float
    {
        return (float) $this->itens->sum(fn (PrescricaoSemanaItem $item) => $item->valor_total);
    }

    /**
     * Valor total formatado (R$ 0,00).
     */
    public function getValorTotalFormatadoAttribute(): string
    {
        return 'R$ '.number_format($this->valor_total, 2, ',', '.');
    }

    /**
     * A semana possui algum item que gera aplicação?
     */
    public function getTemAplicacaoAttribute(): bool
    {
        return $this->itens->contains(fn (PrescricaoSemanaItem $item) => $item->gera_aplicacao);
    }

    /**
     * A semana já foi aplicada? Vale como "aplicada" a semana Aplicada e a com
     * Aplicação Parcial (o paciente veio e a aplicação foi feita, ainda que
     * parcialmente). Semana em fila/atendimento ainda não conta.
     *
     * É o que decide se a parcela pode ficar vencida: quem não foi aplicado não
     * fica com parcela vencida, mesmo com a data passada.
     */
    public function getFoiAplicadaAttribute(): bool
    {
        return in_array($this->status, [StatusSemana::Aplicada, StatusSemana::AplicacaoParcial], true);
    }

    /**
     * Semanas já aplicadas (para consultas).
     */
    public function scopeAplicadas($query)
    {
        return $query->whereIn('status', [StatusSemana::Aplicada->value, StatusSemana::AplicacaoParcial->value]);
    }

    /**
     * Datas em que a semana foi aplicada, sem repetir e em ordem. Mais de uma
     * quando o paciente voltou em outro dia para completar a aplicação.
     *
     * @return Collection<int, Carbon>
     */
    public function getDatasDeAplicacaoAttribute(): Collection
    {
        return $this->itens
            ->flatMap(fn (PrescricaoSemanaItem $item) => $item->aplicacoes)
            ->pluck('aplicado_em')
            ->filter()
            ->map(fn (Carbon $data) => $data->copy()->startOfDay())
            ->unique(fn (Carbon $data) => $data->toDateString())
            ->sortBy(fn (Carbon $data) => $data->toDateString())
            ->values();
    }

    /**
     * Data de aplicação formatada (d/m/Y). Nula quando a semana ainda não teve
     * aplicação; com dois dias, as duas datas separadas por "·".
     */
    public function getDataAplicacaoFormatadaAttribute(): ?string
    {
        $datas = $this->datas_de_aplicacao
            ->map(fn (Carbon $data) => $data->format('d/m/Y'))
            ->all();

        return $datas ? implode(' · ', $datas) : null;
    }

    /**
     * A semana pode ser alterada (editar/excluir)? Só enquanto não existe
     * aplicação: semanas sem nada a aplicar ou ainda "Agendada".
     * Qualquer outro status (fila, atendimento, aplicada, aplicação parcial
     * e um futuro "cancelada") bloqueia a alteração.
     */
    public function getPodeSerAlteradaAttribute(): bool
    {
        return $this->status !== StatusSemana::Cancelada
            && ! $this->prescricao?->esta_cancelada && (! $this->tem_aplicacao
            || $this->status === StatusSemana::Agendada
            || $this->status === StatusSemana::AplicacaoParcial);
    }

    /**
     * Explicação do bloqueio, para exibir no tooltip da tela.
     */
    public function getMotivoBloqueioAttribute(): ?string
    {
        if ($this->pode_ser_alterada) {
            return null;
        }

        return 'Semana '.$this->status->label().' — só pode ser alterada enquanto não há aplicação.';
    }

    /**
     * A semana já tem aplicação de medicamento do tipo Ampola/Miligrama?
     * Essas aplicações consomem estoque e ficam registradas: com elas lançadas
     * a semana (e a prescrição) não podem mais ser excluídas.
     */
    public function getTemAplicacaoAmpolaMiligramaAttribute(): bool
    {
        $ids = $this->itens->pluck('id');

        if ($ids->isEmpty()) {
            return false;
        }

        return PrescricaoSemanaAplicacao::query()
            ->whereIn('prescricao_semana_item_id', $ids)
            ->whereHas('medicamento', fn ($query) => $query->whereIn('tipo', [
                TipoMedicamento::Ampola->value,
                TipoMedicamento::Miligrama->value,
            ]))
            ->exists();
    }

    /**
     * A semana pode ser excluída? Só enquanto não houver aplicação de
     * Ampola/Miligrama — a exclusão apaga as aplicações e não dá para desfazer.
     * Aplicação de procedimento (Bio/Coleta) não bloqueia.
     */
    public function getPodeSerExcluidaAttribute(): bool
    {
        return ! $this->prescricao?->esta_cancelada && ! $this->tem_aplicacao_ampola_miligrama;
    }

    /**
     * Explicação do bloqueio da exclusão, para exibir no tooltip da tela.
     */
    public function getMotivoBloqueioExclusaoAttribute(): ?string
    {
        if ($this->pode_ser_excluida) {
            return null;
        }

        return 'Semana com aplicação de Ampola/Miligrama — a exclusão apagaria essas aplicações.';
    }

    /**
     * Semanas ANTERIORES a esta que ainda estão "Agendada".
     *
     * A aplicação é sequencial, mas dá para mandar mais de uma semana para a
     * fila em sequência: basta que a semana anterior NÃO esteja mais
     * "Agendada" (pode estar na fila, em atendimento ou já aplicada).
     * Semana "sem aplicação" já nasce Aplicada e por isso não bloqueia nada.
     *
     * @return Collection<int, PrescricaoSemana>
     */
    public function getSemanasAnterioresPendentesAttribute(): Collection
    {
        return $this->prescricao->semanas
            ->filter(fn (PrescricaoSemana $semana) => $semana->numero < $this->numero
                && $semana->status === StatusSemana::Agendada)
            ->values();
    }

    /**
     * A semana pode ser enviada para a fila de aplicação? Só se nenhuma
     * semana anterior estiver ainda "Agendada".
     */
    public function getPodeIrParaFilaAttribute(): bool
    {
        return ! $this->prescricao?->esta_cancelada && $this->semanas_anteriores_pendentes->isEmpty();
    }

    /**
     * Explicação do bloqueio do envio para a fila, para exibir na tela.
     */
    public function getMotivoBloqueioFilaAttribute(): ?string
    {
        $pendentes = $this->semanas_anteriores_pendentes;

        if ($pendentes->isEmpty()) {
            return null;
        }

        if ($pendentes->count() === 1) {
            $numero = $pendentes->first()->numero;

            return 'Aplicação sequencial: a semana '.$numero
                .' ainda está "Agendada". Envie a semana '.$numero
                .' para a fila antes da semana '.$this->numero.'.';
        }

        // Lista curta: não vale poluir o tooltip com 9 semanas
        $numeros = $pendentes->take(4)->pluck('numero')->implode(', ')
            .($pendentes->count() > 4 ? ' e mais '.($pendentes->count() - 4) : '');

        return 'Aplicação sequencial: as semanas '.$numeros
            .' ainda estão "Agendadas". Envie elas para a fila antes da semana '.$this->numero.'.';
    }

    /**
     * A semana não tem nada a cobrar? Parcela não gerada (semana sem valor) ou
     * parcela de valor zero — ex.: procedimento sem custo (Bioimpedância).
     */
    public function getSemCobrancaAttribute(): bool
    {
        $parcela = $this->parcelas->first();

        return ! $parcela || (float) $parcela->valor <= 0;
    }

    /**
     * O pagamento não impede a fila de aplicação: a parcela está paga ou não há
     * nada a pagar. Quando é false, o envio exige a liberação de um
     * administrador (email + senha).
     */
    public function getPagamentoLiberadoAttribute(): bool
    {
        return $this->sem_cobranca || (bool) $this->parcelas->first()?->esta_paga;
    }

    /**
     * A listagem de semanas oferece "Enviar para Fila de Aplicação"? Só para
     * semana paga (ou sem nada a pagar) que ainda não entrou no fluxo:
     * "Agendada" ou com aplicação parcial (a volta do paciente).
     */
    private function envioParaFilaNoMenu(): bool
    {
        return ! $this->prescricao?->esta_cancelada
            && in_array($this->status, [StatusSemana::Agendada, StatusSemana::AplicacaoParcial], true)
            && $this->pagamento_liberado;
    }

    /**
     * O envio pelo menu está liberado? Sem isso a opção aparece desabilitada
     * com o motivo (aplicação sequencial).
     */
    public function getPodeEnviarParaFilaAttribute(): bool
    {
        return $this->envioParaFilaNoMenu()
            && ($this->status !== StatusSemana::Agendada || $this->pode_ir_para_fila);
    }

    /**
     * Por que o menu não deixa enviar (opção desabilitada com o tooltip)?
     * Null quando o envio está liberado ou quando a opção nem aparece.
     */
    public function getMotivoBloqueioEnvioFilaAttribute(): ?string
    {
        if (! $this->envioParaFilaNoMenu() || $this->pode_enviar_para_fila) {
            return null;
        }

        return $this->motivo_bloqueio_fila;
    }

    /**
     * A semana pode voltar para "Agendada"? Só enquanto está na fila de
     * aplicação ou em atendimento e nenhuma aplicação foi registrada — é o
     * caminho de volta do paciente que não compareceu.
     *
     * Item que não gera aplicação (consulta, procedimento) nasce "Aplicado"
     * e NÃO conta: ele nunca foi aplicado de verdade.
     */
    public function getPodeVoltarParaAgendadaAttribute(): bool
    {
        if (! in_array($this->status, [StatusSemana::FilaAplicacao, StatusSemana::Atendimento], true)) {
            return false;
        }

        return ! $this->itens->contains(fn (PrescricaoSemanaItem $item) => $item->gera_aplicacao
            && $item->status === StatusSemanaItem::Aplicado);
    }

    /**
     * Data prevista formatada (d/m/Y).
     */
    public function getDataPrevistaFormatadaAttribute(): ?string
    {
        return $this->data_prevista?->format('d/m/Y');
    }

    /**
     * Dias de atraso da semana: hoje menos a data prevista. Zero quando a
     * semana não tem data prevista ou ainda não venceu.
     */
    public function getDiasDeAtrasoAttribute(): int
    {
        if (! $this->data_prevista) {
            return 0;
        }

        $hoje = now()->startOfDay();
        $prevista = $this->data_prevista->startOfDay();

        if ($prevista->greaterThanOrEqualTo($hoje)) {
            return 0;
        }

        return (int) $prevista->diffInDays($hoje);
    }

    /**
     * Semanas seguintes que acompanham o atraso desta: as que ainda não
     * entraram em atendimento e têm data prevista (aplicada não volta atrás).
     */
    public function getSemanasSeguintesParaRemanejarAttribute(): Collection
    {
        return $this->prescricao->semanas
            ->filter(fn (PrescricaoSemana $semana) => $semana->numero > $this->numero
                && $semana->data_prevista !== null
                && in_array($semana->status, [StatusSemana::Agendada, StatusSemana::FilaAplicacao], true))
            ->sortBy('numero')
            ->values();
    }

    /**
     * Proposta de remanejamento exibida ao enviar a semana atrasada para a
     * fila: o atraso em dias e as novas datas das semanas seguintes.
     *
     * @return array{atraso: int, semanas: array<int, array{numero: int, de: string, para: string}>}
     */
    public function getRemanejamentoAttribute(): array
    {
        $atraso = $this->dias_de_atraso;

        $semanas = $atraso > 0
            ? $this->semanas_seguintes_para_remanejar
                ->map(fn (PrescricaoSemana $semana) => [
                    'numero' => (int) $semana->numero,
                    'de' => $semana->data_prevista->format('d/m/Y'),
                    'para' => $semana->data_prevista->copy()->addDays($atraso)->format('d/m/Y'),
                ])
                ->all()
            : [];

        return ['atraso' => $semanas ? $atraso : 0, 'semanas' => $semanas];
    }

    /**
     * Resumo da semana para o histórico (chave => valor).
     *
     * @return array<string, string>
     */
    public function resumoParaLog(): array
    {
        $itens = $this->itensParaLog();

        return [
            'Data prevista' => $this->data_prevista_formatada ?? '—',
            'Sem aplicação' => $this->sem_aplicacao ? 'Sim' : 'Não',
            'Status' => $this->status->label(),
            'Itens' => $itens ? implode(' · ', $itens) : 'Nenhum item',
            'Valor' => $this->valor_total_formatado,
        ];
    }

    /**
     * Itens da semana em texto, na ordem — usado para comparar antes/depois.
     *
     * @return array<int, string>
     */
    public function itensParaLog(): array
    {
        return $this->itens
            ->map(fn (PrescricaoSemanaItem $item) => $item->quantidade_formatada.'× '.$item->nome
                .' ('.$item->valor_formatado.')')
            ->values()
            ->all();
    }
}
