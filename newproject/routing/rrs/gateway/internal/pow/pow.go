// Package pow 实现 HMAC 签名 cookie 与 SHA-256 PoW 校验。
package pow

import (
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/base64"
	"encoding/hex"
	"errors"
	"math"
	"regexp"
	"strconv"
	"strings"
	"time"
)

var b64 = base64.URLEncoding.WithPadding(base64.NoPadding)

// Purpose 标记令牌用途，签名覆盖用途，验证时必须与调用方期望一致。
type Purpose string

const (
	PurposeChallenge Purpose = "challenge"
	PurposeVerified  Purpose = "verified"
	PurposeFailed    Purpose = "failed"
	// PurposeTikTokPass 是「TikTok 渠道已过门」凭证，与 challenge/verified/failed
	// 完全隔离：它只表示该浏览器曾以有效 ttclid（或已验证身份）进入过 A 站。
	PurposeTikTokPass Purpose = "tiktok_pass"
)

func validPurpose(purpose Purpose) bool {
	return purpose == PurposeChallenge || purpose == PurposeVerified ||
		purpose == PurposeFailed || purpose == PurposeTikTokPass
}

// SignToken 生成 base64url("v1|purpose|payload|exp|hmacsha256hex")。
func SignToken(secret string, purpose Purpose, payload string, ttlSec int64, now time.Time) (string, error) {
	if !validPurpose(purpose) || payload == "" || strings.Contains(payload, "|") {
		return "", errors.New("invalid token purpose or payload")
	}
	if ttlSec <= 0 || now.Unix() > math.MaxInt64-ttlSec {
		return "", errors.New("invalid token lifetime")
	}
	exp := now.Unix() + ttlSec
	data := "v1|" + string(purpose) + "|" + payload + "|" + strconv.FormatInt(exp, 10)
	mac := hmacSHA256(secret, data)
	plain := data + "|" + mac
	return b64.EncodeToString([]byte(plain)), nil
}

// VerifyToken 严格校验版本、用途、签名与有效期；旧格式或失败返回 ""。
func VerifyToken(secret string, purpose Purpose, token string, now time.Time) string {
	if token == "" || !validPurpose(purpose) {
		return ""
	}
	raw, err := b64.DecodeString(token)
	if err != nil {
		return ""
	}
	// 第六段足以识别多余字段，避免按恶意分隔符数量分配切片。
	parts := strings.SplitN(string(raw), "|", 6)
	if len(parts) != 5 || parts[0] != "v1" || parts[1] != string(purpose) || parts[2] == "" {
		return ""
	}
	payload, expStr, sig := parts[2], parts[3], parts[4]
	exp, err := strconv.ParseInt(expStr, 10, 64)
	if err != nil {
		return ""
	}
	data := strings.Join(parts[:4], "|")
	expected := hmacSHA256(secret, data)
	if subtle.ConstantTimeCompare([]byte(expected), []byte(sig)) != 1 {
		return ""
	}
	if now.Unix() >= exp {
		return ""
	}
	return payload
}

func hmacSHA256(secret, data string) string {
	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write([]byte(data))
	return hex.EncodeToString(mac.Sum(nil))
}

var nonceRe = regexp.MustCompile(`^[0-9a-fA-F]{1,64}$`)

// FormatChallengePayload 把难度写入挑战令牌 payload，供校验回调按签发时难度校验。
// 格式：d{difficulty}:{16-hex}，difficulty ∈ [1,8]，payload 不含 '|'。
func FormatChallengePayload(difficulty int) (string, error) {
	if difficulty < 1 || difficulty > 8 {
		return "", errors.New("invalid challenge difficulty")
	}
	return "d" + strconv.Itoa(difficulty) + ":" + RandomHex(8), nil
}

// ParseChallengeDifficulty 从挑战 payload 解析签发时难度；格式不符返回 false。
func ParseChallengeDifficulty(payload string) (int, bool) {
	if payload == "" || payload[0] != 'd' {
		return 0, false
	}
	colon := strings.IndexByte(payload, ':')
	if colon < 2 {
		return 0, false
	}
	diff, err := strconv.Atoi(payload[1:colon])
	if err != nil || diff < 1 || diff > 8 {
		return 0, false
	}
	if colon+1 >= len(payload) {
		return 0, false
	}
	return diff, true
}

// CheckPow 校验 SHA-256(seed+nonce) 的 hex 前缀有 difficulty 个 '0'。
func CheckPow(seed, nonce string, difficulty int) bool {
	if nonce == "" {
		return false
	}
	if !nonceRe.MatchString(nonce) {
		return false
	}
	sum := sha256.Sum256([]byte(seed + nonce))
	hexStr := hex.EncodeToString(sum[:])
	prefix := ""
	for i := 0; i < difficulty; i++ {
		prefix += "0"
	}
	return len(hexStr) >= difficulty && hexStr[:difficulty] == prefix
}

// RandomHex 生成 n 字节随机 hex 字符串（2n 字符）。
func RandomHex(n int) string {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

// SHA256Hex 工具。
func SHA256Hex(s string) string {
	sum := sha256.Sum256([]byte(s))
	return hex.EncodeToString(sum[:])
}
