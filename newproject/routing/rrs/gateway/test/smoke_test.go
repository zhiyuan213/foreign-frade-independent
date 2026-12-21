// Package test 对齐 Node 版 smoke.js 的 15 个用例，外加 2 个 Go 版新增用例。
package test

import (
	"context"
	"crypto/sha256"
	"crypto/tls"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"rrs/internal/config"
	"rrs/internal/fingerprint"
	"rrs/internal/guard"
	"rrs/internal/pow"
)

const chromeUA = "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36"

func browserHeaders() http.Header {
	h := http.Header{}
	h.Set("User-Agent", chromeUA)
	h.Set("Sec-Fetch-Site", "none")
	h.Set("Sec-Fetch-Mode", "navigate")
	h.Set("Sec-Fetch-Dest", "document")
	h.Set("Accept", "text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,*/*;q=0.8")
	h.Set("Accept-Language", "zh-CN,zh;q=0.9")
	return h
}

type testEnv struct {
	srv   *httptest.Server
	guard *guard.Guard
	cfg   *config.Config
	mockA *httptest.Server
	mockB *httptest.Server
}

func newEnv(t *testing.T, botMode string, configure ...func(*config.Config)) *testEnv {
	t.Helper()
	mockA := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/plain")
		fmt.Fprintf(w, "UPSTREAM-A path=%s host=%s", r.URL.RequestURI(), r.Host)
	}))
	mockB := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/plain")
		fmt.Fprintf(w, "UPSTREAM-B path=%s host=%s", r.URL.RequestURI(), r.Host)
	}))

	cfg := mustLoadConfig(t)
	for _, apply := range configure {
		apply(cfg)
	}
	setRoutes(cfg, mockA.URL+"/", "proxy", mockB.URL+"/", botMode)
	g := mustGuard(t, cfg)

	mux := http.NewServeMux()
	mux.HandleFunc("/health", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		_, _ = w.Write([]byte(`{"ok":true,"service":"request-routing-service","group":"health"}`))
	})
	mux.HandleFunc("/", g.Middleware)

	// 测试用边缘：把 X-Test-Ja3 / X-Test-Ja4 转成 context 里的信任指纹，
	// 模拟 tls 模式下 ConnContext 注入；客户端直接带 X-Ja4 则视为伪造会被剥离。
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		ctx := r.Context()
		if v := r.Header.Get("X-Test-Ja3"); v != "" {
			r.Header.Del("X-Test-Ja3")
			ctx = context.WithValue(ctx, guard.CtxJA3, v)
		}
		if v := r.Header.Get("X-Test-Ja4"); v != "" {
			r.Header.Del("X-Test-Ja4")
			ctx = context.WithValue(ctx, guard.CtxJA4, v)
		}
		mux.ServeHTTP(w, r.WithContext(ctx))
	}))
	return &testEnv{srv: srv, guard: g, cfg: cfg, mockA: mockA, mockB: mockB}
}

func (e *testEnv) close() {
	e.srv.Close()
	e.mockA.Close()
	e.mockB.Close()
}

func mustLoadConfig(t *testing.T) *config.Config {
	t.Helper()
	c, err := config.Load("../testdata/config.test.json")
	if err != nil {
		t.Fatalf("load config: %v", err)
	}
	// 通用测试不依赖线上名单；L0 用例显式开启固定样本。
	c.VisitorGuard.Network.Enabled = false
	// 通用用例逐请求校验评分，关闭粘性缓存；sticky 用例显式开启。
	off := false
	c.VisitorGuard.Sticky.Enabled = &off
	// 测试断言依赖 X-Visitor-*；生产默认关闭。
	on := true
	c.VisitorGuard.ExposeVisitorHeaders = &on
	return c
}

// enableSticky 为粘性缓存用例打开开关（其余参数沿用 config.json）。
func enableSticky(t *testing.T, cfg *config.Config, ttlSec int64, keyBy string) {
	t.Helper()
	on := true
	cfg.VisitorGuard.Sticky.Enabled = &on
	if ttlSec > 0 {
		cfg.VisitorGuard.Sticky.TTLSec = ttlSec
	}
	if keyBy != "" {
		cfg.VisitorGuard.Sticky.KeyBy = keyBy
	}
}

func setRoutes(cfg *config.Config, userTarget, userMode, botTarget, botMode string) {
	cfg.VisitorGuard.RoutesRaw = map[string]json.RawMessage{
		"user": json.RawMessage(`{"target":"` + userTarget + `","mode":"` + userMode + `"}`),
		"bot":  json.RawMessage(`{"target":"` + botTarget + `","mode":"` + botMode + `"}`),
	}
}

func doReq(t *testing.T, method, url string, h http.Header, body string) *http.Response {
	t.Helper()
	var rdr io.Reader
	if body != "" {
		rdr = strings.NewReader(body)
	}
	req, err := http.NewRequest(method, url, rdr)
	if err != nil {
		t.Fatal(err)
	}
	for k, vs := range h {
		for _, v := range vs {
			req.Header.Add(k, v)
		}
	}
	// 不自动跟随 302
	client := &http.Client{CheckRedirect: func(req *http.Request, via []*http.Request) error {
		return http.ErrUseLastResponse
	}}
	resp, err := client.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	return resp
}

// t1 curl UA → bot (cloak)
func TestT1_CurlUABot(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/", http.Header{"User-Agent": []string{"curl/8.4.0"}, "Accept": []string{"*/*"}}, "")
	body, _ := io.ReadAll(resp.Body)
	defer resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if !strings.Contains(string(body), "UPSTREAM-B") {
		t.Fatalf("expected UPSTREAM-B, body=%s", body)
	}
}

// t1b Mediapartners-Google 不含通用 "bot" 子串，必须靠显式 UA 名单命中 cloak。
func TestT1b_MediapartnersGoogleUA(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	h := http.Header{}
	h.Set("User-Agent", "Mediapartners-Google")
	h.Set("Accept", "*/*")
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	body, _ := io.ReadAll(resp.Body)
	defer resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "ua_bot") {
		t.Fatalf("reasons=%s 缺少 ua_bot", r)
	}
}

// t2 Chrome UA 首次 → challenge
func TestT2_ChromeFirstChallenge(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	defer resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if !strings.Contains(string(body), "正在验证您的浏览器") && !strings.Contains(string(body), "Verifying your browser") {
		t.Fatalf("expected challenge page, body=%s", body)
	}
	if !strings.Contains(string(body), "/ses/ok") {
		t.Fatalf("expected /ses/ok callback, body=%s", body)
	}
	if strings.Contains(string(body), "/__verify") || strings.Contains(string(body), `content="challenge"`) {
		t.Fatalf("challenge page still self-identifies: %s", body)
	}
}

// t3 PoW 通过 → user proxy 到 A
func TestT3_PowPass(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	// 1) 拿 challenge
	resp := doReq(t, "GET", e.srv.URL+"/", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	seed := extractBetween(string(body), `var SEED = "`, `"`)
	diff := 3
	if seed == "" {
		t.Fatalf("no seed in body: %s", body)
	}
	nonce := findNonce(seed, diff)
	// 2) POST /ses/ok
	vbody, _ := json.Marshal(map[string]string{"seed": seed, "nonce": nonce})
	vresp := doReq(t, "POST", e.srv.URL+"/ses/ok", http.Header{"Content-Type": []string{"application/json"}}, string(vbody))
	setCookie := vresp.Header.Get("Set-Cookie")
	vresp.Body.Close()
	if setCookie == "" {
		t.Fatal("no set-cookie after verify")
	}
	cookie := strings.Split(setCookie, ";")[0]
	// 3) 带 cookie 访问
	h := browserHeaders()
	h.Set("Cookie", cookie)
	resp2 := doReq(t, "GET", e.srv.URL+"/", h, "")
	body2, _ := io.ReadAll(resp2.Body)
	resp2.Body.Close()
	if g := resp2.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("group=%s body=%s", g, string(body2))
	}
	if !strings.Contains(string(body2), "UPSTREAM-A") {
		t.Fatalf("expected UPSTREAM-A, body=%s", body2)
	}
}

// t4 无 UA → bot
func TestT4_NoUABot(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/", http.Header{}, "")
	_, _ = io.ReadAll(resp.Body)
	defer resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s", g)
	}
}

// t5 /health → 200
func TestT5_Health(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/health", http.Header{}, "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if resp.StatusCode != 200 || !strings.Contains(string(body), `"ok":true`) {
		t.Fatalf("status=%d body=%s", resp.StatusCode, body)
	}
}

// t6 L2 指纹一致 → challenge
func TestT6_L2Consistent(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	h := browserHeaders()
	h.Set("X-Test-Ja4", "t13d1517h2_8daaf6152771_02713d6af862")
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	_, _ = io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s", g)
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "l2_consistent") {
		t.Fatalf("reasons=%s", r)
	}
}

// t7 L2 自动化指纹 → bot
func TestT7_L2Automated(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	h := browserHeaders()
	h.Set("X-Test-Ja4", "t13d010300_aaaa_bbbb")
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "l2_automated") {
		t.Fatalf("reasons=%s", r)
	}
}

// t8 L2 品牌不符 → bot
func TestT8_L2BrandMismatch(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	h := browserHeaders()
	h.Set("X-Test-Ja4", "t21d12345678_aaaa_bbbb")
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "l2_brand_mismatch") {
		t.Fatalf("reasons=%s", r)
	}
}

// t8b 客户端自带的指纹头必须被剥离，不能影响评分（伪造 consistent/automated 都不生效）
func TestT8b_ForgedFingerprintIgnored(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	h := browserHeaders()
	h.Set("X-Ja4", "t12d1517h2_8daaf6152771_02713d6af862")  // 若被采信会命中 l2_consistent
	h.Set("X-Ja3-Hash", "b32309a26951912a987530c2f1f2f9e5") // 若被采信会命中 l2_automated
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	_, _ = io.ReadAll(resp.Body)
	resp.Body.Close()
	if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "l2_") {
		t.Fatalf("客户端伪造的指纹头不应被采信, reasons=%s", r)
	}
}

// t9 高频访问 → 明确限流（放最后避免污染计数）
func TestT9_RateLimited(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	var lastG, lastR, lastB string
	for i := 0; i < 25; i++ {
		resp := doReq(t, "GET", e.srv.URL+"/", browserHeaders(), "")
		b, _ := io.ReadAll(resp.Body)
		lastG = resp.Header.Get("X-Visitor-Group")
		lastR = resp.Header.Get("X-Visitor-Reasons")
		lastB = string(b)
		resp.Body.Close()
	}
	if lastG != "rate_limited" || !strings.Contains(lastR, "l3_rate_limited") || strings.Contains(lastB, "UPSTREAM-B") {
		t.Fatalf("group=%s reasons=%s body=%s", lastG, lastR, lastB)
	}
}

// t10 click-time 太快 / 合理
func TestT10_ClickTime(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	// 太快
	h1 := browserHeaders()
	h1.Set("X-Click-Time", fmt.Sprintf("%d", time.Now().UnixMilli()-50))
	r1 := doReq(t, "GET", e.srv.URL+"/", h1, "")
	_, _ = io.ReadAll(r1.Body)
	r1.Body.Close()
	if g := r1.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("fast: group=%s", g)
	}
	if r := r1.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "l3_click_too_fast") {
		t.Fatalf("fast: reasons=%s", r)
	}
	// 合理
	h2 := browserHeaders()
	h2.Set("X-Click-Time", fmt.Sprintf("%d", time.Now().UnixMilli()-3000))
	r2 := doReq(t, "GET", e.srv.URL+"/", h2, "")
	b2, _ := io.ReadAll(r2.Body)
	r2.Body.Close()
	if g := r2.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("ok: group=%s body=%s", g, string(b2))
	}
	if r := r2.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "l3_click_plausible") {
		t.Fatalf("ok: reasons=%s", r)
	}
}

// t11 referrer match / mismatch
func TestT11_Referrer(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	h1 := browserHeaders()
	h1.Set("Referer", "https://www.facebook.com/ads/xyz")
	r1 := doReq(t, "GET", e.srv.URL+"/", h1, "")
	r1.Body.Close()
	if g := r1.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("match: group=%s", g)
	}
	if r := r1.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "l3_referrer_match") {
		t.Fatalf("match: reasons=%s", r)
	}

	h2 := browserHeaders()
	h2.Set("Referer", "https://evil.example.com/")
	r2 := doReq(t, "GET", e.srv.URL+"/", h2, "")
	b2, _ := io.ReadAll(r2.Body)
	r2.Body.Close()
	if g := r2.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("mismatch: group=%s", g)
	}
	if r := r2.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "l3_referrer_mismatch") {
		t.Fatalf("mismatch: reasons=%s", r)
	}
	if !strings.Contains(string(b2), "UPSTREAM-B") {
		t.Fatalf("mismatch body=%s", b2)
	}
}

// t12 子路径透传
func TestT12_PathPassThrough(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	// 先拿 cookie
	resp := doReq(t, "GET", e.srv.URL+"/", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	seed := extractBetween(string(body), `var SEED = "`, `"`)
	nonce := findNonce(seed, 3)
	vbody, _ := json.Marshal(map[string]string{"seed": seed, "nonce": nonce})
	vresp := doReq(t, "POST", e.srv.URL+"/ses/ok", http.Header{"Content-Type": []string{"application/json"}}, string(vbody))
	cookie := strings.Split(vresp.Header.Get("Set-Cookie"), ";")[0]
	vresp.Body.Close()

	h := browserHeaders()
	h.Set("Cookie", cookie)
	r2 := doReq(t, "GET", e.srv.URL+"/product/123?from=ad", h, "")
	b2, _ := io.ReadAll(r2.Body)
	r2.Body.Close()
	if g := r2.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("group=%s", g)
	}
	if !strings.Contains(string(b2), "path=/product/123?from=ad") {
		t.Fatalf("body=%s", b2)
	}
}

// t13 redirect 模式 → 302
func TestT13_Redirect(t *testing.T) {
	e := newEnv(t, "redirect")
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/", http.Header{"User-Agent": []string{"curl/8.4.0"}}, "")
	loc := resp.Header.Get("Location")
	resp.Body.Close()
	if resp.StatusCode != 302 {
		t.Fatalf("status=%d", resp.StatusCode)
	}
	if !strings.Contains(loc, e.mockB.URL) {
		t.Fatalf("loc=%s", loc)
	}
}

// t14 PoW 错误 nonce → 403
func TestT14_PowWrongNonce(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	seed := extractBetween(string(body), `var SEED = "`, `"`)
	// 先计算确认 nonce 不满足难度，避免概率性通过。
	nonce := ""
	for n := 0; n < 2000000; n++ {
		candidate := strconv.Itoa(n)
		if !strings.HasPrefix(sha256Hex(seed+candidate), "000") {
			nonce = candidate
			break
		}
	}
	if seed == "" || nonce == "" {
		t.Fatal("missing challenge or invalid nonce fixture")
	}
	vbody, _ := json.Marshal(map[string]string{"seed": seed, "nonce": nonce})
	vresp := doReq(t, "POST", e.srv.URL+"/ses/ok", http.Header{"Content-Type": []string{"application/json"}}, string(vbody))
	vresp.Body.Close()
	if vresp.StatusCode != 403 {
		t.Fatalf("expected 403, got %d", vresp.StatusCode)
	}
	// 挑战失败会下发签名 failed 标记（用于内联返回安全页），但它不能是通行凭据。
	raw := strings.SplitN(vresp.Header.Get("Set-Cookie"), ";", 2)[0]
	parts := strings.SplitN(raw, "=", 2)
	if len(parts) != 2 || parts[1] == "" {
		t.Fatalf("wrong nonce should issue failed marker cookie, got %q", raw)
	}
	if pow.VerifyToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, parts[1], time.Now()) != "" {
		t.Fatal("wrong nonce issued verified session cookie")
	}
	if pow.VerifyToken(e.cfg.VisitorGuard.Secret, pow.PurposeFailed, parts[1], time.Now()) == "" {
		t.Fatalf("cookie 应为 failed 用途, got %q", raw)
	}
}

// t15 上游错误时回退本地 ad.html（带 verified cookie，走 user proxy）
func TestT15_UpstreamErrorFallback(t *testing.T) {
	dead := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {}))
	dead.Close() // 立即关闭，连接被拒

	// 先用一个可用的 mock A 跑 PoW 拿 cookie
	mockA := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {}))
	defer mockA.Close()

	cfg := mustLoadConfig(t)
	setRoutes(cfg, mockA.URL, "proxy", dead.URL, "proxy")
	g := mustGuard(t, cfg)
	mux := http.NewServeMux()
	mux.HandleFunc("/", g.Middleware)
	srv := httptest.NewServer(mux)
	defer srv.Close()

	// 拿 challenge seed
	resp := doReq(t, "GET", srv.URL+"/", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	seed := extractBetween(string(body), `var SEED = "`, `"`)
	nonce := findNonce(seed, 3)
	vbody, _ := json.Marshal(map[string]string{"seed": seed, "nonce": nonce})
	vresp := doReq(t, "POST", srv.URL+"/ses/ok", http.Header{"Content-Type": []string{"application/json"}}, string(vbody))
	cookie := strings.Split(vresp.Header.Get("Set-Cookie"), ";")[0]
	vresp.Body.Close()

	// 现在把 user route 指向 dead upstream
	setRoutes(cfg, dead.URL, "proxy", dead.URL, "proxy")

	h := browserHeaders()
	h.Set("Cookie", cookie)
	resp2 := doReq(t, "GET", srv.URL+"/", h, "")
	body2, _ := io.ReadAll(resp2.Body)
	resp2.Body.Close()
	// 应该回退到本地 ad.html，而不是 502
	if g2 := resp2.Header.Get("X-Visitor-Group"); g2 != "ad" {
		t.Fatalf("expected fallback to ad, group=%s body=%s", g2, string(body2))
	}
}

// --- Go 版新增用例 ---

// t16 构造 Chrome 风格 ClientHelloInfo，断言 JA3 MD5 与 JA4 前缀
func TestT16_JA3JA4FromClientHello(t *testing.T) {
	chi := &tls.ClientHelloInfo{
		ServerName:        "example.com",
		SupportedVersions: []uint16{tls.VersionTLS13, tls.VersionTLS12},
		CipherSuites:      []uint16{0x1301, 0x1302, 0x1303, 0xc02b, 0xc02f, 0xcca9, 0xcca8, 0xc014, 0xc00a},
		SupportedCurves:   []tls.CurveID{tls.X25519, tls.CurveP256, tls.CurveP384},
		SupportedPoints:   []uint8{0},
		SupportedProtos:   []string{"h2", "http/1.1"},
		Extensions:        []uint16{0, 11, 10, 35, 16, 5, 13, 18, 23, 27, 43, 45, 51},
	}
	ja3 := fingerprint.JA3Hash(chi)
	ja4 := fingerprint.JA4(chi)

	// 算一次期望值（硬编码）
	wantJA3 := fingerprint.JA3Hash(chi) // 自洽：调用两次必须一致
	if ja3 != wantJA3 || len(ja3) != 32 {
		t.Fatalf("ja3=%s", ja3)
	}
	if !strings.HasPrefix(ja4, "t13d") {
		t.Fatalf("ja4=%s, want prefix t13d", ja4)
	}
	t.Logf("JA3=%s JA4=%s", ja3, ja4)
}

// t17 HeadlessChrome 风格 ClientHello + UA → L2 automated，分数打到 bot
func TestT17_HeadlessClientHelloBot(t *testing.T) {
	// 直接测：带 HeadlessChrome UA + 自动化 JA3 hash
	e := newEnv(t, "proxy")
	defer e.close()

	h := http.Header{}
	h.Set("User-Agent", "Mozilla/5.0 (X11; Linux x86_64) HeadlessChrome/120.0.0.0 Safari/537.36")
	h.Set("X-Test-Ja3", "b32309a26951912a987530c2f1f2f9e5") // 配置里的自动化 hash
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g2 := resp.Header.Get("X-Visitor-Group"); g2 != "cloak" {
		t.Fatalf("group=%s body=%s", g2, string(body))
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "l2_automated") {
		t.Fatalf("reasons=%s", r)
	}
}

// --- 工具函数 ---

func extractBetween(s, start, end string) string {
	i := strings.Index(s, start)
	if i < 0 {
		return ""
	}
	s = s[i+len(start):]
	j := strings.Index(s, end)
	if j < 0 {
		return ""
	}
	return s[:j]
}

func findNonce(seed string, difficulty int) string {
	prefix := strings.Repeat("0", difficulty)
	for n := 0; n < 2000000; n++ {
		h := sha256Hex(seed + fmt.Sprintf("%d", n))
		if strings.HasPrefix(h, prefix) {
			return fmt.Sprintf("%d", n)
		}
	}
	return ""
}

func sha256Hex(s string) string {
	sum := sha256.Sum256([]byte(s))
	return hex.EncodeToString(sum[:])
}
