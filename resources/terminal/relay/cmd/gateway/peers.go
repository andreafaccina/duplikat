package main

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"runtime"
	"strings"
)

// Peer destinations are deployment configuration only; requests cannot supply or override them.
func peerConfigurationFromEnvironment() ([]string, string, error) {
	raw, path := os.Getenv("DUPLIKAT_PEER_ORIGINS"), os.Getenv("DUPLIKAT_PEER_SECRET_FILE")
	if raw == "" && path == "" {
		return nil, "", nil
	}
	if len(raw) > 8192 || path == "" {
		return nil, "", errors.New("peer wake configuration requires a private secret file")
	}
	var origins []string
	if raw != "" && (json.Unmarshal([]byte(raw), &origins) != nil || origins == nil || len(origins) > 16) {
		return nil, "", errors.New("peer origins must be a bounded JSON array")
	}
	info, err := os.Lstat(path)
	if !filepath.IsAbs(path) || err != nil || !info.Mode().IsRegular() || info.Size() < 32 || info.Size() > 512 || (runtime.GOOS != "windows" && info.Mode().Perm()&0077 != 0) {
		return nil, "", errors.New("peer secret file is invalid or unreadable")
	}
	content, err := os.ReadFile(path)
	if err != nil {
		return nil, "", errors.New("peer secret file is invalid or unreadable")
	}
	secret := strings.TrimRight(string(content), "\r\n")
	if !wakeTokenFilePattern.MatchString(secret) {
		return nil, "", errors.New("peer secret file has invalid contents")
	}
	return origins, secret, nil
}
