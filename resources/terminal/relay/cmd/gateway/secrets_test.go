package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestWakeTokenFileUsesExplicitSourceAndPreservesLegacyEnvironment(t *testing.T) {
	t.Setenv("DUPLIKAT_WAKE_TOKEN", "")
	t.Setenv("DUPLIKAT_WAKE_TOKEN_FILE", "")
	if token, err := wakeTokenFromEnvironment(); token != "" || err != nil {
		t.Fatal("empty configuration must keep wake disabled")
	}
	t.Setenv("DUPLIKAT_WAKE_TOKEN", strings.Repeat("a", 64))
	if token, err := wakeTokenFromEnvironment(); token != strings.Repeat("a", 64) || err != nil {
		t.Fatal("legacy wake environment configuration changed")
	}
	path := filepath.Join(t.TempDir(), "wake-token")
	if err := os.WriteFile(path, []byte(strings.Repeat("b", 64)+"\r\n"), 0600); err != nil {
		t.Fatal(err)
	}
	t.Setenv("DUPLIKAT_WAKE_TOKEN_FILE", path)
	if _, err := wakeTokenFromEnvironment(); err == nil {
		t.Fatal("ambiguous secret sources accepted")
	}
	t.Setenv("DUPLIKAT_WAKE_TOKEN", "")
	if token, err := wakeTokenFromEnvironment(); token != strings.Repeat("b", 64) || err != nil {
		t.Fatal("file token not loaded exactly")
	}
}

func TestInvalidWakeTokenFilesFailWithoutLeakingPathsOrValues(t *testing.T) {
	t.Setenv("DUPLIKAT_WAKE_TOKEN", "")
	directory := t.TempDir()
	for _, current := range []struct{ name, content string }{{"empty", ""}, {"newline", "\n"}, {"short", "abc"}, {"invalid", strings.Repeat("/", 64)}, {"too-long-token", strings.Repeat("a", 257)}, {"oversized", strings.Repeat("secret", 100)}} {
		path := filepath.Join(directory, current.name)
		if err := os.WriteFile(path, []byte(current.content), 0600); err != nil {
			t.Fatal(err)
		}
		t.Setenv("DUPLIKAT_WAKE_TOKEN_FILE", path)
		if _, err := wakeTokenFromEnvironment(); err == nil || strings.Contains(err.Error(), directory) || strings.Contains(err.Error(), "secretsecret") {
			t.Fatal("invalid secret accepted or included in an error")
		}
	}
	for _, path := range []string{directory, filepath.Join(directory, "missing-secret"), "relative-token"} {
		t.Setenv("DUPLIKAT_WAKE_TOKEN_FILE", path)
		if _, err := wakeTokenFromEnvironment(); err == nil {
			t.Fatal("unsafe secret path accepted")
		}
	}
}
