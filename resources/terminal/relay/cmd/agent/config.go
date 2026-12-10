package main

import (
	"encoding/json"
	"errors"
	"io"
	"os"
)

type fileConfig struct {
	Listen   string `json:"listen"`
	Upstream string `json:"upstream"`
}

func loadConfig(path string) (fileConfig, error) {
	var config fileConfig
	info, err := os.Lstat(path)
	if err != nil || !info.Mode().IsRegular() || info.Size() > 8192 {
		return config, errors.New("agent_config_unavailable")
	}
	file, err := os.Open(path)
	if err != nil {
		return config, errors.New("agent_config_unavailable")
	}
	defer file.Close()
	decoder := json.NewDecoder(io.LimitReader(file, 8193))
	decoder.DisallowUnknownFields()
	if decoder.Decode(&config) != nil {
		return config, errors.New("agent_config_invalid")
	}
	var trailing any
	if decoder.Decode(&trailing) != io.EOF || config.Upstream == "" {
		return fileConfig{}, errors.New("agent_config_invalid")
	}
	return config, nil
}
