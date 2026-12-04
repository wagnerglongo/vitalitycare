<?php
/**
 * Lançamento de convênio (ex.: Bensaude). Incluído pelo plantao.php quando a categoria é de convênio.
 * Fluxo da planilha: mês de fechamento (21 a 20), fisioterapeuta, paciente, sessão ou avaliação,
 * quantidade e valor total do analítico. O sistema calcula o unitário e a parte do profissional (ex.: 2/3).
 * Cobertura: parte das sessões vai para quem cobriu, pelo valor unitário; o resto fica com a titular.
 *
 * Variáveis vindas do plantao.php: $u, $eu, $id, $original, $pl, $cat, $catId, $hoje.
 */
$valorAvaliacao = (float) ($cat['valor_avaliacao'] ?? 0);
$valorAula = (float) ($cat['valor_aula'] ?? 0);
$tabelaValores = tabela_valores($catId);
$repTexto = repasse_texto($cat);
$tipo = $original ? ($original['turno'] === 'A' ? 'A' : 'S') : 'S';
$mesSel = $original ? mes_do_fechamento($cat, $original['data']) : ($_SESSION['ultimo_fechamento'][$catId] ?? fechamento_padrao($cat));
$totalBruto = $original ? (float) $original['valor_bruto'] : 0.0;
$cobre = ['ativo' => false, 'colaborador' => 0, 'qtd' => 1];

if (eh_post()) {
    if ($id && isset($_POST['excluir'])) {
        q('DELETE FROM plantoes WHERE id = ?', [$id]);
        auditar('excluiu', 'plantao', $id, 'Excluiu o lançamento ' . descrever_plantao($original));
        aviso('Lançamento excluído.');
        redirecionar('plantoes');
    }

    $erro = '';
    $pedirConfirmacao = [];
    $novos = [];
    foreach (['paciente' => 'pacientes', 'colaborador' => 'colaboradores'] as $campo => $tabela) {
        $escolha = $_POST["{$campo}_id"] ?? '';
        if ($escolha !== 'novo') {
            $pl["{$campo}_id"] = (int) $escolha;
            continue;
        }
        $pl["{$campo}_id"] = 'novo';
        $nome = limpar_nome($_POST["novo_$campo"] ?? '');
        [$igual, $parecidos] = buscar_nome($tabela, $nome);
        $rotulo = $campo === 'colaborador' ? 'profissional' : $campo;
        if (mb_strlen($nome) < 3) {
            $erro = $erro ?: "Informe o nome completo do novo $rotulo.";
        } elseif ($igual) {
            $pl["{$campo}_id"] = $igual;
        } elseif ($parecidos && empty($_POST["confirmar_$campo"])) {
            $pedirConfirmacao[$campo] = true;
            $erro = $erro ?: "Já existe $rotulo com nome parecido: " . implode(', ', $parecidos) . '. Se for o mesmo, escolha na busca. Se for outro, marque a confirmação e salve de novo.';
        } else {
            $novos[$campo] = $nome;
        }
    }

    $meses = meses_fechamento($cat, $original ? mes_do_fechamento($cat, $original['data']) : null);
    $mesSel = array_key_exists($_POST['mes'] ?? '', $meses) ? $_POST['mes'] : fechamento_padrao($cat);
    $tipo = ($_POST['tipo'] ?? 'S') === 'A' ? 'A' : 'S';
    $pl['quantidade'] = (int) ($_POST['quantidade'] ?? 1);
    $totalBruto = para_valor($_POST['valor_total'] ?? '');
    $pl['observacao'] = trim($_POST['observacao'] ?? '');
    $item = (int) ($_POST['item_tabela'] ?? 0);
    foreach ($tabelaValores as $t) {
        if ((int) $t['id'] === $item && !str_contains($pl['observacao'], $t['nome'])) {
            $pl['observacao'] = trim($t['nome'] . '. ' . $pl['observacao'], '. ') ; // fica registrado qual pacote foi
        }
    }
    $cobre = [
        'ativo' => !$id && $tipo === 'S' && !empty($_POST['cobertura']),
        'colaborador' => (int) ($_POST['cobre_colaborador'] ?? 0),
        'qtd' => (int) ($_POST['cobre_qtd'] ?? 1),
    ];

    if (!$erro && empty($novos['colaborador']) && !q('SELECT 1 FROM colaboradores WHERE id = ?', [$pl['colaborador_id']])->fetch()) {
        $erro = 'Escolha o profissional.';
    } elseif (!$erro && empty($novos['paciente']) && !q('SELECT 1 FROM pacientes WHERE id = ?', [$pl['paciente_id']])->fetch()) {
        $erro = 'Escolha o paciente.';
    } elseif (!$erro && ($pl['quantidade'] < 1 || $pl['quantidade'] > 500)) {
        $erro = 'Informe a quantidade (de 1 a 500).';
    } elseif (!$erro && $totalBruto <= 0) {
        $erro = 'Informe o valor total do analítico.';
    } elseif (!$erro && $cobre['ativo'] && !q('SELECT 1 FROM colaboradores WHERE id = ?', [$cobre['colaborador']])->fetch()) {
        $erro = 'Escolha quem cobriu as sessões.';
    } elseif (!$erro && $cobre['ativo'] && ($cobre['qtd'] < 1 || $cobre['qtd'] >= $pl['quantidade'])) {
        $erro = 'As sessões cobertas precisam ser menos que o total de sessões do paciente.';
    } elseif (!$erro && $cobre['ativo'] && $cobre['colaborador'] === (int) $pl['colaborador_id']) {
        $erro = 'Quem cobriu precisa ser outro profissional.';
    }

    if ($erro) {
        aviso($erro, 'erro');
    } else {
        $agora = date('Y-m-d H:i:s');
        if (!empty($novos['paciente'])) {
            q('INSERT INTO pacientes (nome, categoria_id, valor_plantao, ativo, criado_em) VALUES (?,?,0,1,?)', [$novos['paciente'], $catId, $agora]);
            $pl['paciente_id'] = (int) db()->lastInsertId();
            auditar('criou', 'paciente', $pl['paciente_id'], "Cadastrou o paciente {$novos['paciente']} ({$cat['nome']}) no lançamento");
            aviso("Paciente \"{$novos['paciente']}\" cadastrado.");
        }
        if (!empty($novos['colaborador'])) {
            $pix = trim($_POST['novo_colaborador_pix'] ?? '') ?: null;
            q('INSERT INTO colaboradores (nome, pix, ativo, criado_em) VALUES (?,?,1,?)', [$novos['colaborador'], cifrar($pix), $agora]);
            $pl['colaborador_id'] = (int) db()->lastInsertId();
            auditar('criou', 'colaborador', $pl['colaborador_id'], "Cadastrou o profissional {$novos['colaborador']} no lançamento");
            aviso("Profissional \"{$novos['colaborador']}\" cadastrado.");
        }

        $paciente = (string) q('SELECT nome FROM pacientes WHERE id = ?', [$pl['paciente_id']])->fetchColumn();
        $nomeColab = fn(int $cid) => (string) q('SELECT nome FROM colaboradores WHERE id = ?', [$cid])->fetchColumn();
        $data = periodo_fechamento($cat, $mesSel)[1];
        if ($original && mes_do_fechamento($cat, $original['data']) === $mesSel) {
            $data = $original['data'];
        }
        $obs = $pl['observacao'] ?: null;
        $rotTipo = TIPOS_CONVENIO[$tipo];

        if ($id) {
            $unit = round($totalBruto / $pl['quantidade'], 2);
            q('UPDATE plantoes SET paciente_id=?, colaborador_id=?, data=?, turno=?, quantidade=?, valor_unitario=?, valor_bruto=?, valor=?, valor_padrao=0,
                observacao=?, editado_por=?, editado_em=? WHERE id=?',
                [$pl['paciente_id'], $pl['colaborador_id'], $data, $tipo, $pl['quantidade'], $unit, $totalBruto, repasse($cat, $totalBruto), cifrar($obs), $eu, $agora, $id]);
            $mudou = [];
            $comparar = [
                'paciente' => [$original['paciente'], $paciente],
                'profissional' => [$original['colaborador'], $nomeColab((int) $pl['colaborador_id'])],
                'fechamento' => [rotulo_fechamento($cat, mes_do_fechamento($cat, $original['data'])), rotulo_fechamento($cat, $mesSel)],
                'tipo' => [TIPOS_CONVENIO[$original['turno']] ?? 'Sessão', $rotTipo],
                'quantidade' => [(string) qtd_plantoes($original), (string) $pl['quantidade']],
                'valor total' => [dinheiro($original['valor_bruto']), dinheiro($totalBruto)],
                'observação' => (string) $original['observacao'] === (string) $obs ? ['', ''] : ['anterior', 'alterada'],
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

        // Linhas a gravar: [profissional, quantidade, valor bruto, observação]
        $unit = round($totalBruto / $pl['quantidade'], 2);
        $linhas = [[(int) $pl['colaborador_id'], $pl['quantidade'], $totalBruto, $obs]];
        if ($cobre['ativo']) {
            $brutoCobre = round($unit * $cobre['qtd'], 2);
            $titular = $nomeColab((int) $pl['colaborador_id']);
            $quemCobriu = $nomeColab($cobre['colaborador']);
            $linhas = [
                [(int) $pl['colaborador_id'], $pl['quantidade'] - $cobre['qtd'], round($totalBruto - $brutoCobre, 2), $obs],
                [$cobre['colaborador'], $cobre['qtd'], $brutoCobre, trim("Cobertura de $titular. " . ($obs ?? ''))],
            ];
        }
        $msgs = [];
        foreach ($linhas as [$cid, $qtd, $bruto, $o]) {
            q('INSERT INTO plantoes (paciente_id, colaborador_id, categoria_id, data, turno, quantidade, valor_unitario, valor_bruto, valor, valor_padrao,
                observacao, pago, criado_por, criado_em) VALUES (?,?,?,?,?,?,?,?,?,0,?,0,?,?)',
                [$pl['paciente_id'], $cid, $catId, $data, $tipo, $qtd, round($bruto / $qtd, 2), $bruto, repasse($cat, $bruto), cifrar($o ?: null), $eu, $agora]);
            $novoId = (int) db()->lastInsertId();
            $nome = $nomeColab($cid);
            auditar('lançou', 'plantao', $novoId, sprintf('Lançou %s · %s · %s · %s · %d = %s (profissional %s: %s)', $cat['nome'], $rotTipo, $paciente, $nome,
                $qtd, dinheiro($bruto), $repTexto, dinheiro(repasse($cat, $bruto))));
            $msgs[] = sprintf('%s: %d × %s = %s', explode(' ', $nome)[0], $qtd, mb_strtolower($rotTipo), dinheiro($bruto));
        }
        $_SESSION['ultimo_fechamento'][$catId] = $mesSel; // o próximo lançamento já vem no mesmo fechamento
        aviso("Lançado ($paciente): " . implode(' · ', $msgs) . '.');
        redirecionar('plantao', ['cat' => $catId]);
    }
}

$pacientes = q("SELECT id, nome FROM pacientes WHERE (ativo = 1 AND categoria_id = ? AND (setor IS NULL OR setor IN ('', 'convenio', 'ambos'))) OR id = ? ORDER BY nome", [$catId, (int) $pl['paciente_id']])->fetchAll();
$colabs = q('SELECT id, nome, banco FROM colaboradores WHERE ativo = 1 OR id = ? ORDER BY nome', [(int) $pl['colaborador_id']])->fetchAll();
$recentes = $id ? [] : q(SQL_PLANTOES . ' WHERE pl.criado_por = ? AND pl.categoria_id = ? ORDER BY pl.criado_em DESC, pl.id DESC LIMIT 6', [$eu, $catId])->fetchAll();
$historico = $id ? q('SELECT a.*, u.nome AS usuario FROM auditoria a LEFT JOIN usuarios u ON u.id = a.usuario_id
    WHERE a.entidade = ? AND a.entidade_id = ? ORDER BY a.id DESC', ['plantao', $id])->fetchAll() : [];
$meses = meses_fechamento($cat, $original ? mes_do_fechamento($cat, $original['data']) : null);

cabecalho($id ? 'Editar lançamento · ' . $cat['nome'] : 'Lançar · ' . $cat['nome']);
if (!$id) {
    seletor_categoria($catId);
}
?>
<p class="regra-categoria">
  <?php if ((int) $cat['dia_fechamento']): ?><span>Fechamento do dia <b><?= (int) $cat['dia_fechamento'] + 1 ?></b> ao dia <b><?= (int) $cat['dia_fechamento'] ?></b></span><?php else: ?><span>Mês fechado (dia 1 ao último dia)</span><?php endif; ?>
  <span>Profissional recebe <b><?= e($repTexto) ?></b></span>
  <?php if ($valorAvaliacao > 0): ?><span>Avaliação <b><?= dinheiro($valorAvaliacao) ?></b></span><?php endif; ?>
  <?php if ($valorAula > 0): ?><span>Valor por aula <b><?= dinheiro($valorAula) ?></b></span><?php endif; ?>
</p>

<?php if (!$id && $valorAula > 0): ?>
<p class="estreito"><a class="btn" href="<?= url('totalpass', ['cat' => $catId]) ?>">⬆ Importar planilha do TotalPass</a></p>
<?php endif; ?>
<form method="post" class="formulario estreito" id="form-atendimento"
      data-partes="<?= (int) $cat['repasse_partes'] ?>" data-de="<?= max(1, (int) $cat['repasse_de']) ?>" data-avaliacao="<?= number_format($valorAvaliacao, 2, '.', '') ?>"
      data-aula="<?= number_format($valorAula, 2, '.', '') ?>">
  <?= csrf() ?>

  <label>1. Mês de fechamento
    <select name="mes">
      <?php foreach ($meses as $ym => $nomeMes): ?><option value="<?= $ym ?>" <?= $ym === $mesSel ? 'selected' : '' ?>><?= e($nomeMes) ?></option><?php endforeach; ?>
    </select>
  </label>

  <?php seletor_busca('colaborador', '2. Profissional (fisioterapeuta)', 'Digite o nome do profissional…', $colabs, $pl['colaborador_id'],
      [['novo_colaborador_pix', 'Chave Pix (opcional)', 'Banco, agência e conta podem ser completados depois em Colaboradores.']], !empty($pedirConfirmacao['colaborador'])); ?>
  <?php seletor_busca('paciente', '3. Paciente', 'Digite o nome do paciente…', $pacientes, $pl['paciente_id'], [], !empty($pedirConfirmacao['paciente'])); ?>

  <?php if ($valorAvaliacao > 0 || $tipo === 'A'): ?>
  <fieldset class="chips">
    <legend>4. Tipo</legend>
    <?php foreach (TIPOS_CONVENIO as $k => $nomeTipo): ?>
      <label><input type="radio" name="tipo" value="<?= $k ?>" <?= $tipo === $k ? 'checked' : '' ?>><span><?= e($nomeTipo) ?><?php if ($k === 'A' && $valorAvaliacao > 0): ?><small><?= dinheiro($valorAvaliacao) ?> cada</small><?php endif; ?></span></label>
    <?php endforeach; ?>
  </fieldset>
  <?php else: ?><input type="hidden" name="tipo" value="S"><?php endif; ?>

  <?php if ($tabelaValores): ?>
  <label>Tabela de valores
    <select name="item_tabela" id="at-item">
      <option value="">Escolha para preencher o valor (opcional)…</option>
      <?php foreach ($tabelaValores as $t): ?>
        <option value="<?= $t['id'] ?>" data-valor="<?= number_format((float) $t['valor'], 2, '.', '') ?>" data-por-sessao="<?= (int) $t['por_sessao'] ?>"><?= e($t['nome']) ?> · <?= dinheiro($t['valor']) ?><?= $t['por_sessao'] ? ' cada' : '' ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php endif; ?>

  <div class="dupla qtd-valor">
    <label>5. Quantidade
      <span class="contador">
        <button type="button" class="btn" data-qtd="-1" aria-label="Diminuir">−</button>
        <input type="number" name="quantidade" id="at-qtd" min="1" max="500" step="1" inputmode="numeric" required value="<?= (int) ($pl['quantidade'] ?: 1) ?>">
        <button type="button" class="btn" data-qtd="1" aria-label="Aumentar">+</button>
      </span>
    </label>
    <label>6. Valor total (R$)
      <input name="valor_total" id="at-total" required inputmode="decimal" placeholder="0,00" value="<?= $totalBruto > 0 ? number_format($totalBruto, 2, ',', '') : '' ?>">
    </label>
  </div>
  <small class="dica" id="at-dica"></small>

  <div class="calculo-convenio" aria-live="polite">
    <span>Unitário <b id="at-unit">R$ 0,00</b></span>
    <span>Profissional (<?= e($repTexto) ?>) <b id="at-prof">R$ 0,00</b></span>
    <span>Vitality <b id="at-empresa">R$ 0,00</b></span>
  </div>

  <?php if (!$id): ?>
  <details class="cobertura" id="at-cobertura" <?= $cobre['ativo'] ? 'open' : '' ?>>
    <summary>Outro profissional cobriu sessões deste paciente?</summary>
    <label class="marcar"><input type="checkbox" name="cobertura" value="1" <?= $cobre['ativo'] ? 'checked' : '' ?>> Sim, dividir as sessões</label>
    <div class="dupla">
      <label>Quem cobriu
        <select name="cobre_colaborador">
          <option value="">Escolha…</option>
          <?php foreach ($colabs as $c): ?><option value="<?= $c['id'] ?>" <?= $cobre['colaborador'] === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nome']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>Sessões cobertas
        <input type="number" name="cobre_qtd" id="at-cobre-qtd" min="1" max="499" step="1" inputmode="numeric" value="<?= (int) $cobre['qtd'] ?>">
      </label>
    </div>
    <small class="dica" id="at-cobre-dica">Quem cobriu recebe as sessões dela pelo valor unitário; o restante fica com o profissional do paciente.</small>
  </details>
  <?php endif; ?>

  <details class="outra-data" <?= $pl['observacao'] ? 'open' : '' ?>>
    <summary>Adicionar observação</summary>
    <input name="observacao" maxlength="255" value="<?= e($pl['observacao']) ?>" aria-label="Observação">
  </details>

  <div class="acoes fixo-no-celular">
    <button class="btn primario grande"><?= $id ? 'Salvar alterações' : 'Salvar lançamento' ?></button>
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
  <h2>Meus últimos lançamentos · <?= e($cat['nome']) ?></h2>
  <?php foreach ($recentes as $r): ?>
    <a href="<?= pode_editar_plantao($r) ? url('plantao', ['id' => $r['id']]) : url('plantoes') ?>">
      <span><b><?= e(mes_ref($r['data'])) ?> · <?= qtd_plantoes($r) ?> <?= e(mb_strtolower(TIPOS_CONVENIO[$r['turno']] ?? 'Sessão')) ?>(s)</b> <?= e($r['paciente']) ?><small><?= e($r['colaborador']) ?></small></span>
      <span><?= dinheiro($r['valor_bruto']) ?><small>profissional <?= dinheiro($r['valor']) ?></small></span>
    </a>
  <?php endforeach; ?>
  <a class="ver-todos" href="<?= url('fechamento', ['cat' => $catId]) ?>">Ver fechamento →</a>
</section>
<?php endif; ?>
<?php
rodape();
