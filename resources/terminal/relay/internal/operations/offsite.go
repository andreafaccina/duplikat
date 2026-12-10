package operations

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"
)

var ArtifactPattern = regexp.MustCompile(`^duplikat-[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9]{8}\.tar\.gz\.gpg$`)

type S3Config struct {
	Endpoint          string
	Region            string
	Bucket            string
	Prefix            string
	AccessKey         string
	SecretKey         string
	Client            *http.Client
	AllowLocalHTTP    bool
	ConditionalWrites bool
	Now               func() time.Time
}

func ReadSecret(path string) (string, error) {
	info, err := os.Lstat(path)
	if err != nil || !info.Mode().IsRegular() || info.Size() < 1 || info.Size() > 8192 {
		return "", errors.New("secret_file_unavailable")
	}
	value, err := os.ReadFile(path)
	if err != nil {
		return "", errors.New("secret_file_unavailable")
	}
	secret := strings.TrimRight(string(value), "\r\n")
	if secret == "" || strings.ContainsAny(secret, "\r\n\x00") {
		return "", errors.New("secret_file_invalid")
	}
	return secret, nil
}

func (c S3Config) endpoint(artifact string) (*url.URL, error) {
	target, err := url.Parse(c.Endpoint)
	if err != nil || target.Host == "" || target.User != nil || target.RawQuery != "" || target.Fragment != "" || (target.Path != "" && target.Path != "/") {
		return nil, errors.New("offsite_endpoint_invalid")
	}
	loopback := target.Hostname() == "localhost" || (net.ParseIP(target.Hostname()) != nil && net.ParseIP(target.Hostname()).IsLoopback())
	if target.Scheme != "https" && !(c.AllowLocalHTTP && target.Scheme == "http" && loopback) {
		return nil, errors.New("offsite_https_required")
	}
	if !regexp.MustCompile(`^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$`).MatchString(c.Bucket) || !regexp.MustCompile(`^[a-z0-9-]{1,40}$`).MatchString(c.Region) || !regexp.MustCompile(`^[A-Za-z0-9/_-]{0,160}$`).MatchString(c.Prefix) || strings.Contains(c.Prefix, "//") || !ArtifactPattern.MatchString(artifact) {
		return nil, errors.New("offsite_object_invalid")
	}
	if c.AccessKey == "" || c.SecretKey == "" || strings.ContainsAny(c.AccessKey, "\r\n/ ") {
		return nil, errors.New("offsite_credentials_invalid")
	}
	prefix := strings.Trim(c.Prefix, "/")
	target.Path = "/" + c.Bucket + "/" + prefix
	if prefix != "" {
		target.Path += "/"
	}
	target.Path += artifact
	return target, nil
}

func (c S3Config) request(ctx context.Context, method string, target *url.URL, body io.Reader, size int64, digest string) (*http.Response, error) {
	req, err := http.NewRequestWithContext(ctx, method, target.String(), body)
	if err != nil {
		return nil, errors.New("offsite_request_invalid")
	}
	req.ContentLength = size
	now := time.Now().UTC()
	if c.Now != nil {
		now = c.Now().UTC()
	}
	req.Header.Set("X-Amz-Date", now.Format("20060102T150405Z"))
	req.Header.Set("X-Amz-Content-Sha256", digest)
	if method == http.MethodPut {
		req.Header.Set("X-Amz-Meta-Duplikat-Sha256", digest)
		if c.ConditionalWrites {
			req.Header.Set("If-None-Match", "*")
		}
		req.Header.Set("Content-Type", "application/octet-stream")
	}
	headers := map[string]string{"host": req.URL.Host}
	for name, values := range req.Header {
		lower := strings.ToLower(name)
		if strings.HasPrefix(lower, "x-amz-") {
			headers[lower] = strings.Join(values, ",")
		}
	}
	names := make([]string, 0, len(headers))
	for name := range headers {
		names = append(names, name)
	}
	sort.Strings(names)
	var canonical strings.Builder
	for _, name := range names {
		canonical.WriteString(name + ":" + strings.TrimSpace(headers[name]) + "\n")
	}
	signed := strings.Join(names, ";")
	payload := method + "\n" + req.URL.EscapedPath() + "\n\n" + canonical.String() + "\n" + signed + "\n" + digest
	scope := now.Format("20060102") + "/" + c.Region + "/s3/aws4_request"
	hashed := sha256.Sum256([]byte(payload))
	toSign := "AWS4-HMAC-SHA256\n" + now.Format("20060102T150405Z") + "\n" + scope + "\n" + hex.EncodeToString(hashed[:])
	key := mac([]byte("AWS4"+c.SecretKey), now.Format("20060102"))
	key = mac(key, c.Region)
	key = mac(key, "s3")
	key = mac(key, "aws4_request")
	req.Header.Set("Authorization", "AWS4-HMAC-SHA256 Credential="+c.AccessKey+"/"+scope+", SignedHeaders="+signed+", Signature="+hex.EncodeToString(mac(key, toSign)))
	client := http.Client{Timeout: 30 * time.Minute}
	if c.Client != nil {
		client = *c.Client
	}
	client.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	response, err := client.Do(req)
	if err != nil {
		return nil, errors.New("offsite_transport_failed")
	}
	return response, nil
}

func mac(key []byte, value string) []byte {
	h := hmac.New(sha256.New, key)
	_, _ = io.WriteString(h, value)
	return h.Sum(nil)
}

// Upload never overwrites an unrelated object and verifies the encrypted bytes by downloading them again.
func (c S3Config) Upload(ctx context.Context, directory, artifact string) (string, error) {
	target, err := c.endpoint(artifact)
	if err != nil {
		return "", err
	}
	path := filepath.Join(directory, artifact)
	info, err := os.Lstat(path)
	if err != nil || !info.Mode().IsRegular() {
		return "", errors.New("backup_artifact_unavailable")
	}
	file, err := os.Open(path)
	if err != nil {
		return "", errors.New("backup_artifact_unavailable")
	}
	defer file.Close()
	info, err = file.Stat()
	if err != nil || !info.Mode().IsRegular() || info.Size() < 1 || info.Size() > 5<<30 {
		return "", errors.New("backup_artifact_size_invalid")
	}
	hash := sha256.New()
	if _, err = io.Copy(hash, file); err != nil {
		return "", errors.New("backup_artifact_read_failed")
	}
	digest := hex.EncodeToString(hash.Sum(nil))
	// Content-addressed keys keep retries safe even on S3-compatible providers
	// that do not implement conditional PutObject. Different bytes get a new key.
	target.Path = strings.TrimSuffix(target.Path, artifact) + digest + "/" + artifact
	empty := fmt.Sprintf("%x", sha256.Sum256(nil))
	head, err := c.request(ctx, http.MethodHead, target, nil, 0, empty)
	if err != nil {
		return "", err
	}
	_ = head.Body.Close()
	if head.StatusCode == http.StatusNotFound {
		if _, err = file.Seek(0, io.SeekStart); err != nil {
			return "", errors.New("backup_artifact_read_failed")
		}
		put, err := c.request(ctx, http.MethodPut, target, file, info.Size(), digest)
		if err != nil {
			return "", err
		}
		_ = put.Body.Close()
		if put.StatusCode != http.StatusOK && put.StatusCode != http.StatusCreated && put.StatusCode != http.StatusNoContent && put.StatusCode != http.StatusPreconditionFailed {
			return "", errors.New("offsite_upload_failed")
		}
	} else if head.StatusCode != http.StatusOK {
		return "", errors.New("offsite_head_failed")
	}
	get, err := c.request(ctx, http.MethodGet, target, nil, 0, empty)
	if err != nil {
		return "", err
	}
	defer get.Body.Close()
	if get.StatusCode != http.StatusOK {
		return "", errors.New("offsite_verification_failed")
	}
	remote := sha256.New()
	count, err := io.Copy(remote, io.LimitReader(get.Body, info.Size()+1))
	if err != nil || count != info.Size() || !hmac.Equal(hash.Sum(nil), remote.Sum(nil)) {
		return "", errors.New("offsite_content_mismatch")
	}
	return digest, nil
}
