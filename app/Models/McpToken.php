<?php

namespace App\Models;

use App\Core\Database;

/**
 * Chaves de acesso do servidor MCP (integração com ChatGPT/Claude).
 * Só o hash SHA-256 é guardado — a chave em texto aparece uma única vez, na criação.
 * Cada chave age em nome de um usuário e herda as permissões dele (papel e marketplaces).
 */
class McpToken
{
    public const PREFIX = 'gw_';

    private static ?bool $supported = null;

    public static function supported(): bool
    {
        if (self::$supported !== null) {
            return self::$supported;
        }

        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name'
        );
        $stmt->execute(['table_name' => 'mcp_tokens']);

        return self::$supported = (int) $stmt->fetchColumn() > 0;
    }

    /** @return array{id:int, token:string} a chave em texto puro (mostrar uma única vez) */
    public static function create(int $userId, string $name, string $scope = 'read'): array
    {
        $token = self::PREFIX . bin2hex(random_bytes(24));

        $stmt = Database::connection()->prepare(
            'INSERT INTO mcp_tokens (user_id, name, token_hash, token_prefix, scope)
             VALUES (:user_id, :name, :token_hash, :token_prefix, :scope)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'name' => $name,
            'token_hash' => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 11),
            'scope' => $scope,
        ]);

        return ['id' => (int) Database::connection()->lastInsertId(), 'token' => $token];
    }

    /** Chave válida (não revogada) + dados do usuário dono, ou null. */
    public static function findActiveByToken(string $token): ?array
    {
        if (!str_starts_with($token, self::PREFIX) || strlen($token) > 128) {
            return null;
        }

        $stmt = Database::connection()->prepare(
            'SELECT t.id, t.user_id, t.name, t.scope, u.name AS user_name, u.email AS user_email, u.role, u.client_id
             FROM mcp_tokens t
             INNER JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :token_hash AND t.revoked_at IS NULL
             LIMIT 1'
        );
        $stmt->execute(['token_hash' => hash('sha256', $token)]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public static function touch(int $id): void
    {
        Database::connection()
            ->prepare('UPDATE mcp_tokens SET last_used_at = NOW() WHERE id = :id')
            ->execute(['id' => $id]);
    }

    public static function revoke(int $id): void
    {
        Database::connection()
            ->prepare('UPDATE mcp_tokens SET revoked_at = NOW() WHERE id = :id AND revoked_at IS NULL')
            ->execute(['id' => $id]);
    }

    public static function all(): array
    {
        return Database::connection()->query(
            'SELECT t.id, t.name, t.token_prefix, t.scope, t.last_used_at, t.created_at, t.revoked_at,
                    u.name AS user_name, u.role AS user_role,
                    (SELECT COUNT(*) FROM mcp_request_log l WHERE l.token_id = t.id) AS request_count
             FROM mcp_tokens t
             INNER JOIN users u ON u.id = t.user_id
             ORDER BY t.revoked_at IS NULL DESC, t.created_at DESC'
        )->fetchAll();
    }

    public static function logRequest(int $tokenId, string $method, ?string $tool, bool $success): void
    {
        Database::connection()
            ->prepare('INSERT INTO mcp_request_log (token_id, method, tool, success) VALUES (:token_id, :method, :tool, :success)')
            ->execute([
                'token_id' => $tokenId,
                'method' => substr($method, 0, 60),
                'tool' => $tool !== null ? substr($tool, 0, 80) : null,
                'success' => $success ? 1 : 0,
            ]);
    }

    /** Nº de chamadas de ferramenta da chave no último minuto (limite de uso). */
    public static function recentCallCount(int $tokenId): int
    {
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM mcp_request_log
             WHERE token_id = :token_id AND method = 'tools/call' AND created_at >= (NOW() - INTERVAL 1 MINUTE)"
        );
        $stmt->execute(['token_id' => $tokenId]);

        return (int) $stmt->fetchColumn();
    }

    public static function recentLog(int $limit = 40): array
    {
        $limit = max(1, min(200, $limit));

        return Database::connection()->query(
            "SELECT l.method, l.tool, l.success, l.created_at, t.name AS token_name
             FROM mcp_request_log l
             INNER JOIN mcp_tokens t ON t.id = l.token_id
             WHERE l.method = 'tools/call'
             ORDER BY l.id DESC
             LIMIT {$limit}"
        )->fetchAll();
    }
}
