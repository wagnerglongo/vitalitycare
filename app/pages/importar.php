<?php
// Importar a "Folha Equipe Multi" (.xlsx): convênios, pacientes e colaboradores (e, se quiser, os valores de um mês)
exigir_admin();
require __DIR__ . '/../importar_folha.php';

$pasta = sys_get_temp_dir();
$sessao = $_SESSION['importacao'] ?? null;
$relatorio = null;
$folha = null;
$gravou = false;

if (eh_post() && ($_POST['acao'] ?? '') === 'cancelar') {
    if ($sessao) {
        @unlink($sessao['arquivo']);
    }
    unset($_SESSION['importacao']);
    redirecionar('importar');
}

if (eh_post() && ($_POST['acao'] ?? '') === 'desfazer') {
    $n = desfazer_lancamentos_importados((int) ($_POST['importacao'] ?? 0));
    aviso("$n lançamentos da importação removidos. Pacientes e colaboradores continuam cadastrados.");
    redirecionar('importar');
}

if (eh_post() && ($_POST['acao'] ?? '') === 'enviar') {
    $up = $_FILES['arquivo'] ?? null;
    $mes = !empty($_POST['lancar']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) ($_POST['mes'] ?? '')) ? $_POST['mes'] : null;
    if (!$up || $up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
        aviso('Escolha o arquivo .xlsx da folha.', 'erro');
    } elseif ($up['size'] > 10 * 1024 * 1024 || !preg_match('/\.xlsx$/i', (string) $up['name'])) {
        aviso('Envie a planilha em .xlsx (até 10 MB).', 'erro');
    } else {
        $destino = $pasta . '/folha-' . bin2hex(random_bytes(8)) . '.xlsx';
        move_uploaded_file($up['tmp_name'], $destino);
        if ($sessao) {
            @unlink($sessao['arquivo']);
        }
        $_SESSION['importacao'] = $sessao = ['arquivo' => $destino, 'nome' => basename((string) $up['name']), 'mes' => $mes];
    }
}

if ($sessao && is_file($sessao['arquivo'])) {
    try {
        $folha = interpretar_folha(ler_xlsx($sessao['arquivo']));
        if (!$folha['abas']) {
            throw new RuntimeException('Não encontrei blocos "PACIENTE:" nesta planilha. Ela está no formato da Folha Equipe Multi?');
        }
        $jaLancado = $sessao['mes'] && in_array($sessao['mes'], array_column(importacoes_com_lancamentos(), 'mes'), true);
        if (eh_post() && ($_POST['acao'] ?? '') === 'gravar') {
            if ($jaLancado && empty($_POST['de_novo'])) {
                aviso("Os valores de " . mes_ref($sessao['mes'] . '-01') . ' já foram importados. Marque "lançar de novo" se quiser mesmo duplicar.', 'erro');
            } else {
                $relatorio = importar_folha($folha, true, $sessao['mes'], (int) usuario()['id']);
                $gravou = true;
                @unlink($sessao['arquivo']);
                unset($_SESSION['importacao']);
                aviso('Importação concluída.');
            }
        }
        $relatorio ??= importar_folha($folha, false, $sessao['mes']);
    } catch (Throwable $e) {
        aviso('Não consegui ler a planilha: ' . $e->getMessage(), 'erro');
        @unlink($sessao['arquivo']);
        unset($_SESSION['importacao']);
        $sessao = null;
        $folha = null;
    }
} elseif ($sessao) {
    unset($_SESSION['importacao']);
    $sessao = null;
}

cabecalho('Importar folha');
?>
<?php if (!$folha): ?>
<form method="post" enctype="multipart/form-data" class="formulario painel estreito">
  <?= csrf() ?><input type="hidden" name="acao" value="enviar">
  <p class="dica">Envie a <b>Folha Equipe Multi</b> (.xlsx). Cada aba vira uma categoria (convênio), cada bloco "PACIENTE:" vira um paciente
    e cada linha vira um colaborador com banco, agência, conta e Pix. O CPF não é importado.
    Antes de gravar você vê uma prévia. Quem já está cadastrado (mesmo nome) não é duplicado.</p>
  <label>Planilha (.xlsx)<input type="file" name="arquivo" accept=".xlsx" required></label>
  <label class="marcar"><input type="checkbox" name="lancar" value="1"> Lançar também os valores da folha (quantidade × valor unitário)</label>
  <label>Mês desses valores<input type="month" name="mes" value="<?= date('Y-m', strtotime('first day of last month')) ?>"></label>
  <small class="dica">Use para conferir um mês fechado no sistema. Convênios com fechamento próprio (Bensaude) não recebem valores.</small>
  <div class="acoes"><button class="btn primario">Ver prévia</button></div>
</form>
<?php foreach (importacoes_com_lancamentos() as $imp): if (!$imp['n']) { continue; } ?>
<form method="post" class="painel estreito">
  <?= csrf() ?><input type="hidden" name="acao" value="desfazer"><input type="hidden" name="importacao" value="<?= (int) $imp['auditoria']['id'] ?>">
  <h2>Valores importados de <?= e(mes_ref($imp['mes'] . '-01')) ?></h2>
  <p><b><?= $imp['n'] ?></b> lançamentos (<?= dinheiro($imp['total']) ?>) vieram da importação de <?= data_hora_br($imp['auditoria']['criado_em']) ?> e aparecem em Pagamentos como a pagar.</p>
  <?php if ($imp['mexidos']): ?><p class="dica"><?= $imp['mexidos'] ?> deles já foram pagos ou editados e não serão removidos.</p><?php endif; ?>
  <button class="btn perigo" data-confirmar="Remover os <?= $imp['n'] - $imp['mexidos'] ?> lançamentos importados? Pacientes e colaboradores continuam cadastrados.">Remover estes lançamentos</button>
</form>
<?php endforeach; ?>
<?php else: ?>
<section class="painel">
  <h2><?= $gravou ? 'Importado' : 'Prévia' ?> · <?= e($sessao['nome'] ?? 'folha') ?><?= $sessao['mes'] ?? null ? ' · valores de ' . e(mes_ref($sessao['mes'] . '-01')) : '' ?></h2>
  <div class="tabela-rolagem">
  <table class="tabela">
    <thead><tr><th>Aba</th><th>Categoria no sistema</th><th class="num">Pacientes</th><th class="num">Linhas</th><th class="num">Total (qtd × unit.)</th></tr></thead>
    <tbody>
    <?php foreach ($folha['abas'] as $aba => $d): ?>
      <tr><td><?= e($aba) ?></td><td><?= e($d['categoria']) ?><?= in_array($d['categoria'], $relatorio['categorias_novas'], true) ? ' <span class="selo neutro">nova</span>' : '' ?></td>
        <td class="num"><?= count($d['pacientes']) ?></td><td class="num"><?= array_sum(array_map(fn($p) => count($p['linhas']), $d['pacientes'])) ?></td>
        <td class="num"><?= dinheiro($relatorio['totais'][$aba] ?? 0) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td colspan="4">Total geral</td><td class="num"><?= dinheiro(array_sum($relatorio['totais'])) ?></td></tr></tfoot>
  </table>
  </div>
  <p><?= $gravou ? 'Gravado' : 'Será gravado' ?>: <b><?= $relatorio['pacientes_novos'] ?></b> pacientes novos (<?= $relatorio['pacientes_existentes'] ?> já existiam),
    <b><?= $relatorio['colaboradores_novos'] ?></b> colaboradores novos (<?= $relatorio['colaboradores_atualizados'] ?> completados, <?= $relatorio['colaboradores_existentes'] ?> já existiam)<?= $sessao['mes'] ?? null ? ', <b>' . $relatorio['lancamentos'] . '</b> lançamentos' : '' ?>.</p>
  <?php if ($relatorio['avisos']): ?>
    <h2>Conferir (<?= count($relatorio['avisos']) ?>)</h2>
    <ul class="lista-avisos"><?php foreach ($relatorio['avisos'] as $a): ?><li><?= e($a) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
  <?php if (!$gravou): ?>
  <form method="post" class="acoes">
    <?= csrf() ?>
    <?php if (!empty($jaLancado)): ?><label class="marcar"><input type="checkbox" name="de_novo" value="1"> Os valores deste mês já foram importados; lançar de novo (duplica)</label><?php endif; ?>
    <button class="btn primario" name="acao" value="gravar" data-confirmar="Gravar a importação?">Confirmar importação</button>
    <button class="btn" name="acao" value="cancelar" formnovalidate>Cancelar</button>
  </form>
  <?php else: ?>
    <p class="acoes"><a class="btn primario" href="<?= url('pacientes') ?>">Ver pacientes</a> <a class="btn" href="<?= url('colaboradores') ?>">Ver colaboradores</a>
    <?php if ($relatorio['lancamentos']): ?><a class="btn" href="<?= url('pagamentos') ?>">Pagamentos por banco</a><?php endif; ?></p>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php
rodape();
