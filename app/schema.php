<?php
declare(strict_types=1);

/**
 * Estrutura do banco (MySQL e SQLite) e migrações automáticas.
 * Versão 1: plantões ligados a usuários (colaborador fazia login).
 * Versão 2: colaboradores em tabela própria (sem login), usuários com perfis,
 *           ressarcimento, turnos de meio plantão, valor padrão guardado no plantão e auditoria.
 * Versão 3: dados bancários e observações criptografados (campos em TEXT) e trava de login.
 * Versão 4: valor padrão do paciente por turno (noturno, meio diurno e meio noturno).
 * Versão 5: horas do plantão (padrão no paciente, ex.: 6h, 12h ou 18h, e exceção no lançamento).
 * Versão 6: tipo de conta do colaborador (corrente ou poupança).
 * Versão 7 (VitalityCare): lançamento por quantidade de plantões x valor unitário, sem data e sem turno.
 * Versão 8 (VitalityCare): categorias (Plantões e convênios como o Bensaude), com período de fechamento,
 *           repasse ao profissional (ex.: 2/3) e valor da avaliação; lançamento de convênio guarda o
 *           valor bruto do analítico (valor_bruto) e o valor do profissional (valor).
 */
// Versão 9 (VitalityCare): valor fixo por aula na categoria (TotalPass), tabela de valores por categoria
//           (pacotes e sessões avulsas) e os fechamentos Fisio particular, Pilates particular e Pilates TotalPass.
// Versão 10 (VitalityCare): setor do usuário (equipe multi / clínica) para separar listas e lançamentos.
// Versão 11 (VitalityCare): setor do paciente (automático, equipe multi, clínica ou os dois); os pacientes
//           que estavam na clínica pela categoria (ex.: Bensaude da folha) passam para a equipe multi.
// Versão 12 (VitalityCare): categoria com "entra na folha N meses depois" (o Bensaude de 21/09 a 20/10 é pago depois).
// Versão 13 (VitalityCare, confirmado em 04/12/2026): a folha leva o nome do mês em que é paga. Convênios de mês
//           fechado (1 a 30/31) entram na folha do mês seguinte; o Bensaude (21 a 20) entra 2 meses depois.
const VERSAO_BANCO = 13;

function tabela_tem_coluna(string $tabela, string $coluna): bool
{
    try {
        db()->query("SELECT $coluna FROM $tabela LIMIT 1");
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

function versao_banco(): int
{
    try {
        return (int) db()->query("SELECT valor FROM sistema WHERE chave = 'versao'")->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

/** Cria ou atualiza o banco. Chamado em toda requisição; só trabalha quando a versão muda. */
function garantir_banco(): void
{
    $versaoAntes = versao_banco();
    if ($versaoAntes >= VERSAO_BANCO) {
        return;
    }
    $daVersao1 = tabela_tem_coluna('plantoes', 'usuario_id');
    if ($daVersao1) {
        db()->exec('ALTER TABLE plantoes RENAME TO plantoes_v1');
    }
    criar_tabelas();
    if ($daVersao1) {
        migrar_da_versao_1();
    }
    if ($versaoAntes > 0 && $versaoAntes < 3) {
        migrar_para_versao_3();
    }
    if ($versaoAntes > 0 && $versaoAntes < 4) {
        migrar_para_versao_4();
    }
    if ($versaoAntes > 0 && $versaoAntes < 5) {
        adicionar_coluna_se_faltar('plantoes', 'horas', 'TINYINT NULL');
        adicionar_coluna_se_faltar('pacientes', 'horas_padrao', 'TINYINT NULL');
    }
    if ($versaoAntes > 0 && $versaoAntes < 6) {
        adicionar_coluna_se_faltar('colaboradores', 'tipo_conta', 'VARCHAR(10) NULL');
    }
    if ($versaoAntes > 0 && $versaoAntes < 7) {
        adicionar_coluna_se_faltar('plantoes', 'quantidade', 'INT NOT NULL DEFAULT 1');
        adicionar_coluna_se_faltar('plantoes', 'valor_unitario', 'DECIMAL(10,2) NULL');
        db()->exec('UPDATE plantoes SET valor_unitario = valor WHERE valor_unitario IS NULL');
    }
    if ($versaoAntes > 0 && $versaoAntes < 8) {
        adicionar_coluna_se_faltar('plantoes', 'categoria_id', 'INT NOT NULL DEFAULT 1');
        adicionar_coluna_se_faltar('plantoes', 'valor_bruto', 'DECIMAL(10,2) NULL');
        adicionar_coluna_se_faltar('pacientes', 'categoria_id', 'INT NOT NULL DEFAULT 1');
    }
    if ($versaoAntes > 0 && $versaoAntes < 10) {
        adicionar_coluna_se_faltar('usuarios', 'setor', 'VARCHAR(10) NULL');
    }
    if ($versaoAntes > 0 && $versaoAntes < 9) {
        adicionar_coluna_se_faltar('categorias', 'valor_aula', 'DECIMAL(10,2) NULL');
    }
    semear_categorias();
    if ($versaoAntes < 9) {
        semear_clinica();
    }
    if ($versaoAntes > 0 && $versaoAntes < 12) {
        adicionar_coluna_se_faltar('categorias', 'folha_meses', 'TINYINT NOT NULL DEFAULT 0');
    }
    if ($versaoAntes < 13) {
        db()->exec("UPDATE categorias SET folha_meses = 1 WHERE tipo = 'convenio' AND folha_meses = 0");
        db()->exec("UPDATE categorias SET folha_meses = 2 WHERE tipo = 'convenio' AND LOWER(nome) LIKE 'bensa%de%'");
    }
    if ($versaoAntes > 0 && $versaoAntes < 11) {
        adicionar_coluna_se_faltar('pacientes', 'setor', 'VARCHAR(10) NULL');
        // pedido da VitalityCare (04/12/2026): todos os pacientes que estavam na clínica vão para a equipe multi
        $n = db()->exec("UPDATE pacientes SET setor = 'plantao' WHERE (setor IS NULL OR setor = '')
            AND categoria_id IN (SELECT id FROM categorias WHERE tipo = 'convenio')");
        if ($n) {
            q('INSERT INTO auditoria (usuario_id, acao, entidade, entidade_id, descricao, ip, criado_em) VALUES (NULL,?,?,NULL,?,NULL,?)',
                ['editou', 'paciente', "Atualização do sistema: $n paciente(s) da clínica passaram para a equipe multi", date('Y-m-d H:i:s')]);
        }
    }
    cifrar_campos_existentes();
    foreach ([
        'CREATE INDEX idx_plt_data ON plantoes (data)',
        'CREATE INDEX idx_plt_colab ON plantoes (colaborador_id)',
        'CREATE INDEX idx_plt_criado ON plantoes (criado_por)',
        'CREATE INDEX idx_plt_cat ON plantoes (categoria_id, data)',
        'CREATE INDEX idx_aud_data ON auditoria (criado_em)',
        'CREATE INDEX idx_tent_ip ON tentativas_login (ip, criado_em)',
        'CREATE INDEX idx_tent_email ON tentativas_login (email, criado_em)',
    ] as $sql) {
        try {
            db()->exec($sql);
        } catch (PDOException $e) {
            // índice já existe
        }
    }
    q('DELETE FROM sistema WHERE chave = ?', ['versao']);
    q('INSERT INTO sistema (chave, valor) VALUES (?, ?)', ['versao', (string) VERSAO_BANCO]);
}

function criar_tabelas(): void
{
    $mysql = cfg('db')['driver'] !== 'sqlite';
    $id = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $ref = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $fim = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    db()->exec("CREATE TABLE IF NOT EXISTS sistema (chave VARCHAR(40) NOT NULL PRIMARY KEY, valor VARCHAR(255) NULL)$fim");
    db()->exec("CREATE TABLE IF NOT EXISTS usuarios (
        id $id,
        nome VARCHAR(120) NOT NULL,
        email VARCHAR(160) NOT NULL UNIQUE,
        senha_hash VARCHAR(255) NOT NULL,
        perfil VARCHAR(20) NOT NULL DEFAULT 'lancador',
        setor VARCHAR(10) NULL,
        ativo TINYINT NOT NULL DEFAULT 1,
        banco VARCHAR(80) NULL,
        agencia TEXT NULL,
        conta TEXT NULL,
        pix TEXT NULL,
        criado_em DATETIME NOT NULL
    )$fim");
    db()->exec("CREATE TABLE IF NOT EXISTS colaboradores (
        id $id,
        nome VARCHAR(120) NOT NULL,
        pix TEXT NULL,
        banco VARCHAR(80) NULL,
        agencia TEXT NULL,
        conta TEXT NULL,
        tipo_conta VARCHAR(10) NULL,
        observacao TEXT NULL,
        ativo TINYINT NOT NULL DEFAULT 1,
        criado_em DATETIME NOT NULL
    )$fim");
    db()->exec("CREATE TABLE IF NOT EXISTS categorias (
        id $id,
        nome VARCHAR(60) NOT NULL,
        tipo VARCHAR(10) NOT NULL DEFAULT 'plantao',
        dia_fechamento TINYINT NULL,
        repasse_partes TINYINT NOT NULL DEFAULT 1,
        repasse_de TINYINT NOT NULL DEFAULT 1,
        valor_avaliacao DECIMAL(10,2) NULL,
        valor_aula DECIMAL(10,2) NULL,
        folha_meses TINYINT NOT NULL DEFAULT 0,
        ativo TINYINT NOT NULL DEFAULT 1,
        criado_em DATETIME NOT NULL
    )$fim");
    db()->exec("CREATE TABLE IF NOT EXISTS tabela_valores (
        id $id,
        categoria_id INT NOT NULL,
        nome VARCHAR(80) NOT NULL,
        valor DECIMAL(10,2) NOT NULL,
        por_sessao TINYINT NOT NULL DEFAULT 0,
        ordem INT NOT NULL DEFAULT 0,
        ativo TINYINT NOT NULL DEFAULT 1
    )$fim");
    db()->exec("CREATE TABLE IF NOT EXISTS pacientes (
        id $id,
        nome VARCHAR(120) NOT NULL,
        categoria_id INT NOT NULL DEFAULT 1,
        valor_plantao DECIMAL(10,2) NOT NULL DEFAULT 0,
        valor_noturno DECIMAL(10,2) NULL,
        valor_meio_diurno DECIMAL(10,2) NULL,
        valor_meio_noturno DECIMAL(10,2) NULL,
        horas_padrao TINYINT NULL,
        setor VARCHAR(10) NULL,
        observacao TEXT NULL,
        ativo TINYINT NOT NULL DEFAULT 1,
        criado_em DATETIME NOT NULL
    )$fim");
    db()->exec("CREATE TABLE IF NOT EXISTS plantoes (
        id $id,
        paciente_id $ref NOT NULL,
        colaborador_id $ref NOT NULL,
        categoria_id INT NOT NULL DEFAULT 1,
        data DATE NOT NULL,
        turno VARCHAR(2) NOT NULL,
        horas TINYINT NULL,
        quantidade INT NOT NULL DEFAULT 1,
        valor_unitario DECIMAL(10,2) NULL,
        valor_bruto DECIMAL(10,2) NULL,
        valor DECIMAL(10,2) NOT NULL,
        valor_padrao DECIMAL(10,2) NOT NULL DEFAULT 0,
        observacao TEXT NULL,
        pago TINYINT NOT NULL DEFAULT 0,
        pago_em DATETIME NULL,
        pago_por $ref NULL,
        adiantado_por $ref NULL,
        ressarcido TINYINT NOT NULL DEFAULT 0,
        ressarcido_em DATETIME NULL,
        ressarcido_por $ref NULL,
        criado_por $ref NOT NULL,
        criado_em DATETIME NOT NULL,
        editado_por $ref NULL,
        editado_em DATETIME NULL
    )$fim");
    db()->exec("CREATE TABLE IF NOT EXISTS tentativas_login (
        id $id,
        ip VARCHAR(45) NOT NULL,
        email VARCHAR(160) NULL,
        criado_em DATETIME NOT NULL
    )$fim");
    db()->exec("CREATE TABLE IF NOT EXISTS auditoria (
        id $id,
        usuario_id $ref NULL,
        acao VARCHAR(30) NOT NULL,
        entidade VARCHAR(30) NOT NULL,
        entidade_id $ref NULL,
        descricao TEXT NULL,
        ip VARCHAR(45) NULL,
        criado_em DATETIME NOT NULL
    )$fim");
}

/**
 * Versão 1 -> 2: quem era "colaborador" com login vira cadastro de colaborador (sem login),
 * os plantões passam a apontar para esse cadastro e o login antigo é desativado.
 */
function migrar_da_versao_1(): void
{
    db()->exec("INSERT INTO colaboradores (id, nome, pix, banco, agencia, conta, ativo, criado_em)
        SELECT id, nome, pix, banco, agencia, conta, ativo, criado_em FROM usuarios
        WHERE perfil = 'colaborador' OR id IN (SELECT usuario_id FROM plantoes_v1)");
    db()->exec('INSERT INTO plantoes (id, paciente_id, colaborador_id, data, turno, valor, valor_padrao, observacao, pago, pago_em, criado_por, criado_em)
        SELECT p.id, p.paciente_id, p.usuario_id, p.data, p.turno, p.valor, pa.valor_plantao, p.observacao, p.pago, p.pago_em, p.criado_por, p.criado_em
        FROM plantoes_v1 p JOIN pacientes pa ON pa.id = p.paciente_id');
    db()->exec('DROP TABLE plantoes_v1');
    db()->exec("UPDATE usuarios SET ativo = 0, perfil = 'lancador' WHERE perfil = 'colaborador'");
    q('INSERT INTO auditoria (usuario_id, acao, entidade, entidade_id, descricao, ip, criado_em) VALUES (NULL, ?, ?, NULL, ?, ?, ?)', [
        'atualizou', 'sistema',
        'Atualização do sistema: colaboradores passaram a ser cadastros sem login; logins antigos de colaboradores foram desativados.',
        'sistema', date('Y-m-d H:i:s'),
    ]);
}

/** Versão 2 -> 3: campos sensíveis passam a TEXT (cabem os dados criptografados). */
function migrar_para_versao_3(): void
{
    if (cfg('db')['driver'] === 'sqlite') {
        return; // o SQLite não limita o tamanho das colunas
    }
    foreach (CAMPOS_CIFRADOS as $tabela => $colunas) {
        foreach ($colunas as $col) {
            db()->exec("ALTER TABLE $tabela MODIFY $col TEXT NULL");
        }
    }
}

/** Versão 3 -> 4: valores padrão do paciente por turno (vazio = regra antiga). */
function migrar_para_versao_4(): void
{
    $existentes = array_map('strtolower', array_column(
        cfg('db')['driver'] === 'sqlite'
            ? db()->query('PRAGMA table_info(pacientes)')->fetchAll()
            : db()->query('SHOW COLUMNS FROM pacientes')->fetchAll(),
        cfg('db')['driver'] === 'sqlite' ? 'name' : 'Field'
    ));
    foreach (['valor_noturno', 'valor_meio_diurno', 'valor_meio_noturno'] as $col) {
        if (!in_array($col, $existentes, true)) {
            db()->exec("ALTER TABLE pacientes ADD COLUMN $col DECIMAL(10,2) NULL");
        }
    }
}

function adicionar_coluna_se_faltar(string $tabela, string $coluna, string $definicao): void
{
    $sqlite = cfg('db')['driver'] === 'sqlite';
    $cols = $sqlite ? db()->query("PRAGMA table_info($tabela)")->fetchAll() : db()->query("SHOW COLUMNS FROM $tabela")->fetchAll();
    if (!in_array($coluna, array_map('strtolower', array_column($cols, $sqlite ? 'name' : 'Field')), true)) {
        db()->exec("ALTER TABLE $tabela ADD COLUMN $coluna $definicao");
    }
}

/**
 * Categorias iniciais: 1 = Plantões (como sempre funcionou) e 2 = Bensaude
 * (fechamento do dia 21 ao dia 20, fisioterapeuta recebe 2 de 3 partes, avaliação R$ 47,62).
 */
function semear_categorias(): void
{
    if ((int) db()->query('SELECT COUNT(*) FROM categorias')->fetchColumn() > 0) {
        return;
    }
    $agora = date('Y-m-d H:i:s');
    $ins = 'INSERT INTO categorias (id, nome, tipo, dia_fechamento, repasse_partes, repasse_de, valor_avaliacao, ativo, criado_em) VALUES (?,?,?,?,?,?,?,1,?)';
    q($ins, [1, 'Plantões', 'plantao', null, 1, 1, null, $agora]);
    q($ins, [2, 'Bensaude', 'convenio', 20, 2, 3, 47.62, $agora]);
}

/**
 * Fechamentos da clínica (v9), com a tabela de valores passada pela VitalityCare em 01/12/2026.
 * Só cria o que ainda não existe (pelo nome). Os valores podem ser mudados em Categorias.
 */
function semear_clinica(): void
{
    $agora = date('Y-m-d H:i:s');
    $existe = fn(string $nome) => q('SELECT id FROM categorias WHERE nome = ?', [$nome])->fetchColumn();
    $criar = function (string $nome, int $partes, int $de, ?float $aval, ?float $aula) use ($agora, $existe): int {
        if ($id = $existe($nome)) {
            return 0;
        }
        q('INSERT INTO categorias (nome, tipo, dia_fechamento, repasse_partes, repasse_de, valor_avaliacao, valor_aula, ativo, criado_em) VALUES (?,?,NULL,?,?,?,?,1,?)',
            [$nome, 'convenio', $partes, $de, $aval, $aula, $agora]);
        return (int) db()->lastInsertId();
    };
    $itens = function (int $cat, array $lista): void {
        foreach ($lista as $i => [$nome, $valor, $porSessao]) {
            q('INSERT INTO tabela_valores (categoria_id, nome, valor, por_sessao, ordem, ativo) VALUES (?,?,?,?,?,1)', [$cat, $nome, $valor, $porSessao, $i]);
        }
    };
    if ($id = $criar('Fisio particular', 2, 3, 55.00, null)) {
        $itens($id, [
            ['Ortopedia · sessão individual', 50, 1], ['Ortopedia · pacote 1x/semana', 175, 0], ['Ortopedia · pacote 2x/semana', 350, 0], ['Ortopedia · pacote 3x/semana', 550, 0],
            ['Preventiva · sessão individual', 50, 1], ['Preventiva · pacote 1x/semana', 175, 0], ['Preventiva · pacote 2x/semana', 350, 0], ['Preventiva · pacote 3x/semana', 550, 0],
            ['Neuro · sessão individual', 70, 1], ['Neuro · pacote 2x/semana', 550, 0], ['Neuro · pacote 3x/semana', 650, 0],
            ['Drenagem · sessão individual', 100, 1], ['Liberação · sessão individual', 200, 1],
        ]);
    }
    if ($id = $criar('Pilates particular', 1, 2, null, null)) {
        $itens($id, [['Pilates 1x/semana', 230, 0], ['Pilates 2x/semana', 300, 0], ['Pilates 3x/semana', 370, 0], ['Pilates 4x/semana', 500, 0]]);
    }
    $criar('Pilates TotalPass', 1, 2, null, 26.17);
}
