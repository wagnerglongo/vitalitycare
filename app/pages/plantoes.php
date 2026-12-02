<?php
// Lista de lançamentos com filtros (também serve de relatório)
exigir('plantoes');
$verTudo = pode('ver_tudo');
$podePagar = pode('pagamentos');

if (eh_post() && $podePagar && isset($_POST['alternar'])) {
    $pid = (int) $_POST['alternar'];
    $l = q(SQL_PLANTOES . ' WHERE pl.id = ?', [$pid])->fetch();
    if ($l && !$l['adiantado_por']) { // pago por usuário (ressarcimento) só se altera na edição
        $agora = date('Y-m-d H:i:s');
        if ($l['pago']) {
            q('UPDATE plantoes SET pago = 0, pago_em = NULL, pago_por = NULL WHERE id = ?', [$pid]);
            auditar('estornou', 'plantao', $pid, 'Voltou para pendente: ' . descrever_plantao($l));
        } else {
            q('UPDATE plantoes SET pago = 1, pago_em = ?, pago_por = ? WHERE id = ?', [$agora, usuario()['id'], $pid]);
            auditar('pagou', 'plantao', $pid, 'Marcou como pago: ' . descrever_plantao($l));
        }
    }
    $voltar = (string) ($_POST['voltar'] ?? '');
    header('Location: ' . (str_starts_with($voltar, 'index.php?') ? $voltar : url('plantoes')));
    exit;
}

$f = filtros_plantoes();
$linhas = buscar_plantoes($f);
$total = array_sum(array_column($linhas, 'valor'));
$pago = array_sum(array_map(fn($l) => $l['pago'] ? (float) $l['valor'] : 0, $linhas));

$pacientes = q('SELECT id, nome FROM pacientes ORDER BY nome')->fetchAll();
$colabs = q('SELECT id, nome FROM colaboradores ORDER BY nome')->fetchAll();
$qs = array_filter(['setor' => setor_param($f['setor'])] + $f + ['p' => 'plantoes']);
unset($qs['criado_por']);
$voltar = 'index.php?' . http_build_query($qs);

cabecalho($verTudo ? 'Lançamentos' : 'Meus lançamentos');
?>
<?php abas_setor($f['setor']); ?>
<form class="filtros" method="get">
  <input type="hidden" name="p" value="plantoes">
  <label>De <input type="date" name="de" value="<?= e($f['de']) ?>"></label>
  <label>Até <input type="date" name="ate" value="<?= e($f['ate']) ?>"></label>
  <label>Paciente
    <select name="paciente"><option value="">Todos</option>
      <?php foreach ($pacientes as $x): ?><option value="<?= $x['id'] ?>" <?= $f['paciente'] === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Colaborador
    <select name="colaborador"><option value="">Todos</option>
      <?php foreach ($colabs as $x): ?><option value="<?= $x['id'] ?>" <?= $f['colaborador'] === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <?php if (count(categorias()) > 1): ?>
  <?php if (categorias_ativas('plantao') && categorias_ativas('convenio')): ?>
  <label>Setor
    <select name="setor">
      <option value="todos">Todos</option>
      <?php foreach (SETORES_CURTO as $k => $nm): ?><option value="<?= $k ?>" <?= $f['setor'] === $k ? 'selected' : '' ?>><?= e($nm) ?></option><?php endforeach; ?>
    </select>
  </label>
  <?php endif; ?>
  <label>Categoria
    <select name="categoria"><option value="">Todas</option>
      <?php foreach (array_filter(categorias(), fn($cc) => $f['setor'] === '' || $cc['tipo'] === $f['setor']) as $c): ?><option value="<?= $c['id'] ?>" <?= $f['categoria'] === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nome']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <?php endif; ?>
  <label>Situação
    <select name="status">
      <option value="">Todas</option>
      <option value="pendente" <?= $f['status'] === 'pendente' ? 'selected' : '' ?>>Pendente</option>
      <option value="pago" <?= $f['status'] === 'pago' ? 'selected' : '' ?>>Pago</option>
      <option value="ressarcir" <?= $f['status'] === 'ressarcir' ? 'selected' : '' ?>>Aguardando ressarcimento</option>
    </select>
  </label>
  <button class="btn">Filtrar</button>
  <a class="btn" href="<?= e('index.php?' . http_build_query(['p' => 'exportar', 'tipo' => 'lancamentos'] + $qs)) ?>">⬇ Excel</a>
  <button type="button" class="btn" data-imprimir>🖨 PDF</button>
</form>

<div class="resumo">
  <span><b><?= array_sum(array_map('qtd_plantoes', $linhas)) ?></b> plantão(ões) em <b><?= count($linhas) ?></b> lançamento(s)</span>
  <span>Total <b><?= dinheiro($total) ?></b></span>
  <span class="ok">Pago <b><?= dinheiro($pago) ?></b></span>
  <span class="alerta">Pendente <b><?= dinheiro($total - $pago) ?></b></span>
</div>

<div class="tabela-rolagem">
<table class="tabela cartoes-no-celular">
  <thead><tr><th>Mês</th><th>Paciente</th><th>Colaborador</th><th class="num">Qtd.</th><th class="num">Unitário</th><th class="num">Total</th><th>Situação</th><?php if ($verTudo): ?><th>Lançado por</th><?php endif; ?><th class="nao-imprimir"></th></tr></thead>
  <tbody>
  <?php foreach ($linhas as $l): $fora = fora_do_padrao($l); [$cl, $tx] = situacao($l); ?>
    <tr>
      <td data-rotulo="Mês" title="Lançado em <?= e(data_hora_br($l['criado_em'])) ?>"><?= e(mes_ref($l['data'])) ?></td>
      <td data-rotulo="Paciente"><?= e($l['paciente']) ?><?php if (lancamento_convenio($l)): ?><small class="obs"><?= e(rotulo_convenio($l)) ?></small><?php endif; ?></td>
      <td data-rotulo="Colaborador"><?= e($l['colaborador']) ?></td>
      <td data-rotulo="Qtd." class="num"><?= qtd_plantoes($l) ?></td>
      <td data-rotulo="Unitário" class="num"><?= dinheiro(valor_unitario($l)) ?></td>
      <td data-rotulo="Total" class="num <?= $fora ? 'fora-padrao' : '' ?>" <?= $fora ? 'title="Diferente do valor padrão (' . dinheiro($l['valor_padrao']) . ')"' : '' ?>><?= dinheiro($l['valor']) ?><?php if (lancamento_convenio($l)): ?><small class="obs"><?= e(repasse_texto(categoria((int) $l['categoria_id']))) ?> de <?= dinheiro($l['valor_bruto']) ?></small><?php endif; ?></td>
      <td data-rotulo="Situação">
        <?php if ($podePagar && !$l['adiantado_por']): ?>
          <form method="post" class="em-linha"><?= csrf() ?><input type="hidden" name="voltar" value="<?= e($voltar) ?>">
            <button name="alternar" value="<?= $l['id'] ?>" class="selo <?= $cl ?>" title="Clique para alternar entre pago e pendente"><?= e($tx) ?></button>
          </form>
        <?php else: ?>
          <span class="selo <?= $cl ?>"><?= e($tx) ?></span>
        <?php endif; ?>
      </td>
      <?php if ($verTudo): ?><td data-rotulo="Lançado por"><?= e($l['criado_nome'] ?? '—') ?></td><?php endif; ?>
      <td class="nao-imprimir"><?php if (pode_editar_plantao($l)): ?><a href="<?= url('plantao', ['id' => $l['id']]) ?>">Editar</a><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$linhas): ?><tr><td colspan="9" class="vazio">Nenhum lançamento no período.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
<?php
rodape();
