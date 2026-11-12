<?php

declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');

function render_mcp_migration(string $title, array $messages, bool $isError = false): void
{
    $color = $isError ? '#ef4444' : '#22c55e';
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"><title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title></head>';
    echo '<body style="font-family:sans-serif;max-width:760px;margin:40px auto;line-height:1.6;">';
    echo '<h1 style="color:' . $color . '">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1><ul>';
    foreach ($messages as $message) {
        echo '<li>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    echo '</ul></body></html>';
}

function mcp_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name'
    );
    $stmt->execute(['table_name' => $table]);

    return (int) $stmt->fetchColumn() > 0;
}

try {
    $config = require __DIR__ . '/../config/config.php';
    $pdo = new PDO(
        sprintf('mysql:host=%s;dbname=%s;charset=%s', $config['DB_HOST'], $config['DB_NAME'], $config['DB_CHARSET']),
        $config['DB_USER'],
        $config['DB_PASS'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    $messages = [];

    if (mcp_table_exists($pdo, 'mcp_tokens')) {
        $messages[] = 'Tabela mcp_tokens ja existia. Nada alterado.';
    } else {
        $pdo->exec(
            'CREATE TABLE mcp_tokens (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_id INT NOT NULL,
                name VARCHAR(120) NOT NULL,
                token_hash CHAR(64) UNIQUE NOT NULL,
                token_prefix VARCHAR(16) NOT NULL,
                scope VARCHAR(20) NOT NULL DEFAULT \'read\',
                last_used_at DATETIME NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                revoked_at DATETIME NULL,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $messages[] = 'Tabela mcp_tokens criada.';
    }

    if (mcp_table_exists($pdo, 'mcp_request_log')) {
        $messages[] = 'Tabela mcp_request_log ja existia. Nada alterado.';
    } else {
        $pdo->exec(
            'CREATE TABLE mcp_request_log (
                id INT PRIMARY KEY AUTO_INCREMENT,
                token_id INT NOT NULL,
                method VARCHAR(60) NOT NULL,
                tool VARCHAR(80) NULL,
                success TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                KEY idx_token_created (token_id, created_at),
                FOREIGN KEY (token_id) REFERENCES mcp_tokens(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $messages[] = 'Tabela mcp_request_log criada.';
    }

    $messages[] = 'Nenhum cliente, lancamento ou usuario existente foi alterado.';
    $messages[] = 'Agora crie a chave de acesso em "Integracao IA" no menu do painel (somente admin).';
    $messages[] = 'Por seguranca, apague este arquivo e public/migrate-mcp-tokens.php depois de usar.';

    render_mcp_migration('Migration concluida', $messages);
} catch (Throwable $exception) {
    render_mcp_migration('Erro na migration', [$exception->getMessage()], true);
}
