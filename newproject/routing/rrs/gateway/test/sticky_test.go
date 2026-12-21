// Package test 覆盖「粘性版本缓存」：同一 IP+指纹在 TTL 内固定返回同一版本。
package test

import (
	"io"
	"net/http"
	"strings"
	"testing"

	"rrs/internal/config"
)

// stickyEnv 构造开启粘性缓存的环境，阈值调到让一次 Referer/点击头变化
// 就足以在 user 与 suspect 之间翻转。
func stickyEnv(t *testing.T, keyBy string) *testEnv {
	t.Helper()
	return newEnv(t, "proxy", func(c *config.Config) {
		enableSticky(t, c, 2700, keyBy)
		c.VisitorGuard.Thresholds.Bot = 0
		c.VisitorGuard.Thresholds.Trusted = 10
	})
}

func pageReq(t *testing.T, e *testEnv, ip string, withReferer bool) *http.Response {
	t.Helper()
	h := browserHeaders()
	h.Set("X-Forwarded-For", ip)
	if withReferer {
		// 命中 behavior.referrer.expectedDomains(facebook.com)：+refererPresent +l3ReferrerMatch
		h.Set("Referer", "https://facebook.com/ads")
	}
	return doReq(t, "GET", e.srv.URL+"/", h, "")
}

func readGroup(t *testing.T, resp *http.Response) string {
	t.Helper()
	_, _ = io.ReadAll(resp.Body)
	resp.Body.Close()
	return resp.Header.Get("X-Visitor-Group")
}

// 同一 IP+指纹：首次判 user(12 分)，第二次少了 Referer 只剩 8 分（fresh 为 suspect），
// 仍应返回第一次的版本，而不是切到挑战页。
func TestStickyKeepsVersionWhenSignalsFlip(t *testing.T) {
	e := stickyEnv(t, "ip_fp")
	defer e.close()
	ip := "198.51.100.20"

	r1 := pageReq(t, e, ip, true)
	if g := readGroup(t, r1); g != "ad" {
		t.Fatalf("首次应判 user/ad, group=%s reasons=%s", g, r1.Header.Get("X-Visitor-Reasons"))
	}
	if s := r1.Header.Get("X-Visitor-Sticky"); s != "miss" {
		t.Fatalf("首次应写缓存 miss, got %q", s)
	}

	r2 := pageReq(t, e, ip, false)
	if g := readGroup(t, r2); g != "ad" {
		t.Fatalf("同 IP+指纹应保持 ad, group=%s reasons=%s", g, r2.Header.Get("X-Visitor-Reasons"))
	}
	if s := r2.Header.Get("X-Visitor-Sticky"); s != "hit" {
		t.Fatalf("第二次应命中粘性 hit, got %q", s)
	}
	if r := r2.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "sticky_hit") {
		t.Fatalf("reasons 应标记 sticky_hit, got %s", r)
	}
}

// 同 IP 但浏览器指纹不同：不共享版本，按当次判定走。
func TestStickySeparatesDifferentFingerprint(t *testing.T) {
	e := stickyEnv(t, "ip_fp")
	defer e.close()
	ip := "198.51.100.21"

	if g := readGroup(t, pageReq(t, e, ip, true)); g != "ad" {
		t.Fatalf("首次 group=%s", g)
	}

	h := browserHeaders()
	h.Set("X-Forwarded-For", ip)
	h.Set("User-Agent", "Mozilla/5.0 (X11; Linux x86_64; rv:109.0) Gecko/20100101 Firefox/121.0")
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	if g := readGroup(t, resp); g != "challenge" {
		t.Fatalf("不同指纹应走当次判定(challenge), group=%s", g)
	}
	if s := resp.Header.Get("X-Visitor-Sticky"); s == "hit" {
		t.Fatalf("不同指纹不应命中同一份粘性, got %q", s)
	}
}

// 静态资源请求（可能是外链图片先到）不写入版本，避免把真人锁到 B站。
func TestStickyIgnoresSubresourceWrites(t *testing.T) {
	e := stickyEnv(t, "ip_fp")
	defer e.close()
	ip := "198.51.100.22"

	h := browserHeaders()
	h.Set("X-Forwarded-For", ip)
	h.Set("Sec-Fetch-Dest", "image")
	h.Set("Sec-Fetch-Mode", "no-cors")
	h.Set("Accept", "image/avif,image/webp,*/*")
	asset := doReq(t, "GET", e.srv.URL+"/wp-content/uploads/a.jpg", h, "")
	if g := readGroup(t, asset); g != "cloak" {
		t.Fatalf("资源请求 fresh 应判 bot, group=%s", g)
	}
	if s := asset.Header.Get("X-Visitor-Sticky"); s != "skip" {
		t.Fatalf("资源请求不应写缓存, got %q", s)
	}

	// 同一 IP+指纹的页面导航仍按当次判定（带 Referer → user）。
	if g := readGroup(t, pageReq(t, e, ip, true)); g != "ad" {
		t.Fatalf("页面不应被资源请求的结论锁定, group=%s", g)
	}
}

// L0 硬拦截优先于粘性：同样的访客一旦进名单，立即改走 B站。
func TestStickySkippedOnHardBlock(t *testing.T) {
	e := stickyEnv(t, "ip_fp")
	defer e.close()
	ip := "198.51.100.23"

	if g := readGroup(t, pageReq(t, e, ip, true)); g != "ad" {
		t.Fatalf("首次 group=%s", g)
	}

	e.cfg.VisitorGuard.IPBlacklist = []string{ip}
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply: %v", err)
	}

	resp := pageReq(t, e, ip, false)
	if g := readGroup(t, resp); g != "cloak" {
		t.Fatalf("硬拦截应覆盖粘性, group=%s reasons=%s", g, resp.Header.Get("X-Visitor-Reasons"))
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "site_blacklist") {
		t.Fatalf("reasons 应含 site_blacklist, got %s", r)
	}
}

// 限流仍按当次请求判定，粘性不能绕过 429。
func TestStickyDoesNotBypassRateLimit(t *testing.T) {
	e := newEnv(t, "proxy", func(c *config.Config) {
		enableSticky(t, c, 2700, "ip_fp")
		c.VisitorGuard.Thresholds.Bot = 0
		c.VisitorGuard.Thresholds.Trusted = 10
		c.VisitorGuard.Behavior.RateLimit.Enabled = true
		c.VisitorGuard.Behavior.RateLimit.WindowSec = 60
		c.VisitorGuard.Behavior.RateLimit.MaxRequests = 1
	})
	defer e.close()
	ip := "198.51.100.24"

	if g := readGroup(t, pageReq(t, e, ip, true)); g != "ad" {
		t.Fatalf("首次 group=%s", g)
	}

	resp := pageReq(t, e, ip, false)
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusTooManyRequests {
		t.Fatalf("限流应优先生效, status=%d group=%s", resp.StatusCode, resp.Header.Get("X-Visitor-Group"))
	}
}

// 关闭开关后恢复逐请求判定。
func TestStickyDisabledByDefault(t *testing.T) {
	e := newEnv(t, "proxy", func(c *config.Config) {
		c.VisitorGuard.Thresholds.Bot = 0
		c.VisitorGuard.Thresholds.Trusted = 10
	})
	defer e.close()
	ip := "198.51.100.25"

	r1 := pageReq(t, e, ip, true)
	if g := readGroup(t, r1); g != "ad" {
		t.Fatalf("首次 group=%s", g)
	}
	if s := r1.Header.Get("X-Visitor-Sticky"); s != "disabled" {
		t.Fatalf("关闭时应标记 disabled, got %q", s)
	}

	// 无 Referer 的同一访客：fresh 为 suspect → 挑战页，说明未启用粘性。
	if g := readGroup(t, pageReq(t, e, ip, false)); g != "challenge" {
		t.Fatalf("关闭粘性时应按当次判定, group=%s", g)
	}
}

// keyBy=ip：同一出口 IP 下出现新的无头指纹时，立即收紧并改写缓存。
func TestStickyEscalatesOnHeadlessFingerprint(t *testing.T) {
	e := stickyEnv(t, "ip")
	defer e.close()
	ip := "198.51.100.26"

	if g := readGroup(t, pageReq(t, e, ip, true)); g != "ad" {
		t.Fatalf("首次 group=%s", g)
	}

	h := browserHeaders()
	h.Set("X-Forwarded-For", ip)
	h.Set("Referer", "https://facebook.com/ads")
	h.Set("User-Agent", "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36")
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	if g := readGroup(t, resp); g != "cloak" {
		t.Fatalf("无头 UA 应立即收紧, group=%s reasons=%s", g, resp.Header.Get("X-Visitor-Reasons"))
	}
	if s := resp.Header.Get("X-Visitor-Sticky"); s != "escalate" {
		t.Fatalf("应标记 escalate, got %q", s)
	}

	// 收紧后的结论被写入缓存：同一个 IP 再来普通浏览器请求也留在 B站。
	if g := readGroup(t, pageReq(t, e, ip, true)); g != "cloak" {
		t.Fatalf("收紧后应保持 cloak, group=%s", g)
	}
}
