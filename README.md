Estrutura final no servidor:

Notificações push: consulte [instalação, configuração e testes](docs/web-push.md).

```text
/var/www/seudominio.com.br/public/
  manager_assets/   (vendor/, bootstrap/, fullcalendar/, autocomplete/, ...)
  manager_main/     (painel central + app/SupportChat/server.php)
  manager/          (sistema dos tenants)
```

Os três diretórios precisam ficar lado a lado. Cada sistema procura
`../manager_assets` por padrão; para outro caminho, use `SHARED_ASSETS_PATH`.

---

## 1. Preparar o servidor

Use um Ubuntu Server LTS recente. Aponte o registro DNS `A` do domínio para o
IP da VPS antes do passo 9 (HTTPS).

```sh
apt update && apt -y full-upgrade
timedatectl set-timezone America/Sao_Paulo

apt -y install nginx git curl unzip \
               certbot python3-certbot-nginx ufw unattended-upgrades

ufw allow OpenSSH
ufw allow 'Nginx Full'
ufw enable
```

Não abra a porta `8081`: o chat fica atrás do Nginx, em `/ws`.

## 2. PHP

Os sistemas precisam de PHP 8.1 ou mais novo. O ambiente Docker de
desenvolvimento usa o 8.5; use 8.4 ou 8.5 na VPS. Confira a versão que o Ubuntu
oferece com `apt-cache policy php-fpm`. Se ela for menor que 8.4, adicione o
PPA `ppa:ondrej/php` e instale os pacotes com a versão no nome (`php8.4-fpm`
etc.).

```sh
apt -y install php-fpm php-cli php-mysql php-intl php-zip php-gd \
               php-mbstring php-xml php-curl

PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
echo "PHP $PHPV"
```

Essas extensões cobrem o que o código e o `composer.lock` pedem: `pdo_mysql`,
`intl`, `zip`, `gd`, `mbstring`, `dom`, `xml`, `xmlreader`, `xmlwriter`,
`simplexml`, `fileinfo`, `iconv`, `ctype` e `zlib`. Confira:

```sh
php -m | grep -Ei '^(pdo_mysql|intl|zip|gd|mbstring|dom|xml|xmlreader|xmlwriter|simplexml|fileinfo|iconv|ctype|zlib)$'
```

A lista deve ter 14 linhas. Não instale o Xdebug em produção.

Ajustes de `php.ini`, os mesmos limites do Docker, com os erros fora da tela:

```sh
cat > /etc/php/$PHPV/mods-available/manager.ini <<'EOF'
; priority=99
memory_limit = 512M
upload_max_filesize = 100M
post_max_size = 100M
date.timezone = America/Sao_Paulo
display_errors = Off
display_startup_errors = Off
log_errors = On
expose_php = Off
EOF
phpenmod -v $PHPV manager
systemctl restart php$PHPV-fpm
```

Com `display_errors = Off`, um erro de PHP aparece no navegador só como
"HTTP ERROR 500". O motivo fica no log de erro do Nginx (passo 7).

## 3. MariaDB

Use **MariaDB**, não MySQL. Os dumps e o `tenant_template.sql` usam a colação
`utf8mb3_uca1400_ai_ci`, que só existe no MariaDB 10.10 ou mais novo. O
desenvolvimento usa o 11.8.

```sh
apt -y install mariadb-server mariadb-client
mariadb --version
```

Se a versão for menor que 10.10, instale o 11.8 pelo repositório oficial do
MariaDB antes de continuar:

```sh
curl -LsS https://r.mariadb.com/downloads/mariadb_repo_setup | bash -s -- --mariadb-server-version=11.8
apt update && apt -y install mariadb-server mariadb-client
```

Proteja a instalação. Mantenha o `root` com autenticação por socket, que é o
padrão do Ubuntu:

```sh
mariadb-secure-installation
```

Crie o usuário da aplicação. Gere a senha com `openssl rand -hex 32` e anote-a
para o passo 4.

```sh
mariadb <<'EOF'
CREATE USER 'manager_app'@'localhost' IDENTIFIED BY 'TROQUE_PELA_SENHA_GERADA';
CREATE USER 'manager_app'@'127.0.0.1' IDENTIFIED BY 'TROQUE_PELA_SENHA_GERADA';
GRANT ALL PRIVILEGES ON `manager\_%`.* TO 'manager_app'@'localhost';
GRANT ALL PRIVILEGES ON `manager\_%`.* TO 'manager_app'@'127.0.0.1';
EOF
```

O padrão `manager\_%` cobre o `manager_main` e todos os bancos de tenant
(`manager_0001`, `manager_0002`, ...). O usuário precisa de `CREATE` e `DROP`
nesses bancos porque o painel cria a base de cada tenant novo
(`TenantProvisioner`) e a apaga quando o tenant é excluído.

O MariaDB do Ubuntu já escuta apenas em `127.0.0.1`. Mantenha assim.

## 4. Variáveis de ambiente (credenciais e chat)

Os dois `app/Core/Config.php` leem todas as configurações por `getenv()` e só
usam os valores escritos no arquivo quando a variável não existe. Defina tudo
por variável de ambiente. Os padrões que estão no `Config.php` versionado não
devem ser usados em uma VPS nova.

Crie um único arquivo com os valores:

```sh
mkdir -p /etc/manager
cat > /etc/manager/manager.env <<'EOF'
APP_ENV=production
APP_TIMEZONE=America/Sao_Paulo
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE_MANAGER=manager_main
DB_USERNAME=manager_app
DB_PASSWORD=TROQUE_PELA_SENHA_DO_PASSO_3
DB_CHARSET=utf8mb4
SUPPORT_CHAT_SECRET=TROQUE_POR_OUTRO_openssl_rand_hex_32
SUPPORT_CHAT_WS_HOST=127.0.0.1
SUPPORT_CHAT_WS_PORT=8081
SUPPORT_CHAT_WS_URL=wss://izzidoro.com.br/ws
SHARED_ASSETS_PATH=/var/www/izzidoro.com.br/public/manager_assets
EOF
chmod 600 /etc/manager/manager.env
```

- O `SUPPORT_CHAT_SECRET` assina os tokens do chat. O PHP-FPM, que emite os
  tokens, e o `support-chat`, que os valida, precisam do mesmo valor.
- O `SUPPORT_CHAT_WS_URL` é a URL que o navegador usa para abrir o chat. Sem
  ela, o sistema monta `wss://<domínio>:8081`, porta que fica fechada no
  firewall.

O PHP-FPM não lê esse arquivo sozinho. Gere a partir dele um complemento do
pool `www`:

```sh
{ echo '[www]'; sed -E 's/^([A-Z_]+)=(.*)$/env[\1] = "\2"/' /etc/manager/manager.env; } \
  > /etc/php/$PHPV/fpm/pool.d/zz-manager-env.conf
chmod 640 /etc/php/$PHPV/fpm/pool.d/zz-manager-env.conf
php-fpm$PHPV -t && systemctl restart php$PHPV-fpm
```

Sempre que mudar `/etc/manager/manager.env`, gere o `zz-manager-env.conf` de
novo e reinicie o PHP-FPM e o `support-chat` (passo 8).

> Como alternativa às variáveis de ambiente, configure o bloco `production`
> nos dois arquivos `app/Core/Config.php` com valores consistentes.

## 5. Código e pastas

Os passos abaixo pressupõem que `manager`, `manager_main` e `manager_assets`
já estejam disponíveis lado a lado na raiz indicada, com o `app/Core/Config.php`
de cada aplicação e o `manager_main/public/database/tenant_template.sql`.

Não é preciso rodar o Composer na VPS. O `manager_assets/vendor/` já vem
versionado no repositório. Só rode `composer install --no-dev
--optimize-autoloader` em `manager_assets` se mudar as dependências.

**Na VPS**, ajuste dono e permissões. O código fica com o `root` e só pode ser
lido pelo PHP. As pastas abaixo recebem escrita do `www-data`:

| Pasta | Uso |
| --- | --- |
| `manager/public/tenant_files/` | Arquivos enviados, separados por tenant e módulo |
| `manager/tmp/chunk_uploads/` | Uploads em partes, enquanto não terminam |
| `manager_main/storage/support_chats/` | Estado de "digitando" do chat |

```sh
cd /var/www/izzidoro.com.br/public
chown -R root:root .
find . -type d -exec chmod 755 {} +
find . -type f -exec chmod 644 {} +

mkdir -p manager/public/tenant_files manager/tmp/chunk_uploads manager_main/storage/support_chats
chown -R www-data:www-data manager/public/tenant_files manager/tmp manager_main/storage
chmod -R 775 manager/public/tenant_files manager/tmp manager_main/storage

test -f manager_assets/vendor/autoload.php && echo "vendor OK"
test -f manager_main/public/database/tenant_template.sql && echo "template OK"
```

O crawler de CEP do `manager_main` grava arquivos `zip_code_crawler_*` dentro
de `manager_main/public/`. Para usá-lo na VPS, o `www-data` precisa escrever
nessa pasta. Só libere isso se for usar o crawler, porque deixa a pasta
pública gravável pelo PHP.

## 6. Banco de dados

Escolha **uma** das opções.

### Opção A: migrar da VPS atual (recomendado)

Traz usuários, tenants, permissões e arquivos como estão hoje. Para não perder
gravações, faça em janela de manutenção, com o chat parado na VPS antiga.

**Na VPS antiga:**

```sh
systemctl stop support-chat

DBS=$(mariadb -N -e "SHOW DATABASES LIKE 'manager\_%'")
echo $DBS   # confira: manager_main e todos os manager_NNNN
mariadb-dump --single-transaction --routines --triggers --events \
  --databases $DBS | gzip > /root/manager-db-$(date +%F-%H%M).sql.gz

cd /var/www/izzidoro.com.br/public
tar czf /root/manager-files-$(date +%F-%H%M).tar.gz \
  manager/public/tenant_files manager_main/storage manager_main/public/zip_code_crawler_*
```

Disponibilize os dois backups no diretório `/root/` da nova VPS antes da restauração.

**Na nova VPS:**

```sh
gunzip -c /root/manager-db-AAAA-MM-DD-HHMM.sql.gz | mariadb

cd /var/www/izzidoro.com.br/public
tar xzf /root/manager-files-AAAA-MM-DD-HHMM.tar.gz
chown -R www-data:www-data manager/public/tenant_files manager_main/storage
```

O dump não leva usuários do MariaDB. O `manager_app` do passo 3 já tem acesso
aos bancos importados.

### Opção B: instalação a partir dos dumps do repositório

Use para um ambiente novo, de teste ou homologação. Os dumps em
`manager_main/public/database/` são retratos do desenvolvimento e **contêm
dados**, inclusive usuários, pessoas e conversas. O `manager_main.sql` começa
com `DROP DATABASE IF EXISTS manager_main`, então nunca rode esse arquivo num
servidor que já tenha dados.

Antes da importação, disponibilize em `/root/` os dumps `manager_main.sql`
e `manager_NNNN.sql` para cada banco de tenant a restaurar.

**Na VPS:**

```sh
mariadb < /root/manager_main.sql
mariadb -e "SELECT id, database_number, status FROM manager_main.tenants"

# Um arquivo para cada database_number listado acima
for n in 0001; do
  mariadb < /root/manager_$n.sql
done
```

Cada dump de tenant também começa com `DROP DATABASE IF EXISTS manager_NNNN`
e cria o próprio banco. Os tenants novos são criados pelo próprio painel, que
usa o `tenant_template.sql`.

#### Acessos que vêm nesses dumps

Os dois sistemas fazem login por e-mail:

| Sistema | Endereço | E-mail | Senha | Perfil |
| --- | --- | --- | --- | --- |
| `manager_main` | `https://izzidoro.com.br/manager_main/public/` | `admin@admin.com` | `123456` | `root` |
| `manager` (tenant) | `https://izzidoro.com.br/manager/public/` | `emma@watson.com` | `12345678` | `admin` do tenant `0001` |

Para o login da Emma funcionar, o banco `manager_0001` precisa ter sido
importado.

> Essas senhas são de desenvolvimento. Se a VPS ficar acessível pela internet,
> troque as duas no primeiro acesso, principalmente a do usuário `root`.

Na Opção A valem os usuários e as senhas que já existem na produção atual.

### Nas duas opções: migrations

Aplique as migrations manualmente a partir de `manager_main/public/database/migrations/`.

- As migrations de tenant (`0.0.N_*.sql`) rodam em cada `manager_NNNN` e são
  registradas em `schema_versions`. Compare
  `SELECT * FROM manager_NNNN.schema_versions` com os arquivos da pasta antes
  de aplicar.
- Os scripts `manager_main_*.sql` rodam só no `manager_main`. O cabeçalho de
  cada um diz se pode ser reaplicado.

Antes de qualquer migration, faça um `mariadb-dump` dos bancos envolvidos.

## 7. Nginx

```sh
cat > /etc/nginx/sites-available/izzidoro.com.br <<'EOF'
map $http_upgrade $connection_upgrade {
    default upgrade;
    ''      close;
}

server {
    listen 80;
    listen [::]:80;
    server_name izzidoro.com.br;

    root /var/www/izzidoro.com.br/public;
    index index.php index.html;

    client_max_body_size 100M;

    access_log /var/log/nginx/izzidoro.com.br.access.log;
    error_log  /var/log/nginx/izzidoro.com.br.error.log;

    # Chat: o navegador abre wss://izzidoro.com.br/ws e o Nginx repassa ao support-chat.
    location = /ws {
        proxy_pass http://127.0.0.1:8081;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_set_header Host $host;
        proxy_read_timeout 1h;
        proxy_send_timeout 1h;
    }

    # Pastas internas dos sistemas: nunca servir.
    location ^~ /manager/app/                  { return 404; }
    location ^~ /manager/tmp/                  { return 404; }
    location ^~ /manager/tests/                { return 404; }
    location ^~ /manager/tools/                { return 404; }
    location ^~ /manager/deploy/               { return 404; }
    location ^~ /manager/storage/              { return 404; }
    location ^~ /manager/docs/                 { return 404; }
    location ^~ /manager_main/app/             { return 404; }
    location ^~ /manager_main/storage/         { return 404; }
    location ^~ /manager_main/tests/           { return 404; }
    location ^~ /manager_main/docs/            { return 404; }
    location ^~ /manager_main/public/database/ { return 404; }

    # manager_assets: libera só os arquivos estáticos; vendor e composer.* ficam bloqueados.
    location ^~ /manager_assets/bootstrap/ {
        location ~* \.(?:css|js|map|svg|png|ico|woff|woff2)$ { try_files $uri =404; }
        return 404;
    }
    location ^~ /manager_assets/fullcalendar/   { location ~* \.js$ { try_files $uri =404; } return 404; }
    location ^~ /manager_assets/autocomplete/   { location ~* \.js$ { try_files $uri =404; } return 404; }
    location ^~ /manager_assets/chat_audio/helpers/ { location ~* \.(?:js|css)$ { try_files $uri =404; } return 404; }
    location ^~ /manager_assets/masks/          { location ~* \.js$ { try_files $uri =404; } return 404; }
    location ^~ /manager_assets/richtexteditor/ { location ~* \.js$ { try_files $uri =404; } return 404; }
    location ^~ /manager_assets/viacep/         { location ~* \.js$ { try_files $uri =404; } return 404; }
    location ^~ /manager_assets/                { return 404; }

    # Remova esta linha se a raiz do domínio já servir outro site.
    location = / { return 302 /manager_main/public/; }

    location = /manager_main/public { return 301 /manager_main/public/; }
    location = /manager/public      { return 301 /manager/public/; }

    location /manager_main/public/ { try_files $uri $uri/ @manager_main; }
    location @manager_main {
        rewrite ^/manager_main/public/(.*)$ /manager_main/public/index.php?url=$1&$args last;
    }

    location /manager/public/ { try_files $uri $uri/ @manager; }
    location @manager {
        rewrite ^/manager/public/(.*)$ /manager/public/index.php?url=$1&$args last;
    }

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;   # ajuste para a versão do passo 2
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_read_timeout 300s;
    }

    location ~ /\. { deny all; }
}
EOF

ln -s /etc/nginx/sites-available/izzidoro.com.br /etc/nginx/sites-enabled/
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx
```

Mantenha cada pasta de `manager_assets` como um bloco `^~` próprio, com o
`location` de extensão aninhado dentro dele. Um `^~ /manager_assets/` genérico
impede o Nginx de avaliar expressões regulares depois. Já uma regex solta para
`.js` antes do bloco de PHP deixaria `vendor/*.php` executável.

Confira o socket do PHP-FPM com `ls /run/php/`.

## 8. Chat de suporte (systemd)

O WebSocket é um processo PHP de linha de comando, de longa duração. Ele lê o
código só ao iniciar e encerra quando o banco derruba a conexão. Por isso,
precisa de um supervisor que o reinicie.

```sh
cat > /etc/systemd/system/support-chat.service <<'EOF'
[Unit]
Description=Manager support chat (WebSocket)
After=network.target mariadb.service
Wants=mariadb.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/izzidoro.com.br/public
EnvironmentFile=/etc/manager/manager.env
ExecStart=/usr/bin/php /var/www/izzidoro.com.br/public/manager_main/app/SupportChat/server.php
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable --now support-chat
systemctl status support-chat --no-pager
ss -ltnp | grep 8081        # deve mostrar 127.0.0.1:8081
```

Logs do chat: `journalctl -u support-chat -f`.

## 9. HTTPS

Com o DNS já apontando para a VPS:

```sh
certbot --nginx -d izzidoro.com.br --redirect
certbot renew --dry-run
```

O Certbot acrescenta o bloco `listen 443 ssl` e o redirecionamento de HTTP
para HTTPS no arquivo do passo 7. O `wss://` do chat passa a funcionar junto
com o certificado.

## 10. Verificação

```sh
# Telas de login: devem responder 200
curl -s -o /dev/null -w '%{http_code}\n' 'https://izzidoro.com.br/manager_main/public/index.php?url=user/login'
curl -s -o /dev/null -w '%{http_code}\n' 'https://izzidoro.com.br/manager/public/index.php?url=user/login'

# Estático liberado: 200
curl -s -o /dev/null -w '%{http_code}\n' 'https://izzidoro.com.br/manager_assets/autocomplete/autocomplete.js'

# Arquivos privados: 404
curl -s -o /dev/null -w '%{http_code}\n' 'https://izzidoro.com.br/manager_assets/vendor/autoload.php'
curl -s -o /dev/null -w '%{http_code}\n' 'https://izzidoro.com.br/manager_assets/composer.lock'
curl -s -o /dev/null -w '%{http_code}\n' 'https://izzidoro.com.br/manager/app/Core/Config.php'
curl -s -o /dev/null -w '%{http_code}\n' 'https://izzidoro.com.br/manager_main/public/database/tenant_template.sql'
```

No navegador:

1. Entre no `manager_main` com um usuário `root` e no `manager` com um usuário
   de tenant. Na Opção B, use `admin@admin.com` / `123456` no `manager_main` e
   `emma@watson.com` / `12345678` no `manager` (tabela no
   [passo 6](#acessos-que-vêm-nesses-dumps)).
2. Abra o chat. Em DevTools › Network › WS, a conexão com `/ws` deve
   aparecer com status `101`. Mande uma mensagem entre duas sessões.
3. Envie um arquivo num módulo que aceite anexos. Isso testa
   `client_max_body_size`, `upload_max_filesize` e a escrita em
   `tenant_files`.
4. Opcional: crie um tenant de teste pelo painel. Isso confirma que o
   `manager_app` consegue criar bancos. Exclua-o em seguida.

Se algo der 500, leia o log:

```sh
tail -n 50 /var/log/nginx/izzidoro.com.br.error.log
```

## 11. Manutenção após atualizações

- Aplique as migrations de banco exigidas pela versão, conforme o passo 6.
- Após alterações em `manager_main/app/SupportChat/`, reinicie o chat com
  `systemctl restart support-chat`.
- Sincronize as permissões de telas novas pelo painel de permissões do
  `manager_main`, que chama `PermissionController::sync()`.
- Se a configuração do Nginx ou do PHP-FPM mudou, recarregue o serviço afetado.

## 12. Backup e manutenção

Backup diário dos bancos, com 14 dias de retenção:

```sh
cat > /usr/local/sbin/manager-db-backup <<'EOF'
#!/bin/bash
set -euo pipefail
dir=/var/backups/manager-db
mkdir -p "$dir" && chmod 700 "$dir"
dbs=$(mariadb -N -e "SHOW DATABASES LIKE 'manager\_%'")
mariadb-dump --single-transaction --routines --triggers --events --databases $dbs \
  | gzip > "$dir/manager-$(date +%F-%H%M).sql.gz"
find "$dir" -name 'manager-*.sql.gz' -mtime +14 -delete
EOF
chmod 700 /usr/local/sbin/manager-db-backup
echo '30 3 * * * root /usr/local/sbin/manager-db-backup' > /etc/cron.d/manager-db-backup
/usr/local/sbin/manager-db-backup && ls -lh /var/backups/manager-db
```

Esse backup fica no mesmo disco da VPS. Copie-o regularmente para fora dela,
junto com `manager/public/tenant_files`.

Onde olhar quando algo falhar:

| O quê | Onde |
| --- | --- |
| Erros de PHP e 500 | `/var/log/nginx/izzidoro.com.br.error.log` |
| PHP-FPM | `journalctl -u php*-fpm` e `/var/log/php*-fpm.log` |
| Chat | `journalctl -u support-chat` |
| Backups de publicações anteriores | `/var/backups/manager`, `/var/backups/manager_main`, `/var/backups/manager_assets` |

---

## Diferenças em relação ao `manager/README.md`

Este guia segue o código atual, não o README, nestes pontos:

- **Banco:** o README fala em MySQL 8.0, mas os schemas usam colações
  `uca1400`, que só existem no MariaDB ≥ 10.10.
- **Redis:** o README lista Redis e a extensão `redis` como requisitos. O
  código atual não usa Redis; ele só aparece no Docker local.
- **Nginx:** o exemplo do README libera só `bootstrap` e `fullcalendar`. As
  views também carregam `autocomplete`, `masks`, `helpers`, `richtexteditor`
  e `viacep` de `/manager_assets/`, que ficariam bloqueados.
- **Chat:** o README sugere expor a porta `8081`. Aqui o chat fica em
  `127.0.0.1` atrás do Nginx (`wss://<domínio>/ws`), e só as portas 22, 80 e
  443 ficam abertas.

Manager System

- Apenas para usuários root;
- Este é a administração para todos os outros sistemas.

## Dependências compartilhadas

As dependências PHP deste sistema são centralizadas no diretório `manager_assets`, localizado no mesmo nível de `manager_main` e `manager`. Instale-as uma única vez:

```sh
cd ../manager_assets
composer install --no-dev --optimize-autoloader
```

O caminho pode ser substituído pela variável de ambiente `SHARED_ASSETS_PATH`. O `composer.json`, o `composer.lock` e o diretório `vendor` não são mantidos dentro deste projeto.

## Configuração do banco de dados e do chat

As credenciais do banco de dados e a chave compartilhada do chat ficam centralizadas em:

```text
app/Core/Config.php
```

Os dois arquivos `Config.php` mantêm os mesmos blocos de configuração, separados em `production` e `docker`. A variável de ambiente `APP_ENV` seleciona o bloco e tem prioridade sobre a detecção automática, inclusive para executar produção em Docker. Quando ela não está definida, a presença de `/.dockerenv` seleciona `docker`; fora do contêiner, o padrão é `production`. O valor `development` continua aceito como alias de `docker`, para compatibilidade com o Compose atual.

No bloco `docker`, o banco usa o host `mariadb`, o usuário `manager_app` e as credenciais locais existentes. Em `production`, mantém o host `127.0.0.1`, o usuário `root` e as credenciais já configuradas. O chat de `manager_main` usa `127.0.0.1` como padrão nos dois ambientes; no Compose, o serviço de chat define `SUPPORT_CHAT_WS_HOST=0.0.0.0` para receber conexões pela porta publicada. Todas as constantes `DB_HOST`, `DB_PORT`, `DB_DATABASE_MANAGER`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET`, `SUPPORT_CHAT_SECRET`, `SUPPORT_CHAT_WS_HOST` e `SUPPORT_CHAT_WS_PORT` podem ser substituídas por variáveis de ambiente com os mesmos nomes, lidas por `getenv()`. Mantenha os valores consistentes entre `manager`, `manager_main` e o processo do chat.

Defina as variáveis no ambiente do PHP-FPM e dos processos CLI; este arquivo não carrega `.env` automaticamente. Se preferir editar os padrões no próprio `Config.php`, mantenha os dois arquivos sincronizados.

## Valores de configuração por tenant

`max_online_users` mantém o padrão `1` e a regra `{"min":1}`, permitindo limites maiores por tenant. O model trata a antiga regra `{"min":1,"max":1}` como `{"min":1}` tanto no formulário quanto no salvamento, sem alterar o catálogo. Outras regras e limites superiores personalizados são preservados. Assim, a atualização do código também corrige bases existentes que ainda não receberam a migração.

Para remover permanentemente o antigo teto do catálogo, aplique `public/database/migrations/manager_main_max_online_users_validation.sql` na base central `manager_main`. A migração preserva outras regras e limites superiores personalizados, não altera os valores já salvos dos tenants e pode ser reaplicada.

Números fora dos limites configurados são rejeitados com uma mensagem de validação; o salvamento não os reduz silenciosamente. O formulário aplica os mesmos limites `min` e `max` do cadastro.

Para testar gravação, atualização, isolamento entre tenants e rollback com tabelas temporárias no MariaDB local:

```sh
docker exec manager-local-php-1 php /var/www/html/manager_main/tests/system_setting_values_test.php
```

## Recuperação do processo de chat

O WebSocket mantém uma conexão PDO durante toda a execução. Quando o MySQL/MariaDB
fecha essa conexão (por exemplo, por inatividade ou reinício do banco), o processo
encerra com erro ao detectar a desconexão em uma autorização ou operação. Execute
`app/SupportChat/server.php` com um supervisor que reinicie processos com falha,
como o serviço `support-chat` com `Restart=always` ou `Restart=on-failure` no
systemd, ou o serviço Docker com `restart: always`. Os clientes reconectam e
precisam passar novamente pela autenticação e pela autorização de acesso.

As operações de escrita não são repetidas automaticamente: uma perda de conexão
pode ocorrer depois de o banco ter confirmado a gravação. Erros SQL que não
indicam desconexão continuam sendo tratados sem encerrar o processo.

Depois de atualizar o código na VPS, execute `systemctl restart support-chat`.
Para verificar o tratamento de falhas sem acessar banco ou abrir portas, execute
`php tests/support_chat_database_failure_test.php` na pasta `manager_main`.

# Regras de programação do projeto

Esta seção reúne as regras e os padrões de código de `manager` e `manager_main`. As regras específicas de uma aplicação indicam seu nome.

## Idioma e nomenclatura

- Mantenha comentários de métodos e documentação em inglês.
- Escreva nomes de métodos em inglês.
- Use `camelCase` em nomes de métodos quando a convenção do PHP/framework ao redor pedir esse padrão.
- Prefira nomes claros para models, controllers e services, sempre alinhados com a entidade de domínio.
- No `manager`, mantenha rótulos e textos visíveis ao usuário em português quando a view atual já estiver em português.
- No `manager_main`, crie novos arquivos, classes, métodos, funções e variáveis com nomes em inglês.
- No `manager_main`, em comentários e docblocks, descreva o tipo do dado, o nome do parâmetro e quando houver referência, mantendo a documentação objetiva em inglês.
- Em novos códigos, documente métodos com comentários de bloco iniciados por `/**`, mantenha cada linha intermediária iniciada por `*` e finalize o bloco com `**/`.

Exemplo recomendado para comentários de métodos:

```php
/**
 * Describe what the method does.
 * @param int $id Identifier used by the method.
 * @return bool True when the operation succeeds.
 **/
```

- No `manager_main`, separe novos métodos e funções com o bloco de comentário padrão do projeto, mantendo uma seção clara antes de cada grupo de responsabilidades.
- No `manager_main`, ao criar variáveis, adicione um comentário explicativo imediatamente acima da declaração, sempre em inglês.

## Estrutura PHP

- Mantenha actions de controllers enxutas: valide permissões, leia entradas, chame models/services e escolha a resposta.
- No `manager`, ao criar novos módulos com listagem, implemente no controller os métodos `exportPdf()` e `exportExcel()` para exportação em PDF e Excel.
- Coloque escritas no banco e fluxos transacionais em models ou services.
- Reutilize helpers existentes em `app/Helpers` antes de criar novas lógicas de formatação ou parsing.
- Use `requirePermission()` ou `requireAnyPermission()` em actions que expõem dados protegidos.
- Retorne JSON com `$this->json()` em endpoints AJAX.
- Evite refatorações sem relação direta com a alteração solicitada.

## Código reutilizável

- Crie arquivos ou bibliotecas em `manager_assets/` somente quando forem utilizados pelos dois sistemas, `manager` e `manager_main`. Confirme os pontos de uso em ambas as aplicações; a possibilidade de reutilização futura não é suficiente.
- Código utilizado exclusivamente por um sistema deve permanecer na aplicação correspondente (`manager/` ou `manager_main/`), mesmo que seja reutilizado em várias telas desse sistema.
- Quando um código for utilizado pelos dois sistemas, centralize-o em `manager_assets/`, evitando duplicação ou implementação embutida em views.
- Antes de criar uma nova biblioteca, verifique se já existe uma biblioteca em `manager_assets/` que possa ser estendida.
- Quando for necessária uma nova biblioteca JavaScript utilizada pelos dois sistemas, crie-a no diretório compartilhado seguindo o padrão `manager_assets/<nome_da_lib>/<nome_da_lib>.js`.
- Mantenha a biblioteca independente dos detalhes de uma tela específica e exponha somente as opções necessárias para que cada tela configure seu comportamento.
- Nas views de `manager` e `manager_main`, apenas carregue e inicialize a biblioteca compartilhada; mantenha nelas somente o código que for realmente exclusivo daquela tela.

## Views e assets

- Para arquivos de view PHP, coloque JavaScript específico da tela em:
  `public/assets/js/{nome_plural_da_view}/{basename_da_view}.js`
- Para arquivos de view PHP, coloque CSS específico da tela em:
  `public/assets/css/{nome_plural_da_view}/{basename_da_view}.css`
- Exemplo: `app/Views/people/index.php` deve usar:
  `public/assets/js/people/index.js` e `public/assets/css/people/index.css`
- Inclua JS e CSS específicos da view com query string de cache:
  `?v={numero}`
- Escape saídas em views com `htmlspecialchars()` ou com o padrão local de helper `$e()`.
- Mantenha nomes de campos agrupados por entidade, como `person[name]`, `user[type]`, `emails[0][address]`.
- Em HTML, mantenha cada elemento em uma única linha e separe os atributos por espaços, sem quebrar cada atributo em linhas separadas.
- No `manager`, coloque os botões de ação principais de todas as views em uma barra fixa no rodapé da página com a classe `view-actions`. Inclua as views `informations.php` e as views antigas que ainda não têm uma área de ações própria. Mantenha os botões de linha de tabela e de modal e os controles de blocos repetíveis nos respectivos componentes.

## Regras para SQL

- Use nomes de tabelas em inglês. Em nomes de uma só palavra, use o plural. Em nomes compostos, mantenha a primeira palavra no singular e as restantes no plural, separadas por `_`, como em `product_categories`, `product_images`, `product_stocks_movements` e `financial_operations_payments`.
- Use queries SQL diretas e simples com `PDO::query()` para consultas e `PDO::exec()` para escritas, sem obrigatoriedade de prepared statements ou placeholders.
- Antes de inserir valores dinâmicos na query, valide e converta números para o tipo esperado e use `PDO::quote()` para textos. Identificadores dinâmicos, como tabelas, colunas e direção de ordenação, devem vir de listas permitidas.
- Não concatene entradas do usuário diretamente em strings SQL.
- Use listas explícitas de colunas; evite `SELECT *` em queries usadas por telas ou APIs.
- Use aliases legíveis em PascalCase representando a tabela/entidade, como `Address`, `Neighborhood`, `City`, `State`.
- Coloque cada coluna selecionada em sua própria linha.
- Alinhe SQL multi-linha para que `FROM`, `JOIN`, `WHERE` e `ORDER BY` fiquem fáceis de escanear.
- Use tipos de join explícitos. Prefira `LEFT JOIN` apenas quando registros relacionados ausentes forem aceitáveis.
- Use `ORDER BY` explícito para garantir saída determinística em telas.

Exemplo recomendado de formatação SQL:

```php
$personId = (int) $id;
$addressesStmt = $this->db->query("SELECT Address.id,
                                            Address.zip_code,
                                            Address.street,
                                            Address.number,
                                            Address.observations,
                                            Address.neighborhood_id,
                                            Neighborhood.name AS neighborhood_name,
                                            City.name AS city_name,
                                            State.name AS state_name
                                     FROM addresses AS Address
                                     LEFT JOIN neighborhoods AS Neighborhood ON Neighborhood.id = Address.neighborhood_id
                                     LEFT JOIN cities AS City ON City.id = Neighborhood.city_id
                                     LEFT JOIN states AS State ON State.id = City.state_id
                                     WHERE Address.person_id = {$personId}
                                     ORDER BY Address.id ASC");
```

## Banco de dados e transações

- Para acesso a banco de dados em tarefas operacionais, debugging e consultas fora da aplicação web, use sempre o MCP do projeto.
- Não use acesso direto via clientes nativos (`mysql`, `psql`, etc.) quando a operação puder ser feita via MCP.
- Ao executar o MCP localmente, use sempre PHP na linha de comando (ex.: `php .mcp/server.php` ou `./.mcp/run.sh`).
- Envolva fluxos de create/update/delete em múltiplas tabelas com transações.
- Faça rollback da transação quando qualquer escrita falhar.
- Mantenha relacionamentos de tenants explícitos por meio de `tenant_users`.
- Ao atualizar registros filhos repetíveis, valide tanto o `id` quanto a chave estrangeira do dono quando possível, por exemplo `id` + `person_id`.
- Normalize documentos, datas e telefones com helpers existentes antes de persistir.

## Módulos Tenant Aware e rotinas de exclusão

Os serviços de provisionamento e exclusão citados nesta seção ficam em `manager_main`.

- Antes de concluir qualquer CRUD ou armazenamento persistente, classifique os dados como globais ou Tenant Aware.
- Todo CRUD Tenant Aware deve incluir, na mesma mudança, cada associação direta ou indireta ao tenant no manifesto e na execução de `app/Services/TenantDeletionService.php`. Inclua registros no banco central, tabelas nas bases `manager_NNNN`, arquivos persistentes, temporários e caches.
- Quando o módulo criar tabelas na base dedicada do tenant, registre-as explicitamente em `TenantProvisioner::DATABASE_MODULES`, em `app/Services/TenantProvisioner.php`, para que todos os registros apareçam no manifesto de confirmação da exclusão. O fallback de descoberta é somente uma rede de segurança e não substitui esse catálogo.
- Quando o CRUD referenciar `users` ou `people`, revise e atualize também `app/Services/UserDeletionService.php`, preservando os bloqueios de pessoas, usuários e referências compartilhadas ou protegidas.
- O manifesto deve informar a base, o módulo, a tabela, o identificador e a descrição de cada registro que será removido. A exclusão deve usar exatamente o mesmo plano apresentado ao usuário, recalculado no servidor no momento da confirmação.
- Registre tabelas filhas antes das tabelas pai e mantenha a ordem de exclusão compatível com as chaves estrangeiras, incluindo dependências em `manager_main` e nas bases `manager_NNNN`.
- Ao adicionar uma referência a `tenants`, revise `TenantDeletionService`; ao referenciar `users` ou `people`, revise também `UserDeletionService`, mesmo quando a chave estrangeira usar `CASCADE`, `SET NULL` ou quando bancos antigos ainda não possuírem a constraint.
- Nunca burle o gate de metadados em runtime para aceitar uma associação ainda não registrada; catalogue a associação detectada.
- A exclusão de um tenant pode remover sua base dedicada somente após a confirmação integral. A exclusão de um usuário nunca deve excluir uma base de dados; deve remover o usuário, sua pessoa associada, seus contatos e apenas os demais registros listados no manifesto. Pessoas protegidas ou compartilhadas com outro usuário devem bloquear esse fluxo.
- Preserve as proteções de registros especiais e os catálogos globais definidos pelos services. Inclua testes de manifesto, proteção e rollback para cada novo módulo Tenant Aware.
- Um CRUD Tenant Aware não está concluído sem testes aplicáveis de manifesto, remoção e rollback, incluindo os armazenamentos não relacionais que ele criar.

## Comportamento frontend

- Siga os padrões existentes de UI baseados em Bootstrap.
- Use Bootstrap Icons já utilizados pelo projeto em botões de ação.
- Mantenha blocos repetíveis visualmente consistentes com o padrão `people-repeat-item`.
- Para modais, envie formulários AJAX com `fetch()` e inclua:
  `Accept: application/json` e `X-Requested-With: XMLHttpRequest`.
- Mantenha controles desabilitados ou somente leitura quando uma tela exibir dados relacionados que não devem ser alterados pelo formulário atual.

## Validação e verificação

- Após editar arquivos PHP, execute `php -l` nos arquivos PHP alterados.
- No `manager`, execute `node --check caminho/do/arquivo.js` para verificar a sintaxe de cada arquivo JavaScript criado ou alterado.
- Para mudanças em JavaScript, valide o comportamento da tela afetada no navegador quando possível.
- Atualize versões de cache (`?v={numero}`) ao alterar JS ou CSS específico de view.
- Prefira verificações manuais focadas no fluxo alterado em vez de testes amplos sem relação com a mudança.

## Mensagens de áudio no chat

O chat interno do Manager e o suporte (cliente e atendente) usam mensagens de
áudio gravadas. O botão **Gravar áudio** permite parar, ouvir, descartar e enviar
a gravação. O limite de gravação é de 3 minutos e o arquivo pode ter até 4 MB.
As mensagens de texto continuam disponíveis. A gravação usa o microfone apenas
após o clique e depende de HTTPS, com exceção de `localhost`.

Para atualizar um banco existente, aplique uma vez na **base central**:

```sh
mariadb -u SEU_USUARIO -p manager_main < public/database/migrations/20261211_chat_message_audio.sql
```

Execute o comando a partir de `manager_main/`. A migração é aditiva e pode ser
repetida. Os schemas dos tenants não mudam. O dump central já inclui a tabela;
no Compose, instalações novas também recebem `mariadb-init/10-manager-main.sql`.
Depois de atualizar os arquivos dos três projetos, reinicie o processo WebSocket
de suporte (no Compose: `docker compose restart support-chat`).

O PHP precisa de `fileinfo`, `upload_max_filesize` e `post_max_size` superiores
a 4 MB; o Nginx deve aceitar o arquivo mais o formulário (`client_max_body_size`
de pelo menos `5m`). A configuração de produção deste guia já usa 100 MB.
Os formatos são escolhidos entre MP4, WebM e Ogg conforme o navegador.

Os áudios ficam na tabela central `chat_message_audio`, incluída no backup do
banco, e são servidos por uma rota autenticada com suporte a reprodução e busca
por intervalo. O cliente só acessa suas conversas e o chat interno exige vínculo
como participante no tenant ativo. O histórico de suporte permanece disponível
aos perfis root. Excluir uma conversa remove seus áudios por chave estrangeira.
Uploads que não viram mensagens expiram em uma hora e são recolhidos nos próximos
uploads. Repetir um envio com o mesmo token reutiliza a mensagem já persistida.

Validação (sem usar o microfone nem alterar mensagens existentes):

```sh
node manager_main/tests/chat_audio_recorder_test.js
docker compose exec -T php php manager_main/tests/chat_audio_test.php
```

Execute os testes a partir de `src/`. O teste de banco usa tabelas temporárias da
conexão e cobre os dois canais, texto existente, falha parcial, reenvio e acesso
permitido/negado em dois tenants.
