<?php
// Auditoria: tudo o que foi feito no sistema, por quem e quando
// O administrador vê tudo; os outros perfis veem só as ações de usuários do mesmo perfil.
exigir('auditoria');
$perfilVisto = eh_admin() ? null : usuario()['perfil'];

$f = [
    'usuario' => (int) ($_GET['usuario'] ?? 0),
    'acao' => (string) ($_GET['acao'] ?? ''),
    'entidade' => (string) ($_GET['entidade'] ?? ''),
    'de' => data_valida($_GET['de'] ?? null) ? $_GET['de'] : date('Y-m-d', strtotime('-30 days')),
    'ate' => data_valida($_GET['ate'] ?? null) ? $_GET['ate'] : date('Y-m-d'),
    'busca' => trim((string) ($_GET['busca'] ?? '')),
];
$pagina = max(1, (int) ($_GET['pagina'] ?? 1));
$porPagina = 100;

$where = 'a.criado_em BETWEEN ? AND ?';
$par = [$f['de'] . ' 00:00:00', $f['ate'] . ' 23:59:59'];
if ($perfilVisto) {
    $where .= ' AND u.perfil = ?';
    $par[] = $perfilVisto;
}
if ($f['usuario']) {
    $where .= ' AND a.usuario_id = ?';
    $par[] = $f['usuario'];
}
if ($f['acao'] !== '') {
    $where .= ' AND a.acao = ?';
    $par[] = $f['acao'];
}
if ($f['entidade'] !== '') {
    $where .= ' AND a.entidade = ?';
    $par[] = $f['entidade'];
}
if ($f['busca'] !== '') {
    $where .= ' AND a.descricao LIKE ?';
    $par[] = '%' . $f['busca'] . '%';
}

$total = (int) q("SELECT COUNT(*) FROM auditoria a LEFT JOIN usuarios u ON u.id = a.usuario_id WHERE $where", $par)->fetchColumn();
$linhas = q("SELECT a.*, u.nome AS usuario FROM auditoria a LEFT JOIN usuarios u ON u.id = a.usuario_id
    WHERE $where ORDER BY a.criado_em DESC, a.id DESC LIMIT $porPagina OFFSET " . (($pagina - 1) * $porPagina), $par)->fetchAll();

$usuarios = $perfilVisto
    ? q('SELECT id, nome FROM usuarios WHERE perfil = ? ORDER BY nome', [$perfilVisto])->fetchAll()
    : q('SELECT id, nome FROM usuarios ORDER BY nome')->fetchAll();
$acoes = q('SELECT DISTINCT acao FROM auditoria ORDER BY acao')->fetchAll(PDO::FETCH_COLUMN);
$entidades = ['plantao' => 'Plantões', 'paciente' => 'Pacientes', 'colaborador' => 'Colaboradores', 'usuario' => 'Usuários', 'sistema' => 'Sistema'];
$paginas = max(1, (int) ceil($total / $porPagina));
$qs = array_filter($f + ['p' => 'auditoria']);

cabecalho('Auditoria');
?>
<p class="dica">Registro de tudo o que foi feito no sistema: lançamentos, edições, exclusões, pagamentos, ressarcimentos, cadastros e acessos.</p>
<form class="filtros" method="get">
  <input type="hidden" name="p" value="auditoria">
  <label>De <input type="date" name="de" value="<?= e($f['de']) ?>"></label>
  <label>Até <input type="date" name="ate" value="<?= e($f['ate']) ?>"></label>
  <label>Usuário
    <select name="usuario"><option value="">Todos</option>
      <?php foreach ($usuarios as $x): ?><option value="<?= $x['id'] ?>" <?= $f['usuario'] === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Área
    <select name="entidade"><option value="">Todas</option>
      <?php foreach ($entidades as $k => $n): ?><option value="<?= $k ?>" <?= $f['entidade'] === $k ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Ação
    <select name="acao"><option value="">Todas</option>
      <?php foreach ($acoes as $a): ?><option <?= $f['acao'] === $a ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Contém <input type="search" name="busca" value="<?= e($f['busca']) ?>" placeholder="nome, valor…"></label>
  <button class="btn primario">Filtrar</button>
</form>

<div class="resumo"><span><b><?= $total ?></b> registro(s)</span></div>

<div class="tabela-rolagem">
<table class="tabela cartoes-no-celular auditoria">
  <thead><tr><th>Quando</th><th>Usuário</th><th>Ação</th><th>O que foi feito</th></tr></thead>
  <tbody>
  <?php foreach ($linhas as $l): ?>
    <tr>
      <td data-rotulo="Quando"><?= data_hora_br($l['criado_em']) ?></td>
      <td data-rotulo="Usuário"><?= e($l['usuario'] ?? 'Sistema') ?></td>
      <td data-rotulo="Ação"><span class="selo acao-<?= e($l['acao']) ?>"><?= e($l['acao']) ?></span></td>
      <td data-rotulo="O que foi feito">
        <?php if ($l['entidade'] === 'plantao' && $l['acao'] !== 'excluiu' && q('SELECT 1 FROM plantoes WHERE id = ?', [$l['entidade_id']])->fetch()): ?>
          <a href="<?= url('plantao', ['id' => $l['entidade_id']]) ?>"><?= e($l['descricao']) ?></a>
        <?php else: ?><?= e($l['descricao']) ?><?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$linhas): ?><tr><td colspan="4" class="vazio">Nenhum registro no período.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
<?php if ($paginas > 1): ?>
<nav class="paginacao">
  <?php if ($pagina > 1): ?><a class="btn" href="<?= e('index.php?' . http_build_query($qs + ['pagina' => $pagina - 1])) ?>">‹ Anterior</a><?php endif; ?>
  <span>Página <?= $pagina ?> de <?= $paginas ?></span>
  <?php if ($pagina < $paginas): ?><a class="btn" href="<?= e('index.php?' . http_build_query($qs + ['pagina' => $pagina + 1])) ?>">Próxima ›</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php
rodape();
