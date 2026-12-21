package control

import (
	"errors"
	"golang.org/x/net/idna"
	"net"
	"net/url"
	"strings"
)

func normalizeDomain(s string) (string, error) {
	s, err := idna.Lookup.ToASCII(strings.ToLower(strings.TrimSpace(s)))
	if err != nil {
		return "", err
	}
	if len(s) > 253 || !strings.Contains(s, ".") || net.ParseIP(s) != nil {
		return "", errors.New("域名格式无效")
	}
	for _, label := range strings.Split(s, ".") {
		if len(label) == 0 || len(label) > 63 || label[0] == '-' || label[len(label)-1] == '-' {
			return "", errors.New("域名格式无效")
		}
		for _, c := range label {
			if !(c >= 'a' && c <= 'z' || c >= '0' && c <= '9' || c == '-') {
				return "", errors.New("域名格式无效")
			}
		}
	}
	for _, suffix := range []string{".localhost", ".local", ".internal", ".test", ".invalid"} {
		if strings.HasSuffix(s, suffix) {
			return "", errors.New("不允许内部或保留域名")
		}
	}
	return s, nil
}
func validateUpstream(s string) error {
	u, err := url.Parse(s)
	if err != nil {
		return errors.New("上游 URL 无效")
	}
	if (u.Scheme != "https" && u.Scheme != "http") || u.User != nil || strings.Contains(s, "#") || u.Host == "" || (u.Port() != "" && u.Port() != "80" && u.Port() != "443") {
		return errors.New("上游仅允许公网 HTTP/HTTPS 80/443，禁止凭据和片段")
	}
	if ip := net.ParseIP(u.Hostname()); ip != nil {
		if !publicAddress(ip) {
			return errors.New("禁止内部网络上游")
		}
		return nil
	}
	_, err = normalizeDomain(u.Hostname())
	return err
}

// normalizeApplicationDomain accepts pasted website URLs for an application only.
// Upstream and bound-domain validators remain strict and retain their own semantics.
func normalizeApplicationDomain(input string) (string, error) {
	s := strings.TrimSpace(input)
	invalid := errors.New("请输入有效域名或 HTTP/HTTPS 网址，例如 example.com 或 https://example.com/；不支持账号密码或非标准端口")
	if strings.Contains(s, "://") {
		u, err := url.Parse(s)
		if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.User != nil || u.Hostname() == "" || (u.Port() != "" && u.Port() != "80" && u.Port() != "443") {
			return "", invalid
		}
		s = u.Hostname()
	}
	domain, err := normalizeDomain(s)
	if err != nil {
		return "", invalid
	}
	return domain, nil
}
