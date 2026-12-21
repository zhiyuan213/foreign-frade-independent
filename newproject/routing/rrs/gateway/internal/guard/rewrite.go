package guard

import (
	"bytes"
	"compress/gzip"
	"io"
	"net/http"
	"strings"
)

// htmlRewriteMaxBytes 是参与重写的响应体上限；超过则原样透传（不破坏页面）。
const htmlRewriteMaxBytes int64 = 16 << 20 // 16 MiB

// 重写占位符：先把各源站绝对 URL 替换成占位符，最后统一替换为入口 origin。
// 这样入口域名本身出现在 hosts 里时，不会出现 “https:” 前缀被二次替换成
// “https:https://entry/...” 的坏链。
const (
	originSentinelPlain   = "\x00rrs-origin\x00"
	originSentinelEscaped = "\x00rrs-origin-esc\x00"
	originSentinelEncoded = "\x00rrs-origin-enc\x00"
)

// limitUpstreamAcceptEncoding 在开启 HTML 重写时限制回源压缩协商。
// 浏览器常发 br/zstd，若原样转给上游，响应可能是 brotli/zstd，
// 而重写逻辑只解 gzip/明文，会导致绝对 URL 原样透传（暴露源站域名）。
// 仅允许 gzip，使 ModifyResponse 总能解压并重写。
func limitUpstreamAcceptEncoding(h http.Header) {
	if h == nil {
		return
	}
	h.Set("Accept-Encoding", "gzip")
}

// stripCloudflareClientHeaders 去掉入站 Cloudflare 客户端识别头，避免回源到
// 另一个橙云主机名时触发「DNS points to prohibited IP」。
func stripCloudflareClientHeaders(h http.Header) {
	if h == nil {
		return
	}
	for _, k := range []string{
		"CF-Connecting-IP",
		"CF-Ray",
		"CF-Visitor",
		"CF-IPCountry",
		"CF-Device-Type",
		"CF-EW-Via",
		"True-Client-IP",
		"CDN-Loop",
	} {
		h.Del(k)
	}
}

// rewriteHTMLResponse 在 ModifyResponse 中处理可改写的响应：
// 把 hosts 里每个域名的绝对 URL（https/http/协议相对、JS 转义斜杠、
// percent-encoding）替换为网关入口 origin，并同步改写 Link / Location 头。
// 覆盖 text/html、text/css、text/plain（robots.txt）、XML sitemap、
// 与 JSON（application/json、+json），使资源与 SEO 文件都走同源、不暴露真实源站。
// gzip 响应先解压再重写。
func rewriteHTMLResponse(resp *http.Response, hosts []string, origin string, maxBytes int64) error {
	if resp == nil || len(hosts) == 0 || origin == "" {
		return nil
	}

	rewriteResponseHeaders(resp.Header, hosts, origin)

	if resp.Body == nil {
		return nil
	}
	ct := strings.ToLower(resp.Header.Get("Content-Type"))
	if !rewritableContentType(ct) {
		return nil
	}

	ce := strings.ToLower(resp.Header.Get("Content-Encoding"))
	var body []byte
	switch ce {
	case "gzip":
		zr, err := gzip.NewReader(resp.Body)
		if err != nil {
			return err
		}
		body, err = io.ReadAll(io.LimitReader(zr, maxBytes+1))
		_ = zr.Close()
		if err != nil {
			return err
		}
		if int64(len(body)) <= maxBytes {
			body = rewriteHTMLBody(body, hosts, origin)
		}
		// 解压后必须去掉编码标记，否则客户端会按 gzip 解码明文而报错。
		resp.Header.Del("Content-Encoding")
		resp.Header.Del("Content-MD5")
	case "":
		b, err := io.ReadAll(io.LimitReader(resp.Body, maxBytes+1))
		if err != nil {
			return err
		}
		body = b
		if int64(len(body)) <= maxBytes {
			body = rewriteHTMLBody(body, hosts, origin)
		}
	default:
		// 未知/其他编码（br 等）不重写体，但仍已改写头。
		return nil
	}

	resp.Body = io.NopCloser(bytes.NewReader(body))
	resp.ContentLength = int64(len(body))
	resp.Header.Del("Content-Length")
	// robots/sitemap 等被改写后禁止长缓存，避免边缘继续吐旧的皮站域名。
	if seoDocumentContentType(ct) {
		resp.Header.Set("Cache-Control", "private, no-cache, must-revalidate")
		resp.Header.Del("Expires")
		resp.Header.Del("Age")
	}
	return nil
}

func seoDocumentContentType(ct string) bool {
	return strings.Contains(ct, "text/plain") ||
		strings.Contains(ct, "application/xml") ||
		strings.Contains(ct, "text/xml") ||
		strings.Contains(ct, "+xml")
}

func rewritableContentType(ct string) bool {
	if strings.Contains(ct, "text/html") {
		return true
	}
	// CSS 里的 url()/绝对资源地址也要改成入口同源，否则字体、背景图会跨域。
	if strings.Contains(ct, "text/css") {
		return true
	}
	// robots.txt（Sitemap: https://b-host/...）必须改写，否则入口域直接暴露皮站。
	if strings.Contains(ct, "text/plain") {
		return true
	}
	// WordPress / 通用 sitemap（application/xml、text/xml、image/svg+xml 等 +xml）
	if strings.Contains(ct, "application/xml") || strings.Contains(ct, "text/xml") || strings.Contains(ct, "+xml") {
		return true
	}
	if strings.Contains(ct, "application/json") {
		return true
	}
	// application/ld+json、application/problem+json 等
	if strings.Contains(ct, "+json") {
		return true
	}
	return false
}

// stripUpstreamFingerprintHeaders 去掉上游技术指纹头（与 html 重写无关，代理响应一律剥离）。
func stripUpstreamFingerprintHeaders(h http.Header) {
	if h == nil {
		return
	}
	h.Del("X-Powered-By")
	h.Del("X-AspNet-Version")
	h.Del("X-AspNetMvc-Version")
}

// rewriteResponseHeaders 改写可能泄露源站域名的响应头。
func rewriteResponseHeaders(h http.Header, hosts []string, origin string) {
	if h == nil {
		return
	}
	for _, key := range []string{"Link", "Location"} {
		vals := h.Values(key)
		if len(vals) == 0 {
			continue
		}
		out := make([]string, len(vals))
		for i, v := range vals {
			out[i] = string(rewriteHTMLBody([]byte(v), hosts, origin))
		}
		h.Del(key)
		for _, v := range out {
			h.Add(key, v)
		}
	}
}

// originHost 返回 origin 的 host 部分（小写），用于跳过“自己替换自己”。
func originHost(origin string) string {
	rest := origin
	if i := strings.Index(rest, "://"); i >= 0 {
		rest = rest[i+3:]
	}
	if i := strings.IndexAny(rest, "/?#"); i >= 0 {
		rest = rest[:i]
	}
	return strings.ToLower(strings.TrimSpace(rest))
}

// rewriteHTMLBody 把 hosts 中每个域名的 https/http/协议相对绝对 URL
// 替换为 origin。实现上先用占位符收拢所有命中，最后统一写成 origin，
// 避免同一段文本被多个 host 规则反复替换（曾导致 https:https:// 坏链）。
//
// 同时处理：
//   - JS 内联配置里的转义斜杠形式（"https:\/\/host\/..."）
//   - URL 参数内的 percent-encoding（https%3A%2F%2Fhost）
func rewriteHTMLBody(body []byte, hosts []string, origin string) []byte {
	if len(hosts) == 0 || origin == "" {
		return body
	}
	skip := originHost(origin)
	escapedOrigin := strings.ReplaceAll(origin, "/", `\/`)
	// origin 形如 https://shop.example.com → https%3A%2F%2Fshop.example.com
	encodedOrigin := strings.ReplaceAll(strings.ReplaceAll(origin, ":", "%3A"), "/", "%2F")
	for _, h := range hosts {
		h = strings.ToLower(strings.TrimSpace(h))
		h = strings.TrimSuffix(strings.TrimPrefix(h, "https://"), "/")
		h = strings.TrimSuffix(strings.TrimPrefix(h, "http://"), "/")
		if h == "" || h == skip {
			// 入口自己的域名无需改写：原文已经指向入口，改写反而会破坏 prefix。
			continue
		}
		// JS/JSON 转义形式（先于明文处理，二者互不干扰）
		body = bytes.ReplaceAll(body, []byte("https:\\/\\/"+h), []byte(originSentinelEscaped))
		body = bytes.ReplaceAll(body, []byte("http:\\/\\/"+h), []byte(originSentinelEscaped))
		body = bytes.ReplaceAll(body, []byte("\\/\\/"+h), []byte(originSentinelEscaped))
		// percent-encoding（oembed 等 URL 参数）
		body = bytes.ReplaceAll(body, []byte("https%3A%2F%2F"+h), []byte(originSentinelEncoded))
		body = bytes.ReplaceAll(body, []byte("http%3A%2F%2F"+h), []byte(originSentinelEncoded))
		// 明文形式：先绝对 URL，再协议相对，命中后统一变占位符。
		body = bytes.ReplaceAll(body, []byte("https://"+h), []byte(originSentinelPlain))
		body = bytes.ReplaceAll(body, []byte("http://"+h), []byte(originSentinelPlain))
		body = bytes.ReplaceAll(body, []byte("//"+h), []byte(originSentinelPlain))
	}
	body = bytes.ReplaceAll(body, []byte(originSentinelEscaped), []byte(escapedOrigin))
	body = bytes.ReplaceAll(body, []byte(originSentinelEncoded), []byte(encodedOrigin))
	body = bytes.ReplaceAll(body, []byte(originSentinelPlain), []byte(origin))
	return body
}
