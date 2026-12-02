<?php
// Importar a planilha de check-ins do TotalPass (Tokens .xlsx): conta as aulas de cada aluno no mês
// e deixa distribuir entre os profissionais. Cria os alunos que faltarem e os lançamentos (qtd x valor por aula).
exigir('plantao');
require __DIR__ . '/../importar_folha.php';

$eu = (int) usuario()['id'];
$convenios = array_filter(categorias_ativas('convenio'), fn($c) => (float) ($c['valor_aula'] ?? 0) > 0);
if (!$convenios) {
    aviso('Nenhuma categoria com valor por aula (ex.: Pilates TotalPass).', 'erro');
    redirecionar('plantao');
}
$catId = (int) ($_POST['cat'] ?? $_GET['cat'] ?? ($_SESSION['totalpass']['cat'] ?? array_key_first($convenios)));
$cat = $convenios[$catId] ?? reset($convenios);
$catId = (int) $cat['id'];
$sessao = $_SESSION['totalpass'] ?? null;

/** Lê a planilha do TotalPass: [['aluno' => ..., 'data' => 'Y-m-d', 'valor' => float], ...] */
function ler_checkins(string $arquivo): array
{
    $saida = [];
    foreach (ler_xlsx($arquivo) as $linhas) {
        $cols = null;
        foreach ($linhas as $r) {
            if ($cols === null) {
                $cab = array_map(fn($v) => chave_nome((string) $v), $r);
                if (in_array('VALIDADO EM', $cab, true) && in_array('COLABORADOR', $cab, true)) {
                    $cols = array_flip(array_filter($cab));
                }
                continue;
            }
            $nome = trim((string) ($r[$cols['COLABORADOR']] ?? ''));
            $quando = (string) ($r[$cols['VALIDADO EM']] ?? '');
            if ($nome === '' || !preg_match('#(\d{2})/(\d{2})/(\d{4})#', $quando, $m)) {
                continue;
            }
            $motivo = isset($cols['MOTIVO']) ? chave_nome((string) ($r[$cols['MOTIVO']] ?? '')) : '';
            if ($motivo !== '' && (str_contains($motivo, 'CANCEL') || str_contains($motivo, 'ESTORN'))) {
                continue;
            }
            $saida[] = ['aluno' => nome_proprio($nome), 'data' => "$m[3]-$m[2]-$m[1]",
                'valor' => isset($cols['REPASSE']) ? (float) numero_celula($r[$cols['REPASSE']] ?? null) : 0.0];
        }
    }
    return $saida;
}

if (eh_post() && ($_POST['acao'] ?? '') === 'cancelar') {
    unset($_SESSION['totalpass']);
    redirecionar('totalpass', ['cat' => $catId]);
}

if (eh_post() && ($_POST['acao'] ?? '') === 'enviar') {
    $up = $_FILES['arquivo'] ?? null;
    $mes = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) ($_POST['mes'] ?? '')) ? $_POST['mes'] : fechamento_padrao($cat);
    if (!$up || $up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name']) || !preg_match('/\.xlsx$/i', (string) $up['name'])) {
        aviso('Escolha a planilha do TotalPass (.xlsx).', 'erro');
    } else {
        try {
            $checkins = ler_checkins($up['tmp_name']);
            [$ini, $fim] = periodo_fechamento($cat, $mes);
            $doMes = array_filter($checkins, fn($c) => $c['data'] >= $ini && $c['data'] <= $fim);
            if (!$checkins) {
                aviso('Não encontrei check-ins nesta planilha. Ela é a planilha de Tokens do TotalPass?', 'erro');
            } elseif (!$doMes) {
                aviso('A planilha não tem check-ins de ' . rotulo_fechamento($cat, $mes) . '.', 'erro');
            } else {
                $alunos = [];
                foreach ($doMes as $c) {
                    $k = chave_nome($c['aluno']);
                    $alunos[$k] ??= ['nome' => $c['aluno'], 'qtd' => 0, 'valor' => $c['valor']];
                    $alunos[$k]['qtd']++;
                }
                uasort($alunos, fn($a, $b) => strcmp(chave_nome($a['nome']), chave_nome($b['nome'])));
                $_SESSION['totalpass'] = $sessao = ['cat' => $catId, 'mes' => $mes, 'alunos' => $alunos,
                    'fora' => count($checkins) - count($doMes), 'arquivo' => basename((string) $up['name'])];
            }
        } catch (Throwable $e) {
            aviso('Não consegui ler a planilha: ' . $e->getMessage(), 'erro');
        }
    }
}

$colabs = q('SELECT id, nome FROM colaboradores WHERE ativo = 1 ORDER BY nome')->fetchAll();
$idsColab = array_map('intval', array_column($colabs, 'id'));

if ($sessao && eh_post() && ($_POST['acao'] ?? '') === 'gravar') {
    $valorAula = (float) $cat['valor_aula'];
    $data = periodo_fechamento($cat, $sessao['mes'])[1];
    $erros = [];
    $plano = [];
    foreach ($sessao['alunos'] as $k => $a) {
        $soma = 0;
        $linhas = [];
        foreach ((array) ($_POST['dist'][md5($k)] ?? []) as $d) {
            $cid = (int) ($d['colab'] ?? 0);
            $q = (int) ($d['qtd'] ?? 0);
            if ($cid && $q > 0) {
                if (!in_array($cid, $idsColab, true)) {
                    continue;
                }
                $linhas[] = [$cid, $q];
                $soma += $q;
            }
        }
        if (!$linhas) {
            $erros[] = "{$a['nome']}: escolha o profissional.";
        } elseif ($soma !== $a['qtd']) {
            $erros[] = "{$a['nome']}: distribuiu $soma aulas, mas o TotalPass tem {$a['qtd']}.";
        }
        $plano[$k] = $linhas;
    }
    $_SESSION['totalpass']['plano'] = $plano;
    if ($erros) {
        aviso('Confira antes de gravar: ' . implode(' ', array_slice($erros, 0, 6)) . (count($erros) > 6 ? ' (e mais ' . (count($erros) - 6) . ')' : ''), 'erro');
    } else {
        $agora = date('Y-m-d H:i:s');
        $n = 0;
        $total = 0.0;
        db()->beginTransaction();
        try {
            foreach ($sessao['alunos'] as $k => $a) {
                $pid = (int) q('SELECT id FROM pacientes WHERE categoria_id = ? AND nome = ?', [$catId, $a['nome']])->fetchColumn();
                if (!$pid) {
                    foreach (q('SELECT id, nome FROM pacientes WHERE categoria_id = ?', [$catId])->fetchAll() as $p) {
                        if (chave_nome($p['nome']) === $k) {
                            $pid = (int) $p['id'];
                            break;
                        }
                    }
                }
                if (!$pid) {
                    q('INSERT INTO pacientes (nome, categoria_id, valor_plantao, ativo, criado_em) VALUES (?,?,0,1,?)', [$a['nome'], $catId, $agora]);
                    $pid = (int) db()->lastInsertId();
                }
                foreach ($plano[$k] as [$cid, $qtd]) {
                    $bruto = round($qtd * $valorAula, 2);
                    q('INSERT INTO plantoes (paciente_id, colaborador_id, categoria_id, data, turno, quantidade, valor_unitario, valor_bruto, valor, valor_padrao,
                        observacao, pago, criado_por, criado_em) VALUES (?,?,?,?,?,?,?,?,?,0,?,0,?,?)',
                        [$pid, $cid, $catId, $data, 'S', $qtd, $valorAula, $bruto, repasse($cat, $bruto), cifrar('Importado do TotalPass'), $eu, $agora]);
                    $n++;
                    $total += $bruto;
                }
            }
            auditar('importou', 'totalpass', $catId, sprintf('Importou o TotalPass de %s: %d alunos, %d lançamentos, %s',
                rotulo_fechamento($cat, $sessao['mes']), count($sessao['alunos']), $n, dinheiro($total)));
            db()->commit();
        } catch (Throwable $e) {
            db()->rollBack();
            throw $e;
        }
        unset($_SESSION['totalpass']);
        aviso("TotalPass importado: $n lançamentos, " . dinheiro($total) . '.');
        redirecionar('fechamento', ['cat' => $catId, 'mes' => $sessao['mes']]);
    }
}

$jaLancado = $sessao ? (int) q('SELECT COUNT(*) FROM plantoes WHERE categoria_id = ? AND data BETWEEN ? AND ?', [$catId, ...periodo_fechamento($cat, $sessao['mes'])])->fetchColumn() : 0;

cabecalho('Importar TotalPass');
?>
<?php if (!$sessao): ?>
<form method="post" enctype="multipart/form-data" class="formulario painel estreito">
  <?= csrf() ?><input type="hidden" name="acao" value="enviar">
  <p class="dica">No site do TotalPass, baixe a planilha de <b>Tokens</b> (pode ser de 30, 60 ou 90 dias). O sistema pega só os check-ins
    do mês escolhido, conta as aulas de cada aluno e você só distribui entre os profissionais. Cada aula vale <?= dinheiro($cat['valor_aula']) ?>.</p>
  <?php if (count($convenios) > 1): ?>
  <label>Categoria<select name="cat"><?php foreach ($convenios as $c): ?><option value="<?= $c['id'] ?>" <?= (int) $c['id'] === $catId ? 'selected' : '' ?>><?= e($c['nome']) ?></option><?php endforeach; ?></select></label>
  <?php else: ?><input type="hidden" name="cat" value="<?= $catId ?>"><?php endif; ?>
  <label>Mês<select name="mes"><?php foreach (meses_fechamento($cat) as $ym => $nm): ?><option value="<?= $ym ?>" <?= $ym === fechamento_padrao($cat) ? 'selected' : '' ?>><?= e($nm) ?></option><?php endforeach; ?></select></label>
  <label>Planilha do TotalPass (.xlsx)<input type="file" name="arquivo" accept=".xlsx" required></label>
  <div class="acoes"><button class="btn primario">Ler planilha</button> <a class="btn" href="<?= url('plantao', ['cat' => $catId]) ?>">Voltar</a></div>
</form>
<?php else:
    $plano = $sessao['plano'] ?? [];
    $totalAulas = array_sum(array_column($sessao['alunos'], 'qtd'));
?>
<form method="post" class="painel" id="form-totalpass">
  <?= csrf() ?><input type="hidden" name="cat" value="<?= $catId ?>">
  <h2><?= e($cat['nome']) ?> · <?= e(rotulo_fechamento($cat, $sessao['mes'])) ?></h2>
  <p><b><?= count($sessao['alunos']) ?></b> alunos, <b><?= $totalAulas ?></b> aulas × <?= dinheiro($cat['valor_aula']) ?> = <b><?= dinheiro($totalAulas * (float) $cat['valor_aula']) ?></b>.
    <?= $sessao['fora'] ? "{$sessao['fora']} check-ins de outros meses foram ignorados." : '' ?></p>
  <?php if ($jaLancado): ?><p class="aviso erro">Atenção: já existem <?= $jaLancado ?> lançamentos de <?= e($cat['nome']) ?> neste mês. Importar de novo vai somar com eles.</p><?php endif; ?>
  <div class="dupla">
    <label>Profissional para todos
      <select id="tp-todos"><option value="">Escolha…</option><?php foreach ($colabs as $c): ?><option value="<?= $c['id'] ?>"><?= e($c['nome']) ?></option><?php endforeach; ?></select>
    </label>
  </div>
  <small class="dica">Escolha um profissional para todos e depois ajuste quem teve aula com outro (use a segunda linha para dividir as aulas).</small>
  <div class="tabela-rolagem">
  <table class="tabela totalpass">
    <thead><tr><th>Aluno</th><th class="num">Aulas</th><th>Profissional</th><th class="num">Aulas</th><th>Outro profissional</th><th class="num">Aulas</th></tr></thead>
    <tbody>
    <?php foreach ($sessao['alunos'] as $k => $a): $h = md5($k); $pl = $plano[$k] ?? []; ?>
      <tr data-total="<?= $a['qtd'] ?>">
        <td data-rotulo="Aluno"><?= e($a['nome']) ?></td>
        <td class="num" data-rotulo="Aulas"><b><?= $a['qtd'] ?></b></td>
        <?php for ($i = 0; $i < 2; $i++): ?>
        <td data-rotulo="<?= $i ? 'Outro' : 'Profissional' ?>"><select name="dist[<?= $h ?>][<?= $i ?>][colab]" class="<?= $i ? '' : 'tp-principal' ?>"><option value="">—</option>
          <?php foreach ($colabs as $c): ?><option value="<?= $c['id'] ?>" <?= (int) ($pl[$i][0] ?? 0) === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nome']) ?></option><?php endforeach; ?></select></td>
        <td class="num" data-rotulo="Aulas"><input type="number" min="0" max="<?= $a['qtd'] ?>" name="dist[<?= $h ?>][<?= $i ?>][qtd]" class="tp-qtd" value="<?= (int) ($pl[$i][1] ?? ($i ? 0 : $a['qtd'])) ?>"></td>
        <?php endfor; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="acoes">
    <button class="btn primario" name="acao" value="gravar" data-confirmar="Gravar os lançamentos do TotalPass?">Gravar lançamentos</button>
    <button class="btn" name="acao" value="cancelar" formnovalidate>Cancelar</button>
  </div>
</form>
<?php endif; ?>
<?php
rodape();
