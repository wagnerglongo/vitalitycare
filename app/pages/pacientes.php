<?php
exigir('pacientes');

$id = (int) ($_GET['id'] ?? 0);
$editando = $id ? q('SELECT * FROM pacientes WHERE id = ?', [$id])->fetch() : null;

if (eh_post()) {
    $nome = preg_replace('/\s+/', ' ', trim($_POST['nome'] ?? ''));
    $catId = (int) ($_POST['categoria_id'] ?? 1);
    $catId = isset(categorias()[$catId]) ? $catId : 1;
    $convenio = eh_convenio(categoria($catId));
    $valor = $convenio || trim($_POST['valor_plantao'] ?? '') === '' ? 0.0 : para_valor($_POST['valor_plantao']);
    $obs = trim($_POST['observacao'] ?? '') ?: null;
    $ativo = isset($_POST['ativo']) ? 1 : 0;
    $setor = (string) ($_POST['setor'] ?? '');
    $setor = isset(SETORES_PACIENTE[$setor]) && $setor !== '' ? $setor : null;
    $pid = (int) ($_POST['id'] ?? 0);

    if ($nome === '' || $valor < 0) {
        aviso('Informe o nome do paciente.', 'erro');
    } elseif (q('SELECT 1 FROM pacientes WHERE LOWER(nome) = LOWER(?) AND id <> ?', [$nome, $pid])->fetch()) {
        aviso('Já existe um paciente com esse nome. Use o cadastro existente para manter os dados padronizados.', 'erro');
    } elseif ($pid) {
        $antes = q('SELECT * FROM pacientes WHERE id = ?', [$pid])->fetch();
        if ($convenio) {
            $valor = (float) $antes['valor_plantao'];
        }
        q('UPDATE pacientes SET nome=?, categoria_id=?, setor=?, valor_plantao=?, observacao=?, ativo=? WHERE id=?', [$nome, $catId, $setor, $valor, cifrar($obs), $ativo, $pid]);
        $mudou = [];
        if ($antes['nome'] !== $nome) { $mudou[] = "nome: {$antes['nome']} → $nome"; }
        if ((int) $antes['categoria_id'] !== $catId) { $mudou[] = 'categoria: ' . categoria((int) $antes['categoria_id'])['nome'] . ' → ' . categoria($catId)['nome']; }
        if ((string) $antes['setor'] !== (string) $setor) { $mudou[] = 'setor: ' . SETORES_PACIENTE[(string) $antes['setor']] . ' → ' . SETORES_PACIENTE[(string) $setor]; }
        if (abs((float) $antes['valor_plantao'] - $valor) > 0.004) { $mudou[] = 'valor do plantão: ' . dinheiro($antes['valor_plantao']) . ' → ' . dinheiro($valor); }
        if ((int) $antes['ativo'] !== $ativo) { $mudou[] = $ativo ? 'reativado' : 'desativado'; }
        if ((string) $antes['observacao'] !== (string) $obs) { $mudou[] = 'observação alterada'; }
        auditar('editou', 'paciente', $pid, "Editou o paciente {$antes['nome']}" . ($mudou ? ' — ' . implode('; ', $mudou) : ''));
        aviso('Paciente atualizado. Os plantões já lançados mantêm o valor que tinham.');
        redirecionar('pacientes');
    } else {
        q('INSERT INTO pacientes (nome, categoria_id, setor, valor_plantao, observacao, ativo, criado_em) VALUES (?,?,?,?,?,1,?)', [$nome, $catId, $setor, $valor, cifrar($obs), date('Y-m-d H:i:s')]);
        auditar('criou', 'paciente', (int) db()->lastInsertId(), "Cadastrou o paciente $nome (" . ($convenio ? categoria($catId)['nome'] : 'plantão ' . dinheiro($valor)) . ')');
        aviso('Paciente cadastrado.');
        redirecionar('pacientes');
    }
}

$setorLista = setor_filtro();
$lista = q('SELECT pa.*, (SELECT COALESCE(SUM(pl.quantidade), 0) FROM plantoes pl WHERE pl.paciente_id = pa.id) AS qtd FROM pacientes pa'
    . ($setorLista !== '' ? ' WHERE ' . sql_paciente_no_setor($setorLista, 'pa') : '') . ' ORDER BY pa.ativo DESC, pa.nome')->fetchAll();

cabecalho('Pacientes');
?>
<div class="grade-form">
  <form method="post" class="formulario painel">
    <?= csrf() ?>
    <h2><?= $editando ? 'Editar paciente' : 'Novo paciente' ?></h2>
    <input type="hidden" name="id" value="<?= (int) ($editando['id'] ?? 0) ?>">
    <label>Nome completo<input name="nome" required maxlength="120" value="<?= e($editando['nome'] ?? '') ?>"></label>
    <?php if (count(categorias()) > 1): $catAtual = (int) ($editando['categoria_id'] ?? 1); ?>
    <label>Categoria
      <select name="categoria_id" id="paciente-categoria">
        <?php foreach (categorias() as $c): if (!$c['ativo'] && (int) $c['id'] !== $catAtual) { continue; } ?>
          <option value="<?= $c['id'] ?>" data-convenio="<?= eh_convenio($c) ? '1' : '0' ?>" <?= (int) $c['id'] === $catAtual ? 'selected' : '' ?>><?= e($c['nome']) ?></option>
        <?php endforeach; ?>
      </select>
      <small class="dica">Nos convênios (ex.: Bensaude) o valor vem do analítico em cada lançamento.</small>
    </label>
    <?php endif; ?>
    <?php if (categorias_ativas('convenio')): $setorAtual = (string) ($editando['setor'] ?? ''); ?>
    <label>Setor
      <select name="setor">
        <?php foreach (SETORES_PACIENTE as $k => $nomeSetor): ?><option value="<?= e($k) ?>" <?= $setorAtual === $k ? 'selected' : '' ?>><?= e($nomeSetor) ?></option><?php endforeach; ?>
      </select>
      <small class="dica">Em qual setor o paciente aparece (listas e Lançar). Automático segue a categoria: convênio da clínica = Clínica, o resto = Equipe multi. "Os dois" aparece nos dois.</small>
    </label>
    <?php endif; ?>
    <label class="so-plantao">Valor do plantão (R$)<input name="valor_plantao"  inputmode="decimal" placeholder="150,00" value="<?= $editando ? number_format((float) $editando['valor_plantao'], 2, ',', '') : '' ?>">
      <small class="dica">Valor unitário que aparece sozinho no lançamento. Mudar o valor não altera os plantões já lançados.</small></label>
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
  <?php abas_setor($setorLista); ?>
  <input type="search" class="busca-tabela" data-filtrar-tabela placeholder="🔍 Procurar paciente pelo nome..." autocomplete="off" aria-label="Procurar paciente">
  <p class="dica sem-resultado-tabela" hidden>Nenhum paciente encontrado com esse nome.</p>
  <div class="tabela-rolagem">
  <table class="tabela">
    <thead><tr><th>Paciente</th><th class="num">Valor do plantão</th><th class="num">Plantões</th><th>Situação</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($lista as $x): ?>
      <tr class="<?= $x['ativo'] ? '' : 'inativo' ?>">
        <td><?= e($x['nome']) ?><?php if ($x['observacao']): ?><small class="obs"><?= e($x['observacao']) ?></small><?php endif; ?>
          <?php if (categorias_ativas('convenio')): $sp = setor_paciente($x); ?><small class="obs">Setor: <?= e($sp === 'ambos' ? 'Equipe multi e Clínica' : SETORES_CURTO[$sp]) ?></small><?php endif; ?></td>
        <td class="num"><?= eh_convenio(categoria((int) $x['categoria_id'])) || (float) $x['valor_plantao'] <= 0 ? '<span class="selo neutro">' . e(categoria((int) $x['categoria_id'])['nome']) . '</span>' : dinheiro($x['valor_plantao']) ?></td>
        <td class="num"><?= (int) $x['qtd'] ?></td>
        <td><span class="selo <?= $x['ativo'] ? 'pago' : 'neutro' ?>"><?= $x['ativo'] ? 'Ativo' : 'Inativo' ?></span></td>
        <td><a href="<?= url('pacientes', ['id' => $x['id']]) ?>">Editar</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$lista): ?><tr><td colspan="5" class="vazio">Nenhum paciente cadastrado.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
  </div>
</div>
<?php
rodape();
