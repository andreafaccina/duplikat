package gateway

import (
	"bytes"
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

const testPeerSecret = "peer_test_secret_123456789012345678901234567890"

func TestTwoGatewaysFanOutWakeOnlyToSelectedAuthenticatedFollower(t *testing.T) {
	second, err := New(Config{LaravelURL: "https://unused.invalid", PeerSecret: testPeerSecret})
	if err != nil {
		t.Fatal(err)
	}
	defer second.Close()
	target := registerWakeSession(t, second, testScopeA, 2)
	foreign := registerWakeSession(t, second, testScopeB, 2)
	authLeaked := make(chan bool, 1)
	server := httptest.NewServer(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		if request.Header.Get("Authorization") != "" {
			select {
			case authLeaked <- true:
			default:
			}
		}
		second.ServeHTTP(writer, request)
	}))
	defer server.Close()
	first, err := New(Config{LaravelURL: "http://127.0.0.1:1", AllowLocalHTTP: true, WakeToken: testWakeToken, PeerOrigins: []string{server.URL}, PeerSecret: testPeerSecret})
	if err != nil {
		t.Fatal(err)
	}
	defer first.Close()
	local := registerWakeSession(t, first, testScopeA, 1)
	response := wakeRequest(first, http.MethodPost, `{"scope":"`+testScopeA+`","links":[1,2]}`, "Bearer "+testWakeToken)
	if response.Code != http.StatusNoContent {
		t.Fatalf("wake rejected: %d", response.Code)
	}
	select {
	case <-target.wake:
	case <-time.After(2 * time.Second):
		t.Fatal("second gateway follower was not woken")
	}
	if len(local.wake) != 1 || len(foreign.wake) != 0 {
		t.Fatal("wake crossed a scope or lost local delivery")
	}
	select {
	case <-authLeaked:
		t.Fatal("terminal/server bearer forwarded to peer")
	default:
	}
	if second.PeerStatistics().Sent != 0 {
		t.Fatal("peer receiver must never rebroadcast")
	}
}

func signedPeerRequest(relay *Gateway, hint peerHint, secret string) *httptest.ResponseRecorder {
	body, _ := json.Marshal(hint)
	request := httptest.NewRequest(http.MethodPost, peerWakePath, bytes.NewReader(body))
	peer := &peerWake{secret: []byte(secret)}
	request.Header.Set(peerSignatureHeader, peer.sign(body))
	writer := httptest.NewRecorder()
	relay.ServeHTTP(writer, request)
	return writer
}

func TestPeerHintsRequireMACFreshnessUniqueRoutingAndReplayProtection(t *testing.T) {
	relay, err := New(Config{LaravelURL: "https://unused.invalid", PeerSecret: testPeerSecret})
	if err != nil {
		t.Fatal(err)
	}
	defer relay.Close()
	target := registerWakeSession(t, relay, testScopeA, 2)
	hint := peerHint{Scope: testScopeA, Links: []uint64{2}, IssuedAt: time.Now().Unix(), Nonce: strings.Repeat("a", 32)}
	if got := signedPeerRequest(relay, hint, "wrong-secret").Code; got != http.StatusUnauthorized {
		t.Fatalf("bad MAC: %d", got)
	}
	if got := signedPeerRequest(relay, hint, testPeerSecret).Code; got != http.StatusNoContent {
		t.Fatalf("valid hint: %d", got)
	}
	if got := signedPeerRequest(relay, hint, testPeerSecret).Code; got != http.StatusConflict {
		t.Fatalf("replay: %d", got)
	}
	<-target.wake
	for index, invalid := range []peerHint{
		{Scope: testScopeA, Links: []uint64{2}, IssuedAt: time.Now().Unix() - 31, Nonce: strings.Repeat("b", 32)},
		{Scope: testScopeA, Links: []uint64{2}, IssuedAt: time.Now().Unix() + 10, Nonce: strings.Repeat("c", 32)},
		{Scope: testScopeA, Links: []uint64{2, 2}, IssuedAt: time.Now().Unix(), Nonce: strings.Repeat("d", 32)},
		{Scope: "foreign", Links: []uint64{2}, IssuedAt: time.Now().Unix(), Nonce: strings.Repeat("e", 32)},
	} {
		if got := signedPeerRequest(relay, invalid, testPeerSecret).Code; got != http.StatusUnprocessableEntity {
			t.Fatalf("invalid hint %d: %d", index, got)
		}
	}
	if len(target.wake) != 0 {
		t.Fatal("invalid hint woke a follower")
	}
}

func TestPeerTargetsAreFixedBoundedOriginsWithoutRedirectsOrUserInput(t *testing.T) {
	for _, origins := range [][]string{{"https://user:secret@example.com"}, {"https://example.com/internal"}, {"https://example.com?url=x"}, {"http://example.com"}, {"https://example.com", "https://example.com/"}, make([]string, 17)} {
		if relay, err := New(Config{LaravelURL: "https://unused.invalid", PeerOrigins: origins, PeerSecret: testPeerSecret}); err == nil {
			relay.Close()
			t.Fatal("unsafe peer origin accepted")
		}
	}
	disabled := wakeGateway(t, "")
	if got := signedPeerRequest(disabled, peerHint{}, testPeerSecret).Code; got != http.StatusNotFound {
		t.Fatalf("peer endpoint enabled by default: %d", got)
	}
}

func TestPeerQueueIsBoundedAndClosingDoesNotBlockOnUnavailablePeers(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	peer := &peerWake{origins: []string{"https://unused.invalid"}, queue: make(chan peerHint, 2), ctx: ctx, cancel: cancel}
	for count := 0; count < 10; count++ {
		peer.enqueue(testScopeA, []uint64{2})
	}
	if len(peer.queue) != 2 || peer.dropped.Load() != 8 {
		t.Fatal("peer queue is not bounded")
	}
	cancel()
	peer.enqueue(testScopeA, []uint64{2})
	if len(peer.queue) != 2 {
		t.Fatal("closed peer queue accepted work")
	}
}

func TestCrossGatewayHintTriggersAuthenticatedDatabaseClaimAndSSEDelivery(t *testing.T) {
	var pending atomic.Bool
	initialClaim := make(chan struct{}, 1)
	upstream := httptest.NewServer(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		if request.Header.Get("Authorization") != "Bearer follower-token" {
			http.Error(writer, "unauthorized", http.StatusUnauthorized)
			return
		}
		switch request.URL.Path {
		case "/api/terminal/v1/session":
			ownerHeaders(writer, testScopeA, "2")
		case "/api/terminal/v1/claim":
			if !pending.Swap(false) {
				select {
				case initialClaim <- struct{}{}:
				default:
				}
				writer.WriteHeader(http.StatusNoContent)
				return
			}
			ownerHeaders(writer, testScopeA, "2")
			_, _ = writer.Write([]byte(testCommand))
		default:
			http.NotFound(writer, request)
		}
	}))
	defer upstream.Close()
	second, err := New(Config{LaravelURL: upstream.URL, AllowLocalHTTP: true, PeerSecret: testPeerSecret, KeepAlive: time.Hour})
	if err != nil {
		t.Fatal(err)
	}
	defer second.Close()
	secondServer := httptest.NewServer(second)
	defer secondServer.Close()
	stream := openStream(t, secondServer.URL, "follower-token")
	defer stream.stop()
	waitSignal(t, initialClaim)
	first, err := New(Config{LaravelURL: upstream.URL, AllowLocalHTTP: true, WakeToken: testWakeToken, PeerOrigins: []string{secondServer.URL}, PeerSecret: testPeerSecret})
	if err != nil {
		t.Fatal(err)
	}
	defer first.Close()
	pending.Store(true)
	if response := wakeRequest(first, http.MethodPost, `{"scope":"`+testScopeA+`","links":[2]}`, "Bearer "+testWakeToken); response.Code != http.StatusNoContent {
		t.Fatal("source gateway rejected hint")
	}
	expectLine(t, stream, "data: "+testCommand)
	if pending.Load() {
		t.Fatal("command was not claimed by the authenticated follower")
	}
}

func TestPeerFanoutNeverFollowsRedirects(t *testing.T) {
	var targetRequests atomic.Int64
	target := httptest.NewServer(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		targetRequests.Add(1)
		writer.WriteHeader(http.StatusNoContent)
	}))
	defer target.Close()
	redirect := httptest.NewServer(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		http.Redirect(writer, request, target.URL, http.StatusTemporaryRedirect)
	}))
	defer redirect.Close()
	relay, err := New(Config{LaravelURL: "https://unused.invalid", AllowLocalHTTP: true, PeerOrigins: []string{redirect.URL}, PeerSecret: testPeerSecret})
	if err != nil {
		t.Fatal(err)
	}
	defer relay.Close()
	relay.wake(testScopeA, []uint64{2})
	deadline := time.Now().Add(2 * time.Second)
	for relay.PeerStatistics().Failed == 0 && time.Now().Before(deadline) {
		time.Sleep(time.Millisecond)
	}
	if relay.PeerStatistics().Failed != 1 || targetRequests.Load() != 0 {
		t.Fatal("peer redirect followed or failure was not counted")
	}
}
