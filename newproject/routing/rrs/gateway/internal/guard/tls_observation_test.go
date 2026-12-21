package guard

import (
	"bytes"
	"log"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestTLSObservationIsIndependentOfScore(t *testing.T) {
	g := newEdgeGuard(t, nil)
	var records bytes.Buffer
	old := log.Writer()
	log.SetOutput(&records)
	defer log.SetOutput(old)
	for _, tc := range []struct{ token, input, want string }{
		{"", `{"tlsVersion":"spoof"}`, ""},
		{"wrong", "{}", ""},
		{testEdgeFingerprintSecret, `{"tlsVersion":"TLSv1.3","tlsClientRandom":"private"}`, `{"tlsVersion":"TLSv1.3"}`},
		{testEdgeFingerprintSecret, "{}", "{}"},
		{testEdgeFingerprintSecret, "{", ""},
	} {
		records.Reset()
		req := httptest.NewRequest("GET", "http://entry.example/", nil)
		req.Header.Set(edgeFingerprintTokenHeader, tc.token)
		req.Header.Set(tlsObservationHeader, tc.input)
		w := httptest.NewRecorder()
		g.Middleware(w, req)
		if req.Header.Get(tlsObservationHeader) != "" || strings.Contains(w.Header().Get("X-Visitor-Reasons"), "l2_") {
			t.Fatal("observation survived sanitization or affected L2")
		}
		_, got, _ := strings.Cut(records.String(), "[tls-observation] ")
		got, _, _ = strings.Cut(got, "\n")
		if got != tc.want {
			t.Fatalf("record %q, want %q", got, tc.want)
		}
	}
}
