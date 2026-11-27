<?php
/**
 * Backup lógico do banco: gera um arquivo .sql compactado e CRIPTOGRAFADO.
 *
 *   php database/backup.php            backup diário
 *   php database/backup.php --email    backup + envio da cópia criptografada para 'backup_email' (semanal)
 *
 * Agende no cron (ex.: todo dia às 3h). Os arquivos vão para a pasta 'backup_dir' do config.php
 * (padrão: pasta "backups-plantoes" ao lado da pasta do sistema, fora do site) e os mais antigos
 * que 'backup_dias' (padrão 30) são apagados. Restaurar: php database/restaurar.php <arquivo>
 */
if (PHP_SAPI !== 'cli') {
    exit('Somente pela linha de comando.');
}
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/backup.php';

try {
    $arquivo = gerar_backup();
    echo 'Backup gerado: ' . $arquivo . ' (' . round(filesize($arquivo) / 1024, 1) . " KB)\n";
    testar_backup($arquivo); // confere se o arquivo gerado abre corretamente
    if (in_array('--email', $argv, true)) {
        enviar_backup_por_email($arquivo);
        echo 'Cópia enviada para ' . cfg('backup_email') . "\n";
    }
    $removidos = limpar_backups_antigos();
    if ($removidos) {
        echo "Backups antigos removidos: $removidos\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'ERRO no backup: ' . $e->getMessage() . "\n");
    exit(1);
}
