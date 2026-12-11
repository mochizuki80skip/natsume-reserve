// 確認テスト用：画面・API のお名前は「カルテNo 姓」（フルネームは出さない）ので、
// データベースのフルネームから行の id を引いて、画面・API の行を探す
import { execSync } from 'node:child_process';
const DB = process.env.DB_NAME ?? 'booking';
const q = (s) => execSync(`mysql -uroot --default-character-set=utf8mb4 -N ${DB}`, { input: s }).toString().trim();
const esc = (v) => String(v).replace(/\\/g, '\\\\').replace(/'/g, "\\'");

/** table の name 列が name と同じ（like なら含む）行の id */
export function idsByName(table, name, { like = false, col = 'name' } = {}) {
  const out = q(`SELECT id FROM ${table} WHERE ${col} ${like ? `LIKE '%${esc(name)}%'` : `= '${esc(name)}'`}`);
  return out ? out.split('\n') : [];
}
/** rows（id を持つ行）から、フルネームで探す */
export const findByName = (rows, table, name, opt) => { const ids = idsByName(table, name, opt); return (rows ?? []).find((r) => ids.includes(r.id)); };
export const hasName = (rows, table, name, opt) => !!findByName(rows, table, name, opt);

/**
 * 新患継続率など（karte の行）の API の結果で、お名前（画面は「カルテNo 姓」）をデータベースのフルネームに置き換える（確認テストの見分け用）。
 * 画面に出る形は label に残す。res は [status, json]
 */
const KARTE_URL = /^\/api\/admin\/(karte|accidents|hq\/accidents|hq\/karte|jibai\/unclaimed)/;
export function withRealNames(url, res) {
  const j = res?.[1];
  if (j && typeof url === 'string' && /^\/api\/admin\/day\?/.test(url)) return withRealDay(url, res);
  if (j && typeof url === 'string' && /^\/api\/admin\/cell-log\?/.test(url)) {
    // 予約表の「この日の変更の履歴」：前・後の文字をデータベースの記録（フルネーム）に
    for (const r of j.rows ?? []) { const v = q(`SELECT CONCAT(\`before\`, '|~|', \`after\`) FROM cell_log WHERE id='${esc(r.id)}'`); if (v !== '') { const [b0, a0] = v.split('|~|'); r.labelBefore = r.before; r.labelAfter = r.after; r.before = b0; r.after = a0 ?? ''; } }
    return res;
  }
  if (!j || typeof url !== 'string' || !KARTE_URL.test(url)) return res;
  const fix = (r) => {
    if (!r || !r.id || typeof r.name !== 'string') return;
    const n = q(`SELECT name FROM karte WHERE id='${esc(r.id)}'`);
    if (n !== '') { r.label = r.name; r.name = n; }
  };
  for (const k of ['rows', 'accidentPending']) if (Array.isArray(j[k])) j[k].forEach(fix);
  if (Array.isArray(j.stores)) j.stores.forEach((s) => Array.isArray(s.rows) && s.rows.forEach(fix));
  if (j.row) fix(j.row);
  return res;
}

/**
 * 予約表（/api/admin/day）の結果で、セルの文字（画面は「カルテNo 姓」）をデータベースの文字（フルネーム）に置き換える。
 * キャンセル・変更名簿のお名前も。画面に出る形は label に残す
 */
export function withRealDay(url, res) {
  const j = res?.[1];
  const d = j?.data;
  if (!d || !j.storeCode) return res;
  const date = new URL('http://x' + url).searchParams.get('date') ?? d.date;
  const rows = q(`SELECT c.time, c.bed, c.text FROM cell c JOIN store s ON s.id = c.storeId WHERE s.code='${esc(j.storeCode)}' AND c.date='${esc(date)}'`);
  const real = new Map(rows ? rows.split('\n').map((l) => { const [t, b, ...x] = l.split('\t'); return [`${t}:${b}`, x.join('\t')]; }) : []);
  for (const c of d.cells ?? []) { const r = real.get(`${c.time}:${c.bed}`); if (r !== undefined && r !== c.text) { c.label = c.text; c.text = r; } }
  for (const c of d.cancels ?? []) { const n = q(`SELECT name FROM cancel_log WHERE id='${esc(c.id)}'`); if (n !== '') { c.label = c.name; c.name = n; } }
  return res;
}
