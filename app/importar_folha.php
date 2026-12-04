<?php
/**
 * Importação da "Folha Equipe Multi" (planilha .xlsx da VitalityCare).
 *
 * Formato esperado: uma aba por convênio (SAUDE CAIXA, BENSAUDE, UNIMED...). Em cada aba, blocos:
 *   "PACIENTE: NOME DO PACIENTE      CONVÊNIO - CIDADE  SERVIÇO"
 *   cabeçalho: COLABORADOR | CPF | BANCO | AGÊNCIA | CONTA | PIX | VALOR UNIT. | QTDE | VALOR TOTAL | OBS
 *   uma linha por colaborador, "NOME (FISIO)" etc.
 *
 * Cria/atualiza: categorias (uma por aba), pacientes (com a categoria e o serviço na observação),
 * colaboradores (banco, agência, conta, tipo de conta, Pix e especialidade). Opcionalmente lança o mês
 * (quantidade x valor unitário) para conferir com a folha. O CPF não é importado.
 * Leitura do .xlsx sem bibliotecas externas (ZipArchive + XML).
 */

/** Lê um .xlsx: ['Nome da aba' => [[col0, col1, ...], ...]] com os valores já calculados. */
function ler_xlsx(string $arquivo): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('A extensão zip do PHP não está ativa (necessária para ler .xlsx).');
    }
    $zip = new ZipArchive();
    if ($zip->open($arquivo) !== true) {
        throw new RuntimeException('Não consegui abrir o arquivo. Ele é um .xlsx?');
    }
    $xml = function (string $nome) use ($zip): ?SimpleXMLElement {
        $c = $zip->getFromName($nome);
        return $c === false ? null : simplexml_load_string($c, 'SimpleXMLElement', LIBXML_NONET);
    };
    $textos = [];
    if ($ss = $xml('xl/sharedStrings.xml')) {
        foreach ($ss->si as $si) {
            $t = isset($si->t) ? (string) $si->t : '';
            foreach ($si->r as $r) {
                $t .= (string) $r->t;
            }
            $textos[] = $t;
        }
    }
    $rels = [];
    foreach ($xml('xl/_rels/workbook.xml.rels')?->Relationship ?? [] as $r) {
        $rels[(string) $r['Id']] = ltrim(preg_replace('#^/?xl/#', '', (string) $r['Target']), '/');
    }
    $abas = [];
    $wb = $xml('xl/workbook.xml');
    foreach ($wb->sheets->sheet as $s) {
        $rid = (string) $s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $folha = $xml('xl/' . ($rels[$rid] ?? ''));
        if (!$folha) {
            continue;
        }
        $linhas = [];
        foreach ($folha->sheetData->row as $row) {
            $l = [];
            foreach ($row->c as $c) {
                $col = 0;
                foreach (str_split(preg_replace('/\d+/', '', (string) $c['r'])) as $letra) {
                    $col = $col * 26 + ord($letra) - 64;
                }
                $tipo = (string) $c['t'];
                $v = match ($tipo) {
                    's' => $textos[(int) $c->v] ?? '',
                    'inlineStr' => (string) $c->is->t,
                    'e' => null,
                    'b' => (bool) (int) $c->v,
                    'str' => (string) $c->v,
                    default => isset($c->v) ? (float) $c->v : null,
                };
                $l[$col - 1] = is_string($v) && trim($v) === '' ? null : $v;
            }
            if (array_filter($l, fn($x) => $x !== null)) {
                $max = max(array_keys($l));
                $linhas[] = array_replace(array_fill(0, $max + 1, null), $l);
            }
        }
        $abas[(string) $s['name']] = $linhas;
    }
    $zip->close();
    return $abas;
}

/** Comparação de nomes sem acento, caixa ou espaços extras. */
function chave_nome(string $s): string
{
    $s = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $s)));
    return strtr($s, ['Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ã' => 'A', 'É' => 'E', 'Ê' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ç' => 'C']);
}

/** "VANESSA CRISTINA DA SILVA" → "Vanessa Cristina da Silva" */
function nome_proprio(string $s): string
{
    $s = mb_convert_case(mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s))), MB_CASE_TITLE);
    return preg_replace_callback('/(?<=\s)(Da|De|Do|Das|Dos|E)(?=\s)/u', fn($m) => mb_strtolower($m[1]), $s);
}

/** Nome da categoria a partir da aba: "UNIMED MARILIA" → "Unimed Marília". */
function nome_categoria_aba(string $aba): string
{
    $n = nome_proprio(str_replace('-', ' - ', $aba));
    $n = preg_replace('/\s+-\s+/', ' - ', $n);
    $n = strtr($n, ['Saude' => 'Saúde', 'Marilia' => 'Marília', 'Centro - Oeste' => 'Centro-Oeste', ' - Id' => ' - ID', ' - Ad' => ' - AD']);
    return $n;
}

function texto_celula($v): string
{
    if ($v === null) {
        return '';
    }
    if (is_float($v)) {
        return floor($v) == $v ? (string) (int) $v : (string) $v;
    }
    return trim(preg_replace('/\s+/u', ' ', (string) $v));
}

function numero_celula($v): ?float
{
    if ($v === null || $v === '') {
        return null;
    }
    if (is_float($v) || is_int($v)) {
        return (float) $v;
    }
    $t = preg_replace('/[^\d,.\-]/', '', (string) $v);
    if ($t === '') {
        return null;
    }
    return para_valor($t);
}

/** "FISIO" → "Fisioterapia"; o que não for conhecido fica como está (ex.: "Mãe Paciente"). */
function especialidade(string $e): string
{
    $k = chave_nome(str_replace('.', '', $e));
    return match (true) {
        $k === '' => '',
        str_starts_with($k, 'FISIO') => $k === 'FISIO' ? 'Fisioterapia' : 'Fisioterapia (' . nome_proprio(substr($k, 6)) . ')',
        str_starts_with($k, 'FONO') => 'Fonoaudiologia',
        str_starts_with($k, 'NUTRI') => 'Nutrição',
        str_starts_with($k, 'MEDIC') => 'Médico',
        str_starts_with($k, 'TEC ENF') || str_starts_with($k, 'TECNICO') => 'Técnico de enfermagem',
        str_starts_with($k, 'ENF') => 'Enfermagem',
        $k === 'TO' => 'Terapia ocupacional',
        str_starts_with($k, 'PSICO') => 'Psicologia',
        default => nome_proprio($e),
    };
}

/** Banco com nome padronizado (as variações da planilha viram um só para o resumo "a pagar por banco"). */
function normalizar_banco(string $b): ?string
{
    $k = chave_nome($b);
    if ($k === '' || $k === 'NONE' || $k === '-') {
        return null;
    }
    return match (true) {
        str_contains($k, 'NEXT') => 'Next (Bradesco)',
        $k === 'BRASIL' || str_contains($k, 'BANCO DO BRASIL') || $k === 'BB' => 'Banco do Brasil',
        str_contains($k, 'CAIXA') || $k === 'CEF' => 'Caixa',
        str_contains($k, 'C6') => 'C6 Bank',
        str_starts_with($k, 'SICRED') => 'Sicredi',
        str_contains($k, 'ITAU') => 'Itaú',
        str_contains($k, 'MERCADO PAGO') => 'Mercado Pago',
        str_contains($k, 'PAGSEGURO') || str_contains($k, 'PAGBANK') => 'PagBank',
        $k === 'PICPAY' => 'PicPay',
        default => nome_proprio($b),
    };
}

/** "C/C 00107980" → ['00107980', 'corrente']; "C/Poupança 6060-3" → ['6060-3', 'poupanca']. */
function separar_conta(string $c): array
{
    $tipo = null;
    if (preg_match('/poup|\bc\s*\/\s*p\b|\bcp\b/iu', $c)) {
        $tipo = 'poupanca';
    } elseif (preg_match('/\bc\s*\/\s*c\b|\bcc\b|corrente/iu', $c)) {
        $tipo = 'corrente';
    }
    $num = trim(preg_replace('/^\s*(conta\s+)?(c\s*\/\s*c|c\s*\/\s*poupan[çc]a|poupan[çc]a|c\s*\/\s*p|cc|cp|corrente)\s*[:.\-]?\s*/iu', '', $c));
    return [$num, $tipo];
}

/**
 * Interpreta as abas da folha.
 * Retorna ['abas' => [nomeAba => ['categoria' => nome, 'pacientes' => [[nome, servico, linhas => [...]]]]], 'avisos' => [...]]
 */
function interpretar_folha(array $abas): array
{
    $saida = ['abas' => [], 'avisos' => []];
    foreach ($abas as $aba => $linhas) {
        $pacientes = [];
        $atual = null;
        foreach ($linhas as $i => $r) {
            $a = is_string($r[0] ?? null) ? trim($r[0]) : '';
            if (preg_match('/^PACIENTE\s*:?\s*(.+)$/isu', $a, $m)) {
                $partes = preg_split('/\s{2,}/u', trim($m[1]), 2);
                $pacientes[] = ['nome' => nome_proprio($partes[0]), 'servico' => texto_celula($partes[1] ?? ''), 'linhas' => []];
                $atual = array_key_last($pacientes);
                continue;
            }
            if ($atual === null || $a === '' || chave_nome($a) === 'COLABORADOR' || str_starts_with(chave_nome($a), 'VALOR TOTAL')) {
                continue;
            }
            $unit = numero_celula($r[6] ?? null);
            $qtd = numero_celula($r[7] ?? null);
            $total = numero_celula($r[8] ?? null);
            if ($unit === null && $qtd === null && $total === null) {
                $saida['avisos'][] = "$aba, linha " . ($i + 1) . ": \"$a\" sem valor nem quantidade (ignorada).";
                continue;
            }
            $esp = preg_match('/\(([^)]*)\)/u', $a, $m) ? trim($m[1]) : '';
            [$conta, $tipoConta] = separar_conta(texto_celula($r[4] ?? null));
            $obs = trim(implode(' ', array_filter([texto_celula($r[9] ?? null), texto_celula($r[10] ?? null), texto_celula($r[11] ?? null)])));
            $pacientes[$atual]['linhas'][] = [
                'nome' => nome_proprio(trim(preg_replace('/\([^)]*\)/u', '', $a), " -\t")),
                'especialidade' => especialidade($esp),
                'banco' => normalizar_banco(texto_celula($r[2] ?? null)),
                'agencia' => texto_celula($r[3] ?? null),
                'conta' => $conta,
                'tipo_conta' => $tipoConta,
                'pix' => texto_celula($r[5] ?? null),
                'unit' => $unit,
                'qtd' => $qtd,
                'total' => $total,
                'obs' => $obs,
                'linha' => $i + 1,
            ];
        }
        if ($pacientes) {
            $saida['abas'][$aba] = ['categoria' => nome_categoria_aba($aba), 'pacientes' => $pacientes];
        }
    }
    return $saida;
}

/**
 * Grava (ou só simula) a importação.
 * $mesLancamentos ('Y-m' ou null): lança cada linha como plantão (quantidade x valor unitário) naquele mês,
 * para conferir com a folha. Abas de convênio com repasse (ex.: Bensaude) não recebem lançamentos.
 * Retorna o relatório (contagens, avisos, totais por aba).
 */
function importar_folha(array $folha, bool $gravar, ?string $mesLancamentos = null, int $usuarioId = 0, string $nota = ''): array
{
    $rel = ['categorias_novas' => [], 'pacientes_novos' => 0, 'pacientes_existentes' => 0, 'colaboradores_novos' => 0,
        'colaboradores_atualizados' => 0, 'colaboradores_existentes' => 0, 'lancamentos' => 0, 'totais' => [], 'avisos' => $folha['avisos']];
    $agora = date('Y-m-d H:i:s');
    if ($gravar) {
        db()->beginTransaction();
    }
    try {
        $catPorNome = [];
        foreach (categorias(true) as $c) {
            $catPorNome[chave_nome($c['nome'])] = (int) $c['id'];
        }
        $pacPorNome = [];
        foreach (q('SELECT id, nome, categoria_id FROM pacientes')->fetchAll() as $p) {
            $pacPorNome[(int) $p['categoria_id'] . '|' . chave_nome($p['nome'])] = (int) $p['id'];
        }
        $colPorNome = [];
        foreach (q('SELECT id, nome, banco, agencia, conta, pix FROM colaboradores')->fetchAll() as $c) {
            $colPorNome[chave_nome($c['nome'])] = $c;
        }
        $vistos = [];
        $simId = -1; // ids de simulação

        foreach ($folha['abas'] as $aba => $dados) {
            $kc = chave_nome($dados['categoria']);
            if (!isset($catPorNome[$kc])) {
                if ($gravar) {
                    q('INSERT INTO categorias (nome, tipo, dia_fechamento, repasse_partes, repasse_de, valor_avaliacao, ativo, criado_em) VALUES (?,?,NULL,1,1,NULL,1,?)', [$dados['categoria'], 'plantao', $agora]);
                    $catPorNome[$kc] = (int) db()->lastInsertId();
                    auditar('criou', 'categoria', $catPorNome[$kc], "Importação da folha: categoria {$dados['categoria']}", $usuarioId ?: null);
                } else {
                    $catPorNome[$kc] = $simId--;
                }
                $rel['categorias_novas'][] = $dados['categoria'];
            }
            $catId = $catPorNome[$kc];
            $cat = $catId > 0 ? categoria($catId) : ['tipo' => 'plantao'];
            $lancarAqui = $mesLancamentos && !eh_convenio($cat);
            if ($mesLancamentos && !$lancarAqui) {
                $rel['avisos'][] = "$aba: não lancei valores porque {$dados['categoria']} é convênio com fechamento próprio (lance pelo analítico).";
            }
            $totalAba = 0.0;

            foreach ($dados['pacientes'] as $p) {
                $kp = $catId . '|' . chave_nome($p['nome']);
                if (isset($pacPorNome[$kp])) {
                    $rel['pacientes_existentes']++;
                } else {
                    if ($gravar) {
                        // a folha é da equipe multi: paciente de convênio da clínica (ex.: Bensaude) entra no setor equipe multi
                        q('INSERT INTO pacientes (nome, categoria_id, setor, valor_plantao, observacao, ativo, criado_em) VALUES (?,?,?,0,?,1,?)',
                            [$p['nome'], $catId, eh_convenio($cat) ? 'plantao' : null, cifrar($p['servico'] ?: null), $agora]);
                        $pacPorNome[$kp] = (int) db()->lastInsertId();
                    } else {
                        $pacPorNome[$kp] = $simId--;
                    }
                    $rel['pacientes_novos']++;
                }
                $pacId = $pacPorNome[$kp];

                foreach ($p['linhas'] as $l) {
                    $kcol = chave_nome($l['nome']);
                    $existe = $colPorNome[$kcol] ?? null;
                    if (!$existe) {
                        if ($gravar) {
                            q('INSERT INTO colaboradores (nome, pix, banco, agencia, conta, tipo_conta, observacao, ativo, criado_em) VALUES (?,?,?,?,?,?,?,1,?)',
                                [$l['nome'], cifrar($l['pix'] ?: null), $l['banco'], cifrar($l['agencia'] ?: null), cifrar($l['conta'] ?: null), $l['tipo_conta'],
                                 cifrar($l['especialidade'] ?: null), $agora]);
                            $id = (int) db()->lastInsertId();
                        } else {
                            $id = $simId--;
                        }
                        $colPorNome[$kcol] = ['id' => $id, 'nome' => $l['nome'], 'banco' => $l['banco'], 'agencia' => $l['agencia'], 'conta' => $l['conta'], 'pix' => $l['pix']];
                        $rel['colaboradores_novos']++;
                    } elseif (!isset($vistos[$kcol])) {
                        // Já cadastrado: só completa o que estiver vazio (não sobrescreve o que foi digitado no sistema)
                        $faltando = [];
                        foreach (['banco', 'agencia', 'conta', 'pix'] as $campo) {
                            if (trim((string) $existe[$campo]) === '' && $l[$campo] !== '' && $l[$campo] !== null) {
                                $faltando[$campo] = $l[$campo];
                            }
                        }
                        if ($faltando && $gravar && $existe['id'] > 0) {
                            $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($faltando)));
                            $vals = array_map(fn($c, $v) => $c === 'banco' ? $v : cifrar($v), array_keys($faltando), $faltando);
                            if (isset($faltando['conta']) && $l['tipo_conta']) {
                                $sets .= ', tipo_conta = ?';
                                $vals[] = $l['tipo_conta'];
                            }
                            q("UPDATE colaboradores SET $sets WHERE id = ?", [...$vals, $existe['id']]);
                        }
                        $rel[$faltando ? 'colaboradores_atualizados' : 'colaboradores_existentes']++;
                        $colPorNome[$kcol] = array_merge($existe, $faltando);
                    }
                    if (isset($vistos[$kcol]) && $l['banco'] && $vistos[$kcol] !== [$l['banco'], $l['conta']] && $vistos[$kcol][0]) {
                        $rel['avisos'][] = "{$l['nome']}: dados bancários diferentes em outra linha ($aba, linha {$l['linha']}). Mantive os primeiros; confira em Colaboradores.";
                    }
                    $vistos[$kcol] ??= [$l['banco'], $l['conta']];

                    $qtd = $l['qtd'] ?? 1.0;
                    $unit = $l['unit'] ?? ($l['total'] !== null && $qtd ? $l['total'] / $qtd : 0.0);
                    $total = round($qtd * $unit, 2);
                    if ($l['total'] !== null && abs($l['total'] - $total) > 0.009) {
                        // Vale o que está na folha (é o que foi pago); avisa para conferir
                        $rel['avisos'][] = "$aba, linha {$l['linha']} ({$l['nome']}): " . texto_celula($qtd) . ' × ' . dinheiro($unit) . ' = ' . dinheiro($total)
                            . ', mas a folha diz ' . dinheiro($l['total']) . '. Usei ' . dinheiro($l['total']) . '.';
                        $total = round($l['total'], 2);
                        $unit = $qtd > 0 ? round($total / $qtd, 2) : $total;
                        if ($qtd > 0 && abs($unit * $qtd - $total) > 0.009) {
                            [$qtd, $unit] = [1.0, $total];
                        }
                    }
                    $totalAba += $total;
                    if ($lancarAqui && $qtd > 0 && $total > 0) {
                        if ($qtd != floor($qtd)) {
                            $rel['avisos'][] = "$aba, linha {$l['linha']} ({$l['nome']}): quantidade $qtd não é inteira; lancei 1 × " . dinheiro($total) . '.';
                            [$qtd, $unit] = [1, $total];
                        }
                        if ($gravar) {
                            q('INSERT INTO plantoes (paciente_id, colaborador_id, categoria_id, data, turno, quantidade, valor_unitario, valor, valor_padrao,
                                observacao, pago, criado_por, criado_em) VALUES (?,?,?,?,?,?,?,?,?,?,0,?,?)',
                                [$pacId, $colPorNome[$kcol]['id'], $catId, date('Y-m-t', strtotime("$mesLancamentos-01")), 'D', (int) $qtd, $unit, $total, $total,
                                 cifrar($l['obs'] ?: null), $usuarioId ?: null, $agora]);
                        }
                        $rel['lancamentos']++;
                    }
                }
            }
            $rel['totais'][$aba] = $totalAba;
        }
        if ($gravar) {
            auditar('importou', 'folha', 0, sprintf('Importou a folha: %d pacientes novos, %d colaboradores novos, %d %s',
                $rel['pacientes_novos'], $rel['colaboradores_novos'], $rel['lancamentos'], $mesLancamentos ? "lançamentos de $mesLancamentos" : 'lançamentos'), $usuarioId ?: null);
            db()->commit();
            categorias(true);
        }
    } catch (Throwable $e) {
        if ($gravar && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    return $rel;
}

/** Relatório em texto (linha de comando). */
function relatorio_importacao_texto(array $folha, array $rel, bool $gravou, ?string $mes): string
{
    $o = $gravou ? "IMPORTAÇÃO GRAVADA\n" : "SIMULAÇÃO (nada foi gravado; use --gravar)\n";
    foreach ($folha['abas'] as $aba => $d) {
        $o .= sprintf("  %-26s → %-24s %3d pacientes  total da folha %s\n", $aba, $d['categoria'], count($d['pacientes']), dinheiro($rel['totais'][$aba] ?? 0));
    }
    $o .= 'Categorias novas: ' . ($rel['categorias_novas'] ? implode(', ', $rel['categorias_novas']) : 'nenhuma') . "\n";
    $o .= "Pacientes: {$rel['pacientes_novos']} novos, {$rel['pacientes_existentes']} já existiam\n";
    $o .= "Colaboradores: {$rel['colaboradores_novos']} novos, {$rel['colaboradores_atualizados']} completados, {$rel['colaboradores_existentes']} já existiam\n";
    if ($mes) {
        $o .= "Lançamentos de $mes: {$rel['lancamentos']}\n";
    }
    if ($rel['avisos']) {
        $o .= "\nConferir (" . count($rel['avisos']) . "):\n  - " . implode("\n  - ", $rel['avisos']) . "\n";
    }
    return $o;
}

/**
 * Importações que lançaram valores e ainda não foram desfeitas, com quantos lançamentos ainda podem ser removidos.
 * Os lançamentos são reconhecidos pelo usuário e horário da importação, sem valor de convênio.
 */
function importacoes_com_lancamentos(): array
{
    $lista = [];
    foreach (q("SELECT * FROM auditoria WHERE entidade = 'folha' AND acao = 'importou' AND descricao LIKE ? ORDER BY id DESC", ['%lançamentos de %'])->fetchAll() as $a) {
        if (!preg_match('/lançamentos de (\d{4}-\d{2})/u', $a['descricao'], $m)) {
            continue;
        }
        if ((int) q("SELECT COUNT(*) FROM auditoria WHERE entidade = 'folha' AND acao = 'desfez' AND entidade_id = ?", [$a['id']])->fetchColumn()) {
            continue;
        }
        [$where, $par] = filtro_lancamentos_importados($a, $m[1]);
        $c = q("SELECT COUNT(*) AS n, COALESCE(SUM(valor), 0) AS total, COALESCE(SUM(CASE WHEN pago = 1 OR editado_em IS NOT NULL THEN 1 ELSE 0 END), 0) AS mexidos
            FROM plantoes WHERE $where", $par)->fetch();
        $lista[] = ['auditoria' => $a, 'mes' => $m[1], 'n' => (int) $c['n'], 'total' => (float) $c['total'], 'mexidos' => (int) $c['mexidos']];
    }
    return $lista;
}

function filtro_lancamentos_importados(array $auditoria, string $mes): array
{
    $fim = $auditoria['criado_em'];
    $ini = date('Y-m-d H:i:s', strtotime($fim) - 900);
    return ['criado_por = ? AND criado_em BETWEEN ? AND ? AND data = ? AND valor_bruto IS NULL',
        [(int) $auditoria['usuario_id'], $ini, $fim, date('Y-m-t', strtotime("$mes-01"))]];
}

/** Remove os lançamentos de uma importação (os já pagos ou editados ficam). Devolve quantos removeu. */
function desfazer_lancamentos_importados(int $auditoriaId): int
{
    $a = q("SELECT * FROM auditoria WHERE id = ? AND entidade = 'folha' AND acao = 'importou'", [$auditoriaId])->fetch();
    if (!$a || !preg_match('/lançamentos de (\d{4}-\d{2})/u', $a['descricao'], $m)) {
        return 0;
    }
    [$where, $par] = filtro_lancamentos_importados($a, $m[1]);
    $n = q("DELETE FROM plantoes WHERE $where AND pago = 0 AND editado_em IS NULL", $par)->rowCount();
    auditar('desfez', 'folha', $auditoriaId, "Removeu $n lançamentos de {$m[1]} que vieram da importação da folha (pacientes e colaboradores mantidos)");
    return $n;
}
