package pow

import (
	"testing"
	"time"
)

func TestTikTokPassPurposeIsolation(t *testing.T) {
	now := time.Unix(1700000000, 0)
	token, err := SignToken("secret", PurposeTikTokPass, "tiktok", 60, now)
	if err != nil {
		t.Fatal(err)
	}
	if got := VerifyToken("secret", PurposeTikTokPass, token, now); got != "tiktok" {
		t.Fatalf("valid pass token rejected: %q", got)
	}
	for _, other := range []Purpose{PurposeChallenge, PurposeVerified, PurposeFailed} {
		if got := VerifyToken("secret", other, token, now); got != "" {
			t.Fatalf("purpose %s accepted tiktok pass token", other)
		}
	}
	if got := VerifyToken("other-secret", PurposeTikTokPass, token, now); got != "" {
		t.Fatal("wrong secret accepted")
	}
}
