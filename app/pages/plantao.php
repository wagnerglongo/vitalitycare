<?php
// Lançar ou editar plantões: paciente, colaborador, mês de referência, quantidade x valor unitário = total
exigir('plantao');
$u = usuario();
$eu = (int) $u['id'];
$podePagar = pode('pagamentos');
$hoje = date('Y-m-d');

$id = (int) ($_GET['id'] ?? 0);
$pl = ['paciente_id' => '', 'colaborador_id' => '', 'data' => $hoje, 'quantidade' => 1, 'valor_unitario' => '', 'valor' => '', 'observacao' => '',
       'pago' => 0, 'pago_em' => null, 'pago_por' => null, 'adiantado_por' => null, 'ressarcido' => 0];
$original = null;
$rotulosPg = ['' => 'pendente', 'eu' => 'pago pelo usuário (aguarda ressarcimento)', 'empresa' => 'pago', 'manter' => 'pago por outro usuário'];

if ($id) {
    $original = q(SQL_PLANTOES . ' WHERE pl.id = ?', [$id])->fetch();
    if (!$original || !pode_editar_plantao($original)) {
        aviso('Este lançamento não pode ser alterado pelo seu usuário.', 'erro');
        redirecionar('plantoes');
    }
    $pl = $original;
}

/** Situação atual do pagamento, no formato do campo do formulário. */
$pagamentoAtual = function (array $p) use ($eu): string {
    if (!$p['pago']) {
        return '';
    }
    if ($p['adiantado_por']) {
        return (int) $p['adiantado_por'] === $eu ? 'eu' : 'manter';
    }
    return 'empresa';
};
$pagamento = $pagamentoAtual($pl);

if (eh_post()) {
    if ($id && isset($_POST['excluir'])) {
        q('DELETE FROM plantoes WHERE id = ?', [$id]);
        auditar('excluiu', 'plantao', $id, 'Excluiu o plantão ' . descrever_plantao($original));
        aviso('Lançamento excluído.');
        redirecionar('plantoes');
    }

    $erro = '';
    $pedirConfirmacao = [];
    $novos = [];

    // Paciente e colaborador: escolhidos na busca ou cadastrados na hora
    foreach (['paciente' => 'pacientes', 'colaborador' => 'colaboradores'] as $campo => $tabela) {
        $escolha = $_POST["{$campo}_id"] ?? '';
        if ($escolha !== 'novo') {
            $pl["{$campo}_id"] = (int) $escolha;
            continue;
        }
        $pl["{$campo}_id"] = 'novo';
        $nome = limpar_nome($_POST["novo_$campo"] ?? '');
        [$igual, $parecidos] = buscar_nome($tabela, $nome);
        if (mb_strlen($nome) < 3) {
            $erro = $erro ?: "Informe o nome completo do novo $campo.";
        } elseif ($igual) {
            $pl["{$campo}_id"] = $igual; // já existe: usa o cadastro existente
        } elseif ($parecidos && empty($_POST["confirmar_$campo"])) {
            $pedirConfirmacao[$campo] = true;
            $erro = $erro ?: "Já existe $campo com nome parecido: " . implode(', ', $parecidos) . ". Se for o mesmo, escolha na busca. Se for outro, marque a confirmação e salve de novo.";
        } else {
            $novos[$campo] = $nome;
        }
    }

    // mês de referência: no mês atual guarda a data do lançamento; em mês anterior, o último dia daquele mês
    $meses = meses_lancamento($original ? substr($original['data'], 0, 7) : null);
    $mesRef = array_key_exists($_POST['mes'] ?? '', $meses) ? $_POST['mes'] : date('Y-m');
    if ($original && substr($original['data'], 0, 7) === $mesRef) {
        $pl['data'] = $original['data'];
    } else {
        $pl['data'] = $mesRef === date('Y-m') ? $hoje : date('Y-m-t', strtotime("$mesRef-01"));
    }
    $pl['quantidade'] = (int) ($_POST['quantidade'] ?? 1);
    $pl['valor_unitario'] = para_valor($_POST['valor_unitario'] ?? '');
    $pl['valor'] = round($pl['quantidade'] * $pl['valor_unitario'], 2);
    $pl['observacao'] = trim($_POST['observacao'] ?? '');
    $pagamento = (string) ($_POST['pagamento'] ?? '');
    if (!in_array($pagamento, ['', 'eu', 'empresa', 'manter'], true) || ($pagamento === 'empresa' && !$podePagar)
        || ($pagamento === 'manter' && !($original && $pagamentoAtual($original) === 'manter'))) {
        $pagamento = $original ? $pagamentoAtual($original) : '';
    }

    if (!$erro && empty($novos['paciente']) && !q('SELECT 1 FROM pacientes WHERE id = ?', [$pl['paciente_id']])->fetch()) {
        $erro = 'Escolha o paciente.';
    } elseif (!$erro && empty($novos['colaborador']) && !q('SELECT 1 FROM colaboradores WHERE id = ?', [$pl['colaborador_id']])->fetch()) {
        $erro = 'Escolha o colaborador que fez o plantão.';
    } elseif (!$erro && ($pl['quantidade'] < 1 || $pl['quantidade'] > 500)) {
        $erro = 'Informe a quantidade de plantões (de 1 a 500).';
    } elseif (!$erro && $pl['valor_unitario'] <= 0) {
        $erro = 'Informe o valor unitário do plantão.';
    }

    if ($erro) {
        aviso($erro, 'erro');
    } else {
        $agora = date('Y-m-d H:i:s');
        if (!empty($novos['paciente'])) {
            // o valor unitário informado vira o valor padrão do paciente
            q('INSERT INTO pacientes (nome, valor_plantao, ativo, criado_em) VALUES (?,?,1,?)', [$novos['paciente'], $pl['valor_unitario'], $agora]);
            $pl['paciente_id'] = (int) db()->lastInsertId();
            auditar('criou', 'paciente', $pl['paciente_id'], "Cadastrou o paciente {$novos['paciente']} no lançamento (plantão " . dinheiro($pl['valor_unitario']) . ')');
            aviso("Paciente \"{$novos['paciente']}\" cadastrado.");
        }
        if (!empty($novos['colaborador'])) {
            $pix = trim($_POST['novo_colaborador_pix'] ?? '') ?: null;
            q('INSERT INTO colaboradores (nome, pix, ativo, criado_em) VALUES (?,?,1,?)', [$novos['colaborador'], cifrar($pix), $agora]);
            $pl['colaborador_id'] = (int) db()->lastInsertId();
            auditar('criou', 'colaborador', $pl['colaborador_id'], "Cadastrou o colaborador {$novos['colaborador']} no lançamento");
            aviso("Colaborador \"{$novos['colaborador']}\" cadastrado.");
        }

        $paciente = q('SELECT * FROM pacientes WHERE id = ?', [$pl['paciente_id']])->fetch();
        $colaborador = (string) q('SELECT nome FROM colaboradores WHERE id = ?', [$pl['colaborador_id']])->fetchColumn();
        // valor padrão do lançamento = valor do plantão do paciente x quantidade (para destacar valores diferentes)
        $padrao = round((float) $paciente['valor_plantao'] * $pl['quantidade'], 2);
        $obs = $pl['observacao'] ?: null;

        // Campos de pagamento conforme a escolha: pago, pago_em, pago_por, adiantado_por, ressarcido, ressarcido_em, ressarcido_por
        $mesmo = $original && $pagamentoAtual($original) === $pagamento;
        $pg = match ($pagamento) {
            'eu' => [1, $mesmo ? $original['pago_em'] : $agora, $mesmo ? $original['pago_por'] : $eu, $eu, $mesmo ? (int) $original['ressarcido'] : 0,
                     $mesmo ? $original['ressarcido_em'] : null, $mesmo ? $original['ressarcido_por'] : null],
            'empresa' => [1, $mesmo ? $original['pago_em'] : $agora, $mesmo ? $original['pago_por'] : $eu, null, 0, null, null],
            'manter' => [1, $original['pago_em'], $original['pago_por'], $original['adiantado_por'], (int) $original['ressarcido'], $original['ressarcido_em'], $original['ressarcido_por']],
            default => [0, null, null, null, 0, null, null],
        };

        if ($id) {
            // o valor padrão (unitário da época) só muda se trocar o paciente
            $unitPadrao = (int) $original['paciente_id'] === (int) $pl['paciente_id'] && (float) $original['valor_padrao'] > 0
                ? (float) $original['valor_padrao'] / qtd_plantoes($original) : (float) $paciente['valor_plantao'];
            $padraoFinal = round($unitPadrao * $pl['quantidade'], 2);
            q('UPDATE plantoes SET paciente_id=?, colaborador_id=?, data=?, quantidade=?, valor_unitario=?, valor=?, valor_padrao=?, observacao=?,
                pago=?, pago_em=?, pago_por=?, adiantado_por=?, ressarcido=?, ressarcido_em=?, ressarcido_por=?, editado_por=?, editado_em=? WHERE id=?',
                [$pl['paciente_id'], $pl['colaborador_id'], $pl['data'], $pl['quantidade'], $pl['valor_unitario'], $pl['valor'], $padraoFinal, cifrar($obs), ...$pg, ...[$eu, $agora, $id]]);
            $mudou = [];
            $comparar = [
                'paciente' => [$original['paciente'], $paciente['nome']],
                'colaborador' => [$original['colaborador'], $colaborador],
                'mês' => [mes_ref($original['data']), mes_ref($pl['data'])],
                'quantidade' => [(string) qtd_plantoes($original), (string) $pl['quantidade']],
                'valor unitário' => [dinheiro(valor_unitario($original)), dinheiro($pl['valor_unitario'])],
                'total' => [dinheiro($original['valor']), dinheiro($pl['valor'])],
                // a auditoria não guarda o texto da observação (ele fica só criptografado no plantão)
                'observação' => (string) $original['observacao'] === (string) $obs ? ['', ''] : ['anterior', 'alterada'],
                'pagamento' => [$rotulosPg[$pagamentoAtual($original)], $rotulosPg[$pagamento]],
            ];
            foreach ($comparar as $campo => [$antes, $depois]) {
                if ($antes !== $depois) {
                    $mudou[] = "$campo: " . ($antes === '' ? '—' : $antes) . ' → ' . ($depois === '' ? '—' : $depois);
                }
            }
            auditar('editou', 'plantao', $id, 'Editou ' . descrever_plantao($original) . ($mudou ? ' — ' . implode('; ', $mudou) : ' (sem alterações)'));
            aviso('Lançamento atualizado.');
            redirecionar('plantoes');
        }

        q('INSERT INTO plantoes (paciente_id, colaborador_id, data, turno, quantidade, valor_unitario, valor, valor_padrao, observacao,
            pago, pago_em, pago_por, adiantado_por, ressarcido, ressarcido_em, ressarcido_por, criado_por, criado_em)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$pl['paciente_id'], $pl['colaborador_id'], $pl['data'], 'D', $pl['quantidade'], $pl['valor_unitario'], $pl['valor'], $padrao, cifrar($obs), ...$pg, ...[$eu, $agora]]);
        $novoId = (int) db()->lastInsertId();
        auditar('lançou', 'plantao', $novoId, sprintf('Lançou %s · %s · %s · %d × %s = %s (%s)', $paciente['nome'], $colaborador,
            mes_ref($pl['data']), $pl['quantidade'], dinheiro($pl['valor_unitario']), dinheiro($pl['valor']), $rotulosPg[$pagamento]));
        aviso(sprintf('Lançado: %d plantão(ões) de %s, total %s.', $pl['quantidade'], $paciente['nome'], dinheiro($pl['valor'])));
        redirecionar('plantao');
    }
}

$pacientes = q('SELECT id, nome, valor_plantao FROM pacientes WHERE ativo = 1 OR id = ? ORDER BY nome', [(int) $pl['paciente_id']])->fetchAll();
$colabs = q('SELECT id, nome, banco FROM colaboradores WHERE ativo = 1 OR id = ? ORDER BY nome', [(int) $pl['colaborador_id']])->fetchAll();
$recentes = $id ? [] : q(SQL_PLANTOES . ' WHERE pl.criado_por = ? ORDER BY pl.criado_em DESC, pl.id DESC LIMIT 5', [$eu])->fetchAll();
$historico = $id ? q('SELECT a.*, u.nome AS usuario FROM auditoria a LEFT JOIN usuarios u ON u.id = a.usuario_id
    WHERE a.entidade = ? AND a.entidade_id = ? ORDER BY a.id DESC', ['plantao', $id])->fetchAll() : [];

$meses = meses_lancamento($original ? substr($original['data'], 0, 7) : null);
$mesSel = substr((string) $pl['data'], 0, 7);
$unitario = $pl['valor_unitario'] !== '' && $pl['valor_unitario'] !== null ? (float) $pl['valor_unitario'] : ($original ? valor_unitario($original) : 0.0);

/** Campo de busca + resultados + "novo", usado para paciente e colaborador. */
function seletor_busca(string $campo, string $titulo, string $placeholder, array $itens, $selecionado, array $extrasNovo, bool $confirmar): void
{
    ?>
  <fieldset class="chips busca-lista" data-campo="<?= $campo ?>_id">
    <legend><?= $titulo ?></legend>
    <input type="search" class="busca largura-total" placeholder="🔍 <?= e($placeholder) ?>" autocomplete="off" aria-label="<?= e($placeholder) ?>">
    <?php foreach ($itens as $it): $marcado = (string) $selecionado === (string) $it['id']; ?>
      <label data-nome="<?= e(mb_strtolower($it['nome'])) ?>" class="extra" <?= $marcado ? '' : 'hidden' ?>>
        <input type="radio" name="<?= $campo ?>_id" value="<?= $it['id'] ?>" <?= isset($it['valor_plantao']) ? 'data-valor="' . number_format((float) $it['valor_plantao'], 2, '.', '') . '"' : '' ?> <?= $marcado ? 'checked' : '' ?> required>
        <span><?= e($it['nome']) ?><?php if (!empty($it['banco'])): ?><small><?= e($it['banco']) ?></small><?php endif; ?></span>
      </label>
    <?php endforeach; ?>
    <p class="dica largura-total sem-resultado" hidden>Nenhum cadastro com esse nome. Use "Novo <?= $campo ?>".</p>
    <label class="chip-novo largura-total">
      <input type="radio" name="<?= $campo ?>_id" value="novo" <?= $selecionado === 'novo' ? 'checked' : '' ?>>
      <span>➕ Novo <?= $campo ?></span>
    </label>
  </fieldset>
  <div class="novo-cadastro" data-novo="<?= $campo ?>_id" <?= $selecionado === 'novo' ? '' : 'hidden' ?>>
    <label>Nome completo do novo <?= $campo ?>
      <input name="novo_<?= $campo ?>" maxlength="120" autocomplete="off" value="<?= e($_POST["novo_$campo"] ?? '') ?>">
    </label>
    <?php foreach ($extrasNovo as [$nome, $rotulo, $dica]): ?>
      <label><?= e($rotulo) ?><input name="<?= $nome ?>" maxlength="120" autocomplete="off" value="<?= e($_POST[$nome] ?? '') ?>"><?php if ($dica): ?><small class="dica"><?= e($dica) ?></small><?php endif; ?></label>
    <?php endforeach; ?>
    <?php if ($confirmar): ?>
      <label class="marcar"><input type="checkbox" name="confirmar_<?= $campo ?>" value="1"> É um <?= $campo ?> novo (não é nenhum dos nomes parecidos)</label>
    <?php endif; ?>
  </div>
<?php
}

cabecalho($id ? 'Editar plantão' : 'Lançar plantão');
?>
<form method="post" class="formulario estreito" id="form-plantao">
  <?= csrf() ?>

  <?php seletor_busca('paciente', '1. Paciente', 'Digite o nome do paciente…', $pacientes, $pl['paciente_id'],
      [], !empty($pedirConfirmacao['paciente'])); ?>
  <?php seletor_busca('colaborador', '2. Colaborador que fez o plantão', 'Digite o nome do colaborador…', $colabs, $pl['colaborador_id'],
      [['novo_colaborador_pix', 'Chave Pix (opcional)', 'Banco, agência e conta podem ser completados depois em Colaboradores.']], !empty($pedirConfirmacao['colaborador'])); ?>

  <label>3. Mês de referência
    <select name="mes">
      <?php foreach ($meses as $ym => $nomeMes): ?><option value="<?= $ym ?>" <?= $ym === $mesSel ? 'selected' : '' ?>><?= e($nomeMes) ?></option><?php endforeach; ?>
    </select>
    <small class="dica">Já vem no mês atual. Troque só para lançar plantões de um mês que já passou.</small>
  </label>

  <div class="dupla qtd-valor">
    <label>4. Quantidade de plantões
      <span class="contador">
        <button type="button" class="btn" data-qtd="-1" aria-label="Diminuir">−</button>
        <input type="number" name="quantidade" id="campo-qtd" min="1" max="500" step="1" inputmode="numeric" required value="<?= (int) ($pl['quantidade'] ?: 1) ?>">
        <button type="button" class="btn" data-qtd="1" aria-label="Aumentar">+</button>
      </span>
    </label>
    <label>5. Valor unitário (R$)
      <input name="valor_unitario" id="campo-valor" required inputmode="decimal" placeholder="0,00" value="<?= $unitario > 0 ? number_format($unitario, 2, ',', '') : '' ?>" data-auto="<?= $id ? '0' : '1' ?>">
    </label>
  </div>
  <small id="dica-valor" class="dica">O valor unitário vem do cadastro do paciente.</small>
  <p class="total-plantao">Total: <b id="total-plantao"><?= dinheiro((float) ($pl['valor'] ?: 0)) ?></b></p>

  <fieldset class="chips pagamento">
    <legend>6. Pagamento ao colaborador</legend>
    <label><input type="radio" name="pagamento" value="" <?= $pagamento === '' ? 'checked' : '' ?>><span>Ainda não pago</span></label>
    <label><input type="radio" name="pagamento" value="eu" <?= $pagamento === 'eu' ? 'checked' : '' ?>><span>Eu já paguei<small>quero ressarcimento</small></span></label>
    <?php if ($podePagar): ?>
      <label><input type="radio" name="pagamento" value="empresa" <?= $pagamento === 'empresa' ? 'checked' : '' ?>><span>Pago pela empresa</span></label>
    <?php endif; ?>
    <?php if ($original && $pagamentoAtual($original) === 'manter'): ?>
      <label><input type="radio" name="pagamento" value="manter" <?= $pagamento === 'manter' ? 'checked' : '' ?>><span>Pago por <?= e(explode(' ', (string) $original['adiantado_nome'])[0]) ?><small><?= $original['ressarcido'] ? 'já ressarcido' : 'aguarda ressarcimento' ?></small></span></label>
    <?php endif; ?>
  </fieldset>

  <details class="outra-data" <?= $pl['observacao'] ? 'open' : '' ?>>
    <summary>Adicionar observação</summary>
    <input name="observacao" maxlength="255" value="<?= e($pl['observacao']) ?>" aria-label="Observação">
  </details>

  <div class="acoes fixo-no-celular">
    <button class="btn primario grande" id="btn-salvar"><?= $id ? 'Salvar alterações' : 'Salvar lançamento' ?></button>
    <?php if ($id): ?><button class="btn perigo" name="excluir" value="1" formnovalidate data-confirmar="Excluir este lançamento?">Excluir</button><?php endif; ?>
  </div>
</form>

<?php if ($historico): ?>
<section class="recentes historico">
  <h2>Histórico deste lançamento</h2>
  <?php foreach ($historico as $h): ?>
    <p><b><?= data_hora_br($h['criado_em']) ?> · <?= e($h['usuario'] ?? 'Sistema') ?></b><?= e($h['descricao']) ?></p>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<?php if ($recentes): ?>
<section class="recentes">
  <h2>Meus últimos lançamentos</h2>
  <?php foreach ($recentes as $r): [$cl, $tx] = situacao($r); ?>
    <a href="<?= pode_editar_plantao($r) ? url('plantao', ['id' => $r['id']]) : url('plantoes') ?>">
      <span><b><?= e(mes_ref($r['data'])) ?> · <?= e(qtd_x_valor($r)) ?></b> <?= e($r['paciente']) ?><small><?= e($r['colaborador']) ?></small></span>
      <span><?= dinheiro($r['valor']) ?> <i class="selo <?= $cl ?>"><?= e($tx) ?></i></span>
    </a>
  <?php endforeach; ?>
  <a class="ver-todos" href="<?= url('plantoes') ?>">Ver todos →</a>
</section>
<?php endif; ?>
<?php
rodape();
