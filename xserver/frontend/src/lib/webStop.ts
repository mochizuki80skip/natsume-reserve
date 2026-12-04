// WEB 予約の一時停止
// A：システムの中で止める（本部の設定。患者様のページに停止のお知らせと店舗の電話番号を出す）
// B：システム全体を止める（サーバーのファイルを入れ替える）ときの、案内ページ（maintenance.html）と .htaccess を作る

export interface StoreHours { rows: { days: string; text: string }[]; closed: string }
export interface WebStopInfo { headline: string; message: string; until: string | null; all: boolean; hours?: StoreHours }
export interface StopStore { code: string; name: string; phone: string; area: string; hours: StoreHours }

/** 電話をかけるリンク（数字と + だけ） */
export const telHref = (phone: string) => `tel:${phone.replace(/[^\d+]/g, '')}`;

/** 「12月10日（木）9:00」のような再開の予定の表示 */
export function untilText(until: string | null): string {
  if (!until) return '';
  const d = new Date(`${until.slice(0, 10)}T00:00:00Z`);
  const wd = ['日', '月', '火', '水', '木', '金', '土'][d.getUTCDay()];
  return `${Number(until.slice(5, 7))}月${Number(until.slice(8, 10))}日（${wd}）${Number(until.slice(11, 13))}:${until.slice(14, 16)}`;
}

/** 「現在、〇〇のためWEB予約を停止中です。」 */
export function headlineOf(reason: string): string {
  const r = reason.trim();
  return r ? `現在、${r}のためWEB予約を停止中です。` : '現在、WEB予約を停止中です。';
}

const esc = (s: string) => s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!);

/** Apache の %{TIME}（YYYYMMDDHHMMSS・サーバーの時刻＝日本時間）の形 */
export function apacheTime(until: string): string {
  return `${until.slice(0, 4)}${until.slice(5, 7)}${until.slice(8, 10)}${until.slice(11, 13)}${until.slice(14, 16)}00`;
}

/**
 * システム全体を止めるときの .htaccess：今の .htaccess の先頭に「すべてのアドレスで案内ページを出す」指定を足す。
 * 再開の日時を決めたときは、その日時を過ぎると自動で元どおりに動く（%{TIME} はサーバーの時刻）
 */
export function stopHtaccess(base: string, until: string | null): string {
  const lines = [
    '# ===== WEB予約システムの一時停止（ここから。元に戻すときは、ここからここまでを消すか、元の .htaccess を上げ直す） =====',
    'RewriteEngine On',
    ...(until ? [`# ${until.slice(0, 16)}（日本時間）を過ぎたら、自動で元どおりに動く`, `RewriteCond %{TIME} <${apacheTime(until)}`] : []),
    'RewriteCond %{REQUEST_URI} !^/maintenance\\.html$',
    'RewriteRule ^ maintenance.html [L]',
    '# ===== 一時停止（ここまで） =====',
    '',
  ];
  return `${lines.join('\n')}${base.trim() ? `${base.replace(/\s+$/, '')}\n` : 'RewriteEngine On\nRewriteBase /\nRewriteRule ^app/ - [F,L]\nRewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\nRewriteRule ^ index.php [L]\n'}`;
}

function hoursHtml(h: StoreHours): string {
  const rows = h.rows.map((r) => `<tr><th>${esc(r.days)}</th><td>${esc(r.text)}</td></tr>`).join('');
  return `<table class="h">${rows}${h.closed ? `<tr><th>休診日</th><td>${esc(h.closed)}</td></tr>` : ''}</table>`;
}

/**
 * システム全体を止めるときの案内ページ（1 ファイルで完結。外のファイルは読み込まない）。
 * 店舗の予約ページ（/s/店舗コード）から来た方には、その店舗を上に大きく出す
 */
export function maintenanceHtml(stores: StopStore[], o: { reason: string; message: string; until: string | null; title?: string }): string {
  const areas = [...new Set(stores.map((s) => s.area))];
  const card = (s: StopStore) => `<div class="store" data-code="${esc(s.code)}"><div class="n">${esc(s.name)}</div>${hoursHtml(s.hours)}<a class="tel" href="${esc(telHref(s.phone))}">📞 ${esc(s.phone)}<small>タップで電話をかける</small></a></div>`;
  const list = areas.map((a) => `${a ? `<h2>${esc(a)}</h2>` : ''}${stores.filter((s) => s.area === a).map(card).join('')}`).join('');
  const until = o.until ? `<p class="until">再開の予定：${esc(untilText(o.until))}</p>` : '';
  return `<!doctype html>
<html lang="ja"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>${esc(o.title ?? 'WEB予約の停止のお知らせ')}</title>
<style>
:root{color-scheme:light}*{box-sizing:border-box}body{margin:0;background:#f5f7fa;color:#1f2937;font-family:"Hiragino Sans","Hiragino Kaku Gothic ProN","Noto Sans JP",Meiryo,sans-serif;line-height:1.7}
main{max-width:520px;margin:0 auto;background:#fff;min-height:100vh;padding:24px 16px 40px}
.icon{width:56px;height:56px;border-radius:50%;background:#fff4e0;color:#b45309;font-size:30px;font-weight:900;display:flex;align-items:center;justify-content:center;margin:0 auto 12px}
h1{font-size:20px;text-align:center;margin:0 0 14px;line-height:1.5}
.msg{background:#f5f7fa;border-radius:10px;padding:12px 14px;font-size:15px;margin:0 0 8px}
.msg b{color:#b42318}.until{font-size:14px;font-weight:700;color:#0f766e;text-align:center;margin:0 0 12px}
h2{font-size:13px;color:#5b6472;margin:18px 0 6px}
.store{border:1px solid #d9dee5;border-radius:12px;padding:12px;margin-bottom:10px}
.store.me{border:2px solid #0f766e;background:#f0faf8}
.n{font-weight:700;font-size:16px}
.h{font-size:12px;color:#5b6472;border-collapse:collapse;margin:4px 0 8px}.h th{text-align:left;padding:0 10px 0 0;font-weight:700;white-space:nowrap;vertical-align:top}.h td{padding:0}
.tel{display:block;text-align:center;background:#0f766e;color:#fff;text-decoration:none;font-weight:700;font-size:19px;border-radius:10px;padding:12px}
.tel small{display:block;font-size:11px;font-weight:400;opacity:.9}
.sub{font-size:12px;color:#5b6472;text-align:center;margin-top:16px}
#others{display:none}
</style></head>
<body><main>
<div class="icon">!</div>
<h1>現在、WEB予約を<br>停止しております</h1>
<p class="msg"><b>${esc(headlineOf(o.reason))}</b><br>${esc(o.message)}</p>
${until}
<div id="mine"></div>
<p id="toggle" style="display:none;text-align:center;margin:6px 0 0"><a href="#others" onclick="document.getElementById('others').style.display='block';this.parentNode.style.display='none';return false">ほかの店舗の電話番号を見る</a></p>
<div id="others">${list}</div>
<p class="sub">すでにご予約済みの方は、ご予約の日時にお越しください。<br>変更・キャンセルもお電話でお願いいたします。</p>
</main>
<script>
(function(){var m=location.pathname.match(/^\\/s\\/([^\\/?#]+)/);var o=document.getElementById('others');
if(!m){o.style.display='block';return}
var code=decodeURIComponent(m[1]);var el=o.querySelector('[data-code="'+code.replace(/"/g,'')+'"]');
if(!el){o.style.display='block';return}
var c=el.cloneNode(true);c.className+=' me';document.getElementById('mine').appendChild(c);document.getElementById('toggle').style.display='block';})();
</script>
</body></html>
`;
}
