<?php $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); ?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div><h1 class="h3 mb-1"><i class="bi bi-bell me-2"></i>Notificações push</h1><p class="text-body-secondary mb-0">Prepare mensagens e confira o público antes de enviar.</p></div>
</div>
<?php if (!$ready): ?>
<div class="alert alert-warning">O módulo precisa da migração do banco central. Siga a instalação em <code>manager_main/docs/web-push.md</code>.</div>
<?php return; endif; ?>
<div id="pushAdmin" data-api="<?= $e(url('push_notification/')); ?>" data-csrf="<?= $e($csrf); ?>">
  <div id="pushFeedback" class="alert d-none" role="status" aria-live="polite"></div>
  <details class="card mb-3" <?= !$settings ? 'open' : ''; ?>>
    <summary class="card-header">Configuração do serviço <?= $settings ? '· configurado' : '· pendente'; ?></summary>
    <form id="pushSetup" class="card-body row g-3">
      <div class="col-md-5"><label class="form-label" for="pushEmail">E-mail de contato técnico</label><input type="email" id="pushEmail" name="email" class="form-control" required maxlength="240" value="<?= $e(preg_replace('/^mailto:/','',(string)($settings['subject'] ?? ''))); ?>"></div>
      <div class="col-md-7"><label class="form-label" for="pushManagerUrl">Endereço do Manager dos tenants</label><input type="url" id="pushManagerUrl" name="manager_url" class="form-control" required value="<?= $e($settings['manager_url'] ?? str_replace('/manager_main/public/','/manager/public/',BASE_URL)); ?>"><div class="form-text">Use o mesmo endereço acessado pelos destinatários. Em desenvolvimento: http://localhost/manager/public/</div></div>
      <div><button class="btn btn-outline-primary" type="submit">Salvar configuração</button><span class="small text-body-secondary ms-2">As chaves existentes são preservadas.</span></div>
    </form>
  </details>
  <div class="row g-3">
    <section class="col-xl-7" aria-labelledby="pushAudienceTitle"><div class="card h-100">
      <div class="card-header"><h2 id="pushAudienceTitle" class="h5 mb-0">1. Destinatários</h2></div>
      <div class="card-body">
        <form id="pushFilters" class="row g-2 mb-3">
          <div class="col-md-8"><label for="pushSearch" class="form-label">Nome, documento, usuário ou e-mail</label><input id="pushSearch" class="form-control" name="search" maxlength="150"></div>
          <div class="col-md-4"><label for="pushDatabase" class="form-label">Número do tenant</label><input id="pushDatabase" class="form-control" name="database_number" maxlength="10" placeholder="0001"></div>
          <div class="col-md-4"><label for="pushStatus" class="form-label">Status do tenant</label><select id="pushStatus" class="form-select" name="status"><option value="active">Ativo</option><option value="all">Todos</option><option value="pending">Pendente</option><option value="suspended">Suspenso</option></select></div>
          <div class="col-md-4"><label for="pushRole" class="form-label">Função no tenant</label><select id="pushRole" class="form-select" name="role"><option value="">Todas</option><option value="owner">Proprietário</option><option value="admin">Administrador</option><option value="user">Usuário</option></select></div>
          <div class="col-md-4"><label for="pushUserType" class="form-label">Perfil do usuário</label><select id="pushUserType" class="form-select" name="user_type"><option value="">Todos</option><option value="admin">Administrador</option><option value="user">Usuário</option><option value="root">Root</option></select></div>
          <div class="col-md-4"><label for="pushSubscribed" class="form-label">Inscrição para push</label><select id="pushSubscribed" class="form-select" name="subscribed"><option value="">Todos</option><option value="yes">Com inscrição ativa</option><option value="no">Sem inscrição ativa</option></select></div>
          <div class="col-md-4"><label for="pushFrom" class="form-label">Tenant cadastrado de</label><input id="pushFrom" class="form-control" type="date" name="created_from"></div>
          <div class="col-md-4"><label for="pushTo" class="form-label">Até</label><input id="pushTo" class="form-control" type="date" name="created_to"></div>
          <div class="d-flex flex-wrap gap-2"><button class="btn btn-outline-primary" type="submit">Buscar destinatários</button><button class="btn btn-outline-secondary" id="pushClearFilters" type="button">Limpar filtros</button></div>
        </form>
        <label for="pushMode" class="form-label">Público da mensagem</label>
        <select id="pushMode" class="form-select mb-2"><option value="all">Todos os tenants encontrados pelos filtros</option><option value="selected">Somente os tenants marcados, dentro dos filtros</option></select>
        <div class="d-flex gap-2 flex-wrap mb-2"><button id="pushSelectPage" type="button" class="btn btn-sm btn-outline-secondary">Marcar esta página</button><button id="pushClearSelection" type="button" class="btn btn-sm btn-outline-secondary">Limpar seleção</button><span id="pushSelectedCount" class="small align-self-center">0 marcados</span></div>
        <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th scope="col">Selecionar</th><th scope="col">Tenant</th><th scope="col">Status</th><th scope="col">Usuários</th><th scope="col">Aparelhos</th></tr></thead><tbody id="pushTenants"><tr><td colspan="5">Carregando…</td></tr></tbody></table></div>
        <div class="d-flex justify-content-between align-items-center"><button class="btn btn-sm btn-outline-secondary" id="pushPrev" type="button">Anterior</button><span id="pushPages" class="small"></span><button class="btn btn-sm btn-outline-secondary" id="pushNext" type="button">Próxima</button></div>
        <div class="alert alert-info mt-3 mb-1" id="pushAudienceSummary" aria-live="polite">Calculando público…</div>
        <p class="form-text mb-0">Os filtros são combinados. Somente usuários ativos, com acesso ao tenant ativo e inscrição neste aparelho, recebem push. Tenants sem usuários ativos ou sem aparelhos também podem ser consultados. O público é fixado ao colocar na fila; novas inscrições posteriores não entram neste envio.</p>
      </div>
    </div></section>
    <section class="col-xl-5" aria-labelledby="pushComposeTitle"><div class="card">
      <div class="card-header d-flex justify-content-between align-items-center"><h2 id="pushComposeTitle" class="h5 mb-0">2. Mensagem</h2><button id="pushNew" class="btn btn-sm btn-outline-secondary" type="button">Novo rascunho</button></div>
      <form id="pushCompose" class="card-body">
        <input type="hidden" name="id" value="">
        <div class="mb-3"><label for="pushTitle" class="form-label">Título</label><input id="pushTitle" name="title" class="form-control" required maxlength="100"></div>
        <div class="mb-3"><label for="pushBody" class="form-label">Mensagem</label><textarea id="pushBody" name="body" class="form-control" rows="5" maxlength="600" required></textarea></div>
        <div class="mb-3"><label for="pushTarget" class="form-label">Página ao clicar (opcional)</label><input id="pushTarget" name="target_path" class="form-control" maxlength="500" placeholder="home"><div class="form-text">Rota interna do Manager, sem domínio e sem barra inicial.</div></div>
        <div class="border rounded p-3 mb-3 bg-body-tertiary" aria-label="Prévia da notificação"><div class="small text-body-secondary">Manager</div><strong id="pushPreviewTitle">Título da notificação</strong><div id="pushPreviewBody" class="text-break" style="white-space:pre-wrap">Sua mensagem aparecerá aqui.</div></div>
        <div class="mb-3"><label for="pushSchedule" class="form-label">Agendar para (opcional)</label><input id="pushSchedule" name="scheduled_at" type="datetime-local" class="form-control"><div class="form-text">Horário de Brasília. Deixe vazio para enviar assim que a fila processar.</div></div>
        <div class="d-flex flex-wrap gap-2"><button class="btn btn-outline-primary" type="submit">Salvar rascunho</button><button id="pushReview" class="btn btn-primary" type="button">Revisar envio</button></div>
        <p id="pushDraftLabel" class="small text-body-secondary mt-2 mb-0">Novo rascunho</p>
      </form>
    </div></section>
  </div>
  <section class="card mt-3" aria-labelledby="pushHistoryTitle"><div class="card-header d-flex flex-wrap justify-content-between gap-2"><h2 id="pushHistoryTitle" class="h5 mb-0">Histórico de mensagens</h2><button type="button" class="btn btn-sm btn-outline-secondary" id="pushRefresh">Atualizar</button></div><div class="card-body">
    <p class="small text-body-secondary">“Aceitos” indica aceite pelo serviço de push. Cliques são registrados ao abrir a página com a conta e o tenant destinatários. Cancelar interrompe os envios pendentes; envios já em andamento podem ser concluídos.</p>
    <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th scope="col">Mensagem</th><th scope="col">Status</th><th scope="col">Agendado (Brasília)</th><th scope="col">Aceitos / total</th><th scope="col">Pendentes</th><th scope="col">Falhas</th><th scope="col">Ignorados</th><th scope="col">Cliques</th><th scope="col">Ações</th></tr></thead><tbody id="pushHistory"></tbody></table></div>
    <div class="d-flex justify-content-between"><button type="button" id="pushHistoryPrev" class="btn btn-sm btn-outline-secondary">Anterior</button><span id="pushHistoryPage" class="small"></span><button type="button" id="pushHistoryNext" class="btn btn-sm btn-outline-secondary">Próxima</button></div>
  </div></section>
  <div class="modal fade" id="pushReviewModal" tabindex="-1" aria-labelledby="pushReviewTitle" aria-hidden="true"><div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h2 id="pushReviewTitle" class="modal-title h5">Confirmar envio</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div><div class="modal-body"><p id="pushReviewText"></p><strong id="pushReviewMessage"></strong><p class="small text-body-secondary mt-3">O envio utiliza as inscrições elegíveis no momento da confirmação. As configurações do aparelho podem impedir a exibição.</p></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Voltar</button><button id="pushConfirm" type="button" class="btn btn-primary">Confirmar e colocar na fila</button></div></div></div></div>
  <div class="modal fade" id="pushDetailModal" tabindex="-1" aria-labelledby="pushDetailTitle" aria-hidden="true"><div class="modal-dialog modal-xl"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5" id="pushDetailTitle">Detalhes do envio</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div><div id="pushDetailBody" class="modal-body"></div></div></div></div>
</div>
<script src="<?= $e(url('assets/js/push_notifications/admin.js?v=1')); ?>" defer></script>
