package guard

import (
	"net/http"
	"testing"
)

func TestAdminRedirectScope(t *testing.T) {
	for from, want := range map[string]string{
		"https://public-b.example.com/wp-login.php?ozab_sso=0":                                                       "https://public-b.example.com/wp-login.php?ozab_sso=0",
		"https://public-b.example.com/wp-json/ozab/v1/sso/establish?return=https%3A%2F%2Fpublic-b.example.com%2Fwp-admin%2F": "https://public-b.example.com/wp-json/ozab/v1/sso/establish?return=https%3A%2F%2Fpublic-b.example.com%2Fwp-admin%2F",
		"//public-b.example.com/wp-admin/":                                                                           "//public-b.example.com/wp-admin/",
		"/wp-login.php":                                                                                      "/oz-login.php",
		"https://public-a.example.com/wp-admin/":                                                                    "https://public-a.example.com/oz-admin/",
	} {
		r := &http.Response{Header: http.Header{"Location": {from}}}
		rewriteAdminPathsInResponse(r, "public-a.example.com")
		if got := r.Header.Get("Location"); got != want {
			t.Errorf("got %s, want %s", got, want)
		}
	}
}
