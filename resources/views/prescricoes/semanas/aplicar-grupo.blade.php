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
                    <th style="min-width: 180px;">Código(s) de barras</th>
                    <th style="min-width: 220px;">Lote / validação</th>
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
                        <td colspan="6">
                          <i class="ri-gift-line me-1"></i><strong>{{ $item->nome }}</strong>
                          <span class="text-body-secondary">· Combo · {{ $item->quantidade_formatada }} unidade(s)</span>
                        </td>
                      </tr>
                      @foreach ($componentesPendentes as $componente)
                        @php $qtdComponente = $item->quantidadeDoComponente($componente); @endphp
                        <tr data-validacao-codigo data-medicamentos-permitidos="{{ $componente->medicamento_id }}">
                          <td>
                            <input
                              type="checkbox"
                              class="form-check-input"
                              data-pendente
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
                              data-codigo-barras
                              value="{{ old("semanas.{$semana->id}.itens.{$item->id}.componentes.{$componente->id}.codigo_barras") }}" />
                          </td>
                          <td data-info-lote><span class="badge bg-label-secondary">Aguardando código</span></td>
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
                    <tr data-validacao-codigo
                      data-medicamentos-permitidos="{{ $item->eh_miligrama ? $item->medicamento->idsDoMesmoProduto()->implode(',') : $item->medicamento_id }}"
                      @if ($item->eh_miligrama) data-necessario="{{ $item->quantidade_cobranca }}" @endif
                      @if ($item->eh_procedimento) data-procedimento="1" @endif
                      @if ($item->eh_miligrama) data-miligrama="1" @endif>
                      <td>
                        <input
                          type="checkbox"
                          class="form-check-input"
                          data-pendente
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
                              data-codigo-barras
                              value="{{ old("semanas.{$semana->id}.itens.{$item->id}.codigo_barras") }}" />
                            @if ($item->eh_miligrama)
                              <input
                                type="number"
                                min="0"
                                step="0.001"
                                class="form-control form-control-sm"
                                name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][quantidade_1]"
                              data-quantidade-vasilhame
                                placeholder="mg do 1º vasilhame (opcional)"
                                value="{{ old("semanas.{$semana->id}.itens.{$item->id}.quantidade_1") }}" />
                              <input
                                type="text"
                                class="form-control form-control-sm font-monospace"
                                name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][codigo_barras_2]"
                                placeholder="2º vasilhame (opcional)"
                                autocomplete="off"
                                data-codigo-barras
                                value="{{ old("semanas.{$semana->id}.itens.{$item->id}.codigo_barras_2") }}" />
                              <input
                                type="number"
                                min="0"
                                step="0.001"
                                class="form-control form-control-sm"
                                name="semanas[{{ $semana->id }}][itens][{{ $item->id }}][quantidade_2]"
                                data-quantidade-vasilhame
                                placeholder="mg do 2º vasilhame (opcional)"
                                value="{{ old("semanas.{$semana->id}.itens.{$item->id}.quantidade_2") }}" />
                            @endif
                          </div>
                        @endif
                      </td>
                      <td data-info-lote>
                        @if ($item->eh_procedimento)
                          <span class="badge bg-label-info">Procedimento — sem lote</span>
                        @else
                          <span class="badge bg-label-secondary">Aguardando código</span>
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
    window.estoqueCodigoBarrasUrl = '{{ route('estoque.buscarCodigoBarras') }}';
    window.estoqueVasilhameUrl = '{{ route('estoque.buscarVasilhame') }}';
    window.aplicacaoClinicaId = '{{ $prescricao->clinica_id }}';

    document.addEventListener('DOMContentLoaded', () => {
      const linhas = document.querySelectorAll('[data-validacao-codigo]');
      const dadosPorVasilhame = new Map();
      const hoje = new Date();
      hoje.setHours(0, 0, 0, 0);

      const mostrar = (linha, texto, cor = 'secondary') => {
        const celula = linha.querySelector('[data-info-lote]');
        if (!celula) return;
        const badge = document.createElement('span');
        badge.className = `badge bg-label-${cor}`;
        badge.textContent = texto;
        celula.replaceChildren(badge);
      };

      const dataVencimento = (valor) => {
        const partes = String(valor || '').split('/');
        return partes.length === 3 ? new Date(+partes[2], +partes[1] - 1, +partes[0]) : null;
      };

      const consultarCodigo = async (linha, campo, token) => {
        const codigo = campo.value.trim();
        if (!codigo) return { ok: false, mensagem: '' };

        const miligrama = linha.dataset.miligrama === '1';
        const url = new URL(miligrama ? window.estoqueVasilhameUrl : window.estoqueCodigoBarrasUrl, window.location.origin);
        url.searchParams.set('codigo_barras', codigo);
        url.searchParams.set('clinica_id', window.aplicacaoClinicaId);
        if (miligrama) url.searchParams.set('medicamento_ids', linha.dataset.medicamentosPermitidos || '');

        const chave = `${miligrama ? 'mg' : 'un'}:${codigo}:${linha.dataset.medicamentosPermitidos || ''}`;
        let dados = dadosPorVasilhame.get(chave);
        if (!dados) {
          const resposta = await fetch(url, { headers: { Accept: 'application/json' } });
          dados = await resposta.json();
          if (dados.ok) dadosPorVasilhame.set(chave, dados);
        }
        if (linha.dataset.token !== token) return { stale: true };
        if (!dados.ok) return { ok: false, mensagem: dados.mensagem || 'Código não validado.' };

        if (!miligrama) {
          const permitidos = (linha.dataset.medicamentosPermitidos || '').split(',').filter(Boolean);
          if (permitidos.length && !permitidos.includes(String(dados.medicamento_id))) {
            return { ok: false, mensagem: `Código de ${dados.medicamento}; não corresponde ao medicamento desta linha.` };
          }
        }

        const vencimento = dataVencimento(dados.vencimento);
        if (vencimento && vencimento < hoje) return { ok: false, mensagem: `Lote ${dados.lote || '—'} vencido em ${dados.vencimento}.` };

        return { ok: true, dados, miligrama };
      };

      const numero = (valor) => Number(String(valor || '').replace(',', '.')) || 0;
      const saldoDisponivel = (codigo, linhaAtual, saldoInicial) => {
        const consumido = new Map();
        for (const linha of linhas) {
          if (linha === linhaAtual) break;
          if (linha.dataset.miligrama !== '1' || linha.querySelector('[data-pendente]')?.checked) continue;
          const campos = [...linha.querySelectorAll('[data-codigo-barras]')];
          const codigos = campos.map((campo) => campo.value.trim());
          const quantidades = [...linha.querySelectorAll('[data-quantidade-vasilhame]')].map((campo) => numero(campo.value));
          const explicito = [...linha.querySelectorAll('[data-quantidade-vasilhame]')]
            .some((campo) => campo.value.trim() !== '');
          if (explicito) {
            codigos.forEach((codigoLinha, indice) => {
              if (codigoLinha) consumido.set(codigoLinha, (consumido.get(codigoLinha) || 0) + (quantidades[indice] || 0));
            });
          } else {
            let falta = numero(linha.dataset.necessario);
            codigos.forEach((codigoLinha, indice) => {
              if (!codigoLinha || falta <= 0) return;
              if (indice > 0 && codigos[0] === codigoLinha) return;
              const chave = `mg:${codigoLinha}:${linha.dataset.medicamentosPermitidos || ''}`;
              const saldoBase = Number(dadosPorVasilhame.get(chave)?.mg_restantes || 0);
              const reservado = Math.max(0, saldoBase - (consumido.get(codigoLinha) || 0));
              const uso = Math.min(falta, reservado);
              consumido.set(codigoLinha, (consumido.get(codigoLinha) || 0) + uso);
              falta -= uso;
            });
          }
        }
        return Math.max(0, saldoInicial - (consumido.get(codigo) || 0));
      };

      const validarLinha = async (linha) => {
        const pendente = linha.querySelector('[data-pendente]');
        const campos = [...linha.querySelectorAll('[data-codigo-barras]')];
        if (pendente?.checked) {
          campos.forEach((campo) => campo.disabled = true);
          mostrar(linha, 'Não aplicado');
          return;
        }
        campos.forEach((campo) => campo.disabled = false);
        if (linha.dataset.procedimento) {
          mostrar(linha, 'Procedimento — sem lote', 'info');
          return;
        }

        const preenchidos = campos.filter((campo) => campo.value.trim());
        if (!preenchidos.length) {
          mostrar(linha, 'Aguardando código');
          return;
        }

        mostrar(linha, 'Consultando...');
        const tokenAtual = String(Number(linha.dataset.token || 0) + 1);
        linha.dataset.token = tokenAtual;
        try {
          const resultados = await Promise.all(preenchidos.map((campo) => consultarCodigo(linha, campo, tokenAtual)));
          if (linha.dataset.token !== tokenAtual || resultados.some((resultado) => resultado.stale)) return;
          const erro = resultados.find((resultado) => !resultado.ok);
          if (erro) {
            mostrar(linha, erro.mensagem, 'danger');
            return;
          }
          const detalhes = resultados.map(({ dados, miligrama }, indice) => miligrama
            ? `Vasilhame aberto · lote ${dados.lote || '—'} · venc. ${dados.vencimento || '—'} · restam ${numero(saldoDisponivel(preenchidos[indice].value.trim(), linha, Number(dados.mg_restantes || 0))).toLocaleString('pt-BR')} mg`
            : `Lote ${dados.lote || '—'} · venc. ${dados.vencimento || '—'} · saldo ${Number(dados.saldo || 0).toLocaleString('pt-BR')}`);
          mostrar(linha, detalhes.join(' | '), 'success');
        } catch (erro) {
          if (linha.dataset.token === tokenAtual) mostrar(linha, 'Não foi possível validar o código de barras.', 'danger');
        }
      };

      const revalidarLinhasSeguintes = (linhaAtual) => {
        let seguintes = false;
        linhas.forEach((linha) => {
          if (linha === linhaAtual) {
            seguintes = true;
            return;
          }
          if (seguintes && [...linha.querySelectorAll('[data-codigo-barras]')].some((campo) => campo.value.trim())) {
            validarLinha(linha);
          }
        });
      };

      linhas.forEach((linha) => {
        const pendente = linha.querySelector('[data-pendente]');
        const campos = linha.querySelectorAll('[data-codigo-barras]');
        const quantidades = linha.querySelectorAll('[data-quantidade-vasilhame]');
        if (linha.dataset.procedimento) return;
        campos.forEach((campo) => {
          campo.addEventListener('change', () => {
            validarLinha(linha);
            revalidarLinhasSeguintes(linha);
          });
          campo.addEventListener('keydown', (evento) => {
            if (evento.key === 'Enter') {
              evento.preventDefault();
              validarLinha(linha);
              revalidarLinhasSeguintes(linha);
            }
          });
        });
        pendente?.addEventListener('change', () => {
          validarLinha(linha);
          revalidarLinhasSeguintes(linha);
        });
        quantidades.forEach((campo) => campo.addEventListener('input', () => {
          validarLinha(linha);
          revalidarLinhasSeguintes(linha);
        }));
        if (pendente?.checked) validarLinha(linha);
        else if ([...campos].some((campo) => campo.value.trim())) validarLinha(linha);
      });
    });
  </script>
@endpush
