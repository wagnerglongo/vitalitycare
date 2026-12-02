<?php
// Pagamentos: o que pagar a cada colaborador e o que ressarcir aos usuários que pagaram do próprio bolso
exigir('pagamentos');
$eu = (int) usuario()['id'];
$aba = ($_GET['aba'] ?? '') === 'ressarcimentos' ? 'ressarcimentos' : 'colaboradores';

if (eh_post()) {
    $ids = array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? ''))));
    $agora = date('Y-m-d H:i:s');
    $n = 0;
    $soma = 0.0;
    foreach ($ids as $pid) {
        $l = q(SQL_PLANTOES . ' WHERE pl.id = ?', [$pid])->fetch();
        if (!$l) {
            continue;
        }
        if (isset($_POST['pagar']) && !$l['pago']) {
            q('UPDATE plantoes SET pago = 1, pago_em = ?, pago_por = ?, adiantado_por = NULL WHERE id = ?', [$agora, $eu, $pid]);
            auditar('pagou', 'plantao', $pid, 'Marcou como pago: ' . descrever_plantao($l));
        } elseif (isset($_POST['ressarcir']) && $l['adiantado_por'] && !$l['ressarcido']) {
            q('UPDATE plantoes SET ressarcido = 1, ressarcido_em = ?, ressarcido_por = ? WHERE id = ?', [$agora, $eu, $pid]);
            auditar('ressarciu', 'plantao', $pid, "Ressarciu {$l['adiantado_nome']}: " . descrever_plantao($l));
        } else {
            continue;
        }
        $n++;
        $soma += (float) $l['valor'];
    }
    if ($n) {
        $quem = trim((string) ($_POST['nome'] ?? ''));
        if (isset($_POST['pagar'])) {
            auditar('pagou', 'colaborador', (int) ($_POST['ref'] ?? 0) ?: null, "Pagamento de $n plantão(ões) a $quem: " . dinheiro($soma));
            aviso("$n plantão(ões) de $quem marcado(s) como pago(s): " . dinheiro($soma) . '.');
        } else {
            auditar('ressarciu', 'usuario', (int) ($_POST['ref'] ?? 0) ?: null, "Ressarcimento de $n plantão(ões) a $quem: " . dinheiro($soma));
            aviso("Ressarcimento de $quem registrado: " . dinheiro($soma) . '.');
        }
    }
    $voltar = (string) ($_POST['voltar'] ?? '');
    header('Location: ' . (str_starts_with($voltar, 'index.php?') ? $voltar : url('pagamentos')));
    exit;
}

$voltar = 'index.php?' . http_build_query($_GET);

// Totais pendentes das duas abas (para os rótulos)
$totalAPagar = (float) q('SELECT COALESCE(SUM(valor), 0) FROM plantoes WHERE pago = 0')->fetchColumn();
$totalRessarcir = (float) q('SELECT COALESCE(SUM(valor), 0) FROM plantoes WHERE adiantado_por IS NOT NULL AND ressarcido = 0')->fetchColumn();

cabecalho('Pagamentos');
?>
<nav class="abas">
  <a href="<?= url('pagamentos') ?>" class="<?= $aba === 'colaboradores' ? 'ativo' : '' ?>">Pagar colaboradores <b><?= dinheiro($totalAPagar) ?></b></a>
  <a href="<?= url('pagamentos', ['aba' => 'ressarcimentos']) ?>" class="<?= $aba === 'ressarcimentos' ? 'ativo' : '' ?>">Ressarcimentos <b><?= dinheiro($totalRessarcir) ?></b></a>
</nav>
<?php

if ($aba === 'colaboradores'):
    $f = [
        'situacao' => in_array($_GET['situacao'] ?? '', ['pago', 'todos'], true) ? $_GET['situacao'] : 'pendente',
        'de' => data_valida($_GET['de'] ?? null) ? $_GET['de'] : '',
        'ate' => data_valida($_GET['ate'] ?? null) ? $_GET['ate'] : '',
        'base' => ($_GET['base'] ?? '') === 'lancamento' ? 'lancamento' : 'plantao',
        'banco' => (string) ($_GET['banco'] ?? ''),
        'colaborador' => (int) ($_GET['colaborador'] ?? 0),
        'categoria' => (int) ($_GET['categoria'] ?? 0),
        'setor' => setor_filtro(),
    ];

    // Monta o filtro (sem o banco, para o resumo por banco; com o banco, para a lista)
    $montar = function (bool $comBanco, bool $soPendente) use ($f): array {
        $where = ['1=1'];
        $par = [];
        if ($soPendente || $f['situacao'] === 'pendente') {
            $where[] = 'pl.pago = 0';
        } elseif ($f['situacao'] === 'pago') {
            $where[] = 'pl.pago = 1';
        }
        $col = $f['base'] === 'lancamento' ? 'pl.criado_em' : 'pl.data';
        if ($f['de']) {
            $where[] = "$col >= ?";
            $par[] = $f['de'];
        }
        if ($f['ate']) {
            $where[] = "$col <= ?";
            $par[] = $f['base'] === 'lancamento' ? $f['ate'] . ' 23:59:59' : $f['ate'];
        }
        if ($f['colaborador']) {
            $where[] = 'pl.colaborador_id = ?';
            $par[] = $f['colaborador'];
        }
        if ($f['categoria']) {
            $where[] = 'pl.categoria_id = ?';
            $par[] = $f['categoria'];
        } elseif ($f['setor'] !== '') {
            $where[] = 'pl.categoria_id IN (' . ids_categorias_setor($f['setor']) . ')';
        }
        if ($comBanco && $f['banco'] !== '') {
            if ($f['banco'] === '__sem') {
                $where[] = "(co.banco IS NULL OR co.banco = '')";
            } else {
                $where[] = 'co.banco = ?';
                $par[] = $f['banco'];
            }
        }
        return [implode(' AND ', $where), $par];
    };

    $sqlBase = 'SELECT pl.*, pa.nome AS paciente, pa.observacao AS paciente_obs, co.nome AS colaborador, co.pix, co.banco, co.agencia, co.conta, co.tipo_conta, co.observacao AS colab_obs, ad.nome AS adiantado_nome
        FROM plantoes pl JOIN pacientes pa ON pa.id = pl.paciente_id JOIN colaboradores co ON co.id = pl.colaborador_id
        LEFT JOIN usuarios ad ON ad.id = pl.adiantado_por WHERE ';

    [$w, $par] = $montar(true, false);
    $colabs = [];
    foreach (q($sqlBase . $w . ' ORDER BY co.nome, pl.data, pl.id', $par)->fetchAll() as $l) {
        $c = &$colabs[$l['colaborador_id']];
        $c ??= ['nome' => $l['colaborador'], 'pix' => $l['pix'], 'banco' => $l['banco'], 'agencia' => $l['agencia'], 'conta' => $l['conta'],
                'tipo_conta' => $l['tipo_conta'], 'obs' => $l['colab_obs'],
                'pendente' => 0.0, 'pago' => 0.0, 'ids' => [], 'linhas' => []];
        $c['linhas'][] = $l;
        if ($l['pago']) {
            $c['pago'] += (float) $l['valor'];
        } else {
            $c['pendente'] += (float) $l['valor'];
            $c['ids'][] = $l['id'];
        }
        unset($c);
    }

    // Resumo "a pagar por banco" (respeita período e colaborador, ignora o banco escolhido)
    [$w2, $par2] = $montar(false, true);
    $porBanco = [];
    foreach (q($sqlBase . $w2, $par2)->fetchAll() as $l) {
        $b = trim((string) $l['banco']) ?: '__sem';
        $porBanco[$b] = ($porBanco[$b] ?? 0) + (float) $l['valor'];
    }
    ksort($porBanco);

    $bancos = q("SELECT DISTINCT banco FROM colaboradores WHERE banco IS NOT NULL AND banco <> '' ORDER BY banco")->fetchAll(PDO::FETCH_COLUMN);
    $listaColabs = q('SELECT id, nome FROM colaboradores ORDER BY nome')->fetchAll();
    $totalLista = array_sum(array_column($colabs, 'pendente'));
    $segunda = date('Y-m-d', strtotime('monday this week'));
    $atalhos = [
        'Tudo' => ['', ''],
        'Esta semana' => [$segunda, date('Y-m-d')],
        'Este mês' => [date('Y-m-01'), date('Y-m-t')],
        'Mês passado' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    ];
    $link = fn(array $mudar) => 'index.php?' . http_build_query(array_filter(array_merge(['p' => 'pagamentos'], $f, ['setor' => setor_param($f['setor'])], $mudar), fn($v) => $v !== '' && $v !== 0));
?>
<?php abas_setor($f['setor']); ?>
<form class="filtros" method="get">
  <input type="hidden" name="p" value="pagamentos">
  <label>Situação
    <select name="situacao">
      <option value="pendente">A pagar</option>
      <option value="pago" <?= $f['situacao'] === 'pago' ? 'selected' : '' ?>>Pagos</option>
      <option value="todos" <?= $f['situacao'] === 'todos' ? 'selected' : '' ?>>Todos</option>
    </select>
  </label>
  <label>Banco
    <select name="banco">
      <option value="">Todos</option>
      <?php foreach ($bancos as $b): ?><option <?= $f['banco'] === $b ? 'selected' : '' ?>><?= e($b) ?></option><?php endforeach; ?>
      <option value="__sem" <?= $f['banco'] === '__sem' ? 'selected' : '' ?>>Sem banco cadastrado</option>
    </select>
  </label>
  <label>Colaborador
    <select name="colaborador"><option value="">Todos</option>
      <?php foreach ($listaColabs as $x): ?><option value="<?= $x['id'] ?>" <?= $f['colaborador'] === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <?php if (count(categorias()) > 1): ?>
  <?php if (categorias_ativas('plantao') && categorias_ativas('convenio')): ?>
  <label>Setor
    <select name="setor">
      <option value="todos">Todos</option>
      <?php foreach (SETORES_CURTO as $k => $nm): ?><option value="<?= $k ?>" <?= $f['setor'] === $k ? 'selected' : '' ?>><?= e($nm) ?></option><?php endforeach; ?>
    </select>
  </label>
  <?php endif; ?>
  <label>Categoria
    <select name="categoria"><option value="">Todas</option>
      <?php foreach (array_filter(categorias(), fn($cc) => $f['setor'] === '' || $cc['tipo'] === $f['setor']) as $x): ?><option value="<?= $x['id'] ?>" <?= $f['categoria'] === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <?php endif; ?>
  <label>Data do
    <select name="base">
      <option value="plantao">Mês de referência</option>
      <option value="lancamento" <?= $f['base'] === 'lancamento' ? 'selected' : '' ?>>Lançamento</option>
    </select>
  </label>
  <label>De <input type="date" name="de" value="<?= e($f['de']) ?>"></label>
  <label>Até <input type="date" name="ate" value="<?= e($f['ate']) ?>"></label>
  <button class="btn primario">Filtrar</button>
  <a class="btn" href="<?= url('pagamentos') ?>">Limpar</a>
</form>

<div class="atalhos">
  <span>Período:</span>
  <?php foreach ($atalhos as $rotulo => [$de, $ate]): ?>
    <a href="<?= e($link(['de' => $de, 'ate' => $ate])) ?>" class="<?= $f['de'] === $de && $f['ate'] === $ate ? 'ativo' : '' ?>"><?= $rotulo ?></a>
  <?php endforeach; ?>
</div>

<?php if ($porBanco): ?>
<div class="atalhos bancos">
  <span>A pagar por banco:</span>
  <?php foreach ($porBanco as $b => $v): ?>
    <a href="<?= e($link(['banco' => $b])) ?>" class="<?= $f['banco'] === $b ? 'ativo' : '' ?>"><?= e($b === '__sem' ? 'Sem banco' : $b) ?> <b><?= dinheiro($v) ?></b></a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="resumo">
  <span class="alerta">A pagar nesta lista <b><?= dinheiro($totalLista) ?></b></span>
  <?php if ($f['situacao'] !== 'pendente'): ?><span class="ok">Pago nesta lista <b><?= dinheiro(array_sum(array_column($colabs, 'pago'))) ?></b></span><?php endif; ?>
  <span><b><?= count($colabs) ?></b> colaborador(es)</span>
</div>

<div class="pagamentos">
<?php foreach ($colabs as $cid => $c): ?>
  <section class="painel pagamento">
    <header>
      <div>
        <h2><?= e($c['nome']) ?></h2>
        <p class="banco">
          <?php if ($c['pix']): ?><span>Pix: <b><?= e($c['pix']) ?></b></span><?php endif; ?>
          <?php if ($c['banco']): ?><span><?= e($c['banco']) ?> · Ag. <?= e($c['agencia']) ?> · Conta <?= e($c['conta']) ?><?= tipo_conta_selo($c['tipo_conta']) ?></span><?php endif; ?>
          <?php if (!$c['pix'] && !$c['banco']): ?><span class="vazio">Dados bancários não cadastrados · <a href="<?= url('colaboradores', ['id' => $cid]) ?>">completar</a></span><?php endif; ?>
        </p>
        <?php if (!empty($c['obs'])): ?><p class="obs-colab">📝 <?= e($c['obs']) ?></p><?php endif; ?>
      </div>
      <div class="a-pagar">
        <small>A pagar</small>
        <b><?= dinheiro($c['pendente']) ?></b>
        <?php if ($c['ids']): ?>
          <form method="post"><?= csrf() ?>
            <input type="hidden" name="ids" value="<?= implode(',', $c['ids']) ?>">
            <input type="hidden" name="ref" value="<?= (int) $cid ?>"><input type="hidden" name="nome" value="<?= e($c['nome']) ?>">
            <input type="hidden" name="voltar" value="<?= e($voltar) ?>">
            <button class="btn primario" name="pagar" value="1" data-confirmar="Marcar <?= count($c['ids']) ?> lançamento(s) de <?= e($c['nome']) ?> como pago(s), total <?= dinheiro($c['pendente']) ?>?">Marcar como pago</button>
          </form>
        <?php else: ?><span class="selo pago">Nada a pagar</span><?php endif; ?>
      </div>
    </header>
    <details>
      <summary><?= array_sum(array_map('qtd_plantoes', $c['linhas'])) ?> plantão(ões) em <?= count($c['linhas']) ?> lançamento(s)</summary>
      <table class="tabela compacta">
        <?php foreach ($c['linhas'] as $l): [$cl, $tx] = situacao($l); ?>
          <tr><td><a href="<?= url('plantao', ['id' => $l['id']]) ?>"><?= e(mes_ref($l['data'])) ?> · <?= e(qtd_x_valor($l)) ?></a><?php if (lancamento_convenio($l)): ?><small class="obs"><?= e(rotulo_convenio($l)) ?> · <?= e(repasse_texto(categoria((int) $l['categoria_id']))) ?> de <?= dinheiro($l['valor_bruto']) ?></small><?php endif; ?></td><td><?= e($l['paciente']) ?><?php if (!empty($l['paciente_obs'])): ?><small class="obs">📝 <?= e($l['paciente_obs']) ?></small><?php endif; ?></td><td class="num"><?= dinheiro($l['valor']) ?></td>
          <td><span class="selo <?= $cl ?>"><?= e($tx) ?></span></td></tr>
        <?php endforeach; ?>
      </table>
    </details>
  </section>
<?php endforeach; ?>
<?php if (!$colabs): ?><p class="vazio painel">Nada encontrado com esses filtros<?= $f['situacao'] === 'pendente' ? ': não há pagamentos pendentes 🎉' : '.' ?></p><?php endif; ?>
</div>

<?php else: // ---------- Ressarcimentos ----------
    $sit = in_array($_GET['situacao'] ?? '', ['ressarcido', 'todos'], true) ? $_GET['situacao'] : 'pendente';
    $where = 'pl.adiantado_por IS NOT NULL' . ($sit === 'pendente' ? ' AND pl.ressarcido = 0' : ($sit === 'ressarcido' ? ' AND pl.ressarcido = 1' : ''));
    $usuarios = [];
    foreach (q('SELECT pl.*, pa.nome AS paciente, pa.observacao AS paciente_obs, co.nome AS colaborador, us.nome AS usuario, us.pix, us.banco, us.agencia, us.conta
        FROM plantoes pl JOIN pacientes pa ON pa.id = pl.paciente_id JOIN colaboradores co ON co.id = pl.colaborador_id
        JOIN usuarios us ON us.id = pl.adiantado_por WHERE ' . $where . ' ORDER BY us.nome, pl.data', [])->fetchAll() as $l) {
        $c = &$usuarios[$l['adiantado_por']];
        $c ??= ['nome' => $l['usuario'], 'pix' => $l['pix'], 'banco' => $l['banco'], 'agencia' => $l['agencia'], 'conta' => $l['conta'],
                'pendente' => 0.0, 'ids' => [], 'linhas' => []];
        $c['linhas'][] = $l;
        if (!$l['ressarcido']) {
            $c['pendente'] += (float) $l['valor'];
            $c['ids'][] = $l['id'];
        }
        unset($c);
    }
?>
<p class="dica">Plantões que um usuário pagou ao colaborador com o próprio dinheiro e que precisam ser devolvidos a ele.</p>
<form class="filtros" method="get">
  <input type="hidden" name="p" value="pagamentos"><input type="hidden" name="aba" value="ressarcimentos">
  <label>Situação
    <select name="situacao" data-enviar-ao-mudar>
      <option value="pendente">A ressarcir</option>
      <option value="ressarcido" <?= $sit === 'ressarcido' ? 'selected' : '' ?>>Já ressarcidos</option>
      <option value="todos" <?= $sit === 'todos' ? 'selected' : '' ?>>Todos</option>
    </select>
  </label>
</form>
<div class="pagamentos">
<?php foreach ($usuarios as $uid => $c): ?>
  <section class="painel pagamento">
    <header>
      <div>
        <h2><?= e($c['nome']) ?></h2>
        <p class="banco">
          <?php if ($c['pix']): ?><span>Pix: <b><?= e($c['pix']) ?></b></span><?php endif; ?>
          <?php if ($c['banco']): ?><span><?= e($c['banco']) ?> · Ag. <?= e($c['agencia']) ?> · Conta <?= e($c['conta']) ?></span><?php endif; ?>
          <?php if (!$c['pix'] && !$c['banco']): ?><span class="vazio">Dados bancários não cadastrados (o usuário completa em Minha conta)</span><?php endif; ?>
        </p>
      </div>
      <div class="a-pagar">
        <small>A ressarcir</small>
        <b><?= dinheiro($c['pendente']) ?></b>
        <?php if ($c['ids']): ?>
          <form method="post"><?= csrf() ?>
            <input type="hidden" name="ids" value="<?= implode(',', $c['ids']) ?>">
            <input type="hidden" name="ref" value="<?= (int) $uid ?>"><input type="hidden" name="nome" value="<?= e($c['nome']) ?>">
            <input type="hidden" name="voltar" value="<?= e($voltar) ?>">
            <button class="btn primario" name="ressarcir" value="1" data-confirmar="Registrar ressarcimento de <?= dinheiro($c['pendente']) ?> a <?= e($c['nome']) ?>?">Marcar como ressarcido</button>
          </form>
        <?php else: ?><span class="selo pago">Tudo ressarcido</span><?php endif; ?>
      </div>
    </header>
    <details>
      <summary><?= array_sum(array_map('qtd_plantoes', $c['linhas'])) ?> plantão(ões) pagos por <?= e(explode(' ', $c['nome'])[0]) ?></summary>
      <table class="tabela compacta">
        <?php foreach ($c['linhas'] as $l): ?>
          <tr><td><a href="<?= url('plantao', ['id' => $l['id']]) ?>"><?= e(mes_ref($l['data'])) ?> · <?= e(qtd_x_valor($l)) ?></a></td><td><?= e($l['paciente']) ?><small class="obs">para <?= e($l['colaborador']) ?></small><?php if (!empty($l['paciente_obs'])): ?><small class="obs">📝 <?= e($l['paciente_obs']) ?></small><?php endif; ?></td><td class="num"><?= dinheiro($l['valor']) ?></td>
          <td><span class="selo <?= $l['ressarcido'] ? 'pago' : 'adiantado' ?>"><?= $l['ressarcido'] ? 'Ressarcido' : 'A ressarcir' ?></span></td></tr>
        <?php endforeach; ?>
      </table>
    </details>
  </section>
<?php endforeach; ?>
<?php if (!$usuarios): ?><p class="vazio painel">Nenhum ressarcimento <?= $sit === 'pendente' ? 'pendente' : 'encontrado' ?>.</p><?php endif; ?>
</div>
<?php endif; ?>
<?php
rodape();
