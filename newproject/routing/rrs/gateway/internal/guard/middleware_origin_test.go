package guard

import (
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"rrs/internal/config"
)

// TestHTMLRewriteUsesTrustedProto 校验重写 origin 的协议来自可信代理策略，
// 而不是客户端可直接伪造的原始 X-Forwarded-Proto 头。
func TestHTMLRewriteUsesTrustedProto(t *testing.T) {
	upstream := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		_, _ = io.WriteString(w, `<a href="https://upstream.example/page">x</a>`)
	}))
	defer upstream.Close()
	upstreamURL := upstream.URL

	cfg := &config.Config{
		Server: config.ServerConfig{Port: 8081, Mode: "http", Host: "127.0.0.1"},
		VisitorGuard: config.VGConfig{
			CookieName:    "_ses",
			TTLSec:        600,
			Secret:        "test-secret",
			Thresholds:    config.Thresholds{Bot: 0, Trusted: 30},
			PowDifficulty: 3,
			PowTTLSec:     120,
			UABot:         []string{"curl"},
			Signals:       map[string]int{},
			HTMLRewrite:   config.HTMLRewriteConfig{Enabled: true},
			RoutesRaw: map[string]json.RawMessage{
				"bot": json.RawMessage(fmt.Sprintf(`{"target":%q,"mode":"proxy"}`, upstreamURL)),
			},
		},
	}
	cfg.VisitorGuard.Behavior.Referrer.SiteDomains = []string{"upstream.example"}
	g, err := New(cfg)
	if err != nil {
		t.Fatalf("new guard: %v", err)
	}
	g.UpstreamTransport = http.DefaultTransport

	req := httptest.NewRequest(http.MethodGet, "http://entry.example/some", nil)
	req.Header.Set("User-Agent", "curl/8.0")
	// 客户端伪造 https，但 TCP 对端不可信，collector 应判定为 http。
	req.Header.Set("X-Forwarded-Proto", "https")
	w := httptest.NewRecorder()
	g.Middleware(w, req)

	body := w.Body.String()
	if !strings.Contains(body, `http://entry.example/page`) {
		t.Fatalf("rewrite origin 应使用可信协议 http，实际 body=%s", body)
	}
	if strings.Contains(body, `https://entry.example/page`) {
		t.Fatalf("不应采信未受信请求的 X-Forwarded-Proto: %s", body)
	}
}
