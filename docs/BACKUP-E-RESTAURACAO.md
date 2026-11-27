# Backup e restauração

Todos os dados do sistema ficam **somente no banco de dados MySQL/MariaDB** configurado no `config.php`.
Os arquivos do sistema (código) não guardam dados de pacientes, colaboradores ou plantões.

O sistema tem um **backup lógico próprio**, criptografado, que roda pelo cron. Ele é a cópia principal.
O backup do painel da hospedagem (quando existir) é uma segunda camada.

---

## 1. Backup lógico do sistema

```bash
php database/backup.php
```

- Exporta todas as tabelas, compacta (gzip) e **criptografa** o arquivo com a chave do `config.php` (libsodium).
- Os dados bancários e as observações continuam criptografados dentro do backup.
- Grava em `backup_dir` (configuração), que deve ficar **fora da pasta pública** do site. Padrão: pasta `backups-plantoes` ao lado da pasta do sistema.
- Apaga sozinho os backups mais antigos que `backup_dias` (padrão 30 dias).
- Nome do arquivo: `plantoes_AAAA-MM-DD_HHMMSS.json.gz.enc`.

### Agendar todo dia (cron)

**Hostinger (hPanel):** Avançado → Cron Jobs → "Personalizado", frequência diária (ex.: 3h), comando:

```
/usr/bin/php /home/USUARIO/domains/DOMINIO/public_html/database/backup.php
```

**Linux (crontab -e):**

```
0 3 * * * /usr/bin/php /var/www/plantoes/database/backup.php >> /var/log/backup-plantoes.log 2>&1
```

## 2. Cópia fora do servidor (semanal, automática)

Um backup que fica só no servidor se perde junto com ele. Configure `backup_email` no `config.php` e agende uma vez por semana:

```
/usr/bin/php .../database/backup.php --email
```

O backup é gerado, conferido e enviado como anexo para o e-mail configurado. Use uma caixa de e-mail exclusiva para isso. Se preferir, copie também manualmente para outro lugar (nuvem da empresa ou mídia externa).

O arquivo já sai criptografado: pode ser guardado em nuvem sem expor os dados. **Guarde a chave separada dos backups.**

## 3. Restauração

```bash
php database/restaurar.php /caminho/plantoes_AAAA-MM-DD_HHMMSS.json.gz.enc --confirmo
```

- **Substitui todos os dados atuais** pelos do backup. Se precisar, gere um backup do estado atual antes.
- Exige a **mesma chave** usada para gerar o backup. Com outra chave, a restauração é recusada e nada é alterado.
- Funciona entre MySQL e MariaDB e entre versões do sistema: depois de restaurar, o banco é atualizado sozinho.

### Teste de restauração

```bash
php database/testar-backup.php
```

Abre o backup mais recente, confere se está íntegro e mostra quantos registros tem cada tabela, **sem alterar o banco**. O resultado fica registrado na Auditoria. Agende mensalmente no cron. Todo backup gerado também já é conferido logo após ser criado.

Uma vez por trimestre, faça também uma restauração completa em um banco separado, para ter certeza do processo.

## 4. Backup com mysqldump (complementar)

Se a TI quiser também uma cópia no formato SQL padrão:

```bash
mysqldump --single-transaction --default-character-set=utf8mb4 -u USUARIO -p NOME_DO_BANCO | gzip > plantoes.sql.gz
```

Nesse formato os campos criptografados continuam criptografados, e a chave continua sendo necessária para lê-los no sistema.

## 5. Exportações pelo próprio sistema

Usuários com permissão podem exportar planilhas Excel (controle mensal e lançamentos).
Essas exportações **não substituem o backup**: não trazem todas as tabelas e saem do sistema **sem criptografia**. Trate esses arquivos como confidenciais.
