package control

import (
	"context"
	"net"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestPublicAddressPolicy(t *testing.T) {
	for _, s := range []string{"127.0.0.1", "::1", "::ffff:127.0.0.1", "10.0.0.1", "169.254.169.254", "100.64.0.1", "192.168.1.1", "fc00::1", "fe80::1", "2001:db8::1", "64:ff9b::7f00:1"} {
		if publicAddress(net.ParseIP(s)) {
			t.Errorf("allowed %s", s)
		}
	}
	for _, s := range []string{"1.1.1.1", "2606:4700:4700::1111"} {
		if !publicAddress(net.ParseIP(s)) {
			t.Errorf("blocked %s", s)
		}
	}
}
func TestPublicTransportBlocksLocalDNS(t *testing.T) {
	tr := newPublicTransport()
	defer tr.CloseIdleConnections()
	for _, address := range []string{"localhost:80", "127.0.0.1:80", "[::1]:80"} {
		c, err := tr.DialContext(context.Background(), "tcp", address)
		if err == nil {
			c.Close()
			t.Fatalf("connected to %s", address)
		}
	}
	if tr.Proxy != nil {
		t.Fatal("environment proxy can bypass policy")
	}
}
func TestPublicTransportBlocksActualLocalServer(t *testing.T) {
	s := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(204) }))
	defer s.Close()
	tr := newPublicTransport()
	defer tr.CloseIdleConnections()
	c := http.Client{Transport: tr}
	resp, err := c.Get(s.URL)
	if err == nil {
		resp.Body.Close()
		t.Fatal("loopback was reachable")
	}
}
