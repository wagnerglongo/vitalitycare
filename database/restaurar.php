<?php
/**
 * Restaura um backup gerado por database/backup.php.
 *
 *   php database/restaurar.php /caminho/plantoes_AAAA-MM-DD_HHMMSS.sql.gz.enc --confirmo
 *
 * SUBSTITUI todos os dados atuais pelos do backup. Exige a mesma chave do config.php
 * usada para gerar o backup. Faça um backup do estado atual antes, se precisar.
 */
if (PHP_SAPI !== 'cli') {
    exit('Somente pela linha de comando.');
}
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/backup.php';

$arquivo = $argv[1] ?? '';
if (!is_file($arquivo) || !in_array('--confirmo', $argv, true)) {
    exit("Uso: php database/restaurar.php <arquivo do backup> --confirmo\n(Os dados atuais serão substituídos.)\n");
}
try {
    $n = restaurar_backup($arquivo);
    echo "Backup restaurado ($n comandos executados).\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERRO na restauração: ' . $e->getMessage() . "\n");
    exit(1);
}
