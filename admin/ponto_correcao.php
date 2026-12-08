<?php
// Correção de ponto EM MASSA por colaborador: escolhe pessoa + período + horário
// padrão -> prévia editável dia a dia -> aplicar (com backup e "desfazer").
require_once __DIR__ . '/_auth.php';
require_once 'model_ponto.php';

if (!ponto_pronto($pdo)) { header('Location: ponto.php'); exit; }

$pessoas = ponto_pessoas($pdo, false);
$id      = (int) ($_GET['id'] ?? 0);
$pessoa  = null;
foreach ($pessoas as $p) { if ($p['id'] === $id) { $pessoa = $p; } }

// Período: padrão = mês informado (?mes=) ou o mês atual, até ontem/hoje.
$mesRef = (string) ($_GET['mes'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $mesRef)) { $mesRef = date('Y-m'); }
$ini = (string) ($_GET['de']  ?? "$mesRef-01");
$fim = (string) ($_GET['ate'] ?? min(date('Y-m-t', strtotime("$mesRef-01")), date('Y-m-d')));
$ok  = function ($d) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d); };
if (!$ok($ini)) { $ini = "$mesRef-01"; }
if (!$ok($fim)) { $fim = date('Y-m-d'); }
if ($fim < $ini) { [$ini, $fim] = [$fim, $ini]; }

// Horário padrão: sugere o previsto de segunda da jornada, senão 08:00–17:00.
$sugE = ($pessoa['e_seg'] ?? '') ?: '08:00';
$sugS = ($pessoa['s_seg'] ?? '') ?: '17:00';
$entrada = (string) ($_GET['entrada'] ?? $sugE);
$saida   = (string) ($_GET['saida']   ?? $sugS);
$almS    = (string) ($_GET['almoco_saida'] ?? '');
$almV    = (string) ($_GET['almoco_volta'] ?? '');
$modo    = (string) ($_GET['modo'] ?? 'problemas');
$gerar   = isset($_GET['gerar']);

// Dias da semana: padrão = os que têm jornada esperada (> 0h); sem meta -> seg a sex.
if (isset($_GET['sem'])) {
    $semana = array_map('intval', (array) $_GET['sem']);
} elseif ($pessoa && !empty($pessoa['tem_meta'])) {
    $semana = [];
    foreach (PONTO_DIAS_SUF as $w => $suf) { if ((float) $pessoa['h_' . $suf] > 0) { $semana[] = $w; } }
} else {
    $semana = [1, 2, 3, 4, 5];
}
$pularEsp     = $gerar ? !empty($_GET['pular_especiais']) : true;
$usarPrevisto = $gerar ? !empty($_GET['usar_previsto']) : !empty($pessoa['jornada_fixa']);

$erro = null; $linhas = [];
if ($gerar && $pessoa) {
    $nDias = (int) round((strtotime($fim) - strtotime($ini)) / 86400) + 1;
    if ($nDias > PONTO_CORRECAO_MAX_DIAS) {
        $erro = 'Período grande demais: ' . $nDias . ' dias (máx. ' . PONTO_CORRECAO_MAX_DIAS . ').';
    } elseif (!ponto_hora_ok($entrada) || !ponto_hora_ok($saida) || $entrada >= $saida) {
        $erro = 'Informe entrada e saída válidas (saída depois da entrada).';
    } else {
        $linhas = ponto_correcao_previa($pdo, $pessoa, $ini, $fim, [
            'entrada' => $entrada, 'saida' => $saida, 'almoco_saida' => $almS, 'almoco_volta' => $almV,
            'dias_semana' => $semana, 'pular_especiais' => $pularEsp, 'usar_previsto' => $usarPrevisto, 'modo' => $modo,
        ]);
    }
}
$backups = ponto_correcao_backups($pessoa ? $pessoa['id'] : 0, 10);

$flash = $_SESSION['estoque_flash'] ?? null;
unset($_SESSION['estoque_flash']);

$page_title = 'Ponto · Correção em massa';
$active = 'ponto';
require __DIR__ . '/_header.php';
$h = function ($v) { return htmlspecialchars((string) $v); };
?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h1 class="mb-0">Correção de ponto em massa</h1>
                <div class="text-muted">Substitui as batidas de vários dias de uma pessoa por um horário padrão. Sempre com prévia e backup.</div>
            </div>
            <div class="d-flex gap-2">
                <?php if ($pessoa): ?>
                    <a href="ponto_funcionario.php?id=<?= $pessoa['id'] ?>&mes=<?= $h(substr($ini, 0, 7)) ?>" class="btn btn-outline-secondary btn-sm">Espelho de <?= $h($pessoa['nome']) ?></a>
                <?php endif; ?>
                <a href="ponto.php" class="btn btn-outline-secondary btn-sm">&larr; Ponto</a>
            </div>
        </div>

        <?php if ($flash && $flash['tipo'] === 'danger'): ?>
            <div class="alert alert-danger"><?= $h($flash['texto']) ?></div>
        <?php endif; ?>
        <?php if ($erro): ?><div class="alert alert-danger"><?= $h($erro) ?></div><?php endif; ?>

        <!-- 1) Parâmetros -->
        <div class="card mb-4">
            <div class="card-header fw-semibold">1. O que corrigir</div>
            <div class="card-body">
                <form method="get" class="row g-3 align-items-end">
                    <input type="hidden" name="gerar" value="1">
                    <div class="col-md-4">
                        <label class="form-label">Colaborador</label>
                        <select name="id" class="form-select" required onchange="location='?id='+this.value+'&mes=<?= $h($mesRef) ?>'">
                            <option value="">— escolha —</option>
                            <?php foreach ($pessoas as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= $pessoa && $p['id'] === $pessoa['id'] ? 'selected' : '' ?>>
                                    <?= $h($p['nome']) ?><?= $p['ativo'] ? '' : ' (inativo)' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label">De</label>
                        <input type="date" name="de" class="form-control" value="<?= $h($ini) ?>" required>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label">Até</label>
                        <input type="date" name="ate" class="form-control" value="<?= $h($fim) ?>" max="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Quais dias entram</label>
                        <select name="modo" class="form-select">
                            <option value="problemas" <?= $modo === 'problemas' ? 'selected' : '' ?>>Sem batida ou com problema (sem saída / inconsistente)</option>
                            <option value="vazios" <?= $modo === 'vazios' ? 'selected' : '' ?>>Só dias sem nenhuma batida</option>
                            <option value="todos" <?= $modo === 'todos' ? 'selected' : '' ?>>Todos (substitui o que existir)</option>
                        </select>
                    </div>

                    <div class="col-6 col-md-2">
                        <label class="form-label">Entrada</label>
                        <input type="time" name="entrada" class="form-control" value="<?= $h($entrada) ?>" required>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label">Saída</label>
                        <input type="time" name="saida" class="form-control" value="<?= $h($saida) ?>" required>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label">Saída almoço <span class="text-muted small">(opcional)</span></label>
                        <input type="time" name="almoco_saida" class="form-control" value="<?= $h($almS) ?>">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label">Volta almoço <span class="text-muted small">(opcional)</span></label>
                        <input type="time" name="almoco_volta" class="form-control" value="<?= $h($almV) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label d-block">Dias da semana</label>
                        <?php foreach ([1, 2, 3, 4, 5, 6, 0] as $w): ?>
                            <div class="form-check form-check-inline me-2">
                                <input class="form-check-input" type="checkbox" name="sem[]" value="<?= $w ?>" id="sem<?= $w ?>" <?= in_array($w, $semana, true) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="sem<?= $w ?>"><?= ponto_dia_semana($w) ?></label>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="col-md-8">
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" name="pular_especiais" value="1" id="pular_especiais" <?= $pularEsp ? 'checked' : '' ?>>
                            <label class="form-check-label" for="pular_especiais">Pular feriados / folgas / abonos</label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" name="usar_previsto" value="1" id="usar_previsto" <?= $usarPrevisto ? 'checked' : '' ?>>
                            <label class="form-check-label" for="usar_previsto">Usar o horário previsto da jornada em cada dia (quando houver)</label>
                        </div>
                        <div class="text-muted small mt-1">Sem almoço preenchido, grava só entrada + saída e o desconto fixo do almoço da jornada continua valendo.</div>
                    </div>
                    <div class="col-md-4 text-md-end">
                        <button class="btn btn-primary" <?= $pessoa ? '' : 'disabled' ?>>Gerar prévia</button>
                    </div>
                </form>
            </div>
        </div>

        <?php if ($gerar && $pessoa && !$erro): ?>
        <!-- 2) Prévia editável -->
        <form method="post" action="controller_ponto.php?acao=correcao_aplicar" class="js-confirm-form" id="form-correcao"
              data-msg="Gravar a correção no banco? As batidas atuais dos dias marcados serão substituídas (fica um backup para desfazer).">
            <input type="hidden" name="colaborador_id" value="<?= $pessoa['id'] ?>">
            <div class="card mb-4">
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="fw-semibold">2. Prévia — <?= $h($pessoa['nome']) ?> · <?= date('d/m/Y', strtotime($ini)) ?> a <?= date('d/m/Y', strtotime($fim)) ?></span>
                    <span class="small text-muted">Nada foi gravado ainda. Ajuste os horários dia a dia (ex.: hora extra) e marque/desmarque.</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr>
                            <th style="width:34px"><input type="checkbox" class="form-check-input" id="marcar-todos" title="marcar/desmarcar todos"></th>
                            <th>Dia</th>
                            <th>Batidas atuais <span class="text-muted small">(serão apagadas)</span></th>
                            <th>Entrada</th><th>Saída almoço</th><th>Volta almoço</th><th>Saída</th>
                            <th>Obs.</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($linhas as $l):
                            $d = $l['data']; $nm = 'dias[' . $d . ']';
                            $fds = ($l['w'] === 0 || $l['w'] === 6);
                        ?>
                            <tr class="js-linha <?= $l['marcar'] ? '' : 'text-muted' ?> <?= $l['problema'] ? 'table-warning' : '' ?>" <?= $l['futuro'] ? 'style="opacity:.5"' : '' ?>>
                                <td><input type="checkbox" class="form-check-input js-on" name="<?= $nm ?>[on]" value="1" <?= $l['marcar'] ? 'checked' : '' ?> <?= $l['futuro'] ? 'disabled' : '' ?>></td>
                                <td class="text-nowrap <?= $fds ? 'text-muted' : '' ?>">
                                    <span class="fw-semibold"><?= date('d/m', strtotime($d)) ?></span>
                                    <span class="small"><?= ponto_dia_semana($l['w']) ?></span>
                                </td>
                                <td>
                                    <?php if ($l['especial']): $ic = ['feriado' => '🎉', 'folga' => '🌴', 'abono' => '📝', 'troca' => '🔁'][$l['especial']['tipo']] ?? '•'; ?>
                                        <span class="badge bg-info me-1"><?= $ic ?> <?= $h($l['especial']['descricao'] ?: ucfirst($l['especial']['tipo'])) ?></span>
                                    <?php endif; ?>
                                    <?php if (!$l['batidas']): ?><span class="small">—</span><?php endif; ?>
                                    <?php foreach ($l['batidas'] as $b): ?>
                                        <span class="badge bg-light text-dark border me-1" title="<?= $h($b['origem']) ?>"><?= $b['tipo'] === 'entrada' ? '▶' : '⏸' ?> <?= substr($b['momento'], 11, 5) ?></span>
                                    <?php endforeach; ?>
                                    <?php if ($l['problema']): ?><span class="badge bg-warning text-dark">incompleto</span><?php endif; ?>
                                </td>
                                <?php foreach (['entrada', 'almoco_saida', 'almoco_volta', 'saida'] as $campo): ?>
                                    <td><input type="time" class="form-control form-control-sm js-hora" style="min-width:96px" name="<?= $nm ?>[<?= $campo ?>]" value="<?= $h($l[$campo]) ?>" <?= $l['futuro'] ? 'disabled' : '' ?>></td>
                                <?php endforeach; ?>
                                <td class="small text-nowrap"><?= $h($l['motivo']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="card-footer d-flex flex-wrap align-items-end gap-3">
                    <div style="min-width:280px;flex:1">
                        <label class="form-label small mb-1">Observação gravada nas batidas</label>
                        <input type="text" name="observacao" class="form-control form-control-sm" maxlength="255"
                               value="correção em massa <?= date('m/Y', strtotime($ini)) ?>">
                    </div>
                    <div class="text-muted small"><span id="qtd-marcados">0</span> dia(s) marcado(s)</div>
                    <button class="btn btn-danger" id="btn-aplicar">Aplicar correção</button>
                </div>
            </div>
        </form>
        <script>
        (function () {
            var form = document.getElementById('form-correcao');
            function contar() {
                var n = form.querySelectorAll('.js-on:checked').length;
                document.getElementById('qtd-marcados').textContent = n;
                document.getElementById('btn-aplicar').disabled = n === 0;
                form.querySelectorAll('.js-linha').forEach(function (tr) {
                    var on = tr.querySelector('.js-on');
                    tr.classList.toggle('text-muted', !on.checked);
                    // Dia marcado exige entrada e saída (o navegador barra antes de enviar).
                    tr.querySelectorAll('input[name$="[entrada]"], input[name$="[saida]"]').forEach(function (i) { i.required = on.checked; });
                });
            }
            form.addEventListener('change', function (e) {
                if (e.target.classList.contains('js-hora')) {
                    // Mexeu no horário de um dia -> marca o dia.
                    var on = e.target.closest('tr').querySelector('.js-on');
                    if (on && !on.disabled) { on.checked = true; }
                }
                contar();
            });
            document.getElementById('marcar-todos').addEventListener('change', function () {
                var v = this.checked;
                form.querySelectorAll('.js-on:not(:disabled)').forEach(function (c) { c.checked = v; });
                contar();
            });
            contar();
        })();
        </script>
        <?php endif; ?>

        <!-- 3) Backups / desfazer -->
        <div class="card">
            <div class="card-header fw-semibold">Correções anteriores <?= $pessoa ? '· ' . $h($pessoa['nome']) : '' ?> <span class="text-muted small fw-normal">(backup automático — dá para desfazer)</span></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Quando</th><th>Pessoa</th><th>Período</th><th>Motivo</th><th class="text-end">Batidas antes</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$backups): ?>
                        <tr><td colspan="6" class="text-center text-muted py-3">Nenhuma correção em massa ainda.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($backups as $bk): ?>
                        <tr>
                            <td class="text-nowrap"><?= $bk['em'] ? date('d/m/Y H:i', strtotime($bk['em'])) : '' ?> <span class="text-muted small"><?= $h($bk['autor']) ?></span></td>
                            <td><?= $h($bk['nome']) ?></td>
                            <td class="text-nowrap"><?= $bk['de'] ? date('d/m', strtotime($bk['de'])) . ' – ' . date('d/m/Y', strtotime($bk['ate'])) : '' ?> <span class="text-muted small">(<?= $bk['n_dias'] ?>d)</span></td>
                            <td class="small"><?= $h($bk['motivo']) ?></td>
                            <td class="text-end"><?= $bk['n_batidas'] ?></td>
                            <td class="text-end">
                                <?php if ($bk['restaurado']): ?>
                                    <span class="badge bg-secondary">restaurado <?= date('d/m H:i', strtotime($bk['restaurado'])) ?></span>
                                <?php else: ?>
                                    <form method="post" action="controller_ponto.php?acao=correcao_restaurar" class="d-inline js-confirm-form"
                                          data-msg="Desfazer: os <?= $bk['n_dias'] ?> dia(s) voltam exatamente às batidas de antes desta correção (o que estiver lá agora vai para um novo backup).">
                                        <input type="hidden" name="arquivo" value="<?= $h($bk['arquivo']) ?>">
                                        <button class="btn btn-outline-danger btn-sm">Desfazer</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
<?php require __DIR__ . '/_footer.php'; ?>
