<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$GLOBALS['config'] = require (is_file("$root/config.php") ? "$root/config.php" : "$root/config.example.php");
date_default_timezone_set($GLOBALS['config']['timezone'] ?? 'America/Sao_Paulo');

if (PHP_SAPI !== 'cli') {
    ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 30)); // mantém o login por 30 dias
    session_name('plantoes');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

require __DIR__ . '/seguranca.php';
aplicar_protecoes_http();
verificar_inatividade();

const MESES = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

/** Turnos: código => [nome, ícone, fração do valor do plantão de 12h] */
const TURNOS = [
    'D' => ['Diurno', '☀️', 1.0],
    'N' => ['Noturno', '🌙', 1.0],
    'MD' => ['Meio diurno', '🌤️', 0.5],
    'MN' => ['Meio noturno', '🌘', 0.5],
];

/** Perfis de acesso dos usuários do sistema */
const PERFIS = [
    'admin' => 'Administrador',
    'operador' => 'Operador',
    'lancador' => 'Somente lançamento',
];

/** O que cada perfil (além do administrador, que pode tudo) acessa. "ver_tudo" = ver lançamentos de todos. */
const PERMISSOES = [
    'operador' => ['inicio', 'plantao', 'plantoes', 'controle', 'pagamentos', 'pacientes', 'colaboradores', 'usuarios', 'auditoria', 'conta', 'exportar', 'ver_tudo'],
    'lancador' => ['inicio', 'plantao', 'plantoes', 'controle', 'pacientes', 'colaboradores', 'usuarios', 'auditoria', 'conta', 'exportar'],
];

function cfg(string $k, $default = null)
{
    return $GLOBALS['config'][$k] ?? $default;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $c = cfg('db');
    if ($c['driver'] === 'sqlite') {
        $pdo = new PDO('sqlite:' . $c['sqlite']);
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $pdo = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass']);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [StatementSeguro::class]);
    return $pdo;
}

/** Executa uma consulta preparada e devolve o statement. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

require __DIR__ . '/schema.php';

// ---------- utilidades ----------

function e($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function dinheiro($v): string
{
    return 'R$ ' . number_format((float) $v, 2, ',', '.');
}

/** Converte "1.250,50" ou "1250.5" em float. */
function para_valor(string $s): float
{
    $s = trim(str_replace(['R$', ' '], '', $s));
    if (str_contains($s, ',')) {
        $s = str_replace(',', '.', str_replace('.', '', $s));
    }
    return round((float) $s, 2);
}

/** Quantidade de plantões do lançamento (lançamentos antigos = 1). */
function qtd_plantoes(array $l): int
{
    return max(1, (int) ($l['quantidade'] ?? 1));
}

/** Valor unitário do lançamento (antigos: total / quantidade). */
function valor_unitario(array $l): float
{
    $u = $l['valor_unitario'] ?? null;
    return $u !== null && $u !== '' ? (float) $u : round((float) $l['valor'] / qtd_plantoes($l), 2);
}

/** "3 × R$ 150,00" */
function qtd_x_valor(array $l): string
{
    return qtd_plantoes($l) . ' × ' . dinheiro(valor_unitario($l));
}

/** Mês de referência do lançamento, ex.: "Nov/2026". */
function mes_ref(?string $iso): string
{
    return $iso ? mb_substr(MESES[(int) date('n', strtotime($iso))], 0, 3) . '/' . date('Y', strtotime($iso)) : '';
}

/** Meses que podem ser escolhidos no lançamento: o atual e os 5 anteriores ('Y-m' => 'Novembro/2026'). */
function meses_lancamento(?string $incluir = null): array
{
    $lista = [];
    for ($i = 0; $i < 6; $i++) {
        $t = strtotime(date('Y-m-01') . " -$i months");
        $lista[date('Y-m', $t)] = MESES[(int) date('n', $t)] . '/' . date('Y', $t);
    }
    if ($incluir && !isset($lista[$incluir])) {
        $t = strtotime("$incluir-01");
        $lista[$incluir] = MESES[(int) date('n', $t)] . '/' . date('Y', $t);
    }
    return $lista;
}

function data_br(?string $iso): string
{
    return $iso ? date('d/m/Y', strtotime($iso)) : '';
}

function data_hora_br(?string $iso): string
{
    return $iso ? date('d/m/Y H:i', strtotime($iso)) : '';
}

function turno_nome(string $t): string
{
    return TURNOS[$t][0] ?? $t;
}

/** Duração normal do turno, em horas (plantão inteiro 12h, meio plantão 6h). */
function horas_padrao(string $t): int
{
    return in_array($t, ['MD', 'MN'], true) ? 6 : 12;
}

/** Horas de cobertura por dia do paciente (só informativo: os lançamentos continuam sendo de 12h ou 6h). */
function horas_cobertura(array $pa): int
{
    return (int) ($pa['horas_padrao'] ?? 0) ?: 12;
}

/** Horas efetivas do plantão (plantões antigos sem horas usam a duração normal do turno). */
function horas_plantao(array $l): int
{
    return (int) ($l['horas'] ?? 0) > 0 ? (int) $l['horas'] : horas_padrao((string) $l['turno']);
}

/** " · 18h" quando a duração for diferente da normal do turno (12h ou 6h); vazio quando for a normal. */
function horas_extra(array $l): string
{
    $h = (int) ($l['horas'] ?? 0);
    return $h > 0 && $h !== horas_padrao((string) $l['turno']) ? " · {$h}h" : '';
}

/**
 * Valor padrão do plantão. Os valores do paciente são sempre a base de 12h (meio plantão = 6h).
 * Só quando o lançamento tem outra duração (caso raro) o valor é proporcional às horas.
 */
function valor_padrao_plantao(array $pa, string $t, int $horas): float
{
    $base = valor_padrao_turno($pa, $t);
    $normal = horas_padrao($t);
    return $horas > 0 && $horas !== $normal ? round($base * $horas / $normal, 2) : $base;
}

/** Selo do tipo de conta: poupança em destaque (evita escolher corrente no caixa), corrente discreto. */
function tipo_conta_selo(?string $tipo): string
{
    return match ($tipo) {
        'poupanca' => ' <span class="selo poupanca">POUPANÇA</span>',
        'corrente' => ' <span class="selo corrente">Corrente</span>',
        default => '',
    };
}

function turno_icone(string $t): string
{
    return TURNOS[$t][1] ?? '';
}

/** Coluna do paciente com o valor padrão de cada turno. */
const COLUNA_VALOR_TURNO = ['D' => 'valor_plantao', 'N' => 'valor_noturno', 'MD' => 'valor_meio_diurno', 'MN' => 'valor_meio_noturno'];

/**
 * Valor padrão do paciente para o turno. Turno sem valor cadastrado segue a regra:
 * noturno = diurno; meio diurno = metade do diurno; meio noturno = metade do noturno.
 */
function valor_padrao_turno(array $pa, string $t): float
{
    $proprio = $pa[COLUNA_VALOR_TURNO[$t] ?? 'valor_plantao'] ?? null;
    if ($proprio !== null && $proprio !== '' && (float) $proprio > 0) {
        return round((float) $proprio, 2);
    }
    $diurno = (float) ($pa['valor_plantao'] ?? 0);
    $noturno = (float) ($pa['valor_noturno'] ?? 0) > 0 ? (float) $pa['valor_noturno'] : $diurno;
    return round(match ($t) { 'N' => $noturno, 'MD' => $diurno / 2, 'MN' => $noturno / 2, default => $diurno }, 2);
}

function turno_fator(string $t): float
{
    return TURNOS[$t][2] ?? 1.0;
}

function url(string $p, array $params = []): string
{
    return 'index.php?' . http_build_query(['p' => $p] + $params);
}

function redirecionar(string $p, array $params = []): never
{
    header('Location: ' . url($p, $params));
    exit;
}

function aviso(string $msg, string $tipo = 'ok'): void
{
    $_SESSION['avisos'][] = [$tipo, $msg];
}

/** Valida "AAAA-MM" e devolve [inicio, fim, ano, mes]. */
function periodo_mes(?string $mes): array
{
    if (!$mes || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes)) {
        $mes = date('Y-m');
    }
    [$a, $m] = array_map('intval', explode('-', $mes));
    $ini = sprintf('%04d-%02d-01', $a, $m);
    return [$ini, date('Y-m-t', strtotime($ini)), $a, $m, $mes];
}

function data_valida(?string $d): bool
{
    return (bool) ($d && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d));
}

/** Nome sem espaços duplicados. */
function limpar_nome(string $n): string
{
    return preg_replace('/\s+/', ' ', trim($n));
}

/**
 * Procura um cadastro pelo nome (paciente ou colaborador).
 * Devolve [id do nome igual ou null, lista de nomes parecidos (mesmo primeiro nome)].
 */
function buscar_nome(string $tabela, string $nome, int $ignorarId = 0): array
{
    if (!in_array($tabela, ['pacientes', 'colaboradores'], true)) {
        return [null, []];
    }
    $alvo = mb_strtolower($nome);
    $primeiro = explode(' ', $alvo)[0];
    $igual = null;
    $parecidos = [];
    foreach (q("SELECT id, nome FROM $tabela WHERE id <> ?", [$ignorarId])->fetchAll() as $x) {
        $n = mb_strtolower($x['nome']);
        if ($n === $alvo) {
            $igual = (int) $x['id'];
        } elseif (explode(' ', $n)[0] === $primeiro) {
            $parecidos[] = $x['nome'];
        }
    }
    return [$igual, $parecidos];
}

// ---------- segurança ----------

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}

function conferir_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419);
        exit('Sessão expirada. Volte e tente novamente.');
    }
}

function eh_post(): bool
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        conferir_csrf();
        return true;
    }
    return false;
}

function usuario(): ?array
{
    static $u = false;
    if ($u === false) {
        $u = null;
        if (!empty($_SESSION['uid'])) {
            $u = q('SELECT * FROM usuarios WHERE id = ? AND ativo = 1', [$_SESSION['uid']])->fetch() ?: null;
        }
    }
    return $u;
}

function eh_admin(): bool
{
    return (usuario()['perfil'] ?? '') === 'admin';
}

/** O usuário logado tem acesso a esta área? */
function pode(string $area): bool
{
    $perfil = usuario()['perfil'] ?? '';
    if ($perfil === 'admin') {
        return true;
    }
    return in_array($area, PERMISSOES[$perfil] ?? [], true);
}

function exigir_login(): void
{
    if (!usuario()) {
        redirecionar('login');
    }
}

function negar(): never
{
    // em vez de uma página em branco, volta para o início com um aviso
    if (usuario() && ($_GET['p'] ?? '') !== 'inicio' && !headers_sent()) {
        aviso('Seu perfil não tem acesso a essa área.', 'erro');
        redirecionar('inicio');
    }
    http_response_code(403);
    exit('Seu perfil não tem acesso a esta área.');
}

function exigir(string $area): void
{
    exigir_login();
    if (!pode($area)) {
        negar();
    }
}

function exigir_admin(): void
{
    exigir_login();
    if (!eh_admin()) {
        negar();
    }
}

// ---------- auditoria ----------

/** Registra uma ação no histórico (quem fez, o quê, quando e de onde). */
function auditar(string $acao, string $entidade, ?int $entidadeId, string $descricao, ?int $usuarioId = null): void
{
    q('INSERT INTO auditoria (usuario_id, acao, entidade, entidade_id, descricao, ip, criado_em) VALUES (?,?,?,?,?,?,?)', [
        $usuarioId ?? (usuario()['id'] ?? null),
        $acao,
        $entidade,
        $entidadeId,
        mb_substr($descricao, 0, 1000),
        mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45),
        date('Y-m-d H:i:s'),
    ]);
}

require __DIR__ . '/consultas.php';
