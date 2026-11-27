<?php
/**
 * Configuração do sistema.
 * Copie este arquivo para config.php e ajuste os dados do banco.
 * Sem config.php, o sistema usa estas opções (variáveis de ambiente ou SQLite local),
 * o que permite rodar a demonstração com: php -S localhost:8000
 */
return [
    'app_name' => getenv('APP_NAME') ?: 'Controle de Plantões',
    'empresa'  => getenv('APP_EMPRESA') ?: 'VitalityCare',          // nome do cliente, aparece no topo
    'timezone' => 'America/Sao_Paulo',

    // Chave de criptografia dos dados sensíveis e dos backups (obrigatória com MySQL).
    // Gere com: php database/gerar-chave.php  — guarde uma cópia FORA do servidor.
    // Perder a chave = perder os dados criptografados. Nunca troque a chave de um sistema em uso.
    'chave' => getenv('APP_KEY') ?: '',

    // Segurança
    'forcar_https' => (bool) (getenv('FORCAR_HTTPS') ?: false), // true em produção
    'sessao_inatividade_minutos' => 720,                         // sai sozinho após 12 h sem uso

    // Backup lógico (database/backup.php): pasta FORA do site e dias de retenção
    'backup_dir' => getenv('BACKUP_DIR') ?: dirname(__DIR__) . '/backups-plantoes',
    'backup_dias' => 30,
    // Cópia semanal fora do servidor: e-mail que recebe o backup criptografado (php database/backup.php --email)
    'backup_email' => getenv('BACKUP_EMAIL') ?: '',

    // Manutenção programada: true deixa o sistema fora do ar com um aviso
    'manutencao' => false,
    'db' => [
        // 'mysql' (produção / Hostinger) ou 'sqlite' (demonstração local)
        'driver' => getenv('DB_DRIVER') ?: 'sqlite',
        'host'   => getenv('DB_HOST') ?: 'localhost',
        'name'   => getenv('DB_NAME') ?: 'controle_plantoes',
        'user'   => getenv('DB_USER') ?: 'root',
        'pass'   => getenv('DB_PASS') ?: '',
        'sqlite' => __DIR__ . '/database/demo.sqlite',
    ],
];
