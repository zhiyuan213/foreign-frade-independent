package guard

import (
	"net/http"
	"net/url"
	"strings"

	"rrs/internal/collector"
)

// secureResponse 在首次写头时补齐基础安全响应头（不覆盖上游已有值）。
type secureResponse struct {
	http.ResponseWriter
	https bool
	wrote bool
}

func wrapSecureResponse(w http.ResponseWriter, https bool) *secureResponse {
	return &secureResponse{ResponseWriter: w, https: https}
}

func (s *secureResponse) WriteHeader(code int) {
	if !s.wrote {
		s.wrote = true
		applySecurityHeaders(s.Header(), s.https)
	}
	s.ResponseWriter.WriteHeader(code)
}

func (s *secureResponse) Write(b []byte) (int, error) {
	if !s.wrote {
		s.WriteHeader(http.StatusOK)
	}
	return s.ResponseWriter.Write(b)
}

func applySecurityHeaders(h http.Header, https bool) {
	if https && h.Get("Strict-Transport-Security") == "" {
		h.Set("Strict-Transport-Security", "max-age=31536000; includeSubDomains")
	}
	if h.Get("X-Content-Type-Options") == "" {
		h.Set("X-Content-Type-Options", "nosniff")
	}
	if h.Get("Referrer-Policy") == "" {
		h.Set("Referrer-Policy", "strict-origin-when-cross-origin")
	}
	if h.Get("X-Frame-Options") == "" {
		h.Set("X-Frame-Options", "SAMEORIGIN")
	}
}

// clientCameOverHTTP 仅在边缘显式声明客户端为 HTTP 时为 true。
// 无 X-Forwarded-Proto 的本机/单测请求不会被误 301。
func clientCameOverHTTP(r *http.Request, feat *collector.Features) bool {
	if feat == nil || feat.Proto != "http" {
		return false
	}
	values := r.Header.Values("X-Forwarded-Proto")
	if len(values) == 0 {
		return false
	}
	return strings.EqualFold(strings.TrimSpace(values[0]), "http")
}

func redirectToHTTPS(w http.ResponseWriter, r *http.Request) {
	host := r.Host
	if host == "" {
		host = r.Header.Get("Host")
	}
	if host == "" {
		http.Error(w, "missing host", http.StatusBadRequest)
		return
	}
	target := url.URL{
		Scheme:   "https",
		Host:     host,
		Path:     r.URL.Path,
		RawQuery: r.URL.RawQuery,
	}
	w.Header().Set("Location", target.String())
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(http.StatusMovedPermanently)
}
