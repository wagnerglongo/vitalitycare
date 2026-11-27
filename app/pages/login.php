<?php
if (usuario()) {
    redirecionar('inicio');
}

$primeiro_acesso = (int) q('SELECT COUNT(*) FROM usuarios')->fetchColumn() === 0;
$erro = '';

if (eh_post()) {
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $senha = (string) ($_POST['senha'] ?? '');

    if ($primeiro_acesso) {
        $nome = trim($_POST['nome'] ?? '');
        if ($nome === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($senha) < 8) {
            $erro = 'Preencha nome, e-mail válido e uma senha com pelo menos 8 caracteres.';
        } else {
            q('INSERT INTO usuarios (nome, email, senha_hash, perfil, ativo, criado_em) VALUES (?, ?, ?, ?, 1, ?)',
                [$nome, $email, password_hash($senha, PASSWORD_DEFAULT), 'admin', date('Y-m-d H:i:s')]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) db()->lastInsertId();
            auditar('criou', 'usuario', $_SESSION['uid'], "Primeiro acesso: criou o administrador $nome ($email)", $_SESSION['uid']);
            aviso('Administrador criado. Bem-vindo!');
            redirecionar('inicio');
        }
    } else {
        // trava contra tentativa em massa: por IP e por e-mail, registrada no banco
        $espera = login_bloqueado($email);
        if ($espera) {
            $erro = "Muitas tentativas sem sucesso. Aguarde $espera minutos e tente de novo.";
        } else {
            $u = q('SELECT * FROM usuarios WHERE email = ? AND ativo = 1', [$email])->fetch();
            if ($u && password_verify($senha, $u['senha_hash'])) {
                session_regenerate_id(true);
                $_SESSION['uid'] = (int) $u['id'];
                $_SESSION['ultimo_uso'] = time();
                limpar_falhas_login($email);
                if (password_needs_rehash($u['senha_hash'], PASSWORD_DEFAULT)) {
                    q('UPDATE usuarios SET senha_hash=? WHERE id=?', [password_hash($senha, PASSWORD_DEFAULT), $u['id']]);
                }
                auditar('entrou', 'usuario', (int) $u['id'], 'Entrou no sistema', (int) $u['id']);
                redirecionar($u['perfil'] === 'lancador' ? 'plantao' : 'inicio'); // quem só lança cai direto na tela de lançar
            }
            registrar_falha_login($email);
            if ($u) {
                auditar('falhou', 'usuario', (int) $u['id'], 'Tentativa de login com senha incorreta', (int) $u['id']);
            }
            usleep(400000); // atrasa respostas de erro
            $erro = 'E-mail ou senha incorretos.';
        }
    }
}

cabecalho('Entrar', true);
?>
<section class="login">
  <div class="login-cartao">
    <img src="assets/icone.svg" alt="" class="login-logo">
    <h1><?= e(cfg('app_name')) ?></h1>
    <p class="sub"><?= $primeiro_acesso ? 'Primeiro acesso: crie o usuário administrador.' : 'Entre com seu e-mail e senha.' ?></p>
    <?php if ($erro): ?><div class="aviso erro"><?= e($erro) ?></div><?php endif; ?>
    <form method="post" autocomplete="on">
      <?= csrf() ?>
      <?php if ($primeiro_acesso): ?>
        <label>Seu nome<input name="nome" required value="<?= e($_POST['nome'] ?? '') ?>"></label>
      <?php endif; ?>
      <label>E-mail<input type="email" name="email" required autocomplete="username" inputmode="email" value="<?= e($_POST['email'] ?? '') ?>"></label>
      <label>Senha<input type="password" name="senha" required autocomplete="<?= $primeiro_acesso ? 'new-password' : 'current-password' ?>"></label>
      <button class="btn primario grande"><?= $primeiro_acesso ? 'Criar administrador' : 'Entrar' ?></button>
    </form>
  </div>

  <details class="atalho">
    <summary>📱 Como colocar o sistema na tela inicial do celular</summary>
    <div class="atalho-abas">
      <div>
        <h3>Android (Chrome)</h3>
        <ol>
          <li>Toque nos <b>três pontinhos</b> no canto superior direito.</li>
          <li>Toque em <b>Adicionar à tela inicial</b> (ou <b>Instalar app</b>).</li>
          <li>Confirme em <b>Adicionar</b>.</li>
        </ol>
      </div>
      <div>
        <h3>iPhone (Safari)</h3>
        <ol>
          <li>Toque no botão <b>Compartilhar</b> (quadrado com seta para cima).</li>
          <li>Role e toque em <b>Adicionar à Tela de Início</b>.</li>
          <li>Toque em <b>Adicionar</b>.</li>
        </ol>
      </div>
    </div>
    <p>Pronto: o ícone aparece junto com seus aplicativos e abre direto no sistema.</p>
  </details>
</section>
<?php
rodape(true);
