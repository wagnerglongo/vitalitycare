<?php
/**
 * Cria/atualiza o banco e, com --demo, popula dados FICTÍCIOS para demonstração.
 *
 *   php database/seed.php            só cria/atualiza as tabelas
 *   php database/seed.php --demo     tabelas + dados de demonstração (APAGA os dados atuais)
 *
 * Usuários da demonstração (senha de todos: demo1234):
 *   admin@demo.com (Administrador) · recepcao@demo.com (Operador) · lancamento@demo.com (Somente lançamento)
 */
if (PHP_SAPI !== 'cli') {
    exit('Somente pela linha de comando.');
}
require __DIR__ . '/../app/bootstrap.php';
garantir_banco();
echo "Banco pronto (versão " . VERSAO_BANCO . ").\n";

if (!in_array('--demo', $argv, true)) {
    exit;
}

foreach (['auditoria', 'plantoes', 'pacientes', 'colaboradores', 'usuarios'] as $t) {
    db()->exec("DELETE FROM $t");
}

$agora = date('Y-m-d H:i:s');
$hash = password_hash('demo1234', PASSWORD_DEFAULT);

$usuarios = [
    ['Administrador Demo', 'admin@demo.com', 'admin', null, null, null, null],
    ['Juliana Recepção', 'recepcao@demo.com', 'operador', 'Itaú', '0412', '33210-1', 'juliana@demo.com'],
    ['Paula Lançamento', 'lancamento@demo.com', 'lancador', 'Sicoob', '3021', '55441-2', '(17) 90000-0010'],
];
$uids = [];
foreach ($usuarios as [$nome, $email, $perfil, $banco, $ag, $conta, $pix]) {
    q('INSERT INTO usuarios (nome, email, senha_hash, perfil, ativo, banco, agencia, conta, pix, criado_em) VALUES (?,?,?,?,1,?,?,?,?,?)',
        [$nome, $email, $hash, $perfil, $banco, $ag, $conta, $pix, $agora]);
    $uids[] = (int) db()->lastInsertId();
}

$colaboradores = [
    ['Ana Clara Souza', 'ana.clara@demo.com', 'Sicoob', '3021', '12345-6'],
    ['Bruna Martins', '(17) 90000-0001', 'Nubank', '0001', '98765-4'],
    ['Carla Nogueira', '(17) 90000-0002', 'Caixa', '1234', '00012345-0'],
    ['Daniela Freitas', 'daniela@demo.com', 'Sicoob', '3021', '67890-1'],
    ['Elaine Couto', '(17) 90000-0003', 'Nubank', '0001', '44556-7'],
    ['Fernanda Reis', '(17) 90000-0004', null, null, null],
];
$cids = [];
foreach ($colaboradores as [$nome, $pix, $banco, $ag, $conta]) {
    q('INSERT INTO colaboradores (nome, pix, banco, agencia, conta, ativo, criado_em) VALUES (?,?,?,?,?,1,?)', [$nome, $pix, $banco, $ag, $conta, $agora]);
    $cids[] = (int) db()->lastInsertId();
}

$pacientes = [['José Almeida', 140], ['Marta Ribeiro', 150], ['Antônio Prado', 160], ['Lúcia Ferraz', 170], ['Helena Duarte', 150],
    ['Benedito Rocha', 150], ['Cecília Antunes', 160], ['Dirce Moreira', 140], ['Geraldo Pires', 170], ['Ivone Camargo', 150],
    ['Joaquim Teles', 160], ['Neusa Barbosa', 150], ['Osvaldo Lima', 140], ['Rosa Fagundes', 170], ['Sebastião Nunes', 160]];
$pids = [];
foreach ($pacientes as [$nome, $valor]) {
    q('INSERT INTO pacientes (nome, valor_plantao, ativo, criado_em) VALUES (?,?,1,?)', [$nome, $valor, $agora]);
    $pids[] = [(int) db()->lastInsertId(), $valor, $nome];
}
$nomeColab = array_combine($cids, array_column($colaboradores, 0));

// Plantões dos últimos 6 meses, com sorteio fixo (sempre gera os mesmos dados)
mt_srand(2026);
$hoje = date('Y-m-d');
$mesAtual = date('Y-m-01');
$n = 0;
for ($d = date('Y-m-01', strtotime('-5 months')); $d <= $hoje; $d = date('Y-m-d', strtotime("$d +1 day"))) {
    $ocupado = [];
    foreach ($pids as $i => [$pid, $valor, $pnome]) {
        foreach (['D', 'N'] as $base) {
            $chance = $i < 5 ? ($base === 'D' ? 38 : 14) : ($base === 'D' ? 9 : 3); // os 5 primeiros concentram a maior parte
            if (mt_rand(1, 100) > $chance) {
                continue;
            }
            $livres = array_values(array_diff($cids, $ocupado[$base] ?? []));
            if (!$livres) {
                continue;
            }
            $colab = $livres[mt_rand(0, count($livres) - 1)];
            $ocupado[$base][] = $colab;
            $turno = mt_rand(1, 12) === 1 ? 'M' . $base : $base;             // alguns meios plantões
            $padrao = round($valor * turno_fator($turno), 2);
            $v = $padrao + ($turno === 'N' && mt_rand(1, 4) === 1 ? 20 : 0);  // alguns noturnos com adicional
            $autor = $uids[[1, 1, 2, 2, 0][mt_rand(0, 4)]];
            $criado = "$d " . sprintf('%02d:%02d:00', mt_rand(7, 21), mt_rand(0, 59));

            $antigo = $d < $mesAtual;
            $pago = $antigo || ($d < date('Y-m-d', strtotime('-6 days')) && mt_rand(1, 2) === 1);
            $adiantado = mt_rand(1, 14) === 1 ? $uids[mt_rand(1, 2)] : null;    // usuário pagou do próprio bolso
            $ressarcido = $adiantado && $d < date('Y-m-d', strtotime('-20 days')) ? 1 : 0;
            if ($adiantado) {
                $pago = true;
            }
            $pagoEm = $pago ? date('Y-m-d H:i:s', strtotime("$criado +" . ($adiantado ? 0 : mt_rand(1, 9)) . ' days')) : null;
            $pagoPor = $pago ? ($adiantado ?: $uids[mt_rand(0, 1)]) : null;

            q('INSERT INTO plantoes (paciente_id, colaborador_id, data, turno, valor, valor_padrao, pago, pago_em, pago_por, adiantado_por,
                ressarcido, ressarcido_em, ressarcido_por, criado_por, criado_em) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$pid, $colab, $d, $turno, $v, $padrao, $pago ? 1 : 0, $pagoEm, $pagoPor, $adiantado,
                 $ressarcido, $ressarcido ? date('Y-m-d H:i:s', strtotime("$criado +12 days")) : null, $ressarcido ? $uids[0] : null, $autor, $criado]);
            $plid = (int) db()->lastInsertId();
            $desc = sprintf('%s · %s · %s %s · %s', $pnome, $nomeColab[$colab], date('d/m/Y', strtotime($d)), $turno, dinheiro($v));
            q('INSERT INTO auditoria (usuario_id, acao, entidade, entidade_id, descricao, ip, criado_em) VALUES (?,?,?,?,?,?,?)',
                [$autor, 'lançou', 'plantao', $plid, "Lançou $desc", '127.0.0.1', $criado]);
            if ($pago && !$adiantado) {
                q('INSERT INTO auditoria (usuario_id, acao, entidade, entidade_id, descricao, ip, criado_em) VALUES (?,?,?,?,?,?,?)',
                    [$pagoPor, 'pagou', 'plantao', $plid, "Marcou como pago: $desc", '127.0.0.1', $pagoEm]);
            }
            $n++;
        }
    }
}
cifrar_campos_existentes();
echo "Demonstração criada: " . count($usuarios) . " usuários, " . count($colaboradores) . " colaboradores, " . count($pacientes) . " pacientes, $n plantões.\n";
echo "Login: admin@demo.com / demo1234\n";
