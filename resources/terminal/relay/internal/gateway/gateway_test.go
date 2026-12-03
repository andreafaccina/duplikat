package gateway

import (
	"bufio"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

const (
	testScopeA  = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
	testScopeB  = "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
	testSession = "terminal_session_123"
	testCommand = "COMMAND|d514864b-30a7-45e8-a2f3-6dd3683f7873|open|EURUSD|buy|10000|0|0|0|123|1000|11000"
)

func testServer(t *testing.T, handler http.HandlerFunc, configure func(*Config)) (*httptest.Server, *Gateway) {
	t.Helper()
	upstream := httptest.NewServer(handler)
	config := Config{LaravelURL: upstream.URL, AllowLocalHTTP: true, KeepAlive: time.Hour, RequestTimeout: time.Second}
	if configure != nil {
		configure(&config)
	}
	relay, err := New(config)
	if err != nil {
		t.Fatal(err)
	}
	server := httptest.NewServer(relay)
	t.Cleanup(func() {
		relay.Close()
		server.Close()
		upstream.Close()
	})
	return server, relay
}

func ownerHeaders(writer http.ResponseWriter, scope, link string) {
	writer.Header().Set(scopeHeader, scope)
	writer.Header().Set(linkHeader, link)
}

type eventStream struct {
	response *http.Response
	lines    <-chan string
	stop     context.CancelFunc
}

func openStream(t *testing.T, endpoint, token string) eventStream {
	t.Helper()
	ctx, cancel := context.WithCancel(context.Background())
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, endpoint+"/stream", nil)
	if err != nil {
		cancel()
		t.Fatal(err)
	}
	request.Header.Set("Authorization", "Bearer "+token)
	request.Header.Set("X-Duplikat-Session", testSession)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		cancel()
		t.Fatal(err)
	}
	if response.StatusCode != http.StatusOK || response.Header.Get("Content-Type") != "text/event-stream" {
		cancel()
		response.Body.Close()
		t.Fatalf("expected authenticated SSE stream, got %d", response.StatusCode)
	}
	lines := make(chan string, 64)
	go func() {
		defer close(lines)
		scanner := bufio.NewScanner(response.Body)
		for scanner.Scan() {
			select {
			case lines <- scanner.Text():
			case <-ctx.Done():
				return
			}
		}
	}()
	t.Cleanup(func() { cancel(); response.Body.Close() })
	return eventStream{response, lines, cancel}
}

func expectLine(t *testing.T, stream eventStream, expected string) {
	t.Helper()
	timer := time.NewTimer(2 * time.Second)
	defer timer.Stop()
	for {
		select {
		case line, ok := <-stream.lines:
			if !ok {
				t.Fatalf("stream closed before %q", expected)
			}
			if line == expected {
				return
			}
		case <-timer.C:
			t.Fatalf("stream did not deliver %q", expected)
		}
	}
}

func waitSignal(t *testing.T, signal <-chan struct{}) {
	t.Helper()
	select {
	case <-signal:
	case <-time.After(2 * time.Second):
		t.Fatal("timed out waiting for upstream request")
	}
}

func exchange(t *testing.T, endpoint, token, body string) *http.Response {
	t.Helper()
	request, _ := http.NewRequest(http.MethodPost, endpoint+"/exchange", strings.NewReader(body))
	request.Header.Set("Authorization", "Bearer "+token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { response.Body.Close() })
	return response
}

func TestTargetRequiresHTTPSExceptExplicitLoopbackDevelopment(t *testing.T) {
	for _, target := range []string{"", "http://example.com", "http://127.0.0.1", "https://user:secret@example.com", "https://example.com?token=secret", "https://example.com?", "https://example.com#fragment", "ftp://example.com"} {
		t.Run(target, func(t *testing.T) {
			if _, err := New(Config{LaravelURL: target}); err == nil {
				t.Fatal("unsafe target accepted")
			}
		})
	}
	if _, err := New(Config{LaravelURL: "http://example.com", AllowLocalHTTP: true}); err == nil {
		t.Fatal("remote cleartext target accepted")
	}
	for _, target := range []string{"https://example.com", "http://127.0.0.1:8000", "http://[::1]:8000"} {
		relay, err := New(Config{LaravelURL: target, AllowLocalHTTP: true})
		if err != nil {
			t.Fatal(err)
		}
		relay.Close()
	}
}

func TestStreamAuthenticatesBeforeStartingAndValidatesSession(t *testing.T) {
	var calls atomic.Int32
	server, _ := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
		calls.Add(1)
		writer.WriteHeader(http.StatusForbidden)
	}, nil)
	for _, sample := range []struct {
		auth, session string
		status        int
	}{
		{"", testSession, http.StatusUnauthorized},
		{"Bearer valid", "bad", http.StatusUnprocessableEntity},
		{"Bearer valid", testSession, http.StatusForbidden},
	} {
		request, _ := http.NewRequest(http.MethodGet, server.URL+"/stream", nil)
		request.Header.Set("Authorization", sample.auth)
		request.Header.Set("X-Duplikat-Session", sample.session)
		response, err := http.DefaultClient.Do(request)
		if err != nil {
			t.Fatal(err)
		}
		response.Body.Close()
		if response.StatusCode != sample.status || response.Header.Get("Content-Type") == "text/event-stream" {
			t.Fatalf("expected ordinary error %d, got %d", sample.status, response.StatusCode)
		}
	}
	if calls.Load() != 1 {
		t.Fatalf("invalid client input reached Laravel: %d calls", calls.Load())
	}
}

func TestStreamClaimsStartupPendingCommandWithoutReplay(t *testing.T) {
	var claims atomic.Int32
	server, _ := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
		if request.Header.Get("Authorization") != "Bearer follower" {
			t.Error("bearer was not forwarded")
		}
		var payload map[string]string
		if json.NewDecoder(request.Body).Decode(&payload) != nil || payload["session_id"] != testSession {
			t.Error("session was not forwarded")
		}
		switch request.URL.Path {
		case "/api/terminal/v1/session":
			ownerHeaders(writer, testScopeA, "2")
		case "/api/terminal/v1/claim":
			if claims.Add(1) == 1 {
				ownerHeaders(writer, testScopeA, "2")
				_, _ = io.WriteString(writer, testCommand)
			} else {
				writer.WriteHeader(http.StatusNoContent)
			}
		default:
			t.Error("unexpected upstream path")
			writer.WriteHeader(http.StatusNotFound)
		}
	}, nil)
	first := openStream(t, server.URL, "follower")
	expectLine(t, first, "id: d514864b-30a7-45e8-a2f3-6dd3683f7873")
	expectLine(t, first, "event: command")
	expectLine(t, first, "data: "+testCommand)
	first.stop()
	second := openStream(t, server.URL, "follower")
	expectLine(t, second, ": connected")
	// An explicit subsequent upload is unnecessary: startup reclaims only queued
	// commands, and Laravel's dispatched state prevents replay after reconnect.
	second.stop()
	if claims.Load() < 1 || claims.Load() > 2 {
		t.Fatalf("unexpected claim retries: %d", claims.Load())
	}
}

func TestExchangeWakesOnlyPendingLinksWithinTheAuthenticatedTenant(t *testing.T) {
	var mu sync.Mutex
	counts := make(map[string]int)
	started := make(chan struct{}, 3)
	woken := make(chan string, 3)
	server, _ := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
		token := strings.TrimPrefix(request.Header.Get("Authorization"), "Bearer ")
		scope, link := testScopeA, "2"
		if token == "other-tenant" {
			scope = testScopeB
		}
		if token == "other-link" {
			link = "3"
		}
		switch request.URL.Path {
		case "/api/terminal/v1/session":
			ownerHeaders(writer, scope, link)
		case "/api/terminal/v1/claim":
			mu.Lock()
			counts[token]++
			count := counts[token]
			mu.Unlock()
			if count == 1 {
				writer.WriteHeader(http.StatusNoContent)
				started <- struct{}{}
			} else {
				ownerHeaders(writer, scope, link)
				_, _ = io.WriteString(writer, testCommand)
				woken <- token
			}
		case "/api/terminal/v1/exchange":
			body, _ := io.ReadAll(request.Body)
			if string(body) != `{"sequence":7}` || token != "master" {
				t.Error("snapshot body or bearer changed in transit")
			}
			ownerHeaders(writer, testScopeA, "1")
			writer.Header().Set(pendingHeader, "2")
			_, _ = io.WriteString(writer, "OK|7|\nNONE")
		default:
			writer.WriteHeader(http.StatusNotFound)
		}
	}, nil)
	intended := openStream(t, server.URL, "follower")
	_ = openStream(t, server.URL, "other-tenant")
	_ = openStream(t, server.URL, "other-link")
	for range 3 {
		waitSignal(t, started)
	}
	response := exchange(t, server.URL, "master", `{"sequence":7}`)
	body, _ := io.ReadAll(response.Body)
	if response.StatusCode != http.StatusOK || string(body) != "OK|7|\nNONE" {
		t.Fatalf("snapshot response changed: %d %q", response.StatusCode, body)
	}
	for _, header := range []string{scopeHeader, linkHeader, pendingHeader} {
		if response.Header.Get(header) != "" {
			t.Fatalf("internal header %s leaked to terminal", header)
		}
	}
	expectLine(t, intended, "data: "+testCommand)
	select {
	case token := <-woken:
		if token != "follower" {
			t.Fatalf("command crossed tenant/link boundary: %s", token)
		}
	case <-time.After(2 * time.Second):
		t.Fatal("pending follower was not woken")
	}
	mu.Lock()
	defer mu.Unlock()
	if counts["other-tenant"] != 1 || counts["other-link"] != 1 {
		t.Fatalf("unrelated streams were claimed: %v", counts)
	}
}

func TestReplacementClosesThePreviousStreamForTheSameLink(t *testing.T) {
	server, _ := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
		if strings.HasSuffix(request.URL.Path, "/session") {
			ownerHeaders(writer, testScopeA, "2")
		} else {
			writer.WriteHeader(http.StatusNoContent)
		}
	}, nil)
	first := openStream(t, server.URL, "same")
	expectLine(t, first, ": connected")
	_ = openStream(t, server.URL, "same")
	for {
		select {
		case _, ok := <-first.lines:
			if !ok {
				return
			}
		case <-time.After(2 * time.Second):
			t.Fatal("old stream stayed active after authenticated replacement")
		}
	}
}

func TestKeepaliveRevalidatesRevokedAuthorization(t *testing.T) {
	var validations atomic.Int32
	server, _ := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
		if strings.HasSuffix(request.URL.Path, "/session") {
			if validations.Add(1) > 1 {
				writer.WriteHeader(http.StatusUnauthorized)
				return
			}
			ownerHeaders(writer, testScopeA, "2")
		} else {
			writer.WriteHeader(http.StatusNoContent)
		}
	}, func(config *Config) { config.KeepAlive = 10 * time.Millisecond })
	stream := openStream(t, server.URL, "revoked")
	for {
		select {
		case _, ok := <-stream.lines:
			if !ok {
				if validations.Load() < 2 {
					t.Fatal("stream closed without revalidating")
				}
				return
			}
		case <-time.After(2 * time.Second):
			t.Fatal("revoked bearer retained an active stream")
		}
	}
}

func TestExchangeRejectsOversizedBodiesAndInvalidUpstreamMetadata(t *testing.T) {
	var calls atomic.Int32
	server, _ := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
		calls.Add(1)
		_, _ = io.WriteString(writer, "OK|1|\nNONE")
	}, nil)
	response := exchange(t, server.URL, "valid", strings.Repeat("x", MaxExchangeBytes+1))
	if response.StatusCode != http.StatusRequestEntityTooLarge || calls.Load() != 0 {
		t.Fatalf("oversized input reached upstream: status %d, calls %d", response.StatusCode, calls.Load())
	}
	response = exchange(t, server.URL, "valid", `{}`)
	if response.StatusCode != http.StatusBadGateway {
		t.Fatal("unauthenticated upstream routing metadata accepted")
	}
}

func TestRedirectsAreNotFollowedAndUpstreamResponsesAreBounded(t *testing.T) {
	var redirected atomic.Int32
	redirectTarget := httptest.NewServer(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) { redirected.Add(1) }))
	defer redirectTarget.Close()
	for _, sample := range []string{"redirect", "oversized"} {
		t.Run(sample, func(t *testing.T) {
			server, _ := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
				if sample == "redirect" {
					http.Redirect(writer, request, redirectTarget.URL, http.StatusTemporaryRedirect)
				} else {
					ownerHeaders(writer, testScopeA, "1")
					_, _ = io.WriteString(writer, strings.Repeat("x", MaxExchangeBytes+1))
				}
			}, nil)
			response := exchange(t, server.URL, "secret", `{}`)
			if response.StatusCode != http.StatusBadGateway {
				t.Fatalf("expected bounded failure, got %d", response.StatusCode)
			}
		})
	}
	if redirected.Load() != 0 {
		t.Fatal("redirect leaked authentication to another endpoint")
	}
}

func TestInvalidCommandCannotInjectAnSSEEventAndIsNotRetried(t *testing.T) {
	var claims atomic.Int32
	server, _ := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
		if strings.HasSuffix(request.URL.Path, "/session") {
			ownerHeaders(writer, testScopeA, "2")
			return
		}
		claims.Add(1)
		ownerHeaders(writer, testScopeA, "2")
		_, _ = fmt.Fprint(writer, testCommand+"\n\nevent: injected\ndata: leak")
	}, nil)
	stream := openStream(t, server.URL, "follower")
	for {
		select {
		case line, ok := <-stream.lines:
			if !ok {
				if claims.Load() != 1 {
					t.Fatalf("command retried %d times", claims.Load())
				}
				return
			}
			if strings.HasPrefix(line, "data:") || strings.HasPrefix(line, "event:") {
				t.Fatalf("unsafe command reached stream: %q", line)
			}
		case <-time.After(2 * time.Second):
			t.Fatal("unsafe command did not terminate stream")
		}
	}
}

func TestClaimCannotDeliverACommandForAnotherAuthenticatedIdentity(t *testing.T) {
	server, _ := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
		if strings.HasSuffix(request.URL.Path, "/session") {
			ownerHeaders(writer, testScopeA, "2")
			return
		}
		ownerHeaders(writer, testScopeB, "2")
		_, _ = io.WriteString(writer, testCommand)
	}, nil)
	stream := openStream(t, server.URL, "follower")
	for {
		select {
		case line, ok := <-stream.lines:
			if !ok {
				return
			}
			if strings.HasPrefix(line, "data:") {
				t.Fatalf("cross-tenant command was delivered: %q", line)
			}
		case <-time.After(2 * time.Second):
			t.Fatal("mismatched command claim did not terminate stream")
		}
	}
}

func TestShutdownRejectsReadinessAndCancelsStreams(t *testing.T) {
	server, relay := testServer(t, func(writer http.ResponseWriter, request *http.Request) {
		if strings.HasSuffix(request.URL.Path, "/session") {
			ownerHeaders(writer, testScopeA, "2")
		} else {
			writer.WriteHeader(http.StatusNoContent)
		}
	}, nil)
	stream := openStream(t, server.URL, "valid")
	relay.Close()
	response, err := http.Get(server.URL + "/healthz")
	if err != nil {
		t.Fatal(err)
	}
	response.Body.Close()
	if response.StatusCode != http.StatusServiceUnavailable {
		t.Fatalf("shutdown instance remains ready: %d", response.StatusCode)
	}
	for {
		select {
		case _, ok := <-stream.lines:
			if !ok {
				return
			}
		case <-time.After(2 * time.Second):
			t.Fatal("shutdown did not cancel SSE stream")
		}
	}
}
