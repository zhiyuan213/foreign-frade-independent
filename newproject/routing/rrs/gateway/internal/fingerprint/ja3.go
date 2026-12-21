// Package fingerprint 实现 L2 TLS ClientHello 指纹计算与分类。
package fingerprint

import (
	"crypto/md5"
	"crypto/tls"
	"encoding/hex"
	"fmt"
	"strconv"
	"strings"
)

// JA3String 按 JA3 规范拼接：
//
//	SSLVersion,CipherSuiteList,ExtensionList,EllipticCurveList,EllipticCurvePointFormatList
//
// 各列表内用 "-" 连接。
func JA3String(chi *tls.ClientHelloInfo) string {
	ver := 0
	if len(chi.SupportedVersions) > 0 {
		ver = int(chi.SupportedVersions[0])
	}
	ciphers := make([]string, len(chi.CipherSuites))
	for i, c := range chi.CipherSuites {
		ciphers[i] = strconv.Itoa(int(c))
	}
	exts := make([]string, len(chi.Extensions))
	for i, e := range chi.Extensions {
		exts[i] = strconv.Itoa(int(e))
	}
	curves := make([]string, len(chi.SupportedCurves))
	for i, c := range chi.SupportedCurves {
		curves[i] = strconv.Itoa(int(c))
	}
	points := make([]string, len(chi.SupportedPoints))
	for i, p := range chi.SupportedPoints {
		points[i] = strconv.Itoa(int(p))
	}
	return strings.Join([]string{
		strconv.Itoa(ver),
		strings.Join(ciphers, "-"),
		strings.Join(exts, "-"),
		strings.Join(curves, "-"),
		strings.Join(points, "-"),
	}, ",")
}

// JA3Hash 返回 JA3 字符串的 MD5 hex。
func JA3Hash(chi *tls.ClientHelloInfo) string {
	s := JA3String(chi)
	sum := md5.Sum([]byte(s))
	return hex.EncodeToString(sum[:])
}

// FormatCipherSuiteList 调试用。
func FormatCipherSuiteList(cs []uint16) string {
	parts := make([]string, len(cs))
	for i, c := range cs {
		parts[i] = fmt.Sprintf("0x%04x", c)
	}
	return strings.Join(parts, ",")
}
