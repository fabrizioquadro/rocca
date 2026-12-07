<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AnaliseIaDadosService
{
    private const LIMITE_POR_CONJUNTO = 1500;
    private const LIMITE_JSON_BYTES = 1_500_000;

    /** @var array<string, string> */
    private array $nomes = [];

    /** @return array{dados: array<string, mixed>, nomes: array<string, string>, avisos: array<int, string>} */
    public function construir(Carbon $inicio, Carbon $fim): array
    {
        $de = $inicio->copy()->startOfDay()->toDateTimeString();
        $ate = $fim->copy()->endOfDay()->toDateTimeString();
        $avisos = [];
        $truncado = false;

        $conjuntos = [
            'prescricoes' => $this->buscar(DB::table('prescricoes as p')
                ->leftJoin('financeiros as f', 'f.prescricao_id', '=', 'p.id')
                ->whereNull('p.deleted_at')->whereNull('p.cancelada_em')->whereNull('f.deleted_at')->whereBetween('p.created_at', [$de, $ate])
                ->select('p.id as prescricao_id', 'p.paciente_id', 'p.medico_id', 'p.medico_nome', 'p.clinica_id', 'p.tipo_atendimento', 'p.created_at', 'p.cancelada_em', 'f.valor_total', 'f.valor_bruto', 'f.valor_desconto', 'f.adicional_valor', 'f.quantidade_parcelas')),
            'semanas' => $this->buscar(DB::table('prescricao_semanas as s')
                ->join('prescricoes as p', 'p.id', '=', 's.prescricao_id')
                ->whereNull('p.deleted_at')->whereNull('p.cancelada_em')
                ->where(function ($query) use ($de, $ate) {
                    $query->whereBetween('s.data_prevista', [substr($de, 0, 10), substr($ate, 0, 10)])
                        ->orWhere(function ($q) use ($de, $ate) {
                            $q->whereNull('s.data_prevista')->whereBetween('s.created_at', [$de, $ate]);
                        });
                })
                ->select('s.id as semana_id', 's.prescricao_id', 'p.paciente_id', 'p.medico_id', 'p.medico_nome', 'p.clinica_id', 's.numero', 's.data_prevista', 's.status', 's.sem_aplicacao', 's.created_at')),
            'itens_das_semanas' => $this->buscar(DB::table('prescricao_semana_itens as i')
                ->join('prescricao_semanas as s', 's.id', '=', 'i.prescricao_semana_id')
                ->join('prescricoes as p', 'p.id', '=', 's.prescricao_id')
                ->whereNull('p.deleted_at')->whereNull('p.cancelada_em')
                ->where(function ($query) use ($de, $ate) {
                    $query->whereBetween('s.data_prevista', [substr($de, 0, 10), substr($ate, 0, 10)])
                        ->orWhere(function ($q) use ($de, $ate) {
                            $q->whereNull('s.data_prevista')->whereBetween('s.created_at', [$de, $ate]);
                        });
                })
                ->select('i.id as item_id', 's.id as semana_id', 's.prescricao_id', 'p.paciente_id', 'p.medico_id', 'p.medico_nome', 'p.clinica_id', 's.numero as semana', 's.data_prevista', 'i.tipo', 'i.medicamento_id', 'i.combo_id', 'i.quantidade', 'i.valor', 'i.gera_aplicacao', 'i.status')),
            'atendimentos' => $this->buscar(DB::table('prescricao_semana_atendimentos as a')
                ->join('prescricao_semanas as s', 's.id', '=', 'a.prescricao_semana_id')
                ->join('prescricoes as p', 'p.id', '=', 's.prescricao_id')
                ->whereNull('p.deleted_at')->whereNull('p.cancelada_em')->whereBetween('a.iniciado_em', [$de, $ate])
                ->select('a.id as atendimento_id', 'a.prescricao_semana_id as semana_id', 's.prescricao_id', 'p.paciente_id', 'p.medico_id', 'p.medico_nome', 'p.clinica_id', 'a.iniciado_por_user_id', 'a.finalizado_por_user_id', 'a.iniciado_em', 'a.finalizado_em')),
            'aplicacoes' => $this->buscar(DB::table('prescricao_semana_aplicacoes as a')
                ->join('prescricao_semana_atendimentos as at', 'at.id', '=', 'a.prescricao_semana_atendimento_id')
                ->join('prescricao_semanas as s', 's.id', '=', 'at.prescricao_semana_id')
                ->join('prescricoes as p', 'p.id', '=', 's.prescricao_id')
                ->whereNull('p.deleted_at')->whereNull('p.cancelada_em')->whereBetween('a.aplicado_em', [$de, $ate])
                ->select('a.id as aplicacao_id', 'a.prescricao_semana_atendimento_id as atendimento_id', 'at.prescricao_semana_id as semana_id', 's.prescricao_id', 'p.paciente_id', 'p.medico_id', 'p.medico_nome', 'p.clinica_id', 'a.medicamento_id', 'a.quantidade', 'a.lote', 'a.vencimento', 'a.aplicado_em', 'a.user_id')),
            'pagamentos' => $this->buscar(DB::table('financeiro_pagamentos as pg')
                ->join('financeiros as f', 'f.id', '=', 'pg.financeiro_id')
                ->join('prescricoes as p', 'p.id', '=', 'f.prescricao_id')
                ->whereNull('p.deleted_at')->whereNull('p.cancelada_em')->whereNull('f.deleted_at')->whereNull('pg.deleted_at')->whereBetween('pg.data_pagamento', [substr($de, 0, 10), substr($ate, 0, 10)])
                ->select('pg.id as pagamento_id', 'f.prescricao_id', 'p.paciente_id', 'p.medico_id', 'p.medico_nome', 'f.clinica_id', 'pg.valor', 'pg.data_pagamento', 'pg.forma_pagamento', 'pg.parcelas', 'pg.user_id')),
            'parcelas' => $this->buscar(DB::table('financeiro_parcelas as pa')
                ->join('financeiros as f', 'f.id', '=', 'pa.financeiro_id')
                ->join('prescricoes as p', 'p.id', '=', 'f.prescricao_id')
                ->leftJoin('prescricao_semanas as s', 's.id', '=', 'pa.prescricao_semana_id')
                ->whereNull('p.deleted_at')->whereNull('p.cancelada_em')->whereNull('f.deleted_at')->whereBetween('pa.vencimento', [substr($de, 0, 10), substr($ate, 0, 10)])
                ->select('pa.id as parcela_id', 'f.prescricao_id', 's.id as semana_id', 'p.paciente_id', 'p.medico_id', 'p.medico_nome', 'f.clinica_id', 'pa.numero', 'pa.vencimento', 'pa.valor', 'pa.valor_pago', 'pa.status')),
            'notas_fiscais' => $this->buscar(DB::table('prescricao_notas_fiscais as nf')
                ->join('prescricoes as p', 'p.id', '=', 'nf.prescricao_id')
                ->whereNull('p.deleted_at')->whereNull('p.cancelada_em')->whereBetween('nf.created_at', [$de, $ate])
                ->select('nf.id as nota_id', 'nf.prescricao_id', 'p.paciente_id', 'p.medico_id', 'p.medico_nome', 'p.clinica_id', 'nf.numero', 'nf.status', 'nf.quantidade', 'nf.valor_unitario', 'nf.valor_total', 'nf.emitida_em')),
            'compras_estoque' => $this->buscar(DB::table('entradas as en')
                ->join('entrada_itens as ei', 'ei.entrada_id', '=', 'en.id')
                ->join('medicamentos as m', 'm.id', '=', 'ei.medicamento_id')
                ->whereNull('en.deleted_at')->whereBetween('en.data_entrada', [substr($de, 0, 10), substr($ate, 0, 10)])
                ->select('en.id as compra_id', 'en.fornecedor_id', 'en.user_id', 'ei.id as item_entrada_id', 'm.id as medicamento_id', 'en.clinica_id', 'en.data_entrada', 'ei.lote', 'ei.quantidade', 'ei.valor_unitario', DB::raw('(ei.quantidade * ei.valor_unitario) as valor_total_item'))),
            'movimentacoes_estoque' => $this->buscar(DB::table('estoque_movimentacoes as em')
                ->join('medicamentos as m', 'm.id', '=', 'em.medicamento_id')
                ->leftJoin('entrada_itens as ei', 'ei.id', '=', 'em.entrada_item_id')
                ->whereBetween('em.created_at', [$de, $ate])
                ->select('em.id as movimentacao_id', 'em.tipo', 'em.quantidade', 'em.created_at', 'em.clinica_id', 'em.user_id', 'm.id as medicamento_id', 'ei.lote')),
            'baixas' => $this->buscar(DB::table('baixas as b')
                ->join('baixa_itens as bi', 'bi.baixa_id', '=', 'b.id')
                ->join('medicamentos as m', 'm.id', '=', 'bi.medicamento_id')
                ->whereNull('b.deleted_at')->whereBetween('b.data', [substr($de, 0, 10), substr($ate, 0, 10)])
                ->select('b.id as baixa_id', 'b.clinica_id', 'b.user_id', 'b.data', 'bi.id as item_baixa_id', 'm.id as medicamento_id', 'bi.quantidade')),
            'baixas_vasilhames' => $this->buscar(DB::table('baixas_vasilhames as b')
                ->join('baixas_vasilhames_itens as bi', 'bi.baixa_vasilhame_id', '=', 'b.id')
                ->whereBetween('b.data', [substr($de, 0, 10), substr($ate, 0, 10)])
                ->select('b.id as baixa_vasilhame_id', 'b.clinica_id', 'b.user_id', 'b.data', 'bi.id as item_baixa_vasilhame_id', 'bi.vasilhame_aberto_id', 'bi.medicamento_id', 'bi.mg_baixa')),
            'transferencias' => $this->buscar(DB::table('transferencias as t')
                ->join('transferencia_itens as ti', 'ti.transferencia_id', '=', 't.id')
                ->join('medicamentos as m', 'm.id', '=', 'ti.medicamento_id')
                ->whereNull('t.deleted_at')->whereBetween('t.data', [substr($de, 0, 10), substr($ate, 0, 10)])
                ->select('t.id as transferencia_id', 't.clinica_id', 't.clinica_destino_id', 't.user_id', 't.data', 'ti.id as item_transferencia_id', 'm.id as medicamento_id', 'ti.quantidade')),
            'vasilhames' => $this->buscar(DB::table('vasilhames_abertos as v')
                ->join('medicamentos as m', 'm.id', '=', 'v.medicamento_id')
                ->where(function ($query) use ($de, $ate) {
                    $query->whereBetween('v.aberto_em', [$de, $ate])->orWhereBetween('v.esgotado_em', [$de, $ate]);
                })
                ->select('v.id as vasilhame_id', 'v.clinica_id', 'v.aberto_por_user_id', 'm.id as medicamento_id', 'v.mg_restantes', 'v.aberto_em', 'v.esgotado_em')),
        ];

        foreach ($conjuntos as $conjunto) {
            $truncado = $truncado || $conjunto['truncado'];
        }

        $this->carregarNomes($conjuntos);
        foreach ($conjuntos as &$conjunto) {
            $conjunto = array_map(fn (array $linha) => $this->pseudonimizar($linha), $conjunto['linhas']);
        }
        unset($conjunto);

        $dados = [
            'periodo' => ['inicio' => $inicio->toDateString(), 'fim' => $fim->toDateString()],
            'descricao_relacoes' => [
                'prescricoes' => 'Um registro por prescrição, relacionado ao paciente pseudonimizado, médico e clínica; inclui totais financeiros.',
                'semanas' => 'Relacionadas por prescricao_id; cada semana é uma visita prevista e tem status próprio.',
                'itens_das_semanas' => 'Medicamentos/combos prescritos por semana, sua quantidade, preço e status.',
                'atendimentos' => 'Sessões da enfermagem, relacionadas à semana e aos usuários que iniciaram/finalizaram.',
                'aplicacoes' => 'Medicamentos realmente aplicados, ligados ao atendimento, semana, prescrição e paciente.',
                'pagamentos' => 'Recebimentos registrados, relacionados à prescrição; valor e data são do pagamento.',
                'parcelas' => 'Parcelas previstas, seu vencimento, valor, valor recebido e status.',
                'notas_fiscais' => 'Notas associadas à prescrição; faturada indica emissão confirmada.',
                'compras_estoque' => 'Itens de entrada de estoque relacionados a fornecedor, medicamento, clínica e usuário.',
                'movimentacoes_estoque' => 'Livro de entradas/saídas com tipo, quantidade, medicamento, lote e clínica.',
                'baixas' => 'Perdas e baixas de estoque por medicamento, quantidade e clínica.',
                'baixas_vasilhames' => 'Baixas de saldo em miligramas de vasilhames abertos.',
                'transferencias' => 'Movimentações de medicamentos entre clínicas.',
                'vasilhames' => 'Frascos por medicamento e clínica, com abertura, esgotamento e saldo atual.',
                'pseudonimos' => 'PACIENTE-*, MEDICO-*, USUARIO-*, CLINICA-*, MEDICAMENTO-* e FORNECEDOR-* são estáveis neste envio; o mapa de nomes não é enviado.',
            ],
            'registros' => $conjuntos,
            'limites' => [
                'max_por_conjunto' => self::LIMITE_POR_CONJUNTO,
                'conjuntos_truncados' => $truncado,
            ],
        ];

        $json = json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > self::LIMITE_JSON_BYTES) {
            throw new RuntimeException('O volume do período é muito grande para uma análise única. Reduza o intervalo de datas e tente novamente.');
        }

        if ($truncado) {
            $avisos[] = 'Alguns conjuntos passaram do limite de '.number_format(self::LIMITE_POR_CONJUNTO, 0, ',', '.').' registros e foram limitados. Reduza o período para análise completa.';
        }

        return ['dados' => $dados, 'nomes' => $this->nomes, 'avisos' => $avisos, 'bytes' => strlen($json)];
    }

    /** @return array{linhas: array<int, array<string, mixed>>, truncado: bool} */
    private function buscar(Builder $query): array
    {
        $linhas = $query->limit(self::LIMITE_POR_CONJUNTO + 1)->get()->map(fn ($row) => (array) $row)->all();
        $truncado = count($linhas) > self::LIMITE_POR_CONJUNTO;

        return [
            'linhas' => array_slice($linhas, 0, self::LIMITE_POR_CONJUNTO),
            'truncado' => $truncado,
        ];
    }

    /** @param array<string, array{linhas: array<int, array<string, mixed>>, truncado: bool}> $conjuntos */
    private function carregarNomes(array $conjuntos): void
    {
        $tabelas = [
            'PACIENTE' => ['pacientes', 'nome'], 'USUARIO' => ['users', 'nome'],
            'CLINICA' => ['clinicas', 'nome'], 'MEDICAMENTO' => ['medicamentos', 'nome'],
            'FORNECEDOR' => ['fornecedores', 'nome'],
        ];
        foreach ($tabelas as $tipo => [$tabela, $campoNome]) {
            DB::table($tabela)->select('id', $campoNome)->orderBy('id')->get()->each(function ($row) use ($tipo, $campoNome) {
                $this->nomes[$this->token($tipo, (string) $row->id)] = (string) $row->{$campoNome};
            });
        }
        DB::table('prescricoes')->whereNotNull('medico_nome')->distinct()->get(['medico_id', 'medico_nome'])->each(function ($row) {
            $token = $row->medico_id
                ? $this->token('MEDICO', (string) $row->medico_id)
                : $this->tokenMedicoSemId((string) $row->medico_nome);
            $this->nomes[$token] = (string) $row->medico_nome;
        });
    }

    /** @param array<string, mixed> $linha @return array<string, mixed> */
    private function pseudonimizar(array $linha): array
    {
        $medicoId = $linha['medico_id'] ?? null;
        $medicoNome = $linha['medico_nome'] ?? null;
        $campos = [
            'paciente_id' => ['PACIENTE', 'paciente'], 'user_id' => ['USUARIO', 'usuario'],
            'iniciado_por_user_id' => ['USUARIO', 'iniciado_por'], 'finalizado_por_user_id' => ['USUARIO', 'finalizado_por'],
            'aberto_por_user_id' => ['USUARIO', 'aberto_por'], 'clinica_id' => ['CLINICA', 'clinica'],
            'clinica_destino_id' => ['CLINICA', 'clinica_destino'], 'medicamento_id' => ['MEDICAMENTO', 'medicamento'],
            'combo_id' => ['COMBO', 'combo'], 'entrada_item_id' => ['ITEM_ENTRADA', 'item_entrada'],
            'fornecedor_id' => ['FORNECEDOR', 'fornecedor'], 'prescricao_id' => ['PRESCRICAO', 'prescricao'],
            'semana_id' => ['SEMANA', 'semana'], 'prescricao_semana_id' => ['SEMANA', 'semana'],
            'item_id' => ['ITEM', 'item'], 'item_entrada_id' => ['ITEM_ENTRADA', 'item_entrada'],
            'item_baixa_id' => ['ITEM_BAIXA', 'item_baixa'], 'item_transferencia_id' => ['ITEM_TRANSFERENCIA', 'item_transferencia'],
            'atendimento_id' => ['ATENDIMENTO', 'atendimento'], 'aplicacao_id' => ['APLICACAO', 'aplicacao'],
            'pagamento_id' => ['PAGAMENTO', 'pagamento'], 'parcela_id' => ['PARCELA', 'parcela'],
            'nota_id' => ['NOTA', 'nota'], 'compra_id' => ['COMPRA', 'compra'],
            'movimentacao_id' => ['MOVIMENTACAO', 'movimentacao'], 'baixa_id' => ['BAIXA', 'baixa'],
            'baixa_vasilhame_id' => ['BAIXA_VASILHAME', 'baixa_vasilhame'], 'item_baixa_vasilhame_id' => ['ITEM_BAIXA_VASILHAME', 'item_baixa_vasilhame'],
            'vasilhame_aberto_id' => ['VASILHAME', 'vasilhame'],
            'transferencia_id' => ['TRANSFERENCIA', 'transferencia'], 'vasilhame_id' => ['VASILHAME', 'vasilhame'],
        ];
        foreach ($campos as $campo => [$tipo, $destino]) {
            if (array_key_exists($campo, $linha)) {
                $valor = $linha[$campo];
                $linha[$destino] = $valor === null ? null : $this->token($tipo, (string) $valor);
                unset($linha[$campo]);
            }
        }
        if (array_key_exists('medico_nome', $linha) || array_key_exists('medico_id', $linha)) {
            $linha['medico'] = $medicoId
                ? $this->token('MEDICO', (string) $medicoId)
                : (! empty($medicoNome) ? $this->tokenMedicoSemId((string) $medicoNome) : null);
            unset($linha['medico_id'], $linha['medico_nome']);
        }
        return $linha;
    }

    private function tokenMedicoSemId(string $nome): string
    {
        return $this->token('MEDICO', mb_strtolower(trim($nome)));
    }

    private function token(string $tipo, string $id): string
    {
        $chave = (string) config('app.key');
        return $tipo.'-'.strtoupper(substr(hash_hmac('sha256', $tipo.':'.$id, $chave), 0, 20));
    }
}
