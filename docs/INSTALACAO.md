# Guia de instalação

Este guia é para a equipe de TI que vai instalar o **Controle de Plantões** em produção.
Ele cobre os requisitos, as opções de servidor, a instalação passo a passo e o checklist de segurança antes de liberar o uso.

Documentos relacionados:

- [Documentação técnica](DOCUMENTACAO-TECNICA.md): arquitetura, banco de dados, perfis e auditoria
- [Backup e restauração](BACKUP-E-RESTAURACAO.md)
- [Segurança e LGPD](SEGURANCA-E-LGPD.md)

---

## 1. Requisitos

| Item | Mínimo | Observação |
| --- | --- | --- |
| PHP | 8.1 ou superior | Extensões `pdo_mysql`, `mbstring`, `sodium` (criptografia), `zip` (exportação para Excel) e `session` |
| Banco de dados | MySQL 5.7+ / 8.x ou MariaDB 10.4+ | Charset `utf8mb4` |
| Servidor web | Apache 2.4 (recomendado) ou Nginx | No Apache, `AllowOverride All` e os módulos `mod_alias` e `mod_headers` |
| HTTPS | Certificado SSL válido | Obrigatório em produção (ver item 6) |
| Espaço em disco | ~5 MB para o sistema | O banco cresce conforme o uso; reserve espaço para backups |

O sistema não usa framework, Composer, Node.js nem serviços externos. Não há chamadas para APIs de terceiros: todos os dados ficam apenas no banco configurado.

## 2. Onde instalar

Escolha **antes** de instalar, porque isso define quem consegue acessar o sistema.

| Opção | Acesso pelo celular fora da empresa | Indicado para |
| --- | --- | --- |
| **A. Servidor na internet** (hospedagem, VPS ou servidor da empresa publicado com domínio e HTTPS) | Sim, de qualquer lugar | Uso normal do sistema, inclusive lançamentos pelo celular |
| **B. Servidor interno** (máquina na rede da empresa, sem publicação na internet) | Não, só dentro da rede (Wi-Fi/cabo) ou por VPN | Quando a política da empresa não permite servidor exposto |

Pontos de atenção da opção B:

- O servidor precisa ficar **ligado o tempo todo** para que o sistema funcione.
- Celulares só acessam conectados à rede da empresa ou a uma VPN configurada pela TI.
- Use um IP fixo na rede (ou um nome no DNS interno) para o endereço não mudar.
- Não instale em um computador de uso pessoal: use um servidor ou máquina dedicada.

## 3. Instalação passo a passo

### 3.1. Banco de dados

Crie um banco e um usuário exclusivos para o sistema, com senha forte. Exemplo no MySQL:

```sql
CREATE DATABASE controle_plantoes CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'plantoes'@'localhost' IDENTIFIED BY 'TROQUE-POR-UMA-SENHA-FORTE';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP ON controle_plantoes.* TO 'plantoes'@'localhost';
FLUSH PRIVILEGES;
```

As permissões `CREATE`, `ALTER`, `INDEX` e `DROP` são usadas pela criação e pelas atualizações automáticas das tabelas (item 7). Não use o usuário `root` do banco.

Em hospedagem com painel (hPanel, cPanel etc.), crie o banco e o usuário pela tela de **Bancos de dados MySQL** e anote host, nome do banco, usuário e senha.

### 3.2. Arquivos

Copie todo o conteúdo do repositório para a pasta pública do site (por exemplo `/var/www/plantoes` ou `public_html/plantoes`).

Não é preciso enviar a pasta `.git`, o `docker-compose.yml` nem o `Dockerfile` para produção.

### 3.3. Configuração

Copie `config.example.php` para `config.php` e preencha:

```php
<?php
return [
    'app_name' => 'Controle de Plantões',
    'empresa'  => 'Nome da empresa',      // aparece no topo do sistema
    'timezone' => 'America/Sao_Paulo',
    'db' => [
        'driver' => 'mysql',
        'host'   => 'localhost',
        'name'   => 'controle_plantoes',
        'user'   => 'plantoes',
        'pass'   => 'SENHA-DO-BANCO',
        'sqlite' => __DIR__ . '/database/demo.sqlite',
    ],
];
```

Depois, gere a **chave de criptografia** e coloque no `config.php`:

```bash
php database/gerar-chave.php
```

```php
    'chave' => 'COLE-AQUI-A-CHAVE-GERADA',
    'forcar_https' => true,
    'sessao_inatividade_minutos' => 720,
    'backup_dir' => '/home/usuario/backups-plantoes',   // fora da pasta pública
    'backup_dias' => 30,
```

> **Guarde a chave fora do servidor** (gerenciador de senhas da empresa). Ela protege os dados bancários, as observações e os backups. **Sem a chave, esses dados não podem ser recuperados.** Nunca troque a chave de um sistema em uso.

Com MySQL, o sistema não abre sem a chave configurada.

Importante:

- O `driver` precisa ser `mysql`. Sem `config.php`, o sistema cai no modo demonstração com SQLite, que **não deve ser usado em produção**.
- O `config.php` contém a senha do banco: ele já está fora do Git (`.gitignore`) e bloqueado para acesso pela web (`.htaccess`). Restrinja a permissão do arquivo para o usuário do servidor web (ex.: `chmod 640 config.php`).
- Como alternativa ao `config.php`, as mesmas opções podem vir de variáveis de ambiente: `DB_DRIVER`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `APP_NAME` e `APP_EMPRESA`.

### 3.4. Servidor web

**Apache:** o sistema já traz os arquivos `.htaccess` que bloqueiam as pastas internas (`app`, `database`, `docs`, `.git`), o `config.php` e a listagem de diretórios. Garanta que o virtual host tenha `AllowOverride All`.

**Nginx:** o Nginx não lê `.htaccess`. Inclua as regras equivalentes no `server`:

```nginx
root /var/www/plantoes;
index index.php;

location ~ ^/(app|database|\.git)(/|$) { return 404; }
location ~ ^/(config\.php|config\.example\.php|docker-compose\.yml|Dockerfile|README\.md|\.gitignore)$ { deny all; }
location ~ ^/docs(/|$) { deny all; }

add_header X-Content-Type-Options "nosniff" always;
add_header X-Frame-Options "SAMEORIGIN" always;
add_header Referrer-Policy "same-origin" always;

location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;   # ajuste para a sua versão do PHP-FPM
}
```

Depois da instalação, confira que estes endereços **não** abrem (devem dar 403 ou 404):
`/config.php`, `/app/bootstrap.php`, `/database/seed.php`.

### 3.5. Primeiro acesso

**Opção recomendada (pela linha de comando/SSH):** crie o administrador antes de publicar.

```bash
php database/zerar.php --admin-email=admin@empresa.com.br --admin-nome="Nome do responsável" --confirmo
```

O comando cria as tabelas, apaga qualquer dado existente (inclusive de demonstração) e cria **só o administrador**, com uma senha temporária exibida na tela. O administrador troca a senha em **Minha conta** e cadastra o restante pelo sistema.

**Opção pelo navegador:**

1. Abra o endereço do sistema no navegador.
2. As tabelas são criadas automaticamente no primeiro acesso.
3. Como ainda não há usuários, a tela pede para **criar o administrador** (nome, e-mail e senha de no mínimo 8 caracteres).

> **Faça o primeiro acesso logo após publicar.** Enquanto o administrador não for criado, quem abrir o endereço primeiro consegue criá-lo. Se preferir, instale com o acesso restrito (por IP ou rede interna) até concluir este passo.

4. Entre com o administrador e cadastre os demais usuários em **Usuários**, cada um com o perfil adequado.
5. Cadastre pacientes e colaboradores (ou deixe para fazer na hora do lançamento).

**Não rode `php database/seed.php --demo` em produção:** esse comando apaga todos os dados e cria usuários de demonstração.

## 4. Instalação com Docker (opcional)

O `Dockerfile` gera uma imagem com PHP 8.3 + Apache. O `docker-compose.yml` do repositório é para **ambiente local de teste**: usa senhas fixas e monta a pasta do código como volume.

Para produção com Docker:

- troque as senhas do `docker-compose.yml` por valores fortes (de preferência em um arquivo `.env` fora do repositório);
- não exponha a porta do MySQL;
- coloque um proxy reverso com HTTPS na frente (Nginx, Traefik, Caddy etc.);
- mantenha o volume `dados` do MySQL incluído na rotina de backup.

## 5. Atalho no celular

O sistema funciona como aplicativo instalável (PWA). A tela de login ensina o usuário a adicionar o atalho à tela inicial no Android e no iPhone. O atalho só funciona com HTTPS.

## 6. Checklist de segurança antes de liberar o uso

- [ ] HTTPS ativo, com certificado válido, e acesso por `http://` redirecionado para `https://`
- [ ] `config.php` com `driver => 'mysql'` e senha forte do banco
- [ ] Chave de criptografia gerada, configurada e **guardada fora do servidor**
- [ ] `forcar_https => true`
- [ ] Cron: `backup.php` diário, `backup.php --email` semanal e `testar-backup.php` mensal
- [ ] Uma restauração de teste feita
- [ ] `/config.php`, `/app/...` e `/database/...` retornando 403/404 no navegador
- [ ] Administrador criado logo após a publicação
- [ ] Usuários cadastrados com o perfil mínimo necessário e senhas individuais (sem login compartilhado)
- [ ] MySQL sem acesso externo (porta 3306 fechada para a internet)
- [ ] Rotina de backup configurada e **testada** (ver [Backup e restauração](BACKUP-E-RESTAURACAO.md))
- [ ] Sistema operacional, PHP, servidor web e MySQL com atualizações de segurança em dia
- [ ] Pasta `docs/`, `.git`, `Dockerfile` e `docker-compose.yml` fora da pasta pública ou bloqueados

## 7. Atualização de versão

1. Faça um backup do banco e dos arquivos.
2. Substitua os arquivos do sistema pelos da nova versão, **mantendo o `config.php`**.
3. Abra o sistema no navegador: o banco é atualizado sozinho no primeiro acesso (`app/schema.php`, controle pela tabela `sistema`, chave `versao`).

Também é possível atualizar o banco pela linha de comando, sem dados de demonstração:

```bash
php database/seed.php
```

## 8. Problemas comuns

| Sintoma | Causa provável | Solução |
| --- | --- | --- |
| Sistema abre com dados de demonstração | Falta o `config.php` ou `driver` está `sqlite` | Criar o `config.php` com `driver => 'mysql'` |
| Erro de conexão com o banco | Host, usuário ou senha incorretos | Conferir os dados no `config.php` |
| "Sessão expirada. Volte e tente novamente." | Formulário aberto por muito tempo ou cookie bloqueado | Recarregar a página e enviar de novo |
| Acentos trocados | Banco criado sem `utf8mb4` | Criar o banco com `CHARACTER SET utf8mb4` |
| `/config.php` abre no navegador | Servidor ignorando `.htaccess` (Nginx ou `AllowOverride None`) | Aplicar as regras do item 3.4 |
| Atalho no celular não aparece | Site sem HTTPS | Ativar o certificado SSL |
