package test

import (
	"io"
	"strings"
	"testing"
)

func TestChallengeLanguageResponse(t *testing.T) {
	env := newEnv(t, "proxy")
	defer env.close()
	for _, tc := range []struct{ header, lang, title string }{
		{"zh-CN,zh;q=0.9", "zh-CN", "请稍候…"},
		{"en-US,en;q=0.9", "en", "Just a moment…"},
		{"de-DE", "en", "Just a moment…"},
	} {
		t.Run(tc.header, func(t *testing.T) {
			h := browserHeaders()
			h.Set("Accept-Language", tc.header)
			resp := doReq(t, "GET", env.srv.URL+"/", h, "")
			defer resp.Body.Close()
			if got := resp.Header.Get("Content-Language"); got != tc.lang {
				t.Fatalf("language %q, want %q", got, tc.lang)
			}
			if !strings.Contains(resp.Header.Get("Vary"), "Accept-Language") {
				t.Fatal("missing language vary")
			}
			raw, err := io.ReadAll(resp.Body)
			if err != nil {
				t.Fatal(err)
			}
			body := string(raw)
			if !strings.Contains(body, tc.title) {
				t.Fatalf("missing title %q", tc.title)
			}
			if strings.Contains(body, "__SEED__") || strings.Contains(body, "__DIFFICULTY__") {
				t.Fatal("unrendered challenge")
			}
		})
	}
}
