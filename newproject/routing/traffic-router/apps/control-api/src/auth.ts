import type { FastifyRequest } from 'fastify';
import { jwtVerify } from 'jose';

export interface VerifiedIdentity {
  userId: string;
  workspaceId: string;
}

export interface AuthResolver {
  resolve(request: FastifyRequest): Promise<VerifiedIdentity | null>;
}

/** An upstream authentication plugin must populate this verified identity. */
export const upstreamIdentityResolver: AuthResolver = {
  async resolve(request): Promise<VerifiedIdentity | null> {
    return request.verifiedIdentity ?? null;
  },
};

/** Only signed identity claims are accepted; authorization comes from membership storage. */
export function createJwtAuthResolver(secret: string): AuthResolver {
  if (!secret.trim()) throw new Error('JWT_SECRET is required');
  const key = new TextEncoder().encode(secret);
  return {
    async resolve(request) {
      const authorization = request.headers.authorization;
      const match = authorization?.match(/^Bearer ([^\s]+)$/i);
      if (!match) return null;
      try {
        const { payload } = await jwtVerify(match[1]!, key, { algorithms: ['HS256'] });
        if (typeof payload.sub !== 'string' || !payload.sub.trim()
          || typeof payload.workspace_id !== 'string' || !payload.workspace_id.trim()) return null;
        return { userId: payload.sub, workspaceId: payload.workspace_id };
      } catch {
        return null;
      }
    },
  };
}
