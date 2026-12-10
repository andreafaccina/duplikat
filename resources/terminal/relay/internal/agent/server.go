package agent

import (
	"bufio"
	"context"
	"crypto/sha256"
	"crypto/tls"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"net"
	"net/http"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"duplikat/relay/internal/protocol"
)

const maxBody = 524288
const maxCommand = 4096

var tokenPattern = regexp.MustCompile(`^Bearer dt_[a-f0-9]{64}$`)
var sessionPattern = regexp.MustCompile(`^[A-Za-z0-9_-]{12,100}$`)
var commandIDPattern = regexp.MustCompile(`^[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}$`)

type Config struct {
	Upstream       string
	AllowLocalHTTP bool
	UploadTimeout  time.Duration
	MaxSessions    int
	SessionIdle    time.Duration
	HTTPClient     *http.Client
}

type Server struct {
	config       Config
	ctx          context.Context
	cancel       context.CancelFunc
	uploadClient *http.Client
	streamClient *http.Client
	mu           sync.Mutex
	sessions     map[string]*session
	closed       bool
	wg           sync.WaitGroup
}

type envelope struct {
	SessionID string            `json:"session_id"`
	Sequence  int64             `json:"sequence"`
	Receipts  []json.RawMessage `json:"receipts"`
}

type exchange struct {
	sequence int64
	hash     [32]byte
	body     []byte
	created  time.Time
	pending  bool
	status   int
	reply    string
}

type push struct {
	id      string
	line    string
	expires int64
}

type session struct {
	server          *Server
	key             string
	bearer          string
	sessionID       string
	ctx             context.Context
	cancel          context.CancelFunc
	mu              sync.Mutex
	jobs            chan *exchange
	replies         map[int64]*exchange
	highest         int64
	pushes          []push
	seen            map[string]int64
	streamStarted   bool
	authorityDenied bool
	lastTouched     time.Time
}

func New(config Config) (*Server, error) {
	u, err := url.Parse(config.Upstream)
	if err != nil || u.Host == "" || u.User != nil || u.RawQuery != "" || u.ForceQuery || u.Fragment != "" || (u.Path != "" && u.Path != "/") {
		return nil, errors.New("upstream must be an origin URL without credentials, path or query")
	}
	local := strings.EqualFold(u.Hostname(), "localhost")
	if ip := net.ParseIP(u.Hostname()); ip != nil {
		local = ip.IsLoopback()
	}
	if u.Scheme != "https" && !(config.AllowLocalHTTP && u.Scheme == "http" && local) {
		return nil, errors.New("upstream requires HTTPS; local HTTP is explicit loopback development only")
	}
	config.Upstream = strings.TrimRight(config.Upstream, "/")
	if config.UploadTimeout <= 0 {
		config.UploadTimeout = 8 * time.Second
	}
	if config.UploadTimeout > 20*time.Second {
		return nil, errors.New("upload timeout must not exceed 20 seconds")
	}
	if config.MaxSessions <= 0 {
		config.MaxSessions = 64
	}
	if config.SessionIdle <= 0 {
		config.SessionIdle = 2 * time.Minute
	}
	base := config.HTTPClient
	if base == nil {
		transport := http.DefaultTransport.(*http.Transport).Clone()
		transport.TLSClientConfig = &tls.Config{MinVersion: tls.VersionTLS12}
		transport.ResponseHeaderTimeout = 5 * time.Second
		transport.DisableCompression = true
		base = &http.Client{Transport: transport}
	}
	upload, stream := *base, *base
	upload.Timeout = config.UploadTimeout
	stream.Timeout = 0
	upload.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	stream.CheckRedirect = upload.CheckRedirect
	ctx, cancel := context.WithCancel(context.Background())
	s := &Server{config: config, ctx: ctx, cancel: cancel, uploadClient: &upload, streamClient: &stream, sessions: make(map[string]*session)}
	s.wg.Add(1)
	go s.cleanup()
	return s, nil
}

func (s *Server) Close() {
	s.mu.Lock()
	if !s.closed {
		s.closed = true
		s.cancel()
		for _, current := range s.sessions {
			current.cancel()
		}
	}
	s.mu.Unlock()
	s.wg.Wait()
}

func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Cache-Control", "no-store")
	w.Header().Set("Content-Type", "text/plain; charset=utf-8")
	host, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil || net.ParseIP(host) == nil || !net.ParseIP(host).IsLoopback() || r.Header.Get("Origin") != "" {
		http.Error(w, "loopback agent only", http.StatusForbidden)
		return
	}
	requestHost := r.Host
	if parsedHost, _, splitErr := net.SplitHostPort(r.Host); splitErr == nil {
		requestHost = parsedHost
	}
	if !strings.EqualFold(requestHost, "localhost") && (net.ParseIP(requestHost) == nil || !net.ParseIP(requestHost).IsLoopback()) {
		http.Error(w, "invalid local host", http.StatusForbidden)
		return
	}
	if r.Method == http.MethodGet && r.URL.Path == "/healthz" {
		_, _ = io.WriteString(w, "ready\n")
		return
	}
	if r.Method != http.MethodPost || r.URL.Path != "/exchange" {
		http.NotFound(w, r)
		return
	}
	bearer := r.Header.Get("Authorization")
	if !tokenPattern.MatchString(bearer) {
		http.Error(w, "agent credential required", http.StatusUnauthorized)
		return
	}
	r.Body = http.MaxBytesReader(w, r.Body, maxBody)
	body, err := io.ReadAll(r.Body)
	if err != nil {
		http.Error(w, "snapshot too large or unreadable", http.StatusRequestEntityTooLarge)
		return
	}
	var payload envelope
	if json.Unmarshal(body, &payload) != nil || !sessionPattern.MatchString(payload.SessionID) || payload.Sequence < 1 || payload.Sequence > 9007199254740991 || len(payload.Receipts) > 1 {
		http.Error(w, "invalid agent envelope", http.StatusUnprocessableEntity)
		return
	}
	current, err := s.findSession(bearer, payload.SessionID)
	if err != nil {
		http.Error(w, "agent capacity unavailable", http.StatusServiceUnavailable)
		return
	}
	pollOnly := r.Header.Get("X-Duplikat-Poll") == "1"
	pendingReceipt := r.Header.Get("X-Duplikat-Receipt-Pending") == "1" || len(payload.Receipts) > 0
	current.mu.Lock()
	defer current.mu.Unlock()
	current.lastTouched = time.Now()
	if current.authorityDenied {
		http.Error(w, "upstream agent authority denied", http.StatusUnauthorized)
		return
	}
	if !pollOnly {
		hash := sha256.Sum256(body)
		previous, exists := current.replies[payload.Sequence]
		if exists && previous.hash != hash {
			http.Error(w, "sequence replay differs", http.StatusConflict)
			return
		}
		if !exists {
			if payload.Sequence <= current.highest {
				http.Error(w, "obsolete sequence", http.StatusConflict)
				return
			}
			job := &exchange{sequence: payload.Sequence, hash: hash, body: append([]byte(nil), body...), created: time.Now(), pending: true}
			select {
			case current.jobs <- job:
				current.replies[payload.Sequence] = job
				current.highest = payload.Sequence
				current.trimReplies()
			case <-current.ctx.Done():
				http.Error(w, "agent session ended", http.StatusServiceUnavailable)
				return
			default:
				http.Error(w, "upload queue full", http.StatusTooManyRequests)
				return
			}
			previous = job
		}
		if !previous.pending {
			if previous.status != http.StatusOK {
				http.Error(w, "upstream exchange rejected", previous.status)
				return
			}
			_, _ = io.WriteString(w, "REPLY\n"+previous.reply)
			return
		}
	}
	if !pendingReceipt {
		for len(current.pushes) > 0 {
			command := current.pushes[0]
			current.pushes = current.pushes[1:]
			if command.expires <= time.Now().UnixMilli() {
				continue
			}
			_, _ = io.WriteString(w, "PUSH\n"+command.line)
			return
		}
	}
	_, _ = io.WriteString(w, "WAIT")
}

func (s *Server) findSession(bearer, sessionID string) (*session, error) {
	digest := sha256.Sum256([]byte(bearer + "|" + sessionID))
	key := hex.EncodeToString(digest[:])
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed {
		return nil, errors.New("closed")
	}
	if current, ok := s.sessions[key]; ok {
		return current, nil
	}
	if len(s.sessions) >= s.config.MaxSessions {
		return nil, errors.New("capacity")
	}
	ctx, cancel := context.WithCancel(s.ctx)
	current := &session{server: s, key: key, bearer: bearer, sessionID: sessionID, ctx: ctx, cancel: cancel, jobs: make(chan *exchange, 1), replies: make(map[int64]*exchange), seen: make(map[string]int64), lastTouched: time.Now()}
	s.sessions[key] = current
	s.wg.Add(1)
	go current.uploads()
	return current, nil
}

func (s *Server) cleanup() {
	defer s.wg.Done()
	ticker := time.NewTicker(15 * time.Second)
	defer ticker.Stop()
	for {
		select {
		case <-s.ctx.Done():
			return
		case <-ticker.C:
			s.mu.Lock()
			for key, current := range s.sessions {
				current.mu.Lock()
				idle := time.Since(current.lastTouched) > s.config.SessionIdle
				current.mu.Unlock()
				if idle {
					current.cancel()
					delete(s.sessions, key)
				}
			}
			s.mu.Unlock()
		}
	}
}

func (s *session) trimReplies() {
	for len(s.replies) > 4 {
		oldest := int64(0)
		for sequence, reply := range s.replies {
			if !reply.pending && (oldest == 0 || sequence < oldest) {
				oldest = sequence
			}
		}
		if oldest == 0 {
			return
		}
		delete(s.replies, oldest)
	}
}

func (s *session) uploads() {
	defer s.server.wg.Done()
	for {
		select {
		case <-s.ctx.Done():
			return
		case job := <-s.jobs:
			status, reply := s.upload(job)
			s.mu.Lock()
			job.status, job.reply, job.pending = status, reply, false
			if status == http.StatusUnauthorized || status == http.StatusForbidden {
				s.authorityDenied = true
				s.pushes = nil
			}
			if status == http.StatusOK {
				lines := strings.Split(reply, "\n")
				if len(lines) > 1 && (strings.HasPrefix(lines[1], "COMMAND|") || strings.HasPrefix(lines[1], "NETCOMMAND|")) {
					if command, valid := parseCommand(lines[1]); valid {
						s.remember(command)
						filtered := s.pushes[:0]
						for _, pushed := range s.pushes {
							if pushed.id != command.id {
								filtered = append(filtered, pushed)
							}
						}
						s.pushes = filtered
					}
				}
				if !s.streamStarted {
					s.streamStarted = true
					s.server.wg.Add(1)
					go s.stream()
				}
			}
			s.mu.Unlock()
		}
	}
}

func (s *session) upload(job *exchange) (int, string) {
	for attempt := 0; ; attempt++ {
		request, _ := http.NewRequestWithContext(s.ctx, http.MethodPost, s.server.config.Upstream+"/exchange", strings.NewReader(string(job.body)))
		request.Header.Set("Authorization", s.bearer)
		request.Header.Set("Content-Type", "application/json")
		request.Header.Set("Accept", "text/plain")
		response, err := s.server.uploadClient.Do(request)
		if err == nil {
			body, readErr := io.ReadAll(io.LimitReader(response.Body, 8193))
			_ = response.Body.Close()
			if readErr == nil && response.StatusCode == http.StatusOK && validReply(string(body), job.sequence) {
				return http.StatusOK, strings.TrimRight(string(body), "\r\n")
			}
			if response.StatusCode >= 400 && response.StatusCode < 500 {
				return response.StatusCode, ""
			}
			if response.StatusCode >= 300 && response.StatusCode < 400 {
				return http.StatusBadGateway, ""
			}
		}
		if time.Since(job.created) > 20*time.Second {
			return http.StatusBadGateway, ""
		}
		wait := time.Duration(100*(1<<min(attempt, 4))) * time.Millisecond
		select {
		case <-s.ctx.Done():
			return http.StatusServiceUnavailable, ""
		case <-time.After(wait):
		}
	}
}

func validReply(reply string, sequence int64) bool {
	if len(reply) > 8192 {
		return false
	}
	normalized := strings.ReplaceAll(reply, "\r\n", "\n")
	if strings.Contains(normalized, "\r") {
		return false
	}
	lines := strings.Split(strings.TrimRight(normalized, "\n"), "\n")
	if len(lines) != 2 && len(lines) != 3 {
		return false
	}
	if len(lines) == 3 {
		journal := strings.Split(lines[2], "|")
		if len(journal) != 3 || journal[0] != "DUPLIKATSEQUENCE" || !commandIDPattern.MatchString(journal[1]) {
			return false
		}
		last, err := strconv.ParseUint(journal[2], 10, 53)
		if err != nil || strconv.FormatUint(last, 10) != journal[2] {
			return false
		}
	}
	ack := strings.Split(lines[0], "|")
	if len(ack) != 3 || ack[0] != "OK" || ack[1] != strconv.FormatInt(sequence, 10) || (ack[2] != "" && !commandIDPattern.MatchString(ack[2])) {
		return false
	}
	if lines[1] == "NONE" {
		return true
	}
	_, valid := parseCommand(lines[1])
	return valid
}

func parseCommand(line string) (push, bool) {
	if len(line) > maxCommand || strings.ContainsAny(line, "\r\n") {
		return push{}, false
	}
	fields := strings.Split(line, "|")
	if len(fields) > 0 && fields[0] == "NETCOMMAND" {
		expires, valid := protocol.NetCommand(fields)
		if !valid {
			return push{}, false
		}
		return push{id: fields[1], line: line, expires: expires}, true
	}
	if len(fields) != 12 || fields[0] != "COMMAND" || !commandIDPattern.MatchString(fields[1]) {
		return push{}, false
	}
	expires, err := strconv.ParseInt(fields[11], 10, 64)
	if err != nil || expires < 1 {
		return push{}, false
	}
	return push{id: fields[1], line: line, expires: expires}, true
}

func (s *session) remember(command push) bool {
	now := time.Now().UnixMilli()
	for id, expires := range s.seen {
		if expires+60000 < now {
			delete(s.seen, id)
		}
	}
	if _, exists := s.seen[command.id]; exists {
		return false
	}
	if len(s.seen) >= 512 {
		return false
	}
	s.seen[command.id] = command.expires
	return true
}

func (s *session) stream() {
	defer s.server.wg.Done()
	for {
		if s.ctx.Err() != nil {
			return
		}
		streamContext, cancel := context.WithCancel(s.ctx)
		request, _ := http.NewRequestWithContext(streamContext, http.MethodGet, s.server.config.Upstream+"/stream", nil)
		request.Header.Set("Authorization", s.bearer)
		request.Header.Set("X-Duplikat-Session", s.sessionID)
		request.Header.Set("Accept", "text/event-stream")
		response, err := s.server.streamClient.Do(request)
		if err == nil {
			if response.StatusCode == http.StatusUnauthorized || response.StatusCode == http.StatusForbidden {
				s.mu.Lock()
				s.authorityDenied = true
				s.pushes = nil
				s.mu.Unlock()
				_ = response.Body.Close()
				cancel()
				return
			}
			if response.StatusCode == http.StatusOK && strings.HasPrefix(response.Header.Get("Content-Type"), "text/event-stream") {
				s.readStream(response.Body, cancel)
			}
			_ = response.Body.Close()
		}
		cancel()
		select {
		case <-s.ctx.Done():
			return
		case <-time.After(250 * time.Millisecond):
		}
	}
}

func (s *session) readStream(body io.Reader, cancel context.CancelFunc) {
	watchdog := time.AfterFunc(20*time.Second, cancel)
	defer watchdog.Stop()
	scanner := bufio.NewScanner(body)
	scanner.Buffer(make([]byte, 4096), maxCommand+256)
	event, data := "", ""
	for scanner.Scan() {
		watchdog.Reset(20 * time.Second)
		line := scanner.Text()
		if line == "" {
			if event == "command" && data != "" {
				if command, valid := parseCommand(data); valid && command.expires > time.Now().UnixMilli() {
					s.mu.Lock()
					if len(s.pushes) < 16 && s.remember(command) {
						s.pushes = append(s.pushes, command)
					}
					s.mu.Unlock()
				}
			}
			event, data = "", ""
			continue
		}
		if strings.HasPrefix(line, "event:") {
			event = strings.TrimSpace(strings.TrimPrefix(line, "event:"))
		}
		if strings.HasPrefix(line, "data:") {
			if data != "" {
				event = "invalid"
			}
			data = strings.TrimSpace(strings.TrimPrefix(line, "data:"))
		}
	}
}
