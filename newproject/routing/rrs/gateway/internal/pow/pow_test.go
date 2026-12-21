package pow

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"fmt"
	"math"
	"strings"
	"testing"
	"time"
)

func signedFixture(secret, data string) string {
	mac := hmac.New(sha256.New, []byte(secret))
	_, _ = mac.Write([]byte(data))
	return base64.RawURLEncoding.EncodeToString([]byte(data + "|" + hex.EncodeToString(mac.Sum(nil))))
}

func TestTokenRoundTripAndPurposeIsolation(t *testing.T) {
	now := time.Unix(1700000000, 0)
	for _, purpose := range []Purpose{PurposeChallenge, PurposeVerified} {
		t.Run(string(purpose), func(t *testing.T) {
			token, err := SignToken("secret", purpose, "payload", 60, now)
			if err != nil {
				t.Fatal(err)
			}
			want := signedFixture("secret", "v1|"+string(purpose)+"|payload|1700000060")
			if token != want {
				t.Fatalf("token wire format differs: got=%s want=%s", token, want)
			}
			for _, expectedPurpose := range []Purpose{PurposeChallenge, PurposeVerified, "unknown"} {
				got := VerifyToken("secret", expectedPurpose, token, now)
				if expectedPurpose == purpose {
					if got != "payload" {
						t.Fatalf("valid token rejected: %q", got)
					}
				} else if got != "" {
					t.Errorf("purpose %s accepted token for %s", expectedPurpose, purpose)
				}
			}
			if got := VerifyToken("wrong-secret", purpose, token, now); got != "" {
				t.Error("wrong secret accepted")
			}
		})
	}
}

func TestVerifyTokenRejectsInvalidFormat(t *testing.T) {
	now := time.Unix(1700000000, 0)
	cases := map[string]string{
		"legacy":          "payload|1700000060",
		"version":         "v2|challenge|payload|1700000060",
		"unknown_purpose": "v1|unknown|payload|1700000060",
		"missing_field":   "v1|challenge|1700000060",
		"extra_field":     "v1|challenge|payload|extra|1700000060",
		"empty_payload":   "v1|challenge||1700000060",
		"bad_expiry":      "v1|challenge|payload|no-time",
		"expiry_overflow": "v1|challenge|payload|9223372036854775808",
	}
	for name, data := range cases {
		t.Run(name, func(t *testing.T) {
			if got := VerifyToken("secret", PurposeChallenge, signedFixture("secret", data), now); got != "" {
				t.Fatalf("invalid format accepted: %q", got)
			}
		})
	}
	for _, token := range []string{"", "%%%", base64.RawURLEncoding.EncodeToString([]byte("v1|challenge|payload|1700000060"))} {
		if got := VerifyToken("secret", PurposeChallenge, token, now); got != "" {
			t.Errorf("malformed token accepted: %q", token)
		}
	}
	valid := signedFixture("secret", "v1|challenge|payload|1700000060")
	raw, _ := base64.RawURLEncoding.DecodeString(valid)
	tampered := strings.Replace(string(raw), "payload", "changed", 1)
	if got := VerifyToken("secret", PurposeChallenge, base64.RawURLEncoding.EncodeToString([]byte(tampered)), now); got != "" {
		t.Error("tampered payload accepted")
	}
	// 修改签名的首字符，不改变其他字段。
	parts := strings.Split(string(raw), "|")
	if parts[4][0] == '0' {
		parts[4] = "1" + parts[4][1:]
	} else {
		parts[4] = "0" + parts[4][1:]
	}
	if got := VerifyToken("secret", PurposeChallenge, base64.RawURLEncoding.EncodeToString([]byte(strings.Join(parts, "|"))), now); got != "" {
		t.Error("tampered signature accepted")
	}
	if got := VerifyToken("secret", "unknown", signedFixture("secret", "v1|unknown|payload|1700000060"), now); got != "" {
		t.Error("unknown expected purpose accepted")
	}
}

func TestVerifyTokenExpiryBoundary(t *testing.T) {
	token := signedFixture("secret", "v1|challenge|payload|1700000060")
	for _, tc := range []struct {
		ts   int64
		want string
	}{{1700000059, "payload"}, {1700000060, ""}, {1700000061, ""}} {
		if got := VerifyToken("secret", PurposeChallenge, token, time.Unix(tc.ts, 0)); got != tc.want {
			t.Errorf("time=%d got=%q want=%q", tc.ts, got, tc.want)
		}
	}
}

func TestChallengePayloadRoundTrip(t *testing.T) {
	for _, diff := range []int{1, 3, 8} {
		payload, err := FormatChallengePayload(diff)
		if err != nil {
			t.Fatalf("diff=%d: %v", diff, err)
		}
		got, ok := ParseChallengeDifficulty(payload)
		if !ok || got != diff {
			t.Fatalf("diff=%d payload=%q got=%d ok=%v", diff, payload, got, ok)
		}
		if !strings.HasPrefix(payload, fmt.Sprintf("d%d:", diff)) {
			t.Fatalf("payload=%q missing difficulty prefix", payload)
		}
	}
}

func TestParseChallengeDifficultyRejects(t *testing.T) {
	cases := []string{
		"",
		"abcdef0123456789",
		"d0:abcd",
		"d9:abcd",
		"d:abcd",
		"d3:",
		"d3",
		"x3:abcd",
		"d3|abcd",
	}
	for _, payload := range cases {
		if got, ok := ParseChallengeDifficulty(payload); ok {
			t.Fatalf("payload=%q accepted as difficulty=%d", payload, got)
		}
	}
}

func TestFormatChallengePayloadRejectsOutOfRange(t *testing.T) {
	for _, diff := range []int{0, -1, 9, 100} {
		if payload, err := FormatChallengePayload(diff); err == nil || payload != "" {
			t.Fatalf("diff=%d should fail, got payload=%q err=%v", diff, payload, err)
		}
	}
}

func TestSignTokenRejectsInvalidInput(t *testing.T) {
	now := time.Unix(1700000000, 0)
	cases := []struct {
		name    string
		purpose Purpose
		payload string
		ttl     int64
		now     time.Time
	}{
		{"unknown_purpose", "other", "payload", 60, now},
		{"empty_payload", PurposeChallenge, "", 60, now},
		{"separator", PurposeChallenge, "a|b", 60, now},
		{"zero_ttl", PurposeChallenge, "payload", 0, now},
		{"negative_ttl", PurposeVerified, "payload", -1, now},
		{"large_ttl", PurposeVerified, "payload", math.MaxInt64, now},
		{"near_max_expiry", PurposeChallenge, "payload", 2, time.Unix(math.MaxInt64-1, 0)},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			token, err := SignToken("secret", tc.purpose, tc.payload, tc.ttl, tc.now)
			if token != "" || err == nil {
				t.Fatalf("invalid signing succeeded: token=%q err=%v", token, err)
			}
		})
	}
}
