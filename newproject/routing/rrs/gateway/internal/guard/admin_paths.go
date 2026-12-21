package guard

import (
	"bytes"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"

	"rrs/internal/config"
	"rrs/internal/pow"
)

var (
	defaultLegacyAdminPaths = []string{"/wp-login.php", "/wp-admin/"}
	defaultGatedAdminPaths  = []string{"/oz-login.php", "/oz-admin/"}
	defaultSSOPaths         = []string{"/wp-json/ozab/v1/sso/"}
)

func legacyAdminPaths(vg config.VGConfig) []string {
	if len(vg.LegacyAdminPaths) > 0 {
		return vg.LegacyAdminPaths
	}
	return defaultLegacyAdminPaths
}

func gatedAdminPaths(vg config.VGConfig) []string {
	if len(vg.GatedAdminPaths) > 0 {
		return vg.GatedAdminPaths
	}
	return defaultGatedAdminPaths
}

func ssoPaths(vg config.VGConfig) []string {
	if len(vg.SSOPaths) > 0 {
		return vg.SSOPaths
	}
	return defaultSSOPaths
}

// pathMatchesPrefix 与历史 noChallengePath 相同：精确匹配或前缀+/。
func pathMatchesPrefix(path string, prefixes []string) bool {
	for _, p := range prefixes {
		if p == "" {
			continue
		}
		base := strings.TrimRight(p, "/")
		if path == p || path == base || strings.HasPrefix(path, base+"/") {
			return true
		}
	}
	return false
}

func isLegacyAdminPath(vg config.VGConfig, path string) bool {
	return pathMatchesPrefix(path, legacyAdminPaths(vg))
}

func isGatedAdminPath(vg config.VGConfig, path string) bool {
	return pathMatchesPrefix(path, gatedAdminPaths(vg))
}

func isSSOPath(vg config.VGConfig, path string) bool {
	return pathMatchesPrefix(path, ssoPaths(vg))
}

func isSSOEstablishPath(path string) bool {
	return path == "/wp-json/ozab/v1/sso/establish" || strings.HasPrefix(path, "/wp-json/ozab/v1/sso/establish/")
}

// hasWPLoggedInCookie 检测浏览器是否声称已登录 WP（仅用于跳过限流，不参与分流）。
func hasWPLoggedInCookie(cookies map[string]string) bool {
	for k := range cookies {
		if strings.HasPrefix(k, "wordpress_logged_in_") {
			return true
		}
	}
	return false
}

// mapGatedToUpstream 把入口冷门路径映射成 WP 上游路径；非 gated 返回 ok=false。
func mapGatedToUpstream(path string) (string, bool) {
	switch {
	case path == "/oz-login.php":
		return "/wp-login.php", true
	case path == "/oz-admin" || path == "/oz-admin/":
		return "/wp-admin/", true
	case strings.HasPrefix(path, "/oz-admin/"):
		return "/wp-admin/" + strings.TrimPrefix(path, "/oz-admin/"), true
	default:
		return "", false
	}
}

// mapLegacyToGated 把旧 WP 管理路径映射到冷门路径，供 verified 302。
func mapLegacyToGated(path string) (string, bool) {
	switch {
	case path == "/wp-login.php":
		return "/oz-login.php", true
	case path == "/wp-admin" || path == "/wp-admin/":
		return "/oz-admin/", true
	case strings.HasPrefix(path, "/wp-admin/"):
		return "/oz-admin/" + strings.TrimPrefix(path, "/wp-admin/"), true
	default:
		return "", false
	}
}

// rewriteAdminPathsInBody 在入口域响应里把 WP 管理绝对/相对路径改成 oz 冷门路径。
// 含 URL 编码形式（Location 的 redirect_to=...%2Fwp-admin%2F）。
func rewriteAdminPathsInBody(body []byte) []byte {
	if len(body) == 0 {
		return body
	}
	s := string(body)
	repl := []struct{ old, neu string }{
		{"%2Fwp-login.php", "%2Foz-login.php"},
		{"%2Fwp-admin%2F", "%2Foz-admin%2F"},
		{"%2Fwp-admin", "%2Foz-admin"},
		{"/wp-login.php", "/oz-login.php"},
		{"/wp-admin/", "/oz-admin/"},
		{"/wp-admin\"", "/oz-admin/\""},
		{"/wp-admin'", "/oz-admin/'"},
		{"/wp-admin?", "/oz-admin/?"},
		{"/wp-admin<", "/oz-admin/<"},
	}
	for _, r := range repl {
		s = strings.ReplaceAll(s, r.old, r.neu)
	}
	if strings.HasSuffix(s, "/wp-admin") {
		s = strings.TrimSuffix(s, "/wp-admin") + "/oz-admin/"
	}
	return []byte(s)
}

// rewriteAdminCookiePaths 把 WP 认证 cookie 的 Path=/wp-admin 改成 /oz-admin，
// 否则浏览器访问 /oz-admin/ 不会带上后台 cookie，登录后会被踢回登录页。
func rewriteAdminCookiePaths(setCookie string) string {
	if setCookie == "" || !strings.Contains(strings.ToLower(setCookie), "path=/wp-admin") {
		return setCookie
	}
	var b strings.Builder
	lower := strings.ToLower(setCookie)
	i := 0
	for {
		j := strings.Index(lower[i:], "path=/wp-admin")
		if j < 0 {
			b.WriteString(setCookie[i:])
			break
		}
		j += i
		b.WriteString(setCookie[i:j])
		b.WriteString("Path=/oz-admin")
		i = j + len("path=/wp-admin")
	}
	return b.String()
}

func rewriteAdminPathsInResponse(resp *http.Response, entryHost string) {
	if resp == nil {
		return
	}
	if vals := resp.Header.Values("Set-Cookie"); len(vals) > 0 {
		resp.Header.Del("Set-Cookie")
		for _, v := range vals {
			resp.Header.Add("Set-Cookie", rewriteAdminCookiePaths(v))
		}
	}
	for _, key := range []string{"Link", "Location"} {
		vals := resp.Header.Values(key)
		if len(vals) == 0 {
			continue
		}
		resp.Header.Del(key)
		for _, v := range vals {
			// 跨站 SSO 的目标路径和编码后的 return 均由对端定义。
			if key == "Location" {
				target, err := url.Parse(v)
				if err != nil || (target.Host != "" && !strings.EqualFold(target.Host, entryHost)) {
					resp.Header.Add(key, v)
					continue
				}
			}
			resp.Header.Add(key, string(rewriteAdminPathsInBody([]byte(v))))
		}
	}
	ct := strings.ToLower(resp.Header.Get("Content-Type"))
	if resp.Body == nil || (!strings.Contains(ct, "text/html") && !strings.Contains(ct, "json") && !strings.Contains(ct, "text/plain")) {
		return
	}
	if resp.Header.Get("Content-Encoding") != "" {
		return
	}
	body, err := io.ReadAll(io.LimitReader(resp.Body, htmlRewriteMaxBytes+1))
	_ = resp.Body.Close()
	if err != nil || int64(len(body)) > htmlRewriteMaxBytes {
		resp.Body = io.NopCloser(bytes.NewReader(body))
		return
	}
	body = rewriteAdminPathsInBody(body)
	resp.Body = io.NopCloser(bytes.NewReader(body))
	resp.ContentLength = int64(len(body))
	resp.Header.Del("Content-Length")
}

// mintVguardAfterSSOEstablish：establish 成功（3xx + wordpress_logged_in cookie）时签发 vguard_ok。
func mintVguardAfterSSOEstablish(resp *http.Response, s snapshot, https bool) {
	if resp == nil || resp.StatusCode < 300 || resp.StatusCode >= 400 {
		return
	}
	found := false
	for _, c := range resp.Header.Values("Set-Cookie") {
		if strings.Contains(strings.ToLower(c), "wordpress_logged_in") {
			found = true
			break
		}
	}
	if !found {
		return
	}
	token, err := pow.SignToken(s.vg.Secret, pow.PurposeVerified, "sso", s.vg.TTLSec, time.Now())
	if err != nil {
		return
	}
	resp.Header.Add("Set-Cookie", visitorCookie(s.vg.CookieName, token, s.vg.TTLSec+86400, https))
}
