import { describe, expect, it } from 'vitest';

import { deserializeRuleForm, serializeRuleForm, type RuleFormState } from './rulesForm';

describe('editing an existing rule', () => {
  it('round-trips a cross-site action and normalizes country case', () => {
    const form = deserializeRuleForm({ priority: 100, definition: { match: { countries: [' us ', 'ca'] }, action: { type: 'site_redirect', siteId: 'site-b' } } });
    expect(form.targetId).toBe('site-b');
    expect(serializeRuleForm(form)).toEqual({ priority: 100, definition: { match: { countries: ['US', 'CA'] }, action: { type: 'site_redirect', siteId: 'site-b' } } });
  });
  it('round-trips every populated condition, a false returning flag and redirect action', () => {
    const definition = { match: { pathPrefix: '/edit/', utm: { utm_source: ['qa', 'email'], utm_medium: ['cpc'] }, countries: ['US', 'CA'], languages: ['en', 'zh'], devices: ['mobile' as const, 'tablet' as const], returning: false }, action: { type: 'redirect' as const, pageTargetId: 'target-6' } };
    expect(serializeRuleForm(deserializeRuleForm({ priority: 250, definition }))).toEqual({ priority: 250, definition });
  });
  it('fills empty controls without inventing conditions', () => {
    const definition = { match: {}, action: { type: 'render' as const, pageTargetId: 'target-4' } };
    const form = deserializeRuleForm({ priority: 1, definition });
    expect(form.returning).toBe('');
    expect(form.utm).toEqual([{ key: '', value: '' }]);
    expect(serializeRuleForm(form)).toEqual({ priority: 1, definition });
  });
  it('requires JSON editing for experiments and empty match arrays instead of silently changing semantics', () => {
    expect(() => deserializeRuleForm({ priority: 1, definition: { match: {}, experimentId: 'ab', variants: [] } })).toThrow('JSON');
    expect(() => deserializeRuleForm({ priority: 1, definition: { match: { countries: [] }, action: { type: 'render', pageTargetId: 'target-4' } } })).toThrow('JSON');
  });
});

describe('serializeRuleForm', () => {
  it('serializes every editable match condition and action into the protocol definition', () => {
    const form: RuleFormState = {
      priority: '25',
      pathPrefix: ' /offer ',
      utm: [
        { key: 'utm_source', value: 'google' },
        { key: 'utm_campaign', value: 'spring, summer' },
      ],
      countries: 'US, CA',
      languages: 'en\nzh',
      devices: ['mobile', 'tablet'],
      returning: 'true',
      actionType: 'redirect',
      targetId: 'target-1',
    };

    expect(serializeRuleForm(form)).toEqual({
      priority: 25,
      definition: {
        match: {
          pathPrefix: '/offer',
          utm: { utm_source: ['google'], utm_campaign: ['spring', 'summer'] },
          countries: ['US', 'CA'],
          languages: ['en', 'zh'],
          devices: ['mobile', 'tablet'],
          returning: true,
        },
        action: { type: 'redirect', pageTargetId: 'target-1' },
      },
    });
  });

  it('omits empty optional match conditions while keeping the protocol action', () => {
    const form: RuleFormState = {
      priority: '1',
      pathPrefix: '',
      utm: [{ key: '', value: '' }],
      countries: '',
      languages: '',
      devices: [],
      returning: '',
      actionType: 'render',
      targetId: 'target-default',
    };

    expect(serializeRuleForm(form)).toEqual({
      priority: 1,
      definition: {
        match: {},
        action: { type: 'render', pageTargetId: 'target-default' },
      },
    });
  });
});
