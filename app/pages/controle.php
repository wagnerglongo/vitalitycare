<?php
// Controle mensal no formato da planilha: um bloco por paciente
exigir('controle');
[$ini, $fim, $ano, $mes, $mesSel] = periodo_mes($_GET['mes'] ?? null);
$blocos = controle_do_mes($ini, $fim);
$geral = array_sum(array_column($blocos, 'total'));
$anterior = date('Y-m', strtotime("$ini -1 month"));
$proximo = date('Y-m', strtotime("$ini +1 month"));

cabecalho('Controle mensal');
?>
<form class="filtros" method="get">
  <input type="hidden" name="p" value="controle">
  <a class="btn" href="<?= url('controle', ['mes' => $anterior]) ?>" aria-label="Mês anterior">‹</a>
  <label>Mês <input type="month" name="mes" value="<?= e($mesSel) ?>" data-enviar-ao-mudar></label>
  <a class="btn" href="<?= url('controle', ['mes' => $proximo]) ?>" aria-label="Próximo mês">›</a>
  <a class="btn primario" href="<?= url('exportar', ['tipo' => 'controle', 'mes' => $mesSel]) ?>">⬇ Baixar planilha Excel</a>
  <button type="button" class="btn" data-imprimir>🖨 PDF</button>
</form>

<div class="faixa-controle">
  <b>CONTROLE · <?= e(nome_aba_mes($ano, $mes)) ?> DE <?= $ano ?></b>
  <span>Total geral <?= dinheiro($geral) ?></span>
</div>
<p class="legenda"><i class="amostra fora-padrao"></i> Valor diferente do padrão do paciente na data do plantão · D diurno · N noturno · MD meio diurno · MN meio noturno</p>

<div class="blocos">
<?php foreach ($blocos as $b): ?>
  <section class="bloco">
    <div class="bloco-valor"><span>Valor Plantão 12h</span><b><?= dinheiro($b['valor_plantao']) ?><?php if (valor_padrao_turno($b, 'N') != valor_padrao_turno($b, 'D')): ?> · N <?= dinheiro(valor_padrao_turno($b, 'N')) ?><?php endif; ?></b></div>
    <h2><?= e($b['nome']) ?></h2>
    <table>
      <thead><tr><th>Data</th><th>Colaborador</th><th class="num">Valor</th></tr></thead>
      <tbody>
      <?php foreach ($b['linhas'] as $l): $fora = fora_do_padrao($l); ?>
        <tr title="<?= e(turno_nome($l['turno'])) ?> · lançado por <?= e($l['criado_nome'] ?? '—') ?>">
          <td><a href="<?= url('plantao', ['id' => $l['id']]) ?>"><?= date('d/m', strtotime($l['data'])) ?> <?= e($l['turno'] . str_replace(' · ', ' ', horas_extra($l))) ?></a></td>
          <td><?= e($l['colaborador']) ?></td>
          <td class="num <?= $fora ? 'fora-padrao' : '' ?>"><?= dinheiro($l['valor']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$b['linhas']): ?><tr><td colspan="3" class="vazio">Sem plantões no mês</td></tr><?php endif; ?>
      </tbody>
      <tfoot><tr><td colspan="2">Total</td><td class="num"><?= dinheiro($b['total']) ?></td></tr></tfoot>
    </table>
  </section>
<?php endforeach; ?>
<?php if (!$blocos): ?><p class="vazio">Cadastre os pacientes para começar.</p><?php endif; ?>
</div>
<?php
rodape();
