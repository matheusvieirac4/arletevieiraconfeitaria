<?php
require_once __DIR__ . '/../includes/banco.php';
require_once __DIR__ . '/model_estoque.php';   // reutiliza estoque_colaboradores (pessoas) + PIN/token

// ============================================================================
// Controle de ponto: batidas (relógio) + jornada por pessoa + apuração mensal.
//
// Pessoas = a MESMA tabela estoque_colaboradores (nome + PIN). Aqui só guardamos
// a configuração de jornada (ponto_jornada) e as batidas (ponto_batidas).
//
// Modelo de intervalo (decisão do Matheus): 2 batidas por dia (entrada+saída) e
// desconto FIXO do almoço quando o dia passa de um limite — MAS só descontamos
// quando houve um único par no dia; se a pessoa bateu para o almoço (2 pares),
// o intervalo já saiu do somatório e não descontamos de novo.
//
// Jornada por pessoa: horas esperadas por dia da semana (h_dom..h_sab). Isso
// resolve sábado meio-período e folga (0h). Sócios podem não ter meta
// (tem_meta=0): registram horas mas sem cálculo de extra/falta.
// ============================================================================

/** As tabelas do ponto já existem? (o setup precisa ter rodado uma vez). */
function ponto_pronto(PDO $pdo): bool
{
    try { $pdo->query("SELECT 1 FROM ponto_batidas LIMIT 1"); return true; }
    catch (\Throwable $e) { return false; }
}

/** Aviso pedindo para rodar o setup do ponto. */
function ponto_exigir_setup(): void
{
    echo '<div class="card" style="max-width:640px;"><div class="card-body">'
       . '<h5 class="mb-2">Módulo de ponto ainda não inicializado</h5>'
       . '<p class="text-muted">As tabelas do ponto precisam ser criadas uma vez.</p>'
       . '<a href="ponto_setup.php" class="btn btn-primary">Inicializar ponto agora</a>'
       . '</div></div>';
}

// ------------------- Jornada (configuração por pessoa) ----------------------

/** Defaults de jornada para uma pessoa sem configuração salva ainda. */
function ponto_jornada_default(): array
{
    return [
        'tipo'            => 'freelancer',
        'tem_meta'        => 1,
        'h_dom' => 0.0, 'h_seg' => 8.0, 'h_ter' => 8.0, 'h_qua' => 8.0,
        'h_qui' => 8.0, 'h_sex' => 8.0, 'h_sab' => 4.0,
        'intervalo_desconto_min' => 60,
        'intervalo_limite_h'     => 6.0,
        'tolerancia_min'         => 10,
        'jornada_fixa'           => 0,
        'tolerancia_marcacao_min' => 5,
        'salario'                => 0.0,
        'extra_pct'              => 50.0,
        'e_dom' => null, 's_dom' => null, 'e_seg' => null, 's_seg' => null,
        'e_ter' => null, 's_ter' => null, 'e_qua' => null, 's_qua' => null,
        'e_qui' => null, 's_qui' => null, 'e_sex' => null, 's_sex' => null,
        'e_sab' => null, 's_sab' => null,
    ];
}

/** Sufixo de coluna por dia da semana (0=dom..6=sáb). */
const PONTO_DIAS_SUF = ['dom','seg','ter','qua','qui','sex','sab'];

/** Pessoas do ponto = colaboradores + jornada (LEFT JOIN; defaults se faltar). */
function ponto_pessoas(PDO $pdo, bool $soAtivos = true): array
{
    $sql = "SELECT c.id, c.nome, c.ativo,
                   j.tipo, j.tem_meta,
                   j.h_dom, j.h_seg, j.h_ter, j.h_qua, j.h_qui, j.h_sex, j.h_sab,
                   j.intervalo_desconto_min, j.intervalo_limite_h, j.tolerancia_min,
                   j.jornada_fixa, j.tolerancia_marcacao_min, j.salario, j.extra_pct,
                   j.e_dom, j.s_dom, j.e_seg, j.s_seg, j.e_ter, j.s_ter, j.e_qua, j.s_qua,
                   j.e_qui, j.s_qui, j.e_sex, j.s_sex, j.e_sab, j.s_sab
            FROM estoque_colaboradores c
            LEFT JOIN ponto_jornada j ON j.colaborador_id = c.id";
    if ($soAtivos) { $sql .= " WHERE c.ativo = 1"; }
    $sql .= " ORDER BY c.nome";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $def = ponto_jornada_default();
    foreach ($rows as &$r) {
        foreach ($def as $k => $v) {
            if ($r[$k] === null) { $r[$k] = $v; }
        }
        $r['id']       = (int) $r['id'];
        $r['tem_meta'] = (int) $r['tem_meta'];
        foreach (['h_dom','h_seg','h_ter','h_qua','h_qui','h_sex','h_sab','intervalo_limite_h','salario','extra_pct'] as $k) { $r[$k] = (float) $r[$k]; }
        foreach (['intervalo_desconto_min','tolerancia_min','jornada_fixa','tolerancia_marcacao_min'] as $k) { $r[$k] = (int) $r[$k]; }
        // Horários previstos: normaliza TIME 'HH:MM:SS' -> 'HH:MM' (ou null).
        foreach (PONTO_DIAS_SUF as $suf) {
            foreach (['e_', 's_'] as $p) {
                $r[$p . $suf] = !empty($r[$p . $suf]) ? substr((string) $r[$p . $suf], 0, 5) : null;
            }
        }
    }
    unset($r);
    return $rows;
}

/** Uma pessoa (com jornada); null se não existir/estiver inativa. */
function ponto_pessoa(PDO $pdo, int $id, bool $soAtivos = true): ?array
{
    foreach (ponto_pessoas($pdo, $soAtivos) as $p) {
        if ($p['id'] === $id) { return $p; }
    }
    return null;
}

/** Salva (upsert) a jornada de uma pessoa. */
function ponto_jornada_salvar(PDO $pdo, int $colaboradorId, array $d): void
{
    if ($colaboradorId <= 0) { throw new InvalidArgumentException('Pessoa inválida.'); }
    $tipo = in_array($d['tipo'] ?? '', ['socio', 'freelancer', 'colaborador'], true) ? $d['tipo'] : 'freelancer';
    $temMeta = !empty($d['tem_meta']) ? 1 : 0;
    $fixa    = !empty($d['jornada_fixa']) ? 1 : 0;
    $descMin = max(0, (int) ($d['intervalo_desconto_min'] ?? 60));
    $hora = function ($v) { $v = (float) str_replace(',', '.', (string) $v); return max(0, min(24, $v)); };
    $limH  = $hora($d['intervalo_limite_h'] ?? 6);
    // Folha "por fora": salário base do mês + adicional de hora extra (%).
    // Aceita "2.167,00" (BR) ou "2167.00": remove separador de milhar e vírgula decimal.
    $dinheiro = function ($v) {
        $v = trim((string) $v);
        if ($v === '') { return 0.0; }
        $v = preg_replace('/[^\d,.]/', '', $v);
        if (strpos($v, ',') !== false) { $v = str_replace('.', '', $v); $v = str_replace(',', '.', $v); }
        return max(0.0, (float) $v);
    };
    $salario  = $dinheiro($d['salario'] ?? 0);
    $extraPct = max(0.0, min(300.0, (float) str_replace(',', '.', (string) ($d['extra_pct'] ?? 50))));

    // Normaliza os horários previstos (HH:MM). Vazio/ inválido -> NULL.
    $time = function ($v) {
        $v = trim((string) $v);
        return preg_match('/^\d{1,2}:\d{2}$/', $v) ? sprintf('%02d:%02d:00', ...array_map('intval', explode(':', $v))) : null;
    };
    $horarios = [];
    foreach (PONTO_DIAS_SUF as $suf) {
        $horarios['e_' . $suf] = $time($d['e_' . $suf] ?? '');
        $horarios['s_' . $suf] = $time($d['s_' . $suf] ?? '');
    }

    // Horas esperadas por dia: no modo fixo, derivam dos horários previstos
    // (saída − entrada − intervalo, quando passa do limite); senão, do input manual.
    $horas = [];
    foreach (PONTO_DIAS_SUF as $suf) {
        if ($fixa) {
            $e = $horarios['e_' . $suf]; $s = $horarios['s_' . $suf];
            if ($e && $s) {
                $mins = (strtotime($s) - strtotime($e)) / 60;
                if ($mins < 0) { $mins += 24 * 60; } // saída no dia seguinte
                if ($descMin > 0 && $mins > $limH * 60) { $mins -= $descMin; }
                $horas[$suf] = max(0.0, round($mins / 60, 2));
            } else {
                $horas[$suf] = 0.0;
            }
        } else {
            $horas[$suf] = $hora($d['h_' . $suf] ?? 0);
        }
    }

    $params = [
        ':id'   => $colaboradorId,
        ':tipo' => $tipo,
        ':meta' => $temMeta,
        ':fixa' => $fixa,
        ':tolm' => max(0, (int) ($d['tolerancia_marcacao_min'] ?? 5)),
        ':dom'  => $horas['dom'], ':seg' => $horas['seg'], ':ter' => $horas['ter'],
        ':qua'  => $horas['qua'], ':qui' => $horas['qui'], ':sex' => $horas['sex'],
        ':sab'  => $horas['sab'],
        ':desc' => $descMin,
        ':lim'  => $limH,
        ':tol'  => max(0, (int) ($d['tolerancia_min'] ?? 10)),
        ':sal'  => $salario,
        ':epct' => $extraPct,
    ] + $horarios;
    $pdo->prepare("
        INSERT INTO ponto_jornada
            (colaborador_id, tipo, tem_meta, h_dom, h_seg, h_ter, h_qua, h_qui, h_sex, h_sab,
             intervalo_desconto_min, intervalo_limite_h, tolerancia_min,
             jornada_fixa, tolerancia_marcacao_min, salario, extra_pct,
             e_dom, s_dom, e_seg, s_seg, e_ter, s_ter, e_qua, s_qua,
             e_qui, s_qui, e_sex, s_sex, e_sab, s_sab)
        VALUES (:id, :tipo, :meta, :dom, :seg, :ter, :qua, :qui, :sex, :sab, :desc, :lim, :tol,
             :fixa, :tolm, :sal, :epct,
             :e_dom, :s_dom, :e_seg, :s_seg, :e_ter, :s_ter, :e_qua, :s_qua,
             :e_qui, :s_qui, :e_sex, :s_sex, :e_sab, :s_sab)
        ON DUPLICATE KEY UPDATE
            tipo=:tipo, tem_meta=:meta, h_dom=:dom, h_seg=:seg, h_ter=:ter, h_qua=:qua,
            h_qui=:qui, h_sex=:sex, h_sab=:sab, intervalo_desconto_min=:desc,
            intervalo_limite_h=:lim, tolerancia_min=:tol,
            jornada_fixa=:fixa, tolerancia_marcacao_min=:tolm, salario=:sal, extra_pct=:epct,
            e_dom=:e_dom, s_dom=:s_dom, e_seg=:e_seg, s_seg=:s_seg, e_ter=:e_ter, s_ter=:s_ter,
            e_qua=:e_qua, s_qua=:s_qua, e_qui=:e_qui, s_qui=:s_qui, e_sex=:e_sex, s_sex=:s_sex,
            e_sab=:e_sab, s_sab=:s_sab
    ")->execute($params);
}

/** Horas esperadas (em minutos) para uma pessoa num dia da semana (0=dom..6=sáb). */
function ponto_esperado_min(array $jornada, int $w): int
{
    if (empty($jornada['tem_meta'])) { return 0; }
    $cols = ['h_dom','h_seg','h_ter','h_qua','h_qui','h_sex','h_sab'];
    $h = (float) ($jornada[$cols[$w]] ?? 0);
    return (int) round($h * 60);
}

// ------------------- Batidas (relógio de ponto) -----------------------------

/** Janela (segundos) em que um novo toque é tratado como duplicado acidental. */
const PONTO_DEDUP_SEG = 60;

/** Última batida da pessoa (qualquer dia). Null se nunca bateu. */
function ponto_ultima_batida(PDO $pdo, int $colaboradorId): ?array
{
    $st = $pdo->prepare("SELECT id, momento, tipo FROM ponto_batidas
                         WHERE colaborador_id = :c
                         ORDER BY momento DESC, id DESC LIMIT 1");
    $st->execute([':c' => $colaboradorId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * Decide o próximo tipo (entrada/saída) a partir da ÚLTIMA batida real:
 *  - sem batida, ou última = saída            -> entrada
 *  - última = entrada no MESMO dia            -> saída
 *  - última = entrada de um dia ANTERIOR      -> entrada (esqueceu a saída;
 *                                                sinaliza 'esqueceu')
 * Também sinaliza 'duplicado' quando a última batida foi há poucos segundos.
 */
function ponto_proximo_tipo(PDO $pdo, int $colaboradorId, ?string $agora = null): array
{
    $agora = $agora ?: date('Y-m-d H:i:s');
    $ult = ponto_ultima_batida($pdo, $colaboradorId);
    $duplicado = $ult && (strtotime($agora) - strtotime($ult['momento'])) < PONTO_DEDUP_SEG
                       && (strtotime($agora) - strtotime($ult['momento'])) >= 0;

    if (!$ult || $ult['tipo'] === 'saida') {
        return ['tipo' => 'entrada', 'esqueceu' => false, 'duplicado' => $duplicado, 'ultima' => $ult];
    }
    // Última é entrada em aberto.
    $mesmoDia = substr($ult['momento'], 0, 10) === substr($agora, 0, 10);
    if ($mesmoDia) {
        return ['tipo' => 'saida', 'esqueceu' => false, 'duplicado' => $duplicado, 'ultima' => $ult];
    }
    // Entrada aberta de um dia anterior: a pessoa esqueceu de bater a saída.
    // Começa uma nova entrada hoje e sinaliza para o admin corrigir o dia velho.
    return ['tipo' => 'entrada', 'esqueceu' => true, 'duplicado' => false,
            'aberta_em' => $ult['momento'], 'ultima' => $ult];
}

/**
 * Registra uma batida. Se $tipo for null, o servidor decide (entrada/saída) pela
 * última batida real — ver ponto_proximo_tipo. Uma trava anti-duplicidade
 * ignora toques repetidos em menos de PONTO_DEDUP_SEG. Devolve
 * ['tipo','momento','esqueceu','duplicado'].
 */
function ponto_registrar(PDO $pdo, int $colaboradorId, string $origem = 'kiosk', ?string $momento = null, ?string $tipo = null, string $criadoPor = ''): array
{
    if ($colaboradorId <= 0) { throw new InvalidArgumentException('Pessoa inválida.'); }
    $ts = $momento ? date('Y-m-d H:i:s', strtotime($momento)) : date('Y-m-d H:i:s');
    $data = substr($ts, 0, 10);

    $decisao = ponto_proximo_tipo($pdo, $colaboradorId, $ts);
    // Toque repetido em poucos segundos (só no fluxo automático do quiosque):
    // não cria batida nova — devolve a última como já registrada.
    if ($tipo === null && !empty($decisao['duplicado']) && $decisao['ultima']) {
        return ['tipo' => $decisao['ultima']['tipo'], 'momento' => $decisao['ultima']['momento'],
                'esqueceu' => false, 'duplicado' => true];
    }
    if ($tipo === null) { $tipo = $decisao['tipo']; }
    $tipo = $tipo === 'saida' ? 'saida' : 'entrada';
    $origem = $origem === 'admin' ? 'admin' : 'kiosk';

    $pdo->prepare("
        INSERT INTO ponto_batidas (colaborador_id, data, momento, tipo, origem, criado_por)
        VALUES (:c, :d, :m, :t, :o, :p)
    ")->execute([
        ':c' => $colaboradorId, ':d' => $data, ':m' => $ts,
        ':t' => $tipo, ':o' => $origem, ':p' => ($criadoPor !== '' ? $criadoPor : null),
    ]);
    return ['tipo' => $tipo, 'momento' => $ts,
            'esqueceu' => !empty($decisao['esqueceu']), 'duplicado' => false];
}

/** A pessoa está "dentro" agora? (última batida real é uma entrada de hoje). */
function ponto_dentro(PDO $pdo, int $colaboradorId, ?string $data = null): bool
{
    $hoje = $data ?: date('Y-m-d');
    $ult = ponto_ultima_batida($pdo, $colaboradorId);
    return $ult && $ult['tipo'] === 'entrada' && substr($ult['momento'], 0, 10) === $hoje;
}

/** Estado atual para a tela do quiosque. */
function ponto_status(PDO $pdo, int $colaboradorId): array
{
    $hoje = date('Y-m-d');
    $batidas = ponto_batidas_dia($pdo, $colaboradorId, $hoje);
    $especial = ponto_especial_do_dia($pdo, $colaboradorId, $hoje);
    $calc = ponto_calc_dia($batidas, ponto_pessoa($pdo, $colaboradorId) ?? ponto_jornada_default(), (int) date('w'), $especial);
    $prox = ponto_proximo_tipo($pdo, $colaboradorId);
    $dentro = ($prox['tipo'] === 'saida');
    $desde = null;
    if ($dentro) {
        for ($i = count($batidas) - 1; $i >= 0; $i--) {
            if ($batidas[$i]['tipo'] === 'entrada') { $desde = substr($batidas[$i]['momento'], 11, 5); break; }
        }
    }
    return [
        'dentro'         => $dentro,
        'desde'          => $desde,
        'batidas'        => array_map(function ($b) { return ['tipo' => $b['tipo'], 'hora' => substr($b['momento'], 11, 5)]; }, $batidas),
        'trabalhado_min' => $calc['trabalhado_min'],
        'proximo'        => $prox['tipo'],
        'esqueceu'       => !empty($prox['esqueceu']),
    ];
}

/** Batidas de uma pessoa num dia (ordenadas). */
function ponto_batidas_dia(PDO $pdo, int $colaboradorId, string $data): array
{
    $st = $pdo->prepare("SELECT id, colaborador_id, data, momento, tipo, origem, observacao, criado_por
                         FROM ponto_batidas WHERE colaborador_id = :c AND data = :d
                         ORDER BY momento ASC, id ASC");
    $st->execute([':c' => $colaboradorId, ':d' => $data]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Batidas de uma pessoa num mês (para o espelho), agrupadas por data. */
function ponto_batidas_mes(PDO $pdo, int $colaboradorId, int $ano, int $mes): array
{
    $ini = sprintf('%04d-%02d-01', $ano, $mes);
    $fim = date('Y-m-d', strtotime($ini . ' +1 month'));
    $st = $pdo->prepare("SELECT id, data, momento, tipo, origem, observacao, criado_por
                         FROM ponto_batidas
                         WHERE colaborador_id = :c AND data >= :i AND data < :f
                         ORDER BY momento ASC, id ASC");
    $st->execute([':c' => $colaboradorId, ':i' => $ini, ':f' => $fim]);
    $por = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) { $por[$b['data']][] = $b; }
    return $por;
}

/** Cria/edita uma batida manualmente (admin). Retorna o id. */
function ponto_batida_salvar(PDO $pdo, array $d, string $criadoPor = ''): int
{
    $id    = (int) ($d['id'] ?? 0);
    $colab = (int) ($d['colaborador_id'] ?? 0);
    $tipo  = ($d['tipo'] ?? 'entrada') === 'saida' ? 'saida' : 'entrada';
    $obs   = trim((string) ($d['observacao'] ?? '')) ?: null;
    $data  = (string) ($d['data'] ?? '');
    $hora  = (string) ($d['hora'] ?? '');
    if ($colab <= 0)                       { throw new InvalidArgumentException('Pessoa inválida.'); }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) { throw new InvalidArgumentException('Data inválida.'); }
    if (!preg_match('/^\d{2}:\d{2}$/', $hora))       { throw new InvalidArgumentException('Hora inválida.'); }
    $momento = $data . ' ' . $hora . ':00';
    if ($id > 0) {
        $pdo->prepare("UPDATE ponto_batidas SET colaborador_id=:c, data=:d, momento=:m, tipo=:t, observacao=:o, criado_por=:p WHERE id=:id")
            ->execute([':c' => $colab, ':d' => $data, ':m' => $momento, ':t' => $tipo, ':o' => $obs, ':p' => ($criadoPor ?: null), ':id' => $id]);
        return $id;
    }
    $pdo->prepare("INSERT INTO ponto_batidas (colaborador_id, data, momento, tipo, origem, observacao, criado_por)
                   VALUES (:c, :d, :m, :t, 'admin', :o, :p)")
        ->execute([':c' => $colab, ':d' => $data, ':m' => $momento, ':t' => $tipo, ':o' => $obs, ':p' => ($criadoPor ?: null)]);
    return (int) $pdo->lastInsertId();
}

function ponto_batida_excluir(PDO $pdo, int $id): void
{
    $pdo->prepare("DELETE FROM ponto_batidas WHERE id = :id")->execute([':id' => $id]);
}

// ------------------- Cálculo (dia / mês / dashboard) ------------------------

/**
 * Apura um dia a partir das batidas: pareia entrada→saída em sequência, soma o
 * trabalhado, aplica o desconto fixo do almoço (só se houve UM par e o dia
 * passou do limite) e compara com o esperado (com tolerância).
 * Retorna trabalhado_min, esperado_min, extra_min, falta_min, saldo_min, pares,
 * aberto (esqueceu de bater saída), intervalo_min (descontado).
 */
function ponto_calc_dia(array $batidas, array $jornada, int $w, ?array $especial = null): array
{
    // Feriado TROCADO para esta pessoa: o dia vale como dia normal (jornada
    // esperada comum, sem virar extra) — a folga foi para outra data. O badge
    // continua aparecendo, mas o cálculo ignora o dia especial.
    $especialExibir = $especial;
    if ($especial !== null && ($especial['tipo'] ?? '') === 'troca') { $especial = null; }

    // Ordena por segurança.
    usort($batidas, function ($a, $b) { return strcmp($a['momento'], $b['momento']); });
    $bruto = 0; $pares = 0; $aberto = false; $inconsistente = false; $abertaDesde = null;
    foreach ($batidas as $b) {
        if ($b['tipo'] === 'entrada') {
            if ($abertaDesde !== null) { $inconsistente = true; /* entrada sobre entrada */ }
            $abertaDesde = strtotime($b['momento']);
        } else { // saída
            if ($abertaDesde !== null) {
                $dur = strtotime($b['momento']) - $abertaDesde;
                if ($dur > 0) { $bruto += $dur; $pares++; }
                $abertaDesde = null;
            } else {
                $inconsistente = true; // saída sem entrada (esqueceu a entrada)
            }
        }
    }
    if ($abertaDesde !== null) { $aberto = true; }
    $trabMin = (int) round($bruto / 60);

    // Desconto fixo do almoço: só quando houve exatamente 1 par e passou do limite.
    $intervalo = 0;
    $limMin = (int) round(((float) ($jornada['intervalo_limite_h'] ?? 6)) * 60);
    $descMin = (int) ($jornada['intervalo_desconto_min'] ?? 60);
    if ($pares === 1 && $descMin > 0 && $trabMin > $limMin) {
        $intervalo = min($descMin, $trabMin);
        $trabMin -= $intervalo;
    }

    // Modo "jornada fixa": tolerância POR MARCAÇÃO (Art. 58 §1º CLT). Compara a
    // 1ª entrada e a última saída com os horários previstos; se a diferença está
    // dentro da tolerância, "encaixa" no previsto (zera a migalha). Fora dela,
    // mantém o horário real — conta o período inteiro (Súmula 366 TST).
    $fixaAplicada = false;
    if (!empty($jornada['jornada_fixa']) && $especial === null && !$aberto && $pares >= 1) {
        $suf     = PONTO_DIAS_SUF[$w] ?? 'seg';
        $entPrev = $jornada['e_' . $suf] ?? null;
        $saiPrev = $jornada['s_' . $suf] ?? null;
        if ($entPrev && $saiPrev) {
            $tolSeg  = max(0, (int) ($jornada['tolerancia_marcacao_min'] ?? 5)) * 60;
            $dia0    = substr($batidas[0]['momento'], 0, 10);
            $prevEnt = strtotime($dia0 . ' ' . $entPrev);
            $prevSai = strtotime($dia0 . ' ' . $saiPrev);
            $realEnt = null; $realSai = null;
            foreach ($batidas as $b) {
                if ($b['tipo'] === 'entrada' && $realEnt === null) { $realEnt = strtotime($b['momento']); }
                if ($b['tipo'] === 'saida') { $realSai = strtotime($b['momento']); }
            }
            // Entrada dentro da tolerância -> encaixa no previsto (remove a migalha).
            if ($realEnt !== null && abs($realEnt - $prevEnt) <= $tolSeg) {
                $trabMin -= (int) round(($prevEnt - $realEnt) / 60);
            }
            // Saída dentro da tolerância -> encaixa no previsto.
            if ($realSai !== null && abs($realSai - $prevSai) <= $tolSeg) {
                $trabMin -= (int) round(($realSai - $prevSai) / 60);
            }
            $trabMin = max(0, $trabMin);
            $fixaAplicada = true;
        }
    }

    if ($especial !== null) {
        // Feriado / folga: esperado 0. Se trabalhou, tudo vira banco de horas
        // (extra); se não trabalhou, dia neutro (sem falta).
        $espMin = 0; $extra = $trabMin; $falta = 0; $saldo = $trabMin;
    } else {
        $espMin = ponto_esperado_min($jornada, $w);
        // No modo fixo a tolerância já foi aplicada por marcação: qualquer
        // diferença restante conta. Senão, tolerância sobre o saldo líquido do dia.
        $tol    = $fixaAplicada ? 0 : (int) ($jornada['tolerancia_min'] ?? 10);
        $saldo  = $trabMin - $espMin;
        $extra  = 0; $falta = 0;
        if ($espMin > 0) {
            if ($saldo > $tol)       { $extra = $saldo; }
            elseif ($saldo < -$tol)  { $falta = -$saldo; }
        }
    }
    return [
        'trabalhado_min' => $trabMin,
        'esperado_min'   => $espMin,
        'extra_min'      => $extra,
        'falta_min'      => $falta,
        'saldo_min'      => $saldo,
        'pares'          => $pares,
        'aberto'         => $aberto,
        'inconsistente'  => $inconsistente,
        'intervalo_min'  => $intervalo,
        'especial'       => $especialExibir,   // ['tipo','descricao'] ou null (troca = só exibição)
        'batidas'        => $batidas,
    ];
}

/**
 * Apuração do mês de uma pessoa. Devolve os totais + o detalhe dia a dia
 * (espelho de ponto). "falta_dias" = dias com jornada esperada e zero batidas.
 */
function ponto_resumo_mes(PDO $pdo, array $pessoa, int $ano, int $mes): array
{
    $porDia = ponto_batidas_mes($pdo, (int) $pessoa['id'], $ano, $mes);
    $especiais = ponto_especiais_mes($pdo, (int) $pessoa['id'], $ano, $mes);
    $diasNoMes = (int) date('t', mktime(0, 0, 0, $mes, 1, $ano));
    $hoje = date('Y-m-d');

    $tot = [
        'trabalhado_min' => 0, 'esperado_min' => 0, 'extra_min' => 0,
        'falta_min' => 0, 'saldo_min' => 0, 'intervalo_min' => 0,
        'dias_trabalhados' => 0, 'falta_dias' => 0, 'abertos' => 0,
    ];
    $dias = [];
    for ($d = 1; $d <= $diasNoMes; $d++) {
        $data = sprintf('%04d-%02d-%02d', $ano, $mes, $d);
        $w = (int) date('w', strtotime($data));
        $batidas = $porDia[$data] ?? [];
        $c = ponto_calc_dia($batidas, $pessoa, $w, $especiais[$data] ?? null);
        $temBatida = count($batidas) > 0;
        $futuro   = $data > $hoje;
        $ehHoje   = $data === $hoje;
        // Só dias FECHADOS (anteriores a hoje) entram no fechamento do mês.
        // Hoje ainda está correndo e o futuro não chegou — não geram esperado
        // nem falta (senão o mês inteiro viraria "falta" logo no começo).
        $fechado  = (!$futuro && !$ehHoje);

        $faltouDia = false;
        if ($fechado) {
            if ($temBatida) { $tot['dias_trabalhados']++; }
            $tot['trabalhado_min'] += $c['trabalhado_min'];
            $tot['esperado_min']   += $c['esperado_min'];
            $tot['extra_min']      += $c['extra_min'];
            $tot['intervalo_min']  += $c['intervalo_min'];
            if ($c['aberto'] || !empty($c['inconsistente'])) { $tot['abertos']++; }

            $faltouDia = ($c['esperado_min'] > 0 && !$temBatida);
            if ($faltouDia) { $tot['falta_dias']++; $tot['falta_min'] += $c['esperado_min']; }
            else            { $tot['falta_min'] += $c['falta_min']; }
        } elseif ($ehHoje) {
            // Hoje ainda está correndo: não entra no fechamento (trabalhado/
            // esperado/falta) para o saldo continuar consistente. Uma entrada
            // aberta HOJE é normal (a pessoa está trabalhando) — não é
            // pendência; só marca se as batidas estiverem inconsistentes.
            if (!empty($c['inconsistente'])) { $tot['abertos']++; }
        }

        $dias[] = [
            'data' => $data, 'w' => $w, 'futuro' => $futuro,
            'ehHoje' => $ehHoje, 'fechado' => $fechado, 'falta_dia' => $faltouDia,
        ] + $c;
    }
    // Banco de horas = só o que passou pela tolerância dia a dia (extra − falta).
    // NÃO usar trabalhado−esperado cru aqui: isso reintroduziria as "migalhas"
    // de poucos minutos que a tolerância (Art. 58 §1º CLT) já zerou por dia.
    $tot['saldo_min'] = $tot['extra_min'] - $tot['falta_min'];
    return ['totais' => $tot, 'dias' => $dias, 'pessoa' => $pessoa];
}

/**
 * Folha "por fora" do mês (sem encargos): o salário base paga a jornada
 * ESPERADA do mês; faltas descontam pelo valor-hora e horas extras somam por
 * cima com o adicional configurado (extra_pct, ex.: 50%).
 *
 *   valor-hora   = salário ÷ horas esperadas do mês inteiro
 *   desconto     = valor-hora × horas de falta
 *   extras       = valor-hora × (1 + extra_pct/100) × horas extras
 *   total        = salário − desconto + extras
 *
 * O esperado usado é o do MÊS INTEIRO (todos os dias, feriados/folgas zerados),
 * não só os dias já fechados — assim o valor-hora não infla no meio do mês.
 * "fechado" indica se o mês já acabou (cálculo final) ou ainda está correndo.
 */
function ponto_pagamento(array $resumo, array $pessoa): array
{
    $t       = $resumo['totais'];
    $salario = (float) ($pessoa['salario'] ?? 0);
    $extraPct = (float) ($pessoa['extra_pct'] ?? 50);
    $temMeta = !empty($pessoa['tem_meta']);

    // Esperado do mês inteiro (min): soma do esperado de TODOS os dias do mês,
    // já com feriados/folgas zerados (ponto_calc_dia devolve esperado 0 neles).
    $espMesMin = 0;
    foreach ($resumo['dias'] as $d) { $espMesMin += (int) $d['esperado_min']; }

    $valorHora   = ($espMesMin > 0) ? $salario / ($espMesMin / 60) : 0.0;
    $valorMin    = $valorHora / 60;

    $faltaMin    = $temMeta ? (int) $t['falta_min'] : 0;
    $extraMin    = $temMeta ? (int) $t['extra_min'] : 0;
    $descFaltas  = $valorMin * $faltaMin;
    $valorExtras = $valorMin * (1 + $extraPct / 100) * $extraMin;
    $total       = $salario - $descFaltas + $valorExtras;

    // Um mês já "fechado" = a competência é anterior ao mês corrente.
    $primeiroDia = $resumo['dias'][0]['data'] ?? date('Y-m-d');
    $fechado     = substr($primeiroDia, 0, 7) < date('Y-m');

    return [
        'salario'        => $salario,
        'extra_pct'      => $extraPct,
        'esperado_mes_min' => $espMesMin,
        'valor_hora'     => $valorHora,
        'falta_min'      => $faltaMin,
        'extra_min'      => $extraMin,
        'desconto_faltas' => $descFaltas,
        'valor_extras'   => $valorExtras,
        'total'          => $total,
        'fechado'        => $fechado,
        'tem_meta'       => $temMeta,
    ];
}

/** Float -> "R$ 1.234,56". */
function ponto_moeda(float $v): string
{
    return 'R$ ' . number_format($v, 2, ',', '.');
}

/** Resumo de todas as pessoas no mês (para o dashboard/listagem). */
function ponto_dashboard(PDO $pdo, int $ano, int $mes): array
{
    $out = [];
    foreach (ponto_pessoas($pdo, true) as $p) {
        $r = ponto_resumo_mes($pdo, $p, $ano, $mes);
        $out[] = ['pessoa' => $p, 'totais' => $r['totais']];
    }
    return $out;
}

// ------------------- Dias especiais (feriados / folgas) ---------------------
// Um dia especial zera a jornada esperada da pessoa nesse dia (não vira falta).
// Escopo: colaborador_id NULL = vale para TODOS; senão, só para aquela pessoa.
// Trabalhar num dia especial cai no banco de horas (extra) — ver ponto_calc_dia.

/** A tabela de dias especiais já existe? (setup cria; degrada sem ela). */
function ponto_tem_especiais(PDO $pdo): bool
{
    static $tem = null;
    if ($tem === null) {
        try { $pdo->query("SELECT 1 FROM ponto_dias_especiais LIMIT 1"); $tem = true; }
        catch (\Throwable $e) { $tem = false; }
    }
    return $tem;
}

/** Mapa data => ['tipo','descricao'] no mês (globais + da pessoa). Pessoa vence. */
function ponto_especiais_mes(PDO $pdo, int $colaboradorId, int $ano, int $mes): array
{
    if (!ponto_tem_especiais($pdo)) { return []; }
    $ini = sprintf('%04d-%02d-01', $ano, $mes);
    $fim = date('Y-m-d', strtotime($ini . ' +1 month'));
    $st = $pdo->prepare("SELECT data, tipo, descricao, colaborador_id
                         FROM ponto_dias_especiais
                         WHERE data >= :i AND data < :f
                           AND (colaborador_id IS NULL OR colaborador_id = :c)
                         ORDER BY (colaborador_id IS NULL) DESC");  // globais 1º, pessoa sobrescreve
    $st->execute([':i' => $ini, ':f' => $fim, ':c' => $colaboradorId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['data']] = ['tipo' => $r['tipo'], 'descricao' => $r['descricao'],
                            'pessoal' => $r['colaborador_id'] !== null];
    }
    return $out;
}

/** Dia especial de UMA pessoa numa data (ou null). Pessoa vence global. */
function ponto_especial_do_dia(PDO $pdo, int $colaboradorId, string $data): ?array
{
    if (!ponto_tem_especiais($pdo)) { return null; }
    $st = $pdo->prepare("SELECT tipo, descricao, colaborador_id
                         FROM ponto_dias_especiais
                         WHERE data = :d AND (colaborador_id IS NULL OR colaborador_id = :c)
                         ORDER BY (colaborador_id IS NULL) ASC LIMIT 1");  // pessoal 1º
    $st->execute([':d' => $data, ':c' => $colaboradorId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? ['tipo' => $r['tipo'], 'descricao' => $r['descricao'], 'pessoal' => $r['colaborador_id'] !== null] : null;
}

/** Lista dias especiais de um ano (para a tela de gestão), com nome da pessoa. */
function ponto_especiais_listar(PDO $pdo, int $ano): array
{
    if (!ponto_tem_especiais($pdo)) { return []; }
    $st = $pdo->prepare("SELECT e.*, c.nome AS pessoa
                         FROM ponto_dias_especiais e
                         LEFT JOIN estoque_colaboradores c ON c.id = e.colaborador_id
                         WHERE e.data >= :i AND e.data < :f
                         ORDER BY e.data, pessoa");
    $st->execute([':i' => "$ano-01-01", ':f' => ($ano + 1) . "-01-01"]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Cria um dia especial. $colaboradorId null = todos. */
function ponto_especial_salvar(PDO $pdo, string $data, ?int $colaboradorId, string $tipo, string $descricao): void
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) { throw new InvalidArgumentException('Data inválida.'); }
    $tipos = ['feriado', 'folga', 'abono'];   // 'troca' só via ponto_troca_feriado
    if (!in_array($tipo, $tipos, true)) { $tipo = 'feriado'; }
    // Dois registros no mesmo dia/escopo deixam ambíguo qual vale — bloqueia.
    $dup = $pdo->prepare("SELECT tipo FROM ponto_dias_especiais WHERE data = :d AND colaborador_id <=> :c LIMIT 1");
    $dup->execute([':d' => $data, ':c' => $colaboradorId]);
    if ($t = $dup->fetchColumn()) {
        throw new InvalidArgumentException('Já existe um(a) ' . $t . ' em ' . date('d/m/Y', strtotime($data)) . ' para ' . ($colaboradorId ? 'essa pessoa' : 'todos') . '. Remova antes.');
    }
    $pdo->prepare("INSERT INTO ponto_dias_especiais (data, colaborador_id, tipo, descricao)
                   VALUES (:d, :c, :t, :desc)")
        ->execute([':d' => $data, ':c' => $colaboradorId, ':t' => $tipo, ':desc' => trim($descricao) ?: null]);
}

/**
 * Troca de feriado de UMA pessoa: ela trabalha no feriado como dia normal e
 * folga em outra data. Grava os dois lados juntos para nunca pagar duas vezes
 * (feriado trabalhado como extra + folga de reposição):
 *   - no feriado: 'troca' pessoal -> dia normal (esperado comum; só o que passar
 *     da jornada vira extra, como em qualquer dia);
 *   - na folga:   'folga' pessoal -> esperado 0 (não é falta).
 * Se já houver uma folga pessoal na data da folga, ela é reaproveitada.
 */
function ponto_troca_feriado(PDO $pdo, int $colab, string $feriado, string $folga): void
{
    if (!ponto_tem_especiais($pdo)) { throw new RuntimeException('Rode o ponto_setup.php primeiro.'); }
    $re = '/^\d{4}-\d{2}-\d{2}$/';
    if ($colab <= 0) { throw new InvalidArgumentException('Escolha a pessoa.'); }
    if (!preg_match($re, $feriado) || !preg_match($re, $folga)) { throw new InvalidArgumentException('Datas inválidas.'); }
    if ($feriado === $folga) { throw new InvalidArgumentException('A folga precisa ser em outro dia.'); }
    $df = date('d/m', strtotime($feriado)); $dg = date('d/m', strtotime($folga));

    $q = $pdo->prepare("SELECT id, tipo, descricao FROM ponto_dias_especiais WHERE data = :d AND colaborador_id <=> :c LIMIT 1");
    $q->execute([':d' => $feriado, ':c' => null]);
    $fer = $q->fetch(PDO::FETCH_ASSOC);
    if (!$fer || $fer['tipo'] !== 'feriado') { throw new InvalidArgumentException("Não há feriado geral em $df."); }
    $q->execute([':d' => $feriado, ':c' => $colab]);
    if ($x = $q->fetch(PDO::FETCH_ASSOC)) { throw new InvalidArgumentException("Essa pessoa já tem um(a) {$x['tipo']} em $df. Remova antes."); }
    $q->execute([':d' => $folga, ':c' => null]);
    if ($x = $q->fetch(PDO::FETCH_ASSOC)) { throw new InvalidArgumentException("$dg já é {$x['tipo']} geral — escolha outro dia para a folga."); }
    $q->execute([':d' => $folga, ':c' => $colab]);
    $folgaExist = $q->fetch(PDO::FETCH_ASSOC);
    if ($folgaExist && $folgaExist['tipo'] !== 'folga') { throw new InvalidArgumentException("Essa pessoa já tem um(a) {$folgaExist['tipo']} em $dg."); }

    $nomeFer = $fer['descricao'] ?: 'feriado';
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO ponto_dias_especiais (data, colaborador_id, tipo, descricao) VALUES (:d, :c, 'troca', :desc)")
            ->execute([':d' => $feriado, ':c' => $colab, ':desc' => mb_substr("$nomeFer — trocado pela folga de $dg", 0, 160)]);
        $descFolga = mb_substr("Troca do feriado $df ($nomeFer)", 0, 160);
        if ($folgaExist) {
            $pdo->prepare("UPDATE ponto_dias_especiais SET descricao = :desc WHERE id = :id")
                ->execute([':desc' => $descFolga, ':id' => $folgaExist['id']]);
        } else {
            $pdo->prepare("INSERT INTO ponto_dias_especiais (data, colaborador_id, tipo, descricao) VALUES (:d, :c, 'folga', :desc)")
                ->execute([':d' => $folga, ':c' => $colab, ':desc' => $descFolga]);
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Dias do resumo que indicam possível pagamento em dobro: feriado geral
 * TRABALHADO (vira extra integral) no mesmo mês de uma folga pessoal (que
 * pode ser a reposição dele). Devolve ['feriados' => [...], 'folgas' => [...]]
 * ou null se não há risco.
 */
function ponto_alerta_duplo(array $resumo): ?array
{
    $fer = []; $fol = [];
    foreach ($resumo['dias'] as $d) {
        $e = $d['especial'] ?? null;
        if (!$e || empty($d['fechado'])) { continue; }
        if ($e['tipo'] === 'feriado' && empty($e['pessoal']) && $d['trabalhado_min'] > 0) { $fer[] = $d['data']; }
        if ($e['tipo'] === 'folga' && !empty($e['pessoal'])) { $fol[] = $d['data']; }
    }
    return ($fer && $fol) ? ['feriados' => $fer, 'folgas' => $fol] : null;
}

function ponto_especial_excluir(PDO $pdo, int $id): void
{
    $pdo->prepare("DELETE FROM ponto_dias_especiais WHERE id = :id")->execute([':id' => $id]);
}

/** Domingo de Páscoa (algoritmo de Meeus/Gauss) — base dos feriados móveis. */
function ponto_pascoa(int $ano): string
{
    $a = $ano % 19; $b = intdiv($ano, 100); $c = $ano % 100;
    $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30; $i = intdiv($c, 4); $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $mes = intdiv($h + $l - 7 * $m + 114, 31); $dia = (($h + $l - 7 * $m + 114) % 31) + 1;
    return sprintf('%04d-%02d-%02d', $ano, $mes, $dia);
}

/** Feriados nacionais do ano (fixos + móveis pela Páscoa). data => nome. */
function ponto_feriados_nacionais(int $ano): array
{
    $pascoa = strtotime(ponto_pascoa($ano));
    $mov = function ($dias) use ($pascoa) { return date('Y-m-d', strtotime("$dias day", $pascoa)); };
    return [
        "$ano-01-01" => 'Confraternização Universal',
        $mov(-48)    => 'Carnaval (segunda) — facultativo',
        $mov(-47)    => 'Carnaval (terça) — facultativo',
        $mov(-46)    => 'Quarta-feira de Cinzas — facultativo',
        $mov(-2)     => 'Sexta-feira Santa',
        "$ano-04-21" => 'Tiradentes',
        "$ano-05-01" => 'Dia do Trabalho',
        $mov(60)     => 'Corpus Christi — facultativo',
        "$ano-09-07" => 'Independência do Brasil',
        "$ano-10-12" => 'Nossa Senhora Aparecida',
        "$ano-11-02" => 'Finados',
        "$ano-11-15" => 'Proclamação da República',
        "$ano-11-20" => 'Consciência Negra',
        "$ano-12-25" => 'Natal',
    ];
}

/** Importa os feriados nacionais do ano como globais (idempotente). Retorna nº novos. */
function ponto_feriados_importar(PDO $pdo, int $ano): int
{
    if (!ponto_tem_especiais($pdo)) { throw new RuntimeException('Rode o ponto_setup.php primeiro.'); }
    $existe = $pdo->prepare("SELECT 1 FROM ponto_dias_especiais WHERE data = :d AND colaborador_id IS NULL LIMIT 1");
    $ins = $pdo->prepare("INSERT INTO ponto_dias_especiais (data, colaborador_id, tipo, descricao)
                          VALUES (:d, NULL, 'feriado', :desc)");
    $n = 0;
    foreach (ponto_feriados_nacionais($ano) as $data => $nome) {
        $existe->execute([':d' => $data]);
        if ($existe->fetchColumn()) { continue; }
        $ins->execute([':d' => $data, ':desc' => $nome]);
        $n++;
    }
    return $n;
}

// ------------------- Correção em massa (por pessoa) -------------------------
// Substitui as batidas de vários dias de uma vez por um horário padrão (ex.:
// app/celular falhou no mês). Fluxo: prévia editável -> aplicar. Antes de
// gravar, salva um backup JSON das batidas originais em admin/data/ponto_backups
// — dá para restaurar pela própria tela. Generaliza o script único que foi
// usado para a Larissa em set/2026.

/** Máximo de dias numa correção (evita apagar um ano por engano). */
const PONTO_CORRECAO_MAX_DIAS = 62;

function ponto_correcao_dir(): string
{
    return __DIR__ . '/data/ponto_backups';
}

/** "HH:MM" válido (00:00–23:59)? */
function ponto_hora_ok(string $h): bool
{
    return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $h);
}

/**
 * Prévia da correção: uma linha por dia do período, com as batidas atuais, se o
 * dia entra por padrão ('marcar') e os horários sugeridos. Não grava nada.
 *
 * $o = [
 *   'entrada','saida'              => 'HH:MM' (horário padrão),
 *   'almoco_saida','almoco_volta'  => 'HH:MM' ou '' (sem batida de almoço),
 *   'dias_semana'                  => int[] (0=dom..6=sáb),
 *   'pular_especiais'              => bool (feriado/folga/abono ficam de fora),
 *   'usar_previsto'                => bool (usa e_/s_ da jornada quando houver),
 *   'modo'                         => 'problemas' | 'vazios' | 'todos',
 * ]
 */
function ponto_correcao_previa(PDO $pdo, array $pessoa, string $ini, string $fim, array $o): array
{
    $colab = (int) $pessoa['id'];
    $st = $pdo->prepare("SELECT id, data, momento, tipo, origem, observacao, criado_por
                         FROM ponto_batidas
                         WHERE colaborador_id = :c AND data BETWEEN :i AND :f
                         ORDER BY momento ASC, id ASC");
    $st->execute([':c' => $colab, ':i' => $ini, ':f' => $fim]);
    $porDia = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) { $porDia[$b['data']][] = $b; }

    // Dias especiais de todos os meses tocados pelo período.
    $esp = [];
    for ($m = substr($ini, 0, 7); $m <= substr($fim, 0, 7); $m = date('Y-m', strtotime("$m-01 +1 month"))) {
        [$a, $mm] = array_map('intval', explode('-', $m));
        $esp += ponto_especiais_mes($pdo, $colab, $a, $mm);
    }

    $hoje  = date('Y-m-d');
    $modo  = in_array($o['modo'] ?? '', ['vazios', 'todos'], true) ? $o['modo'] : 'problemas';
    $semana = array_map('intval', (array) ($o['dias_semana'] ?? []));
    $linhas = [];
    for ($data = $ini; $data <= $fim; $data = date('Y-m-d', strtotime("$data +1 day"))) {
        $w   = (int) date('w', strtotime($data));
        $bat = $porDia[$data] ?? [];
        $e   = $esp[$data] ?? null;
        $calc = ponto_calc_dia($bat, $pessoa, $w, $e);
        // Entrada aberta HOJE = pessoa trabalhando, não é problema.
        $problema = $bat && (!empty($calc['inconsistente']) || ($calc['aberto'] && $data !== $hoje));

        $marcar = false; $motivo = '';
        if ($data > $hoje) {
            $motivo = 'futuro';
        } elseif (!in_array($w, $semana, true)) {
            $motivo = 'dia da semana fora';
        } elseif ($e && $e['tipo'] !== 'troca' && !empty($o['pular_especiais'])) {
            $motivo = $e['tipo'] . ($e['descricao'] ? ': ' . $e['descricao'] : '');
        } elseif ($modo === 'todos') {
            $marcar = true;
        } elseif ($modo === 'vazios') {
            $marcar = !$bat;
            if (!$marcar) { $motivo = 'já tem batidas'; }
        } else {
            $marcar = !$bat || $problema;
            if (!$marcar) { $motivo = 'batidas ok'; }
        }

        $suf = PONTO_DIAS_SUF[$w];
        $ent = (string) ($o['entrada'] ?? '');
        $sai = (string) ($o['saida'] ?? '');
        if (!empty($o['usar_previsto']) && !empty($pessoa['e_' . $suf]) && !empty($pessoa['s_' . $suf])) {
            $ent = $pessoa['e_' . $suf];
            $sai = $pessoa['s_' . $suf];
        }

        $linhas[] = [
            'data' => $data, 'w' => $w, 'batidas' => $bat, 'especial' => $e,
            'problema' => $problema, 'futuro' => $data > $hoje,
            'marcar' => $marcar, 'motivo' => $motivo,
            'entrada' => $ent, 'saida' => $sai,
            'almoco_saida' => (string) ($o['almoco_saida'] ?? ''),
            'almoco_volta' => (string) ($o['almoco_volta'] ?? ''),
        ];
    }
    return $linhas;
}

/** Valida os horários de um dia da correção. Devolve a lista de batidas [hora, tipo]. */
function ponto_correcao_batidas_dia(string $data, array $h): array
{
    $e  = trim((string) ($h['entrada'] ?? ''));
    $s  = trim((string) ($h['saida'] ?? ''));
    $as = trim((string) ($h['almoco_saida'] ?? ''));
    $av = trim((string) ($h['almoco_volta'] ?? ''));
    $dd = date('d/m', strtotime($data));
    if (!ponto_hora_ok($e) || !ponto_hora_ok($s)) { throw new InvalidArgumentException("$dd: entrada e saída são obrigatórias (HH:MM)."); }
    if ($e >= $s) { throw new InvalidArgumentException("$dd: a saída precisa ser depois da entrada."); }
    if (($as === '') !== ($av === '')) { throw new InvalidArgumentException("$dd: preencha a saída E a volta do almoço (ou deixe as duas vazias)."); }
    if ($as === '') {
        return [[$e, 'entrada'], [$s, 'saida']];
    }
    if (!ponto_hora_ok($as) || !ponto_hora_ok($av)) { throw new InvalidArgumentException("$dd: horário de almoço inválido."); }
    if (!($e < $as && $as < $av && $av < $s)) { throw new InvalidArgumentException("$dd: a ordem precisa ser entrada < saída almoço < volta almoço < saída."); }
    return [[$e, 'entrada'], [$as, 'saida'], [$av, 'entrada'], [$s, 'saida']];
}

/** Grava o backup JSON das batidas de uns dias. Lança se não conseguir (nada é alterado). */
function ponto_correcao_backup(PDO $pdo, int $colab, array $datas, string $autor, string $motivo): string
{
    $dir = ponto_correcao_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        throw new RuntimeException('Não consegui criar a pasta de backup (admin/data/ponto_backups). Nada foi alterado.');
    }
    $in = implode(',', array_fill(0, count($datas), '?'));
    $st = $pdo->prepare("SELECT data, momento, tipo, origem, observacao, criado_por
                         FROM ponto_batidas WHERE colaborador_id = ? AND data IN ($in)
                         ORDER BY momento ASC, id ASC");
    $st->execute(array_merge([$colab], array_values($datas)));
    $nome = $pdo->prepare("SELECT nome FROM estoque_colaboradores WHERE id = ?");
    $nome->execute([$colab]);

    $arq = sprintf('backup_ponto_%d_%s_%s.json', $colab, date('Ymd_His'), bin2hex(random_bytes(3)));
    $conteudo = [
        'colaborador_id' => $colab,
        'nome'           => (string) $nome->fetchColumn(),
        'em'             => date('Y-m-d H:i:s'),
        'autor'          => $autor,
        'motivo'         => $motivo,
        'dias'           => array_values($datas),
        'batidas'        => $st->fetchAll(PDO::FETCH_ASSOC),
    ];
    $ok = @file_put_contents($dir . '/' . $arq, json_encode($conteudo, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    if ($ok === false) { throw new RuntimeException('Não consegui gravar o backup. Nada foi alterado.'); }
    return $arq;
}

/**
 * Aplica a correção: para cada dia, APAGA as batidas existentes e grava as
 * novas (origem admin). Tudo numa transação, com backup antes.
 * $dias = data => ['entrada','saida','almoco_saida','almoco_volta'].
 * Devolve ['dias' => n, 'batidas' => n, 'backup' => arquivo].
 */
function ponto_correcao_aplicar(PDO $pdo, int $colab, array $dias, string $obs, string $autor): array
{
    if ($colab <= 0) { throw new InvalidArgumentException('Pessoa inválida.'); }
    if (!$dias)      { throw new InvalidArgumentException('Nenhum dia marcado.'); }
    if (count($dias) > PONTO_CORRECAO_MAX_DIAS) { throw new InvalidArgumentException('Período grande demais (máx. ' . PONTO_CORRECAO_MAX_DIAS . ' dias).'); }

    $hoje = date('Y-m-d');
    $plano = [];
    foreach ($dias as $data => $h) {
        $data = (string) $data;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || !strtotime($data)) { throw new InvalidArgumentException('Data inválida: ' . $data); }
        if ($data > $hoje) { throw new InvalidArgumentException('Não dá para lançar ponto em dia futuro (' . date('d/m', strtotime($data)) . ').'); }
        $plano[$data] = ponto_correcao_batidas_dia($data, (array) $h);
    }
    ksort($plano);

    $obs = trim($obs) !== '' ? mb_substr(trim($obs), 0, 255) : 'correção em massa';
    $backup = ponto_correcao_backup($pdo, $colab, array_keys($plano), $autor, $obs);

    $n = 0;
    try {
        $pdo->beginTransaction();
        $del = $pdo->prepare("DELETE FROM ponto_batidas WHERE colaborador_id = :c AND data = :d");
        foreach ($plano as $data => $batidas) {
            $del->execute([':c' => $colab, ':d' => $data]);
            foreach ($batidas as [$hora, $tipo]) {
                ponto_batida_salvar($pdo, ['colaborador_id' => $colab, 'data' => $data, 'hora' => $hora,
                                           'tipo' => $tipo, 'observacao' => $obs], $autor);
                $n++;
            }
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['dias' => count($plano), 'batidas' => $n, 'backup' => $backup];
}

/** Backups de correção (mais recentes primeiro). $colab = 0 -> de todos. */
function ponto_correcao_backups(int $colab = 0, int $limite = 15): array
{
    $dir = ponto_correcao_dir();
    if (!is_dir($dir)) { return []; }
    $pad = $colab > 0 ? "backup_ponto_{$colab}_*.json" : 'backup_ponto_*.json';
    $arqs = glob($dir . '/' . $pad) ?: [];
    rsort($arqs);   // nome tem AAAAMMDD_HHMMSS -> ordem cronológica
    $out = [];
    foreach (array_slice($arqs, 0, $limite) as $f) {
        $j = json_decode((string) @file_get_contents($f), true);
        if (!is_array($j)) { continue; }
        $dias = (array) ($j['dias'] ?? []);
        $out[] = [
            'arquivo'     => basename($f),
            'nome'        => (string) ($j['nome'] ?? ''),
            'em'          => (string) ($j['em'] ?? ''),
            'autor'       => (string) ($j['autor'] ?? ''),
            'motivo'      => (string) ($j['motivo'] ?? ''),
            'n_dias'      => count($dias),
            'de'          => $dias ? min($dias) : '',
            'ate'         => $dias ? max($dias) : '',
            'n_batidas'   => count((array) ($j['batidas'] ?? [])),
            'restaurado'  => (string) ($j['restaurado_em'] ?? ''),
        ];
    }
    return $out;
}

/**
 * Desfaz uma correção: devolve os dias do backup ao estado original (apaga o
 * que há neles hoje e reinsere as batidas salvas). Antes, faz backup do estado
 * atual — então restaurar também pode ser desfeito.
 */
function ponto_correcao_restaurar(PDO $pdo, string $arquivo, string $autor): array
{
    if (!preg_match('/^backup_ponto_\d+_\d{8}_\d{6}_[0-9a-f]+\.json$/', $arquivo)) { throw new InvalidArgumentException('Backup inválido.'); }
    $path = ponto_correcao_dir() . '/' . $arquivo;
    $j = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (!is_array($j) || empty($j['colaborador_id']) || empty($j['dias'])) { throw new RuntimeException('Backup não encontrado ou corrompido.'); }

    $colab = (int) $j['colaborador_id'];
    $datas = array_values(array_filter((array) $j['dias'], function ($d) { return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d); }));
    $novo  = ponto_correcao_backup($pdo, $colab, $datas, $autor, 'antes de restaurar ' . $arquivo);

    try {
        $pdo->beginTransaction();
        $del = $pdo->prepare("DELETE FROM ponto_batidas WHERE colaborador_id = :c AND data = :d");
        foreach ($datas as $d) { $del->execute([':c' => $colab, ':d' => $d]); }
        $ins = $pdo->prepare("INSERT INTO ponto_batidas (colaborador_id, data, momento, tipo, origem, observacao, criado_por)
                              VALUES (:c, :d, :m, :t, :o, :obs, :p)");
        foreach ((array) ($j['batidas'] ?? []) as $b) {
            if (!in_array($b['data'] ?? '', $datas, true)) { continue; }
            $ins->execute([
                ':c' => $colab, ':d' => $b['data'], ':m' => $b['momento'],
                ':t' => $b['tipo'] === 'saida' ? 'saida' : 'entrada',
                ':o' => $b['origem'] === 'admin' ? 'admin' : 'kiosk',
                ':obs' => $b['observacao'] ?? null, ':p' => $b['criado_por'] ?? null,
            ]);
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    $j['restaurado_em'] = date('Y-m-d H:i:s');
    $j['restaurado_por'] = $autor;
    @file_put_contents($path, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    return ['colaborador_id' => $colab, 'dias' => count($datas), 'de' => min($datas), 'backup' => $novo];
}

// ------------------- Formatação --------------------------------------------

/** Minutos -> "8h30" (ou "8h" / "0h"). */
function ponto_hm(int $min): string
{
    $sinal = $min < 0 ? '-' : '';
    $min = abs($min);
    $h = intdiv($min, 60); $m = $min % 60;
    return $sinal . $h . 'h' . ($m > 0 ? sprintf('%02d', $m) : '');
}

/** Minutos -> "8:30" (para exportação/contabilidade). */
function ponto_hhmm(int $min): string
{
    $sinal = $min < 0 ? '-' : '';
    $min = abs($min);
    return $sinal . intdiv($min, 60) . ':' . sprintf('%02d', $min % 60);
}

/** Nome curto do dia da semana. */
function ponto_dia_semana(int $w): string
{
    return ['Dom','Seg','Ter','Qua','Qui','Sex','Sáb'][$w] ?? '';
}

/** Rótulo + cor do badge por tipo de pessoa: [texto, cor-bootstrap]. */
function ponto_tipo_info(string $tipo): array
{
    switch ($tipo) {
        case 'socio':       return ['Sócio', 'info'];
        case 'colaborador': return ['Colaborador', 'primary'];
        default:            return ['Freelancer', 'secondary'];
    }
}
