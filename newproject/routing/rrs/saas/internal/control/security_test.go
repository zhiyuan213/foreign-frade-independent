package control

import (
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestGatewayDoesNotUseSharedToken(t *testing.T) {
	t.Setenv("GATEWAY_PUSH_TOKEN", "platform-secret")
	a := &App{}
	if a.gatewayToken(Site{}) != "" {
		t.Fatal("shared token exposed")
	}
}
func TestGatewayBlocksLoopback(t *testing.T) {
	hit := false
	s := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { hit = true }))
	defer s.Close()
	a := &App{}
	code, _ := a.pushToGateway(s.URL, []byte("{}"), "site-token")
	if code != 0 || hit {
		t.Fatal("internal gateway reached")
	}
}

func TestGatewayRefusesRedirect(t *testing.T) {
	hit := false
	destination := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { hit = true }))
	defer destination.Close()
	source := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, destination.URL, http.StatusTemporaryRedirect)
	}))
	defer source.Close()
	a := &App{gatewayTransport: http.DefaultTransport}
	for _, status := range []bool{false, true} {
		var code int
		if status {
			code, _ = a.queryGatewayStatus(source.URL, "site-token")
		} else {
			code, _ = a.pushToGateway(source.URL, []byte("{}"), "site-token")
		}
		if code != http.StatusTemporaryRedirect || hit {
			t.Fatalf("redirect followed: code=%d hit=%v", code, hit)
		}
	}
}
