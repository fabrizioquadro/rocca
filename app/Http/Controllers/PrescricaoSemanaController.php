<?php

namespace App\Http\Controllers;

use App\Enums\StatusSemana;
use App\Enums\StatusSemanaItem;
use App\Enums\TipoLogPrescricao;
use App\Enums\TipoMedicamento;
use App\Models\Combo;
use App\Models\Medicamento;
use App\Models\Prescricao;
use App\Models\PrescricaoLog;
use App\Models\PrescricaoSemana;
use App\Models\PrescricaoSemanaAtendimento;
use App\Models\PrescricaoSemanaItem;
use App\Models\VasilhameAberto;
use App\Services\EstoqueVasilhameService;
use App\Services\FeegowAplicacaoService;
use App\Services\PrescricaoSemanaService;
use App\Support\Numero;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ações de uma semana dentro do acesso à prescrição:
 * acessar, editar e excluir.
 */
class PrescricaoSemanaController extends Controller
{
    public function __construct(
        private PrescricaoSemanaService $semanas,
        private EstoqueVasilhameService $vasilhames
    ) {
    }

    /**
     * Detalhes da semana (itens, status de aplicação e pagamento).
     */
    public function show(Prescricao $prescricao, PrescricaoSemana $semana)
    {
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        $semana->load([
            'itens.medicamento',
            'itens.combo',
            'parcelas',
            'liberadoPor',
            'atendimentos.iniciadoPor',
            'atendimentos.aplicacoes.item',
            'atendimentos.aplicacoes.medicamento',
            'atendimentos.aplicacoes.user',
        ]);

        // Semanas vizinhas, na ordem da prescrição (para navegar entre elas)
        $semanas = $prescricao->semanas()->orderBy('numero')->get();
        $posicao = (int) $semanas->search(fn (PrescricaoSemana $item) => $item->id === $semana->id);

        return view('prescricoes.semanas.show', [
            'prescricao' => $prescricao,
            'semana' => $semana,
            'semanaAnterior' => $posicao > 0 ? $semanas->get($posicao - 1) : null,
            'semanaProxima' => $semanas->get($posicao + 1),
            'feegow' => $this->registroDaFeegow($semana),
        ]);
    }

    /**
     * Último envio da semana para a Feegow (se existir).
     */
    private function registroDaFeegow(PrescricaoSemana $semana)
    {
        return \App\Models\FeegowFila::where('prescricao_semana_id', $semana->id)
            ->where('evento', 'aplicacao')
            ->latest('id')
            ->first();
    }

    /**
     * Registra (ou reenvia) a aplicação da semana na Feegow.
     *
     * Serve para reenviar o que ficou pendente/errado na fila e também para
     * registrar aplicações feitas antes da integração existir.
     */
    public function registrarNaFeegow(Prescricao $prescricao, PrescricaoSemana $semana, FeegowAplicacaoService $feegow)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        if (! $feegow->configurado()) {
            return back()->with('error', 'A integração com a Feegow não está configurada (FEEGOW_TOKEN).');
        }

        try {
            $registro = $feegow->registrarSemana($semana);
        } catch (\Throwable $e) {
            return back()->with('error', 'A Feegow recusou o envio: '.$e->getMessage());
        }

        if (! $registro) {
            return back()->with('error', 'Não há atendimento finalizado nesta semana para registrar na Feegow.');
        }

        return back()->with('success', $registro->agendamento_id
            ? 'Aplicação registrada na Feegow — agendamento #'.$registro->agendamento_id.'.'
            : 'Aplicação enviada para a Feegow.');
    }

    /**
     * Formulário de edição da semana.
     */
    public function edit(Prescricao $prescricao, PrescricaoSemana $semana)
    {
        if ($prescricao->esta_cancelada) return redirect()->route('prescricoes.show', $prescricao)->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        if ($bloqueio = $this->bloqueioDeAlteracao($prescricao, $semana)) {
            return $bloqueio;
        }

        $semana->load(['itens.medicamento', 'itens.combo', 'itens.aplicacoes', 'parcelas']);

        $edicaoParcial = $semana->status === StatusSemana::AplicacaoParcial;
        $itensEditaveis = $edicaoParcial
            ? $semana->itens->filter(fn ($item) => $item->status === StatusSemanaItem::Pendente
                && $item->aplicacoes->isEmpty())
            : $semana->itens;
        $itensProtegidos = $edicaoParcial
            ? $semana->itens->reject(fn ($item) => $itensEditaveis->contains('id', $item->id))
            : collect();

        $medicamentos = Medicamento::orderBy('nome')->get();
        $combos = Combo::with('itens.medicamento')->orderBy('nome')->get();
        $itens = old('itens', $this->itensParaFormulario($itensEditaveis));

        return view('prescricoes.semanas.edit', compact(
            'prescricao', 'semana', 'medicamentos', 'combos', 'itens', 'edicaoParcial', 'itensProtegidos'
        ));
    }

    /**
     * Grava a semana (itens e dados) e reajusta o financeiro.
     */
    public function update(Request $request, Prescricao $prescricao, PrescricaoSemana $semana)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        if ($bloqueio = $this->bloqueioDeAlteracao($prescricao, $semana)) {
            return $bloqueio;
        }

        $dados = $request->validate([
            'data_prevista' => ['nullable', 'date'],
            'sem_aplicacao' => ['nullable', 'boolean'],
            'observacao' => ['nullable', 'string', 'max:1000'],

            'itens' => ['nullable', 'array'],
            'itens.*.tipo' => ['nullable', Rule::in(['medicamento', 'combo'])],
            'itens.*.medicamento_id' => ['nullable', 'integer', 'exists:medicamentos,id'],
            'itens.*.combo_id' => ['nullable', 'integer', 'exists:combos,id'],
            'itens.*.quantidade' => ['nullable'],
            'itens.*.valor' => ['nullable'],
        ]);

        DB::transaction(function () use ($prescricao, $semana, $dados) {
            $antes = $this->resumoDaSemana($semana);

            $semAplicacao = (bool) ($dados['sem_aplicacao'] ?? false);

            $semana->loadMissing('itens.aplicacoes');

            $edicaoParcial = $semana->status === StatusSemana::AplicacaoParcial;

            if ($edicaoParcial && $semAplicacao) {
                throw ValidationException::withMessages([
                    'sem_aplicacao' => 'Uma semana com aplicação registrada não pode ser marcada como sem aplicação.',
                ]);
            }

            $itensEditaveis = $edicaoParcial
                ? $semana->itens->filter(fn ($item) => $item->status === StatusSemanaItem::Pendente
                    && $item->aplicacoes->isEmpty())
                : $semana->itens;
            $itensProtegidos = $edicaoParcial
                ? $semana->itens->reject(fn ($item) => $itensEditaveis->contains('id', $item->id))
                : collect();

            // Semana sem aplicação não leva medicamentos
            $itensNovos = $semAplicacao
                ? []
                : $this->semanas->prepararItens(
                    $dados['itens'] ?? [],
                    $this->semanas->valoresAnteriores($itensEditaveis)
                )['itens'];

            if (! $semAplicacao && count($itensNovos) === 0 && $itensProtegidos->isEmpty()) {
                throw ValidationException::withMessages([
                    'itens' => 'Informe pelo menos um medicamento ou combo (ou marque a semana como "sem aplicação").',
                ]);
            }

            $itens = array_merge(
                $itensProtegidos->map(fn ($item) => $item->only([
                    'tipo', 'medicamento_id', 'combo_id', 'quantidade', 'valor', 'gera_aplicacao', 'status', 'observacao',
                ]))->all(),
                $itensNovos
            );

            $emFluxo = in_array($semana->status, [
                StatusSemana::FilaAplicacao,
                StatusSemana::Atendimento,
                StatusSemana::AplicacaoParcial,
            ], true);

            if ($semAplicacao) {
                $status = StatusSemana::Aplicada;
            } elseif ($emFluxo) {
                // Semana que já entrou no fluxo de aplicação não volta de status
                $status = $semana->status;
            } else {
                $status = $this->semanas->statusDaSemana($itens);
            }

            if ($edicaoParcial) {
                $semana->itens()->whereIn('id', $itensEditaveis->pluck('id'))->delete();
            } else {
                $semana->itens()->delete();
            }

            $itensParaCriar = $edicaoParcial ? $itensNovos : $itens;

            foreach ($itensParaCriar as $item) {
                $semana->itens()->create($item);
            }

            $semana->update([
                'data_prevista' => $dados['data_prevista'] ?? null,
                'sem_aplicacao' => $semAplicacao,
                'observacao' => $dados['observacao'] ?? null,
                'status' => $status,
            ]);

            $this->semanas->sincronizarFinanceiro($prescricao->refresh());

            // Histórico: registra só quando algo mudou de verdade
            $semana->refresh()->load('itens');

            $alteracoes = $this->compararResumos($antes, $this->resumoDaSemana($semana));

            if ($alteracoes) {
                PrescricaoLog::registrar(
                    $prescricao,
                    TipoLogPrescricao::SemanaEditada,
                    'Semana '.$semana->numero.' editada.',
                    ['alteracoes' => $alteracoes],
                    $semana->id
                );
            }
        });

        return redirect()
            ->route('prescricoes.semanas.show', [$prescricao, $semana])
            ->with('success', 'Semana atualizada com sucesso.');
    }

    /**
     * Exclui a semana, renumera as restantes e reajusta o financeiro.
     */
    public function destroy(Prescricao $prescricao, PrescricaoSemana $semana)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        // Exclusão liberada para todos os perfis, mas bloqueada quando a semana
        // já tem aplicação de Ampola/Miligrama (a exclusão as apagaria junto).
        if (! $semana->pode_ser_excluida) {
            return redirect()
                ->route('prescricoes.show', $prescricao)
                ->with('error', $semana->motivo_bloqueio_exclusao);
        }

        DB::transaction(function () use ($prescricao, $semana) {
            // Histórico: guarda o que a semana tinha antes de sumir
            $semana->load('itens');

            PrescricaoLog::registrar(
                $prescricao,
                TipoLogPrescricao::SemanaExcluida,
                'Semana '.$semana->numero.' excluída.',
                ['detalhes' => $semana->resumoParaLog()],
                $semana->id
            );

            // As parcelas caem junto (cascade) e as semanas restantes voltam a
            // ficar numeradas de 1 a N.
            $semana->delete();

            $prescricao->refresh();

            $this->semanas->renumerarSemanas($prescricao);
            $this->semanas->sincronizarFinanceiro($prescricao->refresh());
        });

        return redirect()
            ->route('prescricoes.show', $prescricao)
            ->with('success', 'Semana excluída com sucesso.');
    }

    /**
     * Resumo da semana para comparar antes/depois no histórico.
     *
     * @return array<string, string>
     */
    private function resumoDaSemana(PrescricaoSemana $semana): array
    {
        $semana->loadMissing('itens');

        return [
            'Data prevista' => $semana->data_prevista_formatada ?? '—',
            'Sem aplicação' => $semana->sem_aplicacao ? 'Sim' : 'Não',
            'Status' => $semana->status->label(),
            'Observação' => $semana->observacao ?? '—',
            'Itens' => implode(' · ', $semana->itensParaLog()) ?: 'Nenhum item',
        ];
    }

    /**
     * Compara dois resumos e devolve as mudanças no formato do histórico.
     *
     * @param  array<string, string>  $antes
     * @param  array<string, string>  $depois
     * @return array<int, array<string, string>>
     */
    private function compararResumos(array $antes, array $depois): array
    {
        $alteracoes = [];

        foreach ($antes as $campo => $de) {
            $para = $depois[$campo] ?? '—';

            if ($de !== $para) {
                $alteracoes[] = ['campo' => $campo, 'de' => $de, 'para' => $para];
            }
        }

        return $alteracoes;
    }

    /**
     * A semana precisa pertencer à prescrição informada na URL.
     */
    private function garantirSemanaDaPrescricao(Prescricao $prescricao, PrescricaoSemana $semana): void
    {
        abort_if($semana->prescricao_id !== $prescricao->id, 404);
    }

    /**
     * Envia a semana para a fila de atendimento. Exige a parcela paga; sem
     * pagamento, precisa da autorização (email + senha) de um administrador,
     * que fica registrada na semana.
     *
     * Quando a semana está atrasada, o formulário pergunta se as semanas
     * seguintes devem ser remanejadas (remanejar=1); a tela já mostrou as
     * novas datas da proposta.
     */
    public function enviarParaFila(Request $request, Prescricao $prescricao, PrescricaoSemana $semana)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        $dados = $request->validate([
            'liberacao_email' => ['nullable', 'email'],
            'liberacao_senha' => ['nullable', 'string'],
            'remanejar' => ['nullable', 'boolean'],
        ], [
            'liberacao_email.email' => 'Informe um email válido do administrador.',
        ]);

        $remanejar = (bool) ($dados['remanejar'] ?? false);
        $atraso = $semana->remanejamento['atraso'];

        DB::transaction(function () use ($semana, $dados, $remanejar) {
            $this->semanas->enviarParaFilaDeAtendimento(
                $semana,
                $dados['liberacao_email'] ?? null,
                $dados['liberacao_senha'] ?? null,
                $remanejar
            );
        });

        $mensagem = 'Semana enviada para a fila de atendimento.';

        if ($remanejar && $atraso > 0) {
            $mensagem .= ' As semanas seguintes foram remanejadas em '.$atraso.' dia(s).';
        }

        // Enviada pela aba Semanas da prescrição: o usuário continua por lá
        if ($request->input('origem') === 'semanas') {
            return redirect()
                ->route('prescricoes.show', ['prescricao' => $prescricao, 'aba' => 'semanas'])
                ->with('success', $mensagem);
        }

        return redirect()
            ->route('prescricoes.semanas.show', [$prescricao, $semana])
            ->with('success', $mensagem);
    }

    /**
     * Formulário de registro da aplicação do atendimento em aberto: cada
     * medicamento é marcado como aplicado (com código de barras, lote e
     * vencimento) ou pendente (não aplicado).
     */
    public function formAplicacao(Prescricao $prescricao, PrescricaoSemana $semana)
    {
        if ($prescricao->esta_cancelada) return redirect()->route('prescricoes.show', $prescricao)->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        $atendimento = $semana->atendimentoAberto;

        if (! $atendimento) {
            return redirect()
                ->route('prescricoes.semanas.show', [$prescricao, $semana])
                ->with('error', 'Inicie o atendimento na área de Enfermagem antes de registrar a aplicação.');
        }

        // Só quem iniciou o atendimento conduz a aplicação
        if ($bloqueio = $this->bloqueioDeOutroUsuario($prescricao, $semana, $atendimento)) {
            return $bloqueio;
        }

        $semana->load(['itens.medicamento', 'itens.combo.itens.medicamento', 'itens.aplicacoes']);
        $atendimento->load(['aplicacoes.item', 'aplicacoes.entradaItem', 'aplicacoes.medicamento', 'aplicacoes.user', 'aplicacoes.vasilhameAberto']);
        $prescricao->loadMissing(['anexos.user']);

        // Medicamentos por mg desta aplicação: são eles que podem abrir vasilhame
        $medicamentosMiligrama = $this->medicamentosMiligramaDaSemana($semana);

        $vasilhamesAbertos = VasilhameAberto::emUsoDosMedicamentos(
            $medicamentosMiligrama->pluck('id')->all(),
            (int) $prescricao->clinica_id
        );

        return view('prescricoes.semanas.aplicar', compact(
            'prescricao',
            'semana',
            'atendimento',
            'medicamentosMiligrama',
            'vasilhamesAbertos'
        ));
    }

    /**
     * Abre um vasilhame (medicamento do tipo miligrama) usado nesta aplicação:
     * o frasco sai do estoque fechado e passa a ter saldo em mg.
     *
     * Só medicamento que faz parte da aplicação pode ser aberto por aqui.
     */
    public function abrirVasilhame(Request $request, Prescricao $prescricao, PrescricaoSemana $semana)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        $dados = $request->validate([
            'medicamento_id' => ['required', 'integer', 'exists:medicamentos,id'],
            'codigo_barras' => ['required', 'string', 'max:100'],
            'observacao' => ['nullable', 'string', 'max:1000'],
        ], [
            'medicamento_id.required' => 'Escolha o medicamento do vasilhame.',
            'medicamento_id.exists' => 'Medicamento não encontrado.',
            'codigo_barras.required' => 'Leia o código de barras do vasilhame.',
        ]);

        $permitidos = $this->medicamentosMiligramaDaSemana($semana);

        if (! $permitidos->contains('id', (int) $dados['medicamento_id'])) {
            throw ValidationException::withMessages([
                'vasilhame' => 'Este medicamento não faz parte desta aplicação.',
            ]);
        }

        DB::transaction(function () use ($dados, $prescricao, $semana) {
            $vasilhame = $this->vasilhames->abrirPorCodigo(
                $dados['codigo_barras'],
                (int) $dados['medicamento_id'],
                (int) $prescricao->clinica_id,
                $dados['observacao'] ?? null
            );

            $vasilhame->load(['medicamento', 'entradaItem']);

            PrescricaoLog::registrar(
                $prescricao,
                TipoLogPrescricao::VasilhameAberto,
                'Vasilhame '.$vasilhame->codigo_barras.' aberto com '
                    .Numero::formatar($vasilhame->mg_restantes).' mg.',
                ['detalhes' => array_filter([
                    'Medicamento' => $vasilhame->medicamento?->nome,
                    'Código de barras' => $vasilhame->codigo_barras,
                    'Lote' => $vasilhame->lote,
                    'Vencimento' => $vasilhame->vencimento_formatado,
                    'Saldo do vasilhame' => Numero::formatar($vasilhame->mg_restantes).' mg',
                    'Clínica' => $prescricao->clinica?->nome,
                    'Observação' => $dados['observacao'] ?? null,
                ])],
                $semana->id
            );
        });

        return back()->with('success', 'Vasilhame aberto com sucesso.');
    }

    /**
     * Medicamentos do tipo miligrama que fazem parte desta aplicação (itens
     * que ainda faltam aplicar) + os EQUIVALENTES DO MESMO GRUPO.
     *
     * O grupo reúne o mesmo produto com vasilhames de tamanhos diferentes
     * (ex.: Mounjaro 60MG e Mounjaro 90MG): qualquer um deles pode ter o
     * vasilhame aberto e usado na aplicação.
     *
     * @return Collection<int, Medicamento>
     */
    private function medicamentosMiligramaDaSemana(PrescricaoSemana $semana): Collection
    {
        $semana->loadMissing(['itens.medicamento', 'itens.combo.itens.medicamento']);

        $doItens = $semana->itens
            ->filter(fn (PrescricaoSemanaItem $item) => $item->gera_aplicacao
                && $item->status !== StatusSemanaItem::Aplicado)
            ->map(fn (PrescricaoSemanaItem $item) => $item->medicamento)
            ->filter(fn ($medicamento) => $medicamento?->eh_miligrama)
            ->unique('id');

        $doGrupo = Medicamento::query()
            ->whereIn('grupo_id', $doItens->pluck('grupo_id')->filter()->unique()->all())
            ->where('tipo', TipoMedicamento::Miligrama->value)
            ->get();

        return $doItens
            ->concat($doGrupo)
            ->unique('id')
            ->sortBy('nome')
            ->values();
    }

    /**
     * Grava a aplicação do atendimento em aberto e fecha o atendimento.
     */
    public function aplicar(Request $request, Prescricao $prescricao, PrescricaoSemana $semana)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        $atendimento = $semana->atendimentoAberto;

        if (! $atendimento) {
            return redirect()
                ->route('prescricoes.semanas.show', [$prescricao, $semana])
                ->with('error', 'Inicie o atendimento na área de Enfermagem antes de registrar a aplicação.');
        }

        // Só quem iniciou o atendimento conduz a aplicação
        if ($bloqueio = $this->bloqueioDeOutroUsuario($prescricao, $semana, $atendimento)) {
            return $bloqueio;
        }

        $dados = $request->validate([
            'observacao' => ['nullable', 'string', 'max:2000'],
            'entregue_ao_paciente' => ['nullable', 'boolean'],

            'itens' => ['required', 'array'],
            // A tela manda um checkbox "Pendente" por item: marcado = não
            // aplicado (não exige código de barras); desmarcado = aplicado.
            'itens.*.pendente' => ['nullable', 'boolean'],
            'itens.*.codigo_barras' => ['nullable', 'string', 'max:100'],
            'itens.*.codigo_barras_2' => ['nullable', 'string', 'max:100'],
            'itens.*.quantidade_1' => ['nullable'],
            'itens.*.quantidade_2' => ['nullable'],
            'itens.*.quantidade' => ['nullable'],
            'itens.*.aplicado_em' => ['nullable', 'date'],
            'itens.*.observacao' => ['nullable', 'string', 'max:1000'],

            // Combo: cada medicamento do combo tem o seu próprio "Pendente",
            // código de barras e observação
            'itens.*.componentes' => ['nullable', 'array'],
            'itens.*.componentes.*.pendente' => ['nullable', 'boolean'],
            'itens.*.componentes.*.codigo_barras' => ['nullable', 'string', 'max:100'],
            'itens.*.componentes.*.observacao' => ['nullable', 'string', 'max:1000'],
        ], [
            'itens.required' => 'Informe a situação de cada medicamento.',
            'itens.*.aplicado_em.date' => 'Informe uma data/hora de aplicação válida.',
        ]);

        DB::transaction(function () use ($atendimento, $dados) {
            $this->semanas->finalizarAtendimento($atendimento, $dados);
        });

        return redirect()
            ->route('prescricoes.semanas.show', [$prescricao, $semana])
            ->with('success', 'Aplicação registrada e atendimento finalizado.');
    }

    /**
     * Inicia o atendimento da enfermagem: grava o momento de início e passa a
     * semana para "Em Atendimento". Quem inicia fica como responsável pelo
     * atendimento (só ele poderá registrar a aplicação e finalizar).
     *
     * Já cai direto na tela de registro da aplicação: é o próximo passo de
     * quem iniciou o atendimento.
     */
    public function iniciarAtendimento(Prescricao $prescricao, PrescricaoSemana $semana)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        DB::transaction(function () use ($semana) {
            $this->semanas->iniciarAtendimento($semana);
        });

        return redirect()
            ->route('prescricoes.semanas.aplicar.form', [$prescricao, $semana])
            ->with('success', 'Atendimento iniciado. Registre a aplicação dos medicamentos.');
    }

    /**
     * Inicia em conjunto todas as semanas da prescrição que estão na fila.
     * Cada semana mantém seu próprio atendimento e suas próprias aplicações.
     */
    public function iniciarAtendimentoGrupo(Prescricao $prescricao)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $semanas = $prescricao->semanas()
            ->where('status', StatusSemana::FilaAplicacao)
            ->orderBy('numero')
            ->get();

        if ($semanas->isEmpty()) {
            return redirect()->route('enfermagem.index')
                ->with('error', 'Não há semanas desta prescrição aguardando atendimento.');
        }

        DB::transaction(function () use ($semanas) {
            foreach ($semanas as $semana) {
                $this->semanas->iniciarAtendimento($semana);
            }
        });

        return redirect()
            ->route('prescricoes.enfermagem.aplicar-grupo', $prescricao)
            ->with('success', $semanas->count().' semana(s) iniciadas para atendimento.');
    }

    /** Página com um card independente para cada semana em atendimento. */
    public function formAplicacaoGrupo(Prescricao $prescricao)
    {
        if ($prescricao->esta_cancelada) return redirect()->route('prescricoes.show', $prescricao)->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $atendimentos = PrescricaoSemanaAtendimento::query()
            ->with([
                'iniciadoPor',
                'aplicacoes.item',
                'aplicacoes.entradaItem',
                'aplicacoes.medicamento',
                'aplicacoes.user',
                'aplicacoes.vasilhameAberto',
                'semana.itens.medicamento',
                'semana.itens.combo.itens.medicamento',
                'semana.itens.aplicacoes.medicamento',
                'semana.itens.aplicacoes.entradaItem',
                'semana.itens.aplicacoes.vasilhameAberto',
                'semana.parcelas',
            ])
            ->whereNull('finalizado_em')
            ->where('iniciado_por_user_id', auth()->id())
            ->whereHas('semana', fn ($query) => $query->where('prescricao_id', $prescricao->id))
            ->get()
            ->sortBy(fn ($atendimento) => $atendimento->semana->numero)
            ->values();

        if ($atendimentos->isEmpty()) {
            return redirect()->route('enfermagem.index')
                ->with('error', 'Você não tem semanas desta prescrição em atendimento.');
        }

        $cards = $atendimentos->map(function ($atendimento) use ($prescricao) {
            $semana = $atendimento->semana;
            $medicamentosMiligrama = $this->medicamentosMiligramaDaSemana($semana);
            $vasilhamesAbertos = VasilhameAberto::emUsoDosMedicamentos(
                $medicamentosMiligrama->pluck('id')->all(),
                (int) $prescricao->clinica_id
            );

            return compact('atendimento', 'semana', 'medicamentosMiligrama', 'vasilhamesAbertos');
        });

        $prescricao->loadMissing(['paciente', 'clinica', 'anexos.user']);

        return view('prescricoes.semanas.aplicar-grupo', compact('prescricao', 'cards'));
    }

    /** Salva em uma transação as aplicações de todos os cards enviados. */
    public function aplicarGrupo(Request $request, Prescricao $prescricao)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $dados = $request->validate([
            'semanas' => ['required', 'array', 'min:1'],
            'semanas.*.atendimento_id' => ['required', 'integer', 'distinct'],
            'semanas.*.entregue_ao_paciente' => ['nullable', 'boolean'],
            'semanas.*.observacao' => ['nullable', 'string', 'max:2000'],
            'semanas.*.itens' => ['required', 'array'],
            'semanas.*.itens.*.pendente' => ['nullable', 'boolean'],
            'semanas.*.itens.*.codigo_barras' => ['nullable', 'string', 'max:100'],
            'semanas.*.itens.*.codigo_barras_2' => ['nullable', 'string', 'max:100'],
            'semanas.*.itens.*.quantidade_1' => ['nullable'],
            'semanas.*.itens.*.quantidade_2' => ['nullable'],
            'semanas.*.itens.*.quantidade' => ['nullable'],
            'semanas.*.itens.*.aplicado_em' => ['nullable', 'date'],
            'semanas.*.itens.*.observacao' => ['nullable', 'string', 'max:1000'],
            'semanas.*.itens.*.componentes' => ['nullable', 'array'],
            'semanas.*.itens.*.componentes.*.pendente' => ['nullable', 'boolean'],
            'semanas.*.itens.*.componentes.*.codigo_barras' => ['nullable', 'string', 'max:100'],
            'semanas.*.itens.*.componentes.*.observacao' => ['nullable', 'string', 'max:1000'],
        ], [
            'semanas.required' => 'Informe as semanas que serão aplicadas.',
            'semanas.*.itens.required' => 'Informe a situação dos medicamentos de cada semana.',
            'semanas.*.itens.*.aplicado_em.date' => 'Informe uma data/hora de aplicação válida.',
        ]);

        $atendimentos = PrescricaoSemanaAtendimento::query()
            ->with('semana')
            ->whereNull('finalizado_em')
            ->where('iniciado_por_user_id', auth()->id())
            ->whereHas('semana', fn ($query) => $query->where('prescricao_id', $prescricao->id))
            ->get()
            ->keyBy('prescricao_semana_id');

        $semanasEnviadas = $dados['semanas'];

        if ($atendimentos->isEmpty() || count($semanasEnviadas) !== $atendimentos->count()) {
            throw ValidationException::withMessages([
                'semanas' => 'A lista de semanas em atendimento mudou. Atualize a página e tente novamente.',
            ]);
        }

        foreach ($atendimentos as $semanaId => $atendimento) {
            $linha = $semanasEnviadas[$semanaId] ?? null;

            if (! $linha || (int) $linha['atendimento_id'] !== (int) $atendimento->id) {
                throw ValidationException::withMessages([
                    'semanas' => 'Uma das semanas não corresponde ao atendimento aberto. Atualize a página.',
                ]);
            }
        }

        DB::transaction(function () use ($atendimentos, $semanasEnviadas) {
            foreach ($atendimentos as $semanaId => $atendimento) {
                $linha = $semanasEnviadas[$semanaId];

                $this->semanas->finalizarAtendimento($atendimento, [
                    'itens' => $linha['itens'],
                    'observacao' => $linha['observacao'] ?? null,
                    'entregue_ao_paciente' => $linha['entregue_ao_paciente'] ?? false,
                ], false);
            }
        });

        // Só comunica com a Feegow depois que a transação de todas as semanas
        // foi confirmada; a integração não deve registrar aplicações revertidas.
        $feegow = app(FeegowAplicacaoService::class);
        foreach ($atendimentos as $atendimento) {
            $feegow->registrar($atendimento->fresh());
        }

        return redirect()->route('enfermagem.index')
            ->with('success', 'As aplicações de '.$atendimentos->count().' semana(s) foram registradas.');
    }

    /**
     * Bloqueia a ação quando o atendimento em aberto é de outro usuário.
     * Devolve null quando o usuário logado é o responsável.
     */
    private function bloqueioDeOutroUsuario(
        Prescricao $prescricao,
        PrescricaoSemana $semana,
        PrescricaoSemanaAtendimento $atendimento
    ): ?RedirectResponse {
        if ($atendimento->podeSerConduzidoPor(auth()->user())) {
            return null;
        }

        return redirect()
            ->route('prescricoes.semanas.show', [$prescricao, $semana])
            ->with('error', $atendimento->bloqueio_de_outro_usuario);
    }

    /**
     * Devolve a semana para "Agendada" (paciente não compareceu). A liberação
     * sem pagamento é desfeita e uma nova será exigida para voltar à fila.
     */
    public function devolverParaAgendada(Prescricao $prescricao, PrescricaoSemana $semana)
    {
        if ($prescricao->esta_cancelada) return back()->with('error', 'Esta prescrição foi cancelada e não pode mais ser alterada.');
        $this->garantirSemanaDaPrescricao($prescricao, $semana);

        $atendimento = $semana->atendimentoAberto;

        // Ninguém cancela o atendimento que outro usuário está conduzindo
        if ($atendimento && $bloqueio = $this->bloqueioDeOutroUsuario($prescricao, $semana, $atendimento)) {
            return $bloqueio;
        }

        DB::transaction(function () use ($semana) {
            $this->semanas->devolverParaAgendada($semana);
        });

        return back()->with('success', 'Semana devolvida para o agendamento.');
    }

    /**
     * A semana só pode ser alterada enquanto não há aplicação. Devolve a
     * resposta de bloqueio (com o motivo) ou null quando está liberada.
     */
    private function bloqueioDeAlteracao(Prescricao $prescricao, PrescricaoSemana $semana): ?RedirectResponse
    {
        if ($semana->pode_ser_alterada) {
            return null;
        }

        return redirect()
            ->route('prescricoes.semanas.show', [$prescricao, $semana])
            ->with('error', $semana->motivo_bloqueio);
    }

    /**
     * Itens da semana no formato que o formulário entende (usado no old()).
     *
     * @return array<int, array<string, mixed>>
     */
    private function itensParaFormulario($itens): array
    {
        return collect($itens)
            ->map(fn ($item) => [
                'tipo' => $item->tipo,
                'medicamento_id' => $item->medicamento_id,
                'combo_id' => $item->combo_id,
                'quantidade' => $item->quantidade,
                'valor' => $item->valor,
            ])
            ->values()
            ->all();
    }
}
