// Package collector 从 *http.Request 抽取 L1 访客特征。
package collector

import (
	"net/http"
	"net/url"
	"strings"
)

type Features struct {
	Method         string
	Path           string
	IP             string
	Proto          string
	UA             string
	Headers        http.Header
	Cookies        map[string]string
	SecFetch       SecFetch
	HasSecFetch    bool
	Accept         string
	AcceptLanguage string
	Referer        string
	// Query 是已解析的查询串（ttclid / utm_source 等渠道信号）。
	// 仅用于识别与诊断，不参与 sticky 键，避免每次广告点击拆出独立缓存。
	Query url.Values
	// RemoteAddr 记录 TCP 对端地址（用于 X-Forwarded-For 拼接）
	RemoteAddr string
}

type SecFetch struct {
	Dest string
	Mode string
	Site string
	User string
}

func ParseCookies(header string) map[string]string {
	out := map[string]string{}
	if header == "" {
		return out
	}
	for _, part := range strings.Split(header, ";") {
		i := strings.IndexByte(part, '=')
		if i == -1 {
			continue
		}
		k := strings.TrimSpace(part[:i])
		v := strings.TrimSpace(part[i+1:])
		if k != "" {
			out[k] = v
		}
	}
	return out
}

func Collect(r *http.Request) *Features {
	return (&Policy{}).Collect(r)
}

func (p *Policy) Collect(r *http.Request) *Features {
	peer := peerIP(r.RemoteAddr)
	ip := p.clientIP(peer, r.Header)
	client, remote := "", ""
	if ip.IsValid() {
		client = ip.String()
	}
	if peer.IsValid() {
		remote = peer.String()
	}

	path := r.URL.Path
	if path == "" {
		path = "/"
	}

	sf := SecFetch{
		Dest: r.Header.Get("Sec-Fetch-Dest"),
		Mode: r.Header.Get("Sec-Fetch-Mode"),
		Site: r.Header.Get("Sec-Fetch-Site"),
		User: r.Header.Get("Sec-Fetch-User"),
	}
	hasSF := sf.Dest != "" || sf.Mode != "" || sf.Site != ""

	return &Features{
		Method:         strings.ToUpper(r.Method),
		Path:           path,
		IP:             client,
		Proto:          p.protocol(r, peer),
		UA:             r.UserAgent(),
		Headers:        r.Header,
		Cookies:        ParseCookies(r.Header.Get("Cookie")),
		SecFetch:       sf,
		HasSecFetch:    hasSF,
		Accept:         r.Header.Get("Accept"),
		AcceptLanguage: r.Header.Get("Accept-Language"),
		Referer:        r.Referer(),
		Query:          r.URL.Query(),
		RemoteAddr:     remote,
	}
}

// IsPageNavigation identifies safe HTML navigations; it never uses a filename to grant access.
func (f *Features) IsPageNavigation() bool {
	return (f.Method == "GET" || f.Method == "HEAD") &&
		(f.SecFetch.Dest == "document" || f.SecFetch.Dest == "iframe" ||
			(f.SecFetch.Dest == "" && strings.Contains(strings.ToLower(f.Accept), "text/html")))
}

// IsStaticResource only separates accounting for browser subresource requests.
func (f *Features) IsStaticResource() bool {
	if f.Method != "GET" && f.Method != "HEAD" {
		return false
	}
	switch f.SecFetch.Dest {
	case "script", "style", "image", "font", "audio", "video", "track":
		return true
	}
	return false
}
