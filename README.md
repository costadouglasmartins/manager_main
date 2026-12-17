# Manager Main

Painel central de administração da plataforma Manager. Nele a equipe da
plataforma cadastra clientes, cria e mantém os tenants, controla usuários e
permissões, define configurações por tenant, atende o suporte e acompanha a
atividade dos dois sistemas.

| Projeto | Papel |
| --- | --- |
| `manager_main/` | Painel central (este projeto). Banco `manager_main`. |
| `manager/` | Sistema usado pelos tenants (CRM, financeiro, produtos, tarefas, RH, agenda). Um banco por tenant: `manager_0001`, `manager_0002`, ... |
| `manager_assets/` | Bibliotecas PHP (Composer), Bootstrap e helpers JavaScript compartilhados pelos dois sistemas. |

Outros documentos:

- [Notificações Web Push: instalação, configuração e testes](docs/web-push.md)
- [Padrões de código](../manager_assets/CODING_PATTERNS.md)

---

## Acesso e segurança

- **Login por e-mail e senha**, com a opção "Lembrar este navegador". O cookie
  guarda só um par seletor/validador; o validador é armazenado com hash no
  banco, sem senha nem dados do usuário no navegador.
- **Perfis de usuário:** `root`, `admin` e `user`. O `root` tem acesso total e
  é o único que entra no atendimento de suporte, nas notificações push e no
  histórico de áudios. Os demais acessam o que suas permissões liberam.
- **Permissões por ação (abilities):** cada action de controller corresponde a
  uma ability no formato `modulo.acao` (por exemplo `person.create`,
  `tenant.delete`). Sem a ability, a tela responde 403 (HTML ou JSON).
- **Registros protegidos:** pessoas, usuários e contatos especiais só podem ser
  editados depois de confirmar a senha do usuário 1, que libera uma
  autorização de edição de curta duração.
- **Presença:** cada usuário define sua situação (Disponível, Ausente, Ocupado,
  Offline) no menu da conta.
- **Tema claro/escuro** alternável na barra superior.

## Painel inicial

A home reúne indicadores da plataforma:

- pessoas (total, ativas, inativas, físicas e jurídicas);
- usuários (total, ativos, `admin` e `root`);
- tenants (total, ativos, pendentes, suspensos e com usuários conectados);
- totais de e-mails, telefones, endereços e cidades;
- conversas de suporte pendentes, abertas e fechadas (somente `root`);
- quantidade de eventos de log nos últimos 7 dias (com a permissão `log.index`);
- cadastros por mês nos últimos 6 meses e as pessoas cadastradas por último.

## Cadastros

### Pessoas e tenants

O cadastro de pessoa é o ponto de entrada de um novo cliente:

- pessoa física ou jurídica, com documento (CPF/CNPJ), e-mails, telefones e
  endereços repetíveis no mesmo formulário;
- verificação, antes do envio, de documento, nome de usuário, telefone e
  e-mail já cadastrados;
- criação de bairro direto no formulário, com busca de cidade e bairro por
  autocomplete;
- criação opcional do **usuário** e do **tenant** vinculados. Quando o tenant é
  criado, o `TenantProvisioner` cria a base dedicada (`manager_NNNN`) a partir
  do `tenant_template.sql` e só então ativa o tenant;
- endpoint JSON para cadastrar uma pessoa já vinculada a um tenant existente,
  usado em modais.

### Associações

Telas próprias para listar e manter **e-mails**, **telefones** e
**endereços** de todas as pessoas. O endereço consulta o CEP para preencher
logradouro, bairro e cidade.

### Localidades

Cadastro de **países**, **estados**, **cidades** e **bairros**, com filtros em
cascata (país → estado → cidade) e autocomplete usado pelas outras telas.

## Financeiro

- **Bancos**: catálogo de instituições bancárias.
- **Operações financeiras**: lançamentos com categoria, valor total e
  pagamentos vinculados; o total pode ser recalculado a partir dos pagamentos.
- **Categorias** de operações financeiras.
- **Pagamentos** das operações.
- **Planilha anual**: visão mês a mês das operações por categoria. Cada célula
  abre as operações correspondentes e permite editá-las num modal.

## Sistema

### Tenants

- Listagem com status (`active`, `pending`, `suspended`) e detalhes de cada
  tenant.
- Vínculo de usuários ao tenant (`tenant_users`), com inclusão, troca de função
  e remoção.
- **Exclusão com manifesto:** antes de excluir, o painel mostra linha a linha
  tudo o que será removido (banco central, base `manager_NNNN`, arquivos e
  caches). A exclusão executa exatamente esse plano, recalculado no servidor, e
  só remove a base dedicada após a confirmação.

### Usuários

- Listagem, edição e detalhes de usuários.
- Exclusão com manifesto, como nos tenants. A exclusão de usuário nunca apaga
  uma base de dados e é bloqueada quando a pessoa é protegida ou compartilhada
  com outro usuário.

### Permissões

- Atribuição de abilities a cada usuário, com busca por nome, e-mail ou login e
  visão das permissões efetivas.
- **Sincronização do catálogo:** varre os controllers do `manager_main` e do
  `manager` e cadastra as abilities que faltam.
- Cadastro manual de permissões e relatório de **permissões órfãs**, que podem
  ser removidas de todos os usuários.

### Configurações por tenant

- **Módulos de configurações**: agrupam as definições.
- **Definições de configurações**: chave, tipo, valor padrão e regras de
  validação (por exemplo `{"min":1}`).
- **Valores por tenant**: sobrescrevem o padrão de cada definição para um
  tenant. Valores fora dos limites são rejeitados com mensagem de validação.
  Exemplo em uso: `max_online_users`, que limita os usuários conectados ao
  mesmo tempo em um tenant.

### Logs do sistema

- Auditoria das criações, alterações e exclusões, com o estado antes e depois
  de cada registro.
- Filtros, página de detalhes legível de cada evento e linha do tempo de um
  usuário.
- A exclusão de um log exige a senha administrativa.

## Ferramentas

### Atendimento ao suporte (somente `root`)

- Chat em tempo real com os usuários dos tenants, por WebSocket
  (`app/SupportChat/server.php`), com indicador de "digitando".
- Sino de notificações com as mensagens não lidas dos clientes.
- Listagem de conversas, atendimento, histórico, reabertura e exclusão.
- Início de conversa com um usuário de tenant, buscando por tenant, pessoa,
  e-mail ou login.
- **Mensagens de áudio:** o botão **Gravar áudio** permite parar, ouvir,
  descartar e enviar. Limite de 3 minutos e 4 MB por gravação; o microfone só
  é usado após o clique e exige HTTPS (exceto em `localhost`). O mesmo recurso
  existe no chat interno do `manager`. Os áudios ficam na tabela central
  `chat_message_audio` e são servidos por rota autenticada.

### Notificações push (somente `root`)

Campanhas Web Push para os usuários do `manager`: filtros de público (usuário,
tenant, status, função, perfil, inscrição, período), seleção de tenants,
rascunho, revisão do público, envio imediato ou agendado e histórico com
detalhes de entrega. Veja [docs/web-push.md](docs/web-push.md).

### Database manager

Executa um script SQL em várias bases de tenant de uma vez: todas, uma faixa de
números ou bases selecionadas. O script é validado antes, o progresso é
transmitido durante a execução e o relatório final fica disponível na tela.
Exige `root` ou a permissão correspondente.

### CEP e endereços

- **Pesquisa de CEP**: consulta um CEP em provedores externos (ViaCEP e
  BrasilAPI).
- **Bairro e cidade por CEP**: compara o resultado dos provedores com a base
  local e grava o bairro e a cidade escolhidos, criando a cidade se preciso.
- **Webcrawler de CEPs**: percorre faixas de CEP de um estado, com provedor e
  intervalo configuráveis, mostra o progresso em tempo real, pode ser
  interrompido e salva os resultados um a um ou em lote.

### Documentos e e-mail

- **Gerador/validador de CPF e CNPJ.**
- **Validador de e-mail**: confere a sintaxe e se o domínio tem registros MX.

## Recursos comuns às listagens

- Filtros, ordenação por coluna e paginação.
- **Exportação em PDF e Excel** da listagem filtrada em pessoas, e-mails,
  telefones, endereços, países, estados, cidades, bancos, operações, categorias
  e pagamentos financeiros, tenants, usuários, logs e conversas de suporte.
- Página de detalhes (`informations`) para cada registro.

## Testes

Os testes ficam em `tests/`. A partir de `src/`:

```sh
docker compose -f ../compose.yaml exec -T php php /var/www/html/manager_main/tests/<teste>.php
```
