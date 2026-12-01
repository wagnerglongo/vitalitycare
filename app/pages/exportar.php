<?php
// Exportações para Excel
exigir('exportar');
require __DIR__ . '/../Xlsx.php';

$tipo = $_GET['tipo'] ?? '';
$x = new Xlsx();

if ($tipo === 'controle') {
    // Planilha de controle mensal: um bloco por paciente, lado a lado
    if (!pode('controle')) {
        negar();
    }
    [$ini, $fim, $ano, $mes, $mesSel] = periodo_mes($_GET['mes'] ?? null);
    $blocos = controle_do_mes($ini, $fim);
    $x->aba(nome_aba_mes($ano, $mes));

    $ultimaCol = max(3, count($blocos) * 4 - 1);
    $x->celula(1, 1, 'CONTROLE', Xlsx::TITULO);
    for ($c = 2; $c <= $ultimaCol; $c++) {
        $x->celula(1, $c, '', Xlsx::TITULO);
    }
    $x->mesclar(1, 1, 1, $ultimaCol);

    $linhasBloco = max(20, ...array_map(fn($b) => count($b['linhas']), $blocos ?: [['linhas' => []]]));
    $primeira = 5;
    $ultima = $primeira + $linhasBloco - 1;

    foreach ($blocos as $i => $b) {
        $c = 1 + $i * 4;
        $x->largura($c, 26);
        $x->largura($c + 1, 8);
        $x->largura($c + 2, 14);
        $x->largura($c + 3, 3);

        $x->celula(2, $c, 'Valor do plantão', Xlsx::NEGRITO);
        $x->celula(2, $c + 2, (float) $b['valor_plantao'], Xlsx::MOEDA_SOLTA);
        $x->celula(3, $c, $b['nome'], Xlsx::CABECALHO);
        $x->celula(3, $c + 1, '', Xlsx::CABECALHO);
        $x->celula(3, $c + 2, '', Xlsx::CABECALHO);
        $x->mesclar(3, $c, 3, $c + 2);
        $x->celula(4, $c, 'Colaborador', Xlsx::SUBCABECALHO);
        $x->celula(4, $c + 1, 'Qtd.', Xlsx::SUBCABECALHO);
        $x->celula(4, $c + 2, 'Total', Xlsx::SUBCABECALHO);

        for ($l = $primeira; $l <= $ultima; $l++) {
            $p = $b['linhas'][$l - $primeira] ?? null;
            if ($p) {
                $fora = fora_do_padrao($p);
                $x->celula($l, $c, $p['colaborador'], Xlsx::TEXTO);
                $x->celula($l, $c + 1, (float) qtd_plantoes($p), Xlsx::TEXTO);
                $x->celula($l, $c + 2, (float) $p['valor'], $fora ? Xlsx::MOEDA_ALERTA : Xlsx::MOEDA);
            } else {
                $x->celula($l, $c, '', Xlsx::TEXTO);
                $x->celula($l, $c + 1, '', Xlsx::TEXTO);
                $x->celula($l, $c + 2, '', Xlsx::MOEDA);
            }
        }
        $col = Xlsx::coluna($c + 2);
        $x->celula($ultima + 1, $c + 1, 'Total', Xlsx::NEGRITO_DIREITA);
        $x->celula($ultima + 1, $c + 2, ['f' => "SUM($col$primeira:$col$ultima)"], Xlsx::MOEDA_TOTAL);
    }
    $x->celula($ultima + 3, 1, 'Valor destacado = valor unitário diferente do valor do paciente. Gerado em ' . date('d/m/Y H:i') . '.');
    $x->baixar("controle-$mesSel.xlsx");
}

if ($tipo === 'lancamentos') {
    $f = filtros_plantoes();
    $linhas = array_reverse(buscar_plantoes($f));
    $x->aba('Lançamentos');
    foreach ([12, 28, 28, 8, 14, 14, 30, 24, 30, 22, 16] as $i => $w) {
        $x->largura($i + 1, $w);
    }
    foreach (['Mês', 'Paciente', 'Colaborador', 'Qtd.', 'Valor unitário', 'Total', 'Situação', 'Lançado por', 'Observação', 'Categoria', 'Total do convênio'] as $i => $t) {
        $x->celula(1, $i + 1, $t, Xlsx::CABECALHO);
    }
    $l = 2;
    foreach ($linhas as $p) {
        $x->celula($l, 1, mes_ref($p['data']), Xlsx::TEXTO);
        $x->celula($l, 2, $p['paciente'], Xlsx::TEXTO);
        $x->celula($l, 3, $p['colaborador'], Xlsx::TEXTO);
        $x->celula($l, 4, (float) qtd_plantoes($p), Xlsx::TEXTO);
        $x->celula($l, 5, valor_unitario($p), Xlsx::MOEDA);
        $x->celula($l, 6, (float) $p['valor'], Xlsx::MOEDA);
        $x->celula($l, 7, situacao($p)[1], Xlsx::TEXTO);
        $x->celula($l, 8, (string) ($p['criado_nome'] ?? ''), Xlsx::TEXTO);
        $x->celula($l, 9, (string) $p['observacao'], Xlsx::TEXTO);
        $x->celula($l, 10, lancamento_convenio($p) ? rotulo_convenio($p) : categoria((int) $p['categoria_id'])['nome'], Xlsx::TEXTO);
        if (lancamento_convenio($p)) {
            $x->celula($l, 11, (float) $p['valor_bruto'], Xlsx::MOEDA);
        }
        $l++;
    }
    if ($l > 2) {
        $x->celula($l, 3, 'Total', Xlsx::NEGRITO_DIREITA);
        $x->celula($l, 4, ['f' => 'SUM(D2:D' . ($l - 1) . ')'], Xlsx::TEXTO);
        $x->celula($l, 6, ['f' => 'SUM(F2:F' . ($l - 1) . ')'], Xlsx::MOEDA_TOTAL);
    }
    $x->baixar("lancamentos-{$f['de']}-a-{$f['ate']}.xlsx");
}

redirecionar('inicio');
