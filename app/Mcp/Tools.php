<?php

namespace App\Mcp;

use App\Core\Database;
use App\Core\Format;
use App\Core\Url;
use App\Models\Client;
use App\Models\Dashboard;
use App\Models\EntryHistory;
use App\Models\Marketplace;
use DateTime;

/**
 * Ferramentas (somente leitura) expostas pelo servidor MCP.
 * Toda consulta passa pelo escopo do Principal: a IA nunca vê cliente ou
 * marketplace que o usuário dono da chave não enxergaria no painel.
 * Ads/ROAS não são expostos (removidos do painel a pedido do cliente).
 */
final class Tools
{
    private const MAX_LIST = 200;

    private Principal $p;

    /** Definições no formato do MCP (tools/list). */
    public function definitions(bool $includeAdminTools): array
    {
        $clientArgs = [
            'cliente_id' => ['type' => 'integer', 'description' => 'ID do cliente (use listar_clientes para descobrir).'],
            'cliente' => ['type' => 'string', 'description' => 'Nome do cliente (aceita parte do nome, sem acento). Use quando não souber o ID.'],
        ];
        $monthArg = [
            'type' => 'string',
            'description' => 'Competência no formato AAAA-MM (ex: 2026-09). Se omitida, usa a mais recente com dados.',
        ];

        $tools = [
            $this->def('informacoes_acesso', 'Informações do acesso',
                'Mostra quem está conectado, o nível de permissão (somente leitura), quantos clientes estão visíveis e as competências (meses) com dados. Use primeiro para se situar.',
                []),
            $this->def('listar_clientes', 'Listar clientes',
                'Lista os clientes da carteira com ID, status, marketplaces em que vendem e meta mensal de faturamento. Use para encontrar o ID de um cliente.',
                [
                    'busca' => ['type' => 'string', 'description' => 'Filtra pelo nome (parte do nome, sem acento).'],
                    'status' => ['type' => 'string', 'enum' => ['ativos', 'pausados', 'todos'], 'description' => 'Padrão: ativos.'],
                ]),
            $this->def('listar_marketplaces', 'Listar marketplaces',
                'Lista os marketplaces (canais de venda) cadastrados no sistema, como Mercado Livre, Shopee, Shein, TikTok Shop.',
                []),
            $this->def('listar_competencias', 'Listar competências',
                'Lista os meses (competências AAAA-MM) que têm lançamentos. Sem cliente, considera a carteira toda.',
                $clientArgs),
            $this->def('resumo_cliente', 'Resumo do cliente no mês',
                'Resumo completo de um cliente numa competência: faturamento, pedidos, ticket médio, variação vs. mês anterior, melhor marketplace, maior queda, meta mensal (quanto já atingiu e quanto falta) e o desempenho por marketplace.',
                $clientArgs + ['competencia' => $monthArg]),
            $this->def('evolucao_cliente', 'Evolução mensal do cliente',
                'Série mês a mês do faturamento, pedidos e ticket médio de um cliente, com a variação de um mês para o outro. Opcionalmente quebra por marketplace.',
                $clientArgs + [
                    'de' => ['type' => 'string', 'description' => 'Competência inicial AAAA-MM. Padrão: 12 meses atrás.'],
                    'ate' => ['type' => 'string', 'description' => 'Competência final AAAA-MM. Padrão: a mais recente.'],
                    'por_marketplace' => ['type' => 'boolean', 'description' => 'Se true, inclui o faturamento de cada marketplace por mês.'],
                ]),
            $this->def('comparativo_clientes', 'Comparativo entre clientes',
                'Compara todos os clientes numa competência: faturamento, pedidos, ticket médio e variação vs. mês anterior, com totais da carteira. Permite filtrar quem está crescendo ou em queda e ordenar.',
                [
                    'competencia' => $monthArg,
                    'filtro' => ['type' => 'string', 'enum' => ['todos', 'crescendo', 'em_queda', 'sem_comparacao'], 'description' => 'Padrão: todos.'],
                    'ordenar_por' => ['type' => 'string', 'enum' => ['faturamento', 'variacao', 'pedidos', 'ticket_medio', 'nome'], 'description' => 'Padrão: faturamento.'],
                    'ordem' => ['type' => 'string', 'enum' => ['desc', 'asc'], 'description' => 'Padrão: desc (maior primeiro).'],
                    'limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIST, 'description' => 'Máximo de clientes retornados.'],
                ]),
            $this->def('alertas_carteira', 'Alertas da carteira',
                'Aponta o que precisa de atenção numa competência: clientes em queda acima de um limite, clientes ativos sem lançamento no mês e metas abaixo do ritmo esperado.',
                [
                    'competencia' => $monthArg,
                    'queda_minima_pct' => ['type' => 'number', 'minimum' => 0, 'description' => 'Só considera queda a partir deste percentual. Padrão: 10.'],
                ]),
            $this->def('metas_clientes', 'Metas de faturamento',
                'Para cada cliente com meta mensal cadastrada: meta, realizado, % atingido, quanto falta e se está no ritmo para bater a meta.',
                ['competencia' => $monthArg]),
            $this->def('ranking_marketplaces', 'Ranking de marketplaces',
                'Soma o faturamento e os pedidos da carteira por marketplace numa competência, com participação e variação vs. mês anterior. Responde "qual canal mais vende".',
                ['competencia' => $monthArg]),
            $this->def('lancamentos_cliente', 'Lançamentos do cliente',
                'Detalha os períodos lançados de um cliente e o valor de cada conta de marketplace (faturamento e pedidos). Use para conferir os números lançados.',
                $clientArgs + [
                    'competencia' => ['type' => 'string', 'description' => 'Competência AAAA-MM. Se omitida, traz as 3 mais recentes.'],
                ]),
            $this->def('search', 'Buscar no painel',
                'Busca clientes e relatórios do painel. Retorna resultados com id para usar na ferramenta fetch. (Compatível com o modo de pesquisa do ChatGPT.)',
                ['query' => ['type' => 'string', 'description' => 'Texto da busca, ex: nome do cliente, "carteira", "marketplaces".']],
                ['required' => ['query']]),
            $this->def('fetch', 'Abrir relatório',
                'Abre o relatório completo de um resultado da busca (search) pelo id, ex: "cliente:12", "cliente:12:2026-09", "carteira:2026-09", "marketplaces:2026-09".',
                ['id' => ['type' => 'string', 'description' => 'Id retornado pela ferramenta search.']],
                ['required' => ['id']]),
        ];

        if ($includeAdminTools) {
            $tools[] = $this->def('historico_alteracoes', 'Histórico de alterações',
                'Auditoria dos lançamentos: quem criou ou alterou cada valor, quando, e o valor antes/depois. Somente administradores.',
                $clientArgs + [
                    'competencia' => ['type' => 'string', 'description' => 'Filtra pela competência AAAA-MM.'],
                    'limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Padrão: 30.'],
                ]);
        }

        return $tools;
    }

    public function has(string $name, bool $includeAdminTools): bool
    {
        foreach ($this->definitions($includeAdminTools) as $tool) {
            if ($tool['name'] === $name) {
                return true;
            }
        }

        return false;
    }

    /** Executa a ferramenta e devolve um array associativo (vira structuredContent + texto JSON). */
    public function call(string $name, array $args, Principal $principal): array
    {
        $this->p = $principal;

        return match ($name) {
            'informacoes_acesso' => $this->accessInfo(),
            'listar_clientes' => $this->listClients($args),
            'listar_marketplaces' => $this->listMarketplaces(),
            'listar_competencias' => $this->listMonths($args),
            'resumo_cliente' => $this->clientSummary($args),
            'evolucao_cliente' => $this->clientEvolution($args),
            'comparativo_clientes' => $this->comparison($args),
            'alertas_carteira' => $this->alerts($args),
            'metas_clientes' => $this->goals($args),
            'ranking_marketplaces' => $this->marketplaceRanking($args),
            'lancamentos_cliente' => $this->clientEntries($args),
            'historico_alteracoes' => $this->history($args),
            'search' => $this->search($args),
            'fetch' => $this->fetch($args),
            default => throw new ToolError('Ferramenta desconhecida: ' . $name),
        };
    }

    // ------------------------------------------------------------------
    // Ferramentas
    // ------------------------------------------------------------------

    private function accessInfo(): array
    {
        $clients = $this->p->visibleClients();
        $active = array_filter($clients, fn($c) => $c['status'] === 'active');

        $restriction = 'Sem restrição: vê todos os marketplaces.';
        if ($this->p->isClientUser()) {
            $restriction = 'Acesso de cliente final: vê somente os dados do próprio cliente.';
        } elseif ($this->p->allowedMarketplaceIds !== null) {
            $restriction = 'Restrito aos marketplaces: ' . implode(', ', $this->marketplaceNames($this->p->allowedMarketplaceIds)) . '.';
        }

        $months = $this->monthsForScope(null);

        return [
            'usuario' => $this->p->userName,
            'perfil' => $this->p->roleLabel(),
            'chave' => $this->p->tokenName,
            'permissao' => 'somente leitura (nenhuma ferramenta altera dados)',
            'restricao' => $restriction,
            'clientes_visiveis' => count($clients),
            'clientes_ativos' => count($active),
            'competencia_mais_recente' => $months[0] ?? null,
            'competencias_com_dados' => array_slice($months, 0, 24),
            'data_de_hoje' => date('Y-m-d'),
            'observacoes' => [
                'Valores em reais (R$). Competência = mês de referência no formato AAAA-MM.',
                'Quando a competência é o mês atual (ainda em andamento), a variação compara com o mesmo número de dias do mês anterior, proporcionalmente, para não parecer queda só porque o mês não fechou.',
            ],
        ];
    }

    private function listClients(array $args): array
    {
        $status = $this->enumArg($args, 'status', ['ativos', 'pausados', 'todos'], 'ativos');
        $search = $this->normalize((string) ($args['busca'] ?? ''));
        $marketplacesByClient = $this->marketplaceNamesByClient();

        $out = [];
        foreach ($this->p->visibleClients() as $id => $client) {
            if ($status === 'ativos' && $client['status'] !== 'active') {
                continue;
            }
            if ($status === 'pausados' && $client['status'] !== 'paused') {
                continue;
            }
            if ($search !== '' && !str_contains($this->normalize($client['name']), $search)) {
                continue;
            }

            $goal = Client::monthlyGoalCents($id);
            $out[] = [
                'id' => $id,
                'nome' => $client['name'],
                'status' => $client['status'] === 'active' ? 'ativo' : 'pausado',
                'marketplaces' => $marketplacesByClient[$id] ?? [],
                'contas_de_marketplace' => (int) $client['marketplace_count'],
                'meta_mensal' => $goal ? $this->money($goal) : null,
                'cliente_desde' => substr((string) $client['created_at'], 0, 10),
            ];
        }

        return ['total' => count($out), 'clientes' => $out];
    }

    private function listMarketplaces(): array
    {
        $out = [];
        foreach (Marketplace::allActive() as $mp) {
            if ($this->p->allowedMarketplaceIds !== null && !in_array((int) $mp['id'], $this->p->allowedMarketplaceIds, true)) {
                continue;
            }
            $out[] = ['id' => (int) $mp['id'], 'nome' => $mp['name']];
        }

        return ['total' => count($out), 'marketplaces' => $out];
    }

    private function listMonths(array $args): array
    {
        $client = $this->hasClientArg($args) ? $this->resolveClient($args) : null;
        $months = $this->monthsForScope($client ? (int) $client['id'] : null);

        return [
            'cliente' => $client['name'] ?? 'carteira toda',
            'total' => count($months),
            'competencias' => $months,
        ];
    }

    private function clientSummary(array $args): array
    {
        $client = $this->resolveClient($args);
        $clientId = (int) $client['id'];
        $month = $this->resolveMonth($args['competencia'] ?? null, $clientId);
        if ($month === null) {
            throw new ToolError('O cliente "' . $client['name'] . '" ainda não tem nenhum lançamento.');
        }

        return $this->buildClientSummary($client, $month);
    }

    private function clientEvolution(array $args): array
    {
        $client = $this->resolveClient($args);
        $clientId = (int) $client['id'];
        $latest = $this->resolveMonth(null, $clientId);
        if ($latest === null) {
            throw new ToolError('O cliente "' . $client['name'] . '" ainda não tem nenhum lançamento.');
        }

        $to = $this->parseMonth($args['ate'] ?? null) ?? $latest;
        $from = $this->parseMonth($args['de'] ?? null) ?? (new DateTime($to . '-01'))->modify('-11 months')->format('Y-m');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $series = [];
        $previous = null;
        foreach (Dashboard::monthlyTotals($clientId, null, null, $this->p->allowedMarketplaceIds) as $row) {
            $m = (string) $row['reference_month'];
            $value = (int) $row['total_value_cents'];
            $orders = (int) $row['total_orders'];
            if ($m >= $from && $m <= $to) {
                $inProgress = $m === date('Y-m');
                // Mês em andamento usa a mesma variação proporcional do painel (evita "queda falsa").
                $variation = $inProgress
                    ? Dashboard::kpis($clientId, $m, $this->p->allowedMarketplaceIds)['variation_pct']
                    : (($previous !== null && $previous > 0) ? round((($value - $previous) / $previous) * 100, 1) : null);
                $series[] = [
                    'competencia' => $m,
                    'faturamento' => $this->money($value),
                    'pedidos' => $orders,
                    'ticket_medio' => $orders > 0 ? $this->money((int) round($value / $orders)) : null,
                    'variacao_vs_mes_anterior_pct' => $variation,
                    'mes_em_andamento' => $inProgress,
                ];
            }
            $previous = $value;
        }

        $result = [
            'cliente' => $client['name'],
            'cliente_id' => $clientId,
            'de' => $from,
            'ate' => $to,
            'meses' => $series,
            'observacao' => 'Meses fechados: variação contra o mês anterior fechado. Mês em andamento: faturamento ainda parcial e variação proporcional aos dias já lançados (igual ao painel).',
        ];

        if (!empty($args['por_marketplace'])) {
            $matrix = [];
            foreach (Dashboard::marketplaceMonthlyMatrix($clientId, null, null, $this->p->allowedMarketplaceIds) as $row) {
                $m = (string) $row['reference_month'];
                if ($m < $from || $m > $to) {
                    continue;
                }
                $matrix[$m][] = ['marketplace' => $row['name'], 'faturamento' => $this->money((int) $row['total_value_cents'])];
            }
            $result['por_marketplace'] = $matrix;
        }

        return $result;
    }

    private function comparison(array $args): array
    {
        $month = $this->resolveMonth($args['competencia'] ?? null, null);
        if ($month === null) {
            throw new ToolError('Ainda não há lançamentos na carteira.');
        }

        $filter = $this->enumArg($args, 'filtro', ['todos', 'crescendo', 'em_queda', 'sem_comparacao'], 'todos');
        $orderBy = $this->enumArg($args, 'ordenar_por', ['faturamento', 'variacao', 'pedidos', 'ticket_medio', 'nome'], 'faturamento');
        $order = $this->enumArg($args, 'ordem', ['desc', 'asc'], 'desc');
        $limit = $this->intArg($args, 'limite', self::MAX_LIST, 1, self::MAX_LIST);

        $rows = $this->comparisonRows($month);
        $activeCount = count($rows);
        $totalValue = array_sum(array_column($rows, 'total_value_cents'));
        $totalOrders = array_sum(array_column($rows, 'total_orders'));
        $growing = count(array_filter($rows, fn($r) => $r['variation_pct'] !== null && $r['variation_pct'] >= 0));
        $falling = count(array_filter($rows, fn($r) => $r['variation_pct'] !== null && $r['variation_pct'] < 0));

        $rows = array_values(array_filter($rows, fn($r) => match ($filter) {
            'crescendo' => $r['variation_pct'] !== null && $r['variation_pct'] >= 0,
            'em_queda' => $r['variation_pct'] !== null && $r['variation_pct'] < 0,
            'sem_comparacao' => $r['variation_pct'] === null,
            default => true,
        }));

        $key = ['faturamento' => 'total_value_cents', 'variacao' => 'variation_pct', 'pedidos' => 'total_orders', 'ticket_medio' => 'ticket_medio_cents', 'nome' => 'client_name'][$orderBy];
        usort($rows, function ($a, $b) use ($key, $order) {
            $va = $a[$key];
            $vb = $b[$key];
            if ($va === null && $vb === null) {
                return 0;
            }
            if ($va === null) {
                return 1;
            }
            if ($vb === null) {
                return -1;
            }
            $cmp = is_string($va) ? strcasecmp($va, $vb) : ($va <=> $vb);
            return $order === 'asc' ? $cmp : -$cmp;
        });

        $out = [];
        foreach (array_slice($rows, 0, $limit) as $r) {
            $out[] = [
                'cliente_id' => $r['client_id'],
                'cliente' => $r['client_name'],
                'faturamento' => $this->money($r['total_value_cents']),
                'participacao_na_carteira_pct' => $totalValue > 0 ? round(($r['total_value_cents'] / $totalValue) * 100, 1) : 0,
                'pedidos' => $r['total_orders'],
                'ticket_medio' => $r['ticket_medio_cents'] !== null ? $this->money($r['ticket_medio_cents']) : null,
                'variacao_vs_mes_anterior_pct' => $r['variation_pct'],
            ];
        }

        return [
            'competencia' => $month,
            'mes_em_andamento' => $month === date('Y-m'),
            'carteira' => [
                'faturamento_total' => $this->money($totalValue),
                'pedidos_total' => $totalOrders,
                'ticket_medio' => $totalOrders > 0 ? $this->money((int) round($totalValue / $totalOrders)) : null,
                'clientes_ativos' => $activeCount,
                'clientes_crescendo' => $growing,
                'clientes_em_queda' => $falling,
            ],
            'filtro' => $filter,
            'ordenado_por' => $orderBy . ' ' . $order,
            'total_retornado' => count($out),
            'clientes' => $out,
            'observacao' => $month === date('Y-m')
                ? 'Mês em andamento: a variação compara com o mesmo período proporcional do mês anterior.'
                : 'Variação de mês fechado contra o mês anterior fechado.',
        ];
    }

    private function alerts(array $args): array
    {
        $month = $this->resolveMonth($args['competencia'] ?? null, null);
        if ($month === null) {
            throw new ToolError('Ainda não há lançamentos na carteira.');
        }
        $threshold = isset($args['queda_minima_pct']) && is_numeric($args['queda_minima_pct']) ? abs((float) $args['queda_minima_pct']) : 10.0;

        $rows = $this->comparisonRows($month);

        $falling = [];
        foreach ($rows as $r) {
            if ($r['variation_pct'] !== null && $r['variation_pct'] <= -$threshold) {
                $falling[] = [
                    'cliente_id' => $r['client_id'],
                    'cliente' => $r['client_name'],
                    'variacao_pct' => $r['variation_pct'],
                    'faturamento' => $this->money($r['total_value_cents']),
                ];
            }
        }
        usort($falling, fn($a, $b) => $a['variacao_pct'] <=> $b['variacao_pct']);

        $withData = $this->clientIdsWithDataInMonth($month);
        $noEntries = [];
        foreach ($this->p->visibleClients() as $id => $client) {
            if ($client['status'] === 'active' && !isset($withData[$id])) {
                $noEntries[] = ['cliente_id' => $id, 'cliente' => $client['name']];
            }
        }

        $goalsBehind = array_values(array_filter(
            $this->goalRows($month),
            fn($g) => $g['situacao'] === 'abaixo do ritmo' || $g['situacao'] === 'não batida'
        ));

        return [
            'competencia' => $month,
            'mes_em_andamento' => $month === date('Y-m'),
            'queda_minima_considerada_pct' => $threshold,
            'clientes_em_queda' => $falling,
            'clientes_ativos_sem_lancamento_no_mes' => $noEntries,
            'metas_em_risco' => $goalsBehind,
            'resumo' => sprintf(
                '%d cliente(s) com queda de %s%% ou mais, %d sem lançamento no mês, %d meta(s) em risco.',
                count($falling),
                rtrim(rtrim(number_format($threshold, 1, ',', ''), '0'), ','),
                count($noEntries),
                count($goalsBehind)
            ),
        ];
    }

    private function goals(array $args): array
    {
        $month = $this->resolveMonth($args['competencia'] ?? null, null);
        if ($month === null) {
            throw new ToolError('Ainda não há lançamentos na carteira.');
        }

        $rows = $this->goalRows($month);

        return [
            'competencia' => $month,
            'mes_em_andamento' => $month === date('Y-m'),
            'total_com_meta' => count($rows),
            'metas' => $rows,
            'observacao' => count($rows) === 0
                ? 'Nenhum cliente visível tem meta mensal cadastrada (cadastro em Clientes > Editar > Meta de faturamento mensal).'
                : 'Ritmo esperado no mês em andamento = dias com dados lançados ÷ dias do mês.',
        ];
    }

    private function marketplaceRanking(array $args): array
    {
        $month = $this->resolveMonth($args['competencia'] ?? null, null);
        if ($month === null) {
            throw new ToolError('Ainda não há lançamentos na carteira.');
        }
        $previousMonth = Dashboard::previousMonth($month);

        $current = $this->totalsByMarketplace($month);
        $previous = $this->totalsByMarketplace($previousMonth);
        $ratio = $this->previousMonthRatio($month, $previousMonth);
        $total = array_sum(array_column($current, 'value'));

        $out = [];
        foreach ($current as $id => $row) {
            $prev = isset($previous[$id]) ? (int) round($previous[$id]['value'] * $ratio) : null;
            $out[] = [
                'marketplace' => $row['name'],
                'faturamento' => $this->money($row['value']),
                'participacao_pct' => $total > 0 ? round(($row['value'] / $total) * 100, 1) : 0,
                'pedidos' => $row['orders'],
                'ticket_medio' => $row['orders'] > 0 ? $this->money((int) round($row['value'] / $row['orders'])) : null,
                'clientes_vendendo' => $row['clients'],
                'variacao_vs_mes_anterior_pct' => ($prev !== null && $prev > 0) ? round((($row['value'] - $prev) / $prev) * 100, 1) : null,
            ];
        }

        return [
            'competencia' => $month,
            'mes_em_andamento' => $month === date('Y-m'),
            'faturamento_total' => $this->money($total),
            'marketplaces' => $out,
        ];
    }

    private function clientEntries(array $args): array
    {
        $client = $this->resolveClient($args);
        $clientId = (int) $client['id'];
        $month = $this->parseMonth($args['competencia'] ?? null);
        if (isset($args['competencia']) && trim((string) $args['competencia']) !== '' && $month === null) {
            throw new ToolError('Competência inválida. Use o formato AAAA-MM, ex: 2026-09.');
        }

        $periods = Dashboard::periodsWithEntries($clientId, null, null, $this->p->allowedMarketplaceIds);
        if ($month !== null) {
            $periods = array_filter($periods, fn($p) => $p['reference_month'] === $month);
        } else {
            $months = array_unique(array_column($periods, 'reference_month'));
            rsort($months);
            $keep = array_slice($months, 0, 3);
            $periods = array_filter($periods, fn($p) => in_array($p['reference_month'], $keep, true));
        }

        $out = [];
        foreach (array_reverse(array_values($periods)) as $period) {
            $entries = [];
            $totalValue = 0;
            $totalOrders = 0;
            foreach ($period['entries'] as $e) {
                $value = (int) $e['value_cents'];
                $orders = (int) $e['orders_count'];
                $totalValue += $value;
                $totalOrders += $orders;
                $entries[] = [
                    'marketplace' => $e['marketplace_name'],
                    'conta' => $e['account_name'],
                    'faturamento' => $this->money($value),
                    'pedidos' => $orders,
                ];
            }
            $out[] = [
                'competencia' => $period['reference_month'],
                'periodo' => $this->formatDate($period['start_date']) . ' a ' . $this->formatDate($period['end_date']),
                'rotulo' => $period['label'],
                'total_faturamento' => $this->money($totalValue),
                'total_pedidos' => $totalOrders,
                'lancamentos' => $entries,
            ];
        }

        return [
            'cliente' => $client['name'],
            'cliente_id' => $clientId,
            'total_periodos' => count($out),
            'periodos' => $out,
        ];
    }

    private function history(array $args): array
    {
        if (!$this->p->isAdmin()) {
            throw new ToolError('O histórico de alterações é restrito a administradores.');
        }

        $filters = [];
        $clientName = 'todos os clientes';
        if ($this->hasClientArg($args)) {
            $client = $this->resolveClient($args);
            $filters['client_id'] = (int) $client['id'];
            $clientName = $client['name'];
        }
        $month = $this->parseMonth($args['competencia'] ?? null);
        if ($month !== null) {
            $filters['reference_month'] = $month;
        }
        $limit = $this->intArg($args, 'limite', 30, 1, 100);

        $actions = ['create' => 'criou', 'update' => 'alterou', 'delete' => 'apagou'];
        $out = [];
        foreach (EntryHistory::list($filters, $limit) as $row) {
            $out[] = [
                'quando' => (string) $row['changed_at'],
                'quem' => $row['changed_by_name'],
                'acao' => $actions[$row['action']] ?? $row['action'],
                'cliente' => $row['client_name'],
                'competencia' => $row['reference_month'],
                'marketplace' => $row['marketplace_name'],
                'conta' => $row['account_name'],
                'faturamento_antes' => $row['old_value_cents'] !== null ? $this->money((int) $row['old_value_cents']) : null,
                'faturamento_depois' => $row['new_value_cents'] !== null ? $this->money((int) $row['new_value_cents']) : null,
                'pedidos_antes' => $row['old_orders_count'] !== null ? (int) $row['old_orders_count'] : null,
                'pedidos_depois' => $row['new_orders_count'] !== null ? (int) $row['new_orders_count'] : null,
            ];
        }

        return ['filtro_cliente' => $clientName, 'filtro_competencia' => $month, 'total' => count($out), 'alteracoes' => $out];
    }

    /** Busca no formato do conector do ChatGPT: devolve {results: [{id, title, url}]}. */
    private function search(array $args): array
    {
        $query = $this->normalize((string) ($args['query'] ?? ''));
        $latest = $this->resolveMonth(null, null);
        $results = [];

        foreach ($this->p->visibleClients() as $id => $client) {
            if ($query !== '' && !str_contains($this->normalize($client['name']), $query) && !str_contains($query, $this->normalize($client['name']))) {
                continue;
            }
            $results[] = [
                'id' => 'cliente:' . $id,
                'title' => $client['name'] . ' — resumo de faturamento',
                'url' => $this->absoluteUrl('/clients/' . $id . '/dashboard'),
            ];
            if (count($results) >= 10) {
                break;
            }
        }

        if ($latest !== null && !$this->p->isClientUser()) {
            $generic = $query === '' || empty($results) || preg_match('/carteira|todos|clientes|comparativo|ranking|geral|queda|cresc/', $query);
            if ($generic) {
                $results[] = ['id' => 'carteira:' . $latest, 'title' => 'Comparativo da carteira — ' . $latest, 'url' => $this->absoluteUrl('/dashboard/comparativo')];
            }
            if ($generic || preg_match('/marketplace|canal|canais|shopee|mercado|shein|tiktok|amazon/', $query)) {
                $results[] = ['id' => 'marketplaces:' . $latest, 'title' => 'Ranking de marketplaces — ' . $latest, 'url' => $this->absoluteUrl('/dashboard/comparativo')];
            }
        }

        return ['results' => $results];
    }

    /** Documento completo no formato do conector do ChatGPT: {id, title, text, url, metadata}. */
    private function fetch(array $args): array
    {
        $id = trim((string) ($args['id'] ?? ''));

        if (preg_match('/^cliente:(\d+)(?::(\d{4}-\d{2}))?$/', $id, $m)) {
            $client = $this->resolveClient(['cliente_id' => (int) $m[1]]);
            $month = $this->resolveMonth($m[2] ?? null, (int) $client['id']);
            if ($month === null) {
                throw new ToolError('O cliente "' . $client['name'] . '" ainda não tem nenhum lançamento.');
            }
            $summary = $this->buildClientSummary($client, $month);

            return [
                'id' => $id,
                'title' => $client['name'] . ' — ' . $month,
                'text' => $this->summaryToText($summary),
                'url' => $this->absoluteUrl('/clients/' . (int) $client['id'] . '/dashboard?month=' . $month),
                'metadata' => ['cliente_id' => (int) $client['id'], 'competencia' => $month],
            ];
        }

        if (preg_match('/^carteira:(\d{4}-\d{2})$/', $id, $m)) {
            $data = $this->comparison(['competencia' => $m[1]]);
            $lines = ['Comparativo da carteira — ' . $m[1], 'Faturamento total: ' . $data['carteira']['faturamento_total']['texto'],
                'Clientes crescendo: ' . $data['carteira']['clientes_crescendo'] . ' | em queda: ' . $data['carteira']['clientes_em_queda'], ''];
            foreach ($data['clientes'] as $c) {
                $lines[] = sprintf('- %s: %s (%s%% da carteira), %d pedidos, variação %s',
                    $c['cliente'], $c['faturamento']['texto'], $c['participacao_na_carteira_pct'], $c['pedidos'],
                    $c['variacao_vs_mes_anterior_pct'] === null ? 'sem comparação' : $c['variacao_vs_mes_anterior_pct'] . '%');
            }

            return ['id' => $id, 'title' => 'Comparativo da carteira — ' . $m[1], 'text' => implode("\n", $lines),
                'url' => $this->absoluteUrl('/dashboard/comparativo?month=' . $m[1]), 'metadata' => ['competencia' => $m[1]]];
        }

        if (preg_match('/^marketplaces:(\d{4}-\d{2})$/', $id, $m)) {
            $data = $this->marketplaceRanking(['competencia' => $m[1]]);
            $lines = ['Ranking de marketplaces — ' . $m[1], 'Faturamento total: ' . $data['faturamento_total']['texto'], ''];
            foreach ($data['marketplaces'] as $mp) {
                $lines[] = sprintf('- %s: %s (%s%%), %d pedidos, %d clientes vendendo',
                    $mp['marketplace'], $mp['faturamento']['texto'], $mp['participacao_pct'], $mp['pedidos'], $mp['clientes_vendendo']);
            }

            return ['id' => $id, 'title' => 'Ranking de marketplaces — ' . $m[1], 'text' => implode("\n", $lines),
                'url' => $this->absoluteUrl('/dashboard/comparativo?month=' . $m[1]), 'metadata' => ['competencia' => $m[1]]];
        }

        throw new ToolError('Id inválido. Use um id retornado pela ferramenta search (ex: "cliente:12").');
    }

    // ------------------------------------------------------------------
    // Montagem de dados
    // ------------------------------------------------------------------

    private function buildClientSummary(array $client, string $month): array
    {
        $clientId = (int) $client['id'];
        $kpis = Dashboard::kpis($clientId, $month, $this->p->allowedMarketplaceIds);
        $total = (int) $kpis['total_value_cents'];

        $variationNote = null;
        if ($kpis['variation_pct'] === null) {
            $variationNote = 'Sem dados do mês anterior para comparar.';
        } elseif (!empty($kpis['variation_is_projected'])) {
            $variationNote = !empty($kpis['variation_cutoff_day'])
                ? 'Mês em andamento: dados até o dia ' . (int) $kpis['variation_cutoff_day'] . ', comparados aos primeiros ' . (int) $kpis['variation_cutoff_day'] . ' dias do mês anterior (proporcional).'
                : 'Mês em andamento: comparado proporcionalmente ao mesmo período do mês anterior.';
        }

        $byMarketplace = [];
        foreach ($kpis['marketplace_breakdown'] as $row) {
            $byMarketplace[] = [
                'marketplace' => $row['name'],
                'faturamento' => $this->money((int) $row['total_value_cents']),
                'participacao_pct' => $total > 0 ? round(((int) $row['total_value_cents'] / $total) * 100, 1) : 0,
                'pedidos' => (int) $row['total_orders'],
                'ticket_medio' => $row['ticket_medio_cents'] !== null ? $this->money((int) $row['ticket_medio_cents']) : null,
            ];
        }

        $goal = Client::monthlyGoalCents($clientId);
        $goalInfo = null;
        if ($goal !== null && $goal > 0) {
            $goalInfo = [
                'meta' => $this->money($goal),
                'atingido_pct' => round(($total / $goal) * 100, 1),
                'falta' => $this->money(max(0, $goal - $total)),
                'batida' => $total >= $goal,
            ];
        }

        return [
            'cliente' => $client['name'],
            'cliente_id' => $clientId,
            'status' => $client['status'] === 'active' ? 'ativo' : 'pausado',
            'competencia' => $month,
            'mes_em_andamento' => $month === date('Y-m'),
            'faturamento' => $this->money($total),
            'pedidos' => (int) $kpis['total_orders'],
            'ticket_medio' => $kpis['ticket_medio_cents'] !== null ? $this->money((int) $kpis['ticket_medio_cents']) : null,
            'variacao_vs_mes_anterior_pct' => $kpis['variation_pct'],
            'observacao_variacao' => $variationNote,
            'melhor_marketplace' => $kpis['best_marketplace']
                ? ['marketplace' => $kpis['best_marketplace']['name'], 'faturamento' => $this->money((int) $kpis['best_marketplace']['total_value_cents'])]
                : null,
            'maior_queda_marketplace' => $kpis['worst_marketplace']
                ? ['marketplace' => $kpis['worst_marketplace']['name'], 'faturamento' => $this->money((int) $kpis['worst_marketplace']['total_value_cents'])]
                : null,
            'meta_mensal' => $goalInfo,
            'por_marketplace' => $byMarketplace,
            'link_painel' => $this->absoluteUrl('/clients/' . $clientId . '/dashboard?month=' . $month),
        ];
    }

    private function summaryToText(array $s): string
    {
        $lines = [
            $s['cliente'] . ' — competência ' . $s['competencia'] . ($s['mes_em_andamento'] ? ' (mês em andamento)' : ''),
            'Faturamento: ' . $s['faturamento']['texto'],
            'Pedidos: ' . $s['pedidos'],
            'Ticket médio: ' . ($s['ticket_medio']['texto'] ?? '—'),
            'Variação vs. mês anterior: ' . ($s['variacao_vs_mes_anterior_pct'] === null ? '—' : $s['variacao_vs_mes_anterior_pct'] . '%'),
        ];
        if ($s['observacao_variacao']) {
            $lines[] = '(' . $s['observacao_variacao'] . ')';
        }
        if ($s['meta_mensal']) {
            $lines[] = 'Meta mensal: ' . $s['meta_mensal']['meta']['texto'] . ' — atingido ' . $s['meta_mensal']['atingido_pct'] . '%, falta ' . $s['meta_mensal']['falta']['texto'];
        }
        if ($s['melhor_marketplace']) {
            $lines[] = 'Melhor marketplace: ' . $s['melhor_marketplace']['marketplace'] . ' (' . $s['melhor_marketplace']['faturamento']['texto'] . ')';
        }
        if ($s['maior_queda_marketplace']) {
            $lines[] = 'Maior queda: ' . $s['maior_queda_marketplace']['marketplace'];
        }
        $lines[] = '';
        $lines[] = 'Por marketplace:';
        foreach ($s['por_marketplace'] as $mp) {
            $lines[] = sprintf('- %s: %s (%s%%), %d pedidos', $mp['marketplace'], $mp['faturamento']['texto'], $mp['participacao_pct'], $mp['pedidos']);
        }

        return implode("\n", $lines);
    }

    /** Linhas do comparativo restritas aos clientes visíveis (já com variação proporcional no mês em andamento). */
    private function comparisonRows(string $month): array
    {
        $visible = $this->p->visibleClients();
        $rows = Dashboard::clientComparison($month, $this->p->allowedMarketplaceIds);

        return array_values(array_filter($rows, fn($r) => isset($visible[(int) $r['client_id']])));
    }

    private function goalRows(string $month): array
    {
        $values = [];
        foreach ($this->comparisonRows($month) as $r) {
            $values[(int) $r['client_id']] = (int) $r['total_value_cents'];
        }

        $expectedPct = 100.0;
        if ($month === date('Y-m')) {
            $cutoff = $this->cutoffDay($month, array_keys($this->p->visibleClients()));
            $expectedPct = round(($cutoff / (int) date('t')) * 100, 1);
        }

        $rows = [];
        foreach ($this->p->visibleClients() as $id => $client) {
            if ($client['status'] !== 'active') {
                continue;
            }
            $goal = Client::monthlyGoalCents($id);
            if ($goal === null || $goal <= 0) {
                continue;
            }
            $done = $values[$id] ?? 0;
            $pct = round(($done / $goal) * 100, 1);
            $situation = $pct >= 100 ? 'batida' : ($month === date('Y-m') ? ($pct >= $expectedPct ? 'no ritmo' : 'abaixo do ritmo') : 'não batida');

            $rows[] = [
                'cliente_id' => $id,
                'cliente' => $client['name'],
                'meta' => $this->money($goal),
                'realizado' => $this->money($done),
                'atingido_pct' => $pct,
                'ritmo_esperado_pct' => $expectedPct,
                'falta' => $this->money(max(0, $goal - $done)),
                'situacao' => $situation,
            ];
        }
        usort($rows, fn($a, $b) => $b['atingido_pct'] <=> $a['atingido_pct']);

        return $rows;
    }

    /** @return array<int, array{name:string, value:int, orders:int, clients:int}> chave = marketplace_id */
    private function totalsByMarketplace(string $month): array
    {
        $clientIds = array_keys($this->p->visibleClients());
        if (empty($clientIds)) {
            return [];
        }

        $sql = 'SELECT m.id, m.name, COALESCE(SUM(e.value_cents), 0) AS total_value, COALESCE(SUM(e.orders_count), 0) AS total_orders,
                       COUNT(DISTINCT p.client_id) AS clients
                FROM entries e
                INNER JOIN periods p ON p.id = e.period_id
                INNER JOIN marketplaces m ON m.id = e.marketplace_id
                WHERE p.reference_month = ? AND p.client_id IN (' . implode(',', array_fill(0, count($clientIds), '?')) . ')';
        $params = array_merge([$month], $clientIds);
        if ($this->p->allowedMarketplaceIds !== null) {
            $sql .= ' AND e.marketplace_id IN (' . implode(',', array_fill(0, count($this->p->allowedMarketplaceIds), '?')) . ')';
            $params = array_merge($params, $this->p->allowedMarketplaceIds);
        }
        $sql .= ' GROUP BY m.id, m.name HAVING total_value > 0 OR total_orders > 0 ORDER BY total_value DESC';

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['id']] = [
                'name' => $row['name'],
                'value' => (int) $row['total_value'],
                'orders' => (int) $row['total_orders'],
                'clients' => (int) $row['clients'],
            ];
        }

        return $out;
    }

    /** Fração do mês anterior usada na comparação: 1 para mês fechado, proporcional para o mês em andamento. */
    private function previousMonthRatio(string $month, string $previousMonth): float
    {
        if ($month !== date('Y-m')) {
            return 1.0;
        }
        $daysInPrevious = (int) (new DateTime($previousMonth . '-01'))->format('t');
        $cutoff = min($this->cutoffDay($month, array_keys($this->p->visibleClients())), $daysInPrevious);

        return $cutoff >= $daysInPrevious ? 1.0 : $cutoff / $daysInPrevious;
    }

    /** Último dia com lançamento no mês (limitado a hoje) entre os clientes informados. */
    private function cutoffDay(string $month, array $clientIds): int
    {
        $today = (int) date('j');
        if (empty($clientIds)) {
            return $today;
        }

        $stmt = Database::connection()->prepare(
            'SELECT MAX(end_date) FROM periods WHERE reference_month = ? AND client_id IN (' . implode(',', array_fill(0, count($clientIds), '?')) . ')'
        );
        $stmt->execute(array_merge([$month], $clientIds));
        $maxEnd = $stmt->fetchColumn();
        if (!$maxEnd) {
            return $today;
        }

        $endDate = new DateTime((string) $maxEnd);
        $todayDate = new DateTime('today');

        return (int) min($endDate, $todayDate)->format('j');
    }

    /** @return array<int, true> */
    private function clientIdsWithDataInMonth(string $month): array
    {
        $stmt = Database::connection()->prepare('SELECT DISTINCT client_id FROM periods WHERE reference_month = :month');
        $stmt->execute(['month' => $month]);

        $ids = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $ids[(int) $id] = true;
        }

        return $ids;
    }

    /** @return array<int, string[]> nomes dos marketplaces (contas ativas) por cliente */
    private function marketplaceNamesByClient(): array
    {
        $rows = Database::connection()->query(
            'SELECT DISTINCT cma.client_id, m.id AS marketplace_id, m.name
             FROM client_marketplace_accounts cma
             INNER JOIN marketplaces m ON m.id = cma.marketplace_id
             WHERE cma.is_active = 1
             ORDER BY m.name'
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            if ($this->p->allowedMarketplaceIds !== null && !in_array((int) $row['marketplace_id'], $this->p->allowedMarketplaceIds, true)) {
                continue;
            }
            $out[(int) $row['client_id']][] = $row['name'];
        }

        return $out;
    }

    /** @param int[] $ids */
    private function marketplaceNames(array $ids): array
    {
        $names = [];
        foreach (Marketplace::all() as $mp) {
            if (in_array((int) $mp['id'], $ids, true)) {
                $names[] = $mp['name'];
            }
        }

        return $names;
    }

    // ------------------------------------------------------------------
    // Argumentos e formatação
    // ------------------------------------------------------------------

    private function def(string $name, string $title, string $description, array $properties, array $extra = []): array
    {
        $schema = [
            'type' => 'object',
            'properties' => empty($properties) ? new \stdClass() : $properties,
            'additionalProperties' => false,
        ];
        if (!empty($extra['required'])) {
            $schema['required'] = $extra['required'];
        }

        return [
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => [
                'title' => $title,
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ],
        ];
    }

    private function hasClientArg(array $args): bool
    {
        return !empty($args['cliente_id']) || trim((string) ($args['cliente'] ?? '')) !== '';
    }

    private function resolveClient(array $args): array
    {
        $visible = $this->p->visibleClients();

        if (!empty($args['cliente_id'])) {
            $id = (int) $args['cliente_id'];
            if (!isset($visible[$id])) {
                throw new ToolError('Cliente ' . $id . ' não encontrado (ou sem permissão para ver). Use listar_clientes para ver os IDs.');
            }
            return Client::find($id) ?? $visible[$id];
        }

        $query = $this->normalize((string) ($args['cliente'] ?? ''));
        if ($query === '') {
            if ($this->p->isClientUser() && count($visible) === 1) {
                return Client::find((int) array_key_first($visible)) ?? reset($visible);
            }
            throw new ToolError('Informe o cliente: cliente_id (número) ou cliente (nome).');
        }

        $exact = [];
        $partial = [];
        foreach ($visible as $id => $client) {
            $name = $this->normalize($client['name']);
            if ($name === $query) {
                $exact[] = $client;
            } elseif (str_contains($name, $query)) {
                $partial[] = $client;
            }
        }

        $matches = !empty($exact) ? $exact : $partial;
        if (count($matches) === 1) {
            return Client::find((int) $matches[0]['id']) ?? $matches[0];
        }
        if (count($matches) > 1) {
            $options = array_map(fn($c) => $c['name'] . ' (id ' . (int) $c['id'] . ')', array_slice($matches, 0, 15));
            throw new ToolError('Mais de um cliente corresponde a "' . $args['cliente'] . '": ' . implode(', ', $options) . '. Repita usando cliente_id.');
        }

        throw new ToolError('Nenhum cliente encontrado com o nome "' . $args['cliente'] . '". Use listar_clientes para ver os nomes.');
    }

    /** Competência pedida (validada) ou a mais recente com dados (do cliente ou da carteira visível). */
    private function resolveMonth(?string $input, ?int $clientId): ?string
    {
        if ($input !== null && trim($input) !== '') {
            $month = $this->parseMonth($input);
            if ($month === null) {
                throw new ToolError('Competência inválida: "' . $input . '". Use o formato AAAA-MM, ex: 2026-09.');
            }
            return $month;
        }

        return $this->monthsForScope($clientId)[0] ?? null;
    }

    /** @return string[] competências desc */
    private function monthsForScope(?int $clientId): array
    {
        if ($clientId !== null) {
            return Dashboard::referenceMonths($clientId);
        }
        if ($this->p->isClientUser() && $this->p->clientId !== null) {
            return Dashboard::referenceMonths($this->p->clientId);
        }

        $clientIds = array_keys($this->p->visibleClients());
        if (empty($clientIds)) {
            return [];
        }
        $stmt = Database::connection()->prepare(
            'SELECT DISTINCT reference_month FROM periods WHERE client_id IN (' . implode(',', array_fill(0, count($clientIds), '?')) . ') ORDER BY reference_month DESC'
        );
        $stmt->execute($clientIds);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Aceita 2026-09, 2026/09, 09/2026, 09-2026, 2026-9. */
    private function parseMonth(mixed $input): ?string
    {
        if (!is_string($input) || trim($input) === '') {
            return null;
        }
        $s = trim($input);
        if (preg_match('/^(\d{4})[-\/](\d{1,2})$/', $s, $m)) {
            [$y, $mo] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^(\d{1,2})[-\/](\d{4})$/', $s, $m)) {
            [$y, $mo] = [(int) $m[2], (int) $m[1]];
        } else {
            return null;
        }
        if ($mo < 1 || $mo > 12 || $y < 2000 || $y > 2100) {
            return null;
        }

        return sprintf('%04d-%02d', $y, $mo);
    }

    private function enumArg(array $args, string $key, array $allowed, string $default): string
    {
        $value = $args[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new ToolError('Valor inválido para "' . $key . '". Use: ' . implode(', ', $allowed) . '.');
        }

        return $value;
    }

    private function intArg(array $args, string $key, int $default, int $min, int $max): int
    {
        if (!isset($args[$key]) || $args[$key] === '') {
            return $default;
        }
        if (!is_numeric($args[$key])) {
            throw new ToolError('"' . $key . '" precisa ser um número.');
        }

        return max($min, min($max, (int) $args[$key]));
    }

    /** Valor monetário com número (em reais) e texto formatado, pra IA calcular e exibir sem erro. */
    private function money(int $cents): array
    {
        return ['reais' => round($cents / 100, 2), 'texto' => Format::centsToBrl($cents)];
    }

    private function formatDate(?string $date): string
    {
        return $date ? date('d/m/Y', strtotime($date)) : '—';
    }

    private function normalize(string $text): string
    {
        return str_replace('-', ' ', Client::slugify($text));
    }

    private function absoluteUrl(string $path): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));

        return ($https ? 'https' : 'http') . '://' . $host . Url::to($path);
    }
}
