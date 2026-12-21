package control

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync"
	"testing"
	"time"
)

func TestIntegration(t *testing.T) {
	dsn := os.Getenv("TEST_DATABASE_URL")
	if dsn == "" {
		t.Skip("TEST_DATABASE_URL required")
	}
	if !strings.Contains(dsn, "/rrs_saas_test?") {
		t.Fatal("integration requires dedicated rrs_saas_test database")
	}
	ctx := context.Background()
	links := map[string]string{}
	app, err := New(ctx, Config{DatabaseURL: dsn, BaseURL: "http://localhost:8090", AdminEmail: "admin@example.com", AdminPassword: "test-password-long", SendMail: func(email, link string) error { links[email] = link; return nil }})
	if err != nil {
		t.Fatal(err)
	}
	defer app.Close()
	_, err = app.db.Exec(ctx, "TRUNCATE audit_logs,config_versions,sites,applications,email_tokens,sessions,users,tenants CASCADE")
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
	check(401, "GET", "/api/sites", "", "")
	originalSender := app.cfg.SendMail
	app.cfg.SendMail = func(string, string) error { return errors.New("simulated SMTP unavailable") }
	check(503, "POST", "/api/auth/register", `{"email":"mailretry@example.com","password":"test-password-long"}`, "")
	var orphanCount int
	if err = app.db.QueryRow(ctx, "SELECT count(*) FROM users WHERE email='mailretry@example.com'").Scan(&orphanCount); err != nil {
		t.Fatal(err)
	}
	if orphanCount != 0 {
		t.Fatal("SMTP failure left an unusable account")
	}
	app.cfg.SendMail = originalSender
	check(201, "POST", "/api/auth/register", `{"email":"mailretry@example.com","password":"test-password-long"}`, "")

	check(201, "POST", "/api/auth/register", `{"email":"owner@example.com","password":"test-password-long"}`, "")
	check(409, "POST", "/api/auth/register", `{"email":"OWNER@example.com","password":"test-password-long"}`, "")
	_, _, owner := req("POST", "/api/auth/login", `{"email":"owner@example.com","password":"test-password-long"}`, "")
	check(403, "GET", "/api/admin/tenants", "", owner)
	pendingTenant := check(200, "GET", "/api/auth/me", "", owner)["tenant"].(map[string]any)
	if value, exists := pendingTenant["application"]; !exists || value != nil {
		t.Fatal("unsubmitted application must be explicit null")
	}

	check(403, "POST", "/api/application", `{"purpose":"website protection","domains":["example.com"]}`, owner)
	token := strings.Split(links["owner@example.com"], "?verify=")[1]
	check(401, "POST", "/api/auth/resend-verification", "{}", "")
	app.cfg.SendMail = func(string, string) error { return errors.New("SMTP unavailable") }
	check(503, "POST", "/api/auth/resend-verification", "{}", owner)
	var retained bool
	if err = app.db.QueryRow(ctx, "SELECT EXISTS(SELECT 1 FROM email_tokens WHERE hash=$1)", digest(token)).Scan(&retained); err != nil || !retained {
		t.Fatal("failed resend revoked previous token", err)
	}
	app.cfg.SendMail = originalSender
	resendBody := check(200, "POST", "/api/auth/resend-verification", "{}", owner)
	replacement := strings.Split(links["owner@example.com"], "?verify=")[1]
	encoded, _ := json.Marshal(resendBody)
	if strings.Contains(string(encoded), replacement) || len(resendBody) != 1 || resendBody["message"] == nil {
		t.Fatal("resend leaked token or unexpected fields")
	}
	if replacement == token {
		t.Fatal("resend reused token")
	}
	check(400, "POST", "/api/auth/verify", fmt.Sprintf(`{"token":%q}`, token), "")
	token = replacement

	check(200, "POST", "/api/auth/verify", fmt.Sprintf(`{"token":%q}`, token), "")
	check(400, "POST", "/api/auth/verify", fmt.Sprintf(`{"token":%q}`, token), "")
	check(409, "POST", "/api/auth/resend-verification", "{}", owner)
	var stored string
	if err = app.db.QueryRow(ctx, "SELECT hash FROM sessions LIMIT 1").Scan(&stored); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(owner, stored) {
		t.Fatal("session stored in plaintext")
	}
	check(400, "POST", "/api/auth/register", `{"email":"e@example.com","password":"test-password-long","role":"admin"}`, "")
	check(400, "POST", "/api/auth/register", `{"email":"e@example.com","password":"test-password-long"} {}`, "")
	bad := httptest.NewRequest("POST", "/api/auth/logout", strings.NewReader("{}"))
	bad.Header.Set("Origin", "https://evil.example")
	bad.Header.Set("Cookie", owner)
	badW := httptest.NewRecorder()
	app.Handler().ServeHTTP(badW, bad)
	if badW.Code != 403 {
		t.Fatal("CSRF allowed")
	}

	site := `{"name":"demo","domain":"example.com","primary_url":"https://1.1.1.1","bot_url":"https://8.8.8.8","primary_mode":"proxy","bot_mode":"redirect","preset":"standard","config":{"bot_threshold":0,"suspicious_threshold":30,"pow_enabled":true,"pow_difficulty":3,"pow_ttl_seconds":120,"rate_limit":20}}`
	check(403, "POST", "/api/sites", site, owner)
	check(200, "POST", "/api/application", `{"purpose":"website protection","domains":["https://Example.COM/products?q=1"]}`, owner)
	ap := check(200, "GET", "/api/application", "", owner)["application"].(map[string]any)
	if ap["domains"].([]any)[0] != "example.com" {
		t.Fatal("application URL not normalized")
	}
	check(400, "POST", "/api/application", `{"purpose":"website protection","domains":["bad:input"]}`, owner)
	_, _, admin := req("POST", "/api/auth/login", `{"email":"admin@example.com","password":"test-password-long"}`, "")
	me := check(200, "GET", "/api/auth/me", "", owner)
	tid := me["tenant"].(map[string]any)["id"].(string)
	check(200, "POST", "/api/admin/tenants/"+tid+"/approve", fmt.Sprintf(`{"site_limit":1,"request_limit":100000,"expires_at":%q,"reason":"test approval"}`, time.Now().Add(time.Hour).Format(time.RFC3339)), admin)
	var wg sync.WaitGroup
	codes := make(chan int, 2)
	for i := 0; i < 2; i++ {
		wg.Add(1)
		go func(i int) {
			defer wg.Done()
			code, _, _ := req("POST", "/api/sites", strings.ReplaceAll(site, "\"domain\":\"example.com\"", fmt.Sprintf("\"domain\":\"site%d.example.com\"", i)), owner)
			codes <- code
		}(i)
	}
	wg.Wait()
	close(codes)
	success := 0
	for c := range codes {
		if c == 201 {
			success++
		} else if c != 409 {
			t.Fatalf("concurrent status %d", c)
		}
	}
	if success != 1 {
		t.Fatalf("created %d sites", success)
	}
	items := check(200, "GET", "/api/sites", "", owner)["items"].([]any)
	id := items[0].(map[string]any)["id"].(string)
	check(201, "POST", "/api/auth/register", `{"email":"other@example.com","password":"test-password-long"}`, "")
	_, _, other := req("POST", "/api/auth/login", `{"email":"other@example.com","password":"test-password-long"}`, "")
	check(404, "GET", "/api/sites/"+id, "", other)
	check(404, "GET", "/api/sites/"+id+"/versions", "", other)
	check(404, "GET", "/api/sites/"+id+"/deployments", "", other)
	updated := strings.TrimSuffix(site, "}") + `,"version":1}`
	check(404, "PUT", "/api/sites/"+id, updated, other)
	check(200, "PUT", "/api/sites/"+id, updated, owner)
	check(409, "PUT", "/api/sites/"+id, updated, owner)
	versions := check(200, "GET", "/api/sites/"+id+"/versions", "", owner)["items"].([]any)
	if len(versions) != 2 {
		t.Fatal("missing immutable versions")
	}
	if versions[1].(map[string]any)["config"].(map[string]any)["domain"] == "example.com" {
		t.Fatal("original config mutated")
	}

	// Configuration enablement is persisted, versioned and tenant-scoped, not deployment.
	if check(200, "GET", "/api/sites/"+id, "", owner)["enabled"] != false {
		t.Fatal("existing site must default disabled")
	}
	check(401, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":true,"version":2}`, "")
	check(404, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":true,"version":2}`, other)
	check(400, "PATCH", "/api/sites/"+id+"/enabled", `{"version":2}`, owner)
	check(400, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":null,"version":2}`, owner)
	check(409, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":true,"version":1}`, owner)
	on := check(200, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":true,"version":2}`, owner)
	if on["enabled"] != true || on["status"] != "draft" || on["version"] != float64(3) {
		t.Fatalf("bad enable result: %v", on)
	}
	check(409, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":false,"version":2}`, owner)
	same := check(200, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":true,"version":3}`, owner)
	if same["version"] != float64(3) {
		t.Fatal("no-op should not add version")
	}
	saved := check(200, "PUT", "/api/sites/"+id, strings.TrimSuffix(site, "}")+`,"version":3}`, owner)
	if saved["enabled"] != true {
		t.Fatal("editing config reset enablement")
	}
	off := check(200, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":false,"version":4}`, owner)
	if off["enabled"] != false || off["version"] != float64(5) {
		t.Fatal("disable not persisted")
	}
	var toggles int
	if err = app.db.QueryRow(ctx, "SELECT count(*) FROM audit_logs WHERE action IN ('site.enable','site.disable')").Scan(&toggles); err != nil || toggles != 2 {
		t.Fatalf("toggle audit count %d: %v", toggles, err)
	}
	versions = check(200, "GET", "/api/sites/"+id+"/versions", "", owner)["items"].([]any)
	if len(versions) != 5 || versions[2].(map[string]any)["config"].(map[string]any)["enabled"] != true {
		t.Fatal("missing enabled history")
	}

	if _, err = app.db.Exec(ctx, "UPDATE tenants SET expires_at=now()-interval '1 second' WHERE id=$1", tid); err != nil {
		t.Fatal(err)
	}
	check(403, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":true,"version":5}`, owner)
	if _, err = app.db.Exec(ctx, "UPDATE tenants SET expires_at=now()+interval '1 hour' WHERE id=$1", tid); err != nil {
		t.Fatal(err)
	}
	results := make(chan int, 2)
	for i := 0; i < 2; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			code, _, _ := req("PATCH", "/api/sites/"+id+"/enabled", `{"enabled":true,"version":5}`, owner)
			results <- code
		}()
	}
	wg.Wait()
	close(results)
	counts := map[int]int{}
	for code := range results {
		counts[code]++
	}
	if counts[200] != 1 || counts[409] != 1 {
		t.Fatalf("concurrent toggle results: %v", counts)
	}
	otherToken := strings.Split(links["other@example.com"], "?verify=")[1]
	if _, err = app.db.Exec(ctx, "UPDATE email_tokens SET expires_at=now()-interval '1 second' WHERE hash=$1", digest(otherToken)); err != nil {
		t.Fatal(err)
	}
	check(400, "POST", "/api/auth/verify", fmt.Sprintf(`{"token":%q}`, otherToken), "")
	check(200, "POST", "/api/admin/tenants/"+tid+"/suspend", `{"reason":"testing suspend"}`, admin)
	check(403, "PATCH", "/api/sites/"+id+"/enabled", `{"enabled":true,"version":5}`, owner)
	check(403, "POST", "/api/sites", site, owner)
	auditItems := check(200, "GET", "/api/audit", "", owner)["items"].([]any)
	for _, item := range auditItems {
		v := item.(map[string]any)
		if v["action"] == "tenant.approve" {
			details := v["details"].(map[string]any)
			if _, ok := details["before"]; !ok {
				t.Fatal("audit missing previous entitlement")
			}
		}
	}

	app2, err := New(ctx, app.cfg)
	if err != nil {
		t.Fatal(err)
	}
	defer app2.Close()
	r := httptest.NewRequest(http.MethodGet, "/api/sites/"+id, nil)
	r.Header.Set("Cookie", owner)
	w := httptest.NewRecorder()
	app2.Handler().ServeHTTP(w, r)
	if w.Code != 200 {
		t.Fatalf("persistence: %d", w.Code)
	}
	app2.Close()
	outageRequest := httptest.NewRequest(http.MethodGet, "/api/auth/me", nil)
	outageRequest.Header.Set("Cookie", owner)
	outageResponse := httptest.NewRecorder()
	app2.Handler().ServeHTTP(outageResponse, outageRequest)
	if outageResponse.Code != 500 {
		t.Fatalf("database outage must not invalidate session: want 500 got %d", outageResponse.Code)
	}
	check(200, "POST", "/api/auth/logout", "{}", owner)
	check(401, "GET", "/api/auth/me", "", owner)
}
