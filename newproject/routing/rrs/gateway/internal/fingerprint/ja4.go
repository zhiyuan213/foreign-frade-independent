package fingerprint

import (
	"crypto/sha256"
	"crypto/tls"
	"encoding/hex"
	"sort"
	"strconv"
	"strings"
)

// JA4 简化实现（foxio/ja4 规范风格）：
//
//	t<tlsver><sni><ciphercount><alpn>_<ciphers_hash>_<extensions_hash>
//
// 示例：t13d15h2_8daaf6152771_02713d6af862
//   - t        : TCP 传输
//   - 13       : 最高 TLS 版本（1.3 → "13"，1.2 → "12"）
//   - d        : 有 SNI（domain）；无 SNI 用 "i"
//   - 15       : cipher suite 个数（两位十进制，截断到 99）
//   - h2       : 第一个 ALPN 协商结果（h2 / http1 / 空）
//   - 后两段    : cipher 列表、extension 列表排序后 SHA-256 前 12 hex
//
// Go 的 tls.ClientHelloInfo 不暴露完整 extension 列表，C 段用
// CurveIDs + SupportedPoints 拼出的稳定序列代替。
func JA4(chi *tls.ClientHelloInfo) string {
	ver := uint16(0)
	if len(chi.SupportedVersions) > 0 {
		ver = chi.SupportedVersions[0]
	}
	verTag := "00"
	switch ver {
	case tls.VersionTLS13:
		verTag = "13"
	case tls.VersionTLS12:
		verTag = "12"
	}

	sni := "i"
	if chi.ServerName != "" {
		sni = "d"
	}

	cipherCount := len(chi.CipherSuites)
	if cipherCount > 99 {
		cipherCount = 99
	}
	countTag := strconv.Itoa(cipherCount)
	if len(countTag) < 2 {
		countTag = "0" + countTag
	}

	alpnTag := ""
	if len(chi.SupportedProtos) > 0 {
		switch chi.SupportedProtos[0] {
		case "h2":
			alpnTag = "h2"
		case "http/1.1":
			alpnTag = "http1"
		default:
			alpnTag = "x"
		}
	}

	// B 段：ciphers 排序后哈希
	cs := make([]int, len(chi.CipherSuites))
	for i, c := range chi.CipherSuites {
		cs[i] = int(c)
	}
	sort.Ints(cs)
	csParts := make([]string, len(cs))
	for i, c := range cs {
		csParts[i] = strconv.Itoa(c)
	}
	csHash := shortHash(strings.Join(csParts, "-"))

	// C 段：extensions 列表排序后哈希
	exts := make([]int, len(chi.Extensions))
	for i, e := range chi.Extensions {
		exts[i] = int(e)
	}
	sort.Ints(exts)
	extParts := make([]string, len(exts))
	for i, e := range exts {
		extParts[i] = strconv.Itoa(e)
	}
	extHash := shortHash(strings.Join(extParts, "-"))

	return "t" + verTag + sni + countTag + alpnTag + "_" + csHash + "_" + extHash
}

func shortHash(s string) string {
	sum := sha256.Sum256([]byte(s))
	return hex.EncodeToString(sum[:])[:12]
}
