<?php
// Dados e LGPD: situação do backup, cópia completa dos dados e anonimização de titulares (somente administrador)
exigir_admin();
require __DIR__ . '/../backup.php';

$acao = $_POST['acao'] ?? $_GET['acao'] ?? '';

// ---------- cópia completa dos dados (portabilidade) ----------
if ($acao === 'exportar' && eh_post()) {
    require __DIR__ . '/../Xlsx.php';
    auditar('exportou', 'sistema', null, 'Baixou a cópia completa dos dados (Excel)');
    $x = new Xlsx();
    $abas = [
        'Pacientes' => 'SELECT id, nome, valor_plantao, observacao, ativo, criado_em FROM pacientes ORDER BY nome',
        'Colaboradores' => 'SELECT id, nome, pix, banco, agencia, conta, tipo_conta, observacao, ativo, criado_em FROM colaboradores ORDER BY nome',
        'Plantões' => 'SELECT pl.id, pl.data AS mes_referencia, pa.nome AS paciente, co.nome AS colaborador, pl.quantidade, pl.valor_unitario, pl.valor AS total, pl.valor_padrao, pl.observacao,
            pl.pago, pl.pago_em, pg.nome AS pago_por, ad.nome AS adiantado_por, pl.ressarcido, pl.ressarcido_em, cr.nome AS lancado_por, pl.criado_em
            FROM plantoes pl JOIN pacientes pa ON pa.id = pl.paciente_id JOIN colaboradores co ON co.id = pl.colaborador_id
            LEFT JOIN usuarios pg ON pg.id = pl.pago_por LEFT JOIN usuarios ad ON ad.id = pl.adiantado_por LEFT JOIN usuarios cr ON cr.id = pl.criado_por
            ORDER BY pl.data, pl.id',
        'Usuários' => 'SELECT id, nome, email, perfil, ativo, pix, banco, agencia, conta, criado_em FROM usuarios ORDER BY nome',
        'Auditoria' => 'SELECT a.id, a.criado_em, u.nome AS usuario, a.acao, a.entidade, a.entidade_id, a.descricao, a.ip
            FROM auditoria a LEFT JOIN usuarios u ON u.id = a.usuario_id ORDER BY a.id',
    ];
    foreach ($abas as $nome => $sql) {
        $x->aba($nome);
        $linhas = q($sql)->fetchAll();
        $cols = $linhas ? array_keys($linhas[0]) : [];
        foreach ($cols as $i => $c) {
            $x->celula(1, $i + 1, $c, Xlsx::CABECALHO);
            $x->largura($i + 1, 18);
        }
        foreach ($linhas as $l => $linha) {
            foreach (array_values($linha) as $i => $v) {
                $x->celula($l + 2, $i + 1, is_numeric($v) && !preg_match('/^0\d/', (string) $v) ? (float) $v : (string) $v, Xlsx::TEXTO);
            }
        }
    }
    $x->baixar('copia-completa-dados-' . date('Y-m-d') . '.xlsx');
}

// ---------- anonimização (direito de eliminação do titular) ----------
if ($acao === 'anonimizar' && eh_post()) {
    [$tipo, $alvo] = array_pad(explode(':', (string) ($_POST['cadastro'] ?? '')), 2, '');
    $alvo = (int) $alvo;
    $tabela = ['paciente' => 'pacientes', 'colaborador' => 'colaboradores'][$tipo] ?? null;
    $reg = $tabela && $alvo ? q("SELECT * FROM $tabela WHERE id = ?", [$alvo])->fetch() : null;
    if (!$reg || ($_POST['confirmar_nome'] ?? '') !== $reg['nome']) {
        aviso('Para anonimizar, selecione o cadastro e digite o nome exatamente como está.', 'erro');
        redirecionar('dados');
    }
    $novoNome = ($tipo === 'paciente' ? 'Paciente anonimizado #' : 'Colaborador anonimizado #') . $alvo;
    db()->beginTransaction();
    if ($tipo === 'paciente') {
        q('UPDATE pacientes SET nome = ?, observacao = NULL, ativo = 0 WHERE id = ?', [$novoNome, $alvo]);
        q('UPDATE plantoes SET observacao = NULL WHERE paciente_id = ?', [$alvo]);
    } else {
        q('UPDATE colaboradores SET nome = ?, pix = NULL, banco = NULL, agencia = NULL, conta = NULL, observacao = NULL, ativo = 0 WHERE id = ?', [$novoNome, $alvo]);
    }
    // tira o nome também do histórico da auditoria
    q('UPDATE auditoria SET descricao = REPLACE(descricao, ?, ?)', [$reg['nome'], $novoNome]);
    db()->commit();
    auditar('anonimizou', $tipo, $alvo, "Anonimizou o cadastro de $tipo #$alvo a pedido do titular (LGPD). Plantões e valores foram mantidos para fins financeiros.");
    aviso("Cadastro anonimizado. O nome agora aparece como \"$novoNome\".");
    redirecionar('dados');
}

// ---------- situação do backup ----------
$backups = [];
$erroBackup = '';
try {
    $backups = glob(pasta_backup() . '/plantoes_*.json.gz.enc') ?: [];
    rsort($backups);
} catch (Throwable $e) {
    $erroBackup = $e->getMessage();
}
$ultimo = $backups[0] ?? null;
$idadeHoras = $ultimo ? (time() - filemtime($ultimo)) / 3600 : null;

$pacientes = q("SELECT id, nome FROM pacientes WHERE nome NOT LIKE 'Paciente anonimizado #%' ORDER BY nome")->fetchAll();
$colaboradores = q("SELECT id, nome FROM colaboradores WHERE nome NOT LIKE 'Colaborador anonimizado #%' ORDER BY nome")->fetchAll();

cabecalho('Dados e LGPD');
?>
<div class="grade-2">
  <section class="painel">
    <h2>Backup</h2>
    <?php if ($erroBackup): ?>
      <div class="aviso erro"><?= e($erroBackup) ?></div>
    <?php elseif (!$ultimo): ?>
      <div class="aviso erro">Nenhum backup encontrado. Agende <code>php database/backup.php</code> no cron (diário).</div>
    <?php else: ?>
      <p><span class="selo <?= $idadeHoras <= 26 ? 'pago' : 'pendente' ?>"><?= $idadeHoras <= 26 ? 'Em dia' : 'Atrasado' ?></span></p>
      <p>Último backup: <b><?= data_hora_br(date('Y-m-d H:i:s', filemtime($ultimo))) ?></b> (<?= round(filesize($ultimo) / 1024, 1) ?> KB)<br>
      Backups guardados: <b><?= count($backups) ?></b> (retenção de <?= (int) cfg('backup_dias', 30) ?> dias), criptografados.</p>
      <?php if ($idadeHoras > 26): ?><div class="aviso erro">O último backup tem mais de um dia. Confira o agendamento no cron.</div><?php endif; ?>
    <?php endif; ?>
    <p class="dica">Os backups ficam fora da pasta pública do site e só podem ser abertos com a chave de criptografia.</p>

    <h2>Importar folha</h2>
    <p class="dica">Cadastra convênios, pacientes e colaboradores (com dados bancários) a partir da Folha Equipe Multi (.xlsx).</p>
    <p><a class="btn" href="<?= url('importar') ?>">Importar folha (.xlsx)</a></p>

    <h2>Cópia completa dos dados</h2>
    <p class="dica">Planilha com pacientes, colaboradores, plantões, usuários (sem senhas) e auditoria. O arquivo sai <b>sem criptografia</b>: guarde em local seguro.</p>
    <form method="post">
      <?= csrf() ?><input type="hidden" name="acao" value="exportar">
      <button class="btn" data-confirmar="O arquivo terá todos os dados sem criptografia. Continuar?">Baixar cópia completa (Excel)</button>
    </form>
  </section>

  <section class="painel">
    <h2>Anonimizar cadastro (LGPD)</h2>
    <p class="dica">Use quando um paciente ou colaborador pedir a eliminação dos seus dados. O nome é trocado por um código, os dados bancários e as observações são apagados (inclusive do histórico) e os plantões e valores são mantidos para fins financeiros. <b>Não pode ser desfeito.</b></p>
    <form method="post" class="formulario">
      <?= csrf() ?><input type="hidden" name="acao" value="anonimizar">
      <label>Cadastro
        <select name="cadastro" required>
          <option value="">Selecione…</option>
          <optgroup label="Pacientes"><?php foreach ($pacientes as $p): ?><option value="paciente:<?= (int) $p['id'] ?>"><?= e($p['nome']) ?></option><?php endforeach; ?></optgroup>
          <optgroup label="Colaboradores"><?php foreach ($colaboradores as $c): ?><option value="colaborador:<?= (int) $c['id'] ?>"><?= e($c['nome']) ?></option><?php endforeach; ?></optgroup>
        </select>
      </label>
      <label>Digite o nome exatamente como está, para confirmar<input name="confirmar_nome" required autocomplete="off"></label>
      <button class="btn perigo" data-confirmar="Anonimizar este cadastro? Não pode ser desfeito.">Anonimizar</button>
    </form>
  </section>
</div>
<?php
rodape();
