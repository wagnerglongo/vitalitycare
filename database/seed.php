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
// VitalityCare: os lançamentos são por quantidade de plantões x valor unitário (sem dia e sem turno).
// Agrupa os plantões fictícios por mês, paciente, colaborador e situação de pagamento.
$grupos = q("SELECT substr(pl.data, 1, 7) AS mes, pl.paciente_id, pl.colaborador_id, pl.pago, pl.adiantado_por, pl.ressarcido,
        MAX(pl.data) AS data, COUNT(*) AS qtd, MIN(pl.pago_em) AS pago_em, MIN(pl.pago_por) AS pago_por, MIN(pl.ressarcido_em) AS ressarcido_em,
        MIN(pl.ressarcido_por) AS ressarcido_por, MIN(pl.criado_por) AS criado_por, MAX(pl.criado_em) AS criado_em, pa.nome AS paciente,
        pa.valor_plantao, co.nome AS colaborador
    FROM plantoes pl JOIN pacientes pa ON pa.id = pl.paciente_id JOIN colaboradores co ON co.id = pl.colaborador_id
    GROUP BY substr(pl.data, 1, 7), pl.paciente_id, pl.colaborador_id, pl.pago, pl.adiantado_por, pl.ressarcido, pa.nome, pa.valor_plantao, co.nome")->fetchAll();
db()->exec('DELETE FROM plantoes');
db()->exec("DELETE FROM auditoria WHERE entidade = 'plantao'");
foreach ($grupos as $g) {
    $unit = (float) $g['valor_plantao'];
    $total = round($unit * (int) $g['qtd'], 2);
    q('INSERT INTO plantoes (paciente_id, colaborador_id, data, turno, quantidade, valor_unitario, valor, valor_padrao, pago, pago_em, pago_por,
        adiantado_por, ressarcido, ressarcido_em, ressarcido_por, criado_por, criado_em) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$g['paciente_id'], $g['colaborador_id'], $g['data'], 'D', $g['qtd'], $unit, $total, $total, $g['pago'], $g['pago_em'], $g['pago_por'],
         $g['adiantado_por'], $g['ressarcido'], $g['ressarcido_em'], $g['ressarcido_por'], $g['criado_por'], $g['criado_em']]);
    q('INSERT INTO auditoria (usuario_id, acao, entidade, entidade_id, descricao, ip, criado_em) VALUES (?,?,?,?,?,?,?)',
        [$g['criado_por'], 'lançou', 'plantao', (int) db()->lastInsertId(), sprintf('Lançou %s · %s · %s · %d × %s = %s', $g['paciente'], $g['colaborador'],
         mes_ref($g['data']), $g['qtd'], dinheiro($unit), dinheiro($total)), '127.0.0.1', $g['criado_em']]);
}
// Convênio Bensaude (categoria 2): fisioterapeutas, pacientes e o último fechamento (dia 21 ao 20)
$bens = categoria(2);
$fisios = [];
foreach (['Ana Lúcia Teixeira', 'Beatriz Rangel', 'Camila Duarte'] as $nome) {
    q('INSERT INTO colaboradores (nome, pix, ativo, criado_em) VALUES (?,?,1,?)', [$nome, mb_strtolower(explode(' ', $nome)[0]) . '@fisio.demo', $agora]);
    $fisios[] = (int) db()->lastInsertId();
}
$pacBens = [];
foreach (['Elijane Souza', 'Rogério Batista', 'Maria das Dores', 'Valter Gomes', 'Iracema Lopes', 'Paulo Henrique Dias'] as $nome) {
    q('INSERT INTO pacientes (nome, categoria_id, valor_plantao, ativo, criado_em) VALUES (?,2,0,1,?)', [$nome, $agora]);
    $pacBens[] = (int) db()->lastInsertId();
}
$fech = date('Y-m', strtotime(mes_do_fechamento($bens, date('Y-m-d')) . '-01 -1 month'));
$dataFech = periodo_fechamento($bens, $fech)[1];
// [fisio, paciente, tipo, quantidade, valor total do analítico]
$atend = [[0, 0, 'S', 6, 197.05], [0, 1, 'S', 8, 262.72], [0, 2, 'S', 10, 328.40], [0, 3, 'A', 2, 95.24], [0, 4, 'S', 7, 229.88],
          [1, 3, 'S', 9, 295.56], [1, 4, 'A', 1, 47.62], [1, 5, 'S', 12, 394.08], [1, 1, 'S', 1, 32.84],
          [2, 5, 'A', 1, 47.62], [2, 2, 'S', 4, 131.36]];
$admin = $uids[0];
foreach ($atend as [$f, $pi, $tp, $qt, $tot]) {
    q('INSERT INTO plantoes (paciente_id, colaborador_id, categoria_id, data, turno, quantidade, valor_unitario, valor_bruto, valor, valor_padrao,
        observacao, pago, criado_por, criado_em) VALUES (?,?,2,?,?,?,?,?,?,0,?,0,?,?)',
        [$pacBens[$pi], $fisios[$f], $dataFech, $tp, $qt, round($tot / $qt, 2), $tot, repasse($bens, $tot),
         $f === 1 && $pi === 1 ? 'Cobertura de Ana Lúcia Teixeira.' : null, $admin, $agora]);
}
$n += count($atend);
cifrar_campos_existentes();
echo "Demonstração criada: " . count($usuarios) . " usuários, " . count($colaboradores) . " colaboradores, " . count($pacientes) . " pacientes, $n plantões.\n";
echo "Login: admin@demo.com / demo1234\n";
