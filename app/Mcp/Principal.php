<?php

namespace App\Mcp;

use App\Models\Client;
use App\Models\User;

/**
 * Quem está chamando o MCP: a chave de acesso e o usuário dono dela.
 * A chave herda exatamente o que esse usuário enxerga no painel:
 *  - admin: todos os clientes e marketplaces;
 *  - colaborador: só os marketplaces liberados pra ele (se houver restrição);
 *  - cliente final: só o próprio cliente.
 */
final class Principal
{
    /** @var array<int, array>|null */
    private ?array $visibleClientsCache = null;

    /** @param int[]|null $allowedMarketplaceIds */
    private function __construct(
        public readonly int $tokenId,
        public readonly string $tokenName,
        public readonly string $scope,
        public readonly int $userId,
        public readonly string $userName,
        public readonly string $role,
        public readonly ?int $clientId,
        public readonly ?array $allowedMarketplaceIds,
    ) {
    }

    public static function fromTokenRow(array $row): self
    {
        $role = (string) $row['role'];
        $allowed = null;
        if ($role === 'operator') {
            $ids = User::marketplaceIds((int) $row['user_id']);
            $allowed = empty($ids) ? null : $ids;
        }

        return new self(
            (int) $row['id'],
            (string) $row['name'],
            (string) $row['scope'],
            (int) $row['user_id'],
            (string) $row['user_name'],
            $role,
            $row['client_id'] !== null ? (int) $row['client_id'] : null,
            $allowed,
        );
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isClientUser(): bool
    {
        return $this->role === 'client';
    }

    /** @return array<int, array> todos os clientes visíveis, chave = client_id */
    public function visibleClients(): array
    {
        if ($this->visibleClientsCache !== null) {
            return $this->visibleClientsCache;
        }

        if ($this->isClientUser()) {
            $rows = array_filter(Client::all(false), fn($c) => (int) $c['id'] === $this->clientId);
        } else {
            $rows = Client::all(false, $this->allowedMarketplaceIds);
        }

        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        return $this->visibleClientsCache = $byId;
    }

    public function canSeeClient(int $clientId): bool
    {
        return isset($this->visibleClients()[$clientId]);
    }

    public function roleLabel(): string
    {
        return ['admin' => 'Administrador', 'operator' => 'Colaborador', 'client' => 'Cliente final'][$this->role] ?? $this->role;
    }
}
