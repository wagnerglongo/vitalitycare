<?php
// Folha por profissional: soma a parte de cada profissional em todos os fechamentos do mês
// (Fisio particular, Bensaude, Pilates particular, TotalPass...), cada um no seu período.
exigir('fechamento');
$convenios = array_filter(categorias(), fn($c) => eh_convenio($c) && ($c['ativo'] || q('SELECT 1 FROM plantoes WHERE categoria_id = ? LIMIT 1', [$c['id']])->fetch()));
$mesSel = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) ($_GET['mes'] ?? '')) ? $_GET['mes'] : date('Y-m'); // a folha leva o nome do mês em que é paga
$anterior = date('Y-m', strtotime("$mesSel-01 -1 month"));
$proximo = date('Y-m', strtotime("$mesSel-01 +1 month"));

$profs = [];
$totCat = [];
$periodos = [];
foreach ($convenios as $cid => $cat) {
    // cada convênio entra na folha com o seu fechamento (ex.: Bensaude de outubro na folha de dezembro)
    [$ini, $fim] = periodo_fechamento($cat, fechamento_da_folha($cat, $mesSel));
    $periodos[$cid] = [$ini, $fim];
    $sql = 'SELECT pl.colaborador_id, co.nome, SUM(pl.valor) AS parte, SUM(pl.valor_bruto) AS bruto, SUM(CASE WHEN pl.pago = 1 THEN pl.valor ELSE 0 END) AS pago
        FROM plantoes pl JOIN colaboradores co ON co.id = pl.colaborador_id
        WHERE pl.categoria_id = ? AND pl.data BETWEEN ? AND ?';
    $par = [$cid, $ini, $fim];
    if (!pode('ver_tudo')) {
        $sql .= ' AND pl.criado_por = ?';
        $par[] = (int) usuario()['id'];
    }
    foreach (q($sql . ' GROUP BY pl.colaborador_id, co.nome', $par)->fetchAll() as $r) {
        $p = &$profs[$r['colaborador_id']];
        $p ??= ['nome' => $r['nome'], 'cats' => [], 'total' => 0.0, 'pago' => 0.0, 'bruto' => 0.0];
        $p['cats'][$cid] = (float) $r['parte'];
        $p['total'] += (float) $r['parte'];
        $p['pago'] += (float) $r['pago'];
        $p['bruto'] += (float) $r['bruto'];
        unset($p);
        $totCat[$cid] = ($totCat[$cid] ?? 0) + (float) $r['parte'];
    }
}
uasort($profs, fn($a, $b) => strcoll($a['nome'], $b['nome']));
$cols = array_filter($convenios, fn($c) => isset($totCat[$c['id']]));
$geral = array_sum(array_column($profs, 'total'));
$geralBruto = array_sum(array_column($profs, 'bruto'));

cabecalho('Folha por profissional');
?>
<form class="filtros" method="get">
  <input type="hidden" name="p" value="folha">
  <a class="btn" href="<?= url('folha', ['mes' => $anterior]) ?>" aria-label="Mês anterior">‹</a>
  <label>Mês <input type="month" name="mes" value="<?= e($mesSel) ?>" data-enviar-ao-mudar></label>
  <a class="btn" href="<?= url('folha', ['mes' => $proximo]) ?>" aria-label="Próximo mês">›</a>
  <button type="button" class="btn" data-imprimir>🖨 PDF</button>
</form>

<div class="faixa-controle">
  <b>FOLHA DE PAGAMENTO · <?= e(mb_strtoupper(MESES[(int) substr($mesSel, 5)] . '/' . substr($mesSel, 0, 4))) ?></b>
  <span>Profissionais <?= dinheiro($geral) ?> · Vitality <?= dinheiro($geralBruto - $geral) ?> · Total <?= dinheiro($geralBruto) ?></span>
</div>
<p class="legenda">Valor que cada profissional recebe (a parte dele) em cada fechamento.
  <?php foreach ($cols as $cid => $c): ?><?= e($c['nome']) ?>: <?= data_br($periodos[$cid][0]) ?> a <?= data_br($periodos[$cid][1]) ?>. <?php endforeach; ?></p>

<?php if ($profs): ?>
<div class="tabela-rolagem">
<table class="tabela folha">
  <thead><tr><th>Profissional</th><?php foreach ($cols as $c): ?><th class="num"><?= e($c['nome']) ?> <small>(<?= e(repasse_texto($c)) ?>)</small></th><?php endforeach; ?><th class="num">Total a receber</th><th>Situação</th></tr></thead>
  <tbody>
  <?php foreach ($profs as $colabId => $p): ?>
    <tr>
      <td data-rotulo="Profissional"><?= e($p['nome']) ?></td>
      <?php foreach ($cols as $cid => $c): ?>
        <td class="num" data-rotulo="<?= e($c['nome']) ?>"><?= isset($p['cats'][$cid]) ? '<a href="' . e(url('fechamento', ['cat' => $cid, 'mes' => $mesSel])) . '">' . dinheiro($p['cats'][$cid]) . '</a>' : '—' ?></td>
      <?php endforeach; ?>
      <td class="num" data-rotulo="Total"><b><?= dinheiro($p['total']) ?></b></td>
      <td data-rotulo="Situação"><?php if ($p['pago'] + 0.004 >= $p['total']): ?><span class="selo pago">Pago</span><?php elseif ($p['pago'] > 0): ?><span class="selo pendente">Falta <?= dinheiro($p['total'] - $p['pago']) ?></span><?php else: ?><a class="selo pendente" href="<?= url('pagamentos', ['colaborador' => $colabId]) ?>">A pagar</a><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot><tr><td>Total</td><?php foreach ($cols as $cid => $c): ?><td class="num"><?= dinheiro($totCat[$cid]) ?></td><?php endforeach; ?><td class="num"><?= dinheiro($geral) ?></td><td></td></tr></tfoot>
</table>
</div>
<?php else: ?>
<p class="vazio painel">Nenhum fechamento lançado neste mês.</p>
<?php endif; ?>
<?php
rodape();
