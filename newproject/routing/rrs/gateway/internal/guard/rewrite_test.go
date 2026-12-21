package guard

import (
	"bytes"
	"compress/gzip"
	"io"
	"net/http"
	"strings"
	"testing"
)

func TestLimitUpstreamAcceptEncoding(t *testing.T) {
	h := http.Header{}
	h.Set("Accept-Encoding", "gzip, deflate, br, zstd")
	limitUpstreamAcceptEncoding(h)
	if got := h.Get("Accept-Encoding"); got != "gzip" {
		t.Fatalf("Accept-Encoding=%q want gzip (strip br/zstd so HTML rewrite can run)", got)
	}
}

func TestStripUpstreamFingerprintHeaders(t *testing.T) {
	h := http.Header{}
	h.Set("X-Powered-By", "PHP/8.3.36")
	h.Set("X-AspNet-Version", "4.0.30319")
	h.Set("Content-Type", "text/html")
	stripUpstreamFingerprintHeaders(h)
	if h.Get("X-Powered-By") != "" || h.Get("X-AspNet-Version") != "" {
		t.Fatalf("fingerprint headers still present: %v", h)
	}
	if h.Get("Content-Type") != "text/html" {
		t.Fatal("unrelated header must remain")
	}
}

func TestRewriteHTMLBody(t *testing.T) {
	cases := []struct {
		name   string
		body   string
		hosts  []string
		origin string
		want   string
	}{
		{
			name:   "https absolute replaced",
			body:   `<script type="module" src="https://origin-a.example.com/wp-content/themes/x/app.js"></script><a href="https://origin-a.example.com/about">about</a>`,
			hosts:  []string{"origin-a.example.com"},
			origin: "https://shop.origin.example.com",
			want:   `<script type="module" src="https://shop.origin.example.com/wp-content/themes/x/app.js"></script><a href="https://shop.origin.example.com/about">about</a>`,
		},
		{
			name:   "http and protocol-relative replaced",
			body:   `src="http://origin-a.example.com/a.png" href="//origin-a.example.com/b"`,
			hosts:  []string{"origin-a.example.com"},
			origin: "https://shop.origin.example.com",
			want:   `src="https://shop.origin.example.com/a.png" href="https://shop.origin.example.com/b"`,
		},
		{
			name:   "multiple site domains replaced",
			body:   `https://origin-a.example.com/x https://www.public-a.example.com/y`,
			hosts:  []string{"origin-a.example.com", "www.public-a.example.com"},
			origin: "https://shop.origin.example.com",
			want:   `https://shop.origin.example.com/x https://shop.origin.example.com/y`,
		},
		{
			name:   "unrelated host untouched",
			body:   `<link href="https://fonts.googleapis.com/css2?x">`,
			hosts:  []string{"origin-a.example.com"},
			origin: "https://shop.origin.example.com",
			want:   `<link href="https://fonts.googleapis.com/css2?x">`,
		},
		{
			name:   "empty hosts no-op",
			body:   `https://origin-a.example.com/x`,
			hosts:  []string{},
			origin: "https://shop.origin.example.com",
			want:   `https://origin-a.example.com/x`,
		},
		{
			name:   "js escaped slash replaced",
			body:   `window.OZ_STORE={"cartApi":"https:\/\/origin-a.example.com\/wp-json\/wc\/store\/v1\/cart","assetUrl":"https:\/\/origin-a.example.com\/wp-content\/themes\/x\/assets\/"};`,
			hosts:  []string{"origin-a.example.com"},
			origin: "https://shop.origin.example.com",
			want:   `window.OZ_STORE={"cartApi":"https:\/\/shop.origin.example.com\/wp-json\/wc\/store\/v1\/cart","assetUrl":"https:\/\/shop.origin.example.com\/wp-content\/themes\/x\/assets\/"};`,
		},
		{
			name:   "js escaped http and protocol-relative replaced",
			body:   `a="http:\/\/origin-a.example.com\/x" b="\/\/origin-a.example.com\/y"`,
			hosts:  []string{"origin-a.example.com"},
			origin: "https://shop.origin.example.com",
			want:   `a="https:\/\/shop.origin.example.com\/x" b="https:\/\/shop.origin.example.com\/y"`,
		},
		{
			name:   "js escaped unrelated host untouched",
			body:   `"cdn":"https:\/\/cdn.example.net\/lib.js"`,
			hosts:  []string{"origin-a.example.com"},
			origin: "https://shop.origin.example.com",
			want:   `"cdn":"https:\/\/cdn.example.net\/lib.js"`,
		},
		{
			name:   "percent-encoded https replaced",
			body:   `<link rel="alternate" href="https://shop.origin.example.com/wp-json/oembed/1.0/embed?url=https%3A%2F%2Forigin-a.example.com%2F" />`,
			hosts:  []string{"origin-a.example.com"},
			origin: "https://shop.origin.example.com",
			want:   `<link rel="alternate" href="https://shop.origin.example.com/wp-json/oembed/1.0/embed?url=https%3A%2F%2Fshop.origin.example.com%2F" />`,
		},
		{
			name:   "percent-encoded http replaced",
			body:   `url=http%3A%2F%2Forigin-a.example.com%2Fabout`,
			hosts:  []string{"origin-a.example.com"},
			origin: "https://shop.origin.example.com",
			want:   `url=https%3A%2F%2Fshop.origin.example.com%2Fabout`,
		},
		{
			// 回归：入口域名本身出现在 hosts（siteDomains）时，协议相对规则
			// 曾把 “https://entry/...” 二次替换成 “https:https://entry/...”。
			name:   "entry host in hosts not double-rewritten",
			body:   `<script src="https://legacy-b.example.com/app.js"></script><img src="https://shop.legacy-b.example.com/a.png">`,
			hosts:  []string{"legacy-b.example.com", "shop.legacy-b.example.com"},
			origin: "https://shop.legacy-b.example.com",
			want:   `<script src="https://shop.legacy-b.example.com/app.js"></script><img src="https://shop.legacy-b.example.com/a.png">`,
		},
		{
			name:   "protocol-relative entry host left intact",
			body:   `href="//shop.legacy-b.example.com/cart/"`,
			hosts:  []string{"shop.legacy-b.example.com"},
			origin: "https://shop.legacy-b.example.com",
			want:   `href="//shop.legacy-b.example.com/cart/"`,
		},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			got := string(rewriteHTMLBody([]byte(c.body), c.hosts, c.origin))
			if got != c.want {
				t.Fatalf("got %q want %q", got, c.want)
			}
		})
	}
}

func TestRewriteHTMLResponse(t *testing.T) {
	// 非可改写类型不改动
	resp := &http.Response{
		Header: http.Header{"Content-Type": {"application/javascript"}},
		Body:   io.NopCloser(bytes.NewReader([]byte(`var a="https://origin-a.example.com/x";`))),
	}
	if err := rewriteHTMLResponse(resp, []string{"origin-a.example.com"}, "https://shop.origin.example.com", 1<<20); err != nil {
		t.Fatal(err)
	}
	got, _ := io.ReadAll(resp.Body)
	if !strings.Contains(string(got), "https://origin-a.example.com/x") {
		t.Fatalf("non-rewritable must pass through unchanged, got %s", got)
	}

	// robots.txt：Sitemap 指向皮站 → 入口域
	resp = &http.Response{
		Header: http.Header{"Content-Type": {"text/plain; charset=utf-8"}},
		Body:   io.NopCloser(bytes.NewReader([]byte("User-agent: *\nDisallow: /wp-admin/\n\nSitemap: https://public-b.example.com/wp-sitemap.xml\n"))),
	}
	if err := rewriteHTMLResponse(resp, []string{"public-b.example.com"}, "https://public-a.example.com", 1<<20); err != nil {
		t.Fatal(err)
	}
	got, _ = io.ReadAll(resp.Body)
	wantRobots := "User-agent: *\nDisallow: /wp-admin/\n\nSitemap: https://public-a.example.com/wp-sitemap.xml\n"
	if string(got) != wantRobots {
		t.Fatalf("robots rewrite got %q want %q", got, wantRobots)
	}

	// sitemap XML：loc / xsl 指向皮站 → 入口域
	resp = &http.Response{
		Header: http.Header{"Content-Type": {"application/xml; charset=UTF-8"}},
		Body: io.NopCloser(bytes.NewReader([]byte(
			`<?xml-stylesheet type="text/xsl" href="https://public-b.example.com/wp-sitemap-index.xsl" ?>` +
				`<sitemapindex><sitemap><loc>https://public-b.example.com/wp-sitemap-posts-page-1.xml</loc></sitemap></sitemapindex>`,
		))),
	}
	if err := rewriteHTMLResponse(resp, []string{"public-b.example.com"}, "https://public-a.example.com", 1<<20); err != nil {
		t.Fatal(err)
	}
	got, _ = io.ReadAll(resp.Body)
	if strings.Contains(string(got), "public-b.example.com") {
		t.Fatalf("sitemap still leaks peer host: %s", got)
	}
	if !strings.Contains(string(got), "https://public-a.example.com/wp-sitemap-posts-page-1.xml") {
		t.Fatalf("sitemap loc not rewritten: %s", got)
	}

	// HTML 重写
	resp = &http.Response{
		Header:        http.Header{"Content-Type": {"text/html; charset=utf-8"}},
		Body:          io.NopCloser(bytes.NewReader([]byte(`<script src="https://origin-a.example.com/app.js"></script>`))),
		ContentLength: 48,
	}
	if err := rewriteHTMLResponse(resp, []string{"origin-a.example.com"}, "https://shop.origin.example.com", 1<<20); err != nil {
		t.Fatal(err)
	}
	got, _ = io.ReadAll(resp.Body)
	want := `<script src="https://shop.origin.example.com/app.js"></script>`
	if string(got) != want {
		t.Fatalf("html rewrite got %q want %q", got, want)
	}
	if resp.Header.Get("Content-Length") != "" || resp.ContentLength != int64(len(want)) {
		t.Fatalf("content-length must be refreshed: header=%q cl=%d", resp.Header.Get("Content-Length"), resp.ContentLength)
	}

	// gzip HTML 解压重写
	var gz bytes.Buffer
	zw := gzip.NewWriter(&gz)
	_, _ = zw.Write([]byte(`<img src="https://origin-a.example.com/i.png">`))
	_ = zw.Close()
	resp = &http.Response{
		Header:        http.Header{"Content-Type": {"text/html"}, "Content-Encoding": {"gzip"}},
		Body:          io.NopCloser(bytes.NewReader(gz.Bytes())),
		ContentLength: int64(gz.Len()),
	}
	if err := rewriteHTMLResponse(resp, []string{"origin-a.example.com"}, "https://shop.origin.example.com", 1<<20); err != nil {
		t.Fatal(err)
	}
	got, _ = io.ReadAll(resp.Body)
	want = `<img src="https://shop.origin.example.com/i.png">`
	if string(got) != want {
		t.Fatalf("gzip rewrite got %q want %q", got, want)
	}
	if resp.Header.Get("Content-Encoding") != "" {
		t.Fatal("Content-Encoding must be cleared after decompress+rewrite")
	}

	// JSON 响应也重写（Store API / wp-json 内嵌绝对 URL）
	resp = &http.Response{
		Header: http.Header{"Content-Type": {"application/json; charset=UTF-8"}},
		Body:   io.NopCloser(bytes.NewReader([]byte(`{"home":"https:\/\/origin-a.example.com\/","url":"https://origin-a.example.com/shop/"}`))),
	}
	if err := rewriteHTMLResponse(resp, []string{"origin-a.example.com"}, "https://shop.origin.example.com", 1<<20); err != nil {
		t.Fatal(err)
	}
	got, _ = io.ReadAll(resp.Body)
	wantJSON := `{"home":"https:\/\/shop.origin.example.com\/","url":"https://shop.origin.example.com/shop/"}`
	if string(got) != wantJSON {
		t.Fatalf("json rewrite got %q want %q", got, wantJSON)
	}

	// CSS 也重写：主题 CSS 里的字体/背景图不能跨域到源站
	resp = &http.Response{
		Header: http.Header{"Content-Type": {"text/css"}},
		Body:   io.NopCloser(bytes.NewReader([]byte(`@font-face{src:url("https://origin-a.example.com/f.woff2")}`))),
	}
	if err := rewriteHTMLResponse(resp, []string{"origin-a.example.com"}, "https://shop.origin.example.com", 1<<20); err != nil {
		t.Fatal(err)
	}
	got, _ = io.ReadAll(resp.Body)
	want = `@font-face{src:url("https://shop.origin.example.com/f.woff2")}`
	if string(got) != want {
		t.Fatalf("css rewrite got %q want %q", got, want)
	}

	// Link / Location 响应头重写
	resp = &http.Response{
		Header: http.Header{
			"Content-Type": {"text/html"},
			"Link":         {`<https://origin-a.example.com/wp-json/>; rel="https://api.w.org/"`},
			"Location":     {"https://origin-a.example.com/cart/"},
		},
		Body: io.NopCloser(bytes.NewReader([]byte(`ok`))),
	}
	if err := rewriteHTMLResponse(resp, []string{"origin-a.example.com"}, "https://shop.origin.example.com", 1<<20); err != nil {
		t.Fatal(err)
	}
	if got := resp.Header.Get("Link"); got != `<https://shop.origin.example.com/wp-json/>; rel="https://api.w.org/"` {
		t.Fatalf("Link rewrite got %q", got)
	}
	if got := resp.Header.Get("Location"); got != "https://shop.origin.example.com/cart/" {
		t.Fatalf("Location rewrite got %q", got)
	}
}

func TestStripSpoofableFingerprintHeaders(t *testing.T) {
	h := http.Header{}
	h.Set("X-Ja3-Hash", "b32309a26951912a987530c2f1f2f9e5")
	h.Set("X-Ja4", "t12d1517h2_8daaf6152771_02713d6af862")
	h.Set("X-Ja4-Hash", "t12d1517h2_aaaa_bbbb")
	h.Set("X-H2-Fingerprint", "h2-abc")
	h.Set("User-Agent", "Mozilla/5.0 Chrome/131")
	stripSpoofableFingerprintHeaders(h)
	for _, k := range spoofableFingerprintHeaders {
		if h.Get(k) != "" {
			t.Fatalf("%s 应被剥离", k)
		}
	}
	if h.Get("User-Agent") == "" {
		t.Fatal("其它请求头不应被改动")
	}
}
