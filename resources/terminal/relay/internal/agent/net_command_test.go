package agent

import (
	"fmt"
	"io"
	"net/http"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func netCommandLine() string {
	issued := time.Now().UnixMilli()
	return fmt.Sprintf("NETCOMMAND|%s|open|EURUSD.a|buy|10000|0|0|0|123|%d|%d|0|0|%d|%s", testID, issued, issued+10000, issued-1000, strings.Repeat("a", 64))
}

func TestNetCommandReplyIsValidatedWithoutChangingLegacyParsing(t *testing.T) {
	line := netCommandLine()
	command, valid := parseCommand(line)
	if !valid || command.line != line || command.id != testID || command.expires <= time.Now().UnixMilli() {
		t.Fatalf("valid NETCOMMAND lost its exact envelope: %#v valid=%t", command, valid)
	}
	if !validReply("OK|7|\n"+line, 7) || validReply("OK|7|\n"+line, 8) {
		t.Fatal("NETCOMMAND reply bypassed acknowledgement sequence matching")
	}
	if !validReply("OK|7|\r\n"+line+"\r\n", 7) || validReply("OK|7|\n"+strings.Replace(line, "|open|", "|op\ren|", 1), 7) {
		t.Fatal("NETCOMMAND reply must accept CRLF boundaries without normalizing embedded control characters")
	}
	for _, invalid := range []string{strings.Replace(line, "|open|", "|amend|", 1), line + "|extra", line + "\n"} {
		if _, valid := parseCommand(invalid); valid {
			t.Fatal("malformed NETCOMMAND accepted")
		}
	}
	legacy := strings.Replace(commandLine(), "|open|", "|amend|", 1)
	if _, valid := parseCommand(legacy); !valid {
		t.Fatal("legacy amend command no longer accepted")
	}
}

func TestNetExchangeCommandIsNotReplayedByPushOrReconnect(t *testing.T) {
	line := netCommandLine()
	var streams atomic.Int32
	s, _ := testAgent(t, func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/exchange" {
			_, _ = io.WriteString(w, "OK|1|\n"+line)
			return
		}
		streams.Add(1)
		w.Header().Set("Content-Type", "text/event-stream")
		_, _ = fmt.Fprintf(w, "event: command\ndata: %s\n\nevent: command\ndata: %s\n\n", line, line)
		w.(http.Flusher).Flush()
	})

	eventual(t, func() bool { return localExchange(s, nativeBody(1), nil).Body.String() == "REPLY\nOK|1|\n"+line })
	eventual(t, func() bool { return streams.Load() >= 2 })

	for i := 0; i < 10; i++ {
		if response := localExchange(s, nativeBody(2), map[string]string{"X-Duplikat-Poll": "1"}).Body.String(); response != "WAIT" {
			t.Fatalf("NETCOMMAND from HTTP reply was delivered again by SSE: %q", response)
		}
	}
	if response := localExchange(s, nativeBody(1), nil).Body.String(); response != "REPLY\nOK|1|\n"+line {
		t.Fatal("NETCOMMAND cached reply changed after reconnect")
	}
}

func TestExpiredNetCommandIsDiscardedBeforeDelivery(t *testing.T) {
	fields := strings.Split(netCommandLine(), "|")
	fields[10] = fmt.Sprint(time.Now().Add(-20 * time.Second).UnixMilli())
	fields[11] = fmt.Sprint(time.Now().Add(-10 * time.Second).UnixMilli())
	line := strings.Join(fields, "|")
	var streams atomic.Int32
	s, _ := testAgent(t, func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/exchange" {
			_, _ = io.WriteString(w, "OK|1|\nNONE")
			return
		}
		streams.Add(1)
		w.Header().Set("Content-Type", "text/event-stream")
		_, _ = fmt.Fprintf(w, "event: command\ndata: %s\n\n", line)
		w.(http.Flusher).Flush()
	})

	eventual(t, func() bool { return localExchange(s, nativeBody(1), nil).Body.String() == "REPLY\nOK|1|\nNONE" })
	eventual(t, func() bool { return streams.Load() >= 2 })

	if response := localExchange(s, nativeBody(2), map[string]string{"X-Duplikat-Poll": "1"}).Body.String(); response != "WAIT" {
		t.Fatalf("expired NETCOMMAND was delivered: %q", response)
	}
}
