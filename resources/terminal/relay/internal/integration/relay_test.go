package integration

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"

	"duplikat/relay/internal/agent"
	"duplikat/relay/internal/gateway"
)

const commandID = "0c753953-1ce3-45e6-b373-de28f22b9565"

type snapshot struct {
	SessionID string `json:"session_id"`
	Sequence  int64  `json:"sequence"`
	Receipts  []struct {
		CommandID string `json:"command_id"`
		Status    string `json:"status"`
	} `json:"receipts"`
}

type terminal struct {
	scope, link, session, reply string
	sequence                    int64
	uploads, claims             int
}

// Laravel's durable queue and authentication are represented here; both relay
// components use their real HTTP handlers and real SSE connections.
type laravelFixture struct {
	mu                          sync.Mutex
	terminals                   map[string]*terminal
	masterToken, followerToken  string
	command                     string
	queued, dispatched, receipt bool
	dispatchCount, receiptCount int
	initialClaim                chan string
	netting                     bool
}

func (fixture *laravelFixture) ServeHTTP(writer http.ResponseWriter, request *http.Request) {
	fixture.mu.Lock()
	defer fixture.mu.Unlock()
	token := strings.TrimPrefix(request.Header.Get("Authorization"), "Bearer ")
	current := fixture.terminals[token]
	if request.Method != http.MethodPost || current == nil {
		writer.WriteHeader(http.StatusUnauthorized)
		return
	}
	writer.Header().Set("Content-Type", "text/plain; charset=utf-8")
	writer.Header().Set("X-Duplikat-Scope", current.scope)
	writer.Header().Set("X-Duplikat-Link", current.link)
	if fixture.queued && current.scope == fixture.terminals[fixture.masterToken].scope {
		writer.Header().Set("X-Duplikat-Pending", fixture.terminals[fixture.followerToken].link)
	}
	if request.URL.Path == "/api/terminal/v1/exchange" {
		var payload snapshot
		if json.NewDecoder(request.Body).Decode(&payload) != nil || payload.SessionID == "" || payload.Sequence < 1 {
			writer.WriteHeader(http.StatusUnprocessableEntity)
			return
		}
		if current.sequence == payload.Sequence {
			_, _ = io.WriteString(writer, current.reply)
			return
		}
		if current.sequence > payload.Sequence {
			writer.WriteHeader(http.StatusConflict)
			return
		}
		current.session, current.sequence = payload.SessionID, payload.Sequence
		current.uploads++
		ack := ""
		if token == fixture.masterToken && !fixture.dispatched {
			fixture.queueCommand()
			writer.Header().Set("X-Duplikat-Pending", fixture.terminals[fixture.followerToken].link)
		}
		if token == fixture.followerToken && len(payload.Receipts) == 1 {
			if !fixture.dispatched || payload.Receipts[0].CommandID != commandID || payload.Receipts[0].Status != "filled" {
				writer.WriteHeader(http.StatusUnprocessableEntity)
				return
			}
			fixture.receipt = true
			fixture.receiptCount++
			ack = commandID
		}
		current.reply = fmt.Sprintf("OK|%d|%s\nNONE", payload.Sequence, ack)
		_, _ = io.WriteString(writer, current.reply)
		return
	}
	var payload struct {
		SessionID string `json:"session_id"`
	}
	if json.NewDecoder(request.Body).Decode(&payload) != nil || current.session == "" || payload.SessionID != current.session {
		writer.WriteHeader(http.StatusConflict)
		return
	}
	switch request.URL.Path {
	case "/api/terminal/v1/session":
		writer.WriteHeader(http.StatusOK)
	case "/api/terminal/v1/claim":
		current.claims++
		if current.claims == 1 {
			fixture.initialClaim <- token
		}
		if token == fixture.followerToken && fixture.queued && !fixture.dispatched {
			fixture.queued, fixture.dispatched = false, true
			fixture.dispatchCount++
			_, _ = io.WriteString(writer, fixture.command)
		} else {
			writer.WriteHeader(http.StatusNoContent)
		}
	default:
		writer.WriteHeader(http.StatusNotFound)
	}
}

func (fixture *laravelFixture) queueCommand() {
	fixture.queued = true
	issued := time.Now().UnixMilli()
	fixture.command = fmt.Sprintf("COMMAND|%s|open|EURUSD.a|buy|10000|0|0|0|1000000012|%d|%d", commandID, issued, issued+10000)
	if fixture.netting {
		fixture.command = fmt.Sprintf("NETCOMMAND|%s|open|EURUSD.a|buy|10000|0|0|0|1000000012|%d|%d|0|0|%d|%s", commandID, issued, issued+10000, issued-1000, strings.Repeat("a", 64))
	}
}

func localExchange(t *testing.T, client *http.Client, endpoint, token, body string, pollOnly bool) string {
	t.Helper()
	request, err := http.NewRequest(http.MethodPost, endpoint+"/exchange", strings.NewReader(body))
	if err != nil {
		t.Fatal(err)
	}
	request.Header.Set("Authorization", "Bearer "+token)
	request.Header.Set("Content-Type", "application/json")
	if pollOnly {
		request.Header.Set("X-Duplikat-Poll", "1")
	}
	response, err := client.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	content, err := io.ReadAll(response.Body)
	if err != nil || response.StatusCode != http.StatusOK {
		t.Fatalf("local exchange failed: status=%d body=%q error=%v", response.StatusCode, content, err)
	}
	return string(content)
}

func awaitLocal(t *testing.T, client *http.Client, endpoint, token, body, prefix string, pollOnly bool) string {
	t.Helper()
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	ticker := time.NewTicker(5 * time.Millisecond)
	defer ticker.Stop()
	for {
		result := localExchange(t, client, endpoint, token, body, pollOnly)
		if strings.HasPrefix(result, prefix) {
			return result
		}
		if result != "WAIT" {
			t.Fatalf("expected WAIT before %q, got %q", prefix, result)
		}
		select {
		case <-ctx.Done():
			t.Fatalf("local agent did not return %q", prefix)
		case <-ticker.C:
		}
	}
}

func TestMasterSnapshotPushesToFollowerWithoutAnotherFollowerUploadAndAcknowledgesOnce(t *testing.T) {
	for _, current := range []struct {
		name        string
		netting     bool
		privateWake bool
	}{{"legacy", false, false}, {"netting", true, false}, {"private_wake", false, true}, {"netting_private_wake", true, true}} {
		t.Run(current.name, func(t *testing.T) {
			masterSnapshotPushesToFollowerAndAcknowledgesOnce(t, current.netting, current.privateWake)
		})
	}
}

func masterSnapshotPushesToFollowerAndAcknowledgesOnce(t *testing.T, netting, privateWake bool) {
	t.Helper()
	masterToken := "dt_" + strings.Repeat("a", 64)
	followerToken := "dt_" + strings.Repeat("b", 64)
	foreignToken := "dt_" + strings.Repeat("c", 64)
	scopeA, scopeB := strings.Repeat("a", 64), strings.Repeat("b", 64)
	fixture := &laravelFixture{
		terminals: map[string]*terminal{
			masterToken:   {scope: scopeA, link: "1"},
			followerToken: {scope: scopeA, link: "2"},
			// The same link ID under another tenant tests the gateway's scope key.
			foreignToken: {scope: scopeB, link: "2"},
		},
		masterToken: masterToken, followerToken: followerToken,
		initialClaim: make(chan string, 3),
		netting:      netting,
	}
	laravelServer := httptest.NewServer(fixture)
	t.Cleanup(laravelServer.Close)
	relay, err := gateway.New(gateway.Config{
		LaravelURL: laravelServer.URL, AllowLocalHTTP: true,
		RequestTimeout: 2 * time.Second, KeepAlive: time.Hour,
		WakeToken: strings.Repeat("w", 32),
	})
	if err != nil {
		t.Fatal(err)
	}
	gatewayServer := httptest.NewServer(relay)
	t.Cleanup(func() { relay.Close(); gatewayServer.Close() })
	sidecar, err := agent.New(agent.Config{
		Upstream: gatewayServer.URL, AllowLocalHTTP: true, UploadTimeout: 2 * time.Second,
	})
	if err != nil {
		t.Fatal(err)
	}
	agentServer := httptest.NewServer(sidecar)
	t.Cleanup(func() { sidecar.Close(); agentServer.Close() })
	client := &http.Client{Timeout: 2 * time.Second}
	t.Cleanup(client.CloseIdleConnections)

	followerBody := `{"session_id":"follower_session_123","sequence":1,"receipts":[]}`
	foreignBody := `{"session_id":"foreign_session_1234","sequence":1,"receipts":[]}`
	masterBody := `{"session_id":"master_session_12345","sequence":1,"receipts":[]}`
	for _, initial := range []struct{ token, body string }{{followerToken, followerBody}, {foreignToken, foreignBody}} {
		reply := awaitLocal(t, client, agentServer.URL, initial.token, initial.body, "REPLY\n", false)
		if reply != "REPLY\nOK|1|\nNONE" {
			t.Fatalf("unexpected registration reply: %q", reply)
		}
	}
	started := make(map[string]bool)
	for !started[followerToken] || !started[foreignToken] {
		select {
		case token := <-fixture.initialClaim:
			started[token] = true
		case <-time.After(5 * time.Second):
			t.Fatal("real SSE streams did not authenticate and perform startup claims")
		}
	}

	if privateWake {
		fixture.mu.Lock()
		fixture.queueCommand()
		fixture.mu.Unlock()
		request, _ := http.NewRequest(http.MethodPost, gatewayServer.URL+"/internal/wake", strings.NewReader(fmt.Sprintf(`{"scope":%q,"links":[2]}`, scopeA)))
		request.Header.Set("Authorization", "Bearer "+strings.Repeat("w", 32))
		response, err := client.Do(request)
		if err != nil {
			t.Fatal(err)
		}
		response.Body.Close()
		if response.StatusCode != http.StatusNoContent {
			t.Fatalf("private wake failed: %d", response.StatusCode)
		}
	} else {
		if reply := awaitLocal(t, client, agentServer.URL, masterToken, masterBody, "REPLY\n", false); reply != "REPLY\nOK|1|\nNONE" {
			t.Fatalf("unexpected master reply: %q", reply)
		}
	}
	pushed := awaitLocal(t, client, agentServer.URL, followerToken, followerBody, "PUSH\n", true)
	fixture.mu.Lock()
	expectedCommand := fixture.command
	followerUploads := fixture.terminals[followerToken].uploads
	fixture.mu.Unlock()
	if pushed != "PUSH\n"+expectedCommand || followerUploads != 1 {
		t.Fatalf("push required another follower upload or changed command: uploads=%d push=%q", followerUploads, pushed)
	}
	if result := localExchange(t, client, agentServer.URL, followerToken, followerBody, true); result != "WAIT" {
		t.Fatalf("command was delivered twice before its receipt: %q", result)
	}

	receiptBody := fmt.Sprintf(`{"session_id":"follower_session_123","sequence":2,"receipts":[{"command_id":"%s","status":"filled"}]}`, commandID)
	expectedReceipt := "REPLY\nOK|2|" + commandID + "\nNONE"
	if reply := awaitLocal(t, client, agentServer.URL, followerToken, receiptBody, "REPLY\n", false); reply != expectedReceipt {
		t.Fatalf("receipt acknowledgement mismatch: %q", reply)
	}
	if replay := localExchange(t, client, agentServer.URL, followerToken, receiptBody, false); replay != expectedReceipt {
		t.Fatalf("same receipt snapshot did not return the cached acknowledgement: %q", replay)
	}

	// Observe local queues while all connections remain live. These polls never
	// upload new snapshots or refresh follower authority at Laravel.
	observation := time.NewTimer(100 * time.Millisecond)
	defer observation.Stop()
	ticker := time.NewTicker(5 * time.Millisecond)
	defer ticker.Stop()
observe:
	for {
		for _, current := range []struct{ token, body string }{{followerToken, receiptBody}, {foreignToken, foreignBody}} {
			if result := localExchange(t, client, agentServer.URL, current.token, current.body, true); result != "WAIT" {
				t.Fatalf("duplicate or foreign-tenant push: %q", result)
			}
		}
		select {
		case <-observation.C:
			break observe
		case <-ticker.C:
		}
	}
	fixture.mu.Lock()
	defer fixture.mu.Unlock()
	if fixture.dispatchCount != 1 || fixture.receiptCount != 1 || !fixture.receipt {
		t.Fatalf("delivery was not acknowledged exactly once: dispatch=%d receipt=%d", fixture.dispatchCount, fixture.receiptCount)
	}
	masterUploads := 1
	if privateWake {
		masterUploads = 0
	}
	if fixture.terminals[followerToken].uploads != 2 || fixture.terminals[foreignToken].uploads != 1 || fixture.terminals[masterToken].uploads != masterUploads {
		t.Fatal("local polling or cached replies uploaded additional snapshots")
	}
	if fixture.terminals[foreignToken].claims != 1 {
		t.Fatalf("master notification woke another tenant: %d foreign claims", fixture.terminals[foreignToken].claims)
	}
}
