<?php
// Lançar (um ou vários dias de uma vez) ou editar um plantão
exigir('plantao');
$u = usuario();
$eu = (int) $u['id'];
$podePagar = pode('pagamentos');
$hoje = date('Y-m-d');

$id = (int) ($_GET['id'] ?? 0);
$pl = ['paciente_id' => '', 'colaborador_id' => '', 'data' => $hoje, 'turno' => 'D', 'horas' => null, 'valor' => '', 'observacao' => '',
       'pago' => 0, 'pago_em' => null, 'pago_por' => null, 'adiantado_por' => null, 'ressarcido' => 0];
$datasSel = [$hoje];
$dataExtra = '';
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

    $pl['turno'] = array_key_exists($_POST['turno'] ?? '', TURNOS) ? $_POST['turno'] : 'D';
    // duração: normal do turno (12h ou 6h no meio plantão), ou outra escolhida no lançamento (casos raros)
    $h = (int) ($_POST['horas'] ?? 0);
    $pl['horas'] = $h >= 1 && $h <= 24 ? $h : horas_padrao($pl['turno']);
    $pl['valor'] = para_valor($_POST['valor'] ?? '');
    $pl['observacao'] = trim($_POST['observacao'] ?? '');
    $pagamento = (string) ($_POST['pagamento'] ?? '');
    if (!in_array($pagamento, ['', 'eu', 'empresa', 'manter'], true) || ($pagamento === 'empresa' && !$podePagar)
        || ($pagamento === 'manter' && !($original && $pagamentoAtual($original) === 'manter'))) {
        $pagamento = $original ? $pagamentoAtual($original) : '';
    }

    if ($id) {
        $datas = [(string) ($_POST['data'] ?? '')];
        $pl['data'] = $datas[0];
    } else {
        $dataExtra = (string) ($_POST['data_extra'] ?? '');
        $datasSel = array_map('strval', (array) ($_POST['datas'] ?? []));
        $datas = array_values(array_unique(array_filter([...$datasSel, $dataExtra])));
        sort($datas);
    }

    if (!$erro && empty($novos['paciente']) && !q('SELECT 1 FROM pacientes WHERE id = ?', [$pl['paciente_id']])->fetch()) {
        $erro = 'Escolha o paciente.';
    } elseif (!$erro && empty($novos['colaborador']) && !q('SELECT 1 FROM colaboradores WHERE id = ?', [$pl['colaborador_id']])->fetch()) {
        $erro = 'Escolha o colaborador que fez o plantão.';
    } elseif (!$erro && !$datas) {
        $erro = 'Escolha pelo menos um dia.';
    } elseif (!$erro && array_filter($datas, fn($d) => !data_valida($d) || $d > $hoje)) {
        $erro = 'Há uma data inválida ou no futuro.';
    } elseif (!$erro && $pl['valor'] <= 0) {
        $erro = 'Informe o valor do plantão.';
    }

    $existe = fn(string $d) => !$novos && (bool) q('SELECT 1 FROM plantoes WHERE paciente_id = ? AND colaborador_id = ? AND data = ? AND turno = ? AND id <> ?',
        [$pl['paciente_id'], $pl['colaborador_id'], $d, $pl['turno'], $id])->fetch();
    if (!$erro && $id && $existe($datas[0])) {
        $erro = 'Este plantão já foi lançado (mesmo paciente, colaborador, data e turno).';
    }

    if ($erro) {
        aviso($erro, 'erro');
    } else {
        $agora = date('Y-m-d H:i:s');
        if (!empty($novos['paciente'])) {
            // o valor informado (convertido para 12h) vira o valor padrão do paciente
            $padrao12h = round($pl['valor'] / turno_fator($pl['turno']), 2);
            q('INSERT INTO pacientes (nome, valor_plantao, ativo, criado_em) VALUES (?,?,1,?)', [$novos['paciente'], $padrao12h, $agora]);
            $pl['paciente_id'] = (int) db()->lastInsertId();
            auditar('criou', 'paciente', $pl['paciente_id'], "Cadastrou o paciente {$novos['paciente']} no lançamento (plantão 12h " . dinheiro($padrao12h) . ')');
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
        $padrao = valor_padrao_plantao($paciente, $pl['turno'], $pl['horas']);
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
            // o valor padrão muda só se trocar paciente, turno ou duração
            $padraoFinal = (int) $original['paciente_id'] === (int) $pl['paciente_id'] && $original['turno'] === $pl['turno']
                && (int) $original['horas'] === (int) $pl['horas'] ? $original['valor_padrao'] : $padrao;
            q('UPDATE plantoes SET paciente_id=?, colaborador_id=?, data=?, turno=?, horas=?, valor=?, valor_padrao=?, observacao=?,
                pago=?, pago_em=?, pago_por=?, adiantado_por=?, ressarcido=?, ressarcido_em=?, ressarcido_por=?, editado_por=?, editado_em=? WHERE id=?',
                [$pl['paciente_id'], $pl['colaborador_id'], $datas[0], $pl['turno'], $pl['horas'], $pl['valor'], $padraoFinal, cifrar($obs), ...$pg, ...[$eu, $agora, $id]]);
            $mudou = [];
            $comparar = [
                'paciente' => [$original['paciente'], $paciente['nome']],
                'colaborador' => [$original['colaborador'], $colaborador],
                'data' => [data_br($original['data']), data_br($datas[0])],
                'turno' => [turno_nome($original['turno']), turno_nome($pl['turno'])],
                'duração' => [horas_plantao($original) . 'h', horas_plantao($pl) . 'h'],
                'valor' => [dinheiro($original['valor']), dinheiro($pl['valor'])],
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

        $feitos = $repetidos = [];
        foreach ($datas as $d) {
            if ($existe($d)) {
                $repetidos[] = date('d/m', strtotime($d));
                continue;
            }
            q('INSERT INTO plantoes (paciente_id, colaborador_id, data, turno, horas, valor, valor_padrao, observacao,
                pago, pago_em, pago_por, adiantado_por, ressarcido, ressarcido_em, ressarcido_por, criado_por, criado_em)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$pl['paciente_id'], $pl['colaborador_id'], $d, $pl['turno'], $pl['horas'], $pl['valor'], $padrao, cifrar($obs), ...$pg, ...[$eu, $agora]]);
            $novoId = (int) db()->lastInsertId();
            auditar('lançou', 'plantao', $novoId, sprintf('Lançou %s · %s · %s %s · %s (%s)', $paciente['nome'], $colaborador,
                date('d/m/Y', strtotime($d)), $pl['turno'], dinheiro($pl['valor']), $rotulosPg[$pagamento]));
            $feitos[] = date('d/m', strtotime($d));
        }
        if ($feitos) {
            aviso((count($feitos) === 1 ? 'Plantão lançado' : count($feitos) . ' plantões lançados') . ' com sucesso: ' . implode(', ', $feitos) . '.');
        }
        if ($repetidos) {
            aviso('Já estava lançado e foi ignorado: ' . implode(', ', $repetidos) . '.', 'erro');
        }
        redirecionar('plantao');
    }
}

$pacientes = q('SELECT id, nome, valor_plantao, valor_noturno, valor_meio_diurno, valor_meio_noturno, horas_padrao FROM pacientes WHERE ativo = 1 OR id = ? ORDER BY nome', [(int) $pl['paciente_id']])->fetchAll();
$colabs = q('SELECT id, nome, banco FROM colaboradores WHERE ativo = 1 OR id = ? ORDER BY nome', [(int) $pl['colaborador_id']])->fetchAll();
$recentes = $id ? [] : q(SQL_PLANTOES . ' WHERE pl.criado_por = ? ORDER BY pl.criado_em DESC, pl.id DESC LIMIT 5', [$eu])->fetchAll();
$historico = $id ? q('SELECT a.*, u.nome AS usuario FROM auditoria a LEFT JOIN usuarios u ON u.id = a.usuario_id
    WHERE a.entidade = ? AND a.entidade_id = ? ORDER BY a.id DESC', ['plantao', $id])->fetchAll() : [];

$semana = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

/** Campo de busca + resultados + "novo", usado para paciente e colaborador. */
function seletor_busca(string $campo, string $titulo, string $placeholder, array $itens, $selecionado, array $extrasNovo, bool $confirmar): void
{
    ?>
  <fieldset class="chips busca-lista" data-campo="<?= $campo ?>_id">
    <legend><?= $titulo ?></legend>
    <input type="search" class="busca largura-total" placeholder="🔍 <?= e($placeholder) ?>" autocomplete="off" aria-label="<?= e($placeholder) ?>">
    <?php foreach ($itens as $it): $marcado = (string) $selecionado === (string) $it['id']; ?>
      <label data-nome="<?= e(mb_strtolower($it['nome'])) ?>" class="extra" <?= $marcado ? '' : 'hidden' ?>>
        <input type="radio" name="<?= $campo ?>_id" value="<?= $it['id'] ?>" <?php if (isset($it['valor_plantao'])) { foreach (array_keys(TURNOS) as $t) { echo ' data-valor-' . strtolower($t) . '="' . number_format(valor_padrao_turno($it, $t), 2, '.', '') . '"'; } } ?> <?= $marcado ? 'checked' : '' ?> required>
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

  <?php if ($id): ?>
    <label>3. Data do plantão<input type="date" name="data" required value="<?= e($pl['data']) ?>" max="<?= $hoje ?>"></label>
  <?php else: ?>
    <fieldset class="chips dias">
      <legend>3. Dia do plantão <small class="dica">(pode marcar mais de um)</small></legend>
      <?php for ($i = 0; $i < 8; $i++): $d = date('Y-m-d', strtotime("-$i days")); ?>
        <label>
          <input type="checkbox" name="datas[]" value="<?= $d ?>" <?= in_array($d, $datasSel, true) ? 'checked' : '' ?>>
          <span><b><?= $i === 0 ? 'Hoje' : ($i === 1 ? 'Ontem' : $semana[(int) date('w', strtotime($d))]) ?></b><?= date('d/m', strtotime($d)) ?></span>
        </label>
      <?php endfor; ?>
    </fieldset>
    <details class="outra-data" <?= $dataExtra ? 'open' : '' ?>>
      <summary>Outro dia</summary>
      <input type="date" name="data_extra" value="<?= e($dataExtra) ?>" max="<?= $hoje ?>" aria-label="Outro dia">
    </details>
  <?php endif; ?>

  <fieldset class="chips turnos">
    <legend>4. Turno</legend>
    <?php foreach (TURNOS as $cod => [$nome, $ic, $fator]): ?>
      <label><input type="radio" name="turno" value="<?= $cod ?>" data-fator="<?= $fator ?>" data-horas="<?= horas_padrao($cod) ?>" <?= $pl['turno'] === $cod ? 'checked' : '' ?>><span><?= $ic ?> <?= $nome ?></span></label>
    <?php endforeach; ?>
  </fieldset>
  <?php
  // no formulário, "Normal" fica marcado a não ser que o plantão tenha outra duração
  $horasSel = 0;
  if ($original && (int) $original['horas'] > 0) {
      $horasSel = (int) $original['horas'] !== horas_padrao($original['turno']) ? (int) $original['horas'] : 0;
  } elseif (!$original && $_SERVER['REQUEST_METHOD'] === 'POST') {
      $horasSel = (int) ($_POST['horas'] ?? 0);
  }
  ?>
  <details class="outra-duracao" <?= $horasSel ? 'open' : '' ?>>
    <summary>Outra duração (horas)</summary>
    <div class="chips horas">
      <label><input type="radio" name="horas" value="" <?= $horasSel ? '' : 'checked' ?>><span>Normal<small>12h · meio 6h</small></span></label>
      <?php foreach ([6, 12, 18, 24] as $hh): ?>
        <label><input type="radio" name="horas" value="<?= $hh ?>" <?= $horasSel === $hh ? 'checked' : '' ?>><span><?= $hh ?>h</span></label>
      <?php endforeach; ?>
    </div>
    <small class="dica">Use só quando este plantão não foi de 12h (ou 6h no meio plantão). O valor é calculado proporcional à base de 12h do paciente.</small>
  </details>

  <label>5. Valor de cada plantão (R$)
    <input name="valor" id="campo-valor" required inputmode="decimal" placeholder="0,00" value="<?= $pl['valor'] !== '' ? number_format((float) $pl['valor'], 2, ',', '') : '' ?>" data-auto="<?= $id ? '0' : '1' ?>">
    <small id="dica-valor" class="dica">Preenchido sozinho com o valor do paciente (meio plantão = metade).</small>
  </label>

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
    <button class="btn primario grande" id="btn-salvar"><?= $id ? 'Salvar alterações' : 'Salvar plantão' ?></button>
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
      <span><b><?= date('d/m', strtotime($r['data'])) ?> <?= turno_icone($r['turno']) ?><?= e(horas_extra($r)) ?></b> <?= e($r['paciente']) ?><small><?= e($r['colaborador']) ?></small></span>
      <span><?= dinheiro($r['valor']) ?> <i class="selo <?= $cl ?>"><?= e($tx) ?></i></span>
    </a>
  <?php endforeach; ?>
  <a class="ver-todos" href="<?= url('plantoes') ?>">Ver todos →</a>
</section>
<?php endif; ?>
<?php
rodape();
