<?php
// Fechamento do convênio (ex.: Bensaude) por profissional, no formato da planilha:
// avaliações + sessões por paciente = total; divide em partes: empresa e profissional (ex.: 1/3 e 2/3).
exigir('fechamento');
$convenios = categorias_ativas('convenio') ?: array_filter(categorias(), 'eh_convenio');
if (!$convenios) {
    cabecalho('Fechamento');
    echo '<p class="vazio painel">Nenhum convênio cadastrado. ' . (eh_admin() ? '<a href="' . url('categorias') . '">Cadastrar em Categorias</a>' : 'Peça ao administrador para cadastrar.') . '</p>';
    rodape();
    return;
}
$catId = (int) ($_GET['cat'] ?? array_key_first($convenios));
$cat = isset($convenios[$catId]) ? $convenios[$catId] : reset($convenios);
$catId = (int) $cat['id'];
$mesSel = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) ($_GET['mes'] ?? '')) ? $_GET['mes'] : fechamento_padrao($cat);
[$ini, $fim] = periodo_fechamento($cat, $mesSel);
$anterior = date('Y-m', strtotime("$mesSel-01 -1 month"));
$proximo = date('Y-m', strtotime("$mesSel-01 +1 month"));

$sql = SQL_PLANTOES . ' WHERE pl.categoria_id = ? AND pl.data BETWEEN ? AND ?';
$par = [$catId, $ini, $fim];
if (!pode('ver_tudo')) {
    $sql .= ' AND pl.criado_por = ?';
    $par[] = (int) usuario()['id'];
}
$profs = [];
foreach (q($sql . ' ORDER BY co.nome, pa.nome, pl.id', $par)->fetchAll() as $l) {
    $c = &$profs[$l['colaborador_id']];
    $c ??= ['nome' => $l['colaborador'], 'avaliacoes' => [], 'sessoes' => [], 'bruto' => 0.0, 'prof' => 0.0, 'pago' => 0.0, 'qtd_av' => 0, 'qtd_ses' => 0];
    $grupo = $l['turno'] === 'A' ? 'avaliacoes' : 'sessoes';
    $p = &$c[$grupo][$l['paciente_id']];
    $p ??= ['paciente' => $l['paciente'], 'qtd' => 0, 'bruto' => 0.0, 'ids' => [], 'cobertura' => false];
    $p['qtd'] += qtd_plantoes($l);
    $p['bruto'] += (float) $l['valor_bruto'];
    $p['ids'][] = (int) $l['id'];
    $p['cobertura'] = $p['cobertura'] || str_starts_with((string) $l['observacao'], 'Cobertura de ');
    unset($p);
    $c[$grupo === 'avaliacoes' ? 'qtd_av' : 'qtd_ses'] += qtd_plantoes($l);
    $c['bruto'] += (float) $l['valor_bruto'];
    $c['prof'] += (float) $l['valor'];
    $c['pago'] += $l['pago'] ? (float) $l['valor'] : 0;
    unset($c);
}
$geralBruto = array_sum(array_column($profs, 'bruto'));
$geralProf = array_sum(array_column($profs, 'prof'));
$partesEmpresa = max(0, (int) $cat['repasse_de'] - (int) $cat['repasse_partes']);
$rotEmpresa = cfg('empresa') ? explode(' ', (string) cfg('empresa'))[0] : 'Empresa';

cabecalho('Fechamento · ' . $cat['nome']);
?>
<form class="filtros" method="get">
  <input type="hidden" name="p" value="fechamento">
  <?php if (count($convenios) > 1): ?>
  <label>Convênio
    <select name="cat" data-enviar-ao-mudar>
      <?php foreach ($convenios as $c): ?><option value="<?= $c['id'] ?>" <?= (int) $c['id'] === $catId ? 'selected' : '' ?>><?= e($c['nome']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <?php else: ?><input type="hidden" name="cat" value="<?= $catId ?>"><?php endif; ?>
  <a class="btn" href="<?= url('fechamento', ['cat' => $catId, 'mes' => $anterior]) ?>" aria-label="Fechamento anterior">‹</a>
  <label>Mês <input type="month" name="mes" value="<?= e($mesSel) ?>" data-enviar-ao-mudar></label>
  <a class="btn" href="<?= url('fechamento', ['cat' => $catId, 'mes' => $proximo]) ?>" aria-label="Próximo fechamento">›</a>
  <a class="btn primario nao-imprimir" href="<?= url('plantao', ['cat' => $catId]) ?>">+ Lançar</a>
  <button type="button" class="btn" data-imprimir>🖨 PDF</button>
  <a class="btn nao-imprimir" href="<?= url('folha', ['mes' => $mesSel]) ?>">Folha por profissional</a>
</form>

<div class="faixa-controle">
  <b>FECHAMENTO <?= e(mb_strtoupper($cat['nome'])) ?> · <?= e(mb_strtoupper(rotulo_fechamento($cat, $mesSel))) ?></b>
  <span>Total <?= dinheiro($geralBruto) ?> · <?= e($rotEmpresa) ?> <?= dinheiro($geralBruto - $geralProf) ?> · Profissionais <?= dinheiro($geralProf) ?></span>
</div>
<p class="legenda">Período de <?= data_br($ini) ?> a <?= data_br($fim) ?>. Cada total é dividido em <?= (int) $cat['repasse_de'] ?> partes: <?= $partesEmpresa ?> da <?= e($rotEmpresa) ?> e <?= (int) $cat['repasse_partes'] ?> do profissional.
  <?php $ymFolha = folha_do_fechamento($cat, $mesSel); ?><b>Entra na folha de <?= e(MESES[(int) substr($ymFolha, 5)] . '/' . substr($ymFolha, 0, 4)) ?></b><?= folha_meses($cat) ? ' (' . folha_meses($cat) . ' ' . (folha_meses($cat) > 1 ? 'meses' : 'mês') . ' depois do fechamento)' : '' ?>.</p>

<div class="blocos">
<?php foreach ($profs as $c): ?>
  <section class="bloco fechamento">
    <div class="bloco-valor"><span>A receber (<?= e(repasse_texto($cat)) ?>)</span><b><?= dinheiro($c['prof']) ?></b></div>
    <h2><?= e($c['nome']) ?></h2>
    <table>
      <thead><tr><th>Paciente</th><th class="num">Qtd.</th><th class="num">Valor</th></tr></thead>
      <?php if ($c['avaliacoes']): ?>
      <tbody>
        <tr class="subtitulo"><td colspan="3">Avaliações</td></tr>
        <?php foreach ($c['avaliacoes'] as $p): ?>
          <tr><td><a href="<?= url('plantao', ['id' => $p['ids'][0]]) ?>"><?= e($p['paciente']) ?></a></td><td class="num"><?= $p['qtd'] ?></td><td class="num"><?= dinheiro($p['bruto']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
      <?php endif; ?>
      <?php if ($c['sessoes']): ?>
      <tbody>
        <tr class="subtitulo"><td colspan="3"><?= stripos($cat['nome'], 'pilates') !== false ? 'Aulas' : 'Sessões' ?></td></tr>
        <?php foreach ($c['sessoes'] as $p): ?>
          <tr><td><a href="<?= url('plantao', ['id' => $p['ids'][0]]) ?>"><?= e($p['paciente']) ?></a><?php if ($p['cobertura']): ?> <small class="selo neutro">cobertura</small><?php endif; ?></td><td class="num"><?= $p['qtd'] ?></td><td class="num"><?= dinheiro($p['bruto']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
      <?php endif; ?>
      <tfoot>
        <tr><td>Total · <?= $c['qtd_av'] ? $c['qtd_av'] . ' aval. + ' : '' ?><?= $c['qtd_ses'] ?> <?= stripos($cat['nome'], 'pilates') !== false ? 'aulas' : 'sessões' ?></td><td></td><td class="num"><?= dinheiro($c['bruto']) ?></td></tr>
        <tr class="divisao"><td colspan="2"><?= e($rotEmpresa) ?> (<?= $partesEmpresa ?>/<?= (int) $cat['repasse_de'] ?>)</td><td class="num"><?= dinheiro($c['bruto'] - $c['prof']) ?></td></tr>
        <tr class="divisao destaque"><td colspan="2">Profissional (<?= e(repasse_texto($cat)) ?>)<?php if ($c['pago'] > 0): ?> · <span class="selo pago"><?= $c['pago'] + 0.004 >= $c['prof'] ? 'Pago' : 'Pago ' . dinheiro($c['pago']) ?></span><?php endif; ?></td><td class="num"><?= dinheiro($c['prof']) ?></td></tr>
      </tfoot>
    </table>
  </section>
<?php endforeach; ?>
<?php if (!$profs): ?><p class="vazio painel">Nenhum lançamento neste fechamento.</p><?php endif; ?>
</div>
<?php
rodape();
