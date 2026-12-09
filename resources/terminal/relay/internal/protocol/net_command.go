// Package protocol validates the additional netting command envelope.
package protocol

import (
	"regexp"
	"strconv"
)

var (
	netID      = regexp.MustCompile(`^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$`)
	netSymbol  = regexp.MustCompile(`^[A-Za-z0-9_.#-]{1,40}$`)
	netDigits  = regexp.MustCompile(`^(0|[1-9][0-9]*)$`)
	netPrice   = regexp.MustCompile(`^([0-9]+(\.[0-9]*)?|\.[0-9]+)$`)
	netHistory = regexp.MustCompile(`^[a-f0-9]{64}$`)
)

func unsigned(value string, maximum uint64) (uint64, bool) {
	if len(value) > 20 || !netDigits.MatchString(value) {
		return 0, false
	}
	parsed, err := strconv.ParseUint(value, 10, 64)
	return parsed, err == nil && parsed <= maximum
}

func price(value string) bool {
	if len(value) > 25 || !netPrice.MatchString(value) {
		return false
	}
	parsed, err := strconv.ParseFloat(value, 64)
	return err == nil && parsed >= 0 && parsed < 1000000000
}

// NetCommand returns the expiration only after validating the exact 16 fields.
// References remain strings in the forwarded line, including full uint64 IDs.
func NetCommand(fields []string) (int64, bool) {
	if len(fields) != 16 || fields[0] != "NETCOMMAND" || !netID.MatchString(fields[1]) || (fields[2] != "open" && fields[2] != "close") ||
		!netSymbol.MatchString(fields[3]) || (fields[4] != "buy" && fields[4] != "sell") || !price(fields[7]) || !price(fields[8]) || !netHistory.MatchString(fields[15]) {
		return 0, false
	}
	volume, validVolume := unsigned(fields[5], 100000000)
	ticket, validTicket := unsigned(fields[6], ^uint64(0))
	magic, validMagic := unsigned(fields[9], 2147483647)
	issued, validIssued := unsigned(fields[10], 9223372036854775807)
	expires, validExpires := unsigned(fields[11], 9223372036854775807)
	position, validPosition := unsigned(fields[12], ^uint64(0))
	before, validBefore := unsigned(fields[13], 1000000000000)
	history, validHistory := unsigned(fields[14], 9223372036854775807)
	if !validVolume || volume == 0 || !validTicket || !validMagic || magic == 0 || !validIssued || issued == 0 || !validExpires ||
		expires <= issued || expires-issued > 30000 || !validPosition || !validBefore || !validHistory || history == 0 {
		return 0, false
	}
	if before == 0 {
		if fields[2] != "open" || ticket != 0 || position != 0 {
			return 0, false
		}
	} else if ticket == 0 || position == 0 {
		return 0, false
	}
	if fields[2] == "close" && before < volume {
		return 0, false
	}
	return int64(expires), true
}
