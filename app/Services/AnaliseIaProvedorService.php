<?php

namespace App\Services;

use App\Models\AnaliseIaConfiguracao;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AnaliseIaProvedorService
{
    /** @param array<string, mixed> $dados */
    public function analisar(AnaliseIaConfiguracao $configuracao, string $pergunta, array $dados): array
    {
        $apiKey = $configuracao->provedor === 'gemini'
            ? $configuracao->gemini_api_key
            : $configuracao->openai_api_key;

        if (! filled($apiKey)) {
            throw new RuntimeException('Configure a chave da IA selecionada antes de iniciar a análise.');
        }

        $instrucao = trim((string) $configuracao->prompt_sistema);
        $instrucao .= "\n\nREGRAS OBRIGATÓRIAS DO ROCCA: use os dados anexados como fonte única; não invente; mantenha os tokens de pseudônimo sem alterá-los; não tente identificar pessoas; retorne somente JSON válido com as chaves answer e chart. chart deve ser null ou objeto com type (bar, line ou doughnut), title, labels e datasets, cada dataset com label e data numérica alinhada aos labels.";
        $entrada = "PERGUNTA DO USUÁRIO:\n{$pergunta}\n\nDADOS JSON DO ROCCA:\n".json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $texto = $configuracao->provedor === 'gemini'
            ? $this->consultarGemini($apiKey, $configuracao->gemini_model, $instrucao, $entrada)
            : $this->consultarOpenAi($apiKey, $configuracao->openai_model, $instrucao, $entrada);

        return $this->interpretarSaida($texto);
    }

    private function consultarOpenAi(string $apiKey, string $modelo, string $instrucao, string $entrada): string
    {
        $resposta = Http::acceptJson()->withToken($apiKey)->timeout(120)->post('https://api.openai.com/v1/responses', [
            'model' => $modelo,
            'instructions' => $instrucao,
            'input' => $entrada,
            'store' => false,
            'max_output_tokens' => 4096,
        ]);

        if (! $resposta->successful()) {
            throw new RuntimeException('A OpenAI rejeitou a solicitação (HTTP '.$resposta->status().'). Confira a chave, o modelo e os limites da conta.');
        }

        $textos = [];
        foreach ($resposta->json('output', []) as $item) {
            foreach ($item['content'] ?? [] as $conteudo) {
                if (isset($conteudo['text'])) $textos[] = $conteudo['text'];
            }
        }

        if ($textos === []) throw new RuntimeException('A OpenAI não retornou uma resposta de texto.');
        return implode("\n", $textos);
    }

    private function consultarGemini(string $apiKey, string $modelo, string $instrucao, string $entrada): string
    {
        $resposta = Http::acceptJson()->withHeaders(['x-goog-api-key' => $apiKey])->timeout(120)
            ->post('https://generativelanguage.googleapis.com/v1beta/interactions', [
                'model' => $modelo,
                'system_instruction' => $instrucao,
                'input' => $entrada,
                'store' => false,
            ]);

        if (! $resposta->successful()) {
            throw new RuntimeException('O Gemini rejeitou a solicitação (HTTP '.$resposta->status().'). Confira a chave, o modelo e os limites da conta.');
        }

        $textos = [];
        foreach ($resposta->json('steps', []) as $step) {
            if (($step['type'] ?? null) !== 'model_output') continue;
            foreach ($step['content'] ?? [] as $conteudo) {
                if (isset($conteudo['text'])) $textos[] = $conteudo['text'];
            }
        }

        if ($textos === []) throw new RuntimeException('O Gemini não retornou uma resposta de texto.');
        return implode("\n", $textos);
    }

    private function interpretarSaida(string $texto): array
    {
        $texto = trim($texto);
        $texto = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $texto) ?? $texto;
        $json = json_decode(trim($texto), true);
        if (! is_array($json)) {
            return ['answer' => trim($texto), 'chart' => null];
        }

        $answer = is_string($json['answer'] ?? null) ? $json['answer'] : '';
        $chart = $json['chart'] ?? null;
        if (! is_array($chart)
            || ! in_array($chart['type'] ?? null, ['bar', 'line', 'doughnut'], true)
            || ! is_array($chart['labels'] ?? null)
            || ! is_array($chart['datasets'] ?? null)
        ) {
            return ['answer' => $answer !== '' ? $answer : trim($texto), 'chart' => null];
        }

        $labels = array_slice(array_values(array_filter($chart['labels'], 'is_scalar')), 0, 30);
        $datasets = [];
        foreach (array_slice($chart['datasets'], 0, 5) as $dataset) {
            if (! is_array($dataset) || ! is_array($dataset['data'] ?? null)) continue;
            $valores = array_slice($dataset['data'], 0, count($labels));
            $datasets[] = [
                'label' => mb_substr((string) ($dataset['label'] ?? 'Série'), 0, 100),
                'data' => array_map(fn ($valor) => is_numeric($valor) ? (float) $valor : 0, $valores),
            ];
        }

        if (count($labels) < 2 || $datasets === []) $chart = null;
        else $chart = [
            'type' => $chart['type'],
            'title' => mb_substr((string) ($chart['title'] ?? 'Análise'), 0, 160),
            'labels' => array_map(fn ($label) => mb_substr((string) $label, 0, 100), $labels),
            'datasets' => $datasets,
        ];

        return ['answer' => $answer !== '' ? $answer : trim($texto), 'chart' => $chart];
    }
}
