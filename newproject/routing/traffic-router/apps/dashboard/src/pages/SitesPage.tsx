import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';

import { api, routingModeLabels, type Release, type RoutingMode, type Site } from '../api';

export function SitesPage() {
  const [sites, setSites] = useState<Site[]>([]);
  const [releases, setReleases] = useState<Record<string, Release | undefined>>({});
  const [publishingId, setPublishingId] = useState<string | null>(null);
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');
  useEffect(() => { void api<Site[]>('/sites').then(async (items) => {
    setSites(items);
    const entries = await Promise.all(items.map(async (site) => {
      const releases = await api<Release[]>(`/sites/${site.id}/releases`);
      return [site.id, releases.find((release) => release.isCurrent) ?? releases[0]] as const;
    }));
    setReleases(Object.fromEntries(entries));
  }).catch((reason: unknown) => setError(reason instanceof Error ? reason.message : '加载失败')); }, []);

  async function updateMode(siteId: string, mode: RoutingMode) {
    const previous = sites.find((site) => site.id === siteId)?.routingMode;
    setSites((prev) => prev.map((site) => (site.id === siteId ? { ...site, routingMode: mode } : site)));
    try {
      await api<Site>(`/sites/${siteId}`, { method: 'PATCH', body: JSON.stringify({ routingMode: mode }) });
      setNotice(`反爬网关已切换为「${routingModeLabels[mode]}」，点击“发布生效”后线上才变更。`);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : '保存失败');
      if (previous) setSites((prev) => prev.map((site) => (site.id === siteId ? { ...site, routingMode: previous } : site)));
    }
  }

  async function updateOrigin(siteId: string) {
    const input = document.getElementById(`origin-${siteId}`) as HTMLInputElement | null;
    const origin = input?.value.trim() || null;
    const previous = sites.find((site) => site.id === siteId)?.origin;
    setSites((prev) => prev.map((site) => (site.id === siteId ? { ...site, origin } : site)));
    try {
      await api<Site>(`/sites/${siteId}`, { method: 'PATCH', body: JSON.stringify({ origin }) });
      setNotice(origin ? `反代源已保存（${origin}），点击“发布生效”后 smart 分流才走该源。` : '已清除反代源，smart 将回落全局 ORIGIN_URL。');
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : '保存失败');
      if (previous !== undefined) setSites((prev) => prev.map((site) => (site.id === siteId ? { ...site, origin: previous } : site)));
    }
  }

  async function publishSite(siteId: string) {
    setPublishingId(siteId); setError(''); setNotice('');
    try {
      await api(`/sites/${siteId}/releases/validate`, { method: 'POST' });
      await api(`/sites/${siteId}/releases`, { method: 'POST' });
      const all = await api<Release[]>(`/sites/${siteId}/releases`);
      const current = all.find((release) => release.isCurrent) ?? all[0];
      setReleases((prev) => ({ ...prev, [siteId]: current }));
      const hostname = sites.find((site) => site.id === siteId)?.hostname ?? siteId;
      const mode = sites.find((site) => site.id === siteId)?.routingMode;
      setNotice(`「${hostname}」已发布生效（反爬网关：${mode ? routingModeLabels[mode] : '-'}）。`);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : '发布失败');
    } finally {
      setPublishingId(null);
    }
  }

  return <section><div className="page-heading"><div><p className="eyebrow">运营工作区</p><h1>站点</h1></div><span className="muted">{sites.length} 个站点</span></div>
    {notice && <p className="notice">{notice}</p>}
    {error && <p className="error">{error}</p>}
    <div className="cards">{sites.map((site) => <article className="card" key={site.id}>
      <div className="card-title"><h2>{site.hostname}</h2><span className="status-dot">已连接</span></div>
      <dl><div><dt>默认页面</dt><dd>{site.defaultPageTargetId ?? '未设置'}</dd></div><div><dt>当前发布</dt><dd>{releases[site.id]?.id ?? '暂无发布'}</dd></div><div><dt>状态</dt><dd>{releases[site.id]?.distributionStatus ?? 'draft'}</dd></div></dl>
      <div className="routing-mode-row">
        <label htmlFor={`routing-${site.id}`}>反爬网关</label>
        <div className="routing-mode-controls">
          <select id={`routing-${site.id}`} value={site.routingMode} onChange={(event) => void updateMode(site.id, event.target.value as RoutingMode)}>
            {Object.entries(routingModeLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
          <button className="button" disabled={publishingId === site.id} onClick={() => void publishSite(site.id)}>{publishingId === site.id ? '发布中…' : '发布生效'}</button>
        </div>
      </div>
      <div className="routing-mode-row">
        <label htmlFor={`origin-${site.id}`}>反代源 (origin)</label>
        <div className="routing-mode-controls">
          <input id={`origin-${site.id}`} type="text" defaultValue={site.origin ?? ''} placeholder="http(s)://…（smart 走本站反爬源，留空回落全局）" />
          <button className="button secondary" onClick={() => void updateOrigin(site.id)}>保存</button>
        </div>
      </div>
      <Link className="button secondary" to={`/sites/${site.id}/rules`}>管理规则与实验 →</Link>
    </article>)}</div>
    {sites.length === 0 && !error && <div className="empty">尚未配置站点。</div>}
  </section>;
}
