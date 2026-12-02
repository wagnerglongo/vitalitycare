<?php
// Usuários: quem acessa o sistema (login, senha e perfil)
// Administrador gerencia todos. Operador e "Somente lançamento" só criam e editam usuários "Somente lançamento".
exigir('usuarios');
$eu = (int) usuario()['id'];
$souAdmin = eh_admin();
$perfisPermitidos = $souAdmin ? PERFIS : ['lancador' => PERFIS['lancador']];
$podeEditar = fn(array $x): bool => $souAdmin || $x['perfil'] === 'lancador';

$id = (int) ($_GET['id'] ?? 0);
$editando = $id ? q('SELECT * FROM usuarios WHERE id = ?', [$id])->fetch() : null;
if ($editando && !$podeEditar($editando)) {
    aviso('Somente o administrador pode alterar este usuário.', 'erro');
    redirecionar('usuarios');
}

if (eh_post()) {
    $uid = (int) ($_POST['id'] ?? 0);
    $nome = limpar_nome($_POST['nome'] ?? '');
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $perfil = array_key_exists($_POST['perfil'] ?? '', $perfisPermitidos) ? $_POST['perfil'] : 'lancador';
    $setor = isset(SETORES[$_POST['setor'] ?? '']) ? $_POST['setor'] : null;
    $senha = (string) ($_POST['senha'] ?? '');
    $ativo = $uid ? (isset($_POST['ativo']) ? 1 : 0) : 1;
    $banco = [cifrar(trim($_POST['pix'] ?? '') ?: null), trim($_POST['banco'] ?? '') ?: null, cifrar(trim($_POST['agencia'] ?? '') ?: null), cifrar(trim($_POST['conta'] ?? '') ?: null)];

    $alvo = $uid ? q('SELECT * FROM usuarios WHERE id = ?', [$uid])->fetch() : null;
    if ($uid === $eu) { // ninguém muda o próprio perfil nem se desativa por aqui
        $perfil = usuario()['perfil'];
        $ativo = 1;
    }

    if ($uid && (!$alvo || !$podeEditar($alvo))) {
        aviso('Somente o administrador pode alterar este usuário.', 'erro');
        redirecionar('usuarios');
    } elseif ($nome === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        aviso('Informe nome e um e-mail válido.', 'erro');
    } elseif (q('SELECT 1 FROM usuarios WHERE email = ? AND id <> ?', [$email, $uid])->fetch()) {
        aviso('Este e-mail já está em uso por outro usuário.', 'erro');
    } elseif ((!$uid || $senha !== '') && strlen($senha) < 8) {
        aviso('A senha precisa ter pelo menos 8 caracteres.', 'erro');
    } elseif ($uid) {
        $antes = q('SELECT * FROM usuarios WHERE id = ?', [$uid])->fetch();
        q('UPDATE usuarios SET nome=?, email=?, perfil=?, setor=?, ativo=?, pix=?, banco=?, agencia=?, conta=? WHERE id=?', [$nome, $email, $perfil, $setor, $ativo, ...$banco, $uid]);
        $mudou = [];
        if ($antes['perfil'] !== $perfil) { $mudou[] = 'perfil: ' . PERFIS[$antes['perfil']] . ' → ' . PERFIS[$perfil]; }
        if ((string) $antes['setor'] !== (string) $setor) { $mudou[] = 'setor: ' . (SETORES_CURTO[$antes['setor']] ?? 'todos') . ' → ' . (SETORES_CURTO[$setor] ?? 'todos'); }
        if ($antes['email'] !== $email) { $mudou[] = "e-mail: {$antes['email']} → $email"; }
        if ($antes['nome'] !== $nome) { $mudou[] = "nome: {$antes['nome']} → $nome"; }
        if ((int) $antes['ativo'] !== $ativo) { $mudou[] = $ativo ? 'reativado' : 'desativado'; }
        if ($senha !== '') {
            q('UPDATE usuarios SET senha_hash=? WHERE id=?', [password_hash($senha, PASSWORD_DEFAULT), $uid]);
            $mudou[] = 'senha redefinida';
        }
        auditar('editou', 'usuario', $uid, "Editou o usuário {$antes['nome']}" . ($mudou ? ' — ' . implode('; ', $mudou) : ''));
        aviso('Usuário atualizado.');
        redirecionar('usuarios');
    } else {
        q('INSERT INTO usuarios (nome, email, senha_hash, perfil, setor, ativo, pix, banco, agencia, conta, criado_em) VALUES (?,?,?,?,?,1,?,?,?,?,?)',
            [$nome, $email, password_hash($senha, PASSWORD_DEFAULT), $perfil, $setor, ...$banco, date('Y-m-d H:i:s')]);
        auditar('criou', 'usuario', (int) db()->lastInsertId(), "Criou o usuário $nome ($email) com perfil " . PERFIS[$perfil]);
        aviso('Usuário criado. Passe o e-mail e a senha para ele acessar.');
        redirecionar('usuarios');
    }
    $editando = ['id' => $uid, 'nome' => $nome, 'email' => $email, 'perfil' => $perfil, 'setor' => $setor, 'ativo' => $ativo,
                 'pix' => $banco[0], 'banco' => $banco[1], 'agencia' => $banco[2], 'conta' => $banco[3]];
}

$lista = q('SELECT * FROM usuarios ORDER BY ativo DESC, nome')->fetchAll();
$v = fn($k) => e($editando[$k] ?? '');
$descricaoPerfis = [
    'admin' => 'Tudo, inclusive usuários e auditoria',
    'operador' => 'Lança, vê todos os lançamentos, controle, pagamentos e cadastros',
    'lancador' => 'Lança plantões, vê o que ele mesmo lançou, controle mensal, cadastros e auditoria do seu nível',
];

cabecalho('Usuários');
?>
<p class="dica">Quem acessa o sistema. Os dados bancários servem para ressarcir o usuário quando ele paga um colaborador do próprio bolso.</p>
<div class="grade-form">
  <form method="post" class="formulario painel" autocomplete="off">
    <?= csrf() ?>
    <h2><?= !empty($editando['id']) ? 'Editar usuário' : 'Novo usuário' ?></h2>
    <input type="hidden" name="id" value="<?= (int) ($editando['id'] ?? 0) ?>">
    <label>Nome<input name="nome" required maxlength="120" value="<?= $v('nome') ?>"></label>
    <label>E-mail (login)<input type="email" name="email" required value="<?= $v('email') ?>"></label>
    <label><?= !empty($editando['id']) ? 'Nova senha (deixe em branco para manter)' : 'Senha inicial' ?><input type="password" name="senha" autocomplete="new-password" <?= !empty($editando['id']) ? '' : 'required' ?> minlength="8"></label>
    <label>Perfil
      <select name="perfil" <?= (int) ($editando['id'] ?? 0) === $eu ? 'disabled' : '' ?>>
        <?php foreach ($perfisPermitidos as $k => $nomePerfil): ?>
          <option value="<?= $k ?>" <?= ($editando['perfil'] ?? 'lancador') === $k ? 'selected' : '' ?>><?= e($nomePerfil) ?> — <?= e($descricaoPerfis[$k]) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php if (categorias_ativas('plantao') && categorias_ativas('convenio')): ?>
    <label>Setor
      <select name="setor">
        <option value="">Nenhum (abre em Todos)</option>
        <?php foreach (SETORES as $k => $nomeSetor): ?><option value="<?= $k ?>" <?= ($editando['setor'] ?? '') === $k ? 'selected' : '' ?>><?= e($nomeSetor) ?></option><?php endforeach; ?>
      </select>
      <small class="dica">Só organiza: Lançamentos, Pagamentos e Pacientes abrem no setor dele e o Lançar começa nas abas dele. Ele continua vendo tudo (é só trocar o setor no topo da tela).</small>
    </label>
    <?php endif; ?>
    <h3>Dados para ressarcimento <small class="dica">(opcionais)</small></h3>
    <label>Chave Pix<input name="pix" maxlength="120" value="<?= $v('pix') ?>"></label>
    <label>Banco<input name="banco" maxlength="80" value="<?= $v('banco') ?>"></label>
    <div class="dupla">
      <label>Agência<input name="agencia" maxlength="20" value="<?= $v('agencia') ?>"></label>
      <label>Conta<input name="conta" maxlength="30" value="<?= $v('conta') ?>"></label>
    </div>
    <?php if (!empty($editando['id']) && (int) $editando['id'] !== $eu): ?>
      <label class="marcar"><input type="checkbox" name="ativo" <?= $editando['ativo'] ? 'checked' : '' ?>> Ativo (pode acessar o sistema)</label>
    <?php endif; ?>
    <div class="acoes">
      <button class="btn primario"><?= !empty($editando['id']) ? 'Salvar' : 'Criar usuário' ?></button>
      <?php if (!empty($editando['id'])): ?><a class="btn" href="<?= url('usuarios') ?>">Cancelar</a><?php endif; ?>
    </div>
  </form>

  <div class="tabela-rolagem">
  <table class="tabela">
    <thead><tr><th>Nome</th><th>Perfil</th><th>Pix / Banco</th><th>Situação</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($lista as $x): ?>
      <tr class="<?= $x['ativo'] ? '' : 'inativo' ?>">
        <td><?= e($x['nome']) ?><small class="obs"><?= e($x['email']) ?></small></td>
        <td><?= e(PERFIS[$x['perfil']] ?? $x['perfil']) ?><?php if (!empty($x['setor'])): ?><small class="obs"><?= e(SETORES_CURTO[$x['setor']] ?? '') ?></small><?php endif; ?></td>
        <td><?= e($x['pix'] ?: '—') ?><?php if ($x['banco']): ?><small class="obs"><?= e($x['banco']) ?> · Ag. <?= e($x['agencia']) ?> · C. <?= e($x['conta']) ?></small><?php endif; ?></td>
        <td><span class="selo <?= $x['ativo'] ? 'pago' : 'neutro' ?>"><?= $x['ativo'] ? 'Ativo' : 'Inativo' ?></span></td>
        <td><?php if ($podeEditar($x)): ?><a href="<?= url('usuarios', ['id' => $x['id']]) ?>">Editar</a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php
rodape();
