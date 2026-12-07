@extends('layouts.app')

@section('title', 'Aplicações da prescrição #'.$prescricao->id)

@section('content')
  <div class="card mb-4">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div>
        <h4 class="fw-semibold mb-1">Aplicações da prescrição #{{ $prescricao->id }}</h4>
        <div class="text-muted">
          {{ $prescricao->paciente?->nome ?? '—' }} · {{ $prescricao->clinica?->nome ?? '—' }}
          @if ($prescricao->paciente?->nascimento)
            · Nasc. {{ $prescricao->paciente->nascimento_formatado }}
          @endif
        </div>
        @if ($prescricao->paciente?->observacao)
          <div class="text-warning small mt-1"><i class="ri-alert-line"></i> {{ $prescricao->paciente->observacao }}</div>
        @endif
      </div>
      <a href="{{ route('enfermagem.index') }}" class="btn btn-outline-secondary">
        <i class="ri-arrow-left-line me-1"></i>Voltar à Enfermagem
      </a>
    </div>
    <div class="card-body">
      <div class="alert alert-info mb-0">
        Cada card corresponde a uma semana. Leia os códigos de barras nos respectivos cards;
        o botão abaixo registra todas as semanas juntas, mantendo cada aplicação vinculada à sua semana.
      </div>
    </div>
  </div>

  @if ($prescricao->anexos->isNotEmpty())
    <div class="card mb-4">
      <div class="card-header"><h6 class="fw-semibold mb-0">Anexos da prescrição</h6></div>
      <ul class="list-group list-group-flush">
        @foreach ($prescricao->anexos as $anexo)
          <li class="list-group-item d-flex align-items-center gap-2 flex-wrap">
            <i class="{{ $anexo->eh_imagem ? 'ri-image-line' : 'ri-file-text-line' }} ri-20px"></i>
            <a href="{{ $anexo->url }}" target="_blank" rel="noopener">{{ $anexo->nome }}</a>
            <small class="text-muted">{{ $anexo->tamanho_formatado }}</small>
          </li>
        @endforeach
      </ul>
    </div>
  @endif

  @if (session('success') || session('error'))
    <div class="alert {{ session('success') ? 'alert-success' : 'alert-danger' }}" role="alert">
      {{ session('success') ?? session('error') }}
    </div>
  @endif

  @if ($errors->any())
    <div class="alert alert-danger" role="alert">
      @foreach ($errors->all() as $error)
        {{ $error }}<br />
      @endforeach
    </div>
  @endif

  <form
    method="POST"
    action="{{ route('prescricoes.enfermagem.aplicar-grupo.salvar', $prescricao) }}"
    data-confirmar="Finalizar as aplicações de todas as {{ $cards->count() }} semanas?">
    @csrf

    @foreach ($cards as $card)
      @php
        $atendimento = $card['atendimento'];
        $semana = $card['semana'];
        $aMarcar = $semana->itens->filter(fn ($item) => $item->gera_aplicacao
            && $item->status !== \App\Enums\StatusSemanaItem::Aplicado);
      @endphp

      <section class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-3">
          <div>
            <h5 class="fw-semibold mb-1">Semana {{ $semana->numero }}/{{ $prescricao->quantidade_semanas }}</h5>
            <div class="text-muted small">
              Prevista: {{ $semana->data_prevista_formatada ?? '—' }} ·
              Chegada: {{ $semana->chegada_em_formatada ?? '—' }} ·
              Atendimento iniciado: {{ $atendimento->iniciado_em_formatado }}
            </div>
          </div>

          @if ($card['medicamentosMiligrama']->isNotEmpty())
            <button
              type="button"
              class="btn btn-sm btn-info"
              data-bs-toggle="modal"
              data-bs-target="#modal-vasilhame-{{ $semana->id }}">
              <i class="ri-archive-2-line me-1"></i>Abrir vasilhame desta semana
            </button>
          @endif
        </div>

        <div class="card-body">
          @php
            $aplicacoesAnteriores = $semana->itens
              ->flatMap(fn ($item) => $item->aplicacoes->map(fn ($aplicacao) => [
                'item' => $item,
                'aplicacao' => $aplicacao,
              ]))
              ->sortBy(fn ($linha) => $linha['aplicacao']->aplicado_em);
          @endphp

          @if ($aplicacoesAnteriores->isNotEmpty())
            <div class="alert alert-success py-2">
              <strong>Já aplicado em visitas anteriores desta semana:</strong>
              @foreach ($aplicacoesAnteriores as $linhaAplicada)
                <div class="small">
                  {{ $linhaAplicada['aplicacao']->medicamento?->nome ?? $linhaAplicada['item']->nome }}
                  · {{ $linhaAplicada['aplicacao']->quantidade_com_unidade }}
                  · {{ $linhaAplicada['aplicacao']->aplicado_em_formatado }}
                  @if ($linhaAplicada['aplicacao']->codigo_barras)
                    · código {{ $linhaAplicada['aplicacao']->codigo_barras }}
                  @endif
                </div>
              @endforeach
            </div>
          @endif

          <div class="form-check mb-3">
            <input
              type="checkbox"
              class="form-check-input"
              id="entregue-{{ $semana->id }}"
              name="semanas[{{ $semana->id }}][entregue_ao_paciente]"
              value="1"
              @checked(old("semanas.{$semana->id}.entregue_ao_paciente")) />
            <label class="form-check-label" for="entregue-{{ $semana->id }}">Medicamentos desta semana entregues ao paciente</label>
          </div>

          <input type="hidden" name="semanas[{{ $semana->id }}][atendimento_id]" value="{{ $atendimento->id }}" />

          @if ($aMarcar->isEmpty())
            <input type="hidden" name="semanas[{{ $semana->id }}][itens][_empty]" value="1" />
            <p class="text-muted mb-0">Não há medicamentos pendentes nesta semana.</p>
          @else
            <div class="table-responsive">
              <table class="table table-sm table-bordered align-middle mb-0">
                <thead class="table-light">
                  <tr>
                    <th style="width: 130px;">Pendente</th>
                    <th>Medicamento</th>
                    <th style="width: 115px;">Qtd. prescrita</th>
                    <th>Código(s) de barras</th>
                    <th style="width: 220px;">Observação</th>
                  </tr>
                </thead>
                <tbody>
                  @foreach ($aMarcar as $item)
                    @if ($item->tipo === 'combo')
                      @php
                        $componentesAplicados = $item->aplicacoes
                          ->whereNotNull('medicamento_id')
                          ->pluck('medicamento_id')
                          ->map(fn ($id) => (int) $id);
                        $componentesPendentes = $item->combo?->itens
                          ->reject(fn ($componente) => $componentesAplicados->contains((int) $componente->medicamento_id))
                          ?? collect();
                      @endphp
                      <tr class="table-info">
                        <td colspan="5">
                          <i class="ri-gift-line me-1"></i><strong>{{ $item->nome }}</strong>
                          <span class="text-body-secondary">· Combo · {{ $item->quantidade_formatada }} unidade(s)</span>
                        </td>
                      </tr>
                      @foreach ($componentesPendentes as $componente)
                        @php $qtdComponente = $item->quantidadeDoComponente($componente); @endphp
                        <tr>
                          <td>
                            <input
                              type="checkbox"
                              class="form-check-input"
                              id="pendente-{{ $semana->id }}-{{ $item->id }}-{{ $componente->id }}"
                              name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][componentes][{{ $componente->id }}][pendente]"
                              value="1"
                              @checked(old("semanas.{$semana->id}.itens.{$item->id}.componentes.{$componente->id}.pendente")) />
                            <label for="pendente-{{ $semana->id }}-{{ $item->id }}-{{ $componente->id }}">Pendente</label>
                          </td>
                          <td>{{ $componente->medicamento?->nome ?? '—' }} <small class="text-body-secondary">(componente do combo)</small></td>
                          <td>{{ \App\Support\Numero::formatar($qtdComponente) }}</td>
                          <td>
                            <input
                              type="text"
                              class="form-control form-control-sm font-monospace"
                              name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][componentes][{{ $componente->id }}][codigo_barras]"
                              placeholder="Ler código de barras"
                              autocomplete="off"
                              value="{{ old("semanas.{$semana->id}.itens.{$item->id}.componentes.{$componente->id}.codigo_barras") }}" />
                          </td>
                          <td>
                            <input
                              type="text"
                              class="form-control form-control-sm"
                              name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][componentes][{{ $componente->id }}][observacao]"
                              maxlength="1000"
                              value="{{ old("semanas.{$semana->id}.itens.{$item->id}.componentes.{$componente->id}.observacao") }}" />
                          </td>
                        </tr>
                      @endforeach
                      @continue
                    @endif

                    @php
                      $pendenteOld = old("semanas.{$semana->id}.itens.{$item->id}.pendente", $item->status === \App\Enums\StatusSemanaItem::Pendente);
                    @endphp
                    <tr>
                      <td>
                        <input
                          type="checkbox"
                          class="form-check-input"
                          id="pendente-{{ $semana->id }}-{{ $item->id }}"
                          name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][pendente]"
                          value="1"
                          @checked($pendenteOld) />
                        <label for="pendente-{{ $semana->id }}-{{ $item->id }}">Pendente</label>
                      </td>
                      <td>
                        <strong>{{ $item->nome }}</strong>
                        <small class="text-body-secondary d-block">{{ $item->eh_procedimento ? 'Procedimento' : 'Medicamento' }}</small>
                      </td>
                      <td>{{ $item->eh_miligrama ? $item->quantidade_formatada.' mg' : $item->quantidade_formatada }}</td>
                      <td>
                        @if ($item->eh_procedimento)
                          <span class="text-muted small">Não usa código de barras</span>
                        @else
                          <div class="d-flex flex-column gap-1">
                            <input
                              type="text"
                              class="form-control form-control-sm font-monospace"
                              name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][codigo_barras]"
                              placeholder="{{ $item->eh_miligrama ? '1º vasilhame' : 'Ler código de barras' }}"
                              autocomplete="off"
                              value="{{ old("semanas.{$semana->id}.itens.{$item->id}.codigo_barras") }}" />
                            @if ($item->eh_miligrama)
                              <input
                                type="number"
                                min="0"
                                step="0.001"
                                class="form-control form-control-sm"
                                name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][quantidade_1]"
                                placeholder="mg do 1º vasilhame (opcional)"
                                value="{{ old("semanas.{$semana->id}.itens.{$item->id}.quantidade_1") }}" />
                              <input
                                type="text"
                                class="form-control form-control-sm font-monospace"
                                name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][codigo_barras_2]"
                                placeholder="2º vasilhame (opcional)"
                                autocomplete="off"
                                value="{{ old("semanas.{$semana->id}.itens.{$item->id}.codigo_barras_2") }}" />
                              <input
                                type="number"
                                min="0"
                                step="0.001"
                                class="form-control form-control-sm"
                                name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][quantidade_2]"
                                placeholder="mg do 2º vasilhame (opcional)"
                                value="{{ old("semanas.{$semana->id}.itens.{$item->id}.quantidade_2") }}" />
                            @endif
                          </div>
                        @endif
                      </td>
                      <td>
                        <input
                          type="text"
                          class="form-control form-control-sm"
                          name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][observacao]"
                          maxlength="1000"
                          value="{{ old("semanas.{$semana->id}.itens.{$item->id}.observacao") }}" />
                      </td>
                    </tr>
                  @endforeach
                </tbody>
              </table>
            </div>
          @endif

          <div class="mt-3">
            <label class="form-label" for="observacao-semana-{{ $semana->id }}">Observação desta semana</label>
            <textarea
              id="observacao-semana-{{ $semana->id }}"
              name="semanas[{{ $semana->id }}][observacao]"
              class="form-control"
              rows="2"
              maxlength="2000">{{ old("semanas.{$semana->id}.observacao") }}</textarea>
          </div>
        </div>
      </section>
    @endforeach

    <div class="d-flex flex-wrap justify-content-end gap-2 mb-5">
      <a href="{{ route('enfermagem.index') }}" class="btn btn-outline-secondary">Cancelar</a>
      <button type="submit" class="btn btn-primary btn-lg">
        <i class="ri-syringe-line me-1"></i>Finalizar aplicações das {{ $cards->count() }} semanas
      </button>
    </div>
  </form>

  @foreach ($cards as $card)
    @if ($card['medicamentosMiligrama']->isNotEmpty())
      @php $semana = $card['semana']; @endphp
      <div class="modal fade" id="modal-vasilhame-{{ $semana->id }}" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
          <div class="modal-content">
            <form method="POST" action="{{ route('prescricoes.semanas.vasilhames.store', [$prescricao, $semana]) }}">
              @csrf
              <div class="modal-header">
                <h5 class="modal-title">Abrir vasilhame — Semana {{ $semana->numero }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
              </div>
              <div class="modal-body">
                <label class="form-label" for="medicamento-vasilhame-{{ $semana->id }}">Medicamento</label>
                <select id="medicamento-vasilhame-{{ $semana->id }}" name="medicamento_id" class="form-select" required>
                  @foreach ($card['medicamentosMiligrama'] as $medicamento)
                    <option value="{{ $medicamento->id }}">{{ $medicamento->nome }}</option>
                  @endforeach
                </select>
                <label class="form-label mt-3" for="codigo-vasilhame-{{ $semana->id }}">Código de barras</label>
                <input id="codigo-vasilhame-{{ $semana->id }}" name="codigo_barras" class="form-control font-monospace" autocomplete="off" required />
                <label class="form-label mt-3" for="observacao-vasilhame-{{ $semana->id }}">Observação</label>
                <input id="observacao-vasilhame-{{ $semana->id }}" name="observacao" class="form-control" maxlength="1000" />

                @if ($card['vasilhamesAbertos']->isNotEmpty())
                  <hr />
                  <h6>Vasilhames já abertos nesta clínica</h6>
                  @foreach ($card['vasilhamesAbertos'] as $vasilhame)
                    <div class="small">{{ $vasilhame->medicamento?->nome }} · {{ $vasilhame->codigo_barras }} · {{ \App\Support\Numero::formatar($vasilhame->mg_restantes) }} mg</div>
                  @endforeach
                @endif
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-info">Abrir vasilhame</button>
              </div>
            </form>
          </div>
        </div>
      </div>
    @endif
  @endforeach
@endsection

@push('scripts')
  <script>
    document.querySelectorAll('input[name*="[codigo_barras]"]').forEach((campo) => {
      campo.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') event.preventDefault();
      });
    });
  </script>
@endpush
