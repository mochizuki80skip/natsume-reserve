// 操作がないまま決めた時間（本部・管轄MG・経理 30 分、店舗 2 時間）がたったらログアウトする。1 分前にお知らせを出す
import { useEffect, useState } from 'react';
import { installIdleTracking, secondsSinceInput } from '@/lib/idle';

export default function IdleLogout({ minutes, loginPath }: { minutes: number; loginPath: string }) {
  const [warn, setWarn] = useState(false);
  useEffect(() => {
    installIdleTracking();
    const limit = minutes * 60;
    const id = setInterval(async () => {
      const idle = secondsSinceInput();
      setWarn(idle >= limit - 60 && idle < limit);
      if (idle >= limit) {
        clearInterval(id);
        await fetch('/api/admin/logout', { method: 'POST', redirect: 'manual' }).catch(() => undefined);
        window.location.assign(`${loginPath}?idle=1&next=${encodeURIComponent(window.location.pathname + window.location.search)}`);
      }
    }, 5000);
    return () => clearInterval(id);
  }, [minutes, loginPath]);
  if (!warn) return null;
  return (
    <div role="alert" className="no-print fixed inset-x-0 top-0 z-[60] bg-amber-500 px-3 py-2 text-center text-sm font-bold text-white">
      操作がないため、まもなくログアウトします（画面を押すか、キーを押すと続けて使えます）
    </div>
  );
}
