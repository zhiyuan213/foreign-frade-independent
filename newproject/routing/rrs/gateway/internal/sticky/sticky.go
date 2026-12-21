// Package sticky 提供「同一访客短时固定版本」的进程内缓存。
//
// 网关的分流结论依赖 L1 特征、L3 行为与 L0 网络三层信号，这些信号在
// 阈值附近会随请求路径、Referer/点击头、限流计数等瞬时变化而抖动。
// 对没有通行 Cookie 的访客（爬虫、审核机器人、预览客户端），每次请求
// 都重新打分就会导致同一访客在 A站/B站之间来回切换，形成 diff 告警。
//
// sticky 缓存按「IP + 浏览器指纹」记录第一次的结论，在 TTL 窗口内
// 后续请求复用同一结论，从而让同一访客连续抓取拿到一致的版本。
// 缓存只影响分流版本的选择，不参与限流、L0 硬拦截与 PoW 判定。
package sticky

import (
	"crypto/sha256"
	"encoding/hex"
	"net/http"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"rrs/internal/collector"
	"rrs/internal/config"
)

// Decision 是一次分流结论的最小快照。
type Decision struct {
	Group   string    // user / suspect / bot
	Score   int       // 首次判定的分数，用于响应头与排障
	Reasons []string  // 首次判定的原因
	At      time.Time // 首次写入时间，TTL 从这里起算
}

// Cache 并发安全的粘性缓存。TTL 在读取时按当次配置计算，
// 因此热更新 ttlSec 对已写入的条目同样生效。
type Cache struct {
	mu      sync.RWMutex
	opts    config.StickyConfig
	mode    string
	entries map[string]Decision
	hits    atomic.Uint64
	misses  atomic.Uint64
}

// New 按配置创建缓存；未配置的字段取默认值（TTL 45 分钟、5 万条）。
func New(opts config.StickyConfig) *Cache {
	return &Cache{
		opts:    opts,
		mode:    normalizeMode(opts.KeyBy),
		entries: make(map[string]Decision),
	}
}

// SetOptions 热切换配置。keyBy 变化意味着旧键语义已经失效，直接清空；
// 仅改 TTL/容量时保留既有条目，避免一次下发把所有访客重新洗牌。
func (c *Cache) SetOptions(opts config.StickyConfig) {
	mode := normalizeMode(opts.KeyBy)
	c.mu.Lock()
	defer c.mu.Unlock()
	if mode != c.mode {
		c.entries = make(map[string]Decision)
		c.mode = mode
	}
	c.opts = opts
	if max := opts.MaxEntriesOrDefault(); len(c.entries) > max {
		c.evictLocked(max)
	}
}

// Get 读取粘性结论；过期条目视为未命中并顺手删除。
func (c *Cache) Get(key string, now time.Time) (Decision, bool) {
	if key == "" {
		c.misses.Add(1)
		return Decision{}, false
	}
	c.mu.RLock()
	d, ok := c.entries[key]
	ttl := time.Duration(c.opts.TTLSecondsOrDefault()) * time.Second
	c.mu.RUnlock()
	if !ok {
		c.misses.Add(1)
		return Decision{}, false
	}
	if ttl <= 0 || !now.Before(d.At.Add(ttl)) {
		c.Delete(key)
		c.misses.Add(1)
		return Decision{}, false
	}
	c.hits.Add(1)
	// 复制切片：调用方会在 Reasons 后追加 sticky 标记，不能改到缓存里的底层数组。
	d.Reasons = append([]string(nil), d.Reasons...)
	return d, true
}

// Put 写入或覆盖一条结论。
func (c *Cache) Put(key string, d Decision) {
	if key == "" {
		return
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	max := c.opts.MaxEntriesOrDefault()
	if _, exists := c.entries[key]; !exists && len(c.entries) >= max {
		c.purgeLocked(d.At)
		// 腾一个槽位再写入，保证插入后不超过上限。
		if len(c.entries) >= max {
			c.evictLocked(max - 1)
		}
	}
	c.entries[key] = d
}

// Delete 删除单条结论（前台出现硬性风险信号时用于立即失效）。
func (c *Cache) Delete(key string) {
	if key == "" {
		return
	}
	c.mu.Lock()
	delete(c.entries, key)
	c.mu.Unlock()
}

// Len 返回当前条目数（含尚未被清理的过期条目）。
func (c *Cache) Len() int {
	c.mu.RLock()
	defer c.mu.RUnlock()
	return len(c.entries)
}

// Stats 返回条目数与命中/未命中计数，供巡检接口使用。
func (c *Cache) Stats() (entries int, hits, misses uint64) {
	c.mu.RLock()
	entries = len(c.entries)
	c.mu.RUnlock()
	return entries, c.hits.Load(), c.misses.Load()
}

// purgeLocked 删除已过期条目。调用方需持有写锁。
func (c *Cache) purgeLocked(now time.Time) {
	ttl := time.Duration(c.opts.TTLSecondsOrDefault()) * time.Second
	if ttl <= 0 {
		return
	}
	for k, v := range c.entries {
		if !now.Before(v.At.Add(ttl)) {
			delete(c.entries, k)
		}
	}
}

// evictLocked 在容量打满且没有可清理的过期条目时，按任意顺序淘汰多出来的条目。
// 粘性缓存是「尽力保持一致」的优化，不追求 LRU 精度，避免额外的链表开销。
func (c *Cache) evictLocked(max int) {
	for k := range c.entries {
		if len(c.entries) <= max {
			return
		}
		delete(c.entries, k)
	}
}

// Key 按 keyBy 生成粘性键：
//
//	ip     只按客户端 IP（同一 NAT 出口共享同一个版本，最省内存）
//	ip_ua  IP + User-Agent
//	ip_fp  IP + 浏览器指纹（默认）；取 UA、TLS(JA3/JA4)、H2、Sec-CH-UA、Accept-Language，
//	       不取 Sec-Fetch-* / Accept 这类随请求类型变化的头，
//	       保证同一访客的页面与静态资源命中同一个键、走同一个版本。
func Key(mode string, f *collector.Features) string {
	if f == nil {
		return ""
	}
	ip := f.IP
	if ip == "" {
		ip = f.RemoteAddr
	}
	if ip == "" {
		ip = "unknown"
	}
	switch normalizeMode(mode) {
	case "ip":
		return "ip:" + ip
	case "ip_ua":
		return "iu:" + shortHash(ip+"\x00"+strings.TrimSpace(f.UA))
	default:
		parts := []string{
			ip,
			strings.TrimSpace(f.UA),
			ja4Of(f.Headers),
			strings.ToLower(f.Headers.Get("X-Ja3-Hash")),
			strings.ToLower(f.Headers.Get("X-H2-Fingerprint")),
			f.Headers.Get("Sec-CH-UA"),
			f.Headers.Get("Sec-CH-UA-Platform"),
			f.AcceptLanguage,
		}
		return "if:" + shortHash(strings.Join(parts, "\x1f"))
	}
}

func ja4Of(h http.Header) string {
	if h == nil {
		return ""
	}
	v := strings.ToLower(h.Get("X-Ja4"))
	if v == "" {
		v = strings.ToLower(h.Get("X-Ja4-Hash"))
	}
	return v
}

func shortHash(s string) string {
	sum := sha256.Sum256([]byte(s))
	return hex.EncodeToString(sum[:8])
}

// normalizeMode 把未知/空值归一为默认的 ip_fp。
func normalizeMode(mode string) string {
	switch strings.ToLower(strings.TrimSpace(mode)) {
	case "ip":
		return "ip"
	case "ip_ua":
		return "ip_ua"
	default:
		return "ip_fp"
	}
}
