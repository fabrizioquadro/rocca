@extends('layouts.app')

@section('title', 'Análise IA')

@section('content')
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
      <h4 class="fw-semibold mb-1"><i class="ri-sparkling-2-line me-1"></i>Análise IA</h4>
      <p class="text-muted mb-0">Consulte os dados do Rocca em linguagem natural.</p>
    </div>
    <button class="btn btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#configuracao-ia">
      <i class="ri-settings-3-line me-1"></i>Configurar provedores e prompt
    </button>
  </div>

  @if (session('success') || session('error') || $errors->any())
    <div class="alert {{ session('error') || $errors->any() ? 'alert-danger' : 'alert-success' }}" role="alert">
      @if (session('success')) {{ session('success') }} @endif
      @if (session('error')) {{ session('error') }} @endif
      @foreach ($errors->all() as $error) {{ $error }}<br /> @endforeach
    </div>
  @endif

  <div class="collapse mb-4" id="configuracao-ia">
    <div class="card">
      <div class="card-header"><h5 class="mb-0">Configurações de IA</h5></div>
      <div class="card-body">
        <form method="POST" action="{{ route('analise-ia.configuracoes') }}">
          @csrf
          <div class="row g-3">
            <div class="col-md-4">
              <label class="form-label" for="provedor-padrao">Provedor padrão</label>
              <select id="provedor-padrao" name="provedor" class="form-select" required>
                <option value="openai" @selected(old('provedor', $configuracao->provedor) === 'openai')>ChatGPT (OpenAI)</option>
                <option value="gemini" @selected(old('provedor', $configuracao->provedor) === 'gemini')>Gemini (Google)</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label" for="openai-model">Modelo OpenAI</label>
              <input id="openai-model" name="openai_model" class="form-control" maxlength="100" required value="{{ old('openai_model', $configuracao->openai_model) }}" />
            </div>
            <div class="col-md-4">
              <label class="form-label" for="gemini-model">Modelo Gemini</label>
              <input id="gemini-model" name="gemini_model" class="form-control" maxlength="100" required value="{{ old('gemini_model', $configuracao->gemini_model) }}" />
            </div>
            <div class="col-md-6">
              <label class="form-label" for="openai-key">Chave API OpenAI</label>
              <input id="openai-key" name="openai_api_key" type="password" class="form-control" autocomplete="new-password" maxlength="500" placeholder="{{ $configuracao->openai_api_key ? 'Chave configurada — deixe em branco para manter' : 'Cole a chave da API OpenAI' }}" />
              <small class="text-muted">{{ $configuracao->openai_api_key ? 'Chave configurada e armazenada criptografada.' : 'Ainda não configurada.' }}</small>
            </div>
            <div class="col-md-6">
              <label class="form-label" for="gemini-key">Chave API Gemini</label>
              <input id="gemini-key" name="gemini_api_key" type="password" class="form-control" autocomplete="new-password" maxlength="500" placeholder="{{ $configuracao->gemini_api_key ? 'Chave configurada — deixe em branco para manter' : 'Cole a chave da API Gemini' }}" />
              <small class="text-muted">{{ $configuracao->gemini_api_key ? 'Chave configurada e armazenada criptografada.' : 'Ainda não configurada.' }}</small>
            </div>
            <div class="col-12">
              <label class="form-label" for="prompt-sistema">Prompt com instruções e relações dos dados</label>
              <textarea id="prompt-sistema" name="prompt_sistema" class="form-control font-monospace" rows="12" maxlength="30000" required>{{ old('prompt_sistema', $configuracao->prompt_sistema ?: $promptPadrao) }}</textarea>
              <small class="text-muted">As regras de privacidade, pseudônimos e formato da resposta são acrescentadas pelo Rocca e não podem ser removidas por este campo.</small>
            </div>
            <div class="col-12 d-flex justify-content-end">
              <button class="btn btn-primary" type="submit"><i class="ri-save-3-line me-1"></i>Salvar configurações</button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div class="card mb-4">
    <div class="card-header"><h5 class="mb-0">Nova análise</h5></div>
    <div class="card-body">
      <div class="alert alert-info" role="note">
        <strong>Privacidade:</strong> o Rocca envia dados relacionados em JSON e substitui pacientes, médicos, usuários, clínicas, medicamentos e fornecedores por códigos pseudônimos estáveis. O mapa que converte esses códigos em nomes fica somente no Rocca e é aplicado à resposta. Nomes, CPF, contatos e observações livres não são enviados. O provedor selecionado processará os dados da solicitação e poderá cobrar pelo uso da API.
      </div>

      <form method="POST" action="{{ route('analise-ia.analisar') }}" data-confirmar="Enviar os dados pseudonimizados deste período ao provedor de IA selecionado?">
        @csrf
        <div class="row g-3">
          <div class="col-md-3">
            <label class="form-label" for="analise-inicio">Data inicial</label>
            <input id="analise-inicio" name="inicio" type="date" class="form-control @error('inicio') is-invalid @enderror" value="{{ $inicio }}" required />
            @error('inicio')<div class="invalid-feedback">{{ $message }}</div>@enderror
          </div>
          <div class="col-md-3">
            <label class="form-label" for="analise-fim">Data final</label>
            <input id="analise-fim" name="fim" type="date" class="form-control @error('fim') is-invalid @enderror" value="{{ $fim }}" required />
            @error('fim')<div class="invalid-feedback">{{ $message }}</div>@enderror
          </div>
          <div class="col-md-6">
            <label class="form-label" for="analise-provedor">IA para esta análise</label>
            <select id="analise-provedor" name="provedor" class="form-select" required>
              <option value="openai" @selected(old('provedor', $configuracao->provedor) === 'openai')>ChatGPT (OpenAI)</option>
              <option value="gemini" @selected(old('provedor', $configuracao->provedor) === 'gemini')>Gemini (Google)</option>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label" for="analise-pergunta">O que você quer saber?</label>
            <textarea id="analise-pergunta" name="pergunta" class="form-control @error('pergunta') is-invalid @enderror" rows="4" maxlength="5000" placeholder="Ex.: Compare o valor recebido, o valor faturado em notas fiscais e as compras por mês. Faça um gráfico do faturamento por médico." required>{{ old('pergunta') }}</textarea>
            @error('pergunta')<div class="invalid-feedback">{{ $message }}</div>@enderror
          </div>
          <div class="col-12 d-flex justify-content-end">
            <button type="submit" class="btn btn-primary"><i class="ri-sparkling-2-line me-1"></i>Analisar período</button>
          </div>
        </div>
      </form>
    </div>
  </div>

  @if (is_array($analise))
    <div class="card">
      <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h5 class="mb-0">Resultado da análise</h5>
        <small class="text-muted">Período {{ old('inicio', '—') }} a {{ old('fim', '—') }}</small>
      </div>
      <div class="card-body">
        @foreach ($analise['avisos'] ?? [] as $aviso)
          <div class="alert alert-warning">{{ $aviso }}</div>
        @endforeach
        <div class="mb-4" style="white-space: pre-line">{{ $analise['answer'] ?? '' }}</div>
        @if (! empty($analise['chart']))
          <div class="border rounded p-3">
            <h6 class="mb-3">{{ $analise['chart']['title'] }}</h6>
            <div style="height: 360px"><canvas id="grafico-analise-ia" aria-label="{{ $analise['chart']['title'] }}" role="img"></canvas></div>
          </div>
        @endif
        <small class="text-muted d-block mt-3">{{ number_format(($analise['bytes'] ?? 0) / 1024, 1, ',', '.') }} KB de dados pseudonimizados enviados. Nenhuma resposta ou conjunto de dados foi salvo no histórico do Rocca.</small>
      </div>
    </div>
  @endif
@endsection

@if (is_array($analise) && ! empty($analise['chart']))
  @push('scripts')
    <script src="{{ asset('template/assets/vendor/libs/chartjs/chartjs.js') }}"></script>
    <script>
      document.addEventListener('DOMContentLoaded', () => {
        const chartData = @json($analise['chart']);
        const canvas = document.getElementById('grafico-analise-ia');
        if (!canvas || !window.Chart) return;
        const colors = ['#7a0019', '#13b2a3', '#ffa726', '#4285f4', '#ab47bc'];
        new Chart(canvas, {
          type: chartData.type,
          data: {
            labels: chartData.labels,
            datasets: chartData.datasets.map((dataset, index) => ({
              ...dataset,
              backgroundColor: chartData.type === 'doughnut' ? chartData.labels.map((_, colorIndex) => colors[colorIndex % colors.length]) : colors[index % colors.length],
              borderColor: chartData.type === 'line' ? colors[index % colors.length] : undefined,
              borderWidth: 2,
              tension: 0.3,
            })),
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: true, position: 'bottom' } },
          },
        });
      });
    </script>
  @endpush
@endif
