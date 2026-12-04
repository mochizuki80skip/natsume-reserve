import { describe, expect, it } from 'vitest';
import { apacheTime, headlineOf, maintenanceHtml, stopHtaccess, untilText } from './webStop';

const base = 'RewriteEngine On\nRewriteBase /\nRewriteRule ^ index.php [L]\n';
const stores = [
  { code: 'S001', name: '見本接骨院 駅前店', phone: '054-000-0000', area: '見本東', hours: { rows: [{ days: '月〜金', text: '9:00–12:00 ／ 15:00–20:00' }], closed: '日曜・祝日' } },
  { code: 'S002', name: '見本接骨院 西口店', phone: '054-000-0002', area: '見本西', hours: { rows: [], closed: '' } },
];

describe('WEB予約の停止', () => {
  it('お知らせの見出し', () => {
    expect(headlineOf('システムメンテナンス')).toBe('現在、システムメンテナンスのためWEB予約を停止中です。');
    expect(headlineOf(' ')).toBe('現在、WEB予約を停止中です。');
  });
  it('再開の予定の表示', () => {
    expect(untilText('2026-12-10 09:00')).toBe('12月10日（木）9:00');
    expect(untilText(null)).toBe('');
  });
  it('全体を止める .htaccess：先頭に止める指定・再開の日時は %{TIME}・元の中身は残す', () => {
    expect(apacheTime('2026-12-10 09:30')).toBe('20261210093000');
    const h = stopHtaccess(base, '2026-12-10 09:30');
    expect(h.indexOf('RewriteCond %{TIME} <20261210093000')).toBeLessThan(h.indexOf('RewriteRule ^ maintenance.html [L]'));
    expect(h).toContain('RewriteCond %{REQUEST_URI} !^/maintenance\\.html$');
    expect(h.endsWith(base)).toBe(true);
    expect(stopHtaccess(base, null)).not.toContain('%{TIME}');
  });
  it('案内ページ：全店の電話番号（タップで電話）・受付時間・エリア、文字は無害化', () => {
    const html = maintenanceHtml(stores, { reason: '<b>点検</b>', message: 'お電話でお願いします', until: '2026-12-10 09:00' });
    expect(html).toContain('href="tel:0540000000"');
    expect(html).toContain('href="tel:0540000002"');
    expect(html).toContain('9:00–12:00 ／ 15:00–20:00');
    expect(html).toContain('<h2>見本東</h2>');
    expect(html).toContain('現在、&lt;b&gt;点検&lt;/b&gt;のためWEB予約を停止中です。');
    expect(html).toContain('再開の予定：12月10日（木）9:00');
    expect(html).toContain('data-code="S001"');
  });
});
