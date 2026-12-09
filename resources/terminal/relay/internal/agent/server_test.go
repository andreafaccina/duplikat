package agent

import (
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

const testSession = "native_demo_session_123"
const testID = "018e1234-1234-7234-8234-123456789abc"

func nativeBody(sequence int) string {
	return fmt.Sprintf(`{"session_id":%q,"sequence":%d,"receipts":[]}`, testSession, sequence)
}

func commandLine() string {
	return fmt.Sprintf("COMMAND|%s|open|EURUSD|buy|10000|0|0|0|123|%d|%d", testID, time.Now().UnixMilli(), time.Now().Add(10*time.Second).UnixMilli())
}

func localExchange(s *Server, body string, headers map[string]string) *httptest.ResponseRecorder {
	r := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8091/exchange", strings.NewReader(body))
	r.RemoteAddr = "127.0.0.1:50000"
	r.Header.Set("Authorization", "Bearer dt_"+strings.Repeat("a", 64))
	for name, value := range headers {
		r.Header.Set(name, value)
	}
	w := httptest.NewRecorder()
	s.ServeHTTP(w, r)
	return w
}

func eventual(t *testing.T, assertion func() bool) {
	t.Helper()
	deadline := time.Now().Add(4 * time.Second)
	for time.Now().Before(deadline) {
		if assertion() {
			return
		}
		time.Sleep(5 * time.Millisecond)
	}
	t.Fatal("condition did not become true before deadline")
}

func testAgent(t *testing.T, handler http.HandlerFunc) (*Server, *httptest.Server) {
	t.Helper()
	upstream := httptest.NewServer(handler)
	s, err := New(Config{Upstream: upstream.URL, AllowLocalHTTP: true})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { s.Close(); upstream.Close() })
	return s, upstream
}

func TestUploadRetriesExactBodyAndCachesAcknowledgement(t *testing.T) {
	var mu sync.Mutex
	var uploads []string
	started, release := make(chan struct{}), make(chan struct{})
	s, _ := testAgent(t, func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/exchange" {
			w.WriteHeader(http.StatusNoContent)
			return
		}
		body, _ := io.ReadAll(r.Body)
		mu.Lock()
		uploads = append(uploads, string(body))
		attempt := len(uploads)
		mu.Unlock()
		if attempt == 1 {
			close(started)
			select {
			case <-release:
			case <-r.Context().Done():
				return
			}
			w.WriteHeader(http.StatusServiceUnavailable)
			return
		}
		_, _ = fmt.Fprintf(w, "OK|1|%s\nNONE", testID)
	})
	body := nativeBody(1)
	first := localExchange(s, body, nil)
	if first.Code != 200 || first.Body.String() != "WAIT" {
		t.Fatalf("initial upload = %d %q", first.Code, first.Body.String())
	}
	<-started
	changed := localExchange(s, strings.Replace(body, `"receipts":[]`, `"receipts":[{}]`, 1), nil)
	if changed.Code != http.StatusConflict {
		t.Fatalf("different replay = %d, want 409", changed.Code)
	}
	close(release)
	expected := "REPLY\nOK|1|" + testID + "\nNONE"
	eventual(t, func() bool { return localExchange(s, body, nil).Body.String() == expected })
	if replay := localExchange(s, body, nil).Body.String(); replay != expected {
		t.Fatalf("cached receipt changed: %q", replay)
	}
	for i := 0; i < 10; i++ {
		localExchange(s, nativeBody(2), map[string]string{"X-Duplikat-Poll": "1"})
	}
	mu.Lock()
	defer mu.Unlock()
	if len(uploads) != 2 || uploads[0] != body || uploads[1] != body {
		t.Fatalf("uploads must preserve the identical body across retries: %#v", uploads)
	}
}

func TestPushWaitsForReceiptAndIsNotReplayedAfterReconnect(t *testing.T) {
	for _, command := range []struct{ name, line string }{{"legacy", commandLine()}, {"netting", netCommandLine()}} {
		t.Run(command.name, func(t *testing.T) { pushWaitsForReceiptAndIsNotReplayedAfterReconnect(t, command.line) })
	}
}

func pushWaitsForReceiptAndIsNotReplayedAfterReconnect(t *testing.T, line string) {
	t.Helper()
	var streams atomic.Int32
	s, _ := testAgent(t, func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/exchange" {
			_, _ = io.WriteString(w, "OK|1|\nNONE")
			return
		}
		if r.Header.Get("X-Duplikat-Session") != testSession || r.Header.Get("Authorization") == "" {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		streams.Add(1)
		w.Header().Set("Content-Type", "text/event-stream")
		_, _ = fmt.Fprintf(w, "event: command\ndata: %s\n\nevent: command\ndata: %s\n\n", line, line)
		w.(http.Flusher).Flush()
	})
	eventual(t, func() bool {
		return strings.HasPrefix(localExchange(s, nativeBody(1), map[string]string{"X-Duplikat-Receipt-Pending": "1"}).Body.String(), "REPLY\n")
	})
	eventual(t, func() bool { return streams.Load() >= 1 })
	blocked := localExchange(s, nativeBody(2), map[string]string{"X-Duplikat-Poll": "1", "X-Duplikat-Receipt-Pending": "1"})
	if blocked.Body.String() != "WAIT" {
		t.Fatalf("receipt pending allowed push: %q", blocked.Body.String())
	}
	eventual(t, func() bool {
		return localExchange(s, nativeBody(2), map[string]string{"X-Duplikat-Poll": "1"}).Body.String() == "PUSH\n"+line
	})
	eventual(t, func() bool { return streams.Load() >= 2 })
	for i := 0; i < 10; i++ {
		response := localExchange(s, nativeBody(2), map[string]string{"X-Duplikat-Poll": "1"})
		if response.Body.String() != "WAIT" {
			t.Fatalf("command redelivered after reconnect: %q", response.Body.String())
		}
	}
}

func TestReplyPrecedesPushAndUploadsRemainSequential(t *testing.T) {
	secondStarted, release := make(chan struct{}), make(chan struct{})
	var active atomic.Int32
	var overlap atomic.Bool
	line := commandLine()
	s, _ := testAgent(t, func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/stream" {
			w.Header().Set("Content-Type", "text/event-stream")
			_, _ = fmt.Fprintf(w, "event: command\ndata: %s\n\n", line)
			w.(http.Flusher).Flush()
			<-r.Context().Done()
			return
		}
		if active.Add(1) != 1 {
			overlap.Store(true)
		}
		defer active.Add(-1)
		body, _ := io.ReadAll(r.Body)
		var sequence int
		if strings.Contains(string(body), `"sequence":2`) {
			sequence = 2
			close(secondStarted)
			select {
			case <-release:
			case <-r.Context().Done():
				return
			}
		} else if strings.Contains(string(body), `"sequence":3`) {
			sequence = 3
		} else {
			sequence = 1
		}
		_, _ = fmt.Fprintf(w, "OK|%d|\nNONE", sequence)
	})
	eventual(t, func() bool {
		return strings.HasPrefix(localExchange(s, nativeBody(1), map[string]string{"X-Duplikat-Receipt-Pending": "1"}).Body.String(), "REPLY\n")
	})
	localExchange(s, nativeBody(2), map[string]string{"X-Duplikat-Receipt-Pending": "1"})
	<-secondStarted
	localExchange(s, nativeBody(3), map[string]string{"X-Duplikat-Receipt-Pending": "1"})
	close(release)
	eventual(t, func() bool {
		return localExchange(s, nativeBody(2), map[string]string{"X-Duplikat-Receipt-Pending": "1"}).Body.String() == "REPLY\nOK|2|\nNONE"
	})
	if response := localExchange(s, nativeBody(2), nil).Body.String(); response != "REPLY\nOK|2|\nNONE" {
		t.Fatalf("push took priority over reply: %q", response)
	}
	eventual(t, func() bool {
		return localExchange(s, nativeBody(3), map[string]string{"X-Duplikat-Receipt-Pending": "1"}).Body.String() == "REPLY\nOK|3|\nNONE"
	})
	if overlap.Load() {
		t.Fatal("WAN snapshot uploads overlapped for one agent session")
	}
	eventual(t, func() bool {
		return localExchange(s, nativeBody(4), map[string]string{"X-Duplikat-Poll": "1"}).Body.String() == "PUSH\n"+line
	})
}

func TestRevocationDropsPendingPush(t *testing.T) {
	for _, command := range []struct{ name, line string }{{"legacy", commandLine()}, {"netting", netCommandLine()}} {
		t.Run(command.name, func(t *testing.T) { revocationDropsPendingPush(t, command.line) })
	}
}

func revocationDropsPendingPush(t *testing.T, line string) {
	t.Helper()
	var streamStarted atomic.Bool
	s, _ := testAgent(t, func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/stream" {
			w.Header().Set("Content-Type", "text/event-stream")
			_, _ = fmt.Fprintf(w, "event: command\ndata: %s\n\n", line)
			w.(http.Flusher).Flush()
			streamStarted.Store(true)
			<-r.Context().Done()
			return
		}
		body, _ := io.ReadAll(r.Body)
		if strings.Contains(string(body), `"sequence":2`) {
			w.WriteHeader(http.StatusForbidden)
			return
		}
		_, _ = io.WriteString(w, "OK|1|\nNONE")
	})
	eventual(t, func() bool { return strings.HasPrefix(localExchange(s, nativeBody(1), nil).Body.String(), "REPLY\n") })
	eventual(t, func() bool { return streamStarted.Load() })
	eventual(t, func() bool {
		return localExchange(s, nativeBody(2), map[string]string{"X-Duplikat-Receipt-Pending": "1"}).Code == http.StatusUnauthorized
	})
	response := localExchange(s, nativeBody(3), map[string]string{"X-Duplikat-Poll": "1"})
	if response.Code != http.StatusUnauthorized || strings.Contains(response.Body.String(), "COMMAND") {
		t.Fatalf("revoked session still returned authority: %d %q", response.Code, response.Body.String())
	}
}

func TestRedirectDoesNotReceiveBearer(t *testing.T) {
	var received atomic.Bool
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { received.Store(true) }))
	defer target.Close()
	s, _ := testAgent(t, func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, target.URL, http.StatusTemporaryRedirect)
	})
	eventual(t, func() bool { return localExchange(s, nativeBody(1), nil).Code == http.StatusBadGateway })
	if received.Load() {
		t.Fatal("agent followed an upstream redirect")
	}
}

func TestRejectsNonLocalOriginsAndBoundsSessions(t *testing.T) {
	for _, origin := range []string{"http://example.com", "http://localhost:80@evil.example", "https://example.com/path", "https://user:password@example.com", "https://example.com?token=secret", "https://example.com?"} {
		if created, err := New(Config{Upstream: origin, AllowLocalHTTP: true}); err == nil {
			created.Close()
			t.Fatalf("accepted unsafe fixed origin %q", origin)
		}
	}
	s, err := New(Config{Upstream: "https://example.invalid", MaxSessions: 1})
	if err != nil {
		t.Fatal(err)
	}
	defer s.Close()
	response := localExchange(s, nativeBody(1), map[string]string{"Origin": "http://hostile.example"})
	if response.Code != http.StatusForbidden {
		t.Fatalf("browser origin accepted: %d", response.Code)
	}
	localExchange(s, nativeBody(1), map[string]string{"X-Duplikat-Poll": "1"})
	other := strings.Replace(nativeBody(1), testSession, "different_session_"+strconv.Itoa(2), 1)
	if response = localExchange(s, other, map[string]string{"X-Duplikat-Poll": "1"}); response.Code != http.StatusServiceUnavailable {
		t.Fatalf("unbounded session accepted: %d", response.Code)
	}
}
