package operations

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

type BackupState struct {
	Version            int    `json:"version"`
	LastAttempt        int64  `json:"last_attempt"`
	LocalLastSuccess   int64  `json:"local_last_success"`
	OffsiteLastSuccess int64  `json:"offsite_last_success"`
	LastSuccess        int64  `json:"last_success"`
	LastError          string `json:"last_error"`
}

type RunConfig struct {
	ProjectDir, StatePath string
	LocalOnly             bool
	Execute               func(context.Context, []string) ([]byte, error)
	Now                   func() time.Time
}

func (c RunConfig) Run(ctx context.Context) (result error) {
	if !filepath.IsAbs(c.ProjectDir) || !filepath.IsAbs(c.StatePath) {
		return errors.New("operations_absolute_paths_required")
	}
	if err := os.MkdirAll(filepath.Dir(c.StatePath), 0755); err != nil {
		return errors.New("operations_state_unavailable")
	}
	lock, err := os.OpenFile(c.StatePath+".lock", os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0600)
	if err != nil {
		return errors.New("backup_runner_already_owned")
	}
	_ = lock.Close()
	defer os.Remove(c.StatePath + ".lock")
	now := time.Now().Unix()
	if c.Now != nil {
		now = c.Now().Unix()
	}
	state := BackupState{Version: 1}
	loaded, err := readState(c.StatePath, now)
	if err == nil {
		state = loaded
	} else if !errors.Is(err, os.ErrNotExist) {
		return errors.New("operations_state_invalid")
	}
	state.LastAttempt = now
	state.LastError = "local_backup_failed"
	defer func() {
		if err := writeState(c.StatePath, state); err != nil {
			result = err
		}
	}()
	execute := c.Execute
	if execute == nil {
		execute = func(ctx context.Context, args []string) ([]byte, error) {
			command := exec.CommandContext(ctx, "docker", args...)
			command.Dir = c.ProjectDir
			var out boundedOutput
			command.Stdout = &out
			command.Stderr = io.Discard
			err := command.Run()
			if out.overflow {
				return nil, errors.New("backup_output_exceeded")
			}
			return out.Bytes(), err
		}
	}
	base := []string{"compose", "--project-directory", c.ProjectDir, "--env-file", filepath.Join(c.ProjectDir, ".env.production")}
	output, err := execute(ctx, append(append([]string{}, base...), "--profile", "backup", "run", "--rm", "--no-deps", "backup"))
	if err != nil {
		return errors.New("local_backup_failed")
	}
	var receipt struct{ Status, Artifact, SHA256 string }
	valid := false
	for _, line := range strings.Split(string(output), "\n") {
		var candidate struct{ Status, Artifact, SHA256 string }
		if json.Unmarshal([]byte(line), &candidate) == nil && candidate.Status == "complete" && ArtifactPattern.MatchString(candidate.Artifact) && validDigest(candidate.SHA256) {
			receipt = candidate
			valid = true
			break
		}
	}
	if !valid {
		return errors.New("backup_completion_proof_missing")
	}
	state.LocalLastSuccess = now
	if c.LocalOnly {
		state.LastError = "offsite_not_requested"
		return nil
	}
	state.LastError = "offsite_backup_failed"
	output, err = execute(ctx, append(append([]string{}, base...), "--profile", "offsite", "run", "--rm", "--no-deps", "offsite", "push-backup", "--artifact="+receipt.Artifact))
	if err != nil {
		return errors.New("offsite_backup_failed")
	}
	verified := false
	for _, line := range strings.Split(string(output), "\n") {
		var remote struct {
			Status  string
			Offsite bool
			SHA256  string
		}
		if json.Unmarshal([]byte(line), &remote) == nil && remote.Status == "verified" && remote.Offsite && remote.SHA256 == receipt.SHA256 {
			verified = true
			break
		}
	}
	if !verified {
		return errors.New("offsite_completion_proof_missing")
	}
	state.OffsiteLastSuccess = now
	state.LastSuccess = now
	state.LastError = ""
	return nil
}

func validDigest(value string) bool {
	if len(value) != 64 {
		return false
	}
	for _, character := range value {
		if (character < '0' || character > '9') && (character < 'a' || character > 'f') {
			return false
		}
	}
	return true
}

type boundedOutput struct {
	bytes.Buffer
	overflow bool
}

func (b *boundedOutput) Write(value []byte) (int, error) {
	size := len(value)
	remaining := 65536 - b.Len()
	if len(value) > remaining {
		b.overflow = true
		value = value[:max(remaining, 0)]
	}
	_, _ = b.Buffer.Write(value)
	return size, nil
}

func writeState(path string, state BackupState) error {
	contents, err := json.Marshal(state)
	if err != nil {
		return errors.New("operations_state_failed")
	}
	temp, err := os.CreateTemp(filepath.Dir(path), ".backup-state-*")
	if err != nil {
		return errors.New("operations_state_failed")
	}
	name := temp.Name()
	defer os.Remove(name)
	if err = temp.Chmod(0644); err == nil {
		_, err = temp.Write(contents)
	}
	if err == nil {
		err = temp.Sync()
	}
	_ = temp.Close()
	if err == nil {
		err = os.Rename(name, path)
	}
	if err != nil {
		return errors.New("operations_state_failed")
	}
	return nil
}

func MetricsHandler(statePath string) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet || r.URL.Path != "/metrics" {
			http.NotFound(w, r)
			return
		}
		state, err := readState(statePath, time.Now().Unix())
		if err != nil {
			http.Error(w, "operations state unavailable", 503)
			return
		}
		w.Header().Set("Content-Type", "text/plain; version=0.0.4")
		w.Header().Set("Cache-Control", "no-store")
		failed := 0
		if state.LastError != "" {
			failed = 1
		}
		_, _ = fmt.Fprintf(w, "# TYPE duplikat_backup_last_attempt_timestamp_seconds gauge\nduplikat_backup_last_attempt_timestamp_seconds %d\n# TYPE duplikat_backup_local_success_timestamp_seconds gauge\nduplikat_backup_local_success_timestamp_seconds %d\n# TYPE duplikat_backup_offsite_success_timestamp_seconds gauge\nduplikat_backup_offsite_success_timestamp_seconds %d\n# TYPE duplikat_backup_failed gauge\nduplikat_backup_failed %d\n", state.LastAttempt, state.LocalLastSuccess, state.OffsiteLastSuccess, failed)
	})
}

func readState(path string, now int64) (BackupState, error) {
	var state BackupState
	info, err := os.Lstat(path)
	if err != nil {
		return state, err
	}
	if !info.Mode().IsRegular() || info.Size() < 1 || info.Size() > 8192 {
		return state, errors.New("operations_state_invalid")
	}
	file, err := os.Open(path)
	if err != nil {
		return state, err
	}
	defer file.Close()
	contents, err := io.ReadAll(io.LimitReader(file, 8193))
	if err != nil || len(contents) > 8192 || json.Unmarshal(contents, &state) != nil || state.Version != 1 {
		return state, errors.New("operations_state_invalid")
	}
	if state.LastAttempt < 0 || state.LastAttempt > now+300 || state.LocalLastSuccess < 0 || state.LocalLastSuccess > state.LastAttempt ||
		state.OffsiteLastSuccess < 0 || state.OffsiteLastSuccess > state.LocalLastSuccess || state.LastSuccess != state.OffsiteLastSuccess || len(state.LastError) > 64 {
		return state, errors.New("operations_state_invalid")
	}
	return state, nil
}
