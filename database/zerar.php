<?php
/**
 * Prepara o sistema para PRODUÇÃO: apaga todos os dados (inclusive os de demonstração)
 * e cria somente o usuário administrador, com uma senha temporária.
 *
 *   php database/zerar.php --admin-email=fulano@empresa.com.br --admin-nome="Nome" --confirmo
 *
 * Sem --admin-email, não cria usuário: o primeiro acesso pelo navegador pede para criar o administrador.
 */
if (PHP_SAPI !== 'cli') {
    exit('Somente pela linha de comando.');
}
require __DIR__ . '/../app/bootstrap.php';

$opc = getopt('', ['admin-email:', 'admin-nome:', 'confirmo']);
if (!isset($opc['confirmo'])) {
    exit("ATENÇÃO: apaga TODOS os dados do sistema.\nUso: php database/zerar.php --admin-email=email --admin-nome=\"Nome\" --confirmo\n");
}
exigir_chave_configurada();
garantir_banco();

foreach (['auditoria', 'tentativas_login', 'plantoes', 'pacientes', 'colaboradores', 'usuarios'] as $t) {
    db()->exec("DELETE FROM $t");
}
echo "Dados apagados.\n";

$email = mb_strtolower(trim((string) ($opc['admin-email'] ?? '')));
if ($email !== '') {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        exit("E-mail inválido: $email\n");
    }
    $nome = trim((string) ($opc['admin-nome'] ?? 'Administrador'));
    $senha = substr(strtr(base64_encode(random_bytes(12)), '+/=', 'xyz'), 0, 14);
    q('INSERT INTO usuarios (nome, email, senha_hash, perfil, ativo, criado_em) VALUES (?,?,?,?,1,?)',
        [$nome, $email, password_hash($senha, PASSWORD_DEFAULT), 'admin', date('Y-m-d H:i:s')]);
    $id = (int) db()->lastInsertId();
    auditar('criou', 'usuario', $id, "Sistema preparado para produção: criou o administrador $nome ($email)", $id);
    echo "Administrador criado: $email\nSenha temporária: $senha\n(Peça para trocar em Minha conta no primeiro acesso.)\n";
} else {
    echo "Nenhum usuário criado: abra o sistema no navegador e crie o administrador.\n";
}
