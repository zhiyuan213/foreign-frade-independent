import { createHash } from 'node:crypto';

import type {
  ExperimentVariant,
  PublishedManifest,
  RequestContext,
  RouteDecision,
  RuleMatch,
} from '@traffic-router/protocol';

export function decideRoute(
  manifest: PublishedManifest,
  context: RequestContext,
): RouteDecision {
  const matchedRule = manifest.rules
    .map((rule, index) => ({ rule, index }))
    .sort((a, b) => b.rule.priority - a.rule.priority || a.index - b.index)
    .map(({ rule }) => rule)
    .find((rule) => matches(rule.match, context));

  if (!matchedRule) {
    return defaultDecision(manifest);
  }

  if (matchedRule.experimentId && matchedRule.variants) {
    const variant = selectVariant(context.visitorId, matchedRule.experimentId, matchedRule.variants);
    if (variant) {
      return {
        pageTargetId: variant.pageTargetId,
        mode: 'render',
        releaseId: manifest.releaseId,
        ruleId: matchedRule.id,
        experimentId: matchedRule.experimentId,
        variantId: variant.id,
      };
    }

    return defaultDecision(manifest);
  }

  if (matchedRule.action) {
    if (matchedRule.action.type === 'site_redirect') {
      return {
        pageTargetId: manifest.defaultPageTargetId,
        mode: 'site_redirect',
        redirectSiteId: matchedRule.action.siteId,
        releaseId: manifest.releaseId,
        ruleId: matchedRule.id,
      };
    }
    return {
      pageTargetId: matchedRule.action.pageTargetId,
      mode: matchedRule.action.type,
      releaseId: manifest.releaseId,
      ruleId: matchedRule.id,
    };
  }

  return defaultDecision(manifest);
}

function defaultDecision(manifest: PublishedManifest): RouteDecision {
  return {
    pageTargetId: manifest.defaultPageTargetId,
    mode: 'render',
    releaseId: manifest.releaseId,
  };
}

function matches(match: RuleMatch, context: RequestContext): boolean {
  return (
    (!match.pathPrefix || context.path.startsWith(match.pathPrefix)) &&
    (!match.countries || (context.country !== null && match.countries.includes(context.country))) &&
    (!match.languages || (context.language !== null && match.languages.includes(context.language))) &&
    (!match.devices || match.devices.includes(context.device)) &&
    (match.returning === undefined || match.returning === context.isReturning) &&
    (!match.utm || Object.entries(match.utm).every(([key, values]) => {
      const value = context.utm[key];
      return value !== undefined && values.includes(value);
    }))
  );
}

function selectVariant(
  visitorId: string,
  experimentId: string,
  variants: ExperimentVariant[],
): ExperimentVariant | undefined {
  if (!variants.every((variant) => Number.isSafeInteger(variant.weight) && variant.weight > 0)) {
    return undefined;
  }

  const totalWeight = variants.reduce((total, variant) => total + variant.weight, 0);
  if (!Number.isSafeInteger(totalWeight) || totalWeight <= 0) {
    return undefined;
  }

  const bucket = createHash('sha256')
    .update(`${visitorId}:${experimentId}`)
    .digest()
    .readUInt32BE(0) % totalWeight;
  let threshold = 0;

  for (const variant of variants) {
    threshold += variant.weight;
    if (bucket < threshold) {
      return variant;
    }
  }

  return variants[variants.length - 1];
}
