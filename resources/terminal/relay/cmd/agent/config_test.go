package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestConfigurationRejectsUnknownFieldsAndTrailingObjects(t *testing.T) {
	path := filepath.Join(t.TempDir(), "agent.json")
	for _, value := range []string{`{"upstream":"https://duplikat.trade","token":"private"}`, `{"upstream":"https://duplikat.trade"}{}`, `{}`, `{"upstream":4}`} {
		_ = os.WriteFile(path, []byte(value), 0600)
		if _, err := loadConfig(path); err == nil {
			t.Fatalf("invalid config accepted: %s", value)
		}
	}
	_ = os.WriteFile(path, []byte(`{"upstream":"https://duplikat.trade","listen":"127.0.0.1:8091"}`), 0600)
	config, err := loadConfig(path)
	if err != nil || config.Upstream != "https://duplikat.trade" || config.Listen != "127.0.0.1:8091" {
		t.Fatalf("valid config rejected: %v", err)
	}
}
