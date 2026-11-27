<?php
// Colaboradores: quem faz os plantões. Não acessam o sistema; ficam cadastrados com os dados para pagamento.
exigir('colaboradores');

$id = (int) ($_GET['id'] ?? 0);
$editando = $id ? q('SELECT * FROM colaboradores WHERE id = ?', [$id])->fetch() : null;

if (eh_post()) {
    $cid = (int) ($_POST['id'] ?? 0);
    $dados = [
        'nome' => limpar_nome($_POST['nome'] ?? ''),
        'pix' => trim($_POST['pix'] ?? '') ?: null,
        'banco' => limpar_nome($_POST['banco'] ?? '') ?: null,
        'agencia' => trim($_POST['agencia'] ?? '') ?: null,
        'conta' => trim($_POST['conta'] ?? '') ?: null,
        'tipo_conta' => in_array($_POST['tipo_conta'] ?? '', ['corrente', 'poupanca'], true) ? $_POST['tipo_conta'] : null,
        'observacao' => trim($_POST['observacao'] ?? '') ?: null,
    ];
    $ativo = $cid ? (isset($_POST['ativo']) ? 1 : 0) : 1;
    // dados bancários e observação vão criptografados para o banco
    $gravar = $dados;
    foreach (['pix', 'agencia', 'conta', 'observacao'] as $k) {
        $gravar[$k] = cifrar($dados[$k]);
    }
    [$igual] = buscar_nome('colaboradores', $dados['nome'], $cid);

    if (mb_strlen($dados['nome']) < 3) {
        aviso('Informe o nome do colaborador.', 'erro');
    } elseif ($igual) {
        aviso('Já existe um colaborador com esse nome. Edite o cadastro existente para manter os dados padronizados.', 'erro');
    } elseif ($cid) {
        $antes = q('SELECT * FROM colaboradores WHERE id = ?', [$cid])->fetch();
        q('UPDATE colaboradores SET nome=?, pix=?, banco=?, agencia=?, conta=?, tipo_conta=?, observacao=?, ativo=? WHERE id=?', [...array_values($gravar), $ativo, $cid]);
        $mudou = [];
        foreach ($dados as $k => $v) {
            if ((string) $antes[$k] !== (string) $v) {
                $mudou[] = $k;
            }
        }
        if ((int) $antes['ativo'] !== $ativo) {
            $mudou[] = $ativo ? 'reativado' : 'desativado';
        }
        auditar('editou', 'colaborador', $cid, "Editou o colaborador {$antes['nome']}" . ($mudou ? ' — alterou: ' . implode(', ', $mudou) : ''));
        aviso('Colaborador atualizado.');
        redirecionar('colaboradores');
    } else {
        q('INSERT INTO colaboradores (nome, pix, banco, agencia, conta, tipo_conta, observacao, ativo, criado_em) VALUES (?,?,?,?,?,?,?,1,?)', [...array_values($gravar), date('Y-m-d H:i:s')]);
        auditar('criou', 'colaborador', (int) db()->lastInsertId(), "Cadastrou o colaborador {$dados['nome']}");
        aviso('Colaborador cadastrado.');
        redirecionar('colaboradores');
    }
    $editando = $dados + ['id' => $cid, 'ativo' => $ativo];
}

$lista = q('SELECT co.*, (SELECT COALESCE(SUM(pl.quantidade), 0) FROM plantoes pl WHERE pl.colaborador_id = co.id) AS qtd,
    (SELECT COALESCE(SUM(valor), 0) FROM plantoes pl WHERE pl.colaborador_id = co.id AND pl.pago = 0) AS a_pagar
    FROM colaboradores co ORDER BY co.ativo DESC, co.nome')->fetchAll();
$bancos = q("SELECT DISTINCT banco FROM colaboradores WHERE banco IS NOT NULL AND banco <> '' ORDER BY banco")->fetchAll(PDO::FETCH_COLUMN);
$v = fn($k) => e($editando[$k] ?? '');

cabecalho('Colaboradores');
?>
<p class="dica">Quem faz os plantões. Colaboradores não acessam o sistema: os lançamentos são feitos pelos usuários.</p>
<div class="grade-form">
  <form method="post" class="formulario painel" autocomplete="off">
    <?= csrf() ?>
    <h2><?= !empty($editando['id']) ? 'Editar colaborador' : 'Novo colaborador' ?></h2>
    <input type="hidden" name="id" value="<?= (int) ($editando['id'] ?? 0) ?>">
    <label>Nome completo<input name="nome" required maxlength="120" value="<?= $v('nome') ?>"></label>
    <h3>Dados para pagamento <small class="dica">(opcionais)</small></h3>
    <label>Chave Pix<input name="pix" maxlength="120" value="<?= $v('pix') ?>"></label>
    <label>Banco<input name="banco" maxlength="80" list="lista-bancos" value="<?= $v('banco') ?>">
      <small class="dica">Use sempre o mesmo nome (ex.: Sicoob), para o filtro por banco nos pagamentos funcionar.</small></label>
    <datalist id="lista-bancos"><?php foreach ($bancos as $b): ?><option value="<?= e($b) ?>"><?php endforeach; ?></datalist>
    <div class="dupla">
      <label>Agência<input name="agencia" maxlength="20" value="<?= $v('agencia') ?>"></label>
      <label>Conta<input name="conta" maxlength="30" value="<?= $v('conta') ?>"></label>
    </div>
    <?php $tc = $editando['tipo_conta'] ?? ''; ?>
    <fieldset class="tipo-conta">
      <legend>Tipo de conta</legend>
      <label class="marcar"><input type="radio" name="tipo_conta" value="corrente" <?= $tc === 'corrente' ? 'checked' : '' ?>> Corrente</label>
      <label class="marcar"><input type="radio" name="tipo_conta" value="poupanca" <?= $tc === 'poupanca' ? 'checked' : '' ?>> Poupança</label>
      <label class="marcar"><input type="radio" name="tipo_conta" value="" <?= $tc === '' || $tc === null ? 'checked' : '' ?>> Não sei</label>
      <small class="dica">Poupança aparece destacada em Pagamentos, para escolher a opção certa no banco.</small>
    </fieldset>
    <label>Observação<input name="observacao" maxlength="255" value="<?= $v('observacao') ?>"></label>
    <?php if (!empty($editando['id'])): ?>
      <label class="marcar"><input type="checkbox" name="ativo" <?= $editando['ativo'] ? 'checked' : '' ?>> Ativo (aparece na busca do lançamento)</label>
    <?php endif; ?>
    <div class="acoes">
      <button class="btn primario"><?= !empty($editando['id']) ? 'Salvar' : 'Cadastrar' ?></button>
      <?php if (!empty($editando['id'])): ?><a class="btn" href="<?= url('colaboradores') ?>">Cancelar</a><?php endif; ?>
    </div>
  </form>

  <div class="lista-busca">
  <input type="search" class="busca-tabela" data-filtrar-tabela placeholder="🔍 Procurar colaborador pelo nome..." autocomplete="off" aria-label="Procurar colaborador">
  <p class="dica sem-resultado-tabela" hidden>Nenhum colaborador encontrado com esse nome.</p>
  <div class="tabela-rolagem">
  <table class="tabela">
    <thead><tr><th>Colaborador</th><th>Pix / Banco</th><th class="num">Plantões</th><th class="num">A pagar</th><th>Situação</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($lista as $x): ?>
      <tr class="<?= $x['ativo'] ? '' : 'inativo' ?>">
        <td><?= e($x['nome']) ?><?php if ($x['observacao']): ?><small class="obs"><?= e($x['observacao']) ?></small><?php endif; ?></td>
        <td><?= e($x['pix'] ?: '—') ?><?php if ($x['banco']): ?><small class="obs"><?= e($x['banco']) ?> · Ag. <?= e($x['agencia']) ?> · C. <?= e($x['conta']) ?><?= tipo_conta_selo($x['tipo_conta'] ?? null) ?></small><?php endif; ?></td>
        <td class="num"><?= (int) $x['qtd'] ?></td>
        <td class="num"><?= (float) $x['a_pagar'] > 0 ? dinheiro($x['a_pagar']) : '—' ?></td>
        <td><span class="selo <?= $x['ativo'] ? 'pago' : 'neutro' ?>"><?= $x['ativo'] ? 'Ativo' : 'Inativo' ?></span></td>
        <td><a href="<?= url('colaboradores', ['id' => $x['id']]) ?>">Editar</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$lista): ?><tr><td colspan="6" class="vazio">Nenhum colaborador cadastrado.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
  </div>
</div>
<?php
rodape();
