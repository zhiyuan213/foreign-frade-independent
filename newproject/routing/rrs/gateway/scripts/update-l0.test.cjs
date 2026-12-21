'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const vm = require('node:vm');
const zlib = require('node:zlib');
const { execFileSync } = require('node:child_process');
const source = fs.readFileSync(path.join(__dirname, 'update-l0.js'), 'utf8').replace(/\nmain\(\);\s*$/, '\n');
const goodGeo = zlib.gzipSync('8.8.8.0,8.8.8.255,US\n');

function harness(t, {refresh = true, download = async () => { throw Error('offline'); }, failRename = false, failMkdir = false, date = Date} = {}) {
 const root = fs.mkdtempSync(path.join(os.tmpdir(), 'rrs-l0-'));
 t.after(() => fs.rmSync(root, {recursive: true, force: true}));
 const out = path.join(root, 'data/l0'), raw = path.join(root, 'data/raw');
 fs.mkdirSync(out, {recursive: true});fs.mkdirSync(raw, {recursive: true});
 const timers = new Set();
 t.after(() => {for(const timer of timers) clearTimeout(timer);});
 const fakeProcess = {argv: refresh ? ['node','script','--refresh'] : ['node','script'], stdout: {}, stderr: {}, env: {}, pid: process.pid, exitCode: 0};
 const ctx = vm.createContext({
  require(n) {
   if (n === 'fs') return {...fs, mkdirSync(...args) {if(failMkdir) throw Error('mkdir failed');return fs.mkdirSync(...args);}, renameSync(...args) {if (failRename) throw Error('rename failed');return fs.renameSync(...args);}};
   if (n === 'child_process') return {execFileSync() {throw Error('whois offline');}};
   return require(n);
  }, module: {exports: {}}, __dirname: path.join(root, 'scripts'), process: fakeProcess,
  console: {log(){},warn(){}}, Buffer, URL, Date: date,
  setTimeout(fn,ms){const timer=setTimeout(fn,ms);timers.add(timer);return timer;},
  clearTimeout(timer){timers.delete(timer);clearTimeout(timer);},download,
 });
 vm.runInContext(source, ctx);vm.runInContext('get = download;', ctx);
 return {out,raw,ctx,timers,run: code => vm.runInContext(code,ctx),process:fakeProcess};
}
for (const [fn,name] of [['buildFacebook','facebook'],['buildGoogle','google'],['buildDatacenter','datacenter'],['buildVpn','vpn'],['buildBlacklist','blacklist'],['buildTor','tor'],['buildTikTok','tiktok']]) {
 test(`${name}: total source failure preserves old output`,async t=>{
  const h=harness(t), dest=path.join(h.out,name+'.cidr');fs.writeFileSync(dest,'8.8.8.0/24\n');
  await Promise.resolve(h.run(`${fn}()`)).catch(()=>{});
  assert.equal(fs.readFileSync(dest,'utf8'),'8.8.8.0/24\n');
 });
}
test('partial source failure preserves the complete previous list',async t=>{
 const h=harness(t,{download:async url=>{if(url.includes('ipv6'))throw Error('offline');return Buffer.from('1.1.1.0/24\n');}});
 const dest=path.join(h.out,'vpn.cidr');fs.writeFileSync(dest,'8.8.8.0/24\n');
 await Promise.resolve(h.run('buildVpn()')).catch(()=>{});
 assert.equal(fs.readFileSync(dest,'utf8'),'8.8.8.0/24\n');
});
for (const body of ['<html>upstream error</html>','999.8.8.0/24\n','8.8.8.0/33\n']) {
 test(`invalid downloaded CIDR preserves output and raw cache: ${body.trim()}`,async t=>{
  const h=harness(t,{download:async()=>Buffer.from(body)});
  fs.writeFileSync(path.join(h.out,'vpn.cidr'),'8.8.8.0/24\n');
  fs.writeFileSync(path.join(h.raw,'x4b_vpn_v4.txt'),'8.8.8.0/24\n');
  await Promise.resolve(h.run('buildVpn()')).catch(()=>{});
  assert.equal(fs.readFileSync(path.join(h.out,'vpn.cidr'),'utf8'),'8.8.8.0/24\n');
  assert.equal(fs.readFileSync(path.join(h.raw,'x4b_vpn_v4.txt'),'utf8'),'8.8.8.0/24\n');
 });
}
for(const bad of [Buffer.from('not gzip'),zlib.gzipSync('not a country database\n')]) {
 test('bad GeoIP never replaces valid database',async t=>{
  const h=harness(t,{download:async()=>bad});const dest=path.join(h.out,'geo-country.csv.gz');fs.writeFileSync(dest,goodGeo);
  await Promise.resolve(h.run('buildGeo()')).catch(()=>{});
  assert.deepEqual(fs.readFileSync(dest),goodGeo);
 });
}
test('successful GeoIP is cached and offline rebuild reads it',async t=>{
 const h=harness(t,{download:async()=>goodGeo});await h.run('buildGeo()');
 assert.deepEqual(fs.readFileSync(path.join(h.raw,'dbip-country-lite.csv.gz')),goodGeo);
 const offline=harness(t,{refresh:false});fs.writeFileSync(path.join(offline.raw,'dbip-country-lite.csv.gz'),goodGeo);
 await offline.run('buildGeo()');assert.deepEqual(fs.readFileSync(path.join(offline.out,'geo-country.csv.gz')),goodGeo);
});
test('January falls back to December of previous year',async t=>{
 const urls=[];
 class January extends Date {constructor(...args){super(...(args.length?args:['2026-01-02T00:00:00Z']));}}
 const h=harness(t,{date:January,download:async url=>{urls.push(url);if(url.includes('2025-12'))return goodGeo;throw Error('not published');}});
 await Promise.resolve(h.run('buildGeo()')).catch(()=>{});
 assert.ok(urls.some(url=>url.includes('2025-12')),urls.join(','));
 assert.deepEqual(fs.readFileSync(path.join(h.out,'geo-country.csv.gz')),goodGeo);
});
test('atomic rename failure preserves destination and cleans temporary files',t=>{
 const h=harness(t,{failRename:true}),dest=path.join(h.out,'vpn.cidr');fs.writeFileSync(dest,'8.8.8.0/24\n');
 assert.throws(()=>h.run("dedupeWrite('vpn.cidr',new Set(['1.1.1.0/24']),'test')"),/rename failed/);
 assert.equal(fs.readFileSync(dest,'utf8'),'8.8.8.0/24\n');assert.deepEqual(fs.readdirSync(h.out),['vpn.cidr']);
});
test('successful update publishes valid IPv4 and IPv6 without duplicates',async t=>{
 const h=harness(t,{download:async url=>Buffer.from(url.includes('ipv6')?'2001:4860::/32\n':'1.1.1.0/24\n1.1.1.0/24\n')});
 await h.run('buildVpn()');const body=fs.readFileSync(path.join(h.out,'vpn.cidr'),'utf8');
 assert.match(body,/# 2 entries/);assert.match(body,/2001:4860::\/32/);
});
test('offline Azure rebuild uses cached data without resolving URL',async t=>{
 const h=harness(t,{refresh:false});
 for(const [name,body] of Object.entries({
  'aws_ipranges.json':JSON.stringify({prefixes:[{ip_prefix:'1.1.1.0/24'}],ipv6_prefixes:[]}),
  'gcp_cloud.json':JSON.stringify({prefixes:[{ipv4Prefix:'8.8.8.0/24'}]}),
  'azure_service_tags.json':JSON.stringify({values:[{properties:{addressPrefixes:['9.9.9.0/24']}}]}),
  'x4b_dc_v4.txt':'2.2.2.0/24\n','x4b_dc_v6.txt':'2001:4860::/32\n',
 }))fs.writeFileSync(path.join(h.raw,name),body);
 await h.run('buildDatacenter()');assert.match(fs.readFileSync(path.join(h.out,'datacenter.cidr'),'utf8'),/9\.9\.9\.0\/24/);
});
test('failed refresh reports nonzero exit status',async t=>{
 const h=harness(t);await h.run('main()');assert.notEqual(h.process.exitCode,0);
});
test('Docker wrapper mounts project root even from another working directory',t=>{
 const root=fs.mkdtempSync(path.join(os.tmpdir(),'rrs-wrapper-'));t.after(()=>fs.rmSync(root,{recursive:true,force:true}));
 const log=path.join(root,'args');fs.writeFileSync(path.join(root,'docker'),'#!/bin/sh\nprintf "%s\\n" "$@" > "$RRS_ARGS"\n',{mode:0o755});
 execFileSync('sh',[path.join(__dirname,'schedule/update-l0.docker.sh')],{cwd:root,env:{...process.env,PATH:root+path.delimiter+process.env.PATH,RRS_ARGS:log}});
 assert.ok(fs.readFileSync(log,'utf8').split('\n').includes(path.resolve(__dirname,'..')+':/work'));
});

test('startup failure clears watchdog instead of hanging for six minutes',async t=>{
 const h=harness(t,{failMkdir:true});
 await assert.rejects(h.run('main()'),/mkdir failed/);
 assert.equal(h.timers.size,0);
});

test('overlapping GeoIP ranges never replace the previous valid database',async t=>{
 const bad=zlib.gzipSync('8.8.8.0,8.8.8.255,US\n8.8.8.128,8.8.8.200,AU\n');
 const h=harness(t,{download:async()=>bad});
 const dest=path.join(h.out,'geo-country.csv.gz');fs.writeFileSync(dest,goodGeo);
 await Promise.resolve(h.run('buildGeo()')).catch(()=>{});
 assert.deepEqual(fs.readFileSync(dest),goodGeo);
});
test('GeoIP validator separates IPv6 reserved ranges from IPv4',async t=>{
 const valid=zlib.gzipSync('::,1fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff,ZZ\n8.8.8.0,8.8.8.255,US\n');
 const h=harness(t,{download:async()=>valid});await h.run('buildGeo()');
 assert.deepEqual(fs.readFileSync(path.join(h.out,'geo-country.csv.gz')),valid);
});

test('main records per-dataset success, failure and real published counts',async t=>{
 const h=harness(t);
 fs.writeFileSync(path.join(h.out,'tor.cidr'),'8.8.8.0/24\n');
 await h.run(`
  buildFacebook=async()=>{fs.writeFileSync(path.join(OUT,'facebook.cidr'),'1.1.1.0/24\\n8.8.8.0/24\\n')};
  buildGoogle=buildDatacenter=buildVpn=buildBlacklist=buildTor=buildTikTok=buildGeo=async()=>{throw Error('upstream offline')};
  main();
 `);
 const dir=path.join(h.out,'..','update-history');
 const files=fs.readdirSync(dir).filter(x=>x.endsWith('.json'));assert.equal(files.length,1);
 const report=JSON.parse(fs.readFileSync(path.join(dir,files[0])));
 assert.equal(report.status,'partial');assert.equal(report.datasets.length,8);
 assert.equal(report.datasets.find(d=>d.name==='facebook').updated_count,2);
 const tor=report.datasets.find(d=>d.name==='tor');assert.equal(tor.previous_count,1);assert.equal(tor.current_count,1);assert.equal(tor.updated_count,0);assert.equal(tor.error,'upstream offline');
});

const cidrFixture = n => Array.from({length:n},(_,i)=>`11.0.${i}.0/24`).join('\n')+'\n';
for (const count of [5, 4]) {
 test(`source shrink to ${count}/10 is quarantined without replacing cache or output`,async t=>{
  const h=harness(t,{download:async()=>Buffer.from(cidrFixture(count))});
  const raw=path.join(h.raw,'tor_exits.ipset'),dest=path.join(h.out,'tor.cidr');
  fs.writeFileSync(raw,cidrFixture(10));fs.writeFileSync(dest,cidrFixture(10));
  for(let i=0;i<2;i++) await assert.rejects(h.run('buildTor()'),/条数异常减少/);
  assert.equal(fs.readFileSync(raw,'utf8'),cidrFixture(10));assert.equal(fs.readFileSync(dest,'utf8'),cidrFixture(10));
  const dir=path.join(h.out,'..','quarantine');const files=fs.readdirSync(dir);
  assert.ok(files.some(f=>f.endsWith('.candidate')));
  const report=JSON.parse(fs.readFileSync(path.join(dir,files.find(f=>f.endsWith('.json')))));
  assert.equal(report.previous_count,10);assert.equal(report.current_count,count);
 });
}
test('49 percent decrease passes source and final checks',async t=>{
 const h=harness(t,{download:async()=>Buffer.from(cidrFixture(51))});
 fs.writeFileSync(path.join(h.raw,'tor_exits.ipset'),cidrFixture(100));fs.writeFileSync(path.join(h.out,'tor.cidr'),cidrFixture(100));
 await h.run('buildTor()');assert.match(fs.readFileSync(path.join(h.out,'tor.cidr'),'utf8'),/# 51 entries/);
});
test('final list shrink is blocked even without a source baseline',async t=>{
 const h=harness(t,{download:async()=>Buffer.from(cidrFixture(5))});const dest=path.join(h.out,'tor.cidr');fs.writeFileSync(dest,cidrFixture(10));
 await assert.rejects(h.run('buildTor()'),/条数异常减少/);assert.equal(fs.readFileSync(dest,'utf8'),cidrFixture(10));
});
test('one shrinking source cannot be hidden by growth in another',async t=>{
 const h=harness(t,{download:async url=>Buffer.from(url.includes('ipv6')?cidrFixture(100):cidrFixture(5))});
 fs.writeFileSync(path.join(h.raw,'x4b_vpn_v4.txt'),cidrFixture(10));const dest=path.join(h.out,'vpn.cidr');fs.writeFileSync(dest,cidrFixture(10));
 await assert.rejects(h.run('buildVpn()'),/条数异常减少/);assert.equal(fs.readFileSync(dest,'utf8'),cidrFixture(10));
});
test('shrink failure is visible in update history with unchanged current count',async t=>{
 const h=harness(t,{download:async()=>Buffer.from(cidrFixture(5))});fs.writeFileSync(path.join(h.out,'tor.cidr'),cidrFixture(10));
 await h.run('main()');assert.equal(h.process.exitCode,1);
 const dir=path.join(h.out,'..','update-history');const run=JSON.parse(fs.readFileSync(path.join(dir,fs.readdirSync(dir).find(f=>f.endsWith('.json')))));
 const tor=run.datasets.find(d=>d.name==='tor');assert.equal(tor.status,'failed');assert.equal(tor.current_count,10);assert.equal(tor.updated_count,0);assert.match(tor.error,/50/);
});

test('parseWhoisRoutes extracts route and route6 prefixes', t => {
  const h = harness(t);
  const sample = [
    'route:      31.13.24.0/21',
    'route6:     2a03:2880::/32',
    'descr:      ignore',
    'route:31.13.64.0/18',
    '',
  ].join('\n');
  const routes = h.run(`parseWhoisRoutes(${JSON.stringify(sample)})`);
  assert.deepEqual(JSON.parse(JSON.stringify(routes)), ['31.13.24.0/21', '2a03:2880::/32', '31.13.64.0/18']);
});

test('assertFacebookQuality rejects IPv4-only sets', t => {
  const h = harness(t);
  const cidrs = Array.from({length: 20}, (_, i) => `31.13.${i}.0/24`);
  assert.throws(
    () => h.run(`assertFacebookQuality(new Set(${JSON.stringify(cidrs)}))`),
    /IPv6/,
  );
});

test('assertFacebookQuality accepts mixed v4/v6 AS32934-sized sets', t => {
  const h = harness(t);
  const cidrs = [
    ...Array.from({length: 12}, (_, i) => `31.13.${i}.0/24`),
    '2a03:2880::/32',
    '2620:0:1c00::/40',
  ];
  h.run(`assertFacebookQuality(new Set(${JSON.stringify(cidrs)}))`);
});

test('buildFacebook publishes ipverse v4+v6 when whois is offline', async t => {
  const h = harness(t, {
    download: async (url) => {
      if (String(url).includes('32934') && String(url).includes('ipv6')) {
        return Buffer.from('# AS32934\n2a03:2880::/32\n2620:0:1c00::/40\n');
      }
      if (String(url).includes('32934') && String(url).includes('ipv4')) {
        return Buffer.from(Array.from({length: 12}, (_, i) => `31.13.${i}.0/24`).join('\n') + '\n');
      }
      throw new Error('unexpected ' + url);
    },
  });
  await h.run('buildFacebook()');
  const body = fs.readFileSync(path.join(h.out, 'facebook.cidr'), 'utf8');
  assert.match(body, /2a03:2880::\/32/);
  assert.match(body, /31\.13\.0\.0\/24/);
  assert.match(body, /IPv6/);
});

test('buildFacebook rejects v4-only mirror and preserves previous list', async t => {
  const h = harness(t, {
    download: async (url) => {
      if (String(url).includes('privacy_facebook') || String(url).includes('aetherinox') || String(url).includes('ipset')) {
        return Buffer.from(Array.from({length: 20}, (_, i) => `31.13.${i}.0/24`).join('\n') + '\n');
      }
      throw new Error('offline ' + url);
    },
  });
  const dest = path.join(h.out, 'facebook.cidr');
  fs.writeFileSync(dest, '8.8.8.0/24\n2a03:2880::/32\n');
  await assert.rejects(h.run('buildFacebook()'), /IPv6|合格/);
  assert.equal(fs.readFileSync(dest, 'utf8'), '8.8.8.0/24\n2a03:2880::/32\n');
});

// TikTok 名单：只聚合 AS396986 + AS138699，双栈且明确排除误伤 ASN。
test('buildTikTok aggregates two ByteDance ASNs with v4+v6', async t => {
  const seen = [];
  const h = harness(t, {
    download: async (url) => {
      seen.push(String(url));
      if (url.includes('/396986/ipv4')) return Buffer.from('1.1.1.0/24\n1.1.2.0/24\n1.1.3.0/24\n1.1.4.0/24\n');
      if (url.includes('/396986/ipv6')) return Buffer.from('2a03:2880::/32\n');
      if (url.includes('/138699/ipv4')) return Buffer.from('2.2.2.0/24\n2.2.3.0/24\n2.2.4.0/24\n2.2.5.0/24\n2.2.6.0/24\n');
      if (url.includes('/138699/ipv6')) return Buffer.from('2a03:2881::/32\n');
      throw new Error('unexpected ' + url);
    },
  });
  await h.run('buildTikTok()');
  const body = fs.readFileSync(path.join(h.out, 'tiktok.cidr'), 'utf8');
  for (const c of ['1.1.1.0/24', '2.2.2.0/24', '2a03:2880::/32', '2a03:2881::/32']) {
    assert.ok(body.includes(c), `missing ${c}`);
  }
  assert.match(body, /# 11 entries/);
  assert.ok(!seen.some((u) => u.includes('133815')), 'AS133815 must be excluded');
  assert.ok(!seen.some((u) => u.includes('150436')), 'AS150436 (BytePlus) must be excluded');
});

test('buildTikTok falls back to jsDelivr when GitHub is unavailable', async t => {
  const h = harness(t, {
    download: async (url) => {
      if (String(url).includes('raw.githubusercontent.com')) throw new Error('github offline');
      if (!String(url).includes('cdn.jsdelivr.net')) throw new Error('unexpected ' + url);
      if (url.includes('ipv6')) return Buffer.from('2a03:2880::/32\n');
      return Buffer.from(Array.from({length: 10}, (_, i) => `1.1.${i}.0/24`).join('\n') + '\n');
    },
  });
  await h.run('buildTikTok()');
  const body = fs.readFileSync(path.join(h.out, 'tiktok.cidr'), 'utf8');
  assert.match(body, /2a03:2880::\/32/);
  assert.match(body, /1\.1\.1\.0\/24/);
});

test('buildTikTok rejects v4-only sources and preserves previous list', async t => {
  const h = harness(t, {
    download: async (url) => {
      if (String(url).includes('ipv6')) return Buffer.from('');
      return Buffer.from(Array.from({length: 20}, (_, i) => `1.1.${i}.0/24`).join('\n') + '\n');
    },
  });
  const dest = path.join(h.out, 'tiktok.cidr');
  fs.writeFileSync(dest, '8.8.8.0/24\n2a03:2880::/32\n');
  await assert.rejects(h.run('buildTikTok()'), /IPv6|数据源为空/);
  assert.equal(fs.readFileSync(dest, 'utf8'), '8.8.8.0/24\n2a03:2880::/32\n');
});
