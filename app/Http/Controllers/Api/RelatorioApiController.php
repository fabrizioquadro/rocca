<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\RelatorioController;
use App\Services\RelatorioExportacaoService;
use Illuminate\Http\Request;

class RelatorioApiController extends Controller
{
    public function index()
    {
        return response()->json(['dados' => collect(RelatorioController::RELATORIOS)
            ->map(fn (array $relatorio, string $slug) => [
                'slug' => $slug,
                'titulo' => $relatorio['titulo'],
                'descricao' => $relatorio['descricao'],
                'url' => url('/api/v1/relatorios/'.$slug),
            ])->values()]);
    }

    public function show(Request $request, string $relatorio, RelatorioController $relatorios, RelatorioExportacaoService $exportacao)
    {
        $html = $relatorios->exibir($request, $relatorio)->render();
        $dados = $exportacao->extrair($html);

        return response()->json([
            'relatorio' => $relatorio,
            'titulo' => RelatorioController::RELATORIOS[$relatorio]['titulo'],
            'filtros' => $dados['filtros'],
            'resumo' => collect($dados['resumo'])->mapWithKeys(fn (array $item) => [$item[0] => $item[1]]),
            'colunas' => $dados['colunas'][0] ?? [],
            'linhas' => collect($dados['linhas'])->map(function (array $linha) use ($dados) {
                $colunas = $dados['colunas'][0] ?? [];
                $linhaAssociativa = [];

                foreach ($linha as $indice => $valor) {
                    $linhaAssociativa[$colunas[$indice] ?? 'coluna_'.($indice + 1)] = $valor;
                }

                return $linhaAssociativa;
            })->values(),
            'totais' => $dados['totais'],
        ]);
    }
}
