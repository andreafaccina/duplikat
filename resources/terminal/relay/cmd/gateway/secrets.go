package main

import (
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"strings"
)

var wakeTokenFilePattern = regexp.MustCompile(`^[A-Za-z0-9_-]{32,256}$`)

func wakeTokenFromEnvironment() (string, error) {
	value, path := os.Getenv("DUPLIKAT_WAKE_TOKEN"), os.Getenv("DUPLIKAT_WAKE_TOKEN_FILE")
	if path == "" {
		return value, nil
	}
	if value != "" {
		return "", errors.New("configure only one wake token source")
	}
	info, err := os.Lstat(path)
	if !filepath.IsAbs(path) || err != nil || !info.Mode().IsRegular() || info.Size() < 1 || info.Size() > 512 {
		return "", errors.New("wake token file is invalid or unreadable")
	}
	content, err := os.ReadFile(path)
	if err != nil {
		return "", errors.New("wake token file is invalid or unreadable")
	}
	token := strings.TrimRight(string(content), "\r\n")
	if !wakeTokenFilePattern.MatchString(token) {
		return "", errors.New("wake token file has invalid contents")
	}
	return token, nil
}
