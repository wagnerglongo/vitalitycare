<?php
exigir('pacientes');

$id = (int) ($_GET['id'] ?? 0);
$editando = $id ? q('SELECT * FROM pacientes WHERE id = ?', [$id])->fetch() : null;

if (eh_post()) {
    $nome = preg_replace('/\s+/', ' ', trim($_POST['nome'] ?? ''));
    $valor = para_valor($_POST['valor_plantao'] ?? '');
    // valores dos outros turnos: vazio = segue a regra (noturno = diurno, meio = metade)
    $opc = fn(string $k) => ($v = para_valor((string) ($_POST[$k] ?? ''))) > 0 ? $v : null;
    $extras = ['valor_noturno' => $opc('valor_noturno'), 'valor_meio_diurno' => $opc('valor_meio_diurno'), 'valor_meio_noturno' => $opc('valor_meio_noturno')];
    $horas = (int) ($_POST['horas_padrao'] ?? 12);
    $horas = $horas >= 1 && $horas <= 24 ? $horas : 12;
    $obs = trim($_POST['observacao'] ?? '') ?: null;
    $ativo = isset($_POST['ativo']) ? 1 : 0;
    $pid = (int) ($_POST['id'] ?? 0);

    if ($nome === '' || $valor <= 0) {
        aviso('Informe o nome e o valor do plantão.', 'erro');
    } elseif (q('SELECT 1 FROM pacientes WHERE LOWER(nome) = LOWER(?) AND id <> ?', [$nome, $pid])->fetch()) {
        aviso('Já existe um paciente com esse nome. Use o cadastro existente para manter os dados padronizados.', 'erro');
    } elseif ($pid) {
        $antes = q('SELECT * FROM pacientes WHERE id = ?', [$pid])->fetch();
        q('UPDATE pacientes SET nome=?, valor_plantao=?, valor_noturno=?, valor_meio_diurno=?, valor_meio_noturno=?, horas_padrao=?, observacao=?, ativo=? WHERE id=?',
            [$nome, $valor, ...array_values($extras), $horas, cifrar($obs), $ativo, $pid]);
        if (((int) $antes['horas_padrao'] ?: 12) !== $horas) { $mudou[] = 'cobertura: ' . ((int) $antes['horas_padrao'] ?: 12) . "h → {$horas}h"; }
        $depois = ['valor_plantao' => $valor] + $extras;
        $mudou = [];
        if ($antes['nome'] !== $nome) { $mudou[] = "nome: {$antes['nome']} → $nome"; }
        foreach (TURNOS as $t => [$nomeTurno]) {
            $va = valor_padrao_turno($antes, $t);
            $vd = valor_padrao_turno($depois, $t);
            if (abs($va - $vd) > 0.004) { $mudou[] = mb_strtolower($nomeTurno) . ': ' . dinheiro($va) . ' → ' . dinheiro($vd); }
        }
        if ((int) $antes['ativo'] !== $ativo) { $mudou[] = $ativo ? 'reativado' : 'desativado'; }
        if ((string) $antes['observacao'] !== (string) $obs) { $mudou[] = 'observação alterada'; }
        auditar('editou', 'paciente', $pid, "Editou o paciente {$antes['nome']}" . ($mudou ? ' — ' . implode('; ', $mudou) : ''));
        aviso('Paciente atualizado. Os plantões já lançados mantêm o valor que tinham.');
        redirecionar('pacientes');
    } else {
        q('INSERT INTO pacientes (nome, valor_plantao, valor_noturno, valor_meio_diurno, valor_meio_noturno, horas_padrao, observacao, ativo, criado_em) VALUES (?,?,?,?,?,?,?,1,?)',
            [$nome, $valor, ...array_values($extras), $horas, cifrar($obs), date('Y-m-d H:i:s')]);
        $novo = ['valor_plantao' => $valor] + $extras;
        $resumo = implode(' · ', array_map(fn($t) => TURNOS[$t][0] . ' ' . dinheiro(valor_padrao_turno($novo, $t)), array_keys(TURNOS)));
        auditar('criou', 'paciente', (int) db()->lastInsertId(), "Cadastrou o paciente $nome (cobertura {$horas}h · $resumo)");
        aviso('Paciente cadastrado.');
        redirecionar('pacientes');
    }
}

$lista = q('SELECT pa.*, (SELECT COUNT(*) FROM plantoes pl WHERE pl.paciente_id = pa.id) AS qtd FROM pacientes pa ORDER BY pa.ativo DESC, pa.nome')->fetchAll();

cabecalho('Pacientes');
?>
<div class="grade-form">
  <form method="post" class="formulario painel">
    <?= csrf() ?>
    <h2><?= $editando ? 'Editar paciente' : 'Novo paciente' ?></h2>
    <input type="hidden" name="id" value="<?= (int) ($editando['id'] ?? 0) ?>">
    <label>Nome completo<input name="nome" required maxlength="120" value="<?= e($editando['nome'] ?? '') ?>"></label>
    <?php $vt = fn(string $col) => $editando && (float) ($editando[$col] ?? 0) > 0 ? number_format((float) $editando[$col], 2, ',', '') : ''; ?>
    <?php $hp = (int) ($editando['horas_padrao'] ?? 0) ?: 12; ?>
    <label>Cobertura do paciente (horas por dia)
      <select name="horas_padrao">
        <?php foreach ([6, 12, 18, 24] as $hh): ?><option value="<?= $hh ?>" <?= $hp === $hh ? 'selected' : '' ?>><?= $hh ?> horas</option><?php endforeach; ?>
      </select>
      <small class="dica">Só informativo. Os plantões são lançados de 12h (ex.: 24h = um diurno + um noturno) ou de 6h no meio plantão.</small>
    </label>
    <fieldset class="valores-turno">
      <legend>Valor padrão por turno (R$, base 12 horas)</legend>
      <label>☀️ Diurno<input name="valor_plantao" required inputmode="decimal" placeholder="150,00" value="<?= $vt('valor_plantao') ?>"></label>
      <label>🌙 Noturno<input name="valor_noturno" inputmode="decimal" placeholder="igual ao diurno" value="<?= $vt('valor_noturno') ?>"></label>
      <label>🌤️ Meio diurno<input name="valor_meio_diurno" inputmode="decimal" placeholder="metade do diurno" value="<?= $vt('valor_meio_diurno') ?>"></label>
      <label>🌘 Meio noturno<input name="valor_meio_noturno" inputmode="decimal" placeholder="metade do noturno" value="<?= $vt('valor_meio_noturno') ?>"></label>
      <small class="dica">Valores do plantão de 12h. Só o diurno é obrigatório: noturno em branco = igual ao diurno; meio plantão (6h) em branco = metade. Mudar um valor não altera os plantões já lançados.</small>
    </fieldset>
    <label>Observação<input name="observacao" maxlength="255" value="<?= e($editando['observacao'] ?? '') ?>"></label>
    <?php if ($editando): ?>
      <label class="marcar"><input type="checkbox" name="ativo" <?= $editando['ativo'] ? 'checked' : '' ?>> Ativo (aparece na lista de lançamento)</label>
    <?php endif; ?>
    <div class="acoes">
      <button class="btn primario"><?= $editando ? 'Salvar' : 'Cadastrar' ?></button>
      <?php if ($editando): ?><a class="btn" href="<?= url('pacientes') ?>">Cancelar</a><?php endif; ?>
    </div>
  </form>

  <div class="lista-busca">
  <input type="search" class="busca-tabela" data-filtrar-tabela placeholder="🔍 Procurar paciente pelo nome..." autocomplete="off" aria-label="Procurar paciente">
  <p class="dica sem-resultado-tabela" hidden>Nenhum paciente encontrado com esse nome.</p>
  <div class="tabela-rolagem">
  <table class="tabela">
    <thead><tr><th>Paciente</th><th class="num">☀️ Diurno</th><th class="num">🌙 Noturno</th><th class="num">🌤️ Meio D.</th><th class="num">🌘 Meio N.</th><th class="num">Cobertura</th><th class="num">Plantões</th><th>Situação</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($lista as $x): ?>
      <tr class="<?= $x['ativo'] ? '' : 'inativo' ?>">
        <td><?= e($x['nome']) ?><?php if ($x['observacao']): ?><small class="obs"><?= e($x['observacao']) ?></small><?php endif; ?></td>
        <?php foreach (array_keys(TURNOS) as $t): $proprio = (float) ($x[COLUNA_VALOR_TURNO[$t]] ?? 0) > 0; ?>
          <td class="num<?= $proprio ? '' : ' automatico' ?>" title="<?= $proprio ? 'Valor cadastrado' : 'Calculado pela regra' ?>"><?= dinheiro(valor_padrao_turno($x, $t)) ?></td>
        <?php endforeach; ?>
        <td class="num"><?= (int) ($x['horas_padrao'] ?: 12) ?>h</td>
        <td class="num"><?= (int) $x['qtd'] ?></td>
        <td><span class="selo <?= $x['ativo'] ? 'pago' : 'neutro' ?>"><?= $x['ativo'] ? 'Ativo' : 'Inativo' ?></span></td>
        <td><a href="<?= url('pacientes', ['id' => $x['id']]) ?>">Editar</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$lista): ?><tr><td colspan="9" class="vazio">Nenhum paciente cadastrado.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
  </div>
</div>
<?php
rodape();
