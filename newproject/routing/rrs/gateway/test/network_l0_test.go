package test

import (
	"compress/gzip"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"rrs/internal/config"
	"strings"
	"testing"
	"time"

	"rrs/internal/network"
	"rrs/internal/pow"
)

// TestL0NetworkRouting 经 XFF 和固定样本验证 L0 分流：
// facebook / google / tor / blacklist / datacenter 命中后走 cloak(b)；普通公网走 challenge 不误伤。
func TestL0NetworkRouting(t *testing.T) {
	e := newEnv(t, "proxy", useL0Fixture(t))
	defer e.close()

	cases := []struct {
		name      string
		ip        string
		wantGroup string
		wantTag   string
	}{
		{"facebook_crawler", "31.13.25.1", "cloak", "l0_facebook"},
		{"google_adsbot", "66.249.87.1", "cloak", "l0_google"},
		{"tor_exit", "2.26.97.42", "cloak", "l0_tor"},
		{"blacklisted", "1.10.16.1", "cloak", "l0_blacklist"},
		{"aws_datacenter", "3.4.12.4", "cloak", "l0_datacenter"},
		{"vpn_proxy", "2.26.157.1", "cloak", "l0_vpn"},
		// 观察期：tiktok 名单只打标（权重 0），不改变分流。
		{"tiktok_asn_observation", "45.45.45.1", "challenge", "l0_tiktok"},
		{"google_dns_is_hosting", "8.8.8.8", "cloak", "l0_datacenter"},
		// 固定样本中未列入名单的公网地址
		{"residential_au_not_penalized", "101.160.0.1", "challenge", ""},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			req, err := http.NewRequest(http.MethodGet, e.srv.URL+"/", nil)
			if err != nil {
				t.Fatal(err)
			}
			req.Header = browserHeaders()
			req.Header.Set("X-Forwarded-For", tc.ip)
			resp, err := http.DefaultClient.Do(req)
			if err != nil {
				t.Fatal(err)
			}
			_, _ = io.Copy(io.Discard, resp.Body)
			resp.Body.Close()

			group := resp.Header.Get("X-Visitor-Group")
			reasons := resp.Header.Get("X-Visitor-Reasons")
			if group != tc.wantGroup {
				t.Fatalf("IP %s group=%s want=%s reasons=%s", tc.ip, group, tc.wantGroup, reasons)
			}
			if tc.wantTag != "" && !strings.Contains(reasons, tc.wantTag) {
				t.Fatalf("IP %s reasons=%q 缺少 %s", tc.ip, reasons, tc.wantTag)
			}
			if tc.wantTag == "" && strings.Contains(reasons, "l0_") {
				t.Fatalf("普通公网 IP %s 被 L0 误伤: %s", tc.ip, reasons)
			}
		})
	}
}

// TestL0HardBlockBeatsVerifiedCookie 命中 facebook 黑名单即使携带合法已验证 cookie 也必须走 cloak。
func TestL0HardBlockBeatsVerifiedCookie(t *testing.T) {
	e := newEnv(t, "proxy", useL0Fixture(t))
	defer e.close()

	token, err := pow.SignToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified,
		"abcdef0123456789", e.cfg.VisitorGuard.TTLSec, time.Now())
	if err != nil {
		t.Fatal(err)
	}

	r := httptest.NewRequest(http.MethodGet, "http://gateway.example/", nil)
	r.RemoteAddr = "127.0.0.1:5555"
	r.Header = browserHeaders()
	r.Header.Set("X-Forwarded-For", "31.13.25.1")
	r.Header.Set("Cookie", e.cfg.VisitorGuard.CookieName+"="+token)
	w := httptest.NewRecorder()
	e.guard.Middleware(w, r)

	if got := w.Header().Get("X-Visitor-Group"); got != "cloak" {
		t.Fatalf("hardBlock 应覆盖已验证 cookie 走 cloak, got=%s reasons=%s",
			got, w.Header().Get("X-Visitor-Reasons"))
	}
	if !strings.Contains(w.Header().Get("X-Visitor-Reasons"), "l0_facebook") {
		t.Fatalf("reasons=%s 缺少 l0_facebook", w.Header().Get("X-Visitor-Reasons"))
	}
}

// TestL0GeoAndBogon 直接验证网络层 GeoIP、内网跳过与命中。
func TestL0GeoAndBogon(t *testing.T) {
	l, err := network.New(network.Config{
		Enabled: true,
		DataDir: l0Fixture(t),
		Lists: map[string]network.ListConfig{
			"facebook":   {Enabled: true, File: "facebook.cidr", Action: "block"},
			"google":     {Enabled: true, File: "google.cidr", Action: "block"},
			"datacenter": {Enabled: true, File: "datacenter.cidr", Action: "penalty"},
			"vpn":        {Enabled: true, File: "vpn.cidr", Action: "penalty"},
			"blacklist":  {Enabled: true, File: "blacklist.cidr", Action: "block"},
			"tor":        {Enabled: true, File: "tor.cidr", Action: "block"},
		},
		Geo: network.GeoConfig{Enabled: true, File: "geo-country.csv.gz"},
	})
	if err != nil {
		t.Fatalf("加载 L0: %v", err)
	}
	t.Logf("L0 合并区间统计: %v", l.Stats())
	if r := l.Classify("3.4.12.4"); r.Country != "AU" {
		t.Errorf("3.4.12.4 country=%s want AU", r.Country)
	}
	if r := l.Classify("127.0.0.1"); !r.Internal || len(r.Tags) != 0 {
		t.Errorf("回环应判 internal 且无标签, got %+v", r)
	}
	if r := l.Classify("31.13.25.1"); !r.HardBlock || !containsTag(r.Tags, "facebook") {
		t.Errorf("facebook 应命中并 hardBlock, got %+v", r)
	}
	if r := l.Classify("66.249.87.1"); !r.HardBlock || !containsTag(r.Tags, "google") {
		t.Errorf("google 应命中并 hardBlock, got %+v", r)
	}
	if r := l.Classify("2.26.157.1"); !containsTag(r.Tags, "vpn") {
		t.Errorf("2.26.157.1 应命中 vpn, got %+v", r)
	}
}

func containsTag(tags []string, want string) bool {
	for _, x := range tags {
		if x == want {
			return true
		}
	}
	return false
}

// l0Fixture 用公开格式的小样本验证逻辑，不声明这些地址的实时归属。
func l0Fixture(t *testing.T) string {
	t.Helper()
	dir := t.TempDir()
	for name, body := range map[string]string{
		"facebook": "31.13.25.0/24\n", "google": "66.249.87.0/27\n",
		"tor":       "2.26.97.42/32\n",
		"blacklist": "1.10.16.0/24\n", "datacenter": "3.4.12.0/24\n8.8.8.0/24\n",
		"vpn": "2.26.157.0/24\n", "tiktok": "45.45.45.0/24\n",
	} {
		if err := os.WriteFile(filepath.Join(dir, name+".cidr"), []byte(body), 0600); err != nil {
			t.Fatal(err)
		}
	}
	f, err := os.Create(filepath.Join(dir, "geo-country.csv.gz"))
	if err != nil {
		t.Fatal(err)
	}
	z := gzip.NewWriter(f)
	if _, err = z.Write([]byte("1.1.1.0,1.1.1.255,CN\n3.4.12.0,3.4.12.255,AU\n101.160.0.0,101.160.0.255,AU\n")); err != nil {
		t.Fatal(err)
	}
	if err = z.Close(); err != nil {
		t.Fatal(err)
	}
	if err = f.Close(); err != nil {
		t.Fatal(err)
	}
	return dir
}

func useL0Fixture(t *testing.T) func(*config.Config) {
	dir := l0Fixture(t)
	return func(c *config.Config) { c.VisitorGuard.Network.Enabled = true; c.VisitorGuard.Network.DataDir = dir }
}

func TestL0HardBlockCookieStates(t *testing.T) {
	for _, state := range []string{"missing", "valid", "expired", "forged"} {
		for _, page := range []bool{true, false} {
			t.Run(state+map[bool]string{true: "/page", false: "/asset"}[page], func(t *testing.T) {
				c := mustLoadConfig(t)
				useL0Fixture(t)(c)
				c.VisitorGuard.RoutesRaw = nil
				g := mustGuard(t, c)
				token := ""
				if state == "valid" || state == "expired" {
					at := time.Now()
					if state == "expired" {
						at = at.Add(-time.Hour)
					}
					var err error
					token, err = pow.SignToken(c.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, at)
					if err != nil {
						t.Fatal(err)
					}
				} else if state == "forged" {
					token = "forged"
				}
				r := httptest.NewRequest("GET", "http://gateway.example/", nil)
				r.RemoteAddr = "127.0.0.1:5555"
				r.Header = browserHeaders()
				if !page {
					r.Header.Set("Sec-Fetch-Dest", "script")
					r.Header.Set("Sec-Fetch-Mode", "no-cors")
				}
				r.Header.Set("X-Forwarded-For", "31.13.25.1")
				r.Header.Set("Cookie", c.VisitorGuard.CookieName+"="+token)
				w := httptest.NewRecorder()
				g.Middleware(w, r)
				if got := w.Header().Get("X-Visitor-Group"); got != "cloak" {
					t.Fatalf("hard block group=%q status=%d", got, w.Code)
				}
			})
		}
	}
}

func TestL0GeoDenyHardBlockBeatsVerified(t *testing.T) {
	c := mustLoadConfig(t)
	useL0Fixture(t)(c)
	c.VisitorGuard.RoutesRaw = nil
	c.VisitorGuard.Network.Geo.DenyCountries = []string{"AU"}
	token, err := pow.SignToken(c.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	g := mustGuard(t, c)
	r := httptest.NewRequest("GET", "http://gateway.example/", nil)
	r.RemoteAddr = "127.0.0.1:5555"
	r.Header = browserHeaders()
	r.Header.Set("X-Forwarded-For", "101.160.0.1")
	r.Header.Set("Cookie", c.VisitorGuard.CookieName+"="+token)
	w := httptest.NewRecorder()
	g.Middleware(w, r)
	if w.Header().Get("X-Visitor-Group") != "cloak" || !strings.Contains(w.Header().Get("X-Visitor-Reasons"), "l0_geo_denied") || !strings.Contains(w.Header().Get("X-Visitor-Reasons"), "l0_hard_block") {
		t.Fatalf("geo deny must be a hard block before verified-cookie override: %v", w.Header())
	}
}

func TestL0Snapshot(t *testing.T) {
	if os.Getenv("RRS_TEST_L0_SNAPSHOT") != "1" {
		t.Skip("设置 RRS_TEST_L0_SNAPSHOT=1 验证真实数据快照")
	}
	c := mustLoadConfig(t)
	c.VisitorGuard.Network.Enabled = true
	mustGuard(t, c)
	l, err := network.New(network.Config{Enabled: true, DataDir: "../data/l0", Geo: network.GeoConfig{Enabled: true, File: "geo-country.csv.gz"}})
	if err != nil {
		t.Fatal(err)
	}
	if l.Stats()["geo"] == 0 {
		t.Fatal("真实 GeoIP 快照未成功加载")
	}
}

func TestL0HardBlockKeepsRateLimitPriority(t *testing.T) {
	c := mustLoadConfig(t)
	useL0Fixture(t)(c)
	c.VisitorGuard.RoutesRaw = nil
	c.VisitorGuard.Behavior.RateLimit.Enabled = true
	c.VisitorGuard.Behavior.RateLimit.MaxRequests = 1
	g := mustGuard(t, c)
	for i, want := range []string{"cloak", "rate_limited"} {
		r := httptest.NewRequest("GET", "http://gateway.example/", nil)
		r.RemoteAddr = "127.0.0.1:5555"
		r.Header = browserHeaders()
		r.Header.Set("X-Forwarded-For", "31.13.25.1")
		w := httptest.NewRecorder()
		g.Middleware(w, r)
		if got := w.Header().Get("X-Visitor-Group"); got != want {
			t.Fatalf("request %d group=%s want=%s", i, got, want)
		}
	}
}

func TestGeoCNBlockBeatsVerifiedAndPaymentExemption(t *testing.T) {
	e := newEnv(t, "proxy", useL0Fixture(t), func(c *config.Config) {
		if err := json.Unmarshal([]byte(`{"enabled":true,"file":"geo-country.csv.gz","action":"block","denyCountries":["CN"]}`), &c.VisitorGuard.Network.Geo); err != nil {
			t.Fatal(err)
		}
	})
	defer e.close()
	token, err := pow.SignToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	for _, path := range []string{"/", "/?ozpb_pay=" + strings.Repeat("a", 64), "/checkout/order-received/123", "/ses/ok"} {
		r := httptest.NewRequest("GET", "http://gateway.example"+path, nil)
		r.RemoteAddr = "127.0.0.1:5555"
		r.Header = browserHeaders()
		r.Header.Set("X-Forwarded-For", "1.1.1.1")
		r.Header.Set("Cookie", e.cfg.VisitorGuard.CookieName+"="+token)
		w := httptest.NewRecorder()
		e.guard.Middleware(w, r)
		if got := w.Header().Get("X-Visitor-Group"); got != "cloak" {
			t.Errorf("path=%s group=%s reasons=%s", path, got, w.Header().Get("X-Visitor-Reasons"))
		}
	}
}
