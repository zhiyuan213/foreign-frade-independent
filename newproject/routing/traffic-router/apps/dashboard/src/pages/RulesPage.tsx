import { FormEvent, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';

import type { Device, RuleAction } from '@traffic-router/protocol';

import { api, type Rule, type Target, type Site } from '../api';
import { deserializeRuleForm, emptyRuleForm, serializeRuleForm, type RuleFormState, type UTMFormRow } from '../rulesForm';
import '../rule-management.css';

const deviceOptions: Array<{ value: Device; label: string }> = [
  { value: 'mobile', label: '移动端' },
  { value: 'desktop', label: '桌面端' },
  { value: 'tablet', label: '平板端' },
];

const emptyUTMRow = (): UTMFormRow => ({ key: '', value: '' });

export function RulesPage() {
  const { siteId = '' } = useParams();
  const [role, setRole] = useState('Viewer');
  const canPublish = role === 'Owner';
  const canEdit = role === 'Owner' || role === 'Operator';
  const [rules, setRules] = useState<Rule[]>([]);
  const [targets, setTargets] = useState<Target[]>([]);
  const [sites, setSites] = useState<Site[]>([]);
  const [priority, setPriority] = useState('10');
  const [pathPrefix, setPathPrefix] = useState('/');
  const [utm, setUtm] = useState<UTMFormRow[]>([emptyUTMRow()]);
  const [countries, setCountries] = useState('');
  const [languages, setLanguages] = useState('');
  const [devices, setDevices] = useState<Device[]>([]);
  const [returning, setReturning] = useState<RuleFormState['returning']>('');
  const [actionType, setActionType] = useState<RuleAction['type']>('render');
  const [targetId, setTargetId] = useState('');
  const [message, setMessage] = useState('');
  const [editingRuleId, setEditingRuleId] = useState<string | null>(null);
  const [advanced, setAdvanced] = useState(false);
  const [definitionJson, setDefinitionJson] = useState('');
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [confirmDeleteId, setConfirmDeleteId] = useState<string | null>(null);
  const [loaded, setLoaded] = useState(false);
  const selectableTargets = targets.filter((target) => target.enabled);
  const selectableSites = sites.filter((site) => site.id !== siteId);
  const hasSelectedTarget = actionType === 'site_redirect' ? selectableSites.some((site) => site.id === targetId) : selectableTargets.some((target) => target.id === targetId);

  const load = () => Promise.all([api<Rule[]>(`/sites/${siteId}/rules`), api<Target[]>(`/sites/${siteId}/targets`), api<Site[]>('/sites')]).then(([nextRules, nextTargets, nextSites]) => {
    setRules(nextRules);
    setTargets(nextTargets);
    setSites(nextSites);
    setTargetId((current) => current || (nextTargets.find((target) => target.enabled)?.id ?? ''));
    setLoaded(true);
  });

  useEffect(() => {
    applyForm(emptyRuleForm());
    setEditingRuleId(null);
    setAdvanced(false);
    setDirty(false);
    setConfirmDeleteId(null);
    setLoaded(false);
    setMessage('');
    void load().catch((reason: unknown) => setMessage(reason instanceof Error ? reason.message : '加载失败'));
  }, [siteId]);
  useEffect(() => {
    void api<{ role: string }>('/session').then((session) => setRole(session.role)).catch(() => setRole('Viewer'));
  }, []);

  function applyForm(form: RuleFormState) {
    setPriority(form.priority);
    setPathPrefix(form.pathPrefix);
    setUtm(form.utm);
    setCountries(form.countries);
    setLanguages(form.languages);
    setDevices(form.devices);
    setReturning(form.returning);
    setActionType(form.actionType);
    setTargetId(form.targetId);
  }

  function resetEditor() {
    applyForm(emptyRuleForm(selectableTargets[0]?.id));
    setEditingRuleId(null);
    setAdvanced(false);
    setDefinitionJson('');
    setDirty(false);
  }

  function editRule(rule: Rule) {
    setEditingRuleId(rule.id);
    setConfirmDeleteId(null);
    setDefinitionJson(JSON.stringify(rule.definition, null, 2));
    try {
      applyForm(deserializeRuleForm(rule));
      setAdvanced(false);
    } catch {
      setPriority(String(rule.priority));
      setAdvanced(true);
    }
    setDirty(false);
    setMessage('正在编辑规则。保存为草稿后，需校验并发布才会影响线上访问。');
  }

  function updateUTMRow(index: number, field: keyof UTMFormRow, value: string) {
    setDirty(true);
    setUtm((current) => current.map((row, rowIndex) => rowIndex === index ? { ...row, [field]: value } : row));
  }

  function toggleDevice(device: Device) {
    setDirty(true);
    setDevices((current) => current.includes(device) ? current.filter((item) => item !== device) : [...current, device]);
  }

  async function saveRule(event: FormEvent) {
    event.preventDefault();
    if (!canEdit || busy) return;
    setBusy('save');
    try {
      const payload = advanced
        ? { priority: Number(priority), definition: JSON.parse(definitionJson) as unknown }
        : serializeRuleForm({ priority, pathPrefix, utm, countries, languages, devices, returning, actionType, targetId });
      if (!Number.isInteger(payload.priority)) throw new Error('优先级必须是整数');
      await api(`/sites/${siteId}/rules${editingRuleId ? `/${editingRuleId}` : ''}`, { method: editingRuleId ? 'PATCH' : 'POST', body: JSON.stringify(payload) });
      const editing = Boolean(editingRuleId);
      resetEditor();
      await load();
      setMessage(editing ? '修改已保存为草稿，请点击“校验并发布”使其生效。' : '规则已保存为草稿，请点击“校验并发布”使其生效。');
    } catch (reason: unknown) {
      setMessage(reason instanceof SyntaxError ? 'JSON 格式有误，请检查规则定义。' : reason instanceof Error ? reason.message : '保存失败');
    } finally {
      setBusy(null);
    }
  }

  async function publish() {
    if (!canPublish || busy || editingRuleId || dirty || !loaded) return;
    setBusy('publish');
    try {
      await api(`/sites/${siteId}/releases/validate`, { method: 'POST' });
      await api(`/sites/${siteId}/releases`, { method: 'POST' });
      setMessage('发布成功');
      await load();
    } catch (reason: unknown) {
      setMessage(reason instanceof Error ? reason.message : '发布失败');
    } finally {
      setBusy(null);
    }
  }

  async function deleteRule(ruleId: string) {
    if (!canEdit || busy) return;
    setBusy('delete');
    try {
      await api<void>(`/sites/${siteId}/rules/${ruleId}`, { method: 'DELETE' });
      setConfirmDeleteId(null);
      await load();
      setMessage('规则已从待发布配置移除。需再次“校验并发布”才会停止线上匹配，历史发布版本仍保留。');
    } catch (reason: unknown) {
      setMessage(reason instanceof Error ? reason.message : '删除失败');
    } finally {
      setBusy(null);
    }
  }

  return <section>
    <Link className="back" to="/">← 返回站点</Link>
    <div className="page-heading"><div><p className="eyebrow">规则与实验</p><h1>规则管理</h1></div>{canPublish && <button className="button" disabled={!loaded || Boolean(busy) || Boolean(editingRuleId) || dirty || Boolean(confirmDeleteId)} onClick={() => void publish()}>{busy === 'publish' ? '正在发布…' : '校验并发布'}</button>}</div>
    <p className="field-help">新增、修改和删除均先保存到待发布配置，重新发布后才影响线上。优先级数值越大越先匹配。</p>
    {(editingRuleId || dirty) && <p className="field-help">请先保存或取消当前表单，再执行发布。</p>}
    {message && <p className="notice" role="status">{message}</p>}
    <div className="split">
      <div className="panel">
        <h2>{editingRuleId ? '编辑规则草稿' : '新增规则草稿'}</h2>
        <form onSubmit={(event) => void saveRule(event)} onChange={() => setDirty(true)}>
          <fieldset className="editor-fields" disabled={!canEdit || !loaded || Boolean(busy) || Boolean(confirmDeleteId)}>
          <label>优先级<input type="number" min="-2147483648" max="2147483647" step="1" value={priority} onChange={(event) => setPriority(event.target.value)} /></label>
          {advanced ? <label>完整规则定义（JSON）<textarea className="json-editor" rows={18} value={definitionJson} onChange={(event) => setDefinitionJson(event.target.value)} spellCheck={false} /><span className="field-help">保留 match、experimentId、variants 等完整字段。实验权重合计必须为 100，目标必须已登记。</span></label> : <>
          <label>路径前缀<input value={pathPrefix} onChange={(event) => setPathPrefix(event.target.value)} placeholder="/offer" /></label>

          <fieldset>
            <legend>UTM 条件</legend>
            <p className="field-help">参数值可用逗号分隔多个选项。</p>
            {utm.map((row, index) => <div className="utm-row" key={index}>
              <input aria-label={`UTM 参数名 ${index + 1}`} value={row.key} onChange={(event) => updateUTMRow(index, 'key', event.target.value)} placeholder="utm_source" />
              <input aria-label={`UTM 参数值 ${index + 1}`} value={row.value} onChange={(event) => updateUTMRow(index, 'value', event.target.value)} placeholder="google" />
              <button className="icon-button" type="button" onClick={() => { setDirty(true); setUtm((current) => current.length === 1 ? [emptyUTMRow()] : current.filter((_, rowIndex) => rowIndex !== index)); }}>移除</button>
            </div>)}
            <button className="button secondary" type="button" onClick={() => { setDirty(true); setUtm((current) => [...current, emptyUTMRow()]); }}>添加 UTM 条件</button>
          </fieldset>

          <label>国家/地区<input value={countries} onChange={(event) => setCountries(event.target.value)} placeholder="US, CA" /></label>
          <label>语言<input value={languages} onChange={(event) => setLanguages(event.target.value)} placeholder="en, zh" /></label>

          <fieldset>
            <legend>设备</legend>
            <div className="check-options">{deviceOptions.map((device) => <label className="check-option" key={device.value}><input type="checkbox" checked={devices.includes(device.value)} onChange={() => toggleDevice(device.value)} />{device.label}</label>)}</div>
          </fieldset>

          <label>访客类型<select value={returning} onChange={(event) => setReturning(event.target.value as RuleFormState['returning'])}><option value="">不限制</option><option value="true">回访用户</option><option value="false">新访客</option></select></label>
          <label>动作<select value={actionType} onChange={(event) => {
            const next = event.target.value as RuleAction['type'];
            setActionType(next);
            if ((next === 'site_redirect') !== (actionType === 'site_redirect')) setTargetId(next === 'site_redirect' ? selectableSites[0]?.id ?? '' : selectableTargets[0]?.id ?? '');
          }}><option value="render">渲染页面</option><option value="redirect">同站重定向</option><option value="site_redirect">跨站跳转到首页（302）</option></select></label>
          {actionType === 'site_redirect' ? <>
            <label>同工作区已登记目标站点<select value={targetId} onChange={(event) => setTargetId(event.target.value)} disabled={selectableSites.length === 0}><option value="" disabled>请选择目标站点</option>{selectableSites.map((site) => <option key={site.id} value={site.id}>{site.hostname}</option>)}</select></label>
            <p className="field-help">公开页面访问将跳转至目标站点 HTTPS 首页，仅保留标准 UTM 参数。{selectableSites.length === 0 ? '请先登记另一个站点。' : ''}</p>
          </> : <>
            <label>已登记页面目标<select value={targetId} onChange={(event) => setTargetId(event.target.value)} disabled={selectableTargets.length === 0}><option value="" disabled>请选择页面目标</option>{targets.filter((target) => target.enabled || target.id === targetId).map((target) => <option key={target.id} value={target.id} disabled={!target.enabled}>{target.path} · WordPress 页面 #{target.wpPageId}{target.enabled ? '' : '（已停用）'}</option>)}</select></label>
            {selectableTargets.length === 0 && <p className="field-help">暂无已启用的页面目标，请先登记页面目标。</p>}
          </>}
          </>}
          <div className="form-actions">
            <button className="button" type="submit" disabled={!advanced && !hasSelectedTarget}>{busy === 'save' ? '正在保存…' : editingRuleId ? '保存修改' : '保存草稿'}</button>
            {(editingRuleId || dirty) && <button className="button secondary" type="button" onClick={() => { resetEditor(); setMessage('已取消，未保存的表单内容不会生效。'); }}>{editingRuleId ? '取消编辑' : '清空表单'}</button>}
          </div>
          </fieldset>
        </form>
      </div>
      <div className="panel"><h2>现有规则 · {rules.length}</h2>
        {!loaded && <p className="muted">正在加载规则…</p>}
        {rules.map((rule) => <article className={`rule-card${editingRuleId === rule.id ? ' editing' : ''}`} key={rule.id}>
          <div className="rule-heading"><strong>优先级 {rule.priority}</strong><small>{rule.status === 'draft' ? '草稿 · 待发布' : '已纳入发布快照'}</small></div>
          <p className="rule-summary">{ruleSummary(rule, targets, sites)}</p>
          <details><summary>查看完整规则</summary><pre>{JSON.stringify(rule.definition, null, 2)}</pre></details>
          {canEdit && <div className="form-actions">
            <button className="button secondary" disabled={Boolean(busy) || Boolean(editingRuleId) || dirty || Boolean(confirmDeleteId)} onClick={() => editRule(rule)}>编辑</button>
            <button className="button danger" disabled={Boolean(busy) || Boolean(editingRuleId) || dirty || Boolean(confirmDeleteId)} onClick={() => setConfirmDeleteId(rule.id)}>删除</button>
          </div>}
          {confirmDeleteId === rule.id && <div className="delete-confirm" role="alertdialog" aria-label="确认删除规则">
            <p>确认删除优先级 {rule.priority} 的规则？删除后需重新发布才影响线上，历史版本仍可回滚。</p>
            <div className="form-actions"><button className="button danger" disabled={Boolean(busy)} onClick={() => void deleteRule(rule.id)}>{busy === 'delete' ? '正在删除…' : '确认删除'}</button><button className="button secondary" disabled={Boolean(busy)} onClick={() => setConfirmDeleteId(null)}>取消</button></div>
          </div>}
        </article>)}
        {loaded && rules.length === 0 && <p className="muted">暂无待发布规则。发布空规则列表后，访客将使用默认页面。</p>}
      </div>
    </div>
  </section>;
}

function ruleSummary(rule: Rule, targets: Target[], sites: Site[]): string {
  const definition = rule.definition as { match?: { pathPrefix?: string }; action?: RuleAction; variants?: unknown[] };
  const path = definition.match?.pathPrefix || '所有路径';
  if (definition.variants) return `${path} · 比例实验（完整条件见规则定义）`;
  if (definition.action?.type === 'site_redirect') {
    const destination = sites.find((site) => site.id === definition.action?.siteId);
    return `${path} · 跨站 302 跳转 → ${destination?.hostname ?? '未知站点'} 首页（完整条件见规则定义）`;
  }
  const target = targets.find((item) => item.id === definition.action?.pageTargetId);
  return `${path} · ${definition.action?.type === 'redirect' ? '站内 302 跳转' : '原地址渲染'} → 页面 #${target?.wpPageId ?? '未知'}（完整条件见规则定义）`;
}
