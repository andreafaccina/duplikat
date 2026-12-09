package protocol

import (
	"strings"
	"testing"
)

const netLine = "NETCOMMAND|d514864b-30a7-45e8-a2f3-6dd3683f7873|open|EURUSD.a|buy|10000|0|0|0|123|1000|11000|0|0|1|aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"

func TestNetCommandPreservesFlatExistingAndClosingPositions(t *testing.T) {
	cases := []struct {
		name    string
		changes map[int]string
		expires int64
	}{
		{"flat open", nil, 11000},
		{"existing open with full uint64 references", map[int]string{6: "18446744073709551615", 12: "18446744073709551614", 13: "1000000000000"}, 11000},
		{"partial close", map[int]string{2: "close", 4: "sell", 6: "9007199254740993", 12: "9007199254740995", 13: "20000"}, 11000},
		{"full close", map[int]string{2: "close", 6: "1", 12: "2", 13: "10000"}, 11000},
		{"maximum amounts and lifetime", map[int]string{5: "100000000", 9: "2147483647", 11: "31000"}, 31000},
		{"minimum volume and decimal prices", map[int]string{5: "1", 7: ".5", 8: "0001.2500"}, 11000},
		{"maximum timestamp", map[int]string{10: "9223372036854775806", 11: "9223372036854775807", 14: "9223372036854775807"}, 9223372036854775807},
		{"uppercase UUID", map[int]string{1: "D514864B-30A7-45E8-A2F3-6DD3683F7873"}, 11000},
	}
	for _, current := range cases {
		t.Run(current.name, func(t *testing.T) {
			fields := strings.Split(netLine, "|")
			for index, value := range current.changes {
				fields[index] = value
			}

			expires, valid := NetCommand(fields)

			if !valid || expires != current.expires {
				t.Fatalf("valid net command rejected: valid=%t expires=%d", valid, expires)
			}
		})
	}
}

func TestNetCommandRejectsMalformedEnvelopeAndUnsafeState(t *testing.T) {
	cases := []struct {
		name    string
		changes map[int]string
	}{
		{"legacy prefix", map[int]string{0: "COMMAND"}},
		{"invalid UUID", map[int]string{1: "untrusted-command-id"}},
		{"amend", map[int]string{2: "amend"}},
		{"invalid side", map[int]string{4: "long"}},
		{"empty symbol", map[int]string{3: ""}},
		{"symbol too long", map[int]string{3: strings.Repeat("a", 41)}},
		{"non ASCII symbol", map[int]string{3: "EURUSD€"}},
		{"symbol newline", map[int]string{3: "EURUSD\nevent:command"}},
		{"zero volume", map[int]string{5: "0"}},
		{"volume over limit", map[int]string{5: "100000001"}},
		{"ticket overflow", map[int]string{6: "18446744073709551616"}},
		{"reference overflow", map[int]string{12: "18446744073709551616"}},
		{"zero magic", map[int]string{9: "0"}},
		{"magic over limit", map[int]string{9: "2147483648"}},
		{"zero issued", map[int]string{10: "0"}},
		{"issued overflow", map[int]string{10: "9223372036854775808"}},
		{"expires overflow", map[int]string{11: "9223372036854775808"}},
		{"same expiration", map[int]string{11: "1000"}},
		{"negative lifetime", map[int]string{11: "999"}},
		{"lifetime over 30 seconds", map[int]string{11: "31001"}},
		{"before volume over limit", map[int]string{13: "1000000000001"}},
		{"zero history timestamp", map[int]string{14: "0"}},
		{"history timestamp overflow", map[int]string{14: "9223372036854775808"}},
		{"hash uppercase", map[int]string{15: strings.Repeat("A", 64)}},
		{"hash non hex", map[int]string{15: strings.Repeat("g", 64)}},
		{"hash short", map[int]string{15: strings.Repeat("a", 63)}},
		{"hash long", map[int]string{15: strings.Repeat("a", 65)}},
		{"flat ticket nonzero", map[int]string{6: "1"}},
		{"flat reference nonzero", map[int]string{12: "1"}},
		{"existing open without ticket", map[int]string{12: "1", 13: "10000"}},
		{"existing open without reference", map[int]string{6: "1", 13: "10000"}},
		{"close flat", map[int]string{2: "close"}},
		{"close exceeds existing volume", map[int]string{2: "close", 6: "1", 12: "2", 13: "9999"}},
	}
	for _, current := range cases {
		t.Run(current.name, func(t *testing.T) {
			fields := strings.Split(netLine, "|")
			for index, value := range current.changes {
				fields[index] = value
			}
			if _, valid := NetCommand(fields); valid {
				t.Fatal("malformed command accepted")
			}
		})
	}
	for _, fields := range [][]string{nil, strings.Split(netLine, "|")[:15], append(strings.Split(netLine, "|"), "extra")} {
		if _, valid := NetCommand(fields); valid {
			t.Fatal("non-exact field count accepted")
		}
	}
}

func TestNetCommandRejectsNonCanonicalUnsignedFields(t *testing.T) {
	for _, index := range []int{5, 6, 9, 10, 11, 12, 13, 14} {
		for _, value := range []string{"", "-1", "+1", "01", " 1", "1 ", "1.0", "1e1", "1\x00", "١"} {
			fields := strings.Split(netLine, "|")
			fields[index] = value
			if _, valid := NetCommand(fields); valid {
				t.Errorf("field %d accepted non-canonical unsigned decimal %q", index, value)
			}
		}
	}
}

func TestNetCommandRejectsInvalidProtocolPrices(t *testing.T) {
	for _, index := range []int{7, 8} {
		for _, value := range []string{"", ".", "-1", "+1", "1e2", "NaN", "Inf", "1000000000", "1\n", strings.Repeat("0", 26)} {
			fields := strings.Split(netLine, "|")
			fields[index] = value
			if _, valid := NetCommand(fields); valid {
				t.Errorf("field %d accepted invalid price %q", index, value)
			}
		}
	}
}
