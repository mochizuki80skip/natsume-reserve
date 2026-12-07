// 操作がないときのログアウト：最後の操作（マウス・キー・タッチ・スクロール）からの秒数を数え、
// 管理画面の API に「X-Idle：最後の操作から何秒か」を付けて送る（自動の読み直しは操作に数えないため）。サーバーも同じ時間で止める
let last = Date.now();
let installed = false;
const SHARED = 'natsume.lastInput'; // ほかのタブで操作したときも「操作した」に数える（店舗で予約表と新患継続率を別のタブで開くため）

function sharedLast(): number {
  try { return Number(localStorage.getItem(SHARED) ?? 0) || 0; } catch { return 0; }
}

export function secondsSinceInput(): number {
  return Math.floor((Date.now() - Math.max(last, sharedLast())) / 1000);
}

export function installIdleTracking(): void {
  if (installed || typeof window === 'undefined') return;
  installed = true;
  let lastShared = 0;
  const touch = () => {
    last = Date.now();
    if (last - lastShared > 5000) { lastShared = last; try { localStorage.setItem(SHARED, String(last)); } catch { /* 保存できなくても、このタブの操作だけで数える */ } }
  };
  for (const ev of ['pointerdown', 'keydown', 'wheel', 'touchstart', 'scroll']) window.addEventListener(ev, touch, { passive: true, capture: true });
  let lastMove = 0;
  window.addEventListener('mousemove', () => { const n = Date.now(); if (n - lastMove > 5000) { lastMove = n; touch(); } }, { passive: true });
  const orig = window.fetch.bind(window);
  window.fetch = (input: RequestInfo | URL, init?: RequestInit) => {
    try {
      const raw = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
      const u = new URL(raw, window.location.origin);
      if (u.origin === window.location.origin && u.pathname.startsWith('/api/admin/')) {
        const headers = new Headers(init?.headers ?? (input instanceof Request ? input.headers : undefined));
        headers.set('X-Idle', String(secondsSinceInput()));
        return orig(input, { ...init, headers });
      }
    } catch { /* そのまま送る */ }
    return orig(input, init);
  };
}
