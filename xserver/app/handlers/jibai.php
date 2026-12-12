<?php
// 自賠責請求の速報集計 API（店舗：/api/admin/jibai/...、本部：/api/admin/hq/jibai...）
declare(strict_types=1);

/** 店舗（本部が店舗切替中も含む）の対象月データ */
function jibai_get(): never
{
    $ctx = Auth::context();
    Jibai::ensureTables();
    $ym = Http::query('ym', '');
    if (!Jibai::isValidYm($ym)) $ym = Jibai::currentYm();
    $sid = $ctx['store']['id'];
    $claims = Jibai::claims($sid, $ym);
    Http::json([
        'ym' => $ym,
        'currentYm' => Jibai::currentYm(),
        'store' => ['code' => $ctx['store']['code'], 'name' => $ctx['store']['name']],
        'isHq' => $ctx['session']['role'] === 'hq',
        'month' => Jibai::month($sid, $ym),
        'claims' => $claims,
        'total' => array_sum(array_map(fn($c) => $c['amount'], $claims)),
        'verifiedTotal' => array_sum(array_map(fn($c) => $c['verifiedAmount'] ?? 0, $claims)),
        'months' => Jibai::monthsWithData($sid),
        // 他の月の画面で登録された、この月分（請求月＝この月）の明細。この月の合計に含める
        'otherScreens' => array_map(fn($r) => ['screenYm' => $r['ym'], 'count' => (int)$r['n'], 'total' => (int)$r['total']],
            Db::all('SELECT ym, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM jibai_claim WHERE storeId = ? AND invoiceYm = ? AND ym <> ? GROUP BY ym ORDER BY ym', [$sid, $ym, $ym])),
        'logs' => Jibai::logs($sid, $ym),
        'nameRetentionDays' => Jibai::setting()['nameRetentionDays'],
    ]);
}

/** 店舗は提出済みの月を編集できない（「提出を取り消す」で再開する） */
function jibai_assert_editable(array $ctx, string $ym): void
{
    if ($ctx['session']['role'] === 'hq') return;
    $m = Jibai::month($ctx['store']['id'], $ym);
    if ($m && $m['status'] === 'SUBMITTED') throw new HttpError(409, 'この月は提出済みです。修正するには「提出を取り消す」を押してください');
}

/** 明細の一括保存（id があれば更新、無ければ追加） */
function jibai_claims_put(): never
{
    $ctx = Auth::context();
    Jibai::ensureTables();
    Http::requireJson();
    $b = Http::body();
    $ym = (string)($b['ym'] ?? '');
    if (!Jibai::isValidYm($ym)) Http::error('対象月が不正です', 400);
    $rows = $b['claims'] ?? null;
    if (!is_array($rows) || count($rows) > 500) Http::error('bad request', 400);
    jibai_assert_editable($ctx, $ym);
    $sid = $ctx['store']['id'];
    $by = $ctx['session']['code'];
    $isHq = $ctx['session']['role'] === 'hq';
    $added = 0;
    $updated = 0;
    Db::transaction(function () use ($rows, $sid, $ym, $by, $isHq, &$added, &$updated) {
        $seq = (int)Db::one('SELECT COALESCE(MAX(seq), 0) AS m FROM jibai_claim WHERE storeId = ? AND ym = ? FOR UPDATE', [$sid, $ym])['m'];
        foreach ($rows as $r) {
            if (!is_array($r)) throw new HttpError(400, 'bad request');
            $patientNo = mb_substr(Text::halfNo((string)($r['patientNo'] ?? '')), 0, 20); // 全角も半角に
            $invoiceYm = isset($r['invoiceYm']) && is_string($r['invoiceYm']) && Jibai::isValidYm($r['invoiceYm']) ? $r['invoiceYm'] : null; // 請求書に印字された「令和 年 月」
            $patientName = isset($r['patientName']) && is_string($r['patientName']) ? mb_substr(trim($r['patientName']), 0, 40) : '';
            $days = ($r['days'] ?? null) === null || $r['days'] === '' ? null : Http::int($r, 'days', 0, 31);
            $amount = Http::int($r, 'amount', 0, Jibai::MAX_AMOUNT);
            $source = (($r['source'] ?? '') === 'OCR') ? 'OCR' : 'MANUAL';
            $id = isset($r['id']) && is_string($r['id']) && preg_match('/^[0-9a-f]{24}$/', $r['id']) ? $r['id'] : null;
            if ($id) {
                $old = Db::one('SELECT * FROM jibai_claim WHERE id = ? AND storeId = ? AND ym = ?', [$id, $sid, $ym]);
                if (!$old) throw new HttpError(404, '明細が見つかりません（他の端末で削除された可能性があります）');
                // 画面のお名前は「カルテNo 姓」。そのまま送られてきたら、元のお名前のまま
                if ($old['patientName'] !== null && ($patientName === Pii::karteOnly((string)$old['patientNo']) || $patientName === Pii::label($sid, (string)$old['patientName'], (string)$old['patientNo']))) $patientName = (string)$old['patientName'];
                if ($old['verifiedAmount'] !== null && !$isHq && (int)$old['amount'] !== $amount) throw new HttpError(409, '経理確認済みの明細の金額は店舗では変更できません');
                Db::exec('UPDATE jibai_claim SET patientNo = ?, patientName = ?, days = ?, amount = ?, invoiceYm = ? WHERE id = ?', [$patientNo, $patientName === '' ? null : $patientName, $days, $amount, $invoiceYm, $id]);
                if ((int)$old['amount'] !== $amount || (string)$old['patientNo'] !== $patientNo || ($old['days'] === null ? null : (int)$old['days']) !== $days) {
                    Jibai::log($sid, $ym, $id, 'update', sprintf('%s %s円 → %s %s円', $old['patientNo'], number_format((int)$old['amount']), $patientNo, number_format($amount)), $by);
                }
                $updated++;
            } else {
                $id = Db::newId();
                Db::exec('INSERT INTO jibai_claim (id, storeId, ym, seq, invoiceYm, patientNo, patientName, days, amount, source, createdBy) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$id, $sid, $ym, ++$seq, $invoiceYm, $patientNo, $patientName === '' ? null : $patientName, $days, $amount, $source, $by]);
                Jibai::log($sid, $ym, $id, 'add', sprintf('%s %s円（%s）', $patientNo, number_format($amount), $source === 'OCR' ? '読み取り' : '手入力'), $by);
                $added++;
            }
        }
        // 提出済みの月を本部が直した場合も月の行は残す。未作成なら DRAFT で作る
        Db::exec('INSERT INTO jibai_month (id, storeId, ym, status) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE updatedAt = CURRENT_TIMESTAMP', [Db::newId(), $sid, $ym, 'DRAFT']);
    });
    $claims = Jibai::claims($sid, $ym);
    Http::json(['ok' => true, 'added' => $added, 'updated' => $updated, 'claims' => $claims, 'total' => array_sum(array_map(fn($c) => $c['amount'], $claims))]);
}

function jibai_claims_delete(): never
{
    $ctx = Auth::context();
    Jibai::ensureTables();
    Http::requireJson();
    $b = Http::body();
    $id = (string)($b['id'] ?? '');
    $old = Db::one('SELECT * FROM jibai_claim WHERE id = ? AND storeId = ?', [$id, $ctx['store']['id']]);
    if (!$old) Http::error('not found', 404);
    jibai_assert_editable($ctx, $old['ym']);
    if ($old['verifiedAmount'] !== null && $ctx['session']['role'] !== 'hq') Http::error('経理確認済みの明細は店舗では削除できません', 409);
    Db::exec('DELETE FROM jibai_claim WHERE id = ?', [$id]);
    Jibai::log($ctx['store']['id'], $old['ym'], $id, 'delete', sprintf('%s %s円', $old['patientNo'], number_format((int)$old['amount'])), $ctx['session']['code']);
    Http::json(['ok' => true]);
}

/** 月の提出（確定）と取り消し */
function jibai_submit(): never
{
    $ctx = Auth::context();
    Jibai::ensureTables();
    Http::requireJson();
    $b = Http::body();
    $ym = (string)($b['ym'] ?? '');
    if (!Jibai::isValidYm($ym)) Http::error('対象月が不正です', 400);
    $action = (string)($b['action'] ?? 'submit');
    $sid = $ctx['store']['id'];
    $by = $ctx['session']['code'];
    // 未請求者数（提出・請求者なしのときに必ず入れる。0 人も入れる）
    $unclaimed = null;
    if ($action === 'submit' || $action === 'submit_empty') {
        $u = $b['unclaimed'] ?? null;
        if ($u === null || $u === '' || !is_numeric($u) || (int)$u != $u || (int)$u < 0 || (int)$u > 999) Http::error('未請求者数（請求ができていない自賠の患者様の人数）を入れてください。いない場合は 0 です', 400);
        $unclaimed = (int)$u;
    }
    if ($action === 'submit') {
        $n = (int)Db::one('SELECT COUNT(*) AS n FROM jibai_claim WHERE storeId = ? AND ym = ?', [$sid, $ym])['n'];
        if ($n === 0) Http::error('明細が 1 件もありません。自賠請求が無い月は「0 件で提出」を押してください', 400);
        $missing = (int)Db::one('SELECT COUNT(*) AS n FROM jibai_claim WHERE storeId = ? AND ym = ? AND invoiceYm IS NULL', [$sid, $ym])['n'];
        if ($missing > 0) Http::error("請求月が未選択の明細が {$missing} 件あります。何年何月分かを選んで保存してから提出してください", 400);
        Db::exec('INSERT INTO jibai_month (id, storeId, ym, status, submittedAt, submittedBy, unclaimed) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), submittedAt = VALUES(submittedAt), submittedBy = VALUES(submittedBy), unclaimed = VALUES(unclaimed)',
            [Db::newId(), $sid, $ym, 'SUBMITTED', Time::nowJstDateTime(), $by, $unclaimed]);
        $total = (int)Db::one('SELECT COALESCE(SUM(amount), 0) AS t FROM jibai_claim WHERE storeId = ? AND ym = ?', [$sid, $ym])['t'];
        Jibai::log($sid, $ym, null, 'submit', sprintf('%d 件 %s円・未請求 %d 人', $n, number_format($total), $unclaimed), $by);
    } elseif ($action === 'submit_empty') {
        $n = (int)Db::one('SELECT COUNT(*) AS n FROM jibai_claim WHERE storeId = ? AND ym = ?', [$sid, $ym])['n'];
        if ($n > 0) Http::error('明細があるので通常の「提出」を押してください', 400);
        Db::exec('INSERT INTO jibai_month (id, storeId, ym, status, submittedAt, submittedBy, unclaimed) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), submittedAt = VALUES(submittedAt), submittedBy = VALUES(submittedBy), unclaimed = VALUES(unclaimed)',
            [Db::newId(), $sid, $ym, 'SUBMITTED', Time::nowJstDateTime(), $by, $unclaimed]);
        Jibai::log($sid, $ym, null, 'submit', sprintf('0 件（自賠請求なし）・未請求 %d 人', $unclaimed), $by);
    } elseif ($action === 'move') {
        // 提出月を変える：提出した明細と「提出済み」を、別の月（本来の提出月）へ移す（例：10 月分を 11 月の画面で提出してしまった）
        $to = (string)($b['to'] ?? '');
        if (!Jibai::isValidYm($to) || $to === $ym) Http::error('移す先の月を選んでください', 400);
        $m = Jibai::month($sid, $ym);
        if (!$m || $m['status'] !== 'SUBMITTED') Http::error('提出済みの月だけ、提出月を変えられます', 400);
        $tm = Jibai::month($sid, $to);
        if ($tm && $tm['status'] === 'SUBMITTED') Http::error('移す先の月はもう提出済みです。先に、その月の「提出を取り消す」を押してください', 409);
        $n = 0;
        Db::transaction(function () use ($sid, $ym, $to, $m, $by, &$n) {
            // 明細は移す先の月の続きの番号にする
            $seq = (int)Db::one('SELECT COALESCE(MAX(seq), 0) AS m FROM jibai_claim WHERE storeId = ? AND ym = ? FOR UPDATE', [$sid, $to])['m'];
            foreach (Db::all('SELECT id FROM jibai_claim WHERE storeId = ? AND ym = ? ORDER BY seq ASC, createdAt ASC, id ASC', [$sid, $ym]) as $c) {
                Db::exec('UPDATE jibai_claim SET ym = ?, seq = ? WHERE id = ?', [$to, ++$seq, $c['id']]);
                $n++;
            }
            Db::exec('INSERT INTO jibai_month (id, storeId, ym, status, submittedAt, submittedBy, unclaimed) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), submittedAt = VALUES(submittedAt), submittedBy = VALUES(submittedBy), unclaimed = VALUES(unclaimed)',
                [Db::newId(), $sid, $to, 'SUBMITTED', $m['submittedAt'], $m['submittedBy'], $m['unclaimed']]);
            Db::exec('DELETE FROM jibai_month WHERE storeId = ? AND ym = ?', [$sid, $ym]);
            Jibai::log($sid, $to, null, 'submit', sprintf('%s の画面から提出月を変更（%d 件）', $ym, $n), $by);
            Jibai::log($sid, $ym, null, 'reopen', sprintf('提出月を %s に変更（%d 件を移動）', $to, $n), $by);
        });
        Http::json(['ok' => true, 'moved' => $n, 'to' => $to, 'month' => Jibai::month($sid, $ym)]);
    } elseif ($action === 'reopen') {
        $m = Jibai::month($sid, $ym);
        if (!$m || $m['status'] !== 'SUBMITTED') Http::error('提出されていません', 400);
        Db::exec('UPDATE jibai_month SET status = ?, submittedAt = NULL, submittedBy = NULL, unclaimed = NULL WHERE storeId = ? AND ym = ?', ['DRAFT', $sid, $ym]);
        Jibai::log($sid, $ym, null, 'reopen', null, $by);
    } else {
        Http::error('bad request', 400);
    }
    Http::json(['ok' => true, 'month' => Jibai::month($sid, $ym)]);
}

/** 経理確認（本部のみ）：確定金額の登録・取り消し・メモ */
function jibai_verify(): never
{
    $ctx = Auth::context();
    Auth::requireHq();
    Jibai::ensureTables();
    Http::requireJson();
    $b = Http::body();
    $id = (string)($b['id'] ?? '');
    $old = Db::one('SELECT * FROM jibai_claim WHERE id = ? AND storeId = ?', [$id, $ctx['store']['id']]);
    if (!$old) Http::error('not found', 404);
    $by = $ctx['session']['code'];
    $note = array_key_exists('note', $b) ? mb_substr(trim((string)$b['note']), 0, 200) : ($old['note'] ?? '');
    if (array_key_exists('verifiedAmount', $b) && $b['verifiedAmount'] === null) {
        Db::exec('UPDATE jibai_claim SET verifiedAmount = NULL, verifiedAt = NULL, verifiedBy = NULL, note = ? WHERE id = ?', [$note === '' ? null : $note, $id]);
        if ($old['verifiedAmount'] !== null) Jibai::log($ctx['store']['id'], $old['ym'], $id, 'unverify', $old['patientNo'], $by);
    } elseif (array_key_exists('verifiedAmount', $b)) {
        $v = Http::int($b, 'verifiedAmount', 0, Jibai::MAX_AMOUNT);
        Db::exec('UPDATE jibai_claim SET verifiedAmount = ?, verifiedAt = ?, verifiedBy = ?, note = ? WHERE id = ?', [$v, Time::nowJstDateTime(), $by, $note === '' ? null : $note, $id]);
        $diff = $v - (int)$old['amount'];
        Jibai::log($ctx['store']['id'], $old['ym'], $id, 'verify', sprintf('%s 確定 %s円%s', $old['patientNo'], number_format($v), $diff === 0 ? '' : sprintf('（速報との差 %+s円）', number_format($diff))), $by);
    } else {
        Db::exec('UPDATE jibai_claim SET note = ? WHERE id = ?', [$note === '' ? null : $note, $id]);
    }
    Http::json(['ok' => true, 'claim' => Jibai::claimRow(Db::one('SELECT * FROM jibai_claim WHERE id = ?', [$id]))]);
}

/** 本部：指定月の店舗別合計と全社合計 */
function hq_jibai(): never
{
    Auth::requireViewAll(); // 経理・管轄MG も見られる（経理確認は今までどおり本部）
    Jibai::ensureTables();
    $ym = Http::query('ym', '');
    if (!Jibai::isValidYm($ym)) $ym = Jibai::currentYm();
    $stores = Db::all('SELECT id, code, name, active FROM store WHERE active = 1 ORDER BY code ASC');
    // 合計は請求月（請求書に印字された月。未設定なら登録した画面の月）で集計する
    $agg = [];
    foreach (Db::all('SELECT storeId, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total, SUM(CASE WHEN verifiedAmount IS NULL THEN 0 ELSE 1 END) AS vn, COALESCE(SUM(verifiedAmount), 0) AS vtotal, SUM(CASE WHEN source = ? THEN 1 ELSE 0 END) AS ocr, SUM(CASE WHEN ym <> ? THEN 1 ELSE 0 END) AS late, COALESCE(SUM(CASE WHEN ym <> ? THEN amount ELSE 0 END), 0) AS lateTotal FROM jibai_claim WHERE COALESCE(invoiceYm, ym) = ? GROUP BY storeId', ['OCR', $ym, $ym, $ym]) as $r) {
        $agg[$r['storeId']] = $r;
    }
    // この月に出した明細（この月の画面で登録した分）：合計と、うち月遅れ（請求月が前の月）
    $sent = [];
    foreach (Db::all('SELECT storeId, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total, SUM(CASE WHEN invoiceYm IS NOT NULL AND invoiceYm < ym THEN 1 ELSE 0 END) AS ln, COALESCE(SUM(CASE WHEN invoiceYm IS NOT NULL AND invoiceYm < ym THEN amount ELSE 0 END), 0) AS lt FROM jibai_claim WHERE ym = ? GROUP BY storeId', [$ym]) as $r) $sent[$r['storeId']] = $r;
    // この月の画面で登録したが、別の月分として集計される明細（件数）
    $out = [];
    foreach (Db::all('SELECT storeId, COUNT(*) AS n FROM jibai_claim WHERE ym = ? AND invoiceYm IS NOT NULL AND invoiceYm <> ym GROUP BY storeId', [$ym]) as $r) $out[$r['storeId']] = (int)$r['n'];
    $months = [];
    foreach (Db::all('SELECT * FROM jibai_month WHERE ym = ?', [$ym]) as $r) $months[$r['storeId']] = $r;
    $rows = [];
    $sum = ['count' => 0, 'total' => 0, 'verifiedCount' => 0, 'verifiedTotal' => 0, 'submitted' => 0];
    foreach ($stores as $s) {
        $a = $agg[$s['id']] ?? null;
        $m = $months[$s['id']] ?? null;
        $row = [
            'code' => $s['code'], 'name' => $s['name'],
            'status' => $m ? (string)$m['status'] : 'NONE',
            'submittedAt' => $m ? $m['submittedAt'] : null,
            'submittedBy' => $m ? $m['submittedBy'] : null,
            'unclaimed' => $m && $m['status'] === 'SUBMITTED' && isset($m['unclaimed']) ? (int)$m['unclaimed'] : null, // 未請求者数（本部・MG の「請求者なし」では入らない）
            'count' => $a ? (int)$a['n'] : 0,
            'total' => $a ? (int)$a['total'] : 0,
            'ocrCount' => $a ? (int)$a['ocr'] : 0,
            'lateCount' => $a ? (int)$a['late'] : 0,
            'lateTotal' => $a ? (int)$a['lateTotal'] : 0,
            'movedOut' => $out[$s['id']] ?? 0,
            'verifiedCount' => $a ? (int)$a['vn'] : 0,
            'verifiedTotal' => $a ? (int)$a['vtotal'] : 0,
            'sentCount' => (int)($sent[$s['id']]['n'] ?? 0), 'sentTotal' => (int)($sent[$s['id']]['total'] ?? 0),
            'sentLateCount' => (int)($sent[$s['id']]['ln'] ?? 0), 'sentLateTotal' => (int)($sent[$s['id']]['lt'] ?? 0),
        ];
        foreach (['sentCount', 'sentTotal', 'sentLateCount', 'sentLateTotal'] as $k) $sum[$k] = ($sum[$k] ?? 0) + $row[$k];
        $sum['count'] += $row['count'];
        $sum['total'] += $row['total'];
        $sum['verifiedCount'] += $row['verifiedCount'];
        $sum['verifiedTotal'] += $row['verifiedTotal'];
        if ($row['status'] === 'SUBMITTED') $sum['submitted']++;
        $sum['unclaimed'] = ($sum['unclaimed'] ?? 0) + (int)($row['unclaimed'] ?? 0);
        $rows[] = $row;
    }
    // 過去 12 か月の全社合計（推移）
    $trend = array_map(fn($r) => ['ym' => $r['ym'], 'count' => (int)$r['n'], 'total' => (int)$r['total'], 'verifiedTotal' => (int)$r['vtotal']],
        Db::all('SELECT COALESCE(invoiceYm, ym) AS ym, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total, COALESCE(SUM(verifiedAmount), 0) AS vtotal FROM jibai_claim GROUP BY COALESCE(invoiceYm, ym) ORDER BY 1 DESC LIMIT 12'));
    Http::json([
        'ym' => $ym,
        'currentYm' => Jibai::currentYm(),
        'rows' => $rows,
        'sum' => $sum,
        'storeCount' => count($stores),
        'trend' => $trend,
        'setting' => Jibai::setting(),
    ]);
}

function hq_jibai_settings_put(): never
{
    Auth::requireHq();
    Jibai::ensureTables();
    Http::requireJson();
    $b = Http::body();
    try {
        $days = Http::int($b, 'nameRetentionDays', 7, 3650);
    } catch (HttpError) {
        Http::error('保持日数は 7〜3650 の範囲で入力してください', 400);
    }
    Jibai::setting();
    Db::exec('UPDATE jibai_setting SET nameRetentionDays = ? WHERE id = 1', [$days]);
    Http::json(['ok' => true, 'setting' => Jibai::setting()]);
}

/**
 * 本部・管轄MG：請求者なし（0 件で提出）にする（{ ym, stores: [店舗コード…] }）。
 * その月の画面の明細が 0 件で、まだ提出していない店舗だけ（管轄MG は管轄の店舗だけ）
 */
function hq_jibai_submit_empty(): never
{
    $s = Auth::requireSession();
    if ($s['role'] !== 'hq' && $s['role'] !== 'mg') Http::error('forbidden', 403);
    Jibai::ensureTables();
    Http::requireJson();
    $b = Http::body();
    $ym = (string)($b['ym'] ?? '');
    if (!Jibai::isValidYm($ym)) Http::error('対象月が不正です', 400);
    $codes = is_array($b['stores'] ?? null) ? array_values(array_unique(array_map('strval', $b['stores']))) : [];
    if (!$codes || count($codes) > 500) Http::error('店舗を選んでください', 400);
    $allowed = $s['role'] === 'mg' ? array_column(Auth::mgStores(), 'code') : null;
    $by = (string)$s['code'];
    $done = []; $skipped = [];
    foreach ($codes as $code) {
        $st = Db::one('SELECT id, name FROM store WHERE code = ? AND active = 1', [$code]);
        if (!$st || ($allowed !== null && !in_array($code, $allowed, true))) { $skipped[] = $code; continue; }
        $n = (int)Db::one('SELECT COUNT(*) AS n FROM jibai_claim WHERE storeId = ? AND ym = ?', [$st['id'], $ym])['n'];
        $m = Jibai::month($st['id'], $ym);
        if ($n > 0 || ($m && $m['status'] === 'SUBMITTED')) { $skipped[] = $code; continue; }
        Db::exec('INSERT INTO jibai_month (id, storeId, ym, status, submittedAt, submittedBy) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), submittedAt = VALUES(submittedAt), submittedBy = VALUES(submittedBy)',
            [Db::newId(), $st['id'], $ym, 'SUBMITTED', Time::nowJstDateTime(), $by]);
        Jibai::log($st['id'], $ym, null, 'submit', '0 件（請求者なし・本部で提出）', $by);
        $done[] = $code;
    }
    Http::json(['ok' => true, 'done' => $done, 'skipped' => $skipped]);
}

// ---------- 自賠の未請求者リスト ----------
// 新患継続率の新自（初診が自賠）の方のうち、自賠請求のスクショ（登録した明細）に同じカルテNo（患者番号）が 1 度も無い方。
// 自賠請求を使い始めた月（全店でいちばん早い月）から、先月までの初診が対象（今月の初診は請求前なので数えない）。店舗は理由を入れる・除くを選べる

/** 店舗ごとの未請求者（$storeIds の店舗）。[storeId => rows] と、使い始めた月 */
function jibai_unclaimed_rows(array $storeIds): array
{
    Jibai::ensureTables();
    $start = Db::one('SELECT MIN(ym) AS m FROM (SELECT ym FROM jibai_month UNION ALL SELECT ym FROM jibai_claim) t')['m'] ?? null;
    if (!$start || !$storeIds) return [[], $start];
    $thisMonth = substr(Time::nowJst()['date'], 0, 7) . '-01';
    $claimed = [];
    foreach (Db::all('SELECT storeId, patientNo FROM jibai_claim WHERE storeId IN (' . Db::inList($storeIds) . ')', $storeIds) as $c) {
        $k = Churn::cardKey($c['patientNo']);
        if ($k !== '') $claimed[$c['storeId']][$k] = true;
    }
    $out = [];
    foreach (Db::all("SELECT id, storeId, date, karteNo, name, staff, unclaimedReason, unclaimedExcluded FROM karte WHERE kind = 'ACCIDENT' AND date >= ? AND date < ? AND storeId IN (" . Db::inList($storeIds) . ') ORDER BY date ASC', array_merge([$start . '-01', $thisMonth], $storeIds)) as $k) {
        $key = Churn::cardKey($k['karteNo']);
        if ($key !== '' && isset($claimed[$k['storeId']][$key])) continue;
        $out[$k['storeId']][] = ['id' => $k['id'], 'date' => $k['date'], 'karteNo' => (string)$k['karteNo'], 'name' => Pii::karteOnly((string)$k['karteNo']), // 自賠はカルテNo だけ 'staff' => (string)$k['staff'],
            'reason' => (string)$k['unclaimedReason'], 'excluded' => (bool)(int)$k['unclaimedExcluded'], 'noKarteNo' => $key === ''];
    }
    return [$out, $start];
}

/** 店舗：自店舗の未請求者。本部・管轄MG・経理：店舗ごとの人数（と一覧） */
function jibai_unclaimed_get(): never
{
    $s = Auth::requireSession();
    // 店舗の自賠請求のページ（本部・管轄MG が店舗を切り替えて開いたときも）：その店舗の一覧
    if ($s['role'] === 'store' || Http::query('scope') === 'store') {
        $st = Auth::context()['store'];
        [$rows, $start] = jibai_unclaimed_rows([$st['id']]);
        $list = $rows[$st['id']] ?? [];
        Http::json(['start' => $start, 'rows' => $list, 'count' => count(array_filter($list, fn($r) => !$r['excluded'])), 'canEdit' => Auth::canEditStore($s, $st)]);
    }
    if (!in_array($s['role'], ['hq', 'mg', 'acct'], true)) Http::error('forbidden', 403);
    $stores = Settings::storesInOrder($s['role'] === 'hq' ? 'active = 1 AND jibaiOnly = 0' : 'active = 1 AND jibaiOnly = 0 AND hqOnly = 0', [], false);
    [$rows, $start] = jibai_unclaimed_rows(array_column($stores, 'id'));
    $out = [];
    foreach ($stores as $st) {
        $list = $rows[$st['id']] ?? [];
        $out[] = ['code' => $st['code'], 'name' => $st['name'], 'area' => $st['area'] ?? '', 'count' => count(array_filter($list, fn($r) => !$r['excluded'])), 'rows' => $list, 'canEdit' => Auth::canEditStore($s, $st)];
    }
    Http::json(['start' => $start, 'stores' => $out, 'mine' => $s['role'] === 'mg' ? array_column(Auth::mgStores(), 'code') : null]);
}

/** 理由・除く（{ id, reason?, excluded? }） */
function jibai_unclaimed_put(): never
{
    $s = Auth::requireSession();
    Http::requireJson();
    $b = Http::body();
    $k = Db::one("SELECT id, storeId FROM karte WHERE id = ? AND kind = 'ACCIDENT'", [(string)($b['id'] ?? '')]);
    if (!$k) Http::error('見つかりません', 404);
    $st = Db::one('SELECT * FROM store WHERE id = ?', [$k['storeId']]);
    if ($s['role'] === 'store' ? Auth::context()['store']['id'] !== $k['storeId'] : !in_array($s['role'], ['hq', 'mg'], true)) Http::error('見つかりません', 404);
    if (!$st) Http::error('見つかりません', 404);
    if (!Auth::canEditStore($s, $st)) Http::error('この店舗は見るだけです', 403);
    if (array_key_exists('reason', $b)) Db::exec('UPDATE karte SET unclaimedReason = ? WHERE id = ?', [mb_substr(trim((string)$b['reason']), 0, 200), $k['id']]);
    if (array_key_exists('excluded', $b)) Db::exec('UPDATE karte SET unclaimedExcluded = ? WHERE id = ?', [!empty($b['excluded']) ? 1 : 0, $k['id']]);
    Http::json(['ok' => true]);
}
