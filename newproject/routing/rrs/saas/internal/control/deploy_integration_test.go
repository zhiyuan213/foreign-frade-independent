package control

import (
	"context"
	"encoding/json"
	"fmt"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync"
	"testing"
	"time"
)

// TestEnableDeploy 覆盖「启用配置」（选定版本）与「下发配置」（推送到网关并记录回执）。
func TestEnableDeploy(t *testing.T) {
	dsn := os.Getenv("TEST_DATABASE_URL")
	if dsn == "" {
		t.Skip("TEST_DATABASE_URL required")
	}
	if !strings.Contains(dsn, "/rrs_saas_test?") {
		t.Fatal("integration requires dedicated rrs_saas_test database")
	}
	ctx := context.Background()
	links := map[string]string{}
	var mu sync.Mutex
	var lastPush map[string]any
	fakeGW := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer site-push-secret-1234" {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		if r.URL.Path == "/admin/config/status" && r.Method == http.MethodGet {
			mu.Lock()
			v := 0
			if lastPush != nil {
				if fv, ok := lastPush["version"].(float64); ok {
					v = int(fv)
				}
			}
			mu.Unlock()
			_, _ = w.Write([]byte(fmt.Sprintf(`{"ok":true,"version":%d,"applied_at":"2026-10-24T00:00:00Z"}`, v)))
			return
		}
		var v map[string]any
		_ = json.NewDecoder(r.Body).Decode(&v)
		mu.Lock()
		lastPush = v
		mu.Unlock()
		_, _ = w.Write([]byte(`{"ok":true,"applied_at":"2026-10-24T00:00:00Z"}`))
	}))
	defer fakeGW.Close()
	failingGW := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusInternalServerError)
		_, _ = w.Write([]byte(`{"ok":false,"error":"boom"}`))
	}))
	defer failingGW.Close()
	// 网关 2xx 但版本不一致（例如中间被别处覆盖）→ 确认应记 failed
	mismatchGW := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer site-push-secret-1234" {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		_, _ = w.Write([]byte(`{"ok":true,"version":999,"applied_at":"2026-10-24T00:00:00Z"}`))
	}))
	defer mismatchGW.Close()
	// 只接受站点专属令牌的网关：全局 GATEWAY_PUSH_TOKEN 应被拒绝（隔离生效）
	tokenGW := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer site-secret-aaaa" {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		if r.URL.Path == "/admin/config/status" && r.Method == http.MethodGet {
			_, _ = w.Write([]byte(`{"ok":true,"version":1,"applied_at":"2026-10-24T00:00:00Z"}`))
			return
		}
		_, _ = w.Write([]byte(`{"ok":true,"applied_at":"2026-10-24T00:00:00Z"}`))
	}))
	defer tokenGW.Close()

	app, err := New(ctx, Config{DatabaseURL: dsn, BaseURL: "http://localhost:8090", AdminEmail: "admin@example.com", AdminPassword: "test-password-long", SendMail: func(email, link string) error { links[email] = link; return nil }})
	if err != nil {
		t.Fatal(err)
	}
	defer app.Close()
	// Public fixture URLs pass production validation; only this test transport
	// maps the four known gateway destinations to local test servers.
	tr := http.DefaultTransport.(*http.Transport).Clone()
	tr.Proxy = nil
	destinations := map[string]string{}
	for _, server := range []*httptest.Server{fakeGW, failingGW, mismatchGW, tokenGW} {
		local := strings.TrimPrefix(server.URL, "http://")
		destinations[strings.Replace(local, "127.0.0.1", "1.1.1.1", 1)] = local
	}
	tr.DialContext = func(ctx context.Context, network, address string) (net.Conn, error) {
		local, ok := destinations[address]
		if !ok {
			return nil, fmt.Errorf("unexpected test gateway %s", address)
		}
		return (&net.Dialer{}).DialContext(ctx, network, local)
	}
	defer tr.CloseIdleConnections()
	app.gatewayTransport = tr
	gatewayURL := func(server *httptest.Server) string { return strings.Replace(server.URL, "127.0.0.1", "1.1.1.1", 1) }
	_, err = app.db.Exec(ctx, "TRUNCATE audit_logs,site_deployments,config_versions,sites,applications,email_tokens,sessions,users,tenants CASCADE")
	if err != nil {
		t.Fatal(err)
	}
	if err = app.ensureAdmin(ctx); err != nil {
		t.Fatal(err)
	}
	req := func(method, path, body, cookie string) (int, map[string]any, string) {
		r := httptest.NewRequest(method, path, strings.NewReader(body))
		r.Header.Set("Origin", "http://localhost:8090")
		r.Header.Set("Cookie", cookie)
		w := httptest.NewRecorder()
		app.Handler().ServeHTTP(w, r)
		var v map[string]any
		json.Unmarshal(w.Body.Bytes(), &v)
		return w.Code, v, w.Header().Get("Set-Cookie")
	}
	check := func(want int, method, path, body, cookie string) map[string]any {
		t.Helper()
		code, v, _ := req(method, path, body, cookie)
		if code != want {
			t.Fatalf("%s %s: want %d got %d %v", method, path, want, code, v)
		}
		return v
	}
	check(201, "POST", "/api/auth/register", `{"email":"owner@example.com","password":"test-password-long"}`, "")
	_, _, owner := req("POST", "/api/auth/login", `{"email":"owner@example.com","password":"test-password-long"}`, "")
	vtoken := strings.Split(links["owner@example.com"], "?verify=")[1]
	check(200, "POST", "/api/auth/verify", fmt.Sprintf(`{"token":%q}`, vtoken), "")
	check(200, "POST", "/api/application", `{"purpose":"protection","domains":["example.com"]}`, owner)
	_, _, admin := req("POST", "/api/auth/login", `{"email":"admin@example.com","password":"test-password-long"}`, "")
	tid := check(200, "GET", "/api/auth/me", "", owner)["tenant"].(map[string]any)["id"].(string)
	check(200, "POST", "/api/admin/tenants/"+tid+"/approve", fmt.Sprintf(`{"site_limit":7,"request_limit":100000,"expires_at":%q,"reason":"test"}`, time.Now().Add(time.Hour).Format(time.RFC3339)), admin)

	base := `{"name":"demo","domain":"example.com","primary_url":"https://1.1.1.1","bot_url":"https://8.8.8.8","primary_mode":"proxy","bot_mode":"proxy","preset":"standard","config":{"bot_threshold":0,"suspicious_threshold":30,"pow_enabled":true,"pow_difficulty":3,"pow_ttl_seconds":120,"rate_limit":20},"gateway_token":"site-push-secret-1234","gateway_url":%q}`
	created := check(201, "POST", "/api/sites", fmt.Sprintf(base, gatewayURL(fakeGW)), owner)
	id := created["id"].(string)

	// 未启用时下发 → 400
	check(400, "POST", "/api/sites/"+id+"/deploy", "", owner)
	// 启用不存在的版本 → 400
	check(400, "POST", "/api/sites/"+id+"/enable", `{"version":99}`, owner)
	// 启用 v1
	on := check(200, "POST", "/api/sites/"+id+"/enable", `{"version":1}`, owner)
	if on["enabled_version"] != float64(1) || on["enabled"] != true {
		t.Fatalf("enable result=%v", on)
	}
	// 重复启用同一版本 → 幂等成功
	check(200, "POST", "/api/sites/"+id+"/enable", `{"version":1}`, owner)
	// 修改配置生成 v2（保留 v1 为已启用版本）
	updated := strings.TrimSuffix(fmt.Sprintf(base, gatewayURL(fakeGW)), "}") + `,"version":1}`
	check(200, "PUT", "/api/sites/"+id, updated, owner)
	if got := check(200, "GET", "/api/sites/"+id, "", owner); got["enabled_version"] != float64(1) {
		t.Fatalf("enabled_version should stay 1 after edit, got=%v", got["enabled_version"])
	}
	// 下发已启用的 v1 → 网关收到匹配载荷，回执 delivered
	dep := check(200, "POST", "/api/sites/"+id+"/deploy", "", owner)
	if dep["status"] != "delivered" {
		t.Fatalf("deploy status=%v", dep)
	}
	mu.Lock()
	push := lastPush
	mu.Unlock()
	if push == nil || push["version"] != float64(1) || push["bot_threshold"] != float64(0) || push["user_target"] != "https://1.1.1.1" || push["user_mode"] != "proxy" || push["rate_limit"] != float64(20) {
		t.Fatalf("gateway payload=%v", push)
	}
	// 下发历史
	hist := check(200, "GET", "/api/sites/"+id+"/deployments", "", owner)["items"].([]any)
	if len(hist) != 1 || hist[0].(map[string]any)["status"] != "delivered" {
		t.Fatalf("deployments=%v", hist)
	}

	// 指向失败网关的站点 → 记录 failed 回执
	created2 := check(201, "POST", "/api/sites", fmt.Sprintf(strings.ReplaceAll(base, "example.com", "failing.example.com"), gatewayURL(failingGW)), owner)
	id2 := created2["id"].(string)
	check(200, "POST", "/api/sites/"+id2+"/enable", `{"version":1}`, owner)
	dep2 := check(200, "POST", "/api/sites/"+id2+"/deploy", "", owner)
	if dep2["status"] != "failed" {
		t.Fatalf("failing deploy status=%v", dep2)
	}
	hist2 := check(200, "GET", "/api/sites/"+id2+"/deployments", "", owner)["items"].([]any)
	if len(hist2) != 1 || hist2[0].(map[string]any)["status"] != "failed" {
		t.Fatalf("failing deployments=%v", hist2)
	}

	// —— 配置回滚 ——
	// 站点已启用并下发 v1；修改配置生成 v2 后启用并下发 v2（此时 enabled_version=2）
	check(200, "POST", "/api/sites/"+id+"/enable", `{"version":2}`, owner)
	dep2v := check(200, "POST", "/api/sites/"+id+"/deploy", "", owner)
	if dep2v["status"] != "delivered" || dep2v["version"] != float64(2) {
		t.Fatalf("deploy v2=%v", dep2v)
	}
	// 只启用过一个版本的站点 → 无可回滚旧版本
	created3 := check(201, "POST", "/api/sites", fmt.Sprintf(strings.ReplaceAll(base, "example.com", "rollback0.example.com"), gatewayURL(fakeGW)), owner)
	id3 := created3["id"].(string)
	check(200, "POST", "/api/sites/"+id3+"/enable", `{"version":1}`, owner)
	check(400, "POST", "/api/sites/"+id3+"/rollback", "", owner)
	// 回滚目标不严格早于当前已启用版本 → 400
	check(400, "POST", "/api/sites/"+id+"/rollback", `{"version":2}`, owner)
	// 回滚到不存在的版本 → 400
	check(400, "POST", "/api/sites/"+id+"/rollback", `{"version":99}`, owner)
	// 默认回滚到上一个版本 v1 → delivered，enabled_version 切回 1，网关收到旧快照
	rb := check(200, "POST", "/api/sites/"+id+"/rollback", "", owner)
	if rb["from_version"] != float64(2) || rb["to_version"] != float64(1) || rb["status"] != "delivered" {
		t.Fatalf("rollback result=%v", rb)
	}
	if got := check(200, "GET", "/api/sites/"+id, "", owner); got["enabled_version"] != float64(1) {
		t.Fatalf("enabled_version after rollback=%v", got["enabled_version"])
	}
	mu.Lock()
	rbPush := lastPush
	mu.Unlock()
	if rbPush == nil || rbPush["version"] != float64(1) || rbPush["user_target"] != "https://1.1.1.1" {
		t.Fatalf("rollback gateway payload=%v", rbPush)
	}
	// 回滚历史：最新回执为 v1 delivered；审计含 site.rollback
	hist3 := check(200, "GET", "/api/sites/"+id+"/deployments", "", owner)["items"].([]any)
	if len(hist3) != 3 || hist3[0].(map[string]any)["version"] != float64(1) || hist3[0].(map[string]any)["status"] != "delivered" {
		t.Fatalf("deployments after rollback=%v", hist3)
	}
	var rbAudits int
	if err = app.db.QueryRow(ctx, "SELECT count(*) FROM audit_logs WHERE action='site.rollback'").Scan(&rbAudits); err != nil || rbAudits < 1 {
		t.Fatalf("rollback audits=%d err=%v", rbAudits, err)
	}
	// 失败网关上的回滚 → failed 回执（先给 id2 生成 v2 再回滚到 v1）
	updated2 := strings.TrimSuffix(fmt.Sprintf(strings.ReplaceAll(base, "example.com", "failing.example.com"), gatewayURL(failingGW)), "}") + `,"version":1}`
	check(200, "PUT", "/api/sites/"+id2, updated2, owner)
	check(200, "POST", "/api/sites/"+id2+"/enable", `{"version":2}`, owner)
	rb2 := check(200, "POST", "/api/sites/"+id2+"/rollback", "", owner)
	if rb2["status"] != "failed" || rb2["to_version"] != float64(1) {
		t.Fatalf("failing rollback=%v", rb2)
	}

	// —— 下发确认 / 节点状态 ——
	// 站点 id 已回滚到 v1（网关 lastPush version=1）→ 确认 → confirmed
	cf := check(200, "POST", "/api/sites/"+id+"/confirm", "", owner)
	if cf["status"] != "confirmed" || cf["expected_version"] != float64(1) || cf["version"] != float64(1) {
		t.Fatalf("confirm result=%v", cf)
	}
	hist4 := check(200, "GET", "/api/sites/"+id+"/deployments", "", owner)["items"].([]any)
	if len(hist4) != 4 || hist4[0].(map[string]any)["status"] != "confirmed" {
		t.Fatalf("deployments after confirm=%v", hist4)
	}
	// 列表的 latest_deployment 显示 confirmed
	for _, it := range check(200, "GET", "/api/sites", "", owner)["items"].([]any) {
		s := it.(map[string]any)
		if s["id"] == id {
			ld, ok := s["latest_deployment"].(map[string]any)
			if !ok || ld["status"] != "confirmed" {
				t.Fatalf("latest_deployment after confirm=%v", s["latest_deployment"])
			}
		}
	}
	// 网关 2xx 但版本不一致 → failed（detail 含 expected_version）
	created4 := check(201, "POST", "/api/sites", fmt.Sprintf(strings.ReplaceAll(base, "example.com", "mismatch.example.com"), gatewayURL(mismatchGW)), owner)
	id4 := created4["id"].(string)
	check(200, "POST", "/api/sites/"+id4+"/enable", `{"version":1}`, owner)
	cf2 := check(200, "POST", "/api/sites/"+id4+"/confirm", "", owner)
	if cf2["status"] != "failed" || cf2["version"] != float64(999) {
		t.Fatalf("mismatch confirm=%v", cf2)
	}
	// 失败网关（5xx）→ failed
	cf3 := check(200, "POST", "/api/sites/"+id2+"/confirm", "", owner)
	if cf3["status"] != "failed" {
		t.Fatalf("failing confirm=%v", cf3)
	}
	var cfAudits int
	if err = app.db.QueryRow(ctx, "SELECT count(*) FROM audit_logs WHERE action='site.confirm'").Scan(&cfAudits); err != nil || cfAudits < 3 {
		t.Fatalf("confirm audits=%d err=%v", cfAudits, err)
	}
	// 未启用版本时确认 → 400
	created5 := check(201, "POST", "/api/sites", fmt.Sprintf(strings.ReplaceAll(base, "example.com", "noconfirm.example.com"), gatewayURL(fakeGW)), owner)
	id5 := created5["id"].(string)
	check(400, "POST", "/api/sites/"+id5+"/confirm", "", owner)

	// —— 站点令牌隔离 ——
	// 站点配置专属网关令牌 → 用站点凭据下发/确认成功（该网关拒绝全局令牌）
	tokenBase := strings.ReplaceAll(strings.ReplaceAll(base, `"gateway_token":"site-push-secret-1234",`, ""), "example.com", "token.example.com")
	created6 := check(201, "POST", "/api/sites", strings.TrimSuffix(fmt.Sprintf(tokenBase, gatewayURL(tokenGW)), "}")+`,"gateway_token":"site-secret-aaaa"}`, owner)
	id6 := created6["id"].(string)
	check(200, "POST", "/api/sites/"+id6+"/enable", `{"version":1}`, owner)
	dep6 := check(200, "POST", "/api/sites/"+id6+"/deploy", "", owner)
	if dep6["status"] != "delivered" {
		t.Fatalf("site-token deploy=%v", dep6)
	}
	cf6 := check(200, "POST", "/api/sites/"+id6+"/confirm", "", owner)
	if cf6["status"] != "confirmed" {
		t.Fatalf("site-token confirm=%v", cf6)
	}
	// 未配置站点令牌的站点推送到该网关 → 401 → failed（隔离生效）
	created7 := check(201, "POST", "/api/sites", fmt.Sprintf(strings.ReplaceAll(tokenBase, "token.example.com", "notoken.example.com"), gatewayURL(tokenGW)), owner)
	id7 := created7["id"].(string)
	check(200, "POST", "/api/sites/"+id7+"/enable", `{"version":1}`, owner)
	check(503, "POST", "/api/sites/"+id7+"/deploy", "", owner)
	check(503, "POST", "/api/sites/"+id7+"/confirm", "", owner)
	// 网关令牌过短 → 校验拒绝
	check(400, "POST", "/api/sites", strings.TrimSuffix(fmt.Sprintf(strings.ReplaceAll(base, "example.com", "short.example.com"), gatewayURL(fakeGW)), "}")+`,"gateway_token":"short"}`, owner)
	// 列表携带最近下发回执
	items := check(200, "GET", "/api/sites", "", owner)["items"].([]any)
	got := items[0].(map[string]any)
	if got["id"] == id {
		if ld, ok := got["latest_deployment"].(map[string]any); !ok || ld["status"] != "delivered" {
			t.Fatalf("latest_deployment=%v", got["latest_deployment"])
		}
	}
}
