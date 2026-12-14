# Notificações Web Push

Administração: Manager Main → Sistema → Ferramentas → Notificações push (`push_notification`). Acesso exclusivo de usuários root ativos. Recebimento: Manager → menu da conta → Notificações. Nenhum usuário é inscrito sem ação explícita e permissão do navegador.

## Instalação no Docker

Na pasta `src`:

```sh
composer install --working-dir=manager_main --no-dev
# Instala apenas quatro tabelas novas na base central; pode repetir.
docker compose exec php php manager_main/bin/setup-push.php --migrate
# Serviço permanente para envios imediatos e agendados.
docker compose -f ../compose.yaml -f manager_main/deploy/push.compose.yaml up -d push-worker
```

Sem o serviço permanente, processe um lote manualmente:

```sh
docker compose exec php php manager_main/bin/push-worker.php
```

Na tela administrativa, informe um e-mail técnico real e a URL do Manager acessada pelos destinatários (no Docker, `http://localhost/manager/public/`). As chaves VAPID são geradas uma vez e guardadas em `manager_main.push_settings`; atualizar a configuração não troca as chaves. Inclua essa tabela nos backups e restrinja o acesso ao banco. Não reutilize as chaves entre produção e desenvolvimento. Para um volume Docker novo, o inicializador `mariadb-init/30-web-push.sql` usa o mesmo esquema; a migração acima continua sendo o procedimento para volumes existentes e instalações sem esse inicializador.

A dependência de envio pertence apenas ao `manager_main`: `composer.json`, `composer.lock` e `app/Push/vendor`. O PHP do envio deve ser 8.4 ou superior, com OpenSSL, cURL e mbstring (já disponíveis na imagem atual). Execute `composer install --working-dir=manager_main --no-dev` também na implantação. Não publique `manager_main/app/`, `manager_main/bin/`, `manager_main/tests/`, `manager_main/deploy/` ou `manager_assets/push/`. Use regras Nginx `location ^~ /manager_main/app/ { return 404; }` e equivalentes para essas pastas. Os scripts de terminal também recusam execução HTTP. Os endpoints e chaves dos dispositivos não aparecem nas APIs administrativas nem nos logs.

## Uso

1. Acesse o Manager pelo **mesmo endereço configurado**, autentique-se e selecione um tenant ativo.
2. No menu da conta, abra Notificações e clique em Ativar notificações. Cada inscrição corresponde à conta e ao tenant ativados por último nesse navegador. Outro aparelho pode manter inscrição em outro tenant. Sair explicitamente da conta desativa o aparelho; a próxima sessão exige reativação.
3. No Manager Main, combine filtros e escolha todos os resultados ou marque tenants específicos. Os filtros limitam os usuários de cada tenant, incluindo função e perfil. A função usa `tenant_users.role`; vínculos legados por `users.tenant_id` usam o perfil admin/user como alternativa.
4. Salve um rascunho, revise o público e confirme o envio. Para agendar, preencha a data em horário de Brasília. O público é fotografado ao entrar na fila, incluindo somente inscrições atuais elegíveis de tenants ativos. Novos inscritos não são adicionados a uma campanha já enfileirada.
5. Consulte histórico e detalhes. “Aceito” significa aceite pelo serviço do navegador, sem comprovação de exibição/leitura. Cliques exigem autenticação na conta/tenant destinatários. Se outro tenant estiver selecionado, a página pede que selecione o correto e reabra o link.

Filtros: nome/fantasia/documento do usuário, login/e-mail, número do tenant, status, função no tenant, perfil do usuário, presença de inscrição e período de criação do tenant. Todos são combinados por interseção. Usuários inativos não entram na contagem de destinatários; tenants sem usuários ativos ou sem aparelhos continuam visíveis. Status pendente/suspenso pode ser consultado, mas não gera destinatários de push.

## Compatibilidade e testes

HTTP em `localhost` ou `127.0.0.1` permite testar no computador com navegador compatível. Acesso por IP de rede exige HTTPS com certificado confiável; no iPhone/iPad 16.4+, adicione o Manager à tela inicial e abra pelo ícone. Internet é necessária para os serviços de push. Permissões, modo de foco e políticas do aparelho influenciam a exibição. A página do Manager pode estar fechada; não há garantia se o navegador foi encerrado à força ou bloqueado pelo sistema.

Testes automatizados:

```sh
php manager_main/tests/web_push.php
node manager_main/tests/web_push_worker.cjs
docker compose exec php php manager_main/tests/web_push.php --database
docker compose exec php php manager_main/tests/web_push_http.php
```

Os testes de banco criam uma base temporária com dados sintéticos de dois tenants, removida ao terminar, e usam transporte simulado; não enviam notificações reais nem alteram registros existentes. O usuário do banco precisa poder criar/remover bancos com o prefixo manager_.

## Operação e recuperação

O worker processa lotes de até 50, usa lock no banco para evitar workers concorrentes e tenta falhas de rede, HTTP 429 e 5xx até três vezes (esperas de 60 e 300 segundos). Inscrições expiradas (404/410) são desativadas. Antes de enviar, confere novamente vínculo, usuário ativo, tenant ativo, inscrição e proprietário. A mudança de tenant da inscrição invalida entregas antigas. Cancelamento interrompe pendentes; uma requisição já iniciada pode terminar.

Após interrupção, entregas em processamento são recuperadas em cinco minutos. Web Push não oferece exatamente uma entrega: se o processo cair depois do aceite remoto e antes de gravar o resultado, pode reenviar. A tag estável da entrega reduz notificações simultâneas duplicadas. O worker deve ter saída HTTPS para os serviços FCM, Mozilla, Apple e Windows. Redirecionamentos HTTP são desativados e a inscrição aceita apenas os domínios conhecidos desses serviços.

A migração não altera tabelas de tenant nem dados existentes. Exclusões de usuário/tenant incluem inscrições e entregas no manifesto e na transação de remoção. Campanhas do histórico são preservadas quando o autor é excluído. Para desativar, pare o worker e cancele campanhas pendentes pela tela. Evite remover as tabelas, pois elas guardam histórico e chaves. Restaurar um backup central restaura a fila: confira campanhas antes de religar o worker.
