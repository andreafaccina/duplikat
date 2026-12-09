package gateway

import (
	"context"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

const testWakeToken = "local_test_wake_token_12345678901234567890"

func wakeRequest(relay *Gateway, method, body string, authorization ...string) *httptest.ResponseRecorder {
	request := httptest.NewRequest(method, "http://127.0.0.1/internal/wake", strings.NewReader(body))
	for _, value := range authorization {
		request.Header.Add("Authorization", value)
	}
	writer := httptest.NewRecorder()
	relay.ServeHTTP(writer, request)
	return writer
}

func wakeGateway(t *testing.T, token string) *Gateway {
	t.Helper()
	relay, err := New(Config{LaravelURL: "https://unused.invalid", WakeToken: token})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(relay.Close)
	return relay
}

func registerWakeSession(t *testing.T, relay *Gateway, scope string, link uint64) *session {
	t.Helper()
	ctx, cancel := context.WithCancel(context.Background())
	active := &session{identity: identity{scope, link}, ctx: ctx, cancel: cancel, wake: make(chan struct{}, 1)}
	if !relay.register(active) {
		cancel()
		t.Fatal("could not register test session")
	}
	return active
}

func TestPrivateWakeSignalsOnlySelectedAuthenticatedSessions(t *testing.T) {
	relay := wakeGateway(t, testWakeToken)
	first := registerWakeSession(t, relay, testScopeA, 1)
	selected := registerWakeSession(t, relay, testScopeA, 2)
	foreign := registerWakeSession(t, relay, testScopeB, 2)
	body := fmt.Sprintf(`{"scope":%q,"links":[2,99]}`, testScopeA)

	response := wakeRequest(relay, http.MethodPost, body, "Bearer "+testWakeToken)

	if response.Code != http.StatusNoContent || response.Body.Len() != 0 {
		t.Fatalf("valid wake response = %d %q", response.Code, response.Body.String())
	}
	if len(selected.wake) != 1 || len(first.wake) != 0 || len(foreign.wake) != 0 || len(relay.sessions) != 3 {
		t.Fatal("wake changed authority or signalled a different scope/link")
	}
	if retry := wakeRequest(relay, http.MethodPost, body, "Bearer "+testWakeToken); retry.Code != http.StatusNoContent || len(selected.wake) != 1 {
		t.Fatal("repeated hints must coalesce without blocking")
	}
	if empty := wakeRequest(relay, http.MethodPost, fmt.Sprintf(`{"scope":%q,"links":[]}`, testScopeA), "Bearer "+testWakeToken); empty.Code != http.StatusNoContent {
		t.Fatalf("empty no-op wake rejected: %d", empty.Code)
	}
}

func TestPrivateWakeIsDisabledByDefaultAndRequiresExactServerBearer(t *testing.T) {
	body := fmt.Sprintf(`{"scope":%q,"links":[2]}`, testScopeA)
	disabled := wakeGateway(t, "")
	for _, method := range []string{http.MethodGet, http.MethodPost} {
		if response := wakeRequest(disabled, method, body, "Bearer "+testWakeToken); response.Code != http.StatusNotFound {
			t.Fatalf("disabled private route exposed: %d", response.Code)
		}
	}
	relay := wakeGateway(t, testWakeToken)
	if response := wakeRequest(relay, http.MethodGet, body); response.Code != http.StatusMethodNotAllowed || response.Header().Get("Allow") != "POST" {
		t.Fatalf("wrong method = %d allow=%q", response.Code, response.Header().Get("Allow"))
	}
	for _, auth := range [][]string{
		nil, {"Bearer wrong"}, {testWakeToken}, {"bearer " + testWakeToken},
		{"Bearer " + testWakeToken + "extra"}, {"Bearer " + testWakeToken, "Bearer " + testWakeToken},
	} {
		response := wakeRequest(relay, http.MethodPost, body, auth...)
		if response.Code != http.StatusUnauthorized || strings.Contains(response.Body.String(), testWakeToken) || strings.Contains(response.Body.String(), "wrong") {
			t.Fatalf("invalid authentication leaked data or passed: %d %q", response.Code, response.Body.String())
		}
	}
}

func TestPrivateWakeRejectsInvalidConfigurationWithoutEchoingToken(t *testing.T) {
	for _, token := range []string{"short", strings.Repeat("a", 257), "invalid/wake/token/12345678901234567890", strings.Repeat(" ", 32)} {
		if relay, err := New(Config{LaravelURL: "https://unused.invalid", WakeToken: token}); err == nil {
			relay.Close()
			t.Fatal("invalid wake token configuration accepted")
		} else if strings.Contains(err.Error(), token) {
			t.Fatal("wake configuration error exposed the token")
		}
	}
}

func TestPrivateWakeBoundsAndValidatesRoutingBeforeSignalling(t *testing.T) {
	relay := wakeGateway(t, testWakeToken)
	selected := registerWakeSession(t, relay, testScopeA, 2)
	cases := []struct {
		name, body string
		status     int
	}{
		{"empty", "", 400},
		{"malformed", `{"scope":`, 400},
		{"trailing document", `{}` + `{}`, 400},
		{"oversized", strings.Repeat(" ", maxWakeBytes+1), 400},
		{"root array", `[]`, 422},
		{"unknown field", fmt.Sprintf(`{"scope":%q,"links":[2],"command":"untrusted"}`, testScopeA), 422},
		{"missing scope", `{"links":[2]}`, 422},
		{"invalid scope", `{"scope":"foreign","links":[2]}`, 422},
		{"null links", fmt.Sprintf(`{"scope":%q,"links":null}`, testScopeA), 422},
		{"missing links", fmt.Sprintf(`{"scope":%q}`, testScopeA), 422},
		{"zero link", fmt.Sprintf(`{"scope":%q,"links":[2,0]}`, testScopeA), 422},
		{"duplicate link", fmt.Sprintf(`{"scope":%q,"links":[2,2]}`, testScopeA), 422},
		{"negative link", fmt.Sprintf(`{"scope":%q,"links":[-2]}`, testScopeA), 422},
		{"decimal link", fmt.Sprintf(`{"scope":%q,"links":[2.0]}`, testScopeA), 422},
		{"string link", fmt.Sprintf(`{"scope":%q,"links":["2"]}`, testScopeA), 422},
		{"overflow link", fmt.Sprintf(`{"scope":%q,"links":[18446744073709551616]}`, testScopeA), 422},
		{"too many links", fmt.Sprintf(`{"scope":%q,"links":[%s]}`, testScopeA, strings.Repeat("2,", 100)+"2"), 422},
	}
	for _, current := range cases {
		t.Run(current.name, func(t *testing.T) {
			response := wakeRequest(relay, http.MethodPost, current.body, "Bearer "+testWakeToken)
			if response.Code != current.status || len(selected.wake) != 0 {
				t.Fatalf("invalid routing signalled a stream or status changed: %d %q", response.Code, response.Body.String())
			}
		})
	}
	links := make([]string, 100)
	for index := range links {
		links[index] = fmt.Sprint(index + 1)
	}
	body := fmt.Sprintf(`{"scope":%q,"links":[%s]}`, testScopeA, strings.Join(links, ","))
	if response := wakeRequest(relay, http.MethodPost, body, "Bearer "+testWakeToken); response.Code != http.StatusNoContent || len(selected.wake) != 1 {
		t.Fatalf("valid 100-link boundary rejected: %d", response.Code)
	}
}
