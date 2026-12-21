package test

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"
)

func challengeSeed(t *testing.T, e *testEnv) string {
	t.Helper()
	resp := doReq(t, http.MethodGet, e.srv.URL+"/", browserHeaders(), "")
	defer resp.Body.Close()
	body, err := io.ReadAll(resp.Body)
	if err != nil {
		t.Fatal(err)
	}
	seed := extractBetween(string(body), `var SEED = "`, `"`)
	if resp.StatusCode != http.StatusOK || seed == "" {
		t.Fatalf("expected challenge: status=%d body=%s", resp.StatusCode, body)
	}
	return seed
}

func verificationJSON(t *testing.T, seed string) string {
	t.Helper()
	nonce := findNonce(seed, 3)
	if nonce == "" {
		t.Fatal("failed to find nonce")
	}
	b, err := json.Marshal(map[string]string{"seed": seed, "nonce": nonce})
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func legacyToken(secret string) string {
	data := "legacy-payload|" + strconv.FormatInt(time.Now().Add(time.Minute).Unix(), 10)
	mac := hmac.New(sha256.New, []byte(secret))
	_, _ = mac.Write([]byte(data))
	return base64.RawURLEncoding.EncodeToString([]byte(data + "|" + hex.EncodeToString(mac.Sum(nil))))
}

func TestTokenIsolationChallengeCannotBeCookie(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	h := browserHeaders()
	h.Set("Cookie", e.cfg.VisitorGuard.CookieName+"="+challengeSeed(t, e))
	resp := doReq(t, http.MethodGet, e.srv.URL+"/", h, "")
	defer resp.Body.Close()
	body, _ := io.ReadAll(resp.Body)
	if group := resp.Header.Get("X-Visitor-Group"); group != "challenge" || strings.Contains(string(body), "UPSTREAM-A") {
		t.Fatalf("challenge token accepted as cookie: group=%s body=%s", group, body)
	}
}

func TestTokenIsolationVerifiedCannotBeChallenge(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	seed := challengeSeed(t, e)
	resp := doReq(t, http.MethodPost, e.srv.URL+"/ses/ok", nil, verificationJSON(t, seed))
	resp.Body.Close()
	if resp.StatusCode != http.StatusOK || len(resp.Cookies()) != 1 {
		t.Fatalf("expected verified cookie: status=%d", resp.StatusCode)
	}
	resp = doReq(t, http.MethodPost, e.srv.URL+"/ses/ok", nil, verificationJSON(t, resp.Cookies()[0].Value))
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusBadRequest || resp.Header.Get("Set-Cookie") != "" {
		t.Fatalf("verified token accepted as challenge: status=%d", resp.StatusCode)
	}
}

func TestTokenIsolationRejectLegacy(t *testing.T) {
	for _, use := range []string{"cookie", "challenge"} {
		t.Run(use, func(t *testing.T) {
			e := newEnv(t, "proxy")
			defer e.close()
			token := legacyToken(e.cfg.VisitorGuard.Secret)
			if use == "cookie" {
				h := browserHeaders()
				h.Set("Cookie", e.cfg.VisitorGuard.CookieName+"="+token)
				resp := doReq(t, http.MethodGet, e.srv.URL+"/", h, "")
				defer resp.Body.Close()
				if group := resp.Header.Get("X-Visitor-Group"); group != "challenge" {
					t.Fatalf("legacy cookie accepted: group=%s", group)
				}
				return
			}
			resp := doReq(t, http.MethodPost, e.srv.URL+"/ses/ok", nil, verificationJSON(t, token))
			defer resp.Body.Close()
			if resp.StatusCode != http.StatusBadRequest || resp.Header.Get("Set-Cookie") != "" {
				t.Fatalf("legacy challenge accepted: status=%d", resp.StatusCode)
			}
		})
	}
}

func TestVerifyRequestValidation(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	seed := challengeSeed(t, e)
	valid := verificationJSON(t, seed)
	cases := []struct {
		name, method, body string
		status             int
	}{
		{"get", http.MethodGet, valid, 405},
		{"put", http.MethodPut, valid, 405},
		{"delete", http.MethodDelete, valid, 405},
		{"empty", http.MethodPost, "", 400},
		{"null", http.MethodPost, "null", 400},
		{"array", http.MethodPost, "[]", 400},
		{"wrong_type", http.MethodPost, `{"seed":123,"nonce":"1"}`, 400},
		{"missing_seed", http.MethodPost, `{"nonce":"1"}`, 400},
		{"missing_nonce", http.MethodPost, fmt.Sprintf(`{"seed":%q}`, seed), 400},
		{"partial_json", http.MethodPost, strings.TrimSuffix(valid, "}") + `,"extra":`, 400},
		{"second_value", http.MethodPost, valid + ` {}`, 400},
		{"second_null", http.MethodPost, valid + ` null`, 400},
		{"trailing_garbage", http.MethodPost, valid + ` garbage`, 400},
		{"oversized_value", http.MethodPost, `{"seed":"` + strings.Repeat("x", 65536) + `","nonce":"1"}`, 413},
		{"oversized_whitespace", http.MethodPost, valid + strings.Repeat(" ", 65537-len(valid)), 413},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			resp := doReq(t, tc.method, e.srv.URL+"/ses/ok", nil, tc.body)
			defer resp.Body.Close()
			if resp.StatusCode != tc.status {
				t.Errorf("status=%d want=%d", resp.StatusCode, tc.status)
			}
			if got := resp.Header.Get("Set-Cookie"); got != "" {
				t.Error("invalid request issued cookie")
			}
			if tc.status == 405 && resp.Header.Get("Allow") != "POST" {
				t.Error("missing Allow: POST")
			}
			if resp.Header.Get("Cache-Control") != "no-store" {
				t.Error("verification response must use no-store")
			}
		})
	}
}

func TestTokenIsolationSuccessfulFlow(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	valid := verificationJSON(t, challengeSeed(t, e))
	for _, size := range []int{len(valid) + 3, 65536} {
		t.Run(strconv.Itoa(size), func(t *testing.T) {
			resp := doReq(t, http.MethodPost, e.srv.URL+"/ses/ok", nil, valid+strings.Repeat(" ", size-len(valid)))
			resp.Body.Close()
			if resp.StatusCode != http.StatusOK || len(resp.Cookies()) != 1 {
				t.Fatalf("expected cookie: status=%d", resp.StatusCode)
			}
			cookie := resp.Cookies()[0]
			if cookie.Name != e.cfg.VisitorGuard.CookieName || cookie.Path != "/" || !cookie.HttpOnly || cookie.SameSite != http.SameSiteLaxMode || cookie.MaxAge != int(e.cfg.VisitorGuard.TTLSec+86400) {
				t.Fatalf("unexpected cookie attributes: %+v", cookie)
			}
			h := browserHeaders()
			h.Set("Cookie", cookie.Name+"="+cookie.Value)
			resp = doReq(t, http.MethodGet, e.srv.URL+"/", h, "")
			defer resp.Body.Close()
			body, _ := io.ReadAll(resp.Body)
			if resp.Header.Get("X-Visitor-Group") != "ad" || !strings.Contains(string(body), "UPSTREAM-A") {
				t.Fatalf("verified user did not reach local upstream: %s", body)
			}
		})
	}
}

func TestTokenIssueFailure(t *testing.T) {
	for _, purpose := range []string{"challenge", "verified"} {
		t.Run(purpose, func(t *testing.T) {
			cfg := mustLoadConfig(t)
			setRoutes(cfg, "", "proxy", "", "proxy")
			if purpose == "challenge" {
				cfg.VisitorGuard.PowTTLSec = -1
			} else {
				cfg.VisitorGuard.TTLSec = -1
			}
			srv := httptest.NewServer(http.HandlerFunc(mustGuard(t, cfg).Middleware))
			defer srv.Close()
			resp := doReq(t, http.MethodGet, srv.URL+"/", browserHeaders(), "")
			if purpose == "verified" {
				body, _ := io.ReadAll(resp.Body)
				resp.Body.Close()
				seed := extractBetween(string(body), `var SEED = "`, `"`)
				resp = doReq(t, http.MethodPost, srv.URL+"/ses/ok", nil, verificationJSON(t, seed))
			}
			defer resp.Body.Close()
			body, _ := io.ReadAll(resp.Body)
			if resp.StatusCode != http.StatusInternalServerError || resp.Header.Get("Set-Cookie") != "" || !strings.Contains(string(body), "token_issue_failed") {
				t.Fatalf("failed signing must not succeed: status=%d body=%s", resp.StatusCode, body)
			}
		})
	}
}
