package main

import (
	"context"
	"flag"
	"log"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"duplikat/relay/internal/gateway"
)

func main() {
	listen := flag.String("listen", "127.0.0.1:8090", "HTTP bind address behind your TLS reverse proxy")
	laravel := flag.String("laravel", "", "Laravel HTTPS origin (required)")
	allowLocalHTTP := flag.Bool("allow-local-http", false, "Allow an HTTP Laravel target on loopback for local development")
	maxSessions := flag.Int("max-sessions", 10000, "Maximum simultaneous terminal streams")
	flag.Parse()
	wakeToken, err := wakeTokenFromEnvironment()
	if err != nil {
		log.Fatal(err)
	}
	peerOrigins, peerSecret, err := peerConfigurationFromEnvironment()
	if err != nil {
		log.Fatal(err)
	}

	relay, err := gateway.New(gateway.Config{
		LaravelURL: *laravel, AllowLocalHTTP: *allowLocalHTTP, MaxSessions: *maxSessions,
		WakeToken:   wakeToken,
		PeerOrigins: peerOrigins, PeerSecret: peerSecret,
	})
	if err != nil {
		log.Fatal(err)
	}
	server := &http.Server{
		Addr: *listen, Handler: relay,
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       15 * time.Second,
		IdleTimeout:       60 * time.Second,
		MaxHeaderBytes:    16 << 10,
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	serverErrors := make(chan error, 1)
	go func() {
		serverErrors <- server.ListenAndServe()
	}()
	log.Printf("terminal gateway listening on %s; terminate TLS at the reverse proxy", *listen)
	select {
	case <-ctx.Done():
	case err := <-serverErrors:
		if err != nil && err != http.ErrServerClosed {
			log.Print("terminal gateway HTTP server stopped")
		}
	}
	relay.Close()
	shutdown, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	if err := server.Shutdown(shutdown); err != nil {
		_ = server.Close()
	}
}
