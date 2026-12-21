package guard

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"rrs/internal/config"
)

func TestPanicRecoversToCloakNotAd(t *testing.T) {
	cfg, err := config.Load("../../testdata/config.test.json")
	if err != nil {
		t.Fatalf("load config: %v", err)
	}
	cfg.VisitorGuard.Network.Enabled = false
	off := false
	cfg.VisitorGuard.Sticky.Enabled = &off
	on := true
	cfg.VisitorGuard.ExposeVisitorHeaders = &on
	cfg.VisitorGuard.RoutesRaw = map[string]json.RawMessage{
		"user": json.RawMessage(`{"target":"","mode":"local"}`),
		"bot":  json.RawMessage(`{"target":"","mode":"local"}`),
	}

	g, err := New(cfg)
	if g != nil {
		g.UpstreamTransport = http.DefaultTransport
	}
	if err != nil {
		t.Fatalf("new guard: %v", err)
	}
	g.testPanic = true

	srv := httptest.NewServer(http.HandlerFunc(g.Middleware))
	defer srv.Close()

	req, err := http.NewRequest(http.MethodGet, srv.URL+"/", nil)
	if err != nil {
		t.Fatalf("request: %v", err)
	}
	req.Header.Set("User-Agent", "Mozilla/5.0")
	req.Header.Set("Accept", "text/html")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("do: %v", err)
	}
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()

	if got := resp.Header.Get("X-Visitor-Group"); got != "cloak" {
		t.Fatalf("panic recover group=%s want cloak body=%s", got, string(body))
	}
	// 回退应为本地 cloak 文案，不得 fail-open 到 ad 分组。
	if got := resp.Header.Get("X-Visitor-Group"); got == "ad" {
		t.Fatalf("panic must not fail-open to A/ad, group=%s body=%s", got, string(body))
	}
	if strings.Contains(string(body), "Something went wrong") && !strings.Contains(string(body), "Page unavailable") {
		t.Fatalf("panic recover should use cloak fallback, body=%s", string(body))
	}
	if strings.Contains(string(body), "Cloak") || strings.Contains(string(body), "广告") {
		t.Fatalf("fallback must not self-identify cloak/ad, body=%s", string(body))
	}
}
