# Controle de Plantões — VitalityCare

Sistema web para lançar e controlar plantões/atendimentos por paciente e colaborador, com fechamento de pagamentos. Desenvolvido pela [WGL Software](https://wglsoftware.com).

PHP 8.1+ e MySQL, sem framework e sem dependências (roda em hospedagem compartilhada como a Hostinger).

## Documentação

| Documento | Para quem |
| --- | --- |
| [Guia de instalação](docs/INSTALACAO.md) | TI que vai instalar em produção: requisitos, servidor, configuração, primeiro acesso e checklist de segurança |
| [Documentação técnica](docs/DOCUMENTACAO-TECNICA.md) | Quem vai manter o sistema: arquitetura, banco de dados, perfis, auditoria e migrações |
| [Backup e restauração](docs/BACKUP-E-RESTAURACAO.md) | TI: backup manual e automático, boas práticas e restauração |
| [Segurança e LGPD](docs/SEGURANCA-E-LGPD.md) | TI e encarregado de dados: dados tratados, proteções do sistema e responsabilidades |

## Funcionalidades

- **Usuários com perfis** (quem acessa o sistema): Administrador (tudo, inclusive usuários e auditoria), Operador (lança, vê tudo, controle, pagamentos e cadastros) e Somente lançamento (lança e vê o que ele mesmo lançou).
- **Colaboradores** (quem faz os plantões): cadastro sem login, com nome, Pix, banco, agência e conta.
- **Lançamento pelo celular**: busca de paciente e de colaborador pelo nome (com cadastro rápido de novos), vários dias de uma vez, turnos Diurno, Noturno, Meio diurno e Meio noturno (meio = metade do valor) e valor preenchido com o padrão do paciente.
- **"Eu já paguei"**: quando um usuário paga o colaborador do próprio bolso, o plantão fica pago e entra em **Ressarcimentos**.
- **Controle mensal no formato da planilha**: um bloco por paciente (data + turno, colaborador, valor, total), destaque para valores fora do padrão e **exportação para Excel no mesmo layout**.
- **Pagamentos**: mostra tudo o que está a pagar (sem data pré-definida), com filtros por banco, colaborador, período (do plantão ou do lançamento) e atalhos (esta semana, este mês, mês passado), resumo por banco e "marcar como pago" em lote.
- **Auditoria**: registro de lançamentos, edições (com o que mudou), exclusões, pagamentos, ressarcimentos, cadastros e acessos; histórico também na tela de cada plantão.
- **Visão geral**: totais do mês, pago x pendente, por colaborador, por paciente, pendências por banco e ressarcimentos, e evolução de 6 meses.
- **Valor padrão guardado em cada plantão**: mudar o valor do paciente não altera nem marca em vermelho os plantões antigos.
- **Atalho no celular**: a tela de login ensina a adicionar à tela inicial (Android e iPhone).

## Rodar a demonstração (dados fictícios)

```bash
php database/seed.php --demo
php -S localhost:8000
```

Acesse http://localhost:8000. Sem `config.php` o sistema usa SQLite local (`database/demo.sqlite`).
Usuários da demonstração, todos com a senha `demo1234`: `admin@demo.com` (Administrador), `recepcao@demo.com` (Operador) e `lancamento@demo.com` (Somente lançamento).

Com Docker e MySQL: `docker compose up -d` e depois `docker compose exec app php database/seed.php --demo` (http://localhost:8080).

## Publicar na Hostinger

1. Crie um banco MySQL no hPanel e anote nome, usuário e senha.
2. Envie os arquivos do repositório para a pasta do domínio/subdomínio (`public_html/...`).
3. Copie `config.example.php` para `config.php` e preencha: `driver => 'mysql'`, host, nome, usuário e senha do banco, o nome do cliente em `empresa`, a `chave` (gerada com `php database/gerar-chave.php`) e `forcar_https => true`.
4. Pelo terminal (SSH), rode `php database/zerar.php --admin-email=... --admin-nome="..." --confirmo` para criar só o administrador (ou abra o endereço no navegador e crie o administrador no primeiro acesso).
5. Ative o SSL (https) no hPanel e agende o backup diário em Cron Jobs: `/usr/bin/php .../database/backup.php`.

Não rode `seed.php --demo` em produção: ele apaga os dados e cria usuários de demonstração.

## Atualização de versão

O banco é criado e atualizado sozinho no primeiro acesso depois de enviar os arquivos novos (`app/schema.php`).
Na atualização para a versão 2, quem era colaborador com login virou cadastro de colaborador (sem login), os plantões foram mantidos e os logins antigos desses colaboradores ficaram **inativos** (reative em Usuários se algum deles também for usuário).

## Estrutura

```
index.php            roteador (index.php?p=pagina)
app/bootstrap.php    configuração, banco, sessão, permissões, auditoria e utilidades
app/schema.php       tabelas e migrações automáticas
app/consultas.php    consultas compartilhadas (filtros, controle do mês)
app/layout.php       cabeçalho, menus e rodapé
app/pages/           uma página por arquivo
app/Xlsx.php         gerador de .xlsx
assets/              CSS, JS e ícones
database/seed.php    criação das tabelas e dados de demonstração
```

## Produção

1. `php database/gerar-chave.php` e coloque a chave em `config.php` (guarde uma cópia fora do servidor).
2. `php database/zerar.php --admin-email=... --admin-nome="..." --confirmo` (apaga a demonstração e cria só o administrador).
3. Agende `php database/backup.php` no cron (diário).

Detalhes no [Guia de instalação](docs/INSTALACAO.md).

## Segurança

Dados bancários e observações criptografados no banco (libsodium), backup lógico criptografado, trava de login por IP/e-mail, sessão com expiração por inatividade, HTTPS forçado com HSTS e CSP restrita, senhas com `password_hash`, consultas preparadas (PDO), proteção CSRF nos formulários, sessão com cookie `HttpOnly`/`SameSite`, pastas internas bloqueadas por `.htaccess` e `config.php` fora do Git.
