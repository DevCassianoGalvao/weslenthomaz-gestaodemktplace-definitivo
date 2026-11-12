<?php

namespace App\Mcp;

/** Erro "de negócio" de uma ferramenta: a mensagem vai pra IA, que pode corrigir os argumentos e tentar de novo. */
final class ToolError extends \RuntimeException
{
}
