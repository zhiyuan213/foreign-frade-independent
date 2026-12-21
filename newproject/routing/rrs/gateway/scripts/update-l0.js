'use strict';
/**
 * update-l0.js — L0 网络层数据更新脚本（零依赖，Node >=18）
 *
 * 拉取并归一化以下数据源到 data/l0/：
 *   facebook.cidr    Meta/Facebook 审核爬虫（AS32934：ipverse v4+v6 为主，whois 可合并；拒绝无 IPv6 的残缺镜像）
 *   google.cidr      Google 爬虫（官方 common-crawlers + special-crawlers，含 AdsBot）
 *   tiktok.cidr      TikTok/ByteDance AS396986+AS138699（ipverse v4+v6；排除 AS133815/AS150436）
 *   datacenter.cidr  云厂商/机房 IP（AWS + GCP + Azure 自动解析 + X4BNet 机房 ASN 聚合）
 *   vpn.cidr         VPN/代理（X4BNet lists_vpn：Mullvad/PIA/Proton/Apple Relay 等）
 *   blacklist.cidr   恶意 CIDR 黑名单（FireHOL level1 + Spamhaus DROP/EDROP）
 *   tor.cidr         Tor 出口节点（/32）
 *   geo-country.csv.gz  DB-IP Country Lite（start,end,国家码，CC BY 4.0）
 *
 * Azure 无需手动找链接：脚本自动抓微软 confirmation 页解析最新带日期 JSON；
 * 也可用环境变量 AZURE_TAGS_URL 覆盖。
 *
 * 用法：
 *   node scripts/update-l0.js            # 优先用 data/raw 已有文件，缺失才在线下载
 *   node scripts/update-l0.js --refresh  # 强制全部在线重新下载
 *
 * 单个源失败不影响其它源（保留旧的 data/l0 文件）。
 */

const fs = require('fs');
const path = require('path');
const zlib = require('zlib');
const https = require('https');
const { isIP } = require('net');
const { hostname } = require('os');
const { createHistory, countEntries } = require('./l0-history.cjs');
const { execFileSync } = require('child_process');

const ROOT = path.join(__dirname, '..');
const RAW = path.join(ROOT, 'data', 'raw');
const OUT = path.join(ROOT, 'data', 'l0');
const refresh = process.argv.includes('--refresh');

const UA = 'Mozilla/5.0 (compatible; RequestRoutingService-L0/1.0)';

// cron/launchd 下 stdout 常是管道，默认异步缓冲会导致进度日志不实时（进程卡住时看不到卡在哪）；
// 强制句柄阻塞写，确保每行立即落盘。
for (const s of [process.stdout, process.stderr]) {
  if (s && s._handle && typeof s._handle.setBlocking === 'function') s._handle.setBlocking(true);
}

const log = (...a) => console.log('[l0]', ...a);
const warn = (...a) => console.warn('[l0][warn]', ...a);

function ensureDir(d) {
  fs.mkdirSync(d, { recursive: true });
}

const GET_TIMEOUT_MS = 30000; // 单次请求硬总超时（覆盖 DNS/连接/重定向/下载全程）
const SOCKET_IDLE_MS = 15000; // socket 空闲超时（两批数据之间的最大间隔）

function get(url, redirectsLeft = 4) {
  return new Promise((resolve, reject) => {
    let settled = false;
    let req = null;
    const finish = (fn, v, destroy) => {
      if (settled) return;
      settled = true;
      clearTimeout(hardTimer);
      if (destroy && req) { try { req.destroy(); } catch (_) {} }
      fn(v);
    };
    // 硬总超时兜底：socket 的 timeout 不覆盖 DNS 解析阶段，DNS 挂起时只能靠它中断
    const hardTimer = setTimeout(
      () => finish(reject, new Error(`请求超时(${GET_TIMEOUT_MS}ms): ${url}`), true),
      GET_TIMEOUT_MS,
    );
    try {
      req = https.get(url, { headers: { 'User-Agent': UA, 'Accept': '*/*' }, timeout: SOCKET_IDLE_MS }, (res) => {
        if ([301, 302, 303, 307, 308].includes(res.statusCode) && res.headers.location && redirectsLeft > 0) {
          res.resume();
          if (settled) return;
          settled = true;
          clearTimeout(hardTimer);
          return resolve(get(new URL(res.headers.location, url).href, redirectsLeft - 1));
        }
        if (res.statusCode !== 200) {
          res.resume();
          return finish(reject, new Error(`HTTP ${res.statusCode} for ${url}`), true);
        }
        const chunks = [];
        res.on('data', (c) => chunks.push(c));
        res.on('end', () => finish(resolve, Buffer.concat(chunks), false));
        res.on('error', (e) => finish(reject, e, false));
      });
    } catch (e) {
      return finish(reject, e, false);
    }
    req.on('timeout', () => req.destroy(new Error('socket 空闲超时')));
    req.on('error', (e) => finish(reject, e, false));
  });
}

// 临时文件与目标同目录，读者只能看到完整旧版或新版；新文件允许容器用户只读。
function atomicWrite(file, body) {
  ensureDir(path.dirname(file));
  const tempDir = fs.mkdtempSync(path.join(path.dirname(file), '.l0-'));
  try {
    const temp = path.join(tempDir, 'data');
    fs.writeFileSync(temp, body, { mode: 0o644 });
    fs.renameSync(temp, file);
  } finally {
    fs.rmSync(tempDir, { recursive: true, force: true });
  }
}

// 条数减少达到50%时隔离候选，不推进有效基线。每个来源只保留最近一次异常候选。
// 条数下降可能来自合法的网段合并，因此不自动判定恶意，也不重试后自动放行。
function guardShrink(file, candidate, parse, values, stage) {
  if (!fs.existsSync(file)) return; // 首次安装尚无可比较基线，仍须通过格式/非空校验。
  const previous = parse(fs.readFileSync(file)).size;
  const current = values.size;
  if (current * 2 > previous) return;
  const decrease = Number(((previous - current) * 100 / previous).toFixed(2));
  const name = path.basename(file);
  const reason = `${name} 条数异常减少 ${decrease}%（${previous} → ${current}，阈值≥50%），保留旧数据；候选已隔离，需人工核实`;
  const target = path.join(ROOT, 'data', 'quarantine', `${stage}-${name}`);
  atomicWrite(target + '.candidate', candidate);
  atomicWrite(target + '.json', JSON.stringify({
    source: name, stage, previous_count: previous, current_count: current,
    decrease_percent: decrease, threshold_percent: 50,
    rejected_at: new Date().toISOString(), reason,
  }, null, 2) + '\n');
  throw new Error(reason);
}

// 先验证再缓存；URL 可延迟解析，离线重建 Azure 时不访问下载页面。
async function obtain(fileName, url, parse) {
  const rawPath = path.join(RAW, fileName);
  if (!refresh && fs.existsSync(rawPath) && fs.statSync(rawPath).size > 0) {
    return parse(fs.readFileSync(rawPath));
  }
  const resolved = typeof url === 'function' ? await url() : url;
  log('下载', fileName, '<-', resolved);
  const buf = await get(resolved);
  const parsed = parse(buf);
  guardShrink(rawPath, buf, parse, parsed, 'source');
  atomicWrite(rawPath, buf);
  return parsed;
}

function validCidrs(values) {
  const result = new Set();
  for (const value of values) {
    if (typeof value !== 'string') throw new Error('CIDR 必须为字符串');
    const parts = value.split('/');
    const family = isIP(parts[0]);
    const maxBits = family === 4 ? 32 : 128;
    if (!family || parts[0].includes('%') || parts.length !== 2 ||
        !/^\d+$/.test(parts[1]) || Number(parts[1]) > maxBits) {
      throw new Error(`无效 CIDR: ${value}`);
    }
    result.add(value);
  }
  if (!result.size) throw new Error('数据源为空，保留旧名单');
  return result;
}

function extractCidrs(text) {
  const values = [];
  for (const line of text.split(/\r?\n/)) {
    const t = line.trim();
    if (!t || t.startsWith('#') || t.startsWith(';')) continue;
    let token = t.split(/[\s;]+/)[0];
    const family = isIP(token);
    if (family) token += family === 4 ? '/32' : '/128';
    values.push(token);
  }
  return validCidrs(values);
}
const parseText = buf => extractCidrs(buf.toString('utf8'));

function dedupeWrite(fileName, cidrSet, header) {
  const list = [...validCidrs(cidrSet)].sort(cmpCidr);
  const body = [
    `# ${header}`, `# generated ${new Date().toISOString()}`,
    `# ${list.length} entries`, '', ...list, '',
  ].join('\n');
  guardShrink(path.join(OUT, fileName), body, parseText, new Set(list), 'final');
  atomicWrite(path.join(OUT, fileName), body);
  log('写入', fileName, list.length, '条');
}

function ipToBigInt(ip) {
  if (ip.includes(':')) {
    // IPv6（简易展开，支持 ::）
    // IPv4-mapped IPv6 的末尾点分段转成两个十六进制组。
    if (ip.includes('.')) {
      const last = ip.lastIndexOf(':');
      const v4 = ipToBigInt(ip.slice(last + 1));
      ip = ip.slice(0, last + 1) + (v4 >> 16n).toString(16) + ':' + (v4 & 65535n).toString(16);
    }
    const dc = ip.indexOf('::');
    let groups;
    if (dc >= 0) {
      const left = ip.slice(0, dc) ? ip.slice(0, dc).split(':') : [];
      const right = ip.slice(dc + 2) ? ip.slice(dc + 2).split(':') : [];
      const fill = 8 - left.length - right.length;
      groups = [...left, ...Array(fill).fill('0'), ...right];
    } else {
      groups = ip.split(':');
    }
    let bi = 0n;
    for (const g of groups) { bi = (bi << 16n) + BigInt(parseInt(g || '0', 16)); }
    return bi;
  }
  const p = ip.split('.');
  return ((BigInt(+p[0]) << 24n) + (BigInt(+p[1]) << 16n) + (BigInt(+p[2]) << 8n) + BigInt(+p[3]));
}

function cidrKey(c) {
  const [ip, len] = c.split('/');
  return { n: ipToBigInt(ip), len: Number(len), v6: ip.includes(':') };
}

function cmpCidr(a, b) {
  const A = cidrKey(a), B = cidrKey(b);
  if (A.n !== B.n) return A.n < B.n ? -1 : 1;
  return A.len - B.len;
}

// Meta 官方文档要求用 AS32934 校验爬虫；必须同时含 IPv4 与 IPv6（官方 whois 含 route6）。
// Docker 更新容器常无 whois，故以 ipverse ASN 聚合（HTTP）为主，whois 可合并补强；
// 仅含 v4 的隐私镜像不得单独发布。
function parseWhoisRoutes(text) {
  const values = [];
  for (const line of String(text).split(/\r?\n/)) {
    const m = line.match(/^route6?:\s*(\S+)/i);
    if (m) values.push(m[1]);
  }
  return values;
}

function assertFacebookQuality(cidrSet) {
  let v4 = 0;
  let v6 = 0;
  for (const c of cidrSet) {
    if (String(c).includes(':')) v6++;
    else v4++;
  }
  if (v4 < 1) throw new Error('facebook 名单缺少 IPv4');
  if (v6 < 1) {
    throw new Error('facebook 名单缺少 IPv6（AS32934 官方含 route6；拒绝仅 v4 的残缺镜像）');
  }
  if (cidrSet.size < 10) {
    throw new Error(`facebook 名单过少 (${cidrSet.size})，保留旧数据`);
  }
}

async function facebookFromWhois() {
  log('whois 查询 AS32934...');
  const out = execFileSync('whois', ['-h', 'whois.radb.net', '--', '-i origin AS32934'], {
    encoding: 'utf8', timeout: 20000,
  });
  return validCidrs(parseWhoisRoutes(out));
}

async function facebookFromIpverse() {
  const github = [
    ['facebook_as32934_v4.txt',
      'https://raw.githubusercontent.com/ipverse/asn-ip/master/as/32934/ipv4-aggregated.txt'],
    ['facebook_as32934_v6.txt',
      'https://raw.githubusercontent.com/ipverse/asn-ip/master/as/32934/ipv6-aggregated.txt'],
  ];
  try {
    return await buildListSet(github);
  } catch (e) {
    warn('facebook ipverse GitHub 失败，改用 jsDelivr:', String(e.message || e).split('\n')[0]);
    return buildListSet([
      ['facebook_as32934_v4.txt',
        'https://cdn.jsdelivr.net/gh/ipverse/asn-ip@master/as/32934/ipv4-aggregated.txt'],
      ['facebook_as32934_v6.txt',
        'https://cdn.jsdelivr.net/gh/ipverse/asn-ip@master/as/32934/ipv6-aggregated.txt'],
    ]);
  }
}

async function facebookFromLegacyMirror() {
  return obtain('facebook_as32934.txt',
    'https://cdn.jsdelivr.net/gh/Aetherinox/blocklists@main/blocklists/privacy/privacy_facebook.ipset',
    parseText);
}

async function buildListSet(sources) {
  const set = new Set();
  for (const [name, url, parse = parseText] of sources) {
    const values = await obtain(name, url, parse);
    for (const value of values) set.add(value);
  }
  return validCidrs(set);
}

async function buildFacebook() {
  const merged = new Set();
  const errors = [];
  for (const [label, fn] of [
    ['ipverse', facebookFromIpverse],
    ['whois', facebookFromWhois],
    ['aetherinox', facebookFromLegacyMirror],
  ]) {
    try {
      const part = await fn();
      for (const c of part) merged.add(c);
      log('facebook 源', label, part.size, '条');
    } catch (e) {
      const msg = String(e.message || e).split('\n')[0];
      errors.push(`${label}: ${msg}`);
      warn('facebook 源失败', label + ':', msg);
    }
  }
  if (!merged.size) {
    throw new Error(`无合格 facebook 源（${errors.join('; ') || '全部失败'}）`);
  }
  assertFacebookQuality(merged);
  dedupeWrite('facebook.cidr', merged, 'Meta/Facebook crawler AS32934 (IPv4+IPv6)');
}

// Google 官方爬虫 IP：common（Googlebot）+ special（AdsBot / Mediapartners 等）。
// 不用整个 AS15169，避免误伤 Google DNS / 普通 Google 出口。
function parseGooglePrefixes(buf) {
  const d = JSON.parse(buf.toString('utf8'));
  return validCidrs((d.prefixes || []).map(p => p.ipv4Prefix || p.ipv6Prefix).filter(Boolean));
}

async function buildGoogle() {
  // 官方源优先；不可达时回退 GitHub 镜像（aminvakil/google-ip-list，定期同步官方 JSON）。
  const sources = [
    ['google_common_crawlers.json',
      'https://developers.google.com/static/crawling/ipranges/common-crawlers.json', parseGooglePrefixes],
    ['google_special_crawlers.json',
      'https://developers.google.com/static/crawling/ipranges/special-crawlers.json', parseGooglePrefixes],
  ];
  try {
    return await buildList('google.cidr', 'Google crawlers (common + special/AdsBot official JSON)', sources);
  } catch (e) {
    warn('Google 官方源失败，改用镜像:', e.message.split('\n')[0]);
    return buildList('google.cidr', 'Google crawlers (common + special/AdsBot mirror)', [
      ['google_common_crawlers.json',
        'https://raw.githubusercontent.com/aminvakil/google-ip-list/main/googlebot.json', parseGooglePrefixes],
      ['google_special_crawlers.json',
        'https://raw.githubusercontent.com/aminvakil/google-ip-list/main/special-crawlers.json', parseGooglePrefixes],
    ]);
  }
}

// 任一必需源失败都不发布该名单的部分结果；其它名单仍可独立更新。
async function buildList(file, header, sources) {
  const set = new Set();
  for (const [name, url, parse = parseText] of sources) {
    const values = await obtain(name, url, parse);
    for (const value of values) set.add(value);
  }
  dedupeWrite(file, set, header);
}

async function buildDatacenter() {
  return buildList('datacenter.cidr', 'Cloud / datacenter (AWS, GCP, Azure, X4BNet ASN)', [
    ['aws_ipranges.json', 'https://ip-ranges.amazonaws.com/ip-ranges.json', buf => {
      const d = JSON.parse(buf.toString('utf8'));
      return validCidrs([...d.prefixes.map(p => p.ip_prefix), ...d.ipv6_prefixes.map(p => p.ipv6_prefix)]);
    }],
    ['gcp_cloud.json', 'https://www.gstatic.com/ipranges/cloud.json', buf => {
      const d = JSON.parse(buf.toString('utf8'));
      return validCidrs(d.prefixes.map(p => p.ipv4Prefix || p.ipv6Prefix));
    }],
    ['azure_service_tags.json', resolveAzureUrl, buf => {
      const d = JSON.parse(buf.toString('utf8'));
      return validCidrs(d.values.flatMap(v => (v.properties && v.properties.addressPrefixes) || v.addressPrefixes || []));
    }],
    ['x4b_dc_v4.txt', 'https://cdn.jsdelivr.net/gh/X4BNet/lists_vpn@HEAD/output/datacenter/ipv4.txt'],
    ['x4b_dc_v6.txt', 'https://cdn.jsdelivr.net/gh/X4BNet/lists_vpn@HEAD/output/datacenter/ipv6.txt'],
  ]);
}

async function resolveAzureUrl() {
  if (process.env.AZURE_TAGS_URL) return process.env.AZURE_TAGS_URL;
  const html = await get('https://www.microsoft.com/en-us/download/confirmation.aspx?id=56519');
  const m = html.toString('utf8').match(/https:\/\/download\.microsoft\.com\/[^"'\s]*ServiceTags_Public[^"'\s]*\.json/i);
  if (!m) throw new Error('未在 confirmation 页找到 ServiceTags_Public 直链');
  return m[0];
}

async function buildVpn() {
  return buildList('vpn.cidr', 'VPN / proxy (X4BNet lists_vpn)', [
    ['x4b_vpn_v4.txt', 'https://cdn.jsdelivr.net/gh/X4BNet/lists_vpn@HEAD/output/vpn/ipv4.txt'],
    ['x4b_vpn_v6.txt', 'https://cdn.jsdelivr.net/gh/X4BNet/lists_vpn@HEAD/output/vpn/ipv6.txt'],
  ]);
}

// TikTok / ByteDance 审核与站内流量：
//   AS396986 = Bytedance Inc
//   AS138699 = TIKTOK-AS-AP / TikTok Pte. Ltd.
// 明确排除：
//   AS133815 = PRIMACOM（印尼 ISP，流传名单里的误伤项）
//   AS150436 = BYTEPLUS（字节对外云，第三方客户出口会被误伤；如需纳入须单独论证）
// 与 facebook 一样要求 v4+v6 双栈、条数下限与缩水保护，拒绝残缺镜像。
const TIKTOK_ASNS = ['396986', '138699'];

function tiktokSources(base) {
  const sources = [];
  for (const asn of TIKTOK_ASNS) {
    sources.push([`tiktok_as${asn}_v4.txt`, `${base}/as/${asn}/ipv4-aggregated.txt`]);
    sources.push([`tiktok_as${asn}_v6.txt`, `${base}/as/${asn}/ipv6-aggregated.txt`]);
  }
  return sources;
}

function assertTikTokQuality(cidrSet) {
  let v4 = 0;
  let v6 = 0;
  for (const c of cidrSet) {
    if (String(c).includes(':')) v6++;
    else v4++;
  }
  if (v4 < 1) throw new Error('tiktok 名单缺少 IPv4');
  if (v6 < 1) throw new Error('tiktok 名单缺少 IPv6（拒绝仅 v4 的残缺镜像）');
  if (cidrSet.size < 10) throw new Error(`tiktok 名单过少 (${cidrSet.size})，保留旧数据`);
}

async function buildTikTok() {
  const github = 'https://raw.githubusercontent.com/ipverse/asn-ip/master';
  const jsdelivr = 'https://cdn.jsdelivr.net/gh/ipverse/asn-ip@master';
  let set;
  try {
    set = await buildListSet(tiktokSources(github));
  } catch (e) {
    warn('tiktok ipverse GitHub 失败，改用 jsDelivr:', String(e.message || e).split('\n')[0]);
    set = await buildListSet(tiktokSources(jsdelivr));
  }
  assertTikTokQuality(set);
  dedupeWrite('tiktok.cidr', set, 'TikTok/ByteDance crawler AS396986+AS138699 (IPv4+IPv6)');
}

async function buildBlacklist() {
  return buildList('blacklist.cidr', 'Malicious CIDR (FireHOL L1 + Spamhaus DROP/EDROP)', [
    ['firehol_level1.netset', 'https://cdn.jsdelivr.net/gh/firehol/blocklist-ipsets@master/firehol_level1.netset'],
    ['spamhaus_drop.txt', 'https://www.spamhaus.org/drop/drop.txt'],
    ['spamhaus_edrop.netset', 'https://cdn.jsdelivr.net/gh/firehol/blocklist-ipsets@master/spamhaus_edrop.netset'],
  ]);
}

async function buildTor() {
  return buildList('tor.cidr', 'Tor exit nodes', [
    ['tor_exits.ipset', 'https://cdn.jsdelivr.net/gh/firehol/blocklist-ipsets@master/tor_exits.ipset'],
  ]);
}

function validateGeo(buf) {
  const text = zlib.gunzipSync(buf).toString('utf8').trim();
  if (!text) throw new Error('GeoIP 数据为空');
  const ranges = { 4: [], 6: [] };
  const address = ip => {
    let family = isIP(ip);
    if (!family || ip.includes('%')) throw new Error('GeoIP CSV 包含无效地址');
    let value = ipToBigInt(ip);
    // 与 Go netip.Addr.Unmap 一致，映射地址按 IPv4 参与重叠检查。
    if (family === 6 && value >> 32n === 65535n) {
      family = 4;
      value &= 0xffffffffn;
    }
    return { family, value };
  };
  // DB-IP Country Lite 固定为 start,end,两字母国家码，接受 CSV 的可选引号。
  for (const line of text.split(/\r?\n/)) {
    const fields = line.split(',').map(s => s.trim().replace(/^"([^"\r\n]*)"$/, '$1'));
    if (fields.length !== 3 || !/^[A-Z]{2}$/.test(fields[2])) throw new Error('GeoIP CSV 包含无效记录');
    const start = address(fields[0]), end = address(fields[1]);
    if (start.family !== end.family || start.value > end.value) throw new Error('GeoIP CSV 包含无效区间');
    ranges[start.family].push({ lo: start.value, hi: end.value });
  }
  for (const rows of Object.values(ranges)) {
    rows.sort((a, b) => a.lo < b.lo ? -1 : a.lo > b.lo ? 1 : 0);
    for (let i = 1; i < rows.length; i++) {
      if (rows[i].lo <= rows[i - 1].hi) throw new Error('GeoIP CSV 包含重叠区间');
    }
  }
  return buf;
}

async function buildGeo() {
  const rawPath = path.join(RAW, 'dbip-country-lite.csv.gz');
  if (!refresh && fs.existsSync(rawPath) && fs.statSync(rawPath).size > 0) {
    atomicWrite(path.join(OUT, 'geo-country.csv.gz'), validateGeo(fs.readFileSync(rawPath)));
    return;
  }
  const now = new Date();
  const previous = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - 1, 1));
  const month = d => `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}`;
  let saved;
  for (const m of [month(now), month(previous)]) {
    try {
      const candidate = await get(`https://download.db-ip.com/free/dbip-country-lite-${m}.csv.gz`);
      saved = validateGeo(candidate);
      break;
    } catch (e) { warn('GeoIP', m, '失败:', e.message); }
  }
  if (!saved) throw new Error('GeoIP 未获取有效数据，保留旧数据库');
  atomicWrite(rawPath, saved);
  atomicWrite(path.join(OUT, 'geo-country.csv.gz'), saved);
  log('写入 geo-country.csv.gz', saved.length, '字节（数据来源 DB-IP.com）');
}

async function main() {
  const history = createHistory({
    dir: process.env.L0_HISTORY_DIR || path.join(ROOT, 'data', 'update-history'),
    source: process.env.L0_SOURCE_ID || hostname(),
    url: process.env.L0_REPORT_URL || '', token: process.env.L0_REPORT_TOKEN || '',
  });
  if (process.argv.includes('--report-only')) {
    const result = await history.flush();
    if (!result.enabled) throw new Error('请配置 L0_REPORT_URL 和 L0_REPORT_TOKEN 后补报');
    log('历史记录上报:', result);
    return;
  }
  let run;
  const interrupt = (message, code) => {
    try { if (run) history.finish(run, message); }
    catch (e) { warn('保存更新记录失败:', e.message); }
    warn(message);
    process.exit(code);
  };
  const watchdog = setTimeout(() => interrupt('更新超过6分钟，已中断', 2), 6 * 60 * 1000);
  const onTerm = () => interrupt('更新进程收到终止信号', 143);
  const onInt = () => interrupt('更新进程被手动中断', 130);
  process.once?.('SIGTERM', onTerm);
  process.once?.('SIGINT', onInt);
  try {
    ensureDir(RAW);
    ensureDir(OUT);
    const tasks = [
      ['facebook', 'facebook.cidr', buildFacebook],
      ['google', 'google.cidr', buildGoogle],
      ['datacenter', 'datacenter.cidr', buildDatacenter],
      ['vpn', 'vpn.cidr', buildVpn],
      ['blacklist', 'blacklist.cidr', buildBlacklist],
      ['tor', 'tor.cidr', buildTor],
      ['tiktok', 'tiktok.cidr', buildTikTok],
      ['geo', 'geo-country.csv.gz', buildGeo],
    ];
    run = history.begin(tasks.map(([name, file]) => ({ name, previous_count: countEntries(path.join(OUT, file)) })));
    for (const [name, file, task] of tasks) {
      const item = run.datasets.find(d => d.name === name);
      try {
        await task();
        item.current_count = countEntries(path.join(OUT, file));
        if (item.current_count === null) throw new Error('无法读取已发布文件的记录条数');
        item.updated_count = item.current_count;
        item.status = 'success';
      } catch (e) {
        process.exitCode = 1;
        item.status = 'failed';
        item.error = String(e.message || e).slice(0, 500);
        item.current_count = countEntries(path.join(OUT, file));
        warn(name, '更新失败:', item.error);
      }
      history.save(run);
    }
  } finally {
    clearTimeout(watchdog);
    process.off?.('SIGTERM', onTerm);
    process.off?.('SIGINT', onInt);
    if (run) history.finish(run);
  }
  try {
    const result = await history.flush();
    log(result.enabled ? '记录上报结果:' : '更新记录已保存在本地，尚未配置平台上报:', result);
  } catch (e) {
    process.exitCode = 1;
    warn(e.message);
  }
  log(process.exitCode ? '存在更新或上报失败，请检查日志。输出目录：' : '完成。输出目录：', OUT);
}

if (require.main === module) {
  main().catch(e => { warn('更新失败:', e.message); process.exitCode = 1; });
}
