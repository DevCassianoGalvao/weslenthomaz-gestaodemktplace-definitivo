<?php

namespace App\Mcp;

use App\Models\McpToken;

/**
 * Servidor MCP (Model Context Protocol) do painel — transporte "Streamable HTTP",
 * sem estado, respondendo JSON. Funciona com ChatGPT (conectores/modo desenvolvedor),
 * Claude (conectores personalizados), Claude Code, Cursor etc.
 *
 * Endpoint: POST {BASE_PATH}/mcp/{chave}   (ou POST {BASE_PATH}/mcp com "Authorization: Bearer {chave}")
 * Somente leitura: nenhuma ferramenta grava ou apaga dados.
 */
final class Server
{
    private const SUPPORTED_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    private const SERVER_VERSION = '1.0.0';
    private const MAX_BODY_BYTES = 1048576;
    private const MAX_TOOL_CALLS_PER_MINUTE = 60;

    private const INSTRUCTIONS = <<<'TXT'
Você está conectado ao Painel de Métricas do Gestor Weslen, sistema que acompanha o faturamento de lojas (clientes) em marketplaces como Mercado Livre, Shopee, Shein e TikTok Shop.

Conceitos:
- Cliente = uma loja/marca atendida pela agência. Cada cliente vende em uma ou mais contas de marketplace.
- Competência = mês de referência, formato AAAA-MM (ex: 2026-09). Os lançamentos são feitos por período dentro da competência.
- Valores vêm com "reais" (número) e "texto" (formatado em R$). Use "texto" ao mostrar para a pessoa.
- No mês em andamento, a variação contra o mês anterior é proporcional aos dias já lançados (não é queda só por o mês não ter fechado).

Como usar:
- Comece por informacoes_acesso para saber o escopo e o mês mais recente.
- Para achar um cliente, use listar_clientes (ou passe o nome em "cliente"). Prefira cliente_id quando souber.
- Visão de um cliente: resumo_cliente; série histórica: evolucao_cliente; números lançados: lancamentos_cliente.
- Visão da carteira: comparativo_clientes, alertas_carteira, metas_clientes, ranking_marketplaces.
- Este acesso é SOMENTE LEITURA: não é possível lançar, editar ou apagar nada por aqui.
Responda sempre em português do Brasil, com números formatados em reais.
TXT;

    private Tools $tools;

    public function __construct()
    {
        $this->tools = new Tools();
    }

    public function handle(?string $pathToken): void
    {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, Mcp-Session-Id, Mcp-Protocol-Version');

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }

        if ($method === 'GET') {
            $this->handleGet();
            return;
        }

        if ($method !== 'POST') {
            header('Allow: POST, GET, OPTIONS');
            $this->sendJson(405, $this->error(null, JsonRpcError::INVALID_REQUEST, 'Use POST.'));
            return;
        }

        $token = $pathToken ?? $this->bearerToken();
        if ($token === null || $token === '') {
            header('WWW-Authenticate: Bearer realm="painel-mcp"');
            $this->sendJson(401, $this->error(null, JsonRpcError::INVALID_REQUEST, 'Chave de acesso ausente. Use a URL completa gerada em Integração IA no painel.'));
            return;
        }

        try {
            if (!McpToken::supported()) {
                $this->sendJson(503, $this->error(null, JsonRpcError::INTERNAL_ERROR, 'Integração IA ainda não instalada no servidor (rode migrate-mcp-tokens.php).'));
                return;
            }
            $tokenRow = McpToken::findActiveByToken($token);
        } catch (\Throwable $e) {
            error_log('[MCP] falha ao validar chave: ' . $e->getMessage());
            $this->sendJson(503, $this->error(null, JsonRpcError::INTERNAL_ERROR, 'Serviço temporariamente indisponível.'));
            return;
        }

        if ($tokenRow === null) {
            header('WWW-Authenticate: Bearer realm="painel-mcp", error="invalid_token"');
            $this->sendJson(401, $this->error(null, JsonRpcError::INVALID_REQUEST, 'Chave de acesso inválida ou revogada.'));
            return;
        }

        $principal = Principal::fromTokenRow($tokenRow);

        $raw = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        if ($raw === false || strlen($raw) > self::MAX_BODY_BYTES) {
            $this->sendJson(413, $this->error(null, JsonRpcError::INVALID_REQUEST, 'Requisição grande demais.'));
            return;
        }

        $payload = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
            $this->sendJson(400, $this->error(null, JsonRpcError::PARSE_ERROR, 'JSON inválido.'));
            return;
        }

        $isBatch = array_is_list($payload);
        if ($isBatch && empty($payload)) {
            $this->sendJson(400, $this->error(null, JsonRpcError::INVALID_REQUEST, 'Lote vazio.'));
            return;
        }

        $responses = [];
        foreach ($isBatch ? $payload : [$payload] as $message) {
            $response = $this->processMessage($message, $principal);
            if ($response !== null) {
                $responses[] = $response;
            }
        }

        try {
            McpToken::touch($principal->tokenId);
        } catch (\Throwable $e) {
            error_log('[MCP] falha ao atualizar uso da chave: ' . $e->getMessage());
        }

        if (empty($responses)) {
            http_response_code(202);
            return;
        }

        $this->sendJson(200, $isBatch ? $responses : $responses[0]);
    }

    private function processMessage(mixed $message, Principal $principal): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
            return $this->error(is_array($message) ? ($message['id'] ?? null) : null, JsonRpcError::INVALID_REQUEST, 'Mensagem JSON-RPC inválida.');
        }

        // Respostas do cliente (sem "method") e notificações (sem "id") não exigem resposta.
        if (!isset($message['method'])) {
            return null;
        }
        $hasId = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $method = $message['method'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        if (!is_string($method)) {
            return $hasId ? $this->error($id, JsonRpcError::INVALID_REQUEST, 'Campo "method" inválido.') : null;
        }
        if (!$hasId) {
            return null;
        }

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params, $principal),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools->definitions($principal->isAdmin())],
                'tools/call' => $this->callTool($params, $principal),
                'resources/list' => ['resources' => []],
                'resources/templates/list' => ['resourceTemplates' => []],
                'prompts/list' => ['prompts' => []],
                'logging/setLevel' => new \stdClass(),
                default => throw new JsonRpcError('Método não suportado: ' . $method, JsonRpcError::METHOD_NOT_FOUND),
            };

            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (JsonRpcError $e) {
            return $this->error($id, $e->getCode(), $e->getMessage());
        } catch (\Throwable $e) {
            error_log('[MCP] erro interno em ' . $method . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return $this->error($id, JsonRpcError::INTERNAL_ERROR, 'Erro interno no servidor.');
        }
    }

    private function initialize(array $params, Principal $principal): array
    {
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
        $version = in_array($requested, self::SUPPORTED_VERSIONS, true) ? $requested : self::SUPPORTED_VERSIONS[0];

        $this->safeLog($principal->tokenId, 'initialize', null, true);

        return [
            'protocolVersion' => $version,
            'capabilities' => [
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'painel-gestor-weslen',
                'title' => 'Painel de métricas — Gestor Weslen',
                'version' => self::SERVER_VERSION,
            ],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    private function callTool(array $params, Principal $principal): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || !$this->tools->has($name, $principal->isAdmin())) {
            throw new JsonRpcError('Ferramenta desconhecida: ' . (is_string($name) ? $name : '(vazio)'), JsonRpcError::INVALID_PARAMS);
        }
        $args = $params['arguments'] ?? [];
        if (!is_array($args)) {
            throw new JsonRpcError('"arguments" precisa ser um objeto.', JsonRpcError::INVALID_PARAMS);
        }

        if (McpToken::recentCallCount($principal->tokenId) >= self::MAX_TOOL_CALLS_PER_MINUTE) {
            $this->safeLog($principal->tokenId, 'tools/call', $name, false);
            return $this->toolError('Limite de ' . self::MAX_TOOL_CALLS_PER_MINUTE . ' consultas por minuto atingido. Aguarde um minuto e tente de novo.');
        }

        try {
            $data = $this->tools->call($name, $args, $principal);
        } catch (ToolError $e) {
            $this->safeLog($principal->tokenId, 'tools/call', $name, false);
            return $this->toolError($e->getMessage());
        }

        $this->safeLog($principal->tokenId, 'tools/call', $name, true);

        $text = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return [
            'content' => [['type' => 'text', 'text' => $text === false ? '{}' : $text]],
            'structuredContent' => empty($data) ? new \stdClass() : $data,
            'isError' => false,
        ];
    }

    private function toolError(string $message): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $message]],
            'isError' => true,
        ];
    }

    private function handleGet(): void
    {
        // Este servidor não abre stream SSE (permitido pela especificação). Num navegador,
        // mostra uma página simples só pra confirmar que o endpoint está no ar.
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        if (str_contains($accept, 'text/html')) {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"><title>Servidor MCP</title></head>'
                . '<body style="font-family:sans-serif;background:#050505;color:#f6f3eb;max-width:640px;margin:60px auto;line-height:1.6;padding:0 16px">'
                . '<h1 style="color:#d6b25e">Servidor MCP ativo</h1>'
                . '<p>Este endereço é para ser conectado no ChatGPT ou no Claude, não para abrir no navegador.</p>'
                . '<p>Gere a chave e veja o passo a passo em <strong>Integração IA</strong>, no menu do painel.</p>'
                . '</body></html>';
            return;
        }

        header('Allow: POST, OPTIONS');
        $this->sendJson(405, $this->error(null, JsonRpcError::INVALID_REQUEST, 'Este servidor não oferece stream SSE. Use POST.'));
    }

    private function bearerToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $key => $value) {
                if (strcasecmp((string) $key, 'Authorization') === 0) {
                    $header = (string) $value;
                    break;
                }
            }
        }

        return preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) ? $m[1] : null;
    }

    private function safeLog(int $tokenId, string $method, ?string $tool, bool $success): void
    {
        try {
            McpToken::logRequest($tokenId, $method, $tool, $success);
        } catch (\Throwable $e) {
            error_log('[MCP] falha ao registrar log: ' . $e->getMessage());
        }
    }

    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private function sendJson(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
