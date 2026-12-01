<?php
// Categorias de lançamento: Plantões (quantidade x valor) e convênios (fechamento, repasse e avaliação)
exigir_admin();

$id = (int) ($_GET['id'] ?? 0);
$editando = $id ? (categorias()[$id] ?? null) : null;

if (eh_post()) {
    $cid = (int) ($_POST['id'] ?? 0);
    $nome = limpar_nome($_POST['nome'] ?? '');
    $tipo = ($_POST['tipo'] ?? '') === 'convenio' ? 'convenio' : 'plantao';
    $dia = (int) ($_POST['dia_fechamento'] ?? 0);
    $partes = (int) ($_POST['repasse_partes'] ?? 1);
    $de = (int) ($_POST['repasse_de'] ?? 1);
    $aval = trim($_POST['valor_avaliacao'] ?? '') === '' ? null : para_valor($_POST['valor_avaliacao']);
    $ativo = $cid && !isset($_POST['ativo']) ? 0 : 1;
    if ($tipo === 'plantao') {
        [$dia, $partes, $de, $aval] = [0, 1, 1, null];
    }

    if (mb_strlen($nome) < 2) {
        aviso('Informe o nome da categoria.', 'erro');
    } elseif ($dia < 0 || $dia > 28) {
        aviso('O dia de fechamento vai de 1 a 28 (deixe 0 para o mês inteiro).', 'erro');
    } elseif ($de < 1 || $de > 20 || $partes < 1 || $partes > $de) {
        aviso('Repasse inválido: o profissional recebe de 1 até todas as partes.', 'erro');
    } elseif ($cid === 1 && !$ativo) {
        aviso('A categoria Plantões não pode ser desativada.', 'erro');
    } else {
        $par = [$nome, $tipo, $dia ?: null, $partes, $de, $aval, $ativo];
        if ($cid && isset(categorias()[$cid])) {
            q('UPDATE categorias SET nome=?, tipo=?, dia_fechamento=?, repasse_partes=?, repasse_de=?, valor_avaliacao=?, ativo=? WHERE id=?', [...$par, $cid]);
            auditar('editou', 'categoria', $cid, "Editou a categoria $nome (" . ($tipo === 'convenio' ? "fechamento dia $dia, repasse $partes/$de" . ($aval ? ', avaliação ' . dinheiro($aval) : '') : 'plantões') . ')');
            aviso('Categoria atualizada. Lançamentos já feitos mantêm os valores que tinham.');
        } else {
            q('INSERT INTO categorias (nome, tipo, dia_fechamento, repasse_partes, repasse_de, valor_avaliacao, ativo, criado_em) VALUES (?,?,?,?,?,?,?,?)', [...$par, date('Y-m-d H:i:s')]);
            auditar('criou', 'categoria', (int) db()->lastInsertId(), "Cadastrou a categoria $nome");
            aviso('Categoria cadastrada.');
        }
        redirecionar('categorias');
    }
}

$uso = [];
foreach (q('SELECT categoria_id, COUNT(*) AS n FROM plantoes GROUP BY categoria_id')->fetchAll() as $r) {
    $uso[(int) $r['categoria_id']] = (int) $r['n'];
}
$c = $editando ?? ['id' => 0, 'nome' => '', 'tipo' => 'convenio', 'dia_fechamento' => 20, 'repasse_partes' => 2, 'repasse_de' => 3, 'valor_avaliacao' => null, 'ativo' => 1];

cabecalho('Categorias');
?>
<div class="grade-form">
  <form method="post" class="formulario painel" id="form-categoria">
    <?= csrf() ?>
    <h2><?= $editando ? 'Editar categoria' : 'Nova categoria (convênio)' ?></h2>
    <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
    <label>Nome<input name="nome" required maxlength="60" placeholder="Ex.: Bensaude" value="<?= e($c['nome']) ?>"></label>
    <label>Como lança
      <select name="tipo" <?= (int) $c['id'] === 1 ? 'disabled' : '' ?>>
        <option value="convenio" <?= $c['tipo'] === 'convenio' ? 'selected' : '' ?>>Convênio: sessões/avaliações com valor total do analítico</option>
        <option value="plantao" <?= $c['tipo'] === 'plantao' ? 'selected' : '' ?>>Plantões: quantidade × valor unitário</option>
      </select>
      <?php if ((int) $c['id'] === 1): ?><input type="hidden" name="tipo" value="plantao"><?php endif; ?>
    </label>
    <div class="so-convenio">
      <label>Dia do fechamento
        <input type="number" name="dia_fechamento" min="0" max="28" value="<?= (int) $c['dia_fechamento'] ?>">
        <small class="dica">20 = fecha do dia 21 ao dia 20. Deixe 0 para o mês inteiro (dia 1 ao último dia).</small>
      </label>
      <div class="dupla">
        <label>Profissional recebe (partes)<input type="number" name="repasse_partes" min="1" max="20" value="<?= (int) $c['repasse_partes'] ?>"></label>
        <label>de (total de partes)<input type="number" name="repasse_de" min="1" max="20" value="<?= (int) $c['repasse_de'] ?>"></label>
      </div>
      <small class="dica">Bensaude: 2 de 3 (profissional 2/3, Vitality 1/3). Para 100% ao profissional, use 1 de 1.</small>
      <label>Valor da avaliação (R$)<input name="valor_avaliacao" inputmode="decimal" placeholder="47,62" value="<?= $c['valor_avaliacao'] !== null ? number_format((float) $c['valor_avaliacao'], 2, ',', '') : '' ?>"></label>
    </div>
    <?php if ($editando && (int) $c['id'] !== 1): ?>
      <label class="marcar"><input type="checkbox" name="ativo" <?= $c['ativo'] ? 'checked' : '' ?>> Ativa (aparece no lançamento)</label>
    <?php endif; ?>
    <div class="acoes">
      <button class="btn primario"><?= $editando ? 'Salvar' : 'Cadastrar' ?></button>
      <?php if ($editando): ?><a class="btn" href="<?= url('categorias') ?>">Cancelar</a><?php endif; ?>
    </div>
  </form>

  <div class="tabela-rolagem">
  <table class="tabela">
    <thead><tr><th>Categoria</th><th>Regras</th><th class="num">Lançamentos</th><th>Situação</th><th></th></tr></thead>
    <tbody>
    <?php foreach (categorias() as $x): ?>
      <tr class="<?= $x['ativo'] ? '' : 'inativo' ?>">
        <td><?= e($x['nome']) ?></td>
        <td><?php if (eh_convenio($x)): ?>
          Convênio · <?= (int) $x['dia_fechamento'] ? 'fecha dia ' . ((int) $x['dia_fechamento'] + 1) . ' a ' . (int) $x['dia_fechamento'] : 'mês inteiro' ?>
          · profissional <?= e(repasse_texto($x)) ?><?= $x['valor_avaliacao'] !== null ? ' · avaliação ' . dinheiro($x['valor_avaliacao']) : '' ?>
        <?php else: ?>Plantões · quantidade × valor unitário<?php endif; ?></td>
        <td class="num"><?= $uso[(int) $x['id']] ?? 0 ?></td>
        <td><span class="selo <?= $x['ativo'] ? 'pago' : 'neutro' ?>"><?= $x['ativo'] ? 'Ativa' : 'Inativa' ?></span></td>
        <td><a href="<?= url('categorias', ['id' => $x['id']]) ?>">Editar</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php
rodape();
