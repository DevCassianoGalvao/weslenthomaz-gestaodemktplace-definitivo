<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Url;
use App\Core\View;
use App\Models\McpToken;
use App\Models\User;

/** Tela "Integração IA": chaves de acesso do servidor MCP (somente admin). */
class McpController
{
    public function index(): void
    {
        $this->render();
    }

    public function store(): void
    {
        if (!Csrf::verify($_POST['csrf_token'] ?? null)) {
            http_response_code(400);
            echo 'Sessão expirada, volte e tente novamente.';
            return;
        }
        if (!McpToken::supported()) {
            $this->render();
            return;
        }

        $name = trim((string) ($_POST['name'] ?? ''));
        $userId = (int) ($_POST['user_id'] ?? 0);
        $errors = [];

        if ($name === '' || strlen($name) > 120) {
            $errors['name'] = 'Dê um nome para identificar a chave (ex: ChatGPT do Weslen).';
        }
        if ($userId <= 0 || User::findById($userId) === null) {
            $errors['user_id'] = 'Escolha um usuário válido.';
        }

        if (!empty($errors)) {
            $this->render(['errors' => $errors, 'old' => ['name' => $name, 'user_id' => $userId]]);
            return;
        }

        $created = McpToken::create($userId, $name, 'read');
        $this->render([
            'newToken' => [
                'name' => $name,
                'url' => $this->absoluteUrl('/mcp/' . $created['token']),
            ],
        ]);
    }

    public function revoke(string $id): void
    {
        if (!Csrf::verify($_POST['csrf_token'] ?? null)) {
            http_response_code(400);
            echo 'Sessão expirada, volte e tente novamente.';
            return;
        }

        McpToken::revoke((int) $id);
        header('Location: ' . url('/integracao-ia?revoked=1'));
        exit;
    }

    private function render(array $extra = []): void
    {
        $supported = McpToken::supported();

        View::render('mcp/index', array_merge([
            'supported' => $supported,
            'tokens' => $supported ? McpToken::all() : [],
            'log' => $supported ? McpToken::recentLog(30) : [],
            'users' => User::allForSelect(),
            'currentUserId' => Auth::id(),
            'endpointUrl' => $this->absoluteUrl('/mcp'),
            'newToken' => null,
            'errors' => [],
            'old' => [],
        ], $extra));
    }

    private function absoluteUrl(string $path): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));

        return ($https ? 'https' : 'http') . '://' . $host . Url::to($path);
    }
}
