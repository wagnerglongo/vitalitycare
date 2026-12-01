<?php
declare(strict_types=1);

/**
 * Backup lógico: exporta todas as tabelas (JSON), compacta (gzip) e criptografa (libsodium).
 * Os campos que já são criptografados no banco continuam criptografados dentro do backup.
 */

const BACKUP_MAGICO = "PLTBKP1\n";
const BACKUP_TABELAS = ['sistema', 'categorias', 'tabela_valores', 'usuarios', 'colaboradores', 'pacientes', 'plantoes', 'auditoria'];

function pasta_backup(): string
{
    $pasta = (string) cfg('backup_dir', dirname(__DIR__, 2) . '/backups-plantoes');
    if (!is_dir($pasta) && !mkdir($pasta, 0700, true)) {
        throw new RuntimeException("Não foi possível criar a pasta de backup: $pasta");
    }
    return rtrim($pasta, '/');
}

/** Chave própria dos backups, derivada da chave principal. */
function chave_backup(): string
{
    $chave = chave_cripto();
    if ($chave === null) {
        throw new RuntimeException('Configure a chave de criptografia no config.php antes de gerar backups.');
    }
    return sodium_crypto_generichash('backup-controle-plantoes', $chave, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

function gerar_backup(): string
{
    $dados = ['formato' => 'controle-plantoes-backup', 'versao_banco' => versao_banco(), 'gerado_em' => date('c'), 'tabelas' => []];
    foreach (BACKUP_TABELAS as $t) {
        $st = db()->prepare("SELECT * FROM $t");
        $st->execute();
        $linhas = [];
        while ($l = $st->fetchBruto()) { // valores como estão gravados (sem descriptografar)
            $linhas[] = $l;
        }
        $dados['tabelas'][$t] = $linhas;
    }
    $json = json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $conteudo = BACKUP_MAGICO . $nonce . sodium_crypto_secretbox(gzencode($json, 9), $nonce, chave_backup());

    $arquivo = pasta_backup() . '/plantoes_' . date('Y-m-d_His') . '.json.gz.enc';
    if (file_put_contents($arquivo, $conteudo, LOCK_EX) === false) {
        throw new RuntimeException("Não foi possível gravar $arquivo");
    }
    chmod($arquivo, 0600);
    return $arquivo;
}

function ler_backup(string $arquivo): array
{
    $conteudo = (string) file_get_contents($arquivo);
    if (!str_starts_with($conteudo, BACKUP_MAGICO)) {
        throw new RuntimeException('Arquivo não é um backup do Controle de Plantões.');
    }
    $resto = substr($conteudo, strlen(BACKUP_MAGICO));
    $gz = sodium_crypto_secretbox_open(
        substr($resto, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($resto, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        chave_backup()
    );
    if ($gz === false) {
        throw new RuntimeException('Não foi possível abrir o backup: a chave do config.php não é a mesma usada para gerá-lo, ou o arquivo está corrompido.');
    }
    $dados = json_decode((string) gzdecode($gz), true, 512, JSON_THROW_ON_ERROR);
    if (($dados['formato'] ?? '') !== 'controle-plantoes-backup') {
        throw new RuntimeException('Formato de backup desconhecido.');
    }
    return $dados;
}

/** Substitui os dados atuais pelos do backup. Devolve o número de linhas restauradas. */
function restaurar_backup(string $arquivo): int
{
    $dados = ler_backup($arquivo);
    garantir_banco();
    $n = 0;
    db()->beginTransaction();
    try {
        foreach (array_reverse(BACKUP_TABELAS) as $t) {
            db()->exec("DELETE FROM $t");
        }
        foreach (BACKUP_TABELAS as $t) {
            foreach ($dados['tabelas'][$t] ?? [] as $linha) {
                $cols = array_keys($linha);
                $sql = "INSERT INTO $t (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
                q($sql, array_values($linha));
                $n++;
            }
        }
        semear_categorias(); // backup antigo, de antes das categorias
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    // backup de versão anterior: atualiza a estrutura e criptografa o que estiver em texto puro
    q('DELETE FROM sistema WHERE chave = ?', ['versao']);
    q('INSERT INTO sistema (chave, valor) VALUES (?, ?)', ['versao', (string) ($dados['versao_banco'] ?? 0)]);
    garantir_banco();
    cifrar_campos_existentes();
    return $n;
}

function limpar_backups_antigos(): int
{
    $dias = (int) cfg('backup_dias', 30);
    $n = 0;
    foreach (glob(pasta_backup() . '/plantoes_*.json.gz.enc') ?: [] as $f) {
        if (filemtime($f) < time() - $dias * 86400) {
            unlink($f);
            $n++;
        }
    }
    return $n;
}

/** Envia o backup (já criptografado) por e-mail, como cópia fora do servidor. */
function enviar_backup_por_email(string $arquivo): void
{
    $para = (string) cfg('backup_email', '');
    if (!filter_var($para, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException("Configure 'backup_email' no config.php para enviar a cópia por e-mail.");
    }
    $nome = basename($arquivo);
    $limite = 'b' . bin2hex(random_bytes(12));
    $sistema = (string) cfg('app_name', 'Controle de Plantões');
    $assunto = '=?UTF-8?B?' . base64_encode("[$sistema] Backup semanal " . date('d/m/Y')) . '?=';
    $corpo = "--$limite\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n"
        . "Cópia semanal do backup do $sistema (" . (string) cfg('empresa', '') . ").\r\n"
        . "O arquivo está criptografado e só pode ser aberto com a chave do sistema e o script database/restaurar.php.\r\n\r\n"
        . "--$limite\r\nContent-Type: application/octet-stream; name=\"$nome\"\r\nContent-Transfer-Encoding: base64\r\n"
        . "Content-Disposition: attachment; filename=\"$nome\"\r\n\r\n"
        . chunk_split(base64_encode((string) file_get_contents($arquivo))) . "--$limite--\r\n";
    $cab = "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$limite\"";
    if (!mail($para, $assunto, $corpo, $cab)) {
        throw new RuntimeException('O servidor não conseguiu enviar o e-mail com o backup.');
    }
}

/** Confere se um backup abre e tem dados, sem alterar o banco. Devolve [tabela => linhas]. */
function testar_backup(string $arquivo): array
{
    $dados = ler_backup($arquivo);
    $contagem = [];
    foreach (BACKUP_TABELAS as $t) {
        if (!isset($dados['tabelas'][$t]) || !is_array($dados['tabelas'][$t])) {
            throw new RuntimeException("Backup incompleto: falta a tabela $t.");
        }
        $contagem[$t] = count($dados['tabelas'][$t]);
    }
    return $contagem;
}

function ultimo_backup(): ?string
{
    $lista = glob(pasta_backup() . '/plantoes_*.json.gz.enc') ?: [];
    rsort($lista);
    return $lista[0] ?? null;
}
