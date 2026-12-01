<?php
/**
 * Importa pacientes, colaboradores e convênios da "Folha Equipe Multi" (.xlsx).
 *
 *   php database/importar-folha.php FOLHA.xlsx                     só mostra o que seria feito (nada é gravado)
 *   php database/importar-folha.php FOLHA.xlsx --gravar            grava pacientes, colaboradores e categorias
 *   php database/importar-folha.php FOLHA.xlsx --gravar --lancar=2026-11
 *                                                                  também lança os valores daquele mês (para conferir)
 *
 * Pode rodar de novo sem duplicar: quem já existe (mesmo nome) é mantido; só completa dados bancários vazios.
 * ATENÇÃO: --lancar duplica os lançamentos se rodar duas vezes para o mesmo mês.
 * Também dá para importar pela tela: Dados e LGPD → Importar folha (administrador).
 */
if (PHP_SAPI !== 'cli') {
    exit('Somente pela linha de comando.');
}
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/importar_folha.php';

$arquivo = $argv[1] ?? '';
$gravar = in_array('--gravar', $argv, true);
$mes = null;
foreach ($argv as $a) {
    if (preg_match('/^--lancar=(\d{4}-(0[1-9]|1[0-2]))$/', $a, $m)) {
        $mes = $m[1];
    }
}
if (!is_file($arquivo)) {
    exit("Uso: php database/importar-folha.php FOLHA.xlsx [--gravar] [--lancar=AAAA-MM]\n");
}
exigir_chave_configurada();
garantir_banco();
$admin = (int) q("SELECT id FROM usuarios WHERE perfil = 'admin' AND ativo = 1 ORDER BY id LIMIT 1")->fetchColumn();
if ($gravar && !$admin) {
    exit("Crie o primeiro usuário administrador antes de importar.\n");
}
if ($gravar && $mes && (int) q('SELECT COUNT(*) FROM auditoria WHERE entidade = ? AND descricao LIKE ?', ['folha', "%lançamentos de $mes%"])->fetchColumn()
    && !in_array('--de-novo', $argv, true)) {
    exit("Os lançamentos de $mes já foram importados antes. Para lançar de novo (vai duplicar), acrescente --de-novo.\n");
}

$folha = interpretar_folha(ler_xlsx($arquivo));
$rel = importar_folha($folha, $gravar, $mes, $admin, $mes ? "lançamentos de $mes" : '');
echo relatorio_importacao_texto($folha, $rel, $gravar, $mes);
