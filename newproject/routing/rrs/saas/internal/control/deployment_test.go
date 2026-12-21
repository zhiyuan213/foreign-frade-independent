package control

import (
	"net/http/httptest"
	"strings"
	"testing"
)

func TestRegistrationDisabledWithoutMail(t *testing.T) {
	app := &App{cfg: Config{DisableRegistration: true}}
	for _, resend := range []bool{false, true} {
		r := httptest.NewRequest("POST", "/", strings.NewReader(`{}`))
		w := httptest.NewRecorder()
		if resend {
			app.resendVerification(w, r, identity{})
		} else {
			app.register(w, r)
		}
		if w.Code != 503 || !strings.Contains(w.Body.String(), "注册暂未开放") {
			t.Fatalf("resend=%v got %d %s", resend, w.Code, w.Body.String())
		}
	}
}

func TestProxyRateLimitIsolation(t *testing.T) {
	for _, trusted := range []bool{false, true} {
		app := &App{cfg: Config{TrustProxy: trusted}, limits: map[string]bucket{}}
		request := httptest.NewRequest("POST", "/", nil)
		request.RemoteAddr = "172.18.0.1:1234"
		request.Header.Set("X-Real-IP", "203.0.113.1")
		for i := 0; i < 20; i++ {
			if !app.rate(request) {
				t.Fatal("unexpected rejection")
			}
		}
		if app.rate(request) {
			t.Fatal("limit not enforced")
		}
		request.Header.Set("X-Real-IP", "203.0.113.2")
		if got := app.rate(request); got != trusted {
			t.Fatalf("trust=%v new client allowed=%v", trusted, got)
		}
	}
}
