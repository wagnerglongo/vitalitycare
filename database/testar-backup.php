<?php
/**
 * Teste de restauração: abre o backup mais recente (ou o informado), confere se está íntegro
 * e mostra quantos registros tem cada tabela. NÃO altera o banco.
 *
 *   php database/testar-backup.php [arquivo]
 *
 * Agende mensalmente no cron e guarde a saída como registro do teste.
 */
if (PHP_SAPI !== 'cli') {
    exit('Somente pela linha de comando.');
}
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/backup.php';

try {
    $arquivo = $argv[1] ?? ultimo_backup();
    if (!$arquivo || !is_file($arquivo)) {
        throw new RuntimeException('Nenhum backup encontrado.');
    }
    $contagem = testar_backup($arquivo);
    echo 'OK ' . date('Y-m-d H:i:s') . ' — ' . basename($arquivo) . "\n";
    foreach ($contagem as $t => $n) {
        echo "  $t: $n\n";
    }
    auditar('testou', 'sistema', null, 'Teste de restauração do backup ' . basename($arquivo) . ': OK');
} catch (Throwable $e) {
    fwrite(STDERR, 'FALHA no teste do backup: ' . $e->getMessage() . "\n");
    exit(1);
}
