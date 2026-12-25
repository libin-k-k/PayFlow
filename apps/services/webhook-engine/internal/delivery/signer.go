package delivery

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"strconv"
	"time"
)

// DefaultSignatureMaxSkew is the replay window for merchant webhook signatures.
const DefaultSignatureMaxSkew = 5 * time.Minute

func SignPayload(secret string, timestamp string, body []byte) string {
	mac := hmac.New(sha256.New, []byte(secret))
	_, _ = mac.Write([]byte(timestamp))
	_, _ = mac.Write([]byte("."))
	_, _ = mac.Write(body)
	return hex.EncodeToString(mac.Sum(nil))
}

func VerifySignature(secret string, timestamp string, body []byte, signature string) bool {
	return VerifySignatureAt(secret, timestamp, body, signature, time.Now().UTC(), DefaultSignatureMaxSkew)
}

// VerifySignatureAt checks the HMAC and rejects timestamps outside maxSkew.
func VerifySignatureAt(secret string, timestamp string, body []byte, signature string, now time.Time, maxSkew time.Duration) bool {
	ts, err := strconv.ParseInt(timestamp, 10, 64)
	if err != nil {
		return false
	}
	if maxSkew <= 0 {
		maxSkew = DefaultSignatureMaxSkew
	}
	delta := now.UTC().Sub(time.Unix(ts, 0).UTC())
	if delta < 0 {
		delta = -delta
	}
	if delta > maxSkew {
		return false
	}

	expected := SignPayload(secret, timestamp, body)
	return hmac.Equal([]byte(expected), []byte(signature))
}
