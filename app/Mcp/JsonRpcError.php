<?php

namespace App\Mcp;

/** Erro de protocolo JSON-RPC (método inexistente, parâmetros inválidos etc.). */
final class JsonRpcError extends \RuntimeException
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;
}
