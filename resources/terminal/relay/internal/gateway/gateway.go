// Package gateway relays authenticated terminal snapshots and live commands.
package gateway

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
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

const (
	MaxExchangeBytes = 512 << 10
	MaxCommandBytes  = 4096
	scopeHeader      = "X-Duplikat-Scope"
	linkHeader       = "X-Duplikat-Link"
	pendingHeader    = "X-Duplikat-Pending"
)

var (
	bearerPattern  = regexp.MustCompile(`^Bearer [A-Za-z0-9._~+/-]+={0,2}$`)
	sessionPattern = regexp.MustCompile(`^[A-Za-z0-9_-]{12,100}$`)
	scopePattern   = regexp.MustCompile(`^[A-Za-z0-9_-]{16,128}$`)
	uuidPattern    = regexp.MustCompile(`^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$`)
)

type Config struct {
	LaravelURL     string
	AllowLocalHTTP bool
	RequestTimeout time.Duration
	WriteTimeout   time.Duration
	KeepAlive      time.Duration
	MaxSessions    int
	WakeToken      string
	PeerOrigins    []string
	PeerSecret     string
}

type identity struct {
	scope string
	link  uint64
}

type session struct {
	identity identity
	id       string
	auth     string
	ctx      context.Context
	cancel   context.CancelFunc
	wake     chan struct{}
}

type Gateway struct {
	base        string
	client      *http.Client
	writeWait   time.Duration
	keepAlive   time.Duration
	maxSessions int
	mu          sync.Mutex
	sessions    map[identity]*session
	closed      bool
	wakeEnabled bool
	wakeAuth    [sha256.Size]byte
	peers       *peerWake
}

func New(config Config) (*Gateway, error) {
	base, err := validateTarget(config.LaravelURL, config.AllowLocalHTTP)
	if err != nil {
		return nil, err
	}
	if config.WakeToken != "" && !wakeTokenPattern.MatchString(config.WakeToken) {
		return nil, errors.New("wake token must contain 32 to 256 base64url characters")
	}
	if config.RequestTimeout <= 0 {
		config.RequestTimeout = 10 * time.Second
	}
	if config.WriteTimeout <= 0 {
		config.WriteTimeout = 5 * time.Second
	}
	if config.KeepAlive <= 0 {
		config.KeepAlive = 5 * time.Second
	}
	if config.MaxSessions <= 0 {
		config.MaxSessions = 10000
	}
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.MaxIdleConns = 256
	transport.MaxIdleConnsPerHost = 128
	transport.ResponseHeaderTimeout = config.RequestTimeout
	transport.MaxResponseHeaderBytes = 16 << 10
	relay := &Gateway{
		base: base,
		client: &http.Client{
			Timeout:   config.RequestTimeout,
			Transport: transport,
			CheckRedirect: func(*http.Request, []*http.Request) error {
				return errors.New("upstream redirects are forbidden")
			},
		},
		writeWait: config.WriteTimeout, keepAlive: config.KeepAlive,
		maxSessions: config.MaxSessions, sessions: make(map[identity]*session),
		wakeEnabled: config.WakeToken != "", wakeAuth: sha256.Sum256([]byte("Bearer " + config.WakeToken)),
	}
	relay.peers, err = newPeerWake(config)
	if err != nil {
		transport.CloseIdleConnections()
		return nil, err
	}
	return relay, nil
}

func validateTarget(raw string, allowLocalHTTP bool) (string, error) {
	target, err := url.Parse(raw)
	if err != nil || target.Host == "" || target.User != nil || target.RawQuery != "" || target.ForceQuery || target.Fragment != "" {
		return "", errors.New("Laravel target must be an absolute HTTPS URL without credentials, query or fragment")
	}
	if target.Scheme != "https" {
		address := net.ParseIP(target.Hostname())
		if target.Scheme != "http" || !allowLocalHTTP || (target.Hostname() != "localhost" && (address == nil || !address.IsLoopback())) {
			return "", errors.New("HTTP target requires --allow-local-http and a loopback host")
		}
	}
	return strings.TrimRight(target.String(), "/"), nil
}

func (gateway *Gateway) ServeHTTP(writer http.ResponseWriter, request *http.Request) {
	writer.Header().Set("Cache-Control", "no-store")
	writer.Header().Set("X-Content-Type-Options", "nosniff")
	switch request.URL.Path {
	case "/healthz":
		if request.Method != http.MethodGet {
			methodNotAllowed(writer, "GET")
			return
		}
		gateway.mu.Lock()
		closed := gateway.closed
		gateway.mu.Unlock()
		if closed {
			http.Error(writer, "shutting down", http.StatusServiceUnavailable)
			return
		}
		writer.Header().Set("Content-Type", "text/plain; charset=utf-8")
		_, _ = io.WriteString(writer, "ok\n")
	case "/exchange":
		gateway.exchange(writer, request)
	case "/stream":
		gateway.stream(writer, request)
	case "/internal/wake":
		gateway.wakeHint(writer, request)
	case "/internal/peer-wake":
		gateway.peerWakeHint(writer, request)
	default:
		http.NotFound(writer, request)
	}
}

func methodNotAllowed(writer http.ResponseWriter, allowed string) {
	writer.Header().Set("Allow", allowed)
	http.Error(writer, "method not allowed", http.StatusMethodNotAllowed)
}

func authorization(request *http.Request) (string, bool) {
	value := request.Header.Get("Authorization")
	return value, len(request.Header.Values("Authorization")) == 1 && len(value) <= 512 && bearerPattern.MatchString(value)
}

func readLimited(reader io.Reader, limit int64) ([]byte, error) {
	body, err := io.ReadAll(io.LimitReader(reader, limit+1))
	if err != nil {
		return nil, err
	}
	if int64(len(body)) > limit {
		return nil, errors.New("body exceeds limit")
	}
	return body, nil
}

func (gateway *Gateway) upstream(ctx context.Context, endpoint, auth string, body []byte, limit int64) (*http.Response, []byte, error) {
	if err := ctx.Err(); err != nil {
		return nil, nil, err
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, gateway.base+"/api/terminal/v1/"+endpoint, bytes.NewReader(body))
	if err != nil {
		return nil, nil, err
	}
	request.Header.Set("Authorization", auth)
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("Accept", "application/json, text/plain")
	response, err := gateway.client.Do(request)
	if err != nil {
		return nil, nil, err
	}
	defer response.Body.Close()
	content, err := readLimited(response.Body, limit)
	return response, content, err
}

func parseIdentity(header http.Header) (identity, error) {
	scope := header.Get(scopeHeader)
	link, err := strconv.ParseUint(header.Get(linkHeader), 10, 64)
	if !scopePattern.MatchString(scope) || err != nil || link == 0 {
		return identity{}, errors.New("invalid upstream identity")
	}
	return identity{scope: scope, link: link}, nil
}

func pendingLinks(value string) ([]uint64, error) {
	if value == "" {
		return nil, nil
	}
	parts := strings.Split(value, ",")
	if len(parts) > 1024 {
		return nil, errors.New("too many pending links")
	}
	links := make([]uint64, 0, len(parts))
	for _, part := range parts {
		link, err := strconv.ParseUint(strings.TrimSpace(part), 10, 64)
		if err != nil || link == 0 {
			return nil, errors.New("invalid pending link")
		}
		links = append(links, link)
	}
	return links, nil
}

func (gateway *Gateway) exchange(writer http.ResponseWriter, request *http.Request) {
	if request.Method != http.MethodPost {
		methodNotAllowed(writer, "POST")
		return
	}
	auth, valid := authorization(request)
	if !valid {
		http.Error(writer, "bearer authorization required", http.StatusUnauthorized)
		return
	}
	body, err := readLimited(request.Body, MaxExchangeBytes)
	if err != nil {
		http.Error(writer, "snapshot exceeds limit", http.StatusRequestEntityTooLarge)
		return
	}
	response, content, err := gateway.upstream(request.Context(), "exchange", auth, body, MaxExchangeBytes)
	if err != nil {
		http.Error(writer, "terminal upstream unavailable", http.StatusBadGateway)
		return
	}
	var owner identity
	var pending []uint64
	if response.StatusCode == http.StatusOK {
		owner, err = parseIdentity(response.Header)
		if err == nil {
			pending, err = pendingLinks(response.Header.Get(pendingHeader))
		}
		if err != nil {
			http.Error(writer, "invalid terminal upstream response", http.StatusBadGateway)
			return
		}
	}
	if value := response.Header.Get("Content-Type"); value != "" {
		writer.Header().Set("Content-Type", value)
	}
	writer.WriteHeader(response.StatusCode)
	_, _ = writer.Write(content)
	if flusher, ok := writer.(http.Flusher); ok {
		flusher.Flush()
	}
	if response.StatusCode == http.StatusOK {
		gateway.wake(owner.scope, pending)
	}
}

func (gateway *Gateway) wake(scope string, links []uint64) {
	gateway.wakeLocal(scope, links)
	if gateway.peers != nil {
		gateway.peers.enqueue(scope, links)
	}
}

func (gateway *Gateway) wakeLocal(scope string, links []uint64) {
	gateway.mu.Lock()
	defer gateway.mu.Unlock()
	for _, link := range links {
		if active := gateway.sessions[identity{scope: scope, link: link}]; active != nil {
			select {
			case active.wake <- struct{}{}:
			default:
			}
		}
	}
}

func (gateway *Gateway) validateSession(ctx context.Context, auth, id string) (identity, int, error) {
	body, _ := json.Marshal(map[string]string{"session_id": id})
	response, _, err := gateway.upstream(ctx, "session", auth, body, MaxCommandBytes)
	if err != nil {
		return identity{}, http.StatusBadGateway, err
	}
	if response.StatusCode != http.StatusOK {
		status := response.StatusCode
		if status < 400 || status > 499 {
			status = http.StatusBadGateway
		}
		return identity{}, status, errors.New("session authorization rejected")
	}
	owner, err := parseIdentity(response.Header)
	return owner, http.StatusBadGateway, err
}

func (gateway *Gateway) register(active *session) bool {
	gateway.mu.Lock()
	defer gateway.mu.Unlock()
	previous := gateway.sessions[active.identity]
	if gateway.closed || (previous == nil && len(gateway.sessions) >= gateway.maxSessions) {
		return false
	}
	if previous != nil {
		previous.cancel()
	}
	gateway.sessions[active.identity] = active
	return true
}

func (gateway *Gateway) unregister(active *session) {
	active.cancel()
	gateway.mu.Lock()
	defer gateway.mu.Unlock()
	if gateway.sessions[active.identity] == active {
		delete(gateway.sessions, active.identity)
	}
}

func (gateway *Gateway) isActive(active *session) bool {
	gateway.mu.Lock()
	defer gateway.mu.Unlock()
	return active.ctx.Err() == nil && !gateway.closed && gateway.sessions[active.identity] == active
}

func (gateway *Gateway) writeEvent(writer http.ResponseWriter, value string) error {
	controller := http.NewResponseController(writer)
	if err := controller.SetWriteDeadline(time.Now().Add(gateway.writeWait)); err != nil && !errors.Is(err, http.ErrNotSupported) {
		return err
	}
	if _, err := io.WriteString(writer, value); err != nil {
		return err
	}
	return controller.Flush()
}

func commandEvent(content []byte) (string, error) {
	line := string(content)
	if strings.ContainsAny(line, "\r\n\x00") {
		return "", errors.New("command must be one line")
	}
	parts := strings.Split(line, "|")
	if len(parts) > 0 && parts[0] == "NETCOMMAND" {
		if _, valid := protocol.NetCommand(parts); !valid {
			return "", errors.New("invalid command")
		}
	} else if len(parts) != 12 || parts[0] != "COMMAND" || !uuidPattern.MatchString(parts[1]) {
		return "", errors.New("invalid command")
	}
	return fmt.Sprintf("id: %s\nevent: command\ndata: %s\n\n", parts[1], line), nil
}

func (gateway *Gateway) claim(writer http.ResponseWriter, active *session) error {
	if !gateway.isActive(active) {
		return context.Canceled
	}
	body, _ := json.Marshal(map[string]string{"session_id": active.id})
	response, content, err := gateway.upstream(active.ctx, "claim", active.auth, body, MaxCommandBytes)
	if err != nil {
		return err
	}
	if response.StatusCode == http.StatusNoContent {
		return nil
	}
	if response.StatusCode != http.StatusOK {
		return errors.New("command claim rejected")
	}
	owner, err := parseIdentity(response.Header)
	if err != nil || owner != active.identity {
		return errors.New("command claim identity changed")
	}
	if !gateway.isActive(active) {
		return context.Canceled
	}
	event, err := commandEvent(content)
	if err != nil {
		return err
	}
	// A claim is irreversible: a failed write closes the stream without replay.
	return gateway.writeEvent(writer, event)
}

func (gateway *Gateway) stream(writer http.ResponseWriter, request *http.Request) {
	if request.Method != http.MethodGet {
		methodNotAllowed(writer, "GET")
		return
	}
	auth, valid := authorization(request)
	if !valid {
		http.Error(writer, "bearer authorization required", http.StatusUnauthorized)
		return
	}
	id := request.Header.Get("X-Duplikat-Session")
	if len(request.Header.Values("X-Duplikat-Session")) != 1 || !sessionPattern.MatchString(id) {
		http.Error(writer, "valid terminal session required", http.StatusUnprocessableEntity)
		return
	}
	owner, status, err := gateway.validateSession(request.Context(), auth, id)
	if err != nil {
		http.Error(writer, "terminal session unavailable", status)
		return
	}
	if _, ok := writer.(http.Flusher); !ok {
		http.Error(writer, "streaming unavailable", http.StatusInternalServerError)
		return
	}
	ctx, cancel := context.WithCancel(request.Context())
	active := &session{identity: owner, id: id, auth: auth, ctx: ctx, cancel: cancel, wake: make(chan struct{}, 1)}
	if !gateway.register(active) {
		cancel()
		http.Error(writer, "stream capacity unavailable", http.StatusServiceUnavailable)
		return
	}
	defer gateway.unregister(active)
	writer.Header().Set("Content-Type", "text/event-stream")
	writer.Header().Set("X-Accel-Buffering", "no")
	if gateway.writeEvent(writer, ": connected\n\n") != nil {
		return
	}
	select {
	case active.wake <- struct{}{}:
	default:
	}
	ticker := time.NewTicker(gateway.keepAlive)
	defer ticker.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-active.wake:
			if gateway.claim(writer, active) != nil {
				return
			}
		case <-ticker.C:
			current, _, err := gateway.validateSession(ctx, auth, id)
			if err != nil || current != owner || !gateway.isActive(active) {
				return
			}
			if gateway.writeEvent(writer, ": keepalive\n\n") != nil {
				return
			}
		}
	}
}

// Close cancels streams before the HTTP server begins its graceful shutdown.
func (gateway *Gateway) Close() {
	gateway.mu.Lock()
	gateway.closed = true
	for _, active := range gateway.sessions {
		active.cancel()
	}
	gateway.mu.Unlock()
	if gateway.peers != nil {
		gateway.peers.close()
	}
	gateway.client.CloseIdleConnections()
}
