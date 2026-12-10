package gateway

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"net/http"
	"net/url"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

const peerWakePath = "/internal/peer-wake"
const peerSignatureHeader = "X-Duplikat-Peer-Signature"

type peerHint struct {
	Scope    string   `json:"scope"`
	Links    []uint64 `json:"links"`
	IssuedAt int64    `json:"issued_at"`
	Nonce    string   `json:"nonce"`
}

type PeerStatistics struct {
	Sent    uint64
	Failed  uint64
	Dropped uint64
}

type peerWake struct {
	origins []string
	secret  []byte
	queue   chan peerHint
	ctx     context.Context
	cancel  context.CancelFunc
	client  *http.Client
	workers sync.WaitGroup
	mu      sync.Mutex
	seen    map[string]int64
	sent    atomic.Uint64
	failed  atomic.Uint64
	dropped atomic.Uint64
}

func newPeerWake(config Config) (*peerWake, error) {
	if len(config.PeerOrigins) == 0 && config.PeerSecret == "" {
		return nil, nil
	}
	if len(config.PeerOrigins) > 16 || !wakeTokenPattern.MatchString(config.PeerSecret) {
		return nil, errors.New("invalid peer wake configuration")
	}
	origins := make([]string, 0, len(config.PeerOrigins))
	unique := make(map[string]bool)
	for _, raw := range config.PeerOrigins {
		target, err := url.Parse(raw)
		if err != nil || target.User != nil || target.Host == "" || target.RawQuery != "" || target.ForceQuery || target.Fragment != "" || target.Opaque != "" || target.RawPath != "" || (target.Path != "" && target.Path != "/") {
			return nil, errors.New("peer wake targets must be fixed HTTPS origins")
		}
		origin, err := validateTarget(raw, config.AllowLocalHTTP)
		if err != nil {
			return nil, errors.New("peer wake targets must be fixed HTTPS origins")
		}
		origin = strings.ToLower(origin)
		if unique[origin] {
			return nil, errors.New("duplicate peer wake origin")
		}
		unique[origin] = true
		origins = append(origins, origin)
	}
	ctx, cancel := context.WithCancel(context.Background())
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.MaxIdleConns = 32
	transport.MaxIdleConnsPerHost = 2
	transport.MaxConnsPerHost = 2
	transport.ResponseHeaderTimeout = 250 * time.Millisecond
	transport.MaxResponseHeaderBytes = 4096
	peer := &peerWake{origins: origins, secret: []byte(config.PeerSecret), queue: make(chan peerHint, 128), ctx: ctx, cancel: cancel,
		seen: make(map[string]int64), client: &http.Client{Timeout: 250 * time.Millisecond, Transport: transport, CheckRedirect: func(*http.Request, []*http.Request) error { return errors.New("peer redirects forbidden") }}}
	peer.workers.Add(1)
	go peer.run()
	return peer, nil
}

// Hints carry routing identifiers only. They are expendable: authenticated heartbeat reconciliation recovers loss.
func (peer *peerWake) enqueue(scope string, links []uint64) {
	if len(peer.origins) == 0 || len(links) == 0 {
		return
	}
	if !scopePattern.MatchString(scope) || len(links) > 100 {
		peer.dropped.Add(1)
		return
	}
	hint := peerHint{Scope: scope, Links: append([]uint64(nil), links...)}
	select {
	case <-peer.ctx.Done():
		return
	default:
	}
	select {
	case peer.queue <- hint:
	default:
		peer.dropped.Add(1)
	}
}

func (peer *peerWake) run() {
	defer peer.workers.Done()
	for {
		select {
		case <-peer.ctx.Done():
			return
		case hint := <-peer.queue:
			var nonce [16]byte
			if _, err := rand.Read(nonce[:]); err != nil {
				peer.dropped.Add(1)
				continue
			}
			hint.Nonce = hex.EncodeToString(nonce[:])
			hint.IssuedAt = time.Now().Unix()
			body, err := json.Marshal(hint)
			if err != nil {
				peer.dropped.Add(1)
				continue
			}
			signature := peer.sign(body)
			var sends sync.WaitGroup
			for _, origin := range peer.origins {
				sends.Add(1)
				go func(origin string) {
					defer sends.Done()
					request, err := http.NewRequestWithContext(peer.ctx, http.MethodPost, origin+peerWakePath, bytes.NewReader(body))
					if err != nil {
						peer.failed.Add(1)
						return
					}
					request.Header.Set("Content-Type", "application/json")
					request.Header.Set(peerSignatureHeader, signature)
					response, err := peer.client.Do(request)
					if err != nil {
						peer.failed.Add(1)
						return
					}
					_ = response.Body.Close()
					if response.StatusCode == http.StatusNoContent {
						peer.sent.Add(1)
					} else {
						peer.failed.Add(1)
					}
				}(origin)
			}
			sends.Wait()
		}
	}
}

func (peer *peerWake) sign(body []byte) string {
	mac := hmac.New(sha256.New, peer.secret)
	_, _ = mac.Write([]byte("POST\n" + peerWakePath + "\n"))
	_, _ = mac.Write(body)
	return hex.EncodeToString(mac.Sum(nil))
}

func (gateway *Gateway) peerWakeHint(writer http.ResponseWriter, request *http.Request) {
	peer := gateway.peers
	if peer == nil {
		http.NotFound(writer, request)
		return
	}
	if request.Method != http.MethodPost {
		methodNotAllowed(writer, "POST")
		return
	}
	body, err := readLimited(request.Body, maxWakeBytes)
	if err != nil {
		http.Error(writer, "invalid peer hint", http.StatusBadRequest)
		return
	}
	provided, err := hex.DecodeString(request.Header.Get(peerSignatureHeader))
	expected, _ := hex.DecodeString(peer.sign(body))
	if err != nil || len(request.Header.Values(peerSignatureHeader)) != 1 || !hmac.Equal(provided, expected) {
		http.Error(writer, "peer authorization required", http.StatusUnauthorized)
		return
	}
	var hint peerHint
	decoder := json.NewDecoder(bytes.NewReader(body))
	decoder.DisallowUnknownFields()
	if !json.Valid(body) || decoder.Decode(&hint) != nil || !scopePattern.MatchString(hint.Scope) || hint.Links == nil || len(hint.Links) > 100 || len(hint.Nonce) != 32 || strings.ToLower(hint.Nonce) != hint.Nonce {
		http.Error(writer, "invalid peer routing", http.StatusUnprocessableEntity)
		return
	}
	if _, err := hex.DecodeString(hint.Nonce); err != nil {
		http.Error(writer, "invalid peer routing", http.StatusUnprocessableEntity)
		return
	}
	now := time.Now().Unix()
	if hint.IssuedAt < now-30 || hint.IssuedAt > now+5 {
		http.Error(writer, "expired peer hint", http.StatusUnprocessableEntity)
		return
	}
	seen := make(map[uint64]bool, len(hint.Links))
	for _, id := range hint.Links {
		if id == 0 || seen[id] {
			http.Error(writer, "invalid peer routing", http.StatusUnprocessableEntity)
			return
		}
		seen[id] = true
	}
	peer.mu.Lock()
	for nonce, expires := range peer.seen {
		if expires < now {
			delete(peer.seen, nonce)
		}
	}
	if _, exists := peer.seen[hint.Nonce]; exists {
		peer.mu.Unlock()
		http.Error(writer, "peer hint replay", http.StatusConflict)
		return
	}
	if len(peer.seen) >= 4096 {
		peer.mu.Unlock()
		http.Error(writer, "peer hint capacity", http.StatusTooManyRequests)
		return
	}
	peer.seen[hint.Nonce] = hint.IssuedAt + 31
	peer.mu.Unlock()
	gateway.wakeLocal(hint.Scope, hint.Links)
	writer.WriteHeader(http.StatusNoContent)
}

func (peer *peerWake) close() { peer.cancel(); peer.workers.Wait(); peer.client.CloseIdleConnections() }

func (gateway *Gateway) PeerStatistics() PeerStatistics {
	if gateway.peers == nil {
		return PeerStatistics{}
	}
	return PeerStatistics{Sent: gateway.peers.sent.Load(), Failed: gateway.peers.failed.Load(), Dropped: gateway.peers.dropped.Load()}
}
