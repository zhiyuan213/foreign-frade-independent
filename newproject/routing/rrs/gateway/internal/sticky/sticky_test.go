package sticky

import (
	"net/http"
	"testing"
	"time"

	"rrs/internal/collector"
	"rrs/internal/config"
)

func features(ip, ua string, extra map[string]string) *collector.Features {
	h := http.Header{}
	for k, v := range extra {
		h.Set(k, v)
	}
	return &collector.Features{
		Path:           "/",
		IP:             ip,
		UA:             ua,
		Headers:        h,
		AcceptLanguage: "zh-CN,zh;q=0.9",
		SecFetch:       collector.SecFetch{Dest: "document", Mode: "navigate", Site: "none"},
		HasSecFetch:    true,
	}
}

func TestKeyStableAcrossRequestVariants(t *testing.T) {
	ua := "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/120.0.0.0 Safari/537.36"
	page := features("203.0.113.7", ua, map[string]string{"X-Ja4": "t12d1209h1_abc"})
	// 同一访客的静态资源请求：路径/Sec-Fetch/Accept 都不同，键必须一致。
	asset := features("203.0.113.7", ua, map[string]string{"X-Ja4": "t12d1209h1_abc"})
	asset.Path = "/wp-content/uploads/a.jpg"
	asset.Accept = "image/avif,image/webp,*/*"
	asset.SecFetch = collector.SecFetch{Dest: "image", Mode: "no-cors", Site: "same-origin"}

	if k1, k2 := Key("ip_fp", page), Key("ip_fp", asset); k1 != k2 {
		t.Fatalf("同一访客页面与资源键不一致: %s vs %s", k1, k2)
	}

	other := features("203.0.113.7", ua, map[string]string{"X-Ja4": "t13d1516h2_xyz"})
	if k1, k3 := Key("ip_fp", page), Key("ip_fp", other); k1 == k3 {
		t.Fatal("不同指纹不应命中同一个键")
	}

	otherUA := features("203.0.113.7", "curl/8.0", nil)
	if k1, k4 := Key("ip_fp", page), Key("ip_fp", otherUA); k1 == k4 {
		t.Fatal("不同 UA 不应命中同一个键")
	}
}

func TestKeyModes(t *testing.T) {
	a := features("203.0.113.7", "Mozilla/5.0 Chrome/120", nil)
	b := features("203.0.113.7", "curl/8.0", nil)
	c := features("203.0.113.8", "curl/8.0", nil)

	if Key("ip", a) != Key("ip", b) {
		t.Fatal("keyBy=ip 应按 IP 归并")
	}
	if Key("ip_ua", a) == Key("ip_ua", b) {
		t.Fatal("keyBy=ip_ua 应区分 UA")
	}
	if Key("ip_ua", b) == Key("ip_ua", c) {
		t.Fatal("keyBy=ip_ua 应区分 IP")
	}
	if Key("", a) != Key("ip_fp", a) {
		t.Fatal("空 keyBy 应回落到 ip_fp")
	}
}

func TestCacheTTLAndStats(t *testing.T) {
	c := New(config.StickyConfig{TTLSec: 60})
	now := time.Now()
	c.Put("k", Decision{Group: "bot", Score: -20, Reasons: []string{"ua_bot"}, At: now})

	if d, ok := c.Get("k", now.Add(30*time.Second)); !ok || d.Group != "bot" {
		t.Fatalf("窗口内应命中: ok=%v d=%+v", ok, d)
	}
	if d, ok := c.Get("k", now.Add(61*time.Second)); ok {
		t.Fatalf("超过 TTL 应失效: %+v", d)
	}
	if c.Len() != 0 {
		t.Fatalf("过期条目应被清理, len=%d", c.Len())
	}
	entries, hits, misses := c.Stats()
	if entries != 0 || hits != 1 || misses != 1 {
		t.Fatalf("stats entries=%d hits=%d misses=%d", entries, hits, misses)
	}
}

func TestCacheTTLFollowsHotReload(t *testing.T) {
	c := New(config.StickyConfig{TTLSec: 60})
	now := time.Now()
	c.Put("k", Decision{Group: "user", Score: 12, At: now})

	// 下发更长窗口后，已写入条目应按新 TTL 继续有效。
	c.SetOptions(config.StickyConfig{TTLSec: 3600})
	if _, ok := c.Get("k", now.Add(50*time.Minute)); !ok {
		t.Fatal("热切换 TTL 后应沿用新窗口")
	}
}

func TestCacheSetOptionsClearsOnKeyModeChange(t *testing.T) {
	c := New(config.StickyConfig{KeyBy: "ip_fp"})
	c.Put("k", Decision{Group: "bot", At: time.Now()})
	c.SetOptions(config.StickyConfig{KeyBy: "ip"})
	if c.Len() != 0 {
		t.Fatalf("keyBy 变化应清空旧键, len=%d", c.Len())
	}
}

func TestCacheEvictsBeyondMaxEntries(t *testing.T) {
	c := New(config.StickyConfig{MaxEntries: 2})
	now := time.Now()
	for _, k := range []string{"a", "b", "c"} {
		c.Put(k, Decision{Group: "bot", At: now})
	}
	if c.Len() > 2 {
		t.Fatalf("超出上限未淘汰, len=%d", c.Len())
	}
}

func TestGetReturnsCopyOfReasons(t *testing.T) {
	c := New(config.StickyConfig{})
	now := time.Now()
	reasons := make([]string, 1, 4) // 留出空闲容量，模拟 append 会写进底层数组的情况
	reasons[0] = "ua_bot"
	c.Put("k", Decision{Group: "bot", Reasons: reasons, At: now})

	d, ok := c.Get("k", now)
	if !ok {
		t.Fatal("应命中")
	}
	d.Reasons = append(d.Reasons, "sticky_hit")
	if cached, _ := c.Get("k", now); len(cached.Reasons) != 1 {
		t.Fatalf("调用方 append 污染了缓存: %v", cached.Reasons)
	}
}
