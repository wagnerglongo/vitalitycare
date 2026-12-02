<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/layout.php';

// modo manutenção (config 'manutencao' => true): sistema fora do ar com aviso
if (cfg('manutencao', false)) {
    http_response_code(503);
    header('Retry-After: 3600');
    exit('<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Em manutenção</title><div style="font-family:sans-serif;max-width:420px;margin:15vh auto;text-align:center"><h1>Sistema em manutenção</h1><p>Estamos fazendo uma atualização programada. Tente novamente em alguns minutos.</p></div>');
}
exigir_chave_configurada();
garantir_banco();

$rotas = ['login', 'sair', 'inicio', 'plantoes', 'plantao', 'controle', 'pagamentos', 'pacientes', 'colaboradores', 'conta', 'exportar', 'usuarios', 'auditoria', 'dados', 'fechamento', 'categorias', 'importar', 'folha', 'totalpass'];
$p = $_GET['p'] ?? 'inicio';
if (!in_array($p, $rotas, true)) {
    $p = 'inicio';
}

require __DIR__ . "/app/pages/$p.php";
