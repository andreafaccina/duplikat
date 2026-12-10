package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestPeerConfigurationUsesOnlyFixedOriginsAndPrivateSecretFile(t *testing.T) {
	path := filepath.Join(t.TempDir(), "peer-secret")
	secret := strings.Repeat("a", 48)
	if err := os.WriteFile(path, []byte(secret+"\n"), 0600); err != nil {
		t.Fatal(err)
	}
	t.Setenv("DUPLIKAT_PEER_ORIGINS", `["https://gateway-b.internal"]`)
	t.Setenv("DUPLIKAT_PEER_SECRET_FILE", path)
	origins, value, err := peerConfigurationFromEnvironment()
	if err != nil || len(origins) != 1 || origins[0] != "https://gateway-b.internal" || value != secret {
		t.Fatal("valid peer configuration rejected")
	}
	t.Setenv("DUPLIKAT_PEER_SECRET_FILE", "")
	if _, _, err := peerConfigurationFromEnvironment(); err == nil || strings.Contains(err.Error(), secret) {
		t.Fatal("missing file accepted or secret exposed")
	}
	t.Setenv("DUPLIKAT_PEER_ORIGINS", "not-json")
	t.Setenv("DUPLIKAT_PEER_SECRET_FILE", path)
	if _, _, err := peerConfigurationFromEnvironment(); err == nil {
		t.Fatal("non-JSON peer configuration accepted")
	}
}
