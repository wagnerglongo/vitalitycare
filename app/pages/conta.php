<?php
exigir('conta');
$u = usuario();

if (eh_post()) {
    if (isset($_POST['salvar_banco'])) {
        q('UPDATE usuarios SET pix=?, banco=?, agencia=?, conta=? WHERE id=?', [
            cifrar(trim($_POST['pix'] ?? '') ?: null), trim($_POST['banco'] ?? '') ?: null,
            cifrar(trim($_POST['agencia'] ?? '') ?: null), cifrar(trim($_POST['conta'] ?? '') ?: null), $u['id'],
        ]);
        auditar('editou', 'usuario', (int) $u['id'], 'Atualizou os próprios dados para ressarcimento');
        aviso('Dados para ressarcimento atualizados.');
    } elseif (isset($_POST['trocar_senha'])) {
        $nova = (string) ($_POST['nova'] ?? '');
        if (!password_verify((string) ($_POST['atual'] ?? ''), $u['senha_hash'])) {
            aviso('A senha atual não confere.', 'erro');
        } elseif (strlen($nova) < 8 || $nova !== ($_POST['confirma'] ?? '')) {
            aviso('A nova senha precisa ter pelo menos 8 caracteres e ser igual à confirmação.', 'erro');
        } else {
            q('UPDATE usuarios SET senha_hash=? WHERE id=?', [password_hash($nova, PASSWORD_DEFAULT), $u['id']]);
            auditar('editou', 'usuario', (int) $u['id'], 'Trocou a própria senha');
            aviso('Senha alterada.');
        }
    }
    redirecionar('conta');
}

cabecalho('Minha conta');
?>
<div class="grade-2">
  <form method="post" class="formulario painel">
    <?= csrf() ?>
    <h2>Meus dados para ressarcimento</h2>
    <p class="dica">Usados quando você paga um colaborador do próprio bolso e precisa ser ressarcido.</p>
    <label>Chave Pix<input name="pix" maxlength="120" value="<?= e($u['pix']) ?>"></label>
    <label>Banco<input name="banco" maxlength="80" value="<?= e($u['banco']) ?>"></label>
    <div class="dupla">
      <label>Agência<input name="agencia" maxlength="20" value="<?= e($u['agencia']) ?>"></label>
      <label>Conta<input name="conta" maxlength="30" value="<?= e($u['conta']) ?>"></label>
    </div>
    <button class="btn primario" name="salvar_banco" value="1">Salvar</button>
  </form>

  <form method="post" class="formulario painel">
    <?= csrf() ?>
    <h2>Trocar senha</h2>
    <label>Senha atual<input type="password" name="atual" required autocomplete="current-password"></label>
    <label>Nova senha<input type="password" name="nova" required minlength="8" autocomplete="new-password"></label>
    <label>Confirmar nova senha<input type="password" name="confirma" required minlength="8" autocomplete="new-password"></label>
    <button class="btn primario" name="trocar_senha" value="1">Alterar senha</button>
  </form>
</div>
<p><b><?= e($u['nome']) ?></b> · <?= e($u['email']) ?> · <a href="<?= url('sair') ?>">Sair do sistema</a></p>
<?php
rodape();
