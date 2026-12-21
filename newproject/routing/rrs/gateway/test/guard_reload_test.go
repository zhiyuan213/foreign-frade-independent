package test

import (
	"io"
	"net/http"
	"testing"
)

// TestGuardReloadSwitchesRoutes 验证 Apply 热切换后新路由立即生效：
// 同一个 Guard 先下发旧 bot 路由，再下发新 bot 路由，均用 redirect 以便检查 Location。
func TestGuardReloadSwitchesRoutes(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	curl := http.Header{"User-Agent": []string{"curl/8.4.0"}, "Accept": []string{"*/*"}}

	setRoutes(e.cfg, e.mockA.URL+"/", "redirect", "http://old.example/", "redirect")
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply old config: %v", err)
	}
	resp := doReq(t, "GET", e.srv.URL+"/", curl, "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if loc := resp.Header.Get("Location"); loc != "http://old.example/" {
		t.Fatalf("after first apply loc=%q body=%s", loc, body)
	}

	setRoutes(e.cfg, e.mockA.URL+"/", "redirect", "http://new.example/", "redirect")
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply new config: %v", err)
	}
	resp2 := doReq(t, "GET", e.srv.URL+"/", curl, "")
	body2, _ := io.ReadAll(resp2.Body)
	resp2.Body.Close()
	if loc := resp2.Header.Get("Location"); loc != "http://new.example/" {
		t.Fatalf("after second apply loc=%q body=%s", loc, body2)
	}
}

// TestGuardReloadKeepsFailedOldConfig 验证无效配置不会替换旧配置。
func TestGuardReloadKeepsFailedOldConfig(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()

	// 先应用一个有效配置（bot=redirect 到 old）。
	setRoutes(e.cfg, e.mockA.URL+"/", "redirect", "http://old.example/", "redirect")
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply valid config: %v", err)
	}
	// 应用一个非法配置：可信代理 CIDR 非法会让 collector.NewPolicy 失败。
	bad := *e.cfg
	bad.Server.TrustedProxies = []string{"not-a-cidr"}
	if err := e.guard.Apply(&bad); err == nil {
		t.Fatal("expected Apply to reject invalid config")
	}
	curl := http.Header{"User-Agent": []string{"curl/8.4.0"}, "Accept": []string{"*/*"}}
	resp := doReq(t, "GET", e.srv.URL+"/", curl, "")
	_, _ = io.ReadAll(resp.Body)
	resp.Body.Close()
	if loc := resp.Header.Get("Location"); loc != "http://old.example/" {
		t.Fatalf("old config should remain, loc=%q", loc)
	}
}
