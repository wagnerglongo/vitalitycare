<?php
/**
 * Gera uma chave de criptografia nova para o config.php ('chave').
 *
 *   php database/gerar-chave.php
 *
 * ATENÇÃO: guarde a chave num lugar seguro FORA do servidor (gerenciador de senhas).
 * Sem ela, os dados criptografados e os backups não podem ser lidos.
 * Nunca troque a chave de um sistema em uso: os dados já gravados ficariam ilegíveis.
 */
if (PHP_SAPI !== 'cli') {
    exit('Somente pela linha de comando.');
}
ini_set('display_errors', '1');
echo 'PHP ' . PHP_VERSION . ' · sodium: ' . (extension_loaded('sodium') ? 'ok' : 'NÃO INSTALADO (o sistema precisa dele)') . PHP_EOL;
echo 'Chave: ' . base64_encode(random_bytes(32)) . PHP_EOL;
