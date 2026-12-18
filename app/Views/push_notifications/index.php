<?php
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$configured = !empty($settings);
?>
<link rel="stylesheet" href="<?= $e(url('assets/css/push_notifications/index.css?v=1')); ?>">

<nav aria-label="breadcrumb">
  <ol class="breadcrumb">
    <li class="breadcrumb-item"><a href="<?= $e(url('home')); ?>">Home</a></li>
    <li class="breadcrumb-item active" aria-current="page">Notificações push</li>
  </ol>
</nav>

<div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3 mb-4">
  <div>
    <p class="small fw-semibold text-primary text-uppercase mb-1">Comunicação</p>
    <h1 class="h3 fw-bold mb-1"><i class="bi bi-bell me-2" aria-hidden="true"></i>Notificações push</h1>
    <p class="text-body-secondary mb-0">Escolha os destinatários, escreva a mensagem e revise o público antes de enviar.</p>
  </div>
</div>

<?php if (!$ready): ?>
  <div class="alert alert-warning d-flex gap-2">
    <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
    <div>O módulo precisa da migração do banco central. Siga a instalação em <code>manager_main/docs/web-push.md</code>.</div>
  </div>
  <?php return; ?>
<?php endif; ?>

<div id="pushAdmin" class="push-page" data-api="<?= $e(url('push_notification/')); ?>" data-csrf="<?= $e($csrf); ?>">
  <div id="pushFeedback" class="alert d-none" role="status" aria-live="polite"></div>

  <details class="card push-setup mb-4" <?= $configured ? '' : 'open'; ?>>
    <summary class="card-header">
      <i class="bi bi-gear" aria-hidden="true"></i>
      <span class="fw-semibold">Configuração do serviço</span>
      <?php if ($configured): ?>
        <span class="badge text-bg-success"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Configurado</span>
      <?php else: ?>
        <span class="badge text-bg-warning"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>Pendente</span>
      <?php endif; ?>
      <i class="bi bi-chevron-down push-setup-chevron" aria-hidden="true"></i>
    </summary>
    <form id="pushSetup" class="card-body">
      <div class="row g-3">
        <div class="col-12 col-md-5">
          <label class="form-label" for="pushEmail">E-mail de contato técnico</label>
          <div class="input-group">
            <span class="input-group-text"><i class="bi bi-envelope" aria-hidden="true"></i></span>
            <input type="email" id="pushEmail" name="email" class="form-control" required maxlength="240" aria-describedby="pushEmailHelp"
                   value="<?= $e(preg_replace('/^mailto:/', '', (string) ($settings['subject'] ?? ''))); ?>">
          </div>
          <div id="pushEmailHelp" class="form-text">Informado ao serviço de push para contato em caso de problemas.</div>
        </div>
        <div class="col-12 col-md-7">
          <label class="form-label" for="pushManagerUrl">Endereço do Manager dos tenants</label>
          <div class="input-group">
            <span class="input-group-text"><i class="bi bi-globe" aria-hidden="true"></i></span>
            <input type="url" id="pushManagerUrl" name="manager_url" class="form-control" required aria-describedby="pushManagerUrlHelp"
                   value="<?= $e($settings['manager_url'] ?? str_replace('/manager_main/public/', '/manager/public/', BASE_URL)); ?>">
          </div>
          <div id="pushManagerUrlHelp" class="form-text">Use o mesmo endereço acessado pelos destinatários. Em desenvolvimento: <code>http://localhost/manager/public/</code></div>
        </div>
      </div>
      <div class="push-form-actions">
        <span class="small text-body-secondary"><i class="bi bi-key me-1" aria-hidden="true"></i>As chaves existentes são preservadas.</span>
        <button class="btn btn-outline-primary" type="submit"><i class="bi bi-check-lg me-1" aria-hidden="true"></i>Salvar configuração</button>
      </div>
    </form>
  </details>

  <div class="row g-4">
    <section class="col-12" aria-labelledby="pushAudienceTitle">
      <div class="card">
        <div class="card-header d-flex align-items-center gap-2">
          <span class="push-step" aria-hidden="true">1</span>
          <h2 id="pushAudienceTitle" class="h5 mb-0">Destinatários</h2>
        </div>
        <div class="card-body">
          <form id="pushFilters" role="search" aria-label="Filtros de destinatários">
            <h3 class="push-subtitle">Filtros</h3>
            <div class="row g-3">
              <div class="col-12 col-md-8">
                <label for="pushSearch" class="form-label">Buscar</label>
                <div class="input-group">
                  <span class="input-group-text"><i class="bi bi-search" aria-hidden="true"></i></span>
                  <input id="pushSearch" class="form-control" type="search" name="search" maxlength="150" placeholder="Nome, documento, usuário ou e-mail">
                </div>
              </div>
              <div class="col-12 col-md-4">
                <label for="pushDatabase" class="form-label">Número do tenant</label>
                <input id="pushDatabase" class="form-control" name="database_number" maxlength="10" inputmode="numeric" placeholder="0001">
              </div>

              <div class="col-12 col-sm-6 col-lg-3">
                <label for="pushStatus" class="form-label">Status do tenant</label>
                <select id="pushStatus" class="form-select" name="status">
                  <option value="active">Ativo</option>
                  <option value="all">Todos</option>
                  <option value="pending">Pendente</option>
                  <option value="suspended">Suspenso</option>
                </select>
              </div>
              <div class="col-12 col-sm-6 col-lg-3">
                <label for="pushRole" class="form-label">Função no tenant</label>
                <select id="pushRole" class="form-select" name="role">
                  <option value="">Todas</option>
                  <option value="owner">Proprietário</option>
                  <option value="admin">Administrador</option>
                  <option value="user">Usuário</option>
                </select>
              </div>
              <div class="col-12 col-sm-6 col-lg-3">
                <label for="pushUserType" class="form-label">Perfil do usuário</label>
                <select id="pushUserType" class="form-select" name="user_type">
                  <option value="">Todos</option>
                  <option value="admin">Administrador</option>
                  <option value="user">Usuário</option>
                  <option value="root">Root</option>
                </select>
              </div>
              <div class="col-12 col-sm-6 col-lg-3">
                <label for="pushSubscribed" class="form-label">Inscrição para push</label>
                <select id="pushSubscribed" class="form-select" name="subscribed">
                  <option value="">Todos</option>
                  <option value="yes">Com inscrição ativa</option>
                  <option value="no">Sem inscrição ativa</option>
                </select>
              </div>

              <div class="col-12 col-md-8">
                <label for="pushFrom" class="form-label">Tenant cadastrado entre</label>
                <div class="input-group">
                  <input id="pushFrom" class="form-control" type="date" name="created_from">
                  <span class="input-group-text">e</span>
                  <input id="pushTo" class="form-control" type="date" name="created_to" aria-label="Tenant cadastrado até">
                </div>
              </div>
              <div class="col-12 col-md-4 d-flex align-items-end justify-content-md-end gap-2">
                <button class="btn btn-outline-secondary" id="pushClearFilters" type="button"><i class="bi bi-x-lg me-1" aria-hidden="true"></i>Limpar</button>
                <button class="btn btn-outline-primary" type="submit"><i class="bi bi-search me-1" aria-hidden="true"></i>Buscar</button>
              </div>
            </div>
          </form>

          <div class="push-divider">
            <h3 class="push-subtitle">Quem recebe</h3>
            <div class="row g-3 align-items-end mb-3">
              <div class="col-12 col-md-6">
                <label for="pushMode" class="form-label">Público da mensagem</label>
                <select id="pushMode" class="form-select">
                  <option value="all">Todos os tenants filtrados</option>
                  <option value="selected">Somente os tenants marcados</option>
                </select>
              </div>
              <div class="col-12 col-md-6 d-flex flex-wrap align-items-center justify-content-md-end gap-2">
                <span id="pushSelectedCount" class="badge rounded-pill text-bg-secondary">0 marcados</span>
                <div class="btn-group btn-group-sm" role="group" aria-label="Seleção de tenants">
                  <button id="pushSelectPage" type="button" class="btn btn-outline-secondary"><i class="bi bi-check2-all me-1" aria-hidden="true"></i>Marcar página</button>
                  <button id="pushClearSelection" type="button" class="btn btn-outline-secondary"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Limpar seleção</button>
                </div>
              </div>
            </div>
          </div>

          <div class="table-responsive push-table-wrap">
            <table class="table table-sm table-hover align-middle mb-0 push-tenants-table">
              <thead>
                <tr>
                  <th scope="col"><span class="visually-hidden">Selecionar</span><i class="bi bi-check2-square" aria-hidden="true"></i></th>
                  <th scope="col">Tenant</th>
                  <th scope="col">Status</th>
                  <th scope="col" class="text-end">Usuários</th>
                  <th scope="col" class="text-end">Aparelhos</th>
                </tr>
              </thead>
              <tbody id="pushTenants">
                <tr><td colspan="5" class="text-body-secondary">Carregando…</td></tr>
              </tbody>
            </table>
          </div>
          <div class="d-flex justify-content-between align-items-center gap-2 mt-2">
            <button class="btn btn-sm btn-outline-secondary" id="pushPrev" type="button"><i class="bi bi-chevron-left" aria-hidden="true"></i> Anterior</button>
            <span id="pushPages" class="small text-body-secondary"></span>
            <button class="btn btn-sm btn-outline-secondary" id="pushNext" type="button">Próxima <i class="bi bi-chevron-right" aria-hidden="true"></i></button>
          </div>

          <div class="alert alert-info d-flex gap-2 align-items-start mt-3 mb-2">
            <i class="bi bi-people-fill" aria-hidden="true"></i>
            <div id="pushAudienceSummary" class="fw-semibold" aria-live="polite">Calculando público…</div>
          </div>
          <ul class="push-notes small text-body-secondary mb-0">
            <li>Os filtros são combinados entre si.</li>
            <li>Recebem push apenas usuários ativos, com acesso a um tenant ativo e inscrição no aparelho.</li>
            <li>Tenants sem usuários ativos ou sem aparelhos também aparecem na consulta.</li>
            <li>O público é fixado ao colocar na fila; inscrições posteriores não entram neste envio.</li>
          </ul>
        </div>
      </div>
    </section>

    <section class="col-12" aria-labelledby="pushComposeTitle">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center gap-2">
          <div class="d-flex align-items-center gap-2">
            <span class="push-step" aria-hidden="true">2</span>
            <h2 id="pushComposeTitle" class="h5 mb-0">Mensagem</h2>
          </div>
          <button id="pushNew" class="btn btn-sm btn-outline-secondary" type="button"><i class="bi bi-file-earmark-plus me-1" aria-hidden="true"></i>Novo rascunho</button>
        </div>
        <form id="pushCompose" class="card-body">
          <input type="hidden" name="id" value="">

          <div class="mb-3">
            <div class="d-flex justify-content-between align-items-baseline">
              <label for="pushTitle" class="form-label">Título</label>
              <span id="pushTitleCount" class="push-counter">0/100</span>
            </div>
            <input id="pushTitle" name="title" class="form-control" required maxlength="100" aria-describedby="pushTitleCount">
          </div>
          <div class="mb-3">
            <div class="d-flex justify-content-between align-items-baseline">
              <label for="pushBody" class="form-label">Mensagem</label>
              <span id="pushBodyCount" class="push-counter">0/600</span>
            </div>
            <textarea id="pushBody" name="body" class="form-control" rows="4" maxlength="600" required aria-describedby="pushBodyCount"></textarea>
          </div>

          <div class="mb-4">
            <span class="form-label d-block">Prévia</span>
            <div class="push-preview" role="group" aria-label="Prévia da notificação">
              <span class="push-preview-icon" aria-hidden="true"><i class="bi bi-bell-fill"></i></span>
              <div class="push-preview-content">
                <div class="push-preview-app">Manager · agora</div>
                <strong id="pushPreviewTitle" class="d-block text-break">Título da notificação</strong>
                <div id="pushPreviewBody" class="push-preview-text">Sua mensagem aparecerá aqui.</div>
              </div>
            </div>
          </div>

          <h3 class="push-subtitle">Opções</h3>
          <div class="mb-3">
            <label for="pushTarget" class="form-label">Página ao clicar <span class="text-body-secondary fw-normal">(opcional)</span></label>
            <div class="input-group">
              <span class="input-group-text">/</span>
              <input id="pushTarget" name="target_path" class="form-control" maxlength="500" placeholder="home" aria-describedby="pushTargetHelp">
            </div>
            <div id="pushTargetHelp" class="form-text">Rota interna do Manager, sem domínio e sem barra inicial.</div>
          </div>
          <div class="mb-3">
            <label for="pushSchedule" class="form-label">Agendar para <span class="text-body-secondary fw-normal">(opcional)</span></label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-calendar-event" aria-hidden="true"></i></span>
              <input id="pushSchedule" name="scheduled_at" type="datetime-local" class="form-control" aria-describedby="pushScheduleHelp">
            </div>
            <div id="pushScheduleHelp" class="form-text">Horário de Brasília. Deixe vazio para enviar assim que a fila processar.</div>
          </div>

          <div class="push-form-actions">
            <span id="pushDraftLabel" class="badge rounded-pill text-bg-light border">Novo rascunho</span>
            <div class="d-flex flex-wrap gap-2">
              <button class="btn btn-outline-primary" type="submit"><i class="bi bi-save me-1" aria-hidden="true"></i>Salvar rascunho</button>
              <button id="pushReview" class="btn btn-primary" type="button"><i class="bi bi-send me-1" aria-hidden="true"></i>Revisar envio</button>
            </div>
          </div>
        </form>
      </div>
    </section>
  </div>

  <section class="card mt-4" aria-labelledby="pushHistoryTitle">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <h2 id="pushHistoryTitle" class="h5 mb-0"><i class="bi bi-clock-history me-2" aria-hidden="true"></i>Histórico de mensagens</h2>
      <button type="button" class="btn btn-sm btn-outline-secondary" id="pushRefresh"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Atualizar</button>
    </div>
    <div class="card-body">
      <p class="small text-body-secondary">“Aceitos” indica aceite pelo serviço de push. Cliques são registrados ao abrir a página com a conta e o tenant destinatários. Cancelar interrompe os envios pendentes; envios já em andamento podem ser concluídos.</p>
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle push-history-table">
          <thead>
            <tr>
              <th scope="col">Mensagem</th>
              <th scope="col">Status</th>
              <th scope="col">Agendado (Brasília)</th>
              <th scope="col" class="text-end">Aceitos / total</th>
              <th scope="col" class="text-end">Pendentes</th>
              <th scope="col" class="text-end">Falhas</th>
              <th scope="col" class="text-end">Ignorados</th>
              <th scope="col" class="text-end">Cliques</th>
              <th scope="col">Ações</th>
            </tr>
          </thead>
          <tbody id="pushHistory"></tbody>
        </table>
      </div>
      <div class="d-flex justify-content-between align-items-center gap-2">
        <button type="button" id="pushHistoryPrev" class="btn btn-sm btn-outline-secondary"><i class="bi bi-chevron-left" aria-hidden="true"></i> Anterior</button>
        <span id="pushHistoryPage" class="small text-body-secondary"></span>
        <button type="button" id="pushHistoryNext" class="btn btn-sm btn-outline-secondary">Próxima <i class="bi bi-chevron-right" aria-hidden="true"></i></button>
      </div>
    </div>
  </section>

  <div class="modal fade" id="pushReviewModal" tabindex="-1" aria-labelledby="pushReviewTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <h2 id="pushReviewTitle" class="modal-title h5"><i class="bi bi-send-check me-2" aria-hidden="true"></i>Confirmar envio</h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
        </div>
        <div class="modal-body">
          <p id="pushReviewText"></p>
          <div class="push-preview">
            <span class="push-preview-icon" aria-hidden="true"><i class="bi bi-bell-fill"></i></span>
            <strong id="pushReviewMessage" class="text-break align-self-center"></strong>
          </div>
          <p class="small text-body-secondary mt-3 mb-0">O envio utiliza as inscrições elegíveis no momento da confirmação. As configurações do aparelho podem impedir a exibição.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Voltar</button>
          <button id="pushConfirm" type="button" class="btn btn-primary"><i class="bi bi-send me-1" aria-hidden="true"></i>Confirmar e colocar na fila</button>
        </div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="pushDetailModal" tabindex="-1" aria-labelledby="pushDetailTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <h2 class="modal-title h5" id="pushDetailTitle">Detalhes do envio</h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
        </div>
        <div id="pushDetailBody" class="modal-body"></div>
      </div>
    </div>
  </div>
</div>
<script src="<?= $e(url('assets/js/push_notifications/admin.js?v=2')); ?>" defer></script>
