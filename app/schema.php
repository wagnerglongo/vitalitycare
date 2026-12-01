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
const VERSAO_BANCO = 8;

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
    semear_categorias();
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
        ativo TINYINT NOT NULL DEFAULT 1,
        criado_em DATETIME NOT NULL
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
