package guard

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"rrs/internal/config"
)

const testEdgeFingerprintSecret = "edge-fingerprint-secret-0123456789"

func newEdgeGuard(t *testing.T, routes map[string]json.RawMessage) *Guard {
	t.Helper()
	cfg := &config.Config{
		Server: config.ServerConfig{
			Port:                  8081,
			Mode:                  "http",
			Host:                  "127.0.0.1",
			EdgeFingerprintSecret: testEdgeFingerprintSecret,
		},
		VisitorGuard: config.VGConfig{
			CookieName:    "_ses",
			TTLSec:        600,
			Secret:        "test-secret",
			Thresholds:    config.Thresholds{Bot: 0, Trusted: 30},
			PowDifficulty: 3,
			PowTTLSec:     120,
			UATrusted:     []string{"Mozilla/5.0"},
			UABot:         []string{"curl"},
			Signals:       map[string]int{},
			RoutesRaw:     routes,
		},
	}
	expose := true
	cfg.VisitorGuard.ExposeVisitorHeaders = &expose
	g, err := New(cfg)
	if err != nil {
		t.Fatalf("new guard: %v", err)
	}
	return g
}

// TestEdgeFingerprintRequiresToken 校验 http 模式下只有携带共享密钥的边缘
// 才能让 JA3/JA4 进入评分；客户端自带的指纹头仍会被剥离。
func TestEdgeFingerprintRequiresToken(t *testing.T) {
	g := newEdgeGuard(t, nil)
	cases := []struct {
		name  string
		token string
		want  bool
	}{
		{"trusted-edge", testEdgeFingerprintSecret, true},
		{"missing-token", "", false},
		{"wrong-token", "wrong-secret-value", false},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			req := httptest.NewRequest(http.MethodGet, "http://entry.example/", nil)
			req.Header.Set("User-Agent", "curl/8.0")
			req.Header.Set("X-Ja4", "t13d1516h2_8daaf6152771")
			if tc.token != "" {
				req.Header.Set("X-Rrs-Edge-Token", tc.token)
			}
			w := httptest.NewRecorder()
			g.Middleware(w, req)

			reasons := w.Header().Get("X-Visitor-Reasons")
			if got := strings.Contains(reasons, "l2_present"); got != tc.want {
				t.Fatalf("token=%q reasons=%q, l2_present=%v want %v", tc.token, reasons, got, tc.want)
			}
		})
	}
}

// TestEdgeFingerprintTokenNotForwarded 校验共享密钥不会随请求泄露给上游，
// 同时受信任的指纹头仍可按 tls 模式既有行为传给上游。
func TestEdgeFingerprintTokenNotForwarded(t *testing.T) {
	var upstreamHeaders http.Header
	upstream := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		upstreamHeaders = r.Header.Clone()
		w.WriteHeader(http.StatusOK)
	}))
	defer upstream.Close()

	g := newEdgeGuard(t, map[string]json.RawMessage{
		"bot": json.RawMessage(`{"target":"` + upstream.URL + `/","mode":"proxy"}`),
	})
	// 测试上游在本机，需绕过生产用的公网-only transport。
	g.UpstreamTransport = http.DefaultTransport

	req := httptest.NewRequest(http.MethodGet, "http://entry.example/", nil)
	req.Header.Set("User-Agent", "curl/8.0")
	req.Header.Set("X-Ja4", "t13d1516h2_8daaf6152771")
	req.Header.Set("X-Rrs-Edge-Token", testEdgeFingerprintSecret)
	w := httptest.NewRecorder()
	g.Middleware(w, req)

	if w.Code != http.StatusOK {
		t.Fatalf("proxy status=%d body=%s", w.Code, w.Body.String())
	}
	if upstreamHeaders.Get("X-Rrs-Edge-Token") != "" {
		t.Fatal("边缘共享密钥被转发到了上游")
	}
	if upstreamHeaders.Get("X-Ja4") == "" {
		t.Fatal("受信任的指纹头应传给上游")
	}
}
