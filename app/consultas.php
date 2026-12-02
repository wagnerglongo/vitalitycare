<?php
declare(strict_types=1);

/** Colunas comuns a todas as listas de plantões. */
const SQL_PLANTOES = 'SELECT pl.*, pa.nome AS paciente, co.nome AS colaborador, co.banco AS colab_banco,
        cr.nome AS criado_nome, ad.nome AS adiantado_nome
    FROM plantoes pl
    JOIN pacientes pa ON pa.id = pl.paciente_id
    JOIN colaboradores co ON co.id = pl.colaborador_id
    LEFT JOIN usuarios cr ON cr.id = pl.criado_por
    LEFT JOIN usuarios ad ON ad.id = pl.adiantado_por';

/** Lê os filtros da tela de lançamentos (padrão = mês atual). Quem só lança vê apenas o que ele lançou. */
function filtros_plantoes(): array
{
    $de = data_valida($_GET['de'] ?? null) ? $_GET['de'] : date('Y-m-01');
    $ate = data_valida($_GET['ate'] ?? null) ? $_GET['ate'] : date('Y-m-t');
    return [
        'de' => $de,
        'ate' => $ate,
        'paciente' => (int) ($_GET['paciente'] ?? 0),
        'colaborador' => (int) ($_GET['colaborador'] ?? 0),
        'categoria' => (int) ($_GET['categoria'] ?? 0),
        'setor' => setor_filtro(),
        'status' => in_array($_GET['status'] ?? '', ['pago', 'pendente', 'ressarcir'], true) ? $_GET['status'] : '',
        'criado_por' => pode('ver_tudo') ? 0 : (int) usuario()['id'],
    ];
}

function buscar_plantoes(array $f): array
{
    $sql = SQL_PLANTOES . ' WHERE pl.data BETWEEN ? AND ?';
    $par = [$f['de'], $f['ate']];
    foreach (['paciente' => 'pl.paciente_id', 'colaborador' => 'pl.colaborador_id', 'categoria' => 'pl.categoria_id', 'criado_por' => 'pl.criado_por'] as $k => $col) {
        if (!empty($f[$k])) {
            $sql .= " AND $col = ?";
            $par[] = $f[$k];
        }
    }
    if (!empty($f['setor']) && empty($f['categoria'])) {
        $sql .= ' AND pl.categoria_id IN (' . ids_categorias_setor($f['setor']) . ')';
    }
    if ($f['status'] === 'pago') {
        $sql .= ' AND pl.pago = 1';
    } elseif ($f['status'] === 'pendente') {
        $sql .= ' AND pl.pago = 0';
    } elseif ($f['status'] === 'ressarcir') {
        $sql .= ' AND pl.adiantado_por IS NOT NULL AND pl.ressarcido = 0';
    }
    return q($sql . ' ORDER BY pl.data DESC, pl.id DESC', $par)->fetchAll();
}

/** Plantões de um mês agrupados por paciente, no formato da planilha de controle. */
function controle_do_mes(string $ini, string $fim): array
{
    $blocos = [];
    foreach (q('SELECT id, nome, valor_plantao, valor_noturno, valor_meio_diurno, valor_meio_noturno, horas_padrao FROM pacientes WHERE ativo = 1 AND categoria_id IN (' . ids_categorias_plantao() . ') ORDER BY nome')->fetchAll() as $pa) {
        $blocos[$pa['id']] = $pa + ['linhas' => [], 'total' => 0.0];
    }
    $cats = ids_categorias_plantao();
    foreach (q(SQL_PLANTOES . " WHERE pl.categoria_id IN ($cats) AND pl.data BETWEEN ? AND ? ORDER BY co.nome, pl.id", [$ini, $fim])->fetchAll() as $l) {
        $pid = $l['paciente_id'];
        if (!isset($blocos[$pid])) { // paciente inativo com plantões no mês
            $pa = q('SELECT id, nome, valor_plantao, valor_noturno, valor_meio_diurno, valor_meio_noturno, horas_padrao FROM pacientes WHERE id = ?', [$pid])->fetch();
            $blocos[$pid] = $pa + ['linhas' => [], 'total' => 0.0];
        }
        $blocos[$pid]['linhas'][] = $l;
        $blocos[$pid]['total'] += (float) $l['valor'];
    }
    return array_values($blocos);
}

function nome_aba_mes(int $ano, int $mes): string
{
    return sprintf('01 A %02d %s', (int) date('t', mktime(0, 0, 0, $mes, 1, $ano)), mb_strtoupper(MESES[$mes]));
}

/** O valor deste plantão é diferente do valor padrão do paciente na data do lançamento? */
function fora_do_padrao(array $l): bool
{
    return (float) $l['valor_padrao'] > 0 && abs((float) $l['valor'] - (float) $l['valor_padrao']) > 0.004;
}

/** Situação do pagamento: [classe do selo, texto]. */
function situacao(array $l): array
{
    if (!$l['pago']) {
        return ['pendente', 'Pendente'];
    }
    if ($l['adiantado_por']) {
        $quem = explode(' ', (string) ($l['adiantado_nome'] ?? 'usuário'))[0];
        return $l['ressarcido'] ? ['pago', "Pago por $quem · ressarcido"] : ['adiantado', "Pago por $quem · ressarcir"];
    }
    return ['pago', 'Pago'];
}

/** Quem pode editar este plantão: perfis que veem tudo, ou quem lançou enquanto não foi pago pela empresa nem ressarcido. */
function pode_editar_plantao(array $l): bool
{
    if (pode('ver_tudo')) {
        return true;
    }
    $eu = (int) usuario()['id'];
    return (int) $l['criado_por'] === $eu && !$l['ressarcido'] && (!$l['pago'] || (int) $l['adiantado_por'] === $eu);
}

function descrever_plantao(array $l): string
{
    if (lancamento_convenio($l)) {
        return sprintf('%s · %s · %s · %s · %d = %s (profissional %s)', rotulo_convenio($l), $l['paciente'] ?? '', $l['colaborador'] ?? '',
            mes_ref($l['data']), qtd_plantoes($l), dinheiro($l['valor_bruto']), dinheiro($l['valor']));
    }
    return sprintf('%s · %s · %s · %s = %s', $l['paciente'] ?? '', $l['colaborador'] ?? '',
        mes_ref($l['data']), qtd_x_valor($l), dinheiro($l['valor']));
}
