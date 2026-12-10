package operations

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

const testArtifact = "duplikat-20261210T120000Z-aBcD1234.tar.gz.gpg"

func TestOffsiteUploadVerifiesBytesAndDoesNotOverwrite(t *testing.T) {
	data := []byte("encrypted backup fixture")
	digest := sha256.Sum256(data)
	directory := t.TempDir()
	if err := os.WriteFile(filepath.Join(directory, testArtifact), data, 0600); err != nil {
		t.Fatal(err)
	}
	var stored []byte
	puts := 0
	corrupt := false
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/backup-bucket/production/"+hex.EncodeToString(digest[:])+"/"+testArtifact || !strings.HasPrefix(r.Header.Get("Authorization"), "AWS4-HMAC-SHA256 Credential=test-access/20261210/eu-central-003/s3/aws4_request,") || r.Header.Get("X-Amz-Date") != "20261210T120000Z" {
			t.Errorf("unexpected signed request: %s %s", r.Method, r.URL.Path)
			w.WriteHeader(400)
			return
		}
		switch r.Method {
		case "HEAD":
			if stored == nil {
				w.WriteHeader(404)
			}
		case "PUT":
			puts++
			if r.Header.Get("If-None-Match") != "*" || r.Header.Get("X-Amz-Meta-Duplikat-Sha256") != hex.EncodeToString(digest[:]) {
				t.Error("missing conditional write or checksum")
			}
			stored, _ = io.ReadAll(r.Body)
		case "GET":
			if corrupt {
				_, _ = w.Write([]byte("corrupt"))
				return
			}
			_, _ = w.Write(stored)
		default:
			w.WriteHeader(405)
		}
	}))
	defer server.Close()
	config := S3Config{Endpoint: server.URL, Region: "eu-central-003", Bucket: "backup-bucket", Prefix: "/production/", AccessKey: "test-access", SecretKey: "test-secret", AllowLocalHTTP: true, ConditionalWrites: true, Now: func() time.Time { return time.Date(2026, 12, 10, 12, 0, 0, 0, time.UTC) }}
	for range 2 {
		got, err := config.Upload(context.Background(), directory, testArtifact)
		if err != nil || got != hex.EncodeToString(digest[:]) {
			t.Fatalf("upload: %s %v", got, err)
		}
	}
	if puts != 1 {
		t.Fatalf("overwrote object: %d writes", puts)
	}
	corrupt = true
	if _, err := config.Upload(context.Background(), directory, testArtifact); err == nil || err.Error() != "offsite_content_mismatch" {
		t.Fatalf("corruption accepted: %v", err)
	}
}

func TestOffsiteRejectsUnsafeTargetsAndRedirects(t *testing.T) {
	config := S3Config{Endpoint: "https://s3.example.test", Region: "eu-central-003", Bucket: "backup-bucket", AccessKey: "test", SecretKey: "test"}
	for _, artifact := range []string{"../" + testArtifact, testArtifact + "\n", "plain.sql"} {
		if _, err := config.endpoint(artifact); err == nil {
			t.Fatal("unsafe artifact accepted")
		}
	}
	for _, endpoint := range []string{"http://s3.example.test", "https://user:pass@s3.example.test", "https://s3.example.test/private", "https://s3.example.test?token=secret"} {
		config.Endpoint = endpoint
		if _, err := config.endpoint(testArtifact); err == nil {
			t.Fatalf("unsafe endpoint accepted: %s", endpoint)
		}
	}
	config.Endpoint = "https://s3.example.test"
	config.Prefix = "/"
	if target, err := config.endpoint(testArtifact); err != nil || target.Path != "/backup-bucket/"+testArtifact {
		t.Fatalf("root prefix: %v %v", target, err)
	}
	redirected := false
	other := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { redirected = true }))
	defer other.Close()
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, other.URL, http.StatusTemporaryRedirect)
	}))
	defer server.Close()
	config.Endpoint = server.URL
	config.AllowLocalHTTP = true
	dir := t.TempDir()
	_ = os.WriteFile(filepath.Join(dir, testArtifact), []byte("ciphertext"), 0600)
	if _, err := config.Upload(context.Background(), dir, testArtifact); err == nil || redirected {
		t.Fatalf("redirect guard: %v %v", err, redirected)
	}
}

func TestBackupRunnerRequiresRemoteProofAndPreservesPreviousSuccess(t *testing.T) {
	directory := t.TempDir()
	statePath := filepath.Join(directory, "state", "backup.json")
	digest := strings.Repeat("a", 64)
	local := []byte(`{"status":"complete","artifact":"` + testArtifact + `","sha256":"` + digest + `"}`)
	remote := []byte(`{"status":"verified","offsite":true,"sha256":"` + digest + `"}`)
	calls := 0
	config := RunConfig{ProjectDir: directory, StatePath: statePath, Now: func() time.Time { return time.Unix(1000, 0) }, Execute: func(ctx context.Context, args []string) ([]byte, error) {
		calls++
		if args[0] != "compose" || args[2] != directory {
			t.Fatal("unexpected executable arguments")
		}
		if args[len(args)-1] == "backup" {
			return local, nil
		}
		if args[len(args)-1] != "--artifact="+testArtifact {
			t.Fatal("unsafe artifact argument")
		}
		return remote, nil
	}}
	if err := config.Run(context.Background()); err != nil {
		t.Fatal(err)
	}
	state := readTestState(t, statePath)
	if calls != 2 || state.LastSuccess != 1000 || state.OffsiteLastSuccess != 1000 || state.LastError != "" {
		t.Fatalf("state: %+v calls %d", state, calls)
	}
	remote = []byte(`{"status":"verified","offsite":true}`)
	config.Now = func() time.Time { return time.Unix(2000, 0) }
	if err := config.Run(context.Background()); err == nil || err.Error() != "offsite_completion_proof_missing" {
		t.Fatalf("proof accepted: %v", err)
	}
	state = readTestState(t, statePath)
	if state.LastSuccess != 1000 || state.LocalLastSuccess != 2000 || state.OffsiteLastSuccess != 1000 || state.LastError != "offsite_backup_failed" {
		t.Fatalf("lost previous success: %+v", state)
	}
	request := httptest.NewRecorder()
	MetricsHandler(statePath).ServeHTTP(request, httptest.NewRequest("GET", "/metrics", nil))
	if request.Code != 200 || !strings.Contains(request.Body.String(), "duplikat_backup_failed 1") || strings.Contains(request.Body.String(), testArtifact) {
		t.Fatalf("metrics: %s", request.Body.String())
	}
}

func TestBackupRunnerFailureLocalOnlyAndOwnership(t *testing.T) {
	dir := t.TempDir()
	state := filepath.Join(dir, "backup.json")
	cfg := RunConfig{ProjectDir: dir, StatePath: state, Now: func() time.Time { return time.Unix(1000, 0) }, Execute: func(context.Context, []string) ([]byte, error) { return nil, errors.New("private docker stderr") }}
	if err := cfg.Run(context.Background()); err == nil || strings.Contains(err.Error(), "private") {
		t.Fatalf("error not sanitized: %v", err)
	}
	if readTestState(t, state).LastSuccess != 0 {
		t.Fatal("failed backup counted as success")
	}
	cfg.LocalOnly = true
	cfg.Execute = func(context.Context, []string) ([]byte, error) {
		return []byte(`{"status":"complete","artifact":"` + testArtifact + `","sha256":"` + strings.Repeat("a", 64) + `"}`), nil
	}
	if err := cfg.Run(context.Background()); err != nil {
		t.Fatal(err)
	}
	got := readTestState(t, state)
	if got.LastSuccess != 0 || got.LocalLastSuccess != 1000 || got.LastError != "offsite_not_requested" {
		t.Fatalf("local only misreported: %+v", got)
	}
	_ = os.WriteFile(state+".lock", nil, 0600)
	if err := cfg.Run(context.Background()); err == nil || err.Error() != "backup_runner_already_owned" {
		t.Fatal("duplicate runner allowed")
	}
	missing := httptest.NewRecorder()
	MetricsHandler(filepath.Join(dir, "absent")).ServeHTTP(missing, httptest.NewRequest("GET", "/metrics", nil))
	if missing.Code != 503 {
		t.Fatal("missing state is healthy")
	}
}

func TestSecretFilesDoNotLeakOrAcceptMultiline(t *testing.T) {
	path := filepath.Join(t.TempDir(), "secret")
	_ = os.WriteFile(path, []byte("private-key\n"), 0600)
	if value, err := ReadSecret(path); err != nil || value != "private-key" {
		t.Fatal("valid secret rejected")
	}
	_ = os.WriteFile(path, []byte("private-key\nsecond"), 0600)
	if _, err := ReadSecret(path); err == nil || strings.Contains(err.Error(), "private-key") {
		t.Fatal("multiline secret accepted or leaked")
	}
}

func readTestState(t *testing.T, path string) BackupState {
	t.Helper()
	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	var state BackupState
	if err = json.Unmarshal(data, &state); err != nil {
		t.Fatal(err)
	}
	return state
}

func TestBackupRunnerRejectsMissingProofAndReportsStateWriteFailure(t *testing.T) {
	for _, digest := range []string{"", strings.Repeat("z", 64)} {
		dir := t.TempDir()
		cfg := RunConfig{ProjectDir: dir, StatePath: filepath.Join(dir, "backup.json"), LocalOnly: true, Execute: func(context.Context, []string) ([]byte, error) {
			return []byte(`{"status":"complete","artifact":"` + testArtifact + `","sha256":"` + digest + `"}`), nil
		}}
		if err := cfg.Run(context.Background()); err == nil || err.Error() != "backup_completion_proof_missing" {
			t.Fatalf("invalid completion accepted: %v", err)
		}
	}
	dir := t.TempDir()
	state := filepath.Join(dir, "backup.json")
	cfg := RunConfig{ProjectDir: dir, StatePath: state, LocalOnly: true, Execute: func(context.Context, []string) ([]byte, error) {
		// A failed atomic publish must propagate even when the child succeeded.
		if err := os.Mkdir(state, 0700); err != nil {
			t.Fatal(err)
		}
		return []byte(`{"status":"complete","artifact":"` + testArtifact + `","sha256":"` + strings.Repeat("a", 64) + `"}`), nil
	}}
	if err := cfg.Run(context.Background()); err == nil || err.Error() != "operations_state_failed" {
		t.Fatalf("state persistence failure ignored: %v", err)
	}
}

func TestContentAddressedOffsiteWorksWithoutConditionalPutSupport(t *testing.T) {
	data := []byte("ciphertext for compatible object storage")
	digest := sha256.Sum256(data)
	var stored []byte
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("If-None-Match") != "" {
			w.WriteHeader(501)
			return
		}
		if !strings.Contains(r.URL.Path, "/"+hex.EncodeToString(digest[:])+"/") {
			t.Error("key is not content addressed")
		}
		switch r.Method {
		case "HEAD":
			if stored == nil {
				w.WriteHeader(404)
			}
		case "PUT":
			stored, _ = io.ReadAll(r.Body)
		case "GET":
			_, _ = w.Write(stored)
		}
	}))
	defer server.Close()
	dir := t.TempDir()
	_ = os.WriteFile(filepath.Join(dir, testArtifact), data, 0600)
	config := S3Config{Endpoint: server.URL, Region: "eu-central-003", Bucket: "backup-bucket", AccessKey: "access", SecretKey: "secret", AllowLocalHTTP: true}
	if got, err := config.Upload(context.Background(), dir, testArtifact); err != nil || got != hex.EncodeToString(digest[:]) {
		t.Fatalf("upload: %s %v", got, err)
	}
}

func TestBackupCompletionProofCannotBeAssembledFromSeparatePartialJSONLines(t *testing.T) {
	dir := t.TempDir()
	statePath := filepath.Join(dir, "state.json")
	cfg := RunConfig{ProjectDir: dir, StatePath: statePath, LocalOnly: true, Execute: func(context.Context, []string) ([]byte, error) {
		return []byte(`{"status":"complete","artifact":"` + testArtifact + `"}` + "\n" + `{"sha256":"` + strings.Repeat("a", 64) + `"}`), nil
	}}
	if err := cfg.Run(context.Background()); err == nil || err.Error() != "backup_completion_proof_missing" {
		t.Fatalf("partial proofs combined: %v", err)
	}
	if state := readTestState(t, statePath); state.LastSuccess != 0 || state.LocalLastSuccess != 0 {
		t.Fatal("incomplete proof advanced backup freshness")
	}
}

func TestMetricsRejectCorruptFutureOrInconsistentSuccessState(t *testing.T) {
	path := filepath.Join(t.TempDir(), "state.json")
	for _, state := range []BackupState{
		{Version: 1, LastAttempt: time.Now().Add(time.Hour).Unix()},
		{Version: 1, LastAttempt: 1000, LocalLastSuccess: 2000},
		{Version: 1, LastAttempt: 1000, LocalLastSuccess: 1000, OffsiteLastSuccess: 1001, LastSuccess: 1001},
		{Version: 1, LastAttempt: 1000, LocalLastSuccess: 1000, OffsiteLastSuccess: 1000, LastSuccess: 0},
		{Version: 1, LastAttempt: -1},
	} {
		contents, _ := json.Marshal(state)
		if err := os.WriteFile(path, contents, 0600); err != nil {
			t.Fatal(err)
		}
		response := httptest.NewRecorder()
		MetricsHandler(path).ServeHTTP(response, httptest.NewRequest(http.MethodGet, "/metrics", nil))
		if response.Code != http.StatusServiceUnavailable {
			t.Fatalf("corrupt backup state reported healthy: %+v", state)
		}
	}
	_ = os.WriteFile(path, []byte(strings.Repeat("x", 8193)), 0600)
	response := httptest.NewRecorder()
	MetricsHandler(path).ServeHTTP(response, httptest.NewRequest(http.MethodGet, "/metrics", nil))
	if response.Code != http.StatusServiceUnavailable {
		t.Fatal("oversized state accepted")
	}
}

func TestRunnerDoesNotOverwriteCorruptPreviousStateOrRunBackup(t *testing.T) {
	dir := t.TempDir()
	state := filepath.Join(dir, "state.json")
	corrupt := []byte(`{"version":1,"last_attempt":-1}`)
	_ = os.WriteFile(state, corrupt, 0600)
	cfg := RunConfig{ProjectDir: dir, StatePath: state, Execute: func(context.Context, []string) ([]byte, error) {
		t.Fatal("backup executed despite corrupt prior state")
		return nil, nil
	}}
	if err := cfg.Run(context.Background()); err == nil || err.Error() != "operations_state_invalid" {
		t.Fatalf("corrupt state accepted: %v", err)
	}
	after, _ := os.ReadFile(state)
	if string(after) != string(corrupt) {
		t.Fatal("previous proof was silently overwritten")
	}
}
