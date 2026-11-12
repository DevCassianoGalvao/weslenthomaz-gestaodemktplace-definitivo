<?php
/**
 * @var bool $supported
 * @var array $tokens
 * @var array $log
 * @var array $users
 * @var int|null $currentUserId
 * @var string $endpointUrl
 * @var array|null $newToken
 * @var array $errors
 * @var array $old
 */
use App\Core\Icon;

$e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$roleLabels = ['admin' => 'Administrador', 'operator' => 'Colaborador', 'client' => 'Cliente'];
$selectedUser = (int) ($old['user_id'] ?? $currentUserId);
$fmtDate = fn($d) => $d ? date('d/m/Y H:i', strtotime((string) $d)) : '—';
$toolLabels = [
    'informacoes_acesso' => 'Informações do acesso',
    'listar_clientes' => 'Listar clientes',
    'listar_marketplaces' => 'Listar marketplaces',
    'listar_competencias' => 'Listar competências',
    'resumo_cliente' => 'Resumo do cliente',
    'evolucao_cliente' => 'Evolução do cliente',
    'comparativo_clientes' => 'Comparativo entre clientes',
    'alertas_carteira' => 'Alertas da carteira',
    'metas_clientes' => 'Metas',
    'ranking_marketplaces' => 'Ranking de marketplaces',
    'lancamentos_cliente' => 'Lançamentos do cliente',
    'historico_alteracoes' => 'Histórico de alterações',
    'search' => 'Busca',
    'fetch' => 'Abrir relatório',
];
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Integração IA - Painel de métricas Gestor Weslen</title>
    <?php require __DIR__ . '/../partials/head-assets.php'; ?>
</head>
<body>
    <div class="app-shell">
        <?php $active = 'ai'; require __DIR__ . '/../partials/sidebar.php'; ?>
        <main class="app-main"><?php require __DIR__ . '/../partials/topbar.php'; ?>
            <div class="content">
                <div class="content-header">
                    <div>
                        <div class="eyebrow">ChatGPT · Claude · MCP</div>
                        <h1><span class="page-icon"><?= Icon::svg('sparkles', 20) ?></span>Integração IA</h1>
                    </div>
                </div>

                <p class="text-muted" style="max-width:760px;margin-top:-8px;">
                    Conecte o painel ao ChatGPT ou ao Claude e pergunte em português: "quanto a Madame Oliver faturou em setembro?",
                    "quais clientes estão em queda?", "qual marketplace mais vende?". A IA consulta o sistema em tempo real.
                    <strong style="color:var(--accent-primary);">Somente leitura</strong> — a IA não consegue lançar, editar nem apagar nada.
                </p>

                <?php if (!$supported): ?>
                    <div class="alert-error" style="max-width:760px;">
                        A Integração IA ainda não foi instalada no banco. Abra uma vez
                        <strong>/migrate-mcp-tokens.php</strong> no navegador (mesmo processo das outras migrations) e volte aqui.
                    </div>
                <?php else: ?>

                    <?php if (($_GET['revoked'] ?? '') === '1'): ?>
                        <div class="alert-success">Chave revogada. Quem usava essa chave perdeu o acesso imediatamente.</div>
                    <?php endif; ?>

                    <?php if ($newToken): ?>
                        <div class="mcp-new-token">
                            <div class="mcp-new-token-head">
                                <span class="kpi-icon kpi-icon-positive"><?= Icon::svg('check-circle', 17) ?></span>
                                <div>
                                    <strong>Chave "<?= $e($newToken['name']) ?>" criada</strong>
                                    <div class="text-muted">Copie agora: por segurança ela <u>não aparece de novo</u>. Se perder, é só revogar e criar outra.</div>
                                </div>
                            </div>
                            <label class="mcp-label">URL de conexão (cole no ChatGPT ou no Claude)</label>
                            <div class="mcp-copy">
                                <input type="text" readonly value="<?= $e($newToken['url']) ?>" id="mcp-new-url" onclick="this.select()">
                                <button type="button" class="btn" style="width:auto;" data-copy="mcp-new-url">Copiar</button>
                            </div>
                            <p class="text-muted" style="margin:10px 0 0;">Essa URL funciona como uma senha: quem tiver ela consegue consultar os dados. Não publique nem mande em grupo.</p>
                        </div>
                    <?php endif; ?>

                    <div class="section-title">Criar chave de acesso</div>
                    <form class="form-card" method="post" action="<?= url('/integracao-ia') ?>">
                        <?= \App\Core\Csrf::field() ?>
                        <div class="form-grid">
                            <div class="field">
                                <label for="name">Nome da chave</label>
                                <input type="text" id="name" name="name" maxlength="120" value="<?= $e($old['name'] ?? '') ?>" placeholder="ex: ChatGPT do Weslen" required>
                                <?php if (!empty($errors['name'])): ?><div class="field-error"><?= $e($errors['name']) ?></div><?php endif; ?>
                            </div>
                            <div class="field">
                                <label for="user_id">A IA vai enxergar o mesmo que</label>
                                <select id="user_id" name="user_id">
                                    <?php foreach ($users as $u): ?>
                                        <option value="<?= (int) $u['id'] ?>" <?= (int) $u['id'] === $selectedUser ? 'selected' : '' ?>>
                                            <?= $e($u['name']) ?> — <?= $e($roleLabels[$u['role']] ?? $u['role']) ?><?= $u['client_name'] ? ' (' . $e($u['client_name']) . ')' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if (!empty($errors['user_id'])): ?><div class="field-error"><?= $e($errors['user_id']) ?></div><?php endif; ?>
                            </div>
                            <div class="field" style="grid-column:1 / -1;">
                                <label>Permissão</label>
                                <div class="mcp-scope">
                                    <span class="badge badge-active"><span class="badge-dot"></span>Somente leitura</span>
                                    <span class="text-muted">Consulta faturamento, pedidos, metas, comparativos e histórico. Lançamento automático por IA fica para a próxima etapa.</span>
                                </div>
                            </div>
                        </div>
                        <p class="text-muted" style="margin:0;">
                            A chave herda as permissões do usuário escolhido: um colaborador restrito a TikTok só vê TikTok; um usuário de cliente só vê o próprio cliente.
                        </p>
                        <div class="form-actions"><button type="submit" class="btn">Gerar chave</button></div>
                    </form>

                    <div class="section-title">Chaves</div>
                    <table>
                        <thead>
                            <tr><th>Nome</th><th>Age como</th><th>Criada</th><th>Último uso</th><th>Consultas</th><th>Status</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tokens as $t): ?>
                                <tr>
                                    <td><strong><?= $e($t['name']) ?></strong><div class="text-muted" style="font-family:var(--font-mono);font-size:.72rem;"><?= $e($t['token_prefix']) ?>…</div></td>
                                    <td><?= $e($t['user_name']) ?> <span class="text-muted">(<?= $e($roleLabels[$t['user_role']] ?? $t['user_role']) ?>)</span></td>
                                    <td><?= $e($fmtDate($t['created_at'])) ?></td>
                                    <td><?= $e($fmtDate($t['last_used_at'])) ?></td>
                                    <td><?= (int) $t['request_count'] ?></td>
                                    <td>
                                        <?php if ($t['revoked_at']): ?>
                                            <span class="badge badge-delete"><span class="badge-dot"></span>Revogada</span>
                                        <?php else: ?>
                                            <span class="badge badge-active"><span class="badge-dot"></span>Ativa</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!$t['revoked_at']): ?>
                                            <form method="post" action="<?= url('/integracao-ia/' . (int) $t['id'] . '/revogar') ?>" onsubmit="return confirm('Revogar esta chave? Quem usa essa chave perde o acesso na hora.');">
                                                <?= \App\Core\Csrf::field() ?>
                                                <button type="submit" class="btn-secondary" style="color:var(--danger);">Revogar</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($tokens)): ?>
                                <tr><td colspan="7" class="text-muted">Nenhuma chave criada ainda.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>

                    <div class="section-title">Como conectar</div>
                    <div class="mcp-guides">
                        <details class="month-group" open>
                            <summary><span>Claude (claude.ai e app desktop)</span><span class="text-muted">~1 min</span></summary>
                            <ol class="mcp-steps">
                                <li>Abra o Claude e vá em <strong>Configurações → Conectores</strong>.</li>
                                <li>Clique em <strong>Adicionar conector personalizado</strong>.</li>
                                <li>Nome: <em>Painel Gestor Weslen</em>. URL: cole a <strong>URL de conexão</strong> gerada acima. Deixe os campos de OAuth em branco.</li>
                                <li>Clique em <strong>Adicionar</strong>. Numa conversa, ative o conector no menu de ferramentas (ícone abaixo da caixa de texto).</li>
                                <li>Pergunte: <em>"Quais clientes estão em queda este mês?"</em></li>
                            </ol>
                            <p class="text-muted mcp-note">Em planos Team/Enterprise, quem adiciona conectores personalizados é o dono da organização.</p>
                        </details>
                        <details class="month-group">
                            <summary><span>ChatGPT</span><span class="text-muted">~2 min</span></summary>
                            <ol class="mcp-steps">
                                <li>No ChatGPT (navegador), vá em <strong>Configurações → Apps e Conectores → Configurações avançadas</strong> e ative o <strong>Modo desenvolvedor</strong>.</li>
                                <li>Volte em <strong>Apps e Conectores</strong> e clique em <strong>Criar</strong>.</li>
                                <li>Nome: <em>Painel Gestor Weslen</em>. URL do servidor MCP: cole a <strong>URL de conexão</strong>. Autenticação: <strong>Sem autenticação</strong> (a chave já está na URL).</li>
                                <li>Marque que confia no aplicativo e clique em <strong>Criar</strong>.</li>
                                <li>Numa conversa, clique em <strong>+</strong> → <strong>Mais</strong> → <strong>Modo desenvolvedor</strong> e ative o conector. Depois é só perguntar.</li>
                            </ol>
                            <p class="text-muted mcp-note">Disponível nos planos pagos do ChatGPT. Os nomes dos menus podem mudar um pouco conforme a versão.</p>
                        </details>
                        <details class="month-group">
                            <summary><span>Claude Code, Cursor e outros (avançado)</span><span class="text-muted">terminal</span></summary>
                            <ol class="mcp-steps">
                                <li>Claude Code: <code>claude mcp add --transport http painel-weslen "URL_DE_CONEXAO"</code></li>
                                <li>Ou use o endpoint <code><?= $e($endpointUrl) ?></code> com o header <code>Authorization: Bearer CHAVE</code>.</li>
                            </ol>
                        </details>
                    </div>

                    <div class="section-title">O que dá pra perguntar</div>
                    <div class="mcp-examples">
                        <span>"Resumo da Madame Oliver em setembro"</span>
                        <span>"Quais clientes caíram mais de 15%?"</span>
                        <span>"Qual marketplace mais vendeu no mês?"</span>
                        <span>"Quem está abaixo da meta?"</span>
                        <span>"Evolução da F7 New nos últimos 6 meses"</span>
                        <span>"Quem ainda não teve lançamento este mês?"</span>
                        <span>"Ranking dos 10 clientes por ticket médio"</span>
                        <span>"Quem alterou os valores da Elite ontem?"</span>
                    </div>

                    <div class="section-title">Últimas consultas da IA</div>
                    <table>
                        <thead><tr><th>Quando</th><th>Chave</th><th>Consulta</th><th>Resultado</th></tr></thead>
                        <tbody>
                            <?php foreach ($log as $row): ?>
                                <tr>
                                    <td><?= $e($fmtDate($row['created_at'])) ?></td>
                                    <td><?= $e($row['token_name']) ?></td>
                                    <td><?= $e($toolLabels[$row['tool']] ?? $row['tool']) ?></td>
                                    <td>
                                        <?php if ((int) $row['success'] === 1): ?>
                                            <span class="badge badge-active"><span class="badge-dot"></span>OK</span>
                                        <?php else: ?>
                                            <span class="badge badge-paused"><span class="badge-dot"></span>Recusada</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($log)): ?>
                                <tr><td colspan="4" class="text-muted">Nenhuma consulta ainda.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </main>
    </div>
    <script>
        document.querySelectorAll('[data-copy]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.getAttribute('data-copy'));
                if (!input) return;
                input.select();
                var done = function () { btn.textContent = 'Copiado!'; setTimeout(function () { btn.textContent = 'Copiar'; }, 1800); };
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
                } else {
                    document.execCommand('copy');
                    done();
                }
            });
        });
    </script>
</body>
</html>
