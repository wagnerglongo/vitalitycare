<?php
declare(strict_types=1);

function icone(string $n): string
{
    $d = [
        'inicio' => '<path d="M3 11l9-8 9 8v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'mais' => '<path d="M12 5v14M5 12h14"/>',
        'lista' => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'controle' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 4v16M15 4v16"/>',
        'pagar' => '<rect x="2" y="6" width="20" height="13" rx="2"/><path d="M2 11h20M6 15h4"/>',
        'paciente' => '<path d="M20.8 5.6a5 5 0 0 0-7.1 0L12 7.3l-1.7-1.7a5 5 0 0 0-7.1 7.1L12 21.5l8.8-8.8a5 5 0 0 0 0-7.1z"/>',
        'equipe' => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M17 4a4 4 0 0 1 0 8M22 21a7 7 0 0 0-4-6.3"/>',
        'conta' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'chave' => '<circle cx="8" cy="15" r="4"/><path d="M10.8 12.2L20 3M16 7l3 3M14 9l2 2"/>',
        'auditoria' => '<path d="M9 3h6a1 1 0 0 1 1 1v2H8V4a1 1 0 0 1 1-1z"/><path d="M8 5H6a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 13l2 2 4-4"/>',
        'sair' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
    ][$n] ?? '';
    return '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

function menu_itens(): array
{
    $todos = [
        ['inicio', 'Início', 'inicio'],
        ['plantao', 'Lançar', 'mais'],
        ['plantoes', 'Lançamentos', 'lista'],
        ['controle', 'Controle mensal', 'controle'],
        ['fechamento', 'Fechamento convênio', 'controle'],
        ['folha', 'Folha por profissional', 'lista'],
        ['pagamentos', 'Pagamentos', 'pagar'],
        ['pacientes', 'Pacientes', 'paciente'],
        ['colaboradores', 'Colaboradores', 'equipe'],
        ['usuarios', 'Usuários', 'chave'],
        ['auditoria', 'Auditoria', 'auditoria'],
        ['categorias', 'Categorias', 'lista'],
        ['dados', 'Dados e LGPD', 'chave'],
        ['conta', 'Minha conta', 'conta'],
    ];
    $temConvenio = (bool) categorias_ativas('convenio');
    return array_values(array_filter($todos, fn($i) => match ($i[0]) {
        'dados' => eh_admin(),
        'fechamento', 'folha' => $temConvenio && pode('fechamento'),
        default => pode($i[0]),
    }));
}

function cabecalho(string $titulo, bool $publico = false): void
{
    global $p;
    $app = cfg('app_name');
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($titulo) ?> · <?= e($app) ?></title>
<meta name="theme-color" content="#0f766e">
<meta name="robots" content="noindex, nofollow">
<link rel="manifest" href="manifest.json">
<link rel="icon" href="assets/icone.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/icone-180.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Plantões">
<link rel="stylesheet" href="assets/app.css?v=22">
</head>
<body class="<?= $publico ? 'publico' : 'interno' ?>">
<?php if (!$publico): $u = usuario(); ?>
<aside class="lateral">
  <a class="marca" href="<?= url('inicio') ?>"><img src="assets/icone.svg" alt=""><span><?= e($app) ?><?php if (cfg('empresa')): ?><small><?= e(cfg('empresa')) ?></small><?php endif; ?></span></a>
  <nav>
    <?php foreach (menu_itens() as [$rota, $rotulo, $ic]): ?>
      <a href="<?= url($rota) ?>" class="<?= $p === $rota ? 'ativo' : '' ?>"><?= icone($ic) ?><span><?= e($rotulo) ?></span></a>
    <?php endforeach; ?>
    <a href="<?= url('sair') ?>" class="sair"><?= icone('sair') ?><span>Sair</span></a>
  </nav>
  <div class="quem"><b><?= e($u['nome']) ?></b><span><?= e(PERFIS[$u['perfil']] ?? '') ?></span></div>
</aside>
<header class="topo-mobile">
  <a class="marca" href="<?= url('inicio') ?>"><img src="assets/icone.svg" alt=""><span><?= e($app) ?></span></a>
  <a href="<?= url('conta') ?>" class="avatar" aria-label="Minha conta"><?= e(mb_strtoupper(mb_substr($u['nome'], 0, 1))) ?></a>
</header>
<main class="conteudo">
  <h1><?= e($titulo) ?></h1>
<?php else: ?>
<main class="conteudo-publico">
<?php endif; ?>
<?php foreach ($_SESSION['avisos'] ?? [] as [$tipo, $msg]): ?>
  <div class="aviso <?= e($tipo) ?>"><?= e($msg) ?></div>
<?php endforeach; unset($_SESSION['avisos']); ?>
<?php
}

function rodape(bool $publico = false): void
{
    global $p;
    ?>
  <footer class="assinatura">Desenvolvido por <a href="https://wglsoftware.com" target="_blank" rel="noopener">WGL Software</a></footer>
</main>
<?php if (!$publico): ?>
<nav class="barra-mobile">
  <?php
  // a barra de baixo só mostra o que o perfil pode abrir
  $curto = match (true) {
      pode('pagamentos') => [['inicio', 'Início', 'inicio'], ['controle', 'Controle', 'controle'], ['plantao', 'Lançar', 'mais'], ['pagamentos', 'Pagar', 'pagar'], ['mais', 'Mais', 'lista']],
      pode('controle') => [['inicio', 'Início', 'inicio'], ['controle', 'Controle', 'controle'], ['plantao', 'Lançar', 'mais'], ['plantoes', 'Lançamentos', 'lista'], ['mais', 'Mais', 'lista']],
      default => [['inicio', 'Início', 'inicio'], ['plantao', 'Lançar', 'mais'], ['plantoes', 'Lançamentos', 'lista'], ['conta', 'Conta', 'conta']],
  };
  foreach ($curto as [$rota, $rotulo, $ic]):
      if ($rota === 'mais'): ?>
        <button type="button" data-abrir-menu><?= icone($ic) ?><span><?= e($rotulo) ?></span></button>
      <?php else: ?>
        <a href="<?= url($rota) ?>" class="<?= $p === $rota ? 'ativo' : '' ?> <?= $rota === 'plantao' ? 'destaque' : '' ?>"><?= icone($ic) ?><span><?= e($rotulo) ?></span></a>
      <?php endif;
  endforeach; ?>
</nav>
<div class="gaveta" hidden>
  <div class="gaveta-caixa">
    <?php foreach (menu_itens() as [$rota, $rotulo, $ic]): ?>
      <a href="<?= url($rota) ?>"><?= icone($ic) ?><?= e($rotulo) ?></a>
    <?php endforeach; ?>
    <a href="<?= url('sair') ?>"><?= icone('sair') ?>Sair</a>
  </div>
</div>
<?php endif; ?>
<script src="assets/app.js?v=20"></script>
</body>
</html>
<?php
}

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
        <span><?= e($it['nome']) ?><?php if (!empty($it['banco']) || !empty($it['detalhe'])): ?><small><?= e($it['banco'] ?? $it['detalhe']) ?></small><?php endif; ?></span>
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

/** Abas no topo do lançamento para escolher a categoria (só aparece quando há convênios). */
function seletor_categoria(int $atual): void
{
    // Abas agrupadas por setor: Equipe multi (Plantões: todos os convênios padrão; o convênio vem do paciente)
    // e Clínica (cada convênio com regra própria). Todo mundo vê todas; o setor do usuário vem primeiro.
    $grupos = ['plantao' => [1 => 'Plantões'], 'convenio' => []];
    foreach (categorias_ativas('convenio') as $c) {
        $grupos['convenio'][(int) $c['id']] = $c['nome'];
    }
    if (count($grupos['convenio']) === 0) {
        return;
    }
    if (setor_usuario() === 'convenio') {
        $grupos = array_reverse($grupos, true);
    }
    $ativa = eh_convenio(categoria($atual)) ? $atual : 1;
    echo '<nav class="abas categorias-abas">';
    foreach ($grupos as $setor => $abas) {
        echo '<span class="grupo-setor"><small>' . e(SETORES_CURTO[$setor]) . '</small>';
        foreach ($abas as $id => $nome) {
            printf('<a href="%s" class="%s">%s</a>', e(url('plantao', ['cat' => $id])), $id === $ativa ? 'ativo' : '', e($nome));
        }
        echo '</span>';
    }
    echo '</nav>';
}

/** Abas de setor no topo das listas (Todos | Equipe multi | Clínica), mantendo os outros filtros da tela. */
function abas_setor(string $atual): void
{
    if (!categorias_ativas('plantao') || !categorias_ativas('convenio')) {
        return;
    }
    $base = $_GET;
    unset($base['categoria']);
    echo '<nav class="abas setor-abas">';
    foreach (['' => 'Todos'] + SETORES_CURTO as $k => $nome) {
        $q = array_merge($base, ['setor' => $k === '' ? setor_param('') : $k]);
        $q = array_filter($q, fn($v) => $v !== '' && $v !== null);
        printf('<a href="%s" class="%s">%s</a>', e('index.php?' . http_build_query($q)), $atual === $k ? 'ativo' : '', e($nome));
    }
    echo '</nav>';
}
