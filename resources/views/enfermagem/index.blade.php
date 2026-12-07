@extends('layouts.app')

@section('title', 'Enfermagem')

@section('content')
  @if (session('success') || session('error'))
    <div class="card mb-6">
      <div class="card-body d-flex flex-column gap-2">
        @if (session('success'))
          <div class="alert alert-success mb-0" role="alert">
            {{ session('success') }}
          </div>
        @endif

        @if (session('error'))
          <div class="alert alert-danger mb-0" role="alert">
            {{ session('error') }}
          </div>
        @endif
      </div>
    </div>
  @endif

  {{-- Área da Enfermagem: quem chegou e está esperando o atendimento --}}
  <div class="card mb-6">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <i class="ri-nurse-line ri-24px text-primary"></i>
        <h4 class="fw-semibold mb-0">Enfermagem</h4>
        <span class="badge bg-label-info">{{ $filaAgrupada->count() }}</span>
      </div>

      <span class="text-muted small">
        Semanas da mesma prescrição agrupadas — inicie juntas quando chamar o paciente
      </span>
    </div>

    <div class="card-body">
      <div class="table-responsive text-nowrap">
        <table id="tabela-enfermagem" class="table table-sm table-bordered">
          <thead class="table-light">
            <tr>
              <th class="text-center" style="width: 60px;"></th>
              <th>Paciente</th>
              <th style="width: 110px;">Prescrição</th>
              <th style="width: 190px;">Semanas</th>
              <th style="width: 150px;">Data prevista</th>
              <th style="width: 160px;">Chegada</th>
              <th style="width: 170px;">Situação</th>
              <th>Clínica</th>
              <th>Itens a aplicar</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($filaAgrupada as $semanas)
              @php
                $semana = $semanas->first();
                $prescricao = $semana->prescricao;
                $primeiraChegada = $semanas->whereNotNull('chegada_em')->sortBy('chegada_em')->first();
              @endphp
              <tr>
                <td class="text-center">
                  <div class="dropdown">
                    <button
                      type="button"
                      class="btn btn-sm btn-icon btn-text-secondary waves-effect"
                      data-bs-toggle="dropdown"
                      aria-haspopup="true"
                      aria-expanded="false"
                      title="Ações">
                      <i class="ri-more-2-fill"></i>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end">
                      <form
                        method="POST"
                        action="{{ route('prescricoes.enfermagem.iniciar-grupo', $prescricao) }}"
                        data-confirmar="Iniciar o atendimento das {{ $semanas->count() }} semana(s) desta prescrição? Você ficará responsável por todas.">
                        @csrf
                        <button type="submit" class="dropdown-item text-primary">
                          <i class="ri-play-circle-line me-2"></i>Iniciar {{ $semanas->count() }} semana(s)
                        </button>
                      </form>

                      <a class="dropdown-item" href="{{ route('prescricoes.show', $prescricao) }}">
                        <i class="ri-file-list-2-line me-2"></i>Acessar prescrição
                      </a>

                      <div class="dropdown-divider"></div>
                      @foreach ($semanas as $semanaDaFila)
                        <a class="dropdown-item" href="{{ route('prescricoes.semanas.show', [$prescricao, $semanaDaFila]) }}">
                          <i class="ri-arrow-right-circle-line me-2"></i>Semana {{ $semanaDaFila->numero }}
                        </a>
                        @if ($semanaDaFila->pode_voltar_para_agendada)
                          <form
                            method="POST"
                            action="{{ route('prescricoes.semanas.devolver', [$prescricao, $semanaDaFila]) }}"
                            data-confirmar="Devolver a semana {{ $semanaDaFila->numero }} para Agendada? A liberação sem pagamento será desfeita.">
                            @csrf
                            <button type="submit" class="dropdown-item text-warning">
                              <i class="ri-arrow-go-back-line me-2"></i>Devolver semana {{ $semanaDaFila->numero }}
                            </button>
                          </form>
                        @endif
                      @endforeach
                    </div>
                  </div>
                </td>
                <td>
                  {{ $prescricao->paciente?->nome ?? '—' }}

                  @if ($prescricao->paciente?->nascimento)
                    <div class="text-body-secondary small">
                      Nasc. {{ $prescricao->paciente->nascimento_formatado }}
                      @if ($prescricao->paciente->idade !== null)
                        · {{ $prescricao->paciente->idade }} anos
                      @endif
                    </div>
                  @endif

                  {{-- Observação cadastrada no paciente: precisa aparecer para a enfermagem --}}
                  @if ($prescricao->paciente?->observacao)
                    <div class="text-warning small text-wrap" style="max-width: 320px;">
                      <i class="ri-alert-line"></i> {{ $prescricao->paciente->observacao }}
                    </div>
                  @endif
                </td>
                <td>
                  <a href="{{ route('prescricoes.show', $prescricao) }}">
                    #{{ $prescricao->id }}
                  </a>
                </td>
                <td>
                  @foreach ($semanas as $semanaDaFila)
                    <div class="small fw-semibold">
                      {{ $semanaDaFila->numero }}/{{ $prescricao->quantidade_semanas }}
                      <span class="text-body-secondary fw-normal">· {{ $semanaDaFila->data_prevista_formatada ?? '—' }}</span>
                    </div>
                  @endforeach
                </td>
                <td data-order="{{ $semanas->first()->data_prevista?->format('Y-m-d') }}">
                  @foreach ($semanas as $semanaDaFila)
                    <div class="small">
                      {{ $semanaDaFila->data_prevista_formatada ?? '—' }}
                      @if ($semanaDaFila->foi_liberada)
                        <span class="text-warning" title="{{ $semanaDaFila->liberacao_descricao }}">(liberada)</span>
                      @endif
                    </div>
                  @endforeach
                </td>
                <td data-order="{{ $primeiraChegada?->chegada_em?->format('Y-m-d H:i') }}">
                  @if ($primeiraChegada?->chegada_em)
                    {{ $primeiraChegada->chegada_em_formatada }}
                    <div class="text-body-secondary small">{{ $semanas->count() }} semanas na fila</div>
                  @else
                    <span class="text-muted">—</span>
                  @endif
                </td>
                <td>
                  <span class="badge bg-label-info">{{ $semanas->count() }} na fila</span>
                </td>
                <td>{{ $prescricao->clinica?->nome ?? '—' }}</td>
                <td class="text-wrap">
                  @foreach ($semanas as $semanaDaFila)
                    <div class="mb-2">
                      <small class="fw-semibold">Semana {{ $semanaDaFila->numero }}</small>
                      @forelse ($semanaDaFila->itens as $item)
                        <div class="{{ $item->gera_aplicacao ? '' : 'text-muted' }}">
                          <span class="fw-semibold">{{ $item->quantidade_formatada }}</span>
                          × {{ $item->nome }}
                          @if (! $item->gera_aplicacao)
                            <span class="small">(sem aplicação)</span>
                          @endif
                        </div>
                      @empty
                        <div class="text-muted">Sem itens</div>
                      @endforelse
                    </div>
                  @endforeach
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
  </div>

  {{-- Atendimentos em andamento: só quem iniciou conduz --}}
  <div class="card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <i class="ri-heart-pulse-line ri-24px text-warning"></i>
        <h4 class="fw-semibold mb-0">Em atendimento</h4>
        <span class="badge bg-label-warning">{{ $atendimentosAgrupados->count() }}</span>
      </div>

      <span class="text-muted small">
        O atendimento só pode ser conduzido por quem o iniciou
      </span>
    </div>

    <div class="card-body">
      <div class="table-responsive text-nowrap">
        <table id="tabela-atendimento" class="table table-sm table-bordered">
          <thead class="table-light">
            <tr>
              <th class="text-center" style="width: 60px;"></th>
              <th>Paciente</th>
              <th style="width: 110px;">Prescrição</th>
              <th style="width: 190px;">Semanas</th>
              <th style="width: 180px;">Em atendimento desde</th>
              <th style="width: 180px;">Responsável</th>
              <th>Clínica</th>
              <th>Itens a aplicar</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($atendimentosAgrupados as $grupoAtendimentos)
              @php
                $atendimento = $grupoAtendimentos->first();
                $semana = $atendimento->semana;
                $meu = $atendimento->podeSerConduzidoPor(auth()->user());
                $prescricao = $semana->prescricao;
              @endphp

              <tr>
                <td class="text-center">
                  <div class="dropdown">
                    <button
                      type="button"
                      class="btn btn-sm btn-icon btn-text-secondary waves-effect"
                      data-bs-toggle="dropdown"
                      aria-haspopup="true"
                      aria-expanded="false"
                      title="Ações">
                      <i class="ri-more-2-fill"></i>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end">
                      @if ($meu)
                        <a
                          class="dropdown-item text-primary"
                          href="{{ route('prescricoes.enfermagem.aplicar-grupo', $prescricao) }}">
                          <i class="ri-syringe-line me-2"></i>Registrar {{ $grupoAtendimentos->count() }} semana(s)
                        </a>
                      @else
                        <span class="dropdown-item disabled" title="{{ $atendimento->bloqueio_de_outro_usuario }}">
                          <i class="ri-lock-line me-2"></i>Registrar aplicação
                        </span>
                      @endif

                      @foreach ($grupoAtendimentos as $atendimentoSemana)
                        <a class="dropdown-item" href="{{ route('prescricoes.semanas.show', [$prescricao, $atendimentoSemana->semana]) }}">
                          <i class="ri-eye-line me-2"></i>Visualizar semana {{ $atendimentoSemana->semana->numero }}
                        </a>
                        @if ($meu && $atendimentoSemana->semana->pode_voltar_para_agendada)
                          <form
                            method="POST"
                            action="{{ route('prescricoes.semanas.devolver', [$prescricao, $atendimentoSemana->semana]) }}"
                            data-confirmar="Devolver a semana {{ $atendimentoSemana->semana->numero }} para Agendada?">
                            @csrf
                            <button type="submit" class="dropdown-item text-warning">
                              <i class="ri-arrow-go-back-line me-2"></i>Devolver semana {{ $atendimentoSemana->semana->numero }}
                            </button>
                          </form>
                        @endif
                      @endforeach

                      <a class="dropdown-item" href="{{ route('prescricoes.show', $prescricao) }}">
                        <i class="ri-file-list-2-line me-2"></i>Acessar prescrição
                      </a>
                    </div>
                  </div>
                </td>
                <td>
                  {{ $prescricao->paciente?->nome ?? '—' }}

                  @if ($prescricao->paciente?->observacao)
                    <div class="text-warning small text-wrap" style="max-width: 320px;">
                      <i class="ri-alert-line"></i> {{ $prescricao->paciente->observacao }}
                    </div>
                  @endif
                </td>
                <td>
                  <a href="{{ route('prescricoes.show', $prescricao) }}">
                    #{{ $prescricao->id }}
                  </a>
                </td>
                <td>
                  @foreach ($grupoAtendimentos as $atendimentoSemana)
                    <div class="small fw-semibold">
                      Semana {{ $atendimentoSemana->semana->numero }}/{{ $prescricao->quantidade_semanas }}
                    </div>
                  @endforeach
                </td>
                <td data-order="{{ $atendimento->iniciado_em?->format('Y-m-d H:i') }}">
                  {{ $atendimento->iniciado_em_formatado }}
                  <div class="text-body-secondary small">{{ $grupoAtendimentos->count() }} semanas em atendimento</div>
                </td>
                <td>
                  {{ $atendimento->iniciadoPor?->nome ?? '—' }}

                  @if ($meu)
                    <span class="badge bg-label-primary ms-1">você</span>
                  @endif
                </td>
                <td>{{ $prescricao->clinica?->nome ?? '—' }}</td>
                <td class="text-wrap">
                  @foreach ($grupoAtendimentos as $atendimentoSemana)
                    <div class="mb-2">
                      <small class="fw-semibold">Semana {{ $atendimentoSemana->semana->numero }}</small>
                      @forelse ($atendimentoSemana->semana->itens as $item)
                        <div class="{{ $item->status === \App\Enums\StatusSemanaItem::Aplicado ? 'text-muted' : '' }}">
                          <span class="fw-semibold">{{ $item->quantidade_formatada }}</span>
                          × {{ $item->nome }}
                          @if ($item->status === \App\Enums\StatusSemanaItem::Aplicado)
                            <span class="badge bg-label-success">aplicado</span>
                          @endif
                        </div>
                      @empty
                        <div class="text-muted">Sem itens</div>
                      @endforelse
                    </div>
                  @endforeach
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
  </div>

  {{-- Quantitativo do dia: pacientes atendidos por usuário --}}
  <div class="card mt-6">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <i class="ri-user-star-line ri-24px text-info"></i>
        <h4 class="fw-semibold mb-0">Pacientes atendidos por usuário</h4>
        <span class="badge bg-label-info">{{ $pacientesPorUsuario->count() }}</span>
      </div>

      <span class="text-muted small">
        {{ now()->format('d/m/Y') }} — quantos pacientes cada usuário atendeu hoje
      </span>
    </div>

    <div class="card-body">
      <div class="table-responsive text-nowrap">
        <table id="tabela-aplicacoes-usuario" class="table table-sm table-bordered">
          <thead class="table-light">
            <tr>
              <th>Usuário</th>
              <th class="text-center" style="width: 130px;">Pacientes</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($pacientesPorUsuario as $linha)
              <tr>
                <td>{{ $linha['usuario'] }}</td>
                <td class="text-center fw-semibold">{{ $linha['pacientes'] }}</td>
              </tr>
            @endforeach
          </tbody>
          <tfoot>
            <tr>
              <th class="text-end">Total</th>
              <th class="text-center">{{ $totalPacientes }}</th>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
  </div>
@endsection

@push('styles')
  <link rel="stylesheet" href="{{ asset('template/assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}" />
@endpush

@push('scripts')
  <script src="{{ asset('template/assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
  <script>
    $(function () {
      const opcoes = {
        language: {
          search: 'Buscar:',
          lengthMenu: 'Mostrar _MENU_ registros',
          info: 'Mostrando _START_ a _END_ de _TOTAL_ registros',
          infoEmpty: 'Nenhum registro',
          infoFiltered: '(filtrado de _MAX_ no total)',
          zeroRecords: 'Nenhum registro encontrado',
          paginate: {
            first: 'Primeiro',
            last: 'Último',
            next: 'Próximo',
            previous: 'Anterior'
          }
        },
        order: [],
        columnDefs: [{
          targets: 0,
          orderable: false
        }],
        pageLength: 10
      };

      $('#tabela-enfermagem').DataTable(Object.assign({}, opcoes, {
        language: Object.assign({}, opcoes.language, {
          emptyTable: 'Nenhum paciente na fila de aplicação no momento.'
        })
      }));

      $('#tabela-atendimento').DataTable(Object.assign({}, opcoes, {
        language: Object.assign({}, opcoes.language, {
          emptyTable: 'Nenhum atendimento em andamento no momento.'
        })
      }));

      // Nesta tabela a 1ª coluna é o usuário, então ela PODE ser ordenada
      $('#tabela-aplicacoes-usuario').DataTable(Object.assign({}, opcoes, {
        columnDefs: [],
        language: Object.assign({}, opcoes.language, {
          emptyTable: 'Nenhum paciente atendido hoje.'
        })
      }));

      // A fila e os atendimentos mudam o tempo todo na recepção: recarrega a tela
      // a cada 30 segundos. A recarga é adiada quando a aba está em segundo plano,
      // quando há dropdown/modal aberto e enquanto o usuário está digitando
      // (busca das tabelas) — ela volta a ser tentada no ciclo seguinte.
      const INTERVALO_RECARGA = 30000;

      // O browser estrangula os timers da aba escondida, então marcamos quando ela
      // saiu de foco para saber se os dados ficaram velhos.
      let escondidaDesde = null;

      const podeRecarregar = () => {
        const digitando = document.activeElement
          && ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement.tagName);
        const aberto = document.querySelector('.dropdown-menu.show, .modal.show');

        return document.visibilityState === 'visible' && ! digitando && ! aberto;
      };

      setInterval(function () {
        if (podeRecarregar()) {
          window.location.reload();
        }
      }, INTERVALO_RECARGA);

      // Voltou para a aba: se ficou escondida mais tempo que o intervalo, a tela
      // está velha — recarrega na hora (troca rápida de aba não recarrega).
      document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
          escondidaDesde = Date.now();

          return;
        }

        const tempoEscondida = escondidaDesde ? Date.now() - escondidaDesde : 0;
        escondidaDesde = null;

        if (tempoEscondida >= INTERVALO_RECARGA && podeRecarregar()) {
          window.location.reload();
        }
      });
    });
  </script>

  @include('partials.crud-scripts')
@endpush
