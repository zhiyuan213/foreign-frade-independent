import { buildApp, type ManifestPublisher } from './app.js';
import { createJwtAuthResolver } from './auth.js';
import { createCloudflareKvPublisherFromEnv } from './cloudflare-kv-publisher.js';
import { createPostgresRepository } from './db/postgres-repository.js';

const publisher: ManifestPublisher = createCloudflareKvPublisherFromEnv();

const databaseUrl = process.env.DATABASE_URL;
if (!databaseUrl) throw new Error('DATABASE_URL is required for the control API');
const authResolver = createJwtAuthResolver(process.env.JWT_SECRET ?? '');
const { repository, close } = createPostgresRepository(databaseUrl);
const app = buildApp({ repository, publisher, authResolver });
app.addHook('onClose', close);
const port = Number(process.env.PORT ?? 3000);
await app.listen({ port, host: '0.0.0.0' });
