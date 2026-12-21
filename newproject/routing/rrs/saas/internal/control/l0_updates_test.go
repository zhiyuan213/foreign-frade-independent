package control

import (
	"context"
	"encoding/json"
	"net/http/httptest"
	"os"
	"strings"
	"testing"
	"time"
)

func TestL0UpdateHistoryIntegration(t *testing.T) {
	dsn := os.Getenv("TEST_DATABASE_URL")
	if dsn == "" {
		t.Skip("TEST_DATABASE_URL required")
	}
	if !strings.Contains(dsn, "/rrs_saas_test?") {
		t.Fatal("requires dedicated test database")
	}
	ctx := context.Background()
	app, err := New(ctx, Config{DatabaseURL: dsn, BaseURL: "http://localhost:8090"})
	if err != nil {
		t.Fatal(err)
	}
	defer app.Close()
	if _, err = app.db.Exec(ctx, "TRUNCATE l0_update_runs"); err != nil {
		t.Fatal(err)
	}
	// 跨越数字位数边界，防止 id::text 的别名让排序变为字典序。
	if _, err = app.db.Exec(ctx, "SELECT setval(pg_get_serial_sequence('l0_update_runs','id'),98,true)"); err != nil {
		t.Fatal(err)
	}
	cookies := map[string]string{}
	for _, role := range []string{"admin", "owner"} {
		id, token := random(), random()
		_, err = app.db.Exec(ctx, "INSERT INTO users(id,email,password_hash,role) VALUES($1,$2,'unused',$3)", id, id+"@test.invalid", role)
		if err != nil {
			t.Fatal(err)
		}
		_, err = app.db.Exec(ctx, "INSERT INTO sessions(hash,user_id,expires_at) VALUES($1,$2,now()+interval '1 hour')", digest(token), id)
		if err != nil {
			t.Fatal(err)
		}
		cookies[role] = "session=" + token
	}
	request := func(method, path, body, token, cookie string) (int, map[string]any) {
		r := httptest.NewRequest(method, path, strings.NewReader(body))
		r.Header.Set("Authorization", "Bearer "+token)
		r.Header.Set("Cookie", cookie)
		w := httptest.NewRecorder()
		app.Handler().ServeHTTP(w, r)
		var result map[string]any
		json.Unmarshal(w.Body.Bytes(), &result)
		return w.Code, result
	}
	expect := func(want int, method, path, body, token, cookie string) map[string]any {
		t.Helper()
		got, res := request(method, path, body, token, cookie)
		if got != want {
			t.Fatalf("%s %s got=%d want=%d body=%v", method, path, got, want, res)
		}
		return res
	}
	const ingest = "/api/internal/l0-updates"
	const list = "/api/admin/l0-updates"
	// 上报不使用管理员会话，未配置时关闭；读取必须通过现有管理员认证。
	expect(503, "POST", ingest, "{}", "", "")
	app.cfg.L0ReportToken = "test-report-secret-0123456789abcdef"
	expect(401, "POST", ingest, "{}", "wrong", cookies["admin"])
	expect(401, "GET", list, "", "", "")
	expect(403, "GET", list, "", "", cookies["owner"])
	now := time.Now().UTC().Truncate(time.Second)
	entries := []map[string]any{}
	for _, name := range []string{"facebook", "google", "datacenter", "vpn", "blacklist", "tor", "tiktok", "geo"} {
		entries = append(entries, map[string]any{"name": name, "status": "success", "previous_count": 5, "current_count": 10, "updated_count": 10, "error": ""})
	}
	report := map[string]any{"run_id": "12345678-1234-4234-8234-123456789abc", "source": "test-host", "started_at": now.Add(-time.Minute), "finished_at": now, "status": "success", "datasets": entries}
	body := func() string {
		b, e := json.Marshal(report)
		if e != nil {
			t.Fatal(e)
		}
		return string(b)
	}
	expect(201, "POST", ingest, body(), app.cfg.L0ReportToken, "")
	expect(200, "POST", ingest, body(), app.cfg.L0ReportToken, "")
	entries[0]["updated_count"] = 11
	expect(400, "POST", ingest, body(), app.cfg.L0ReportToken, "")
	entries[0]["updated_count"] = 10
	report["source"] = "different-host"
	expect(409, "POST", ingest, body(), app.cfg.L0ReportToken, "")
	report["source"] = "test-host"
	report["run_id"] = "12345678-1234-4234-8234-123456789abd"
	report["status"] = "partial"
	entries[0]["status"] = "failed"
	entries[0]["error"] = "upstream timeout"
	entries[0]["current_count"] = 5
	entries[0]["updated_count"] = 0
	expect(201, "POST", ingest, body(), app.cfg.L0ReportToken, "")
	result := expect(200, "GET", list+"?limit=1", "", "", cookies["admin"])
	items := result["items"].([]any)
	if len(items) != 1 || items[0].(map[string]any)["status"] != "partial" {
		t.Fatalf("wrong order: %v", result)
	}
	cursor := result["next_cursor"].(string)
	if cursor == "" {
		t.Fatal("missing cursor")
	}
	next := expect(200, "GET", list+"?limit=1&before="+cursor, "", "", cookies["admin"])
	if len(next["items"].([]any)) != 1 || next["items"].([]any)[0].(map[string]any)["status"] != "success" {
		t.Fatalf("bad next page %v", next)
	}
	filtered := expect(200, "GET", list+"?status=failed", "", "", cookies["admin"])
	if len(filtered["items"].([]any)) != 0 {
		t.Fatal("bad status filter")
	}
	expect(400, "GET", list+"?limit=0", "", "", cookies["admin"])
	expect(400, "GET", list+"?before=-1", "", "", cookies["admin"])
	expect(400, "GET", list+"?status=unknown", "", "", cookies["admin"])
	report["run_id"] = "12345678-1234-4234-8234-123456789abe"
	report["datasets"] = entries[:5]
	expect(400, "POST", ingest, body(), app.cfg.L0ReportToken, "")
	report["datasets"] = entries
	entries[0]["previous_count"] = -1
	expect(400, "POST", ingest, body(), app.cfg.L0ReportToken, "")
	entries[0]["previous_count"] = 5
	report["run_id"] = "12345678-1234-4234-8234-123456789abf"
	report["started_at"] = now.Add(-48 * time.Hour)
	expect(400, "POST", ingest, body(), app.cfg.L0ReportToken, "")
	report["recovered"] = true
	expect(201, "POST", ingest, body(), app.cfg.L0ReportToken, "")
	// 新上报路由的 Origin 豁免不能影响原有浏览器写接口。
	expect(403, "POST", "/api/auth/logout", "{}", app.cfg.L0ReportToken, cookies["admin"])
}
