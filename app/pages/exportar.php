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
        $x->largura($c, 11);
        $x->largura($c + 1, 26);
        $x->largura($c + 2, 14);
        $x->largura($c + 3, 3);

        $x->celula(2, $c, 'Valor Plantão 12h', Xlsx::NEGRITO);
        $x->celula(2, $c + 2, (float) $b['valor_plantao'], Xlsx::MOEDA_SOLTA);
        $x->celula(3, $c, $b['nome'], Xlsx::CABECALHO);
        $x->celula(3, $c + 1, '', Xlsx::CABECALHO);
        $x->celula(3, $c + 2, '', Xlsx::CABECALHO);
        $x->mesclar(3, $c, 3, $c + 2);
        $x->celula(4, $c, 'Data', Xlsx::SUBCABECALHO);
        $x->celula(4, $c + 1, 'Colaborador', Xlsx::SUBCABECALHO);
        $x->celula(4, $c + 2, 'Valor', Xlsx::SUBCABECALHO);

        for ($l = $primeira; $l <= $ultima; $l++) {
            $p = $b['linhas'][$l - $primeira] ?? null;
            if ($p) {
                $fora = fora_do_padrao($p);
                $x->celula($l, $c, date('d/m', strtotime($p['data'])) . ' ' . $p['turno'], Xlsx::TEXTO);
                $x->celula($l, $c + 1, $p['colaborador'], Xlsx::TEXTO);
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
    $x->celula($ultima + 3, 1, 'Valor destacado = diferente do padrão do paciente na data. D diurno, N noturno, MD meio diurno, MN meio noturno. Gerado em ' . date('d/m/Y H:i') . '.');
    $x->baixar("controle-$mesSel.xlsx");
}

if ($tipo === 'lancamentos') {
    $f = filtros_plantoes();
    $linhas = array_reverse(buscar_plantoes($f));
    $x->aba('Lançamentos');
    foreach ([12, 14, 28, 28, 14, 30, 24, 30] as $i => $w) {
        $x->largura($i + 1, $w);
    }
    foreach (['Data', 'Turno', 'Paciente', 'Colaborador', 'Valor', 'Situação', 'Lançado por', 'Observação'] as $i => $t) {
        $x->celula(1, $i + 1, $t, Xlsx::CABECALHO);
    }
    $l = 2;
    foreach ($linhas as $p) {
        $x->celula($l, 1, data_br($p['data']), Xlsx::TEXTO);
        $x->celula($l, 2, turno_nome($p['turno']) . horas_extra($p), Xlsx::TEXTO);
        $x->celula($l, 3, $p['paciente'], Xlsx::TEXTO);
        $x->celula($l, 4, $p['colaborador'], Xlsx::TEXTO);
        $x->celula($l, 5, (float) $p['valor'], Xlsx::MOEDA);
        $x->celula($l, 6, situacao($p)[1], Xlsx::TEXTO);
        $x->celula($l, 7, (string) ($p['criado_nome'] ?? ''), Xlsx::TEXTO);
        $x->celula($l, 8, (string) $p['observacao'], Xlsx::TEXTO);
        $l++;
    }
    if ($l > 2) {
        $x->celula($l, 4, 'Total', Xlsx::NEGRITO_DIREITA);
        $x->celula($l, 5, ['f' => 'SUM(E2:E' . ($l - 1) . ')'], Xlsx::MOEDA_TOTAL);
    }
    $x->baixar("lancamentos-{$f['de']}-a-{$f['ate']}.xlsx");
}

redirecionar('inicio');
