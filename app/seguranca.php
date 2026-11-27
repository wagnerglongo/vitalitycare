<?php
declare(strict_types=1);

/**
 * Segurança: criptografia de campos sensíveis, HTTPS, cabeçalhos,
 * expiração de sessão por inatividade e trava de login por IP/e-mail.
 */

const PREFIXO_CIFRA = 'enc:v1:';

/** Campos guardados criptografados no banco (tabela => colunas). */
const CAMPOS_CIFRADOS = [
    'usuarios' => ['pix', 'agencia', 'conta'],
    'colaboradores' => ['pix', 'agencia', 'conta', 'observacao'],
    'pacientes' => ['observacao'],
    'plantoes' => ['observacao'],
];

/** Chave de 32 bytes (config 'chave' ou variável APP_KEY, em base64). Null se não configurada. */
function chave_cripto(): ?string
{
    static $chave = false;
    if ($chave === false) {
        $chave = null;
        $b64 = (string) (cfg('chave') ?: getenv('APP_KEY') ?: '');
        if ($b64 !== '') {
            $bin = base64_decode($b64, true);
            if ($bin === false || strlen($bin) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new RuntimeException('A chave de criptografia do config.php é inválida. Gere uma nova com: php database/gerar-chave.php');
            }
            $chave = $bin;
        }
    }
    return $chave;
}

/** Produção (MySQL) exige chave; a demonstração em SQLite pode rodar sem. */
function cripto_obrigatoria(): bool
{
    return (cfg('db')['driver'] ?? 'sqlite') !== 'sqlite';
}

function exigir_chave_configurada(): void
{
    if (!extension_loaded('sodium')) {
        http_response_code(500);
        exit('Configuração incompleta: a extensão "sodium" do PHP não está ativa (PHP ' . PHP_VERSION . '). Na Hostinger: hPanel → Avançado → Configuração do PHP → Extensões do PHP → marque "sodium".');
    }
    if (cripto_obrigatoria() && chave_cripto() === null) {
        http_response_code(500);
        exit('Configuração incompleta: falta a chave de criptografia ("chave") no config.php. Gere com: php database/gerar-chave.php');
    }
}

/** Criptografa um texto (XSalsa20-Poly1305 via libsodium). Vazio/null não muda. */
function cifrar(?string $texto): ?string
{
    if ($texto === null || $texto === '' || str_starts_with($texto, PREFIXO_CIFRA)) {
        return $texto;
    }
    $chave = chave_cripto();
    if ($chave === null) {
        return $texto; // demonstração sem chave
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return PREFIXO_CIFRA . base64_encode($nonce . sodium_crypto_secretbox($texto, $nonce, $chave));
}

/** Descriptografa um valor que tenha o prefixo; qualquer outro valor volta como está. */
function decifrar($valor)
{
    if (!is_string($valor) || !str_starts_with($valor, PREFIXO_CIFRA)) {
        return $valor;
    }
    $chave = chave_cripto();
    $bin = base64_decode(substr($valor, strlen(PREFIXO_CIFRA)), true);
    if ($chave === null || $bin === false || strlen($bin) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return '[protegido]';
    }
    $texto = sodium_crypto_secretbox_open(
        substr($bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        $chave
    );
    return $texto === false ? '[protegido]' : $texto;
}

/** Statement que descriptografa automaticamente os valores lidos do banco. */
class StatementSeguro extends PDOStatement
{
    protected function __construct()
    {
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $linha = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        return is_array($linha) ? array_map('decifrar', $linha) : $linha;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $linhas = parent::fetchAll($mode, ...$args);
        return array_map(fn($l) => is_array($l) ? array_map('decifrar', $l) : decifrar($l), $linhas);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return decifrar(parent::fetchColumn($column));
    }

    /** Linha exatamente como está gravada (sem descriptografar). */
    public function fetchBruto(): array|false
    {
        return parent::fetch(PDO::FETCH_ASSOC);
    }
}

/**
 * Criptografa os valores ainda em texto puro dos campos sensíveis
 * (usado na atualização do banco e depois de restaurar backups antigos).
 */
function cifrar_campos_existentes(): int
{
    if (chave_cripto() === null) {
        return 0;
    }
    $total = 0;
    foreach (CAMPOS_CIFRADOS as $tabela => $colunas) {
        foreach ($colunas as $col) {
            $st = db()->prepare("SELECT id, $col AS v FROM $tabela WHERE $col IS NOT NULL AND $col <> ''");
            $st->execute();
            $linhas = [];
            while ($l = $st->fetchBruto()) {
                $linhas[] = $l;
            }
            foreach ($linhas as $l) {
                if (!str_starts_with((string) $l['v'], PREFIXO_CIFRA)) {
                    q("UPDATE $tabela SET $col = ? WHERE id = ?", [cifrar((string) $l['v']), $l['id']]);
                    $total++;
                }
            }
        }
    }
    return $total;
}

// ---------- HTTPS e cabeçalhos ----------

function eh_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

/** Redireciona para HTTPS (config 'forcar_https') e envia cabeçalhos de segurança. */
function aplicar_protecoes_http(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    if (cfg('forcar_https', false) && !eh_https()) {
        header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    if (eh_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

// ---------- sessão ----------

/** Encerra a sessão depois de X minutos sem uso (config 'sessao_inatividade_minutos', padrão 12 h). */
function verificar_inatividade(): void
{
    if (PHP_SAPI === 'cli' || empty($_SESSION['uid'])) {
        return;
    }
    $limite = 60 * (int) cfg('sessao_inatividade_minutos', 720);
    $ultimo = (int) ($_SESSION['ultimo_uso'] ?? time());
    if ($limite > 0 && time() - $ultimo > $limite) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['avisos'][] = ['erro', 'Sua sessão expirou por inatividade. Entre novamente.'];
        return;
    }
    $_SESSION['ultimo_uso'] = time();
}

// ---------- trava de login ----------

const LOGIN_MAX_POR_IP = 10;      // tentativas erradas por IP
const LOGIN_MAX_POR_EMAIL = 5;    // tentativas erradas por e-mail
const LOGIN_JANELA_MINUTOS = 15;

function ip_cliente(): string
{
    return mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}

/** Login bloqueado? Devolve os minutos de espera, ou 0 se pode tentar. */
function login_bloqueado(string $email): int
{
    $desde = date('Y-m-d H:i:s', time() - LOGIN_JANELA_MINUTOS * 60);
    $porIp = (int) q('SELECT COUNT(*) FROM tentativas_login WHERE ip = ? AND criado_em >= ?', [ip_cliente(), $desde])->fetchColumn();
    $porEmail = (int) q('SELECT COUNT(*) FROM tentativas_login WHERE email = ? AND criado_em >= ?', [$email, $desde])->fetchColumn();
    return ($porIp >= LOGIN_MAX_POR_IP || $porEmail >= LOGIN_MAX_POR_EMAIL) ? LOGIN_JANELA_MINUTOS : 0;
}

function registrar_falha_login(string $email): void
{
    q('INSERT INTO tentativas_login (ip, email, criado_em) VALUES (?, ?, ?)', [ip_cliente(), mb_substr($email, 0, 160), date('Y-m-d H:i:s')]);
    // limpeza das tentativas antigas
    q('DELETE FROM tentativas_login WHERE criado_em < ?', [date('Y-m-d H:i:s', time() - 86400)]);
}

function limpar_falhas_login(string $email): void
{
    q('DELETE FROM tentativas_login WHERE email = ?', [$email]);
}
