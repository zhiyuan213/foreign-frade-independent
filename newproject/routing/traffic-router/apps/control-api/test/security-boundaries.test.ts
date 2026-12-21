import { expect, test, vi } from 'vitest';
import { buildApp } from '../src/app.js';
import { InMemoryControlRepository } from '../src/repository.js';
import { CloudflareKvApiNamespace } from '../src/cloudflare-kv-publisher.js';

function fixture() {
 const repository = new InMemoryControlRepository();
 repository.addMembership('a','owner','Owner');
 repository.addMembership('b','other','Owner');
 const app = buildApp({repository,publisher:{async publish(){}},authResolver:{async resolve(r){return r.headers['x-test-other'] ? {userId:'other',workspaceId:'b'} : {userId:'owner',workspaceId:'a'};}}});
 return {app,repository};
}
test.each(['http://127.0.0.1','http://169.254.169.254','https://attacker.example','http://[::1]'])('tenant cannot supply origin %s',async origin=>{
 const {app,repository}=fixture();
 try {
  expect((await app.inject({method:'POST',url:'/sites',payload:{hostname:'new.example',origin}})).statusCode).toBe(403);
  const site=await repository.createSite('a','existing.example',undefined,'https://trusted.example');
  expect((await app.inject({method:'PATCH',url:`/sites/${site.id}`,payload:{hostname:'changed.example',origin}})).statusCode).toBe(403);
  expect((await repository.getSite('a',site.id))?.hostname).toBe('existing.example');
  expect((await repository.getSite('a',site.id))?.origin).toBe('https://trusted.example');
 } finally { await app.close(); }
});
test('preserves provisioned origin and denies cross-workspace history',async()=>{
 const {app,repository}=fixture();
 try {
  const site=await repository.createSite('a','existing.example',undefined,'https://trusted.example');
  expect((await app.inject({method:'PATCH',url:`/sites/${site.id}`,payload:{origin:site.origin}})).statusCode).toBe(200);
  expect((await app.inject({method:'GET',url:`/sites/${site.id}/releases`,headers:{'x-test-other':'yes'}})).statusCode).toBe(404);
  expect((await app.inject({method:'GET',url:`/sites/${site.id}/releases`})).statusCode).toBe(200);
  expect((await app.inject({method:'PATCH',url:`/sites/${site.id}`,payload:{origin:null}})).statusCode).toBe(403);
 } finally { await app.close(); }
});
test('Cloudflare credentials use a fixed endpoint and reject redirects',async()=>{
 const fetcher=vi.fn(async (_url:unknown,init?:RequestInit)=>{
  expect(init?.redirect).toBe('error');
  return new Response('{}');
 });
 const ns=new CloudflareKvApiNamespace({accountId:'account',namespaceId:'namespace',apiToken:'test-secret',fetcher:fetcher as typeof fetch});
 await ns.put('host:evil.example','{}');
 expect(new URL(String(fetcher.mock.calls[0]?.[0])).origin).toBe('https://api.cloudflare.com');
});
