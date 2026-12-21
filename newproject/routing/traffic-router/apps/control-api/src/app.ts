import Fastify, { type FastifyInstance } from 'fastify';

import { type AuthResolver, type VerifiedIdentity, upstreamIdentityResolver } from './auth.js';
import type { AuthContext, ControlRepository } from './repository.js';
import { registerReleaseRoutes, type ManifestPublisher } from './routes/releases.js';
import { registerSiteRoutes, requireAuth } from './routes/sites.js';
import { registerEventRoutes } from './routes/events.js';

declare module 'fastify' {
  interface FastifyRequest {
    authContext?: AuthContext;
    verifiedIdentity?: VerifiedIdentity;
  }
}

export { type ManifestPublisher } from './routes/releases.js';

export function buildApp(dependencies: { repository: ControlRepository; publisher: ManifestPublisher; authResolver?: AuthResolver }): FastifyInstance {
  const app = Fastify();
  app.decorateRequest('authContext', undefined);
  app.decorateRequest('verifiedIdentity', undefined);
  app.addHook('onRequest', async (request) => {
    const identity = await (dependencies.authResolver ?? upstreamIdentityResolver).resolve(request);
    if (!identity) return;
    const membership = await dependencies.repository.getMembership(identity.workspaceId, identity.userId);
    if (membership) request.authContext = { userId: identity.userId, workspaceId: identity.workspaceId, role: membership.role };
  });
  app.get('/session', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    return reply.send({ userId: auth.userId, workspaceId: auth.workspaceId, role: auth.role });
  });
  void app.register(registerSiteRoutes, dependencies);
  void app.register(registerReleaseRoutes, dependencies);
  void app.register(registerEventRoutes, dependencies);
  return app;
}
