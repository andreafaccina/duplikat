package gateway

import (
	"strings"
	"testing"
)

func TestNetCommandEventForwardsExactReferencesAndEnvelope(t *testing.T) {
	line := "NETCOMMAND|d514864b-30a7-45e8-a2f3-6dd3683f7873|close|EURUSD.a|sell|10000|18446744073709551615|0|0|123|1000|11000|18446744073709551614|20000|1|" + strings.Repeat("a", 64)

	event, err := commandEvent([]byte(line))

	expected := "id: d514864b-30a7-45e8-a2f3-6dd3683f7873\nevent: command\ndata: " + line + "\n\n"
	if err != nil || event != expected {
		t.Fatalf("NETCOMMAND envelope changed: event=%q error=%v", event, err)
	}
	for _, invalid := range []string{
		strings.Replace(line, "|close|", "|amend|", 1),
		line + "|extra", line + "\nevent: command", line + "\x00",
	} {
		if _, err := commandEvent([]byte(invalid)); err == nil {
			t.Fatal("invalid NETCOMMAND became an SSE event")
		}
	}
}

func TestLegacyCommandEventRemainsUnchanged(t *testing.T) {
	for _, line := range []string{testCommand, strings.Replace(testCommand, "|open|", "|amend|", 1)} {
		event, err := commandEvent([]byte(line))
		if err != nil || event != "id: d514864b-30a7-45e8-a2f3-6dd3683f7873\nevent: command\ndata: "+line+"\n\n" {
			t.Fatalf("legacy command behavior changed: %q %v", event, err)
		}
	}
}
