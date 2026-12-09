package gateway

import (
	"bytes"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/json"
	"net/http"
	"regexp"
)

const maxWakeBytes = 16 << 10

var wakeTokenPattern = regexp.MustCompile(`^[A-Za-z0-9_-]{32,256}$`)

// wakeHint signals existing authenticated streams. It carries no commands and
// never claims work or creates authority for a terminal session.
func (gateway *Gateway) wakeHint(writer http.ResponseWriter, request *http.Request) {
	if !gateway.wakeEnabled {
		http.NotFound(writer, request)
		return
	}
	if request.Method != http.MethodPost {
		methodNotAllowed(writer, "POST")
		return
	}
	auth := sha256.Sum256([]byte(request.Header.Get("Authorization")))
	if len(request.Header.Values("Authorization")) != 1 || subtle.ConstantTimeCompare(auth[:], gateway.wakeAuth[:]) != 1 {
		http.Error(writer, "wake authorization required", http.StatusUnauthorized)
		return
	}
	body, err := readLimited(request.Body, maxWakeBytes)
	if err != nil || !json.Valid(body) {
		http.Error(writer, "invalid wake body", http.StatusBadRequest)
		return
	}
	var payload struct {
		Scope string   `json:"scope"`
		Links []uint64 `json:"links"`
	}
	decoder := json.NewDecoder(bytes.NewReader(body))
	decoder.DisallowUnknownFields()
	if decoder.Decode(&payload) != nil || !scopePattern.MatchString(payload.Scope) || payload.Links == nil || len(payload.Links) > 100 {
		http.Error(writer, "invalid wake routing", http.StatusUnprocessableEntity)
		return
	}
	seen := make(map[uint64]bool, len(payload.Links))
	for _, link := range payload.Links {
		if link == 0 || seen[link] {
			http.Error(writer, "invalid wake routing", http.StatusUnprocessableEntity)
			return
		}
		seen[link] = true
	}
	gateway.wake(payload.Scope, payload.Links)
	writer.WriteHeader(http.StatusNoContent)
}
