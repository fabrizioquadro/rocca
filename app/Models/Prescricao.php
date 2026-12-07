<?php

namespace App\Models;

use App\Enums\StatusSemana;
use App\Enums\TipoAtendimento;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class Prescricao extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Nome da tabela.
     *
     * @var string
     */
    protected $table = 'prescricoes';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'paciente_id',
        'medico_id',
        'medico_nome',
        'clinica_id',
        'tipo_atendimento',
        'agendamento',
        'observacoes',
        'user_id',
        'cancelada_em',
        'cancelada_por_user_id',
        'motivo_cancelamento',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'tipo_atendimento' => TipoAtendimento::class,
        'cancelada_em' => 'datetime',
    ];

    /**
     * Paciente da prescrição.
     */
    public function paciente()
    {
        return $this->belongsTo(Paciente::class, 'paciente_id');
    }

    /**
     * Clínica onde a prescrição foi feita.
     */
    public function clinica()
    {
        return $this->belongsTo(Clinica::class, 'clinica_id');
    }

    /**
     * Usuário que cadastrou.
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function canceladaPor()
    {
        return $this->belongsTo(User::class, 'cancelada_por_user_id');
    }

    public function getEstaCanceladaAttribute(): bool
    {
        return $this->cancelada_em !== null;
    }

    /**
     * Semanas da prescrição (ordenadas pela numeração, que segue a data).
     */
    public function semanas()
    {
        return $this->hasMany(PrescricaoSemana::class, 'prescricao_id')->orderBy('numero');
    }

    /**
     * Financeiro (mestre) gerado pela prescrição.
     */
    public function financeiro()
    {
        return $this->hasOne(Financeiro::class, 'prescricao_id');
    }

    /**
     * Notas fiscais (NFS-e) emitidas para a prescrição.
     */
    public function notasFiscais()
    {
        return $this->hasMany(PrescricaoNotaFiscal::class, 'prescricao_id')->orderBy('numero');
    }

    /**
     * Anexos da prescrição.
     */
    public function anexos()
    {
        return $this->hasMany(PrescricaoAnexo::class, 'prescricao_id')->latest('id');
    }

    /**
     * Observações registradas na prescrição (linha do tempo).
     * O nome não pode ser "observacoes" porque a prescrição já tem uma coluna
     * com esse nome (anotação do cadastro).
     */
    public function observacoesRegistradas()
    {
        return $this->hasMany(PrescricaoObservacao::class, 'prescricao_id')->latest('id');
    }

    /**
     * Histórico de eventos da prescrição (mais recentes primeiro).
     */
    public function logs()
    {
        return $this->hasMany(PrescricaoLog::class, 'prescricao_id')->latest('id');
    }

    /**
     * Valor total da prescrição (soma das semanas com a quantidade cobrada).
     */
    public function getValorTotalAttribute(): float
    {
        return (float) $this->semanas->sum(fn (PrescricaoSemana $semana) => $semana->valor_total);
    }

    /**
     * Valor total formatado (R$ 0,00).
     */
    public function getValorTotalFormatadoAttribute(): string
    {
        return 'R$ '.number_format($this->valor_total, 2, ',', '.');
    }

    /**
     * Valor total cobrado na prescrição: o total do financeiro (já com
     * desconto/adicional) ou, sem financeiro, a soma das semanas.
     */
    public function getValorCobradoAttribute(): float
    {
        return (float) ($this->financeiro?->valor_total ?? $this->valor_total);
    }

    /**
     * Valor cobrado formatado (R$ 0,00).
     */
    public function getValorCobradoFormatadoAttribute(): string
    {
        return 'R$ '.number_format($this->valor_cobrado, 2, ',', '.');
    }

    /**
     * Valor já faturado em notas fiscais. Só as notas faturadas contam:
     * notas em processamento ou com erro não saíram na Omie.
     */
    public function getValorNotasEmitidasAttribute(): float
    {
        return (float) $this->notasFiscais
            ->where('status', 'faturada')
            ->sum(fn (PrescricaoNotaFiscal $nota) => (float) $nota->valor_total);
    }

    /**
     * Valor das notas faturadas formatado (R$ 0,00).
     */
    public function getValorNotasEmitidasFormatadoAttribute(): string
    {
        return 'R$ '.number_format($this->valor_notas_emitidas, 2, ',', '.');
    }

    /**
     * Quantidade de semanas da prescrição.
     */
    public function getQuantidadeSemanasAttribute(): int
    {
        return $this->semanas->count();
    }

    /**
     * Quantidade de semanas que passam pelo fluxo de aplicação. As semanas
     * marcadas como "sem aplicação" ficam de fora: elas nunca são aplicadas
     * e por isso não bloqueiam a finalização da prescrição.
     */
    public function getSemanasComAplicacaoAttribute(): int
    {
        return $this->semanas
            ->reject(fn (PrescricaoSemana $semana) => $semana->sem_aplicacao)
            ->count();
    }

    /**
     * Quantidade de semanas com aplicação que já foram aplicadas.
     */
    public function getSemanasAplicadasAttribute(): int
    {
        return $this->contarSemanasComStatus(StatusSemana::Aplicada);
    }

    /**
     * Quantidade de semanas com aplicação parcialmente aplicadas.
     */
    public function getSemanasParciaisAttribute(): int
    {
        return $this->contarSemanasComStatus(StatusSemana::AplicacaoParcial);
    }

    /**
     * Número da última semana aplicada (aplicada ou com aplicação parcial).
     *
     * É a base do progresso exibido na listagem ("0/9", "1/9", "2/9"...):
     * como a aplicação é sequencial (não se manda a semana N sem a anterior),
     * o número da última semana aplicada é a quantidade de semanas já
     * realizadas. Assim uma semana atrasada/adiantada não bagunça a conta.
     *
     * Semanas "sem aplicação" ficam de fora: elas já nascem com status
     * "Aplicada" (não passam pelo fluxo) e não servem de referência.
     */
    public function getUltimaSemanaAplicadaAttribute(): ?int
    {
        return $this->semanas
            ->reject(fn (PrescricaoSemana $semana) => $semana->sem_aplicacao)
            ->filter(fn (PrescricaoSemana $semana) => in_array($semana->status, [
                StatusSemana::Aplicada,
                StatusSemana::AplicacaoParcial,
            ], true))
            ->max('numero');
    }

    /**
     * Quantidade de semanas com aplicação esperando na fila de aplicação.
     */
    public function getSemanasNaFilaAttribute(): int
    {
        return $this->contarSemanasComStatus(StatusSemana::FilaAplicacao);
    }

    /**
     * Quantidade de semanas com aplicação em atendimento.
     */
    public function getSemanasEmAtendimentoAttribute(): int
    {
        return $this->contarSemanasComStatus(StatusSemana::Atendimento);
    }

    /**
     * Quantidade de semanas com aplicação ainda agendadas.
     */
    public function getSemanasAgendadasAttribute(): int
    {
        return $this->contarSemanasComStatus(StatusSemana::Agendada);
    }

    /**
     * Semanas ainda Agendadas com a data prevista já vencida (as mais antigas
     * primeiro). Base do card "em atraso" da área da Secretária: a semana estava
     * marcada para um dia que passou e o paciente não foi aplicado.
     *
     * @return Collection<int, PrescricaoSemana>
     */
    public function getSemanasEmAtrasoAttribute(): Collection
    {
        $hoje = now()->startOfDay();

        return $this->semanas
            ->filter(fn (PrescricaoSemana $semana) => $semana->status === StatusSemana::Agendada
                && $semana->data_prevista?->lt($hoje))
            ->sortBy('data_prevista')
            ->values();
    }

    /**
     * Dias de atraso da semana agendada mais antiga (0 quando não há atraso).
     */
    public function getDiasDeAtrasoAttribute(): int
    {
        $semana = $this->semanas_em_atraso->first();

        return $semana?->data_prevista
            ? (int) $semana->data_prevista->startOfDay()->diffInDays(now()->startOfDay())
            : 0;
    }

    /**
     * Data da próxima aplicação: a semana agendada mais antiga (a aplicação é
     * sequencial). Null quando não há semana agendada com data prevista.
     */
    public function getProximaAplicacaoAttribute(): ?Carbon
    {
        return $this->semanas
            ->filter(fn (PrescricaoSemana $semana) => $semana->status === StatusSemana::Agendada
                && $semana->data_prevista !== null)
            ->sortBy(fn (PrescricaoSemana $semana) => (int) $semana->numero)
            ->first()?->data_prevista;
    }

    /**
     * Data da próxima aplicação formatada (d/m/Y).
     */
    public function getProximaAplicacaoFormatadaAttribute(): ?string
    {
        return $this->proxima_aplicacao?->format('d/m/Y');
    }

    /**
     * Semanas com aplicação já encerradas (aplicadas ou com aplicação parcial).
     */
    public function getSemanasConcluidasAttribute(): int
    {
        return $this->semanas_aplicadas + $this->semanas_parciais;
    }

    /**
     * Classificação da prescrição: "Consulta" quando ela tem somente o
     * medicamento Consulta; qualquer outro item (medicamento ou combo) faz dela
     * um "Tratamento". Sem itens não há como classificar.
     */
    public function getClassificacaoAttribute(): ?string
    {
        $itens = $this->semanas->flatMap->itens;

        if ($itens->isEmpty()) {
            return null;
        }

        return $itens->every(
            fn (PrescricaoSemanaItem $item) => (int) $item->medicamento_id === Medicamento::CONSULTA_ID
        ) ? 'Consulta' : 'Tratamento';
    }

    /**
     * A prescrição está em aberto? Sim enquanto houver semana com aplicação
     * ainda pendente (agendada, na fila, em atendimento ou em andamento).
     *
     * Prescrição sem nenhuma semana com aplicação (todas "sem aplicação") não
     * conta como aberta: não há nada para aplicar.
     */
    public function estaAberta(): bool
    {
        return ! $this->esta_cancelada && $this->semanas_com_aplicacao > 0
            && $this->semanas_concluidas < $this->semanas_com_aplicacao;
    }

    /**
     * Alguma semana já tem aplicação de Ampola/Miligrama? (essas aplicações
     * consomem estoque e não podem ser apagadas)
     */
    public function getTemAplicacaoAmpolaMiligramaAttribute(): bool
    {
        return $this->semanas->contains(
            fn (PrescricaoSemana $semana) => $semana->tem_aplicacao_ampola_miligrama
        );
    }

    /**
     * A prescrição pode ser excluída? Só enquanto nenhuma semana tiver
     * aplicação de Ampola/Miligrama (a exclusão levaria as aplicações junto).
     * Aplicação de procedimento (Bio/Coleta) não bloqueia.
     */
    public function getPodeSerExcluidaAttribute(): bool
    {
        return ! $this->tem_aplicacao_ampola_miligrama;
    }

    /**
     * Explicação do bloqueio da exclusão, para exibir no tooltip da tela.
     */
    public function getMotivoBloqueioExclusaoAttribute(): ?string
    {
        $semana = $this->semanas->first(fn (PrescricaoSemana $item) => ! $item->pode_ser_excluida);

        if (! $semana) {
            return null;
        }

        return 'A semana '.$semana->numero.' tem aplicação de Ampola/Miligrama — a exclusão apagaria essas aplicações.';
    }

    /**
     * Situação da prescrição, DERIVADA das semanas (nunca gravada no banco):
     * mostra o estágio mais avançado que ainda está em andamento.
     *
     * agendada -> fila de aplicação -> atendimento -> em andamento ->
     * finalizado com pendência -> finalizado
     */
    public function getSituacaoAttribute(): string
    {
        return match ($this->situacaoChave()) {
            'cancelada' => 'Cancelada',
            'sem_aplicacao' => 'Sem aplicação',
            'fila' => StatusSemana::FilaAplicacao->label(),
            'atendimento' => StatusSemana::Atendimento->label(),
            'andamento' => 'Em andamento',
            'finalizado_pendencia' => 'Finalizado com pendência',
            'finalizado' => 'Finalizado',
            default => StatusSemana::Agendada->label(),
        };
    }

    /**
     * Cor (badge) da situação.
     */
    public function getSituacaoCorAttribute(): string
    {
        return match ($this->situacaoChave()) {
            'cancelada' => 'bg-label-secondary',
            'sem_aplicacao' => 'bg-label-secondary',
            'fila' => StatusSemana::FilaAplicacao->corBadge(),
            'atendimento' => StatusSemana::Atendimento->corBadge(),
            'finalizado' => 'bg-label-success',
            'finalizado_pendencia', 'andamento' => 'bg-label-warning',
            default => StatusSemana::Agendada->corBadge(),
        };
    }

    /**
     * Peso da situação, usado no data-order da listagem (ordena na mesma
     * sequência do fluxo de aplicação).
     */
    public function getSituacaoOrdemAttribute(): int
    {
        return match ($this->situacaoChave()) {
            'cancelada' => 8,
            'sem_aplicacao' => 1,
            'fila' => 3,
            'atendimento' => 4,
            'andamento' => 5,
            'finalizado_pendencia' => 6,
            'finalizado' => 7,
            default => 2,
        };
    }

    /**
     * Chave da situação — a regra de precedência fica concentrada aqui.
     */
    private function situacaoChave(): string
    {
        if ($this->esta_cancelada) {
            return 'cancelada';
        }

        if ($this->semanas_com_aplicacao === 0) {
            return 'sem_aplicacao';
        }

        // Todas as semanas com aplicação já saíram do atendimento
        if ($this->semanas_concluidas >= $this->semanas_com_aplicacao) {
            return $this->semanas_parciais > 0 ? 'finalizado_pendencia' : 'finalizado';
        }

        if ($this->semanas_em_atendimento > 0) {
            return 'atendimento';
        }

        if ($this->semanas_na_fila > 0) {
            return 'fila';
        }

        if ($this->semanas_concluidas > 0) {
            return 'andamento';
        }

        return 'agendada';
    }

    /**
     * Conta as semanas que passam pelo fluxo com um status específico.
     */
    private function contarSemanasComStatus(StatusSemana $status): int
    {
        return $this->semanas
            ->filter(fn (PrescricaoSemana $semana) => ! $semana->sem_aplicacao && $semana->status === $status)
            ->count();
    }
}
