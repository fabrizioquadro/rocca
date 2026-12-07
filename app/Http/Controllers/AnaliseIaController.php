<?php

namespace App\Http\Controllers;

use App\Models\AnaliseIaConfiguracao;
use App\Services\AnaliseIaDadosService;
use App\Services\AnaliseIaProvedorService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class AnaliseIaController extends Controller
{
    public function index()
    {
        abort_unless(auth()->user()?->ehAdministrador(), 403);
        $configuracao = AnaliseIaConfiguracao::atual();

        return view('analise-ia.index', [
            'configuracao' => $configuracao,
            'promptPadrao' => AnaliseIaConfiguracao::promptPadrao(),
            'analise' => session('analise_ia_resultado'),
            'inicio' => old('inicio', now()->subDays(29)->toDateString()),
            'fim' => old('fim', now()->toDateString()),
        ]);
    }

    public function salvarConfiguracoes(Request $request)
    {
        abort_unless(auth()->user()?->ehAdministrador(), 403);
        $validator = Validator::make($request->all(), [
            'provedor' => ['required', 'in:openai,gemini'],
            'openai_api_key' => ['nullable', 'string', 'max:500'],
            'gemini_api_key' => ['nullable', 'string', 'max:500'],
            'openai_model' => ['required', 'string', 'max:100'],
            'gemini_model' => ['required', 'string', 'max:100'],
            'prompt_sistema' => ['required', 'string', 'max:30000'],
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput($request->except(['openai_api_key', 'gemini_api_key']));
        }

        $dados = $validator->validated();
        $configuracao = AnaliseIaConfiguracao::atual();
        $configuracao->provedor = $dados['provedor'];
        $configuracao->openai_model = $dados['openai_model'];
        $configuracao->gemini_model = $dados['gemini_model'];
        $configuracao->prompt_sistema = $dados['prompt_sistema'];

        foreach (['openai_api_key', 'gemini_api_key'] as $campo) {
            if (filled($dados[$campo] ?? null)) $configuracao->{$campo} = trim($dados[$campo]);
        }

        $configuracao->save();

        return redirect()->route('analise-ia.index')->with('success', 'Configurações salvas. As chaves ficam criptografadas no banco.');
    }

    public function analisar(
        Request $request,
        AnaliseIaDadosService $dadosService,
        AnaliseIaProvedorService $provedorService
    ) {
        abort_unless(auth()->user()?->ehAdministrador(), 403);
        $dados = $request->validate([
            'inicio' => ['required', 'date'],
            'fim' => ['required', 'date', 'after_or_equal:inicio'],
            'pergunta' => ['required', 'string', 'max:5000'],
            'provedor' => ['required', 'in:openai,gemini'],
        ], [
            'fim.after_or_equal' => 'A data final deve ser igual ou posterior à inicial.',
            'pergunta.required' => 'Escreva o que deseja analisar.',
        ]);

        $inicio = Carbon::parse($dados['inicio']);
        $fim = Carbon::parse($dados['fim']);
        if ($inicio->diffInDays($fim) > 366) {
            return back()->withErrors(['fim' => 'O período máximo por análise é de 12 meses.'])->withInput();
        }

        $configuracao = AnaliseIaConfiguracao::atual();
        $configuracao->provedor = $dados['provedor'];

        try {
            $pacote = $dadosService->construir($inicio, $fim);
            $perguntaAnonimizada = $this->pseudonimizarPergunta($dados['pergunta'], $pacote['nomes']);
            $configuracao->prompt_sistema = $this->pseudonimizarPergunta((string) $configuracao->prompt_sistema, $pacote['nomes']);
            $resultado = $provedorService->analisar($configuracao, $perguntaAnonimizada, $pacote['dados']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage())->withInput($request->except(['openai_api_key', 'gemini_api_key']));
        } catch (\Throwable $e) {
            report($e);
            return back()->with('error', 'Não foi possível concluir a análise. Confira o banco de dados e a configuração da IA.')->withInput();
        }

        $substituir = fn (?string $texto) => $texto === null ? null : strtr($texto, $pacote['nomes']);
        $resultado['answer'] = $substituir($resultado['answer']);
        if (is_array($resultado['chart'])) {
            $resultado['chart']['title'] = $substituir($resultado['chart']['title']);
            $resultado['chart']['labels'] = array_map($substituir, $resultado['chart']['labels']);
            foreach ($resultado['chart']['datasets'] as &$serie) $serie['label'] = $substituir($serie['label']);
            unset($serie);
        }

        $resultado['avisos'] = $pacote['avisos'];
        $resultado['bytes'] = $pacote['bytes'];

        return redirect()->route('analise-ia.index')
            ->with('analise_ia_resultado', $resultado)
            ->withInput($dados);
    }

    /** Substitui nomes digitados pelo administrador antes de enviar a pergunta ao provedor. */
    private function pseudonimizarPergunta(string $pergunta, array $nomes): string
    {
        $pergunta = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu', '[email omitido]', $pergunta) ?? $pergunta;
        $pergunta = preg_replace('/(?<!\d)(?:\+?55[\s.-]?)?(?:\(?\d{2}\)?[\s.-]?)?\d{4,5}[\s.-]?\d{4}(?!\d)/u', '[telefone ou documento omitido]', $pergunta) ?? $pergunta;

        $porNome = [];
        foreach ($nomes as $token => $nome) {
            $nome = trim((string) $nome);
            if (mb_strlen($nome) < 3) continue;
            $chave = mb_strtolower($nome);
            $porNome[$chave]['nome'] = $nome;
            $porNome[$chave]['tokens'][] = $token;
        }

        uksort($porNome, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($porNome as $registro) {
            $nome = $registro['nome'];
            $tokens = $registro['tokens'];
            $substituto = count(array_unique($tokens)) === 1 ? $tokens[0] : '[identidade pseudonimizada]';
            $padrao = '/(?<![\p{L}\p{N}])'.preg_quote($nome, '/').'(?![\p{L}\p{N}])/iu';
            $pergunta = preg_replace($padrao, $substituto, $pergunta) ?? $pergunta;
        }

        return $pergunta;
    }
}
