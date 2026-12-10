package agent

import (
	"fmt"
	"io"
	"net/http"
	"strings"
	"testing"
)

func TestDurableJournalAcknowledgementPreservesCommandsAndRejectsMalformedFrames(t *testing.T) {
	ack := "DUPLIKATSEQUENCE|" + testID + "|9007199254740991"
	for _, command := range []string{"NONE", commandLine(), netCommandLine()} {
		reply := "OK|7|\n" + command + "\n" + ack
		if !validReply(reply, 7) || !validReply(strings.ReplaceAll(reply, "\n", "\r\n"), 7) {
			t.Fatal("journal acknowledgement rejected")
		}
		for _, invalid := range []string{ack + "|extra", strings.Replace(ack, "9007199254740991", "9007199254740992", 1), strings.Replace(ack, "9007199254740991", "01", 1), "DUPLIKATSEQUENCE|bad|1", ack + "\nextra", strings.Replace(ack, "SEQUENCE", "SEQ\rUENCE", 1)} {
			if validReply("OK|7|\n"+command+"\n"+invalid, 7) {
				t.Fatal("malformed journal acknowledgement accepted")
			}
		}
	}
}

func TestJournalReplySurvivesLocalExchangeCacheWithoutLosingItsAcknowledgement(t *testing.T) {
	reply := "OK|1|\nNONE\nDUPLIKATSEQUENCE|" + testID + "|32"
	s, _ := testAgent(t, func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/exchange" {
			_, _ = io.WriteString(w, reply)
			return
		}
		w.Header().Set("Content-Type", "text/event-stream")
		w.(http.Flusher).Flush()
		<-r.Context().Done()
	})
	body := strings.TrimSuffix(nativeBody(1), "}") + fmt.Sprintf(`,"event_journal":{"stream_id":%q,"events":[]}}`, testID)
	eventual(t, func() bool { return localExchange(s, body, nil).Body.String() == "REPLY\n"+reply })
	if localExchange(s, body, nil).Body.String() != "REPLY\n"+reply {
		t.Fatal("durable acknowledgement changed on replay")
	}
}
