import { createHash } from 'node:crypto';
import { describe, expect, test } from 'vitest';

import type { PublishedManifest, RequestContext } from '@traffic-router/protocol';
import { decideRoute } from './index';

const manifest: PublishedManifest = {
  siteId: 'site-1',
  releaseId: 'release-2026-10-15',
  defaultPageTargetId: 'home',
  rules: [
    {
      id: 'us-offer-experiment',
      priority: 100,
      match: { pathPrefix: '/offer', countries: ['US'] },
      experimentId: 'offer-headline',
      variants: [
        { id: 'control', weight: 1, pageTargetId: 'offer-control' },
        { id: 'treatment', weight: 3, pageTargetId: 'offer-treatment' }
      ]
    },
    {
      id: 'newsletter-returning',
      priority: 90,
      match: {
        pathPrefix: '/newsletter',
        utm: { source: ['email', 'partner'], campaign: ['autumn'] },
        returning: true
      },
      action: { type: 'render', pageTargetId: 'newsletter-returning-page' }
    }
  ]
};

const usOfferRequest: RequestContext = {
  path: '/offer/sale', utm: {}, country: 'US', language: 'en', device: 'desktop',
  visitorId: 'visitor-42', isReturning: false
};

describe('decideRoute', () => {
  test('routes US visitors to a registered site and preserves non-US defaults', () => {
    const crossSite: PublishedManifest = { ...manifest, rules: [{ id: 'us-site', priority: 100, match: { countries: ['US'] }, action: { type: 'site_redirect', siteId: 'site-b' } }] };
    expect(decideRoute(crossSite, usOfferRequest)).toEqual({ pageTargetId: 'home', mode: 'site_redirect', redirectSiteId: 'site-b', releaseId: manifest.releaseId, ruleId: 'us-site' });
    expect(decideRoute(crossSite, { ...usOfferRequest, country: 'CA' })).toEqual({ pageTargetId: 'home', mode: 'render', releaseId: manifest.releaseId });
  });
  test('stably buckets a US offer visitor into its experiment', () => {
    const first = decideRoute(manifest, usOfferRequest);
    const second = decideRoute(manifest, usOfferRequest);

    expect(first).toEqual(second);
    expect(first).toMatchObject({
      mode: 'render', releaseId: 'release-2026-10-15', ruleId: 'us-offer-experiment',
      experimentId: 'offer-headline'
    });
    expect(['control', 'treatment']).toContain(first.variantId);
    expect(['offer-control', 'offer-treatment']).toContain(first.pageTargetId);
  });

  test('uses the default render target when no rule matches', () => {
    expect(decideRoute(manifest, { ...usOfferRequest, country: 'CA' })).toEqual({
      pageTargetId: 'home', mode: 'render', releaseId: 'release-2026-10-15'
    });
  });

  test('requires every UTM and returning condition to match', () => {
    const matchingRequest: RequestContext = {
      ...usOfferRequest, path: '/newsletter',
      utm: { source: 'email', campaign: 'autumn' }, isReturning: true
    };

    expect(decideRoute(manifest, matchingRequest).ruleId).toBe('newsletter-returning');
    expect(decideRoute(manifest, { ...matchingRequest, utm: { source: 'email' } }).ruleId).toBeUndefined();
    expect(decideRoute(manifest, { ...matchingRequest, utm: { source: 'partner', campaign: 'autumn', medium: 'social' } }).ruleId).toBe('newsletter-returning');
    expect(decideRoute(manifest, { ...matchingRequest, isReturning: false }).ruleId).toBeUndefined();

    const emptyValueManifest: PublishedManifest = {
      ...manifest,
      rules: [{ id: 'empty-campaign', priority: 1, match: { utm: { campaign: [''] } }, action: { type: 'render', pageTargetId: 'empty-campaign-page' } }]
    };
    expect(decideRoute(emptyValueManifest, { ...usOfferRequest, utm: {} })).toMatchObject({ pageTargetId: 'home' });
    expect(decideRoute(emptyValueManifest, { ...usOfferRequest, utm: { campaign: '' } })).toMatchObject({ ruleId: 'empty-campaign' });
  });

  test('does not match country or language rules when the request value is absent', () => {
    const locationManifest: PublishedManifest = {
      ...manifest,
      rules: [
        { id: 'country-rule', priority: 20, match: { countries: ['US'] }, action: { type: 'render', pageTargetId: 'us-page' } },
        { id: 'language-rule', priority: 10, match: { languages: ['en'] }, action: { type: 'render', pageTargetId: 'en-page' } }
      ]
    };

    expect(decideRoute(locationManifest, { ...usOfferRequest, country: null, language: 'en' })).toMatchObject({ ruleId: 'language-rule', pageTargetId: 'en-page' });
    expect(decideRoute(locationManifest, { ...usOfferRequest, country: 'US', language: null })).toMatchObject({ ruleId: 'country-rule', pageTargetId: 'us-page' });
    expect(decideRoute(locationManifest, { ...usOfferRequest, country: null, language: null })).toMatchObject({ pageTargetId: 'home' });
  });

  test('applies priority then manifest order, devices, languages, and redirect actions', () => {
    const orderedManifest: PublishedManifest = {
      ...manifest,
      rules: [
        { id: 'higher', priority: 20, match: { pathPrefix: '/go' }, action: { type: 'redirect', pageTargetId: 'high-target' } },
        { id: 'lower', priority: 10, match: { pathPrefix: '/go' }, action: { type: 'render', pageTargetId: 'low-target' } },
        { id: 'first-same-priority', priority: 5, match: { pathPrefix: '/same' }, action: { type: 'render', pageTargetId: 'first' } },
        { id: 'second-same-priority', priority: 5, match: { pathPrefix: '/same' }, action: { type: 'render', pageTargetId: 'second' } },
        { id: 'mobile-spanish', priority: 4, match: { pathPrefix: '/hola', devices: ['mobile'], languages: ['es'] }, action: { type: 'render', pageTargetId: 'hola-mobile' } }
      ]
    };

    expect(decideRoute(orderedManifest, { ...usOfferRequest, path: '/go' })).toMatchObject({ ruleId: 'higher', mode: 'redirect', pageTargetId: 'high-target' });
    expect(decideRoute(orderedManifest, { ...usOfferRequest, path: '/same' })).toMatchObject({ ruleId: 'first-same-priority', pageTargetId: 'first' });
    expect(decideRoute(orderedManifest, { ...usOfferRequest, path: '/hola', device: 'mobile', language: 'es' })).toMatchObject({ ruleId: 'mobile-spanish' });
    expect(decideRoute(orderedManifest, { ...usOfferRequest, path: '/hola', device: 'desktop', language: 'es' })).toMatchObject({ pageTargetId: 'home' });
  });

  test('falls back safely when experiment weights are invalid or total beyond safe integer range', () => {
    const invalidWeights = [0, -1, Number.NaN, Number.POSITIVE_INFINITY, 1.5, Number.MAX_SAFE_INTEGER + 1];

    for (const weight of invalidWeights) {
      const invalidManifest: PublishedManifest = {
        ...manifest,
        rules: [{ id: 'invalid-experiment', priority: 1, match: {}, experimentId: 'invalid', variants: [{ id: 'bad', weight, pageTargetId: 'bad-page' }] }]
      };
      expect(decideRoute(invalidManifest, usOfferRequest)).toMatchObject({ pageTargetId: 'home' });
    }

    const mixedValidityManifest: PublishedManifest = {
      ...manifest,
      rules: [{ id: 'mixed-validity-experiment', priority: 1, match: {}, experimentId: 'mixed', variants: [
        { id: 'valid', weight: 1, pageTargetId: 'valid-page' },
        { id: 'invalid', weight: 0, pageTargetId: 'invalid-page' }
      ] }]
    };
    expect(decideRoute(mixedValidityManifest, usOfferRequest)).toMatchObject({ pageTargetId: 'home' });

    const overflowingManifest: PublishedManifest = {
      ...manifest,
      rules: [{ id: 'overflowing-experiment', priority: 1, match: {}, experimentId: 'overflowing', variants: [
        { id: 'first', weight: Number.MAX_SAFE_INTEGER, pageTargetId: 'first-page' },
        { id: 'second', weight: 1, pageTargetId: 'second-page' }
      ] }]
    };
    expect(decideRoute(overflowingManifest, usOfferRequest)).toMatchObject({ pageTargetId: 'home' });
  });

  test('selects the last variant at its weighted bucket boundary', () => {
    const visitorId = findVisitorForBucket('boundary-experiment', 4, 3);
    const boundaryManifest: PublishedManifest = {
      ...manifest,
      rules: [{ id: 'boundary-experiment', priority: 1, match: {}, experimentId: 'boundary-experiment', variants: [
        { id: 'first', weight: 1, pageTargetId: 'first-page' },
        { id: 'last', weight: 3, pageTargetId: 'last-page' }
      ] }]
    };

    expect(decideRoute(boundaryManifest, { ...usOfferRequest, visitorId })).toMatchObject({ variantId: 'last', pageTargetId: 'last-page' });
  });
});

function findVisitorForBucket(experimentId: string, modulo: number, expectedBucket: number): string {
  for (let index = 0; index < 10_000; index += 1) {
    const visitorId = `visitor-${index}`;
    const bucket = createHash('sha256').update(`${visitorId}:${experimentId}`).digest().readUInt32BE(0) % modulo;
    if (bucket === expectedBucket) return visitorId;
  }
  throw new Error('Could not find a visitor for the requested bucket');
}
