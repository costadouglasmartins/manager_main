(() => {
  'use strict';
  const root = document.getElementById('pushAdmin');
  if (!root) return;
  const byId = id => document.getElementById(id);
  const filterForm = byId('pushFilters'), compose = byId('pushCompose');
  const selected = new Set();
  let page = 1, pages = 1, rows = [], historyPage = 1, audienceSequence = 0, busy = false, reviewId = null;
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
  const labels = { active: 'Ativo', suspended: 'Suspenso', pending: 'Pendente', draft: 'Rascunho', queued: 'Na fila', completed: 'Concluído', cancelled: 'Cancelado', sending: 'Processando', accepted: 'Aceito', failed: 'Falha', skipped: 'Ignorado' };
  function feedback(message, error = false) {
    const box = byId('pushFeedback'); box.textContent = message; box.className = `alert ${error ? 'alert-danger' : 'alert-success'}`;
    if (error) box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
  async function request(path, data) {
    const options = { headers: { Accept: 'application/json' } };
    if (data) { options.method = 'POST'; options.headers['Content-Type'] = 'application/json'; options.headers['X-CSRF-Token'] = root.dataset.csrf; options.body = JSON.stringify(data); }
    const response = await fetch(root.dataset.api + path, options);
    let result;
    try { result = await response.json(); } catch (_) { throw new Error('Resposta inválida. Recarregue a página e confira sua sessão.'); }
    if (!response.ok) throw new Error(result.message || 'Não foi possível concluir.');
    return result;
  }
  function filters() {
    return { ...Object.fromEntries(new FormData(filterForm)), mode: byId('pushMode').value, tenant_ids: [...selected] };
  }
  async function loadAudience() {
    const sequence = ++audienceSequence;
    byId('pushAudienceSummary').textContent = 'Calculando público…';
    const current = filters();
    try {
      const list = await request('audience', { ...current, mode: 'all', tenant_ids: [], page });
      const target = current.mode === 'selected' ? await request('audience', current) : list;
      if (sequence !== audienceSequence) return;
      page = list.page; pages = list.pages; rows = list.tenants;
      byId('pushTenants').innerHTML = rows.length ? rows.map(row => `<tr><td><input class="form-check-input" type="checkbox" data-tenant="${Number(row.id)}" aria-label="Selecionar tenant ${escape(row.database_number)}" ${selected.has(Number(row.id)) ? 'checked' : ''}></td><td><strong>${escape(row.database_number)}</strong><div class="small text-body-secondary">${escape(row.name || `Tenant #${row.id}`)}</div></td><td>${escape(labels[row.status] || row.status)}</td><td>${Number(row.users)}</td><td>${Number(row.devices)}</td></tr>`).join('') : '<tr><td colspan="5" class="text-body-secondary">Nenhum tenant encontrado com estes filtros.</td></tr>';
      byId('pushPages').textContent = `${page} de ${pages} · ${list.totals.tenants} tenants`;
      byId('pushPrev').disabled = page <= 1; byId('pushNext').disabled = page >= pages;
      byId('pushSelectedCount').textContent = `${selected.size} marcados`;
      byId('pushAudienceSummary').textContent = `${target.totals.tenants} tenant(s), ${target.totals.users} usuário(s) ativo(s), ${target.totals.devices} aparelho(s) elegível(is).`;
    } catch (error) { if (sequence === audienceSequence) { byId('pushAudienceSummary').textContent = 'Não foi possível calcular o público.'; feedback(error.message, true); } }
  }
  async function loadHistory() {
    try {
      const data = await request(`history?page=${historyPage}`);
      byId('pushHistory').innerHTML = data.campaigns.length ? data.campaigns.map(item => `<tr><td>${escape(item.title)}<div class="small text-body-secondary">#${Number(item.id)}</div></td><td>${escape(labels[item.status] || item.status)}</td><td>${escape(item.scheduled_at || '—')}</td><td>${Number(item.accepted)} / ${Number(item.total)}</td><td>${Number(item.pending)}</td><td>${Number(item.failed)}</td><td>${Number(item.skipped)}</td><td>${Number(item.clicks)}</td><td><div class="d-flex gap-1"><button type="button" class="btn btn-sm btn-outline-secondary" data-detail="${Number(item.id)}">Detalhes</button>${item.status === 'draft' ? `<button type="button" class="btn btn-sm btn-outline-primary" data-edit="${Number(item.id)}">Editar</button>` : ''}${['draft', 'queued'].includes(item.status) ? `<button type="button" class="btn btn-sm btn-outline-danger" data-cancel="${Number(item.id)}">Cancelar</button>` : ''}</div></td></tr>`).join('') : '<tr><td colspan="9" class="text-body-secondary">Nenhuma mensagem cadastrada.</td></tr>';
      byId('pushHistoryPage').textContent = `Página ${historyPage}`;
      byId('pushHistoryPrev').disabled = historyPage <= 1; byId('pushHistoryNext').disabled = data.campaigns.length < 30;
    } catch (error) { feedback(error.message, true); }
  }
  async function mutation(work) {
    if (busy) return;
    busy = true; root.setAttribute('aria-busy', 'true');
    const buttons = [...root.querySelectorAll('button[type="submit"],#pushReview,#pushConfirm')];
    buttons.forEach(button => { button.disabled = true; });
    try { await work(); } catch (error) { feedback(error.message, true); }
    finally { busy = false; root.removeAttribute('aria-busy'); buttons.forEach(button => { button.disabled = false; }); }
  }
  function previewMessage() {
    byId('pushPreviewTitle').textContent = compose.elements.title.value || 'Título da notificação';
    byId('pushPreviewBody').textContent = compose.elements.body.value || 'Sua mensagem aparecerá aqui.';
    [['pushTitleCount', compose.elements.title], ['pushBodyCount', compose.elements.body]].forEach(([id, field]) => {
      const counter = byId(id); if (!counter) return;
      counter.textContent = `${field.value.length}/${field.maxLength}`;
      counter.classList.toggle('is-near-limit', field.value.length >= field.maxLength * 0.9);
    });
  }
  async function save() {
    const data = Object.fromEntries(new FormData(compose));
    const result = await request('mutate', { ...data, action: 'save', filters: filters() });
    compose.elements.id.value = result.id;
    byId('pushDraftLabel').textContent = `Rascunho #${result.id}`;
    return result;
  }
  filterForm.addEventListener('submit', event => { event.preventDefault(); page = 1; loadAudience(); });
  let debounce;
  filterForm.addEventListener('input', () => { clearTimeout(debounce); debounce = setTimeout(() => { page = 1; loadAudience(); }, 400); });
  byId('pushClearFilters').addEventListener('click', () => { filterForm.reset(); page = 1; loadAudience(); });
  byId('pushMode').addEventListener('change', loadAudience);
  byId('pushTenants').addEventListener('change', event => {
    const id = Number(event.target.dataset.tenant); if (!id) return;
    if (event.target.checked) selected.add(id); else selected.delete(id);
    byId('pushMode').value = 'selected'; loadAudience();
  });
  byId('pushSelectPage').addEventListener('click', () => { rows.forEach(row => selected.add(Number(row.id))); byId('pushMode').value = 'selected'; loadAudience(); });
  byId('pushClearSelection').addEventListener('click', () => { selected.clear(); loadAudience(); });
  byId('pushPrev').addEventListener('click', () => { page = Math.max(1, page - 1); loadAudience(); });
  byId('pushNext').addEventListener('click', () => { page = Math.min(pages, page + 1); loadAudience(); });
  compose.addEventListener('input', previewMessage);
  compose.addEventListener('submit', event => { event.preventDefault(); if (compose.reportValidity()) mutation(async () => { const result = await save(); feedback(result.message); await loadHistory(); }); });
  byId('pushNew').addEventListener('click', () => { if (busy) return; compose.reset(); compose.elements.id.value = ''; byId('pushDraftLabel').textContent = 'Novo rascunho'; previewMessage(); byId('pushTitle').focus(); });
  byId('pushSetup').addEventListener('submit', event => { event.preventDefault(); mutation(async () => { const data = Object.fromEntries(new FormData(event.target)); const result = await request('mutate', { ...data, action: 'configure' }); feedback(result.message); }); });
  byId('pushReview').addEventListener('click', () => {
    if (!compose.reportValidity()) return;
    mutation(async () => {
      const audience = await request('audience', filters());
      if (!audience.totals.devices) throw new Error('Nenhum aparelho elegível. Ative as notificações no Manager de um tenant ativo.');
      const saved = await save(); reviewId = saved.id;
      byId('pushReviewText').textContent = `${audience.totals.devices} aparelho(s) em ${audience.totals.tenants} tenant(s). ${compose.elements.scheduled_at.value ? `Agendado para ${compose.elements.scheduled_at.value.replace('T', ' ')} (Brasília).` : 'Processar assim que possível.'}`;
      byId('pushReviewMessage').textContent = compose.elements.title.value;
      bootstrap.Modal.getOrCreateInstance(byId('pushReviewModal')).show(); await loadHistory();
    });
  });
  byId('pushConfirm').addEventListener('click', () => mutation(async () => {
    const result = await request('mutate', { action: 'queue', id: reviewId, scheduled_at: compose.elements.scheduled_at.value });
    bootstrap.Modal.getInstance(byId('pushReviewModal')).hide(); feedback(result.message);
    compose.reset(); compose.elements.id.value = ''; byId('pushDraftLabel').textContent = 'Novo rascunho'; previewMessage(); await loadHistory();
  }));
  byId('pushHistory').addEventListener('click', event => {
    const button = event.target.closest('button'); if (!button || busy) return;
    if (button.dataset.cancel) {
      if (confirm('Cancelar esta campanha e os envios pendentes?')) mutation(async () => { const result = await request('mutate', { action: 'cancel', id: button.dataset.cancel }); feedback(result.message); await loadHistory(); });
      return;
    }
    const id = button.dataset.edit || button.dataset.detail; if (!id) return;
    mutation(async () => {
      const data = await request(`detail/${id}`), campaign = data.campaign;
      if (button.dataset.edit) {
        if (campaign.status !== 'draft') throw new Error('Apenas rascunhos podem ser editados.');
        ['id', 'title', 'body', 'target_path'].forEach(key => { compose.elements[key].value = campaign[key]; });
        compose.elements.scheduled_at.value = '';
        filterForm.reset(); selected.clear();
        Object.entries(campaign.filters).forEach(([key, value]) => { if (filterForm.elements[key]) filterForm.elements[key].value = value; });
        campaign.filters.tenant_ids.forEach(value => selected.add(Number(value))); byId('pushMode').value = campaign.filters.mode;
        page = 1; await loadAudience(); previewMessage(); byId('pushDraftLabel').textContent = `Rascunho #${campaign.id}`; byId('pushTitle').focus();
      } else {
        byId('pushDetailTitle').textContent = `#${campaign.id} · ${campaign.title}`;
        byId('pushDetailBody').innerHTML = `<p style="white-space:pre-wrap">${escape(campaign.body)}</p><p class="small text-body-secondary">Até 100 registros recentes. Não são exibidas chaves nem endereços de inscrição.</p><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Tenant</th><th>Usuário</th><th>Status</th><th>Tentativas</th><th>Detalhe</th></tr></thead><tbody>${data.deliveries.map(item => `<tr><td>${escape(item.database_number)}</td><td>${escape(item.username)}</td><td>${escape(labels[item.status] || item.status)}</td><td>${Number(item.attempts)}</td><td>${escape(item.error || '—')}</td></tr>`).join('') || '<tr><td colspan="5">Nenhum envio.</td></tr>'}</tbody></table></div>`;
        bootstrap.Modal.getOrCreateInstance(byId('pushDetailModal')).show();
      }
    });
  });
  byId('pushRefresh').addEventListener('click', loadHistory);
  byId('pushHistoryPrev').addEventListener('click', () => { historyPage = Math.max(1, historyPage - 1); loadHistory(); });
  byId('pushHistoryNext').addEventListener('click', () => { historyPage++; loadHistory(); });
  previewMessage(); loadAudience(); loadHistory();
})();
