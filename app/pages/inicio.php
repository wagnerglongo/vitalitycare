<?php
// Visão geral do mês. Quem só lança vê os números dos próprios lançamentos.
exigir('inicio');
$u = usuario();
$verTudo = pode('ver_tudo');

[$ini, $fim, $ano, $mes, $mesSel] = periodo_mes($_GET['mes'] ?? null);

// últimos 6 meses (para a evolução) até o mês selecionado
$iniSerie = date('Y-m-01', strtotime("$ini -5 months"));
$sql = SQL_PLANTOES . ' WHERE pl.data BETWEEN ? AND ?';
$par = [$iniSerie, $fim];
if (!$verTudo) {
    $sql .= ' AND pl.criado_por = ?';
    $par[] = $u['id'];
}
$linhas = q($sql, $par)->fetchAll();

$total = $pago = $qtd = 0;
$porColab = $porPac = $serie = [];
for ($i = 5; $i >= 0; $i--) {
    $serie[date('Y-m', strtotime("$ini -$i months"))] = 0;
}
foreach ($linhas as $l) {
    $serie[substr($l['data'], 0, 7)] += (float) $l['valor'];
    if ($l['data'] < $ini) {
        continue;
    }
    $qtd += qtd_plantoes($l);
    $total += (float) $l['valor'];
    if ($l['pago']) {
        $pago += (float) $l['valor'];
    }
    $porColab[$l['colaborador']] = ($porColab[$l['colaborador']] ?? 0) + (float) $l['valor'];
    $porPac[$l['paciente']] = ($porPac[$l['paciente']] ?? 0) + (float) $l['valor'];
}
arsort($porColab);
arsort($porPac);

// Pendências de todas as datas (o que ficou para trás também aparece)
$aPagarBanco = q("SELECT COALESCE(NULLIF(co.banco, ''), '__sem') AS banco, SUM(pl.valor) AS total, SUM(pl.quantidade) AS qtd
    FROM plantoes pl JOIN colaboradores co ON co.id = pl.colaborador_id WHERE pl.pago = 0 GROUP BY COALESCE(NULLIF(co.banco, ''), '__sem') ORDER BY total DESC")->fetchAll();
$ressarcir = q('SELECT us.id, us.nome, SUM(pl.valor) AS total, SUM(pl.quantidade) AS qtd FROM plantoes pl JOIN usuarios us ON us.id = pl.adiantado_por
    WHERE pl.ressarcido = 0' . ($verTudo ? '' : ' AND us.id = ' . (int) $u['id']) . ' GROUP BY us.id, us.nome ORDER BY total DESC')->fetchAll();
$aRessarcirMeu = 0.0;
foreach ($ressarcir as $r) {
    if ((int) $r['id'] === (int) $u['id']) {
        $aRessarcirMeu = (float) $r['total'];
    }
}
$atrasado = (float) q('SELECT COALESCE(SUM(valor), 0) FROM plantoes WHERE pago = 0 AND data < ?', [date('Y-m-01')])->fetchColumn();

function barras(array $dados, string $vazio = 'Sem lançamentos neste mês.'): void
{
    $max = max($dados ?: [1]) ?: 1;
    echo '<div class="barras">';
    foreach ($dados as $nome => $v) {
        printf('<div class="barra"><span class="nome">%s</span><span class="trilho"><i style="width:%d%%"></i></span><b>%s</b></div>',
            e($nome), max(2, round($v / $max * 100)), dinheiro($v));
    }
    if (!$dados) {
        echo '<p class="vazio">' . e($vazio) . '</p>';
    }
    echo '</div>';
}

cabecalho($verTudo ? 'Visão geral' : 'Olá, ' . explode(' ', $u['nome'])[0]);
?>
<form class="filtros" method="get">
  <input type="hidden" name="p" value="inicio">
  <label>Mês <input type="month" name="mes" value="<?= e($mesSel) ?>" data-enviar-ao-mudar></label>
  <a class="btn primario" href="<?= url('plantao') ?>">+ Lançar plantão</a>
</form>

<div class="cartoes">
<?php if ($verTudo): ?>
  <div class="cartao"><span>Total do mês</span><b><?= dinheiro($total) ?></b><small><?= $qtd ?> plantão(ões)</small></div>
  <div class="cartao alerta"><span>A pagar no mês</span><b><?= dinheiro($total - $pago) ?></b><small><?= $atrasado > 0 ? 'meses anteriores: ' . dinheiro($atrasado) : 'pendente' ?></small></div>
  <div class="cartao ok"><span>Já pago</span><b><?= dinheiro($pago) ?></b><small><?= $total > 0 ? round($pago / $total * 100) : 0 ?>% do mês</small></div>
  <div class="cartao"><span>Ticket médio</span><b><?= dinheiro($qtd ? $total / $qtd : 0) ?></b><small>por plantão</small></div>
<?php else: ?>
  <div class="cartao"><span>Lancei no mês</span><b><?= $qtd ?></b><small>plantão(ões)</small></div>
  <div class="cartao"><span>Valor lançado</span><b><?= dinheiro($total) ?></b><small><?= MESES[$mes] ?></small></div>
  <div class="cartao alerta"><span>A ressarcir para mim</span><b><?= dinheiro($aRessarcirMeu) ?></b><small>plantões que paguei</small></div>
  <div class="cartao ok"><span>Já pago</span><b><?= dinheiro($pago) ?></b><small>dos meus lançamentos</small></div>
<?php endif; ?>
</div>

<div class="grade-2">
  <div class="pilha">
    <?php if ($verTudo): ?>
    <section class="painel">
      <h2>Por colaborador · <?= MESES[$mes] ?></h2>
      <?php barras($porColab); ?>
    </section>
    <section class="painel pendencias">
      <h2>Pendências <small class="dica">(todas as datas)</small></h2>
      <h3>A pagar aos colaboradores, por banco</h3>
      <?php foreach ($aPagarBanco as $b): ?>
        <a<?= pode('pagamentos') ? ' href="' . url('pagamentos', ['banco' => $b['banco']]) . '"' : '' ?>><span><?= e($b['banco'] === '__sem' ? 'Sem banco cadastrado' : $b['banco']) ?> <small><?= (int) $b['qtd'] ?> plantão(ões)</small></span><b><?= dinheiro($b['total']) ?></b></a>
      <?php endforeach; ?>
      <?php if (!$aPagarBanco): ?><p class="vazio">Nada a pagar 🎉</p><?php endif; ?>
      <h3>Ressarcimentos aos usuários</h3>
      <?php foreach ($ressarcir as $r): ?>
        <a<?= pode('pagamentos') ? ' href="' . url('pagamentos', ['aba' => 'ressarcimentos']) . '"' : '' ?>><span><?= e($r['nome']) ?> <small><?= (int) $r['qtd'] ?> plantão(ões)</small></span><b><?= dinheiro($r['total']) ?></b></a>
      <?php endforeach; ?>
      <?php if (!$ressarcir): ?><p class="vazio">Nenhum ressarcimento pendente.</p><?php endif; ?>
    </section>
    <?php else: ?>
    <section class="painel">
      <h2>Colaboradores que lancei · <?= MESES[$mes] ?></h2>
      <?php barras($porColab); ?>
    </section>
    <?php endif; ?>
  </div>
  <section class="painel">
    <h2>Por paciente · <?= MESES[$mes] ?></h2>
    <?php barras($porPac); ?>
  </section>
  <section class="painel largo">
    <h2>Evolução dos últimos 6 meses</h2>
    <div class="colunas">
      <?php $max = max($serie) ?: 1; foreach ($serie as $m => $v): ?>
        <div class="coluna">
          <small><?= $v > 0 ? number_format($v, 0, ',', '.') : '' ?></small>
          <i style="height:<?= max(2, round($v / $max * 100)) ?>%"></i>
          <span><?= mb_substr(MESES[(int) substr($m, 5)], 0, 3) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
</div>
<?php
rodape();
