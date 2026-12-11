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
