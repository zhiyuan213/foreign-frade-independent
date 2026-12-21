import type { Device, RuleAction, RuleMatch } from '@traffic-router/protocol';

export interface UTMFormRow {
  key: string;
  value: string;
}

export interface RuleFormState {
  priority: string;
  pathPrefix: string;
  utm: UTMFormRow[];
  countries: string;
  languages: string;
  devices: Device[];
  returning: '' | 'true' | 'false';
  actionType: RuleAction['type'];
  targetId: string;
}

export interface RuleDraftPayload {
  priority: number;
  definition: {
    match: RuleMatch;
    action: RuleAction;
  };
}

export function deserializeRuleForm(rule: { priority: number; definition: Record<string, unknown> }): RuleFormState {
  const definition = rule.definition;
  const match = (definition.match ?? {}) as RuleMatch;
  const action = definition.action as RuleAction | undefined;
  if (!action || definition.variants || definition.experimentId
    || [match.countries, match.languages, match.devices, ...Object.values(match.utm ?? {})].some((items) => items && items.length === 0)) {
    throw new Error('该规则请使用 JSON 编辑，以保留完整定义');
  }
  const utm = Object.entries(match.utm ?? {}).map(([key, values]) => ({ key, value: values.join(', ') }));
  return {
    priority: String(rule.priority), pathPrefix: match.pathPrefix ?? '',
    utm: utm.length ? utm : [{ key: '', value: '' }],
    countries: match.countries?.join(', ') ?? '', languages: match.languages?.join(', ') ?? '',
    devices: [...(match.devices ?? [])], returning: match.returning === undefined ? '' : match.returning ? 'true' : 'false',
    actionType: action.type, targetId: action.type === 'site_redirect' ? action.siteId : action.pageTargetId,
  };
}

export function emptyRuleForm(targetId = ''): RuleFormState {
  return { priority: '10', pathPrefix: '/', utm: [{ key: '', value: '' }], countries: '', languages: '', devices: [], returning: '', actionType: 'render', targetId };
}

export function serializeRuleForm(form: RuleFormState): RuleDraftPayload {
  const priority = Number(form.priority);
  if (!Number.isInteger(priority)) throw new Error('优先级必须是整数');
  if (!form.targetId) throw new Error(form.actionType === 'site_redirect' ? '请选择目标站点' : '请选择页面目标');

  const match: RuleMatch = {};
  const pathPrefix = form.pathPrefix.trim();
  if (pathPrefix) match.pathPrefix = pathPrefix;

  const utm = serializeUTM(form.utm);
  if (Object.keys(utm).length > 0) match.utm = utm;

  const countries = splitList(form.countries.toUpperCase());
  if (countries.length > 0) match.countries = countries;

  const languages = splitList(form.languages);
  if (languages.length > 0) match.languages = languages;

  const devices = [...new Set(form.devices)];
  if (devices.length > 0) match.devices = devices;

  if (form.returning !== '') match.returning = form.returning === 'true';

  return {
    priority,
    definition: {
      match,
      action: form.actionType === 'site_redirect' ? { type: 'site_redirect', siteId: form.targetId } : { type: form.actionType, pageTargetId: form.targetId },
    },
  };
}

function serializeUTM(rows: UTMFormRow[]): Record<string, string[]> {
  const result: Record<string, string[]> = {};
  for (const row of rows) {
    const key = row.key.trim();
    const values = splitList(row.value);
    if (!key || values.length === 0) continue;
    result[key] = [...new Set([...(result[key] ?? []), ...values])];
  }
  return result;
}

function splitList(value: string): string[] {
  return [...new Set(value.split(/[\n,]/).map((item) => item.trim()).filter(Boolean))];
}
