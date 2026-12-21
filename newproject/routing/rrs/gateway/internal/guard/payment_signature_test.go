package guard

import (
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
)

const testPaymentSecret = "test-payment-secret-0123456789"

// 与 WordPress payment-bridge 共用的跨语言测试向量（PHP hash_hmac('sha256', ...) 计算）。
const (
	testPayToken   = "abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789"
	testFlyToken   = testPayToken
	testReturnStID = "390"
	testPaySig     = "97c9b9478f9b9afae398f20948c6bb5f3d3eb14aac21ce119c473ac446f81184"
	testReturnSig  = "7b89f0682ab272a9fa589b32fa1696f4f5eefa843d1bc69a6b9f0314310b15c5"
	testFlySig     = "92bd7660d29ecd066cc60df33eecb7989db556e79dbacec2114be0f7aef4ad89"
)

func TestPaymentReturnSignature(t *testing.T) {
	secret := snapshot{paymentReturnSecrets: []string{testPaymentSecret}}
	legacy := snapshot{}

	state := strings.Repeat("ab", 32)
	cases := []struct {
		name string
		snap snapshot
		q    url.Values
		want bool
	}{
		{"pay signed", secret, url.Values{"ozpb_pay": {testPayToken}, "ozpb_sig": {testPaySig}}, true},
		{"pay unsigned with secret", secret, url.Values{"ozpb_pay": {testPayToken}}, false},
		{"pay bad sig", secret, url.Values{"ozpb_pay": {testPayToken}, "ozpb_sig": {strings.Repeat("0", 64)}}, false},
		{"pay legacy no secret", legacy, url.Values{"ozpb_pay": {testPayToken}}, true},
		{"pay bad shape", secret, url.Values{"ozpb_pay": {"1"}, "ozpb_sig": {testPaySig}}, false},
		{"return signed", secret, url.Values{"ozpb_return": {testReturnStID}, "ozpb_state": {state}, "ozpb_sig": {testReturnSig}}, true},
		{"return leading zeros normalized", secret, url.Values{"ozpb_return": {"0390"}, "ozpb_state": {state}, "ozpb_sig": {testReturnSig}}, true},
		{"return unsigned", secret, url.Values{"ozpb_return": {testReturnStID}, "ozpb_state": {state}}, false},
		{"return bad state shape", secret, url.Values{"ozpb_return": {testReturnStID}, "ozpb_state": {"short"}, "ozpb_sig": {testReturnSig}}, false},
		{"fly signed", secret, url.Values{"ozpb_fly": {"321"}, "token": {testFlyToken}, "ozpb_sig": {testFlySig}}, true},
		{"fly signed leading zeros", secret, url.Values{"ozpb_fly": {"0321"}, "token": {testFlyToken}, "ozpb_sig": {testFlySig}}, true},
		{"fly unsigned", secret, url.Values{"ozpb_fly": {"321"}, "token": {testFlyToken}}, false},
		{"fly missing token", secret, url.Values{"ozpb_fly": {"321"}, "ozpb_sig": {testFlySig}}, false},
		{"not a payment return", secret, url.Values{"q": {"x"}}, false},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			if got := tc.snap.paymentReturn(httptest.NewRequest("GET", "http://entry.example/?"+tc.q.Encode(), nil)); got != tc.want {
				t.Fatalf("paymentReturn=%v want=%v", got, tc.want)
			}
		})
	}
}

func TestPaymentReturnPreviousSecretRotation(t *testing.T) {
	s := snapshot{paymentReturnSecrets: []string{"new-secret-0123456789", testPaymentSecret}}
	q := url.Values{"ozpb_pay": {testPayToken}, "ozpb_sig": {testPaySig}}
	if !s.paymentReturn(httptest.NewRequest("GET", "http://entry.example/?"+q.Encode(), nil)) {
		t.Fatal("previous secret must be accepted during rotation")
	}
}
