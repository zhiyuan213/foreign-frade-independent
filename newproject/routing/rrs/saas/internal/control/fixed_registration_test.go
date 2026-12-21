package control

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http/httptest"
	"os"
	"strings"
	"testing"
	"time"
)

func TestFixedCodeRegistration(t *testing.T) {
	dsn := os.Getenv("TEST_DATABASE_URL")
	if dsn == "" {
		t.Skip("TEST_DATABASE_URL required")
	}
	if !strings.Contains(dsn, "/rrs_saas_test?") {
		t.Fatal("dedicated test database required")
	}
	ctx := context.Background()
	sent := 0
	app, err := New(ctx, Config{DatabaseURL: dsn, BaseURL: "http://localhost:8090", RegistrationCode: "135790", SendMail: func(string, string) error { sent++; return nil }})
	if err != nil {
		t.Fatal(err)
	}
	defer app.Close()
	email := "fixed-" + random() + "@example.com"
	req := func(path, body, cookie string) (int, map[string]any, string) {
		t.Helper()
		r := httptest.NewRequest("POST", path, strings.NewReader(body))
		r.Header.Set("Origin", "http://localhost:8090")
		r.Header.Set("Cookie", cookie)
		w := httptest.NewRecorder()
		app.Handler().ServeHTTP(w, r)
		var result map[string]any
		json.Unmarshal(w.Body.Bytes(), &result)
		return w.Code, result, w.Header().Get("Set-Cookie")
	}
	payload := func(code string) string {
		b, _ := json.Marshal(map[string]string{"email": email, "password": "test-password-long", "verification_code": code})
		return string(b)
	}
	var before, after int
	app.db.QueryRow(ctx, "SELECT count(*) FROM tenants").Scan(&before)
	for _, code := range []string{"", "123456"} {
		status, body, _ := req("/api/auth/register", payload(code), "")
		if status != 400 || !strings.Contains(body["error"].(string), "验证码") {
			t.Fatalf("invalid code got %d %v", status, body)
		}
	}
	app.db.QueryRow(ctx, "SELECT count(*) FROM tenants").Scan(&after)
	if before != after {
		t.Fatal("invalid code created tenant")
	}
	status, body, _ := req("/api/auth/register", payload("135790"), "")
	if status != 201 {
		t.Fatalf("register: %d %v", status, body)
	}
	status, _, _ = req("/api/auth/register", payload("135790"), "")
	if status != 409 {
		t.Fatalf("duplicate: %d", status)
	}
	var emailVerified, codeVerified bool
	var tokens int
	var tid string
	err = app.db.QueryRow(ctx, "SELECT email_verified,registration_code_verified,tenant_id FROM users WHERE email=$1", email).Scan(&emailVerified, &codeVerified, &tid)
	if err != nil || emailVerified || !codeVerified {
		t.Fatalf("verification flags %v %v %v", emailVerified, codeVerified, err)
	}
	app.db.QueryRow(ctx, "SELECT count(*) FROM email_tokens e JOIN users u ON u.id=e.user_id WHERE u.email=$1", email).Scan(&tokens)
	if sent != 0 || tokens != 0 {
		t.Fatal("fixed mode sent email or created email token")
	}
	loginBody, _ := json.Marshal(map[string]string{"email": email, "password": "test-password-long"})
	status, body, cookie := req("/api/auth/login", string(loginBody), "")
	if status != 200 {
		t.Fatalf("login %d %v", status, body)
	}
	user := body["user"].(map[string]any)
	if user["email_verified"] != false || user["registration_code_verified"] != true {
		t.Fatal("incorrect identity", user)
	}
	if body["tenant"].(map[string]any)["status"] != "pending" {
		t.Fatal("registration bypassed approval")
	}
	status, body, _ = req("/api/application", `{"purpose":"fixed code registration test","domains":["https://example.com/path"]}`, cookie)
	if status != 200 {
		t.Fatalf("application %d %v", status, body)
	}
	status, _, _ = req("/api/sites", `{"name":"demo","domain":"fixed.example.com","primary_url":"https://1.1.1.1","bot_url":"https://8.8.8.8","primary_mode":"proxy","bot_mode":"redirect","preset":"standard","config":{"bot_threshold":0,"suspicious_threshold":30,"pow_enabled":true,"pow_difficulty":3,"pow_ttl_seconds":120,"rate_limit":20}}`, cookie)
	if status != 403 {
		t.Fatalf("pending site write %d", status)
	}
	status, _, _ = req("/api/auth/resend-verification", `{}`, cookie)
	if status != 409 || sent != 0 {
		t.Fatalf("fixed resend %d sent=%d", status, sent)
	}
	app.cfg.AdminEmail = "fixed-admin@example.com"
	app.cfg.AdminPassword = "test-password-long"
	if err = app.ensureAdmin(ctx); err != nil {
		t.Fatal(err)
	}
	status, _, admin := req("/api/auth/login", `{"email":"fixed-admin@example.com","password":"test-password-long"}`, "")
	if status != 200 {
		t.Fatalf("admin login %d", status)
	}
	status, body, _ = req("/api/admin/tenants/"+tid+"/approve", fmt.Sprintf(`{"site_limit":1,"request_limit":1000,"expires_at":%q,"reason":"fixed code test approval"}`, time.Now().Add(time.Hour).Format(time.RFC3339)), admin)
	if status != 200 {
		t.Fatalf("approve %d %v", status, body)
	}
	app.cfg.DisableRegistration = true
	status, _, _ = req("/api/auth/register", payload("135790"), "")
	if status != 503 {
		t.Fatalf("disabled override %d", status)
	}
}
